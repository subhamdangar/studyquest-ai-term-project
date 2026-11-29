"""
Metadata and MCQ export service for StudyQuest AI.

Saves topic/question-type analysis results to:
  `data/latest_metadata.json`
And generated MCQs with metadata to:
  `data/latest_mcqs.json`

Features:
  - Atomic replacement via temporary files (no partial/corrupt files).
  - Thread-safe concurrency control via threading.Lock.
  - Timestamp ordering to prevent stale concurrent jobs from overwriting
    newer files.
  - Safe error handling preserving the previous file on failure.
"""

from __future__ import annotations

import json
import logging
import os
import tempfile
import threading
import time
from datetime import datetime, timezone
from typing import Any

from config import (
    DATA_DIR,
    MCQS_FILE,
    METADATA_FILE,
    SELECTED_MCQS_FILE,
    SELECTION_FILE,
    VALIDATED_MCQS_FILE,
    VALIDATION_FILE,
)
from services.topic_service import ChunkAnalysis

logger = logging.getLogger("studyquest.metadata")

# ---------------------------------------------------------------------------
# Concurrency Controls
# ---------------------------------------------------------------------------

_export_lock = threading.Lock()
_last_exported_time: float = 0.0

_mcqs_export_lock = threading.Lock()
_last_mcqs_exported_time: float = 0.0

_validation_export_lock = threading.Lock()
_last_validation_exported_time: float = 0.0

_validated_mcqs_export_lock = threading.Lock()
_last_validated_mcqs_exported_time: float = 0.0

_selection_export_lock = threading.Lock()
_last_selection_exported_time: float = 0.0

_selected_mcqs_export_lock = threading.Lock()
_last_selected_mcqs_exported_time: float = 0.0


def reset_export_state() -> None:
    """Reset the last exported timestamp trackers (primarily for testing)."""
    global _last_exported_time, _last_mcqs_exported_time
    global _last_validation_exported_time, _last_validated_mcqs_exported_time
    global _last_selection_exported_time, _last_selected_mcqs_exported_time
    with _export_lock:
        _last_exported_time = 0.0
    with _mcqs_export_lock:
        _last_mcqs_exported_time = 0.0
    with _validation_export_lock:
        _last_validation_exported_time = 0.0
    with _validated_mcqs_export_lock:
        _last_validated_mcqs_exported_time = 0.0
    with _selection_export_lock:
        _last_selection_exported_time = 0.0
    with _selected_mcqs_export_lock:
        _last_selected_mcqs_exported_time = 0.0


# ---------------------------------------------------------------------------
# Shared Atomic Write Helper
# ---------------------------------------------------------------------------

def _atomic_write_json(
    payload: dict[str, Any],
    output_path: str,
    prefix: str,
    error_label: str,
) -> None:
    """Atomically write a JSON dictionary to output_path via a temp file."""
    target_dir = os.path.dirname(os.path.abspath(output_path))
    os.makedirs(target_dir, exist_ok=True)
    json_bytes = json.dumps(payload, indent=2, ensure_ascii=False).encode("utf-8")

    temp_path: str | None = None
    try:
        with tempfile.NamedTemporaryFile(
            mode="wb",
            dir=target_dir,
            prefix=prefix,
            suffix=".tmp",
            delete=False,
        ) as tmp:
            temp_path = tmp.name
            tmp.write(json_bytes)
            tmp.flush()
            os.fsync(tmp.fileno())

        os.replace(temp_path, output_path)
    except Exception as exc:
        if temp_path and os.path.exists(temp_path):
            try:
                os.remove(temp_path)
            except OSError:
                pass
        raise RuntimeError(f"Could not export {error_label}: {exc}") from exc


def _read_json_file(path: str, label: str) -> dict[str, Any] | None:
    """Read and parse a JSON file if it exists."""
    if not os.path.exists(path):
        return None
    try:
        with open(path, "r", encoding="utf-8") as f:
            return json.load(f)
    except Exception as exc:
        logger.error("Failed to read %s file at %s: %s", label, path, exc)
        return None


# ---------------------------------------------------------------------------
# Metadata Export Logic
# ---------------------------------------------------------------------------

def build_metadata_payload(
    filename: str,
    analyses: list[ChunkAnalysis],
    timestamp_iso: str | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
) -> dict[str, Any]:
    """
    Construct the metadata payload dictionary for JSON export.

    Args:
        filename: Original document filename.
        analyses: List of ChunkAnalysis objects.
        timestamp_iso: Optional ISO 8601 timestamp string.
        topic_hierarchy: Optional canonical topic → [subtopics] mapping
            produced by the normalization stage.

    Returns:
        Structured metadata dictionary.
    """
    ts = timestamp_iso or datetime.now(timezone.utc).isoformat()
    payload: dict[str, Any] = {
        "document_filename": filename,
        "filename": filename,
        "processing_timestamp": ts,
        "timestamp": ts,
        "total_chunk_count": len(analyses),
        "total_chunks": len(analyses),
        "chunks": [
            {
                "chunk_id": a.chunk_id,
                "source_pages": list(a.pages),
                "pages": list(a.pages),
                "topic": a.topic,
                "subtopic": a.subtopic,
                "learning_objective": a.learning_objective,
                "question_types": list(a.question_types),
            }
            for a in analyses
        ],
    }

    if topic_hierarchy is not None:
        payload["topic_hierarchy"] = topic_hierarchy

    return payload


def export_metadata(
    filename: str,
    analyses: list[ChunkAnalysis],
    output_path: str = METADATA_FILE,
    job_timestamp: float | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
) -> dict[str, Any]:
    """
    Atomically export chunk analysis metadata to a JSON file.

    Guarantees:
      - File is updated atomically via a temporary file and os.replace().
      - If writing fails, any existing file at output_path remains untouched.
      - Concurrent executions are synchronized with a lock.
      - Older concurrent jobs will not overwrite newer completed metadata.
    """
    global _last_exported_time

    current_job_time = job_timestamp if job_timestamp is not None else time.time()
    payload = build_metadata_payload(filename, analyses, topic_hierarchy=topic_hierarchy)

    with _export_lock:
        if current_job_time < _last_exported_time and os.path.exists(output_path):
            logger.warning(
                "Skipping metadata export for '%s': job started at %f is older "
                "than latest exported metadata (%f)",
                filename,
                current_job_time,
                _last_exported_time,
            )
            return payload

        try:
            _atomic_write_json(payload, output_path, prefix="meta_", error_label="metadata")
            _last_exported_time = current_job_time
            logger.info(
                "Successfully exported metadata for '%s' (%d chunks) to %s",
                filename,
                len(analyses),
                output_path,
            )
            return payload
        except Exception as exc:
            logger.error(
                "Failed to write metadata for '%s' to %s: %s",
                filename,
                output_path,
                exc,
            )
            raise


def read_latest_metadata(path: str = METADATA_FILE) -> dict[str, Any] | None:
    """Read and parse the latest metadata JSON file if it exists."""
    return _read_json_file(path, "metadata")


# ---------------------------------------------------------------------------
# MCQ Export Logic
# ---------------------------------------------------------------------------

def build_mcqs_payload(
    filename: str,
    mcqs: list[dict[str, Any]],
    timestamp_iso: str | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
) -> dict[str, Any]:
    """
    Construct the generated MCQs payload dictionary for JSON export.

    Args:
        filename: Original document filename.
        mcqs: List of validated MCQ dicts with metadata.
        timestamp_iso: Optional ISO 8601 timestamp string.
        topic_hierarchy: Optional canonical topic → [subtopics] mapping.

    Returns:
        Structured MCQs dictionary.
    """
    ts = timestamp_iso or datetime.now(timezone.utc).isoformat()
    payload: dict[str, Any] = {
        "document_filename": filename,
        "processing_timestamp": ts,
        "total_questions": len(mcqs),
        "questions": [dict(q) for q in mcqs],
    }

    if topic_hierarchy is not None:
        payload["topic_hierarchy"] = topic_hierarchy

    return payload


def export_mcqs(
    filename: str,
    mcqs: list[dict[str, Any]],
    output_path: str = MCQS_FILE,
    job_timestamp: float | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
) -> dict[str, Any]:
    """
    Atomically export generated MCQs and their metadata to `data/latest_mcqs.json`.

    Guarantees:
      - File is updated atomically via a temporary file and os.replace().
      - If writing fails, any existing file at output_path remains untouched.
      - Concurrent executions are synchronized with a lock.
      - Older concurrent jobs will not overwrite newer completed MCQs.
    """
    global _last_mcqs_exported_time

    current_job_time = job_timestamp if job_timestamp is not None else time.time()
    payload = build_mcqs_payload(filename, mcqs, topic_hierarchy=topic_hierarchy)

    with _mcqs_export_lock:
        if current_job_time < _last_mcqs_exported_time and os.path.exists(output_path):
            logger.warning(
                "Skipping MCQs export for '%s': job started at %f is older "
                "than latest exported MCQs (%f)",
                filename,
                current_job_time,
                _last_mcqs_exported_time,
            )
            return payload

        try:
            _atomic_write_json(payload, output_path, prefix="mcqs_", error_label="MCQs")
            _last_mcqs_exported_time = current_job_time
            logger.info(
                "Successfully exported %d MCQs for '%s' to %s",
                len(mcqs),
                filename,
                output_path,
            )
            return payload
        except Exception as exc:
            logger.error(
                "Failed to write MCQs for '%s' to %s: %s",
                filename,
                output_path,
                exc,
            )
            raise


def read_latest_mcqs(path: str = MCQS_FILE) -> dict[str, Any] | None:
    """Read and parse the latest MCQs JSON file if it exists."""
    return _read_json_file(path, "MCQs")


# ---------------------------------------------------------------------------
# Validation Report & Validated MCQs Export Logic
# ---------------------------------------------------------------------------

def build_validation_payload(
    filename: str,
    validation_report: dict[str, Any],
    timestamp_iso: str | None = None,
) -> dict[str, Any]:
    """
    Construct the validation report payload for `data/latest_validation.json`.
    """
    ts = timestamp_iso or datetime.now(timezone.utc).isoformat()
    return {
        "document_filename": filename,
        "processing_timestamp": ts,
        "summary": dict(validation_report.get("summary", {})),
        "decisions": list(validation_report.get("decisions", [])),
    }


def export_validation_report(
    filename: str,
    validation_report: dict[str, Any],
    output_path: str = VALIDATION_FILE,
    job_timestamp: float | None = None,
) -> dict[str, Any]:
    """
    Atomically export question validation decisions and summary statistics
    to `data/latest_validation.json`.
    """
    global _last_validation_exported_time

    current_job_time = job_timestamp if job_timestamp is not None else time.time()
    payload = build_validation_payload(filename, validation_report)

    with _validation_export_lock:
        if current_job_time < _last_validation_exported_time and os.path.exists(output_path):
            logger.warning(
                "Skipping validation report export for '%s': job started at %f is older "
                "than latest exported validation (%f)",
                filename,
                current_job_time,
                _last_validation_exported_time,
            )
            return payload

        try:
            _atomic_write_json(
                payload,
                output_path,
                prefix="validation_",
                error_label="validation report",
            )
            _last_validation_exported_time = current_job_time
            logger.info(
                "Successfully exported validation report for '%s' to %s",
                filename,
                output_path,
            )
            return payload
        except Exception as exc:
            logger.error(
                "Failed to write validation report for '%s' to %s: %s",
                filename,
                output_path,
                exc,
            )
            raise


def read_latest_validation(path: str = VALIDATION_FILE) -> dict[str, Any] | None:
    """Read and parse the latest validation report JSON file if it exists."""
    return _read_json_file(path, "validation report")


def build_validated_mcqs_payload(
    filename: str,
    mcqs: list[dict[str, Any]],
    timestamp_iso: str | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
    summary: dict[str, Any] | None = None,
) -> dict[str, Any]:
    """
    Construct the validated MCQs payload for `data/latest_validated_mcqs.json`.
    """
    payload = build_mcqs_payload(
        filename=filename,
        mcqs=mcqs,
        timestamp_iso=timestamp_iso,
        topic_hierarchy=topic_hierarchy,
    )
    if summary is not None:
        payload["validation_summary"] = dict(summary)
    return payload


def export_validated_mcqs(
    filename: str,
    mcqs: list[dict[str, Any]],
    output_path: str = VALIDATED_MCQS_FILE,
    job_timestamp: float | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
    summary: dict[str, Any] | None = None,
) -> dict[str, Any]:
    """
    Atomically export final accepted/validated MCQs to `data/latest_validated_mcqs.json`.
    """
    global _last_validated_mcqs_exported_time

    current_job_time = job_timestamp if job_timestamp is not None else time.time()
    payload = build_validated_mcqs_payload(
        filename=filename,
        mcqs=mcqs,
        topic_hierarchy=topic_hierarchy,
        summary=summary,
    )

    with _validated_mcqs_export_lock:
        if current_job_time < _last_validated_mcqs_exported_time and os.path.exists(output_path):
            logger.warning(
                "Skipping validated MCQs export for '%s': job started at %f is older "
                "than latest exported validated MCQs (%f)",
                filename,
                current_job_time,
                _last_validated_mcqs_exported_time,
            )
            return payload

        try:
            _atomic_write_json(
                payload,
                output_path,
                prefix="validated_mcqs_",
                error_label="validated MCQs",
            )
            _last_validated_mcqs_exported_time = current_job_time
            logger.info(
                "Successfully exported %d validated MCQs for '%s' to %s",
                len(mcqs),
                filename,
                output_path,
            )
            return payload
        except Exception as exc:
            logger.error(
                "Failed to write validated MCQs for '%s' to %s: %s",
                filename,
                output_path,
                exc,
            )
            raise


def read_latest_validated_mcqs(path: str = VALIDATED_MCQS_FILE) -> dict[str, Any] | None:
    """Read and parse the latest validated MCQs JSON file if it exists."""
    return _read_json_file(path, "validated MCQs")


# ---------------------------------------------------------------------------
# Selection Report & Final Selected MCQs Export Logic
# ---------------------------------------------------------------------------

def build_selection_payload(
    filename: str,
    selection_report: dict[str, Any],
    timestamp_iso: str | None = None,
) -> dict[str, Any]:
    """
    Construct the deduplication and selection audit payload for
    `data/latest_selection.json`.
    """
    ts = timestamp_iso or datetime.now(timezone.utc).isoformat()
    return {
        "document_filename": filename,
        "processing_timestamp": ts,
        "summary": dict(selection_report.get("summary", {})),
        "duplicate_groups": list(selection_report.get("duplicate_groups", [])),
        "removed_duplicates": list(selection_report.get("removed_duplicates", [])),
        "selected_candidates": list(selection_report.get("selected_candidates", [])),
        "unselected_candidates": list(selection_report.get("unselected_candidates", [])),
        "coverage": dict(selection_report.get("coverage", {})),
    }


def export_selection_report(
    filename: str,
    selection_report: dict[str, Any],
    output_path: str = SELECTION_FILE,
    job_timestamp: float | None = None,
) -> dict[str, Any]:
    """
    Atomically export deduplication and selection statistics to
    `data/latest_selection.json`.
    """
    global _last_selection_exported_time

    current_job_time = job_timestamp if job_timestamp is not None else time.time()
    payload = build_selection_payload(filename, selection_report)

    with _selection_export_lock:
        if current_job_time < _last_selection_exported_time and os.path.exists(output_path):
            logger.warning(
                "Skipping selection report export for '%s': job started at %f is older "
                "than latest exported selection (%f)",
                filename,
                current_job_time,
                _last_selection_exported_time,
            )
            return payload

        try:
            _atomic_write_json(
                payload,
                output_path,
                prefix="selection_",
                error_label="selection report",
            )
            _last_selection_exported_time = current_job_time
            logger.info(
                "Successfully exported selection report for '%s' to %s",
                filename,
                output_path,
            )
            return payload
        except Exception as exc:
            logger.error(
                "Failed to write selection report for '%s' to %s: %s",
                filename,
                output_path,
                exc,
            )
            raise


def read_latest_selection(path: str = SELECTION_FILE) -> dict[str, Any] | None:
    """Read and parse the latest selection report JSON file if it exists."""
    return _read_json_file(path, "selection report")


def build_selected_mcqs_payload(
    filename: str,
    mcqs: list[dict[str, Any]],
    timestamp_iso: str | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
    summary: dict[str, Any] | None = None,
) -> dict[str, Any]:
    """
    Construct the final selected MCQs payload for `data/latest_selected_mcqs.json`.
    """
    payload = build_mcqs_payload(
        filename=filename,
        mcqs=mcqs,
        timestamp_iso=timestamp_iso,
        topic_hierarchy=topic_hierarchy,
    )
    if summary is not None:
        payload["selection_summary"] = dict(summary)
    return payload


def export_selected_mcqs(
    filename: str,
    mcqs: list[dict[str, Any]],
    output_path: str = SELECTED_MCQS_FILE,
    job_timestamp: float | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
    summary: dict[str, Any] | None = None,
) -> dict[str, Any]:
    """
    Atomically export final deduplicated & selected MCQs to
    `data/latest_selected_mcqs.json`.
    """
    global _last_selected_mcqs_exported_time

    current_job_time = job_timestamp if job_timestamp is not None else time.time()
    payload = build_selected_mcqs_payload(
        filename=filename,
        mcqs=mcqs,
        topic_hierarchy=topic_hierarchy,
        summary=summary,
    )

    with _selected_mcqs_export_lock:
        if current_job_time < _last_selected_mcqs_exported_time and os.path.exists(output_path):
            logger.warning(
                "Skipping selected MCQs export for '%s': job started at %f is older "
                "than latest exported selected MCQs (%f)",
                filename,
                current_job_time,
                _last_selected_mcqs_exported_time,
            )
            return payload

        try:
            _atomic_write_json(
                payload,
                output_path,
                prefix="selected_mcqs_",
                error_label="selected MCQs",
            )
            _last_selected_mcqs_exported_time = current_job_time
            logger.info(
                "Successfully exported %d selected MCQs for '%s' to %s",
                len(mcqs),
                filename,
                output_path,
            )
            return payload
        except Exception as exc:
            logger.error(
                "Failed to write selected MCQs for '%s' to %s: %s",
                filename,
                output_path,
                exc,
            )
            raise


def read_latest_selected_mcqs(path: str = SELECTED_MCQS_FILE) -> dict[str, Any] | None:
    """Read and parse the latest selected MCQs JSON file if it exists."""
    return _read_json_file(path, "selected MCQs")
