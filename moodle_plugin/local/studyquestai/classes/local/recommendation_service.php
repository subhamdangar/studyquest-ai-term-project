<?php
/** Moodle-authoritative, source-scoped, lazy recommendation plans. No generation or quiz mutation. */
namespace local_studyquestai\local;
defined('MOODLE_INTERNAL') || die();
final class recommendation_service {
    public static function configuration(): array {
        $raw=get_config('local_studyquestai','recommendation_config');
        $value=$raw ? json_decode($raw,true,512,JSON_THROW_ON_ERROR) : [];
        if (!is_array($value)) {throw new \InvalidArgumentException('Recommendation configuration must be an object');}
        return recommendation_math::config($value);
    }
    /** Caller and target permissions are rechecked on every read; archived documents remain explicit scopes. */
    public static function authorize(\stdClass $auth,int $userid,int $documentid,bool $rebuild=false): \stdClass {
        global $DB;
        mastery_service::authorize($auth,$userid);
        $cid=(int)$auth->coursecontext->instanceid;
        $doc=$DB->get_record('studyquestai_documents',['id'=>$documentid,'courseid'=>$cid]);
        if (!$doc) {throw new \RuntimeException('Forbidden: document outside authorized course',403);}
        if ($rebuild && !has_capability('local/studyquestai:managequestionbank',$auth->coursecontext,$auth->userid)) {
            throw new \RuntimeException('Forbidden: rebuild requires question-bank management',403);
        }
        $cm=get_coursemodule_from_id('folder',(int)$doc->folderid,$cid,false,MUST_EXIST);
        foreach (array_unique([(int)$auth->userid,$userid]) as $uid) {
            $info=get_fast_modinfo($cid,$uid)->get_cm($cm->id);
            if (!$info->uservisible || !has_capability('mod/folder:view',\context_module::instance($cm->id),$uid)) {
                throw new \RuntimeException('Forbidden: source folder is unavailable',403);
            }
        }
        if (!has_capability('mod/quiz:attempt',$auth->coursecontext,$userid)) {throw new \RuntimeException('Forbidden: assessment permission required',403);}
        $folder=$DB->get_record('studyquestai_folder',['courseid'=>$cid,'folderid'=>$doc->folderid]);
        if (!$folder || !$folder->ai_enabled || !$DB->record_exists('studyquestai_optin',['folderid'=>$doc->folderid,'userid'=>$userid,'optin'=>1])) {
            throw new \RuntimeException('Forbidden: source learning assistance is disabled or student has not opted in',403);
        }
        return $doc;
    }
    /** Uses the same raw snapshot and identity resolver as Step 10; no independent exposure semantics. */
    public static function snapshot(int $cid,int $uid,int $documentid): array {
        global $DB;
        $doc=$DB->get_record('studyquestai_documents',['courseid'=>$cid,'id'=>$documentid],'*',MUST_EXIST);
        $input=mastery_service::input($cid,$uid);$root=mastery_engine::identity_resolver($input['lineage']);$seen=[];$uncertain=0;
        foreach ($input['exposures'] as $e) {
            if ($e['preview']) {continue;}
            if ($e['questionid']) {$seen[$root((int)$e['questionid'])]=true;}
            if ($e['identity_uncertain']) {$uncertain++;}
        }
        $bank=array_values($DB->get_records_sql('SELECT a.id AS associationid,a.documentid,a.questionid,a.qversionid,a.assoc_status,
            a.chunk_id,a.source_pages_json,q.courseid,q.topicid,q.subtopicid,q.status AS bank_status,q.current_versionid,
            v.doc_version,v.question_type,v.difficulty,v.questionid AS version_questionid,
            va.decision AS validation_decision
            FROM {studyquestai_doc_questions} a JOIN {studyquestai_questions} q ON q.id=a.questionid
            JOIN {studyquestai_qversions} v ON v.id=a.qversionid
            LEFT JOIN {studyquestai_validation} va ON va.qversionid=v.id
            WHERE a.documentid=? ORDER BY a.id',[$documentid]));
        $reviews=array_values($DB->get_records('studyquestai_qreviews',['courseid'=>$cid,'documentid'=>$documentid],'id',
            'id,questionid,qversionid,doc_version,review_status,corrected_qversionid,replacement_questionid,resolution_policy'));
        $registry=[];foreach($input['topics'] as $t){$registry[(int)$t['id']]=$t;}
        $areas=[];$support=[];$candidates=[];$outside=0;
        foreach ($bank as $row) {
            $q=(array)$row;$area=(int)($q['subtopicid']?:$q['topicid']);$type=$q['question_type'];$key=$area.'/'.$type;
            if ((int)$q['courseid']!==$cid) {$outside++;continue;}
            if (isset($registry[$area])) {$areas[$area]=$registry[$area];}
            $reason=self::candidate_reason($q,$doc,$reviews,$seen,$root);
            $metadata=isset($registry[$area]) && in_array($type,mastery_engine::TYPES,true) && in_array($q['difficulty'],mastery_engine::DIFFICULTIES,true);
            if (!$metadata && $reason===null) {$reason='missing_metadata';}
            $pages=json_decode($q['source_pages_json']??'[]',true);
            $source=($q['chunk_id']!==null && $q['chunk_id']!=='') || (is_array($pages) && count($pages)>0);
            // Exposure is not academic invalidity. A valid sourced exemplar supports a generation request, never a guarantee.
            if ($metadata && $source && ($reason===null || $reason==='previously_exposed')) {
                $support[$key][]=['documentid'=>$documentid,'doc_version'=>(int)$doc->doc_version,'chunk_id'=>$q['chunk_id'],'pages'=>$pages?:[]];
            }
            $candidates[]=['identity'=>$root((int)$q['questionid']),'questionid'=>(int)$q['questionid'],'qversionid'=>(int)$q['qversionid'],
                'target_keys'=>$metadata?[$key]:[],'difficulty'=>$q['difficulty'],'unavailable_reason'=>$reason];
        }
        // Document aliases preserve known source areas even when usable inventory is absent.
        $aliases=array_values($DB->get_records('studyquestai_topic_aliases',['courseid'=>$cid,'documentid'=>$documentid],'id','id,topicid'));
        foreach ($aliases as $a) {if(isset($registry[$a->topicid])){$areas[$a->topicid]=$registry[$a->topicid];}}
        // Never allocate both a parent and a scoped descendant.
        foreach ($areas as $a) { $parent=(int)$a['parent_topicid'];$path=[];
            while ($parent && isset($registry[$parent]) && !isset($path[$parent])) {$path[$parent]=true;unset($areas[$parent]);$parent=(int)$registry[$parent]['parent_topicid'];}
        }
        $targets=[];
        foreach ($areas as $id=>$area) { foreach (mastery_engine::TYPES as $type) {
            $key=$id.'/'.$type;$available=false;
            foreach($candidates as $q){if(in_array($key,$q['target_keys'],true) && $q['unavailable_reason']===null){$available=true;}}
            $targets[]=['learning_area_id'=>(int)$id,'learning_area_name'=>$area['canonical_name'],'level'=>$area['level'],
                'parent_topicid'=>(int)$area['parent_topicid'],'question_type'=>$type,
                'support_status'=>isset($support[$key])?($available?'supported_bank':'supported_generation'):'requires_source_verification',
                'source_refs'=>$support[$key]??[]];
        }}
        $targets=source_support_service::apply((array)$doc,$targets);
        $assignments=array_values($DB->get_records('studyquestai_assessments',['courseid'=>$cid,'userid'=>$uid,'documentid'=>$documentid],'id'));
        $attempts=array_values($DB->get_records_sql('SELECT a.id,a.quiz,a.state,a.preview,a.attempt FROM {quiz_attempts} a JOIN {quiz} q ON q.id=a.quiz WHERE q.course=? AND a.userid=? ORDER BY a.id',[$cid,$uid]));
        $workflow=['status'=>'plan_ready','actionable'=>true,'assessment_id'=>null,'quiz_cmid'=>null,'attempt_id'=>null];
        foreach($assignments as $a) {
            if ((int)$a->doc_version!==(int)$doc->doc_version || !$a->quiz_id || in_array($a->status,['failed','opted_out'],true)) {continue;}
            $actual=array_values(array_filter($attempts,static fn($t)=>$t->quiz==$a->quiz_id && !$t->preview));
            foreach($actual as $attempt) {if(in_array($attempt->state,['inprogress','overdue'],true)) {
                $workflow=['status'=>'resume_assessment','actionable'=>false,'assessment_id'=>(int)$a->id,'quiz_cmid'=>(int)$a->quiz_cmid,'attempt_id'=>(int)$attempt->id];break 2;
            }}
            if (!$actual && $workflow['status']==='plan_ready') {$workflow=['status'=>'start_assigned_assessment','actionable'=>false,'assessment_id'=>(int)$a->id,'quiz_cmid'=>(int)$a->quiz_cmid,'attempt_id'=>null];}
        }
        // Also detect compatible legacy mapped quizzes without a Step7 assessment row.
        if ($workflow['status']!=='resume_assessment') {
            $qids=array_fill_keys(array_map(static fn($q)=>$q['identity'],array_filter($candidates,static fn($q)=>$q['unavailable_reason']!=='wrong_scope_or_version')),true);
            foreach($input['exposures'] as $e) {if(!$e['preview'] && in_array($e['state'],['inprogress','overdue'],true) && isset($qids[$root((int)$e['questionid'])])) {
                $native=$DB->get_record('quiz_attempts',['id'=>$e['attemptid']]);
                $cm=$native?get_coursemodule_from_instance('quiz',$native->quiz,$cid):false;
                $workflow=['status'=>'resume_assessment','actionable'=>false,'assessment_id'=>null,'quiz_cmid'=>$cm?(int)$cm->id:null,'attempt_id'=>(int)$e['attemptid']];break;
            }}
        }
        return ['document'=>(array)$doc,'mastery_input'=>$input,'targets'=>$targets,'candidates'=>$candidates,'workflow'=>$workflow,
            'fingerprints'=>['scope'=>self::hash([(array)$doc,$targets,$aliases]),'inventory'=>self::hash([$bank,$reviews]),
                'exposure_assignment'=>self::hash([$input['exposures'],$input['lineage'],$assignments,$attempts])],
            'limitations'=>['uncertain_legacy_exposures'=>$uncertain,'cross_course_associations_ignored'=>$outside,
                'source_support_policy'=>'Validated active document-version exemplars with page/chunk provenance support targets. Verified archived source content can also support generation. Missing categories require source verification; absence is not proof of academic unsuitability.']];
    }
    public static function candidate_reason(array $q,\stdClass $doc,array $reviews,array $seen,\Closure $root): ?string {
        if ((int)$q['courseid']!==(int)$doc->courseid || (int)$q['documentid']!==(int)$doc->id || (int)$q['doc_version']!==(int)$doc->doc_version
            || (int)$q['version_questionid']!==(int)$q['questionid']) {return 'wrong_scope_or_version';}
        if ($q['bank_status']!=='active' || $q['assoc_status']!=='active') {return 'quarantined_or_invalidated';}
        if ((int)$q['current_versionid']!==(int)$q['qversionid']) {return 'superseded_version';}
        if (!in_array($q['validation_decision'],['accepted','repaired'],true)) {return 'not_validated';}
        foreach ($reviews as $r) {
            if ((int)$r->doc_version!==(int)$doc->doc_version || (int)$r->questionid!==(int)$q['questionid'] || (int)$r->qversionid!==(int)$q['qversionid']) {continue;}
            if (in_array($r->review_status,challenge_service::ACTIVE_REVIEW_STATUSES,true)) {return 'pending_review';}
            if ($r->review_status==='invalidated' || ($r->review_status==='corrected' && (int)$r->corrected_qversionid!==(int)$q['qversionid'])) {return 'quarantined_or_invalidated';}
        }
        if (isset($seen[$root((int)$q['questionid'])])) {return 'previously_exposed';}
        return null;
    }
    private static function hash($value): string {return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR));}
    private static function build(int $cid,int $uid,array $snapshot,array $mastery,int $questions,array $config): array {
        $mastery['recommendation_evidence_threshold']=mastery_service::thresholds()[0];
        $p=recommendation_engine::plan($mastery,$snapshot['targets'],$questions,$config,$snapshot['candidates']);
        foreach ($p['difficulty_context'] as &$context) { unset($context['response_ids']); } unset($context);
        if (!$p['total_allocated'] && $snapshot['workflow']['status']==='plan_ready') {
            $snapshot['workflow']['status']='source_verification_required';
            $snapshot['workflow']['actionable']=false;
        }
        $f=$snapshot['fingerprints']+['mastery'=>$mastery['fingerprint'],'configuration'=>self::hash($config)];
        $p=['courseid'=>$cid,'userid'=>$uid,'documentid'=>(int)$snapshot['document']['id'],'doc_version'=>(int)$snapshot['document']['doc_version'],
            'document_name'=>$snapshot['document']['filename'],'mastery_model_version'=>mastery_math::MODEL,'evidence_policy'=>mastery_math::POLICY,
            'mastery_fingerprint'=>$mastery['fingerprint'],'mastery_revision'=>$mastery['revision']??null,'mastery_status'=>$mastery['profile_status'],
            'fingerprints'=>$f,'fingerprint'=>self::hash([recommendation_math::VERSION,$questions,$f]),'workflow'=>$snapshot['workflow'],
            'scope_limitations'=>$snapshot['limitations']]+$p;
        if (!$snapshot['workflow']['actionable']) {$p['recommendation_mode']=$snapshot['workflow']['status'];$p['preview_only']=true;}
        else {$p['preview_only']=false;}
        return $p;
    }
    /** Preview computes current evidence without refreshing persisted mastery or writing any derived rows. */
    public static function preview(int $cid,int $uid,int $docid,int $questions): array {
        global $DB;
        recommendation_engine::length($questions);$config=self::configuration();
        $tx=$DB->start_delegated_transaction();
        try {
            $s=self::snapshot($cid,$uid,$docid);$input=$s['mastery_input'];
            $m=mastery_engine::calculate($input,$input['thresholds']);$m['fingerprint']=mastery_service::fingerprint($input);$m['profile_status']='computed_read_only';
            $p=self::build($cid,$uid,$s,$m,$questions,$config);$p['plan_status']='preview';$p['updated_at']=null;
            $tx->allow_commit();return $p;
        }catch(\Throwable $e){$tx->rollback($e);}
    }
    /** On-demand refresh; one row per course/student/document/length, guarded against older calculators. */
    public static function get(int $cid,int $uid,int $docid,int $questions): array {
        global $DB;
        recommendation_engine::length($questions);$config=self::configuration();
        $key=['courseid'=>$cid,'userid'=>$uid,'documentid'=>$docid,'requested_questions'=>$questions];
        $lock=\core\lock\lock_config::get_lock_factory('local_studyquestai')->get_lock("recommendation_{$cid}_{$uid}_{$docid}_{$questions}",5);
        if (!$lock) {return self::stale($key,'Another recommendation refresh is running');}
        try {
            try {
                $m=mastery_service::refresh($cid,$uid,'recommendation_read');
                $tx=$DB->start_delegated_transaction();
                try {
                    $state=$DB->get_record_sql('SELECT * FROM {studyquestai_mastery_state} WHERE courseid=? AND userid=? FOR UPDATE',[$cid,$uid]);
                    $s=self::snapshot($cid,$uid,$docid);
                    if (!$state || $state->dirty || mastery_service::fingerprint($s['mastery_input'])!==$m['fingerprint'] || $state->fingerprint!==$m['fingerprint']) {
                        throw new \RuntimeException('Mastery evidence changed during planning; retry required');
                    }
                    $p=self::build($cid,$uid,$s,$m,$questions,$config);
                    $old=$DB->get_record('studyquestai_recommendations',$key);
                    if ($old && $old->fingerprint===$p['fingerprint']) {$tx->allow_commit();return json_decode($old->payload,true,512,JSON_THROW_ON_ERROR);}
                    $p['plan_status']='current';$p['updated_at']=time();
                    $row=(object)($key+['doc_version'=>$p['doc_version'],'algorithm_version'=>recommendation_math::VERSION,
                        'fingerprint'=>$p['fingerprint'],'workflow_status'=>$p['workflow']['status'],'payload'=>json_encode($p,JSON_THROW_ON_ERROR),
                        'timecreated'=>$old?$old->timecreated:time(),'timemodified'=>time()]);
                    if($old){$row->id=$old->id;$DB->update_record('studyquestai_recommendations',$row);}else{$DB->insert_record('studyquestai_recommendations',$row);}
                    $tx->allow_commit();return $p;
                }catch(\Throwable $e){$tx->rollback($e);}
            }catch(\Throwable $e){return self::stale($key,'Freshness could not be verified; retry the plan');}
        }finally{$lock->release();}
    }
    private static function stale(array $key,string $message): array {
        global $DB;$row=$DB->get_record('studyquestai_recommendations',$key);
        $p=$row?json_decode($row->payload,true):$key;
        $p['plan_status']=$row?'stale':'pending';$p['status_message']=$message;$p['preview_only']=true;
        $p['workflow']=['status'=>'refresh_required','actionable'=>false];return $p;
    }
}
