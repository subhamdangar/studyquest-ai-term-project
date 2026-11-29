"""
Authenticated FastAPI endpoints for Source-Grounded Question Reevaluation (Step 9D + Step 9I hardening).

Enforces caller Moodle review-capability token verification (or matching configured
`X-StudyQuest-Internal-Secret`) before queuing or running LLM reevaluation, and
strictly ignores any arbitrary caller callback_url to prevent SSRF.
"""

from __future__ import annotations

import hmac
import logging
from typing import Any

from fastapi import APIRouter, Header, Query, Request
from fastapi.responses import JSONResponse

import config
from routes.question_bank_routes import _extract_caller_token
from services.generation_service import jobs
from services.moodle_service import _token_session
from services.reevaluation_service import investigate_question_review, start_reevaluation_job

logger = logging.getLogger("studyquest.routes.reevaluation")

router = APIRouter(prefix="/reevaluation", tags=["reevaluation"])


def _verify_teacher_review_caller(
    caller_token: str | None,
    course_id: int | None = None,
    internal_secret: str | None = None,
) -> tuple[bool, int, str]:
    """
    Verify caller authority for /reevaluation/* routes:
      - Constant-time shared internal secret if configured in env/config, OR
      - Valid Moodle WS token verified against Moodle `teacher_review_api.php`
        (`local/studyquestai:reviewchallenges` capability).
    """
    configured_secret = str(getattr(config, "STUDYQUESTAI_INTERNAL_SECRET", "") or "")
    if configured_secret and internal_secret:
        if hmac.compare_digest(configured_secret.encode("utf-8"), str(internal_secret).encode("utf-8")):
            return True, 200, "internal_secret"

    if not caller_token:
        return False, 401, "Unauthorized: Moodle review token required"

    if course_id is not None and int(course_id) > 0:
        url = f"{config.MOODLE_URL.rstrip('/')}/local/studyquestai/teacher_review_api.php"
        try:
            resp = _token_session.get(
                url,
                params={"action": "get_investigation_settings", "course_id": int(course_id)},
                headers={
                    "Authorization": f"Bearer {caller_token}",
                    "X-StudyQuest-Token": caller_token,
                },
                timeout=15,
            )
            if resp.status_code == 200:
                return True, 200, "moodle_token"
            if resp.status_code in (401, 403):
                try:
                    msg = str(resp.json().get("error") or resp.text[:200])
                except Exception:
                    msg = resp.text[:200]
                return False, resp.status_code, msg
            return False, 403, f"Moodle auth verification returned HTTP {resp.status_code}"
        except Exception as exc:
            return False, 503, f"Moodle auth verification error: {exc}"

    # Token validation without course_id (e.g., GET /status/{job_id}): check token against core_webservice_get_site_info.
    try:
        url = f"{config.MOODLE_URL.rstrip('/')}/webservice/rest/server.php"
        resp = _token_session.get(
            url,
            params={
                "wstoken": caller_token,
                "wsfunction": "core_webservice_get_site_info",
                "moodlewsrestformat": "json",
            },
            timeout=15,
        )
        data = resp.json() if resp.headers.get("content-type", "").startswith("application/json") else {}
        if resp.status_code == 200 and isinstance(data, dict) and not data.get("exception") and data.get("userid"):
            return True, 200, "moodle_ws"
        return False, 401, "Unauthorized: invalid Moodle authentication token"
    except Exception as exc:
        return False, 503, f"Moodle auth verification error: {exc}"


@router.post("/investigate")
async def investigate_question(
    request: Request,
    authorization: str | None = Header(None),
    x_studyquest_internal_secret: str | None = Header(None),
):
    """
    Start an asynchronous source-grounded AI reevaluation job (202 + job_id),
    or execute synchronously when `sync=true` (200 + structured verdict).
    """
    try:
        data = await request.json()
    except Exception:
        data = None

    if not isinstance(data, dict):
        return JSONResponse({"status": "error", "error": "Invalid JSON body"}, status_code=400)

    # Strictly strip any caller-supplied callback_url (callbacks always target configured MOODLE_URL).
    data.pop("callback_url", None)

    course_id = data.get("course_id")
    question = data.get("question")
    caller_token = _extract_caller_token(authorization, body_data=data)
    ok, auth_code, auth_msg = _verify_teacher_review_caller(
        caller_token=caller_token,
        course_id=int(course_id) if isinstance(course_id, int) or (isinstance(course_id, str) and course_id.isdigit()) else None,
        internal_secret=x_studyquest_internal_secret,
    )
    if not ok:
        return JSONResponse({"status": "error", "error": auth_msg}, status_code=auth_code)

    if not course_id or not isinstance(question, dict) or not question.get("question"):
        return JSONResponse(
            {"status": "error", "error": "course_id and question object are required"},
            status_code=400,
        )

    if bool(data.get("sync", False)):
        try:
            res = investigate_question_review(data)
            return JSONResponse(res, status_code=200)
        except Exception as exc:
            logger.exception("Synchronous reevaluation failed: %s", exc)
            return JSONResponse({"status": "error", "error": str(exc)}, status_code=500)

    job_id = start_reevaluation_job(data)
    logger.info(
        "Queued reevaluation job=%s course_id=%s qreview_id=%s",
        job_id,
        course_id,
        data.get("qreview_id"),
    )
    return JSONResponse({"status": "accepted", "job_id": job_id}, status_code=202)


@router.get("/status/{job_id}")
async def reevaluation_status(
    job_id: str,
    token: str | None = Query(None),
    authorization: str | None = Header(None),
    x_studyquest_internal_secret: str | None = Header(None),
):
    job = jobs.get(job_id)
    course_id = job.get("course_id") if isinstance(job, dict) else None
    caller_token = _extract_caller_token(authorization, query_token=token)
    ok, auth_code, auth_msg = _verify_teacher_review_caller(
        caller_token=caller_token,
        course_id=course_id,
        internal_secret=x_studyquest_internal_secret,
    )
    if not ok:
        return JSONResponse({"status": "error", "error": auth_msg}, status_code=auth_code)

    if job is None:
        return JSONResponse(
            {"status": "not_found", "message": "Reevaluation job not found."},
            status_code=404,
        )
    return JSONResponse(content=job, status_code=200)
