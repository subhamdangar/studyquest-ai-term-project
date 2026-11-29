"""
Metadata-driven MCQ generation and validation for StudyQuest AI.

Replaces full-PDF MCQ generation with chunk-based, metadata-aware generation:
  - Uses the current job's in-memory TextChunk and normalized ChunkAnalysis objects.
  - Distributes the configurable total question count intelligently across
    important concepts rather than assigning a fixed count per chunk.
  - Aligns each question with the chunk's normalized topic, subtopic, learning
    objective, and eligible question types (conceptual, numerical, application,
    interpretation).
  - Grounds questions and answers in the source chunk text.
  - Validates JSON structure and required fields, triggering the multi-provider
    LLM fallback chain (Gemini -> Groq GPT -> Groq Qwen) on invalid responses.
"""

from __future__ import annotations

import json
import logging
import math
import re
from collections import Counter
from typing import Any

from config import DEFAULT_MCQ_COUNT
from services.llm_service import generate_with_fallback
from services.pdf_service import TextChunk
from services.topic_service import VALID_QUESTION_TYPES, ChunkAnalysis

logger = logging.getLogger("studyquest.mcq")

# ---------------------------------------------------------------------------
# Constants & Schema
# ---------------------------------------------------------------------------

VALID_DIFFICULTIES: frozenset[str] = frozenset({"easy", "medium", "hard"})
_DIFFICULTY_CYCLE: tuple[str, ...] = ("easy", "medium", "hard")

MCQ_BATCH_SCHEMA = {
    "type": "object",
    "properties": {
        "questions": {
            "type": "array",
            "items": {
                "type": "object",
                "properties": {
                    "question": {"type": "string"},
                    "options": {
                        "type": "array",
                        "items": {"type": "string"},
                        "minItems": 4,
                        "maxItems": 4,
                    },
                    "correct": {
                        "type": "integer",
                        "minimum": 0,
                        "maximum": 3,
                    },
                    "explanation": {"type": "string"},
                    "question_type": {
                        "type": "string",
                        "enum": sorted(VALID_QUESTION_TYPES),
                    },
                    "difficulty": {
                        "type": "string",
                        "enum": ["easy", "medium", "hard"],
                    },
                },
                "required": [
                    "question",
                    "options",
                    "correct",
                    "explanation",
                    "question_type",
                    "difficulty",
                ],
            },
        },
    },
    "required": ["questions"],
}


# ---------------------------------------------------------------------------
# JSON Cleaning & Validation
# ---------------------------------------------------------------------------

def _clean_json_text(raw_text: str) -> str:
    """
    Extract JSON object or array text from raw LLM output.

    Handles plain JSON, reasoning blocks (<think>...</think>), markdown code
    fences (```json ... ```), and surrounding commentary.
    """
    text = re.sub(r"<think>.*?</think>", "", raw_text, flags=re.DOTALL | re.IGNORECASE)
    text = text.strip()

    # 1. Markdown code fence containing JSON object or array
    fence_match = re.search(
        r"```(?:json)?\s*([\{\[].*[\}\]])\s*```",
        text,
        re.DOTALL | re.IGNORECASE,
    )
    if fence_match:
        return fence_match.group(1).strip()

    # 2. Outermost JSON object or array delimiters
    first_obj = text.find("{")
    last_obj = text.rfind("}")
    first_arr = text.find("[")
    last_arr = text.rfind("]")

    has_obj = first_obj != -1 and last_obj > first_obj
    has_arr = first_arr != -1 and last_arr > first_arr

    if has_obj and (not has_arr or first_obj < first_arr):
        return text[first_obj:last_obj + 1].strip()
    if has_arr:
        return text[first_arr:last_arr + 1].strip()

    return text


def validate_and_build_mcqs(
    raw_response: str,
    chunk: TextChunk,
    analysis: ChunkAnalysis,
    expected_count: int,
) -> list[dict[str, Any]]:
    """
    Parse and validate an LLM MCQ response for a specific chunk and attach
    authoritative metadata from the in-memory chunk and normalized analysis.

    Args:
        raw_response: Raw LLM output string.
        chunk: Source TextChunk.
        analysis: Normalized ChunkAnalysis for this chunk.
        expected_count: Exact number of questions expected for this chunk.

    Returns:
        List of validated MCQ dictionaries with complete metadata.

    Raises:
        ValueError: If JSON is malformed, count mismatches, or any required
            field is missing/invalid.
    """
    cleaned = _clean_json_text(raw_response)
    try:
        parsed = json.loads(cleaned)
    except Exception as exc:
        raise ValueError(
            f"Failed to parse MCQ response as JSON: {exc}\nRaw: {raw_response[:250]}"
        ) from exc

    if isinstance(parsed, dict):
        if "questions" not in parsed:
            raise ValueError("MCQ response object missing 'questions' key")
        raw_questions = parsed["questions"]
    elif isinstance(parsed, list):
        raw_questions = parsed
    else:
        raise ValueError(f"Expected JSON object or array, got {type(parsed).__name__}")

    if not isinstance(raw_questions, list):
        raise ValueError("'questions' must be a JSON array")

    if len(raw_questions) != expected_count:
        raise ValueError(
            f"Expected {expected_count} MCQs for chunk {chunk.chunk_index}, "
            f"but received {len(raw_questions)}"
        )

    eligible_types = {
        qt.strip().lower()
        for qt in analysis.question_types
        if isinstance(qt, str) and qt.strip()
    }

    validated: list[dict[str, Any]] = []
    for idx, item in enumerate(raw_questions, start=1):
        if not isinstance(item, dict):
            raise ValueError(f"MCQ {idx} is not a JSON object")

        q_text = item.get("question")
        if not isinstance(q_text, str) or not q_text.strip():
            raise ValueError(f"MCQ {idx} has missing or empty 'question'")

        raw_options = item.get("options")
        if not isinstance(raw_options, list) or len(raw_options) != 4:
            raise ValueError(f"MCQ {idx} must have exactly 4 options")

        cleaned_options: list[str] = []
        for opt_idx, opt in enumerate(raw_options, start=1):
            if not isinstance(opt, str):
                raise ValueError(f"MCQ {idx} option {opt_idx} must be a string")
            opt_clean = re.sub(r"^[A-Da-d][.)]\s*", "", opt).strip()
            if not opt_clean:
                raise ValueError(f"MCQ {idx} option {opt_idx} is empty")
            cleaned_options.append(opt_clean)

        correct = item.get("correct")
        if isinstance(correct, bool) or not isinstance(correct, int) or correct not in (0, 1, 2, 3):
            raise ValueError(f"MCQ {idx} has invalid 'correct' index: {correct!r}")

        explanation = item.get("explanation")
        if not isinstance(explanation, str) or not explanation.strip():
            raise ValueError(f"MCQ {idx} has missing or empty 'explanation'")

        raw_qtype = item.get("question_type")
        if not isinstance(raw_qtype, str) or not raw_qtype.strip():
            raise ValueError(f"MCQ {idx} has missing or empty 'question_type'")
        qtype = raw_qtype.strip().lower()
        if qtype not in VALID_QUESTION_TYPES:
            raise ValueError(
                f"MCQ {idx} has invalid question_type '{raw_qtype}'. "
                f"Allowed: {sorted(VALID_QUESTION_TYPES)}"
            )
        if eligible_types and qtype not in eligible_types:
            raise ValueError(
                f"MCQ {idx} question_type '{qtype}' is not eligible for chunk "
                f"{chunk.chunk_index} (eligible: {sorted(eligible_types)})"
            )

        raw_diff = item.get("difficulty")
        if not isinstance(raw_diff, str) or not raw_diff.strip():
            raise ValueError(f"MCQ {idx} has missing or empty 'difficulty'")
        difficulty = raw_diff.strip().lower()
        if difficulty not in VALID_DIFFICULTIES:
            raise ValueError(
                f"MCQ {idx} has invalid difficulty '{raw_diff}'. "
                f"Allowed: {sorted(VALID_DIFFICULTIES)}"
            )

        validated.append({
            "question": q_text.strip(),
            "options": cleaned_options,
            "correct": correct,
            "explanation": explanation.strip(),
            "topic": analysis.topic,
            "subtopic": analysis.subtopic,
            "question_type": qtype,
            "difficulty": difficulty,
            "learning_objective": analysis.learning_objective,
            "chunk_id": chunk.chunk_index,
            "pages": list(chunk.pages),
        })

    return validated


# ---------------------------------------------------------------------------
# Pairing & Intelligent Question Distribution
# ---------------------------------------------------------------------------

def _pair_chunks_and_analyses(
    chunks: list[TextChunk],
    analyses: list[ChunkAnalysis],
) -> list[tuple[TextChunk, ChunkAnalysis]]:
    """
    Pair non-empty TextChunks with their corresponding normalized ChunkAnalysis.
    """
    chunk_by_id = {c.chunk_index: c for c in chunks}
    pairs: list[tuple[TextChunk, ChunkAnalysis]] = []

    for analysis in analyses:
        chunk = chunk_by_id.get(analysis.chunk_id)
        if chunk is None:
            logger.warning(
                "Analysis references chunk_id=%d not found in chunks; skipping",
                analysis.chunk_id,
            )
            continue
        if not chunk.text or not chunk.text.strip():
            continue
        if not analysis.topic or not analysis.topic.strip():
            continue
        pairs.append((chunk, analysis))

    return pairs


def _score_chunk_importance(
    chunk: TextChunk,
    analysis: ChunkAnalysis,
    subtopic_freq: Counter[tuple[str, str]],
) -> float:
    """
    Compute a concept-importance weight for a (chunk, analysis) pair.

    Factors:
      - Text substance (diminishing returns via sqrt so huge chunks don't dominate)
      - Question-type versatility & analytical/applied depth
      - Novelty attenuation when multiple chunks share the exact same (topic, subtopic)
    """
    char_count = len(chunk.text.strip())
    text_score = math.sqrt(min(max(char_count, 50), 4000) / 500.0)

    qtypes = {qt.strip().lower() for qt in analysis.question_types}
    type_score = 1.0 + 0.35 * len(qtypes)
    if "numerical" in qtypes:
        type_score += 0.25
    if "application" in qtypes:
        type_score += 0.20
    if "interpretation" in qtypes:
        type_score += 0.20

    freq = max(1, subtopic_freq[(analysis.topic, analysis.subtopic)])
    novelty = 1.0 / math.sqrt(freq)

    return text_score * type_score * novelty


def allocate_question_counts(
    pairs: list[tuple[TextChunk, ChunkAnalysis]],
    num_questions: int,
) -> list[int]:
    """
    Distribute ``num_questions`` intelligently across important concepts.

    Rather than assigning a fixed number of questions per chunk, this function:
      1. Ensures distinct canonical topics are represented first when budget allows.
      2. Allocates remaining questions using a divisor-based priority score
         (weight / (1 + count)) with a coverage boost for unrepresented subtopics.

    Args:
        pairs: Non-empty (TextChunk, ChunkAnalysis) pairs.
        num_questions: Total number of questions to allocate (>= 1).

    Returns:
        List of non-negative integer counts aligned with ``pairs``, summing to
        ``num_questions``.
    """
    if num_questions < 1:
        raise ValueError(f"num_questions must be at least 1, got {num_questions}")
    if not pairs:
        raise ValueError("Cannot allocate questions with no valid chunks/analyses")

    subtopic_freq = Counter((a.topic, a.subtopic) for _, a in pairs)
    weights = [
        _score_chunk_importance(chunk, analysis, subtopic_freq)
        for chunk, analysis in pairs
    ]

    counts = [0] * len(pairs)
    subtopic_counts: Counter[tuple[str, str]] = Counter()

    # Step 1: Represent each distinct canonical topic if budget permits
    topic_best_idx: dict[str, int] = {}
    for idx, (_, analysis) in enumerate(pairs):
        best = topic_best_idx.get(analysis.topic)
        if best is None or weights[idx] > weights[best]:
            topic_best_idx[analysis.topic] = idx

    if num_questions >= len(topic_best_idx):
        # Order topics by their highest-weight chunk descending
        for idx in sorted(topic_best_idx.values(), key=lambda i: weights[i], reverse=True):
            counts[idx] = 1
            subtopic_counts[(pairs[idx][1].topic, pairs[idx][1].subtopic)] += 1

    # Step 2: Allocate remaining questions dynamically by weighted priority
    remaining = num_questions - sum(counts)
    while remaining > 0:
        best_idx = -1
        best_priority = -1.0
        for idx, (_, analysis) in enumerate(pairs):
            sub_key = (analysis.topic, analysis.subtopic)
            coverage_boost = 1.25 if subtopic_counts[sub_key] == 0 else 1.0
            priority = (weights[idx] * coverage_boost) / (1 + counts[idx])
            if priority > best_priority:
                best_priority = priority
                best_idx = idx

        counts[best_idx] += 1
        sub_key = (pairs[best_idx][1].topic, pairs[best_idx][1].subtopic)
        subtopic_counts[sub_key] += 1
        remaining -= 1

    return counts


def _select_targets(
    analysis: ChunkAnalysis,
    count: int,
    difficulty_offset: int,
) -> tuple[list[str], list[str]]:
    """
    Pick balanced target question types (from eligible types) and difficulties
    for a chunk's batch of ``count`` questions.
    """
    eligible = [
        qt.strip().lower()
        for qt in analysis.question_types
        if isinstance(qt, str) and qt.strip().lower() in VALID_QUESTION_TYPES
    ]
    if not eligible:
        eligible = ["conceptual"]

    # Prefer analytical/applied types early alongside conceptual for variety
    priority_order = ("application", "numerical", "interpretation", "conceptual")
    ordered_eligible = [qt for qt in priority_order if qt in eligible]
    for qt in eligible:
        if qt not in ordered_eligible:
            ordered_eligible.append(qt)

    target_types = [ordered_eligible[i % len(ordered_eligible)] for i in range(count)]
    target_difficulties = [
        _DIFFICULTY_CYCLE[(difficulty_offset + i) % len(_DIFFICULTY_CYCLE)]
        for i in range(count)
    ]
    return target_types, target_difficulties


# ---------------------------------------------------------------------------
# Prompt Construction & Per-Chunk Generation
# ---------------------------------------------------------------------------

def _build_chunk_mcq_prompt(
    chunk: TextChunk,
    analysis: ChunkAnalysis,
    count: int,
    target_types: list[str],
    target_difficulties: list[str],
    topic_hierarchy: dict[str, list[str]] | None = None,
) -> str:
    """Build a metadata-aware prompt for generating MCQs from a single chunk."""
    pages_str = ", ".join(map(str, chunk.pages)) if chunk.pages else "unknown"
    eligible_str = ", ".join(analysis.question_types) if analysis.question_types else "conceptual"
    plan_lines = "\n".join(
        f"  - Question {i + 1}: question_type=\"{t}\", difficulty=\"{d}\""
        for i, (t, d) in enumerate(zip(target_types, target_difficulties))
    )

    hierarchy_section = ""
    if topic_hierarchy:
        hierarchy_section = (
            "\nDocument Topic Hierarchy (for context):\n"
            + json.dumps(topic_hierarchy, indent=2)
            + "\n"
        )

    return f"""\
Generate exactly {count} high-quality multiple-choice question(s) from the
following educational text chunk and its normalized curriculum metadata.

Chunk Metadata:
- Source Chunk ID: {chunk.chunk_index}
- Source Pages: {pages_str}
- Topic: {analysis.topic}
- Subtopic: {analysis.subtopic}
- Learning Objective: {analysis.learning_objective}
- Eligible Question Types: {eligible_str}
{hierarchy_section}
Suggested Question Plan (follow these types and difficulties closely):
{plan_lines}

Question Type Definitions:
- "conceptual": Tests definitions, concepts, theoretical principles, or mechanisms.
- "numerical": Requires arithmetic, algebra, formula evaluation, or quantitative calculation based on numbers/formulas in the text.
- "application": Requires applying an algorithm, method, or principle to a concrete or practical scenario.
- "interpretation": Requires analyzing examples, outputs, diagrams described in text, code, or comparative trade-offs.

Strict Rules:
1. Generate EXACTLY {count} question(s).
2. Base every question, option, correct answer, and explanation STRICTLY on the source content below; do NOT invent facts absent from the text.
3. Align questions with the Learning Objective, Topic, and Subtopic above.
4. "question_type" MUST be one of the Eligible Question Types for this chunk ({eligible_str}).
5. "difficulty" MUST be one of: "easy", "medium", "hard".
6. Each question must have EXACTLY 4 distinct options without "A.", "B.", "C.", "D." prefixes.
7. "correct" must be an integer 0, 1, 2, or 3 indexing the single correct option.
8. Return ONLY valid JSON matching:
{{
  "questions": [
    {{
      "question": "...",
      "options": ["...", "...", "...", "..."],
      "correct": 0,
      "explanation": "...",
      "question_type": "{target_types[0]}",
      "difficulty": "{target_difficulties[0]}"
    }}
  ]
}}

Source Content:
\"\"\"
{chunk.text}
\"\"\"
""".strip()


def generate_mcqs_for_chunk(
    chunk: TextChunk,
    analysis: ChunkAnalysis,
    count: int,
    target_types: list[str] | None = None,
    target_difficulties: list[str] | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
) -> list[dict[str, Any]]:
    """
    Generate and validate ``count`` metadata-aware MCQs for a single chunk
    using the multi-provider LLM fallback chain.
    """
    if count < 1:
        return []

    if target_types is None or target_difficulties is None:
        t_types, t_diffs = _select_targets(analysis, count, difficulty_offset=0)
        target_types = target_types or t_types
        target_difficulties = target_difficulties or t_diffs

    prompt = _build_chunk_mcq_prompt(
        chunk=chunk,
        analysis=analysis,
        count=count,
        target_types=target_types,
        target_difficulties=target_difficulties,
        topic_hierarchy=topic_hierarchy,
    )

    def _validate(raw_text: str) -> None:
        validate_and_build_mcqs(raw_text, chunk, analysis, expected_count=count)

    try:
        raw_output = generate_with_fallback(
            prompt,
            format_schema=MCQ_BATCH_SCHEMA,
            validator=_validate,
        )
    except Exception as exc:
        logger.error(
            "Failed to generate %d MCQs for chunk %d: %s",
            count,
            chunk.chunk_index,
            exc,
        )
        raise RuntimeError(
            f"MCQ generation failed for chunk {chunk.chunk_index}: {exc}"
        ) from exc

    return validate_and_build_mcqs(raw_output, chunk, analysis, expected_count=count)


# ---------------------------------------------------------------------------
# Public Entry Point
# ---------------------------------------------------------------------------

def generate_mcqs(
    chunks: list[TextChunk],
    analyses: list[ChunkAnalysis],
    num_questions: int = DEFAULT_MCQ_COUNT,
    topic_hierarchy: dict[str, list[str]] | None = None,
) -> list[dict[str, Any]]:
    """
    Generate metadata-driven MCQs from in-memory chunks and normalized topic
    metadata.

    Args:
        chunks: In-memory TextChunk list from pdf_service.chunk_pages().
        analyses: In-memory normalized ChunkAnalysis list from topic_service.
        num_questions: Total number of MCQs to generate (default: 10).
        topic_hierarchy: Optional normalized topic -> [subtopics] dictionary.

    Returns:
        A list of ``num_questions`` validated MCQ dicts with full metadata.

    Raises:
        ValueError: On invalid arguments or no usable chunks/analyses.
        RuntimeError: If LLM generation fails across all fallback providers.
    """
    if isinstance(num_questions, bool) or not isinstance(num_questions, int) or num_questions < 1:
        raise ValueError(f"num_questions must be a positive integer, got {num_questions!r}")

    pairs = _pair_chunks_and_analyses(chunks, analyses)
    if not pairs:
        raise ValueError("No valid non-empty chunks with topic analyses available for MCQ generation")

    counts = allocate_question_counts(pairs, num_questions)
    logger.info(
        "Generating %d metadata-driven MCQs across %d chunks (allocation=%s)",
        num_questions,
        len(pairs),
        [(pairs[i][0].chunk_index, counts[i]) for i in range(len(pairs)) if counts[i] > 0],
    )

    all_mcqs: list[dict[str, Any]] = []
    difficulty_offset = 0

    for (chunk, analysis), count in zip(pairs, counts):
        if count <= 0:
            continue
        target_types, target_difficulties = _select_targets(
            analysis, count, difficulty_offset=difficulty_offset
        )
        difficulty_offset += count

        chunk_mcqs = generate_mcqs_for_chunk(
            chunk=chunk,
            analysis=analysis,
            count=count,
            target_types=target_types,
            target_difficulties=target_difficulties,
            topic_hierarchy=topic_hierarchy,
        )
        all_mcqs.extend(chunk_mcqs)

    if len(all_mcqs) != num_questions:
        raise RuntimeError(
            f"Expected {num_questions} total MCQs but generated {len(all_mcqs)}"
        )

    logger.info("Successfully generated %d metadata-driven MCQs", len(all_mcqs))
    return all_mcqs
