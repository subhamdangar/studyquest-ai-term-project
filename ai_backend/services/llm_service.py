"""StudyQuest AI provider adapters, rate-limit management, and shared dispatcher."""

from contextvars import ContextVar
from datetime import datetime, timezone
from email.utils import parsedate_to_datetime
import json
import logging
import math
import re
import threading
import time
from typing import Any, Callable

import httpx
from google import genai
from google.genai.errors import APIError as GeminiAPIError
from groq import APIError as GroqAPIError, Groq

import config as app_config
from config import GEMINI_API_KEY, GROQ_API_KEY
from services.adaptive_budget import ACTIVE_BUDGET, BudgetExceeded

logger = logging.getLogger("studyquest.llm")

ACTIVE_MAX_OUTPUT_TOKENS: ContextVar[int | None] = ContextVar(
    "studyquest_max_output_tokens", default=None
)

# ---------------------------------------------------------------------------
# Singleton clients (created once at import; Gemini key retained securely)
# ---------------------------------------------------------------------------
_gemini_client = genai.Client(api_key=GEMINI_API_KEY) if GEMINI_API_KEY else None
_groq_client: Groq | None = Groq(api_key=GROQ_API_KEY, max_retries=0) if GROQ_API_KEY else None

# ---------------------------------------------------------------------------
# Per-model rate-limit & cooldown state (in-process, thread-safe)
# ---------------------------------------------------------------------------
_RATE_STATE_LOCK = threading.Lock()
_MODEL_RATE_STATE: dict[tuple[str, str], dict[str, Any]] = {}


class PromptTooLargeError(RuntimeError):
    """Raised when a serialized request exceeds a model's token/byte constraint."""

    def __init__(
        self,
        model: str,
        estimated_tokens: int,
        payload_bytes: int,
        limit_tokens: int,
        limit_bytes: int,
        from_provider: bool = False,
        reason: str = "local_prompt_capacity",
    ) -> None:
        self.model = model
        self.estimated_tokens = estimated_tokens
        self.payload_bytes = payload_bytes
        self.limit_tokens = limit_tokens
        self.limit_bytes = limit_bytes
        self.from_provider = from_provider
        self.reason = reason
        super().__init__(
            f"Prompt exceeds capacity for {model} (~{estimated_tokens} tokens, {payload_bytes} bytes; limit ~{limit_tokens} tokens)"
        )


class RateLimitDeferredError(RuntimeError):
    """Raised when eligible Groq models are temporarily rate-limited and deferral is safest."""

    def __init__(
        self,
        retry_after_seconds: float,
        cooldowns: dict[str, float] | None = None,
        reason: str = "Rate limit cooldown active",
        daily_quota_exhausted: bool = False,
    ) -> None:
        self.retry_after_seconds = max(1.0, float(retry_after_seconds))
        self.cooldowns = dict(cooldowns or {})
        self.reason = reason
        self.daily_quota_exhausted = bool(daily_quota_exhausted)
        super().__init__(
            f"{reason} (retry after ~{math.ceil(self.retry_after_seconds)}s)"
        )


def reset_provider_states() -> None:
    """Clear in-process rate-limit cooldowns and learned caps (useful for isolated tests)."""
    with _RATE_STATE_LOCK:
        _MODEL_RATE_STATE.clear()


def get_model_state_snapshot() -> dict[str, dict[str, Any]]:
    """Return a sanitized read-only snapshot of active cooldowns and header allowances."""
    now = time.monotonic()
    out: dict[str, dict[str, Any]] = {}
    with _RATE_STATE_LOCK:
        for (provider, model), st in _MODEL_RATE_STATE.items():
            key = f"{provider}/{model}"
            cd = max(0.0, float(st.get("cooldown_until", 0.0) - now))
            out[key] = {
                "cooldown_remaining_s": round(cd, 2),
                "remaining_tokens": st.get("remaining_tokens"),
                "limit_tokens": st.get("limit_tokens"),
                "remaining_requests": st.get("remaining_requests"),
                "limit_requests": st.get("limit_requests"),
                "daily_exhausted": bool(cd and st.get("daily_exhausted", False)),
                "effective_max_input_tokens": st.get("effective_max_input_tokens"),
                "last_reason": st.get("last_reason"),
            }
    return out


# ---------------------------------------------------------------------------
# Token estimation & header/error parsers
# ---------------------------------------------------------------------------

def estimate_tokens(text: str) -> int:
    """Conservative token estimator calibrated for JSON + math assessment prompts."""
    if not text:
        return 0
    # Dense JSON keys, numbers, and LaTeX/math symbols tokenize at ~3.1 chars/token.
    return max(len(text.split()), math.ceil(len(text) / 3.1)) + 12


def _model_limit(model: str) -> dict[str, int]:
    default = {
        "max_input_tokens": 3100,
        "max_output_tokens": 1800,
        "max_total_tokens": 5200,
        "max_payload_bytes": 18000,
        "tpm_limit": 6000,
        "rpm_limit": 30,
    }
    return dict(app_config.MODEL_LIMITS.get(model, default))


def _serialize_groq_prompt(
    prompt: str, format_schema: dict | None = None
) -> str:
    if format_schema is None:
        return prompt
    schema_hint = json.dumps(format_schema, separators=(",", ":"), ensure_ascii=False)
    return (
        prompt
        + "\nReturn ONLY valid JSON matching schema (no markdown):\n"
        + schema_hint
    )


def estimate_groq_request(
    prompt: str,
    model: str,
    format_schema: dict | None = None,
    max_output_tokens: int | None = None,
) -> dict[str, int]:
    """Estimate serialized message tokens, payload bytes, and clamped max_tokens."""
    final_prompt = _serialize_groq_prompt(prompt, format_schema)
    est_input = estimate_tokens(final_prompt)
    payload = {
        "model": model,
        "messages": [{"role": "user", "content": final_prompt}],
    }
    payload_bytes = len(json.dumps(payload, ensure_ascii=False).encode("utf-8"))
    limits = _model_limit(model)
    with _RATE_STATE_LOCK:
        st = _MODEL_RATE_STATE.get(("groq", model), {})
        learned = st.get("effective_max_input_tokens")
    max_input_cap = limits["max_input_tokens"]
    if isinstance(learned, int) and learned > 0:
        max_input_cap = min(max_input_cap, learned)
    req_out = max_output_tokens or ACTIVE_MAX_OUTPUT_TOKENS.get() or limits.get("max_output_tokens", 1800)
    headroom_out = max(256, limits["max_total_tokens"] - est_input - 64)
    effective_out = min(int(req_out), int(limits["max_output_tokens"]), int(headroom_out))
    return {
        "final_prompt": final_prompt,
        "estimated_input_tokens": est_input,
        "payload_bytes": payload_bytes,
        "max_input_tokens": max_input_cap,
        "max_payload_bytes": limits["max_payload_bytes"],
        "effective_max_tokens": max(256, effective_out),
    }


def _parse_duration_seconds(raw: object) -> float | None:
    if raw is None:
        return None
    s = str(raw).strip()
    if not s:
        return None
    if re.fullmatch(r"[0-9]+(?:\.[0-9]+)?", s):
        return float(s)
    # Match compound durations such as "1m12.34s", "500ms", "2h3m".
    matches = re.findall(r"([0-9]+(?:\.[0-9]+)?)\s*(ms|d|h|m|s)", s, flags=re.IGNORECASE)
    if matches:
        total = 0.0
        scale = {"ms": 0.001, "s": 1.0, "m": 60.0, "h": 3600.0, "d": 86400.0}
        for num, unit in matches:
            total += float(num) * scale[unit.lower()]
        return total
    try:
        dt = parsedate_to_datetime(s)
        if dt.tzinfo is None:
            dt = dt.replace(tzinfo=timezone.utc)
        return max(0.0, dt.timestamp() - datetime.now(timezone.utc).timestamp())
    except Exception:
        return None


def _parse_int(raw: object) -> int | None:
    if raw is None:
        return None
    try:
        return int(str(raw).strip())
    except (TypeError, ValueError):
        return None


def _extract_rate_limit_info(headers: object, body_message: str = "") -> dict[str, Any]:
    hdrs: dict[str, str] = {}
    if isinstance(headers, (dict, httpx.Headers)):
        for k, v in headers.items():
            hdrs[str(k).lower()] = str(v)

    msg = str(body_message or "")
    msg_low = msg.lower()
    retry_msg_s = None
    m_retry = re.search(r"try again in\s+([0-9dhms.\s]+)", msg_low)
    if m_retry:
        retry_msg_s = _parse_duration_seconds(m_retry.group(1).strip())

    def count_in_message(field):
        match = re.search(r"\b" + field + r"\s*[:=]?\s*([0-9]+(?:,[0-9]{3})*)", msg_low)
        return int(match.group(1).replace(",", "")) if match else None

    msg_limit = count_in_message("limit")
    msg_requested = count_in_message("requested")
    daily_exhausted = _parse_int(hdrs.get("x-ratelimit-remaining-requests")) == 0 or any(
        term in msg_low
        for term in ("tokens per day", "requests per day", "tpd", "rpd", "daily quota", "daily limit")
    )

    return {
        "limit_requests": _parse_int(hdrs.get("x-ratelimit-limit-requests")),
        "remaining_requests": _parse_int(hdrs.get("x-ratelimit-remaining-requests")),
        "reset_requests_s": _parse_duration_seconds(hdrs.get("x-ratelimit-reset-requests")),
        "limit_tokens": _parse_int(hdrs.get("x-ratelimit-limit-tokens")),
        "remaining_tokens": _parse_int(hdrs.get("x-ratelimit-remaining-tokens")),
        "reset_tokens_s": _parse_duration_seconds(hdrs.get("x-ratelimit-reset-tokens")),
        "retry_after_s": _parse_duration_seconds(hdrs.get("retry-after")),
        "msg_retry_s": retry_msg_s,
        "msg_limit": msg_limit,
        "msg_requested": msg_requested,
        "daily_exhausted": daily_exhausted,
    }


def _record_header_allowances(provider: str, model: str, headers: object) -> None:
    if not headers:
        return
    info = _extract_rate_limit_info(headers)
    now = time.monotonic()
    with _RATE_STATE_LOCK:
        st = _MODEL_RATE_STATE.setdefault((provider, model), {})
        st["last_call_at"] = now
        for k in ("limit_requests", "remaining_requests", "limit_tokens", "remaining_tokens"):
            if info.get(k) is not None:
                st[k] = info[k]
        if info.get("reset_tokens_s") is not None:
            st["tokens_reset_at"] = now + float(info["reset_tokens_s"])
        if info.get("reset_requests_s") is not None:
            st["requests_reset_at"] = now + float(info["reset_requests_s"])
        if info.get("limit_tokens") is not None and provider == "groq":
            # Respect lower dynamic org/tier TPM limit reported by Groq.
            st["effective_max_input_tokens"] = min(
                st.get("effective_max_input_tokens", info["limit_tokens"]),
                max(1000, int(info["limit_tokens"] * 0.55)),
            )


def _record_failure_state(
    provider: str,
    model: str,
    status: object,
    exc: Exception,
    scope: str,
) -> dict[str, Any]:
    response = getattr(exc, "response", None)
    headers = getattr(response, "headers", None) if response is not None else None
    body = getattr(exc, "body", None)
    error = body.get("error", body) if isinstance(body, dict) else {}
    msg = str(error.get("message") or exc) if isinstance(error, dict) else str(exc)
    info = _extract_rate_limit_info(headers, msg)
    now = time.monotonic()

    with _RATE_STATE_LOCK:
        st = _MODEL_RATE_STATE.setdefault((provider, model), {})
        st["last_call_at"] = now
        for k in ("limit_requests", "remaining_requests", "limit_tokens", "remaining_tokens"):
            if info.get(k) is not None:
                st[k] = info[k]

        if scope in ("request_size", "token_capacity"):
            st["last_reason"] = "payload_too_large_413" if status == 413 else "token_rate_capacity_429"
            lim = info.get("msg_limit") or info.get("limit_tokens")
            if isinstance(lim, int) and lim >= 1500:
                prev = st.get("effective_max_input_tokens", lim)
                st["effective_max_input_tokens"] = min(int(prev), max(1200, int(lim * 0.50)))
        elif scope == "model" and (status == 429 or type(exc).__name__ == "RateLimitError"):
            st["last_reason"] = "daily_quota_429" if info["daily_exhausted"] else "rate_limited_429"
            if info["daily_exhausted"]:
                reset = info["reset_requests_s"] if info.get("remaining_requests") == 0 or "requests per day" in msg.lower() or "rpd" in msg.lower() else None
            else:
                reset = info["reset_tokens_s"]
            raw_cd = max(info["retry_after_s"] or 0, info["msg_retry_s"] or 0, reset or 0)
            st["daily_exhausted"] = info["daily_exhausted"]
            cd = max(2.0, raw_cd or (86400 if info["daily_exhausted"] else 15))
            st["cooldown_until"] = max(float(st.get("cooldown_until", 0.0)), now + cd)
        elif scope == "model" and status in (500, 502, 503, 504):
            st["last_reason"] = f"transient_{status}"
            st["cooldown_until"] = max(float(st.get("cooldown_until", 0.0)), now + 5.0)
    return info


def _active_cooldown_seconds(provider: str, model: str, needed_tokens: int = 0) -> tuple[float, bool]:
    """Return (remaining_cooldown_seconds, is_daily_exhausted) if model should not be called yet."""
    now = time.monotonic()
    with _RATE_STATE_LOCK:
        st = _MODEL_RATE_STATE.get((provider, model))
        if not st:
            return 0.0, False
        daily = bool(st.get("daily_exhausted", False))
        cd = max(0.0, float(st.get("cooldown_until", 0.0)) - now)
        if cd > 0:
            return cd, daily
        rem_tok = st.get("remaining_tokens")
        reset_tok_at = st.get("tokens_reset_at")
        if (
            rem_tok is not None
            and reset_tok_at is not None
            and now < float(reset_tok_at)
            and int(rem_tok) < max(250, int(needed_tokens))
        ):
            return max(0.5, float(reset_tok_at) - now), False
        rem_req = st.get("remaining_requests")
        reset_req_at = st.get("requests_reset_at")
        if rem_req is not None and reset_req_at is not None and now < float(reset_req_at) and int(rem_req) <= 0:
            return max(0.5, float(reset_req_at) - now), False
        return 0.0, False


# ---------------------------------------------------------------------------
# Provider-specific call helpers
# ---------------------------------------------------------------------------

def _call_gemini(
    prompt: str,
    model: str,
    format_schema: dict | None = None,
) -> str:
    """Call the Gemini API and return the generated text."""
    if _gemini_client is None:
        raise RuntimeError("Gemini is not configured")
    max_out = ACTIVE_MAX_OUTPUT_TOKENS.get() or 8192
    config = {
        "temperature": 0.3,
        "max_output_tokens": int(max_out),
    }
    if format_schema is not None:
        config["response_mime_type"] = "application/json"
        config["response_schema"] = format_schema

    budget = ACTIVE_BUDGET.get()
    if budget:
        budget.reserve("gemini", model)
        config["http_options"] = {
            "timeout": max(1, int(1000 * min(60, budget.remaining_seconds()))),
            "retry_options": {"attempts": 1},
        }
    response = _gemini_client.models.generate_content(
        model=model,
        contents=prompt,
        config=config,
    )
    if budget:
        usage = getattr(response, "usage_metadata", None)
        budget.result(
            "returned",
            {
                k: getattr(usage, k, None)
                for k in ("prompt_token_count", "candidates_token_count", "total_token_count")
            }
            if usage
            else None,
        )
    if not response.text:
        raise RuntimeError(f"Gemini ({model}) returned an empty response")
    return response.text


def _call_groq(
    prompt: str,
    model: str,
    format_schema: dict | None = None,
    max_output_tokens: int | None = None,
) -> str:
    """Call the Groq API with preflight size estimation and header inspection."""
    if _groq_client is None:
        raise RuntimeError("GROQ_API_KEY is not configured")

    est = estimate_groq_request(prompt, model, format_schema, max_output_tokens)
    if (
        est["estimated_input_tokens"] > est["max_input_tokens"]
        or est["payload_bytes"] > est["max_payload_bytes"]
    ):
        raise PromptTooLargeError(
            model=model,
            estimated_tokens=est["estimated_input_tokens"],
            payload_bytes=est["payload_bytes"],
            limit_tokens=est["max_input_tokens"],
            limit_bytes=est["max_payload_bytes"],
            from_provider=False,
        )

    messages = [{"role": "user", "content": est["final_prompt"]}]
    kwargs: dict[str, Any] = {
        "model": model,
        "messages": messages,
        "temperature": 0.3,
        "max_tokens": est["effective_max_tokens"],
    }
    if format_schema is not None:
        kwargs["response_format"] = {"type": "json_object"}

    budget = ACTIVE_BUDGET.get()
    if budget:
        budget.reserve("groq", model)
        kwargs["timeout"] = max(0.001, min(60, budget.remaining_seconds()))

    active_client = _groq_client.with_options(max_retries=0) if budget else _groq_client
    raw_headers = None
    # Use raw response wrapper only for genuine Groq SDK clients so unit-test mocks work transparently.
    if isinstance(_groq_client, Groq) and hasattr(active_client.chat.completions, "with_raw_response"):
        raw_resp = active_client.chat.completions.with_raw_response.create(**kwargs)
        raw_headers = getattr(raw_resp, "headers", None)
        response = raw_resp.parse()
    else:
        response = active_client.chat.completions.create(**kwargs)
        raw_headers = getattr(response, "headers", None)

    _record_header_allowances("groq", model, raw_headers)

    if budget:
        usage = getattr(response, "usage", None)
        budget.result(
            "returned",
            {
                k: getattr(usage, k, None)
                for k in ("prompt_tokens", "completion_tokens", "total_tokens")
            }
            if usage
            else None,
        )
    text = response.choices[0].message.content if response.choices else None
    if not text:
        raise RuntimeError(f"Groq ({model}) returned an empty response")
    cleaned = re.sub(r"<think>.*?</think>", "", text, flags=re.DOTALL | re.IGNORECASE).strip()
    if cleaned.startswith("```"):
        cleaned = re.sub(
            r"^```(?:json)?\s*|\s*```$", "", cleaned, flags=re.IGNORECASE | re.DOTALL
        ).strip()
    return cleaned


# ---------------------------------------------------------------------------
# Public API & Routing
# ---------------------------------------------------------------------------

def generate_with_llm(prompt: str, format_schema: dict | None = None) -> str:
    """Compatibility entry point using the same configured order as other callers."""
    return generate_with_fallback(prompt, format_schema)


def _groq_failure_scope(exc: Exception) -> str:
    """Classify request-size (413), shared-service, malformed-request, and model-local errors."""
    if isinstance(exc, PromptTooLargeError):
        return "request_size"
    status = getattr(exc, "status_code", None)
    body = getattr(exc, "body", None)
    error = body.get("error", body) if isinstance(body, dict) else {}
    if not isinstance(error, dict):
        error = {}
    code = str(error.get("code") or error.get("type") or "").lower()
    message = str(error.get("message") or exc).lower()

    if status == 413:
        return "request_size"
    if status == 429:
        info = _extract_rate_limit_info(getattr(getattr(exc, "response", None), "headers", None), message)
        if not info["daily_exhausted"] and ("tokens per minute" in message or "tpm" in message):
            limit = info["msg_limit"] or info["limit_tokens"]
            if limit and info["msg_requested"] and info["msg_requested"] > limit:
                return "token_capacity"

    if status == 400 and code in ("invalid_json", "malformed_json", "invalid_request_body"):
        return "request"
    if status in (401, 402) or code in ("invalid_api_key", "account_suspended", "organization_restricted"):
        return "provider"
    if status == 429:
        shared_quota = code in (
            "insufficient_quota",
            "billing_hard_limit_reached",
            "organization_quota_exceeded",
            "account_quota_exceeded",
            "spend_limit_reached",
        )
        if shared_quota or any(
            term in message
            for term in ("shared quota", "organization-wide", "account-wide", "billing limit")
        ):
            return "provider"
    if status in (500, 502, 503, 504):
        if code in ("provider_unavailable", "service_outage") or (
            status != 500 and "model" not in message and code != "model_overloaded"
        ):
            return "provider"
    return "model"


def generate_with_fallback_meta(
    prompt: str,
    format_schema: dict | None = None,
    validator: Callable[[str], object] | None = None,
    max_retries_per_provider: int = 1,
    retry_backoff_seconds: float = 0.5,
    provider_chain_override: list[dict] | None = None,
    allow_gemini_fallback: bool | None = None,
    max_output_tokens: int | None = None,
    respect_cooldowns: bool = True,
    allow_bounded_wait: bool = True,
) -> tuple[str, str, str]:
    """
    Dispatch prompt along the priority chain with Groq-only enforcement by default,
    preflight size guards, model-specific cooldowns, and rate-limit deferral.
    """
    errors: list[str] = []
    if provider_chain_override is None:
        chain = app_config.configured_model_chain(allow_gemini=allow_gemini_fallback)
    else:
        gemini_allowed = (
            app_config.is_gemini_fallback_enabled()
            if allow_gemini_fallback is None
            else bool(allow_gemini_fallback)
        )
        chain = [
            entry
            for entry in provider_chain_override
            if entry.get("provider") != "gemini" or gemini_allowed
        ]

    if not chain:
        raise RuntimeError(
            "No eligible LLM models configured (Groq-only mode active; ENABLE_GEMINI_FALLBACK is false)"
        )

    adapters = {"groq": _call_groq, "gemini": _call_gemini}
    budget = ACTIVE_BUDGET.get()
    unavailable = budget.unavailable_providers if budget else set()
    est_tokens = estimate_tokens(_serialize_groq_prompt(prompt, format_schema))

    cooldowns: dict[str, float] = {}
    daily_exhausted_models: set[str] = set()
    last_too_large: PromptTooLargeError | None = None

    token_ctx = ACTIVE_MAX_OUTPUT_TOKENS.set(max_output_tokens)
    try:
        for wait_pass in range(2):
            attempted_any_in_pass = False
            pass_cooldowns: dict[str, float] = {}
            for entry in chain:
                provider, model = entry["provider"], entry["model"]
                if provider in unavailable:
                    continue
                if provider == "gemini" and app_config.is_groq_only_mode() and allow_gemini_fallback is not True:
                    continue

                if respect_cooldowns and provider == "groq":
                    cd_rem, is_daily = _active_cooldown_seconds(provider, model, est_tokens)
                    if cd_rem > 0:
                        pass_cooldowns[model] = cd_rem
                        cooldowns[model] = cd_rem
                        if is_daily:
                            daily_exhausted_models.add(model)
                        errors.append(f"{provider}/{model}: cooldown_active_{math.ceil(cd_rem)}s")
                        logger.info("Skipping %s/%s (cooldown active: %.1fs)", provider, model, cd_rem)
                        continue

                attempted_any_in_pass = True
                call = adapters[provider]
                attempts = max(1, int(max_retries_per_provider) + 1)
                for attempt in range(attempts):
                    prior_attempts = len(budget.attempts) if budget else 0
                    logger.info("Trying LLM: provider=%s model=%s (attempt %d/%d)", provider, model, attempt + 1, attempts)
                    try:
                        text = call(prompt, model, format_schema)
                    except BudgetExceeded:
                        raise
                    except PromptTooLargeError as exc:
                        last_too_large = exc
                        reason = exc.reason
                        retry = False
                    except (GroqAPIError, GeminiAPIError, httpx.TransportError, OSError, RuntimeError) as exc:
                        reason = type(exc).__name__
                        status = getattr(exc, "status_code", None) or getattr(exc, "code", None)
                        scope = _groq_failure_scope(exc) if provider == "groq" else "model"
                        if provider == "groq":
                            info = _record_failure_state(provider, model, status, exc, scope)
                            if budget and len(budget.attempts) > prior_attempts:
                                budget.attempts[-1]["http_status"] = status
                                budget.attempts[-1]["rate_limit"] = {k: v for k,v in info.items() if v is not None}
                        if scope == "provider":
                            unavailable.add(provider)
                            reason += ":provider_unavailable"
                            retry = False
                        elif scope == "request":
                            if budget and len(budget.attempts) > prior_attempts:
                                budget.result("failed")
                                budget.attempts[-1]["reason"] = "invalid_request"
                            raise ValueError("Provider rejected the serialized request body") from None
                        elif scope in ("request_size", "token_capacity"):
                            reason = "payload_too_large_413" if status == 413 else "token_rate_capacity_429"
                            req_info = _extract_rate_limit_info(
                                getattr(getattr(exc, "response", None), "headers", None),
                                str(exc),
                            )
                            last_too_large = PromptTooLargeError(
                                model=model,
                                estimated_tokens=req_info.get("msg_requested") or est_tokens,
                                payload_bytes=len(prompt.encode("utf-8")),
                                limit_tokens=req_info.get("msg_limit") or _model_limit(model)["max_input_tokens"],
                                limit_bytes=_model_limit(model)["max_payload_bytes"],
                                from_provider=True, reason=reason,
                            )
                            retry = False
                        else:
                            if status == 429 or type(exc).__name__ == "RateLimitError":
                                cd_rem, is_daily = _active_cooldown_seconds(provider, model, est_tokens)
                                pass_cooldowns[model] = max(2.0, cd_rem)
                                cooldowns[model] = pass_cooldowns[model]
                                reason = "daily_quota_429" if is_daily else "rate_limited_429"
                                if is_daily:
                                    daily_exhausted_models.add(model)
                            transient = (
                                status in (408, 500, 502, 503, 504)
                                or isinstance(exc, (TimeoutError, httpx.TransportError))
                                or type(exc).__name__ in {"APITimeoutError", "APIConnectionError"}
                            )
                            # On 429, do not hammer the same cooling-down model; switch immediately.
                            retry = transient and scope == "model" and attempt + 1 < attempts
                    else:
                        try:
                            if validator is not None:
                                validator(text)
                        except ValueError:
                            reason = "invalid_model_response"
                            retry = False
                        else:
                            logger.info("LLM succeeded: provider=%s model=%s", provider, model)
                            return text, provider, model

                    if budget and len(budget.attempts) > prior_attempts:
                        budget.result("failed")
                        budget.attempts[-1]["reason"] = reason
                    summary = f"{provider}/{model}: {reason}"
                    errors.append(summary)
                    logger.warning("LLM attempt failed: %s", summary)
                    if not retry:
                        break
                    if retry_backoff_seconds > 0:
                        delay = min(retry_backoff_seconds, budget.remaining_seconds()) if budget else retry_backoff_seconds
                        time.sleep(delay)

            # Decide whether to perform ONE bounded cooldown wait or defer cleanly.
            active_entries = [e for e in chain if e["provider"] not in unavailable]
            if (
                wait_pass == 0
                and active_entries
                and len(pass_cooldowns) == len(active_entries)
                and not daily_exhausted_models
            ):
                min_wait = min(pass_cooldowns.values())
                can_wait = (
                    allow_bounded_wait
                    and min_wait <= app_config.GROQ_MAX_INLINE_COOLDOWN_SECONDS
                    and (budget is None or budget.remaining_seconds() > min_wait + 10.0)
                    and (budget is None or len(budget.attempts) < budget.limit)
                )
                if can_wait:
                    sleep_for = min_wait + 0.1
                    logger.info("Waiting %.2fs for shortest Groq model cooldown", sleep_for)
                    time.sleep(sleep_for)
                    continue
                raise RateLimitDeferredError(
                    retry_after_seconds=min_wait,
                    cooldowns=pass_cooldowns,
                    reason="All eligible Groq models require cooldown longer than inline wait",
                    daily_quota_exhausted=False,
                )
            if not attempted_any_in_pass and pass_cooldowns:
                temp_waits = [v for m, v in pass_cooldowns.items() if m not in daily_exhausted_models]
                all_daily = bool(active_entries) and set(pass_cooldowns).issubset(daily_exhausted_models) and bool(daily_exhausted_models)
                min_wait = min(temp_waits) if temp_waits else min(pass_cooldowns.values())
                raise RateLimitDeferredError(
                    retry_after_seconds=min_wait,
                    cooldowns=pass_cooldowns,
                    reason=(
                        "All eligible Groq models exhausted daily quota"
                        if all_daily
                        else "All eligible Groq models are temporarily on cooldown"
                    ),
                    daily_quota_exhausted=all_daily,
                )
            break

        if last_too_large is not None and not cooldowns and all(
            err.endswith(("payload_too_large_413", "token_rate_capacity_429", "local_prompt_capacity")) for err in errors
        ):
            raise last_too_large
        if cooldowns and all(
            ("cooldown_active" in err or "RateLimitError" in err or "daily_quota_429" in err or "rate_limit" in err.lower())
            for err in errors
        ):
            temp_waits = [v for m, v in cooldowns.items() if m not in daily_exhausted_models]
            all_daily = bool(active_entries) and set(cooldowns).issubset(daily_exhausted_models) and bool(daily_exhausted_models)
            raise RateLimitDeferredError(
                retry_after_seconds=min(temp_waits) if temp_waits else min(cooldowns.values()),
                cooldowns=cooldowns,
                reason=(
                    "All eligible Groq models exhausted daily quota"
                    if all_daily
                    else "All eligible Groq models encountered rate limits"
                ),
                daily_quota_exhausted=all_daily,
            )
        raise RuntimeError("All LLM providers failed:\n  " + "\n  ".join(errors))
    finally:
        ACTIVE_MAX_OUTPUT_TOKENS.reset(token_ctx)


def generate_with_fallback(
    prompt: str,
    format_schema: dict | None = None,
    validator: Callable[[str], object] | None = None,
) -> str:
    """Try each eligible provider/model in priority order until one succeeds."""
    text, _, _ = generate_with_fallback_meta(
        prompt=prompt,
        format_schema=format_schema,
        validator=validator,
        max_retries_per_provider=0,
        retry_backoff_seconds=0.0,
    )
    return text
