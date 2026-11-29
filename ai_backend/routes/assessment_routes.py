"""
FastAPI endpoints for Student-Specific Diagnostic Assessments (Step 7).
"""

from __future__ import annotations

import logging

from fastapi import APIRouter, Request
from fastapi.responses import JSONResponse

from services.diagnostic_service import start_diagnostic_job

logger = logging.getLogger("studyquest.routes.assessments")

router = APIRouter(prefix="/assessments", tags=["assessments"])


@router.post("/diagnostic/prepare")
async def prepare_diagnostic_assessment(request: Request):
    """
    Accept a student diagnostic preparation request from Moodle, enqueue
    bank-first selection / shortfall generation, and return 202 + `job_id`.
    """
    try:
        data = await request.json()
    except Exception:
        data = None

    if not isinstance(data, dict):
        return JSONResponse({"status": "error", "error": "Invalid or empty JSON body"}, status_code=400)

    required_positive = ("course_id", "folder_id", "document_id", "user_id")
    for field in required_positive:
        raw_val = data.get(field)
        try:
            int_val = int(raw_val)
        except (TypeError, ValueError):
            int_val = 0
        if int_val <= 0:
            return JSONResponse(
                {"status": "error", "error": f"{field} must be a positive integer"},
                status_code=400,
            )

    job_id = start_diagnostic_job(data)
    logger.info(
        "Queued diagnostic job=%s user_id=%s course_id=%s folder_id=%s document_id=%s",
        job_id,
        data.get("user_id"),
        data.get("course_id"),
        data.get("folder_id"),
        data.get("document_id"),
    )
    return JSONResponse({"status": "accepted", "job_id": job_id}, status_code=202)
