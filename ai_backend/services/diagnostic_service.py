"""
Student-Specific Diagnostic Assessment Service (Step 7) for StudyQuest AI.

Responsibilities:
- 7B: Inspect mapped student assessment/question history without fabricating
      mastery or treating unmapped legacy quiz attempts as topic evidence.
- 7C: Select diagnostic questions reusing Step 5's quality/coverage/diversity
      scoring cleanly, preferring unexposed active questions when available,
      with no arbitrary random variation across unassessed students and no fixed quotas.
- 7D: Query persistent question bank first (zero LLM calls when >= requested_count
      suitable active questions exist); on shortfall, retrieve archived source PDF,
      extract/chunk/analyze, generate missing candidates, validate & repair via Step 4,
      deduplicate against existing bank questions + new candidates via Step 5,
      persist ALL newly retained unique questions via Step 6 `persist_question_bank()`,
      select up to `requested_count`, report any shortfall explicitly, and publish the
      student's native Moodle quiz via `assessment_api.php` (never creating empty quizzes).
"""

from __future__ import annotations

import base64
import copy
import logging
import math
import threading
import uuid
from typing import Any, Callable

import numpy as np

from config import (
    DEDUP_SIMILARITY_THRESHOLD,
    DEFAULT_CANDIDATE_MULTIPLIER,
    DEFAULT_DIAGNOSTIC_COUNT,
    MAX_REGENERATION_ATTEMPTS,
    MAX_REPAIR_ATTEMPTS,
    MOODLE_URL,
)
from services.generation_service import jobs
from services.mcq_service import generate_mcqs
from services.moodle_service import _token_session, get_admin_token, invalidate_token
from services.pdf_service import chunk_pages, extract_pages
from services.question_bank_service import (
    compute_pdf_sha256,
    compute_question_fingerprint,
    get_document_from_bank,
    persist_question_bank,
    query_question_bank,
)
from services.question_selection_service import (
    SelectionPipelineResult,
    _confirm_semantic_duplicate,
    compute_question_embeddings,
    cosine_similarity,
    deduplicate_questions,
    normalize_question_text,
    select_questions,
)
from services.question_validation_service import validate_and_refine_mcqs
from services.topic_service import analyze_and_normalize_chunks

logger = logging.getLogger("studyquest.diagnostic")


# ---------------------------------------------------------------------------
# Authenticated Moodle PHP Assessment HTTP Client
# ---------------------------------------------------------------------------

def _call_assessment_api(
    action: str,
    payload: dict[str, Any],
    token: str | None = None,
    timeout: int = 60,
) -> dict[str, Any]:
    """POST a request to Moodle `local/studyquestai/assessment_api.php`."""
    url = f"{MOODLE_URL.rstrip('/')}/local/studyquestai/assessment_api.php"
    used_default_admin = token is None
    auth_token = token if token is not None else get_admin_token()

    body = {**payload, "action": action, "token": auth_token}
    resp = _token_session.post(url, json=body, timeout=timeout)

    if resp.status_code == 401 and used_default_admin:
        invalidate_token()
        body["token"] = get_admin_token()
        resp = _token_session.post(url, json=body, timeout=timeout)

    try:
        data = resp.json()
    except ValueError:
        resp.raise_for_status()
        raise RuntimeError(f"Moodle assessment API returned non-JSON: {resp.text[:300]}")

    if resp.status_code >= 400 or (isinstance(data, dict) and data.get("status") != "ok"):
        err = data.get("error") if isinstance(data, dict) else resp.text[:300]
        raise RuntimeError(f"Moodle assessment [{action}] error (HTTP {resp.status_code}): {err}")

    return data


def get_student_assessment_history(
    course_id: int,
    user_id: int,
    document_id: int | None = None,
    token: str | None = None,
) -> dict[str, Any]:
    """Retrieve student mapped assessment history and topic exposure for a course."""
    payload: dict[str, Any] = {
        "course_id": int(course_id),
        "user_id": int(user_id),
    }
    if document_id is not None and int(document_id) > 0:
        payload["document_id"] = int(document_id)
    return _call_assessment_api("history", payload, token=token)


def publish_student_diagnostic_quiz(
    payload: dict[str, Any],
    token: str | None = None,
) -> dict[str, Any]:
    """Create or reuse student's diagnostic Moodle quiz and persist question assignments."""
    return _call_assessment_api("publish_quiz", payload, token=token, timeout=90)


def mark_assessment_failed(
    assessment_id: int,
    course_id: int,
    error_message: str,
    token: str | None = None,
) -> dict[str, Any]:
    """Record diagnostic preparation failure in Moodle so UI never stays stuck preparing."""
    return _call_assessment_api(
        "mark_failed",
        {
            "assessment_id": int(assessment_id),
            "course_id": int(course_id),
            "error_message": str(error_message)[:1000],
        },
        token=token,
    )


# ---------------------------------------------------------------------------
# Step 7B — Student Assessment History Classification
# ---------------------------------------------------------------------------

def _to_int_list(values: Any) -> list[int]:
    out: list[int] = []
    seen: set[int] = set()
    for v in values or []:
        try:
            iv = int(v)
        except (TypeError, ValueError):
            continue
        if iv > 0 and iv not in seen:
            seen.add(iv)
            out.append(iv)
    return sorted(out)


def _learning_area_keys(values: Any) -> list[str]:
    """Normalize exact canonical topic:subtopic pairs (0 = no subtopic)."""
    keys: set[str] = set()
    for value in values or []:
        if not isinstance(value, str):
            continue
        parts = value.split(":")
        if len(parts) != 2:
            continue
        try:
            topic, subtopic = map(int, parts)
        except ValueError:
            continue
        if topic > 0 and subtopic >= 0:
            keys.add(f"{topic}:{subtopic}")
    return sorted(keys)


def classify_student_history(history_data: dict[str, Any] | None) -> dict[str, Any]:
    """Classify using completed, graded mapped history, never assignment/exposure.

    Match exact canonical topic:subtopic pairs rather than broad parent topics.
    Exposure remains available for avoiding repeated questions. Missing new
    evidence fields (e.g. an old API) do not imply prior assessed knowledge.
    """
    raw = history_data if isinstance(history_data, dict) else {}
    prior_assessments_count = int(raw.get("prior_assessments_count") or 0)
    completed_count = max(0, int(raw.get("completed_mapped_attempt_count") or 0))
    graded_count = max(0, int(raw.get("graded_mapped_attempt_count") or 0))
    assigned_qids = _to_int_list(raw.get("assigned_question_ids"))
    exposed_qids = _to_int_list(raw.get("exposed_question_ids"))
    assessed_qids = _to_int_list(raw.get("assessed_question_ids")) if graded_count else []
    assessed_areas = _learning_area_keys(raw.get("assessed_learning_areas")) if graded_count else []
    target_areas = _learning_area_keys(raw.get("target_learning_areas"))
    assessed_topic_ids = _to_int_list([key.split(":")[0] for key in assessed_areas])
    assessed_subtopic_ids = _to_int_list([key.split(":")[1] for key in assessed_areas])
    target_topic_ids = _to_int_list(raw.get("target_topic_ids"))
    target_topic_ids = sorted(set(target_topic_ids) | {int(key.split(":")[0]) for key in target_areas})
    target_subtopic_ids = _to_int_list([key.split(":")[1] for key in target_areas])
    unmapped_legacy_count = int(raw.get("unmapped_legacy_attempt_count") or 0)

    overlap_areas = sorted(set(assessed_areas) & set(target_areas))
    unassessed_areas = sorted(set(target_areas) - set(assessed_areas))
    overlap_topic_ids = _to_int_list([key.split(":")[0] for key in overlap_areas])
    unassessed_target_topic_ids = sorted(set(target_topic_ids) - set(overlap_topic_ids))

    if graded_count == 0:
        category = "new_student"
    elif not overlap_areas:
        category = "returning_unassessed_topic"
    else:
        category = "returning_assessed_topic"

    return {
        "history_category": category,
        "prior_assessments_count": prior_assessments_count,
        "prior_mapped_question_exposures": len(exposed_qids),
        "assigned_question_ids": assigned_qids,
        "exposed_question_ids": exposed_qids,
        "assessed_question_ids": assessed_qids,
        "completed_mapped_attempt_count": completed_count,
        "graded_mapped_attempt_count": graded_count,
        "assessed_topic_ids": assessed_topic_ids,
        "assessed_subtopic_ids": assessed_subtopic_ids,
        "target_topic_ids": target_topic_ids,
        "target_subtopic_ids": target_subtopic_ids,
        "assessed_learning_areas": assessed_areas,
        "target_learning_areas": target_areas,
        "overlap_learning_areas": overlap_areas,
        "unassessed_target_learning_areas": unassessed_areas,
        "overlap_topic_ids": overlap_topic_ids,
        "unassessed_target_topic_ids": unassessed_target_topic_ids,
        "unmapped_legacy_attempt_count": unmapped_legacy_count,
        "has_unmapped_legacy_attempts": unmapped_legacy_count > 0,
    }


# ---------------------------------------------------------------------------
# Step 7C — Deterministic Diagnostic Question Selection (Reusing Step 5)
# ---------------------------------------------------------------------------

def _extract_quality_score(q: dict[str, Any]) -> float:
    raw = q.get("quality_score")
    if raw is None and isinstance(q.get("validation"), dict):
        raw = q["validation"].get("quality_score")
    try:
        val = float(raw) if raw is not None else 0.75
    except (TypeError, ValueError):
        val = 0.75
    return max(0.0, min(1.0, val))


def _deduplicate_pool_by_id(questions: list[dict[str, Any]]) -> list[dict[str, Any]]:
    seen_qids: set[int] = set()
    seen_fps: set[str] = set()
    unique_active: list[dict[str, Any]] = []
    for q in questions:
        status = str(q.get("status", "active")).lower()
        if status != "active":
            continue
        qid = q.get("question_id")
        if qid is not None:
            try:
                iqid = int(qid)
                if iqid > 0:
                    if iqid in seen_qids:
                        continue
                    seen_qids.add(iqid)
            except (TypeError, ValueError):
                pass
        fp = q.get("content_fingerprint") or compute_question_fingerprint(q)
        if fp in seen_fps:
            continue
        seen_fps.add(fp)
        unique_active.append(copy.deepcopy(q))

    # Canonical deterministic ordering ensures identical unassessed cohorts get
    # reproducible selection without arbitrary randomness.
    unique_active.sort(
        key=lambda item: (
            int(item.get("question_id") or 0) if str(item.get("question_id") or "").isdigit() else 0,
            str(item.get("content_fingerprint") or ""),
        )
    )
    return unique_active


def _select_from_subset(
    subset: list[dict[str, Any]],
    needed: int,
    embedding_fn: Callable[[list[dict[str, Any]]], np.ndarray],
) -> tuple[list[dict[str, Any]], list[dict[str, Any]], dict[str, Any]]:
    if not subset or needed <= 0:
        return [], [], {}
    if len(subset) <= needed:
        # Still run select_questions to rank and compute coverage metrics cleanly.
        embs = embedding_fn(subset)
        scores = [_extract_quality_score(q) for q in subset]
        picked, records, _, coverage = select_questions(subset, embs, scores, len(subset))
        return picked, records, coverage

    embs = embedding_fn(subset)
    scores = [_extract_quality_score(q) for q in subset]
    picked, records, _, coverage = select_questions(subset, embs, scores, needed)
    return picked, records, coverage


def select_diagnostic_questions(
    bank_questions: list[dict[str, Any]],
    target_count: int = DEFAULT_DIAGNOSTIC_COUNT,
    exposed_question_ids: set[int] | list[int] | None = None,
    embedding_fn: Callable[[list[dict[str, Any]]], np.ndarray] | None = None,
) -> dict[str, Any]:
    """
    Select up to `target_count` active diagnostic questions reusing Step 5's
    `select_questions` scoring (quality + topic/subtopic/LO coverage + diversity).

    - Never selects quarantined or retired questions (`status != 'active'`).
    - Strictly prefers unexposed questions when >= `target_count` exist.
    - Falls back to already-exposed active questions only if fewer than
      `target_count` unexposed active questions exist.
    - Deterministic across unassessed students (no arbitrary random shuffling,
      no fixed question-type or difficulty quotas).
    """
    if target_count <= 0:
        raise ValueError(f"target_count must be positive, got {target_count}")

    emb_fn = embedding_fn or compute_question_embeddings
    active_pool = _deduplicate_pool_by_id(bank_questions)
    exposed_set = {int(x) for x in (exposed_question_ids or []) if x is not None}

    unexposed = [
        q for q in active_pool
        if (q.get("question_id") is None or int(q.get("question_id")) not in exposed_set)
    ]
    exposed = [
        q for q in active_pool
        if q.get("question_id") is not None and int(q.get("question_id")) in exposed_set
    ]

    if len(unexposed) >= target_count:
        selected, records, coverage = _select_from_subset(unexposed, target_count, emb_fn)
        unexposed_picked = len(selected)
        exposed_picked = 0
    else:
        selected_unexp, rec_unexp, cov_unexp = _select_from_subset(unexposed, len(unexposed), emb_fn)
        remaining = target_count - len(selected_unexp)
        selected_exp, rec_exp, cov_exp = _select_from_subset(exposed, remaining, emb_fn)
        selected = selected_unexp + selected_exp
        records = rec_unexp + rec_exp
        coverage = cov_unexp or cov_exp
        unexposed_picked = len(selected_unexp)
        exposed_picked = len(selected_exp)

    return {
        "selected_questions": selected,
        "selection_records": records,
        "coverage": coverage,
        "requested_count": int(target_count),
        "actual_count": len(selected),
        "shortfall": max(0, int(target_count) - len(selected)),
        "active_pool_count": len(active_pool),
        "unexposed_available_count": len(unexposed),
        "unexposed_selected_count": unexposed_picked,
        "exposed_fallback_count": exposed_picked,
    }


# ---------------------------------------------------------------------------
# Step 7D — Bank-First Preparation & Cross-Bank Deduplication
# ---------------------------------------------------------------------------

def _filter_new_candidates_against_bank(
    new_candidates: list[dict[str, Any]],
    existing_bank_questions: list[dict[str, Any]],
    validation_decisions: list[dict[str, Any]],
    similarity_threshold: float = DEDUP_SIMILARITY_THRESHOLD,
    embedding_fn: Callable[[list[dict[str, Any]]], np.ndarray] | None = None,
    dedup_embedding_fn: Callable[[list[str]], np.ndarray] | None = None,
) -> tuple[list[dict[str, Any]], list[dict[str, Any]]]:
    """
    Remove new validated candidates that duplicate existing questions already
    stored in the persistent bank, then deduplicate surviving new candidates
    among themselves using Step 5 `deduplicate_questions()`.
    """
    if not new_candidates:
        return [], []

    emb_fn = embedding_fn or compute_question_embeddings
    existing_fps = {compute_question_fingerprint(q) for q in existing_bank_questions}
    existing_stems = {
        normalize_question_text(q.get("question", ""))
        for q in existing_bank_questions
        if q.get("question")
    }

    non_exact: list[dict[str, Any]] = []
    removed_vs_bank: list[dict[str, Any]] = []

    for cand in new_candidates:
        fp = compute_question_fingerprint(cand)
        stem = normalize_question_text(cand.get("question", ""))
        if fp in existing_fps or (stem and stem in existing_stems):
            removed_vs_bank.append({
                "question": cand.get("question", ""),
                "match_type": "exact_bank_duplicate",
            })
            continue
        non_exact.append(cand)

    surviving_after_bank: list[dict[str, Any]] = []
    if non_exact and existing_bank_questions:
        combined_embs = emb_fn(existing_bank_questions + non_exact)
        n_bank = len(existing_bank_questions)
        bank_embs = combined_embs[:n_bank]
        cand_embs = combined_embs[n_bank:]
        for idx, cand in enumerate(non_exact):
            best_sim = -1.0
            best_bank_q: dict[str, Any] | None = None
            for b_idx, bank_q in enumerate(existing_bank_questions):
                sim = cosine_similarity(cand_embs[idx], bank_embs[b_idx])
                if sim > best_sim:
                    best_sim = sim
                    best_bank_q = bank_q

            is_dup = False
            if best_bank_q is not None and best_sim >= similarity_threshold:
                same_type = (
                    str(cand.get("question_type", "")).lower()
                    == str(best_bank_q.get("question_type", "")).lower()
                )
                if same_type or best_sim >= 0.92:
                    is_dup = True
                else:
                    confirmed = _confirm_semantic_duplicate(cand, best_bank_q)
                    is_dup = bool(confirmed is True)

            if is_dup:
                removed_vs_bank.append({
                    "question": cand.get("question", ""),
                    "match_type": "semantic_bank_duplicate",
                    "similarity_score": round(best_sim, 4),
                })
            else:
                surviving_after_bank.append(cand)
    else:
        surviving_after_bank = non_exact

    if not surviving_after_bank:
        return [], removed_vs_bank

    dedup_res = deduplicate_questions(
        candidates=surviving_after_bank,
        validation_decisions=validation_decisions,
        similarity_threshold=similarity_threshold,
        embedding_fn=dedup_embedding_fn,
    )
    return dedup_res.unique_questions, removed_vs_bank


def _generate_and_persist_shortfall(
    course_id: int,
    folder_id: int,
    document_id: int,
    missing_count: int,
    existing_all_questions: list[dict[str, Any]],
    similarity_threshold: float = DEDUP_SIMILARITY_THRESHOLD,
) -> dict[str, Any]:
    """
    Step 7D shortfall path:
    1. Retrieve archived PDF bytes from Moodle (`get_document_from_bank`).
    2. Extract pages -> chunks -> analyze & normalize topics.
    3. Generate missing candidates -> Step 4 validate/repair -> deduplicate
       against existing bank + new candidates -> Step 6 persist ALL retained
       unique questions cleanly before selection.
    """
    doc_info = get_document_from_bank(
        course_id=course_id,
        document_id=document_id,
        include_content=True,
    )
    pdf_b64 = doc_info.get("pdf_base64")
    if not pdf_b64:
        raise RuntimeError(
            f"Source PDF for document_id={document_id} is not archived in Moodle; cannot generate shortfall questions."
        )

    pdf_bytes = base64.b64decode(pdf_b64)
    if not pdf_bytes:
        raise RuntimeError(f"Decoded archived PDF for document_id={document_id} is empty.")

    pages = extract_pages(pdf_bytes)
    pdf_text = "\n".join(p.text for p in pages)
    if not pdf_text.strip():
        raise RuntimeError(f"No extractable text found in archived PDF for document_id={document_id}.")

    chunks = chunk_pages(pages)
    original_analyses, analyses, topic_hierarchy = analyze_and_normalize_chunks(chunks)

    candidate_count = max(
        missing_count * 2,
        int(math.ceil(missing_count * DEFAULT_CANDIDATE_MULTIPLIER)),
    )
    raw_mcqs = generate_mcqs(
        chunks=chunks,
        analyses=analyses,
        num_questions=candidate_count,
        topic_hierarchy=topic_hierarchy,
    )

    val_result = validate_and_refine_mcqs(
        mcqs=raw_mcqs,
        chunks=chunks,
        analyses=analyses,
        target_count=missing_count,
        topic_hierarchy=topic_hierarchy,
        max_repair_attempts=MAX_REPAIR_ATTEMPTS,
        max_regeneration_attempts=MAX_REGENERATION_ATTEMPTS,
        trim_to_target=False,
    )
    validated_new = list(val_result.accepted_questions or [])
    val_report = val_result.to_report_dict() if hasattr(val_result, "to_report_dict") else {"decisions": [], "summary": {}}
    decisions = val_report.get("decisions", [])

    unique_new, removed_vs_bank = _filter_new_candidates_against_bank(
        new_candidates=validated_new,
        existing_bank_questions=existing_all_questions,
        validation_decisions=decisions,
        similarity_threshold=similarity_threshold,
    )

    if not unique_new:
        return {
            "persisted_count": 0,
            "unique_questions": [],
            "removed_vs_bank_count": len(removed_vs_bank),
        }

    # Build a synthetic SelectionPipelineResult cleanly for Step 6 persist_question_bank()
    # so EVERY newly retained unique validated question is persisted permanently!
    selected_subset = unique_new[:missing_count]
    q_scores = [_extract_quality_score(q) for q in unique_new]
    synthetic_selection = SelectionPipelineResult(
        selected_questions=selected_subset,
        shortfall=max(0, missing_count - len(selected_subset)),
        duplicate_groups=[],
        removed_duplicates=removed_vs_bank,
        selected_candidates=[],
        unselected_candidates=[],
        coverage={},
        summary={"target_count": missing_count, "selected_count": len(selected_subset)},
        unique_questions=unique_new,
        unique_source_indices=list(range(len(unique_new))),
        unique_quality_scores=q_scores,
        validation_decisions=decisions,
        unresolved_review_pairs=[],
        preserved_cross_skill_pairs=[],
    )

    content_hash = doc_info.get("content_hash") or compute_pdf_sha256(pdf_bytes)
    persist_res = persist_question_bank(
        course_id=course_id,
        folder_id=folder_id,
        filename=doc_info.get("filename") or "document.pdf",
        pdf_bytes=pdf_bytes,
        content_hash=content_hash,
        selection_result=synthetic_selection,
        validation_decisions=decisions,
        original_analyses=original_analyses,
        filesize=len(pdf_bytes),
        include_pdf_archive=False,
    )

    return {
        "persisted_count": persist_res.get("persisted_count", 0),
        "unique_questions": persist_res.get("unique_questions", []),
        "removed_vs_bank_count": len(removed_vs_bank),
    }


def run_diagnostic_preparation(job_id: str, data: dict[str, Any]) -> None:
    """
    Background worker preparing a single student's diagnostic assessment.
    Bank-first: zero LLM calls when >= `requested_count` active questions exist.
    """
    assessment_id = int(data.get("assessment_id") or 0)
    user_id = int(data.get("user_id") or 0)
    course_id = int(data.get("course_id") or 0)
    folder_id = int(data.get("folder_id") or 0)
    document_id = int(data.get("document_id") or 0)
    section_num = int(data.get("section_num") or 0)
    requested_count = int(data.get("requested_count") or DEFAULT_DIAGNOSTIC_COUNT)
    similarity_threshold = float(data.get("similarity_threshold") or DEDUP_SIMILARITY_THRESHOLD)

    try:
        jobs[job_id] = {"status": "processing", "message": "Checking student assessment history..."}

        # 1. Inspect mapped student history (Step 7B)
        raw_history = data.get("history")
        if raw_history is None:
            raw_history = get_student_assessment_history(
                course_id=course_id,
                user_id=user_id,
                document_id=document_id,
            )
        history_info = classify_student_history(raw_history)
        exposed_ids = set(history_info["exposed_question_ids"])

        # 2. Query persistent question bank for active questions in this document (Step 7D)
        jobs[job_id]["message"] = "Querying persistent question bank..."
        active_res = query_question_bank(
            course_id=course_id,
            document_id=document_id,
            status="active",
        )
        active_pool = _deduplicate_pool_by_id(active_res.get("questions") or [])
        pre_existing_active_ids = {
            int(q["question_id"])
            for q in active_pool
            if q.get("question_id") is not None
        }

        generated_count = 0
        generation_error: str | None = None

        # 3. Bank-first check: ONLY hit PDF/LLM if active pool < requested_count
        if len(active_pool) < requested_count:
            missing_count = requested_count - len(active_pool)
            jobs[job_id]["message"] = (
                f"Question bank has {len(active_pool)}/{requested_count} active questions; "
                f"generating {missing_count} additional unique questions..."
            )
            try:
                all_res = query_question_bank(
                    course_id=course_id,
                    document_id=document_id,
                    status="all",
                )
                existing_all = all_res.get("questions") or active_pool
            except Exception:
                existing_all = active_pool

            try:
                shortfall_res = _generate_and_persist_shortfall(
                    course_id=course_id,
                    folder_id=folder_id,
                    document_id=document_id,
                    missing_count=missing_count,
                    existing_all_questions=existing_all,
                    similarity_threshold=similarity_threshold,
                )
                generated_count = int(shortfall_res.get("persisted_count") or 0)

                if generated_count > 0:
                    # Re-query active pool so canonical IDs/mappings match DB; fallback merge if needed.
                    refreshed = query_question_bank(
                        course_id=course_id,
                        document_id=document_id,
                        status="active",
                    )
                    refreshed_pool = _deduplicate_pool_by_id(refreshed.get("questions") or [])
                    if len(refreshed_pool) >= len(active_pool):
                        active_pool = refreshed_pool
                    else:
                        active_pool = _deduplicate_pool_by_id(
                            active_pool + list(shortfall_res.get("unique_questions") or [])
                        )
            except Exception as gen_exc:
                logger.warning(
                    "Shortfall generation partially/fully failed for assessment=%s: %s",
                    assessment_id,
                    gen_exc,
                )
                generation_error = str(gen_exc)
                # If we still have 0 active questions total, fail cleanly;
                # if some exist in bank, continue and report explicit shortfall!
                if not active_pool:
                    raise

        # 4. Select final diagnostic questions deterministically (Step 7C)
        jobs[job_id]["message"] = "Selecting diagnostic assessment questions..."
        selection_out = select_diagnostic_questions(
            bank_questions=active_pool,
            target_count=requested_count,
            exposed_question_ids=exposed_ids,
        )
        selected = selection_out["selected_questions"]

        if not selected:
            msg = generation_error or (
                f"No active questions available in bank for document_id={document_id}; "
                "empty diagnostic quiz will not be created."
            )
            if assessment_id > 0:
                try:
                    mark_assessment_failed(assessment_id, course_id, msg)
                except Exception as mark_exc:
                    logger.warning("Could not mark assessment %s failed in Moodle: %s", assessment_id, mark_exc)
            jobs[job_id] = {
                "status": "failed",
                "message": msg,
                "error": msg,
                "result": {
                    "assessment_id": assessment_id,
                    "requested_count": requested_count,
                    "actual_count": 0,
                    "shortfall": requested_count,
                    "history": history_info,
                },
            }
            return

        actual_count = len(selected)
        shortfall = max(0, requested_count - actual_count)
        bank_reused_count = sum(
            1
            for q in selected
            if q.get("question_id") is not None and int(q["question_id"]) in pre_existing_active_ids
        )

        # 5. Publish student-specific native Moodle quiz via assessment_api.php (Step 7F)
        jobs[job_id]["message"] = "Creating personalized Moodle diagnostic quiz..."
        publish_payload = {
            "assessment_id": assessment_id,
            "user_id": user_id,
            "course_id": course_id,
            "folder_id": folder_id,
            "section_num": section_num,
            "document_id": document_id,
            "requested_count": requested_count,
            "shortfall": shortfall,
            "bank_reused_count": bank_reused_count,
            "generated_count": generated_count,
            "history_status": history_info["history_category"],
            "questions": selected,
        }
        pub_res = publish_student_diagnostic_quiz(publish_payload)

        result_payload = {
            "assessment_id": pub_res.get("assessment_id", assessment_id),
            "user_id": user_id,
            "course_id": course_id,
            "folder_id": folder_id,
            "document_id": document_id,
            "quiz_id": pub_res.get("quiz_id"),
            "quiz_cmid": pub_res.get("quiz_cmid"),
            "quiz_url": pub_res.get("quiz_url"),
            "requested_count": requested_count,
            "actual_count": actual_count,
            "shortfall": shortfall,
            "bank_reused_count": bank_reused_count,
            "generated_count": generated_count,
            "llm_calls_skipped": generated_count == 0 and len(active_pool) >= requested_count,
            "unexposed_selected_count": selection_out["unexposed_selected_count"],
            "exposed_fallback_count": selection_out["exposed_fallback_count"],
            "history": history_info,
            "warning": generation_error,
        }

        if shortfall > 0:
            jobs[job_id] = {
                "status": "completed_with_shortfall",
                "message": (
                    f"Personalized diagnostic quiz created with {actual_count} of "
                    f"{requested_count} requested questions (shortfall: {shortfall})."
                ),
                "result": result_payload,
            }
        else:
            jobs[job_id] = {
                "status": "completed",
                "message": f"Personalized diagnostic quiz ready ({actual_count} questions).",
                "result": result_payload,
            }

        logger.info(
            "Diagnostic preparation finished: job=%s user=%s doc=%s actual=%d/%d reused=%d gen=%d",
            job_id,
            user_id,
            document_id,
            actual_count,
            requested_count,
            bank_reused_count,
            generated_count,
        )

    except Exception as exc:
        logger.exception("Diagnostic preparation failed for job %s: %s", job_id, exc)
        if assessment_id > 0 and course_id > 0:
            try:
                mark_assessment_failed(assessment_id, course_id, str(exc))
            except Exception as mark_exc:
                logger.warning("Failed marking assessment %s failed: %s", assessment_id, mark_exc)
        jobs[job_id] = {
            "status": "failed",
            "message": str(exc),
            "error": str(exc),
        }


def start_diagnostic_job(data: dict[str, Any]) -> str:
    """Queue a background per-student diagnostic assessment preparation job."""
    job_id = str(uuid.uuid4())
    jobs[job_id] = {"status": "queued", "message": "Diagnostic preparation queued..."}

    thread = threading.Thread(
        target=run_diagnostic_preparation,
        args=(job_id, copy.deepcopy(data)),
        daemon=True,
    )
    thread.start()

    logger.info("Diagnostic preparation job started: %s", job_id)
    return job_id
