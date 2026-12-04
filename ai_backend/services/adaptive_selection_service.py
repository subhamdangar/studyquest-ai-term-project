"""Pure Step 12 constrained ranking. No providers, database writes or exposure policy.

Eligibility/lineage identities are supplied by Moodle's Step 11 snapshot. Dynamic
ranking preserves maximum bipartite cardinality; it is not a global score optimum.
Missing optional quality/objective components redistribute their positive weights.
Similarity is supplied by the existing local Step 5 embedding adapter; absent
similarity is explicitly reported, never represented as measured dissimilarity.
"""
from __future__ import annotations
import math
import unicodedata
from collections import Counter
from dataclasses import asdict, dataclass
from typing import Callable

VERSION = "adaptive_selection_v1"

@dataclass(frozen=True)
class SelectionPolicy:
    quality: float = .40
    difficulty: float = .35
    coverage: float = .25
    redundancy: float = .30

    def __post_init__(self):
        for value in asdict(self).values():
            if isinstance(value, bool) or not isinstance(value, (int, float)) or not math.isfinite(value) or not 0 <= value <= 1:
                raise ValueError("Invalid selection weight")
        if abs(self.quality + self.difficulty + self.coverage - 1) > 1e-12 or self.difficulty == 0:
            raise ValueError("Ranking weights must sum to one and difficulty must remain positive")


def unit(value):
    if isinstance(value, bool) or not isinstance(value, (int, float)) or not math.isfinite(value) or not 0 <= value <= 1:
        raise ValueError("Component outside [0,1]")
    return float(value)


def score(quality, difficulty, coverage, similarity, policy=SelectionPolicy()):
    values = {"quality": quality, "difficulty": difficulty, "coverage": coverage}
    weights = {k: getattr(policy, k) for k, v in values.items() if v is not None}
    denominator = sum(weights.values())
    if denominator <= 0:
        raise ValueError("No usable ranking components")
    effective = {k: w / denominator for k, w in weights.items()}
    base = sum(effective[k] * unit(values[k]) for k in effective)
    redundancy = unit(similarity) if similarity is not None else 0
    return {"components": values, "missing_components": [k for k, v in values.items() if v is None] + (["semantic_similarity"] if similarity is None else []),
            "effective_weights": effective, "similarity": similarity, "base_score": base,
            "redundancy_multiplier": 1-policy.redundancy*redundancy,
            "score": base*(1-policy.redundancy*redundancy)}


def difficulty_fit(label, preferred):
    if isinstance(preferred, bool) or not isinstance(preferred, (int,float)) or not math.isfinite(preferred) or not 1 <= preferred <= 3:
        raise ValueError("Invalid preferred difficulty")
    if label not in ("easy", "medium", "hard"):
        raise ValueError("Missing mandatory difficulty")
    return 1-abs(("easy", "medium", "hard").index(label)+1-preferred)/2


def objective_key(candidate, target):
    value = candidate.get("learning_objective")
    return (str(target["learning_area_id"]), " ".join(unicodedata.normalize("NFC",value).casefold().split())) if isinstance(value,str) and value.strip() else None


def maximum_matching(slots, candidates):
    """Augmenting-path cardinality, same identity/slot model as Step 11."""
    edges = {i: sorted({str(c["identity"]) for c in candidates if key in c["target_keys"]}) for i,key in enumerate(slots)}
    owners = {}
    def visit(slot, seen):
        for identity in edges[slot]:
            if identity in seen:
                continue
            seen.add(identity)
            if identity not in owners or visit(owners[identity],seen):
                owners[identity]=slot
                return True
        return False
    for i in range(len(slots)):
        visit(i,set())
    return len(owners)


def matching_objective(slots,candidates):
    """Lexicographic maximum cardinality, then original-bank reuse via min-cost flow.
    Each identity has unit capacity; a newly generated identity costs one. Successive
    shortest residual paths permit reassignment rather than naive greedy reservation.
    """
    from collections import deque
    graph={}
    def edge(a,b,cost):
        graph.setdefault(a,[]);graph.setdefault(b,[])
        graph[a].append([b,1,cost,len(graph[b])]);graph[b].append([a,0,-cost,len(graph[a])-1])
    ids={}
    for q in candidates:
        key=str(q['identity']);ids.setdefault(key,{'new':True,'targets':set()})
        ids[key]['new'] &= bool(q.get('generated_for_job',False));ids[key]['targets'].update(q['target_keys'])
    source=('source',);sink=('sink',)
    for i,key in enumerate(slots):
        edge(source,('slot',i),0)
        for identity,info in sorted(ids.items()):
            if key in info['targets']:edge(('slot',i),('id',identity),0)
    for identity,info in sorted(ids.items()):edge(('id',identity),sink,int(info['new']))
    flow=cost=0
    while source in graph and sink in graph:
        dist={source:0};prev={};queue=deque([source]);queued={source}
        while queue:
            node=queue.popleft();queued.discard(node)
            for index,(to,cap,weight,reverse) in enumerate(graph[node]):
                if cap and dist[node]+weight<dist.get(to,math.inf):
                    dist[to]=dist[node]+weight;prev[to]=(node,index)
                    if to not in queued:queue.append(to);queued.add(to)
        if sink not in dist:break
        node=sink
        while node!=source:
            before,index=prev[node];arc=graph[before][index];arc[1]-=1;graph[node][arc[3]][1]+=1;node=before
        flow+=1;cost+=dist[sink]
    return flow,flow-cost


def select(plan: dict, candidates: list[dict], policy=SelectionPolicy(), similarity: Callable | None=None):
    """Pick best currently ranked edge only when residual maximum is preserved."""
    targets = {t["key"]:t for t in plan["targets"]}
    if len(targets)!=len(plan["targets"]):
        raise ValueError("Duplicate target")
    slots=[]
    for key,t in targets.items():
        n=t["allocated_slots"]
        if type(n) is not int or not 0<=n<=100:
            raise ValueError("Invalid allocation")
        slots.extend([key]*n)
        difficulty_fit("medium",t["preferred_difficulty"])
    if len(slots)>100:
        raise ValueError("Assessment too large")
    pool=[]
    unique_versions=set()
    for c in candidates:
        if c.get("unavailable_reason") is not None:
            continue
        if not c.get("identity") or not c.get("questionid") or not c.get("qversionid"):
            raise ValueError("Missing stable/version identity")
        key=(str(c["identity"]),int(c["questionid"]),int(c["qversionid"]))
        if key in unique_versions:
            raise ValueError("Duplicate candidate version")
        unique_versions.add(key)
        if c.get("confirmed_duplicate",False):
            continue
        if c.get("quality_score") is not None:
            unit(c["quality_score"])
        pool.append(c)
    required=maximum_matching(slots,pool)
    prefer_original=any(c.get("generated_for_job",False) for c in pool)
    required_original=matching_objective(slots,pool)[1] if prefer_original else required
    selected=[]; objectives=Counter(); remaining=list(slots)
    while len(selected)<required:
        options=[]
        for target_key in sorted(set(remaining)):
            t=targets[target_key]
            for c in pool:
                if target_key not in c["target_keys"]:
                    continue
                obj=objective_key(c,t)
                sim=0.0 if not selected else (max(unit(similarity(c,s)) for s in selected) if similarity else None)
                audit=score(c.get("quality_score"),difficulty_fit(c["difficulty"],t["preferred_difficulty"]),1/(1+objectives[obj]) if obj else None,sim,policy)
                options.append(((-audit["score"],target_key,str(c["identity"]),int(c["questionid"]),int(c["qversionid"])),c,t,obj,audit))
        options.sort(key=lambda row:row[0])
        for _,c,t,obj,audit in options:
            residual=list(remaining);residual.remove(t["key"])
            other=[q for q in pool if str(q["identity"])!=str(c["identity"])]
            if maximum_matching(residual,other) < required-len(selected)-1:
                continue
            if prefer_original:
                original_used=sum(not x.get('generated_for_job',False) for x in selected)+int(not c.get('generated_for_job',False))
                if matching_objective(residual,other)[1]<required_original-original_used:
                    continue
            selected.append({**c,"target":t["key"],"selection_step":len(selected)+1,"origin":"adaptive_generation" if c.get("generated_for_job",False) else "existing_question_bank","ranking":audit})
            if obj:objectives[obj]+=1
            remaining=residual;pool=other
            break
        else:
            raise RuntimeError("Matching invariant violated")
    counts=Counter(q["target"] for q in selected)
    shortages={k:t["allocated_slots"]-counts[k] for k,t in targets.items()}
    return {"selection_policy":VERSION,"weights":asdict(policy),"maximum_reuse":required,"maximum_original_bank_reuse":required_original,"selected":selected,
            "shortages":shortages,"total_missing":sum(shortages.values()),"requested":len(slots)}
