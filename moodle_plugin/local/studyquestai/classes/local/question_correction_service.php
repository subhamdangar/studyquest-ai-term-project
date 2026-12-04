<?php
/**
 * Teacher Decision Execution, AI Dispatch & Controlled Question Correction Service (Steps 9D, 9E, 9F)
 * for StudyQuest AI.
 *
 * Implements:
 *   - Dispatching anonymized challenge investigations to FastAPI Step 9D (`/reevaluation/investigate`)
 *     with duplicate active-job guards and `ai_review_in_progress` / `review_failed` transitions
 *   - Teacher review decisions covering all 6 Step 9F scenarios:
 *       1. confirm_valid
 *       2. approve_key_correction (answer-key-only fix, creates QV2 + Moodle v2, regrades attempts)
 *       3. approve_corrected_version (creates immutable QV2, updates unattempted quizzes, never
 *          mutates historical submitted question text; applies multi-answer or chosen historical policy)
 *       4. approve_replacement (creates brand-new persistent replacement question, quarantines old
 *          question/doc association, swaps 0-attempt quizzes, preserves/compensates finished attempts)
 *       5. quarantine_question / quarantine_document_assoc / retire_question
 *       6. approve_metadata_correction (creates QV2 with updated explanation/topic/difficulty without
 *          regrading historical scores)
 *     plus reject_proposal, defer, and request_ai_reinvestigation
 *   - Mandatory teacher rationale when rejecting, quarantining, deferring, or overriding AI verdict
 *   - Atomic status & evidence synchronization + immutable `studyquestai_review_audit` logging
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/filelib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

class question_correction_service {

    public const DECISION_CONFIRM_VALID        = 'confirm_valid';
    public const DECISION_APPROVE_KEY_FIX      = 'approve_key_correction';
    public const DECISION_APPROVE_CORRECTED    = 'approve_corrected_version';
    public const DECISION_APPROVE_REPLACEMENT  = 'approve_replacement';
    public const DECISION_APPROVE_METADATA     = 'approve_metadata_correction';
    public const DECISION_QUARANTINE_GLOBAL    = 'quarantine_question';
    public const DECISION_QUARANTINE_DOCUMENT  = 'quarantine_document_assoc';
    public const DECISION_RETIRE_QUESTION      = 'retire_question';
    public const DECISION_REJECT_PROPOSAL      = 'reject_proposal';
    public const DECISION_DEFER                = 'defer';
    public const DECISION_REINVESTIGATE        = 'request_ai_reinvestigation';

    public const ALL_DECISIONS = [
        self::DECISION_CONFIRM_VALID       => 'Confirm Original Question Valid',
        self::DECISION_APPROVE_KEY_FIX     => 'Approve Answer-Key-Only Correction & Regrade',
        self::DECISION_APPROVE_CORRECTED   => 'Approve Corrected Question Version (QV2)',
        self::DECISION_APPROVE_REPLACEMENT => 'Approve Brand-New Replacement Question & Quarantine Old',
        self::DECISION_APPROVE_METADATA    => 'Approve Metadata / Explanation Correction Only',
        self::DECISION_QUARANTINE_GLOBAL   => 'Quarantine Question Across Course',
        self::DECISION_QUARANTINE_DOCUMENT => 'Quarantine Question for This Document Only',
        self::DECISION_RETIRE_QUESTION     => 'Retire Question Permanently',
        self::DECISION_REJECT_PROPOSAL     => 'Reject AI Proposal (Instructor Override)',
        self::DECISION_DEFER               => 'Defer Decision Pending Further Evidence',
        self::DECISION_REINVESTIGATE       => 'Run / Re-run AI Source-Grounded Investigation',
    ];

    /**
     * Dispatch (or synchronously run) Step 9D source-grounded AI reevaluation via FastAPI.
     * Prevents duplicate concurrent active jobs on the same `qreview_id` unless forced.
     */
    /**
     * Build anonymized source-grounded AI reevaluation payload for FastAPI.
     */
    public static function build_investigation_payload(int $course_id, \stdClass $rv, array $opts = []): array {
        global $DB;

        $qrec = $DB->get_record('studyquestai_questions', ['id' => (int)$rv->questionid], '*', MUST_EXIST);
        $qver = $DB->get_record('studyquestai_qversions', ['id' => (int)$rv->qversionid], '*', MUST_EXIST);
        $ch_rows = $DB->get_records('studyquestai_challenges', ['qreviewid' => (int)$rv->id], 'timecreated ASC');

        // Anonymize challenge reports before sending to FastAPI (strictly strip user IDs/names).
        $anon_challenges = [];
        foreach ($ch_rows as $c) {
            $anon_challenges[] = [
                'reason'         => (string)$c->challenge_reason,
                'explanation'    => (string)($c->student_explanation ?? ''),
                'was_unanswered' => (bool)$c->was_unanswered,
            ];
        }

        // Load active bank question summaries in course for replacement deduplication.
        $bank_rows = $DB->get_records_sql(
            "SELECT q.id AS question_id, q.content_fingerprint, qv.question_text
               FROM {studyquestai_questions} q
               JOIN {studyquestai_qversions} qv ON qv.id = q.current_versionid
              WHERE q.courseid = ? AND q.status = 'active'",
            [$course_id],
            0,
            250
        );
        $existing_bank = [];
        foreach ($bank_rows as $br) {
            $existing_bank[] = [
                'question_id'         => (int)$br->question_id,
                'content_fingerprint' => (string)$br->content_fingerprint,
                'question'            => (string)$br->question_text,
            ];
        }

        $sync = !empty($opts['sync']);
        $payload = [
            'course_id'     => $course_id,
            'qreview_id'    => (int)$rv->id,
            'review_round'  => isset($opts['review_round']) ? (int)$opts['review_round'] : (int)$rv->review_round,
            'job_uid'       => (string)($opts['job_uid'] ?? ''),
            'priority_score'=> isset($opts['priority_score']) ? (float)$opts['priority_score'] : (float)$rv->priority_score,
            'callback_save' => !$sync,
            'sync'          => $sync,
            'question'      => [
                'question_id'        => (int)$qrec->id,
                'qversion_id'        => (int)$qver->id,
                'version_num'        => (int)$qver->version_num,
                'document_id'        => (int)$rv->documentid,
                'doc_version'        => (int)$rv->doc_version,
                'question'           => (string)$qver->question_text,
                'options'            => json_decode((string)$qver->options_json, true) ?: [],
                'correct'            => (int)$qver->correct_index,
                'explanation'        => (string)$qver->explanation,
                'topic'              => (string)$qver->topic_label,
                'subtopic'           => (string)$qver->subtopic_label,
                'question_type'      => (string)$qver->question_type,
                'difficulty'         => (string)$qver->difficulty,
                'learning_objective' => (string)$qver->learning_objective,
                'chunk_id'           => $qver->chunk_id,
                'pages'              => json_decode((string)$qver->source_pages_json, true) ?: [],
            ],
            'challenges'              => $anon_challenges,
            'existing_bank_questions' => $existing_bank,
        ];
        if (!empty($opts['provider_override']) && is_array($opts['provider_override'])) {
            $payload['provider_override'] = $opts['provider_override'];
        }
        return $payload;
    }

    /**
     * Dispatch source-grounded AI reevaluation:
     *   - Async (`$sync === false`) enqueues persistently into `studyquestai_inv_jobs`
     *     and wakes the priority-based background worker.
     *   - Sync (`$sync === true`) executes synchronously and persists structured findings.
     */
    public static function dispatch_ai_investigation(
        int $course_id,
        int $qreview_id,
        bool $sync = false,
        int $actor_userid = 0,
        bool $force_restart = false,
        array $extra_opts = []
    ): array {
        global $DB;

        $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id, 'courseid' => $course_id]);
        if (!$rv) {
            throw new \InvalidArgumentException("Question review id={$qreview_id} not found in course {$course_id}", 404);
        }

        if (in_array($rv->review_status, challenge_service::RESOLVED_REVIEW_STATUSES, true)) {
            throw new \RuntimeException(
                "Review {$qreview_id} is already resolved ({$rv->review_status}); submit new evidence to open a new review round.",
                409
            );
        }

        if (!$sync && class_exists('\local_studyquestai\local\investigation_queue_service') && empty($extra_opts['bypass_queue'])) {
            return investigation_queue_service::enqueue_review(
                $course_id,
                $qreview_id,
                $actor_userid,
                (string)($extra_opts['trigger_source'] ?? 'manual_single'),
                array_merge($extra_opts, [
                    'mode'          => 'single',
                    'force_restart' => $force_restart,
                ])
            );
        }

        $now = time();
        if (
            !$force_restart
            && $rv->review_status === 'ai_review_in_progress'
            && !empty($rv->ai_job_id)
            && ($now - (int)$rv->timemodified) < 180
        ) {
            return [
                'status'     => 'already_in_progress',
                'qreview_id' => $qreview_id,
                'job_id'     => $rv->ai_job_id,
            ];
        }

        $payload = self::build_investigation_payload($course_id, $rv, [
            'sync'              => $sync,
            'review_round'      => (int)$rv->review_round,
            'priority_score'    => (float)$rv->priority_score,
            'provider_override' => $extra_opts['provider_override'] ?? null,
        ]);

        $old_status = $rv->review_status;
        $rv->review_status = 'ai_review_in_progress';
        $rv->ai_error = null;
        $rv->timemodified = $now;
        $DB->update_record('studyquestai_qreviews', $rv);
        $DB->execute(
            "UPDATE {studyquestai_challenges} SET status = 'ai_review_in_progress', timemodified = ? WHERE qreviewid = ?",
            [$now, $qreview_id]
        );
        challenge_service::log_audit($course_id, $qreview_id, 'ai_review_started', $actor_userid, [
            'old_status' => $old_status,
            'new_status' => 'ai_review_in_progress',
            'details'    => ['sync' => $sync, 'challenge_count' => count($payload['challenges'])],
        ]);

        $flask_base = defined('STUDYQUESTAI_FLASK_URL') ? STUDYQUESTAI_FLASK_URL : 'http://127.0.0.1:5001';
        $endpoint = rtrim($flask_base, '/') . '/reevaluation/investigate';
        $headers = class_exists('\local_studyquestai\local\investigation_queue_service')
            ? investigation_queue_service::build_backend_headers()
            : ['Content-Type: application/json', 'Accept: application/json'];

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $sync ? 105 : 20,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $raw_resp = curl_exec($ch);
        $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);
        $decoded = is_string($raw_resp) ? json_decode($raw_resp, true) : null;

        if ($curl_err !== '' || $http_code < 200 || $http_code >= 300 || !is_array($decoded)) {
            $err_msg = $curl_err !== ''
                ? "AI backend transport error: {$curl_err}"
                : "AI backend returned HTTP {$http_code}: " . mb_substr((string)$raw_resp, 0, 300, 'UTF-8');
            return challenge_service::save_ai_investigation_result($course_id, $qreview_id, [
                'verdict' => 'failed',
                'failed'  => true,
                'error'   => $err_msg,
            ], $actor_userid);
        }

        if ($sync) {
            return challenge_service::save_ai_investigation_result($course_id, $qreview_id, $decoded, $actor_userid);
        }

        $job_id = (string)($decoded['job_id'] ?? '');
        if ($job_id !== '') {
            $DB->set_field('studyquestai_qreviews', 'ai_job_id', $job_id, ['id' => $qreview_id]);
        }

        return [
            'status'        => 'accepted',
            'qreview_id'    => $qreview_id,
            'job_id'        => $job_id,
            'review_status' => 'ai_review_in_progress',
        ];
    }

    /**
     * Validate structural integrity of a proposed or teacher-edited MCQ payload before persisting.
     */
    public static function validate_mcq_payload(array $item): void {
        $qtext = trim((string)($item['question'] ?? ''));
        $options = $item['options'] ?? [];
        $correct = isset($item['correct']) ? (int)$item['correct'] : -1;

        if ($qtext === '' || mb_strlen($qtext, 'UTF-8') < 8) {
            throw new \InvalidArgumentException('Question text must be non-empty (at least 8 characters).', 400);
        }
        if (!is_array($options) || count($options) !== 4) {
            throw new \InvalidArgumentException('Exactly 4 MCQ options are required.', 400);
        }
        $seen = [];
        foreach (array_values($options) as $i => $opt) {
            $trimmed = trim((string)$opt);
            if ($trimmed === '') {
                throw new \InvalidArgumentException("Option {$i} must not be empty.", 400);
            }
            $norm = \core_text::strtolower(preg_replace('/\s+/u', ' ', $trimmed));
            if (isset($seen[$norm])) {
                throw new \InvalidArgumentException('All 4 MCQ options must be distinct.', 400);
            }
            $seen[$norm] = true;
        }
        if ($correct < 0 || $correct > 3) {
            throw new \InvalidArgumentException('Correct answer index must be between 0 and 3.', 400);
        }
    }

    /**
     * Execute an instructor review decision cleanly with full lock, rationale enforcement,
     * immutable versioning / quarantine, 0-attempt quiz synchronization, historical regrading,
     * and immutable audit logging.
     *
     * @param int    $course_id
     * @param int    $qreview_id
     * @param string $decision        One of self::ALL_DECISIONS
     * @param int    $teacher_userid
     * @param array  $params          Optional overrides: rationale, resolution_policy, accepted_answer_indices,
     *                                quarantine_scope ('document'|'global'), edited_question (assoc array),
     *                                rejection_outcome ('valid'|'quarantine'), sync_ai (bool), test_force_rollback_exception (bool)
     * @return array
     */
    public static function apply_teacher_decision(
        int $course_id,
        int $qreview_id,
        string $decision,
        int $teacher_userid,
        array $params = []
    ): array {
        global $DB;

        if (!array_key_exists($decision, self::ALL_DECISIONS)) {
            throw new \InvalidArgumentException("Unsupported teacher decision '{$decision}'", 400);
        }

        if ($decision === self::DECISION_REINVESTIGATE) {
            $sync = !empty($params['sync_ai']);
            return self::dispatch_ai_investigation($course_id, $qreview_id, $sync, $teacher_userid, true);
        }

        $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id, 'courseid' => $course_id]);
        if (!$rv) {
            throw new \InvalidArgumentException("Question review id={$qreview_id} not found in course {$course_id}", 404);
        }

        $rationale = trim((string)($params['rationale'] ?? ''));

        // Enforce rationale on rejection, quarantine, retire, defer, or verdict override.
        $requires_rationale = in_array($decision, [
            self::DECISION_QUARANTINE_GLOBAL,
            self::DECISION_QUARANTINE_DOCUMENT,
            self::DECISION_RETIRE_QUESTION,
            self::DECISION_REJECT_PROPOSAL,
            self::DECISION_DEFER,
        ], true);

        $is_override = false;
        if (!empty($rv->ai_verdict)) {
            if ($rv->ai_verdict === 'defective' && $decision === self::DECISION_CONFIRM_VALID) {
                $is_override = true;
            } elseif ($rv->ai_verdict === 'valid' && in_array($decision, [
                self::DECISION_APPROVE_KEY_FIX,
                self::DECISION_APPROVE_CORRECTED,
                self::DECISION_APPROVE_REPLACEMENT,
            ], true)) {
                $is_override = true;
            }
        }
        if (($requires_rationale || $is_override) && $rationale === '') {
            throw new \InvalidArgumentException(
                'A non-empty instructor rationale is required for rejection, quarantine/retirement, deferral, or overriding the AI recommendation.',
                400
            );
        }

        $lockfactory = \core\lock\lock_config::get_lock_factory('local_studyquestai');
        $lock = $lockfactory->get_lock("sq_decision_{$qreview_id}", 20);
        if (!$lock) {
            throw new \RuntimeException("Could not acquire teacher decision lock for review {$qreview_id}", 409);
        }

        try {
            $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id, 'courseid' => $course_id], '*', MUST_EXIST);
            $qrec = $DB->get_record('studyquestai_questions', ['id' => (int)$rv->questionid], '*', MUST_EXIST);
            $qver = $DB->get_record('studyquestai_qversions', ['id' => (int)$rv->qversionid], '*', MUST_EXIST);
            $doc = $DB->get_record('studyquestai_documents', ['id' => (int)$rv->documentid], '*', MUST_EXIST);

            $orig_options = json_decode((string)$qver->options_json, true) ?: [];
            $ai_prop = json_decode((string)$rv->ai_proposed_correction_json, true) ?: [];
            $edited = is_array($params['edited_question'] ?? null) ? $params['edited_question'] : [];

            $merged_candidate = [
                'question'           => array_key_exists('question', $edited) ? (string)$edited['question']
                    : (isset($ai_prop['question']) ? (string)$ai_prop['question'] : (string)$qver->question_text),
                'options'            => array_key_exists('options', $edited) ? array_values((array)$edited['options'])
                    : (isset($ai_prop['options']) && is_array($ai_prop['options']) ? array_values($ai_prop['options']) : $orig_options),
                'correct'            => array_key_exists('correct', $edited) ? (int)$edited['correct']
                    : (isset($ai_prop['correct']) ? (int)$ai_prop['correct'] : (int)$qver->correct_index),
                'explanation'        => array_key_exists('explanation', $edited) ? (string)$edited['explanation']
                    : (isset($ai_prop['explanation']) ? (string)$ai_prop['explanation'] : (string)$qver->explanation),
                'topic'              => array_key_exists('topic', $edited) ? (string)$edited['topic']
                    : (isset($ai_prop['topic']) && $ai_prop['topic'] !== '' ? (string)$ai_prop['topic'] : (string)($qver->topic_label ?: 'General')),
                'subtopic'           => array_key_exists('subtopic', $edited) ? (string)$edited['subtopic']
                    : (isset($ai_prop['subtopic']) && $ai_prop['subtopic'] !== '' ? (string)$ai_prop['subtopic'] : (string)($qver->subtopic_label ?: 'General')),
                'question_type'      => array_key_exists('question_type', $edited) ? (string)$edited['question_type']
                    : (isset($ai_prop['question_type']) ? (string)$ai_prop['question_type'] : (string)($qver->question_type ?: 'conceptual')),
                'difficulty'         => array_key_exists('difficulty', $edited) ? (string)$edited['difficulty']
                    : (isset($ai_prop['difficulty']) ? (string)$ai_prop['difficulty'] : (string)($qver->difficulty ?: 'medium')),
                'learning_objective' => array_key_exists('learning_objective', $edited) ? (string)$edited['learning_objective']
                    : (isset($ai_prop['learning_objective']) ? (string)$ai_prop['learning_objective'] : (string)$qver->learning_objective),
                'chunk_id'           => $qver->chunk_id,
                'pages'              => array_key_exists('pages', $edited) ? (array)$edited['pages']
                    : (json_decode((string)$qver->source_pages_json, true) ?: []),
                'was_selected'       => (int)$qrec->was_selected,
                'quality_score'      => $qver->quality_score !== null ? (float)$qver->quality_score : 8.0,
            ];

            $now = time();
            $old_status = $rv->review_status;
            $new_review_status = $old_status;
            $policy = regrading_service::POLICY_NO_GRADE_CHANGE;
            $accepted_indices = array_values(array_unique(array_map('intval', $params['accepted_answer_indices'] ?? [])));
            $corrected_qvid = null;
            $replacement_qid = null;
            $replacement_qvid = null;
            $target_mqid = null;
            $unattempted_updates = 0;

            $tx = $DB->start_delegated_transaction();
            try {
                if ($decision === self::DECISION_DEFER) {
                    $rv->teacher_decision = $decision;
                    $rv->teacher_userid = $teacher_userid;
                    $rv->teacher_rationale = $rationale;
                    $rv->teacher_decided_at = $now;
                    $rv->review_status = 'deferred';
                    $rv->timemodified = $now;
                    $DB->update_record('studyquestai_qreviews', $rv);
                    $DB->execute(
                        "UPDATE {studyquestai_challenges} SET status = 'deferred', timemodified = ? WHERE qreviewid = ?",
                        [$now, $qreview_id]
                    );
                    $DB->execute(
                        "UPDATE {studyquestai_responses}
                            SET active_qreviewid = ?, resolution_status = 'deferred_hold', evidence_status = 'pending_review',
                                evidence_exclusion_reason = 'challenge_pending_review', timemodified = ?
                          WHERE courseid = ? AND (qversionid = ? OR original_qversionid = ?) AND (documentid = ? OR documentid IS NULL)
                            AND selected_index IS NOT NULL",
                        [$qreview_id, $now, $course_id, (int)$rv->qversionid, (int)$rv->qversionid, (int)$rv->documentid]
                    );
                    challenge_service::log_audit($course_id, $qreview_id, 'teacher_decision_deferred', $teacher_userid, [
                        'old_status' => $old_status,
                        'new_status' => 'deferred',
                        'details'    => ['rationale' => $rationale],
                    ]);
                    mastery_service::request_course($course_id, 'teacher_resolution');
                $tx->allow_commit();
                    return [
                        'status'        => 'ok',
                        'qreview_id'    => $qreview_id,
                        'decision'      => $decision,
                        'review_status' => 'deferred',
                    ];
                }

            if ($decision === self::DECISION_CONFIRM_VALID) {
                $new_review_status = 'question_verified';
                $policy = regrading_service::POLICY_NO_GRADE_CHANGE;
                question_bank_service::update_question_status($course_id, (int)$qrec->id, 'active');
                question_bank_service::update_doc_association_status($course_id, (int)$doc->id, (int)$qrec->id, 'active', null);
            } elseif ($decision === self::DECISION_APPROVE_KEY_FIX) {
                // Verify stem & options are unchanged; enforce original stem + options even if AI sent them cleanly.
                $cand_stem = array_key_exists('question', $edited) ? (string)$edited['question']
                    : (isset($ai_prop['question']) ? (string)$ai_prop['question'] : null);
                $cand_opts = array_key_exists('options', $edited) ? array_values((array)$edited['options'])
                    : (isset($ai_prop['options']) && is_array($ai_prop['options']) ? array_values($ai_prop['options']) : null);
                if (!regrading_service::is_key_only_compatible((string)$qver->question_text, $orig_options, $cand_stem, $cand_opts)) {
                    throw new \InvalidArgumentException(
                        'Answer-key-only correction cannot change the question stem or option texts. Use "Approve Corrected Version (QV2)" or "Approve Replacement Question" instead.',
                        400
                    );
                }

                // Preserve exact original stem and options array; allow updated key + explanation.
                $key_item = $merged_candidate;
                $key_item['question'] = (string)$qver->question_text;
                $key_item['options'] = $orig_options;
                if ((int)$key_item['correct'] === (int)$qver->correct_index && $key_item['explanation'] === (string)$qver->explanation) {
                    throw new \InvalidArgumentException('Corrected answer key or explanation must differ from the original version.', 400);
                }
                self::validate_mcq_payload($key_item);

                $key_item['question_id'] = (int)$qrec->id;
                $key_item['validation'] = [
                    'decision'  => 'repaired',
                    'reasoning' => 'Instructor-approved answer key fix (Step 9F): ' . ($rationale ?: 'Corrected key verified against archived PDF.'),
                ];
                $persist_res = self::persist_version_or_replacement($course_id, $doc, $key_item);
                $corrected_qvid = (int)$persist_res['qversion_id'];
                $mapped = quiz_mapper::ensure_moodle_question_version($course_id, $corrected_qvid, true);
                $target_mqid = (int)$mapped['moodle_questionid'];
                question_bank_service::update_question_status($course_id, (int)$qrec->id, 'active');

                $unattempted_updates = self::update_unattempted_quiz_slots(
                    $course_id,
                    (int)$doc->id,
                    (int)$rv->qversionid,
                    (int)$qrec->id,
                    $corrected_qvid,
                    $mapped,
                    false
                );

                $policy = regrading_service::POLICY_REGRADE_CORRECTED_KEY;
                $new_review_status = 'corrected';
            } elseif ($decision === self::DECISION_APPROVE_CORRECTED) {
                self::validate_mcq_payload($merged_candidate);
                $key_compat = regrading_service::is_key_only_compatible(
                    (string)$qver->question_text,
                    $orig_options,
                    $merged_candidate['question'],
                    $merged_candidate['options']
                );
                $requested_policy = (string)($params['resolution_policy'] ?? '');
                if ($requested_policy === '') {
                    if (!empty($accepted_indices)) {
                        $requested_policy = regrading_service::POLICY_ACCEPT_MULTIPLE;
                    } elseif (!$key_compat) {
                        $requested_policy = regrading_service::POLICY_INVALIDATE_GRANT_CREDIT;
                    } else {
                        $requested_policy = regrading_service::POLICY_REGRADE_CORRECTED_KEY;
                    }
                }

                if ($requested_policy === regrading_service::POLICY_REGRADE_CORRECTED_KEY && !$key_compat) {
                    throw new \InvalidArgumentException(
                        'Question wording/options changed materially; regrading prior attempts with positional key regrade is blocked. Select accept_multiple_answers, invalidate_grant_credit, neutralize_drop_item, or preserve_grades_exclude_evidence.',
                        400
                    );
                }
                if ($requested_policy === regrading_service::POLICY_ACCEPT_MULTIPLE && empty($accepted_indices)) {
                    $ai_solved = json_decode((string)$rv->ai_solved_indices_json, true) ?: [];
                    $accepted_indices = array_values(array_unique(array_map('intval', $ai_solved)));
                    if (empty($accepted_indices)) {
                        throw new \InvalidArgumentException('Please specify accepted_answer_indices for accept_multiple_answers.', 400);
                    }
                }

                $merged_candidate['question_id'] = (int)$qrec->id;
                $merged_candidate['validation'] = [
                    'decision'  => 'repaired',
                    'reasoning' => 'Instructor-approved corrected version (Step 9F): ' . ($rationale ?: 'Improved clarity/options/grounding.'),
                ];
                $persist_res = self::persist_version_or_replacement($course_id, $doc, $merged_candidate);
                $corrected_qvid = (int)$persist_res['qversion_id'];
                $mapped = quiz_mapper::ensure_moodle_question_version($course_id, $corrected_qvid, true);
                $target_mqid = (int)$mapped['moodle_questionid'];
                question_bank_service::update_question_status($course_id, (int)$qrec->id, 'active');

                $unattempted_updates = self::update_unattempted_quiz_slots(
                    $course_id,
                    (int)$doc->id,
                    (int)$rv->qversionid,
                    (int)$qrec->id,
                    $corrected_qvid,
                    $mapped,
                    false
                );

                $policy = $requested_policy;
                $new_review_status = 'corrected';
            } elseif ($decision === self::DECISION_APPROVE_REPLACEMENT) {
                $repl_item = $merged_candidate;
                self::validate_mcq_payload($repl_item);

                $orig_fp = question_bank_service::compute_content_fingerprint(
                    (string)$qver->question_text,
                    $orig_options,
                    (int)$qver->correct_index
                );
                $new_fp = question_bank_service::compute_content_fingerprint(
                    $repl_item['question'],
                    $repl_item['options'],
                    (int)$repl_item['correct']
                );
                if ($orig_fp === $new_fp) {
                    throw new \InvalidArgumentException(
                        'Replacement question must be distinct from the original defective question.',
                        400
                    );
                }

                // Omit question_id so persist_question_batch creates a NEW persistent replacement entity!
                unset($repl_item['question_id']);
                $repl_item['validation'] = [
                    'decision'  => 'accepted',
                    'reasoning' => 'Instructor-approved replacement question (Step 9F): ' . ($rationale ?: 'Replaced defective item.'),
                ];
                $persist_res = self::persist_version_or_replacement($course_id, $doc, $repl_item);
                $replacement_qid = (int)$persist_res['question_id'];
                $replacement_qvid = (int)$persist_res['qversion_id'];
                if ($replacement_qid === (int)$qrec->id) {
                    throw new \RuntimeException('Replacement question unexpectedly matched original question_id; adjust wording.', 409);
                }

                $mapped = quiz_mapper::ensure_moodle_question_version($course_id, $replacement_qvid, false);

                // Quarantine old defective question globally OR per-document (default global unless scoped to document).
                $qscope = strtolower(trim((string)($params['quarantine_scope'] ?? 'global')));
                $q_reason = $rationale !== '' ? $rationale : 'Replaced due to verified question defect.';
                if ($qscope === 'document') {
                    question_bank_service::update_doc_association_status($course_id, (int)$doc->id, (int)$qrec->id, 'quarantined', $q_reason);
                } else {
                    question_bank_service::update_question_status($course_id, (int)$qrec->id, 'quarantined');
                    question_bank_service::update_doc_association_status($course_id, (int)$doc->id, (int)$qrec->id, 'quarantined', $q_reason);
                }

                // Swap onto unattempted 0-attempt quizzes ONLY (never touch submitted/active attempts' stems!).
                $unattempted_updates = self::update_unattempted_quiz_slots(
                    $course_id,
                    (int)$doc->id,
                    (int)$rv->qversionid,
                    $replacement_qid,
                    $replacement_qvid,
                    $mapped,
                    true
                );

                $requested_policy = (string)($params['resolution_policy'] ?? regrading_service::POLICY_INVALIDATE_GRANT_CREDIT);
                if (!in_array($requested_policy, [
                    regrading_service::POLICY_INVALIDATE_GRANT_CREDIT,
                    regrading_service::POLICY_NEUTRALIZE_DROP_ITEM,
                    regrading_service::POLICY_PRESERVE_EXCLUDE,
                ], true)) {
                    throw new \InvalidArgumentException(
                        "Invalid historical policy '{$requested_policy}' when replacing a defective question.",
                        400
                    );
                }
                $policy = $requested_policy;
                $new_review_status = 'invalidated';
            } elseif ($decision === self::DECISION_APPROVE_METADATA) {
                // Keep exact original stem, options, and correct_index; only update metadata/explanation!
                $meta_item = $merged_candidate;
                $meta_item['question'] = (string)$qver->question_text;
                $meta_item['options'] = $orig_options;
                $meta_item['correct'] = (int)$qver->correct_index;
                $meta_item['question_id'] = (int)$qrec->id;
                $meta_item['validation'] = [
                    'decision'  => 'repaired',
                    'reasoning' => 'Instructor-approved metadata/explanation update (Step 9F): ' . ($rationale ?: 'Updated metadata/explanation.'),
                ];
                $persist_res = self::persist_version_or_replacement($course_id, $doc, $meta_item);
                $corrected_qvid = (int)$persist_res['qversion_id'];
                $mapped = quiz_mapper::ensure_moodle_question_version($course_id, $corrected_qvid, true);
                $unattempted_updates = self::update_unattempted_quiz_slots(
                    $course_id,
                    (int)$doc->id,
                    (int)$rv->qversionid,
                    (int)$qrec->id,
                    $corrected_qvid,
                    $mapped,
                    false
                );

                // Sync response metadata fields cleanly without touching grades!
                $new_topic_info = question_bank_service::resolve_course_topics(
                    $course_id,
                    $meta_item['topic'],
                    $meta_item['subtopic'],
                    (int)$doc->id
                );
                $DB->execute(
                    "UPDATE {studyquestai_responses}
                        SET topicid = ?, subtopicid = ?, question_type = ?, difficulty = ?, learning_objective = ?, timemodified = ?
                      WHERE courseid = ? AND (qversionid = ? OR original_qversionid = ?) AND (documentid = ? OR documentid IS NULL)",
                    [
                        $new_topic_info['topic_id'],
                        $new_topic_info['subtopic_id'],
                        mb_substr($meta_item['question_type'], 0, 50, 'UTF-8'),
                        mb_substr($meta_item['difficulty'], 0, 20, 'UTF-8'),
                        $meta_item['learning_objective'],
                        $now,
                        $course_id,
                        (int)$rv->qversionid,
                        (int)$rv->qversionid,
                        (int)$doc->id,
                    ]
                );

                $policy = regrading_service::POLICY_METADATA_ONLY;
                $new_review_status = 'corrected';
            } elseif (in_array($decision, [self::DECISION_QUARANTINE_GLOBAL, self::DECISION_QUARANTINE_DOCUMENT, self::DECISION_RETIRE_QUESTION], true)) {
                if ($decision === self::DECISION_QUARANTINE_DOCUMENT) {
                    // Quarantine ONLY the document association; preserve question active for other documents!
                    question_bank_service::update_doc_association_status($course_id, (int)$doc->id, (int)$qrec->id, 'quarantined', $rationale);
                    // Only remove unattempted quizzes tied to THIS document.
                    $unattempted_updates = self::remove_from_unattempted_quizzes($course_id, (int)$doc->id, (int)$rv->qversionid);
                } else {
                    $target_bank_status = ($decision === self::DECISION_RETIRE_QUESTION) ? 'retired' : 'quarantined';
                    question_bank_service::update_question_status($course_id, (int)$qrec->id, $target_bank_status);
                    question_bank_service::update_doc_association_status($course_id, (int)$doc->id, (int)$qrec->id, $target_bank_status, $rationale);
                    $unattempted_updates = self::remove_from_unattempted_quizzes($course_id, null, (int)$rv->qversionid);
                }

                $requested_policy = (string)($params['resolution_policy'] ?? regrading_service::POLICY_PRESERVE_EXCLUDE);
                if (!in_array($requested_policy, [
                    regrading_service::POLICY_PRESERVE_EXCLUDE,
                    regrading_service::POLICY_INVALIDATE_GRANT_CREDIT,
                    regrading_service::POLICY_NEUTRALIZE_DROP_ITEM,
                ], true)) {
                    throw new \InvalidArgumentException("Invalid historical policy '{$requested_policy}' for quarantine/retire.", 400);
                }
                $policy = $requested_policy;
                $new_review_status = 'invalidated';
            } elseif ($decision === self::DECISION_REJECT_PROPOSAL) {
                $rej_outcome = strtolower(trim((string)($params['rejection_outcome'] ?? 'valid')));
                if ($rej_outcome === 'quarantine') {
                    question_bank_service::update_question_status($course_id, (int)$qrec->id, 'quarantined');
                    $policy = regrading_service::POLICY_PRESERVE_EXCLUDE;
                } else {
                    question_bank_service::update_question_status($course_id, (int)$qrec->id, 'active');
                    $policy = regrading_service::POLICY_NO_GRADE_CHANGE;
                }
                $new_review_status = 'rejected';
            }

            // Persist teacher decision metadata onto studyquestai_qreviews BEFORE running regrading_service
            // so deferred/post-regrade checks see the exact approved policy & version references.
            $rv->teacher_decision = $decision;
            $rv->teacher_userid = $teacher_userid;
            $rv->teacher_rationale = $rationale !== '' ? $rationale : ($params['grade_comment'] ?? null);
            $rv->teacher_edited_json = !empty($edited) ? json_encode($edited, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
            $rv->teacher_decided_at = $now;
            $rv->resolution_policy = $policy;
            $rv->accepted_answer_indices_json = !empty($accepted_indices)
                ? json_encode($accepted_indices)
                : null;
            $rv->corrected_qversionid = $corrected_qvid;
            $rv->replacement_questionid = $replacement_qid;
            $rv->replacement_qversionid = $replacement_qvid;
            $rv->review_status = $new_review_status;
            $rv->resolved_at = $now;
            $rv->timemodified = $now;
            $DB->update_record('studyquestai_qreviews', $rv);

            // Cancel any open background investigation jobs if resolved manually!
            if ($decision !== self::DECISION_DEFER && class_exists('\local_studyquestai\local\investigation_queue_service')) {
                investigation_queue_service::cancel_open_jobs_for_review(
                    $qreview_id,
                    "Superseded by teacher decision: {$decision}"
                );
            }

            // Sync challenge display statuses immediately inside same lifecycle step.
            $DB->execute(
                "UPDATE {studyquestai_challenges} SET status = ?, resolved_at = COALESCE(resolved_at, ?), timemodified = ? WHERE qreviewid = ?",
                [$new_review_status, $now, $now, $qreview_id]
            );

            $allow_cli_rollback = (defined('CLI_SCRIPT') || defined('PHPUNIT_TEST')) && !empty($params['test_force_rollback_exception']);
            $regrade_res = regrading_service::apply_historical_resolution(
                $course_id,
                $qreview_id,
                $policy,
                $teacher_userid,
                [
                    'target_qversion_id'            => $corrected_qvid,
                    'target_moodle_questionid'      => $target_mqid,
                    'accepted_answer_indices'       => $accepted_indices,
                    'grade_comment'                 => $rationale !== '' ? $rationale : ("Approved decision: {$decision}"),
                    'test_force_rollback_exception' => $allow_cli_rollback,
                ]
            );

            challenge_service::log_audit($course_id, $qreview_id, 'teacher_decision_' . $decision, $teacher_userid, [
                'old_status'     => $old_status,
                'new_status'     => $new_review_status,
                'new_qversionid' => $corrected_qvid ?: $replacement_qvid,
                'details'        => [
                    'decision'                => $decision,
                    'policy'                  => $policy,
                    'rationale'               => $rationale,
                    'corrected_qversionid'    => $corrected_qvid,
                    'replacement_questionid'  => $replacement_qid,
                    'replacement_qversionid'  => $replacement_qvid,
                    'unattempted_updated'     => $unattempted_updates,
                    'regrade_summary'         => $regrade_res['summary'] ?? null,
                ],
            ]);

                mastery_service::request_course($course_id, 'teacher_resolution');
                $tx->allow_commit();
            } catch (\Throwable $e) {
                $tx->rollback($e);
            }

            return [
                'status'                   => 'ok',
                'qreview_id'               => $qreview_id,
                'decision'                 => $decision,
                'review_status'            => $new_review_status,
                'resolution_policy'        => $policy,
                'corrected_qversionid'     => $corrected_qvid,
                'replacement_questionid'   => $replacement_qid,
                'replacement_qversionid'   => $replacement_qvid,
                'unattempted_updated'      => $unattempted_updates,
                'regrade_result'           => $regrade_res,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Persist a corrected version (`QV2` when `$item['question_id']` is set) or a brand-new
     * replacement question cleanly through Step 6's `question_bank_service::persist_question_batch()`.
     */
    protected static function persist_version_or_replacement(int $course_id, \stdClass $doc, array $item): array {
        $batch = [
            'course_id'    => $course_id,
            'folder_id'    => (int)$doc->folderid,
            'filename'     => (string)$doc->filename,
            'content_hash' => (string)$doc->contenthash,
            'filesize'     => (int)$doc->filesize,
            'questions'    => [$item],
        ];
        $res = question_bank_service::persist_question_batch($batch);
        if (empty($res['questions'][0])) {
            throw new \RuntimeException('Failed to persist question version via question_bank_service');
        }
        return $res['questions'][0];
    }

    /**
     * Update ONLY unattempted (`0` non-preview attempts) published assessments containing
     * `$old_qversion_id` onto the corrected version or replacement question.
     * NEVER modifies quizzes that already have student attempts.
     */
    protected static function update_unattempted_quiz_slots(
        int $course_id,
        int $document_id,
        int $old_qversion_id,
        int $new_question_id,
        int $new_qversion_id,
        array $mapped,
        bool $is_replacement
    ): int {
        global $DB;

        $sql = "SELECT aq.id AS aq_id, aq.assessmentid, aq.quiz_slot_id, aq.slot_number,
                       a.quiz_id, a.quiz_cmid
                  FROM {studyquestai_assessments} a
                  JOIN {studyquestai_assessment_questions} aq ON aq.assessmentid = a.id
                 WHERE a.courseid = :cid
                   AND a.documentid = :docid
                   AND aq.qversionid = :oldqvid
                   AND a.quiz_id IS NOT NULL
                   AND NOT EXISTS (
                       SELECT 1 FROM {quiz_attempts} qa
                        WHERE qa.quiz = a.quiz_id AND qa.preview = 0
                   )";
        $rows = $DB->get_records_sql($sql, [
            'cid'     => $course_id,
            'docid'   => $document_id,
            'oldqvid' => $old_qversion_id,
        ]);

        $updated = 0;
        foreach ($rows as $row) {
            $cmid = (int)$row->quiz_cmid;
            $modcontext = $cmid > 0 ? \context_module::instance($cmid) : null;
            if (!$modcontext) {
                $cm = get_coursemodule_from_instance('quiz', (int)$row->quiz_id, $course_id, false, IGNORE_MISSING);
                $modcontext = $cm ? \context_module::instance((int)$cm->id) : null;
            }
            if (!$modcontext) {
                continue;
            }

            $qref = $DB->get_record('question_references', [
                'usingcontextid' => $modcontext->id,
                'component'      => 'mod_quiz',
                'questionarea'   => 'slot',
                'itemid'         => (int)$row->quiz_slot_id,
            ]);
            if (!$qref) {
                continue;
            }

            if ($is_replacement) {
                // Skip slot swap cleanly if that exact QBE is already used elsewhere in the same quiz.
                $dup_in_quiz = $DB->record_exists_sql(
                    "SELECT 1
                       FROM {question_references} qr
                       JOIN {quiz_slots} qs ON qs.id = qr.itemid
                      WHERE qs.quizid = ? AND qr.questionbankentryid = ? AND qr.id <> ?",
                    [(int)$row->quiz_id, (int)$mapped['moodle_qbankentryid'], (int)$qref->id]
                );
                if ($dup_in_quiz) {
                    continue;
                }
                $qref->questionbankentryid = (int)$mapped['moodle_qbankentryid'];
            }
            $qref->version = (int)$mapped['moodle_version'];
            $DB->update_record('question_references', $qref);

            $aq = $DB->get_record('studyquestai_assessment_questions', ['id' => (int)$row->aq_id]);
            if ($aq) {
                $aq->questionid = $new_question_id;
                $aq->qversionid = $new_qversion_id;
                $aq->moodle_questionid = (int)$mapped['moodle_questionid'];
                $DB->update_record('studyquestai_assessment_questions', $aq);
            }
            $updated++;
        }

        return $updated;
    }

    /**
     * Remove a quarantined/retired question from unattempted 0-attempt published quizzes
     * (either scoped to a single `$document_id` or across the whole course when null).
     */
    protected static function remove_from_unattempted_quizzes(
        int $course_id,
        ?int $document_id,
        int $old_qversion_id
    ): int {
        global $DB;

        $doc_clause = $document_id ? " AND a.documentid = :docid" : "";
        $params = ['cid' => $course_id, 'oldqvid' => $old_qversion_id];
        if ($document_id) {
            $params['docid'] = $document_id;
        }

        $sql = "SELECT aq.id AS aq_id, aq.assessmentid, aq.slot_number, a.quiz_id, a.actual_count
                  FROM {studyquestai_assessments} a
                  JOIN {studyquestai_assessment_questions} aq ON aq.assessmentid = a.id
                 WHERE a.courseid = :cid
                   {$doc_clause}
                   AND aq.qversionid = :oldqvid
                   AND a.quiz_id IS NOT NULL
                   AND NOT EXISTS (
                       SELECT 1 FROM {quiz_attempts} qa
                        WHERE qa.quiz = a.quiz_id AND qa.preview = 0
                   )";
        $rows = $DB->get_records_sql($sql, $params);
        $removed = 0;

        foreach ($rows as $row) {
            $quizid = (int)$row->quiz_id;
            $slot_count = $DB->count_records('quiz_slots', ['quizid' => $quizid]);
            if ($slot_count <= 1) {
                // Keep structural validity on single-slot quiz by zeroing maxmark instead of deleting last slot.
                $DB->set_field('quiz_slots', 'maxmark', 0.0, ['quizid' => $quizid, 'slot' => (int)$row->slot_number]);
                $gradecalc = \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator();
                $gradecalc->recompute_quiz_sumgrades();
                continue;
            }

            $settings = \mod_quiz\quiz_settings::create($quizid);
            $structure = $settings->get_structure();
            $removed_slot = (int)$row->slot_number;
            $structure->remove_slot($removed_slot);
            $settings->get_grade_calculator()->recompute_quiz_sumgrades();

            $DB->delete_records('studyquestai_assessment_questions', ['id' => (int)$row->aq_id]);
            $DB->execute(
                "UPDATE {studyquestai_assessment_questions}
                    SET slot_number = slot_number - 1
                  WHERE assessmentid = ? AND slot_number > ?",
                [(int)$row->assessmentid, $removed_slot]
            );
            $DB->set_field('studyquestai_assessments', 'actual_count', max(0, (int)$row->actual_count - 1), [
                'id' => (int)$row->assessmentid,
            ]);
            $removed++;
        }

        return $removed;
    }
}
