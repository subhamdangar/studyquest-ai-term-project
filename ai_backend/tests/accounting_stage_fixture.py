"""CLI bridge for the disposable Moodle integration suite. Only the provider HTTP transport is simulated."""
import json
import os
import sys
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
os.environ.update(GROQ_API_KEY="fixture", GEMINI_API_KEY="", ENABLE_GEMINI_FALLBACK="false",
                  HF_HUB_OFFLINE="1")
if len(sys.argv)>2 and sys.argv[1]=="--serve" and Path(sys.argv[2]).read_text().strip()=="early":
    os.environ["STUDYQUESTAI_GROQ_MICRO_BATCH_SIZE"]="1"
import httpx
from fastapi.testclient import TestClient
from groq import Groq
from contextlib import contextmanager, redirect_stdout
with redirect_stdout(sys.stderr):
    from fastapi import FastAPI
    from routes.adaptive_routes import router
    import config
app = FastAPI()
app.include_router(router)
from services import llm_service
from tests.test_adaptive_pipeline import SEM


@contextmanager
def provider_fixture(current_scenario):
    calls = []
    generated = 0
    size_failures = 0
    vrec_state = {"dup_q": "", "dups": [], "passage": None, "target": None, "val_429_done": False}

    def respond(request):
        nonlocal generated, size_failures
        scenario = current_scenario()
        args = json.loads(request.content)
        model = args["model"]
        prompt = args["messages"][0]["content"]
        generation = "REFERENCE DATA (JSON):" in prompt
        is_repair = "Repair this MCQ" in prompt
        is_dup = '"duplicate":{"type":"boolean"}' in prompt
        calls.append(model)
        if scenario == "vrec_dedup_only":
            if not is_dup:
                return httpx.Response(500, json={"error": {"code": "unexpected_stage", "message": "Expected dedup only"}})
            return httpx.Response(200, json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps({"duplicate":False})},"finish_reason":"stop"}],
                "usage":{"prompt_tokens":90,"completion_tokens":15,"total_tokens":105}})
        if scenario == "vrec_accept_no_regen":
            if generation:
                return httpx.Response(500, json={"error": {"code": "unexpected_regen", "message": "Unexpected regeneration"}})
        if scenario == "vrec_daily_quota" and not generation:
            return httpx.Response(429, headers={
                "retry-after": "3600",
                "x-ratelimit-remaining-requests": "0",
                "x-ratelimit-reset-requests": "12h",
            }, json={"error": {"code": "rate_limit_exceeded", "message": "Requests per day (RPD) limit reached"}})
        if scenario == "vrec_postfinal_dedup":
            if generation:
                generated += 1
                data = json.JSONDecoder().raw_decode(prompt.split("REFERENCE DATA (JSON):",1)[1].lstrip())[0]
                t = data["targets"][0]
                vrec_state["target"] = t
                if data.get("existing_questions_to_avoid"):
                    vrec_state["dups"] = [d.get("q", "") for d in data["existing_questions_to_avoid"] if d.get("q")]
                    vrec_state["dup_q"] = vrec_state["dups"][0] if vrec_state["dups"] else "How does KNN predict?"
                s_id = next((k for k,v in data["source_passages"].items() if v["chunk_id"] in t["source_chunk_ids"]), next(iter(data["source_passages"])))
                vrec_state["passage"] = (s_id, data["source_passages"][s_id])
                cand = dict(target_id=t["target_id"], topic=t["topic"], subtopic=t["subtopic"], question_type=t["question_type"],
                    question="A KNN regressor uses uniform weights. Three neighbors have responses 10, 16 and 28. Prediction?",
                    options=["18","16","54","24"],correct=0,difficulty="medium",learning_objective="Compute unweighted mean",
                    explanation="Average (10 + 16 + 28)/3 = 18.",source_id=s_id)
                if generated == 1:
                    return httpx.Response(200,json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                        "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps({"candidates":[dict(cand,source_id="fabricated")],"unfulfilled":[]})},"finish_reason":"stop"}],
                        "usage":{"prompt_tokens":100,"completion_tokens":30,"total_tokens":130}})
                invalid_excerpt = dict(cand)
                invalid_excerpt.pop("source_id", None)
                invalid_excerpt.update(chunk_id=1, pages=[1], supporting_evidence=[{"page":1,"chunk_id":1,"excerpt":"Completely fabricated non-matching excerpt text!"}])
                return httpx.Response(200,json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                    "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps({"candidates":[invalid_excerpt, cand],"unfulfilled":[]})},"finish_reason":"stop"}],
                    "usage":{"prompt_tokens":100,"completion_tokens":45,"total_tokens":145}})
            if is_repair:
                from services import adaptive_service as _asvc, question_selection_service as _qsel
                t = vrec_state["target"]
                _, ref = vrec_state["passage"]
                dups = vrec_state["dups"] or [vrec_state["dup_q"] or "How does KNN predict unseen query points?"]
                cand_q = None
                for base in dups:
                    words = base.rstrip("?.!").split()
                    for frac in (0.7, 0.6, 0.5, 0.8, 0.4):
                        cut = max(4, int(len(words) * frac))
                        probe = " ".join(words[:cut]) + " with numerical neighbors 10, 16, and 28?"
                        vecs = _asvc.local_embeddings([{"question": probe}] + [{"question": d} for d in dups])
                        sims = [_qsel.cosine_similarity(vecs[0], vecs[i + 1]) for i in range(len(dups))]
                        if max(sims) >= 0.76 and max(sims) <= 0.89:
                            cand_q = probe
                            break
                    if cand_q:
                        break
                qtext = cand_q or (" ".join((dups[0].rstrip("?.!").split())[:6]) + " with numerical neighbors 10, 16, and 28?")
                fixed = {
                    "target_id": t["target_id"], "topic": t["topic"], "subtopic": t["subtopic"], "question_type": t["question_type"],
                    "question": qtext, "options": ["18", "16", "54", "24"], "correct": 0, "difficulty": "medium",
                    "learning_objective": "Compute unweighted mean", "explanation": "Average (10 + 16 + 28)/3 = 18.",
                    "chunk_id": ref["chunk_id"], "pages": [ref["page"]], "supporting_evidence": [ref],
                }
                return httpx.Response(200, json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                    "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps(fixed)},"finish_reason":"stop"}],
                    "usage":{"prompt_tokens":110,"completion_tokens":40,"total_tokens":150}})
            if "with numerical neighbors 10, 16, and 28?" in prompt:
                result = dict(SEM, independent_reasoning="Matches option 0.")
                return httpx.Response(200, headers={
                    "x-ratelimit-limit-tokens": "8000",
                    "x-ratelimit-remaining-tokens": "10",
                    "x-ratelimit-reset-tokens": "35s",
                }, json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                    "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps(result)},"finish_reason":"stop"}],
                    "usage":{"prompt_tokens":100,"completion_tokens":30,"total_tokens":130}})
            if model.startswith("qwen") and not vrec_state["val_429_done"]:
                vrec_state["val_429_done"] = True
                return httpx.Response(429, headers={"retry-after":"25","x-ratelimit-reset-tokens":"25s","x-ratelimit-remaining-tokens":"50"},
                    json={"error":{"code":"rate_limit_exceeded","message":"Rate limit reached on Qwen. Please try again in 25s."}})
            result = dict(SEM, decision="repair", solved_answer_index=1, answer_matches_generated=False, reasons=["Recalculate key"])
            return httpx.Response(200, json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps(result)},"finish_reason":"stop"}],
                "usage":{"prompt_tokens":100,"completion_tokens":30,"total_tokens":130}})

        if scenario == "vrec_repair_reject_then_replace":
            if generation:
                generated += 1
                data = json.JSONDecoder().raw_decode(prompt.split("REFERENCE DATA (JSON):",1)[1].lstrip())[0]
                t = data["targets"][0]
                vrec_state["target"] = t
                if data.get("existing_questions_to_avoid"):
                    vrec_state["dups"] = [d.get("q", "") for d in data["existing_questions_to_avoid"] if d.get("q")]
                    vrec_state["dup_q"] = vrec_state["dups"][0] if vrec_state["dups"] else "How does KNN predict?"
                s_id = next((k for k,v in data["source_passages"].items() if v["chunk_id"] in t["source_chunk_ids"]), next(iter(data["source_passages"])))
                vrec_state["passage"] = (s_id, data["source_passages"][s_id])
                cand = dict(target_id=t["target_id"], topic=t["topic"], subtopic=t["subtopic"], question_type=t["question_type"],
                    question="Compute unweighted KNN mean prediction for neighbors 12, 18, and 30.",
                    options=["20","15","60","30"],correct=0,difficulty="medium",learning_objective="Compute unweighted mean",
                    explanation="(12 + 18 + 30)/3 = 20.",source_id=s_id)
                return httpx.Response(200,json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                    "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps({"candidates":[cand],"unfulfilled":[]})},"finish_reason":"stop"}],
                    "usage":{"prompt_tokens":100,"completion_tokens":30,"total_tokens":130}})
            if is_repair:
                return httpx.Response(429, headers={"retry-after":"15","x-ratelimit-reset-tokens":"15s"},
                    json={"error":{"code":"rate_limit_exceeded","message":"Repair TPM cooldown. Please try again in 15s."}})
            result = dict(SEM, decision="repair", solved_answer_index=1, answer_matches_generated=False, reasons=["Needs repair"])
            return httpx.Response(200, json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps(result)},"finish_reason":"stop"}],
                "usage":{"prompt_tokens":100,"completion_tokens":30,"total_tokens":130}})

        if scenario == "vrec_dup_reject_then_ok":
            if generation:
                generated += 1
                data = json.JSONDecoder().raw_decode(prompt.split("REFERENCE DATA (JSON):",1)[1].lstrip())[0]
                t = data["targets"][0]
                vrec_state["target"] = t
                s_id = next((k for k,v in data["source_passages"].items() if v["chunk_id"] in t["source_chunk_ids"]), next(iter(data["source_passages"])))
                cand = dict(target_id=t["target_id"], topic=t["topic"], subtopic=t["subtopic"], question_type=t["question_type"],
                    question="Unique KNN average test: three neighbors have values 6, 12, and 27. Prediction?",
                    options=["15","12","45","18"],correct=0,difficulty="medium",learning_objective="Compute unweighted mean",
                    explanation="(6 + 12 + 27)/3 = 15.",source_id=s_id)
                return httpx.Response(200,json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                    "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps({"candidates":[cand],"unfulfilled":[]})},"finish_reason":"stop"}],
                    "usage":{"prompt_tokens":100,"completion_tokens":30,"total_tokens":130}})
            if is_repair:
                t = vrec_state["target"]
                _, ref = vrec_state["passage"]
                base = (vrec_state["dup_q"] or "How does KNN predict unseen query points?").rstrip("?.!")
                words = base.split()
                cut = max(5, int(len(words) * 0.7))
                qtext = " ".join(words[:cut]) + " with duplicate neighbors 12, 18, and 30?"
                fixed = {
                    "target_id": t["target_id"], "topic": t["topic"], "subtopic": t["subtopic"], "question_type": t["question_type"],
                    "question": qtext, "options": ["20","15","60","30"], "correct": 0, "difficulty": "medium",
                    "learning_objective": "Compute unweighted mean", "explanation": "(12 + 18 + 30)/3 = 20.",
                    "chunk_id": ref["chunk_id"], "pages": [ref["page"]], "supporting_evidence": [ref],
                }
                return httpx.Response(200, json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                    "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps(fixed)},"finish_reason":"stop"}],
                    "usage":{"prompt_tokens":100,"completion_tokens":30,"total_tokens":130}})
            if is_dup:
                is_old_dup = "with duplicate neighbors 12, 18, and 30?" in prompt
                return httpx.Response(200, json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                    "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps({"duplicate": is_old_dup})},"finish_reason":"stop"}],
                    "usage":{"prompt_tokens":90,"completion_tokens":15,"total_tokens":105}})
            if "Compute unweighted KNN mean prediction" in prompt:
                return httpx.Response(500, json={"error": {"code": "unexpected_initial_val", "message": "Should skip initial semantic validation"}})
            return httpx.Response(200, json={"id":"fixture","object":"chat.completion","created":1,"model":model,
                "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps(dict(SEM))},"finish_reason":"stop"}],
                "usage":{"prompt_tokens":100,"completion_tokens":30,"total_tokens":130}})

        if generation and scenario=="oversize" and model.startswith("qwen"):
            return httpx.Response(413,json={"error":{"code":"payload_too_large","message":"Request too large"}})
        if generation and scenario=="tokenlimit" and size_failures<2:
            size_failures+=1
            return httpx.Response(429,json={"error":{"code":"rate_limit_exceeded","message":"Request too large for tokens per minute: Limit 6000, Requested 6200"}})
        if scenario == "defer" or (scenario == "validationdefer" and not generation) or (scenario in ("incident","recover") and generation and model.startswith("qwen")):
            return httpx.Response(429, headers={"retry-after":"60"}, json={"error":{
                "code":"rate_limit_exceeded","message":"Request too large for current tokens per minute (TPM): Limit 6000, Used 5800, Requested 800. Please try again in 60s."}})
        if generation:
            generated += 1
            data = json.JSONDecoder().raw_decode(prompt.split("REFERENCE DATA (JSON):",1)[1].lstrip())[0]
            t = data["targets"][0]
            source = next((k for k,v in data["source_passages"].items() if v["chunk_id"] in t["source_chunk_ids"] and
                           ("mean" in v["excerpt"].lower() or "averag" in v["excerpt"].lower())), next(iter(data["source_passages"])))
            candidate = dict(target_id=t["target_id"], topic=t["topic"], subtopic=t["subtopic"], question_type=t["question_type"],
                             question="A KNN regressor uses uniform weights. The three nearest prototypes have responses 10, 16 and 28. What prediction does it give?",
                             options=["18","16","54","24"],correct=0,difficulty="medium",learning_objective="Compute an unweighted neighbor mean",
                             explanation="Uniform KNN regression averages the three responses: (10 + 16 + 28) / 3 = 18.",source_id=source)
            invalid = dict(candidate, source_id="fabricated")
            questions = [candidate]
            if scenario=="reject" or (scenario=="incident" and generated<4):
                questions=[invalid]
            elif scenario=="mixed":
                questions=[invalid,candidate][:t["candidate_count"]]
            result={"candidates":questions,"unfulfilled":[]}
        elif '"duplicate":{"type":"boolean"}' in prompt:
            result={"duplicate":False}
        else:
            result=dict(SEM, independent_reasoning="The mean is 54/3 = 18, option 0.")
            if scenario=="incident":
                result.update(decision="reject",is_verifiable=False)
        return httpx.Response(200,json={"id":"fixture","object":"chat.completion","created":1,"model":model,
            "choices":[{"index":0,"message":{"role":"assistant","content":json.dumps(result)},"finish_reason":"stop"}],
            "usage":{"prompt_tokens":100,"completion_tokens":30,"total_tokens":130}})

    transport=httpx.MockTransport(respond)
    with Groq(api_key="fixture",http_client=httpx.Client(transport=transport)) as groq, patch.object(llm_service,"_groq_client",groq), patch.object(llm_service,"_gemini_client",None):
        yield calls


def run(stage, scenario):
    with provider_fixture(lambda: scenario) as calls, patch.object(config, "STUDYQUESTAI_INTERNAL_SECRET", "fixture"):
        response=TestClient(app).post("/assessments/adaptive/prepare",json=stage,headers={"X-StudyQuest-Internal-Secret":"fixture"})
        response.raise_for_status()
        result=response.json()["result"]
        assert len(calls)==result["provider_request_count"]
        return result


if __name__=="__main__":
    if sys.argv[1]=="--serve":
        import socket
        import uvicorn
        control=Path(sys.argv[2])
        @app.get("/fixture-identity")
        def fixture_identity():
            return {"mock_provider": True}

        @app.middleware("http")
        async def simulate_worker_restart(request, call_next):
            val = control.read_text().strip()
            if val == "resume":
                llm_service.reset_provider_states()
                control.write_text("mixed")
            elif val.startswith("resume:"):
                llm_service.reset_provider_states()
                control.write_text(val.split(":", 1)[1].strip())
            return await call_next(request)
        with socket.socket() as sock, provider_fixture(lambda: control.read_text().strip()):
            sock.bind(("127.0.0.1",0))
            print(sock.getsockname()[1],flush=True)
            uvicorn.Server(uvicorn.Config(app,log_level="warning")).run(sockets=[sock])
    else:
        print(json.dumps(run(json.load(sys.stdin),sys.argv[1])))
