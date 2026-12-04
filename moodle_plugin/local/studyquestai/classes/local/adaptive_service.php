<?php
/** Durable bank-first preparation. Moodle alone authorizes, freezes and publishes. */
namespace local_studyquestai\local;
defined('MOODLE_INTERNAL') || die();
final class adaptive_service {
    /** Internal test seam, never set from request data. */
    public static ?\Closure $testtransport=null;
    public const TERMINAL=['ready','failed','insufficient_supply','cancelled'];
    public static function config(int $cid,?array $override=null): array {
        $defaults=['enabled'=>true,'lengths'=>[5,10,15,20],'daily_limit'=>3,'max_retries'=>2,'adaptive_attempts'=>1,
            'selection'=>['quality'=>.4,'difficulty'=>.35,'coverage'=>.25,'redundancy'=>.3],
            'supply'=>['multiplier'=>1.5,'batch_candidates'=>8,'total_candidates'=>24,'rounds'=>2,'provider_calls'=>48,'source_chars'=>24000,'duplicate_chars'=>12000,'max_seconds'=>300]];
        $raw=$override===null?get_config('local_studyquestai','adaptive_course_'.$cid):self::json($override);
        if(!$raw){return $defaults;}$value=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($value)||array_diff_key($value,$defaults)){throw new \InvalidArgumentException('Invalid adaptive configuration');}
        $c=array_replace($defaults,$value);
        foreach(['selection','supply'] as $section){if(!is_array($c[$section])||array_diff_key($c[$section],$defaults[$section])){throw new \InvalidArgumentException('Invalid policy field');}$c[$section]=array_replace($defaults[$section],$c[$section]);}
        if(!is_bool($c['enabled'])||!is_array($c['lengths'])||!$c['lengths']){throw new \InvalidArgumentException('Invalid adaptive policy');}
        foreach($c['lengths'] as $n){if(!is_int($n)||$n<1||$n>100){throw new \InvalidArgumentException('Invalid permitted length');}}
        foreach(['daily_limit'=>20,'max_retries'=>2,'adaptive_attempts'=>3] as $k=>$max){if(!is_int($c[$k])||$c[$k]<1||$c[$k]>$max){throw new \InvalidArgumentException('Invalid adaptive limit');}}
        foreach($c['selection'] as $v){if((!is_int($v)&&!is_float($v))||!is_finite((float)$v)||$v<0||$v>1){throw new \InvalidArgumentException('Invalid selection weight');}}
        if(abs($c['selection']['quality']+$c['selection']['difficulty']+$c['selection']['coverage']-1)>1e-12||$c['selection']['difficulty']<=0){throw new \InvalidArgumentException('Invalid selection weights');}
        foreach(['batch_candidates'=>15,'total_candidates'=>100,'rounds'=>2,'provider_calls'=>100,'source_chars'=>48000,'duplicate_chars'=>24000,'max_seconds'=>300] as $key=>$max){$v=$c['supply'][$key];if(!is_int($v)||$v<1||$v>$max){throw new \InvalidArgumentException('Invalid supply budget');}}
        if((!is_int($c['supply']['multiplier'])&&!is_float($c['supply']['multiplier']))||!is_finite((float)$c['supply']['multiplier'])||$c['supply']['multiplier']<1||$c['supply']['multiplier']>3){throw new \InvalidArgumentException('Invalid candidate multiplier');}
        return $c;
    }
    public static function auth(int $cid,int $uid): \stdClass {return (object)['userid'=>$uid,'coursecontext'=>\context_course::instance($cid)];}
    public static function lock(string $key): \core\lock\lock {
        $lock=\core\lock\lock_config::get_lock_factory('local_studyquestai')->get_lock($key,5);
        if(!$lock){throw new \RuntimeException('Preparation is busy; retry shortly',409);}return $lock;
    }
    public static function json($value): string {return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    public static function backend(array $data): array {
        if(self::$testtransport!==null){return (self::$testtransport)($data);}
        global $CFG;require_once($CFG->libdir.'/filelib.php');require_once($CFG->dirroot.'/local/studyquestai/lib.php');
        $base=defined('STUDYQUESTAI_FLASK_URL')?STUDYQUESTAI_FLASK_URL:'http://127.0.0.1:5001';
        // Trusted configured local backend, using the same transport as the investigation queue.
        $curl=curl_init(rtrim($base,'/').'/assessments/adaptive/prepare');
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>self::json($data),CURLOPT_HTTPHEADER=>investigation_queue_service::build_backend_headers(),CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>360,CURLOPT_CONNECTTIMEOUT=>10]);
        $raw=curl_exec($curl);$code=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);$err=curl_errno($curl);curl_close($curl);
        $result=is_string($raw)?json_decode($raw,true):null;
        if($err || $code!==200 || ($result['status']??'')!=='ok'){throw new \RuntimeException('Backend preparation unavailable; accepted bank questions are preserved');}
        return $result['result'];
    }
    /** Stricter construction eligibility supplements (never replaces) Step 11 exposure decisions. */
    public static function inventory(array $snapshot): array {
        global $DB;$out=[];
        foreach($snapshot['candidates'] as $q){
            $v=$DB->get_record('studyquestai_qversions',['id'=>$q['qversionid']],'*',MUST_EXIST);
            $options=json_decode($v->options_json,true);$pages=json_decode($v->source_pages_json??'[]',true);
            $valid=is_array($options)&&count($options)===4&&count(array_unique(array_map('trim',$options)))===4&&$v->correct_index>=0&&$v->correct_index<4&&trim($v->explanation)!==''&&($v->chunk_id!==null&&$v->chunk_id!==''||$pages);
            if(!$valid&&$q['unavailable_reason']===null){$q['unavailable_reason']='missing_content_or_provenance';}
            $q+=['question'=>$v->question_text,'options'=>$options,'correct'=>(int)$v->correct_index,'explanation'=>$v->explanation,
                'topic'=>$v->topic_label,'subtopic'=>$v->subtopic_label,'question_type'=>$v->question_type,'learning_objective'=>$v->learning_objective,
                'quality_score'=>$v->quality_score===null?null:(float)$v->quality_score,'chunk_id'=>$v->chunk_id,'pages'=>$pages?:[]];
            $out[]=$q;
        }return $out;
    }
    /** Reserve all assigned stems: student assessment-list access may precede a native attempt. */
    public static function exposure_history(int $cid, int $uid, array $snapshot): array {
        global $DB;
        $ids = array_column($snapshot['mastery_input']['exposures'], 'questionid');
        $assignments = $DB->get_records_sql('SELECT aq.id,aq.questionid FROM {studyquestai_assessment_questions} aq
            JOIN {studyquestai_assessments} a ON a.id=aq.assessmentid WHERE a.courseid=? AND a.userid=?', [$cid,$uid]);
        $ids = array_unique(array_filter(array_merge($ids, array_column($assignments,'questionid'))));
        $root = mastery_engine::identity_resolver($snapshot['mastery_input']['lineage']);
        $seen = [];
        foreach ($ids as $id) { $seen[$root((int)$id)] = true; }
        $history = [];
        foreach ($DB->get_records_sql('SELECT v.id,v.questionid,v.question_text FROM {studyquestai_qversions} v
            JOIN {studyquestai_questions} q ON q.id=v.questionid WHERE q.courseid=? ORDER BY v.id', [$cid]) as $v) {
            if (isset($seen[$root((int)$v->questionid)])) {
                $history[] = ['question'=>$v->question_text,'identity'=>$root((int)$v->questionid)];
            }
        }
        // Native rendered stems also cover unmapped questions and historical native edits.
        foreach ($DB->get_records_sql('SELECT qa.id,qa.questionsummary FROM {question_attempts} qa
            JOIN {quiz_attempts} a ON a.uniqueid=qa.questionusageid JOIN {quiz} z ON z.id=a.quiz
            WHERE z.course=? AND a.userid=? ORDER BY qa.id', [$cid,$uid]) as $qa) {
            if (trim((string)$qa->questionsummary)!=='') { $history[]=['question'=>$qa->questionsummary]; }
        }
        return $history;
    }
    public static function duplicate_bank(array $snapshot,array $inventory): array {
        global $DB;
        $areas=array_values(array_unique(array_column($snapshot['targets'],'learning_area_id')));
        $seen=array_values(array_unique(array_filter(array_column($snapshot['mastery_input']['exposures'],'questionid'))));
        $conditions=[];$params=[(int)$snapshot['document']['courseid']];
        if($areas){[$in,$values]=$DB->get_in_or_equal($areas);$conditions[]='COALESCE(NULLIF(q.subtopicid,0),q.topicid) '.$in;$params=array_merge($params,$values);}
        if($seen){[$in,$values]=$DB->get_in_or_equal($seen);$conditions[]='q.id '.$in;$params=array_merge($params,$values);}
        if(!$conditions){return $inventory;}
        $existing=array_fill_keys(array_column($inventory,'qversionid'),true);
        foreach($DB->get_records_sql('SELECT v.* FROM {studyquestai_qversions} v JOIN {studyquestai_questions} q ON q.id=v.questionid WHERE q.courseid=? AND ('.implode(' OR ',$conditions).') ORDER BY v.id',$params) as $v){
            if(isset($existing[$v->id])){continue;}
            $inventory[]=['question'=>$v->question_text,'options'=>json_decode($v->options_json,true),'correct'=>(int)$v->correct_index,'question_type'=>$v->question_type,'learning_objective'=>$v->learning_objective];
        }return $inventory;
    }
    public static function decorate(array $plan): array {
        global $DB;
        foreach($plan['targets'] as &$t){$parent=$DB->get_record('studyquestai_topics',['id'=>$t['parent_topicid']]);$t['topic_name']=$parent?$parent->canonical_name:$t['learning_area_name'];}unset($t);return $plan;
    }
    public static function preview(\stdClass $auth,int $uid,int $did,int $n): array {
        $cid=(int)$auth->coursecontext->instanceid;recommendation_service::authorize($auth,$uid,$did);$cfg=self::config($cid);
        if(!in_array($n,$cfg['lengths'],true)){throw new \InvalidArgumentException('Length not permitted by course policy',400);}
        $plan=self::decorate(recommendation_service::preview($cid,$uid,$did,$n));$snap=recommendation_service::snapshot($cid,$uid,$did);
        $selection=self::backend(['stage'=>'select','plan'=>$plan,'exposure_history'=>self::exposure_history($cid,$uid,$snap),'candidates'=>self::inventory($snap),'selection_policy'=>$cfg['selection']]);
        $maxseq=(int)$GLOBALS['DB']->get_field_sql('SELECT MAX(sequence_num) FROM {studyquestai_assessments} WHERE courseid=? AND userid=? AND documentid=?',[$cid,$uid,$did]);
        return ['plan'=>$plan,'selection'=>$selection,'proposed_sequence'=>max(2,$maxseq+1),'candidate_budget'=>$cfg['supply'],'assessment_type'=>'adaptive'];
    }
    public static function request(\stdClass $auth,int $uid,int $did,int $n,bool $dispatch=true): array {
        global $DB;$cid=(int)$auth->coursecontext->instanceid;$doc=recommendation_service::authorize($auth,$uid,$did);
        if($uid!==$auth->userid && !has_capability('local/studyquestai:managequestionbank',$auth->coursecontext,$auth->userid)){throw new \RuntimeException('Forbidden: managing another student requires teacher permission',403);}
        $cfg=self::config($cid);if(!$cfg['enabled']||!in_array($n,$cfg['lengths'],true)){throw new \InvalidArgumentException('Adaptive assessments or this length are not permitted',400);}
        $lock=self::lock("adaptive_scope_{$cid}_{$uid}");
        try{
            $jobs=$DB->get_records('studyquestai_adaptive_jobs',['courseid'=>$cid,'userid'=>$uid,'documentid'=>$did],'id DESC');
            foreach($jobs as $j){if(!in_array($j->status,self::TERMINAL,true)){return self::status($auth,(int)$j->id);}}
            $plan=self::decorate(recommendation_service::preview($cid,$uid,$did,$n));
            if(in_array($plan['workflow']['status'],['resume_assessment','start_assigned_assessment'],true)){return ['status'=>'blocked','workflow'=>$plan['workflow']];}
            $m=mastery_service::refresh($cid,$uid,'adaptive_request',true);
            if(!$m['overall']['observations']){return ['status'=>'initial_diagnostic_required','workflow'=>$plan['workflow']];}
            $intent=hash('sha256',self::json(['adaptive_generation_v2',$cid,$uid,$did,$n,$plan['mastery_fingerprint'],$plan['fingerprints']['exposure_assignment'],$plan['fingerprints']['configuration'],$plan['fingerprints']['scope'],$cfg]));
            foreach($jobs as $j){if($j->intentkey===$intent){return self::status($auth,(int)$j->id);}}
            if($DB->count_records_select('studyquestai_adaptive_jobs','courseid=? AND userid=? AND timecreated>?',[$cid,$uid,time()-86400]) >= $cfg['daily_limit']){throw new \RuntimeException('Daily adaptive request limit reached',429);}
            $payload=['original_preview'=>$plan,'configuration'=>$cfg,'round'=>0,'reserved_calls'=>0,'candidate_count'=>0,'generated_ids'=>[],'usage'=>[],'audit'=>[]];
            $id=$DB->insert_record('studyquestai_adaptive_jobs',(object)['courseid'=>$cid,'userid'=>$uid,'documentid'=>$did,'doc_version'=>$doc->doc_version,'intentkey'=>$intent,'status'=>'queued','requested_questions'=>$n,'payload'=>self::json($payload),'timecreated'=>time(),'timemodified'=>time()]);
        }finally{$lock->release();}
        if($dispatch){self::dispatch($cid);}return self::status($auth,$id);
    }
    public static function status(\stdClass $auth,int $id): array {
        global $DB;$j=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$id,'courseid'=>$auth->coursecontext->instanceid],'*',MUST_EXIST);
        recommendation_service::authorize($auth,(int)$j->userid,(int)$j->documentid);
        // Without persistent cron, resume due retry_scheduled jobs automatically on web status checks.
        if($j->status==='retry_scheduled' && (int)$j->nextretry<=time() && (int)$j->leaseuntil<=time()
            && (!defined('CLI_SCRIPT') || !CLI_SCRIPT) && (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) && self::$testtransport===null){
            self::dispatch((int)$j->courseid);
        }
        $p=json_decode($j->payload,true,512,JSON_THROW_ON_ERROR);
        $res=['job_id'=>(int)$j->id,'status'=>$j->status,'assessment_id'=>(int)$j->assessmentid,'requested_questions'=>(int)$j->requested_questions,'updated_at'=>(int)$j->timemodified,'message'=>$p['message']??'',
            'remaining_shortfall'=>$p['selection']['total_missing']??null,'provider_request_count'=>array_sum(array_map(static fn($x)=>count($x),$p['usage']??[]))];
        if($j->status==='retry_scheduled'){$res['next_retry_at']=(int)$j->nextretry;$res['retry_after_seconds']=max(0,(int)$j->nextretry-time());}
        if($j->assessmentid){$a=$DB->get_record('studyquestai_assessments',['id'=>$j->assessmentid]);if($a&&$a->quiz_cmid){$res['assessment_url']=(new \moodle_url('/mod/quiz/view.php',['id'=>$a->quiz_cmid]))->out(false);$res['sequence']=(int)$a->sequence_num;$res['actual_questions']=(int)$a->actual_count;}}
        if(has_capability('local/studyquestai:viewanswers',$auth->coursecontext,$auth->userid)){$res['details']=$p;}
        return $res;
    }
    public static function retry(\stdClass $auth,int $id): array {
        global $DB;self::status($auth,$id);$lock=self::lock('adaptive_job_'.$id);
        try{$j=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$id],'*',MUST_EXIST);$p=json_decode($j->payload,true);
            if((int)$j->userid!==$auth->userid && !has_capability('local/studyquestai:managequestionbank',$auth->coursecontext,$auth->userid)){throw new \RuntimeException('Forbidden: teacher management permission required',403);}
            $can_retry=in_array($j->status,['failed','insufficient_supply'],true)||($j->status==='retry_scheduled'&&(int)$j->nextretry<=time());
            if(!$can_retry||(int)$j->attempts>$p['configuration']['max_retries']){throw new \RuntimeException('Retry not permitted',409);}
            $j->status='queued';$j->leaseowner='';$j->leaseuntil=0;$j->nextretry=0;$DB->update_record('studyquestai_adaptive_jobs',$j);
        }finally{$lock->release();}self::dispatch((int)$j->courseid);return self::status($auth,$id);
    }
    public static function checkpoint(\stdClass $job,array $p,string $status,array $opts=[]): void {
        global $DB;$lock=self::lock('adaptive_job_'.$job->id);
        try{
            $current=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$job->id]);
            if(!$current||$current->leaseowner!==$job->leaseowner||$current->leaseuntil<time()){throw new \RuntimeException('Worker lease lost');}
            $job->payload=self::json($p);$job->status=$status;$job->timemodified=time();
            $job->leaseuntil=!empty($opts['clear_lease'])?0:time()+480;
            if(!empty($opts['clear_lease'])){$job->leaseowner='';}
            if(isset($opts['nextretry'])){$job->nextretry=(int)$opts['nextretry'];}
            if(!empty($opts['restore_attempt'])){$job->attempts=max(0,(int)$job->attempts-1);}
            $DB->update_record('studyquestai_adaptive_jobs',$job);
        }finally{$lock->release();}
    }

    public static function dispatch(int $cid): void {
        global $CFG;$task=new \local_studyquestai\task\prepare_adaptive();$task->set_custom_data((object)['courseid'=>$cid]);\core\task\manager::queue_adhoc_task($task,true);
        if((!defined('CLI_SCRIPT') || !CLI_SCRIPT) && (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) && function_exists('exec')){
            foreach([$CFG->pathtophp??'', '/opt/homebrew/opt/php@8.3/bin/php','/usr/bin/php'] as $php){if($php&&is_executable($php)){@exec('nohup '.escapeshellarg($php).' '.escapeshellarg($CFG->dirroot.'/local/studyquestai/cli/prepare_adaptive.php').' --courseid='.(int)$cid.' >/dev/null 2>&1 &');break;}}
        }
    }
    /** Recoverable bounded worker. External requests never run in a DB transaction or held lock. */
    public static function process(int $id): void {
        global $DB;$lock=self::lock('adaptive_job_'.$id);
        try{
            $j=$DB->get_record('studyquestai_adaptive_jobs',['id'=>$id],'*',MUST_EXIST);
            if(in_array($j->status,self::TERMINAL,true)||$j->leaseuntil>time()||$j->nextretry>time()){return;}
            $p=json_decode($j->payload,true,512,JSON_THROW_ON_ERROR);
            if($j->attempts>=$p['configuration']['max_retries']+1){$j->status='failed';$DB->update_record('studyquestai_adaptive_jobs',$j);return;}
            $j->leaseowner=bin2hex(random_bytes(20));$j->leaseuntil=time()+480;$j->attempts++;$DB->update_record('studyquestai_adaptive_jobs',$j);
            $workerowner=$j->leaseowner;
        }finally{$lock->release();}
        try{
            $cid=(int)$j->courseid;$uid=(int)$j->userid;$did=(int)$j->documentid;$auth=self::auth($cid,$uid);
            $doc=recommendation_service::authorize($auth,$uid,$did);$cfg=self::config($cid);
            if(!$cfg['enabled']||$cfg!==$p['configuration']||(int)$doc->doc_version!==(int)$j->doc_version){throw new \RuntimeException('Course policy or source changed; request a current plan');}
            if(!self::document_lease($j)){
                $j->attempts--;self::checkpoint($j,$p,'retry_scheduled');$j->nextretry=time()+30;$j->leaseuntil=0;$DB->update_record('studyquestai_adaptive_jobs',$j);return;
            }
            $archive=source_support_service::archive($doc);
            $current=self::decorate(recommendation_service::preview($cid,$uid,$did,(int)$j->requested_questions));
            if(in_array($current['workflow']['status'],['resume_assessment','start_assigned_assessment'],true)){
                // A previous finalization may already have committed before this worker returned.
                if($j->assessmentid && $current['workflow']['assessment_id']==$j->assessmentid){self::checkpoint($j,$p,'ready');return;}
                throw new \RuntimeException('Complete the existing compatible assessment before requesting another');
            }
            if(!isset($p['snapshot'])){
                $unresolved=array_values(array_filter($current['targets'],static fn($t)=>$t['support_status']==='requires_source_verification' && !in_array($t['source_verification']['status']??'', ['insufficient_source_support','uncertain'],true)));
                if($unresolved){
                    self::checkpoint($j,$p,'verifying_source');
                    $result=self::external($j,$p,$archive+['stage'=>'verify','targets'=>$unresolved],true);
                    $bykey=[];foreach($unresolved as $t){$bykey[$t['key']]=$t;}
                    foreach($result['suitability'] as $r){if(isset($bykey[$r['target_id']])){source_support_service::save((array)$doc,$bykey[$r['target_id']],$r);}}
                    $current=self::decorate(recommendation_service::preview($cid,$uid,$did,(int)$j->requested_questions));
                }
                if(!$current['workflow']['actionable']||$current['total_allocated']!==(int)$j->requested_questions){throw new \RuntimeException('Source support cannot satisfy the requested composition');}
                $current['mastery_revision']=(int)$DB->get_field('studyquestai_mastery_state','revision',['courseid'=>$cid,'userid'=>$uid]);$p['snapshot']=$current;$p['snapshot_created_at']=time();$p['source_hash']=$doc->contenthash;
                self::checkpoint($j,$p,'planning');
            }
            if(!empty($p['accepted_checkpoint'])){self::persist($j,$p,$doc);unset($p['accepted_checkpoint']);self::checkpoint($j,$p,'selecting_bank_questions');}
            for(;;){
                $now=recommendation_service::preview($cid,$uid,$did,(int)$j->requested_questions);
                self::check_fresh($p['snapshot'],$now,$j->assessmentid);
                $snapshot=recommendation_service::snapshot($cid,$uid,$did);$inventory=self::inventory($snapshot);
                $history=self::exposure_history($cid,$uid,$snapshot);
                $p['freshness_digest']=hash('sha256',self::json([$history,$inventory]));
                foreach($inventory as &$candidate){$candidate['generated_for_job']=in_array($candidate['questionid'],$p['generated_ids'],true);}unset($candidate);
                self::checkpoint($j,$p,'selecting_bank_questions');
                $p['selection']=self::backend(['stage'=>'select','plan'=>$p['snapshot'],'exposure_history'=>$history,'candidates'=>$inventory,'selection_policy'=>$cfg['selection']]);
                if(($p['selection']['freshness_policy']??null)!=='adaptive_novelty_v2'){
                    throw new \RuntimeException('Backend freshness verification unavailable');
                }
                foreach($p['selection']['selected'] as &$selection){unset($selection['question'],$selection['options'],$selection['correct'],$selection['explanation']);}unset($selection);
                self::checkpoint($j,$p,'selecting_bank_questions');
                if(!$p['selection']['total_missing']){
                    $p['pending_candidates']=[];unset($p['pending_deferral']);
                    self::publish($j,$p);return;
                }
                if(isset($p['pending_deferral'])){
                    $deferred=$p['pending_deferral'];unset($p['pending_deferral']);
                    if(!empty($deferred['daily_quota_exhausted'])){
                        throw new \RuntimeException('Groq daily quota exhausted; accepted progress and pending candidates preserved.');
                    }
                    $deferrals=(int)($p['rate_limit_deferrals']??0)+1;$p['rate_limit_deferrals']=$deferrals;
                    if(empty($deferred['resuming_pending']) && (int)$deferred['requested']===0 && $p['round']>0){$p['round']--;}
                    $can_resume_pending=!empty($p['pending_candidates']);
                    $can_generate_more=($p['round']<$cfg['supply']['rounds']||(empty($deferred['resuming_pending'])&&(int)$deferred['requested']===0))
                        &&($p['candidate_count']<$cfg['supply']['total_candidates']);
                    $has_calls=$p['reserved_calls']<$cfg['supply']['provider_calls'];
                    $has_exec_time=((float)($p['external_seconds_used']??0.0))<(float)$cfg['supply']['max_seconds'];
                    if($deferrals<=6 && $has_calls && $has_exec_time && ($can_resume_pending || $can_generate_more)){
                        $delay=max(0,$deferred['resume_at']-time());
                        $p['message']=$can_resume_pending
                            ? "Groq rate-limit cooldown active. Scheduled to resume pending validation in {$delay}s with progress preserved."
                            : "Groq rate-limit cooldown active. Scheduled to resume in {$delay}s with accepted candidates preserved.";
                        self::checkpoint($j,$p,'retry_scheduled',['nextretry'=>time()+$delay,'clear_lease'=>true,'restore_attempt'=>true]);
                        $task=new \local_studyquestai\task\prepare_adaptive();$task->set_custom_data((object)['courseid'=>$cid]);$task->set_next_run_time((int)$j->nextretry);\core\task\manager::queue_adhoc_task($task,true);
                        return;
                    }
                    if(!$has_calls){throw new \RuntimeException('Provider call budget exhausted during rate-limit recovery; retry requires available budget.');}
                    if(!$has_exec_time){throw new \RuntimeException('Adaptive execution time budget exhausted during rate-limit recovery.');}
                    throw new \RuntimeException('Groq rate-limit deferral limit or budget exhausted; retry later to continue with preserved progress.');
                }
                $pending=array_values(array_filter($p['pending_candidates']??[],static function($c)use($p){
                    return is_array($c) && !empty($c['target_id']) && (int)($p['selection']['shortages'][$c['target_id']]??0)>0;
                }));
                if(count($pending)!==count($p['pending_candidates']??[])){$p['pending_candidates']=$pending;}
                $resumingpending=!empty($pending);
                if(!$resumingpending && !empty($p['eligible_models_exhausted'])){
                    $p['message']='Insufficient validated supply after the last eligible generation model. No quiz was published.';
                    self::checkpoint($j,$p,'insufficient_supply');return;
                }
                if(((float)($p['external_seconds_used']??0.0))>=(float)$cfg['supply']['max_seconds']){
                    $p['message']='Adaptive execution time budget exhausted. No incomplete quiz was published.';
                    self::checkpoint($j,$p,'insufficient_supply');return;
                }
                if($p['reserved_calls']>=$cfg['supply']['provider_calls']){
                    $p['message']='Provider call budget exhausted before completing adaptive preparation. No incomplete quiz was published.';
                    self::checkpoint($j,$p,'insufficient_supply');return;
                }
                if(!$resumingpending && ($p['round']>=$cfg['supply']['rounds']||$p['candidate_count']>=$cfg['supply']['total_candidates'])){
                    $p['message']='Insufficient validated supply within the configured budget. No incomplete quiz was published.';self::checkpoint($j,$p,'insufficient_supply');return;
                }
                if(!$resumingpending){$p['round']++;self::checkpoint($j,$p,'generating');}
                else{self::checkpoint($j,$p,'validating');}
                $bank=self::duplicate_bank($snapshot,$inventory);
                $examples=[];
                // Interleave both sources before the prompt builder applies its character cap.
                for($i=0;$i<max(count($bank),count($history));$i++){
                    if(isset($bank[$i])){$examples[]=$bank[$i];}
                    if(isset($history[$i])){$examples[]=$history[$i];}
                }
                $result=self::external(
                    $j,
                    $p,
                    $archive+[
                        'stage'=>'generate',
                        'plan'=>$p['snapshot'],
                        'selection'=>$p['selection'],
                        'history'=>$p['supply_rounds']??[],
                        'bank'=>$examples,
                        'remaining_candidates'=>$resumingpending?0:($cfg['supply']['total_candidates']-$p['candidate_count']),
                        'pending_candidates'=>$resumingpending?$pending:[],
                    ],
                    false
                );
                if(!empty($result['accepted'])){
                    self::persist($j,$p,$doc);unset($p['accepted_checkpoint']);self::checkpoint($j,$p,'selecting_bank_questions');
                }
                if(!empty($result['technical_failure'])){
                    throw new \RuntimeException('Generation stopped after provider failure or budget exhaustion. See provider attempt audit.');
                }
                if($resumingpending && empty($result['accepted']) && empty($result['rate_limited_deferred'])
                    && !empty($p['pending_candidates']) && self::json($p['pending_candidates'])===self::json($pending)){
                    $p['pending_candidates']=[];
                    self::checkpoint($j,$p,'validating');
                }
            }
        }catch(\Throwable $e){
            $j->assessmentid=(int)$DB->get_field('studyquestai_adaptive_jobs','assessmentid',['id'=>$j->id]);
            if(!$j->assessmentid){unset($p['publication'],$p['final_exposure_overlap']);}
            $p['message']='Preparation stopped safely. Review the current plan and retry if permitted.';
            $p['failure_category']=get_class($e);
            if(get_class($e)===\RuntimeException::class || $e instanceof \InvalidArgumentException){$p['message']='Preparation stopped safely: '.$e->getMessage();}
            // Only application-owned sanitized errors are stored. Raw provider errors never cross backend boundary.
            try{self::checkpoint($j,$p,'failed');}catch(\Throwable $ignored){}
        }finally{self::release_document_lease($j,$workerowner??null);}
    }
    private static function document_lease(\stdClass $j): bool {
        global $DB;$key=hash('sha256','adaptive_document_coordination_'.$j->courseid.'_'.$j->documentid);
        $lock=self::lock($key);
        try{$row=$DB->get_record('studyquestai_source_support',['cachekey'=>$key]);
            if($row && $row->leaseuntil>time() && $row->leaseowner!==$j->leaseowner){return false;}
            $row=$row?: (object)['courseid'=>$j->courseid,'documentid'=>$j->documentid,'cachekey'=>$key,'targetkey'=>'coordination','status'=>'coordination','payload'=>'{}','timecreated'=>time()];
            $row->leaseowner=$j->leaseowner;$row->leaseuntil=time()+480;$row->timemodified=time();
            if(!empty($row->id)){$DB->update_record('studyquestai_source_support',$row);}else{$DB->insert_record('studyquestai_source_support',$row);}return true;
        }finally{$lock->release();}
    }
    private static function release_document_lease(\stdClass $j,?string $owner=null): void {
        global $DB;
        $targetowner=$owner!==null?$owner:$j->leaseowner;
        if($targetowner===''){return;}
        $DB->set_field('studyquestai_source_support','leaseuntil',0,['courseid'=>$j->courseid,'documentid'=>$j->documentid,'targetkey'=>'coordination','leaseowner'=>$targetowner]);
    }
    private static function external(\stdClass $j,array &$p,array $data,bool $verification): array {
        $limit=$p['configuration']['supply']['provider_calls'];$left=$limit-$p['reserved_calls'];
        $allowance=min($left,$verification?6:24);
        if($allowance<1){throw new \RuntimeException('Provider budget exhausted');}
        $policy=$p['configuration']['supply'];
        $used=(float)($p['external_seconds_used']??0.0);
        if(!isset($p['external_seconds_used']) && isset($p['external_seconds_remaining'])){
            $used=max(0.0,(float)$policy['max_seconds']-(float)$p['external_seconds_remaining']);
        }
        $remaining=(int)floor((float)$policy['max_seconds']-$used);
        if($remaining<1){throw new \RuntimeException('Adaptive provider execution time budget exhausted');}
        $policy['max_seconds']=min((int)$policy['max_seconds'],$remaining);
        $pendinginputcount=is_array($data['pending_candidates']??null)?count($data['pending_candidates']):0;
        $allowgen=!$verification && ((int)($data['remaining_candidates']??0)>0);
        $reserved=0;
        // Reserve before dispatch; an unknown outcome consumes the allowance conservatively.
        if(!$verification){
            if($allowgen){
                $requested=0;foreach($data['selection']['shortages'] as $missing){$requested+=(int)ceil($p['configuration']['supply']['multiplier']*$missing);}
                $reserved=min($requested,$p['configuration']['supply']['batch_candidates'],$data['remaining_candidates']);$p['candidate_count']+=$reserved;
            }
            $data['remaining_candidates']=$reserved;
        }
        $index=count($p['dispatches']??[]);
        $p['dispatches'][]=['stage'=>$data['stage'],'round'=>$p['round'],'candidate_grant'=>$reserved,
            'pending_input'=>$pendinginputcount,'provider_grant'=>$allowance,'status'=>'outcome_unknown'];
        $p['reserved_calls']+=$allowance;self::checkpoint($j,$p,$verification?'verifying_source':($pendinginputcount>0&&!$allowgen?'validating':'generating'));
        if(!self::document_lease($j)){throw new \RuntimeException('Document preparation lease lost');}
        $dispatchstart=microtime(true);
        try{
            $result=self::backend($data+['call_allowance'=>$allowance,'supply_policy'=>$policy]);
        }finally{
            $p['external_seconds_used']=round($used+max(0.0,microtime(true)-$dispatchstart),3);
            $p['external_seconds_remaining']=max(0,(int)floor((float)$p['configuration']['supply']['max_seconds']-$p['external_seconds_used']));
        }
        $entry=&$p['dispatches'][$index];
        $calls=$result['provider_request_count']??null;
        $attempts=$result['provider_attempts']??null;
        $requested=$result['candidates_requested']??null;
        $entry['reported_calls']=is_int($calls)?$calls:null;
        $entry['reported_candidates']=is_int($requested)||(is_string($requested)&&preg_match('/^-?[0-9]{1,9}$/D',$requested))?$requested:null;
        $entry['candidate_field_type']=gettype($requested);
        $list=is_array($attempts)&&array_is_list($attempts);
        $known=[];
        foreach($list?$attempts:[] as $attempt){
            if(is_array($attempt)&&is_string($attempt['provider']??null)&&is_string($attempt['model']??null)&&
                    in_array($attempt['status']??null,['started','returned','failed'],true)){$known[]=$attempt;}
        }
        if($list){$p['usage'][]=$known;}
        $entry['ledger_entries']=$list?count($attempts):null;
        $providerok=$list && count($known)===count($attempts) && is_int($calls) && $calls===count($known) && $calls<=$allowance;
        if($providerok){$p['reserved_calls']-=$allowance-$calls;}
        $error=$providerok?null:'Invalid provider accounting';
        if($verification && !is_array($result['suitability']??null)){$error='Source verification outcome unavailable';}
        if(!$verification){
            $candidateerror=self::candidate_accounting_error($result,$reserved,$pendinginputcount);
            $error=$error??$candidateerror;
            if($error===null){$p['candidate_count']-=$reserved-$requested;}
        }
        if($error!==null){
            $entry['status']='reconciliation_failed';
            $entry['diagnostic']=$error;
            $entry['accepted_reported']=is_array($result['accepted']??null)?count($result['accepted']):null;
            $entry['outcomes']=array_intersect_key($result,array_flip(['candidates_returned','per_target','micro_batches','audit','technical_failure','stage_error']));
            self::checkpoint($j,$p,'validating');
            throw new \RuntimeException($error);
        }
        $entry['status']='reconciled';
        if(!$verification){
            $p['audit'][]=$result['audit'];
            $p['eligible_models_exhausted']=!empty($result['eligible_models_exhausted']);
            if(array_key_exists('pending_candidates',$result) && is_array($result['pending_candidates'])){
                $p['pending_candidates']=array_values($result['pending_candidates']);
            }elseif($pendinginputcount>0){
                $p['pending_candidates']=[];
            }
            $p['supply_rounds'][]=[
                'round'=>$p['round'],
                'stage_mode'=>($pendinginputcount>0&&!$allowgen)?'validation_recovery':'generation',
                'pending_input'=>$pendinginputcount,
                'pending_summary'=>$result['pending_summary']??null,
                'requested'=>$result['candidates_requested'],
                'returned'=>$result['candidates_returned'],
                'accepted'=>count($result['accepted']??[]),
                'accepted_pending_count'=>(int)($result['accepted_pending_count']??0),
                'returns_complete'=>$result['returns_complete']??null,
                'unattributed_returned'=>$result['unattributed_returned']??null,
                'per_target'=>$result['per_target']??[],
                'micro_batches'=>$result['micro_batches']??[],
                'quality_failed_models'=>$result['quality_failed_models']??[],
                'quality_signal'=>$result['quality_signal']??null,
                'fallback_reason'=>$result['fallback_reason']??null,
                'unfulfilled'=>$result['unfulfilled']??[],
                'provider'=>$result['provider']??null,
                'model'=>$result['model']??null,
                'rate_limited_deferred'=>!empty($result['rate_limited_deferred']),
            ];
            $p['accepted_checkpoint']=$result['accepted'];
            if(!empty($result['rate_limited_deferred'])){
                $p['pending_deferral']=[
                    'requested'=>$requested,
                    'resuming_pending'=>$pendinginputcount>0&&!$allowgen,
                    'daily_quota_exhausted'=>!empty($result['daily_quota_exhausted']),
                    'resume_at'=>time()+max(5,(int)($result['retry_after_seconds']??30)),
                ];
            }
        }
        // Commit receipts, refunds and accepted supply together before persistence or publication.
        self::checkpoint($j,$p,$verification?'verifying_source':'validating');
        if(!self::document_lease($j)){throw new \RuntimeException('Document preparation lease lost');}
        return $result;
    }
    private static function candidate_accounting_error(array $result,int $grant,int $pendinginputcount=0): ?string {
        $count=$result['candidates_requested']??null;
        $accepted=$result['accepted']??null;
        $returned=$result['candidates_returned']??null;
        if(!is_int($count)||$count<0||$count>$grant){return 'Candidate accounting mismatch: requested count outside grant or invalid type';}
        if(!array_key_exists('candidates_returned',$result)||!is_array($accepted)||!array_is_list($accepted)||
                !is_array($result['audit']??null)){
            return 'Candidate accounting mismatch: invalid candidate outcomes';
        }
        $pendingacc=$result['accepted_pending_count']??0;
        if(!is_int($pendingacc)||$pendingacc<0||$pendingacc>$pendinginputcount||$pendingacc>count($accepted)){
            return 'Candidate accounting mismatch: invalid pending acceptance count';
        }
        $pendingsum=$result['pending_summary']??null;
        if($pendingsum!==null){
            if(!is_array($pendingsum)
                || ($pendingsum['input']??null)!==$pendinginputcount
                || ($pendingsum['accepted']??null)!==$pendingacc
                || !is_int($pendingsum['rejected']??null) || $pendingsum['rejected']<0
                || !is_int($pendingsum['withheld']??null) || $pendingsum['withheld']<0
                || !is_int($pendingsum['skipped']??null) || $pendingsum['skipped']<0
                || ($pendingsum['accepted']+$pendingsum['rejected']+$pendingsum['withheld']+$pendingsum['skipped'])!==$pendinginputcount){
                return 'Candidate accounting mismatch: invalid pending recovery breakdown';
            }
        }
        if(array_key_exists('pending_candidates',$result)){
            $rem=$result['pending_candidates'];
            if(!is_array($rem)||!array_is_list($rem)){return 'Candidate accounting mismatch: invalid pending_candidates list';}
        }
        $newaccepted=array_slice($accepted,$pendingacc);
        $newacceptedcount=count($newaccepted);
        if($newacceptedcount>$count||($returned!==null&&(!is_int($returned)||$returned<$newacceptedcount))||
                ($returned===null&&$newacceptedcount>0)){
            return 'Candidate accounting mismatch: invalid candidate outcomes';
        }
        // Summary-only responses from older workers use the same strict grant and outcome checks.
        if(!isset($result['micro_batches'])&&!isset($result['per_target'])){return null;}
        $targets=$result['per_target']??[];$batches=$result['micro_batches']??[];
        if(!is_array($targets)||!is_array($batches)){return 'Candidate accounting mismatch: invalid breakdown';}
        foreach([$targets,$batches] as $rows){
            $asked=0;$kept=0;
            foreach($rows as $row){
                if(!is_array($row)||!is_int($row['requested']??null)||$row['requested']<0||
                        !is_int($row['accepted']??null)||$row['accepted']<0||$row['accepted']>$row['requested']){return 'Candidate accounting mismatch: invalid breakdown count';}
                $asked+=$row['requested'];$kept+=$row['accepted'];
            }
            if($asked!==$count||$kept!==$newacceptedcount){return 'Candidate accounting mismatch: breakdown totals disagree';}
        }
        $known=0;
        foreach($batches as $row){
            if(!array_key_exists('returned',$row)||($row['returned']!==null&&(!is_int($row['returned'])||$row['returned']<$row['accepted']))){
                return 'Candidate accounting mismatch: invalid micro-batch returns';
            }
            $known+=$row['returned']??0;
        }
        if($known!==($returned??0)){return 'Candidate accounting mismatch: returned total disagrees';}
        $known=0;
        $acceptedtargets=array_count_values(array_column($newaccepted,'target_id'));
        foreach($targets as $target=>$row){
            if(($acceptedtargets[$target]??0)!==$row['accepted']){return 'Candidate accounting mismatch: accepted targets disagree';}
            if(!is_int($row['rejected']??null)||$row['rejected']<0){return 'Candidate accounting mismatch: invalid rejection count';}
            if(($row['returned']??null)===null){if($row['accepted']||$row['rejected']){return 'Candidate accounting mismatch: unknown returns';}continue;}
            if(!is_int($row['returned'])||!is_int($row['withheld']??null)||$row['withheld']<0||
                    $row['returned']!==$row['accepted']+$row['rejected']+$row['withheld']){return 'Candidate accounting mismatch: target outcomes disagree';}
            $known+=$row['returned'];
        }
        $other=$result['unattributed_returned']??0;
        if(!is_int($other)||$other<0||$known+$other!==($returned??0)){return 'Candidate accounting mismatch: unattributed returns disagree';}
        return null;
    }
    private static function persist(\stdClass $j,array &$p,\stdClass $doc): void {
        global $DB;
        if(empty($p['accepted_checkpoint'])){return;}
        $freshdoc=$DB->get_record('studyquestai_documents',['id'=>$doc->id],'*',MUST_EXIST);
        if($freshdoc->contenthash!==$doc->contenthash || (int)$freshdoc->doc_version!==(int)$doc->doc_version){throw new \RuntimeException('Source changed before candidate persistence');}
        self::check_fresh($p['snapshot'],recommendation_service::preview((int)$j->courseid,(int)$j->userid,(int)$j->documentid,(int)$j->requested_questions));
        // Existing Step 6 content identity deduplicates repeated callbacks/persistence.
        $questions=$p['accepted_checkpoint'];foreach($questions as &$q){$q['was_selected']=false;$q['validation']['issues'][]=self::json(['adaptive_job_id'=>(int)$j->id]);}unset($q);
        $tx=$DB->start_delegated_transaction();
        try{
        $result=question_bank_service::persist_question_batch(['course_id'=>(int)$j->courseid,'folder_id'=>(int)$doc->folderid,'filename'=>$doc->filename,'content_hash'=>$doc->contenthash,'questions'=>$questions]);
        $p['persistence'][]=$result;
        foreach($result['questions']??[] as $q){if(empty($q['reused_question'])||in_array((int)$q['question_id'],$p['generated_ids'],true)){$p['generated_ids'][]=(int)$q['question_id'];}}$p['generated_ids']=array_values(array_unique($p['generated_ids']));
        self::checkpoint($j,$p,'persisting_questions');$tx->allow_commit();
        }catch(\Throwable $e){$tx->rollback($e);}
    }
    public static function check_fresh(array $frozen,array $current,int $assessmentid=0): void {
        foreach(['mastery_fingerprint','doc_version','mastery_model_version','evidence_policy','algorithm_version'] as $k){if(($frozen[$k]??null)!==($current[$k]??null)){throw new \RuntimeException('Learning evidence or model changed; construction needs a fresh request');}}
        if($frozen['fingerprints']['configuration']!==$current['fingerprints']['configuration']){throw new \RuntimeException('Recommendation configuration changed');}
        if(!$current['workflow']['actionable'] && $current['workflow']['assessment_id']!==$assessmentid){throw new \RuntimeException('An existing assessment now blocks preparation');}
        if($frozen['fingerprints']['exposure_assignment']!==$current['fingerprints']['exposure_assignment']){throw new \RuntimeException('Exposure or assignment history changed');}
        $support=[];foreach($current['targets'] as $t){$support[$t['key']]=$t;}
        foreach($frozen['targets'] as $t){if($t['allocated_slots']&&(!isset($support[$t['key']])||!in_array($support[$t['key']]['support_status'],['supported_bank','supported_generation'],true)||$support[$t['key']]['learning_area_name']!==$t['learning_area_name'])){throw new \RuntimeException('Learning scope or source suitability changed');}}
    }
    private static function publish(\stdClass $j,array &$p): void {
        global $DB;$cid=(int)$j->courseid;$uid=(int)$j->userid;$did=(int)$j->documentid;
        $lock=self::lock("adaptive_scope_{$cid}_{$uid}");
        try{
            $tx=$DB->start_delegated_transaction();
            try{
                $doc=recommendation_service::authorize(self::auth($cid,$uid),$uid,$did);source_support_service::archive($doc);
                if(self::config($cid)!==$p['configuration']||$doc->contenthash!==$p['source_hash']){throw new \RuntimeException('Course policy or source changed before publication');}
                $DB->get_record_sql('SELECT * FROM {studyquestai_mastery_state} WHERE courseid=? AND userid=? FOR UPDATE',[$cid,$uid]);
                $now=recommendation_service::preview($cid,$uid,$did,(int)$j->requested_questions);self::check_fresh($p['snapshot'],$now);
                $finalsnapshot=recommendation_service::snapshot($cid,$uid,$did);
                $fresh=self::inventory($finalsnapshot);
                $history=self::exposure_history($cid,$uid,$finalsnapshot);
                if (hash('sha256',self::json([$history,$fresh]))!==$p['freshness_digest']) {
                    throw new \RuntimeException('Exposure, assignments or eligible question content changed before publication');
                }
                $byversion=[];foreach($fresh as $q){$byversion[$q['qversionid']]=$q;}
                $questions=[];$seen=[];$groups=[];$counts=[];
                foreach($p['selection']['selected'] as $selected){$q=$byversion[$selected['qversionid']]??null;$target=$selected['target'];
                    if(!$q||$q['unavailable_reason']!==null||$q['identity']!==($selected['bank_identity']??null)||isset($groups[$selected['identity']])||isset($seen[$q['identity']])||!in_array($target,$q['target_keys'],true)){throw new \RuntimeException('Selected question eligibility changed');}
                    $groups[$selected['identity']]=true;$seen[$q['identity']]=true;$counts[$target]=($counts[$target]??0)+1;$questions[]=$q+['question_id'=>$q['questionid'],'qversion_id'=>$q['qversionid']];
                }
                $overlap=count(array_intersect(array_keys($seen),array_unique(array_column($history,'identity'))));
                if($overlap){throw new \RuntimeException('Previous exposure detected before publication');}
                foreach($p['snapshot']['targets'] as $t){if(($counts[$t['key']]??0)!==$t['allocated_slots']){throw new \RuntimeException('Composition mismatch');}}
                if(count($questions)!==(int)$j->requested_questions){throw new \RuntimeException('Incomplete assessment');}
                self::checkpoint($j,$p,'finalizing');
                $seq=(int)$DB->get_field_sql('SELECT MAX(sequence_num) FROM {studyquestai_assessments} WHERE courseid=? AND userid=? AND documentid=?',[$cid,$uid,$did]);
                $generated=count(array_filter($questions,static fn($q)=>in_array($q['questionid'],$p['generated_ids'],true)));
                $a=(object)['job_id'=>'adaptive_'.$j->id,'userid'=>$uid,'courseid'=>$cid,'folderid'=>$doc->folderid,'documentid'=>$did,'doc_version'=>$doc->doc_version,'assessment_type'=>'adaptive','sequence_num'=>max(2,$seq+1),'status'=>'preparing','requested_count'=>$j->requested_questions,'actual_count'=>0,'shortfall'=>0,'bank_reused_count'=>count($questions)-$generated,'generated_count'=>$generated,'timecreated'=>time(),'timemodified'=>time()];
                $j->assessmentid=$DB->insert_record('studyquestai_assessments',$a);
                $publication=assessment_service::publish_student_adaptive_quiz(['assessment_id'=>(int)$j->assessmentid,'user_id'=>$uid,'course_id'=>$cid,'folder_id'=>(int)$doc->folderid,'document_id'=>$did,'questions'=>$questions,'requested_count'=>(int)$j->requested_questions,'bank_reused_count'=>count($questions)-$generated,'generated_count'=>$generated,'adaptive_attempts'=>$p['configuration']['adaptive_attempts']]);
                $p['final_exposure_overlap']=$overlap;$p['publication']=$publication;$p['message']='Your adaptive assessment is ready.';self::checkpoint($j,$p,'ready');$tx->allow_commit();
            }catch(\Throwable $e){
                try {$tx->rollback($e);} finally {
                    // Native activity creation also fills nontransactional caches.
                    rebuild_course_cache($cid,true);
                    \context_helper::reset_caches();
                }
            }
        }finally{$lock->release();}
    }
    public static function run_queue(int $cid=0): void {
        global $DB;$where="status NOT IN ('ready','failed','insufficient_supply','cancelled') AND nextretry<=? AND leaseuntil<=?";$params=[time(),time()];
        if($cid){$where.=' AND courseid=?';$params[]=$cid;}
        foreach($DB->get_records_select('studyquestai_adaptive_jobs',$where,$params,'id','*',0,5) as $j){self::process((int)$j->id);}
    }
}
