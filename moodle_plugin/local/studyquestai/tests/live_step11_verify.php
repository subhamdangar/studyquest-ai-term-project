<?php
/** Native Moodle fixtures only; no provider, question generation or genuine assessment mutation. */
define('CLI_SCRIPT',true);require_once(__DIR__.'/../../../config.php');
foreach(['/course/lib.php','/course/modlib.php','/user/lib.php','/mod/quiz/lib.php','/mod/quiz/locallib.php','/question/engine/lib.php','/local/studyquestai/lib.php'] as $f){require_once($CFG->dirroot.$f);}
require_once(__DIR__.'/fixtures/mastery_live_helpers.php');
use local_studyquestai\local\recommendation_service as S;
use local_studyquestai\local\mastery_service as M;
use local_studyquestai\local\question_bank_service as B;
use local_studyquestai\local\quiz_mapper as Q;
use local_studyquestai\local\response_service as R;
use local_studyquestai\local\challenge_service as C;
use local_studyquestai\local\question_correction_service as F;
function sq10_assert($v,$m){ck($v,$m);}
function ck($v,$m){if(!$v){throw new RuntimeException($m);}}
function http11($data,$cookie=null){global $CFG;$c=curl_init($CFG->wwwroot.'/local/studyquestai/recommendation_api.php');curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($data),CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30]);if($cookie){curl_setopt($c,CURLOPT_COOKIEFILE,$cookie);}$raw=curl_exec($c);$code=curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);return [$code,json_decode($raw,true),$raw];}
$admin=get_admin();\core\session\manager::set_user($admin);$users=[];$tokens=[];$suffix=bin2hex(random_bytes(4));
$course=create_course((object)['fullname'=>'Step11 '.$suffix,'shortname'=>'SQ11_'.$suffix,'category'=>1]);$cid=(int)$course->id;
$other=create_course((object)['fullname'=>'Step11 other '.$suffix,'shortname'=>'SQ11O_'.$suffix,'category'=>1]);
$configbefore=get_config('local_studyquestai','recommendation_config');
try {
 $student=sq10_create_temp_user('new11',$suffix,'Step11!fixture123',$users);$peer=sq10_create_temp_user('peer11',$suffix,'Step11!fixture123',$users);$teacher=sq10_create_temp_user('teacher11',$suffix,'Step11!fixture123',$users);
 $enrol=enrol_get_plugin('manual');$ei=$DB->get_record('enrol',['courseid'=>$cid,'enrol'=>'manual']);
 foreach([$student,$peer,$teacher] as $u){$enrol->enrol_user($ei,$u->id,$DB->get_field('role','id',['shortname'=>$u->id==$teacher->id?'editingteacher':'student']));}
 $fm=(object)['course'=>$cid,'module'=>$DB->get_field('modules','id',['name'=>'folder']),'modulename'=>'folder','name'=>'Step11 source','intro'=>'','introformat'=>FORMAT_HTML,'section'=>0,'visible'=>1,'display'=>0,'showexpanded'=>1,'showdownloadfolder'=>1,'forcedownload'=>1];
 $folder=add_moduleinfo($fm,$course);$fid=(int)$folder->coursemodule;
 $DB->insert_record('studyquestai_folder',(object)['folderid'=>$fid,'courseid'=>$cid,'contextid'=>context_module::instance($fid)->id,'ai_enabled'=>1,'timecreated'=>time(),'timemodified'=>time()]);
 foreach([$student,$peer] as $u){$DB->insert_record('studyquestai_optin',(object)['folderid'=>$fid,'userid'=>$u->id,'optin'=>1,'timecreated'=>time()]);}
 $questions=[];foreach(['conceptual','numerical','application','interpretation'] as $i=>$type){$questions[]=['question'=>'Step11 '.$suffix.' '.$type.': what is two plus two?','options'=>['4','3','5','6'],'correct'=>0,'explanation'=>'4.', 'topic'=>'Arithmetic','subtopic'=>'Addition','question_type'=>$type,'difficulty'=>['easy','medium','hard','medium'][$i],'learning_objective'=>'Add integers','chunk_id'=>0,'pages'=>[1],'was_selected'=>true,'quality_score'=>.9];}
 $batch=B::persist_question_batch(['course_id'=>$cid,'folder_id'=>$fid,'filename'=>'step11.pdf','content_hash'=>hash('sha256',$suffix),'filesize'=>10,'questions'=>$questions]);$did=(int)$batch['document']['document_id'];$uid=(int)$student->id;
 $auth=(object)['userid'=>$uid,'coursecontext'=>context_course::instance($cid)];S::authorize($auth,$uid,$did);
 $before=[];foreach(['studyquestai_mastery','studyquestai_mastery_state','studyquestai_mastery_history','studyquestai_recommendations'] as $t){$before[$t]=$DB->count_records($t);}
 $p=S::preview($cid,$uid,$did,10);ck($p['recommendation_mode']==='initial_diagnostic','cold start mode');ck($p['estimated_bank_reuse']===4 && $p['estimated_generation_shortfall']===6,'cold inventory');
 foreach($p['targets'] as $t){ck($t['components']['joint']['mastery']===null && $t['preferred_difficulty']==2,'unknown neutral');}
 foreach($before as $t=>$n){ck($DB->count_records($t)===$n,'dryrun no derived writes');}
 echo "PASS cold start, all unknown, source-supported targets, partial supply and strictly read-only preview\n";
 if($path=getenv('SQ11_COLD_OUTPUT')){file_put_contents($path,json_encode($p,JSON_PRETTY_PRINT));}
 $p=S::get($cid,$uid,$did,10);ck($p['plan_status']==='current','persist current');$row=$DB->get_record('studyquestai_recommendations',['courseid'=>$cid,'userid'=>$uid]);
 ck(json_encode($p)===json_encode(S::get($cid,$uid,$did,10)),'idempotent plan');ck($row==$DB->get_record('studyquestai_recommendations',['id'=>$row->id]),'no duplicate/rewrite');
 $p4=S::preview($cid,$uid,$did,4);ck($p4['estimated_bank_reuse']===4 && $p4['estimated_generation_shortfall']===0,'full bank fulfillment');
 $q=$batch['questions'][0];$qid=(int)$q['question_id'];$qvid=(int)$q['qversion_id'];
 // Inventory changes without evidence: adding an unseen question changes only inventory/scope fingerprint.
 $extra=$questions[0];$extra['question']='Step11 '.$suffix.' extra: calculate 2+2';
 B::persist_question_batch(['course_id'=>$cid,'folder_id'=>$fid,'filename'=>'step11.pdf','content_hash'=>hash('sha256',$suffix),'filesize'=>10,'questions'=>[$extra]]);
 $changed=S::get($cid,$uid,$did,10);ck($changed['fingerprint']!==$p['fingerprint'] && $changed['mastery_fingerprint']===$p['mastery_fingerprint'],'bank-only freshness');
 $cfg=\local_studyquestai\local\recommendation_math::DEFAULTS;$cfg['exploitation_weight']=.5;set_config('recommendation_config',json_encode($cfg),'local_studyquestai');
 $configured=S::get($cid,$uid,$did,10);ck($configured['fingerprints']['configuration']!==$changed['fingerprints']['configuration'],'configuration freshness');
 if($configbefore===false){unset_config('recommendation_config','local_studyquestai');}else{set_config('recommendation_config',$configbefore,'local_studyquestai');}
 $quiz=sq10_create_quiz_module($cid,'Step11 assigned');$ctx=context_module::instance($quiz->coursemodule);$map=Q::add_questions_to_quiz($cid,(int)$quiz->instance,(int)$quiz->coursemodule,(int)$ctx->id,[$q]);
 $ass=(object)['userid'=>$uid,'courseid'=>$cid,'folderid'=>$fid,'documentid'=>$did,'doc_version'=>1,'quiz_id'=>$quiz->instance,'quiz_cmid'=>$quiz->coursemodule,'status'=>'available','timecreated'=>time(),'timemodified'=>time()];$ass->id=$DB->insert_record('studyquestai_assessments',$ass);
 $assigned=S::get($cid,$uid,$did,10);ck($assigned['workflow']['status']==='start_assigned_assessment' && $assigned['preview_only'],'unstarted assignment workflow');
 ck($assigned['mastery_fingerprint']===$changed['mastery_fingerprint'],'assignment not evidence');ck(array_sum(array_column(array_column($assigned['targets'],'availability'),'previously_exposed'))===0,'unstarted not exposed');
 $att=sq10_run_quiz_attempt($quiz,$student,1,[],false,false);
 $started=S::get($cid,$uid,$did,10);ck($started['workflow']['status']==='resume_assessment' && $started['preview_only'],'started workflow');ck($started['fingerprint']!==$assigned['fingerprint'],'exposure freshness');
 ck(array_sum(array_column(array_column($started['targets'],'availability'),'previously_exposed'))===1,'unfinished exposed exclusion');
 echo "PASS persistence idempotency, bank-only/configuration changes, unstarted assignment and unfinished exposure handling\n";
 // A separate peer completes the same mapped question; the original student keeps the unfinished attempt.
 $answer=$DB->get_record('question_answers',['question'=>$map['mappings'][0]['moodle_questionid'],'fraction'=>1],'*',MUST_EXIST);
 // Helper creates a separate completed peer attempt, providing a valid independent challenge lifecycle.
 $peerquiz=sq10_create_quiz_module($cid,'Step11 peer independent');$peerctx=context_module::instance($peerquiz->coursemodule);Q::add_questions_to_quiz($cid,(int)$peerquiz->instance,(int)$peerquiz->coursemodule,(int)$peerctx->id,[$q]);
 $peeratt=sq10_run_quiz_attempt($peerquiz,$peer,1,[1=>[['choose_answerid'=>(int)$answer->id]]],true,false);R::extract_attempt((int)$peeratt->id);
 $pp=S::get($cid,(int)$peer->id,$did,10);ck($pp['recommendation_mode']==='adaptive','new independent evidence '.json_encode([$pp['recommendation_mode']??null,$pp['plan_status'],$pp['workflow'],$DB->get_records('studyquestai_responses',['courseid'=>$cid,'userid'=>$peer->id])]));
 $challenge=C::submit_challenge(['course_id'=>$cid,'user_id'=>(int)$peer->id,'quiz_attempt_id'=>(int)$peeratt->id,'slot'=>1,'reason'=>'other','explanation'=>'Step11 isolated academic lifecycle fixture']);
 $held=S::get($cid,(int)$peer->id,$did,10);ck($held['mastery_fingerprint']!==$pp['mastery_fingerprint'],'hold freshness');
 $snapshot=S::snapshot($cid,$uid,$did);ck(count(array_filter($snapshot['candidates'],fn($q)=>$q['unavailable_reason']==='pending_review'))===1,'applicable review exclusion');
 F::apply_teacher_decision($cid,$challenge['qreview_id'],F::DECISION_CONFIRM_VALID,(int)$teacher->id,['rationale'=>'Fixture original key is valid']);
 $valid=S::get($cid,(int)$peer->id,$did,10);ck($valid['mastery_fingerprint']!==$held['mastery_fingerprint'],'teacher verification freshness');
 foreach(['key','metadata','invalidate'] as $scenario){
  $item=$questions[1];$item['question']='Step11 '.$suffix.' '.$scenario.': add two and two';
  $bank=B::persist_question_batch(['course_id'=>$cid,'folder_id'=>$fid,'filename'=>'step11.pdf','content_hash'=>hash('sha256',$suffix),'filesize'=>10,'questions'=>[$item]]);
  $qz=sq10_create_quiz_module($cid,'Step11 '.$scenario);$ct=context_module::instance($qz->coursemodule);$mapping=Q::add_questions_to_quiz($cid,(int)$qz->instance,(int)$qz->coursemodule,(int)$ct->id,$bank['questions']);
  $ans=$DB->get_record('question_answers',['question'=>$mapping['mappings'][0]['moodle_questionid'],'fraction'=>1],'*',MUST_EXIST);
  $a=sq10_run_quiz_attempt($qz,$peer,1,[1=>[['choose_answerid'=>(int)$ans->id]]],true,false);R::extract_attempt((int)$a->id);$beforep=S::get($cid,(int)$peer->id,$did,10);
  $ch=C::submit_challenge(['course_id'=>$cid,'user_id'=>(int)$peer->id,'quiz_attempt_id'=>(int)$a->id,'slot'=>1,'reason'=>'other','explanation'=>'Step11 '.$scenario.' fixture']);
  $params=['rationale'=>'Step11 deterministic '.$scenario];
  if($scenario==='key'){$decision=F::DECISION_APPROVE_KEY_FIX;$params['edited_question']=['correct'=>1,'explanation'=>'Fixture corrected key'];}
  elseif($scenario==='metadata'){$decision=F::DECISION_APPROVE_METADATA;$params['edited_question']=['question_type'=>'application','difficulty'=>'hard'];}
  else{$decision=F::DECISION_QUARANTINE_GLOBAL;$params['resolution_policy']=\local_studyquestai\local\regrading_service::POLICY_PRESERVE_EXCLUDE;}
  F::apply_teacher_decision($cid,$ch['qreview_id'],$decision,(int)$teacher->id,$params);
  $afterp=S::get($cid,(int)$peer->id,$did,10);ck($afterp['plan_status']==='current' && $afterp['fingerprint']!==$beforep['fingerprint'],$scenario.' freshness');
  $snap=S::snapshot($cid,(int)$peer->id,$did);$identity=(int)$bank['questions'][0]['question_id'];
  ck(!array_filter($snap['candidates'],fn($q)=>$q['questionid']===$identity && $q['unavailable_reason']===null),'corrected/invalidated seen identity not fresh');
  R::extract_attempt((int)$a->id);ck(S::get($cid,(int)$peer->id,$did,10)['fingerprint']===$afterp['fingerprint'],'re-extraction unchanged plan');
 }
 echo "PASS native independent evidence, formal hold, teacher confirmation, corrected key/regrading, metadata correction and invalidation freshness\n";
 // Independent process locks, stale fallback, recovery, and concurrent rebuild identity.
 foreach(['hold','masteryhold'] as $action){
  $proc=proc_open([PHP_BINARY,__DIR__.'/recommendation_worker.php',(string)$cid,(string)$uid,(string)$did,$action],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);ck(trim(fgets($pipes[1]))==='LOCKED','worker lock');
  try{ck(S::get($cid,$uid,$did,10)['plan_status']==='stale','stale '.$action);}finally{fwrite($pipes[0],"release\n");foreach($pipes as $pipe){fclose($pipe);}proc_close($proc);}
  ck(S::get($cid,$uid,$did,10)['plan_status']==='current','retry '.$action);
 }
 $lock=\core\lock\lock_config::get_lock_factory('local_studyquestai')->get_lock("recommendation_{$cid}_{$uid}_{$did}_10",2);
 $proc=proc_open([PHP_BINARY,__DIR__.'/recommendation_worker.php',(string)$cid,(string)$uid,(string)$did,'get'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);ck(trim(fgets($pipes[1]))==='READY','concurrent reader');
 $DB->set_field('studyquestai_doc_questions','assoc_status','quarantined',['documentid'=>$did,'questionid'=>$qid]);$lock->release();
 $output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);foreach($pipes as $pipe){fclose($pipe);}$code=proc_close($proc);$concurrent=json_decode($output,true);
 ck($code===0 && $concurrent['plan_status']==='current','concurrent worker '.$error);ck($concurrent['fingerprint']===S::get($cid,$uid,$did,10)['fingerprint'],'newer inventory not overwritten');
 echo "PASS real process lock contention, failed mastery refresh, explicit stale plans, retry and concurrent committed inventory\n";
 $mobile=$DB->get_record('external_services',['shortname'=>'moodle_mobile_app','enabled'=>1],'*',MUST_EXIST);
 $maketoken=function($id)use($DB,$mobile,&$tokens){$t=(object)['token'=>bin2hex(random_bytes(16)),'tokentype'=>0,'userid'=>$id,'externalserviceid'=>$mobile->id,'contextid'=>context_system::instance()->id,'creatorid'=>$id,'timecreated'=>time(),'validuntil'=>time()+900];$tokens[]=$DB->insert_record('external_tokens',$t);return $t->token;};
 $st=$maketoken($uid);$tt=$maketoken($teacher->id);$base=['course_id'=>$cid,'document_id'=>$did,'questions'=>10,'action'=>'preview'];
 ck(http11($base)[0]===401,'unauthenticated');ck(http11($base+['token'=>$st])[0]===200,'own preview');ck(http11($base+['user_id'=>$peer->id,'token'=>$st])[0]===403,'peer forbidden');
 ck(http11($base+['user_id'=>$peer->id,'token'=>$tt])[0]===200,'teacher peer');
 foreach([['course_id'=>$other->id],['document_id'=>-1],['questions'=>0],['questions'=>101],['questions'=>'10bad'],['document_id'=>999999],['action'=>'rebuild']] as $override){ck(http11(array_replace($base+['token'=>$st],$override))[0]>=400,'invalid/unauthorized parameter');}
 ck(http11(array_replace($base+['token'=>$tt,'user_id'=>$uid],['action'=>'rebuild']))[0]===200,'teacher rebuild');
 $DB->set_field('studyquestai_optin','optin',0,['folderid'=>$fid,'userid'=>$uid]);ck(http11($base+['token'=>$st])[0]===403,'optout denied');$DB->set_field('studyquestai_optin','optin',1,['folderid'=>$fid,'userid'=>$uid]);
 echo "PASS HTTP own/peer/teacher/cross-course/invalid length/document/opt-out/rebuild authorization\n";
 // Same helper used by browser endpoints must enforce CSRF for an authenticated session.
 \core\session\manager::set_user($teacher);$saved=$_REQUEST;$_REQUEST=[];$server=$_SERVER;unset($_SERVER['HTTP_X_MOODLE_SESSKEY']);
 try{\local_studyquestai\local\auth_helper::authenticate_request($cid,[],['local/studyquestai:viewquestionbank'],true);throw new RuntimeException('missing CSRF accepted');}catch(RuntimeException $e){ck($e->getCode()===403,'csrf denial');}finally{$_REQUEST=$saved;$_SERVER=$server;\core\session\manager::set_user($admin);}
 $privacy=\local_studyquestai\privacy\provider::class;$contexts=new \core_privacy\local\request\approved_contextlist($peer,'local_studyquestai',[context_course::instance($cid)->id]);
 $privacy::export_user_data($contexts);$privacy::delete_data_for_user($contexts);
 ck(!$DB->record_exists('studyquestai_recommendations',['courseid'=>$cid,'userid'=>$peer->id]) && $DB->record_exists('studyquestai_recommendations',['courseid'=>$cid,'userid'=>$uid]),'privacy peer isolation');
 // Reuse the existing regression environment's requests client for cookie/redirect semantics.
 foreach([$student,$teacher] as $who) {
  $python=dirname($CFG->dirroot).'/DTSC484-Project-StudyQuestAI/ai_backend/venv/bin/python';
  $process=proc_open([$python,__DIR__.'/recommendation_http_test.py'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
  fwrite($pipes[0],json_encode(['base'=>$CFG->wwwroot,'username'=>$who->username,'password'=>'Step11!fixture123','cid'=>$cid,'uid'=>$uid,'did'=>$did,'teacher'=>$who->id==$teacher->id]));fclose($pipes[0]);
  $result=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);
  ck($code===0,'authenticated HTTP page fixture: '.$error);echo $result;
 }
 echo "PASS real authenticated student/teacher page rendering and HTTP session CSRF rejection/acceptance (not visual QA)\n";
 // Source-version changes and missing metadata are independent of mastery evidence.
 $oldplan=S::get($cid,$uid,$did,10);
 $DB->set_field('studyquestai_documents','doc_version',2,['id'=>$did]);
 $newversion=S::get($cid,$uid,$did,10);ck($newversion['fingerprints']['scope']!==$oldplan['fingerprints']['scope'],'document-version freshness');
 ck($newversion['estimated_bank_reuse']===0,'wrong source-version candidates excluded');
 ck($newversion['total_allocated']===0 && !$newversion['workflow']['actionable'] && $newversion['workflow']['status']==='source_verification_required','no suitable targets cannot be actionable');
 $DB->set_field('studyquestai_documents','doc_version',1,['id'=>$did]);
 $DB->set_field('studyquestai_qversions','question_type','unknown',['id'=>$qvid]);
 $missing=S::snapshot($cid,$uid,$did);ck(!array_filter($missing['candidates'],fn($q)=>$q['qversionid']===$qvid && count($q['target_keys'])>0),'missing type not forced');
 echo "PASS document-version freshness, wrong-version exclusion and missing metadata\n";
 echo "PASS session CSRF rejection and recommendation privacy export/scoped deletion\nALL LIVE STEP 11 CHECKS PASSED\n";
} finally {
 \core\session\manager::set_user($admin);
 if($configbefore===false){unset_config('recommendation_config','local_studyquestai');}else{set_config('recommendation_config',$configbefore,'local_studyquestai');}
 foreach($tokens as $id){$DB->delete_records('external_tokens',['id'=>$id]);}
 $DB->delete_records('studyquestai_recommendations',['courseid'=>$cid]);sq10_cleanup_course_data($cid);delete_course($course,false);delete_course($other,false);
 foreach($users as $id){delete_user($DB->get_record('user',['id'=>$id]));}
 foreach($DB->get_records('task_adhoc',['classname'=>'\local_studyquestai\task\refresh_mastery']) as $task){$d=json_decode($task->customdata,true);if(($d['courseid']??0)===$cid){$DB->delete_records('task_adhoc',['id'=>$task->id]);}}
}
