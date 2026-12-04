<?php
/** Run with a loopback-only backend whose Groq SDK uses an in-memory HTTP transport. */
$scenario=$argv[1]??'mixed';
$port=(int)($argv[2]??0);$control=$argv[3]??'';
if($port<1024 || $port===5001 || !is_file($control)){throw new RuntimeException('Provide a dedicated fixture server port and scenario file');}
$mockurl='http://127.0.0.1:'.$port;
putenv('STUDYQUESTAI_FLASK_URL='.$mockurl);
file_put_contents($control,$scenario);
define('CLI_SCRIPT', true);
require_once(__DIR__ . '/../../../config.php');
foreach (['/course/lib.php', '/course/modlib.php', '/user/lib.php', '/mod/quiz/lib.php', '/mod/quiz/locallib.php', '/question/engine/lib.php', '/local/studyquestai/lib.php'] as $f) {
    require_once($CFG->dirroot . $f);
}
require_once(__DIR__ . '/fixtures/mastery_live_helpers.php');

use local_studyquestai\local\adaptive_service as A;
use local_studyquestai\local\question_bank_service as B;
use local_studyquestai\local\quiz_mapper as Q;
use local_studyquestai\local\response_service as R;

function agr_assert($cond, string $msg): void {
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}
function sq10_assert($v, string $m = 'assertion failed'): void {
    agr_assert((bool)$v, $m);
}

if(STUDYQUESTAI_FLASK_URL!==$mockurl || json_decode(file_get_contents($mockurl.'/fixture-identity'),true)!==['mock_provider'=>true]){
    throw new RuntimeException('Aborting before database setup: isolated mock backend required');
}
$admin = get_admin();
\core\session\manager::set_user($admin);
$users = [];
$suffix = bin2hex(random_bytes(4));
$course = create_course((object)['fullname' => 'Groq Recovery ' . $suffix, 'shortname' => 'SQGR_' . $suffix, 'category' => 1]);
$cid = (int)$course->id;

try {
    $student = sq10_create_temp_user('grqstud', $suffix, 'GroqRec!fixture123', $users);
    $enrol = enrol_get_plugin('manual');
    $ei = $DB->get_record('enrol', ['courseid' => $cid, 'enrol' => 'manual']);
    $enrol->enrol_user($ei, $student->id, $DB->get_field('role', 'id', ['shortname' => 'student']));

    $folder = add_moduleinfo((object)[
        'course' => $cid, 'module' => $DB->get_field('modules', 'id', ['name' => 'folder']),
        'modulename' => 'folder', 'name' => 'Groq Rec Folder', 'intro' => '', 'introformat' => FORMAT_HTML,
        'section' => 0, 'visible' => 1, 'display' => 0, 'showexpanded' => 1, 'showdownloadfolder' => 1, 'forcedownload' => 1,
    ], $course);
    $fid = (int)$folder->coursemodule;
    $DB->insert_record('studyquestai_folder', (object)[
        'folderid' => $fid, 'courseid' => $cid, 'contextid' => context_module::instance($fid)->id,
        'ai_enabled' => 1, 'timecreated' => time(), 'timemodified' => time(),
    ]);
    $DB->insert_record('studyquestai_optin', (object)['folderid' => $fid, 'userid' => $student->id, 'optin' => 1, 'timecreated' => time()]);


    // Clone the KNN archive and validated bank into an isolated course. The original rows are read-only.
    $source=$DB->get_record('studyquestai_documents',['id'=>204,'courseid'=>2],'*',MUST_EXIST);
    $archive=\local_studyquestai\local\source_support_service::archive($source);
    $pdf=base64_decode($archive['pdf_base64'],true);
    $snap=\local_studyquestai\local\recommendation_service::snapshot(2,469,204);
    $questions=[];
    foreach(A::inventory($snap) as $q){
        if(!in_array($q['unavailable_reason'],[null,'previously_exposed'],true)){continue;}
        $q=array_intersect_key($q,array_flip(['question','options','correct','explanation','difficulty','question_type','learning_objective','chunk_id','pages','quality_score']));
        $questions[]=$q+['topic'=>'KNN','subtopic'=>'KNN Classification and Regression','was_selected'=>false];
    }
    $batch=B::persist_question_batch(['course_id'=>$cid,'folder_id'=>$fid,'filename'=>'KNN fixture.pdf','content_hash'=>hash('sha256',$pdf),'pdf_base64'=>base64_encode($pdf),'questions'=>$questions]);
    $did=(int)$batch['document']['document_id'];$uid=(int)$student->id;$auth=A::auth($cid,$uid);
    $mod=sq10_create_quiz_module($cid,'Fixture diagnostic');
    $map=Q::add_questions_to_quiz($cid,(int)$mod->instance,(int)$mod->coursemodule,(int)context_module::instance($mod->coursemodule)->id,[$batch['questions'][0]]);
    $answer=$DB->get_record('question_answers',['question'=>$map['mappings'][0]['moodle_questionid'],'fraction'=>1],'*',MUST_EXIST);
    $attempt=sq10_run_quiz_attempt($mod,$student,1,[1=>[['choose_answerid'=>(int)$answer->id]]],true,false);
    R::extract_attempt((int)$attempt->id);\core\session\manager::set_user($admin);
    $mastery=\local_studyquestai\local\mastery_service::refresh($cid,$uid,'fixture',true);
    agr_assert($mastery['overall']['observations']>0,'missing fixture mastery evidence');
    $preview=A::preview($auth,$uid,$did,15);$selected=$preview['selection']['selected'];
    agr_assert(count($selected)===15,'Fixture seed must cover 15 slots: '.json_encode($preview['selection']['shortages']));
    $remove=null;$keep=[];
    foreach($selected as $q){
        if($remove===null && $q['question_type']==='numerical'){$remove=$q['target'];continue;}
        $keep[]=$q['qversionid'];
    }
    agr_assert(count($keep)===14,'Expected a numerical slot');
    $keep[]=$DB->get_field('studyquestai_questions','current_versionid',['id'=>$batch['questions'][0]['question_id']],MUST_EXIST);
    [$sql,$args]=$DB->get_in_or_equal($keep,SQL_PARAMS_QM,'unused',false);
    $DB->set_field_select('studyquestai_doc_questions','assoc_status','inactive',"documentid=? AND qversionid $sql",array_merge([$did],$args));
    $preview=A::preview($auth,$uid,$did,15);
    agr_assert(count($preview['selection']['selected'])===14 && array_filter($preview['selection']['shortages'])===[$remove=>1],'14+1 setup: '.json_encode($preview['selection']['shortages']));
    $j=A::request($auth,$uid,$did,15,false);agr_assert(!empty($j['job_id']),'job creation: '.json_encode($j));$id=(int)$j['job_id'];
    if(in_array($scenario,['mismatch','unknown','badledger'],true)){
        $transport=null;
        $transport=static function($data)use(&$transport,$scenario){
            A::$testtransport=null;
            try{$response=A::backend($data);}finally{A::$testtransport=$transport;}
            if($data['stage']==='generate'){
                if($scenario==='unknown'){throw new RuntimeException('Fixture lost reply');}
                if($scenario==='badledger'){$response['provider_request_count']++;}
                else{$response['candidates_requested']=(string)$response['candidates_requested'];}
            }
            return $response;
        };A::$testtransport=$transport;
    }
    if($scenario==='nativefail'){
        \local_studyquestai\local\assessment_service::$adaptive_testhook=static function(){throw new RuntimeException('Fixture publication rollback');};
    }
    A::process($id);
    $row=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$id],'*',MUST_EXIST);
    $p=json_decode($row->payload,true);
    $trace=static function($row,$p){
        echo json_encode(['status'=>$row->status,'message'=>$p['message']??null,'round'=>$p['round'],'charged_candidates'=>$p['candidate_count'],'charged_calls'=>$p['reserved_calls'],'generated'=>count($p['generated_ids']),
            'dispatches'=>$p['dispatches']??[],'rounds'=>$p['supply_rounds']??[],'usage'=>$p['usage'],'overlap'=>$p['final_exposure_overlap']??null]).PHP_EOL;
    };
    $trace($row,$p);
    if(in_array($scenario,['mismatch','unknown','badledger'],true)){
        agr_assert($row->status==='failed' && !$row->assessmentid && !$p['generated_ids'],'invalid/unknown response blocks persistence and publication');
        $entry=end($p['dispatches']);$known=array_sum(array_map('count',$p['usage']));
        agr_assert($entry['status']===($scenario==='unknown'?'outcome_unknown':'reconciliation_failed') && $p['candidate_count']===2,'conservative candidate grant');
        agr_assert($p['reserved_calls']===($scenario==='mismatch'?$known:24),'independent provider reconciliation');
        agr_assert($scenario==='unknown'?$known===0:$known>0,'available attempts retained');
        $html=\local_studyquestai\output\adaptive_dashboard::audit($p);
        agr_assert(str_contains($html,$entry['status']),'teacher diagnostic visible');
    }else{
        if(in_array($scenario,['defer','validationdefer'],true)){
            agr_assert($row->status==='retry_scheduled' && !$row->assessmentid && $p['reserved_calls']===($scenario==='defer'?2:3) && $p['candidate_count']===2,'deferred receipts');
            if($scenario==='validationdefer'){
                $stats=$p['supply_rounds'][0]['per_target'][$remove];
                agr_assert($stats['returned']===1 && $stats['withheld']===1 && $stats['rejected']===0,'returned candidate withheld pending validation');
            }
            // Simulate expiry of provider cooldown and scheduled delay on this isolated job.
            file_put_contents($control,'resume');
            $DB->set_field('studyquestai_adaptive_jobs','nextretry',time()-1,['id'=>$id]);
            A::process($id);
            $row=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$id]);$p=json_decode($row->payload,true);$trace($row,$p);
        }
        if($scenario==='nativefail'){
            agr_assert($row->status==='failed'&&!$row->assessmentid&&count($p['generated_ids'])===1&&!empty($p['usage'][0]),'publication rollback retains receipts and accepted supply');
            $prior=$p['usage'];
            \local_studyquestai\local\assessment_service::$adaptive_testhook=null;
            A::retry($auth,$id);A::process($id);
            $row=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$id]);$p=json_decode($row->payload,true);$trace($row,$p);
            agr_assert($p['usage']===$prior && count($p['generated_ids'])===1,'retry uses persisted candidate without another dispatch');
        }
        if($scenario==='reject'){
            agr_assert($row->status==='insufficient_supply' && !$row->assessmentid && !$p['generated_ids'] && $p['candidate_count']===4,'bounded insufficient supply');
        }else{
            agr_assert($row->status==='ready','expected ready: '.($p['message']??''));
            $a=$DB->get_record('studyquestai_assessments',['id'=>$row->assessmentid]);
            agr_assert((int)$a->bank_reused_count===14 && (int)$a->generated_count===1 && (int)$a->actual_count===15,'exact bank and generation counts');
            agr_assert($DB->count_records('quiz_slots',['quizid'=>$a->quiz_id])===15 && $p['final_exposure_overlap']===0,'15 native slots with zero overlap');
            $actual=array_count_values(array_column($p['selection']['selected'],'target'));
            foreach($p['snapshot']['targets'] as $target){agr_assert(($actual[$target['key']]??0)===$target['allocated_slots'],'frozen composition');}
            A::process($id);
            agr_assert($DB->count_records('studyquestai_assessments',['job_id'=>'adaptive_'.$id])===1,'idempotent native publication');
        }
        agr_assert(array_sum(array_map('count',$p['usage']))===$p['reserved_calls'],'exact actual attempt ledger');
        foreach($p['usage'] as $stage){foreach($stage as $a){
            agr_assert($a['provider']==='groq','Groq-only receipt');
            if($a['status']==='returned'){agr_assert($a['usage']['total_tokens']===130,'fixture SDK receipt');}
        }}
        if($scenario==='oversize'){agr_assert($p['usage'][0][0]['http_status']===413 && $p['usage'][0][0]['reason']==='payload_too_large_413','actual 413 recorded');}
        if($scenario==='tokenlimit'){
            agr_assert($p['usage'][0][0]['http_status']===429 && $p['usage'][0][0]['reason']==='token_rate_capacity_429','rate capacity recorded');
            $first=$p['supply_rounds'][0]['micro_batches'][0];$second=$p['supply_rounds'][1]['micro_batches'][0];
            agr_assert($second['requested']===1 && $second['prompt_bytes']<$first['prompt_bytes'],'smaller generation request across rounds');
        }
        if($scenario==='early'){agr_assert($p['candidate_count']===1 && $p['dispatches'][0]['candidate_grant']===2,'early refund');}
        $audit=\local_studyquestai\output\adaptive_dashboard::audit($p);agr_assert(str_contains($audit,'Candidate grant 2'),'teacher receipt visible');
    }
    echo "PASS $scenario KNN isolated native integration\n";
} catch(Throwable $e){fwrite(STDERR,$e->getMessage().' at '.$e->getTraceAsString().PHP_EOL);throw $e;} finally {
    A::$testtransport = null;
    \core\session\manager::set_user($admin);
    $DB->delete_records('studyquestai_adaptive_jobs', ['courseid' => $cid]);
    $DB->delete_records('studyquestai_source_support', ['courseid' => $cid]);
    sq10_cleanup_course_data($cid);
    delete_course($cid, false);
    foreach ($users as $id) {
        if ($u = $DB->get_record('user', ['id' => $id])) {
            delete_user($u);
        }
    }
}
