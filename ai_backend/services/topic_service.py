"""
Topic and Question-Type Identification for StudyQuest AI.

Dynamically analyzes text chunks from educational documents to identify:
  - Main topic and subtopic
  - Concise learning objective
  - Relevant question types (conceptual, numerical, application, interpretation)
  - Source chunk ID and page numbers

After per-chunk analysis, a document-level **topic normalization** stage
consolidates equivalent topic and subtopic labels across all chunks into
a consistent hierarchy without merging genuinely different concepts.

Uses the multi-provider LLM fallback chain (Gemini -> Groq GPT -> Groq Qwen).
"""

from __future__ import annotations

import copy
import json
import logging
import re
from dataclasses import dataclass, field
from typing import Any

from services.llm_service import generate_with_fallback
from services.pdf_service import TextChunk

logger = logging.getLogger("studyquest.topic")

# ---------------------------------------------------------------------------
# Constants & Allowed Values
# ---------------------------------------------------------------------------

VALID_QUESTION_TYPES: frozenset[str] = frozenset({
    "conceptual",
    "numerical",
    "application",
    "interpretation",
})

TOPIC_ANALYSIS_SCHEMA = {
    "type": "object",
    "properties": {
        "topic": {"type": "string"},
        "subtopic": {"type": "string"},
        "learning_objective": {"type": "string"},
        "question_types": {
            "type": "array",
            "items": {
                "type": "string",
                "enum": ["conceptual", "numerical", "application", "interpretation"],
            },
            "minItems": 1,
        },
    },
    "required": ["topic", "subtopic", "learning_objective", "question_types"],
}


# ---------------------------------------------------------------------------
# Data structure
# ---------------------------------------------------------------------------

@dataclass
class ChunkAnalysis:
    """Structured analysis result for a single text chunk."""
    chunk_id: int
    pages: list[int] = field(default_factory=list)
    topic: str = ""
    subtopic: str = ""
    learning_objective: str = ""
    question_types: list[str] = field(default_factory=list)

    def to_dict(self) -> dict[str, Any]:
        """Convert analysis to a JSON-serializable dictionary."""
        return {
            "chunk_id": self.chunk_id,
            "pages": self.pages,
            "topic": self.topic,
            "subtopic": self.subtopic,
            "learning_objective": self.learning_objective,
            "question_types": self.question_types,
        }


# ---------------------------------------------------------------------------
# Parsing and Validation
# ---------------------------------------------------------------------------

def _clean_json_text(raw_text: str) -> str:
    """
    Extract the JSON object string from raw LLM output.

    Handles:
      - Plain JSON text
      - Markdown code fences (```json ... ``` or ``` ... ```)
      - Fenced JSON with surrounding text or commentary
    """
    text = raw_text.strip()

    # 1. Look for markdown code fence containing a JSON object (greedy within fence)
    fence_match = re.search(r"```(?:json)?\s*(\{.*\})\s*```", text, re.DOTALL | re.IGNORECASE)
    if fence_match:
        return fence_match.group(1).strip()

    # 2. Extract outermost JSON object delimiters {...}
    first_brace = text.find("{")
    last_brace = text.rfind("}")
    if first_brace != -1 and last_brace != -1 and last_brace > first_brace:
        return text[first_brace:last_brace + 1].strip()

    return text


def validate_and_build_analysis(
    raw_response: str,
    chunk_id: int,
    pages: list[int],
) -> ChunkAnalysis:
    """
    Parse and validate the LLM JSON response into a ChunkAnalysis.

    Rejects responses with missing or empty required fields and rejects
    invalid question types rather than falling back to generic defaults.

    Args:
        raw_response: Raw text string from the LLM.
        chunk_id: Originating chunk index.
        pages: List of source page numbers.

    Returns:
        A validated ChunkAnalysis instance.

    Raises:
        ValueError: If JSON is invalid, missing required fields, or contains
                    invalid question types.
    """
    cleaned = _clean_json_text(raw_response)
    try:
        data = json.loads(cleaned)
    except Exception as exc:
        raise ValueError(
            f"Failed to parse LLM response as JSON: {exc}\nRaw: {raw_response[:200]}"
        ) from exc

    if not isinstance(data, dict):
        raise ValueError(f"Expected JSON object from LLM, got {type(data).__name__}")

    # 1. Enforce required string fields (reject missing or whitespace-only)
    for field_name in ("topic", "subtopic", "learning_objective"):
        if field_name not in data:
            raise ValueError(f"Missing required field: '{field_name}'")
        val = data[field_name]
        if not isinstance(val, str) or not val.strip():
            raise ValueError(f"Field '{field_name}' must be a non-empty string")

    # 2. Enforce question_types (strictly allowed set, no silent fallback to 'conceptual')
    if "question_types" not in data:
        raise ValueError("Missing required field: 'question_types'")
    raw_qtypes = data["question_types"]
    if not isinstance(raw_qtypes, list) or not raw_qtypes:
        raise ValueError("Field 'question_types' must be a non-empty list of strings")

    normalized_qtypes: list[str] = []
    for qt in raw_qtypes:
        if not isinstance(qt, str):
            raise ValueError(f"Expected question type to be string, got {type(qt).__name__}")
        token = qt.strip().lower()
        if token not in VALID_QUESTION_TYPES:
            raise ValueError(
                f"Invalid question type '{qt}'. Allowed: {sorted(VALID_QUESTION_TYPES)}"
            )
        if token not in normalized_qtypes:
            normalized_qtypes.append(token)

    return ChunkAnalysis(
        chunk_id=chunk_id,
        pages=list(pages),
        topic=data["topic"].strip(),
        subtopic=data["subtopic"].strip(),
        learning_objective=data["learning_objective"].strip(),
        question_types=normalized_qtypes,
    )


# ---------------------------------------------------------------------------
# Core Analysis Functionality
# ---------------------------------------------------------------------------

def _build_analysis_prompt(chunk: TextChunk) -> str:
    """Construct a precise prompt instructing the LLM to analyze the chunk."""
    pages_str = ", ".join(map(str, chunk.pages)) if chunk.pages else "unknown"
    return f"""
Analyze the following educational text chunk extracted from a course document.
Chunk ID: {chunk.chunk_index}
Source Pages: {pages_str}

Identify:
1. "topic": The primary subject area covered in this specific text (e.g. "Data Structures", "Cell Biology").
2. "subtopic": The specific concept or mechanism discussed (e.g. "Binary Search Trees", "Mitosis").
3. "learning_objective": A concise, actionable learning objective describing what a student will learn or be able to do after reading this chunk (e.g. "Explain how balance is maintained in an AVL tree").
4. "question_types": An array of applicable question types that can be created from this text. Choose ONLY from:
   - "conceptual": tests definitions, concepts, and theoretical principles.
   - "numerical": requires arithmetic, algebra, mathematical formulas, or numerical calculation.
   - "application": requires applying algorithms, methods, or principles to practical scenarios.
   - "interpretation": requires analyzing code snippets, diagrams, outputs, or comparative trade-offs.

Rules:
- Identify topics strictly from the text provided; do NOT invent or hallucinate facts absent from the text.
- Return ONLY valid JSON matching this structure:
{{
  "topic": "...",
  "subtopic": "...",
  "learning_objective": "...",
  "question_types": ["conceptual", "application"]
}}

Content:
\"\"\"
{chunk.text}
\"\"\"
""".strip()


def analyze_chunk(chunk: TextChunk) -> ChunkAnalysis:
    """
    Analyze a single text chunk using the LLM fallback chain.

    Args:
        chunk: The TextChunk to analyze.

    Returns:
        ChunkAnalysis dataclass with extracted topic, subtopic,
        learning objective, question types, chunk ID, and page references.

    Raises:
        RuntimeError: If all LLM providers fail or output cannot be validated.
    """
    # Graceful handling for empty or whitespace-only chunks
    if not chunk.text or not chunk.text.strip():
        logger.info("Chunk %d is empty; returning empty analysis", chunk.chunk_index)
        return ChunkAnalysis(
            chunk_id=chunk.chunk_index,
            pages=list(chunk.pages),
            topic="",
            subtopic="",
            learning_objective="",
            question_types=[],
        )

    prompt = _build_analysis_prompt(chunk)

    def _validate_response(raw_text: str) -> None:
        """Validate response during fallback; raises ValueError on malformed output."""
        validate_and_build_analysis(raw_text, chunk.chunk_index, chunk.pages)

    try:
        raw_output = generate_with_fallback(
            prompt,
            format_schema=TOPIC_ANALYSIS_SCHEMA,
            validator=_validate_response,
        )
    except Exception as exc:
        logger.error(
            "Failed to analyze chunk %d via LLM fallback chain: %s",
            chunk.chunk_index,
            exc,
        )
        raise RuntimeError(f"Chunk {chunk.chunk_index} analysis failed: {exc}") from exc

    return validate_and_build_analysis(raw_output, chunk.chunk_index, chunk.pages)


def analyze_chunks(chunks: list[TextChunk]) -> list[ChunkAnalysis]:
    """
    Analyze multiple chunks in-memory.

    Args:
        chunks: List of TextChunk objects.

    Returns:
        List of ChunkAnalysis objects.
    """
    results: list[ChunkAnalysis] = []
    for c in chunks:
        results.append(analyze_chunk(c))
    return results


# ---------------------------------------------------------------------------
# Document-Level Topic Normalization
# ---------------------------------------------------------------------------

NORMALIZATION_SCHEMA = {
    "type": "object",
    "properties": {
        "mapping": {
            "type": "array",
            "items": {
                "type": "object",
                "properties": {
                    "original_topic": {"type": "string"},
                    "original_subtopic": {"type": "string"},
                    "canonical_topic": {"type": "string"},
                    "canonical_subtopic": {"type": "string"},
                },
                "required": [
                    "original_topic",
                    "original_subtopic",
                    "canonical_topic",
                    "canonical_subtopic",
                ],
            },
        },
    },
    "required": ["mapping"],
}


def _build_normalization_prompt(analyses: list[ChunkAnalysis]) -> str:
    """
    Build the LLM prompt that asks for a canonical topic/subtopic mapping.

    The prompt lists every unique (topic, subtopic) pair found across
    the per-chunk analyses and asks the LLM to consolidate labels that
    refer to the same concept while keeping genuinely different ones
    separate.
    """
    # Collect unique (topic, subtopic) pairs preserving first-seen order
    seen: set[tuple[str, str]] = set()
    pairs: list[dict[str, str]] = []
    for a in analyses:
        key = (a.topic, a.subtopic)
        if key not in seen and a.topic:
            seen.add(key)
            pairs.append({"topic": a.topic, "subtopic": a.subtopic})

    pairs_json = json.dumps(pairs, indent=2)

    return f"""\
You are a curriculum-design assistant.  Below is a list of (topic, subtopic)
pairs extracted independently from different chunks of the SAME educational
document.  Because each chunk was analyzed in isolation, some labels are
inconsistent — e.g. "Data Structures" vs "Data Structure", "Binary Trees" vs
"Binary Search Trees", "ML" vs "Machine Learning".

Your job:
1. Identify groups of labels that refer to the SAME concept and choose ONE
   canonical name for each group.  Pick the most precise, commonly accepted
   academic name.
2. Do NOT merge labels that represent genuinely different concepts.
3. Return a JSON object with a "mapping" array.  Each element maps one
   original (topic, subtopic) pair to its canonical pair.

Input pairs:
{pairs_json}

Rules:
- Every original pair from the input MUST appear exactly once in the output
  mapping.
- If a pair is already optimal, map it to itself.
- Do NOT invent new topics or subtopics absent from the input.
- Return ONLY valid JSON matching this structure:
{{
  "mapping": [
    {{
      "original_topic": "...",
      "original_subtopic": "...",
      "canonical_topic": "...",
      "canonical_subtopic": "..."
    }}
  ]
}}
""".strip()


def _parse_normalization_response(raw: str) -> dict[tuple[str, str], tuple[str, str]]:
    """
    Parse and validate the LLM normalization response.

    Returns:
        A dict mapping (original_topic, original_subtopic) →
        (canonical_topic, canonical_subtopic).

    Raises:
        ValueError: On invalid or malformed JSON.
    """
    cleaned = _clean_json_text(raw)
    try:
        data = json.loads(cleaned)
    except Exception as exc:
        raise ValueError(
            f"Failed to parse normalization response as JSON: {exc}\n"
            f"Raw: {raw[:300]}"
        ) from exc

    if not isinstance(data, dict) or "mapping" not in data:
        raise ValueError("Normalization response missing 'mapping' key")

    mapping_list = data["mapping"]
    if not isinstance(mapping_list, list):
        raise ValueError("'mapping' must be a JSON array")

    result: dict[tuple[str, str], tuple[str, str]] = {}
    for entry in mapping_list:
        if not isinstance(entry, dict):
            raise ValueError(f"Each mapping entry must be an object, got {type(entry).__name__}")
        for key in (
            "original_topic",
            "original_subtopic",
            "canonical_topic",
            "canonical_subtopic",
        ):
            if key not in entry or not isinstance(entry[key], str):
                raise ValueError(f"Mapping entry missing or invalid field: '{key}'")

        orig = (entry["original_topic"].strip(), entry["original_subtopic"].strip())
        canon = (entry["canonical_topic"].strip(), entry["canonical_subtopic"].strip())

        if not canon[0] or not canon[1]:
            raise ValueError(
                f"Canonical topic/subtopic must not be empty for {orig}"
            )
        result[orig] = canon

    return result


def normalize_topics(
    analyses: list[ChunkAnalysis],
) -> tuple[list[ChunkAnalysis], dict[str, list[str]]]:
    """
    Normalize topic and subtopic labels across all chunk analyses.

    Sends the unique (topic, subtopic) pairs from the per-chunk analyses
    to the LLM via the existing fallback chain and applies the returned
    canonical mapping to produce a new list of ChunkAnalysis objects with
    consistent names.

    The original ``analyses`` list is **not** mutated.

    Args:
        analyses: Per-chunk analyses from ``analyze_chunks()``.

    Returns:
        A tuple of:
          - A new list of ChunkAnalysis with normalized topic/subtopic names.
            Learning objectives, question types, chunk IDs, and pages are
            preserved exactly.
          - A ``topic_hierarchy`` dict mapping each canonical topic to its
            list of canonical subtopics (order preserved, deduplicated).

    Raises:
        RuntimeError: If the LLM normalization call fails entirely.
    """
    # Filter to analyses that actually have topics (skip empty chunks)
    non_empty = [a for a in analyses if a.topic]
    if not non_empty:
        logger.info("No non-empty analyses to normalize; returning as-is")
        return list(analyses), {}

    # If there is only one unique pair, normalization is trivially a no-op
    unique_pairs = {(a.topic, a.subtopic) for a in non_empty}
    if len(unique_pairs) <= 1:
        topic, subtopic = next(iter(unique_pairs))
        hierarchy: dict[str, list[str]] = {topic: [subtopic]}
        logger.info("Single unique topic/subtopic pair — skipping LLM normalization")
        return list(analyses), hierarchy

    prompt = _build_normalization_prompt(non_empty)

    def _validate(raw_text: str) -> None:
        mapping = _parse_normalization_response(raw_text)
        # Every original pair from the analyses must be covered
        for a in non_empty:
            key = (a.topic, a.subtopic)
            if key not in mapping:
                raise ValueError(
                    f"Normalization mapping missing original pair: {key}"
                )

    try:
        raw_output = generate_with_fallback(
            prompt,
            format_schema=NORMALIZATION_SCHEMA,
            validator=_validate,
        )
    except Exception as exc:
        logger.error("Topic normalization LLM call failed: %s", exc)
        raise RuntimeError(f"Topic normalization failed: {exc}") from exc

    mapping = _parse_normalization_response(raw_output)

    # Apply mapping to produce new ChunkAnalysis list
    normalized: list[ChunkAnalysis] = []
    for a in analyses:
        if not a.topic:
            # Preserve empty-chunk analyses unchanged
            normalized.append(copy.deepcopy(a))
            continue
        key = (a.topic, a.subtopic)
        canon = mapping.get(key, key)  # fall back to original if somehow absent
        normalized.append(
            ChunkAnalysis(
                chunk_id=a.chunk_id,
                pages=list(a.pages),
                topic=canon[0],
                subtopic=canon[1],
                learning_objective=a.learning_objective,
                question_types=list(a.question_types),
            )
        )

    # Build topic hierarchy from normalized results
    hierarchy = _build_topic_hierarchy(normalized)

    logger.info(
        "Topic normalization complete: %d unique pairs → %d canonical topics",
        len(unique_pairs),
        len(hierarchy),
    )

    return normalized, hierarchy


def _build_topic_hierarchy(
    analyses: list[ChunkAnalysis],
) -> dict[str, list[str]]:
    """
    Build an ordered topic → [subtopics] hierarchy from analyses.

    Preserves first-seen order and deduplicates subtopics within each topic.
    """
    hierarchy: dict[str, list[str]] = {}
    for a in analyses:
        if not a.topic:
            continue
        if a.topic not in hierarchy:
            hierarchy[a.topic] = []
        if a.subtopic and a.subtopic not in hierarchy[a.topic]:
            hierarchy[a.topic].append(a.subtopic)
    return hierarchy


def analyze_and_normalize_chunks(
    chunks: list[TextChunk],
) -> tuple[list[ChunkAnalysis], list[ChunkAnalysis], dict[str, list[str]]]:
    """
    Full Step-2 pipeline: per-chunk analysis followed by normalization.

    This is the recommended entry point for the generation workflow.

    Args:
        chunks: Text chunks from pdf_service.chunk_pages().

    Returns:
        A tuple of:
          - ``original_analyses``: The raw per-chunk analyses (preserved).
          - ``normalized_analyses``: Analyses with consistent topic labels.
          - ``topic_hierarchy``: Canonical topic → [subtopics] mapping.
    """
    original = analyze_chunks(chunks)
    normalized, hierarchy = normalize_topics(original)
    return original, normalized, hierarchy
