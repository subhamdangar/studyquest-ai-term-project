"""
Authenticated FastAPI Student Response & Flag Endpoints (Step 8E).

Requires an explicit caller Moodle token (`Authorization: Bearer <token>`,
`?token=`, or JSON `token`) and delegates authentication, student/course
isolation, capability checks, and answer-key filtering directly to Moodle
(`response_api.php`).
"""

from __future__ import annotations

import logging

from fastapi import APIRouter, Header, Query, Request
from fastapi.responses import JSONResponse

from routes.question_bank_routes import _error_response, _extract_caller_token
from services.response_service import (
    backfill_course_responses,
    extract_quiz_attempt_responses,
    get_student_response_summary,
    query_student_responses,
)

logger = logging.getLogger("studyquest.routes.responses")

router = APIRouter(prefix="/responses", tags=["responses"])


@router.get("")
async def list_responses(
    course_id: int = Query(..., gt=0),
    user_id: int | None = Query(None, gt=0),
    assessment_id: int | None = Query(None, gt=0),
    folder_id: int | None = Query(None, gt=0),
    document_id: int | None = Query(None, gt=0),
    doc_version: int | None = Query(None, gt=0),
    quiz_id: int | None = Query(None, gt=0),
    quiz_attempt_id: int | None = Query(None, gt=0),
    topic_id: int | None = Query(None, gt=0),
    subtopic_id: int | None = Query(None, gt=0),
    question_type: str | None = Query(None),
    difficulty: str | None = Query(None),
    question_id: int | None = Query(None, gt=0),
    qversion_id: int | None = Query(None, gt=0),
    flagged: bool | None = Query(None),
    evidence_status: str | None = Query(None),
    response_outcome: str | None = Query(None),
    limit: int | None = Query(None, gt=0),
    offset: int | None = Query(None, ge=0),
    token: str | None = Query(None),
    authorization: str | None = Header(None),
):
    caller_token = _extract_caller_token(authorization, query_token=token)
    if not caller_token:
        return JSONResponse(
            {"status": "error", "error": "Unauthorized: Moodle authentication token required"},
            status_code=401,
        )

    try:
        res = query_student_responses(
            course_id=course_id,
            token=caller_token,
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
        return JSONResponse(res, status_code=200)
    except Exception as exc:
        return _error_response(exc)


@router.get("/summary")
async def response_summary(
    course_id: int = Query(..., gt=0),
    user_id: int | None = Query(None, gt=0),
    assessment_id: int | None = Query(None, gt=0),
    document_id: int | None = Query(None, gt=0),
    topic_id: int | None = Query(None, gt=0),
    subtopic_id: int | None = Query(None, gt=0),
    question_type: str | None = Query(None),
    difficulty: str | None = Query(None),
    token: str | None = Query(None),
    authorization: str | None = Header(None),
):
    caller_token = _extract_caller_token(authorization, query_token=token)
    if not caller_token:
        return JSONResponse(
            {"status": "error", "error": "Unauthorized: Moodle authentication token required"},
            status_code=401,
        )

    try:
        res = get_student_response_summary(
            course_id=course_id,
            token=caller_token,
            user_id=user_id,
            assessment_id=assessment_id,
            document_id=document_id,
            topic_id=topic_id,
            subtopic_id=subtopic_id,
            question_type=question_type,
            difficulty=difficulty,
        )
        return JSONResponse(res, status_code=200)
    except Exception as exc:
        return _error_response(exc)


@router.post("/extract")
async def extract_attempt(
    request: Request,
    authorization: str | None = Header(None),
):
    try:
        body = await request.json()
    except Exception:
        return JSONResponse({"status": "error", "error": "Invalid JSON body"}, status_code=400)

    if not isinstance(body, dict):
        return JSONResponse({"status": "error", "error": "Invalid JSON body"}, status_code=400)

    caller_token = _extract_caller_token(authorization, body_data=body)
    if not caller_token:
        return JSONResponse(
            {"status": "error", "error": "Unauthorized: Moodle authentication token required"},
            status_code=401,
        )

    course_id = body.get("course_id")
    attempt_id = body.get("attempt_id") or body.get("quiz_attempt_id")
    if not course_id or not attempt_id:
        return JSONResponse(
            {"status": "error", "error": "course_id and attempt_id are required"},
            status_code=400,
        )

    try:
        res = extract_quiz_attempt_responses(
            course_id=int(course_id),
            attempt_id=int(attempt_id),
            token=caller_token,
            include_responses=bool(body.get("include_responses", False)),
        )
        return JSONResponse(res, status_code=200)
    except Exception as exc:
        return _error_response(exc)


@router.post("/backfill")
async def backfill_responses(
    request: Request,
    authorization: str | None = Header(None),
):
    try:
        body = await request.json()
    except Exception:
        return JSONResponse({"status": "error", "error": "Invalid JSON body"}, status_code=400)

    if not isinstance(body, dict):
        return JSONResponse({"status": "error", "error": "Invalid JSON body"}, status_code=400)

    caller_token = _extract_caller_token(authorization, body_data=body)
    if not caller_token:
        return JSONResponse(
            {"status": "error", "error": "Unauthorized: Moodle authentication token required"},
            status_code=401,
        )

    course_id = body.get("course_id")
    if not course_id:
        return JSONResponse({"status": "error", "error": "course_id is required"}, status_code=400)

    try:
        res = backfill_course_responses(
            course_id=int(course_id),
            token=caller_token,
            quiz_id=int(body["quiz_id"]) if body.get("quiz_id") else None,
            assessment_id=int(body["assessment_id"]) if body.get("assessment_id") else None,
            document_id=int(body["document_id"]) if body.get("document_id") else None,
            diagnostic_only=bool(body.get("diagnostic_only", False)),
            reprocess=bool(body.get("reprocess", False)),
        )
        return JSONResponse(res, status_code=200)
    except Exception as exc:
        return _error_response(exc)
