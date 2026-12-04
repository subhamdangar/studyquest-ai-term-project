<?php
/** Pure evidence selection and aggregation; inputs are authorized course-scoped snapshots. */
namespace local_studyquestai\local;

final class mastery_engine {
    public const TYPES = ['conceptual', 'numerical', 'application', 'interpretation'];
    public const DIFFICULTIES = ['easy', 'medium', 'hard'];

    /** Shared conservative identity policy for mastery and fresh-inventory analysis. */
    public static function identity_resolver(array $lineage): \Closure {
        // Replacement edges form equivalence components, including chains and cycles.
        $parent = [];
        $root = static function ($id) use (&$parent) {
            while (isset($parent[$id]) && $parent[$id] !== $id) { $id = $parent[$id]; }
            return $id;
        };
        foreach ($lineage as $edge) {
            $a = $root((int)$edge[0]); $b = $root((int)$edge[1]);
            if ($a && $b && $a !== $b) { $parent[max($a,$b)] = min($a,$b); }
        }
        return $root;
    }

    public static function calculate(array $input, array $thresholds = [5,10,20]): array {
        $topics = []; foreach ($input['topics'] as $t) { $topics[(int)$t['id']] = $t; }
        $root = self::identity_resolver($input['lineage']);
        $responses = []; foreach ($input['responses'] as $r) { $responses[(int)$r['questionattemptid']] = $r; }
        $exposures = $input['exposures'];
        usort($exposures, static fn($a,$b) => [$a['started'],$a['created'],$a['attempt_number'],$a['attemptid'],$a['id']]
            <=> [$b['started'],$b['created'],$b['attempt_number'],$b['attemptid'],$b['id']]);
        $profiles = []; $diagnostics = []; $seen = []; $completed = []; $seenresponses = [];
        $coverage = array_fill_keys(['stored_responses','eligible_responses','pending_review_responses','excluded_responses',
            'completed_questions','answered_questions','unanswered_questions','unclassified_completed_questions',
            'independent_exposures','independently_answered','unanswered_first_exposures','unfinished_first_exposures',
            'repeated_exposures','repeated_responses','unknown_identity_exposures','preview_exposures','missing_metadata',
            'correct_responses','incorrect_responses','unanswered_responses','partially_correct_responses','ungraded_responses','withheld_first_exposures'],0);
        $coverage['stored_responses'] = count($responses);
        foreach ($responses as $r) {
            $k = $r['evidence_status'] . '_responses'; if (isset($coverage[$k])) { $coverage[$k]++; }
            $k = $r['response_outcome'] . '_responses'; if (isset($coverage[$k])) { $coverage[$k]++; }
        }
        $practice = ['correct'=>0,'incorrect'=>0,'unanswered'=>0,'partially_correct'=>0,'ungraded'=>0,'withheld'=>0];
        $make = static function ($dimension, $key, $label, $extra=[]) use (&$profiles) {
            $id = "$dimension:$key";
            if (!isset($profiles[$id])) {
                $profiles[$id] = ['dimension'=>$dimension,'key'=>(string)$key,'label'=>$label,'correct'=>0,'incorrect'=>0,
                    'first_exposures'=>0,'answered'=>0,'unanswered'=>0,'repeated_exposures'=>0,
                    'direct_observations'=>0,'descendant_observations'=>0,'last_assessment_at'=>null,
                    'response_ids'=>[],'topic_ids'=>[],'subtopic_ids'=>[]] + $extra;
            }
            return $id;
        };
        $make('overall','all','Overall');
        foreach ($topics as $id=>$t) { $make($t['level']==='topic'?'topics':'subtopics',$id,$t['canonical_name'],['topicid'=>$id,'parent_topicid'=>(int)$t['parent_topicid']]); }
        foreach (self::TYPES as $t) { $make('question_types',$t,ucfirst($t)); }
        foreach (self::DIFFICULTIES as $d) { $make('difficulty',$d,ucfirst($d)); }

        foreach ($exposures as $e) {
            if (!empty($e['preview'])) { $coverage['preview_exposures']++; continue; }
            $r = $responses[(int)$e['id']] ?? null;
            if ($r) { $seenresponses[(int)$r['id']] = true; }
            // Only mapped StudyQuest questions belong to assessment coverage; unknown legacy slots are diagnostic.
            $identity = $root((int)($e['questionid'] ?? 0));
            if (!$identity || !empty($e['identity_uncertain'])) {
                $coverage['unknown_identity_exposures']++;
                $diagnostics[] = ['questionattemptid'=>(int)$e['id'],'responseid'=>$r ? (int)$r['id'] : null,'reason'=>'uncertain_identity'];
                if ($identity) { $seen[$identity] = true; }
                continue;
            }
            $repeat = isset($seen[$identity]); $seen[$identity] = true;
            $finished = $e['state'] === 'finished';
            $outcome = $r['response_outcome'] ?? 'missing_response';
            $answered = isset($r['has_answer']) ? (bool)$r['has_answer'] : in_array($outcome,['correct','incorrect','partially_correct'],true);
            $qualityok = $r && $r['evidence_status'] === 'eligible'
                && (!array_key_exists('bank_status',$r) || $r['bank_status'] === 'active')
                && (empty($r['association_status']) || $r['association_status'] === 'active');
            if ($finished) {
                $completed[(int)$e['attemptid']] = true;
                $coverage['completed_questions']++;
                if ($answered) { $coverage['answered_questions']++; }
                else if ($outcome === 'unanswered') { $coverage['unanswered_questions']++; }
                else { $coverage['unclassified_completed_questions']++; }
            }
            if ($repeat) {
                $coverage['repeated_exposures']++;
                if ($r) {
                    $coverage['repeated_responses']++;
                    if ($qualityok && isset($practice[$outcome])) { $practice[$outcome]++; }
                    else { $practice['withheld']++; }
                }
            } else {
                $coverage['independent_exposures']++;
                if ($finished && $answered) { $coverage['independently_answered']++; }
                if ($finished && $outcome === 'unanswered') { $coverage['unanswered_first_exposures']++; }
                if (!$finished) { $coverage['unfinished_first_exposures']++; }
            }
            $reason = $repeat ? 'repeated_exposure' : (!$finished ? 'unfinished_first_exposure' : (!$r ? 'missing_response' :
                ($r['evidence_status'] !== 'eligible' ? $r['evidence_status'] :
                (!in_array($outcome,['correct','incorrect'],true) ? $outcome : 'included'))));
            if ($r && !empty($r['questionid']) && $root((int)$r['questionid']) !== $identity) { $reason = 'identity_mismatch'; }
            if ($reason === 'included' && array_key_exists('bank_status',$r) && $r['bank_status'] !== 'active') {
                $reason = 'bank_inactive_or_missing';
            }
            if ($reason === 'included' && !empty($r['association_status']) && $r['association_status'] !== 'active') {
                $reason = 'association_inactive';
            }
            $eligible = $reason === 'included';
            if (!$repeat && !$eligible) { $coverage['withheld_first_exposures']++; }
            $diagnostics[] = ['questionattemptid'=>(int)$e['id'],'responseid'=>$r ? (int)$r['id'] : null,
                'questionid'=>(int)$e['questionid'],'lineageid'=>$identity,'attemptid'=>(int)$e['attemptid'],
                'reason'=>$reason,'quality_status'=>$r['evidence_status'] ?? null,'quality_reason'=>$r['evidence_exclusion_reason'] ?? null];
            $meta = $r ?: $e;
            $type = strtolower(trim($meta['question_type'] ?? '')); $difficulty = strtolower(trim($meta['difficulty'] ?? ''));
            $topicid = (int)($meta['topicid'] ?? 0); $subid = (int)($meta['subtopicid'] ?? 0);
            $validtype = in_array($type,self::TYPES,true); $validdiff = in_array($difficulty,self::DIFFICULTIES,true);
            $nodes = []; $direct = [];
            foreach ([$topicid,$subid] as $start) {
                if (isset($topics[$start])) { $direct[$start] = true; }
                $node = $start; $path = [];
                while (isset($topics[$node]) && !isset($path[$node])) {
                    $nodes[$node] = $topics[$node]; $path[$node] = true; $node = (int)$topics[$node]['parent_topicid'];
                }
            }
            if (!$validtype || !$validdiff || !isset($topics[$topicid]) || !isset($topics[$subid])) {
                $coverage['missing_metadata']++;
            }
            $keys = ['overall:all'=>null];
            if ($validtype) { $keys['question_types:'.$type] = null; }
            if ($validdiff) { $keys['difficulty:'.$difficulty] = null; }
            $contributingtopics = []; $contributingsubs = [];
            foreach ($nodes as $id=>$t) {
                $dim = $t['level']==='topic'?'topics':'subtopics';
                $keys[$make($dim,$id,$t['canonical_name'])] = $id;
                if ($t['level']==='topic') { $contributingtopics[$id]=true; } else { $contributingsubs[$id]=true; }
                // Only materialize exposed joint cells; UI constructs absent cells as unknown.
                if ($validtype) { $keys[$make($dim==='topics'?'joint_topic_type':'joint_subtopic_type',"$id/$type",
                    $t['canonical_name'].' × '.ucfirst($type),['topicid'=>$id,'question_type'=>$type])] = $id; }
            }
            foreach ($keys as $key=>$nodeid) {
                $p = &$profiles[$key];
                if ($repeat) { $p['repeated_exposures']++; }
                else {
                    $p['first_exposures']++;
                    if ($finished && $answered) { $p['answered']++; }
                    if ($finished && $outcome==='unanswered') { $p['unanswered']++; }
                }
                if ($eligible) {
                    $p[$outcome]++; $p['response_ids'][] = (int)$r['id'];
                    $p['topic_ids'] += $contributingtopics; $p['subtopic_ids'] += $contributingsubs;
                    $p['last_assessment_at'] = max($p['last_assessment_at'] ?? 0,(int)$e['finished']);
                    $p[$nodeid !== null && !isset($direct[$nodeid]) ? 'descendant_observations' : 'direct_observations']++;
                }
                unset($p);
            }
        }
        foreach ($responses as $r) {
            if (!isset($seenresponses[(int)$r['id']])) { $diagnostics[]=['responseid'=>(int)$r['id'],'reason'=>'missing_native_exposure']; }
        }
        $result = ['model_version'=>mastery_math::MODEL,'evidence_policy'=>mastery_math::POLICY,'overall'=>[],
            'topics'=>[],'subtopics'=>[],'question_types'=>[],'joint_topic_type'=>[],'joint_subtopic_type'=>[],'difficulty'=>[]];
        foreach ($profiles as $p) {
            $p = array_merge($p,mastery_math::posterior($p['correct'],$p['incorrect'],$thresholds));
            $limits = $input['display_thresholds'] ?? [0.4,0.7];
            $p['interpretation'] = !$p['observations'] ? 'Unknown' : ($p['observations'] < $thresholds[0] ?
                'Limited evidence; avoid classifying mastery' : ($p['mastery'] < $limits[0] ? 'Potential learning weakness' :
                ($p['mastery'] < $limits[1] ? 'Developing estimated proficiency' : 'Potential demonstrated strength')));
            $p['distinct_questions'] = $p['observations'];
            $p['contributing_topics'] = count($p['topic_ids']); $p['contributing_subtopics'] = count($p['subtopic_ids']);
            $p['topic_ids'] = array_keys($p['topic_ids']); $p['subtopic_ids'] = array_keys($p['subtopic_ids']);
            $p['answer_coverage'] = $p['first_exposures'] ? $p['answered']/$p['first_exposures'] : null;
            if ($p['dimension']==='overall') { $result['overall']=$p; } else { $result[$p['dimension']][]=$p; }
        }
        $coverage['completed_assessments'] = count($completed);
        $coverage['qualifying_observations'] = $result['overall']['observations'];
        $coverage['answer_coverage'] = $coverage['completed_questions'] ? $coverage['answered_questions']/$coverage['completed_questions'] : null;
        $coverage['skip_rate'] = $coverage['completed_questions'] ? $coverage['unanswered_questions']/$coverage['completed_questions'] : null;
        $coverage['independent_answer_coverage'] = $coverage['independent_exposures'] ? $coverage['independently_answered']/$coverage['independent_exposures'] : null;
        $practice['binary_accuracy'] = $practice['correct']+$practice['incorrect'] ? $practice['correct']/($practice['correct']+$practice['incorrect']) : null;
        $result['coverage']=$coverage; $result['repeated_practice']=$practice; $result['diagnostics']=$diagnostics;
        return $result;
    }
}
