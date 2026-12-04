# StudyQuest AI Backend — Provider Routing & Environment Configuration

## Provider Priority & `ENABLE_GEMINI_FALLBACK`

Provider routing is configured through `ai_backend/.env` (`ENABLE_GEMINI_FALLBACK`) and applied consistently across **all** LLM-dependent workflows (`topic_service`, `notes_service`, `mcq_service`, `question_validation_service`, `question_selection_service`, `diagnostic_service`, `generation_service`, `adaptive_service`, and `reevaluation_service`). No source-code modifications are required to switch modes.

| `ENABLE_GEMINI_FALLBACK` | Mode | Effective Provider Order |
|---|---|---|
| `false` *(default)* | Groq-only | `groq/qwen/qwen3.8-27b` → `groq/openai/gpt-oss-120b` |
| `true` | Groq + Gemini fallback | `groq/qwen/qwen3.8-27b` → `groq/openai/gpt-oss-120b` → `gemini/gemini-3.5-flash-lite` |

Keep `GEMINI_API_KEY` and `GEMINI_MODEL=gemini-3.5-flash-lite` configured in `ai_backend/.env` regardless of mode; when `ENABLE_GEMINI_FALLBACK=false`, Gemini is excluded from the active chain and will not be called automatically.

---

## How to Enable or Disable Gemini Fallback

### 1. Update `ai_backend/.env`

Open `ai_backend/.env` and toggle only `ENABLE_GEMINI_FALLBACK`:

- **Enable Gemini fallback:**
  ```env
  ENABLE_GEMINI_FALLBACK=true
  ```
- **Disable Gemini fallback (Groq-only default):**
  ```env
  ENABLE_GEMINI_FALLBACK=false
  ```

### 2. Restart the Backend

`uvicorn --reload` watches Python source files rather than `.env` edits, so restart the backend service after saving `.env`.

**Local Python virtual environment (Mac/Linux):**
```bash
# Stop the existing backend process (press Ctrl+C in its terminal, or stop uvicorn):
pkill -f "uvicorn main:app" || true

# Start the backend again from ai_backend/:
cd ai_backend
./venv/bin/python -m uvicorn main:app --host 127.0.0.1 --port 5001 --reload
```

**Docker Compose:**
```bash
docker compose up -d studyquest_ai
```

### 3. Verify via `/health` (No Credentials Exposed)

```bash
curl -s http://127.0.0.1:5001/health
```

- When `ENABLE_GEMINI_FALLBACK=false`:
  - `"gemini_fallback_enabled": false`
  - `"gemini_fallback_status": "disabled"`
  - `"effective_provider_order"` lists `[{"provider": "groq", "model": "qwen/qwen3.8-27b"}, {"provider": "groq", "model": "openai/gpt-oss-120b"}]`
- When `ENABLE_GEMINI_FALLBACK=true`:
  - `"gemini_fallback_enabled": true`
  - `"gemini_fallback_status": "enabled"`
  - `"effective_provider_order"` lists `[{"provider": "groq", "model": "qwen/qwen3.8-27b"}, {"provider": "groq", "model": "openai/gpt-oss-120b"}, {"provider": "gemini", "model": "gemini-3.5-flash-lite"}]`
