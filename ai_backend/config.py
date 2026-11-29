"""
Environment variables and configuration for the StudyQuest AI backend.
"""

import os
import logging
from dotenv import load_dotenv

load_dotenv()

# ---------------------------------------------------------------------------
# Logging
# ---------------------------------------------------------------------------
logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s  %(levelname)-8s  %(name)s  %(message)s",
)
logger = logging.getLogger("studyquest")

# ---------------------------------------------------------------------------
# Gemini
# ---------------------------------------------------------------------------
GEMINI_API_KEY: str = os.getenv("GEMINI_API_KEY", "")
GEMINI_MODEL: str = os.getenv("GEMINI_MODEL", "gemini-3.5-flash-lite")

if not GEMINI_API_KEY:
    raise RuntimeError("GEMINI_API_KEY is missing from .env")

# ---------------------------------------------------------------------------
# Groq  (optional — fallback providers for MCQ generation)
# ---------------------------------------------------------------------------
GROQ_API_KEY: str = os.getenv("GROQ_API_KEY", "")

# ---------------------------------------------------------------------------
# LLM fallback chain (tried in order until one succeeds)
# ---------------------------------------------------------------------------
LLM_FALLBACK_CHAIN: list[dict] = [
    {"provider": "gemini",  "model": GEMINI_MODEL},
    {"provider": "groq",    "model": "openai/gpt-oss-120b"},
    {"provider": "groq",    "model": "qwen/qwen3.8-27b"},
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

