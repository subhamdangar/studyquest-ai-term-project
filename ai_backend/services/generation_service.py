"""
Overall generation workflow — orchestrates PDF download, notes, MCQs,
question quality validation, deduplication & selection, and Moodle uploads.
"""

import logging
import math
import os
import threading
import time
import urllib.parse
import uuid

from config import (
    DEDUP_SIMILARITY_THRESHOLD,
    DEFAULT_CANDIDATE_MULTIPLIER,
    DEFAULT_MCQ_COUNT,
    GEMINI_MODEL,
    MAX_REGENERATION_ATTEMPTS,
    MAX_REPAIR_ATTEMPTS,
    MAX_SELECTION_REGENERATION_ATTEMPTS,
)
from services.pdf_service import extract_pages, chunk_pages, extract_pdf_text
from services.topic_service import analyze_and_normalize_chunks
from services.metadata_service import (
    export_mcqs,
    export_metadata,
    export_selected_mcqs,
    export_selection_report,
    export_validated_mcqs,
    export_validation_report,
)
from services.notes_service import generate_notes
from services.mcq_service import generate_mcqs
from services.question_validation_service import validate_and_refine_mcqs
from services.question_selection_service import deduplicate_and_select_mcqs
from services.question_bank_service import compute_pdf_sha256, persist_question_bank
from services.moodle_service import (
    get_admin_token,
    moodle_api,
    upload_notes_to_folder,
    create_moodle_quiz,
    _token_session,
)
from utils.pdf_export import markdown_to_pdf

logger = logging.getLogger("studyquest.generation")

# ---------------------------------------------------------------------------
# In-memory job store
# ---------------------------------------------------------------------------
jobs: dict[str, dict] = {}


def run_generation(job_id: str, data: dict) -> None:
    """
    Background generation workflow.  Runs in a daemon thread.

    Steps:
        1. Resolve Moodle section number
        2. Download PDF from Moodle
        3. Extract PDF pages and text
        4. Split into chunks and run topic/question-type analysis
        5. Atomically export analysis to data/latest_metadata.json
        6. Generate study notes
        7. Generate candidate MCQ pool and export to data/latest_mcqs.json
        8. Validate, repair, and refine MCQs; export latest_validation.json &
           latest_validated_mcqs.json
        9. Deduplicate and select final MCQs; export latest_selection.json &
           latest_selected_mcqs.json
        10. Convert notes to PDF and upload to Moodle Folder
        11. Create Moodle quiz with final selected & validated questions only
        12. Mark job completed (or report explicit shortfall/failure)
    """
    try:
        job_start_time = time.time()
        jobs[job_id] = {"status": "processing", "message": "Starting generation..."}

        pdf_url = data.get("pdf_url")
        folder_id = int(data.get("folder_id", 0))
        course_id = int(data.get("course_id", 0))
        section_id = int(data.get("section_id", 0))
        # context_id available but not used directly here
        _ = int(data.get("folder_context_id", 0))

        logger.info(
            "Background generation started: job=%s folder_id=%s course_id=%s",
            job_id,
            folder_id,
            course_id,
        )

        if not pdf_url:
            raise ValueError("pdf_url is required")

        # 1. Resolve Moodle section number
        jobs[job_id]["message"] = "Reading Moodle course information..."
        section_num = section_id
        try:
            sections = moodle_api(
                "core_course_get_contents", {"courseid": course_id}
            )
            for s in sections:
                if s["id"] == section_id:
                    section_num = s["section"]
                    break
        except Exception as e:
            logger.warning(
                "Could not resolve section num for id=%s: %s", section_id, e
            )
        logger.info("section_id=%s → section_num=%s", section_id, section_num)

        # 2. Download PDF from Moodle
        jobs[job_id]["message"] = "Downloading PDF..."
        token = get_admin_token()
        logger.info("Fetching PDF: %s", pdf_url)
        try:
            pdf_resp = _token_session.get(
                pdf_url, params={"token": token}, timeout=90
            )
            pdf_resp.raise_for_status()
        except Exception as e:
            raise RuntimeError(f"Could not fetch PDF from Moodle: {e}")

        pdf_bytes = pdf_resp.content
        logger.info("PDF downloaded: %d bytes", len(pdf_bytes))

        # 3. Extract PDF pages and text
        jobs[job_id]["message"] = "Extracting and chunking PDF..."
        pages = extract_pages(pdf_bytes)
        pdf_text = "\n".join(p.text for p in pages)
        logger.info(
            "PDF pages extracted: %d pages, %d characters",
            len(pages),
            len(pdf_text),
        )
        if not pdf_text.strip():
            raise RuntimeError("No text could be extracted from the PDF.")

        # 4. Chunking and Topic/Question-Type Analysis
        chunks = chunk_pages(pages)
        logger.info("PDF split into %d chunks", len(chunks))

        jobs[job_id]["message"] = "Analyzing topics and question types..."
        original_analyses, analyses, topic_hierarchy = (
            analyze_and_normalize_chunks(chunks)
        )

        # 5. Atomically export metadata (uses normalized analyses)
        filename = (
            data.get("filename")
            or os.path.basename(urllib.parse.urlparse(pdf_url).path)
            or "document.pdf"
        )
        export_metadata(
            filename=filename,
            analyses=analyses,
            topic_hierarchy=topic_hierarchy,
            job_timestamp=job_start_time,
        )
        logger.info(
            "Metadata exported for '%s' (%d chunks, %d topics)",
            filename,
            len(analyses),
            len(topic_hierarchy),
        )

        # 6. Generate study notes
        jobs[job_id]["message"] = "Generating study notes..."
        notes_md = generate_notes(pdf_text)

        # 7. Generate metadata-driven MCQ candidate pool from in-memory chunks & analyses
        jobs[job_id]["message"] = "Generating MCQ candidate pool..."
        raw_count = data.get("num_questions", data.get("question_count", DEFAULT_MCQ_COUNT))
        num_questions = int(raw_count) if raw_count is not None else DEFAULT_MCQ_COUNT

        raw_candidate_count = data.get("candidate_count")
        candidate_count = (
            int(raw_candidate_count)
            if raw_candidate_count is not None
            else max(num_questions, int(math.ceil(num_questions * DEFAULT_CANDIDATE_MULTIPLIER)))
        )

        raw_threshold = data.get("similarity_threshold", DEDUP_SIMILARITY_THRESHOLD)
        similarity_threshold = (
            float(raw_threshold) if raw_threshold is not None else DEDUP_SIMILARITY_THRESHOLD
        )

        mcq_list = generate_mcqs(
            chunks=chunks,
            analyses=analyses,
            num_questions=candidate_count,
            topic_hierarchy=topic_hierarchy,
        )
        export_mcqs(
            filename=filename,
            mcqs=mcq_list,
            topic_hierarchy=topic_hierarchy,
            job_timestamp=job_start_time,
        )
        logger.info(
            "Candidate MCQs exported for '%s' (%d candidates for %d target)",
            filename,
            len(mcq_list),
            num_questions,
        )

        # 8. Step 4: Validate, repair, and refine candidate MCQs using in-memory data
        jobs[job_id]["message"] = "Validating MCQ quality..."
        validation_result = validate_and_refine_mcqs(
            mcqs=mcq_list,
            chunks=chunks,
            analyses=analyses,
            target_count=num_questions,
            topic_hierarchy=topic_hierarchy,
            max_repair_attempts=MAX_REPAIR_ATTEMPTS,
            max_regeneration_attempts=MAX_REGENERATION_ATTEMPTS,
            trim_to_target=False,
        )
        validated_mcqs = validation_result.accepted_questions
        validation_report = validation_result.to_report_dict()

        export_validation_report(
            filename=filename,
            validation_report=validation_report,
            job_timestamp=job_start_time,
        )
        export_validated_mcqs(
            filename=filename,
            mcqs=validated_mcqs,
            topic_hierarchy=topic_hierarchy,
            summary=validation_report["summary"],
            job_timestamp=job_start_time,
        )

        # 9. Step 5: Deduplicate & intelligently select final questions
        jobs[job_id]["message"] = "Deduplicating and selecting final questions..."
        selection_result = deduplicate_and_select_mcqs(
            validated_mcqs=validated_mcqs,
            chunks=chunks,
            analyses=analyses,
            target_count=num_questions,
            validation_decisions=validation_report["decisions"],
            topic_hierarchy=topic_hierarchy,
            similarity_threshold=similarity_threshold,
            max_regeneration_attempts=MAX_SELECTION_REGENERATION_ATTEMPTS,
        )
        selected_mcqs = selection_result.selected_questions
        selection_report = selection_result.to_report_dict()

        export_selection_report(
            filename=filename,
            selection_report=selection_report,
            job_timestamp=job_start_time,
        )
        export_selected_mcqs(
            filename=filename,
            mcqs=selected_mcqs,
            topic_hierarchy=topic_hierarchy,
            summary=selection_report["summary"],
            job_timestamp=job_start_time,
        )

        # 9B. Step 6: Persist ALL retained unique validated questions to Question Bank
        #     BEFORE creating the Moodle quiz so IDs and versions can be mapped & reused.
        bank_result: dict = {
            "document": None,
            "persisted_count": 0,
            "counts": {},
            "selected_questions": selected_mcqs,
        }
        if selection_result.unique_questions:
            jobs[job_id]["message"] = "Persisting validated question pool to question bank..."
            try:
                pdf_hash = compute_pdf_sha256(pdf_bytes)
                bank_result = persist_question_bank(
                    course_id=course_id,
                    folder_id=folder_id,
                    filename=filename,
                    pdf_bytes=pdf_bytes,
                    content_hash=pdf_hash,
                    selection_result=selection_result,
                    validation_decisions=validation_report["decisions"],
                    original_analyses=original_analyses,
                    filesize=len(pdf_bytes),
                )
                if bank_result.get("selected_questions"):
                    selected_mcqs = bank_result["selected_questions"]
            except Exception as e:
                logger.exception("Question bank persistence failed for job %s: %s", job_id, e)
                jobs[job_id] = {
                    "status": "failed",
                    "message": f"Failed to persist questions to question bank: {e}",
                    "error": str(e),
                }
                return

        publish_common_quiz = bool(data.get("publish_common_quiz", True))

        # 10. Convert notes to PDF and upload to Moodle
        jobs[job_id]["message"] = "Uploading study notes to Moodle..."
        notes_uploaded = False
        try:
            notes_pdf = markdown_to_pdf(notes_md)
            logger.info("Notes PDF created: %d bytes", len(notes_pdf))

            notes_uploaded = upload_notes_to_folder(
                folder_cmid=folder_id,
                filename="AI_Study_Notes.pdf",
                content=notes_pdf,
            )
            logger.info("Notes upload result: %s", notes_uploaded)

            if not notes_uploaded:
                raise RuntimeError(
                    "AI_Study_Notes.pdf was generated but could not be "
                    "confirmed inside the Moodle Folder."
                )

            jobs[job_id]["message"] = (
                "Study notes uploaded successfully. "
                + ("Continuing quiz generation..." if publish_common_quiz else "Finalizing question bank...")
            )
        except Exception as e:
            logger.exception("Notes upload failed for job %s: %s", job_id, e)
            jobs[job_id] = {
                "status": "failed",
                "message": "Failed to upload study notes to Moodle.",
                "error": str(e),
            }
            return

        # 11. Create Moodle quiz with final selected & validated questions ONLY
        #     (Skipped in Step 7 when publish_common_quiz=False; bank-only preparation.)
        quiz_cmid = None
        if publish_common_quiz:
            if selected_mcqs:
                jobs[job_id]["message"] = "Creating Moodle quiz..."
                try:
                    quiz_cmid = create_moodle_quiz(course_id, section_num, selected_mcqs)
                    if not quiz_cmid:
                        raise RuntimeError("Moodle quiz creation returned empty quiz_cmid")
                    logger.info("Quiz cmid: %s", quiz_cmid)
                except Exception as e:
                    logger.exception("Quiz creation failed for job %s: %s", job_id, e)
                    jobs[job_id] = {
                        "status": "failed",
                        "message": f"Failed to create Moodle quiz: {e}",
                        "error": str(e),
                        "result": {
                            "notes_markdown": notes_md,
                            "mcq_list": selected_mcqs,
                            "quiz_cmid": None,
                            "notes_uploaded": notes_uploaded,
                            "publish_common_quiz": publish_common_quiz,
                            "bank_ready": bank_result.get("persisted_count", 0) > 0,
                            "requested_count": num_questions,
                            "candidate_count": candidate_count,
                            "validated_count": len(validated_mcqs),
                            "selected_count": len(selected_mcqs),
                            "persisted_count": bank_result.get("persisted_count", 0),
                            "document": bank_result.get("document"),
                            "shortfall": selection_result.shortfall,
                            "target_met": False,
                            "validation_summary": validation_report["summary"],
                            "selection_summary": selection_report["summary"],
                        },
                    }
                    return
            else:
                logger.error(
                    "Skipping Moodle quiz creation for job %s: 0 selected questions produced",
                    job_id,
                )
        else:
            logger.info(
                "Skipping common Moodle quiz creation for job %s (publish_common_quiz=False, persisted=%d)",
                job_id,
                bank_result.get("persisted_count", 0),
            )

        # 12. Report final status — never claim full success if a shortfall exists
        shortfall = selection_result.shortfall
        persisted_count = bank_result.get("persisted_count", 0)
        result_payload = {
            "notes_markdown": notes_md,
            "mcq_list": selected_mcqs,
            "quiz_cmid": quiz_cmid,
            "notes_uploaded": notes_uploaded,
            "publish_common_quiz": publish_common_quiz,
            "bank_ready": persisted_count > 0,
            "requested_count": num_questions,
            "candidate_count": candidate_count,
            "validated_count": len(validated_mcqs),
            "selected_count": len(selected_mcqs),
            "persisted_count": persisted_count,
            "document": bank_result.get("document"),
            "question_bank_counts": bank_result.get("counts", {}),
            "shortfall": shortfall,
            "target_met": shortfall == 0,
            "validation_summary": validation_report["summary"],
            "selection_summary": selection_report["summary"],
        }

        if publish_common_quiz and len(selected_mcqs) == 0:
            jobs[job_id] = {
                "status": "failed",
                "message": (
                    f"Question selection shortfall: 0 of {num_questions} requested "
                    f"unique valid questions achieved (shortfall: {shortfall}). "
                    "Moodle quiz was not created."
                ),
                "result": result_payload,
            }
            logger.warning("Background generation finished with 0 selected questions: job=%s", job_id)
        elif not publish_common_quiz and persisted_count == 0:
            jobs[job_id] = {
                "status": "failed",
                "message": (
                    f"Question bank preparation failed: 0 of {num_questions} requested "
                    f"unique valid questions could be persisted."
                ),
                "result": result_payload,
            }
            logger.warning("Background bank preparation finished with 0 persisted questions: job=%s", job_id)
        elif shortfall > 0:
            jobs[job_id] = {
                "status": "completed_with_shortfall",
                "message": (
                    f"Question selection shortfall: selected {len(selected_mcqs)} "
                    f"of {num_questions} requested unique valid questions "
                    f"(persisted={persisted_count}, shortfall={shortfall})."
                ),
                "result": result_payload,
            }
            logger.warning(
                "Background generation completed with shortfall: job=%s selected=%d/%d",
                job_id,
                len(selected_mcqs),
                num_questions,
            )
        else:
            done_msg = (
                "Study notes and quiz generated successfully."
                if publish_common_quiz
                else f"Study notes uploaded and question bank prepared ({persisted_count} unique questions stored; no common quiz published)."
            )
            jobs[job_id] = {
                "status": "completed",
                "message": done_msg,
                "result": result_payload,
            }
            logger.info("Background generation completed: job=%s (publish_common_quiz=%s)", job_id, publish_common_quiz)

    except Exception as e:
        logger.exception("Background generation failed: job=%s", job_id)
        jobs[job_id] = {"status": "failed", "message": str(e)}


def start_generation_job(data: dict) -> str:
    """
    Queue a background generation job.

    Returns:
        The new job ID.
    """
    job_id = str(uuid.uuid4())
    jobs[job_id] = {"status": "queued", "message": "Generation queued..."}

    thread = threading.Thread(
        target=run_generation, args=(job_id, data), daemon=True
    )
    thread.start()

    logger.info("Generation job started: %s", job_id)
    return job_id
