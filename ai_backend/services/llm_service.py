"""
Multi-provider LLM integration for StudyQuest AI.

Supports:
  1. Google Gemini  (primary)
  2. Groq – openai/gpt-oss-120b  (fallback 1)
  3. Groq – qwen/qwen3.8-27b     (fallback 2)

The fallback chain is configured in config.LLM_FALLBACK_CHAIN.
"""

import json
import logging
import re
import time
from typing import Any, Callable
from google import genai
from groq import Groq

from config import (
    GEMINI_API_KEY,
    GEMINI_MODEL,
    GROQ_API_KEY,
    LLM_FALLBACK_CHAIN,
)

logger = logging.getLogger("studyquest.llm")

# ---------------------------------------------------------------------------
# Singleton clients (created once at import)
# ---------------------------------------------------------------------------
_gemini_client = genai.Client(api_key=GEMINI_API_KEY)
_groq_client: Groq | None = Groq(api_key=GROQ_API_KEY) if GROQ_API_KEY else None


# ---------------------------------------------------------------------------
# Provider-specific call helpers
# ---------------------------------------------------------------------------

def _call_gemini(
    prompt: str,
    model: str,
    format_schema: dict | None = None,
) -> str:
    """Call the Gemini API and return the generated text."""
    config = {
        "temperature": 0.3,
        "max_output_tokens": 8192,
    }
    if format_schema is not None:
        config["response_mime_type"] = "application/json"
        config["response_schema"] = format_schema

    response = _gemini_client.models.generate_content(
        model=model,
        contents=prompt,
        config=config,
    )
    if not response.text:
        raise RuntimeError(f"Gemini ({model}) returned an empty response")
    return response.text


def _call_groq(
    prompt: str,
    model: str,
    format_schema: dict | None = None,
) -> str:
    """Call the Groq API (OpenAI-compatible) and return the generated text."""
    if _groq_client is None:
        raise RuntimeError("GROQ_API_KEY is not configured")

    messages = [{"role": "user", "content": prompt}]

    kwargs: dict = {
        "model": model,
        "messages": messages,
        "temperature": 0.3,
        "max_tokens": 8192,
    }

    # Groq supports response_format for JSON mode
    if format_schema is not None:
        kwargs["response_format"] = {"type": "json_object"}
        # Append JSON instruction to the prompt so the model returns
        # a JSON array matching the schema (Groq doesn't support
        # response_schema natively like Gemini does).
        schema_hint = json.dumps(format_schema, indent=2)
        messages[0]["content"] = (
            prompt
            + "\n\nYou MUST respond with ONLY valid JSON matching this schema "
            "(no markdown fences, no extra text):\n"
            + schema_hint
        )

    response = _groq_client.chat.completions.create(**kwargs)
    text = response.choices[0].message.content
    if not text:
        raise RuntimeError(f"Groq ({model}) returned an empty response")
    cleaned = re.sub(r"<think>.*?</think>", "", text, flags=re.DOTALL | re.IGNORECASE).strip()
    if cleaned.startswith("```"):
        cleaned = re.sub(r"^```(?:json)?\s*|\s*```$", "", cleaned, flags=re.IGNORECASE | re.DOTALL).strip()
    return cleaned


# ---------------------------------------------------------------------------
# Public API
# ---------------------------------------------------------------------------

def generate_with_llm(prompt: str, format_schema: dict | None = None) -> str:
    """
    Generate text using the **primary** Gemini model.

    This is the original single-provider function used by notes_service
    and any caller that does not need fallback behaviour.

    Args:
        prompt: The prompt to send to the model.
        format_schema: Optional JSON schema (Gemini structured output).

    Returns:
        The generated text string.
    """
    return _call_gemini(prompt, GEMINI_MODEL, format_schema)


def generate_with_fallback_meta(
    prompt: str,
    format_schema: dict | None = None,
    validator: Any | None = None,
    max_retries_per_provider: int = 1,
    retry_backoff_seconds: float = 0.5,
    provider_chain_override: list[dict] | None = None,
) -> tuple[str, str, str]:
    """
    Like `generate_with_fallback()`, but returns `(text, provider, model)` and
    retries transient timeout / rate-limit errors briefly before moving on.
    `provider_chain_override` allows isolated controlled testing of specific
    providers/models without mutating the production `LLM_FALLBACK_CHAIN`.
    """
    errors: list[str] = []
    chain = provider_chain_override if provider_chain_override else LLM_FALLBACK_CHAIN

    for entry in chain:
        provider = entry["provider"]
        model = entry["model"]
        attempts = max(1, int(max_retries_per_provider) + 1)

        for attempt in range(attempts):
            try:
                logger.info("Trying LLM: provider=%s model=%s (attempt %d/%d)", provider, model, attempt + 1, attempts)
                if provider == "gemini":
                    text = _call_gemini(prompt, model, format_schema)
                elif provider == "groq":
                    text = _call_groq(prompt, model, format_schema)
                else:
                    raise ValueError(f"Unknown LLM provider: {provider}")

                if validator is not None:
                    validator(text)

                logger.info(
                    "LLM succeeded: provider=%s model=%s (%d chars)",
                    provider,
                    model,
                    len(text),
                )
                return text, provider, model

            except Exception as exc:
                msg = f"{provider}/{model}: {exc}"
                err_lower = str(exc).lower()
                is_transient = any(k in err_lower for k in ("429", "rate", "timeout", "temporarily", "unavailable", "503"))
                if is_transient and attempt + 1 < attempts:
                    logger.warning("Transient LLM error (%s); retrying once...", msg)
                    if retry_backoff_seconds > 0:
                        time.sleep(retry_backoff_seconds)
                    continue
                logger.warning("LLM call failed — %s", msg)
                errors.append(msg)
                break

    raise RuntimeError(
        "All LLM providers failed:\n  " + "\n  ".join(errors)
    )


def generate_with_fallback(
    prompt: str,
    format_schema: dict | None = None,
    validator: Any | None = None,
) -> str:
    """
    Try each provider/model in the fallback chain until one succeeds.

    Order (from config.LLM_FALLBACK_CHAIN):
        1. Gemini – gemini-3.5-flash-lite
        2. Groq   – openai/gpt-oss-120b
        3. Groq   – qwen/qwen3.8-27b

    Args:
        prompt: The prompt to send.
        format_schema: Optional JSON schema for structured output.
        validator: Optional callable(text) that validates the output and
                   raises an exception if invalid, triggering fallback to
                   the next provider.

    Returns:
        The generated text from the first provider that succeeds.

    Raises:
        RuntimeError: If ALL providers fail.
    """
    text, _, _ = generate_with_fallback_meta(
        prompt=prompt,
        format_schema=format_schema,
        validator=validator,
        max_retries_per_provider=0,
        retry_backoff_seconds=0.0,
    )
    return text
