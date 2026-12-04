import itertools, math, random
import pytest
from services.adaptive_selection_service import SelectionPolicy, score, difficulty_fit, select, maximum_matching


def target(k,n=1,d=2):
    return {'key':k,'learning_area_id':k,'allocated_slots':n,'preferred_difficulty':d}


def candidate(i,keys,**kw):
    return dict(identity=i,questionid=i,qversionid=i,target_keys=keys,difficulty='medium',quality_score=.9,learning_objective='a',unavailable_reason=None,**kw)


def test_reference_and_missing_components():
    assert score(.9,.8,1,.2)['score']==pytest.approx(.8366)
    assert score(None,.8,None,0)['score']==pytest.approx(.8)
    assert score(None,.8,1,None)['effective_weights']==pytest.approx({'difficulty':.35/.6,'coverage':.25/.6})
    assert [difficulty_fit(x,1.4) for x in ['easy','medium','hard']]==pytest.approx([.8,.7,.2])
    for bad in [float('nan'),float('inf'),-.01,1.1,True]:
        with pytest.raises(ValueError):score(bad,.8,1,0)
    with pytest.raises(ValueError):SelectionPolicy(quality=.8)


def test_competing_targets_matching_counterexample():
    # Best flexible question must go to B; A alone can use the second question.
    q=[candidate(1,['A','B']),candidate(2,['A'])];q[1]['quality_score']=.1
    result=select({'targets':[target('A'),target('B')]},q)
    assert result['maximum_reuse']==2 and result['total_missing']==0
    assert {(x['identity'],x['target']) for x in result['selected']}=={(1,'B'),(2,'A')}
    assert result==select({'targets':[target('B'),target('A')]},list(reversed(q)))


def test_dynamic_objectives_similarity_and_exclusions():
    q=[candidate(i,['A']) for i in range(1,5)]
    q[2]['learning_objective']='different';q[3]['unavailable_reason']='previously_exposed'
    p={'targets':[target('A',3)]}
    r=select(p,q,similarity=lambda a,b: 1 if a['learning_objective']==b['learning_objective'] else 0)
    assert [s['identity'] for s in r['selected']]==[1,3,2]
    assert r['selected'][2]['ranking']['components']['coverage']==.5
    assert select(p,[])['total_missing']==3
    q[1]['identity']=1
    assert select(p,q)['maximum_reuse']==2
    for reason in ['pending_review','quarantined_or_invalidated','wrong_scope_or_version','superseded_version']:
        q=[candidate(1,['A'])];q[0]['unavailable_reason']=reason
        assert not select(p,q)['selected']


def brute(slots,candidates):
    # Independent exhaustive assignment reference for small random graphs.
    identities=sorted({c['identity'] for c in candidates})
    edges={(k,c['identity']) for c in candidates for k in c['target_keys']}
    best=0
    for assignment in itertools.product([None]+identities,repeat=len(slots)):
        used=[x for x in assignment if x is not None]
        if len(set(used))==len(used) and all(x is None or (k,x) in edges for k,x in zip(slots,assignment)):
            best=max(best,len(used))
    return best


def test_independent_random_graph_reference():
    rng=random.Random(12)
    for _ in range(60):
        ts=[target(k) for k in 'ABC'];cs=[candidate(i,[k for k in 'ABC' if rng.random()<.5]) for i in range(1,5)]
        expected=brute(list('ABC'),cs)
        assert maximum_matching(list('ABC'),cs)==expected
        assert len(select({'targets':ts},cs)['selected'])==expected


def test_new_supply_cannot_displace_maximum_original_reuse():
    q=[candidate(1,['A']),candidate(2,['A'])]
    q[0]['quality_score']=.1;q[1]['quality_score']=.1
    q += [candidate(i,['A'],generated_for_job=True) for i in [3,4]]
    r=select({'targets':[target('A',3)]},q)
    assert sum(not x.get('generated_for_job',False) for x in r['selected'])==2
    assert r['maximum_original_bank_reuse']==2
