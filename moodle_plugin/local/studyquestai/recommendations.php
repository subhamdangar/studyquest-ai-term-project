<?php
/** Presentation of existing source-scoped plans; no scoring or allocation changes. */
require_once('../../config.php');
use local_studyquestai\local\recommendation_service as S;
use local_studyquestai\local\mastery_math as M;
use local_studyquestai\output\learning_dashboard as V;
$cid=required_param('courseid',PARAM_INT);$course=$DB->get_record('course',['id'=>$cid],'*',MUST_EXIST);require_login($course);
$context=context_course::instance($cid);require_capability('local/studyquestai:viewquestionbank',$context);
$teacher=has_capability('local/studyquestai:viewanswers',$context);$uid=optional_param('userid',$teacher?0:(int)$USER->id,PARAM_INT);
$did=optional_param('documentid',0,PARAM_INT);$n=optional_param('questions',10,PARAM_INT);\local_studyquestai\local\recommendation_engine::length($n);
$auth=(object)['userid'=>(int)$USER->id,'coursecontext'=>$context];if($uid){\local_studyquestai\local\mastery_service::authorize($auth,$uid);}
$p=null;$selecteddoc=null;if($uid && $did){$selecteddoc=S::authorize($auth,$uid,$did);$p=S::get($cid,$uid,$did,$n);}
$PAGE->set_context($context);$PAGE->set_url('/local/studyquestai/recommendations.php',['courseid'=>$cid,'userid'=>$uid,'documentid'=>$did,'questions'=>$n]);
$PAGE->set_title($teacher?'StudyQuest Recommendation Analytics':'My Recommended Learning Plan');$PAGE->set_heading($course->fullname);$PAGE->set_pagelayout('standard');$PAGE->add_body_class('sq-learning-page');
$PAGE->requires->css('/local/studyquestai/learning_dashboard.css');$PAGE->requires->css('/local/studyquestai/recommendations.css');
echo $OUTPUT->header();echo '<div class="sq-dashboard sq-recommendations">';echo $OUTPUT->heading($teacher?'StudyQuest Recommendation Analytics':'My Recommended Learning Plan');
echo V::nav($cid,$uid,$teacher,$did,$n).'<p>A personalized learning composition plan, not a generated quiz. Priorities and allocation reflect existing evidence; no questions have been generated or reserved.</p>';
echo '<form method="get" class="sq-form"><input type="hidden" name="courseid" value="'.$cid.'">';
if($teacher){echo '<label for="sq-rec-student">Student<select id="sq-rec-student" name="userid"><option value="0">Select a student</option>';
 foreach(get_enrolled_users($context,'mod/quiz:attempt',0,'u.id,u.firstname,u.lastname','u.lastname,u.firstname',0,0,true) as $u){echo '<option value="'.$u->id.'"'.($uid==$u->id?' selected':'').'>'.V::h(fullname($u)).'</option>';}echo '</select></label>';}
echo '<label class="sq-document-control" for="sq-rec-document">Source document<select id="sq-rec-document" name="documentid"><option value="0">Select a document</option>';
foreach($DB->get_records('studyquestai_documents',['courseid'=>$cid],'filename,doc_version') as $doc){
 if($uid){try{S::authorize($auth,$uid,(int)$doc->id);}catch(Throwable $e){continue;}}
 $display=V::filename($doc->filename).' (version '.(int)$doc->doc_version.')';echo '<option value="'.$doc->id.'" title="'.V::h($display).'"'.($did==$doc->id?' selected':'').'>'.V::h($display).'</option>';
}
echo '</select></label><label for="sq-rec-count">Planned questions<input id="sq-rec-count" name="questions" type="number" min="1" max="100" value="'.$n.'"></label><button class="btn btn-primary" type="submit">View learning plan</button></form>';
if(!$p){echo '<p class="sq-empty">Select '.($teacher?'an authorized student and ':'').'a source document to inspect the plan. Students must be opted in to that visible source folder.</p>';}
else{
 $student=$DB->get_record('user',['id'=>$uid],'id,firstname,lastname',MUST_EXIST);
 echo '<h2 class="sq-document-name">'.V::h(V::filename($p['document_name']??($selecteddoc->filename??'Learning plan'))).'</h2><div class="sq-document-context"><strong>'.V::h(fullname($student)).'</strong><span>Document version '.(int)($p['doc_version']??$selecteddoc->doc_version).'</span>'.V::badge($p['plan_status']).'</div>';
 echo '<p role="status">Mastery: '.V::h(V::label($p['mastery_status']??'unverified')).' · Plan last updated: '.(!empty($p['updated_at'])?V::h(userdate($p['updated_at'])):'Update pending').'</p>';
 if(in_array($p['plan_status'],['stale','pending'],true)){echo '<div role="status" class="alert alert-warning">'.V::h($p['status_message']).'. This plan is not ready for use.</div>';}
 $w=$p['workflow'];$nonactionable=empty($w['actionable']);
 if(in_array($w['status'],['resume_assessment','start_assigned_assessment'],true)){
  echo '<section class="sq-workflow" aria-label="Recommended next action"><h2>'.($w['status']==='resume_assessment'?'Resume your existing assessment':'Start your assigned assessment').'</h2><p>The composition below is a <strong>non-actionable research preview</strong>. Complete the existing compatible assessment first. Supply shortages shown below are hypothetical, not an immediate generation request.</p>';
  if(!empty($w['quiz_cmid'])){echo '<a class="btn btn-primary" href="'.V::h((new moodle_url('/mod/quiz/view.php',['id'=>$w['quiz_cmid']]))->out(false)).'">Open existing assessment</a>';}echo '</section>';
 }elseif($w['status']==='source_verification_required'){echo '<section class="sq-workflow"><h2>Source verification required</h2><p>No supported slots could be allocated. Academic suitability must be verified before an assessment composition is recommended.</p></section>';}
 if(isset($p['targets'])){
  $targets=V::display_targets($p['targets']);
  echo '<dl class="sq-metrics">'.V::metric('Requested questions',(string)$p['requested_questions']).V::metric('Allocated slots',(string)$p['total_allocated']).V::metric('Unallocated slots',(string)$p['unallocated_slots']).V::metric('Estimated unseen reuse',(string)$p['estimated_bank_reuse']).V::metric('Additional supply needed',(string)$p['estimated_generation_shortfall'],$nonactionable?'Hypothetical preview only':'Subject to source validation').'</dl><p>Recommendation mode: <strong>'.V::h(V::label($p['recommendation_mode'])).'</strong></p>';
  $adaptivecfg=\local_studyquestai\local\adaptive_service::config($cid);
  if($adaptivecfg['enabled'] && in_array($n,$adaptivecfg['lengths'],true) && !in_array($w['status'],['resume_assessment','start_assigned_assessment'],true)){
   echo '<section class="sq-workflow"><h2>Prepare your next assessment</h2><p>Use suitable unseen bank questions first, then verify and generate only missing supply. Source verification may refresh this composition.</p><a class="btn btn-primary" href="'.V::h((new moodle_url('/local/studyquestai/adaptive.php',['courseid'=>$cid,'userid'=>$uid,'documentid'=>$did,'questions'=>$n]))->out(false)).'">Generate My Adaptive Assessment</a></section>';
  }
  echo '<h2>Composition preview</h2><p>'.($nonactionable?'Non-actionable research preview. ':'').'This distribution emerges from diminishing-return allocation; it is not a fixed quota or a selection of actual questions. Percentages use allocated slots as the denominator.</p>'.V::composition($p['targets'],$p['total_allocated']);
  echo '<h3>Estimated bank supply</h3>'.V::supply($p['estimated_bank_reuse'],$p['estimated_generation_shortfall'],$p['total_allocated']).'<p>Suitable unseen questions are preferred. Feasibility uses unique question identities and is not an inventory reservation. Previously exposed questions do not count as fresh independent evidence. Additional supply remains subject to source verification and validation.</p>';
  if($p['safeguard']['applied']){echo '<p class="alert alert-info">The conditional exploration safeguard replaced one marginal slot with a supported unassessed target. Inspect the recorded decision below.</p>';}
  echo '<h2>Learning priorities</h2><p>Supported targets with allocated slots appear first, followed by supported targets without slots and targets needing source verification. Each group is sorted by priority; the original allocation decisions are unchanged.</p>';
  echo str_replace('sq-table','sq-table sq-priority-table',V::scroll('Learning priorities and feasibility')).'<thead><tr><th scope="col" class="sq-area-col">Learning target</th><th scope="col">Joint mastery</th><th scope="col">Priority score</th><th scope="col">Planned slots</th><th scope="col">Difficulty preference</th><th scope="col">Inventory / reusable / additional</th></tr></thead><tbody>';
  foreach($targets as $t){$j=$t['components']['joint'];echo '<tr><th scope="row">'.V::h($t['learning_area_name']).'<br>'.V::h(ucfirst($t['question_type'])).'<br>'.V::badge($t['support_status']).'</th><td>'.V::interval_plot($j).'<br><small>'.V::h(V::count($j['observations'],'observation')).'</small><br>'.V::badge($j['evidence_status']??'not_assessed').'</td><td class="sq-numeric"><strong>'.V::number($t['base_priority']).'</strong><br><small>Ranking score</small></td><td class="sq-numeric">'.$t['allocated_slots'].'</td><td>'.V::h(ucfirst($t['nearest_difficulty'])).' ('.V::number($t['preferred_difficulty'],3).')<br><small>'.($t['neutral_difficulty_fallback']?'Neutral diagnostic preference':'Based on local evidence').'</small></td><td class="sq-numeric">'.$t['availability']['eligible_unseen'].' unseen<br>'.$t['bank_reusable_slots'].' reusable<br>'.$t['generation_shortfall'].' additional</td></tr>';}
  echo '</tbody></table></div><h2>Why these targets?</h2>';
  foreach($targets as $t){echo '<details><summary>'.V::h(V::target_name($t)).' · Priority '.V::number($t['base_priority']).' · '.V::h(V::count($t['allocated_slots'],'slot')).'</summary><p class="sq-target-summary">'.V::h(V::simple_explanation($t)).'</p><p>Purpose: '.V::h($t['purpose']).'.</p>'.V::supply($t['bank_reusable_slots'],$t['generation_shortfall'],$t['allocated_slots']);
   $a=$t['availability'];echo '<p>'.$a['eligible_unseen'].' eligible unseen identities for '.$t['allocated_slots'].' required slots. Unavailable: '.$a['previously_exposed'].' exposed; '.$a['pending_review'].' awaiting review; '.$a['quarantined_or_invalidated'].' quarantined or invalidated; '.$a['other_unavailable'].' other. Counts can overlap across targets; total feasibility never double-counts an identity.</p>'.V::math_details($t,$p['configuration']).'</details>';}
  echo '<details><summary>Allocation sequence and method</summary><p>These are recorded planning decisions, not the final Moodle quiz display order. Marginal priority = base priority / (1 + slots already assigned to the target). After a safeguard replacement, later marginal values still describe the original greedy pass.</p>';
  echo V::scroll('Recorded allocation sequence').'<thead><tr><th scope="col">Step</th><th scope="col" class="sq-area-col">Canonical learning target</th><th scope="col">Base priority</th><th scope="col">Previously allocated slots</th><th scope="col">Marginal priority</th><th scope="col">Decision</th></tr></thead><tbody>';
  $bykey=[];foreach($p['targets'] as $t){$bykey[$t['key']]=$t;}
  foreach(V::sequence_rows($p) as $row){echo '<tr><td>'.$row['slot'].'</td><th scope="row">'.V::h($row['label']).'</th><td class="sq-numeric">'.V::number($row['base_priority'],6).'</td><td class="sq-numeric">'.$row['previous_slots'].'</td><td class="sq-numeric">'.V::number($row['marginal_priority'],6).'</td><td>'.($row['safeguard']?'Exploration safeguard':'Greedy allocation');
   if($row['original']){$orig=$row['original'];echo '<br><small>Replaced '.V::h(isset($bykey[$orig['target']])?V::target_name($bykey[$orig['target']]):'earlier target').' (base '.V::number($orig['base_priority'],6).'; marginal '.V::number($orig['marginal_priority'],6).').</small>';}echo '</td></tr>';}
  echo '</tbody></table></div><p>Ties prefer less-covered learning areas, then less-covered question types, greater exploration and stable canonical identifiers.</p></details>';
  echo '<details><summary>Scope and interpretation limits</summary><p>'.V::h($p['scope_limitations']['source_support_policy']).'</p><p>'.$p['scope_limitations']['uncertain_legacy_exposures'].' uncertain legacy exposures. Native attempt creation is an exposure proxy. Difficulty labels and recommendation parameters are provisional and have not been empirically calibrated.</p></details>';
 }
}
echo '</div>';echo $OUTPUT->footer();
