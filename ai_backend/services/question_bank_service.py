"""
Persistent Question Bank Service (Step 6B, 6C, 6E) for StudyQuest AI.

Communicates with Moodle's authenticated `question_bank_api.php` endpoint to
persist documents (SHA-256 + versioned PDF archive), course-specific canonical
topics & raw label aliases, immutable question versions with order-independent
content fingerprints, validation/repair history, and retrieval/filtering.
"""

from __future__ import annotations

import base64
import copy
import hashlib
import json
import logging
import re
import unicodedata
from typing import Any

from config import MOODLE_URL
from services.moodle_service import _token_session, get_admin_token, invalidate_token
from services.question_selection_service import SelectionPipelineResult, normalize_question_text
from services.topic_service import ChunkAnalysis

logger = logging.getLogger("studyquest.question_bank")

MAX_INLINE_PDF_BYTES = 15 * 1024 * 1024  # 15 MB safety cap for optional base64 archive


# ---------------------------------------------------------------------------
# Stable Identifiers: SHA-256 Document Hash & Order-Independent Fingerprint
# ---------------------------------------------------------------------------

def compute_pdf_sha256(pdf_bytes: bytes) -> str:
    """Compute SHA-256 hex digest from original PDF bytes."""
    if not isinstance(pdf_bytes, (bytes, bytearray)) or len(pdf_bytes) == 0:
        raise ValueError("pdf_bytes must be non-empty bytes")
    return hashlib.sha256(pdf_bytes).hexdigest()


def normalize_fingerprint_text(text: str) -> str:
    """
    Deterministic NFC + whitespace collapse + lowercase normalization.
    Matches PHP `question_bank_service::normalize_text()` identically.
    """
    cleaned = unicodedata.normalize("NFC", str(text))
    cleaned = re.sub(r"\s+", " ", cleaned).strip()
    return cleaned.lower()


def compute_question_fingerprint(mcq: dict[str, Any]) -> str:
    """
    Compute order-independent SHA-256 content fingerprint from question stem,
    sorted normalized options, and normalized correct answer text.
    """
    question_text = str(mcq.get("question", ""))
    options = mcq.get("options") or []
    correct_idx = mcq.get("correct")

    norm_q = normalize_fingerprint_text(question_text)
    norm_opts = [normalize_fingerprint_text(str(opt)) for opt in options]
    if isinstance(correct_idx, int) and not isinstance(correct_idx, bool) and 0 <= correct_idx < len(options):
        correct_text = normalize_fingerprint_text(str(options[correct_idx]))
    else:
        correct_text = ""

    sorted_opts = sorted(norm_opts)
    canonical = json.dumps(
        [norm_q, sorted_opts, correct_text],
        ensure_ascii=False,
        separators=(",", ":"),
    )
    return hashlib.sha256(canonical.encode("utf-8")).hexdigest()


# ---------------------------------------------------------------------------
# Metadata Alignment Helpers (In-Memory Only)
# ---------------------------------------------------------------------------

def _build_validation_lookup(
    validation_decisions: list[dict[str, Any]] | None,
) -> dict[tuple[Any, str], dict[str, Any]]:
    """
    Map (chunk_id, normalized_question) -> latest validation decision dict.
    Using the latest matching record ensures repaired questions link to their
    post-repair validation result rather than initial failure.
    """
    lookup: dict[tuple[Any, str], dict[str, Any]] = {}
    if not validation_decisions:
        return lookup

    for dec in validation_decisions:
        if not isinstance(dec, dict):
            continue
        status = dec.get("final_status")
        if status not in ("accepted", "repaired", "accept", "repair"):
            continue
        q_norm = normalize_question_text(str(dec.get("question", "")))
        chunk_key = dec.get("chunk_id")
        lookup[(chunk_key, q_norm)] = dec
        lookup[(None, q_norm)] = dec
    return lookup


def _extract_validation_record(
    mcq: dict[str, Any],
    quality_score: float | None,
    val_lookup: dict[tuple[Any, str], dict[str, Any]],
) -> dict[str, Any]:
    """Build persistence-ready validation metadata dict for one question."""
    q_norm = normalize_question_text(str(mcq.get("question", "")))
    dec = val_lookup.get((mcq.get("chunk_id"), q_norm)) or val_lookup.get((None, q_norm))

    if not dec:
        return {
            "decision": "accepted",
            "reasoning": "",
            "solved_index": mcq.get("correct"),
            "quality_score": round(float(quality_score), 2) if quality_score is not None else None,
            "repair_attempts": 0,
            "issues": [],
            "repair_history": [],
        }

    sem = dec.get("semantic_evaluation") or {}
    qscore = sem.get("quality_score")
    if qscore is None:
        qscore = quality_score

    return {
        "decision": str(dec.get("final_status") or sem.get("decision") or "accepted"),
        "reasoning": str(sem.get("independent_reasoning") or ""),
        "solved_index": sem.get("solved_answer_index"),
        "quality_score": round(float(qscore), 2) if isinstance(qscore, (int, float)) else None,
        "repair_attempts": int(dec.get("repair_attempts", 0)),
        "issues": list(dec.get("reasons") or dec.get("rule_issues") or []),
        "repair_history": list(dec.get("repairs_applied") or []),
    }


def _build_raw_topic_lookup(
    original_analyses: list[ChunkAnalysis] | None,
) -> dict[int, tuple[str, str]]:
    """Map chunk_id -> (original un-normalized topic, original subtopic)."""
    if not original_analyses:
        return {}
    return {
        a.chunk_id: (str(a.topic or ""), str(a.subtopic or ""))
        for a in original_analyses
    }


# ---------------------------------------------------------------------------
# Authenticated Moodle PHP Question Bank HTTP Client
# ---------------------------------------------------------------------------

def _call_question_bank_api(
    action: str,
    payload: dict[str, Any],
    token: str | None = None,
    timeout: int = 60,
) -> dict[str, Any]:
    """POST a request to Moodle `local/studyquestai/question_bank_api.php`."""
    url = f"{MOODLE_URL.rstrip('/')}/local/studyquestai/question_bank_api.php"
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
        raise RuntimeError(f"Moodle question bank returned non-JSON: {resp.text[:300]}")

    if resp.status_code >= 400 or (isinstance(data, dict) and data.get("status") != "ok"):
        err = data.get("error") if isinstance(data, dict) else resp.text[:300]
        raise RuntimeError(f"Moodle question bank [{action}] error (HTTP {resp.status_code}): {err}")

    return data


# ---------------------------------------------------------------------------
# Public API: Persist Step 5 Unique Pool & Retrieve / Update Status
# ---------------------------------------------------------------------------

def persist_question_bank(
    course_id: int,
    folder_id: int,
    filename: str,
    pdf_bytes: bytes | None,
    content_hash: str,
    selection_result: SelectionPipelineResult,
    validation_decisions: list[dict[str, Any]] | None = None,
    original_analyses: list[ChunkAnalysis] | None = None,
    filesize: int | None = None,
    include_pdf_archive: bool = True,
) -> dict[str, Any]:
    """
    Persist ALL retained unique validated questions from Step 5 (selected and
    unselected alike) into Moodle's relational question bank before quiz creation.

    Attaches persisted `question_id`, `qversion_id`, `version_num`, `document_id`,
    `doc_version`, `topic_id`, `subtopic_id`, and `content_fingerprint` onto copies
    of `selected_questions` and `unique_questions` returned in the result dict.
    """
    unique_qs = list(selection_result.unique_questions or [])
    if not unique_qs:
        return {
            "status": "ok",
            "document": None,
            "persisted_count": 0,
            "unique_questions": [],
            "selected_questions": [],
        }

    # Combine Step 4 decisions + any Step 5 regeneration decisions.
    combined_decisions: list[dict[str, Any]] = []
    if validation_decisions:
        combined_decisions.extend(validation_decisions)
    if selection_result.validation_decisions:
        combined_decisions.extend(selection_result.validation_decisions)

    val_lookup = _build_validation_lookup(combined_decisions)
    raw_topic_by_chunk = _build_raw_topic_lookup(original_analyses)

    # Identify selected questions by fingerprint so exact selection flags propagate.
    selected_fps = {compute_question_fingerprint(q) for q in (selection_result.selected_questions or [])}
    q_scores = list(selection_result.unique_quality_scores or [])

    items_payload: list[dict[str, Any]] = []
    for idx, mcq in enumerate(unique_qs):
        fp = compute_question_fingerprint(mcq)
        score = q_scores[idx] if idx < len(q_scores) else None
        raw_t, raw_st = raw_topic_by_chunk.get(mcq.get("chunk_id"), (mcq.get("topic", ""), mcq.get("subtopic", "")))
        val_meta = _extract_validation_record(mcq, score, val_lookup)

        items_payload.append({
            "question": mcq.get("question", ""),
            "options": list(mcq.get("options") or []),
            "correct": mcq.get("correct", 0),
            "explanation": mcq.get("explanation", ""),
            "topic": mcq.get("topic", "General"),
            "subtopic": mcq.get("subtopic", "General"),
            "raw_topic": raw_t or mcq.get("topic", "General"),
            "raw_subtopic": raw_st or mcq.get("subtopic", "General"),
            "question_type": mcq.get("question_type", "conceptual"),
            "difficulty": mcq.get("difficulty", "medium"),
            "learning_objective": mcq.get("learning_objective", ""),
            "chunk_id": mcq.get("chunk_id"),
            "pages": list(mcq.get("pages") or []),
            "was_selected": fp in selected_fps,
            "quality_score": val_meta["quality_score"],
            "content_fingerprint": fp,
            "validation": val_meta,
        })

    size = filesize if filesize is not None else (len(pdf_bytes) if pdf_bytes else 0)
    req_payload: dict[str, Any] = {
        "course_id": int(course_id),
        "folder_id": int(folder_id),
        "filename": filename or "document.pdf",
        "content_hash": content_hash,
        "filesize": int(size),
        "questions": items_payload,
    }
    if include_pdf_archive and pdf_bytes and len(pdf_bytes) <= MAX_INLINE_PDF_BYTES:
        req_payload["pdf_base64"] = base64.b64encode(pdf_bytes).decode("ascii")

    api_res = _call_question_bank_api("persist_batch", req_payload, timeout=90)
    doc_info = api_res.get("document") or {}
    persisted_rows = api_res.get("questions") or []

    by_fp = {row.get("content_fingerprint"): row for row in persisted_rows if isinstance(row, dict)}
    by_idx = {row.get("input_index"): row for row in persisted_rows if isinstance(row, dict)}

    enriched_unique: list[dict[str, Any]] = []
    for idx, mcq in enumerate(unique_qs):
        copy_q = copy.deepcopy(mcq)
        fp = compute_question_fingerprint(copy_q)
        meta = by_idx.get(idx) or by_fp.get(fp)
        if meta:
            copy_q["question_id"] = meta.get("question_id")
            copy_q["qversion_id"] = meta.get("qversion_id")
            copy_q["version_num"] = meta.get("version_num")
            copy_q["document_id"] = meta.get("document_id")
            copy_q["doc_version"] = meta.get("doc_version")
            copy_q["topic_id"] = meta.get("topic_id")
            copy_q["subtopic_id"] = meta.get("subtopic_id")
            copy_q["content_fingerprint"] = meta.get("content_fingerprint", fp)
        enriched_unique.append(copy_q)

    enriched_by_fp = {compute_question_fingerprint(q): q for q in enriched_unique}
    enriched_selected: list[dict[str, Any]] = []
    for sel_q in (selection_result.selected_questions or []):
        fp = compute_question_fingerprint(sel_q)
        match = enriched_by_fp.get(fp)
        if match:
            enriched_selected.append(copy.deepcopy(match))
        else:
            enriched_selected.append(copy.deepcopy(sel_q))

    logger.info(
        "Persisted %d unique questions (%d selected) to Moodle Question Bank for doc=%s (v%s)",
        len(enriched_unique),
        len(enriched_selected),
        doc_info.get("document_id"),
        doc_info.get("doc_version"),
    )

    return {
        "status": "ok",
        "document": doc_info,
        "counts": api_res.get("counts") or {},
        "persisted_count": len(enriched_unique),
        "unique_questions": enriched_unique,
        "selected_questions": enriched_selected,
    }


def query_question_bank(
    course_id: int,
    token: str | None = None,
    document_id: int | None = None,
    doc_version: int | None = None,
    topic_id: int | None = None,
    subtopic_id: int | None = None,
    question_type: str | None = None,
    difficulty: str | None = None,
    min_quality_score: float | None = None,
    status: str = "active",
    exclude_question_ids: list[int] | None = None,
    limit: int | None = None,
    selected_only: bool = False,
) -> dict[str, Any]:
    """Query persistent question bank with explicit Moodle caller token."""
    payload: dict[str, Any] = {
        "course_id": int(course_id),
        "status": status,
    }
    if document_id is not None:
        payload["document_id"] = int(document_id)
    if doc_version is not None:
        payload["doc_version"] = int(doc_version)
    if topic_id is not None:
        payload["topic_id"] = int(topic_id)
    if subtopic_id is not None:
        payload["subtopic_id"] = int(subtopic_id)
    if question_type:
        payload["question_type"] = question_type
    if difficulty:
        payload["difficulty"] = difficulty
    if min_quality_score is not None:
        payload["min_quality_score"] = float(min_quality_score)
    if exclude_question_ids:
        payload["exclude_question_ids"] = [int(x) for x in exclude_question_ids]
    if limit is not None:
        payload["limit"] = int(limit)
    if selected_only:
        payload["selected_only"] = True

    return _call_question_bank_api("query", payload, token=token)


def update_question_status(
    course_id: int,
    question_id: int,
    status: str,
    token: str,
) -> dict[str, Any]:
    """Update question lifecycle status (active, quarantined, retired)."""
    return _call_question_bank_api(
        "update_status",
        {
            "course_id": int(course_id),
            "question_id": int(question_id),
            "status": status,
        },
        token=token,
    )


def get_course_topics(course_id: int, token: str | None = None) -> dict[str, Any]:
    """Retrieve canonical course topics and alias mappings."""
    return _call_question_bank_api("topics", {"course_id": int(course_id)}, token=token)


def get_document_from_bank(
    course_id: int,
    document_id: int,
    include_content: bool = True,
    token: str | None = None,
) -> dict[str, Any]:
    """Retrieve archived source PDF metadata and optional base64 bytes from Moodle."""
    return _call_question_bank_api(
        "get_document",
        {
            "course_id": int(course_id),
            "document_id": int(document_id),
            "include_content": bool(include_content),
        },
        token=token,
        timeout=90,
    )
