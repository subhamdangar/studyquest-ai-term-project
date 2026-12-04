"""
StudyQuest AI Backend — FastAPI application entry point.
"""

from fastapi import FastAPI
from fastapi.middleware.cors import CORSMiddleware

# config is imported first to load .env and validate provider configuration
import config  # noqa: F401

from routes.assessment_routes import router as assessment_router
from routes.adaptive_routes import router as adaptive_router
from routes.generation_routes import router as generation_router
from routes.question_bank_routes import router as question_bank_router
from routes.reevaluation_routes import router as reevaluation_router
from routes.response_routes import router as response_router

app = FastAPI(title="StudyQuest AI Backend")

# Allow Moodle JS in the browser to query the backend
app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_methods=["*"],
    allow_headers=["*"],
)

app.include_router(generation_router)
app.include_router(question_bank_router)
app.include_router(assessment_router)
app.include_router(adaptive_router)
app.include_router(response_router)
app.include_router(reevaluation_router)


if __name__ == "__main__":
    import uvicorn

    uvicorn.run("main:app", host="0.0.0.0", port=5001, reload=True)



# Run this : uvicorn main:app --host 0.0.0.0 --port 5001 --reload