# StudyQuest AI: Evaluating Convenience of Integrated AI-Assisted Learning in Moodle

**DTSC484 — Graduation Project | FLAME University, 2026**

| | |
|---|---|
| **Student** | Kriti Rai |
| **Supervisor** | Professor Chiranjoy Chattopadhyay |
| **Department** | School of Computing and Data Sciences |
| **Degree** | Bachelor of Science |

---

## Project Overview

StudyQuest AI is an adaptive learning platform integrated natively into Moodle (`local_studyquestai`) backed by a Python FastAPI service (`ai_backend/`). It processes course PDFs directly within Moodle to generate study notes and source-grounded assessments, track Bayesian topic/skill mastery, produce personalized recommendations, and manage student challenge reviews and adaptive diagnostic quizzes without leaving the LMS.

### Implemented System Architecture (Steps 1–12)

1. **PDF Ingestion & Source Processing:** Extracts, cleans, and chunks Moodle-archived PDFs (`PyMuPDF`) with canonical passage indexing and SHA-256 source-version tracking (`ai_backend/services/pdf_service.py`, `moodle_plugin/.../source_support_service.php`).
2. **Study Notes & Question Generation:** Produces structured Markdown study notes (exported cleanly to PDF via `reportlab`) and multi-type MCQs (`conceptual`, `numerical`, `application`, `interpretation`) via `topic_service.py`, `notes_service.py`, `mcq_service.py`, `generation_service.py`, and `adaptive_prompt_service.py`.
3. **Academic Validation, Repair & Provenance Verification:** Applies deterministic rule validation, LLM semantic verification, bounded repair (`MAX_REPAIR_ATTEMPTS`), post-repair revalidation, and canonical `source_id` / quote provenance verification (`question_validation_service.py`, `adaptive_service.py`).
4. **Persistent Question Bank & Semantic Deduplication:** Persists versioned questions (`studyquestai_questions`, `studyquestai_qversions`, `studyquestai_doc_questions`) with order-independent SHA-256 fingerprints and local embedding similarity + LLM duplicate adjudication via `sentence-transformers` (`all-MiniLM-L6-v2`) (`question_bank_service.py`, `question_selection_service.py`).
5. **Student Diagnostic Assessments & Response Extraction:** Constructs per-student Moodle quizzes (`diagnostic_service.py`, `assessment_service.php`, `quiz_mapper.php`), isolates quiz access to the assigned opted-in student via `require_login` hooks, and extracts authoritative attempt responses (`response_service.py`, `response_service.php`).
6. **Student Question Reviews & Correction Queue:** Separates formal student challenges from personal flags (`challenge_service.php`, `my_reviews.php`, `question_reviews.php`), processes source-grounded AI reevaluation through a priority queue (`investigation_queue_service.php`, `reevaluation_service.py`), supports teacher-approved question versioning/correction, and handles controlled regrading (`regrading_service.php`).
7. **Bayesian Mastery Estimation:** Estimates topic/subtopic/question-type mastery posteriors, variance, and uncertainty strictly under a **first-exposure evidence policy** (`mastery_math.php`, `mastery_engine.php`, `mastery_service.php`, `learning_dashboard.php`, `mastery.php`).
8. **Personalized Recommendations & Allocation:** Combines exploitation/exploration tradeoffs, adaptive difficulty fitting, and exact mathematical allocation (`recommendation_math.php`, `recommendation_engine.php`, `recommendation_service.php`, `recommendations.php`).
9. **Adaptive Assessment Construction:** Reuses eligible unseen/unassigned bank inventory first (`maximum_matching`), filters prior exposure and equivalent stems (`adaptive_freshness.py`), generates missing shortages in token-budgeted micro-batches, and reconciles strict candidate/call/execution-time accounting (`adaptive_service.py`, `adaptive_budget.py`, `adaptive_service.php`, `adaptive_dashboard.php`).
10. **Provider Routing, Rate-Limit Handling & Cooldown Recovery:** Enforces provider fallback (`groq/qwen/qwen3.8-27b` → `groq/openai/gpt-oss-120b` → optional `gemini/gemini-3.5-flash-lite` gated by `ENABLE_GEMINI_FALLBACK`), distinguishes temporary RPM/TPM cooldowns from daily quota exhaustion, checkpoints interrupted `pending_candidates` (`needs_validation` → `needs_repair` → `needs_revalidation` → `needs_dedup`), and resumes cleanly via durable `retry_scheduled` adhoc tasks / cron-free polling without consuming extra generation rounds.

---

## Repository Directory Structure

```text
DTSC484-Project-StudyQuestAI/
├── .gitignore
├── README.md
├── docker-compose.yml                  # Partial container draft (see Container Limitations below)
├── ai_backend/
│   ├── .env.example                    # Environment configuration template (copy to ai_backend/.env)
│   ├── Dockerfile                      # Uvicorn FastAPI container definition (main:app on port 5001)
│   ├── README.md                       # Provider routing & /health mode-switching guide
│   ├── requirements.txt                # Direct Python dependencies
│   ├── main.py                         # FastAPI entry point (`app`, port 5001)
│   ├── config.py                       # Environment loading, model limits & pipeline defaults
│   ├── routes/                         # API routers (generation, question_bank, assessment, adaptive, response, reevaluation)
│   ├── services/                       # PDF, LLM routing, validation, deduplication, diagnostics, adaptive supply
│   ├── utils/                          # PDF export helpers (`reportlab`)
│   └── tests/                          # Offline pytest unit suite & isolated mock fixtures
├── moodle_plugin/
│   └── local/studyquestai/             # Moodle 4.x local plugin (PHP 8.x, MariaDB/MySQL)
│       ├── *.php, *.css                # Pages, AJAX endpoints, APIs, stylesheets
│       ├── db/                         # install.xml, upgrade.php, access.php, events.php, hooks.php, tasks.php
│       ├── lang/en/                    # English language strings
│       ├── classes/                    # event/, local/, output/, privacy/, task/
│       ├── cli/                        # Backfill, mastery rebuild, queue & adaptive worker CLI scripts
│       └── tests/                      # PHP unit/math suites, isolated integration & fixture suites
└── report/                             # Graduation dissertation LaTeX sources (`main.tex`, chapters, images)
```

---

## Verified Local Installation & Execution Guide

Local execution (native Moodle + MySQL/MariaDB + Apache/PHP + Python virtual environment) is the **verified development and runtime deployment path**.

### Tested Runtime Environment & Versions

- **Moodle / PHP:** Moodle 4.4.12 (`$plugin->requires = 2022041900`, Moodle 4.0+ API), tested on PHP `8.4.23` CLI / `8.3` Apache + MySQL `8.x` / MariaDB.
- **Python Backend:** Tested on Python `3.14.4` (also targets Python `3.11+` compatibility with `PyMuPDF` and `sentence-transformers`). Note `numpy` and `starlette` are explicitly listed in `ai_backend/requirements.txt` alongside `fastapi`, `uvicorn[standard]`, `groq`, `google-genai`, `sentence-transformers`, `PyMuPDF`, `reportlab`, `httpx`, `requests`, `python-dotenv`, and `pytest`.

### Step 1 — Clone & Configure Backend Environment

```bash
git clone <repository-url>
cd DTSC484-Project-StudyQuestAI
cp ai_backend/.env.example ai_backend/.env
```

Edit `ai_backend/.env` locally (never commit `.env`):
- Set `GROQ_API_KEY` (and optionally `GEMINI_API_KEY`).
- Keep `ENABLE_GEMINI_FALLBACK=false` (Groq-only default: `qwen/qwen3.8-27b` → `openai/gpt-oss-120b`) or set `ENABLE_GEMINI_FALLBACK=true` to enable third-tier fallback to `gemini-3.5-flash-lite`.
- Set `STUDYQUESTAI_INTERNAL_SECRET` to a shared secret matching your Moodle configuration.
- Set `MOODLE_URL`, `MOODLE_USER`, and `MOODLE_PASS` to your local Moodle web-service admin credentials.

### Step 2 — Install Backend Dependencies & Start FastAPI

```bash
cd ai_backend
python3 -m venv venv
./venv/bin/pip install -r requirements.txt
./venv/bin/python -m uvicorn main:app --host 127.0.0.1 --port 5001 --reload
```

Verify service health and active provider routing without exposing secrets:

```bash
curl -s http://127.0.0.1:5001/health
```

### Step 3 — Install the Moodle Plugin & Configure Internal Auth

1. Copy `moodle_plugin/local/studyquestai/` into `<moodle_dirroot>/local/studyquestai/`.
2. Ensure Moodle knows your backend URL, internal secret, and WS credentials via environment variables or Moodle `config.php`:
   ```php
   define('STUDYQUESTAI_INTERNAL_SECRET', 'replace-with-same-shared-secret');
   // Optional if backend is not on http://127.0.0.1:5001:
   // putenv('STUDYQUESTAI_FLASK_URL=http://127.0.0.1:5001');
   ```
3. Visit **Site Administration → Notifications** (or run `php admin/cli/upgrade.php`) to create the plugin tables defined in `db/install.xml`.
4. Ensure Moodle Web Services and the `moodle_mobile_app` service are enabled for the configured Moodle user.

### Switching Gemini Fallback Mode (`ENABLE_GEMINI_FALLBACK`) Without Editing Source Code

See [ai_backend/README.md](ai_backend/README.md) for mode-switching instructions across `ENABLE_GEMINI_FALLBACK=false` and `ENABLE_GEMINI_FALLBACK=true`. Always restart `uvicorn` after editing `ai_backend/.env`.

### Running Automated Verification Tests (Offline / Mocked)

```bash
# Python unit & validation-recovery test suite (mocked providers, no external LLM calls)
./ai_backend/venv/bin/python -m pytest -v ai_backend/tests

# Isolated Moodle math, recommendation & adaptive accounting/recovery tests require a configured local Moodle DB:
php <moodle_dirroot>/local/studyquestai/tests/mastery_math_test.php
php <moodle_dirroot>/local/studyquestai/tests/recommendation_test.php
```

---

## Limitations, Container Status & Future Work

### 1. Container & Portability Limitations (Not Verified End-to-End)

- **Incomplete Docker Stack:** `docker-compose.yml` references `dockerfile: moodle_custom/Dockerfile`, which is not present in this repository (`moodle_custom/` is excluded). Do **not** rely on `docker compose up` to build Moodle out of the box; full multi-container Docker reconstruction has **not** been verified. Use the local installation guide above.
- **Obsolete Root File (`docker-compos`):** A legacy Bitnami compose file (`docker-compos`) remains in the repository for historical reference only and does not match the current `main:app` / `local_studyquestai` architecture.
- **Standalone Backend Dockerfile:** `ai_backend/Dockerfile` invokes `uvicorn main:app --host 0.0.0.0 --port 5001`, though containerized execution against Moodle has not been verified in this submission.
- **Hardcoded Workspace Paths in Legacy Live Verification Scripts:** Several manual CLI verification scripts (`moodle_plugin/local/studyquestai/tests/live_step6_verify.php` through `live_step9a_verify.php`) reference local macOS paths for Moodle `config.php` and `venv/bin/python` and must be adapted when run in another environment.
- **Fallback Defaults in `lib.php`:** Set `MOODLE_USER` and `MOODLE_PASS` explicitly in environment/server configuration rather than relying on local development fallback constants in `moodle_plugin/local/studyquestai/lib.php`.

### 2. Operational & Academic Limitations

- **Adaptive Assessment Completion Is Not Guaranteed Under Provider Limits:** Live adaptive generation respects strict course budgets (`rounds=2`, `total_candidates=24`, `provider_calls=48`, `max_seconds=300`) and strict academic provenance, validation, deduplication, and novelty gates. When upstream providers hit RPM/TPM limits, daily quotas (`TPD`/`RPD`), or repeated validation rejections, preparation pauses safely (`retry_scheduled` for temporary cooldowns with checkpointed `pending_candidates`) or stops cleanly (`insufficient_supply` / exhaustion) rather than publishing unverified or duplicate questions.
- **Offline Mock Coverage vs Live Provider Execution:** Step 12 cooldown & pending-validation recovery improvements were thoroughly verified using offline `pytest` mocks and isolated loopback fixtures; end-to-end live Groq execution depends on live API quota availability at runtime.
- **Future Work:** Complete a reproducible `moodle_custom/Dockerfile` and parameterized CI compose setup, parameterize paths in `live_step6`–`live_step9a` test scripts, and optionally add background worker cron documentation for high-concurrency deployments.

---

## Dissertation Report & Research Data

The graduation report LaTeX sources reside in `report/` (`main.tex`, chapters, images, and anonymized interview transcripts in `report/2-mainmatter/appendices/appn-transcriptions.tex`). Runtime database exports, verification logs, and raw `.env` credentials are excluded from version control via `.gitignore`.
