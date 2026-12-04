<?php
/** Deterministic live integration. No LLM calls; only isolated SQ10 fixture data is mutated. */
define('CLI_SCRIPT',true);
require_once(__DIR__.'/../../../config.php');
foreach (['/course/lib.php','/course/modlib.php','/user/lib.php','/mod/quiz/lib.php','/mod/quiz/locallib.php','/question/engine/lib.php','/local/studyquestai/lib.php'] as $file) { require_once($CFG->dirroot.$file); }
require_once(__DIR__.'/fixtures/mastery_live_helpers.php');
use local_studyquestai\local\mastery_service as S;
use local_studyquestai\local\response_service as R;
use local_studyquestai\local\question_bank_service as B;
use local_studyquestai\local\quiz_mapper as Q;
use local_studyquestai\local\challenge_service as C;
use local_studyquestai\local\question_correction_service as F;
function sq10_assert(bool $v,string $m): void { if (!$v) { throw new RuntimeException($m); } }
function sq10_profile(int $cid,int $uid): array {
    global $DB;
    $s=$DB->get_record('studyquestai_mastery_state',['courseid'=>$cid,'userid'=>$uid],'*',MUST_EXIST);
    sq10_assert(!$s->dirty,'immediate refresh must complete');return json_decode($s->payload,true);
}
function sq10_http(array $data): array {
    global $CFG;
    $c=curl_init($CFG->wwwroot.'/local/studyquestai/mastery_api.php');
    curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode($data),CURLOPT_TIMEOUT=>25]);
    $body=curl_exec($c);$code=curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);
    return [$code,json_decode($body,true),$body];
}
$admin=get_admin();\core\session\manager::set_user($admin);
$suffix=bin2hex(random_bytes(4));$created_users=[];$tokens=[];
$course=create_course((object)['fullname'=>'Step10 isolated '.$suffix,'shortname'=>'SQ10_'.$suffix,'category'=>1]);$cid=(int)$course->id;
$other=create_course((object)['fullname'=>'Step10 other '.$suffix,'shortname'=>'SQ10O_'.$suffix,'category'=>1]);
try {
    $a=sq10_create_temp_user('a',$suffix,'Step10!fixture123',$created_users);
    $b=sq10_create_temp_user('b',$suffix,'Step10!fixture123',$created_users);
    $teacher=sq10_create_temp_user('teacher',$suffix,'Step10!fixture123',$created_users);
    $enrol=enrol_get_plugin('manual');$ei=$DB->get_record('enrol',['courseid'=>$cid,'enrol'=>'manual']);
    foreach ([$a,$b,$teacher] as $u) { $role=$DB->get_field('role','id',['shortname'=>$u->id===$teacher->id?'editingteacher':'student']);$enrol->enrol_user($ei,$u->id,$role); }
    $q=['question'=>'Step10 '.$suffix.': two plus two?','options'=>['4','3','5','6'],'correct'=>0,'explanation'=>'Two plus two equals four.',
        'topic'=>'Arithmetic','subtopic'=>'Addition','question_type'=>'numerical','difficulty'=>'easy','learning_objective'=>'Add two integers','chunk_id'=>0,'pages'=>[1],'was_selected'=>true,'quality_score'=>.9];
    $batch=B::persist_question_batch(['course_id'=>$cid,'folder_id'=>990010,'filename'=>'sq10.pdf','content_hash'=>hash('sha256',$suffix),'filesize'=>10,'questions'=>[$q]]);
    $quiz=sq10_create_quiz_module($cid,'Step10 mapped shared quiz');$ctx=context_module::instance($quiz->coursemodule);
    $map=Q::add_questions_to_quiz($cid,(int)$quiz->instance,(int)$quiz->coursemodule,(int)$ctx->id,$batch['questions']);
    $answer=$DB->get_record('question_answers',['question'=>$map['mappings'][0]['moodle_questionid'],'fraction'=>1],'*',MUST_EXIST);
    $attempts=[];
    foreach ([$a,$b] as $u) {
        $att=sq10_run_quiz_attempt($quiz,$u,1,[1=>[['choose_answerid'=>(int)$answer->id]]],true,false);$attempts[$u->id]=$att;
        R::extract_attempt((int)$att->id);
        $p=sq10_profile($cid,(int)$u->id);sq10_assert($p['overall']['alpha']===2 && $p['overall']['beta']===1,'automatic extraction profile Beta(2,1)');
    }
    echo "PASS submission/extraction immediate refresh for two students\n";
    $key=['courseid'=>$cid,'userid'=>$a->id];$history=$DB->count_records('studyquestai_mastery_history',$key);
    $before=$DB->get_records('studyquestai_responses',['courseid'=>$cid]);
    $stored=$DB->get_record('studyquestai_mastery_state',$key);
    S::refresh($cid,(int)$a->id);S::refresh($cid,(int)$a->id,'preview',true);R::extract_attempt((int)$attempts[$a->id]->id);
    sq10_assert($DB->count_records('studyquestai_mastery_history',$key)===$history,'idempotent history');
    sq10_assert($before==$DB->get_records('studyquestai_responses',['courseid'=>$cid]),'calculation/extraction preserved original records');
    echo "PASS idempotency, duplicate extraction, dry-run and original-response preservation\n";
    $tx=$DB->start_delegated_transaction();
    $response=$DB->get_record('studyquestai_responses',['courseid'=>$cid,'userid'=>$a->id]);
    $DB->set_field('studyquestai_responses','evidence_status','pending_review',['id'=>$response->id]);
    S::request_refresh($cid,(int)$a->id,'test_rollback');
    try { $tx->rollback(new RuntimeException('intentional isolated rollback')); } catch (RuntimeException $e) {}
    sq10_assert($DB->get_record('studyquestai_mastery_state',$key)==$stored,'rollback must preserve profile and revision');
    echo "PASS transaction rollback and no premature refresh\n";
    // A real formal challenge must hold both students without provider activity (default manual mode).
    $challenge=C::submit_challenge(['course_id'=>$cid,'user_id'=>(int)$a->id,'quiz_attempt_id'=>(int)$attempts[$a->id]->id,'slot'=>1,
        'reason'=>'other','explanation'=>'Isolated verification of the academic review lifecycle.']);
    foreach ([$a,$b] as $u) { sq10_assert(sq10_profile($cid,(int)$u->id)['overall']['observations']===0,'peer evidence hold'); }
    F::apply_teacher_decision($cid,$challenge['qreview_id'],F::DECISION_CONFIRM_VALID,(int)$teacher->id,['rationale'=>'Deterministic test: original answer is valid.']);
    foreach ([$a,$b] as $u) { sq10_assert(sq10_profile($cid,(int)$u->id)['overall']['alpha']===2,'restore both peers'); }
    echo "PASS real challenge/peer hold and teacher verification lifecycle\n";
    // Repeated practice does not change the independent estimate.
    $retake=sq10_run_quiz_attempt($quiz,$a,2,[1=>[['choose_answerid'=>(int)$answer->id]]],true,false);R::extract_attempt((int)$retake->id);
    $p=sq10_profile($cid,(int)$a->id);sq10_assert($p['overall']['observations']===1 && $p['coverage']['repeated_responses']===1,'repeat isolation');
    $qid=(int)$batch['questions'][0]['question_id'];
    B::update_question_status($cid,$qid,'quarantined');
    sq10_assert(sq10_profile($cid,(int)$a->id)['overall']['observations']===0,'quarantine immediate');
    B::update_question_status($cid,$qid,'active');
    sq10_assert(sq10_profile($cid,(int)$a->id)['overall']['observations']===1,'reactivation');
    echo "PASS retake separation and quarantine refresh\n";
    $newtopic=B::resolve_course_topics($cid,'New arithmetic','New addition');
    $DB->set_field('studyquestai_questions','topicid',$newtopic['topic_id'],['id'=>$qid]);$DB->set_field('studyquestai_questions','subtopicid',$newtopic['subtopic_id'],['id'=>$qid]);
    $p=S::refresh($cid,(int)$a->id,'metadata_correction');
    foreach ($p['topics'] as $t) { sq10_assert($t['observations']===($t['key']==$newtopic['topic_id']?1:0),'stale dimension removed'); }
    echo "PASS metadata reassignment clears stale dimension observations\n";
    $mobile=$DB->get_record('external_services',['shortname'=>'moodle_mobile_app','enabled'=>1],'*',MUST_EXIST);
    $make=function($uid) use ($DB,$mobile,&$tokens) {
        $t=(object)['token'=>bin2hex(random_bytes(16)),'tokentype'=>0,'userid'=>$uid,'externalserviceid'=>$mobile->id,'contextid'=>context_system::instance()->id,'creatorid'=>$uid,'timecreated'=>time(),'validuntil'=>time()+600];
        $tokens[]=$DB->insert_record('external_tokens',$t);return $t->token;
    };
    $ta=$make($a->id);$tt=$make($teacher->id);
    sq10_assert(sq10_http(['course_id'=>$cid])[0]===401,'unauthenticated');
    $own=sq10_http(['course_id'=>$cid,'token'=>$ta]);sq10_assert($own[0]===200 && !isset($own[1]['profile']['diagnostics']),'own profile redaction');
    foreach ([['course_id'=>$cid,'user_id'=>$b->id,'token'=>$ta],['course_id'=>$other->id,'user_id'=>$a->id,'token'=>$tt],['course_id'=>$cid,'token'=>$ta,'action'=>'rebuild']] as $request) { sq10_assert(sq10_http($request)[0]===403,'authorization denied'); }
    sq10_assert(sq10_http(['course_id'=>$cid,'user_id'=>$b->id,'token'=>$tt])[0]===200,'teacher authorized student');
    sq10_assert(sq10_http(['course_id'=>'2oops','token'=>$tt])[0]===400,'invalid integer');
    echo "PASS HTTP API own/peer/teacher/cross-course/rebuild/invalid/unauthenticated cases\n";
    $worker=[PHP_BINARY,__DIR__.'/mastery_worker.php',(string)$cid,(string)$a->id,'hold'];
    $process=proc_open($worker,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    sq10_assert(trim(fgets($pipes[1]))==='LOCKED','subprocess acquired real lock');
    try { $stale=S::get($cid,(int)$a->id);sq10_assert($stale['profile_status']==='stale','lock conflict preserves cached profile'); }
    finally { fwrite($pipes[0],"release\n");foreach ($pipes as $pipe) { fclose($pipe); }proc_close($process); }
    $task=new \local_studyquestai\task\refresh_mastery();$task->set_custom_data(['courseid'=>$cid,'userid'=>$a->id]);$task->execute();
    sq10_assert(S::get($cid,(int)$a->id)['profile_status']==='current','retry recovery');
    echo "PASS actual competing-process lock, stale fallback and durable task recovery\n";
    // A calculator started while a writer has uncommitted evidence must publish the committed outcome.
    $tx=$DB->start_delegated_transaction();
    $DB->get_record_sql('SELECT * FROM {studyquestai_mastery_state} WHERE courseid=? AND userid=? FOR UPDATE',[$cid,$a->id]);
    $DB->set_field('studyquestai_responses','response_outcome','incorrect',['id'=>$response->id]);
    $worker[4]='refresh';$process=proc_open($worker,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    sq10_assert(trim(fgets($pipes[1]))==='READY','concurrent calculator started');
    $DB->execute('UPDATE {studyquestai_mastery_state} SET revision=revision+1,dirty=1 WHERE courseid=? AND userid=?',[$cid,$a->id]);
    $tx->allow_commit();
    $output=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) { fclose($pipe); }$code=proc_close($process);
    sq10_assert($code===0 && json_decode($output,true)['beta']===2,'revision fence uses committed changed evidence: '.$err);
    sq10_assert(sq10_profile($cid,(int)$a->id)['overall']['beta']===2,'stale computation did not overwrite changed outcome');
    echo "PASS concurrent writer/calculator, changed evidence and committed revision fence\n";
    // Separate valid review lifecycles; each begins with a new student's original correct observation.
    foreach (['key','metadata','invalidate'] as $scenario) {
        $u=sq10_create_temp_user($scenario,$suffix,'Step10!fixture123',$created_users);
        $enrol->enrol_user($ei,$u->id,$DB->get_field('role','id',['shortname'=>'student']));
        $item=$q;$item['question']='Step10 '.$suffix.' '.$scenario.': identify the fixture answer';
        $bank=B::persist_question_batch(['course_id'=>$cid,'folder_id'=>990010,'filename'=>$scenario.'.pdf',
            'content_hash'=>hash('sha256',$suffix.$scenario),'filesize'=>10,'questions'=>[$item]]);
        $qz=sq10_create_quiz_module($cid,'Step10 '.$scenario);$context=context_module::instance($qz->coursemodule);
        $mapping=Q::add_questions_to_quiz($cid,(int)$qz->instance,(int)$qz->coursemodule,(int)$context->id,$bank['questions']);
        $ans=$DB->get_record('question_answers',['question'=>$mapping['mappings'][0]['moodle_questionid'],'fraction'=>1],'*',MUST_EXIST);
        $att=sq10_run_quiz_attempt($qz,$u,1,[1=>[['choose_answerid'=>(int)$ans->id]]],true,false);R::extract_attempt((int)$att->id);
        sq10_assert(sq10_profile($cid,(int)$u->id)['overall']['alpha']===2,'fresh lifecycle prior observation');
        $challenge=C::submit_challenge(['course_id'=>$cid,'user_id'=>(int)$u->id,'quiz_attempt_id'=>(int)$att->id,'slot'=>1,
            'reason'=>'other','explanation'=>'Separate deterministic fixture testing '.$scenario.' academic resolution.']);
        sq10_assert(sq10_profile($cid,(int)$u->id)['overall']['mastery']===null,'challenge prior only');
        if ($scenario==='key') {
            F::apply_teacher_decision($cid,$challenge['qreview_id'],F::DECISION_APPROVE_KEY_FIX,(int)$teacher->id,
                ['rationale'=>'Isolated answer-key correction fixture.','edited_question'=>['correct'=>1,'explanation'=>'Fixture revised key.']]);
        } elseif ($scenario==='metadata') {
            F::apply_teacher_decision($cid,$challenge['qreview_id'],F::DECISION_APPROVE_METADATA,(int)$teacher->id,
                ['rationale'=>'Isolated metadata fixture.','edited_question'=>['topic'=>'Reassigned topic','subtopic'=>'Reassigned subtopic','question_type'=>'application','difficulty'=>'hard']]);
        } else {
            // Queue-only Step 9I regression: explicit no-dispatch options ensure zero provider requests.
            $queue=\local_studyquestai\local\investigation_queue_service::enqueue_bulk($cid,[$challenge['qreview_id']],(int)$teacher->id,'manual_selected',
                ['skip_worker_trigger'=>true,'dispatch_worker'=>false]);
            sq10_assert($queue['queued_count']===1,'queue persistence');
            $again=\local_studyquestai\local\investigation_queue_service::enqueue_bulk($cid,[$challenge['qreview_id']],(int)$teacher->id,'manual_selected',
                ['skip_worker_trigger'=>true,'dispatch_worker'=>false]);
            sq10_assert($again['queued_count']===0,'duplicate queue delivery');
            F::apply_teacher_decision($cid,$challenge['qreview_id'],F::DECISION_QUARANTINE_GLOBAL,(int)$teacher->id,
                ['rationale'=>'Isolated defective-question exclusion fixture.','resolution_policy'=>\local_studyquestai\local\regrading_service::POLICY_PRESERVE_EXCLUDE]);
        }
        $p=sq10_profile($cid,(int)$u->id);
        if ($scenario==='key') { sq10_assert($p['overall']['alpha']===1 && $p['overall']['beta']===2,'key correction effective outcome'); }
        elseif ($scenario==='metadata') {
            sq10_assert($p['overall']['alpha']===2,'metadata preserves correctness');
            foreach ($p['question_types'] as $t) { sq10_assert($t['observations']===($t['key']==='application'?1:0),'metadata moves type evidence'); }
        } else { sq10_assert($p['overall']['observations']===0,'academic invalidation excluded'); }
        R::extract_attempt((int)$att->id);
        sq10_assert(S::get($cid,(int)$u->id)['overall']['alpha']===$p['overall']['alpha']
            && S::get($cid,(int)$u->id)['overall']['beta']===$p['overall']['beta'],'repeated extraction preserves resolution');
        if ($scenario==='metadata') {
            foreach (S::get($cid,(int)$u->id)['question_types'] as $t) {
                sq10_assert($t['observations']===($t['key']==='application'?1:0),'approved metadata survives re-extraction');
            }
        }
        $resp=$DB->get_record('studyquestai_responses',['courseid'=>$cid,'userid'=>$u->id]);
        sq10_assert($resp->original_fraction!==null && (float)$resp->original_fraction===1.0,'original grading snapshot preserved');
        echo 'PASS separate '.$scenario.' lifecycle, effective evidence, original snapshot and re-extraction'.PHP_EOL;
    }
    $privacy=\local_studyquestai\privacy\provider::class;
    $context=\context_course::instance($cid);
    sq10_assert(in_array($context->id,$privacy::get_contexts_for_userid((int)$b->id)->get_contextids()),'privacy context discovery');
    $users=new \core_privacy\local\request\userlist($context,'local_studyquestai');$privacy::get_users_in_context($users);
    sq10_assert(in_array($b->id,$users->get_userids()),'privacy user discovery');
    $approved=new \core_privacy\local\request\approved_contextlist($b,'local_studyquestai',[$context->id]);
    $privacy::export_user_data($approved);
    $privacy::delete_data_for_user($approved);
    foreach (['studyquestai_mastery','studyquestai_mastery_state','studyquestai_mastery_history'] as $table) {
        sq10_assert(!$DB->record_exists($table,['courseid'=>$cid,'userid'=>$b->id]),'privacy derived data deletion');
    }
    sq10_assert($DB->record_exists('studyquestai_mastery_state',['courseid'=>$cid,'userid'=>$a->id]),'privacy does not erase peers');
    echo "PASS privacy discovery, export and scoped derived-data deletion\n";
    echo "ALL LIVE STEP 10 CHECKS PASSED\n";
    if (in_array('--browser-fixture',$argv,true)) {
        // Explicit opt-in temporary enrolment for visual QA of the existing development course.
        $c2instance=$DB->get_record('enrol',['courseid'=>2,'enrol'=>'manual'],'*',MUST_EXIST);
        $enrol->enrol_user($c2instance,$teacher->id,$DB->get_field('role','id',['shortname'=>'editingteacher']));
        echo 'BROWSER_FIXTURE '.json_encode(['courseid'=>$cid,'student'=>$a->username,'teacher'=>$teacher->username]).PHP_EOL;
        fflush(STDOUT);
        fgets(STDIN); // The fixture owner releases stdin after browser checks; finally cleans up.
    }

} finally {
    \core\session\manager::set_user($admin);
    foreach ($tokens as $id) { $DB->delete_records('external_tokens',['id'=>$id]); }
    sq10_cleanup_course_data($cid);delete_course($course,false);delete_course($other,false);
    foreach ($created_users as $uid) { delete_user($DB->get_record('user',['id'=>$uid])); }
    foreach ($DB->get_records('task_adhoc',['classname'=>'\\local_studyquestai\\task\\refresh_mastery']) as $t) {
        $d=json_decode($t->customdata,true);if (($d['courseid']??0)===$cid) { $DB->delete_records('task_adhoc',['id'=>$t->id]); }
    }
}
