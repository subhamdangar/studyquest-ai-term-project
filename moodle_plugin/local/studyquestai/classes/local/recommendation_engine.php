<?php
/** Pure scoring, diminishing returns and non-reserving inventory simulation. */
namespace local_studyquestai\local;
final class recommendation_engine {
    public const MAX_QUESTIONS=100;
    public const EPSILON=1e-12;
    public static function length(int $questions): void {
        if ($questions<1 || $questions>self::MAX_QUESTIONS) { throw new \InvalidArgumentException('Requested questions must be 1–100',400); }
    }
    public static function plan(array $mastery,array $targets,int $questions,array $config=[],array $candidates=[]): array {
        self::length($questions);$c=recommendation_math::config($config);
        if (($mastery['model_version']??'')!==mastery_math::MODEL || ($mastery['evidence_policy']??'')!==mastery_math::POLICY) {
            throw new \InvalidArgumentException('Incompatible mastery model or evidence policy');
        }
        $indexes=[];
        foreach (['topics','subtopics','question_types','joint_topic_type','joint_subtopic_type'] as $dim) {
            foreach ($mastery[$dim]??[] as $p) { $indexes[$dim][$p['key']]=$p; }
        }
        $rows=[];$localobservations=0;
        foreach ($targets as $target) {
            $id=(int)$target['learning_area_id'];$type=$target['question_type'];$key=$id.'/'.$type;
            if ($id<=0 || !in_array($type,mastery_engine::TYPES,true) || isset($rows[$key])) { throw new \InvalidArgumentException('Invalid or duplicate logical target'); }
            $dim=$target['level']==='topic'?'topics':'subtopics';$jointdim=$dim==='topics'?'joint_topic_type':'joint_subtopic_type';
            $area=$indexes[$dim][(string)$id]??null;$joint=$indexes[$jointdim][$key]??null;
            $score=recommendation_math::score($area,$indexes['question_types'][$type]??null,$joint,$c);
            $localobservations+=($area['observations']??0);
            $purpose=$score['joint_observations']===0 ? 'Exploration of an unassessed combination' :
                ($score['joint_observations']<($mastery['recommendation_evidence_threshold']??5) ? 'Further assessment: limited evidence of possible difficulty' :
                (($joint['interpretation']??'')==='Potential learning weakness' ? 'Targeted practice and further assessment' :
                (($joint['interpretation']??'')==='Potential demonstrated strength' ? 'Consolidation and continued verification' : 'Mixed practice and exploration')));
            $rows[$key]=$target+$score+['key'=>$key,'allocated_slots'=>0,'purpose'=>$purpose,'marginal_scores'=>[],
                'explanation'=>[$score['joint_observations']===0 ? 'Joint mastery is unknown; historical type performance influences exploration only.' :
                    'Joint evidence contains '.($joint['correct']??($joint['alpha']-1)).' correct of '.$score['joint_observations'].' independent observations.',
                    'Difficulty uses local area and joint evidence; course-wide type performance is not local mastery.',
                    'Source suitability: '.$target['support_status'].'. Additional generation requires source-grounded validation.']];
        }
        ksort($rows,SORT_NATURAL);
        $allocation=self::allocate(array_values($rows),$questions,$c['exploration_safeguard_enabled']);
        $rows=$allocation['targets'];$feasibility=self::inventory($rows,$allocation['allocation_sequence'],$candidates);
        foreach ($rows as &$row) {
            $row['availability']=$feasibility['targets'][$row['key']];
            $row['bank_reusable_slots']=$row['availability']['bank_reusable_slots'];
            $row['generation_shortfall']=$row['allocated_slots']-$row['bank_reusable_slots'];
            $row['generation_requirement']=['slots'=>$row['generation_shortfall'],'source_suitability'=>$row['support_status'],
                'verification_required'=>true,'source_refs'=>$row['source_refs']??[]];
            $row['explanation'][]=$row['bank_reusable_slots'].' planned slots may use unseen validated bank identities; '.$row['generation_shortfall'].' require additional supply, subject to source verification.';
        }unset($row);
        $mode=($mastery['overall']['observations']??0)===0?'initial_diagnostic':($localobservations===0?'new_area_diagnostic':'adaptive');
        return ['algorithm_version'=>recommendation_math::VERSION,'recommendation_mode'=>$mode,'configuration'=>$c,'targets'=>$rows,
            'requested_questions'=>$questions,'allocation_sequence'=>$allocation['allocation_sequence'],'safeguard'=>$allocation['safeguard'],
            'total_allocated'=>$allocation['total_allocated'],'unallocated_slots'=>$questions-$allocation['total_allocated'],
            'estimated_bank_reuse'=>$feasibility['total_reuse'],'estimated_generation_shortfall'=>$allocation['total_allocated']-$feasibility['total_reuse'],
            'difficulty_context'=>$mastery['difficulty']??[],
            'limitations'=>['Priorities are heuristic scores, not mastery probabilities or expected information gain.',
                'Allocation is a composition preview, not a generated quiz or an inventory reservation.',
                $questions===1?'One slot cannot guarantee exploration coverage.':'The exploration safeguard is conditional, not a fixed quota.']];
    }
    public static function allocate(array $targets,int $questions,bool $safeguard=true): array {
        self::length($questions);$area=[];$types=[];$sequence=[];
        foreach ($targets as &$t) { $t['allocated_slots']=0;$t['marginal_scores']=[]; }unset($t);
        // Supported source targets remain allocatable even when the bank is empty.
        $eligible=static fn($t)=>in_array($t['support_status'],['supported_bank','supported_generation'],true);
        for ($slot=1;$slot<=$questions;$slot++) {
            $best=null;$bestg=null;
            foreach ($targets as $i=>$t) {
                if (!$eligible($t)) { continue; }
                $g=$t['base_priority']/(1+$t['allocated_slots']);
                if (!is_finite($g) || $g<0) { throw new \InvalidArgumentException('Invalid priority'); }
                $tie=[$area[$t['learning_area_id']]??0,$types[$t['question_type']]??0,-$t['exploration_score'],(int)$t['learning_area_id'],$t['question_type']];
                if ($best===null || $g>$bestg+self::EPSILON || (abs($g-$bestg)<=self::EPSILON && $tie<$besttie)) {
                    $best=$i;$bestg=$g;$besttie=$tie;
                }
            }
            if ($best===null) { break; }
            $t=&$targets[$best];$t['allocated_slots']++;$t['marginal_scores'][]=$bestg;
            $area[$t['learning_area_id']]=($area[$t['learning_area_id']]??0)+1;$types[$t['question_type']]=($types[$t['question_type']]??0)+1;
            $sequence[]=['slot'=>$slot,'target'=>$t['key'],'marginal_priority'=>$bestg,'base_priority'=>$t['base_priority'],'safeguard'=>false];unset($t);
        }
        $guard=['enabled'=>$safeguard,'applied'=>false];
        $unknown=array_filter($targets,static fn($t)=>$eligible($t) && $t['joint_observations']===0);
        $selectedunknown=array_filter($unknown,static fn($t)=>$t['allocated_slots']>0);
        if ($safeguard && $questions>=2 && $unknown && !$selectedunknown && $sequence) {
            usort($unknown,static fn($a,$b)=>abs($a['exploration_score']-$b['exploration_score'])>self::EPSILON ?
                ($b['exploration_score']<=>$a['exploration_score']) : ([(int)$a['learning_area_id'],$a['question_type']]<=>[(int)$b['learning_area_id'],$b['question_type']]));
            $new=$unknown[0];$replace=count($sequence)-1;
            foreach ($sequence as $i=>$s) { if ($s['marginal_priority']<$sequence[$replace]['marginal_priority']-self::EPSILON) { $replace=$i; } }
            $original=$sequence[$replace];$guard+=['replaced'=>$original,'replacement'=>$new['key']];$guard['applied']=true;
            $sequence[$replace]=['slot'=>$original['slot'],'target'=>$new['key'],'marginal_priority'=>$new['base_priority'],'base_priority'=>$new['base_priority'],'safeguard'=>true];
            foreach ($targets as &$t) {
                $t['allocated_slots']=0;$t['marginal_scores']=[];
                foreach ($sequence as $s) { if ($s['target']===$t['key']) { $t['allocated_slots']++;$t['marginal_scores'][]=$s['marginal_priority']; } }
            }unset($t);
        }
        return ['targets'=>$targets,'allocation_sequence'=>$sequence,'safeguard'=>$guard,'total_allocated'=>count($sequence)];
    }
    /** Bipartite augmenting-path matching counts each equivalent identity once across all targets. */
    public static function inventory(array $targets,array $sequence,array $candidates): array {
        $result=[];$edges=[];$identities=[];
        foreach ($targets as $t) { $result[$t['key']]=['eligible_unseen'=>0,'previously_exposed'=>0,'pending_review'=>0,
            'quarantined_or_invalidated'=>0,'other_unavailable'=>0,'available_difficulty'=>array_fill_keys(mastery_engine::DIFFICULTIES,0),'bank_reusable_slots'=>0]; }
        usort($candidates,static fn($a,$b)=>[$a['identity'],$a['questionid'],$a['qversionid']]<=>[$b['identity'],$b['questionid'],$b['qversionid']]);
        foreach ($candidates as $candidate) {
            foreach ($candidate['target_keys'] as $key) {
                if (!isset($result[$key])) {continue;}
                $id=(string)$candidate['identity'];$reason=$candidate['unavailable_reason'];
                // Prefer an eligible current version if another equivalent version is unavailable.
                if (!isset($identities[$key][$id]) || $reason===null) { $identities[$key][$id]=$candidate; }
            }
        }
        foreach ($identities as $key=>$items) {
            foreach ($items as $id=>$q) {
                if ($q['unavailable_reason']===null) { $result[$key]['eligible_unseen']++;$result[$key]['available_difficulty'][$q['difficulty']]++;$edges[$key][]=$id; }
                else { $field=in_array($q['unavailable_reason'],['previously_exposed','pending_review','quarantined_or_invalidated'],true)?$q['unavailable_reason']:'other_unavailable';$result[$key][$field]++; }
            }
        }
        $owner=[];
        $assign=function($slot,&$seen) use (&$assign,&$owner,$sequence,$edges): bool {
            foreach ($edges[$sequence[$slot]['target']]??[] as $identity) {
                if (isset($seen[$identity])) {continue;}$seen[$identity]=true;
                if (!isset($owner[$identity]) || $assign($owner[$identity],$seen)) { $owner[$identity]=$slot;return true; }
            }return false;
        };
        foreach ($sequence as $i=>$s) { $seen=[];$assign($i,$seen); }
        foreach ($owner as $i) { $result[$sequence[$i]['target']]['bank_reusable_slots']++; }
        return ['targets'=>$result,'total_reuse'=>count($owner)];
    }
}
