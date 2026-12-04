"""Regression cases for the logical candidate grant and the underlying provider receipts."""
import pytest

from services import adaptive_service as adaptive, llm_service as llm
from services.adaptive_budget import ProviderBudget
from services.adaptive_prompt_service import SupplyPolicy
from tests.test_adaptive_pipeline import C, T
from tests.test_groq_optimization import _api_error, _mock_clients, clean_state


@pytest.mark.parametrize("status,code,message,headers,reason", [
    (413,"request_too_large","Request too large",{},"payload_too_large_413"),
    (429,"rate_limit_exceeded","Request too large on tokens per minute. Limit 6,000, Requested 6,500",{},"token_rate_capacity_429"),
    (429,"rate_limit_exceeded","Reduce your message. Tokens per minute: Limit 6000, Used 5900, Requested 500",{"retry-after":"60"},"rate_limited_429"),
    (429,"rate_limit_exceeded","Tokens per day exhausted. Try again in 1d",{},"daily_quota_429"),
    (429,"rate_limit_exceeded","Daily request bucket empty",{"x-ratelimit-remaining-requests":"0","x-ratelimit-reset-requests":"2h"},"daily_quota_429"),
])
def test_status_scope_and_budget_receipt(monkeypatch,status,code,message,headers,reason):
    groq,gemini=_mock_clients(monkeypatch)
    groq.side_effect=_api_error(status,code,message,headers)
    with ProviderBudget(3) as budget, pytest.raises((llm.PromptTooLargeError,llm.RateLimitDeferredError)) as caught:
        llm.generate_with_fallback_meta('fixture',allow_bounded_wait=False)
    assert len(budget.attempts)==2
    assert all(a['http_status']==status and a['reason']==reason for a in budget.attempts)
    if reason=='daily_quota_429':
        assert caught.value.retry_after_seconds>3600
    if 'capacity' in reason or status==413:
        assert isinstance(caught.value,llm.PromptTooLargeError) and caught.value.reason==reason
    else:
        assert isinstance(caught.value,llm.RateLimitDeferredError)
    gemini.assert_not_called()


def test_single_shortage_bounds_all_micro_batches(monkeypatch):
    def missing(*args):
        return {'candidates':[], 'unfulfilled':['source shortage']}, {'model':'fixture'}
    monkeypatch.setattr(adaptive,'call_json',missing)
    result=adaptive.generate_supply({'filename':'KNN','doc_version':1,'source_hash':'x'},
        {'targets':[T]}, {'shortages':{T['key']:1}}, C, [], SupplyPolicy(micro_batch_candidates=1),24)
    assert result['candidates_requested']==2
    assert [r['requested'] for r in result['micro_batches']]==[1,1]
    assert result['per_target'][T['key']]['unfulfilled']==1


def test_known_cooldown_does_not_consume_candidates_or_calls(monkeypatch):
    groq,gemini=_mock_clients(monkeypatch)
    groq.side_effect=_api_error(429,'rate_limit_exceeded','Try again in 60s',{'retry-after':'60'})
    with ProviderBudget(2), pytest.raises(llm.RateLimitDeferredError):
        llm.generate_with_fallback_meta('warm',allow_bounded_wait=False)
    with ProviderBudget(4) as budget:
        r=adaptive.generate_supply({'filename':'KNN','doc_version':1,'source_hash':'x'},
            {'targets':[T]}, {'shortages':{T['key']:1}}, C, [], SupplyPolicy(),2)
    assert not budget.attempts and r['rate_limited_deferred']
    assert r['candidates_requested']==r['candidates_returned']==0
    assert r['micro_batches'][0]['planned']==2 and r['micro_batches'][0]['requested']==0
    gemini.assert_not_called()
