"""Exercise the shared dispatcher using SDK-shaped responses, without network I/O."""
import asyncio
from unittest.mock import MagicMock

import httpx
import pytest
from groq import APIStatusError

import config
from services import llm_service as llm
from services.adaptive_budget import BudgetExceeded, ProviderBudget

QWEN, GPT, GEMINI = 'qwen/qwen3.8-27b', 'openai/gpt-oss-120b', 'gemini-3.5-flash-lite'


@pytest.fixture
def clients(monkeypatch):
    llm.reset_provider_states()
    groq, gemini = MagicMock(), MagicMock()
    monkeypatch.setattr(config, 'GROQ_API_KEY', 'fixture-groq-secret')
    monkeypatch.setattr(config, 'GEMINI_API_KEY', 'fixture-gemini-secret')
    monkeypatch.setattr(config, 'ENABLE_GEMINI_FALLBACK', False)
    monkeypatch.setattr(config, 'GROQ_ONLY_MODE', True)
    monkeypatch.setattr(llm, '_groq_client', groq)
    monkeypatch.setattr(llm, '_gemini_client', gemini)
    groq.with_options.return_value = groq
    gemini.models.generate_content.return_value.text = 'Gemini result'
    return groq.chat.completions.create, gemini.models.generate_content


def status_error(status, code, message):
    response = httpx.Response(status, request=httpx.Request('POST', 'https://fixture.invalid'))
    return APIStatusError(message, response=response, body={'error': {'code': code, 'message': message}})


@pytest.mark.parametrize(('status','code','message'), [
    (503, 'service_unavailable', 'Groq service unavailable'),
    (429, 'insufficient_quota', 'Shared quota exhausted'),
    (401, 'invalid_api_key', 'Credential rejected'),
])
def test_shared_failure_skips_other_groq_model_and_later_stage_calls(clients, monkeypatch, status, code, message):
    monkeypatch.setattr(config, 'GROQ_ONLY_MODE', False)
    groq, gemini = clients
    groq.side_effect = status_error(status, code, message)
    with ProviderBudget(3) as ledger:
        for _ in range(2):
            assert llm.generate_with_fallback_meta('fixture') == ('Gemini result', 'gemini', GEMINI)
        with pytest.raises(BudgetExceeded):
            llm.generate_with_fallback('fixture')
    assert [a['model'] for a in ledger.attempts] == [QWEN, GEMINI, GEMINI]
    assert ledger.attempts[0]['reason'].endswith('provider_unavailable')
    assert groq.call_count == 1 and gemini.call_count == 2


@pytest.mark.parametrize(('status','code','message'), [
    (429, 'rate_limit_exceeded', 'Rate limit reached for model Qwen in organization fixture'),
    (503, 'model_overloaded', 'Selected model is overloaded'),
    (404, 'model_not_found', 'Selected model unavailable'),
])
def test_model_specific_failure_tries_gpt(clients, status, code, message):
    groq, gemini = clients
    reply = MagicMock()
    reply.choices[0].message.content = 'GPT result'
    groq.side_effect = [status_error(status,code,message),reply]
    with ProviderBudget(2) as ledger:
        assert llm.generate_with_fallback('fixture') == 'GPT result'
    assert [a['model'] for a in ledger.attempts] == [QWEN, GPT]
    gemini.assert_not_called()


def test_application_failure_never_switches_model(clients):
    groq,gemini=clients
    groq.return_value.choices[0].message.content = '{}'
    def bad_validator(text):
        raise KeyError('application defect')
    with ProviderBudget(3) as ledger, pytest.raises(KeyError):
        llm.generate_with_fallback('fixture',validator=bad_validator)
    assert [a['model'] for a in ledger.attempts] == [QWEN]
    assert ledger.attempts[0]['status']=='returned'
    gemini.assert_not_called()


def test_failure_messages_and_logs_exclude_provider_body(clients, monkeypatch, caplog):
    monkeypatch.setattr(config, 'GROQ_ONLY_MODE', False)
    groq,gemini=clients
    groq.side_effect = status_error(404,'model_not_found','private-test-marker')
    gemini.side_effect = RuntimeError('private-test-marker')
    with ProviderBudget(3) as ledger, pytest.raises(RuntimeError,match='All LLM providers failed') as error:
        llm.generate_with_fallback('fixture')
    assert [a['model'] for a in ledger.attempts] == [QWEN,GPT,GEMINI]
    assert 'private-test-marker' not in str(error.value)+caplog.text+str(ledger.attempts)


def test_eligible_chain_and_health(clients, monkeypatch):
    import json
    from routes import generation_routes
    monkeypatch.setattr(generation_routes, 'get_admin_token', lambda: 'fixture')
    assert [entry['model'] for entry in config.configured_model_chain()] == [QWEN, GPT]
    health_disabled = asyncio.run(generation_routes.health())
    assert health_disabled['model'] == QWEN
    assert health_disabled['gemini_fallback_enabled'] is False
    assert health_disabled['gemini_fallback_status'] == 'disabled'
    assert health_disabled['effective_provider_order'] == [
        {'provider': 'groq', 'model': QWEN},
        {'provider': 'groq', 'model': GPT},
    ]
    assert 'fixture-groq-secret' not in json.dumps(health_disabled)
    assert 'fixture-gemini-secret' not in json.dumps(health_disabled)

    monkeypatch.setattr(config, 'GROQ_ONLY_MODE', False)
    assert [entry['model'] for entry in config.configured_model_chain()] == [QWEN, GPT, GEMINI]
    health_enabled = asyncio.run(generation_routes.health())
    assert health_enabled['model'] == QWEN
    assert health_enabled['gemini_fallback_enabled'] is True
    assert health_enabled['gemini_fallback_status'] == 'enabled'
    assert health_enabled['effective_provider_order'] == [
        {'provider': 'groq', 'model': QWEN},
        {'provider': 'groq', 'model': GPT},
        {'provider': 'gemini', 'model': GEMINI},
    ]
    assert 'fixture-groq-secret' not in json.dumps(health_enabled)
    assert 'fixture-gemini-secret' not in json.dumps(health_enabled)

    monkeypatch.setattr(config, 'GROQ_API_KEY', '')
    assert asyncio.run(generation_routes.health())['model'] == GEMINI


def test_enable_gemini_fallback_env_toggle_without_code_changes(clients, monkeypatch):
    import importlib
    import json
    from routes import generation_routes

    monkeypatch.setattr(generation_routes, 'get_admin_token', lambda: 'fixture')
    monkeypatch.setenv('GROQ_API_KEY', 'fixture-groq-secret')
    monkeypatch.setenv('GEMINI_API_KEY', 'fixture-gemini-secret')

    monkeypatch.setenv('ENABLE_GEMINI_FALLBACK', 'false')
    reloaded = importlib.reload(config)
    assert reloaded.ENABLE_GEMINI_FALLBACK is False
    assert reloaded.is_gemini_fallback_enabled() is False
    assert [e['model'] for e in reloaded.configured_model_chain()] == [QWEN, GPT]
    h_off = asyncio.run(generation_routes.health())
    assert h_off['gemini_fallback_enabled'] is False
    assert h_off['gemini_fallback_status'] == 'disabled'
    assert h_off['effective_provider_order'] == [
        {'provider': 'groq', 'model': QWEN},
        {'provider': 'groq', 'model': GPT},
    ]
    assert 'fixture-gemini-secret' not in json.dumps(h_off)

    monkeypatch.setenv('ENABLE_GEMINI_FALLBACK', 'true')
    reloaded = importlib.reload(config)
    assert reloaded.ENABLE_GEMINI_FALLBACK is True
    assert reloaded.is_gemini_fallback_enabled() is True
    assert reloaded.GEMINI_API_KEY == 'fixture-gemini-secret'
    assert [e['model'] for e in reloaded.configured_model_chain()] == [QWEN, GPT, GEMINI]
    h_on = asyncio.run(generation_routes.health())
    assert h_on['gemini_fallback_enabled'] is True
    assert h_on['gemini_fallback_status'] == 'enabled'
    assert h_on['effective_provider_order'] == [
        {'provider': 'groq', 'model': QWEN},
        {'provider': 'groq', 'model': GPT},
        {'provider': 'gemini', 'model': GEMINI},
    ]
    assert 'fixture-gemini-secret' not in json.dumps(h_on)

    monkeypatch.delenv('ENABLE_GEMINI_FALLBACK', raising=False)
    monkeypatch.delenv('GROQ_API_KEY', raising=False)
    monkeypatch.delenv('GEMINI_API_KEY', raising=False)
    importlib.reload(config)


def test_workflows_use_shared_dispatcher():
    from services import (topic_service, mcq_service, question_validation_service,
                          question_selection_service, notes_service, adaptive_service,
                          reevaluation_service, diagnostic_service, generation_service)
    for module in [topic_service, mcq_service, question_validation_service, question_selection_service, notes_service]:
        assert module.generate_with_fallback is llm.generate_with_fallback
    for module in [adaptive_service, reevaluation_service]:
        assert module.generate_with_fallback_meta is llm.generate_with_fallback_meta
    for module in [diagnostic_service,generation_service]:
        assert module.generate_mcqs is mcq_service.generate_mcqs
        assert module.validate_and_refine_mcqs is question_validation_service.validate_and_refine_mcqs


def test_malformed_request_body_stops_fallback(clients):
    groq, gemini = clients
    groq.side_effect = status_error(400, 'invalid_request_body', 'malformed request')
    with ProviderBudget(3) as ledger, pytest.raises(ValueError, match='request body'):
        llm.generate_with_fallback('fixture')
    assert len(ledger.attempts) == 1 and ledger.attempts[0]['reason'] == 'invalid_request'
    gemini.assert_not_called()


def test_quality_switch_from_second_groq_model_goes_to_gemini(clients, monkeypatch):
    monkeypatch.setattr(config, 'GROQ_ONLY_MODE', False)
    from services.adaptive_service import generate_supply
    from services.adaptive_prompt_service import SupplyPolicy
    from tests.test_adaptive_pipeline import C, T
    groq,gemini = clients
    bad = MagicMock()
    bad.choices[0].message.content = 'bad JSON'
    groq.side_effect = [status_error(404, 'model_not_found', 'model unavailable'), bad]
    gemini.return_value.text = '{"candidates":[],"unfulfilled":["source shortage"]}'
    args = ({'filename':'x','doc_version':1,'source_hash':'x'}, {'targets':[T]},
            {'shortages':{T['key']:1}}, C, [], SupplyPolicy(), 2)
    with ProviderBudget(3) as ledger:
        first = generate_supply(*args)
        second = generate_supply(*args,history=[first])
    assert first['model']==GPT and first['quality_signal']=='invalid_candidate_array'
    assert second['model']==GEMINI and second['fallback_reason']=='invalid_candidate_array'
    assert [a['model'] for a in ledger.attempts] == [QWEN,GPT,GEMINI]
