<?php
/** Included only from isolated live_step12_verify.php; uses that fixture's course/source. */
$newlearner=function($prefix) use($suffix,&$users,$enrol,$ei,$cid,$fid,$mod,$answer,$admin){
 global $DB;
 $u=sq10_create_temp_user($prefix,$suffix,'Step12!fixture123',$users);$enrol->enrol_user($ei,$u->id,$DB->get_field('role','id',['shortname'=>'student']));
 $DB->insert_record('studyquestai_optin',(object)['folderid'=>$fid,'userid'=>$u->id,'optin'=>1,'timecreated'=>time()]);
 $att=sq10_run_quiz_attempt($mod,$u,1,[1=>[['choose_answerid'=>(int)$answer->id]]],true,false);\local_studyquestai\local\response_service::extract_attempt((int)$att->id);\core\session\manager::set_user($admin);return $u;
};
\local_studyquestai\local\adaptive_service::$testtransport=null;
$recover=$newlearner('recover12');$recoverAuth=\local_studyquestai\local\adaptive_service::auth($cid,(int)$recover->id);
$recoverReq=\local_studyquestai\local\adaptive_service::request($recoverAuth,(int)$recover->id,$did,5,false);$rid=$recoverReq['job_id'];
$beforeNative=$DB->count_records('quiz',['course'=>$cid]);
\local_studyquestai\local\assessment_service::$adaptive_testhook=static function($cmid){throw new RuntimeException('Injected isolated finalization failure');};
\local_studyquestai\local\adaptive_service::process($rid);
\local_studyquestai\local\assessment_service::$adaptive_testhook=null;
$failed=\local_studyquestai\local\adaptive_service::status($recoverAuth,$rid);
ck12($failed['status']==='failed' && !$failed['assessment_id'],'failed finalization leaves no orphan assessment id');
ck12($DB->count_records('quiz',['course'=>$cid])===$beforeNative,'partially created native quiz rolled back');
ck12(!$DB->record_exists('studyquestai_assessments',['job_id'=>'adaptive_'.$rid]),'failed construction row rolled back');
\local_studyquestai\local\adaptive_service::retry($recoverAuth,$rid);\local_studyquestai\local\adaptive_service::process($rid);
$recovered=\local_studyquestai\local\adaptive_service::status($recoverAuth,$rid);ck12($recovered['status']==='ready','authorized bounded retry recovers '.json_encode($recovered));
ck12($DB->count_records('quiz',['course'=>$cid])===$beforeNative+1,'exactly one native quiz after recovery');
echo "PASS atomic native finalization failure, no orphan quiz, authorized retry and exactly one recovered assessment\n";
$stale=$newlearner('lease12');$sa=\local_studyquestai\local\adaptive_service::auth($cid,(int)$stale->id);$sr=\local_studyquestai\local\adaptive_service::request($sa,(int)$stale->id,$did,5,false);
$old=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$sr['job_id']]);$old->leaseowner='expired-worker';$old->leaseuntil=time()-1;$old->status='selecting_bank_questions';$DB->update_record('studyquestai_adaptive_jobs',$old);
\local_studyquestai\local\adaptive_service::process((int)$old->id);ck12(\local_studyquestai\local\adaptive_service::status($sa,(int)$old->id)['status']==='ready','expired lease recovered');
try{\local_studyquestai\local\adaptive_service::checkpoint($old,[],'failed');throw new RuntimeException('stale worker accepted');}catch(Throwable $e){ck12(str_contains($e->getMessage(),'lease lost'),'stale worker fenced');}
echo "PASS expired worker recovery and rejection of stale checkpoint writes\n";
// Opt-out and course-policy changes occur after selection but before publication.
foreach(['optout','policy'] as $scenario){
 $u=$newlearner($scenario.'12');$ua=\local_studyquestai\local\adaptive_service::auth($cid,(int)$u->id);$req=\local_studyquestai\local\adaptive_service::request($ua,(int)$u->id,$did,5,false);
 $savedpolicy=get_config('local_studyquestai','adaptive_course_'.$cid);
 \local_studyquestai\local\adaptive_service::$testtransport=function($data) use($scenario,$u,$fid,$cid){
  global $DB;\local_studyquestai\local\adaptive_service::$testtransport=null;$result=\local_studyquestai\local\adaptive_service::backend($data);
  if($scenario==='optout'){$DB->set_field('studyquestai_optin','optin',0,['folderid'=>$fid,'userid'=>$u->id]);}
  else{$cfg=\local_studyquestai\local\adaptive_service::config($cid);$cfg['enabled']=false;set_config('adaptive_course_'.$cid,json_encode($cfg),'local_studyquestai');}
  return $result;
 };
 \local_studyquestai\local\adaptive_service::process($req['job_id']);$row=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$req['job_id']]);
 ck12($row->status==='failed'&&!$row->assessmentid,$scenario.' final authorization recheck');
 if($savedpolicy===false){unset_config('adaptive_course_'.$cid,'local_studyquestai');}else{set_config('adaptive_course_'.$cid,$savedpolicy,'local_studyquestai');}
}
echo "PASS opt-out and teacher policy change during preparation prevent publication\n";
// An unsatisfied 100-slot fixture must stop at two bounded rounds; retries add no credit.
$budgetuser=$newlearner('budget12');$ba=\local_studyquestai\local\adaptive_service::auth($cid,(int)$budgetuser->id);
$prior=get_config('local_studyquestai','adaptive_course_'.$cid);$cfg=\local_studyquestai\local\adaptive_service::config($cid);$cfg['lengths'][]=100;$cfg['supply']['provider_calls']=2;set_config('adaptive_course_'.$cid,json_encode($cfg),'local_studyquestai');
$budgetcalls=0;$budgetTransport=function($data) use(&$budgetTransport,&$budgetcalls){
 if($data['stage']!=='generate'){\local_studyquestai\local\adaptive_service::$testtransport=null;try{return \local_studyquestai\local\adaptive_service::backend($data);}finally{\local_studyquestai\local\adaptive_service::$testtransport=$budgetTransport;}}
 $budgetcalls++;return ['accepted'=>[],'audit'=>[['status'=>'withheld','reason'=>'fixture shortage']],'candidates_requested'=>8,'candidates_returned'=>0,'provider_request_count'=>1,'provider_attempts'=>[['provider'=>'mock','model'=>'fixture','status'=>'returned']]];
};
\local_studyquestai\local\adaptive_service::$testtransport=$budgetTransport;$br=\local_studyquestai\local\adaptive_service::request($ba,(int)$budgetuser->id,$did,100,false);\local_studyquestai\local\adaptive_service::process($br['job_id']);
$brow=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$br['job_id']]);$bp=json_decode($brow->payload,true);
ck12($brow->status==='insufficient_supply'&&!$brow->assessmentid&&$budgetcalls===2&&$bp['round']===2&&$bp['candidate_count']===16&&$bp['reserved_calls']===2,'round/candidate/provider caps and no partial quiz');
for($i=0;$i<2;$i++){\local_studyquestai\local\adaptive_service::retry($ba,$br['job_id']);\local_studyquestai\local\adaptive_service::process($br['job_id']);}
ck12($budgetcalls===2,'retry does not reset supply budget');
try{\local_studyquestai\local\adaptive_service::retry($ba,$br['job_id']);throw new LogicException('unbounded retry');}catch(RuntimeException $e){ck12(str_contains($e->getMessage(),'Retry not permitted'),'bounded attempts');}
\local_studyquestai\local\adaptive_service::$testtransport=null;if($prior===false){unset_config('adaptive_course_'.$cid,'local_studyquestai');}else{set_config('adaptive_course_'.$cid,$prior,'local_studyquestai');}
echo "PASS two-round candidate/provider limits, no partial quiz and retry budget cannot reset\n";
// Actual browser-style POST starts the immediate CLI worker with no explicit process() call.
$async=$newlearner('async12');
$proc=proc_open([$python,__DIR__.'/../adaptive_async_http_test.py'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
fwrite($pipes[0],json_encode(['base'=>$CFG->wwwroot,'username'=>$async->username,'password'=>'Step12!fixture123','cid'=>$cid,'uid'=>(int)$async->id,'did'=>$did]));fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);ck12($code===0,'async HTTP '.$out.$err);echo $out;
