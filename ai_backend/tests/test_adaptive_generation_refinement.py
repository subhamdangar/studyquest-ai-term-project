import config
import numpy as np
import pytest
from services import adaptive_service as service
from services.adaptive_prompt_service import passages, resolve_candidate, SupplyPolicy
from services.adaptive_freshness import screen
from tests.test_adaptive_pipeline import Q,C,T,TARGET,SEM

def test_server_owned_evidence_and_legacy_normalization():
    q={k:v for k,v in Q.items() if k not in ('pages','supporting_evidence','chunk_id')}
    key=next(iter(passages(C)))
    resolved,error=resolve_candidate(q|{'source_id':key},C)
    assert error is None and resolved['supporting_evidence'][0]['excerpt'] in C[0]['text']
    for patch,reason in [({'source_id':'unknown'},'unknown_source_id'),({'source_id':key,'pages':[99]},'conflicting_source_formats')]:
        assert resolve_candidate(q|patch,C)[1]==reason
    ref=Q['supporting_evidence'][0]
    assert resolve_candidate(Q|{'chunk_id':'1','pages':['1'],'supporting_evidence':[ref|{'page':'1','chunk_id':'1'}]},C)[1] is None
    for patch,reason in [({'page':0},'evidence_page_mismatch'),({'excerpt':'This quotation is entirely fabricated.'},'excerpt_not_in_source')]:
        assert resolve_candidate(Q|{'supporting_evidence':[ref|patch]},C)[1]==reason

def test_fair_history_and_quality_switch(monkeypatch):
    calls=[]
    def mock(prompt,schema):
        calls.append((service.GENERATION_CHAIN.get(),prompt))
        return {'candidates':[],'unfulfilled':[]},dict(config.LLM_FALLBACK_CHAIN[0])
    monkeypatch.setattr(service,'call_json',mock)
    monkeypatch.setattr(config,'GROQ_API_KEY','fixture')
    targets=[T|{'key':str(i)} for i in range(5)]
    args=({'filename':'x','doc_version':1,'source_hash':'x'},{'targets':targets},{'shortages':{str(i):1 for i in range(5)}},C,[],SupplyPolicy(batch_candidates=3,micro_batch_candidates=3),3)
    first=service.generate_supply(*args)
    second=service.generate_supply(*args,history=[first])
    assert [r['requested'] for r in first['per_target'].values()]==[1,1,1,0,0]
    assert all(second['per_target'][k]['requested']==1 for k in ['3','4'])
    assert calls[1][0][0]==config.LLM_FALLBACK_CHAIN[1] and second['fallback_reason']=='unexplained_partial_output'
    first['quality_signal']=None
    service.generate_supply(*args,history=[first]);assert calls[-1][0][0]==config.LLM_FALLBACK_CHAIN[0]

def test_local_freshness_identity_numeric_paraphrase_and_different_objectives():
    def candidate(i,stem):return {'identity':i,'question':stem,'unavailable_reason':None}
    history=[candidate(1,'Compute 2 plus 3.')]
    pool=[candidate(1,'A corrected version'),candidate(2,'Compute 4 plus 9.'),candidate(3,'Find the sum of two and three.'),candidate(4,'Why does addition commute?')]
    def embeddings(rows):return np.array([[1.,0,0],[0.,1,0],[1.,0,0],[0.,0,1]])
    result,counts=screen(pool,history,embeddings)
    assert [q['unavailable_reason'] for q in result]==['previous_assignment_or_exposure','equivalent_exposure','equivalent_exposure',None]
    assert counts['eligible']==1
    assert screen([pool[0]],[],lambda q:None)[1]['eligible']==1

def test_missing_context_never_sent_for_acceptance(monkeypatch):
    def forbidden(*args):raise AssertionError('unexpected verifier call')
    monkeypatch.setattr(service,'call_json',forbidden)
    assert service.validate_candidate(Q|{'question':'Using the above table, what is the median?'},TARGET,C)[1]['reason']=='unresolved_external_reference'


def test_real_dispatch_uses_alternate_model_on_next_round(monkeypatch):
    import json
    from services import llm_service
    from services.adaptive_budget import ProviderBudget
    used=[]
    def sdk(prompt,model,format_schema=None):
        used.append(model)
        return json.dumps({'candidates':[],'unfulfilled':[]})
    monkeypatch.setattr(llm_service,'_call_gemini',sdk)
    monkeypatch.setattr(llm_service,'_call_groq',sdk)
    monkeypatch.setattr(config,'GROQ_API_KEY','fixture')
    args=({'filename':'x','doc_version':1,'source_hash':'x'},{'targets':[T]},{'shortages':{T['key']:1}},C,[],SupplyPolicy(),2)
    with ProviderBudget(3):
        first=service.generate_supply(*args)
        second=service.generate_supply(*args,history=[first])
    assert used==[config.LLM_FALLBACK_CHAIN[0]['model'],config.LLM_FALLBACK_CHAIN[1]['model']]
    assert second['fallback_reason']=='unexplained_partial_output'


def test_verified_handle_supplies_source_to_solver(monkeypatch):
    question={k:v for k,v in Q.items() if k not in ('pages','supporting_evidence','chunk_id')}
    question['source_id']=next(iter(passages(C)))
    def solver(prompt,schema):
        assert C[0]['text'] in prompt and 'independently solvable' in prompt
        return dict(SEM),{}
    monkeypatch.setattr(service,'call_json',solver)
    accepted,audit=service.validate_candidate(question,TARGET,C)
    assert accepted['chunk_id']==1 and audit['status']=='accepted'


def test_malformed_batch_and_technical_fallback_are_accounted_separately(monkeypatch):
    from unittest.mock import MagicMock
    from services import llm_service
    from services.adaptive_budget import ProviderBudget
    groq,gemini=MagicMock(),MagicMock()
    def reply(text):
        result=MagicMock()
        result.choices[0].message.content=text
        return result
    partial=reply('{"candidates":[],"unfulfilled":["insufficient source"]}')
    groq.with_options.return_value.chat.completions.create.side_effect=[RuntimeError('model failure'), partial, reply('malformed'), partial]
    monkeypatch.setattr(llm_service,'_gemini_client',gemini)
    monkeypatch.setattr(llm_service,'_groq_client',groq)
    monkeypatch.setattr(config,'GROQ_API_KEY','fixture')
    args=({'filename':'x','doc_version':1,'source_hash':'x'},{'targets':[T]},{'shortages':{T['key']:1}},C,[],SupplyPolicy(),2)
    with ProviderBudget(4) as ledger:
        recovered=service.generate_supply(*args)
        assert not recovered['quality_signal'] and recovered['provider']=='groq'
        malformed=service.generate_supply(*args)
        switched=service.generate_supply(*args,history=[malformed])
    assert [a['status'] for a in ledger.attempts]==['failed','returned','returned','returned']
    assert [a['model'] for a in ledger.attempts]==['qwen/qwen3.8-27b','openai/gpt-oss-120b']*2
    gemini.models.generate_content.assert_not_called()
    assert ledger.attempts[0]['reason']=='RuntimeError'
    assert malformed['candidates_returned'] is None and malformed['per_target'][T['key']]['returned'] is None
    assert switched['fallback_reason']=='invalid_candidate_array' and switched['provider']=='groq'


def test_accepted_supply_survives_quality_switch_and_only_missing_target_requested(monkeypatch):
    key=T['key']
    other=T|{'key':'other'}
    document={'filename':'x','doc_version':1,'source_hash':'x'}
    plan={'targets':[T,other]}
    bad=Q|{'target_id':'other','chunk_id':99}
    first={'candidates':[Q,bad,bad]}
    second={'candidates':[Q|{'target_id':'other','question':'Which two entries sum to ten?'}]}
    replies=iter([(first,{'model':config.LLM_FALLBACK_CHAIN[0]['model']}),(SEM,{}),(second,{}),(SEM,{})])
    monkeypatch.setattr(service,'call_json',lambda *args:next(replies))
    monkeypatch.setattr(service,'deduplicate_candidate',lambda *args:(True,None))
    monkeypatch.setattr(config,'GROQ_API_KEY','fixture')
    original=service.generate_supply(document,plan,{'shortages':{key:1,'other':1}},C,[],SupplyPolicy(micro_batch_candidates=4),4)
    fresh=service.generate_supply(document,plan,{'shortages':{key:0,'other':1}},C,original['accepted'],SupplyPolicy(micro_batch_candidates=4),2,[original])
    assert [q['target_id'] for q in original['accepted']+fresh['accepted']]==[key,'other']
    assert fresh['fallback_reason']=='repeated_candidate_defects' and list(fresh['per_target'])==['other']
    assert original['per_target']['other']==dict(requested=2,returned=2,accepted=0,rejected=2,withheld=0,unfulfilled=1)


def test_interpretation_and_missing_training_data(monkeypatch):
    target=TARGET|{'question_type':'interpretation'}
    q=Q|{'question_type':'interpretation','question':'A tally shows two new entries added to three original entries. What does the resulting count of five represent?',
         'options':['The combined size of the groups','The difference between the groups','The largest group','The mean group size']}
    monkeypatch.setattr(service,'call_json',lambda *args:(SEM,{}))
    assert service.validate_candidate(q,target,C)[0] is not None
    missing=Q|{'question':'At x = 3, which class wins the nearest-neighbour vote?'}
    def reject(prompt,schema):
        assert 'Reject missing training data' in prompt
        return SEM|{'is_verifiable':False,'decision':'reject','target_alignment':False},{}
    monkeypatch.setattr(service,'call_json',reject)
    assert service.validate_candidate(missing,TARGET,C)[1]['reason']=='academic_rejection'


def test_equivalent_group_exposure_is_independent_of_inventory_order():
    import math
    def candidate(i):
        return {'identity':i, 'question':str(i)+' unique '+chr(97+i), 'unavailable_reason':None}
    history=[candidate(0)]
    def embed(rows):
        angles=[{0:0,1:36,2:18}[int(r['question'].split()[0])] for r in rows]
        return np.array([[math.cos(math.radians(a)), math.sin(math.radians(a))] for a in angles])
    for order in ([1,2],[2,1]):
        result,_=screen([candidate(i) for i in order],history,embed)
        assert all(q['unavailable_reason']=='equivalent_exposure' for q in result)


def test_last_eligible_model_reports_exhaustion(monkeypatch):
    monkeypatch.setattr(config,'GROQ_ONLY_MODE',False)
    monkeypatch.setattr(config,'GROQ_API_KEY','')
    monkeypatch.setattr(service,'call_json',lambda *a:({}, dict(config.LLM_FALLBACK_CHAIN[-1])))
    result=service.generate_supply({'filename':'x','doc_version':1,'source_hash':'x'},{'targets':[T]},
                                   {'shortages':{T['key']:1}},C,[],SupplyPolicy(),2)
    assert result['eligible_models_exhausted'] and result['quality_signal']=='invalid_candidate_array'
