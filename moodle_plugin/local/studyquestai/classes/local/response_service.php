<?php
/**
 * Persistent Student Response & Flag Extraction Service (Step 8C, 8D, 8E) for StudyQuest AI.
 *
 * Extracts completed, non-preview student quiz attempts using Moodle's native
 * question engine APIs joined with persistent StudyQuest AI question mappings
 * (`studyquestai_assessment_questions`, `studyquestai_moodle_qmap`,
 * `studyquestai_qversions`, `studyquestai_questions`), decodes shuffled MCQ
 * selections cleanly from attempt `_order` + `answer`, preserves authoritative
 * Moodle grading states & marks without LLM/text comparison, classifies flag &
 * evidence eligibility safely, and provides idempotent transactional persistence,
 * historical backfill, and role-safe retrieval APIs.
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/engine/lib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');

class response_service {

    public const OUTCOME_CORRECT           = 'correct';
    public const OUTCOME_INCORRECT         = 'incorrect';
    public const OUTCOME_PARTIALLY_CORRECT = 'partially_correct';
    public const OUTCOME_UNANSWERED        = 'unanswered';
    public const OUTCOME_UNGRADED          = 'ungraded';

    public const EVIDENCE_ELIGIBLE       = 'eligible';
    public const EVIDENCE_PENDING_REVIEW = 'pending_review';
    public const EVIDENCE_EXCLUDED       = 'excluded';

    public const VALID_OUTCOMES = [
        self::OUTCOME_CORRECT,
        self::OUTCOME_INCORRECT,
        self::OUTCOME_PARTIALLY_CORRECT,
        self::OUTCOME_UNANSWERED,
        self::OUTCOME_UNGRADED,
    ];

    public const VALID_EVIDENCE_STATUSES = [
        self::EVIDENCE_ELIGIBLE,
        self::EVIDENCE_PENDING_REVIEW,
        self::EVIDENCE_EXCLUDED,
    ];

    protected const GRADED_STATES = [
        'gradedright',
        'gradedwrong',
        'gradedpartial',
        'mangrright',
        'mangrwrong',
        'mangrpartial',
    ];

    /**
     * Normalize Moodle HTML answer content into a readable plain-text snapshot.
     */
    public static function normalize_answer_snapshot(?string $rawhtml): string {
        if ($rawhtml === null || $rawhtml === '') {
            return '';
        }
        $plain = html_to_text($rawhtml, 0, false);
        $plain = trim(preg_replace("/\r\n?/", "\n", $plain));
        if ($plain === '') {
            $plain = trim(strip_tags(html_entity_decode($rawhtml, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }
        return $plain;
    }

    /**
     * Queue a native Moodle adhoc retry task if real-time extraction fails,
     * ensuring Moodle quiz submission or regrading never aborts.
     */
    public static function enqueue_retry_for_attempt(int $quizattemptid, string $reason = ''): void {
        if ($quizattemptid <= 0) {
            return;
        }
        try {
            $task = new \local_studyquestai\task\extract_attempt_task();
            $task->set_custom_data((object)[
                'attemptid' => $quizattemptid,
                'trigger'   => 'adhoc_retry',
                'reason'    => mb_substr($reason, 0, 200, 'UTF-8'),
            ]);
            \core\task\manager::queue_adhoc_task($task, true);
        } catch (\Throwable $e) {
            debugging(
                "StudyQuest AI: failed to queue extract_attempt_task for attemptid={$quizattemptid}: " . $e->getMessage(),
                DEBUG_DEVELOPER
            );
        }
    }

    /**
     * Resolve authoritative grading state, fraction, and timestamp from a loaded
     * Moodle question_attempt, cleanly handling regrades and any trailing
     * non-grading steps.
     *
     * @param \question_attempt $qa
     * @return array {state: string, fraction: ?float, timecreated: int, is_graded: bool, is_gave_up: bool}
     */
    public static function resolve_authoritative_grading_step(\question_attempt $qa): array {
        $latest = $qa->get_last_step();
        $latest_state_obj = $latest->get_state();
        $latest_state = (string)$latest_state_obj;
        $raw_fraction = $latest->get_fraction();

        $is_terminal_authoritative = static function (\question_state $st, string $st_name): bool {
            return $st->is_graded() || $st->is_gave_up() || $st_name === 'needsgrading';
        };

        if ($is_terminal_authoritative($latest_state_obj, $latest_state)) {
            return [
                'state'       => $latest_state,
                'fraction'    => ($raw_fraction !== null && $raw_fraction !== '') ? (float)$raw_fraction : null,
                'timecreated' => (int)$latest->get_timecreated(),
                'is_graded'   => (bool)$latest_state_obj->is_graded(),
                'is_gave_up'  => (bool)$latest_state_obj->is_gave_up(),
            ];
        }

        // Handle rare cases where a non-grading step sits after a graded step without
        // moving the question to needsgrading or gaveup.
        foreach ($qa->get_reverse_step_iterator() as $step) {
            $st_obj = $step->get_state();
            $st_str = (string)$st_obj;
            if ($is_terminal_authoritative($st_obj, $st_str)) {
                $frac = $step->get_fraction();
                return [
                    'state'       => $st_str,
                    'fraction'    => ($frac !== null && $frac !== '') ? (float)$frac : null,
                    'timecreated' => (int)$step->get_timecreated(),
                    'is_graded'   => (bool)$st_obj->is_graded(),
                    'is_gave_up'  => (bool)$st_obj->is_gave_up(),
                ];
            }
        }

        return [
            'state'       => $latest_state,
            'fraction'    => ($raw_fraction !== null && $raw_fraction !== '') ? (float)$raw_fraction : null,
            'timecreated' => (int)$latest->get_timecreated(),
            'is_graded'   => (bool)$latest_state_obj->is_graded(),
            'is_gave_up'  => (bool)$latest_state_obj->is_gave_up(),
        ];
    }

    /**
     * Resolve latest non-autosave question-type variable from step iterator cleanly.
     */
    public static function resolve_latest_qt_var(\question_attempt $qa, string $varname): ?string {
        // Note: on a finished quiz attempt autosave steps are discarded/converted, and
        // get_last_qt_var() safely iterates real steps in reverse order.
        $val = $qa->get_last_qt_var($varname, null);
        if ($val === null) {
            return null;
        }
        return (string)$val;
    }

    /**
     * Derive normalized `response_outcome` strictly from Moodle's authoritative grading
     * state and fraction — never via answer text comparison or LLM inspection.
     */
    protected static function derive_response_outcome(
        string $grading_state,
        ?float $fraction,
        bool $is_graded,
        bool $is_gave_up,
        ?int $selected_index
    ): string {
        if ($is_gave_up || in_array($grading_state, ['gaveup', 'mangaveup'], true)) {
            return self::OUTCOME_UNANSWERED;
        }

        // Explicit check for `gradedwrong` and `mangrwrong` (note Moodle core's
        // question_state_mangrwrong::is_incorrect() returns false!).
        if (in_array($grading_state, ['gradedright', 'mangrright'], true)) {
            return self::OUTCOME_CORRECT;
        }
        if (in_array($grading_state, ['gradedpartial', 'mangrpartial'], true)) {
            return self::OUTCOME_PARTIALLY_CORRECT;
        }
        if (in_array($grading_state, ['gradedwrong', 'mangrwrong'], true)) {
            return self::OUTCOME_INCORRECT;
        }

        if ($is_graded && $fraction !== null) {
            if ($fraction > 0.999999) {
                return self::OUTCOME_CORRECT;
            }
            if ($fraction < 0.000001) {
                return self::OUTCOME_INCORRECT;
            }
            return self::OUTCOME_PARTIALLY_CORRECT;
        }

        if ($selected_index === null) {
            return self::OUTCOME_UNANSWERED;
        }

        return self::OUTCOME_UNGRADED;
    }

    /**
     * Determine evidence eligibility and explicit exclusion reason under Step 8D + Step 9 rules.
     *
     * @return array {status: string, reason: ?string}
     */
    protected static function evaluate_evidence_eligibility(array $ctx): array {
        if (!empty($ctx['ownership_mismatch'])) {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => 'ownership_mismatch'];
        }
        if (!empty($ctx['course_mismatch'])) {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => 'course_mismatch'];
        }
        if (empty($ctx['questionid']) || empty($ctx['qversionid'])) {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => 'unmapped_question'];
        }
        if (!empty($ctx['decode_error_reason'])) {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => $ctx['decode_error_reason']];
        }
        if ($ctx['response_outcome'] === self::OUTCOME_UNANSWERED || $ctx['selected_index'] === null) {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => 'unanswered_response'];
        }
        if ($ctx['response_outcome'] === self::OUTCOME_UNGRADED || $ctx['fraction'] === null) {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => 'ungraded_response'];
        }

        // Step 9 active challenge / consolidated investigation hold overrides ordinary flag/eligible state.
        if (!empty($ctx['has_active_challenge_or_review'])) {
            return ['status' => self::EVIDENCE_PENDING_REVIEW, 'reason' => 'challenge_pending_review'];
        }

        // Preserve approved Step 9 review outcomes against subsequent cron/extraction sweeps!
        $res_status = $ctx['approved_resolution_status'] ?? null;
        if ($res_status === 'invalidated') {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => 'question_invalidated'];
        }
        if ($res_status === 'preserved_excluded') {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => 'defective_question_preserved_grades'];
        }
        if ($res_status === 'deferred_hold') {
            return ['status' => self::EVIDENCE_PENDING_REVIEW, 'reason' => 'challenge_pending_review'];
        }

        // Bank or per-document quarantine excludes unreliable evidence unless explicitly resolved as valid/regraded.
        if (!empty($ctx['bank_status']) && $ctx['bank_status'] !== 'active') {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => 'question_' . $ctx['bank_status']];
        }
        if (!empty($ctx['doc_assoc_status']) && $ctx['doc_assoc_status'] !== 'active') {
            return ['status' => self::EVIDENCE_EXCLUDED, 'reason' => 'doc_association_' . $ctx['doc_assoc_status']];
        }

        if (in_array($res_status, ['verified_valid', 'corrected_regraded', 'accepted_multiple', 'metadata_only_sync', 'flag_dismissed'], true)) {
            return ['status' => self::EVIDENCE_ELIGIBLE, 'reason' => null];
        }

        // Step 9I.1: Native Moodle flags (`flagged = 1`) are ordinary revisit/bookmark markers and
        // NEVER restrict mastery evidence unless backed by an explicit unresolved formal challenge.
        return ['status' => self::EVIDENCE_ELIGIBLE, 'reason' => null];
    }

    /**
     * Extract and idempotently persist every slot response for one completed,
     * non-preview Moodle quiz attempt.
     *
     * Options:
     *   - expected_course_id (?int)            : enforce strict course boundary
     *   - skip_if_completely_unmapped (bool)   : skip attempts with zero StudyQuest mappings (legacy common unmapped)
     *   - trigger (string)                     : diagnostic label for logs
     *
     * @param int   $quizattemptid
     * @param array $options
     * @return array Extraction report for this attempt
     */
    public static function extract_attempt(int $quizattemptid, array $options = []): array {
        global $DB;

        if ($quizattemptid <= 0) {
            throw new \InvalidArgumentException('Valid quizattemptid is required', 400);
        }

        $expected_course_id = isset($options['expected_course_id']) ? (int)$options['expected_course_id'] : null;
        $skip_unmapped_legacy = !empty($options['skip_if_completely_unmapped']);

        $attempt = $DB->get_record('quiz_attempts', ['id' => $quizattemptid]);
        if (!$attempt) {
            throw new \InvalidArgumentException("Quiz attempt id={$quizattemptid} not found", 404);
        }

        $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
        if (!$quiz) {
            throw new \InvalidArgumentException("Quiz id={$attempt->quiz} for attempt {$quizattemptid} not found", 404);
        }

        $course_id = (int)$quiz->course;
        if ($expected_course_id !== null && $expected_course_id > 0 && $course_id !== $expected_course_id) {
            throw new \RuntimeException(
                "Forbidden: quiz attempt {$quizattemptid} belongs to course {$course_id}, not course {$expected_course_id}",
                403
            );
        }

        if ((int)$attempt->preview !== 0) {
            return [
                'status'        => 'skipped_preview',
                'quizattemptid' => $quizattemptid,
                'quizid'        => (int)$quiz->id,
                'courseid'      => $course_id,
                'created'       => 0,
                'updated'       => 0,
                'responses'     => [],
            ];
        }

        if ($attempt->state !== 'finished') {
            return [
                'status'        => 'skipped_incomplete',
                'attempt_state' => $attempt->state,
                'quizattemptid' => $quizattemptid,
                'quizid'        => (int)$quiz->id,
                'courseid'      => $course_id,
                'created'       => 0,
                'updated'       => 0,
                'responses'     => [],
            ];
        }

        $student = $DB->get_record('user', ['id' => $attempt->userid]);
        if (!$student || !empty($student->deleted) || isguestuser($student)) {
            throw new \RuntimeException("Invalid or deleted user id={$attempt->userid} for attempt {$quizattemptid}", 400);
        }

        $quiz_cm = get_coursemodule_from_instance('quiz', $quiz->id, $course_id, false, IGNORE_MISSING);
        $quiz_cmid = $quiz_cm ? (int)$quiz_cm->id : null;

        // Acquire per-attempt lock to make concurrent extraction / replay safe.
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_studyquestai');
        $lock = $lockfactory->get_lock("resp_attempt_{$quizattemptid}", 15);
        if (!$lock) {
            throw new \RuntimeException("Concurrent response extraction already in progress for attempt {$quizattemptid}", 409);
        }

        try {
            // Look up assessment: prefer exact match on (quiz_id, userid), else detect mismatch on (quiz_id).
            $assessment = $DB->get_record('studyquestai_assessments', [
                'quiz_id'  => (int)$quiz->id,
                'userid'   => (int)$attempt->userid,
                'courseid' => $course_id,
            ]);
            $ownership_mismatch = false;
            $course_mismatch = false;
            if (!$assessment) {
                $any_assessment = $DB->get_record('studyquestai_assessments', ['quiz_id' => (int)$quiz->id], '*', IGNORE_MULTIPLE);
                if ($any_assessment) {
                    $assessment = $any_assessment;
                    if ((int)$any_assessment->courseid !== $course_id) {
                        $course_mismatch = true;
                    }
                    if ((int)$any_assessment->userid !== (int)$attempt->userid) {
                        $ownership_mismatch = true;
                    }
                }
            }

            // Look up folder metadata cleanly for diagnostic or legacy mapped quizzes.
            $folderid = $assessment ? (int)$assessment->folderid : null;
            if (!$folderid && $quiz_cmid) {
                $frec = $DB->get_record('studyquestai_folder', ['quiz_id' => $quiz_cmid, 'courseid' => $course_id]);
                if ($frec) {
                    $folderid = (int)$frec->folderid;
                }
            }

            // Load native question_attempts keyed by slot.
            $raw_qatts = $DB->get_records('question_attempts', ['questionusageid' => (int)$attempt->uniqueid], 'slot ASC');
            if (empty($raw_qatts)) {
                throw new \RuntimeException("Attempt {$quizattemptid} (usage {$attempt->uniqueid}) has no question_attempts rows", 500);
            }

            // Pre-load pinned assignment records for diagnostic quizzes if applicable.
            $aq_by_moodle_qid = [];
            $aq_by_slot = [];
            if ($assessment) {
                $aqs = $DB->get_records('studyquestai_assessment_questions', ['assessmentid' => $assessment->id], 'slot_number ASC');
                foreach ($aqs as $aq) {
                    if (!empty($aq->moodle_questionid)) {
                        $aq_by_moodle_qid[(int)$aq->moodle_questionid] = $aq;
                    }
                    $aq_by_slot[(int)$aq->slot_number] = $aq;
                }
            }

            // Pre-load StudyQuest mappings for every native moodle_questionid in this attempt.
            $mq_ids = [];
            foreach ($raw_qatts as $rq) {
                $mq_ids[(int)$rq->questionid] = (int)$rq->questionid;
            }
            $qmap_by_mqid = [];
            if (!empty($mq_ids)) {
                list($mq_sql, $mq_params) = $DB->get_in_or_equal(array_values($mq_ids), SQL_PARAMS_NAMED, 'mq');
                $mq_params['cid'] = $course_id;
                $map_rows = $DB->get_records_select(
                    'studyquestai_moodle_qmap',
                    "moodle_questionid $mq_sql AND courseid = :cid",
                    $mq_params
                );
                foreach ($map_rows as $mr) {
                    $qmap_by_mqid[(int)$mr->moodle_questionid] = $mr;
                }
            }

            // Skip completely unmapped legacy quizzes cleanly during background/event sweep.
            if ($skip_unmapped_legacy && !$assessment && empty($qmap_by_mqid)) {
                return [
                    'status'              => 'skipped_unmapped_legacy',
                    'quizattemptid'       => $quizattemptid,
                    'quizid'              => (int)$quiz->id,
                    'courseid'            => $course_id,
                    'slot_count'          => count($raw_qatts),
                    'unmapped_questions'  => count($raw_qatts),
                    'created'             => 0,
                    'updated'             => 0,
                    'responses'           => [],
                ];
            }

            // Pre-load native Moodle question_answers keyed cleanly by [moodle_questionid][answerid].
            $answers_by_qid = [];
            $correct_ans_by_qid = [];
            if (!empty($mq_ids)) {
                list($ans_sql, $ans_params) = $DB->get_in_or_equal(array_values($mq_ids), SQL_PARAMS_NAMED, 'aqid');
                $ans_rows = $DB->get_records_select('question_answers', "question $ans_sql", $ans_params, 'id ASC');
                foreach ($ans_rows as $ar) {
                    $mqid = (int)$ar->question;
                    $answers_by_qid[$mqid][(int)$ar->id] = $ar;
                    if (!isset($correct_ans_by_qid[$mqid])) {
                        $correct_ans_by_qid[$mqid] = $ar;
                    } else if ((float)$ar->fraction > (float)$correct_ans_by_qid[$mqid]->fraction) {
                        $correct_ans_by_qid[$mqid] = $ar;
                    }
                }
            }

            // Load Moodle native question_usage_by_activity for authoritative step/state inspection.
            $quba = \question_engine::load_questions_usage_by_activity((int)$attempt->uniqueid);

            $now = time();
            $submitted_at = !empty($attempt->timefinish) ? (int)$attempt->timefinish : ((int)$attempt->timemodified ?: $now);

            $created = 0;
            $updated = 0;
            $unchanged = 0;
            $unmapped_count = 0;
            $counts_by_evidence = [
                self::EVIDENCE_ELIGIBLE       => 0,
                self::EVIDENCE_PENDING_REVIEW => 0,
                self::EVIDENCE_EXCLUDED       => 0,
            ];
            $saved_rows = [];

            $dbman = $DB->get_manager();
            $has_step9_tables = $dbman->table_exists(new \xmldb_table('studyquestai_qreviews'))
                && $dbman->table_exists(new \xmldb_table('studyquestai_challenges'));
            $has_regrade_table = $dbman->table_exists(new \xmldb_table('studyquestai_regrade_items'));

            $transaction = $DB->start_delegated_transaction();
            try {
                foreach ($quba->get_slots() as $slot) {
                    $qa = $quba->get_question_attempt($slot);
                    $qatt_id = (int)$qa->get_database_id();
                    if ($qatt_id <= 0 && isset($raw_qatts[$slot])) {
                        $qatt_id = (int)$raw_qatts[$slot]->id;
                    }
                    $moodle_qid = (int)$qa->get_question_id();
                    $flagged = $qa->is_flagged() ? 1 : 0;
                    $max_marks = (float)$qa->get_max_mark();

                    $existing = $DB->get_record('studyquestai_responses', ['questionattemptid' => $qatt_id]);

                    // Authoritative grading step & state from Moodle engine.
                    $step_info = self::resolve_authoritative_grading_step($qa);
                    $grading_state = $step_info['state'];
                    $fraction = $step_info['fraction'];
                    $awarded_marks = ($fraction !== null) ? round($fraction * $max_marks, 5) : null;

                    // Resolve exact StudyQuest version used by THIS attempt (never current_versionid!),
                    // while safely recognizing an approved Step 9G answer-key regrade onto a corrected version
                    // of the SAME StudyQuest question.
                    $qmap = $qmap_by_mqid[$moodle_qid] ?? null;
                    $aq_rec = $aq_by_moodle_qid[$moodle_qid] ?? ($aq_by_slot[$slot] ?? null);
                    $qversion_id = null;
                    $question_id = null;
                    $mapping_mismatch_reason = null;

                    if ($aq_rec && !empty($aq_rec->moodle_questionid) && (int)$aq_rec->moodle_questionid !== $moodle_qid) {
                        // Check if $moodle_qid is a mapped corrected version of the SAME persistent question.
                        $regraded_valid = false;
                        if ($qmap && !empty($qmap->qversionid)) {
                            $new_qv = $DB->get_record('studyquestai_qversions', ['id' => (int)$qmap->qversionid]);
                            if ($new_qv && (int)$new_qv->questionid === (int)$aq_rec->questionid) {
                                $qversion_id = (int)$new_qv->id;
                                $question_id = (int)$new_qv->questionid;
                                $regraded_valid = true;
                            }
                        }
                        if (!$regraded_valid) {
                            $mapping_mismatch_reason = 'invalid_question_mapping';
                        }
                    }

                    if ($qversion_id === null && $aq_rec && !empty($aq_rec->qversionid)) {
                        $qversion_id = (int)$aq_rec->qversionid;
                        $question_id = !empty($aq_rec->questionid) ? (int)$aq_rec->questionid : null;
                        $pinned_map = $DB->get_record('studyquestai_moodle_qmap', [
                            'qversionid' => $qversion_id,
                            'courseid'   => $course_id,
                        ]);
                        if ($pinned_map) {
                            if ((int)$pinned_map->moodle_questionid !== $moodle_qid) {
                                $mapping_mismatch_reason = 'version_mapping_mismatch';
                            }
                            $qmap = $pinned_map;
                        } else if ($qmap && (int)$qmap->qversionid !== $qversion_id) {
                            $mapping_mismatch_reason = 'version_mapping_mismatch';
                        }
                    } else if ($qversion_id === null && $qmap) {
                        $qversion_id = (int)$qmap->qversionid;
                    }

                    $qver = null;
                    $sq_question = null;
                    if ($qversion_id && !$mapping_mismatch_reason) {
                        $qver = $DB->get_record('studyquestai_qversions', ['id' => $qversion_id]);
                        if ($qver) {
                            $sq_question = $DB->get_record('studyquestai_questions', [
                                'id'       => (int)$qver->questionid,
                                'courseid' => $course_id,
                            ]);
                            if ($sq_question) {
                                if ($question_id !== null && $question_id !== (int)$sq_question->id) {
                                    $mapping_mismatch_reason = 'question_identity_mismatch';
                                    $question_id = null;
                                    $qversion_id = null;
                                } else {
                                    $question_id = (int)$sq_question->id;
                                }
                            } else {
                                $mapping_mismatch_reason = 'course_question_mismatch';
                                $question_id = null;
                                $qversion_id = null;
                            }
                        } else {
                            $qversion_id = null;
                        }
                    }

                    if (!$question_id || !$qversion_id) {
                        $unmapped_count++;
                    }

                    // Resolve metadata strictly from exact attempted version + bank question.
                    $doc_id = null;
                    $doc_ver = null;
                    $version_num = null;
                    $topic_id = null;
                    $subtopic_id = null;
                    $qtype = null;
                    $diff = null;
                    $lo = null;

                    if ($qver && $sq_question && !$mapping_mismatch_reason) {
                        $doc_id = !empty($qver->documentid)
                            ? (int)$qver->documentid
                            : (!empty($sq_question->documentid) ? (int)$sq_question->documentid : ($assessment ? (int)$assessment->documentid : null));
                        $doc_ver = !empty($qver->doc_version)
                            ? (int)$qver->doc_version
                            : ($assessment ? (int)$assessment->doc_version : null);
                        $version_num = (int)$qver->version_num;
                        $topic_id = !empty($sq_question->topicid) ? (int)$sq_question->topicid : null;
                        $subtopic_id = !empty($sq_question->subtopicid) ? (int)$sq_question->subtopicid : null;
                        $qtype = $qver->question_type ?: null;
                        $diff = $qver->difficulty ?: null;
                        $lo = $qver->learning_objective ?: null;
                    }

                    // Decode shuffled response using attempt `_order` and effective 0-based `answer`.
                    $raw_order = self::resolve_latest_qt_var($qa, '_order');
                    $raw_answer = self::resolve_latest_qt_var($qa, 'answer');

                    $order_ids = [];
                    $order_valid = false;
                    if ($raw_order !== null && trim($raw_order) !== '') {
                        $parts = array_map('trim', explode(',', trim($raw_order)));
                        $all_ints = !empty($parts);
                        foreach ($parts as $p) {
                            if (!preg_match('/^\d+$/', $p) || (int)$p <= 0) {
                                $all_ints = false;
                                break;
                            }
                            $order_ids[] = (int)$p;
                        }
                        $order_valid = $all_ints;
                    }

                    $selected_index = null;
                    $canonical_answer_index = null;
                    $selected_answerid = null;
                    $selected_answer_text = null;
                    $decode_error_reason = $mapping_mismatch_reason;

                    $ans_trimmed = $raw_answer !== null ? trim($raw_answer) : null;
                    $has_submitted_selection = ($ans_trimmed !== null && $ans_trimmed !== '' && $ans_trimmed !== '-1');

                    if ($has_submitted_selection) {
                        if (!preg_match('/^\d+$/', $ans_trimmed)) {
                            $decode_error_reason = $decode_error_reason ?? 'invalid_answer_index_format';
                        } else {
                            $selected_index = (int)$ans_trimmed;
                            if (!$order_valid || !array_key_exists($selected_index, $order_ids)) {
                                $decode_error_reason = $decode_error_reason ?? 'invalid_order_or_index_out_of_bounds';
                            } else {
                                $candidate_ansid = (int)$order_ids[$selected_index];
                                $q_answers = $answers_by_qid[$moodle_qid] ?? [];
                                if (!isset($q_answers[$candidate_ansid])) {
                                    $decode_error_reason = $decode_error_reason ?? 'invalid_answer_mapping';
                                } else {
                                    $selected_answerid = $candidate_ansid;
                                    $selected_answer_text = self::normalize_answer_snapshot($q_answers[$candidate_ansid]->answer);
                                    if ($qmap && !empty($qmap->moodle_answerids_json)) {
                                        $canon_ids = json_decode((string)$qmap->moodle_answerids_json, true);
                                        if (is_array($canon_ids)) {
                                            $pos = array_search($selected_answerid, array_map('intval', $canon_ids), true);
                                            if ($pos !== false) {
                                                $canonical_answer_index = (int)$pos;
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }

                    // Snapshot authoritative Moodle correct answer ID & text.
                    $correct_answerid = null;
                    $correct_answer_text = null;
                    $top_ans = $correct_ans_by_qid[$moodle_qid] ?? null;
                    if ($top_ans && (float)$top_ans->fraction > 0.0) {
                        $correct_answerid = (int)$top_ans->id;
                        $correct_answer_text = self::normalize_answer_snapshot($top_ans->answer);
                    }

                    // Outcome derived strictly from Moodle grading state & fraction.
                    $response_outcome = self::derive_response_outcome(
                        $grading_state,
                        $fraction,
                        $step_info['is_graded'],
                        $step_info['is_gave_up'],
                        $selected_index
                    );

                    // Inspect Step 9 challenge/review/flag-dismissal/regrade state so Step 8 re-extraction
                    // never overwrites approved review outcomes or incorrectly resets dismissed flags!
                    $doc_assoc_status = 'active';
                    if ($doc_id && $question_id) {
                        $dq_row = $DB->get_record('studyquestai_doc_questions', [
                            'documentid' => $doc_id,
                            'questionid' => $question_id,
                        ], '*', IGNORE_MULTIPLE);
                        if ($dq_row && isset($dq_row->assoc_status)) {
                            $doc_assoc_status = (string)$dq_row->assoc_status;
                        }
                    }

                    $preserved_challenge_status = $existing->challenge_status ?? null;
                    $preserved_resolution_status = $existing->resolution_status ?? null;
                    $preserved_active_qreviewid = $existing->active_qreviewid ?? null;
                    $preserved_synced_at = $existing->synced_from_review_at ?? null;
                    $has_active_challenge_or_review = false;

                    if ($has_step9_tables) {
                        $chal = $DB->get_record('studyquestai_challenges', ['questionattemptid' => $qatt_id]);
                        if ($chal) {
                            $preserved_challenge_status = 'challenged';
                            if (!empty($chal->qreviewid)) {
                                $preserved_active_qreviewid = (int)$chal->qreviewid;
                            }
                        }

                        // Check active or latest review for the attempted original version!
                        $check_qvid = ($existing && !empty($existing->original_qversionid))
                            ? (int)$existing->original_qversionid
                            : $qversion_id;
                        if ($check_qvid && $doc_id) {
                            $rev_sql = "SELECT * FROM {studyquestai_qreviews}
                                         WHERE courseid = ? AND qversionid = ? AND documentid = ?
                                      ORDER BY review_round DESC, id DESC";
                            $revs = $DB->get_records_sql($rev_sql, [$course_id, $check_qvid, $doc_id], 0, 1);
                            $latest_rev = $revs ? reset($revs) : null;
                            if ($latest_rev) {
                                $preserved_active_qreviewid = (int)$latest_rev->id;
                                if (in_array($latest_rev->review_status, challenge_service::ACTIVE_REVIEW_STATUSES, true)) {
                                    $has_active_challenge_or_review = true;
                                    $preserved_resolution_status = $latest_rev->review_status === 'deferred'
                                        ? 'deferred_hold'
                                        : 'pending_challenge_hold';
                                } elseif ($latest_rev->review_status === 'question_verified') {
                                    $preserved_resolution_status = 'verified_valid';
                                } elseif ($latest_rev->review_status === 'corrected') {
                                    if ($latest_rev->resolution_policy === 'preserve_grades_exclude_evidence') {
                                        $preserved_resolution_status = 'preserved_excluded';
                                    } elseif ($latest_rev->resolution_policy === 'accept_multiple_answers') {
                                        $preserved_resolution_status = 'accepted_multiple';
                                    } elseif ($latest_rev->resolution_policy === 'metadata_only_sync') {
                                        $preserved_resolution_status = 'metadata_only_sync';
                                    } else {
                                        $preserved_resolution_status = 'corrected_regraded';
                                    }
                                } elseif ($latest_rev->review_status === 'invalidated') {
                                    $preserved_resolution_status = $latest_rev->resolution_policy === 'preserve_grades_exclude_evidence'
                                        ? 'preserved_excluded'
                                        : 'invalidated';
                                } elseif ($latest_rev->review_status === 'rejected') {
                                    $preserved_resolution_status = $latest_rev->resolution_policy === 'preserve_grades_exclude_evidence'
                                        ? 'preserved_excluded'
                                        : 'verified_valid';
                                }
                            }
                        }

                        if ($has_regrade_table && !$preserved_resolution_status) {
                            $rg_item = $DB->get_record_sql(
                                "SELECT * FROM {studyquestai_regrade_items} WHERE questionattemptid = ? ORDER BY id DESC",
                                [$qatt_id],
                                IGNORE_MULTIPLE
                            );
                            if ($rg_item && $rg_item->status === 'applied') {
                                if ($rg_item->new_evidence_status === self::EVIDENCE_EXCLUDED) {
                                    $preserved_resolution_status = 'invalidated';
                                } elseif ($rg_item->new_evidence_status === self::EVIDENCE_ELIGIBLE) {
                                    $preserved_resolution_status = 'corrected_regraded';
                                }
                            }
                        }
                    }

                    // Step 10 compatibility: a metadata-only approval does not replace the native
                    // attempted question. Retain the last approved metadata when backfill reloads
                    // the original native version, including during a later unresolved review.
                    if ($has_step9_tables && !empty($check_qvid) && $doc_id) {
                        $metadatareviews = $DB->get_records_sql(
                            "SELECT v.id, v.question_type, v.difficulty, v.learning_objective
                               FROM {studyquestai_qreviews} qr
                               JOIN {studyquestai_qversions} v ON v.id = qr.corrected_qversionid
                              WHERE qr.courseid = ? AND qr.qversionid = ? AND qr.documentid = ?
                                AND qr.review_status = 'corrected' AND qr.resolution_policy = 'metadata_only_sync'
                                AND v.questionid = ?
                           ORDER BY qr.teacher_decided_at DESC, qr.id DESC",
                            [$course_id, $check_qvid, $doc_id, $question_id], 0, 1
                        );
                        if ($approvedmeta = reset($metadatareviews)) {
                            $qtype = $approvedmeta->question_type;
                            $diff = $approvedmeta->difficulty;
                            $lo = $approvedmeta->learning_objective;
                        }
                    }

                    // Evidence eligibility (Step 8D + Step 9 refinement).
                    $elig = self::evaluate_evidence_eligibility([
                        'ownership_mismatch'             => $ownership_mismatch,
                        'course_mismatch'                => $course_mismatch,
                        'questionid'                     => $question_id,
                        'qversionid'                     => $qversion_id,
                        'bank_status'                    => $sq_question ? $sq_question->status : null,
                        'doc_assoc_status'               => $doc_assoc_status,
                        'decode_error_reason'            => $decode_error_reason,
                        'response_outcome'               => $response_outcome,
                        'selected_index'                 => $selected_index,
                        'fraction'                       => $fraction,
                        'flagged'                        => $flagged,
                        'flag_dismissed'                 => ($preserved_challenge_status === 'flag_dismissed'),
                        'has_active_challenge_or_review' => $has_active_challenge_or_review,
                        'approved_resolution_status'     => $preserved_resolution_status,
                    ]);

                    $counts_by_evidence[$elig['status']]++;

                    $row = new \stdClass();
                    $row->userid                    = (int)$attempt->userid;
                    $row->courseid                  = $course_id;
                    $row->assessmentid              = $assessment ? (int)$assessment->id : null;
                    $row->folderid                  = $folderid;
                    $row->documentid                = $doc_id;
                    $row->doc_version               = $doc_ver;
                    $row->quizid                    = (int)$quiz->id;
                    $row->quizcmid                  = $quiz_cmid;
                    $row->quizattemptid             = (int)$attempt->id;
                    $row->attempt_number            = (int)$attempt->attempt;
                    $row->questionusageid           = (int)$attempt->uniqueid;
                    $row->questionattemptid         = $qatt_id;
                    $row->slot_number               = (int)$slot;
                    $row->questionid                = $question_id;
                    $row->qversionid                = $qversion_id;
                    $row->version_num               = $version_num;
                    $row->moodle_questionid         = $moodle_qid;
                    $row->topicid                   = $topic_id;
                    $row->subtopicid                = $subtopic_id;
                    $row->question_type             = $qtype;
                    $row->difficulty                = $diff;
                    $row->learning_objective        = $lo;
                    $row->selected_index            = $selected_index;
                    $row->canonical_answer_index    = $canonical_answer_index;
                    $row->selected_answerid         = $selected_answerid;
                    $row->selected_answer_text      = $selected_answer_text;
                    $row->shuffle_order_json        = $order_valid ? json_encode($order_ids) : null;
                    $row->correct_answerid          = $correct_answerid;
                    $row->correct_answer_text       = $correct_answer_text;
                    $row->grading_state             = $grading_state;
                    $row->fraction                  = $fraction;
                    $row->awarded_marks             = $awarded_marks;
                    $row->max_marks                 = round($max_marks, 5);
                    $row->response_outcome          = $response_outcome;
                    $row->flagged                   = $flagged;
                    $row->evidence_status           = $elig['status'];
                    $row->evidence_exclusion_reason = $elig['reason'];
                    $row->submitted_at              = $submitted_at;
                    // Preserve original snapshot and Step 9 status fields when columns exist.
                    $row->original_qversionid       = ($existing && $existing->original_qversionid !== null)
                        ? (int)$existing->original_qversionid
                        : ($aq_rec && !empty($aq_rec->qversionid) ? (int)$aq_rec->qversionid : $qversion_id);
                    $row->original_grading_state    = ($existing && $existing->original_grading_state !== null) ? $existing->original_grading_state : null;
                    $row->original_fraction         = ($existing && $existing->original_fraction !== null) ? $existing->original_fraction : null;
                    $row->original_awarded_marks    = ($existing && $existing->original_awarded_marks !== null) ? $existing->original_awarded_marks : null;
                    $row->challenge_status          = $preserved_challenge_status;
                    $row->resolution_status         = $preserved_resolution_status;
                    $row->active_qreviewid          = $preserved_active_qreviewid;
                    $row->synced_from_review_at     = $preserved_synced_at;

                    if ($existing) {
                        if (self::has_material_changes($existing, $row)) {
                            $row->id = (int)$existing->id;
                            $row->timecreated = (int)$existing->timecreated;
                            $row->timemodified = $now;
                            $DB->update_record('studyquestai_responses', $row);
                            $updated++;
                        } else {
                            $row->id = (int)$existing->id;
                            $row->timecreated = (int)$existing->timecreated;
                            $row->timemodified = (int)$existing->timemodified;
                            $unchanged++;
                        }
                    } else {
                        $row->timecreated = $now;
                        $row->timemodified = $now;
                        $row->id = $DB->insert_record('studyquestai_responses', $row);
                        $created++;
                    }
                    $saved_rows[] = $row;
                }

                // Keep studyquestai_assessments completion status synchronized consistently.
                if ($assessment && !$ownership_mismatch && !$course_mismatch) {
                    assessment_service::compute_effective_assessment_status($assessment, (int)$attempt->userid);
                }

                if ($created || $updated || !$DB->record_exists('studyquestai_mastery_state',
                        ['courseid' => $course_id, 'userid' => (int)$attempt->userid])) {
                    mastery_service::request_refresh($course_id, (int)$attempt->userid, 'response_extraction');
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }

            return [
                'status'                    => 'ok',
                'quizattemptid'             => $quizattemptid,
                'quizid'                    => (int)$quiz->id,
                'courseid'                  => $course_id,
                'userid'                    => (int)$attempt->userid,
                'assessmentid'              => $assessment ? (int)$assessment->id : null,
                'total_slots'               => count($saved_rows),
                'created'                   => $created,
                'updated'                   => $updated,
                'unchanged'                 => $unchanged,
                'unmapped_questions'        => $unmapped_count,
                'eligible_count'            => $counts_by_evidence[self::EVIDENCE_ELIGIBLE],
                'pending_review_count'      => $counts_by_evidence[self::EVIDENCE_PENDING_REVIEW],
                'excluded_count'            => $counts_by_evidence[self::EVIDENCE_EXCLUDED],
                'responses'                 => $saved_rows,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Check whether extracted fields differ materially from an existing response record
     * so repeated idempotent extraction avoids unnecessary DB writes while catching any
     * regrade, flag change, or question status update.
     */
    protected static function has_material_changes(\stdClass $existing, \stdClass $candidate): bool {
        $int_fields = [
            'userid', 'courseid', 'assessmentid', 'folderid', 'documentid', 'doc_version',
            'quizid', 'quizcmid', 'quizattemptid', 'attempt_number', 'questionusageid',
            'slot_number', 'questionid', 'qversionid', 'version_num', 'moodle_questionid',
            'topicid', 'subtopicid', 'selected_index', 'canonical_answer_index',
            'selected_answerid', 'correct_answerid', 'flagged', 'submitted_at',
            'original_qversionid', 'active_qreviewid',
        ];
        foreach ($int_fields as $f) {
            $ev = $existing->$f === null ? null : (int)$existing->$f;
            $cv = $candidate->$f === null ? null : (int)$candidate->$f;
            if ($ev !== $cv) {
                return true;
            }
        }

        $str_fields = [
            'question_type', 'difficulty', 'learning_objective', 'selected_answer_text',
            'shuffle_order_json', 'correct_answer_text', 'grading_state',
            'response_outcome', 'evidence_status', 'evidence_exclusion_reason',
            'challenge_status', 'resolution_status',
        ];
        foreach ($str_fields as $f) {
            $ev = $existing->$f === null ? null : (string)$existing->$f;
            $cv = $candidate->$f === null ? null : (string)$candidate->$f;
            if ($ev !== $cv) {
                return true;
            }
        }

        $float_fields = ['fraction', 'awarded_marks', 'max_marks'];
        foreach ($float_fields as $f) {
            $ev = $existing->$f === null ? null : (float)$existing->$f;
            $cv = $candidate->$f === null ? null : (float)$candidate->$f;
            if (($ev === null) !== ($cv === null)) {
                return true;
            }
            if ($ev !== null && abs($ev - $cv) > 0.00001) {
                return true;
            }
        }

        return false;
    }

    /**
     * Backfill or reprocess completed non-preview attempts in a course.
     *
     * Options:
     *   - quiz_id (?int)            : restrict to a single quiz ID
     *   - assessment_id (?int)      : restrict to a single assessment's quiz+user
     *   - document_id (?int)        : restrict to attempts tied to a document (diagnostic assessments or mapped qmap)
     *   - diagnostic_only (bool)    : process only attempts linked to studyquestai_assessments
     *   - reprocess (bool)          : re-evaluate already-extracted attempts as well (flags, regrades, status changes)
     *   - sync_stale_only (bool)    : during background cron, extract missing attempts + attempts with changed flags/steps/statuses
     *
     * @param int   $course_id
     * @param array $options
     * @return array Aggregated backfill report
     */
    public static function backfill_course_responses(int $course_id, array $options = []): array {
        global $DB;

        if ($course_id <= 0) {
            throw new \InvalidArgumentException('Valid course_id is required', 400);
        }

        $where = ['qz.course = :cid', 'qa.preview = 0', "qa.state = 'finished'"];
        $params = ['cid' => $course_id];

        if (!empty($options['quiz_id'])) {
            $where[] = 'qz.id = :qid';
            $params['qid'] = (int)$options['quiz_id'];
        }
        if (!empty($options['assessment_id'])) {
            $ass = $DB->get_record('studyquestai_assessments', [
                'id'       => (int)$options['assessment_id'],
                'courseid' => $course_id,
            ]);
            if (!$ass) {
                throw new \InvalidArgumentException("Assessment id={$options['assessment_id']} not found in course {$course_id}", 404);
            }
            if (empty($ass->quiz_id)) {
                return [
                    'status'                    => 'ok',
                    'course_id'                 => $course_id,
                    'attempts_scanned'          => 0,
                    'attempts_processed'        => 0,
                    'skipped_unmapped_attempts' => 0,
                    'unmapped_legacy_quizzes'   => [],
                    'responses_created'         => 0,
                    'responses_updated'         => 0,
                    'responses_unchanged'       => 0,
                    'unmapped_question_count'   => 0,
                    'eligible_count'            => 0,
                    'pending_review_count'      => 0,
                    'excluded_count'            => 0,
                    'failed_attempts'           => [],
                ];
            }
            $where[] = 'qz.id = :assquiz';
            $where[] = 'qa.userid = :assuid';
            $params['assquiz'] = (int)$ass->quiz_id;
            $params['assuid'] = (int)$ass->userid;
        }
        if (!empty($options['diagnostic_only'])) {
            $where[] = 'EXISTS (SELECT 1 FROM {studyquestai_assessments} sa WHERE sa.quiz_id = qz.id AND sa.courseid = qz.course)';
        }
        if (!empty($options['document_id'])) {
            $docid = (int)$options['document_id'];
            $where[] = "(EXISTS (SELECT 1 FROM {studyquestai_assessments} sad WHERE sad.quiz_id = qz.id AND sad.documentid = :docid1)
                         OR EXISTS (
                             SELECT 1
                               FROM {question_attempts} qatt
                               JOIN {studyquestai_moodle_qmap} mq ON mq.moodle_questionid = qatt.questionid AND mq.courseid = qz.course
                               JOIN {studyquestai_qversions} qv ON qv.id = mq.qversionid
                               JOIN {studyquestai_questions} sq ON sq.id = qv.questionid
                              WHERE qatt.questionusageid = qa.uniqueid
                                AND (qv.documentid = :docid2 OR sq.documentid = :docid3)
                         ))";
            $params['docid1'] = $docid;
            $params['docid2'] = $docid;
            $params['docid3'] = $docid;
        }

        $reprocess = !empty($options['reprocess']);
        $sync_stale_only = !empty($options['sync_stale_only']);

        $sql = "SELECT qa.id AS quizattemptid, qa.quiz, qa.userid, qa.uniqueid, qz.name AS quizname,
                       (SELECT COUNT(1) FROM {question_attempts} qatt WHERE qatt.questionusageid = qa.uniqueid) AS slot_count,
                       (SELECT COUNT(1) FROM {studyquestai_responses} sr WHERE sr.quizattemptid = qa.id) AS extracted_count,
                       (SELECT COUNT(1)
                          FROM {question_attempts} qatt
                          JOIN {studyquestai_responses} sr ON sr.questionattemptid = qatt.id
                         WHERE qatt.questionusageid = qa.uniqueid
                           AND (
                               qatt.flagged <> sr.flagged
                               OR EXISTS (
                                   SELECT 1 FROM {question_attempt_steps} qas
                                    WHERE qas.questionattemptid = qatt.id
                                      AND qas.timecreated > sr.timemodified
                               )
                               OR EXISTS (
                                   SELECT 1 FROM {studyquestai_questions} sq
                                    WHERE sq.id = sr.questionid
                                      AND (
                                          (sq.status <> 'active' AND sr.evidence_status <> 'excluded')
                                          OR (sq.status = 'active' AND sr.evidence_exclusion_reason IN ('question_quarantined', 'question_retired') AND (sr.resolution_status IS NULL OR sr.resolution_status = ''))
                                      )
                               )
                           )) AS stale_row_count
                  FROM {quiz_attempts} qa
                  JOIN {quiz} qz ON qz.id = qa.quiz
                 WHERE " . implode(' AND ', $where) . "
              ORDER BY qa.id ASC";

        $attempts = $DB->get_records_sql($sql, $params);

        $scanned = count($attempts);
        $processed = 0;
        $skipped_unmapped = 0;
        $unmapped_legacy = [];
        $total_created = 0;
        $total_updated = 0;
        $total_unchanged = 0;
        $total_unmapped_qs = 0;
        $eligible = 0;
        $pending = 0;
        $excluded = 0;
        $failed = [];

        foreach ($attempts as $att) {
            $is_missing = ((int)$att->extracted_count < (int)$att->slot_count);
            $is_stale = ((int)$att->stale_row_count > 0);
            if ($sync_stale_only && !$reprocess && !$is_missing && !$is_stale) {
                continue;
            }
            // If neither reprocess nor sync_stale_only is set, default to safe idempotent extraction
            // (process missing AND stale, or all if reprocess is requested).
            if (!$reprocess && !$is_missing && !$is_stale) {
                continue;
            }

            try {
                $res = self::extract_attempt((int)$att->quizattemptid, [
                    'expected_course_id'          => $course_id,
                    'skip_if_completely_unmapped' => true,
                    'trigger'                     => $reprocess ? 'backfill_reprocess' : 'backfill',
                ]);
                if ($res['status'] === 'skipped_unmapped_legacy') {
                    $skipped_unmapped++;
                    $unmapped_legacy[] = [
                        'quiz_id'       => (int)$att->quiz,
                        'quiz_name'     => $att->quizname,
                        'quizattemptid' => (int)$att->quizattemptid,
                        'userid'        => (int)$att->userid,
                        'slot_count'    => (int)$att->slot_count,
                    ];
                } else if ($res['status'] === 'ok') {
                    $processed++;
                    $total_created += (int)$res['created'];
                    $total_updated += (int)$res['updated'];
                    $total_unchanged += (int)$res['unchanged'];
                    $total_unmapped_qs += (int)$res['unmapped_questions'];
                    $eligible += (int)$res['eligible_count'];
                    $pending += (int)$res['pending_review_count'];
                    $excluded += (int)$res['excluded_count'];
                }
            } catch (\Throwable $e) {
                $failed[] = [
                    'quizattemptid' => (int)$att->quizattemptid,
                    'quiz_id'       => (int)$att->quiz,
                    'error'         => $e->getMessage(),
                ];
            }
        }

        return [
            'status'                    => 'ok',
            'course_id'                 => $course_id,
            'attempts_scanned'          => $scanned,
            'attempts_processed'        => $processed,
            'skipped_unmapped_attempts' => $skipped_unmapped,
            'unmapped_legacy_attempts'  => $unmapped_legacy,
            'responses_created'         => $total_created,
            'responses_updated'         => $total_updated,
            'responses_unchanged'       => $total_unchanged,
            'unmapped_question_count'   => $total_unmapped_qs,
            'eligible_count'            => $eligible,
            'pending_review_count'      => $pending,
            'excluded_count'            => $excluded,
            'failed_attempts'           => $failed,
        ];
    }

    /**
     * Build shared SQL WHERE + params for filtered response queries & summaries.
     */
    protected static function build_response_filters_sql(array $filters): array {
        $course_id = (int)($filters['course_id'] ?? 0);
        if ($course_id <= 0) {
            throw new \InvalidArgumentException('course_id is required', 400);
        }

        $where = ['r.courseid = :courseid'];
        $params = ['courseid' => $course_id];

        $int_map = [
            'user_id'         => 'r.userid',
            'student_id'      => 'r.userid',
            'assessment_id'   => 'r.assessmentid',
            'folder_id'       => 'r.folderid',
            'document_id'     => 'r.documentid',
            'doc_version'     => 'r.doc_version',
            'quiz_id'         => 'r.quizid',
            'quiz_attempt_id' => 'r.quizattemptid',
            'attempt_id'      => 'r.quizattemptid',
            'topic_id'        => 'r.topicid',
            'subtopic_id'     => 'r.subtopicid',
            'question_id'     => 'r.questionid',
            'qversion_id'     => 'r.qversionid',
        ];
        foreach ($int_map as $key => $col) {
            if (isset($filters[$key]) && $filters[$key] !== '' && $filters[$key] !== null) {
                $val = (int)$filters[$key];
                if ($val > 0) {
                    $pname = str_replace('.', '_', $col) . '_' . $key;
                    $where[] = "$col = :$pname";
                    $params[$pname] = $val;
                }
            }
        }

        $str_map = [
            'question_type' => 'r.question_type',
            'difficulty'    => 'r.difficulty',
        ];
        foreach ($str_map as $key => $col) {
            if (!empty($filters[$key])) {
                $where[] = "$col = :$key";
                $params[$key] = trim((string)$filters[$key]);
            }
        }

        if (isset($filters['flagged']) && $filters['flagged'] !== '' && $filters['flagged'] !== null) {
            $fval = $filters['flagged'];
            $fint = is_bool($fval)
                ? ($fval ? 1 : 0)
                : (in_array(strtolower((string)$fval), ['1', 'true', 'yes'], true) ? 1 : 0);
            $where[] = 'r.flagged = :flagged';
            $params['flagged'] = $fint;
        }

        if (!empty($filters['evidence_status'])) {
            $es = strtolower(trim((string)$filters['evidence_status']));
            if (!in_array($es, self::VALID_EVIDENCE_STATUSES, true)) {
                throw new \InvalidArgumentException("Invalid evidence_status '$es'", 400);
            }
            $where[] = 'r.evidence_status = :evstatus';
            $params['evstatus'] = $es;
        }

        if (!empty($filters['response_outcome'])) {
            $ro = strtolower(trim((string)$filters['response_outcome']));
            if (!in_array($ro, self::VALID_OUTCOMES, true)) {
                throw new \InvalidArgumentException("Invalid response_outcome '$ro'", 400);
            }
            $where[] = 'r.response_outcome = :rostatus';
            $params['rostatus'] = $ro;
        }

        return [implode(' AND ', $where), $params];
    }

    /**
     * Query extracted persistent student responses with multi-dimensional filters.
     * Strips answer keys (`correct_answerid`, `correct_answer_text`) unless `$include_answer_keys` is true.
     */
    public static function list_responses(array $filters, bool $include_answer_keys = false): array {
        global $DB;

        list($where_sql, $params) = self::build_response_filters_sql($filters);

        $limit = isset($filters['limit']) ? (int)$filters['limit'] : 0;
        $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
        if ($limit < 0) {
            $limit = 0;
        }

        $sql = "SELECT r.*,
                       u.username, u.firstname, u.lastname,
                       t.canonical_name AS topic_name,
                       st.canonical_name AS subtopic_name,
                       d.filename AS document_filename,
                       qv.question_text, qv.topic_label, qv.subtopic_label,
                       sq.status AS bank_question_status
                  FROM {studyquestai_responses} r
                  JOIN {user} u ON u.id = r.userid
             LEFT JOIN {studyquestai_topics} t ON t.id = r.topicid
             LEFT JOIN {studyquestai_topics} st ON st.id = r.subtopicid
             LEFT JOIN {studyquestai_documents} d ON d.id = r.documentid
             LEFT JOIN {studyquestai_qversions} qv ON qv.id = r.qversionid
             LEFT JOIN {studyquestai_questions} sq ON sq.id = r.questionid
                 WHERE $where_sql
              ORDER BY r.submitted_at ASC, r.quizattemptid ASC, r.slot_number ASC, r.id ASC";

        $rows = $DB->get_records_sql($sql, $params, $offset, $limit);
        $total_count = (int)$DB->count_records_sql(
            "SELECT COUNT(r.id) FROM {studyquestai_responses} r WHERE $where_sql",
            $params
        );

        $items = [];
        foreach ($rows as $r) {
            $entry = [
                'response_id'               => (int)$r->id,
                'user_id'                   => (int)$r->userid,
                'username'                  => $r->username,
                'student_name'              => trim($r->firstname . ' ' . $r->lastname),
                'course_id'                 => (int)$r->courseid,
                'assessment_id'             => $r->assessmentid ? (int)$r->assessmentid : null,
                'folder_id'                 => $r->folderid ? (int)$r->folderid : null,
                'document_id'               => $r->documentid ? (int)$r->documentid : null,
                'doc_version'               => $r->doc_version ? (int)$r->doc_version : null,
                'document_filename'         => $r->document_filename,
                'quiz_id'                   => (int)$r->quizid,
                'quiz_cmid'                 => $r->quizcmid ? (int)$r->quizcmid : null,
                'quiz_attempt_id'           => (int)$r->quizattemptid,
                'attempt_number'            => (int)$r->attempt_number,
                'question_usage_id'         => (int)$r->questionusageid,
                'question_attempt_id'       => (int)$r->questionattemptid,
                'slot_number'               => (int)$r->slot_number,
                'question_id'               => $r->questionid ? (int)$r->questionid : null,
                'qversion_id'               => $r->qversionid ? (int)$r->qversionid : null,
                'version_num'               => $r->version_num ? (int)$r->version_num : null,
                'moodle_question_id'        => (int)$r->moodle_questionid,
                'bank_question_status'      => $r->bank_question_status,
                'topic_id'                  => $r->topicid ? (int)$r->topicid : null,
                'subtopic_id'               => $r->subtopicid ? (int)$r->subtopicid : null,
                'topic'                     => $r->topic_name ?: $r->topic_label,
                'subtopic'                  => $r->subtopic_name ?: $r->subtopic_label,
                'question_type'             => $r->question_type,
                'difficulty'                => $r->difficulty,
                'learning_objective'        => $r->learning_objective,
                'question_text'             => $r->question_text,
                'selected_index'            => $r->selected_index !== null ? (int)$r->selected_index : null,
                'canonical_answer_index'    => $r->canonical_answer_index !== null ? (int)$r->canonical_answer_index : null,
                'selected_answer_id'        => $r->selected_answerid ? (int)$r->selected_answerid : null,
                'selected_answer_text'      => $r->selected_answer_text,
                'shuffle_order'             => $r->shuffle_order_json ? json_decode((string)$r->shuffle_order_json, true) : null,
                'grading_state'             => $r->grading_state,
                'fraction'                  => $r->fraction !== null ? (float)$r->fraction : null,
                'awarded_marks'             => $r->awarded_marks !== null ? (float)$r->awarded_marks : null,
                'max_marks'                 => (float)$r->max_marks,
                'response_outcome'          => $r->response_outcome,
                'flagged'                   => (bool)$r->flagged,
                'evidence_status'           => $r->evidence_status,
                'evidence_exclusion_reason' => $r->evidence_exclusion_reason,
                'original_qversion_id'      => isset($r->original_qversionid) && $r->original_qversionid ? (int)$r->original_qversionid : null,
                'challenge_status'          => $r->challenge_status ?? null,
                'resolution_status'         => $r->resolution_status ?? null,
                'active_qreviewid'          => isset($r->active_qreviewid) && $r->active_qreviewid ? (int)$r->active_qreviewid : null,
                'is_revisit_flag_only'      => ((bool)$r->flagged && empty($r->challenge_status)),
                'is_unconfirmed_flag'       => ((bool)$r->flagged && empty($r->challenge_status)),
                'submitted_at'              => (int)$r->submitted_at,
                'timecreated'               => (int)$r->timecreated,
                'timemodified'              => (int)$r->timemodified,
            ];

            if ($include_answer_keys) {
                $entry['correct_answer_id']   = $r->correct_answerid ? (int)$r->correct_answerid : null;
                $entry['correct_answer_text'] = $r->correct_answer_text;
            }

            $items[] = $entry;
        }

        return [
            'status'               => 'ok',
            'course_id'            => (int)$filters['course_id'],
            'total_count'          => $total_count,
            'count'                => count($items),
            'answer_keys_included' => $include_answer_keys,
            'responses'            => $items,
        ];
    }

    /**
     * Return aggregate counts grouped by evidence status, response outcome, and flag state
     * without fabricating Bayesian mastery scores (Step 8 boundary).
     */
    public static function get_response_summary(array $filters): array {
        global $DB;

        list($where_sql, $params) = self::build_response_filters_sql($filters);

        $rows = $DB->get_records_sql(
            "SELECT CONCAT(r.evidence_status, ':', r.response_outcome, ':', r.flagged) AS bucket_key,
                    r.evidence_status, r.response_outcome, r.flagged, COUNT(r.id) AS cnt
               FROM {studyquestai_responses} r
              WHERE $where_sql
           GROUP BY r.evidence_status, r.response_outcome, r.flagged",
            $params
        );

        $by_evidence = [
            self::EVIDENCE_ELIGIBLE       => 0,
            self::EVIDENCE_PENDING_REVIEW => 0,
            self::EVIDENCE_EXCLUDED       => 0,
        ];
        $by_outcome = [
            self::OUTCOME_CORRECT           => 0,
            self::OUTCOME_INCORRECT         => 0,
            self::OUTCOME_PARTIALLY_CORRECT => 0,
            self::OUTCOME_UNANSWERED        => 0,
            self::OUTCOME_UNGRADED          => 0,
        ];
        $flagged_count = 0;
        $total = 0;

        foreach ($rows as $row) {
            $c = (int)$row->cnt;
            $total += $c;
            if (isset($by_evidence[$row->evidence_status])) {
                $by_evidence[$row->evidence_status] += $c;
            }
            if (isset($by_outcome[$row->response_outcome])) {
                $by_outcome[$row->response_outcome] += $c;
            }
            if (!empty($row->flagged)) {
                $flagged_count += $c;
            }
        }

        return [
            'status'          => 'ok',
            'course_id'       => (int)$filters['course_id'],
            'total_responses' => $total,
            'flagged_count'   => $flagged_count,
            'by_evidence'     => $by_evidence,
            'by_outcome'      => $by_outcome,
        ];
    }

    /**
     * Step 9I.1 Historical Ordinary-Flag Evidence Reconciliation:
     * Safely promotes legacy `flagged_for_review` (`pending_review` + ordinary flag without any
     * active formal challenge or unresolved review hold) to `eligible` while preserving `flagged = 1`.
     * Never alters student grades, native Moodle flags, unanswered exclusions, or active challenge holds.
     */
    public static function reconcile_ordinary_flag_evidence(
        ?int $course_id = null,
        bool $dry_run = true,
        int $actor_userid = 0
    ): array {
        global $DB;

        $dbman = $DB->get_manager();
        $has_step9_tables = $dbman->table_exists('studyquestai_challenges')
            && $dbman->table_exists('studyquestai_qreviews');
        $has_regrade_table = $dbman->table_exists('studyquestai_regrade_items');
        $has_audit_table = $dbman->table_exists('studyquestai_review_audit');

        $where = "(r.evidence_exclusion_reason = 'flagged_for_review' OR (r.evidence_status = 'pending_review' AND r.flagged = 1))";
        $params = [];
        if ($course_id !== null && $course_id > 0) {
            $where = "r.courseid = :cid AND " . $where;
            $params['cid'] = $course_id;
        }

        $candidates = $DB->get_records_sql(
            "SELECT r.* FROM {studyquestai_responses} r WHERE {$where} ORDER BY r.courseid ASC, r.id ASC",
            $params
        );

        $scanned = count($candidates);
        $reconciled_to_eligible = 0;
        $retained_active_hold = 0;
        $reclassified_excluded = 0;
        $already_clean = 0;
        $samples = [];
        $now = time();

        $tx = $DB->start_delegated_transaction();
        try {
            foreach ($candidates as $r) {
                $cid = (int)$r->courseid;
                $qatt_id = (int)$r->questionattemptid;
                $qid = $r->questionid ? (int)$r->questionid : null;
                $qvid = $r->qversionid ? (int)$r->qversionid : null;
                $orig_qvid = !empty($r->original_qversionid) ? (int)$r->original_qversionid : $qvid;
                $docid = $r->documentid ? (int)$r->documentid : null;

                $sq_question = $qid ? $DB->get_record('studyquestai_questions', ['id' => $qid]) : null;
                $doc_assoc_status = null;
                if ($docid && $qid) {
                    $dq = $DB->get_record('studyquestai_doc_questions', ['documentid' => $docid, 'questionid' => $qid], '*', IGNORE_MULTIPLE);
                    if ($dq && isset($dq->assoc_status)) {
                        $doc_assoc_status = (string)$dq->assoc_status;
                    }
                }

                $has_active_challenge_or_review = false;
                $res_status = $r->resolution_status ?? null;
                $active_qreviewid = $r->active_qreviewid ? (int)$r->active_qreviewid : null;

                if ($has_step9_tables) {
                    $chal = $DB->get_record('studyquestai_challenges', ['questionattemptid' => $qatt_id]);
                    if ($chal && !empty($chal->qreviewid)) {
                        $active_qreviewid = (int)$chal->qreviewid;
                    }
                    if ($orig_qvid && $docid) {
                        $revs = $DB->get_records_sql(
                            "SELECT * FROM {studyquestai_qreviews}
                              WHERE courseid = ? AND qversionid = ? AND documentid = ?
                           ORDER BY review_round DESC, id DESC",
                            [$cid, $orig_qvid, $docid],
                            0,
                            1
                        );
                        $latest_rev = $revs ? reset($revs) : null;
                        if ($latest_rev) {
                            $active_qreviewid = (int)$latest_rev->id;
                            if (in_array($latest_rev->review_status, challenge_service::ACTIVE_REVIEW_STATUSES, true)) {
                                $has_active_challenge_or_review = true;
                                $res_status = ($latest_rev->review_status === 'deferred') ? 'deferred_hold' : 'pending_challenge_hold';
                            } elseif ($latest_rev->review_status === 'question_verified') {
                                $res_status = 'verified_valid';
                            } elseif ($latest_rev->review_status === 'corrected') {
                                if ($latest_rev->resolution_policy === 'preserve_grades_exclude_evidence') {
                                    $res_status = 'preserved_excluded';
                                } elseif ($latest_rev->resolution_policy === 'accept_multiple_answers') {
                                    $res_status = 'accepted_multiple';
                                } elseif ($latest_rev->resolution_policy === 'metadata_only_sync') {
                                    $res_status = 'metadata_only_sync';
                                } else {
                                    $res_status = 'corrected_regraded';
                                }
                            } elseif ($latest_rev->review_status === 'invalidated') {
                                $res_status = ($latest_rev->resolution_policy === 'preserve_grades_exclude_evidence')
                                    ? 'preserved_excluded'
                                    : 'invalidated';
                            } elseif ($latest_rev->review_status === 'rejected') {
                                $res_status = ($latest_rev->resolution_policy === 'preserve_grades_exclude_evidence')
                                    ? 'preserved_excluded'
                                    : 'verified_valid';
                            }
                        } elseif ($chal && in_array($chal->status, challenge_service::ACTIVE_REVIEW_STATUSES, true)) {
                            $has_active_challenge_or_review = true;
                            $res_status = 'pending_challenge_hold';
                        }
                    } elseif ($chal && in_array($chal->status, challenge_service::ACTIVE_REVIEW_STATUSES, true)) {
                        $has_active_challenge_or_review = true;
                        $res_status = 'pending_challenge_hold';
                    }

                    if ($has_regrade_table && !$res_status) {
                        $rg = $DB->get_record_sql(
                            "SELECT * FROM {studyquestai_regrade_items} WHERE questionattemptid = ? ORDER BY id DESC",
                            [$qatt_id],
                            IGNORE_MULTIPLE
                        );
                        if ($rg && $rg->status === 'applied') {
                            $res_status = ($rg->new_evidence_status === self::EVIDENCE_EXCLUDED)
                                ? 'invalidated'
                                : 'corrected_regraded';
                        }
                    }
                }

                // Ownership check: verify attempt still belongs to same user/course.
                $att = $DB->get_record('quiz_attempts', ['id' => (int)$r->quizattemptid]);
                $ownership_mismatch = (!$att || (int)$att->userid !== (int)$r->userid);
                $course_mismatch = ($r->documentid && $sq_question && (int)$sq_question->courseid !== $cid);

                $elig = self::evaluate_evidence_eligibility([
                    'ownership_mismatch'             => $ownership_mismatch,
                    'course_mismatch'                => $course_mismatch,
                    'questionid'                     => $qid,
                    'qversionid'                     => $qvid,
                    'bank_status'                    => $sq_question ? $sq_question->status : null,
                    'doc_assoc_status'               => $doc_assoc_status,
                    'decode_error_reason'            => null,
                    'response_outcome'               => (string)$r->response_outcome,
                    'selected_index'                 => $r->selected_index !== null ? (int)$r->selected_index : null,
                    'fraction'                       => $r->fraction !== null ? (float)$r->fraction : null,
                    'flagged'                        => (int)$r->flagged,
                    'flag_dismissed'                 => ($r->challenge_status === 'flag_dismissed'),
                    'has_active_challenge_or_review' => $has_active_challenge_or_review,
                    'approved_resolution_status'     => $res_status,
                ]);

                if ($elig['status'] === self::EVIDENCE_PENDING_REVIEW) {
                    $retained_active_hold++;
                    if (
                        !$dry_run && (
                            $r->evidence_exclusion_reason !== $elig['reason']
                            || $r->resolution_status !== $res_status
                            || (int)$r->active_qreviewid !== (int)$active_qreviewid
                        )
                    ) {
                        $r->evidence_status = self::EVIDENCE_PENDING_REVIEW;
                        $r->evidence_exclusion_reason = $elig['reason'];
                        $r->resolution_status = $res_status;
                        $r->active_qreviewid = $active_qreviewid;
                        $r->timemodified = $now;
                        $DB->update_record('studyquestai_responses', $r);
                    }
                    continue;
                }

                if ($elig['status'] === self::EVIDENCE_ELIGIBLE && $r->evidence_status === self::EVIDENCE_ELIGIBLE && $r->evidence_exclusion_reason === null) {
                    $already_clean++;
                    continue;
                }

                if ($elig['status'] === self::EVIDENCE_ELIGIBLE) {
                    $reconciled_to_eligible++;
                } else {
                    $reclassified_excluded++;
                }

                if (count($samples) < 50) {
                    $samples[] = [
                        'response_id'      => (int)$r->id,
                        'course_id'        => $cid,
                        'user_id'          => (int)$r->userid,
                        'quiz_attempt_id'  => (int)$r->quizattemptid,
                        'slot_number'      => (int)$r->slot_number,
                        'flagged'          => (bool)$r->flagged,
                        'old_status'       => $r->evidence_status,
                        'old_reason'       => $r->evidence_exclusion_reason,
                        'new_status'       => $elig['status'],
                        'new_reason'       => $elig['reason'],
                    ];
                }

                if (!$dry_run) {
                    $old_ev = $r->evidence_status;
                    $old_reason = $r->evidence_exclusion_reason;
                    $r->evidence_status = $elig['status'];
                    $r->evidence_exclusion_reason = $elig['reason'];
                    $r->active_qreviewid = $active_qreviewid;
                    $r->resolution_status = $res_status;
                    $r->timemodified = $now;
                    $DB->update_record('studyquestai_responses', $r);

                    if ($has_audit_table) {
                        $audit = new \stdClass();
                        $audit->courseid                 = $cid;
                        $audit->qreviewid                = $active_qreviewid ?: null;
                        $audit->challengeid              = null;
                        $audit->actor_userid             = $actor_userid;
                        $audit->action                   = 'ordinary_flag_reconciled';
                        $audit->old_status               = $old_ev;
                        $audit->new_status               = $elig['status'];
                        $audit->quizattemptid            = (int)$r->quizattemptid;
                        $audit->questionattemptid        = $qatt_id;
                        $audit->responseid               = (int)$r->id;
                        $audit->original_qversionid      = $qvid;
                        $audit->new_qversionid           = null;
                        $audit->original_fraction        = $r->fraction !== null ? (float)$r->fraction : null;
                        $audit->new_fraction             = $r->fraction !== null ? (float)$r->fraction : null;
                        $audit->original_evidence_status = $old_ev;
                        $audit->new_evidence_status      = $elig['status'];
                        $audit->details_json             = json_encode([
                            'old_reason'       => $old_reason,
                            'new_reason'       => $elig['reason'],
                            'flagged_preserved'=> ((int)$r->flagged === 1),
                        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        $audit->timecreated              = $now;
                        $DB->insert_record('studyquestai_review_audit', $audit);
                    }
                }
            }
            mastery_service::request_course($course_id, 'evidence_reconciliation');
            $tx->allow_commit();
        } catch (\Throwable $e) {
            $tx->rollback($e);
        }

        return [
            'status'                           => 'ok',
            'dry_run'                          => $dry_run,
            'course_id'                        => $course_id,
            'scanned_count'                    => $scanned,
            'reconciled_to_eligible_count'     => $reconciled_to_eligible,
            'reclassified_excluded_count'      => $reclassified_excluded,
            'retained_active_review_hold_count'=> $retained_active_hold,
            'already_clean_count'              => $already_clean,
            'samples'                          => $samples,
        ];
    }
}
