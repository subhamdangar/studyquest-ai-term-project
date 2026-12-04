"""
Environment variables and configuration for the StudyQuest AI backend.
"""

import os
import logging
from dotenv import load_dotenv

_BASE_DIR = os.path.dirname(os.path.abspath(__file__))
_ENV_FILE = os.path.join(_BASE_DIR, ".env")
load_dotenv(dotenv_path=_ENV_FILE)

# ---------------------------------------------------------------------------
# Logging
# ---------------------------------------------------------------------------
logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s  %(levelname)-8s  %(name)s  %(message)s",
)
logger = logging.getLogger("studyquest")

# ---------------------------------------------------------------------------
# Provider credentials and default model priority
# ---------------------------------------------------------------------------
GROQ_API_KEY: str = os.getenv("GROQ_API_KEY", "")
GEMINI_API_KEY: str = os.getenv("GEMINI_API_KEY", "")
GEMINI_MODEL = "gemini-3.5-flash-lite"
if GEMINI_API_KEY and os.getenv("GEMINI_MODEL", GEMINI_MODEL) != GEMINI_MODEL:
    raise RuntimeError("GEMINI_MODEL conflicts with the configured Gemini fallback model")
if not (GROQ_API_KEY or GEMINI_API_KEY):
    raise RuntimeError("Configure GROQ_API_KEY or GEMINI_API_KEY")

def _env_bool(name: str, default: bool) -> bool:
    raw = os.getenv(name)
    if raw is None or not raw.strip():
        return default
    val = raw.strip().lower()
    if val in ("1", "true", "yes", "on"):
        return True
    if val in ("0", "false", "no", "off"):
        return False
    logger.warning("Unrecognized boolean value for %s; using default=%s", name, default)
    return default


def _initial_gemini_fallback() -> bool:
    raw_enable = os.getenv("ENABLE_GEMINI_FALLBACK")
    if raw_enable is not None and raw_enable.strip():
        return _env_bool("ENABLE_GEMINI_FALLBACK", False)
    raw_legacy = os.getenv("STUDYQUESTAI_GROQ_ONLY")
    if raw_legacy is not None and raw_legacy.strip():
        return not _env_bool("STUDYQUESTAI_GROQ_ONLY", True)
    return False


ENABLE_GEMINI_FALLBACK: bool = _initial_gemini_fallback()
GROQ_ONLY_MODE: bool = not ENABLE_GEMINI_FALLBACK

_ENV_ENABLE_GEMINI_BASELINE = os.getenv("ENABLE_GEMINI_FALLBACK")
_ENV_GROQ_ONLY_BASELINE = os.getenv("STUDYQUESTAI_GROQ_ONLY")
_ATTR_ENABLE_GEMINI_BASELINE = ENABLE_GEMINI_FALLBACK
_ATTR_GROQ_ONLY_BASELINE = GROQ_ONLY_MODE
GROQ_INPUT_TOKEN_TARGET: int = max(1500, min(3800, int(os.getenv("STUDYQUESTAI_GROQ_INPUT_TOKEN_TARGET", "2600"))))
GROQ_MICRO_BATCH_SIZE: int = max(1, min(3, int(os.getenv("STUDYQUESTAI_GROQ_MICRO_BATCH_SIZE", "2"))))
GROQ_MAX_INLINE_COOLDOWN_SECONDS: float = max(0.0, min(30.0, float(os.getenv("STUDYQUESTAI_GROQ_MAX_INLINE_WAIT", "10.0"))))

LLM_FALLBACK_CHAIN = [
    {"provider": "groq", "model": "qwen/qwen3.8-27b"},
    {"provider": "groq", "model": "openai/gpt-oss-120b"},
    {"provider": "gemini", "model": GEMINI_MODEL},
]

MODEL_LIMITS: dict[str, dict[str, int]] = {
    "qwen/qwen3.8-27b": {
        "max_input_tokens": 3100,
        "max_output_tokens": 1800,
        "max_total_tokens": 5200,
        "max_payload_bytes": 18000,
        "tpm_limit": 6000,
        "rpm_limit": 30,
    },
    "openai/gpt-oss-120b": {
        "max_input_tokens": 3800,
        "max_output_tokens": 2200,
        "max_total_tokens": 6800,
        "max_payload_bytes": 24000,
        "tpm_limit": 8000,
        "rpm_limit": 30,
    },
    GEMINI_MODEL: {
        "max_input_tokens": 32000,
        "max_output_tokens": 4096,
        "max_total_tokens": 40000,
        "max_payload_bytes": 160000,
    },
}


def is_gemini_fallback_enabled() -> bool:
    if bool(ENABLE_GEMINI_FALLBACK) != _ATTR_ENABLE_GEMINI_BASELINE:
        return bool(ENABLE_GEMINI_FALLBACK)
    if bool(GROQ_ONLY_MODE) != _ATTR_GROQ_ONLY_BASELINE:
        return not bool(GROQ_ONLY_MODE)
    if os.getenv("ENABLE_GEMINI_FALLBACK") != _ENV_ENABLE_GEMINI_BASELINE:
        return _env_bool("ENABLE_GEMINI_FALLBACK", False)
    if os.getenv("STUDYQUESTAI_GROQ_ONLY") != _ENV_GROQ_ONLY_BASELINE:
        return not _env_bool("STUDYQUESTAI_GROQ_ONLY", True)
    return bool(ENABLE_GEMINI_FALLBACK)


def is_groq_only_mode() -> bool:
    return not is_gemini_fallback_enabled()


def configured_model_chain(allow_gemini: bool | None = None):
    credentials = {"groq": GROQ_API_KEY, "gemini": GEMINI_API_KEY}
    gemini_allowed = is_gemini_fallback_enabled() if allow_gemini is None else bool(allow_gemini)
    return [
        entry
        for entry in LLM_FALLBACK_CHAIN
        if credentials[entry["provider"]] and (entry["provider"] != "gemini" or gemini_allowed)
    ]


# ---------------------------------------------------------------------------
# Moodle
# ---------------------------------------------------------------------------
MOODLE_URL: str = os.environ.get("MOODLE_URL", "http://localhost:8080")
MOODLE_USER: str = os.environ.get("MOODLE_USER", "admin")
MOODLE_PASS: str = os.environ.get("MOODLE_PASS", "")
STUDYQUESTAI_INTERNAL_SECRET: str = os.getenv("STUDYQUESTAI_INTERNAL_SECRET", "")

# ---------------------------------------------------------------------------
# MCQ Generation, Validation & Selection Defaults
# ---------------------------------------------------------------------------
DEFAULT_MCQ_COUNT: int = int(os.getenv("DEFAULT_MCQ_COUNT", "10"))
DEFAULT_DIAGNOSTIC_COUNT: int = int(os.getenv("DEFAULT_DIAGNOSTIC_COUNT", "10"))
DEFAULT_CANDIDATE_MULTIPLIER: float = float(os.getenv("DEFAULT_CANDIDATE_MULTIPLIER", "2.0"))
MAX_REPAIR_ATTEMPTS: int = int(os.getenv("MAX_REPAIR_ATTEMPTS", "2"))
MAX_REGENERATION_ATTEMPTS: int = int(os.getenv("MAX_REGENERATION_ATTEMPTS", "2"))
MAX_SELECTION_REGENERATION_ATTEMPTS: int = int(os.getenv("MAX_SELECTION_REGENERATION_ATTEMPTS", "2"))
DEDUP_SIMILARITY_THRESHOLD: float = float(os.getenv("DEDUP_SIMILARITY_THRESHOLD", "0.85"))
EMBEDDING_MODEL_NAME: str = os.getenv("EMBEDDING_MODEL_NAME", "all-MiniLM-L6-v2")

# ---------------------------------------------------------------------------
# Data Storage (Local ephemeral metadata)
# ---------------------------------------------------------------------------
BASE_DIR: str = os.path.dirname(os.path.abspath(__file__))
DATA_DIR: str = os.path.join(BASE_DIR, "data")
METADATA_FILE: str = os.path.join(DATA_DIR, "latest_metadata.json")
MCQS_FILE: str = os.path.join(DATA_DIR, "latest_mcqs.json")
VALIDATION_FILE: str = os.path.join(DATA_DIR, "latest_validation.json")
VALIDATED_MCQS_FILE: str = os.path.join(DATA_DIR, "latest_validated_mcqs.json")
SELECTION_FILE: str = os.path.join(DATA_DIR, "latest_selection.json")
SELECTED_MCQS_FILE: str = os.path.join(DATA_DIR, "latest_selected_mcqs.json")

