"""
Question Quality Validation Service (Step 4) for StudyQuest AI.

Implements a three-stage validation and refinement pipeline:
  4A. Rule-based structural & metadata alignment validation.
  4B. LLM-based semantic validation (solve-first, grounding, clarity,
      distractors, single correct answer, explanation, difficulty, type).
  4C. Automatic repair (max 2 attempts per question), full revalidation, and
      bounded replacement generation to meet the requested question count.
  4D. Detailed reporting (decisions, reasons, repairs, scores, summary stats).
"""

from __future__ import annotations

import copy
import json
import logging
import re
from dataclasses import asdict, dataclass, field
from typing import Any

from config import MAX_REGENERATION_ATTEMPTS, MAX_REPAIR_ATTEMPTS
from services.llm_service import generate_with_fallback
from services.mcq_service import (
    VALID_DIFFICULTIES,
    _clean_json_text,
    _pair_chunks_and_analyses,
    _select_targets,
    allocate_question_counts,
    generate_mcqs_for_chunk,
)
from services.pdf_service import TextChunk
from services.topic_service import VALID_QUESTION_TYPES, ChunkAnalysis

logger = logging.getLogger("studyquest.validation")

# ---------------------------------------------------------------------------
# Constants & JSON Schemas
# ---------------------------------------------------------------------------

VALID_DECISIONS: frozenset[str] = frozenset({"accept", "repair", "reject"})

REQUIRED_MCQ_FIELDS: tuple[str, ...] = (
    "question",
    "options",
    "correct",
    "explanation",
    "topic",
    "subtopic",
    "question_type",
    "difficulty",
    "learning_objective",
    "chunk_id",
    "pages",
)

SEMANTIC_VALIDATION_SCHEMA = {
    "type": "object",
    "properties": {
        "independent_reasoning": {"type": "string"},
        "solved_answer_index": {
            "type": "integer",
            "minimum": -1,
            "maximum": 3,
        },
        "answer_matches_generated": {"type": "boolean"},
        "is_grounded_in_source": {"type": "boolean"},
        "is_clear_and_unambiguous": {"type": "boolean"},
        "has_single_correct_answer": {"type": "boolean"},
        "distractor_quality_ok": {"type": "boolean"},
        "explanation_consistent": {"type": "boolean"},
        "difficulty_accurate": {"type": "boolean"},
        "question_type_accurate": {"type": "boolean"},
        "is_verifiable": {"type": "boolean"},
        "quality_score": {
            "type": "number",
            "minimum": 0.0,
            "maximum": 1.0,
        },
        "decision": {
            "type": "string",
            "enum": ["accept", "repair", "reject"],
        },
        "reasons": {
            "type": "array",
            "items": {"type": "string"},
        },
    },
    "required": [
        "independent_reasoning",
        "solved_answer_index",
        "answer_matches_generated",
        "is_grounded_in_source",
        "is_clear_and_unambiguous",
        "has_single_correct_answer",
        "distractor_quality_ok",
        "explanation_consistent",
        "difficulty_accurate",
        "question_type_accurate",
        "is_verifiable",
        "quality_score",
        "decision",
        "reasons",
    ],
}

REPAIR_SCHEMA = {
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
        "repair_summary": {"type": "string"},
    },
    "required": [
        "question",
        "options",
        "correct",
        "explanation",
        "question_type",
        "difficulty",
        "repair_summary",
    ],
}


# ---------------------------------------------------------------------------
# Data Structures
# ---------------------------------------------------------------------------

@dataclass
class RuleValidationResult:
    """Result from Stage 4A rule-based structural and metadata validation."""
    passed: bool
    issues: list[str] = field(default_factory=list)


@dataclass
class SemanticValidationResult:
    """Result from Stage 4B LLM-based solve-first semantic validation."""
    decision: str
    independent_reasoning: str = ""
    solved_answer_index: int = -1
    answer_matches_generated: bool = False
    is_grounded_in_source: bool = False
    is_clear_and_unambiguous: bool = False
    has_single_correct_answer: bool = False
    distractor_quality_ok: bool = False
    explanation_consistent: bool = False
    difficulty_accurate: bool = False
    question_type_accurate: bool = False
    is_verifiable: bool = False
    quality_score: float = 0.0
    reasons: list[str] = field(default_factory=list)

    def to_dict(self) -> dict[str, Any]:
        """Serialize semantic evaluation fields for reporting."""
        return asdict(self)


@dataclass
class ValidationPipelineResult:
    """Complete Stage 4 validation output and audit report."""
    accepted_questions: list[dict[str, Any]]
    rejected_questions: list[dict[str, Any]]
    decisions: list[dict[str, Any]]
    summary: dict[str, Any]
    shortfall: int

    def to_report_dict(self) -> dict[str, Any]:
        """Return report dictionary for latest_validation.json export."""
        return {
            "summary": dict(self.summary),
            "decisions": list(self.decisions),
        }


# ---------------------------------------------------------------------------
# Stage 4A — Rule-Based Validation
# ---------------------------------------------------------------------------

def validate_question_rules(
    mcq: dict[str, Any],
    chunk_by_id: dict[int, TextChunk],
    analysis_by_id: dict[int, ChunkAnalysis],
    allow_topic_only: bool = False,
) -> RuleValidationResult:
    """
    Validate an MCQ's structural integrity and alignment with source chunk
    and normalized metadata (Stage 4A).
    """
    issues: list[str] = []

    if not isinstance(mcq, dict):
        return RuleValidationResult(passed=False, issues=["MCQ entry is not a dictionary."])

    missing = [f for f in REQUIRED_MCQ_FIELDS if f not in mcq]
    if missing:
        issues.append(f"Missing required field(s): {', '.join(missing)}.")

    q_text = mcq.get("question")
    if not isinstance(q_text, str) or not q_text.strip():
        issues.append("Field 'question' must be a non-empty string.")

    explanation = mcq.get("explanation")
    if not isinstance(explanation, str) or not explanation.strip():
        issues.append("Field 'explanation' must be a non-empty string.")

    options = mcq.get("options")
    if not isinstance(options, list) or len(options) != 4:
        issues.append("Field 'options' must be a list of exactly 4 items.")
    else:
        normalized_opts: list[str] = []
        for idx, opt in enumerate(options, start=1):
            if not isinstance(opt, str) or not opt.strip():
                issues.append(f"Option {idx} must be a non-empty string.")
            else:
                normalized_opts.append(opt.strip().lower())
        if len(normalized_opts) == 4 and len(set(normalized_opts)) != 4:
            issues.append("Options must contain 4 unique choices.")

    correct = mcq.get("correct")
    if isinstance(correct, bool) or not isinstance(correct, int) or correct not in (0, 1, 2, 3):
        issues.append(f"Field 'correct' must be an integer 0-3, got {correct!r}.")

    raw_qtype = mcq.get("question_type")
    qtype = raw_qtype.strip().lower() if isinstance(raw_qtype, str) else ""
    if qtype not in VALID_QUESTION_TYPES:
        issues.append(
            f"Invalid question_type {raw_qtype!r}; allowed: {sorted(VALID_QUESTION_TYPES)}."
        )

    raw_diff = mcq.get("difficulty")
    difficulty = raw_diff.strip().lower() if isinstance(raw_diff, str) else ""
    if difficulty not in VALID_DIFFICULTIES:
        issues.append(
            f"Invalid difficulty {raw_diff!r}; allowed: {sorted(VALID_DIFFICULTIES)}."
        )

    chunk_id = mcq.get("chunk_id")
    if isinstance(chunk_id, bool) or not isinstance(chunk_id, int):
        issues.append(f"Field 'chunk_id' must be an integer, got {chunk_id!r}.")
        return RuleValidationResult(passed=False, issues=issues)

    source_chunk = chunk_by_id.get(chunk_id)
    analysis = analysis_by_id.get(chunk_id)
    if source_chunk is None or analysis is None:
        issues.append(f"chunk_id={chunk_id} not found in current job's chunks/analyses.")
        return RuleValidationResult(passed=False, issues=issues)

    if not source_chunk.text or not source_chunk.text.strip():
        issues.append(f"Source chunk {chunk_id} has empty text.")

    pages = mcq.get("pages")
    if (
        not isinstance(pages, list)
        or any(isinstance(p, bool) or not isinstance(p, int) for p in pages)
        or sorted(pages) != sorted(source_chunk.pages)
    ):
        issues.append(
            f"Field 'pages' {pages!r} does not match source chunk pages {source_chunk.pages!r}."
        )

    topic = mcq.get("topic")
    if not isinstance(topic, str) or not topic.strip() or topic.strip() != analysis.topic:
        issues.append(
            f"Topic {topic!r} does not match normalized chunk topic {analysis.topic!r}."
        )

    subtopic = mcq.get("subtopic")
    if (
        not isinstance(subtopic, str)
        or (not subtopic.strip() and not (allow_topic_only and analysis.subtopic == ""))
        or subtopic.strip() != analysis.subtopic
    ):
        issues.append(
            f"Subtopic {subtopic!r} does not match normalized chunk subtopic {analysis.subtopic!r}."
        )

    learning_objective = mcq.get("learning_objective")
    if (
        not isinstance(learning_objective, str)
        or not learning_objective.strip()
        or learning_objective.strip() != analysis.learning_objective
    ):
        issues.append(
            "Learning objective does not match normalized chunk learning_objective."
        )

    eligible_types = {
        qt.strip().lower()
        for qt in analysis.question_types
        if isinstance(qt, str) and qt.strip()
    }
    if eligible_types and qtype in VALID_QUESTION_TYPES and qtype not in eligible_types:
        issues.append(
            f"question_type '{qtype}' is not in chunk's eligible types {sorted(eligible_types)}."
        )

    return RuleValidationResult(passed=len(issues) == 0, issues=issues)


# ---------------------------------------------------------------------------
# Stage 4B — LLM-Based Semantic Validation
# ---------------------------------------------------------------------------

def _build_semantic_validation_prompt(
    mcq: dict[str, Any],
    source_chunk: TextChunk,
    analysis: ChunkAnalysis,
) -> str:
    """
    Construct a solve-first semantic validation prompt for a single MCQ.
    """
    options_block = "\n".join(
        f"  [{i}] {opt}" for i, opt in enumerate(mcq.get("options", []))
    )
    pages_str = ", ".join(map(str, source_chunk.pages)) if source_chunk.pages else "unknown"
    eligible_str = ", ".join(analysis.question_types) if analysis.question_types else "conceptual"

    return f"""\
You are a strict academic assessment reviewer. Evaluate the following multiple-choice
question against its source text chunk and curriculum metadata.

IMPORTANT PROTOCOL — FOLLOW IN ORDER:
Step 1 (Independent Solve):
  Read ONLY the Source Content and the Question + Options below.
  Independently solve the question from the Source Content BEFORE comparing with
  the generated answer index or explanation.
  - Write your step-by-step derivation/reasoning in "independent_reasoning".
  - Set "solved_answer_index" to 0, 1, 2, or 3 for the single clearly correct option.
  - If the question cannot be solved/verified strictly from the Source Content, or
    multiple/zero options are defensibly correct, set "solved_answer_index" to -1
    and "is_verifiable" to false.

Step 2 (Compare & Evaluate Quality):
  Compare your independently solved answer with the Generated Metadata below:
  - "answer_matches_generated": true iff solved_answer_index == Generated Answer Index.
  - "is_grounded_in_source": true iff question, correct answer, and explanation rely ONLY on the source content.
  - "is_clear_and_unambiguous": true iff wording is clear and unambiguous.
  - "has_single_correct_answer": true iff exactly one of the 4 options is correct.
  - "distractor_quality_ok": true iff the 3 distractors are plausible, distinct, and clearly incorrect.
  - "explanation_consistent": true iff the explanation accurately justifies the correct option index and matches the math/logic.
  - "difficulty_accurate": true iff "{mcq.get('difficulty')}" accurately reflects the cognitive/computational effort.
  - "question_type_accurate": true iff "{mcq.get('question_type')}" accurately describes the question and is in [{eligible_str}].
  - "is_verifiable": true iff the question can be definitively verified from the source content alone.
  - "quality_score": float in [0.0, 1.0] reflecting overall quality.

Step 3 (Decision):
  - "accept": ALL checks above are true and solved_answer_index == Generated Answer Index.
  - "repair": The question is grounded in the source content and salvageable, but has
    fixable flaws (e.g., wrong answer index, explanation mismatch, weak distractor,
    minor ambiguity, inaccurate difficulty or question_type).
  - "reject": Unverifiable, ungrounded in source content, nonsensical, or fundamentally flawed.
    If uncertain or unable to verify from source content, ALWAYS choose "reject".

Source Chunk Metadata:
- Chunk ID: {source_chunk.chunk_index}
- Source Pages: {pages_str}
- Topic: {analysis.topic}
- Subtopic: {analysis.subtopic}
- Learning Objective: {analysis.learning_objective}
- Eligible Question Types: {eligible_str}

Source Content:
\"\"\"
{source_chunk.text}
\"\"\"

MCQ Question & Options:
Question: {mcq.get('question')}
Options:
{options_block}

Generated Metadata to Audit (audit AFTER solving Step 1):
- Generated Answer Index: {mcq.get('correct')}
- Generated Explanation: {mcq.get('explanation')}
- Claimed Question Type: {mcq.get('question_type')}
- Claimed Difficulty: {mcq.get('difficulty')}

Return ONLY valid JSON matching the required schema.
""".strip()


def _parse_semantic_validation_response(
    raw_text: str,
    generated_correct: int,
) -> SemanticValidationResult:
    """
    Parse, validate, and enforce safety invariants on the LLM semantic
    validation JSON output.
    """
    cleaned = _clean_json_text(raw_text)
    try:
        data = json.loads(cleaned)
    except Exception as exc:
        raise ValueError(
            f"Failed to parse semantic validation response as JSON: {exc}\n"
            f"Raw: {raw_text[:250]}"
        ) from exc

    if not isinstance(data, dict):
        raise ValueError(f"Expected JSON object, got {type(data).__name__}")

    required_keys = set(SEMANTIC_VALIDATION_SCHEMA["required"])
    missing = sorted(required_keys - set(data.keys()))
    if missing:
        raise ValueError(f"Semantic validation response missing keys: {missing}")

    reasoning = data["independent_reasoning"]
    if not isinstance(reasoning, str) or not reasoning.strip():
        raise ValueError("'independent_reasoning' must be a non-empty string")

    solved_idx = data["solved_answer_index"]
    if isinstance(solved_idx, bool) or not isinstance(solved_idx, int) or solved_idx not in (-1, 0, 1, 2, 3):
        raise ValueError(f"Invalid 'solved_answer_index': {solved_idx!r}")

    bool_fields = (
        "answer_matches_generated",
        "is_grounded_in_source",
        "is_clear_and_unambiguous",
        "has_single_correct_answer",
        "distractor_quality_ok",
        "explanation_consistent",
        "difficulty_accurate",
        "question_type_accurate",
        "is_verifiable",
    )
    for bf in bool_fields:
        if not isinstance(data[bf], bool):
            raise ValueError(f"Field '{bf}' must be a boolean, got {type(data[bf]).__name__}")

    score = data["quality_score"]
    if isinstance(score, bool) or not isinstance(score, (int, float)) or not (0.0 <= float(score) <= 1.0):
        raise ValueError(f"Field 'quality_score' must be in [0.0, 1.0], got {score!r}")

    raw_decision = data["decision"]
    if not isinstance(raw_decision, str) or raw_decision.strip().lower() not in VALID_DECISIONS:
        raise ValueError(f"Invalid decision {raw_decision!r}; expected one of {sorted(VALID_DECISIONS)}")
    decision = raw_decision.strip().lower()

    raw_reasons = data["reasons"]
    if not isinstance(raw_reasons, list) or any(not isinstance(r, str) for r in raw_reasons):
        raise ValueError("Field 'reasons' must be a list of strings")
    reasons = [r.strip() for r in raw_reasons if r.strip()]

    # Deterministic safety invariants — uncertain/unverifiable or mismatched
    # questions must NEVER be accepted.
    is_verifiable = data["is_verifiable"]
    is_grounded = data["is_grounded_in_source"]
    answer_matches = (solved_idx == generated_correct) and data["answer_matches_generated"]

    if not is_verifiable or solved_idx == -1 or not is_grounded:
        if decision != "reject":
            decision = "reject"
            reasons.append(
                "Question is ungrounded, unverifiable, or cannot be solved unambiguously from source content."
            )
    else:
        failed_checks: list[str] = []
        if solved_idx != generated_correct:
            failed_checks.append(
                f"Generated answer index {generated_correct} does not match independently solved index {solved_idx}."
            )
        if not data["explanation_consistent"]:
            failed_checks.append("Explanation is inconsistent with the correct option or calculation.")
        if not data["is_clear_and_unambiguous"]:
            failed_checks.append("Question wording is unclear or ambiguous.")
        if not data["has_single_correct_answer"]:
            failed_checks.append("Question does not have a single unambiguous correct answer.")
        if not data["distractor_quality_ok"]:
            failed_checks.append("One or more distractors are weak, implausible, or overlapping.")
        if not data["difficulty_accurate"]:
            failed_checks.append("Assigned difficulty label does not match actual question complexity.")
        if not data["question_type_accurate"]:
            failed_checks.append("Assigned question_type does not match the question.")

        if failed_checks and decision == "accept":
            decision = "repair"
            for msg in failed_checks:
                if msg not in reasons:
                    reasons.append(msg)

    if decision in ("repair", "reject") and not reasons:
        reasons.append(f"Semantic validation returned '{decision}'.")

    return SemanticValidationResult(
        decision=decision,
        independent_reasoning=reasoning.strip(),
        solved_answer_index=solved_idx,
        answer_matches_generated=answer_matches,
        is_grounded_in_source=is_grounded,
        is_clear_and_unambiguous=data["is_clear_and_unambiguous"],
        has_single_correct_answer=data["has_single_correct_answer"],
        distractor_quality_ok=data["distractor_quality_ok"],
        explanation_consistent=data["explanation_consistent"],
        difficulty_accurate=data["difficulty_accurate"],
        question_type_accurate=data["question_type_accurate"],
        is_verifiable=is_verifiable,
        quality_score=round(float(score), 4),
        reasons=reasons,
    )


def validate_question_semantics(
    mcq: dict[str, Any],
    source_chunk: TextChunk,
    analysis: ChunkAnalysis,
) -> SemanticValidationResult:
    """
    Run Stage 4B LLM-based semantic validation on a single MCQ.

    Uses the existing LLM fallback chain and treats provider failures or
    unverifiable questions as rejected rather than accepting them.
    """
    prompt = _build_semantic_validation_prompt(mcq, source_chunk, analysis)
    generated_correct = mcq.get("correct", -1)

    def _validate(raw_text: str) -> None:
        _parse_semantic_validation_response(raw_text, generated_correct)

    try:
        raw_output = generate_with_fallback(
            prompt,
            format_schema=SEMANTIC_VALIDATION_SCHEMA,
            validator=_validate,
        )
    except Exception as exc:
        logger.error(
            "Semantic validation failed across all LLM providers for chunk %s: %s",
            source_chunk.chunk_index,
            exc,
        )
        return SemanticValidationResult(
            decision="reject",
            independent_reasoning="",
            solved_answer_index=-1,
            answer_matches_generated=False,
            is_grounded_in_source=False,
            is_verifiable=False,
            quality_score=0.0,
            reasons=[f"Semantic validation failed due to LLM provider error: {exc}"],
        )

    return _parse_semantic_validation_response(raw_output, generated_correct)


# ---------------------------------------------------------------------------
# Stage 4C — Repair & Revalidation
# ---------------------------------------------------------------------------

def _build_repair_prompt(
    mcq: dict[str, Any],
    source_chunk: TextChunk,
    analysis: ChunkAnalysis,
    issues: list[str],
    semantic_result: SemanticValidationResult | None = None,
) -> str:
    """Construct a targeted repair prompt preserving source grounding."""
    eligible_str = ", ".join(analysis.question_types) if analysis.question_types else "conceptual"
    issues_block = "\n".join(f"  - {issue}" for issue in issues)
    semantic_hint = ""
    if semantic_result is not None:
        semantic_hint = (
            f"\nAuditor Independent Solution (solved_answer_index={semantic_result.solved_answer_index}):\n"
            f"{semantic_result.independent_reasoning}\n"
        )

    return f"""\
Repair the following multiple-choice question so it satisfies ALL quality and
grounding standards while remaining strictly based on the Source Content below.

Detected Issues to Fix:
{issues_block}
{semantic_hint}
Authoritative Chunk Metadata:
- Topic: {analysis.topic}
- Subtopic: {analysis.subtopic}
- Learning Objective: {analysis.learning_objective}
- Eligible Question Types: {eligible_str}

Current MCQ:
{json.dumps({
    "question": mcq.get("question"),
    "options": mcq.get("options"),
    "correct": mcq.get("correct"),
    "explanation": mcq.get("explanation"),
    "question_type": mcq.get("question_type"),
    "difficulty": mcq.get("difficulty"),
}, indent=2)}

Repair Rules:
1. Fix all detected issues (e.g., set "correct" to the truly correct 0-3 index, rewrite inconsistent explanations, remove ambiguity, strengthen weak distractors, or correct difficulty/question_type).
2. Keep the question strictly grounded in the Source Content below.
3. Provide EXACTLY 4 unique, non-empty options without "A.", "B.", "C.", "D." prefixes.
4. "question_type" MUST be one of [{eligible_str}].
5. "difficulty" MUST be one of: "easy", "medium", "hard".
6. Include a brief "repair_summary" describing what was fixed.
7. Return ONLY valid JSON matching the schema.

Source Content:
\"\"\"
{source_chunk.text}
\"\"\"
""".strip()


def _parse_and_build_repaired_mcq(
    raw_text: str,
    source_chunk: TextChunk,
    analysis: ChunkAnalysis,
) -> tuple[dict[str, Any], str]:
    """Parse and structurally validate a repaired MCQ response."""
    cleaned = _clean_json_text(raw_text)
    try:
        data = json.loads(cleaned)
    except Exception as exc:
        raise ValueError(f"Failed to parse repair response as JSON: {exc}") from exc

    if not isinstance(data, dict):
        raise ValueError(f"Expected JSON object from repair LLM, got {type(data).__name__}")

    q_text = data.get("question")
    if not isinstance(q_text, str) or not q_text.strip():
        raise ValueError("Repaired MCQ has missing or empty 'question'")

    raw_options = data.get("options")
    if not isinstance(raw_options, list) or len(raw_options) != 4:
        raise ValueError("Repaired MCQ must have exactly 4 options")

    cleaned_options: list[str] = []
    for opt in raw_options:
        if not isinstance(opt, str):
            raise ValueError("Repaired MCQ option must be a string")
        opt_clean = re.sub(r"^[A-Da-d][.)]\s*", "", opt).strip()
        if not opt_clean:
            raise ValueError("Repaired MCQ contains an empty option")
        cleaned_options.append(opt_clean)

    if len({o.lower() for o in cleaned_options}) != 4:
        raise ValueError("Repaired MCQ options must be 4 unique choices")

    correct = data.get("correct")
    if isinstance(correct, bool) or not isinstance(correct, int) or correct not in (0, 1, 2, 3):
        raise ValueError(f"Repaired MCQ has invalid 'correct' index: {correct!r}")

    explanation = data.get("explanation")
    if not isinstance(explanation, str) or not explanation.strip():
        raise ValueError("Repaired MCQ has missing or empty 'explanation'")

    raw_qtype = data.get("question_type")
    if not isinstance(raw_qtype, str) or not raw_qtype.strip():
        raise ValueError("Repaired MCQ missing 'question_type'")
    qtype = raw_qtype.strip().lower()
    if qtype not in VALID_QUESTION_TYPES:
        raise ValueError(f"Repaired MCQ invalid question_type '{raw_qtype}'")

    eligible_types = {
        qt.strip().lower()
        for qt in analysis.question_types
        if isinstance(qt, str) and qt.strip()
    }
    if eligible_types and qtype not in eligible_types:
        raise ValueError(
            f"Repaired MCQ question_type '{qtype}' is not eligible for chunk "
            f"{source_chunk.chunk_index} ({sorted(eligible_types)})"
        )

    raw_diff = data.get("difficulty")
    if not isinstance(raw_diff, str) or raw_diff.strip().lower() not in VALID_DIFFICULTIES:
        raise ValueError(f"Repaired MCQ has invalid difficulty: {raw_diff!r}")
    difficulty = raw_diff.strip().lower()

    repair_summary = data.get("repair_summary")
    if not isinstance(repair_summary, str) or not repair_summary.strip():
        raise ValueError("Repaired MCQ missing 'repair_summary'")

    repaired_mcq = {
        "question": q_text.strip(),
        "options": cleaned_options,
        "correct": correct,
        "explanation": explanation.strip(),
        "topic": analysis.topic,
        "subtopic": analysis.subtopic,
        "question_type": qtype,
        "difficulty": difficulty,
        "learning_objective": analysis.learning_objective,
        "chunk_id": source_chunk.chunk_index,
        "pages": list(source_chunk.pages),
    }
    return repaired_mcq, repair_summary.strip()


def repair_question(
    mcq: dict[str, Any],
    source_chunk: TextChunk,
    analysis: ChunkAnalysis,
    issues: list[str],
    semantic_result: SemanticValidationResult | None = None,
) -> tuple[dict[str, Any], str]:
    """
    Attempt to repair a single MCQ using the LLM fallback chain.
    """
    prompt = _build_repair_prompt(
        mcq=mcq,
        source_chunk=source_chunk,
        analysis=analysis,
        issues=issues,
        semantic_result=semantic_result,
    )

    def _validate(raw_text: str) -> None:
        _parse_and_build_repaired_mcq(raw_text, source_chunk, analysis)

    raw_output = generate_with_fallback(
        prompt,
        format_schema=REPAIR_SCHEMA,
        validator=_validate,
    )
    return _parse_and_build_repaired_mcq(raw_output, source_chunk, analysis)


# ---------------------------------------------------------------------------
# Full Pipeline: Validate -> Repair (<=2x) -> Revalidate -> Regenerate
# ---------------------------------------------------------------------------

def _validate_single_candidate(
    mcq: dict[str, Any],
    question_index: int,
    origin: str,
    chunk_by_id: dict[int, TextChunk],
    analysis_by_id: dict[int, ChunkAnalysis],
    max_repair_attempts: int,
) -> tuple[bool, dict[str, Any], dict[str, Any]]:
    """
    Execute 4A -> 4B -> 4C (up to max_repair_attempts) for one MCQ candidate.

    Returns:
        (accepted_bool, final_mcq_dict, decision_record_dict)
    """
    current_mcq = copy.deepcopy(mcq)
    rule_res = validate_question_rules(current_mcq, chunk_by_id, analysis_by_id)

    chunk_id = current_mcq.get("chunk_id")
    source_chunk = chunk_by_id.get(chunk_id) if isinstance(chunk_id, int) and not isinstance(chunk_id, bool) else None
    analysis = analysis_by_id.get(chunk_id) if isinstance(chunk_id, int) and not isinstance(chunk_id, bool) else None

    # Cannot repair or semantically validate if source chunk/metadata is missing
    if source_chunk is None or analysis is None:
        record = {
            "question_index": question_index,
            "origin": origin,
            "question": current_mcq.get("question", ""),
            "chunk_id": chunk_id,
            "pages": current_mcq.get("pages", []),
            "topic": current_mcq.get("topic", ""),
            "subtopic": current_mcq.get("subtopic", ""),
            "initial_decision": "reject",
            "final_status": "rejected",
            "repair_attempts": 0,
            "rule_issues": rule_res.issues,
            "reasons": rule_res.issues,
            "repairs_applied": [],
            "semantic_evaluation": None,
        }
        return False, current_mcq, record

    semantic_res: SemanticValidationResult | None = None
    repairs_applied: list[str] = []
    repair_attempts = 0

    if rule_res.passed:
        semantic_res = validate_question_semantics(current_mcq, source_chunk, analysis)
        initial_decision = semantic_res.decision
        current_reasons = list(semantic_res.reasons)
    else:
        initial_decision = "repair"
        current_reasons = list(rule_res.issues)

    # Immediate accept
    if rule_res.passed and semantic_res is not None and semantic_res.decision == "accept":
        record = {
            "question_index": question_index,
            "origin": origin,
            "question": current_mcq["question"],
            "chunk_id": source_chunk.chunk_index,
            "pages": list(source_chunk.pages),
            "topic": analysis.topic,
            "subtopic": analysis.subtopic,
            "initial_decision": "accept",
            "final_status": "accepted",
            "repair_attempts": 0,
            "rule_issues": [],
            "reasons": semantic_res.reasons,
            "repairs_applied": [],
            "semantic_evaluation": semantic_res.to_dict(),
        }
        return True, current_mcq, record

    # Immediate reject (e.g., unverifiable, ungrounded, or provider error)
    if semantic_res is not None and semantic_res.decision == "reject":
        record = {
            "question_index": question_index,
            "origin": origin,
            "question": current_mcq.get("question", ""),
            "chunk_id": source_chunk.chunk_index,
            "pages": list(source_chunk.pages),
            "topic": analysis.topic,
            "subtopic": analysis.subtopic,
            "initial_decision": "reject",
            "final_status": "rejected",
            "repair_attempts": 0,
            "rule_issues": rule_res.issues,
            "reasons": current_reasons,
            "repairs_applied": [],
            "semantic_evaluation": semantic_res.to_dict(),
        }
        return False, current_mcq, record

    # Stage 4C: Bounded repair + full revalidation loop
    while repair_attempts < max_repair_attempts:
        repair_attempts += 1
        try:
            repaired_mcq, repair_summary = repair_question(
                mcq=current_mcq,
                source_chunk=source_chunk,
                analysis=analysis,
                issues=current_reasons,
                semantic_result=semantic_res,
            )
            repairs_applied.append(repair_summary)
            current_mcq = repaired_mcq
        except Exception as exc:
            err_msg = f"Repair attempt {repair_attempts} failed: {exc}"
            logger.warning("Chunk %d question %d %s", source_chunk.chunk_index, question_index, err_msg)
            current_reasons.append(err_msg)
            break

        # Revalidate through BOTH 4A and 4B
        rule_res = validate_question_rules(current_mcq, chunk_by_id, analysis_by_id)
        if not rule_res.passed:
            current_reasons = list(rule_res.issues)
            semantic_res = None
            continue

        semantic_res = validate_question_semantics(current_mcq, source_chunk, analysis)
        current_reasons = list(semantic_res.reasons)

        if semantic_res.decision == "accept":
            record = {
                "question_index": question_index,
                "origin": origin,
                "question": current_mcq["question"],
                "chunk_id": source_chunk.chunk_index,
                "pages": list(source_chunk.pages),
                "topic": analysis.topic,
                "subtopic": analysis.subtopic,
                "initial_decision": initial_decision,
                "final_status": "repaired",
                "repair_attempts": repair_attempts,
                "rule_issues": [],
                "reasons": current_reasons,
                "repairs_applied": repairs_applied,
                "semantic_evaluation": semantic_res.to_dict(),
            }
            return True, current_mcq, record

        if semantic_res.decision == "reject":
            break

    # Exhausted repair attempts or rejected after repair
    record = {
        "question_index": question_index,
        "origin": origin,
        "question": current_mcq.get("question", ""),
        "chunk_id": source_chunk.chunk_index,
        "pages": list(source_chunk.pages),
        "topic": analysis.topic,
        "subtopic": analysis.subtopic,
        "initial_decision": initial_decision,
        "final_status": "rejected",
        "repair_attempts": repair_attempts,
        "rule_issues": rule_res.issues,
        "reasons": current_reasons,
        "repairs_applied": repairs_applied,
        "semantic_evaluation": semantic_res.to_dict() if semantic_res else None,
    }
    return False, current_mcq, record


def validate_and_refine_mcqs(
    mcqs: list[dict[str, Any]],
    chunks: list[TextChunk],
    analyses: list[ChunkAnalysis],
    target_count: int | None = None,
    topic_hierarchy: dict[str, list[str]] | None = None,
    max_repair_attempts: int = MAX_REPAIR_ATTEMPTS,
    max_regeneration_attempts: int = MAX_REGENERATION_ATTEMPTS,
    trim_to_target: bool = True,
) -> ValidationPipelineResult:
    """
    Execute the complete Step 4 validation, repair, and replacement pipeline.

    Uses the current job's in-memory ``chunks`` and normalized ``analyses``
    directly (never reads shared JSON files).
    """
    requested_count = target_count if target_count is not None else len(mcqs)
    if requested_count < 0:
        raise ValueError(f"target_count must be non-negative, got {requested_count}")

    chunk_by_id = {c.chunk_index: c for c in chunks}
    analysis_by_id = {a.chunk_id: a for a in analyses}

    accepted_questions: list[dict[str, Any]] = []
    rejected_questions: list[dict[str, Any]] = []
    decisions: list[dict[str, Any]] = []

    accepted_directly_count = 0
    repaired_and_accepted_count = 0
    regenerated_and_accepted_count = 0
    total_repair_attempts = 0

    # 1. Validate initial generated MCQs
    for idx, mcq in enumerate(mcqs):
        accepted, final_mcq, record = _validate_single_candidate(
            mcq=mcq,
            question_index=idx,
            origin="initial",
            chunk_by_id=chunk_by_id,
            analysis_by_id=analysis_by_id,
            max_repair_attempts=max_repair_attempts,
        )
        decisions.append(record)
        total_repair_attempts += record["repair_attempts"]
        if accepted:
            accepted_questions.append(final_mcq)
            if record["final_status"] == "repaired":
                repaired_and_accepted_count += 1
            else:
                accepted_directly_count += 1
        else:
            rejected_questions.append(final_mcq)

    # 2. Bounded replacement generation if accepted count < requested_count
    regeneration_attempts = 0
    usable_pairs = _pair_chunks_and_analyses(chunks, analyses)
    next_q_index = len(mcqs)

    while len(accepted_questions) < requested_count and regeneration_attempts < max_regeneration_attempts:
        if not usable_pairs:
            logger.warning("No usable chunks available for replacement generation")
            break

        regeneration_attempts += 1
        needed = requested_count - len(accepted_questions)
        logger.info(
            "Validation shortfall of %d question(s); starting regeneration round %d/%d",
            needed,
            regeneration_attempts,
            max_regeneration_attempts,
        )

        # Prefer chunks that did not just fail semantic grounding if alternatives exist
        rejected_chunk_ids = {
            d.get("chunk_id")
            for d in decisions
            if d.get("final_status") == "rejected"
        }
        preferred_pairs = [
            pair for pair in usable_pairs if pair[0].chunk_index not in rejected_chunk_ids
        ] or usable_pairs

        try:
            counts = allocate_question_counts(preferred_pairs, needed)
            replacement_batch: list[dict[str, Any]] = []
            diff_offset = regeneration_attempts
            for (chunk, analysis), cnt in zip(preferred_pairs, counts):
                if cnt <= 0:
                    continue
                t_types, t_diffs = _select_targets(analysis, cnt, difficulty_offset=diff_offset)
                diff_offset += cnt
                replacement_batch.extend(
                    generate_mcqs_for_chunk(
                        chunk=chunk,
                        analysis=analysis,
                        count=cnt,
                        target_types=t_types,
                        target_difficulties=t_diffs,
                        topic_hierarchy=topic_hierarchy,
                    )
                )
        except Exception as exc:
            logger.error("Replacement MCQ generation round %d failed: %s", regeneration_attempts, exc)
            break

        for rep_mcq in replacement_batch:
            if len(accepted_questions) >= requested_count:
                break
            accepted, final_mcq, record = _validate_single_candidate(
                mcq=rep_mcq,
                question_index=next_q_index,
                origin="regeneration",
                chunk_by_id=chunk_by_id,
                analysis_by_id=analysis_by_id,
                max_repair_attempts=max_repair_attempts,
            )
            next_q_index += 1
            decisions.append(record)
            total_repair_attempts += record["repair_attempts"]
            if accepted:
                accepted_questions.append(final_mcq)
                regenerated_and_accepted_count += 1
            else:
                rejected_questions.append(final_mcq)

    # Trim only when requested (disabled when passing a surplus pool to Step 5 selection)
    if trim_to_target and len(accepted_questions) > requested_count:
        accepted_questions = accepted_questions[:requested_count]

    shortfall = max(0, requested_count - len(accepted_questions))
    scores = [
        d["semantic_evaluation"]["quality_score"]
        for d in decisions
        if d.get("semantic_evaluation") and isinstance(d["semantic_evaluation"].get("quality_score"), (int, float))
    ]
    avg_score = round(sum(scores) / len(scores), 4) if scores else 0.0

    summary = {
        "requested_count": requested_count,
        "initial_generated_count": len(mcqs),
        "accepted_count": len(accepted_questions),
        "accepted_directly_count": accepted_directly_count,
        "repaired_and_accepted_count": repaired_and_accepted_count,
        "regenerated_and_accepted_count": regenerated_and_accepted_count,
        "rejected_count": len(rejected_questions),
        "shortfall": shortfall,
        "target_met": shortfall == 0,
        "total_repair_attempts": total_repair_attempts,
        "total_regeneration_attempts": regeneration_attempts,
        "average_quality_score": avg_score,
    }

    if shortfall > 0:
        logger.warning(
            "Validation completed with shortfall: accepted=%d/%d (shortfall=%d, rejected=%d)",
            len(accepted_questions),
            requested_count,
            shortfall,
            len(rejected_questions),
        )
    else:
        logger.info(
            "Validation completed: %d/%d accepted (direct=%d, repaired=%d, regenerated=%d, rejected=%d)",
            len(accepted_questions),
            requested_count,
            accepted_directly_count,
            repaired_and_accepted_count,
            regenerated_and_accepted_count,
            len(rejected_questions),
        )

    return ValidationPipelineResult(
        accepted_questions=accepted_questions,
        rejected_questions=rejected_questions,
        decisions=decisions,
        summary=summary,
        shortfall=shortfall,
    )
