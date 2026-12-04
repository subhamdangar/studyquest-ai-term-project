<?php
/** Isolated native fixtures: no genuine student attempt or live provider calls. */
define('CLI_SCRIPT',true);require_once(__DIR__.'/../../../config.php');
foreach(['/course/lib.php','/course/modlib.php','/user/lib.php','/mod/quiz/lib.php','/mod/quiz/locallib.php','/question/engine/lib.php','/local/studyquestai/lib.php'] as $f){require_once($CFG->dirroot.$f);}
require_once(__DIR__.'/fixtures/mastery_live_helpers.php');
use local_studyquestai\local\adaptive_service as A;
use local_studyquestai\local\recommendation_service as S;
use local_studyquestai\local\mastery_service as M;
use local_studyquestai\local\question_bank_service as B;
use local_studyquestai\local\quiz_mapper as Q;
use local_studyquestai\local\response_service as R;
use local_studyquestai\local\challenge_service as C;
use local_studyquestai\local\question_correction_service as F;
function ck12($x,$msg){if(!$x){throw new RuntimeException($msg);}}
function sq10_assert($v,$m){ck12($v,$m);}
$admin=get_admin();\core\session\manager::set_user($admin);$users=[];$suffix=bin2hex(random_bytes(4));
$course=create_course((object)['fullname'=>'Step12 '.$suffix,'shortname'=>'SQ12_'.$suffix,'category'=>1]);$cid=(int)$course->id;
try{
 $student=sq10_create_temp_user('new12',$suffix,'Step12!fixture123',$users);$peer=sq10_create_temp_user('peer12',$suffix,'Step12!fixture123',$users);$teacher=sq10_create_temp_user('teacher12',$suffix,'Step12!fixture123',$users);
 $enrol=enrol_get_plugin('manual');$ei=$DB->get_record('enrol',['courseid'=>$cid,'enrol'=>'manual']);foreach([$student,$peer,$teacher] as $u){$enrol->enrol_user($ei,$u->id,$DB->get_field('role','id',['shortname'=>$u->id==$teacher->id?'editingteacher':'student']));}
 $folder=add_moduleinfo((object)['course'=>$cid,'module'=>$DB->get_field('modules','id',['name'=>'folder']),'modulename'=>'folder','name'=>'Adaptive fixture','intro'=>'','introformat'=>FORMAT_HTML,'section'=>0,'visible'=>1,'display'=>0,'showexpanded'=>1,'showdownloadfolder'=>1,'forcedownload'=>1],$course);$fid=(int)$folder->coursemodule;
 $DB->insert_record('studyquestai_folder',(object)['folderid'=>$fid,'courseid'=>$cid,'contextid'=>context_module::instance($fid)->id,'ai_enabled'=>1,'timecreated'=>time(),'timemodified'=>time()]);
 foreach([$student,$peer] as $u){$DB->insert_record('studyquestai_optin',(object)['folderid'=>$fid,'userid'=>$u->id,'optin'=>1,'timecreated'=>time()]);}
 $pdf="%PDF-1.1\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
 $stems=['How many ones make a group of three?', 'Which number is the additive identity shifted four units right?', 'Counting zero as the first whole number, which is the sixth?', 'What is the largest total on a single standard die?', 'How many days pass during a full week?', 'Which number is the successor of seven?', 'Compute the sum of negative two and five.', 'Evaluate the absolute difference between eleven and seven.', 'Find the missing addend in 8 + x = 13.', 'What is half the sum of five and seven?', 'Evaluate three squared minus two.', 'How many quarters make two wholes?', 'One person boards a bus carrying two passengers. How many passengers ride now?', 'A square has unit sides. What is its perimeter?', 'A hiker ascends eight metres and descends three. What is the net gain in metres?', 'Three pairs of socks contain how many socks?', 'A shop credits nine dollars then charges two. What is the balance from zero?', 'How many hours elapse between nine in the morning and five that afternoon?', 'A frequency chart shows two red and one blue. How many objects were sampled?', 'The range of a data set runs from 6 to 10. What is its span?', 'Three equally spaced points are at 3, x and 7. What is the middle coordinate?', 'A running total reads 4, 5, then 6. What is its final value?', 'The median of 2, 7 and 20 is which number?', 'A tally shows one complete group of five and three extra strokes. How many votes were counted?'];
 $questions=[];foreach(['conceptual','numerical','application','interpretation'] as $type){for($i=1;$i<=6;$i++){$questions[]=['question'=>$stems[count($questions)],'options'=>[(string)($i+2),(string)($i+1),(string)($i+3),(string)($i+4)],'correct'=>0,'explanation'=>'Fixture expected result: '.($i+2).'.','topic'=>'Arithmetic','subtopic'=>'Addition','question_type'=>$type,'difficulty'=>['easy','medium','hard'][$i%3],'learning_objective'=>'Add '.$i,'chunk_id'=>1,'pages'=>[1],'quality_score'=>.9,'was_selected'=>false];}}
 $batch=B::persist_question_batch(['course_id'=>$cid,'folder_id'=>$fid,'filename'=>'Adaptive%20Fixture.pdf','content_hash'=>hash('sha256',$pdf),'pdf_base64'=>base64_encode($pdf),'questions'=>$questions]);$did=(int)$batch['document']['document_id'];$uid=(int)$student->id;$auth=A::auth($cid,$uid);
 ck12(A::request($auth,$uid,$did,5,false)['status']==='initial_diagnostic_required','cold-start remains diagnostic');
 $mod=sq10_create_quiz_module($cid,'Prior fixture evidence');$map=Q::add_questions_to_quiz($cid,(int)$mod->instance,(int)$mod->coursemodule,(int)context_module::instance($mod->coursemodule)->id,[$batch['questions'][0]]);
 $answer=$DB->get_record('question_answers',['question'=>$map['mappings'][0]['moodle_questionid'],'fraction'=>1],'*',MUST_EXIST);
 foreach([$student,$peer] as $u){$att=sq10_run_quiz_attempt($mod,$u,1,[1=>[['choose_answerid'=>(int)$answer->id]]],true,false);R::extract_attempt((int)$att->id);}
 \core\session\manager::set_user($admin);
 $before=M::refresh($cid,$uid,'fixture',true);ck12($before['overall']['observations']===1,'initial qualifying evidence');
 $request=A::request($auth,$uid,$did,5,false);$jobid=$request['job_id'];ck12($request['status']==='queued','request queued');ck12(A::request($auth,$uid,$did,5,false)['job_id']===$jobid,'duplicate request same job');
 try{A::status(A::auth($cid,(int)$peer->id),$jobid);throw new RuntimeException('peer access accepted');}catch(Throwable $e){ck12(str_contains($e->getMessage(),'Forbidden'),'peer job blocked');}
 // Actual local backend selection, no providers: every type has validated unseen bank supply.
 $worker=proc_open([PHP_BINARY,__DIR__.'/adaptive_worker.php',(string)$jobid],[0=>['pipe','r'],1=>['file','/tmp/sq12_worker.log','a'],2=>['file','/tmp/sq12_worker.log','a']],$workerpipes);fclose($workerpipes[0]);
 A::process($jobid);proc_close($worker);$ready=A::status($auth,$jobid);ck12($ready['status']==='ready','bank-only ready '.json_encode($ready));
 ck12($ready['provider_request_count']===0,'zero provider calls');$a=$DB->get_record('studyquestai_assessments',['id'=>$ready['assessment_id']],'*',MUST_EXIST);
 ck12($a->assessment_type==='adaptive' && (int)$a->sequence_num===2,'adaptive sequence');ck12((int)$DB->get_field('quiz','attempts',['id'=>$a->quiz_id])===1,'one adaptive attempt');
 ck12($DB->count_records('quiz_slots',['quizid'=>$a->quiz_id])===5,'native composition count');ck12($DB->count_records('studyquestai_assessment_questions',['assessmentid'=>$a->id])===5,'pinned mapping count');
 ck12(A::request($auth,$uid,$did,5,false)['status']==='blocked','unstarted assessment blocks next');A::process($jobid);ck12($DB->count_records('studyquestai_assessments',['courseid'=>$cid])===1,'duplicate worker no duplicate quiz');
 $after=M::refresh($cid,$uid,'fixture',true);ck12($after['overall']['observations']===1,'generation adds no observations');
 echo "PASS bank-only native adaptive creation, exact count, sequence, one attempt, zero provider calls, idempotency and ownership\n";
 $actions=[];foreach($DB->get_records('studyquestai_assessment_questions',['assessmentid'=>$a->id],'slot_number') as $aq){$ans=$DB->get_record('question_answers',['question'=>$aq->moodle_questionid,'fraction'=>1],'*',MUST_EXIST);$actions[(int)$aq->slot_number]=[['choose_answerid'=>(int)$ans->id]];}
 $adaptiveMod=(object)['instance'=>$a->quiz_id,'coursemodule'=>$a->quiz_cmid];$att=sq10_run_quiz_attempt($adaptiveMod,$student,1,$actions,true,false);R::extract_attempt((int)$att->id);
 $mastery=M::get($cid,$uid);ck12($mastery['overall']['observations']===6&&$mastery['overall']['correct']===6,'adaptive independent evidence');ck12(abs($mastery['overall']['mastery']-7/8)<1e-12,'posterior Beta(7,1)');
 $next=S::get($cid,$uid,$did,5);ck12($next['workflow']['actionable']&&$next['mastery_fingerprint']!==$before['fingerprint'],'feedback actionable and changed evidence');
 echo "PASS native submission, Step 8 extraction, independent exposures, automatic mastery and next recommendation\n";
 $challenge=C::submit_challenge(['course_id'=>$cid,'user_id'=>$uid,'quiz_attempt_id'=>(int)$att->id,'slot'=>1,'reason'=>'other','explanation'=>'Step12 isolated adaptive academic review fixture']);
 ck12(M::get($cid,$uid)['overall']['observations']===5,'challenge hold');
 \core\session\manager::set_user($admin);F::apply_teacher_decision($cid,$challenge['qreview_id'],F::DECISION_CONFIRM_VALID,(int)$teacher->id,['rationale'=>'Fixture verified']);ck12(M::get($cid,$uid)['overall']['observations']===6,'teacher confirmation restores evidence');
 echo "PASS adaptive question challenge hold and teacher confirmation through existing academic lifecycle\n";
 $peerReq=A::request(A::auth($cid,(int)$peer->id),(int)$peer->id,$did,5,false);A::process($peerReq['job_id']);$peerReady=A::status(A::auth($cid,(int)$peer->id),$peerReq['job_id']);ck12($peerReady['status']==='ready'&&$peerReady['provider_request_count']===0,'cross-student reuse without generation');
 echo "PASS shared unseen bank inventory remains reusable across students\n";
 // Run true HTTP login/rendering/native route/CSRF authorization with isolated credentials.
 $python=dirname($CFG->dirroot).'/DTSC484-Project-StudyQuestAI/ai_backend/venv/bin/python';
 $proc=proc_open([$python,__DIR__.'/adaptive_http_test.py'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
 fwrite($pipes[0],json_encode(['base'=>$CFG->wwwroot,'username'=>$student->username,'password'=>'Step12!fixture123','cid'=>$cid,'uid'=>$uid,'peerid'=>(int)$peer->id,'did'=>$did,'jobid'=>$jobid,'teacher_username'=>$teacher->username,'peercmid'=>(int)$DB->get_field('studyquestai_assessments','quiz_cmid',['id'=>$peerReady['assessment_id']])]));fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);ck12($code===0,'HTTP checks '.$out.$err);echo $out;
 // Mixed construction: fixture transport mocks only generation; selection still uses the real backend.
 $generatedCalls=0;
 A::$testtransport=function($data) use (&$generatedCalls,$suffix){
   if($data['stage']!=='generate'){A::$testtransport=null;try{return A::backend($data);}finally{A::$testtransport=$GLOBALS['sq12_transport'];}}
   $generatedCalls++;$accepted=[];$requested=0;
   foreach($data['plan']['targets'] as $target){$missing=$data['selection']['shortages'][$target['key']];if(!$missing){continue;}$count=(int)ceil(1.5*$missing);$requested+=$count;
     for($i=0;$i<$count;$i++){$accepted[]=['question'=>['A pentagon has how many edges?', 'What is the square root of twenty-five?', 'Which prime lies between three and seven?', 'How many cents make one nickel?', 'A decade divided into two equal periods gives how many years per period?', 'How many vertices does a square pyramid have?'][count($accepted)],'options'=>['5','4','6','7'],'correct'=>0,'explanation'=>'Adding two and three gives five.','topic'=>$target['topic_name'],'subtopic'=>$target['learning_area_name'],'question_type'=>$target['question_type'],'difficulty'=>'easy','learning_objective'=>'Mock sum '.$i,'chunk_id'=>1,'pages'=>[1],'quality_score'=>.9,'validation'=>['decision'=>'accepted','reasoning'=>'Mocked academic verifier, isolated fixture only','solved_index'=>0,'quality_score'=>.9,'repair_attempts'=>0,'issues'=>[],'repair_history'=>[]]];}
   }return ['accepted'=>$accepted,'audit'=>[['status'=>'accepted','provider'=>'mock']],'candidates_requested'=>$requested,'candidates_returned'=>count($accepted),'provider_request_count'=>1,'provider_attempts'=>[['provider'=>'mock','model'=>'fixture','status'=>'returned']]];
 };
 $GLOBALS['sq12_transport']=A::$testtransport;
 $mixed=A::request($auth,$uid,$did,20,false);A::process($mixed['job_id']);$mixedReady=A::status($auth,$mixed['job_id']);
 ck12($mixedReady['status']==='ready','mixed supply ready '.json_encode($mixedReady));ck12($generatedCalls===1,'only one targeted supply call');
 $mixedAssessment=$DB->get_record('studyquestai_assessments',['id'=>$mixedReady['assessment_id']]);ck12((int)$mixedAssessment->sequence_num===3&&(int)$mixedAssessment->actual_count===20,'successive adaptive sequence and count');
 $mixedPayload=json_decode($DB->get_field('studyquestai_adaptive_jobs','payload',['id'=>$mixed['job_id']]),true);
 ck12($mixedPayload['final_exposure_overlap']===0 && !empty($mixedPayload['publication']['quiz_id']),'native publication with measured zero previous overlap');
 ck12(count($mixedPayload['generated_ids'])>(int)$mixedAssessment->generated_count,'validated surplus preserved');
 ck12((int)$mixedAssessment->bank_reused_count+(int)$mixedAssessment->generated_count===20,'actual origin counts');
 echo "PASS mixed bank and mocked generation, exact shortages, persistent surplus, sequence 3 and native publication\n";
 // Complete the peer's earlier adaptive assessment; the expanded bank now covers their 20-slot plan.
 $pa=$DB->get_record('studyquestai_assessments',['id'=>$peerReady['assessment_id']]);$peerActions=[];
 foreach($DB->get_records('studyquestai_assessment_questions',['assessmentid'=>$pa->id]) as $aq){$ans=$DB->get_record('question_answers',['question'=>$aq->moodle_questionid,'fraction'=>1],'*',MUST_EXIST);$peerActions[(int)$aq->slot_number]=[['choose_answerid'=>(int)$ans->id]];}
 $pat=sq10_run_quiz_attempt((object)['instance'=>$pa->quiz_id,'coursemodule'=>$pa->quiz_cmid],$peer,1,$peerActions,true,false);R::extract_attempt((int)$pat->id);\core\session\manager::set_user($admin);
 $preReuse=$generatedCalls;$reuse=A::request(A::auth($cid,(int)$peer->id),(int)$peer->id,$did,20,false);A::process($reuse['job_id']);$reuseReady=A::status(A::auth($cid,(int)$peer->id),$reuse['job_id']);
 ck12($reuseReady['status']==='ready'&&$generatedCalls===$preReuse,'new shared supply reused without a generation call');
 echo "PASS newly persisted shared generated inventory reused by another student without additional generation\n";
 require(__DIR__.'/fixtures/adaptive_recovery_checks.php');
 // Interleave a completed historical assignment between selection and publication without adding a learner attempt.
 $race=$newlearner('race12');$raceid=(int)$race->id;$raceauth=A::auth($cid,$raceid);
 $request=A::request($raceauth,$raceid,$did,5,false);
 A::$testtransport=static function($data) use($pa,$raceid){
     global $DB;
     A::$testtransport=null;
     $result=A::backend($data);
     $assigned=$DB->get_fieldset_select('studyquestai_assessment_questions','qversionid','assessmentid=?',[$pa->id]);
     ck12((bool)array_intersect($assigned,array_column($result['selected'],'qversionid')),'interleaved fixture actually overlaps selection');
     $DB->set_field('studyquestai_assessments','userid',$raceid,['id'=>$pa->id]);
     return $result;
 };
 try {
     A::process($request['job_id']);
     $status=A::status($raceauth,$request['job_id']);
     ck12($status['status']==='failed' && !$status['assessment_id'],'interleaved assignment blocked publication');
     $preview=A::preview($raceauth,$raceid,$did,5);
     $assigned=$DB->get_fieldset_select('studyquestai_assessment_questions','qversionid','assessmentid=?',[$pa->id]);
     ck12(!array_intersect($assigned,array_column($preview['selection']['selected'],'qversionid')),'assignment without native attempt excluded in fresh preview');
 } finally {
     $DB->set_field('studyquestai_assessments','userid',$peer->id,['id'=>$pa->id]);
     A::$testtransport=null;
 }
 echo "PASS interleaved assignment rejected at publication; assigned versions excluded before any native attempt\n";
 echo "ALL LIVE STEP 12 CHECKS PASSED\n";
}finally{
 if(getenv('SQ12_VISUAL_FIXTURE') && isset($async)){
  file_put_contents('/tmp/sq12_visual_fixture.json',json_encode(['courseid'=>$cid,'documentid'=>$did,'student'=>$student->username,'userid'=>$uid,'teacher'=>$teacher->username,'teacherid'=>(int)$teacher->id,'jobid'=>$jobid,'mixedjob'=>$mixed['job_id'],'asyncuser'=>$async->username,'asyncuid'=>(int)$async->id,'asyncjob'=>(int)$DB->get_field('studyquestai_adaptive_jobs','id',['courseid'=>$cid,'userid'=>$async->id])]));
  echo "VISUAL FIXTURE READY; awaiting release (maximum 20 minutes)\n";
  $deadline=time()+1200;while(time()<$deadline&&!file_exists('/tmp/sq12_visual_release')){sleep(1);}
 }
 \local_studyquestai\local\assessment_service::$adaptive_testhook=null;A::$testtransport=null;\core\session\manager::set_user($admin);
 $DB->delete_records('studyquestai_adaptive_jobs',['courseid'=>$cid]);$DB->delete_records('studyquestai_source_support',['courseid'=>$cid]);
 sq10_cleanup_course_data($cid);delete_course($cid,false);foreach($users as $id){if($u=$DB->get_record('user',['id'=>$id])){delete_user($u);}}
}
