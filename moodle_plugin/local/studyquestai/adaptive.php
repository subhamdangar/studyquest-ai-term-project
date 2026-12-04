<?php
require_once('../../config.php');
use local_studyquestai\local\adaptive_service as A;
use local_studyquestai\local\recommendation_service as R;
use local_studyquestai\output\learning_dashboard as V;
$cid=required_param('courseid',PARAM_INT);$course=get_course($cid);require_login($course);$ctx=context_course::instance($cid);require_capability('local/studyquestai:viewquestionbank',$ctx);
$teacher=has_capability('local/studyquestai:viewanswers',$ctx);$uid=optional_param('userid',(int)$USER->id,PARAM_INT);if(!$uid&&$teacher){$uid=(int)$USER->id;}$did=optional_param('documentid',0,PARAM_INT);$n=optional_param('questions',10,PARAM_INT);$jobid=optional_param('jobid',0,PARAM_INT);
$auth=(object)['userid'=>(int)$USER->id,'coursecontext'=>$ctx];\local_studyquestai\local\mastery_service::authorize($auth,$uid);
if($did){R::authorize($auth,$uid,$did);}
$notice='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    require_sesskey();$action=required_param('action',PARAM_ALPHA);
    try{
        if($action==='request'){$res=A::request($auth,$uid,$did,$n);$jobid=$res['job_id']??0;$notice=V::label($res['status']);}
        elseif($action==='retry'){$res=A::retry($auth,$jobid);}
        elseif($action==='configure'){
            require_capability('local/studyquestai:managequestionbank',$ctx);
            $cfg=A::config($cid);$cfg['enabled']=(bool)optional_param('enabled',0,PARAM_INT);$cfg['lengths']=array_values(array_unique(array_map('intval',explode(',',required_param('lengths',PARAM_TEXT)))));
            $cfg['daily_limit']=required_param('daily_limit',PARAM_INT);$cfg['supply']['provider_calls']=required_param('provider_calls',PARAM_INT);$cfg['supply']['total_candidates']=required_param('total_candidates',PARAM_INT);
            $cfg=A::config($cid,$cfg);set_config('adaptive_course_'.$cid,A::json($cfg),'local_studyquestai');$notice='Course policy saved.';
        }
        if($jobid){redirect(new moodle_url('/local/studyquestai/adaptive.php',['courseid'=>$cid,'userid'=>$uid,'documentid'=>$did,'questions'=>$n,'jobid'=>$jobid]));}
    }catch(Throwable $e){$notice=$e->getMessage();}
}
$PAGE->set_context($ctx);$PAGE->set_url('/local/studyquestai/adaptive.php',['courseid'=>$cid,'userid'=>$uid,'documentid'=>$did,'questions'=>$n,'jobid'=>$jobid]);$PAGE->set_pagelayout('standard');$PAGE->set_title('Adaptive assessment preparation');$PAGE->set_heading($course->fullname);$PAGE->add_body_class('sq-learning-page');$PAGE->requires->css('/local/studyquestai/learning_dashboard.css');
echo $OUTPUT->header().'<div class="sq-dashboard">'.$OUTPUT->heading($teacher?'Adaptive assessment analytics':'My Adaptive Assessments').V::nav($cid,$uid,$teacher,$did,$n);
if($notice){echo '<p role="status" class="alert alert-info">'.V::h($notice).'</p>';}
$cfg=A::config($cid);
$hidden='<input type="hidden" name="sesskey" value="'.sesskey().'"><input type="hidden" name="courseid" value="'.$cid.'"><input type="hidden" name="userid" value="'.$uid.'"><input type="hidden" name="documentid" value="'.$did.'"><input type="hidden" name="questions" value="'.$n.'">';
if($jobid){
    $job=A::status($auth,$jobid);echo '<section class="sq-workflow"><h2>'.V::h(V::label($job['status'])).'</h2><p role="status">'.V::h($job['message']).'</p>';
    if($job['status']==='retry_scheduled'){
        $wait=(int)($job['retry_after_seconds']??0);
        echo '<p>'.($wait>0?'Next resume window in '.V::h((string)$wait).'s. ':'Cooldown elapsed; refreshing resumes preparation. ').'Accepted progress is preserved.</p>';
    }
    echo '<p>You may leave and return to this page. Reloading reads the same preparation job.</p><a class="btn btn-secondary" href="'.V::h($PAGE->url->out(false)).'">Refresh status</a>';
    if(isset($job['assessment_url'])){echo ' <a class="btn btn-primary" href="'.V::h($job['assessment_url']).'">Start Adaptive Assessment</a>';}
    if(in_array($job['status'],['failed','insufficient_supply'],true)||($job['status']==='retry_scheduled'&&(int)($job['retry_after_seconds']??1)<=0)){echo '<form method="post">'.$hidden.'<input type="hidden" name="jobid" value="'.$jobid.'"><button class="btn btn-secondary" name="action" value="retry">Retry within remaining budget</button></form>';}
    echo '</section>';
    if($teacher&&isset($job['details'])){echo \local_studyquestai\output\adaptive_dashboard::audit($job['details']);}
}elseif($did){
    $doc=$DB->get_record('studyquestai_documents',['id'=>$did],'*',MUST_EXIST);$plan=R::get($cid,$uid,$did,$n);
    echo '<h2 class="sq-document-name">'.V::h(V::filename($doc->filename)).'</h2><p>Version '.(int)$doc->doc_version.' · '.V::h(V::count($n,'question')).'</p><p>The final composition may refresh after verified source suitability or learning evidence changes. Suitable unseen bank questions are used first. Only remaining shortages trigger bounded generation and validation.</p>';
    if(in_array($plan['workflow']['status'],['resume_assessment','start_assigned_assessment'],true)){
        echo '<section class="sq-workflow"><h2>'.V::h(V::label($plan['workflow']['status'])).'</h2><a href="'.V::h((new moodle_url('/mod/quiz/view.php',['id'=>$plan['workflow']['quiz_cmid']]))->out(false)).'">Open existing assessment</a></section>';
    }elseif($cfg['enabled']&&in_array($n,$cfg['lengths'],true)){
        echo '<form method="post" class="sq-form">'.$hidden.'<button name="action" value="request" class="btn btn-primary">Generate My Adaptive Assessment</button></form><p>New students continue through the initial diagnostic workflow. No quiz is published unless the complete finalized composition passes eligibility checks.</p>';
    }else{echo '<p>This length or adaptive preparation is disabled by course policy.</p>';}
}
echo '<h2>Assessment history</h2>'.V::scroll('Authorized diagnostic and adaptive assessments').'<thead><tr><th>Source</th><th>Type / sequence</th><th>Status</th><th>Questions</th><th>Completed</th><th>Assessment</th></tr></thead><tbody>';
foreach($DB->get_records('studyquestai_assessments',['courseid'=>$cid,'userid'=>$uid],'id DESC') as $a){$doc=$DB->get_record('studyquestai_documents',['id'=>$a->documentid]);$state=\local_studyquestai\local\assessment_service::compute_effective_assessment_status($a,$uid);$completed=$a->quiz_id?(int)$DB->get_field_sql("SELECT MAX(timefinish) FROM {quiz_attempts} WHERE quiz=? AND userid=? AND state='finished' AND preview=0",[$a->quiz_id,$uid]):0;
 echo '<tr><th scope="row" class="sq-document-name">'.V::h(V::filename($doc->filename??'Archived source')).'</th><td>'.V::h(V::label($a->assessment_type)).' '.(int)$a->sequence_num.'</td><td>'.V::h(V::label($state['status']??$a->status)).'</td><td>'.(int)$a->actual_count.'</td><td>'.($completed?V::h(userdate($completed)):'—').'</td><td>'.($a->quiz_cmid?'<a href="'.V::h((new moodle_url('/mod/quiz/view.php',['id'=>$a->quiz_cmid]))->out(false)).'">Open assessment</a>':'Not ready').'</td></tr>';
}echo '</tbody></table></div>';
if($teacher){echo '<h2>Preparation jobs</h2>'.V::scroll('Adaptive preparation jobs').'<thead><tr><th>Student</th><th>Source</th><th>Status</th><th>Requested</th><th>Details</th></tr></thead><tbody>';
 foreach($DB->get_records('studyquestai_adaptive_jobs',['courseid'=>$cid],'id DESC','*',0,100) as $j){$u=$DB->get_record('user',['id'=>$j->userid]);$d=$DB->get_record('studyquestai_documents',['id'=>$j->documentid]);echo '<tr><th scope="row">'.V::h($u?fullname($u):'Deleted user').'</th><td class="sq-document-name">'.V::h(V::filename($d->filename??'Archived')).'</td><td>'.V::h(V::label($j->status)).'</td><td>'.(int)$j->requested_questions.'</td><td><a href="'.V::h((new moodle_url('/local/studyquestai/adaptive.php',['courseid'=>$cid,'userid'=>$j->userid,'documentid'=>$j->documentid,'jobid'=>$j->id,'questions'=>$j->requested_questions]))->out(false)).'">Inspect job</a></td></tr>';}
 echo '</tbody></table></div>';
}
if(has_capability('local/studyquestai:managequestionbank',$ctx)){echo '<details><summary>Course adaptive assessment policy</summary><form method="post" class="sq-form">'.$hidden.'<label>Enable adaptive preparation<input type="checkbox" name="enabled" value="1"'.($cfg['enabled']?' checked':'').'></label><label>Permitted lengths (comma separated)<input name="lengths" value="'.V::h(implode(',',$cfg['lengths'])).'"></label><label>Daily requests per student<input type="number" name="daily_limit" min="1" max="20" value="'.$cfg['daily_limit'].'"></label><label>Provider attempt budget per job<input type="number" name="provider_calls" min="1" max="100" value="'.$cfg['supply']['provider_calls'].'"></label><label>Candidate budget per job<input type="number" name="total_candidates" min="1" max="100" value="'.$cfg['supply']['total_candidates'].'"></label><button class="btn btn-primary" name="action" value="configure">Save course policy</button></form><p>One compatible active assessment; one adaptive attempt by default. Existing diagnostic settings are unchanged. Advanced bounded selection, generation and retry settings are available through the authorized configuration API.</p></details>';}
echo '</div>'.$OUTPUT->footer();
