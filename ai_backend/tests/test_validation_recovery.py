"""Offline regression tests for Step 12 durable validation, repair, dedup, and deferral recovery."""
from __future__ import annotations

import copy
import json
from unittest.mock import MagicMock

from groq import RateLimitError
import httpx
import numpy as np
import pytest

import config
from services import adaptive_service as A, llm_service as L
from services.adaptive_budget import BudgetExceeded, ProviderBudget
from services.adaptive_prompt_service import SupplyPolicy, passages, target_request
from tests.test_adaptive_pipeline import C, Q, SEM, T

QWEN = "qwen/qwen3.8-27b"
GPT = "openai/gpt-oss-120b"

PASSAGE_KEYS = sorted(passages(C).keys())
WIRE_Q = {
    "target_id": T["key"],
    "question": "Compute 3 + 2 using standard arithmetic.",
    "options": ["5", "4", "6", "7"],
    "correct": 0,
    "explanation": "Adding two to three gives five.",
    "topic": T["topic_name"],
    "subtopic": T["learning_area_name"],
    "question_type": "numerical",
    "difficulty": "easy",
    "learning_objective": "Add two integers",
    "source_id": PASSAGE_KEYS[0],
}
DOC = {"filename": "knn_fixture.pdf", "doc_version": 1, "source_hash": "hash-doc-204"}
PLAN = {"targets": [T]}
SEL = {"shortages": {T["key"]: 1}}


@pytest.fixture(autouse=True)
def _isolate_providers(monkeypatch):
    L.reset_provider_states()
    monkeypatch.setattr(config, "GROQ_API_KEY", "fixture-groq")
    monkeypatch.setattr(config, "GEMINI_API_KEY", "fixture-gemini")
    monkeypatch.setattr(config, "ENABLE_GEMINI_FALLBACK", False)
    monkeypatch.setattr(config, "GROQ_ONLY_MODE", True)
    gemini = MagicMock()
    monkeypatch.setattr(L, "_gemini_client", gemini)
    yield gemini
    L.reset_provider_states()


def _rate_limit_error(retry_s: str = "25", msg: str = "TPM limit reached", reset_tok: str = "25s"):
    req = httpx.Request("POST", "https://api.groq.com/openai/v1/chat/completions")
    headers = {
        "retry-after": retry_s,
        "x-ratelimit-remaining-tokens": "100",
        "x-ratelimit-reset-tokens": reset_tok,
        "x-ratelimit-remaining-requests": "990",
        "x-ratelimit-reset-requests": "120s",
    }
    resp = httpx.Response(429, request=req, headers=headers)
    return RateLimitError(msg, response=resp, body={"error": {"code": "rate_limit_exceeded", "message": msg}})


def _ok_msg(payload: dict, remaining_tok: int = 4000, reset_tok: str = "40s"):
    reply = MagicMock()
    reply.choices[0].message.content = json.dumps(payload)
    reply.headers = {
        "x-ratelimit-limit-tokens": "6000",
        "x-ratelimit-remaining-tokens": str(remaining_tok),
        "x-ratelimit-reset-tokens": reset_tok,
        "x-ratelimit-remaining-requests": "995",
        "x-ratelimit-reset-requests": "60s",
    }
    reply.usage = MagicMock(prompt_tokens=600, completion_tokens=150, total_tokens=750)
    return reply


def test_pending_needs_validation_checkpoints_canonical_source_id_and_resumes_without_regeneration(_isolate_providers, monkeypatch):
    gemini = _isolate_providers
    groq = MagicMock()
    groq.with_options.return_value = groq
    monkeypatch.setattr(L, "_groq_client", groq)
    monkeypatch.setattr(A, "deduplicate_candidate", lambda q, bank: (True, None))

    # Round 1: generation returns WIRE_Q (1 call), semantic validation hits 429 on Qwen & GPT-OSS.
    groq.chat.completions.create.side_effect = [
        _ok_msg({"candidates": [WIRE_Q], "unfulfilled": []}),
        _rate_limit_error("25"),
        _rate_limit_error("28"),
    ]
    with ProviderBudget(10) as b1:
        r1 = A.generate_supply(DOC, PLAN, SEL, C, [], SupplyPolicy(batch_candidates=2, micro_batch_candidates=2), 2)

    assert r1["rate_limited_deferred"] is True
    assert r1["accepted"] == []
    assert r1["candidates_requested"] == 2
    assert r1["candidates_returned"] == 1
    assert len(b1.attempts) == 3
    assert len(r1["pending_candidates"]) == 1
    p_item = r1["pending_candidates"][0]
    assert p_item["stage"] == "needs_validation"
    assert p_item["candidate"]["source_id"] == PASSAGE_KEYS[0]
    assert "chunk_id" not in p_item["candidate"]
    gemini.models.generate_content.assert_not_called()

    # Worker restart / cooldown expired: resume validation ONLY (remaining_candidates=0 -> 0 generation calls!).
    L.reset_provider_states()
    groq.chat.completions.create.reset_mock()
    groq.chat.completions.create.side_effect = [_ok_msg(SEM)]
    with ProviderBudget(10) as b2:
        r2 = A.generate_supply(
            DOC,
            PLAN,
            SEL,
            C,
            [],
            SupplyPolicy(batch_candidates=2, micro_batch_candidates=2),
            0,
            pending_candidates=r1["pending_candidates"],
        )

    assert r2["candidates_requested"] == 0
    assert r2["candidates_returned"] == 0
    assert r2["accepted_pending_count"] == 1
    assert len(r2["accepted"]) == 1
    assert r2["pending_candidates"] == []
    assert r2["pending_summary"] == {
        "input": 1,
        "accepted": 1,
        "rejected": 0,
        "withheld": 0,
        "skipped": 0,
        "by_target": {T["key"]: {"accepted": 1, "rejected": 0, "withheld": 0, "skipped": 0}},
    }
    assert len(b2.attempts) == 1  # Only semantic validation executed; no regeneration!
    gemini.models.generate_content.assert_not_called()


def test_interrupted_repair_and_revalidation_and_dedup_resume_from_exact_stage(monkeypatch):
    monkeypatch.setattr(A, "local_embeddings", lambda qs: np.ones((len(qs), 2)) / (2 ** 0.5))

    # Stage progression trace:
    # Step A (gen dispatch): gen returns WIRE_Q -> initial validation needs repair -> repair hits 429 deferral.
    sem_repair = dict(SEM, decision="repair", solved_answer_index=1, answer_matches_generated=False, reasons=["Fix key"])
    calls_a = iter([
        ({"candidates": [WIRE_Q], "unfulfilled": []}, {"provider": "groq", "model": QWEN}),
        (sem_repair, {"provider": "groq", "model": QWEN}),
    ])

    def call_a(prompt, schema):
        try:
            return next(calls_a)
        except StopIteration:
            raise L.RateLimitDeferredError(20, {QWEN: 20, GPT: 20}, "cooldown")

    monkeypatch.setattr(A, "call_json", call_a)
    r_a = A.generate_supply(DOC, PLAN, SEL, C, [], SupplyPolicy(batch_candidates=2, micro_batch_candidates=2), 2)
    assert r_a["rate_limited_deferred"] is True
    assert len(r_a["pending_candidates"]) == 1
    assert r_a["pending_candidates"][0]["stage"] == "needs_repair"
    assert r_a["pending_candidates"][0]["sem_result"]["solved_answer_index"] == 1

    # Step B (repair dispatch): resumes straight at repair (1 repair prompt) -> produces `fixed` -> post-repair validation hits 429!
    fixed_q = copy.deepcopy(Q)
    fixed_q["question"] = "Fixed arithmetic: what equals 3 + 2?"
    prompts_b = []

    def call_b(prompt, schema):
        prompts_b.append(prompt)
        if len(prompts_b) == 1:
            assert "Repair this MCQ" in prompt  # Must NOT re-run initial semantic validation!
            return fixed_q, {"provider": "groq", "model": GPT}
        assert "Fixed arithmetic" in prompt
        raise L.RateLimitDeferredError(18, {QWEN: 18, GPT: 18}, "cooldown")

    monkeypatch.setattr(A, "call_json", call_b)
    r_b = A.generate_supply(
        DOC, PLAN, SEL, C, [], SupplyPolicy(), 0, pending_candidates=r_a["pending_candidates"]
    )
    assert r_b["rate_limited_deferred"] is True
    assert r_b["pending_candidates"][0]["stage"] == "needs_revalidation"
    assert r_b["pending_candidates"][0]["repair_attempts"] == 1
    assert r_b["pending_candidates"][0]["candidate"]["question"] == fixed_q["question"]

    # Step C (revalidation dispatch): resumes straight at re-validation -> passes -> enters dedup -> semantic dup check hits 429!
    seen_c = []

    def call_c(prompt, schema):
        seen_c.append(prompt)
        return dict(SEM), {"provider": "groq", "model": GPT}

    monkeypatch.setattr(A, "call_json", call_c)
    monkeypatch.setattr(
        A.selection,
        "_confirm_semantic_duplicate",
        lambda q, old: (_ for _ in ()).throw(L.RateLimitDeferredError(16, {QWEN: 16, GPT: 16}, "cooldown")),
    )
    r_c = A.generate_supply(
        DOC, PLAN, SEL, C, [Q], SupplyPolicy(), 0, pending_candidates=r_b["pending_candidates"]
    )
    assert len(seen_c) == 1 and "Fixed arithmetic" in seen_c[0]
    assert r_c["rate_limited_deferred"] is True
    assert r_c["pending_candidates"][0]["stage"] == "needs_dedup"
    assert r_c["pending_candidates"][0]["candidate"]["validation"]["repair_attempts"] == 1
    assert r_c["pending_candidates"][0]["candidate"]["validation"]["repair_history"]

    # Step D (dedup dispatch): resumes straight at dedup with ZERO LLM validation/repair calls!
    monkeypatch.setattr(A, "call_json", lambda *a: (_ for _ in ()).throw(AssertionError("No validation call expected")))
    dup_calls = []

    def confirm_ok(q, old):
        dup_calls.append(q["question"])
        return False

    monkeypatch.setattr(A.selection, "_confirm_semantic_duplicate", confirm_ok)
    r_d = A.generate_supply(
        DOC, PLAN, SEL, C, [Q], SupplyPolicy(), 0, pending_candidates=r_c["pending_candidates"]
    )
    assert dup_calls == [fixed_q["question"]]
    assert len(r_d["accepted"]) == 1
    assert r_d["accepted_pending_count"] == 1
    assert r_d["pending_candidates"] == []
    assert r_d["accepted"][0]["validation"]["repair_attempts"] == 1


def test_batch_interruption_rejects_bad_remainder_and_preserves_valid_remainder(monkeypatch):
    bad_q = copy.deepcopy(WIRE_Q) | {"source_id": "nonexistent-source"}
    valid_q2 = copy.deepcopy(WIRE_Q) | {"question": "What equals 4 + 1?"}
    two_target = T | {"key": T["key"]}

    calls = iter([
        ({"candidates": [WIRE_Q, bad_q, valid_q2], "unfulfilled": []}, {"provider": "groq", "model": QWEN}),
    ])

    def mock_call(prompt, schema):
        try:
            return next(calls)
        except StopIteration:
            raise L.RateLimitDeferredError(15, {QWEN: 15, GPT: 15}, "cooldown")

    monkeypatch.setattr(A, "call_json", mock_call)
    res = A.generate_supply(
        DOC,
        PLAN,
        {"shortages": {T["key"]: 2}},
        C,
        [],
        SupplyPolicy(batch_candidates=3, micro_batch_candidates=3),
        3,
    )
    assert res["rate_limited_deferred"] is True
    assert [p["candidate"]["question"] for p in res["pending_candidates"]] == [
        WIRE_Q["question"],
        valid_q2["question"],
    ]
    assert res["per_target"][T["key"]]["rejected"] == 1
    assert res["per_target"][T["key"]]["withheld"] == 2
    assert res["per_target"][T["key"]]["returned"] == 3


def test_rejected_pending_never_accepted_and_bounded_transient_unavailability(monkeypatch):
    monkeypatch.setattr(A, "local_embeddings", lambda qs: np.ones((len(qs), 2)) / (2 ** 0.5))
    # First transient validation outage checkpoints once (attempt_count=1).
    seq = iter([
        ({"candidates": [WIRE_Q], "unfulfilled": []}, {"provider": "groq", "model": QWEN}),
    ])

    def first_call(prompt, schema):
        try:
            return next(seq)
        except StopIteration:
            raise RuntimeError("Transient outage")

    monkeypatch.setattr(A, "call_json", first_call)
    r1 = A.generate_supply(DOC, PLAN, SEL, C, [], SupplyPolicy(batch_candidates=2, micro_batch_candidates=2), 2)
    assert len(r1["pending_candidates"]) == 1
    assert r1["pending_candidates"][0]["attempt_count"] == 1

    # Second consecutive non-cooldown outage drops candidate permanently as validation_unrecoverable.
    monkeypatch.setattr(A, "call_json", lambda *a: (_ for _ in ()).throw(RuntimeError("Still down")))
    r2 = A.generate_supply(
        DOC, PLAN, SEL, C, [], SupplyPolicy(), 0, pending_candidates=r1["pending_candidates"]
    )
    assert r2["accepted"] == []
    assert r2["pending_candidates"] == []
    assert r2["pending_summary"]["rejected"] == 1
    assert any(a.get("reason") == "validation_unrecoverable" for a in r2["audit"])


def test_daily_quota_flag_distinguished_from_temporary_cooldown(_isolate_providers, monkeypatch):
    groq = MagicMock()
    groq.with_options.return_value = groq
    monkeypatch.setattr(L, "_groq_client", groq)
    req = httpx.Request("POST", "https://api.groq.com/openai/v1/chat/completions")
    daily_resp = httpx.Response(
        429,
        request=req,
        headers={
            "x-ratelimit-remaining-requests": "0",
            "x-ratelimit-reset-requests": "12h",
            "retry-after": "3600",
        },
    )
    groq.chat.completions.create.side_effect = RateLimitError(
        "Requests per day (RPD) limit reached",
        response=daily_resp,
        body={"error": {"code": "rate_limit_exceeded", "message": "Requests per day (RPD) limit reached"}},
    )
    with pytest.raises(L.RateLimitDeferredError) as exc_info:
        L.generate_with_fallback_meta("hello")
    assert exc_info.value.daily_quota_exhausted is True
