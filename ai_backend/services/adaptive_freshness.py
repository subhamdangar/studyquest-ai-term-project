"""Local novelty checks for adaptive inventory and membership of exposure groups."""
import re
import unicodedata
from collections import Counter

NUMERIC_LITERAL = re.compile(r'(?<!\w)\d+(?:\.\d+)?')


def stem_key(text):
    return ' '.join(unicodedata.normalize('NFC', text).casefold().split()).strip(' ?!.')


def equivalent(left, right, cosine):
    a, b = stem_key(left['question']), stem_key(right['question'])
    if a == b:
        return 'same_stem'
    # Keep signs, operators and units when comparing numeric substitutions.
    if NUMERIC_LITERAL.sub('#', a) == NUMERIC_LITERAL.sub('#', b):
        return 'numerical_variant'
    if cosine >= 0.93:
        return 'near_paraphrase'
    return None


def screen(candidates, history, embed):
    pool = [dict(q) for q in candidates]
    seen = {q['identity'] for q in history if 'identity' in q}
    for q in pool:
        if q.get('unavailable_reason') is None and q['identity'] in seen:
            q['unavailable_reason'] = 'previous_assignment_or_exposure'
    eligible = [q for q in pool if q.get('unavailable_reason') is None]
    items = history + eligible
    parents = {}
    exposed = {}

    def root(identity):
        while identity in parents:
            identity = parents[identity]
        return identity

    if eligible and len(items) > 1:
        # Embedding failure aborts selection. Both the audit and the matcher use this screen.
        vectors = embed([{'question': q['question']} for q in items])
        from services.question_selection_service import cosine_similarity
        for i, q in enumerate(eligible, len(history)):
            for j in range(i):
                other = items[j]
                reason = equivalent(q, other, cosine_similarity(vectors[i], vectors[j]))
                if reason is None:
                    continue
                if j < len(history):
                    exposed[q['identity']] = reason
                else:
                    left, right = root(q['identity']), root(other['identity'])
                    if left != right:
                        parents[left] = right

    # Resolve exposure after comparing every pair so a late match protects the whole group.
    blocked = {root(identity) for identity in exposed}
    for q in eligible:
        identity = q['identity']
        q['bank_identity'] = identity
        q['identity'] = root(identity)
        if q['identity'] in blocked:
            q['unavailable_reason'] = 'equivalent_exposure'
            q['freshness_reason'] = exposed.get(identity, 'equivalent_group')
    counts = Counter(q.get('unavailable_reason') or 'eligible' for q in pool)
    return pool, dict(counts)
