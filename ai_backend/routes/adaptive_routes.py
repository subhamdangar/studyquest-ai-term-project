"""Internal stages only. Browser requests go to Moodle's authorized job API."""
import hmac
import config
from fastapi import APIRouter,Request
from fastapi.responses import JSONResponse
from starlette.concurrency import run_in_threadpool
from services.adaptive_service import execute_stage
router=APIRouter(prefix='/assessments/adaptive',tags=['assessments'])

@router.post('/prepare')
async def prepare(request:Request):
    configured=str(getattr(config,'STUDYQUESTAI_INTERNAL_SECRET','') or '')
    supplied=request.headers.get('X-StudyQuest-Internal-Secret','')
    if not configured or not hmac.compare_digest(configured.encode(),supplied.encode()):
        return JSONResponse({'status':'error','error':'Internal authentication required'},status_code=403)
    try:
        raw=await request.body()
        if len(raw)>45*1024*1024:raise ValueError('Request too large')
        import json
        data=json.loads(raw)
        if not isinstance(data,dict):raise ValueError('Object required')
        result=await run_in_threadpool(execute_stage,data)
        return {'status':'ok','result':result}
    except Exception:
        return JSONResponse({'status':'error','error':'Adaptive stage could not be completed; no assessment published.'},status_code=422)
