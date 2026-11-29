"""
Authenticated FastAPI Question Bank retrieval & lifecycle endpoints (Step 6E).

Requires an explicit caller Moodle token (`Authorization: Bearer <token>` or
`?token=` / JSON `token`) and delegates authentication + capability checks to
Moodle (`question_bank_api.php`) so student tokens never receive answer keys.
"""

from __future__ import annotations

import logging
from typing import Any

from fastapi import APIRouter, Header, Query, Request
from fastapi.responses import JSONResponse

from services.question_bank_service import (
    get_course_topics,
    query_question_bank,
    update_question_status,
)

logger = logging.getLogger("studyquest.routes.question_bank")

router = APIRouter(prefix="/question-bank", tags=["question-bank"])


def _extract_caller_token(
    authorization: str | None,
    query_token: str | None = None,
    body_data: dict[str, Any] | None = None,
) -> str | None:
    if authorization and authorization.lower().startswith("bearer "):
        tok = authorization[7:].strip()
        if tok:
            return tok
    if query_token and query_token.strip():
        return query_token.strip()
    if body_data and isinstance(body_data.get("token"), str) and body_data["token"].strip():
        return body_data["token"].strip()
    return None


def _error_response(exc: Exception) -> JSONResponse:
    msg = str(exc)
    status_code = 400
    if "401" in msg or "unauthorized" in msg.lower():
        status_code = 401
    elif "403" in msg or "forbidden" in msg.lower() or "capability" in msg.lower():
        status_code = 403
    elif "404" in msg or "not found" in msg.lower():
        status_code = 404
    return JSONResponse({"status": "error", "error": msg}, status_code=status_code)


@router.get("/questions")
async def list_questions(
    course_id: int = Query(..., gt=0),
    document_id: int | None = Query(None, gt=0),
    doc_version: int | None = Query(None, gt=0),
    topic_id: int | None = Query(None, gt=0),
    subtopic_id: int | None = Query(None, gt=0),
    question_type: str | None = Query(None),
    difficulty: str | None = Query(None),
    min_quality_score: float | None = Query(None, ge=0.0, le=1.0),
    status: str = Query("active"),
    exclude_question_ids: str | None = Query(None),
    limit: int | None = Query(None, gt=0),
    selected_only: bool = Query(False),
    token: str | None = Query(None),
    authorization: str | None = Header(None),
):
    caller_token = _extract_caller_token(authorization, query_token=token)
    if not caller_token:
        return JSONResponse(
            {"status": "error", "error": "Unauthorized: Moodle authentication token required"},
            status_code=401,
        )

    excl_ids: list[int] | None = None
    if exclude_question_ids:
        try:
            excl_ids = [int(x.strip()) for x in exclude_question_ids.split(",") if x.strip()]
        except ValueError:
            return JSONResponse(
                {"status": "error", "error": "exclude_question_ids must be comma-separated integers"},
                status_code=400,
            )

    try:
        res = query_question_bank(
            course_id=course_id,
            token=caller_token,
            document_id=document_id,
            doc_version=doc_version,
            topic_id=topic_id,
            subtopic_id=subtopic_id,
            question_type=question_type,
            difficulty=difficulty,
            min_quality_score=min_quality_score,
            status=status,
            exclude_question_ids=excl_ids,
            limit=limit,
            selected_only=selected_only,
        )
        return JSONResponse(res, status_code=200)
    except Exception as exc:
        return _error_response(exc)


@router.post("/questions/status")
async def change_question_status(
    request: Request,
    authorization: str | None = Header(None),
):
    try:
        body = await request.json()
    except Exception:
        return JSONResponse({"status": "error", "error": "Invalid JSON body"}, status_code=400)

    caller_token = _extract_caller_token(authorization, body_data=body)
    if not caller_token:
        return JSONResponse(
            {"status": "error", "error": "Unauthorized: Moodle authentication token required"},
            status_code=401,
        )

    course_id = body.get("course_id")
    question_id = body.get("question_id")
    new_status = body.get("status")
    if not course_id or not question_id or not new_status:
        return JSONResponse(
            {"status": "error", "error": "course_id, question_id, and status are required"},
            status_code=400,
        )

    try:
        res = update_question_status(
            course_id=int(course_id),
            question_id=int(question_id),
            status=str(new_status),
            token=caller_token,
        )
        return JSONResponse(res, status_code=200)
    except Exception as exc:
        return _error_response(exc)


@router.get("/topics")
async def list_course_topics(
    course_id: int = Query(..., gt=0),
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
        res = get_course_topics(course_id=course_id, token=caller_token)
        return JSONResponse(res, status_code=200)
    except Exception as exc:
        return _error_response(exc)
