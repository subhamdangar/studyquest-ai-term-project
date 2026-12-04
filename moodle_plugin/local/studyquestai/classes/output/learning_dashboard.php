<?php
/** Presentation-only helpers. Never mutates profiles, plans, configuration or evidence. */
namespace local_studyquestai\output;
use local_studyquestai\local\mastery_math as M;
final class learning_dashboard {
    public static function h($value): string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    /** Decode once at the display boundary; preserve '+' and malformed/invalid UTF-8 encodings. */
    public static function filename(string $stored): string {
        $decoded=rawurldecode($stored);
        if (!preg_match('//u',$decoded)) {$decoded=$stored;}
        return preg_replace('/[\x00-\x1F\x7F]/','�',$decoded);
    }
    public static function label(?string $code): string {
        if ($code===null || $code==='') {return '—';}
        $key='dashboard_status_'.$code;
        if (get_string_manager()->string_exists($key,'local_studyquestai')) {return get_string($key,'local_studyquestai');}
        return ucfirst(str_replace('_',' ',$code));
    }
    public static function count(int $n,string $noun): string {
        return $n.' '.get_string('dashboard_'.$noun.($n===1?'_one':'_many'),'local_studyquestai');
    }
    public static function number($n,int $precision=4): string {return $n===null?'Not assessed':number_format((float)$n,$precision);}
    public static function interval(array $p): string {
        $prior=empty($p['observations']);
        return ($prior?'Prior ':'').'95% credible interval: '.M::percent($p['ci_lower']??null).'–'.M::percent($p['ci_upper']??null);
    }
    public static function badge(string $code): string {return '<span class="sq-badge">'.self::h(self::label($code)).'</span>';}
    public static function metric(string $label,string $value,string $detail=''): string {
        return '<div class="sq-metric"><dt>'.self::h($label).'</dt><dd>'.self::h($value).'</dd>'.($detail!==''?'<dd class="sq-metric-note">'.self::h($detail).'</dd>':'').'</div>';
    }
    public static function scroll(string $caption): string {return '<div class="sq-scroll" tabindex="0" role="region" aria-label="'.self::h($caption).'"><table class="table sq-table"><caption>'.self::h($caption).'</caption>';}
    public static function nav(int $cid,int $uid,bool $teacher,int $did=0,int $questions=10): string {
        $params=['courseid'=>$cid,'userid'=>$uid];if($did){$params['documentid']=$did;}$params['questions']=$questions;
        $links=[['/course/view.php',['id'=>$cid],'Course'],['/local/studyquestai/mastery.php',$params,$teacher?'Mastery analytics':'My Learning Progress'],
            ['/local/studyquestai/recommendations.php',$params,$teacher?'Recommendation analytics':'My Recommended Learning Plan'],['/local/studyquestai/adaptive.php',$params,$teacher?'Adaptive assessment analytics':'My Adaptive Assessments'],['/local/studyquestai/my_reviews.php',['courseid'=>$cid],'My Question Reviews']];
        if($teacher){$links[]=['/local/studyquestai/analytics.php',['courseid'=>$cid],'AI analytics'];
            if(has_capability('local/studyquestai:reviewchallenges',\context_course::instance($cid))){$links[]=['/local/studyquestai/question_reviews.php',['courseid'=>$cid],'Question review analytics'];}}
        $html='<nav class="sq-links" aria-label="StudyQuest dashboards">';
        foreach($links as [$path,$args,$label]){$html.='<a href="'.self::h((new \moodle_url($path,$args))->out(false)).'">'.self::h($label).'</a>';}
        return $html.'</nav>';
    }
    /** Pure coordinate transform of existing posterior values; accessible text always accompanies it. */
    public static function interval_plot(array $p): string {
        if($p['mastery']===null){return '<div class="sq-unassessed">Not assessed<br><small>No independent observations; no demonstrated mastery estimate.</small><br><small>'.self::h(self::interval($p)).'</small></div>';}
        $lo=8+184*$p['ci_lower'];$hi=8+184*$p['ci_upper'];$mean=8+184*$p['mastery'];
        $svg='<svg class="sq-interval" viewBox="0 0 200 32" aria-hidden="true" focusable="false"><line class="sq-axis" x1="8" y1="16" x2="192" y2="16"/><line class="sq-ci" x1="'.$lo.'" y1="16" x2="'.$hi.'" y2="16"/><line class="sq-tick" x1="'.$lo.'" y1="10" x2="'.$lo.'" y2="22"/><line class="sq-tick" x1="'.$hi.'" y1="10" x2="'.$hi.'" y2="22"/><circle class="sq-mean" cx="'.$mean.'" cy="16" r="5"/></svg>';
        return '<span class="sq-estimate">'.M::percent($p['mastery']).'</span>'.$svg.'<small class="sq-nowrap">'.self::h(self::interval($p)).'</small>';
    }
    public static function mastery_table(array $rows,string $caption,bool $difficulty=false): string {
        $html=self::scroll($caption).'<thead><tr><th scope="col" class="sq-area-col">Learning dimension</th><th scope="col" class="sq-estimate-col">Bayesian mastery &amp; uncertainty</th><th scope="col" class="sq-numeric">Independent evidence</th><th scope="col">Evidence interpretation</th><th scope="col">'.($difficulty?'Raw accuracy':'First-exposure coverage').'</th></tr></thead><tbody>';
        foreach($rows as $r){$html.='<tr><th scope="row">'.self::h($r['label']).'</th><td>'.self::interval_plot($r).'</td><td class="sq-numeric"><strong>n='.(int)$r['observations'].'</strong><br>'.(int)$r['correct'].' correct<br>'.(int)$r['incorrect'].' incorrect</td><td>'.self::badge($r['evidence_status']).'<br><small>'.self::h($r['interpretation']).'</small></td><td>'.($difficulty?M::percent($r['raw_accuracy']).'<br><small>Correct / independent observations</small>':(int)$r['answered'].' answered / '.(int)$r['first_exposures'].' exposed').'</td></tr>';}
        return $html.'</tbody></table></div>';
    }
    public static function coverage(string $title,?float $ratio,int $num,int $den,string $note): string {
        $html='<section class="sq-card"><h3>'.self::h($title).'</h3><strong class="sq-large">'.($ratio===null?'Not available':M::percent($ratio)).'</strong><p>'.$num.' / '.$den.' · '.self::h($note).'</p>';
        if($ratio!==null){$html.='<div class="sq-bar-track" aria-hidden="true"><span class="sq-bar-fill" style="width:'.($ratio*100).'%"></span></div>';}
        return $html.($den===0?'<p>No eligible denominator yet.</p>':'').'</section>';
    }
    public static function heatmap(array $areas,array $joint,string $caption): string {
        $cells=[];foreach($joint as $j){$cells[$j['key']]=$j;}$prior=M::posterior(0,0);
        $html=self::scroll($caption).'<thead><tr><th scope="col" class="sq-area-col">Learning area</th>';
        foreach(\local_studyquestai\local\mastery_engine::TYPES as $t){$html.='<th scope="col">'.self::h(ucfirst($t)).'</th>';}$html.='</tr></thead><tbody>';
        foreach($areas as $a){$html.='<tr><th scope="row">'.self::h($a['label']).'</th>';
            foreach(\local_studyquestai\local\mastery_engine::TYPES as $type){$p=$cells[$a['key'].'/'.$type]??$prior;
                $class=$p['mastery']===null?'sq-cell-unknown':($p['evidence_status']==='limited'?'sq-cell-limited':'sq-cell-assessed');
                $html.='<td class="'.$class.'"><strong>'.M::percent($p['mastery']).'</strong><br><small>'.self::h(self::count((int)$p['observations'],'observation')).'</small><br>'.self::badge($p['evidence_status']).'<details><summary>Uncertainty</summary><p>'.self::h(self::interval($p)).'</p>'.($p['mastery']===null?'<p>No demonstrated mastery estimate. Prior uncertainty only.</p>':'').'</details></td>';
            }$html.='</tr>';}
        return $html.'</tbody></table></div>';
    }
    public static function reason_kind(string $reason): string {
        if($reason==='response_extraction'){return 'Assessment evidence';}
        if(in_array($reason,['formal_challenge','teacher_resolution','historical_regrade','metadata_correction','academic_invalidation','flag_resolution'],true)){return 'Academic review or correction';}
        return 'Recalculation or maintenance';
    }
    public static function history(array $history): string {
        if(!$history){return '<p class="sq-empty">No recorded snapshots yet. Progress will appear after successful profile calculations.</p>';}
        $html='<p>Points are actual snapshots, positioned by their recorded time. Dashed connectors guide the eye; they are not estimated learning events. Unknown snapshots have no mastery point. Coincident timestamps may overlap; every snapshot remains in the table.</p>';
        if(count($history)<2){$html.='<p class="sq-empty">One recorded snapshot: more history is needed to compare changes.</p>';}
        $times=array_column($history,'timestamp');$min=min($times);$span=max($times)-$min;$marks='';$lines='';$previous=null;
        foreach($history as $i=>$h){$p=$h['overall'];$x=$span?60+680*($h['timestamp']-$min)/$span:400;
            if($p['mastery']===null){$previous=null;continue;}
            $y=220-180*$p['mastery'];$low=220-180*$p['ci_lower'];$high=220-180*$p['ci_upper'];
            if($previous){$lines.='<line class="sq-history-line" x1="'.$previous[0].'" y1="'.$previous[1].'" x2="'.$x.'" y2="'.$y.'"/>';}$previous=[$x,$y];
            $kind=self::reason_kind($h['reason']);$shape=$kind==='Assessment evidence'?'<circle cx="'.$x.'" cy="'.$y.'" r="5"/>':($kind==='Academic review or correction'?'<path d="M '.$x.' '.($y-6).' l 6 6 -6 6 -6 -6 Z"/>':'<rect x="'.($x-4).'" y="'.($y-4).'" width="8" height="8"/>');
            $marks.='<g class="sq-history-point"><title>'.self::h(userdate($h['timestamp']).' · '.self::label($h['reason']).' · '.M::percent($p['mastery']).' · n='.$p['observations'].' · '.self::interval($p)).'</title><line class="sq-ci" x1="'.$x.'" y1="'.$low.'" x2="'.$x.'" y2="'.$high.'"/>'.$shape.'</g>';
        }
        $html.='<figure class="sq-history"><svg viewBox="0 0 800 275" role="img" aria-label="Actual mastery snapshots with 95 percent credible intervals. All values follow in the history table.">';
        foreach([0,.25,.5,.75,1] as $v){$y=220-180*$v;$html.='<line class="sq-axis" x1="60" x2="740" y1="'.$y.'" y2="'.$y.'"/><text x="4" y="'.($y+5).'">'.($v*100).'%</text>';}
        $html.=$lines.$marks.'<text x="60" y="255">'.self::h(userdate($min,'%d %b %H:%M')).'</text><text text-anchor="end" x="740" y="255">'.self::h(userdate(max($times),'%d %b %H:%M')).'</text></svg><figcaption>● Assessment evidence · ◆ Academic review / correction · ■ Recalculation / maintenance. Vertical lines show uncertainty.</figcaption></figure>';
        $html.=self::scroll('Actual profile snapshots').'<thead><tr><th scope="col">Recorded</th><th scope="col">Reason</th><th scope="col">Event category</th><th scope="col">Mastery</th><th scope="col">Observations</th><th scope="col">95% interval</th></tr></thead><tbody>';
        foreach($history as $h){$p=$h['overall'];$html.='<tr><td>'.self::h(userdate($h['timestamp'])).'</td><td>'.self::h(self::label($h['reason'])).'</td><td>'.self::h(self::reason_kind($h['reason'])).'</td><td>'.M::percent($p['mastery']).'</td><td>'.(int)$p['observations'].'</td><td>'.self::h(self::interval($p)).'</td></tr>';}
        return $html.'</tbody></table></div>';
    }
    /** Sorting affects a copy for presentation; the persisted sequence and target order are untouched. */
    public static function display_targets(array $targets): array {
        $group=static fn($t)=>!in_array($t['support_status'],['supported_bank','supported_generation'],true)?2:($t['allocated_slots']>0?0:1);
        usort($targets,static fn($a,$b)=>($group($a)<=>$group($b)) ?: ($b['base_priority']<=>$a['base_priority']) ?: ([(int)$a['learning_area_id'],$a['question_type']]<=>[(int)$b['learning_area_id'],$b['question_type']]));return $targets;
    }
    public static function target_name(array $t): string {return $t['learning_area_name'].' — '.ucfirst($t['question_type']);}
    public static function composition(array $targets,int $total): string {
        $types=array_fill_keys(\local_studyquestai\local\mastery_engine::TYPES,0);$areas=[];
        foreach($targets as $t){$types[$t['question_type']]+=$t['allocated_slots'];$areas[$t['learning_area_id']]['name']=$t['learning_area_name'];$areas[$t['learning_area_id']]['cells'][$t['question_type']]=$t;}
        $html='<div class="sq-composition" role="group" aria-label="Allocated question-type distribution">';
        foreach($types as $type=>$n){$share=$total?$n/$total:null;$html.='<div class="sq-composition-row"><span>'.self::h(ucfirst($type)).'</span><span class="sq-bar-track" aria-hidden="true"><span class="sq-bar-fill" style="width:'.($share===null?0:$share*100).'%"></span></span><strong>'.self::h(self::count($n,'slot')).' · '.($share===null?'No allocation':M::percent($share)).'</strong></div>';}$html.='</div>';
        if(count($areas)>1){$html.='<details><summary>Allocation by subtopic and question type</summary>'.self::scroll('Proposed slots by learning area').'<thead><tr><th scope="col">Learning area</th>';foreach($types as $type=>$n){$html.='<th scope="col">'.self::h(ucfirst($type)).'</th>';}$html.='</tr></thead><tbody>';
            foreach($areas as $area){$html.='<tr><th scope="row">'.self::h($area['name']).'</th>';foreach($types as $type=>$n){$t=$area['cells'][$type]??null;$html.='<td>'.($t?(int)$t['allocated_slots'].'<br><small>'.self::h(!in_array($t['support_status'],['supported_bank','supported_generation'],true)?'Requires source verification':($t['joint_observations']===0?'Unassessed combination':'Assessed combination')).'</small>':'Not in scope').'</td>';}$html.='</tr>';}
            $html.='</tbody></table></div></details>';}
        return $html;
    }
    public static function supply(int $reuse,int $short,int $allocated): string {
        return '<div class="sq-supply" role="group" aria-label="'.self::h($reuse.' estimated reusable slots; '.$short.' additional supply slots').'">'.($allocated?'<div class="sq-stacked" aria-hidden="true"><span class="sq-reuse" style="width:'.(100*$reuse/$allocated).'%"></span><span class="sq-shortfall" style="width:'.(100*$short/$allocated).'%"></span></div>':'<p>No allocated slots.</p>').'<p><span class="sq-key sq-reuse"></span> '.$reuse.' reusable · <span class="sq-key sq-shortfall"></span> '.$short.' additional supply</p></div>';
    }
    public static function simple_explanation(array $t): string {
        $j=$t['components']['joint'];$n=(int)$j['observations'];$text='';
        if(!$n){$text=ucfirst($t['question_type']).' questions in '.$t['learning_area_name'].' remain unassessed. Historical question-type performance influences exploration, not demonstrated local mastery.';}
        else{$text=ucfirst($t['question_type']).' questions are considered using '.((int)$j['alpha']-1).' correct out of '.self::count($n,'observation').' in '.$t['learning_area_name'].'. '.($j['evidence_status']==='limited'?'Evidence is still limited, so further assessment is appropriate.':$t['purpose'].'.');}
        if($t['support_status']==='requires_source_verification'){$text.=' No validated source-linked '.$t['question_type'].' question exemplar is currently available. Suitability must be verified against the educational source before allocation.';}
        elseif(($t['source_verification']['status']??'')==='supported'){$text.=' The archived source has verified supporting content. Additional validated questions may be required.';}
        elseif($t['support_status']==='supported_generation'){$text.=' No unseen inventory is available for this target; additional validated source-grounded questions may be required.';}
        return $text;
    }
    public static function math_details(array $t,array $config): string {
        $names=['area'=>'Learning area','type'=>'Course-wide question type','joint'=>'Area × question type'];
        $keys=['area'=>'learning_area_weight','type'=>'question_type_weight','joint'=>'joint_weight'];
        $html='<details class="sq-math-details"><summary>Detailed mathematical explanation</summary><p>Configured weights are adjusted by evidence reliability r(n) = n / (n + '.self::number($config['reliability_k'],2).'). Unknown dimensions have zero reliability. These overlapping profiles are not independent Bayesian evidence.</p>';
        $html.=self::scroll('Mastery evidence and weighting').'<thead><tr><th scope="col">Component</th><th scope="col">Mastery / uncertainty</th><th scope="col">n</th><th scope="col">Reliability</th><th scope="col">Configured weight</th><th scope="col">Effective weight</th></tr></thead><tbody>';
        foreach($t['components'] as $key=>$c){$html.='<tr><th scope="row">'.$names[$key].'</th><td>'.M::percent($c['mastery']).'<br><small>'.self::h(self::interval($c)).'</small></td><td class="sq-numeric">'.$c['observations'].'</td><td class="sq-numeric">'.self::number($c['reliability'],6).'</td><td class="sq-numeric">'.M::percent($config[$keys[$key]]).'</td><td class="sq-numeric">'.self::number($c['effective_weight']*100,4).'%</td></tr>';}
        $html.='</tbody></table></div><dl class="sq-metrics">';foreach(['combined_deficit'=>'Combined deficit','exploitation_score'=>'Exploitation R','normalized_uncertainty'=>'Normalized uncertainty U','historical_type_weakness'=>'Historical type weakness T','exploration_score'=>'Exploration E','base_priority'=>'Final priority P'] as $key=>$label){$html.=self::metric($label,self::number($t[$key],6));}$html.='</dl>';
        if(!$t['joint_observations']){$html.='<p>Not assessed — no independent observations. No demonstrated mastery estimate. Prior uncertainty yields maximum normalized uncertainty (U = 1) under this baseline model.</p>';}
        $html.='<div class="sq-equation"><p>Dᵢ = 1 − masteryᵢ<br>D = Σ(wᵢ × rᵢ × Dᵢ) / Σ(wᵢ × rᵢ)<br>Effective weightᵢ = (wᵢ × rᵢ) / Σ(wᵢ × rᵢ)</p><p>R = r_joint × D<br>U = sqrt(12 × joint posterior variance)<br>T = r_type × (1 − type mastery)<br>G = P / (1 + previously allocated slots)</p></div><p>Only observed components contribute to the deficit. When the reliability denominator is zero, D is unavailable; exploitation is zero without joint evidence. Unknown type evidence contributes zero to T.</p>';
        $lambda=$config['exploitation_weight'];
        $html.='<p class="sq-equation">P = λR + (1 − λ)E<br>P = '.self::number($lambda,4).' × '.self::number($t['exploitation_score'],6).' + '.self::number(1-$lambda,4).' × '.self::number($t['exploration_score'],6).' = <strong>'.self::number($t['base_priority'],6).'</strong></p><p>Priority is a ranking score, not a probability or mastery percentage. Displayed terms are rounded; ranking uses full precision.</p>';
        $html.='<p>E = U × ('.self::number($config['exploration_uncertainty_weight'],4).' + '.self::number($config['exploration_type_weakness_weight'],4).' × T). Normalized posterior uncertainty is not expected information gain.</p>';
        $html.='<h4>Difficulty preference</h4><p class="sq-equation">d = 1 + 2 × local mastery<br>F = 1 − |candidate difficulty − d| / 2</p><p>Candidate difficulty: easy = 1, medium = 2, hard = 3. Local mastery uses the reliability-adjusted area and joint weights, excluding course-wide type evidence.</p><p>Local estimate: '.M::percent($t['local_mastery_for_difficulty']).'; continuous preference '.self::number($t['preferred_difficulty'],4).' → '.self::h(ucfirst($t['nearest_difficulty'])).'. '.($t['neutral_difficulty_fallback']?'Medium is a neutral diagnostic fallback, not a stored mastery estimate.':'Preference uses learning-area and joint evidence only.').'</p><ul class="sq-inline-list">';
        foreach($t['difficulty_ranking'] as $d){$html.='<li>'.self::h(ucfirst($d['label'])).' suitability: '.self::number($d['suitability'],4).'</li>';}
        $type=$t['components']['type'];return $html.'</ul><p>Type evidence spans '.self::h(self::count($type['contributing_topics'],'parent_topic')).' and '.self::h(self::count($type['contributing_subtopics'],'subtopic')).'. This does not establish cross-topic transfer when only one parent topic contributes.</p></details>';
    }
    /** Replay the recorded decisions, including the displaced safeguard decision, for display counts only. */
    public static function sequence_rows(array $plan): array {
        $targets=[];foreach($plan['targets'] as $t){$targets[$t['key']]=$t;}$counts=[];$rows=[];
        foreach($plan['allocation_sequence'] as $s){
            $original=$s['safeguard']?($plan['safeguard']['replaced']??null):null;
            $before=$counts[$s['target']]??0;
            $rows[]=$s+['label'=>isset($targets[$s['target']])?self::target_name($targets[$s['target']]):'Unknown learning target','previous_slots'=>$before,'original'=>$original];
            // Later marginal scores belong to the original greedy pass, not recomputed final counts.
            $decision=$original??$s;$counts[$decision['target']]=($counts[$decision['target']]??0)+1;
        }return $rows;
    }
}
