<?php
namespace local_studyquestai\output;
defined('MOODLE_INTERNAL') || die();
/** Teacher-only construction audit, with numbers separate from advanced JSON. */
final class adaptive_dashboard {
    public static function audit(array $p): string {
        $plan=$p['snapshot']??$p['original_preview'];$selection=$p['selection']??[];$selected=$selection['selected']??[];
        $generated=$p['generated_ids']??[];$newselected=count(array_filter($selected,static fn($q)=>in_array($q['questionid'],$generated,true)));
        $types=[];foreach($selected as $q){$types[$q['difficulty']]=($types[$q['difficulty']]??0)+1;}
        $html='<h2>Construction audit</h2><dl class="sq-metrics">'.learning_dashboard::metric('Requested',(string)$plan['requested_questions']).learning_dashboard::metric('Selected for construction',(string)count($selected)).learning_dashboard::metric('Existing bank selected',(string)(count($selected)-$newselected)).learning_dashboard::metric('New supply selected',(string)$newselected).learning_dashboard::metric('New unique bank entries',(string)count($generated)).learning_dashboard::metric('Remaining shortage',isset($selection['total_missing'])?(string)$selection['total_missing']:'Not selected yet').'</dl>';
        $html.='<p>Plan snapshot: '.learning_dashboard::h(!empty($p['snapshot_created_at'])?userdate($p['snapshot_created_at']):'Not frozen yet').'. Selection policy: '.learning_dashboard::h($selection['selection_policy']??'Pending').'. Difficulty distribution: '.learning_dashboard::h(implode(' · ',array_map(static fn($k)=>ucfirst($k).': '.$types[$k],array_keys($types)))).'.</p>';
        $published=!empty($p['publication']['quiz_id']);
        $html.='<p>'.($published?'Native assessment published.':'No native publication recorded.').' Final previous-exposure overlap: '.
            (isset($p['final_exposure_overlap'])?(int)$p['final_exposure_overlap']:'Not measured').'. Maximum feasible original bank reuse: '.
            (isset($selection['maximum_original_bank_reuse'])?(int)$selection['maximum_original_bank_reuse']:'Not measured').'.</p>';
        if(isset($selection['freshness_counts'])){
            $e=$selection['freshness_counts'];
            $html.='<h3>Eligibility at selection</h3><p>Unseen eligible candidates: '.(int)($e['eligible']??0).
                '. Previous exposure or assignment: '.(int)(($e['previously_exposed']??0)+($e['previous_assignment_or_exposure']??0)).
                '. Equivalent exposure: '.(int)($e['equivalent_exposure']??0).
                '. Pending review or quarantined: '.(int)(($e['pending_review']??0)+($e['quarantined_or_invalidated']??0)).'.</p><ul>';
            foreach($selection['freshness_counts'] as $reason=>$count){
                $html.='<li>'.learning_dashboard::h(str_replace('_',' ',$reason)).': '.(int)$count.'</li>';
            }
            $html.='</ul>';
        }
        $limits=$p['configuration']['supply']??[];
        if($limits){$html.='<p>Supply budget: '.(int)($p['candidate_count']??0).' candidates reserved of '.(int)$limits['total_candidates'].
            ', up to '.(int)$limits['batch_candidates'].' per round, '.(int)($p['round']??0).' of '.(int)$limits['rounds'].' rounds, '.(int)($p['reserved_calls']??0).' of '.(int)$limits['provider_calls'].
            ' provider calls and '.round((float)($p['external_seconds_used']??0),1).'s of '.(int)$limits['max_seconds'].'s active execution.</p>';}
        if(!empty($p['pending_candidates'])){
            $html.='<p>Pending candidates checkpointed for validation recovery: '.count($p['pending_candidates']).'.</p>';
        }
        foreach($p['dispatches']??[] as $dispatch){
            $html.='<p>Dispatch '.learning_dashboard::h($dispatch['stage']).' · '.learning_dashboard::h($dispatch['status']).
                ' · Candidate grant '.(int)$dispatch['candidate_grant'].', reported '.learning_dashboard::h((string)($dispatch['reported_candidates']??'unknown')).
                (!empty($dispatch['pending_input'])?' · Resumed pending '.(int)$dispatch['pending_input']:'').
                ' · Provider grant '.(int)$dispatch['provider_grant'].', reported '.learning_dashboard::h((string)($dispatch['reported_calls']??'unknown')).
                ' '.learning_dashboard::h($dispatch['diagnostic']??'').'</p>';
        }
        foreach($p['supply_rounds']??[] as $r){
            $mode=(($r['stage_mode']??'')==='validation_recovery')?'Validation recovery (Round '.(int)$r['round'].')':'Round '.(int)$r['round'];
            $html.='<h3>'.learning_dashboard::h($mode).'</h3><p>'.learning_dashboard::h(($r['provider']??'Unknown').' / '.($r['model']??'Unknown')).
                ' · Model switch reason: '.learning_dashboard::h($r['fallback_reason']??'None recorded').'</p>';
            if(!empty($r['pending_summary']) && !empty($r['pending_summary']['input'])){
                $ps=$r['pending_summary'];
                $html.='<p>Pending validation recovery: '.(int)$ps['input'].' resumed · '.(int)$ps['accepted'].' accepted · '.(int)$ps['rejected'].' rejected · '.(int)$ps['withheld'].' withheld.</p>';
            }
            if(empty($r['per_target'])){$html.='<p>Per-target counts unavailable.</p>';continue;}
            $html.=learning_dashboard::scroll('Candidate outcomes by target').'<thead><tr><th>Target</th><th>Requested</th><th>Returned</th><th>Accepted</th><th>Rejected</th><th>Withheld</th><th>Still needed</th></tr></thead><tbody>';
            foreach($r['per_target'] as $key=>$counts){
                $html.='<tr><th>'.learning_dashboard::h($key).'</th>';
                foreach(['requested','returned','accepted','rejected','withheld','unfulfilled'] as $field){$html.='<td>'.(isset($counts[$field])?(int)$counts[$field]:'Unavailable').'</td>';}
                $html.='</tr>';
            }
            $html.='</tbody></table></div>';
        }
        $html.='<details><summary>Provider attempts, usage and rejection reasons</summary>';
        foreach($p['usage']??[] as $stage){
            foreach($stage as $attempt){
                $html.='<p>'.learning_dashboard::h(implode(' / ',[$attempt['provider']??'Unknown',$attempt['model']??'Unknown',$attempt['status']??'Unknown',$attempt['reason']??''])).
                    ' · Tokens: '.learning_dashboard::h((string)($attempt['usage']['total_tokens']??$attempt['usage']['total_token_count']??'Unavailable')).'</p>';
            }
        }
        foreach($p['audit']??[] as $round){
            foreach($round as $outcome){
                $html.='<p>'.learning_dashboard::h(implode(' · ',array_filter([$outcome['target_id']??null,$outcome['status']??null,$outcome['reason']??null]))).'</p>';
            }
        }
        $html.='</details>';
        $html.=learning_dashboard::composition($plan['targets'],$plan['total_allocated']);
        $html.=learning_dashboard::scroll('Requested and actual target composition').'<thead><tr><th scope="col">Learning target</th><th scope="col">Requested</th><th scope="col">Selected</th><th scope="col">Still needed</th><th scope="col">Source support</th></tr></thead><tbody>';
        $counts=array_count_values(array_column($selected,'target'));
        foreach($plan['targets'] as $t){$html.='<tr><th scope="row">'.learning_dashboard::h(learning_dashboard::target_name($t)).'</th><td>'.(int)$t['allocated_slots'].'</td><td>'.(isset($selection['selected'])?(int)($counts[$t['key']]??0):'Unavailable').'</td><td>'.(isset($selection['shortages'][$t['key']])?(int)$selection['shortages'][$t['key']]:'Unavailable').'</td><td>'.learning_dashboard::badge($t['source_verification']['status']??$t['support_status']).'</td></tr>';}
        $html.='</tbody></table></div><h3>Generation and usage</h3><p>Actual known provider attempts: '.(isset($p['usage'])?array_sum(array_map('count',$p['usage'])):'Unavailable').'. Budget charged or reserved: '.(int)($p['reserved_calls']??0).'. Unknown outcomes retain their reservation; token counts are reported only when the provider returns them.</p>';
        $html.=learning_dashboard::scroll('Targeted supply rounds').'<thead><tr><th scope="col">Round</th><th scope="col">Requested candidates</th><th scope="col">Returned</th><th scope="col">Accepted</th><th scope="col">Provider / model</th></tr></thead><tbody>';
        foreach($p['supply_rounds']??[] as $r){$html.='<tr><th scope="row">'.(int)$r['round'].'</th><td>'.(int)$r['requested'].'</td><td>'.(isset($r['returned'])?(int)$r['returned']:'Unavailable').'</td><td>'.(int)$r['accepted'].'</td><td>'.learning_dashboard::h(($r['provider']??'Not reported').' / '.($r['model']??'Not reported')).'</td></tr>';}
        $html.='</tbody></table></div><details><summary>Selection scores, validation outcomes and full construction provenance</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere">'.learning_dashboard::h(json_encode($p,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre></details>';
        return $html;
    }
}
