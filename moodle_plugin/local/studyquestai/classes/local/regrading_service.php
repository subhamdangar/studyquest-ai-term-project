<?php
/**
 * Controlled Historical Regrading & Evidence Synchronization Service (Step 9G) for StudyQuest AI.
 *
 * Handles:
 *   - Discovering ALL affected students, quizzes, finished attempts, active attempts, and
 *     unattempted quizzes across a course for a consolidated `(qversionid, documentid, doc_version)`
 *   - Simulating exact impact preview (increases, decreases, unchanged, unanswered, active deferred,
 *     and evidence transitions) before any teacher decision is committed
 *   - Applying fair, idempotent, lock-protected, transactionally atomic Moodle regrades across ALL
 *     affected attempts using Moodle 4.4's native question_engine and mod_quiz grade_calculator APIs
 *   - Deferred reconciliation when active (`inprogress`/`overdue`) attempts complete
 *   - Synchronizing `studyquestai_responses`, `studyquestai_challenges`, `studyquestai_regrade_items`,
 *     and immutable `studyquestai_review_audit` trails
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/engine/lib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

class regrading_service {

    public const POLICY_NO_GRADE_CHANGE         = 'no_grade_change';
    public const POLICY_REGRADE_CORRECTED_KEY   = 'regrade_corrected_key';
    public const POLICY_ACCEPT_MULTIPLE         = 'accept_multiple_answers';
    public const POLICY_INVALIDATE_GRANT_CREDIT = 'invalidate_grant_credit';
    public const POLICY_NEUTRALIZE_DROP_ITEM    = 'neutralize_drop_item';
    public const POLICY_PRESERVE_EXCLUDE        = 'preserve_grades_exclude_evidence';
    public const POLICY_METADATA_ONLY           = 'metadata_only_sync';

    public const ALL_POLICIES = [
        self::POLICY_NO_GRADE_CHANGE         => 'Keep grades unchanged (release valid evidence)',
        self::POLICY_REGRADE_CORRECTED_KEY   => 'Regrade attempts against corrected answer key',
        self::POLICY_ACCEPT_MULTIPLE         => 'Accept multiple defensible options (full credit for any approved option)',
        self::POLICY_INVALIDATE_GRANT_CREDIT => 'Invalidate item and grant full credit to affected attempts (exclude mastery evidence)',
        self::POLICY_NEUTRALIZE_DROP_ITEM    => 'Neutralize / drop item weight from quiz sumgrades (exclude mastery evidence)',
        self::POLICY_PRESERVE_EXCLUDE        => 'Preserve historical grades as administered; exclude mastery evidence',
        self::POLICY_METADATA_ONLY           => 'Update metadata/explanation only without grade change',
    ];

    /**
     * Normalize string text conservatively for key-only vs material wording comparison.
     */
    public static function normalize_text_for_comparison(?string $text): string {
        $s = trim(preg_replace('/\s+/u', ' ', (string)$text));
        return \core_text::strtolower($s);
    }

    /**
     * Check whether two question payloads share the exact same stem and 4 ordered options
     * (so positional answer-key regrading against historical shuffled attempts is safe).
     */
    public static function is_key_only_compatible(
        string $orig_stem,
        array $orig_options,
        ?string $new_stem,
        ?array $new_options
    ): bool {
        if ($new_stem !== null && self::normalize_text_for_comparison($orig_stem) !== self::normalize_text_for_comparison($new_stem)) {
            return false;
        }
        if ($new_options !== null) {
            if (!is_array($new_options) || count($orig_options) !== 4 || count($new_options) !== 4) {
                return false;
            }
            $orig_vals = array_values($orig_options);
            $new_vals = array_values($new_options);
            for ($i = 0; $i < 4; $i++) {
                if (self::normalize_text_for_comparison((string)$orig_vals[$i]) !== self::normalize_text_for_comparison((string)$new_vals[$i])) {
                    return false;
                }
            }
        }
        return count($orig_options) === 4;
    }

    /**
     * Discover ALL affected student attempt slots and unattempted quizzes in a course
     * for a consolidated review record (`studyquestai_qreviews`).
     *
     * @return array {
     *   attempts: array of stdClass/array entries keyed by questionattemptid,
     *   unattempted_quizzes: array of unattempted assessment/quiz records,
     *   distinct_students: int[]
     * }
     */
    public static function find_affected_slot_instances(int $course_id, \stdClass $qreview): array {
        global $DB;

        $qvid = (int)$qreview->qversionid;
        $docid = (int)$qreview->documentid;

        // 1. Primary source: assessment_questions + quiz_attempts + question_attempts across ALL students in course.
        $sql1 = "SELECT qatt.id AS questionattemptid,
                        qatt.questionusageid,
                        qatt.slot AS slot_number,
                        qatt.questionid AS current_moodle_questionid,
                        qatt.maxmark AS current_maxmark,
                        qatt.flagged,
                        qa.id AS quizattemptid,
                        qa.quiz AS quizid,
                        qa.userid,
                        qa.attempt AS attempt_number,
                        qa.state AS attempt_state,
                        qa.uniqueid,
                        qa.timefinish,
                        qz.name AS quiz_name,
                        a.id AS assessmentid,
                        a.quiz_cmid,
                        a.documentid,
                        a.doc_version,
                        aq.questionid AS sq_questionid,
                        aq.qversionid AS aq_qversionid,
                        u.username, u.firstname, u.lastname
                   FROM {studyquestai_assessments} a
                   JOIN {studyquestai_assessment_questions} aq ON aq.assessmentid = a.id
                   JOIN {quiz} qz ON qz.id = a.quiz_id AND qz.course = a.courseid
                   JOIN {quiz_attempts} qa ON qa.quiz = qz.id AND qa.preview = 0
                   JOIN {question_attempts} qatt ON qatt.questionusageid = qa.uniqueid AND qatt.slot = aq.slot_number
                   JOIN {user} u ON u.id = qa.userid
                  WHERE a.courseid = :cid
                    AND a.documentid = :docid
                    AND aq.qversionid = :qvid
               ORDER BY qa.userid ASC, qa.quiz ASC, qa.attempt ASC, qatt.slot ASC";

        $rows1 = $DB->get_records_sql($sql1, [
            'cid'   => $course_id,
            'docid' => $docid,
            'qvid'  => $qvid,
        ]);

        // 2. Secondary source: studyquestai_responses (catches Round 2 or regraded versions where original_qversionid = :qvid
        //    even if an earlier migration altered mapping metadata).
        $sql2 = "SELECT qatt.id AS questionattemptid,
                        qatt.questionusageid,
                        qatt.slot AS slot_number,
                        qatt.questionid AS current_moodle_questionid,
                        qatt.maxmark AS current_maxmark,
                        qatt.flagged,
                        qa.id AS quizattemptid,
                        qa.quiz AS quizid,
                        qa.userid,
                        qa.attempt AS attempt_number,
                        qa.state AS attempt_state,
                        qa.uniqueid,
                        qa.timefinish,
                        qz.name AS quiz_name,
                        r.assessmentid,
                        r.quizcmid AS quiz_cmid,
                        r.documentid,
                        r.doc_version,
                        r.questionid AS sq_questionid,
                        COALESCE(r.original_qversionid, r.qversionid) AS aq_qversionid,
                        u.username, u.firstname, u.lastname
                   FROM {studyquestai_responses} r
                   JOIN {quiz_attempts} qa ON qa.id = r.quizattemptid AND qa.preview = 0
                   JOIN {quiz} qz ON qz.id = qa.quiz AND qz.course = r.courseid
                   JOIN {question_attempts} qatt ON qatt.id = r.questionattemptid
                   JOIN {user} u ON u.id = qa.userid
                  WHERE r.courseid = :cid
                    AND (r.qversionid = :qvid1 OR r.original_qversionid = :qvid2)
                    AND (r.documentid = :docid OR r.documentid IS NULL)
               ORDER BY qa.userid ASC, qa.quiz ASC, qa.attempt ASC, qatt.slot ASC";

        $rows2 = $DB->get_records_sql($sql2, [
            'cid'   => $course_id,
            'qvid1' => $qvid,
            'qvid2' => $qvid,
            'docid' => $docid,
        ]);

        $merged = [];
        foreach (array_merge(array_values($rows1), array_values($rows2)) as $rec) {
            $qatt_id = (int)$rec->questionattemptid;
            if (!isset($merged[$qatt_id])) {
                $merged[$qatt_id] = $rec;
            }
        }

        // Preload any existing response rows for quick enrichment.
        $resp_by_qatt = [];
        if (!empty($merged)) {
            list($in_sql, $in_params) = $DB->get_in_or_equal(array_keys($merged), SQL_PARAMS_NAMED, 'qatt');
            $resps = $DB->get_records_select('studyquestai_responses', "questionattemptid $in_sql", $in_params);
            foreach ($resps as $r) {
                $resp_by_qatt[(int)$r->questionattemptid] = $r;
            }
        }

        // 3. Unattempted published assessments containing this qversionid under this course/document.
        $sql_unatt = "SELECT a.id AS assessmentid,
                             a.userid,
                             a.quiz_id AS quizid,
                             a.quiz_cmid,
                             a.status AS assessment_status,
                             qz.name AS quiz_name,
                             aq.id AS aq_id,
                             aq.quiz_slot_id,
                             aq.slot_number,
                             aq.moodle_questionid
                        FROM {studyquestai_assessments} a
                        JOIN {studyquestai_assessment_questions} aq ON aq.assessmentid = a.id
                        JOIN {quiz} qz ON qz.id = a.quiz_id AND qz.course = a.courseid
                       WHERE a.courseid = :cid
                         AND a.documentid = :docid
                         AND aq.qversionid = :qvid
                         AND a.quiz_id IS NOT NULL
                         AND NOT EXISTS (
                             SELECT 1 FROM {quiz_attempts} qa
                              WHERE qa.quiz = a.quiz_id AND qa.preview = 0
                         )";
        $unattempted = array_values($DB->get_records_sql($sql_unatt, [
            'cid'   => $course_id,
            'docid' => $docid,
            'qvid'  => $qvid,
        ]));

        $distinct_students = [];
        foreach ($merged as $rec) {
            $distinct_students[(int)$rec->userid] = true;
            $rec->existing_response = $resp_by_qatt[(int)$rec->questionattemptid] ?? null;
        }

        return [
            'attempts'            => $merged,
            'unattempted_quizzes' => $unattempted,
            'distinct_students'   => array_keys($distinct_students),
        ];
    }

    /**
     * Decode canonical 0-based choice index `[0..3]` for a live `question_attempt`
     * cleanly from `_order`, `answer`, and `studyquestai_moodle_qmap` (falling back
     * to `question_answers ORDER BY id ASC`).
     */
    public static function decode_attempt_canonical_choice(
        \question_attempt $qa,
        ?\stdClass $existing_resp = null,
        ?int $fallback_qversion_id = null
    ): array {
        global $DB;

        $step_info = response_service::resolve_authoritative_grading_step($qa);
        $raw_order = response_service::resolve_latest_qt_var($qa, '_order');
        $raw_answer = response_service::resolve_latest_qt_var($qa, 'answer');

        $ans_trimmed = $raw_answer !== null ? trim($raw_answer) : null;
        $has_selection = ($ans_trimmed !== null && $ans_trimmed !== '' && $ans_trimmed !== '-1' && preg_match('/^\d+$/', $ans_trimmed));
        $is_unanswered = ($step_info['is_gave_up'] || in_array($step_info['state'], ['gaveup', 'mangaveup'], true) || !$has_selection);

        $canon_idx = null;
        $sel_idx = $has_selection ? (int)$ans_trimmed : null;

        if (!$is_unanswered && $sel_idx !== null && $raw_order !== null && trim($raw_order) !== '') {
            $order_ids = array_map('intval', array_map('trim', explode(',', trim($raw_order))));
            if (isset($order_ids[$sel_idx])) {
                $sel_ans_id = (int)$order_ids[$sel_idx];
                $mqid = (int)$qa->get_question_id();

                $qmap = $DB->get_record('studyquestai_moodle_qmap', ['moodle_questionid' => $mqid], '*', IGNORE_MULTIPLE);
                if (!$qmap && $fallback_qversion_id) {
                    $qmap = $DB->get_record('studyquestai_moodle_qmap', ['qversionid' => $fallback_qversion_id], '*', IGNORE_MULTIPLE);
                }

                $canonical_ids = [];
                if ($qmap && !empty($qmap->moodle_answerids_json)) {
                    $dec = json_decode((string)$qmap->moodle_answerids_json, true);
                    if (is_array($dec) && count($dec) === 4) {
                        $canonical_ids = array_map('intval', $dec);
                    }
                }
                if (count($canonical_ids) !== 4) {
                    $ans_rows = $DB->get_records('question_answers', ['question' => $mqid], 'id ASC', 'id');
                    $canonical_ids = array_values(array_map(static fn($r) => (int)$r->id, $ans_rows));
                }

                $found = array_search($sel_ans_id, $canonical_ids, true);
                if ($found !== false) {
                    $canon_idx = (int)$found;
                }
            }
        }

        if ($canon_idx === null && !$is_unanswered && $existing_resp && $existing_resp->canonical_answer_index !== null) {
            $canon_idx = (int)$existing_resp->canonical_answer_index;
        }

        return [
            'step_info'     => $step_info,
            'is_unanswered' => $is_unanswered,
            'selected_idx'  => $sel_idx,
            'canonical_idx' => $canon_idx,
        ];
    }

    /**
     * Compute read-only impact preview for all compatible resolution policies across EVERY
     * affected student attempt & unattempted quiz in the course.
     */
    public static function compute_impact_preview(int $course_id, int $qreview_id, ?array $candidate = null): array {
        global $DB;

        $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id, 'courseid' => $course_id]);
        if (!$rv) {
            return ['status' => 'error', 'error' => 'Review record not found'];
        }
        $qver = $DB->get_record('studyquestai_qversions', ['id' => (int)$rv->qversionid]);
        if (!$qver) {
            return ['status' => 'error', 'error' => 'Question version not found'];
        }

        $orig_options = json_decode((string)$qver->options_json, true) ?: [];
        $orig_correct = (int)$qver->correct_index;

        // Derive candidate parameters from override or AI proposal / teacher edits.
        $ai_prop = json_decode((string)$rv->ai_proposed_correction_json, true);
        $teacher_ed = json_decode((string)$rv->teacher_edited_json, true);
        $ai_solved = json_decode((string)$rv->ai_solved_indices_json, true) ?: [];

        $cand_stem = $candidate['question']
            ?? ($teacher_ed['question'] ?? ($ai_prop['question'] ?? null));
        $cand_options = $candidate['options']
            ?? ($teacher_ed['options'] ?? ($ai_prop['options'] ?? null));
        $cand_correct = array_key_exists('correct', (array)$candidate)
            ? $candidate['correct']
            : ($teacher_ed['correct'] ?? ($ai_prop['correct'] ?? (!empty($ai_solved) && count($ai_solved) === 1 ? (int)$ai_solved[0] : null)));
        if ($cand_correct !== null) {
            $cand_correct = (int)$cand_correct;
        }

        $cand_accepted = $candidate['accepted_answer_indices']
            ?? ($teacher_ed['accepted_answer_indices'] ?? (json_decode((string)$rv->accepted_answer_indices_json, true) ?: (count($ai_solved) >= 1 ? array_values(array_map('intval', $ai_solved)) : [])));

        $key_only_compat = self::is_key_only_compatible(
            (string)$qver->question_text,
            $orig_options,
            $cand_stem !== null ? (string)$cand_stem : null,
            is_array($cand_options) ? $cand_options : null
        );
        $can_regrade_key = $key_only_compat && $cand_correct !== null && $cand_correct >= 0 && $cand_correct <= 3;

        $found = self::find_affected_slot_instances($course_id, $rv);
        $instances = $found['attempts'];
        $unattempted = $found['unattempted_quizzes'];

        $finished_rows = [];
        $active_count = 0;
        $abandoned_count = 0;
        $quiz_buckets = [];

        $quba_cache = [];
        foreach ($instances as $inst) {
            $qid = (int)$inst->quizid;
            if (!isset($quiz_buckets[$qid])) {
                $quiz_buckets[$qid] = [
                    'quiz_id'           => $qid,
                    'quiz_name'         => format_string($inst->quiz_name),
                    'userid'            => (int)$inst->userid,
                    'student_name'      => trim($inst->firstname . ' ' . $inst->lastname),
                    'finished_attempts' => 0,
                    'active_attempts'   => 0,
                    'unattempted'       => false,
                ];
            }

            if (in_array($inst->attempt_state, ['inprogress', 'overdue'], true)) {
                $active_count++;
                $quiz_buckets[$qid]['active_attempts']++;
                continue;
            }
            if ($inst->attempt_state !== 'finished') {
                $abandoned_count++;
                continue;
            }

            $quiz_buckets[$qid]['finished_attempts']++;
            $uniqueid = (int)$inst->uniqueid;
            if (!isset($quba_cache[$uniqueid])) {
                $quba_cache[$uniqueid] = \question_engine::load_questions_usage_by_activity($uniqueid);
            }
            $qa = $quba_cache[$uniqueid]->get_question_attempt((int)$inst->slot_number);
            $dec = self::decode_attempt_canonical_choice($qa, $inst->existing_response, (int)$rv->qversionid);

            $finished_rows[] = [
                'inst'          => $inst,
                'orig_fraction' => $dec['step_info']['fraction'],
                'max_mark'      => (float)$qa->get_max_mark(),
                'is_unanswered' => $dec['is_unanswered'],
                'canon_idx'     => $dec['canonical_idx'],
            ];
        }

        foreach ($unattempted as $ua) {
            $qid = (int)$ua->quizid;
            if (!isset($quiz_buckets[$qid])) {
                $quiz_buckets[$qid] = [
                    'quiz_id'           => $qid,
                    'quiz_name'         => format_string($ua->quiz_name),
                    'userid'            => (int)$ua->userid,
                    'student_name'      => null,
                    'finished_attempts' => 0,
                    'active_attempts'   => 0,
                    'unattempted'       => true,
                ];
            }
        }

        $simulate_policy = static function (
            bool $compatible,
            ?string $incompat_reason,
            callable $target_fn,
            string $evidence_mode,
            string $consequence_note
        ) use ($finished_rows, $active_count): array {
            $inc = 0;
            $dec = 0;
            $same = 0;
            $unans = 0;
            $ev_elig = 0;
            $ev_excl = 0;
            foreach ($finished_rows as $fr) {
                if ($fr['is_unanswered']) {
                    $unans++;
                    if ($target_fn($fr) === 'credit_unanswered') {
                        $old_f = (float)($fr['orig_fraction'] ?? 0.0);
                        if ($old_f < 0.9999) {
                            $inc++;
                        } else {
                            $same++;
                        }
                    } else {
                        $same++;
                    }
                    $ev_excl++;
                    continue;
                }
                $old_f = (float)($fr['orig_fraction'] ?? 0.0);
                $new_f = $target_fn($fr);
                if ($new_f > $old_f + 0.0001) {
                    $inc++;
                } elseif ($new_f < $old_f - 0.0001) {
                    $dec++;
                } else {
                    $same++;
                }
                if ($evidence_mode === 'excluded') {
                    $ev_excl++;
                } else {
                    $ev_elig++;
                }
            }
            return [
                'compatible'                 => $compatible,
                'incompatibility_reason'     => $incompat_reason,
                'score_increases_count'      => $inc,
                'score_decreases_count'      => $dec,
                'score_unchanged_count'      => $same,
                'unanswered_unchanged_count' => $unans,
                'active_deferred_count'      => $active_count,
                'evidence_eligible_count'    => $ev_elig,
                'evidence_excluded_count'    => $ev_excl,
                'consequence_note'           => $consequence_note,
            ];
        };

        $simulations = [
            self::POLICY_NO_GRADE_CHANGE => $simulate_policy(
                true,
                null,
                static fn($fr) => (float)($fr['orig_fraction'] ?? 0.0),
                'eligible',
                'No quiz scores change. Existing answered responses become eligible mastery evidence.'
            ),
            self::POLICY_REGRADE_CORRECTED_KEY => $simulate_policy(
                $can_regrade_key,
                $can_regrade_key ? null : ($key_only_compat
                    ? 'A valid corrected answer index (0-3) is required for answer-key regrading.'
                    : 'Question stem or option texts changed materially; positional answer-key regrading cannot be applied to prior attempts.'),
                static fn($fr) => ($cand_correct !== null && $fr['canon_idx'] === $cand_correct) ? 1.0 : 0.0,
                'eligible',
                'Regrades all finished affected attempts against the corrected key (increases & decreases) and marks answered evidence eligible.'
            ),
            self::POLICY_ACCEPT_MULTIPLE => $simulate_policy(
                !empty($cand_accepted),
                !empty($cand_accepted) ? null : 'Specify one or more accepted option indices.',
                static fn($fr) => ($fr['canon_idx'] !== null && in_array((int)$fr['canon_idx'], $cand_accepted, true)) ? 1.0 : 0.0,
                'eligible',
                'Grants full credit to students selecting any approved defensible option without altering historical wording.'
            ),
            self::POLICY_INVALIDATE_GRANT_CREDIT => $simulate_policy(
                true,
                null,
                static fn($fr) => $fr['is_unanswered'] ? 'credit_unanswered' : 1.0,
                'excluded',
                'Compensates finished attempts with full credit for the defective item while keeping mastery evidence strictly excluded.'
            ),
            self::POLICY_NEUTRALIZE_DROP_ITEM => $simulate_policy(
                true,
                null,
                static fn($fr) => 0.0,
                'excluded',
                'Drops slot weight to 0 and recomputes quiz sumgrades so unaffected questions determine percentage; mastery evidence excluded.'
            ),
            self::POLICY_PRESERVE_EXCLUDE => $simulate_policy(
                true,
                null,
                static fn($fr) => (float)($fr['orig_fraction'] ?? 0.0),
                'excluded',
                'Leaves historical student scores untouched while quarantining future delivery and excluding mastery evidence.'
            ),
            self::POLICY_METADATA_ONLY => $simulate_policy(
                $key_only_compat,
                $key_only_compat ? null : 'Metadata/explanation sync only applies when stem and options are unchanged.',
                static fn($fr) => (float)($fr['orig_fraction'] ?? 0.0),
                'eligible',
                'Updates topic/explanation/version safely for future learners without altering historical scores.'
            ),
        ];

        return [
            'status'                     => 'ok',
            'qreview_id'                 => $qreview_id,
            'affected_students_count'    => count($found['distinct_students']),
            'affected_attempts_count'    => count($finished_rows) + $active_count,
            'finished_attempts_count'    => count($finished_rows),
            'active_attempts_count'      => $active_count,
            'abandoned_attempts_count'   => $abandoned_count,
            'unattempted_quizzes_count'  => count($unattempted),
            'key_only_compatible'        => $can_regrade_key,
            'candidate_correct_index'    => $cand_correct,
            'candidate_accepted_indices' => $cand_accepted,
            'affected_quizzes'           => array_values($quiz_buckets),
            'policy_simulations'         => $simulations,
        ];
    }

    /**
     * Execute an approved historical regrading & evidence synchronization policy
     * across ALL affected attempts in the course under locking & transaction safety.
     *
     * Options:
     *   - target_qversion_id (?int)            : corrected qversionid (required for regrade_corrected_key)
     *   - target_moodle_questionid (?int)      : optional pre-resolved Moodle questionid
     *   - accepted_answer_indices (?int[])     : canonical option indices for accept_multiple_answers
     *   - grade_comment (?string)              : Moodle manual grading / audit note
     *   - force_reapply (bool)                 : re-execute even if regrade_items row says applied
     *   - test_force_rollback_exception (bool) : throw mid-tx strictly for Step 9H rollback testing
     */
    public static function apply_historical_resolution(
        int $course_id,
        int $qreview_id,
        string $policy,
        int $actor_userid,
        array $opts = []
    ): array {
        global $DB;

        if (!array_key_exists($policy, self::ALL_POLICIES)) {
            throw new \InvalidArgumentException("Unsupported resolution policy '{$policy}'", 400);
        }

        $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id, 'courseid' => $course_id], '*', MUST_EXIST);

        $lockfactory = \core\lock\lock_config::get_lock_factory('local_studyquestai');
        $lock = $lockfactory->get_lock("sq_regrade_{$qreview_id}", 20);
        if (!$lock) {
            throw new \RuntimeException("Could not acquire regrade lock for review {$qreview_id}", 409);
        }

        try {
            $otherq = null;
            $target_qversion_id = !empty($opts['target_qversion_id']) ? (int)$opts['target_qversion_id'] : null;

            if ($policy === self::POLICY_REGRADE_CORRECTED_KEY) {
                if (!$target_qversion_id) {
                    throw new \InvalidArgumentException('target_qversion_id is required for regrade_corrected_key', 400);
                }
                $target_mqid = !empty($opts['target_moodle_questionid']) ? (int)$opts['target_moodle_questionid'] : 0;
                if ($target_mqid <= 0) {
                    $mapped = quiz_mapper::ensure_moodle_question_version($course_id, $target_qversion_id, true);
                    $target_mqid = (int)$mapped['moodle_questionid'];
                }
                $otherq = \question_bank::load_question($target_mqid);
            }

            $accepted_indices = array_values(array_unique(array_map('intval', $opts['accepted_answer_indices'] ?? [])));
            if ($policy === self::POLICY_ACCEPT_MULTIPLE && empty($accepted_indices)) {
                throw new \InvalidArgumentException('accepted_answer_indices must be non-empty for accept_multiple_answers', 400);
            }

            $found = self::find_affected_slot_instances($course_id, $rv);
            $instances = $found['attempts'];

            $now = time();
            $force_reapply = !empty($opts['force_reapply']);
            $grade_comment = trim((string)($opts['grade_comment'] ?? 'Resolved via StudyQuest AI Instructor Question Review.'));

            $touched_quizzes = [];
            $regraded_quizattempt_ids = [];
            $slot_maxmark_changed_quizids = [];
            $counts = [
                'affected_students' => count($found['distinct_students']),
                'affected_attempts' => 0,
                'regraded_count'    => 0,
                'unchanged_count'   => 0,
                'already_applied'   => 0,
                'deferred_count'    => 0,
                'skipped_abandoned' => 0,
                'score_increases'   => 0,
                'score_decreases'   => 0,
            ];

            $transaction = $DB->start_delegated_transaction();
            try {
                foreach ($instances as $inst) {
                    $qatt_id = (int)$inst->questionattemptid;
                    $quizattempt_id = (int)$inst->quizattemptid;
                    $quiz_id = (int)$inst->quizid;
                    $slot = (int)$inst->slot_number;

                    if (in_array($inst->attempt_state, ['inprogress', 'overdue'], true)) {
                        $counts['affected_attempts']++;
                        $counts['deferred_count']++;
                        self::record_deferred_regrade_item(
                            $rv,
                            $inst,
                            $policy,
                            $target_qversion_id,
                            'Attempt is currently in progress; deferred until completion.',
                            $now
                        );
                        if ($inst->existing_response) {
                            $DB->execute(
                                "UPDATE {studyquestai_responses}
                                    SET active_qreviewid = ?, resolution_status = 'deferred_hold', evidence_status = 'pending_review',
                                        evidence_exclusion_reason = 'challenge_pending_review', timemodified = ?
                                  WHERE id = ?",
                                [$qreview_id, $now, (int)$inst->existing_response->id]
                            );
                        }
                        challenge_service::log_audit($course_id, $qreview_id, 'regrade_deferred_active_attempt', $actor_userid, [
                            'quizattemptid'     => $quizattempt_id,
                            'questionattemptid' => $qatt_id,
                            'details'           => ['policy' => $policy, 'attempt_state' => $inst->attempt_state],
                        ]);
                        continue;
                    }

                    if ($inst->attempt_state !== 'finished') {
                        $counts['skipped_abandoned']++;
                        continue;
                    }

                    $counts['affected_attempts']++;

                    $existing_item = $DB->get_record('studyquestai_regrade_items', [
                        'qreviewid'         => $qreview_id,
                        'questionattemptid' => $qatt_id,
                    ]);
                    if ($existing_item && $existing_item->status === 'applied' && !$force_reapply) {
                        // Idempotent skip of Moodle regrade; still ensure challenge & response rows reflect final state.
                        $counts['already_applied']++;
                        self::sync_challenge_and_response_after_regrade(
                            $rv,
                            $inst,
                            $policy,
                            $existing_item->applied_qversionid ? (int)$existing_item->applied_qversionid : null,
                            $existing_item->new_grading_state,
                            $existing_item->new_fraction !== null ? (float)$existing_item->new_fraction : null,
                            $existing_item->new_awarded_marks !== null ? (float)$existing_item->new_awarded_marks : null,
                            $existing_item->new_max_marks !== null ? (float)$existing_item->new_max_marks : (float)$inst->current_maxmark,
                            $existing_item->new_evidence_status,
                            $grade_comment,
                            $now
                        );
                        continue;
                    }

                    $quba = \question_engine::load_questions_usage_by_activity((int)$inst->uniqueid);
                    $qa = $quba->get_question_attempt($slot);
                    $dec = self::decode_attempt_canonical_choice($qa, $inst->existing_response, (int)$rv->qversionid);

                    $orig_state = $dec['step_info']['state'];
                    $orig_fraction = $dec['step_info']['fraction'];
                    $orig_max = (float)$qa->get_max_mark();
                    $orig_marks = ($orig_fraction !== null) ? round($orig_fraction * $orig_max, 5) : null;
                    $was_unanswered = $dec['is_unanswered'];
                    $canon_idx = $dec['canonical_idx'];

                    $new_state = $orig_state;
                    $new_fraction = $orig_fraction;
                    $new_marks = $orig_marks;
                    $new_max = $orig_max;
                    $applied_qvid = null;
                    $new_ev_status = $was_unanswered ? response_service::EVIDENCE_EXCLUDED : response_service::EVIDENCE_ELIGIBLE;
                    $moodle_mutated = false;

                    if ($policy === self::POLICY_NO_GRADE_CHANGE || $policy === self::POLICY_METADATA_ONLY) {
                        $new_ev_status = $was_unanswered ? response_service::EVIDENCE_EXCLUDED : response_service::EVIDENCE_ELIGIBLE;
                    } elseif ($policy === self::POLICY_PRESERVE_EXCLUDE) {
                        $new_ev_status = response_service::EVIDENCE_EXCLUDED;
                    } elseif ($policy === self::POLICY_REGRADE_CORRECTED_KEY) {
                        $err = $quba->validate_can_regrade_with_other_version($slot, $otherq);
                        if ($err !== null) {
                            throw new \RuntimeException(
                                "Cannot regrade quizattempt={$quizattempt_id} slot={$slot} with corrected version: {$err}",
                                400
                            );
                        }
                        $quba->regrade_question($slot, true, null, $otherq);
                        \question_engine::save_questions_usage_by_activity($quba);

                        $reloaded_quba = \question_engine::load_questions_usage_by_activity((int)$inst->uniqueid);
                        $reloaded_qa = $reloaded_quba->get_question_attempt($slot);
                        $new_step = response_service::resolve_authoritative_grading_step($reloaded_qa);
                        $new_state = $new_step['state'];
                        $new_fraction = $new_step['fraction'];
                        $new_max = (float)$reloaded_qa->get_max_mark();
                        $new_marks = ($new_fraction !== null) ? round($new_fraction * $new_max, 5) : null;
                        $applied_qvid = $target_qversion_id;
                        $new_ev_status = $was_unanswered ? response_service::EVIDENCE_EXCLUDED : response_service::EVIDENCE_ELIGIBLE;
                        $moodle_mutated = true;
                    } elseif ($policy === self::POLICY_ACCEPT_MULTIPLE) {
                        if ($was_unanswered) {
                            $new_ev_status = response_service::EVIDENCE_EXCLUDED;
                        } else {
                            $in_accepted = ($canon_idx !== null && in_array((int)$canon_idx, $accepted_indices, true));
                            $target_fraction = $in_accepted ? 1.0 : 0.0;
                            $target_marks = round($target_fraction * $orig_max, 5);
                            if ($orig_fraction === null || abs($orig_fraction - $target_fraction) > 0.0001) {
                                $quba->manual_grade($slot, $grade_comment, $target_marks, FORMAT_HTML);
                                \question_engine::save_questions_usage_by_activity($quba);

                                $reloaded_quba = \question_engine::load_questions_usage_by_activity((int)$inst->uniqueid);
                                $reloaded_qa = $reloaded_quba->get_question_attempt($slot);
                                $new_step = response_service::resolve_authoritative_grading_step($reloaded_qa);
                                $new_state = $new_step['state'];
                                $new_fraction = $new_step['fraction'];
                                $new_marks = ($new_fraction !== null) ? round($new_fraction * $orig_max, 5) : $target_marks;
                                $moodle_mutated = true;
                            }
                            $new_ev_status = response_service::EVIDENCE_ELIGIBLE;
                        }
                    } elseif ($policy === self::POLICY_INVALIDATE_GRANT_CREDIT) {
                        if ($orig_fraction === null || abs($orig_fraction - 1.0) > 0.0001) {
                            $quba->manual_grade($slot, $grade_comment, $orig_max, FORMAT_HTML);
                            \question_engine::save_questions_usage_by_activity($quba);

                            $reloaded_quba = \question_engine::load_questions_usage_by_activity((int)$inst->uniqueid);
                            $reloaded_qa = $reloaded_quba->get_question_attempt($slot);
                            $new_step = response_service::resolve_authoritative_grading_step($reloaded_qa);
                            $new_state = $new_step['state'];
                            $new_fraction = $new_step['fraction'];
                            $new_marks = ($new_fraction !== null) ? round($new_fraction * $orig_max, 5) : $orig_max;
                            $moodle_mutated = true;
                        }
                        $new_ev_status = response_service::EVIDENCE_EXCLUDED;
                    } elseif ($policy === self::POLICY_NEUTRALIZE_DROP_ITEM) {
                        $quba->set_max_mark($slot, 0.0);
                        \question_engine::save_questions_usage_by_activity($quba);

                        // Also set quiz_slots.maxmark = 0 on this quiz slot so recompute_quiz_sumgrades() lowers the denominator fairly.
                        $DB->set_field('quiz_slots', 'maxmark', 0.0, [
                            'quizid' => $quiz_id,
                            'slot'   => $slot,
                        ]);
                        $slot_maxmark_changed_quizids[$quiz_id] = true;

                        $reloaded_quba = \question_engine::load_questions_usage_by_activity((int)$inst->uniqueid);
                        $reloaded_qa = $reloaded_quba->get_question_attempt($slot);
                        $new_step = response_service::resolve_authoritative_grading_step($reloaded_qa);
                        $new_state = $new_step['state'];
                        $new_fraction = $new_step['fraction'];
                        $new_max = 0.0;
                        $new_marks = 0.0;
                        $new_ev_status = response_service::EVIDENCE_EXCLUDED;
                        $moodle_mutated = true;
                    }

                    // Persist recoverable snapshot & outcome row in studyquestai_regrade_items.
                    self::upsert_applied_regrade_item(
                        $rv,
                        $inst,
                        $policy,
                        $orig_state,
                        $orig_fraction,
                        $orig_marks,
                        $orig_max,
                        $applied_qvid,
                        $new_state,
                        $new_fraction,
                        $new_marks,
                        $new_max,
                        $new_ev_status,
                        $grade_comment,
                        $now,
                        $existing_item ?: null
                    );

                    // Sync challenge & response records cleanly inside the same transaction.
                    self::sync_challenge_and_response_after_regrade(
                        $rv,
                        $inst,
                        $policy,
                        $applied_qvid,
                        $new_state,
                        $new_fraction,
                        $new_marks,
                        $new_max,
                        $new_ev_status,
                        $grade_comment,
                        $now
                    );

                    if ($moodle_mutated) {
                        $touched_quizzes[$quiz_id] = $DB->get_record('quiz', ['id' => $quiz_id], '*', MUST_EXIST);
                        $regraded_quizattempt_ids[$quizattempt_id] = $quiz_id;
                        $counts['regraded_count']++;
                        $old_cmp = (float)($orig_marks ?? 0.0);
                        $new_cmp = (float)($new_marks ?? 0.0);
                        if ($new_cmp > $old_cmp + 0.0001) {
                            $counts['score_increases']++;
                        } elseif ($new_cmp < $old_cmp - 0.0001) {
                            $counts['score_decreases']++;
                        }
                    } else {
                        $counts['unchanged_count']++;
                    }

                    challenge_service::log_audit($course_id, $qreview_id, $moodle_mutated ? 'regrade_item_applied' : 'regrade_item_synced', $actor_userid, [
                        'quizattemptid'            => $quizattempt_id,
                        'questionattemptid'        => $qatt_id,
                        'responseid'               => $inst->existing_response ? (int)$inst->existing_response->id : null,
                        'original_qversionid'      => (int)$rv->qversionid,
                        'new_qversionid'           => $applied_qvid,
                        'original_fraction'        => $orig_fraction,
                        'new_fraction'             => $new_fraction,
                        'original_evidence_status' => $inst->existing_response ? $inst->existing_response->evidence_status : null,
                        'new_evidence_status'      => $new_ev_status,
                        'details'                  => ['policy' => $policy, 'moodle_mutated' => $moodle_mutated],
                    ]);

                    if ((defined('CLI_SCRIPT') || defined('PHPUNIT_TEST')) && !empty($opts['test_force_rollback_exception'])) {
                        throw new \RuntimeException('Simulated failure for atomic rollback verification');
                    }
                }

                // Recompute Moodle native quiz totals & gradebook for all mutated quizzes!
                foreach ($touched_quizzes as $qid => $quizobj) {
                    $gradecalc = \mod_quiz\quiz_settings::create($qid)->get_grade_calculator();
                    if (!empty($slot_maxmark_changed_quizids[$qid])) {
                        $gradecalc->recompute_quiz_sumgrades();
                    }
                    $gradecalc->recompute_all_attempt_sumgrades();
                    $gradecalc->recompute_all_final_grades();
                    // Refresh quiz record after recompute before gradebook update.
                    $fresh_quiz = $DB->get_record('quiz', ['id' => $qid], '*', MUST_EXIST);
                    quiz_update_grades($fresh_quiz);
                }

                // Update aggregate regrade counters on studyquestai_qreviews.
                $rv_fresh = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id], '*', MUST_EXIST);
                $rv_fresh->resolution_policy = $policy;
                $rv_fresh->affected_students_count = $counts['affected_students'];
                $rv_fresh->affected_attempts_count = $counts['affected_attempts'];
                $rv_fresh->regraded_attempts_count = $counts['regraded_count'] + $counts['already_applied'];
                $rv_fresh->deferred_attempts_count = $counts['deferred_count'];
                if ($counts['deferred_count'] > 0) {
                    $rv_fresh->regrading_status = ($counts['regraded_count'] > 0 || $counts['unchanged_count'] > 0)
                        ? 'partial_deferred'
                        : 'deferred_active';
                } elseif (in_array($policy, [self::POLICY_NO_GRADE_CHANGE, self::POLICY_METADATA_ONLY], true)) {
                    $rv_fresh->regrading_status = 'not_needed';
                } else {
                    $rv_fresh->regrading_status = 'completed';
                }
                $rv_fresh->regrade_summary_json = json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $rv_fresh->timemodified = $now;
                $DB->update_record('studyquestai_qreviews', $rv_fresh);

                mastery_service::request_course($course_id, 'historical_regrade');
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }

            // Emit native Moodle attempt_regraded events and re-run Step 8 extraction safely
            // AFTER commit so every snapshot field (`correct_answerid`, `correct_answer_text`,
            // `selected_answer_text`, etc.) is cleanly up to date without altering approved Step 9 outcomes.
            foreach ($regraded_quizattempt_ids as $qatt_attemptid => $qid) {
                try {
                    $att = $DB->get_record('quiz_attempts', ['id' => $qatt_attemptid]);
                    $cm = get_coursemodule_from_instance('quiz', $qid, $course_id, false, IGNORE_MISSING);
                    if ($att && $cm) {
                        \mod_quiz\event\attempt_regraded::create([
                            'objectid'      => (int)$att->id,
                            'relateduserid' => (int)$att->userid,
                            'courseid'      => $course_id,
                            'context'       => \context_module::instance((int)$cm->id),
                            'other'         => ['quizid' => $qid, 'qreviewid' => $qreview_id],
                        ])->trigger();
                    }
                } catch (\Throwable $ev_err) {
                    debugging('StudyQuest AI: attempt_regraded event warning: ' . $ev_err->getMessage(), DEBUG_DEVELOPER);
                }
                try {
                    response_service::extract_attempt((int)$qatt_attemptid, [
                        'expected_course_id' => $course_id,
                        'trigger'            => 'step9g_post_regrade_sync',
                    ]);
                } catch (\Throwable $ext_err) {
                    debugging('StudyQuest AI: post-regrade response sync warning: ' . $ext_err->getMessage(), DEBUG_DEVELOPER);
                }
            }

            return [
                'status'           => 'ok',
                'qreview_id'       => $qreview_id,
                'policy'           => $policy,
                'regrading_status' => $DB->get_field('studyquestai_qreviews', 'regrading_status', ['id' => $qreview_id]),
                'summary'          => $counts,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Triggered when an active quiz attempt is finished/submitted: applies any pending
     * `deferred_active_attempt` regrade resolutions safely & idempotently.
     */
    public static function process_deferred_attempt_regrades(int $quizattemptid): array {
        global $DB;

        if ($quizattemptid <= 0) {
            return ['status' => 'ignored', 'processed' => 0];
        }

        $deferred = $DB->get_records('studyquestai_regrade_items', [
            'quizattemptid' => $quizattemptid,
            'status'        => 'deferred_active_attempt',
        ], 'id ASC');
        if (empty($deferred)) {
            return ['status' => 'ok', 'processed' => 0];
        }

        $attempt = $DB->get_record('quiz_attempts', ['id' => $quizattemptid]);
        if (!$attempt || $attempt->state !== 'finished') {
            return ['status' => 'skipped_not_finished', 'processed' => 0];
        }

        $processed = 0;
        $errors = [];
        $seen_reviews = [];
        foreach ($deferred as $item) {
            $qrev_id = (int)$item->qreviewid;
            if (isset($seen_reviews[$qrev_id])) {
                continue;
            }
            $seen_reviews[$qrev_id] = true;

            $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qrev_id]);
            if (!$rv || !$rv->resolution_policy) {
                continue;
            }
            try {
                self::apply_historical_resolution(
                    (int)$rv->courseid,
                    $qrev_id,
                    (string)$rv->resolution_policy,
                    (int)($rv->teacher_userid ?: 0),
                    [
                        'target_qversion_id'      => $rv->corrected_qversionid ? (int)$rv->corrected_qversionid : null,
                        'accepted_answer_indices' => json_decode((string)$rv->accepted_answer_indices_json, true) ?: [],
                        'grade_comment'           => 'Deferred post-submission resolution: ' . ($rv->teacher_rationale ?: ''),
                        'force_reapply'           => false,
                    ]
                );
                $processed++;
            } catch (\Throwable $e) {
                $errors[] = "qreview={$qrev_id}: " . $e->getMessage();
            }
        }

        return [
            'status'        => empty($errors) ? 'ok' : 'partial_error',
            'quizattemptid' => $quizattemptid,
            'processed'     => $processed,
            'errors'        => $errors,
        ];
    }

    /**
     * Upsert `studyquestai_regrade_items` for an active in-progress attempt as deferred.
     */
    protected static function record_deferred_regrade_item(
        \stdClass $rv,
        \stdClass $inst,
        string $policy,
        ?int $target_qvid,
        string $note,
        int $now
    ): void {
        global $DB;

        $existing = $DB->get_record('studyquestai_regrade_items', [
            'qreviewid'         => (int)$rv->id,
            'questionattemptid' => (int)$inst->questionattemptid,
        ]);
        if ($existing && $existing->status === 'applied') {
            return;
        }

        $rec = $existing ?: new \stdClass();
        $rec->qreviewid                 = (int)$rv->id;
        $rec->courseid                  = (int)$rv->courseid;
        $rec->userid                    = (int)$inst->userid;
        $rec->assessmentid              = $inst->assessmentid ? (int)$inst->assessmentid : null;
        $rec->quizid                    = (int)$inst->quizid;
        $rec->quizattemptid             = (int)$inst->quizattemptid;
        $rec->questionusageid           = (int)$inst->uniqueid;
        $rec->questionattemptid         = (int)$inst->questionattemptid;
        $rec->slot_number               = (int)$inst->slot_number;
        $rec->responseid                = $inst->existing_response ? (int)$inst->existing_response->id : null;
        $rec->original_qversionid       = (int)$rv->qversionid;
        $rec->original_moodle_questionid= (int)$inst->current_moodle_questionid;
        $rec->original_max_marks        = round((float)$inst->current_maxmark, 5);
        $rec->original_evidence_status  = $inst->existing_response ? $inst->existing_response->evidence_status : 'pending_review';
        $rec->applied_qversionid        = $target_qvid;
        $rec->resolution_policy         = $policy;
        $rec->status                    = 'deferred_active_attempt';
        $rec->note                      = $note;
        $rec->attempt_was_active        = 1;
        $rec->timemodified              = $now;

        if ($existing) {
            $DB->update_record('studyquestai_regrade_items', $rec);
        } else {
            $rec->timecreated = $now;
            $DB->insert_record('studyquestai_regrade_items', $rec);
        }
    }

    /**
     * Upsert `studyquestai_regrade_items` for an applied finished attempt preserving first-round snapshot.
     */
    protected static function upsert_applied_regrade_item(
        \stdClass $rv,
        \stdClass $inst,
        string $policy,
        ?string $orig_state,
        ?float $orig_fraction,
        ?float $orig_marks,
        float $orig_max,
        ?int $applied_qvid,
        ?string $new_state,
        ?float $new_fraction,
        ?float $new_marks,
        float $new_max,
        string $new_ev_status,
        string $note,
        int $now,
        ?\stdClass $existing = null
    ): void {
        global $DB;

        $rec = $existing ?: new \stdClass();
        if (!$existing) {
            $rec->qreviewid                  = (int)$rv->id;
            $rec->courseid                   = (int)$rv->courseid;
            $rec->userid                     = (int)$inst->userid;
            $rec->assessmentid               = $inst->assessmentid ? (int)$inst->assessmentid : null;
            $rec->quizid                     = (int)$inst->quizid;
            $rec->quizattemptid              = (int)$inst->quizattemptid;
            $rec->questionusageid            = (int)$inst->uniqueid;
            $rec->questionattemptid          = (int)$inst->questionattemptid;
            $rec->slot_number                = (int)$inst->slot_number;
            $rec->responseid                 = $inst->existing_response ? (int)$inst->existing_response->id : null;
            $rec->original_qversionid        = (int)$rv->qversionid;
            $rec->original_moodle_questionid = (int)$inst->current_moodle_questionid;
            $rec->original_grading_state     = $orig_state;
            $rec->original_fraction          = $orig_fraction;
            $rec->original_awarded_marks     = $orig_marks;
            $rec->original_max_marks         = round($orig_max, 5);
            $rec->original_evidence_status   = $inst->existing_response ? $inst->existing_response->evidence_status : null;
            $rec->attempt_was_active         = 0;
            $rec->timecreated                = $now;
        } elseif ($rec->status === 'deferred_active_attempt') {
            $rec->original_grading_state   = $orig_state;
            $rec->original_fraction        = $orig_fraction;
            $rec->original_awarded_marks   = $orig_marks;
            $rec->original_max_marks       = round($orig_max, 5);
        }

        $rec->applied_qversionid   = $applied_qvid;
        $rec->new_grading_state    = $new_state;
        $rec->new_fraction         = $new_fraction;
        $rec->new_awarded_marks    = $new_marks;
        $rec->new_max_marks        = round($new_max, 5);
        $rec->new_evidence_status  = $new_ev_status;
        $rec->resolution_policy    = $policy;
        $rec->status               = 'applied';
        $rec->note                 = $note;
        $rec->timemodified         = $now;

        if ($existing) {
            $DB->update_record('studyquestai_regrade_items', $rec);
        } else {
            $DB->insert_record('studyquestai_regrade_items', $rec);
        }
    }

    /**
     * Sync `studyquestai_responses` & `studyquestai_challenges` with the resolved outcome
     * without erasing initial snapshots (`original_*`).
     */
    protected static function sync_challenge_and_response_after_regrade(
        \stdClass $rv,
        \stdClass $inst,
        string $policy,
        ?int $applied_qvid,
        ?string $new_state,
        ?float $new_fraction,
        ?float $new_marks,
        float $new_max,
        string $new_ev_status,
        string $note,
        int $now
    ): void {
        global $DB;

        $qatt_id = (int)$inst->questionattemptid;
        $map_res_status = [
            self::POLICY_NO_GRADE_CHANGE         => 'verified_valid',
            self::POLICY_REGRADE_CORRECTED_KEY   => 'corrected_regraded',
            self::POLICY_ACCEPT_MULTIPLE         => 'accepted_multiple',
            self::POLICY_INVALIDATE_GRANT_CREDIT => 'invalidated',
            self::POLICY_NEUTRALIZE_DROP_ITEM    => 'invalidated',
            self::POLICY_PRESERVE_EXCLUDE        => 'preserved_excluded',
            self::POLICY_METADATA_ONLY           => 'metadata_only_sync',
        ][$policy] ?? 'verified_valid';

        $resp = $DB->get_record('studyquestai_responses', ['questionattemptid' => $qatt_id]);
        if ($resp) {
            if ($resp->original_qversionid === null) {
                $resp->original_qversionid = $resp->qversionid ?: (int)$rv->qversionid;
            }
            if ($resp->original_grading_state === null) {
                $resp->original_grading_state = $resp->grading_state;
            }
            if ($resp->original_fraction === null && $resp->fraction !== null) {
                $resp->original_fraction = $resp->fraction;
            }
            if ($resp->original_awarded_marks === null && $resp->awarded_marks !== null) {
                $resp->original_awarded_marks = $resp->awarded_marks;
            }

            if ($applied_qvid) {
                $applied_qv = $DB->get_record('studyquestai_qversions', ['id' => $applied_qvid]);
                $applied_map = $DB->get_record('studyquestai_moodle_qmap', ['qversionid' => $applied_qvid]);
                $resp->qversionid = $applied_qvid;
                if ($applied_qv) {
                    $resp->version_num = (int)$applied_qv->version_num;
                }
                if ($applied_map) {
                    $resp->moodle_questionid = (int)$applied_map->moodle_questionid;
                }
            }

            if ($new_state !== null) {
                $resp->grading_state = $new_state;
            }
            $resp->fraction = $new_fraction;
            $resp->awarded_marks = $new_marks;
            $resp->max_marks = round($new_max, 5);

            // Preserve unanswered outcome if unanswered.
            $was_unanswered = ($resp->response_outcome === response_service::OUTCOME_UNANSWERED || $resp->selected_index === null);
            if ($was_unanswered) {
                $resp->evidence_status = response_service::EVIDENCE_EXCLUDED;
                $resp->evidence_exclusion_reason = 'unanswered_response';
            } else {
                if (in_array($new_state, ['gradedright', 'mangrright'], true)) {
                    $resp->response_outcome = response_service::OUTCOME_CORRECT;
                } elseif (in_array($new_state, ['gradedwrong', 'mangrwrong'], true)) {
                    $resp->response_outcome = response_service::OUTCOME_INCORRECT;
                } elseif (in_array($new_state, ['gradedpartial', 'mangrpartial'], true)) {
                    $resp->response_outcome = response_service::OUTCOME_PARTIALLY_CORRECT;
                }
                $resp->evidence_status = $new_ev_status;
                if ($new_ev_status === response_service::EVIDENCE_ELIGIBLE) {
                    $resp->evidence_exclusion_reason = null;
                } else {
                    $resp->evidence_exclusion_reason = ($policy === self::POLICY_PRESERVE_EXCLUDE)
                        ? 'defective_question_preserved_grades'
                        : 'question_invalidated';
                }
            }

            $resp->resolution_status = $map_res_status;
            $resp->active_qreviewid = (int)$rv->id;
            $resp->synced_from_review_at = $now;
            $resp->timemodified = $now;
            $DB->update_record('studyquestai_responses', $resp);
        }

        // Update matching challenge row(s) cleanly.
        $chal = $DB->get_record('studyquestai_challenges', [
            'questionattemptid' => $qatt_id,
            'qreviewid'         => (int)$rv->id,
        ]);
        if ($chal) {
            $chal->revised_fraction = $new_fraction;
            $chal->revised_awarded_marks = $new_marks;
            $chal->resolution_note = $note;
            $chal->resolved_at = $now;
            $chal->timemodified = $now;
            $DB->update_record('studyquestai_challenges', $chal);
        }
    }
}
