"""Provider-mocked academic pipeline and real accounting-hook tests."""
import copy,json
from unittest.mock import MagicMock
import pytest
from services import adaptive_service as A
from services import llm_service as L
from services.adaptive_budget import ProviderBudget,BudgetExceeded
from services.adaptive_prompt_service import SupplyPolicy,target_request

T={'key':'1/numerical','learning_area_name':'Addition','level':'subtopic','topic_name':'Arithmetic','question_type':'numerical','preferred_difficulty':1.4,'allocated_slots':1}
TARGET=target_request(T,1)
C=[{'chunk_id':1,'pages':[1],'text':'Adding two to three gives five. Addition combines two quantities into a total.'}]
Q={'target_id':T['key'],'question':'What is three plus two?','options':['5','4','6','7'],'correct':0,'explanation':'Adding two to three gives five.','topic':'Arithmetic','subtopic':'Addition','question_type':'numerical','difficulty':'easy','learning_objective':'Add small integers','chunk_id':1,'pages':[1],'supporting_evidence':[{'page':1,'chunk_id':1,'excerpt':C[0]['text']}]}
SEM={'independent_reasoning':'3+2=5, option zero.','solved_answer_index':0,'answer_matches_generated':True,'is_grounded_in_source':True,'is_clear_and_unambiguous':True,'has_single_correct_answer':True,'distractor_quality_ok':True,'explanation_consistent':True,'difficulty_accurate':True,'question_type_accurate':True,'is_verifiable':True,'quality_score':.9,'decision':'accept','reasons':[],'target_alignment':True}


def test_valid_and_uncertain_academic_candidates(monkeypatch):
    monkeypatch.setattr(A,'call_json',lambda *args:(dict(SEM),{'provider':'mock','model':'mock'}))
    accepted,audit=A.validate_candidate(copy.deepcopy(Q),TARGET,C)
    assert accepted['validation']['decision']=='accepted' and audit['status']=='accepted'
    for patch in [{'target_id':'wrong'},{'question_type':'conceptual'},{'supporting_evidence':[{'page':99,'chunk_id':1,'excerpt':C[0]['text']}]}]:
        assert A.validate_candidate(Q|patch,TARGET,C)[0] is None
    monkeypatch.setattr(A,'call_json',lambda *args:(SEM|{'is_grounded_in_source':False},{}))
    assert A.validate_candidate(Q,TARGET,C)[0] is None
    monkeypatch.setattr(A,'call_json',lambda *args:(SEM|{'target_alignment':False},{}))
    assert A.validate_candidate(Q,TARGET,C,repair=True)[0] is None


def test_repair_revalidated_and_no_shortcut(monkeypatch):
    responses=iter([(SEM|{'decision':'repair','solved_answer_index':1,'answer_matches_generated':False},{}),(Q,{}),(SEM,{})])
    monkeypatch.setattr(A,'call_json',lambda *args:next(responses))
    accepted,audit=A.validate_candidate(Q,TARGET,C)
    assert accepted['validation']['repair_attempts']==1 and audit['status']=='repaired'
    assert accepted['validation']['repair_history']
    calls=[]
    monkeypatch.setattr(A,'call_json',lambda *args:(calls.append(1) or (Q,{})))
    assert A.validate_candidate(Q|{'options':['5','5','6','7']},TARGET,C,repair=True)[0] is None
    assert calls==[]


def test_surplus_and_exact_dedup(monkeypatch):
    q2=Q|{'question':'Add two and three: what total results?'}
    responses=iter([({'candidates':[Q,q2],'unfulfilled':[]},{'provider':'mock','model':'mock'}),(SEM,{}),(SEM,{})])
    monkeypatch.setattr(A,'call_json',lambda *args:next(responses))
    monkeypatch.setattr(A,'deduplicate_candidate',lambda q,bank:(True,None))
    result=A.generate_supply({'filename':'fixture.pdf','doc_version':1,'source_hash':'hash'},{'targets':[T]},{'shortages':{T['key']:1}},C,[],SupplyPolicy(),24)
    assert len(result['accepted'])==2 and result['candidates_requested']==2
    assert result['accepted'][0]['validation']['issues']


def test_exact_and_semantic_duplicates(monkeypatch):
    assert A.deduplicate_candidate(Q,[Q])==(False,'exact_duplicate')
    import numpy as np
    monkeypatch.setattr(A,'local_embeddings',lambda qs:np.ones((len(qs),2))/2**.5)
    monkeypatch.setattr(A.selection,'_confirm_semantic_duplicate',lambda *args:True)
    assert A.deduplicate_candidate(Q,[Q|{'question':'Equivalent question'}])[1]=='semantic_duplicate'
    monkeypatch.setattr(A.selection,'_confirm_semantic_duplicate',lambda *args:None)
    assert A.deduplicate_candidate(Q,[Q|{'question':'Uncertain question'}])[0] is False


def test_actual_attempt_budget_includes_fallback(monkeypatch):
    client=MagicMock();client.models.generate_content.side_effect=RuntimeError('test outage')
    monkeypatch.setattr(L,'_gemini_client',client)
    with ProviderBudget(1):
        with pytest.raises(BudgetExceeded):
            L.generate_with_fallback_meta('fixture',provider_chain_override=[{'provider':'gemini','model':'first'},{'provider':'gemini','model':'fallback'}],max_retries_per_provider=0,allow_gemini_fallback=True)
    assert client.models.generate_content.call_count==1


def test_internal_route_authentication():
    from fastapi.testclient import TestClient
    from main import app
    client=TestClient(app)
    assert client.post('/assessments/adaptive/prepare',json={'stage':'select'}).status_code==403

@pytest.mark.parametrize('field,value',[
    ('has_single_correct_answer',False),('answer_matches_generated',False),
    ('explanation_consistent',False),('question_type_accurate',False),
    ('solved_answer_index',1),('is_verifiable',False),
])
def test_academic_defects_never_accepted(monkeypatch,field,value):
    monkeypatch.setattr(A,'call_json',lambda *args:(SEM|{field:value},{}))
    assert A.validate_candidate(Q,TARGET,C,repair=True)[0] is None


def test_generation_budget_preserves_valid_partial_supply(monkeypatch):
    q2=Q|{'question':'A distinct addition problem'}
    calls=iter([({'candidates':[Q,q2]},{}),(SEM,{})])
    def call(*args):
        try:return next(calls)
        except StopIteration:raise BudgetExceeded('fixture limit')
    monkeypatch.setattr(A,'call_json',call)
    monkeypatch.setattr(A,'deduplicate_candidate',lambda *args:(True,None))
    result=A.generate_supply({'filename':'fixture.pdf','doc_version':1,'source_hash':'hash'},
        {'targets':[T]},{'shortages':{T['key']:1}},C,[],SupplyPolicy(),24)
    assert len(result['accepted'])==1
    assert result['audit'][-1]['reason']=='budget_exhausted'


def test_source_provider_failure_and_budget_do_not_invent_support(monkeypatch):
    def failure(*args):raise RuntimeError('fixture outage')
    monkeypatch.setattr(A,'call_json',failure)
    assert A.verify_targets([T],C)[0]['status']=='verification_unavailable'
    def exhausted(*args):raise BudgetExceeded('fixture budget')
    monkeypatch.setattr(A,'call_json',exhausted)
    result=A.verify_targets([T,T],C)
    assert len(result)==1 and result[0]['status']=='verification_unavailable'


def test_invalid_json_and_zero_shortage(monkeypatch):
    monkeypatch.setattr(A,'generate_with_fallback_meta',lambda *a,**k:('bad json','mock','mock'))
    with pytest.raises(json.JSONDecodeError):A.call_json('fixture',{})
    def forbidden(*args):raise AssertionError('No provider call expected')
    monkeypatch.setattr(A,'call_json',forbidden)
    result=A.generate_supply({}, {'targets':[T]}, {'shortages':{T['key']:0}},C,[],SupplyPolicy(),24)
    assert result['candidates_requested']==0
