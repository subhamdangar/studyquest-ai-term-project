"""
Persistent Student Response & Flag Service (Step 8) for StudyQuest AI.

Communicates with Moodle's authenticated `response_api.php` endpoint to retrieve
extracted student responses, flag/evidence summaries, trigger attempt extraction,
and run historical backfills while enforcing Moodle authentication, course
boundaries, student isolation, and answer-key privacy.
"""

from __future__ import annotations

import logging
from typing import Any

from config import MOODLE_URL
from services.moodle_service import _token_session, get_admin_token, invalidate_token

logger = logging.getLogger("studyquest.responses")


def _call_response_api(
    action: str,
    payload: dict[str, Any],
    token: str | None = None,
    timeout: int = 60,
) -> dict[str, Any]:
    """POST an authenticated request to Moodle `local/studyquestai/response_api.php`."""
    url = f"{MOODLE_URL.rstrip('/')}/local/studyquestai/response_api.php"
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
        raise RuntimeError(f"Moodle response API returned non-JSON: {resp.text[:300]}")

    if resp.status_code >= 400 or (isinstance(data, dict) and data.get("status") != "ok"):
        err = data.get("error") if isinstance(data, dict) else resp.text[:300]
        raise RuntimeError(f"Moodle response [{action}] error (HTTP {resp.status_code}): {err}")

    return data


def _build_query_payload(
    course_id: int,
    user_id: int | None = None,
    assessment_id: int | None = None,
    folder_id: int | None = None,
    document_id: int | None = None,
    doc_version: int | None = None,
    quiz_id: int | None = None,
    quiz_attempt_id: int | None = None,
    topic_id: int | None = None,
    subtopic_id: int | None = None,
    question_type: str | None = None,
    difficulty: str | None = None,
    question_id: int | None = None,
    qversion_id: int | None = None,
    flagged: bool | None = None,
    evidence_status: str | None = None,
    response_outcome: str | None = None,
    limit: int | None = None,
    offset: int | None = None,
) -> dict[str, Any]:
    payload: dict[str, Any] = {"course_id": int(course_id)}
    int_opt = {
        "user_id": user_id,
        "assessment_id": assessment_id,
        "folder_id": folder_id,
        "document_id": document_id,
        "doc_version": doc_version,
        "quiz_id": quiz_id,
        "quiz_attempt_id": quiz_attempt_id,
        "topic_id": topic_id,
        "subtopic_id": subtopic_id,
        "question_id": question_id,
        "qversion_id": qversion_id,
        "limit": limit,
        "offset": offset,
    }
    for k, v in int_opt.items():
        if v is not None:
            payload[k] = int(v)

    if question_type:
        payload["question_type"] = question_type
    if difficulty:
        payload["difficulty"] = difficulty
    if flagged is not None:
        payload["flagged"] = bool(flagged)
    if evidence_status:
        payload["evidence_status"] = evidence_status
    if response_outcome:
        payload["response_outcome"] = response_outcome
    return payload


def query_student_responses(
    course_id: int,
    token: str | None = None,
    user_id: int | None = None,
    assessment_id: int | None = None,
    folder_id: int | None = None,
    document_id: int | None = None,
    doc_version: int | None = None,
    quiz_id: int | None = None,
    quiz_attempt_id: int | None = None,
    topic_id: int | None = None,
    subtopic_id: int | None = None,
    question_type: str | None = None,
    difficulty: str | None = None,
    question_id: int | None = None,
    qversion_id: int | None = None,
    flagged: bool | None = None,
    evidence_status: str | None = None,
    response_outcome: str | None = None,
    limit: int | None = None,
    offset: int | None = None,
) -> dict[str, Any]:
    """Retrieve extracted persistent student responses using Moodle authorization."""
    payload = _build_query_payload(
        course_id=course_id,
        user_id=user_id,
        assessment_id=assessment_id,
        folder_id=folder_id,
        document_id=document_id,
        doc_version=doc_version,
        quiz_id=quiz_id,
        quiz_attempt_id=quiz_attempt_id,
        topic_id=topic_id,
        subtopic_id=subtopic_id,
        question_type=question_type,
        difficulty=difficulty,
        question_id=question_id,
        qversion_id=qversion_id,
        flagged=flagged,
        evidence_status=evidence_status,
        response_outcome=response_outcome,
        limit=limit,
        offset=offset,
    )
    return _call_response_api("list", payload, token=token)


def get_student_response_summary(
    course_id: int,
    token: str | None = None,
    user_id: int | None = None,
    assessment_id: int | None = None,
    document_id: int | None = None,
    topic_id: int | None = None,
    subtopic_id: int | None = None,
    question_type: str | None = None,
    difficulty: str | None = None,
) -> dict[str, Any]:
    """Retrieve grouped counts by evidence status, outcome, and flag state."""
    payload = _build_query_payload(
        course_id=course_id,
        user_id=user_id,
        assessment_id=assessment_id,
        document_id=document_id,
        topic_id=topic_id,
        subtopic_id=subtopic_id,
        question_type=question_type,
        difficulty=difficulty,
    )
    return _call_response_api("summary", payload, token=token)


def extract_quiz_attempt_responses(
    course_id: int,
    attempt_id: int,
    token: str | None = None,
    include_responses: bool = False,
) -> dict[str, Any]:
    """Trigger idempotent extraction or reprocessing of a completed quiz attempt."""
    return _call_response_api(
        "extract_attempt",
        {
            "course_id": int(course_id),
            "attempt_id": int(attempt_id),
            "include_responses": bool(include_responses),
        },
        token=token,
        timeout=60,
    )


def backfill_course_responses(
    course_id: int,
    token: str | None = None,
    quiz_id: int | None = None,
    assessment_id: int | None = None,
    document_id: int | None = None,
    diagnostic_only: bool = False,
    reprocess: bool = False,
) -> dict[str, Any]:
    """Backfill or reprocess completed mapped quiz attempts in a Moodle course."""
    payload: dict[str, Any] = {
        "course_id": int(course_id),
        "diagnostic_only": bool(diagnostic_only),
        "reprocess": bool(reprocess),
    }
    if quiz_id is not None:
        payload["quiz_id"] = int(quiz_id)
    if assessment_id is not None:
        payload["assessment_id"] = int(assessment_id)
    if document_id is not None:
        payload["document_id"] = int(document_id)

    return _call_response_api("backfill", payload, token=token, timeout=120)
