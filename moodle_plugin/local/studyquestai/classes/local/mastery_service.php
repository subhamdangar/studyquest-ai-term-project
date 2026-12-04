<?php
/** Moodle-authoritative profile snapshots and durable refresh integration. */
namespace local_studyquestai\local;
defined('MOODLE_INTERNAL') || die();

final class mastery_service {
    public static function thresholds(): array {
        $v = get_config('local_studyquestai','mastery_thresholds');
        $a = $v ? json_decode($v,true) : null;
        return is_array($a) && count($a)===3 && is_int($a[0]) && is_int($a[1]) && is_int($a[2])
            && $a[0]>=2 && $a[1]>$a[0] && $a[2]>$a[1] ? $a : [5,10,20];
    }

    /** Only approved extracted outcomes; no grades, answer keys or response text leave this reader. */
    public static function input(int $courseid, int $userid): array {
        global $DB;
        $params=['cid'=>$courseid,'uid'=>$userid];
        $responses = $DB->get_records_sql("SELECT r.id,r.questionattemptid,r.questionid,r.qversionid,
            r.response_outcome,r.evidence_status,r.evidence_exclusion_reason,r.resolution_status,
            CASE WHEN r.selected_index IS NOT NULL AND r.response_outcome <> 'unanswered' THEN 1 ELSE 0 END AS has_answer,
            q.topicid,q.subtopicid,r.question_type,r.difficulty,q.status AS bank_status,
            (SELECT MIN(d.assoc_status) FROM {studyquestai_doc_questions} d
             WHERE d.documentid=r.documentid AND d.questionid=r.questionid AND d.qversionid=r.qversionid) AS association_status
            FROM {studyquestai_responses} r LEFT JOIN {studyquestai_questions} q ON q.id=r.questionid AND q.courseid=r.courseid
            WHERE r.courseid=:cid AND r.userid=:uid ORDER BY r.id",$params);
        $exposures = $DB->get_records_sql("SELECT qa.id,a.id AS attemptid,a.attempt AS attempt_number,
            a.timestart AS started,a.timefinish AS finished,a.state,a.preview,qa.questionid AS nativeid,nv.questionbankentryid AS nativeentryid,
            (SELECT MIN(s.timecreated) FROM {question_attempt_steps} s WHERE s.questionattemptid=qa.id) AS created,
            v.questionid AS mappedid, r.questionid AS responseqid, av.questionid AS assignedid,
            q.topicid,q.subtopicid,v.question_type,v.difficulty
            FROM {quiz_attempts} a JOIN {quiz} z ON z.id=a.quiz
            JOIN {question_attempts} qa ON qa.questionusageid=a.uniqueid
            LEFT JOIN {question_versions} nv ON nv.questionid=qa.questionid
            LEFT JOIN {studyquestai_moodle_qmap} m ON m.moodle_questionid=qa.questionid AND m.courseid=z.course
            LEFT JOIN {studyquestai_qversions} v ON v.id=m.qversionid
            LEFT JOIN {studyquestai_questions} q ON q.id=v.questionid AND q.courseid=z.course
            LEFT JOIN {studyquestai_responses} r ON r.questionattemptid=qa.id AND r.userid=a.userid AND r.courseid=z.course
            LEFT JOIN {studyquestai_assessments} ass ON ass.quiz_id=a.quiz AND ass.courseid=z.course AND ass.userid=a.userid
            LEFT JOIN {studyquestai_assessment_questions} aq ON aq.assessmentid=ass.id AND aq.moodle_questionid=qa.questionid AND aq.slot_number=qa.slot
            LEFT JOIN {studyquestai_qversions} av ON av.id=aq.qversionid
            WHERE z.course=:cid AND a.userid=:uid ORDER BY a.timestart,a.id,qa.id",$params);
        $entrymaps=[];
        foreach ($DB->get_records_sql('SELECT m.id,m.moodle_qbankentryid,v.questionid,q.topicid,q.subtopicid,v.question_type,v.difficulty
                FROM {studyquestai_moodle_qmap} m JOIN {studyquestai_qversions} v ON v.id=m.qversionid
                JOIN {studyquestai_questions} q ON q.id=v.questionid AND q.courseid=m.courseid
                WHERE m.courseid=? ORDER BY m.id',[$courseid]) as $mapping) {
            $entrymaps[(int)$mapping->moodle_qbankentryid][(int)$mapping->questionid]=$mapping;
        }
        foreach ($exposures as $e) {
            $e->questionid=(int)($e->mappedid ?: ($e->responseqid ?: $e->assignedid));
            $candidates=$entrymaps[(int)$e->nativeentryid] ?? [];
            if (!$e->questionid && count($candidates)===1) {
                // A native bank entry is stable across versions. Only unambiguous existing lineage is accepted.
                $mapping=reset($candidates);$e->questionid=(int)$mapping->questionid;
                foreach (['topicid','subtopicid','question_type','difficulty'] as $field) { $e->$field=$mapping->$field; }
            }
            $e->created=(int)($e->created ?: $e->started);
            // Explicitly retain conflicting provenance. Replacement lineage is resolved by the engine.
            $e->identity_uncertain=(!$e->started || !$e->questionid);
            unset($e->mappedid,$e->responseqid,$e->assignedid);
        }
        $lineage=[];
        foreach ($DB->get_records_select('studyquestai_qreviews','courseid = ? AND replacement_questionid IS NOT NULL',[$courseid],
                'id','id,questionid,replacement_questionid') as $r) {
            $lineage[]=[(int)$r->questionid,(int)$r->replacement_questionid];
        }
        // Exact-content duplicates also share identity; no speculative semantic similarity.
        $fingerprints=[];
        foreach ($DB->get_records('studyquestai_questions',['courseid'=>$courseid],'id','id,content_fingerprint') as $q) {
            if (!$q->content_fingerprint) { continue; }
            if (isset($fingerprints[$q->content_fingerprint])) { $lineage[]=[(int)$q->id,$fingerprints[$q->content_fingerprint]]; }
            else { $fingerprints[$q->content_fingerprint]=(int)$q->id; }
        }
        $topics=$DB->get_records('studyquestai_topics',['courseid'=>$courseid],'id','id,canonical_name,parent_topicid,level');
        $arrays=static fn($items)=>array_map(static fn($v)=>(array)$v,array_values($items));
        $display=json_decode(get_config('local_studyquestai','mastery_display_thresholds') ?: '[0.4,0.7]',true);
        if (!is_array($display) || count($display)!==2 || !is_numeric($display[0]) || !is_numeric($display[1])
                || $display[0]<=0 || $display[1]>=1 || $display[0]>=$display[1]) { $display=[0.4,0.7]; }
        return ['responses'=>$arrays($responses),'exposures'=>$arrays($exposures),'topics'=>$arrays($topics),
            'lineage'=>$lineage,'thresholds'=>self::thresholds(),'display_thresholds'=>$display];
    }

    public static function fingerprint(array $input): string {
        return hash('sha256',json_encode([mastery_math::MODEL,mastery_math::POLICY,$input],JSON_THROW_ON_ERROR));
    }

    private static function state(int $courseid,int $userid): \stdClass {
        global $DB;
        $key=['courseid'=>$courseid,'userid'=>$userid];
        $state=$DB->get_record('studyquestai_mastery_state',$key);
        if (!$state) {
            $state=(object)($key+['revision'=>0,'dirty'=>1,'reason'=>'initial_calculation','fingerprint'=>'',
                'payload'=>'{}','timecreated'=>time(),'timemodified'=>0]);
            $state->id=$DB->insert_record('studyquestai_mastery_state',$state);
        }
        return $state;
    }

    /** Call inside the authoritative transaction; Moodle delays external observers until commit. */
    public static function request_refresh(int $courseid,int $userid,string $reason): void {
        global $DB;
        // No writes before schema upgrade. Existing evidence remains fully authoritative.
        if (!$DB->get_manager()->table_exists('studyquestai_mastery_state')) { return; }
        $lock=\core\lock\lock_config::get_lock_factory('local_studyquestai')->get_lock("mastery_{$courseid}_{$userid}",5);
        if (!$lock) {
            // Queue a durable retry without blocking assessment submission on a busy calculator.
            self::queue($courseid,$userid);
            return;
        }
        try {
            $state=self::state($courseid,$userid);
            $DB->execute('UPDATE {studyquestai_mastery_state} SET revision=revision+1,dirty=1,reason=? WHERE id=?',
                [substr($reason,0,100),$state->id]);
            self::queue($courseid,$userid);
        } finally { $lock->release(); }
        \local_studyquestai\event\mastery_evidence_changed::create([
            'context'=>\context_course::instance($courseid),'relateduserid'=>$userid,
            'other'=>['reason'=>substr($reason,0,100)],
        ])->trigger();
    }

    private static function queue(int $courseid,int $userid): void {
        $task=new \local_studyquestai\task\refresh_mastery();
        $task->set_custom_data(['courseid'=>$courseid,'userid'=>$userid]);
        \core\task\manager::queue_adhoc_task($task,true);
    }

    /** Course-scoped changes affect peers and replacement lineage, not only the reporter. */
    public static function request_course(?int $courseid,string $reason): void {
        $pairs=self::pairs($courseid);
        try { foreach ($pairs as $pair) { self::request_refresh((int)$pair->courseid,(int)$pair->userid,$reason); } }
        finally { $pairs->close(); }
    }

    public static function pairs(?int $courseid=null): \moodle_recordset {
        global $DB;
        $where=$courseid ? ' WHERE p.courseid = :cid' : '';
        return $DB->get_recordset_sql("SELECT DISTINCT p.courseid,p.userid FROM (
            SELECT courseid,userid FROM {studyquestai_responses}
            UNION SELECT courseid,userid FROM {studyquestai_assessments}
            UNION SELECT courseid,userid FROM {studyquestai_mastery_state}
            ) p JOIN {user} u ON u.id=p.userid AND u.deleted=0 JOIN {course} c ON c.id=p.courseid $where
            ORDER BY p.courseid,p.userid",$courseid ? ['cid'=>$courseid] : []);
    }

    /** Lock + one database snapshot. No external calls while the transaction is open. */
    public static function refresh(int $courseid,int $userid,string $reason='reconciliation',bool $dryrun=false): array {
        global $DB;
        if ($courseid<=0 || $userid<=0) { throw new \InvalidArgumentException('Positive courseid and userid required',400); }
        $DB->get_record('course',['id'=>$courseid],'id',MUST_EXIST);
        $DB->get_record('user',['id'=>$userid,'deleted'=>0],'id',MUST_EXIST);
        if ($dryrun) {
            $input=self::input($courseid,$userid);
            return self::envelope(self::calculate($input),$courseid,$userid,'preview',self::fingerprint($input),null);
        }
        if ($DB->is_transaction_started()) { throw new \RuntimeException('Mastery refresh requires committed evidence.'); }
        $lock=\core\lock\lock_config::get_lock_factory('local_studyquestai')->get_lock("mastery_{$courseid}_{$userid}",5);
        if (!$lock) { throw new \RuntimeException('Mastery refresh is already running.',409); }
        try {
            $tx=$DB->start_delegated_transaction();
            try {
                $state=self::state($courseid,$userid);
                // Serializes the revision fence against authoritative evidence invalidations.
                $state=$DB->get_record_sql('SELECT * FROM {studyquestai_mastery_state} WHERE id=? FOR UPDATE',[$state->id]);
                $input=self::input($courseid,$userid); $fingerprint=self::fingerprint($input);
                if ($fingerprint===$state->fingerprint) {
                    if ($state->dirty) { $DB->set_field('studyquestai_mastery_state','dirty',0,['id'=>$state->id]); }
                    $tx->allow_commit();
                    return json_decode($state->payload,true,512,JSON_THROW_ON_ERROR);
                }
                $profile=self::calculate($input); $now=time();
                $profile=self::envelope($profile,$courseid,$userid,'current',$fingerprint,$now);
                $revision=(int)$state->revision+1;
                $profile['revision']=$revision;
                $reason=$state->dirty ? $state->reason : $reason;
                $profile['snapshot_reason']=$reason;
                $rows=[$profile['overall']];
                foreach (['topics','subtopics','question_types','joint_topic_type','joint_subtopic_type','difficulty'] as $dim) {
                    $rows=array_merge($rows,$profile[$dim]);
                }
                // Complete replacement is atomic, so reassigned dimensions cannot leave stale observations.
                $DB->delete_records('studyquestai_mastery',['courseid'=>$courseid,'userid'=>$userid]);
                foreach ($rows as $row) {
                    $DB->insert_record('studyquestai_mastery',(object)['courseid'=>$courseid,'userid'=>$userid,
                        'profilekey'=>$row['dimension'].':'.$row['key'],'dimension'=>$row['dimension'],
                        'payload'=>json_encode($row,JSON_THROW_ON_ERROR),'timecreated'=>$now,'timemodified'=>$now]);
                }
                $payload=json_encode($profile,JSON_THROW_ON_ERROR);
                $DB->insert_record('studyquestai_mastery_history',(object)['courseid'=>$courseid,'userid'=>$userid,
                    'revision'=>$revision,'reason'=>$reason,'fingerprint'=>$fingerprint,'payload'=>$payload,'timecreated'=>$now,'timemodified'=>$now]);
                $state->revision=$revision; $state->dirty=0; $state->reason=$reason; $state->fingerprint=$fingerprint;
                $state->payload=$payload; $state->timemodified=$now;
                $DB->update_record('studyquestai_mastery_state',$state);
                $tx->allow_commit();
                return $profile;
            } catch (\Throwable $e) { $tx->rollback($e); }
        } finally { $lock->release(); }
    }

    private static function calculate(array $input): array {
        return mastery_engine::calculate($input,$input['thresholds']);
    }

    /** Read-through refresh detects direct mapping changes, missed notifications and started attempts. */
    public static function get(int $courseid,int $userid,bool $diagnostics=false): array {
        global $DB;
        try { $profile=self::refresh($courseid,$userid); }
        catch (\Throwable $e) {
            self::queue($courseid,$userid);
            $state=$DB->get_record('studyquestai_mastery_state',['courseid'=>$courseid,'userid'=>$userid]);
            $profile=$state && $state->fingerprint ? json_decode($state->payload,true) :
                ['courseid'=>$courseid,'userid'=>$userid,'model_version'=>mastery_math::MODEL,'evidence_policy'=>mastery_math::POLICY,'updated_at'=>null];
            $profile['profile_status']=$state && $state->fingerprint ? 'stale' : 'pending';
        }
        $history=$DB->get_records('studyquestai_mastery_history',['courseid'=>$courseid,'userid'=>$userid],'id DESC','*',0,30);
        $profile['history']=[];
        foreach (array_reverse($history) as $h) {
            $snapshot=json_decode($h->payload,true);
            $profile['history'][]=['timestamp'=>(int)$h->timecreated,'reason'=>$h->reason,
                'revision'=>(int)$h->revision,'model_version'=>$snapshot['model_version'],
                'evidence_policy'=>$snapshot['evidence_policy'],'overall'=>$snapshot['overall']];
        }
        if (!$diagnostics) { $profile=self::redact($profile); }
        return $profile;
    }

    private static function redact(array $data): array {
        unset($data['diagnostics'],$data['response_ids']);
        foreach ($data as $key=>$value) { if (is_array($value)) { $data[$key]=self::redact($value); } }
        return $data;
    }

    public static function authorize(\stdClass $auth,int $userid): void {
        if ($userid<=0) { throw new \InvalidArgumentException('Positive user_id required',400); }
        $teacher=has_capability('local/studyquestai:viewanswers',$auth->coursecontext,$auth->userid);
        if ($userid!==$auth->userid && !$teacher) { throw new \RuntimeException('Forbidden: another student profile',403); }
        if (!is_enrolled($auth->coursecontext,$userid,'',true)) { throw new \RuntimeException('Forbidden: student is not actively enrolled in this course',403); }
    }
/** Profile envelope kept out of the pure estimator. */
private static function envelope(array $profile,int $courseid,int $userid,string $status,string $fingerprint,?int $updated): array {
    return ['courseid'=>$courseid,'userid'=>$userid,'profile_status'=>$status,'fingerprint'=>$fingerprint,'updated_at'=>$updated]+$profile;
}
}
