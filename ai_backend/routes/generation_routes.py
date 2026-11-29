"""
API endpoints for the StudyQuest AI backend (FastAPI).
"""

import logging
from fastapi import APIRouter, Request
from fastapi.responses import JSONResponse

from config import GEMINI_MODEL
from services.moodle_service import get_admin_token
from services.generation_service import jobs, start_generation_job

logger = logging.getLogger("studyquest.routes")

router = APIRouter()


@router.get("/")
async def root():
    return {"status": "ok", "service": "StudyQuest AI Backend"}


@router.get("/health")
async def health():
    moodle_status = "ok"
    try:
        get_admin_token()
    except Exception as e:
        moodle_status = str(e)
    return {"status": "ok", "model": GEMINI_MODEL, "moodle_auth": moodle_status}


@router.post("/generate")
async def generate(request: Request):
    """
    Accept a generation request, spin up a background job, return 202.

    Accepts the raw JSON body directly (matching the original Flask behaviour
    where get_json(force=True, silent=True) was used) so the Moodle plugin
    does not need to be changed.
    """
    raw = await request.body()
    logger.info("generate request received (%d bytes)", len(raw))

    try:
        data = await request.json()
    except Exception:
        data = None

    if data is None:
        return JSONResponse(
            {"error": "Invalid or empty JSON body"}, status_code=400
        )

    if not data.get("pdf_url"):
        return JSONResponse(
            {"error": "pdf_url is required"}, status_code=400
        )

    job_id = start_generation_job(data)

    return JSONResponse(
        {"status": "accepted", "job_id": job_id}, status_code=202
    )


@router.get("/status/{job_id}")
async def generation_status(job_id: str):
    job = jobs.get(job_id)

    if job is None:
        return JSONResponse(
            {"status": "not_found", "message": "Generation job not found."},
            status_code=404,
            headers={"Access-Control-Allow-Origin": "*"},
        )

    return JSONResponse(
        content=job,
        status_code=200,
        headers={"Access-Control-Allow-Origin": "*"},
    )
