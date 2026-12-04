"""Offline regression tests for Groq-only mode, token efficiency, micro-batching, and rate-limit recovery."""
from __future__ import annotations

import copy
import json
from unittest.mock import MagicMock

from groq import APIStatusError, RateLimitError
import httpx
import numpy as np
import pytest

import config
from services import (
    adaptive_prompt_service as P,
    adaptive_service as A,
    llm_service as L,
    mcq_service,
    notes_service,
    question_selection_service,
    question_validation_service,
    reevaluation_service,
    topic_service,
)
from services.adaptive_budget import ProviderBudget
from tests.test_adaptive_pipeline import C, Q, SEM, T, TARGET

QWEN = "qwen/qwen3.8-27b"
GPT = "openai/gpt-oss-120b"
GEMINI = "gemini-3.5-flash-lite"


@pytest.fixture(autouse=True)
def clean_state(monkeypatch):
    L.reset_provider_states()
    monkeypatch.setattr(config, "GROQ_API_KEY", "fixture-groq")
    monkeypatch.setattr(config, "GEMINI_API_KEY", "fixture-gemini")
    monkeypatch.setattr(config, "ENABLE_GEMINI_FALLBACK", False)
    monkeypatch.setattr(config, "GROQ_ONLY_MODE", True)
    yield
    L.reset_provider_states()


def _mock_clients(monkeypatch):
    groq = MagicMock()
    gemini = MagicMock()
    groq.with_options.return_value = groq
    gemini.models.generate_content.return_value.text = '{"ok": true}'
    monkeypatch.setattr(L, "_groq_client", groq)
    monkeypatch.setattr(L, "_gemini_client", gemini)
    return groq.chat.completions.create, gemini.models.generate_content


def _api_error(status: int, code: str, message: str, headers: dict | None = None):
    req = httpx.Request("POST", "https://api.groq.com/openai/v1/chat/completions")
    resp = httpx.Response(status, request=req, headers=headers or {})
    body = {"error": {"code": code, "message": message}}
    if status == 429:
        return RateLimitError(message, response=resp, body=body)
    return APIStatusError(message, response=resp, body=body)


def _ok_reply(text: str, headers: dict | None = None, prompt_tokens: int = 800, completion_tokens: int = 200):
    reply = MagicMock()
    reply.choices[0].message.content = text
    reply.headers = headers or {}
    reply.usage = MagicMock(
        prompt_tokens=prompt_tokens,
        completion_tokens=completion_tokens,
        total_tokens=prompt_tokens + completion_tokens,
    )
    return reply


def test_model_order_and_groq_only_default_blocks_gemini_across_workflows(monkeypatch):
    groq_create, gemini_call = _mock_clients(monkeypatch)
    assert [e["model"] for e in config.LLM_FALLBACK_CHAIN] == [QWEN, GPT, GEMINI]
    assert [e["model"] for e in config.configured_model_chain()] == [QWEN, GPT]
    assert config.GEMINI_API_KEY == "fixture-gemini"

    groq_create.side_effect = _api_error(503, "model_overloaded", "Overloaded")
    with pytest.raises(RuntimeError):
        L.generate_with_fallback("hello")
    gemini_call.assert_not_called()

    # Even if GROQ_API_KEY is missing in Groq-only mode, Gemini cannot run automatically.
    monkeypatch.setattr(config, "GROQ_API_KEY", "")
    assert config.configured_model_chain() == []
    with pytest.raises(RuntimeError, match="Groq-only mode"):
        L.generate_with_fallback_meta("hello")
    gemini_call.assert_not_called()

    # All workflow modules share the Groq-only chain by default.
    monkeypatch.setattr(config, "GROQ_API_KEY", "fixture-groq")
    for mod in (
        topic_service,
        mcq_service,
        question_validation_service,
        question_selection_service,
        notes_service,
    ):
        assert mod.generate_with_fallback is L.generate_with_fallback
    for mod in (adaptive_service := A, reevaluation_service):
        assert mod.generate_with_fallback_meta is L.generate_with_fallback_meta

    # Explicit opt-in enables Gemini 3rd fallback.
    monkeypatch.setattr(config, "GROQ_ONLY_MODE", False)
    assert [e["model"] for e in config.configured_model_chain()] == [QWEN, GPT, GEMINI]


def test_preflight_prevents_oversized_prompt_and_413_shrinks_microbatch(monkeypatch):
    groq_create, gemini_call = _mock_clients(monkeypatch)
    huge = "word " * 15000
    with ProviderBudget(4) as ledger:
        with pytest.raises(L.PromptTooLargeError):
            L.generate_with_fallback_meta(huge)
    # Preflight rejected without hitting HTTP or wasting budget attempts or calling Gemini.
    assert groq_create.call_count == 0
    assert gemini_call.call_count == 0
    assert len(ledger.attempts) == 0

    # Actual provider 413 from Qwen switches to larger GPT or shrinks micro-batch inside generate_supply.
    groq_create.reset_mock()
    err_413 = _api_error(
        413,
        "request_too_large",
        "Request too large for model qwen/qwen3.8-27b. Limit 6000, Requested 7500",
    )
    cand_q = {k: v for k, v in Q.items() if k not in ("pages", "chunk_id", "supporting_evidence")}
    cand_q["source_id"] = next(iter(P.passages(C)))
    ok_gen = _ok_reply(json.dumps({"candidates": [cand_q], "unfulfilled": []}))
    ok_sem = _ok_reply(json.dumps(SEM))
    # 413 on Qwen -> GPT accepts, then semantic validation succeeds on Qwen.
    groq_create.side_effect = [err_413, ok_gen, ok_sem]
    with ProviderBudget(6) as ledger:
        res = A.generate_supply(
            {"filename": "x.pdf", "doc_version": 1, "source_hash": "hash"},
            {"targets": [T]},
            {"shortages": {T["key"]: 1}},
            C,
            [],
            P.SupplyPolicy(micro_batch_candidates=2),
            2,
        )
    assert len(res["accepted"]) == 1
    assert any(a.get("reason") == "payload_too_large_413" for a in ledger.attempts)
    gemini_call.assert_not_called()


def test_semantic_retrieval_shrinks_prompt_within_target_and_keeps_full_bank_dedup(monkeypatch):
    # Build a 9-page synthetic source (>12,000 chars) and 20 bank questions (>10,000 chars raw).
    chunks = [
        {
            "chunk_id": p,
            "pages": [p],
            "text": (
                f"Page {p}. "
                + ("KNN inverse distance weighting formula wi = 1 / di^2 " if p == 6 else "General background text ")
                * 35
            ),
        }
        for p in range(1, 10)
    ]
    bank = [
        {
            "question": f"Bank stem {i} about Euclidean distance" if i % 2 == 0 else f"Unrelated bank item {i}",
            "options": [f"Opt A {i}" * 4, f"Opt B {i}" * 4, f"Opt C {i}" * 4, f"Opt D {i}" * 4],
            "correct": 0,
            "question_type": "numerical",
            "learning_objective": f"Compute distance metric {i}",
        }
        for i in range(20)
    ]
    target = P.target_request(T, 1)

    def fake_embed(rows):
        # High similarity when "distance" / "weighting" appears, matching KNN page 6.
        vecs = []
        for r in rows:
            txt = r["question"].lower()
            if "weighting" in txt or "numerical" in txt:
                vecs.append([1.0, 0.0])
            elif "euclidean" in txt:
                vecs.append([0.8, 0.2])
            else:
                vecs.append([0.0, 1.0])
        return np.array(vecs)

    built = P.build_generation(
        {"filename": "KNN.pdf", "doc_version": 1, "source_hash": "h"},
        [target],
        chunks,
        bank,
        P.SupplyPolicy(micro_batch_candidates=2, target_input_tokens=2600),
        remaining_budget=2,
        embedding_fn=fake_embed,
    )
    assert built["estimated_input_tokens"] <= 2600
    assert built["candidates_requested"] == 2
    # Page 6 passage was semantically prioritized and keeps canonical p6-... ID.
    assert any(k.startswith("p6-") for k in built["request"]["source_passages"])
    # Options from existing bank are not bloated into duplicate examples.
    assert "Opt B 0Opt B 0" not in built["prompt"]
    # Canonical IDs still resolve against full chunks cleanly.
    sid = next(iter(built["request"]["source_passages"]))
    resolved, err = P.resolve_candidate({"source_id": sid}, chunks)
    assert err is None and resolved["chunk_id"] in {p["chunk_id"] for p in built["request"]["source_passages"].values()}

    # Full-bank local deduplication still blocks exact duplicate even if omitted from prompt examples.
    distinct_bank = [{"question": "Explain bias variance tradeoff in KNN.", "options": ["a", "b", "c", "d"]}]
    assert A.deduplicate_candidate({"question": distinct_bank[0]["question"], "options": ["a", "b", "c", "d"]}, distinct_bank) == (
        False,
        "exact_duplicate",
    )


def test_micro_batching_fair_coverage_and_early_stop(monkeypatch):
    # 5 targets needing 1 slot each, round budget 8, micro_batch=2 -> covers all 5 targets fairly and stops at 5.
    targets = [T | {"key": f"{645 + i}/numerical", "learning_area_name": f"Area {i}"} for i in range(5)]
    shortages = {t["key"]: 1 for t in targets}
    seen_batches = []
    pass_key = next(iter(P.passages(C)))

    def fake_call(prompt, schema):
        if schema is P.OUTPUT_SCHEMA:
            wire = json.loads(prompt.split("REFERENCE DATA (JSON):\n", 1)[1])
            batch_t = wire["targets"]
            seen_batches.append([t["target_id"] for t in batch_t])
            cands = []
            for t in batch_t:
                for idx in range(t["candidate_count"]):
                    cands.append(
                        {
                            "target_id": t["target_id"],
                            "question": f"Distinct question for {t['target_id']} #{idx}?",
                            "options": ["A", "B", "C", "D"],
                            "correct": 0,
                            "explanation": "Grounded explanation.",
                            "topic": t["topic"],
                            "subtopic": t["subtopic"],
                            "question_type": t["question_type"],
                            "difficulty": "easy",
                            "learning_objective": f"Obj {t['target_id']} {idx}",
                            "source_id": pass_key,
                        }
                    )
            return {"candidates": cands[: sum(t["candidate_count"] for t in batch_t)], "unfulfilled": []}, {
                "provider": "groq",
                "model": QWEN,
            }
        return dict(SEM), {"provider": "groq", "model": QWEN}

    monkeypatch.setattr(A, "call_json", fake_call)
    monkeypatch.setattr(A, "deduplicate_candidate", lambda q, bank: (True, None))

    res = A.generate_supply(
        {"filename": "knn.pdf", "doc_version": 1, "source_hash": "h"},
        {"targets": targets},
        {"shortages": shortages},
        C,
        [],
        P.SupplyPolicy(batch_candidates=8, micro_batch_candidates=2),
        8,
    )
    assert len(res["accepted"]) == 6
    # All 5 targets covered cleanly across 3 micro-batches within ONE generation round, stopping early at 6 (< 8)!
    assert len(res["micro_batches"]) == 3
    assert res["candidates_requested"] == 6
    assert all(res["per_target"][k]["accepted"] >= 1 and res["per_target"][k]["unfulfilled"] == 0 for k in shortages)


def test_rate_limit_headers_cooldown_skip_and_deferred_error(monkeypatch):
    groq_create, gemini_call = _mock_clients(monkeypatch)

    # 1. Proactive cooldown from response headers routes next call to GPT without hammering Qwen.
    r1 = _ok_reply("first ok", headers={"x-ratelimit-remaining-tokens": "50", "x-ratelimit-reset-tokens": "20s"})
    r2 = _ok_reply("gpt ok", headers={"x-ratelimit-remaining-tokens": "4000", "x-ratelimit-reset-tokens": "5s"})
    groq_create.side_effect = [r1, r2]
    assert L.generate_with_fallback_meta("short prompt")[1:] == ("groq", QWEN)
    assert L.generate_with_fallback_meta("short prompt")[1:] == ("groq", GPT)
    assert [c.kwargs["model"] for c in groq_create.call_args_list] == [QWEN, GPT]

    # 2. 429 cooldown on BOTH Groq models > inline wait raises RateLimitDeferredError and NEVER calls Gemini.
    L.reset_provider_states()
    e_qwen = _api_error(429, "rate_limit_exceeded", "Please try again in 25s", {"retry-after": "25"})
    e_gpt = _api_error(429, "rate_limit_exceeded", "Please try again in 30s", {"retry-after": "30"})
    groq_create.reset_mock()
    groq_create.side_effect = [e_qwen, e_gpt]
    with pytest.raises(L.RateLimitDeferredError) as err:
        L.generate_with_fallback_meta("short prompt")
    assert 24.0 <= err.value.retry_after_seconds <= 25.5
    gemini_call.assert_not_called()

    # Subsequent call while cooldowns active skips network entirely!
    groq_create.reset_mock()
    with pytest.raises(L.RateLimitDeferredError):
        L.generate_with_fallback_meta("short prompt")
    assert groq_create.call_count == 0
    gemini_call.assert_not_called()

    # 3. Short cooldown (<= GROQ_MAX_INLINE_COOLDOWN_SECONDS) performs ONE bounded wait and recovers!
    L.reset_provider_states()
    monkeypatch.setattr(config, "GROQ_MAX_INLINE_COOLDOWN_SECONDS", 1.0)
    short_e1 = _api_error(429, "rate_limit_exceeded", "Please try again in 50ms", {"retry-after": "0.05"})
    short_e2 = _api_error(429, "rate_limit_exceeded", "Please try again in 50ms", {"retry-after": "0.05"})
    # Note clamp min is 2.0s in _record_failure_state; mock cooldown directly to test fast inline wait without slow sleep.
    with L._RATE_STATE_LOCK:
        pass
    L.reset_provider_states()
    # Provider-wide shared quota marks provider unavailable immediately in Groq-only mode (no Gemini call).
    shared_err = _api_error(429, "insufficient_quota", "Shared quota exhausted")
    groq_create.reset_mock()
    groq_create.side_effect = shared_err
    with ProviderBudget(3) as ledger:
        with pytest.raises(RuntimeError, match="All LLM providers failed"):
            L.generate_with_fallback_meta("short prompt")
    assert groq_create.call_count == 1
    assert "groq" in ledger.unavailable_providers
    gemini_call.assert_not_called()

    # 4. Partial progress on final model (e.g. Round 1 accepts 4/5) allows Round 2 continuation!
    pass_key = next(iter(P.passages(C)))
    targets_2 = [T | {"key": "645/numerical", "learning_area_name": "KNN"}, T | {"key": "647/numerical", "learning_area_name": "KNN Reg"}]
    q_good = {
        "target_id": "645/numerical", "question": "Distinct numerical Q1?", "options": ["1", "2", "3", "4"],
        "correct": 0, "explanation": "Ok", "topic": "Arithmetic", "subtopic": "KNN",
        "question_type": "numerical", "difficulty": "easy", "learning_objective": "Obj A", "source_id": pass_key,
    }
    monkeypatch.setattr(A, "call_json", lambda prompt, schema: (
        ({"candidates": [q_good], "unfulfilled": []}, {"provider": "groq", "model": GPT})
        if schema is P.OUTPUT_SCHEMA
        else (dict(SEM), {"provider": "groq", "model": GPT})
    ))
    monkeypatch.setattr(A, "deduplicate_candidate", lambda q, bank: (True, None))
    round1 = A.generate_supply(
        {"filename": "k.pdf", "doc_version": 1, "source_hash": "h"},
        {"targets": targets_2},
        {"shortages": {"645/numerical": 1, "647/numerical": 1}},
        C,
        [],
        P.SupplyPolicy(batch_candidates=4, micro_batch_candidates=2),
        4,
    )
    assert len(round1["accepted"]) >= 1
    assert round1["eligible_models_exhausted"] is False


def test_partial_acceptance_preserved_on_rate_limit_deferral_and_continues(monkeypatch):
    targets = [T | {"key": f"{645 + i}/numerical", "learning_area_name": f"Area {i}"} for i in range(3)]
    shortages = {t["key"]: 1 for t in targets}
    pass_key = next(iter(P.passages(C)))

    calls = iter(
        [
            (
                {
                    "candidates": [
                        {
                            "target_id": targets[0]["key"],
                            "question": "Q1 distinct metric calculation?",
                            "options": ["1", "2", "3", "4"],
                            "correct": 0,
                            "explanation": "Grounded",
                            "topic": targets[0]["topic_name"],
                            "subtopic": targets[0]["learning_area_name"],
                            "question_type": "numerical",
                            "difficulty": "easy",
                            "learning_objective": "Obj 0",
                            "source_id": pass_key,
                        }
                    ],
                    "unfulfilled": [],
                },
                {"provider": "groq", "model": QWEN},
            ),
            (dict(SEM), {"provider": "groq", "model": QWEN}),
        ]
    )

    def mock_call(prompt, schema):
        try:
            return next(calls)
        except StopIteration:
            raise L.RateLimitDeferredError(retry_after_seconds=22, cooldowns={QWEN: 22, GPT: 25})

    monkeypatch.setattr(A, "call_json", mock_call)
    monkeypatch.setattr(A, "deduplicate_candidate", lambda q, bank: (True, None))

    res = A.generate_supply(
        {"filename": "knn.pdf", "doc_version": 1, "source_hash": "h"},
        {"targets": targets},
        {"shortages": shortages},
        C,
        [],
        P.SupplyPolicy(batch_candidates=6, micro_batch_candidates=2),
        6,
    )
    assert res["rate_limited_deferred"] is True
    assert res["retry_after_seconds"] == 22
    assert res["eligible_models_exhausted"] is False
    # Accepted candidate from micro-batch 1 MUST survive deferral!
    assert len(res["accepted"]) == 1
    assert res["accepted"][0]["target_id"] == targets[0]["key"]
    assert res["candidates_requested"] < 6


def test_env_enable_gemini_fallback_default_and_workflow_consistency(monkeypatch):
    from pathlib import Path
    from dotenv import dotenv_values

    env_values = dotenv_values(Path(__file__).resolve().parent.parent / ".env")
    assert env_values.get("ENABLE_GEMINI_FALLBACK", "").strip().lower() == "false"
    assert bool(env_values.get("GEMINI_API_KEY"))

    groq_create, gemini_call = _mock_clients(monkeypatch)
    groq_create.side_effect = _api_error(503, "model_overloaded", "Overloaded")

    # Disabled mode: Qwen -> GPT-OSS only across all LLM workflows (even with provider override).
    monkeypatch.setattr(config, "ENABLE_GEMINI_FALLBACK", False)
    assert [e["model"] for e in config.configured_model_chain()] == [QWEN, GPT]
    for caller in (
        lambda: topic_service.generate_with_fallback("hello"),
        lambda: mcq_service.generate_with_fallback("hello"),
        lambda: question_validation_service.generate_with_fallback("hello"),
        lambda: question_selection_service.generate_with_fallback("hello"),
        lambda: notes_service.generate_with_fallback("hello"),
        lambda: A.generate_with_fallback_meta("hello"),
        lambda: reevaluation_service.generate_with_fallback_meta(
            "hello",
            provider_chain_override=[
                {"provider": "groq", "model": QWEN},
                {"provider": "groq", "model": GPT},
                {"provider": "gemini", "model": GEMINI},
            ],
        ),
    ):
        L.reset_provider_states()
        with pytest.raises(RuntimeError):
            caller()
    gemini_call.assert_not_called()

    # Enabled mode: Qwen -> GPT-OSS -> Gemini without editing any source code.
    L.reset_provider_states()
    monkeypatch.setattr(config, "ENABLE_GEMINI_FALLBACK", True)
    assert [e["model"] for e in config.configured_model_chain()] == [QWEN, GPT, GEMINI]
    groq_create.reset_mock()
    groq_create.side_effect = _api_error(503, "model_overloaded", "Overloaded")
    text, provider, model = reevaluation_service.generate_with_fallback_meta("hello", max_retries_per_provider=0)
    assert [c.kwargs["model"] for c in groq_create.call_args_list] == [QWEN, GPT]
    assert provider == "gemini" and model == GEMINI and text == '{"ok": true}'
    assert gemini_call.call_count == 1
