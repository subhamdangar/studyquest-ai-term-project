<?php
/**
 * Student Challenge, Flag Triage & Consolidated Review Service (Steps 9B, 9C, 9E) for StudyQuest AI.
 *
 * Handles:
 *   - Safe post-submission review inspection & challenge submission (respecting Step 9A review policies)
 *   - Separation of native Moodle revisit flags from confirmed question challenges
 *   - Student flag dismissal (releasing Step 8 pending_review holds while preserving native flag history)
 *   - Teacher promotion of historical unconfirmed flagged reports
 *   - Strict consolidation of challenges by (courseid, qversionid, documentid, doc_version, review_round)
 *   - Distinct-student tracking, duplicate prevention, locking, and review reopening on new evidence
 *   - Student-private "My Question Reviews" queries & teacher queue/detail queries + audit logging
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/question/engine/lib.php');

class challenge_service {

    public const CHALLENGE_REASONS = [
        'incorrect_answer_key'            => 'Incorrect answer key',
        'no_correct_option'               => 'No correct option',
        'multiple_correct_options'        => 'Multiple correct options',
        'ambiguous_question'              => 'Ambiguous question',
        'incorrect_numerical_calculation' => 'Incorrect numerical calculation',
        'missing_info_or_diagram'         => 'Missing information or diagram',
        'not_supported_by_pdf'            => 'Not supported by the educational PDF',
        'incorrect_explanation'           => 'Incorrect explanation',
        'other'                           => 'Other',
    ];

    public const ALL_STORED_REASONS = [
        'incorrect_answer_key'            => 'Incorrect answer key',
        'no_correct_option'               => 'No correct option',
        'multiple_correct_options'        => 'Multiple correct options',
        'ambiguous_question'              => 'Ambiguous question',
        'incorrect_numerical_calculation' => 'Incorrect numerical calculation',
        'missing_info_or_diagram'         => 'Missing information or diagram',
        'not_supported_by_pdf'            => 'Not supported by the educational PDF',
        'incorrect_explanation'           => 'Incorrect explanation',
        'other'                           => 'Other',
        'teacher_flag_promotion'          => 'Promoted from unconfirmed student flag(s)',
    ];

    public const ACTIVE_REVIEW_STATUSES = [
        'submitted',
        'queued',
        'ai_review_in_progress',
        'retry_scheduled',
        'awaiting_teacher_approval',
        'deferred',
        'review_failed',
    ];

    public const RESOLVED_REVIEW_STATUSES = [
        'question_verified',
        'corrected',
        'invalidated',
        'rejected',
    ];

    public const STATUS_LABELS = [
        'submitted'                 => 'Pending Investigation',
        'queued'                    => 'Queued',
        'ai_review_in_progress'     => 'Running AI Investigation',
        'retry_scheduled'           => 'Retry Scheduled',
        'awaiting_teacher_approval' => 'Awaiting Teacher Approval',
        'question_verified'         => 'Verified Valid',
        'corrected'                 => 'Corrected',
        'invalidated'               => 'Invalidated / Quarantined',
        'rejected'                  => 'Proposal Rejected',
        'deferred'                  => 'Deferred',
        'review_failed'             => 'Investigation Failed',
    ];

    public const SEVERITY_WEIGHTS = [
        'no_correct_option'               => 5.0,
        'incorrect_answer_key'            => 4.5,
        'not_supported_by_pdf'            => 4.0,
        'missing_info_or_diagram'         => 4.0,
        'multiple_correct_options'        => 3.5,
        'incorrect_numerical_calculation' => 3.5,
        'ambiguous_question'              => 3.0,
        'incorrect_explanation'           => 2.0,
        'teacher_flag_promotion'          => 1.5,
        'other'                           => 2.0,
    ];

    /**
     * Append an immutable event row to `studyquestai_review_audit`.
     */
    public static function log_audit(
        int $course_id,
        ?int $qreview_id,
        string $action,
        int $actor_userid = 0,
        array $opts = []
    ): int {
        global $DB;

        $rec = new \stdClass();
        $rec->courseid                 = $course_id;
        $rec->qreviewid                = ($qreview_id !== null && $qreview_id > 0) ? $qreview_id : null;
        $rec->challengeid              = !empty($opts['challengeid']) ? (int)$opts['challengeid'] : null;
        $rec->actor_userid             = $actor_userid;
        $rec->action                   = mb_substr($action, 0, 60, 'UTF-8');
        $rec->old_status               = isset($opts['old_status']) ? mb_substr((string)$opts['old_status'], 0, 40, 'UTF-8') : null;
        $rec->new_status               = isset($opts['new_status']) ? mb_substr((string)$opts['new_status'], 0, 40, 'UTF-8') : null;
        $rec->quizattemptid            = !empty($opts['quizattemptid']) ? (int)$opts['quizattemptid'] : null;
        $rec->questionattemptid        = !empty($opts['questionattemptid']) ? (int)$opts['questionattemptid'] : null;
        $rec->responseid               = !empty($opts['responseid']) ? (int)$opts['responseid'] : null;
        $rec->original_qversionid      = !empty($opts['original_qversionid']) ? (int)$opts['original_qversionid'] : null;
        $rec->new_qversionid           = !empty($opts['new_qversionid']) ? (int)$opts['new_qversionid'] : null;
        $rec->original_fraction        = isset($opts['original_fraction']) && $opts['original_fraction'] !== null ? (float)$opts['original_fraction'] : null;
        $rec->new_fraction             = isset($opts['new_fraction']) && $opts['new_fraction'] !== null ? (float)$opts['new_fraction'] : null;
        $rec->original_evidence_status = $opts['original_evidence_status'] ?? null;
        $rec->new_evidence_status      = $opts['new_evidence_status'] ?? null;
        $rec->details_json             = isset($opts['details']) ? json_encode($opts['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $rec->timecreated              = time();

        return (int)$DB->insert_record('studyquestai_review_audit', $rec);
    }

    /**
     * Resolve exact persistent StudyQuest mapping for a quiz attempt's question slot
     * (never conflating historical attempt versions with later current_versionid edits).
     */
    public static function resolve_attempt_slot_mapping(int $quizattemptid, int $slot_or_qatt_id, bool $by_qatt_id = false): array {
        global $DB;

        $attempt = $DB->get_record('quiz_attempts', ['id' => $quizattemptid], '*', MUST_EXIST);
        $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz], '*', MUST_EXIST);
        $course_id = (int)$quiz->course;

        $qatt = $by_qatt_id
            ? $DB->get_record('question_attempts', ['id' => $slot_or_qatt_id, 'questionusageid' => $attempt->uniqueid])
            : $DB->get_record('question_attempts', ['questionusageid' => $attempt->uniqueid, 'slot' => $slot_or_qatt_id]);
        if (!$qatt) {
            throw new \InvalidArgumentException('Question slot not found in this quiz attempt', 404);
        }

        $slot = (int)$qatt->slot;
        $moodle_qid = (int)$qatt->questionid;

        $assessment = $DB->get_record('studyquestai_assessments', [
            'quiz_id'  => (int)$quiz->id,
            'userid'   => (int)$attempt->userid,
            'courseid' => $course_id,
        ]);

        // Load existing extracted response if available (has exact attempted qversionid before any regrade!).
        $existing_resp = $DB->get_record('studyquestai_responses', ['questionattemptid' => (int)$qatt->id]);

        $aq_rec = $assessment
            ? $DB->get_record('studyquestai_assessment_questions', ['assessmentid' => $assessment->id, 'slot_number' => $slot])
            : null;

        $qmap = $DB->get_record('studyquestai_moodle_qmap', [
            'moodle_questionid' => $moodle_qid,
            'courseid'          => $course_id,
        ], '*', IGNORE_MULTIPLE);

        // Prefer explicit pinned original version when available.
        $qversion_id = null;
        if ($existing_resp && !empty($existing_resp->original_qversionid)) {
            $qversion_id = (int)$existing_resp->original_qversionid;
        } elseif ($aq_rec && !empty($aq_rec->qversionid)) {
            $qversion_id = (int)$aq_rec->qversionid;
        } elseif ($existing_resp && !empty($existing_resp->qversionid)) {
            $qversion_id = (int)$existing_resp->qversionid;
        } elseif ($qmap && !empty($qmap->qversionid)) {
            $qversion_id = (int)$qmap->qversionid;
        }

        if (!$qversion_id) {
            throw new \InvalidArgumentException('This question is not mapped to a persistent StudyQuest AI question version.', 400);
        }

        $qver = $DB->get_record('studyquestai_qversions', ['id' => $qversion_id], '*', MUST_EXIST);
        $question = $DB->get_record('studyquestai_questions', ['id' => $qver->questionid, 'courseid' => $course_id], '*', MUST_EXIST);

        $doc_id = !empty($qver->documentid)
            ? (int)$qver->documentid
            : (!empty($question->documentid) ? (int)$question->documentid : ($assessment ? (int)$assessment->documentid : 0));
        if ($doc_id <= 0) {
            throw new \RuntimeException('Source document identity missing for this question version.', 500);
        }
        $doc = $DB->get_record('studyquestai_documents', ['id' => $doc_id, 'courseid' => $course_id], '*', MUST_EXIST);

        return [
            'course_id'     => $course_id,
            'attempt'       => $attempt,
            'quiz'          => $quiz,
            'qatt'          => $qatt,
            'slot'          => $slot,
            'assessment'    => $assessment ?: null,
            'qmap'          => $qmap ?: null,
            'qversion'      => $qver,
            'question'      => $question,
            'document'      => $doc,
            'existing_resp' => $existing_resp ?: null,
        ];
    }

    /**
     * Build student/teacher-safe slot inspection context for `/mod/quiz/review.php` & `challenge_question.php`.
     * Strictly hides answers, grading correctness, marks, feedback & AI verdicts unless permitted by Moodle review policy.
     */
    public static function get_attempt_review_context(
        int $quizattemptid,
        int $actor_userid,
        bool $is_teacher = false,
        ?int $only_slot = null
    ): array {
        global $DB;

        $attempt = $DB->get_record('quiz_attempts', ['id' => $quizattemptid]);
        if (!$attempt) {
            throw new \InvalidArgumentException("Quiz attempt {$quizattemptid} not found", 404);
        }
        if ((int)$attempt->preview !== 0) {
            throw new \InvalidArgumentException('Preview attempts cannot be challenged.', 400);
        }
        if ($attempt->state !== 'finished') {
            throw new \RuntimeException('Forbidden: questions can only be challenged after assessment submission.', 403);
        }
        if (!$is_teacher && (int)$attempt->userid !== $actor_userid) {
            throw new \RuntimeException('Forbidden: you cannot access another student\'s attempt.', 403);
        }

        $attemptobj = \mod_quiz\quiz_attempt::create($quizattemptid);
        $course_id = (int)$attemptobj->get_courseid();
        $displayoptions = $attemptobj->get_display_options(true);

        if (!$is_teacher && empty($displayoptions->attempt)) {
            throw new \RuntimeException('Forbidden: review is not currently enabled for this assessment.', 403);
        }

        // Check whether quiz is a StudyQuest AI quiz (either diagnostic assessment or mapped questions).
        $quiz = $attemptobj->get_quiz();
        $assessment = $DB->get_record('studyquestai_assessments', [
            'quiz_id'  => (int)$quiz->id,
            'userid'   => (int)$attempt->userid,
            'courseid' => $course_id,
        ]);

        // Load existing responses & challenges for this attempt.
        $resp_by_qatt = [];
        foreach ($DB->get_records('studyquestai_responses', ['quizattemptid' => $quizattemptid]) as $rr) {
            $resp_by_qatt[(int)$rr->questionattemptid] = $rr;
        }
        $chal_by_qatt = [];
        foreach ($DB->get_records('studyquestai_challenges', ['quizattemptid' => $quizattemptid]) as $ch) {
            $chal_by_qatt[(int)$ch->questionattemptid] = $ch;
        }

        $quba = \question_engine::load_questions_usage_by_activity((int)$attempt->uniqueid);
        $slots_to_inspect = $only_slot !== null ? [$only_slot] : $quba->get_slots();
        $slot_contexts = [];
        $mapped_count = 0;

        foreach ($slots_to_inspect as $slot) {
            $qa = $quba->get_question_attempt($slot);
            $qatt_id = (int)$qa->get_database_id();
            $moodle_qid = (int)$qa->get_question_id();

            try {
                $mapped = self::resolve_attempt_slot_mapping($quizattemptid, (int)$slot, false);
                $mapped_count++;
            } catch (\Throwable $e) {
                continue; // Unmapped native question slot.
            }

            $qver = $mapped['qversion'];
            $doc = $mapped['document'];
            $resp = $resp_by_qatt[$qatt_id] ?? null;
            $chal = $chal_by_qatt[$qatt_id] ?? null;
            $review = null;
            if ($chal && !empty($chal->qreviewid)) {
                $review = $DB->get_record('studyquestai_qreviews', ['id' => (int)$chal->qreviewid]);
            }

            // Reconstruct displayed option order matching student's actual attempt!
            $raw_order = $qa->get_last_qt_var('_order', '');
            $order_ids = $raw_order !== '' ? array_map('intval', explode(',', $raw_order)) : [];
            $ans_recs = $DB->get_records('question_answers', ['question' => $moodle_qid], 'id ASC');
            $displayed_options = [];
            if (!empty($order_ids) && !empty($ans_recs)) {
                foreach ($order_ids as $pos => $aid) {
                    if (isset($ans_recs[$aid])) {
                        $displayed_options[] = [
                            'display_index' => $pos,
                            'answer_id'     => $aid,
                            'text'          => response_service::normalize_answer_snapshot($ans_recs[$aid]->answer),
                        ];
                    }
                }
            } else {
                $opts = json_decode((string)$qver->options_json, true) ?: [];
                foreach (array_values($opts) as $pos => $ot) {
                    $displayed_options[] = [
                        'display_index' => $pos,
                        'answer_id'     => null,
                        'text'          => (string)$ot,
                    ];
                }
            }

            $raw_ans = $qa->get_last_qt_var('answer', null);
            $selected_disp_idx = ($raw_ans !== null && trim((string)$raw_ans) !== '' && trim((string)$raw_ans) !== '-1')
                ? (int)$raw_ans
                : null;
            $selected_text = ($selected_disp_idx !== null && isset($displayed_options[$selected_disp_idx]))
                ? $displayed_options[$selected_disp_idx]['text']
                : null;

            $flagged = $qa->is_flagged() ? true : ($resp ? !empty($resp->flagged) : false);
            $flag_dismissed = $resp && $resp->challenge_status === 'flag_dismissed';
            $unconfirmed_flag = ($flagged && !$chal && !$flag_dismissed);

            $show_corr = $is_teacher || !empty($displayoptions->correctness);
            $show_marks = $is_teacher || (!empty($displayoptions->marks) && (int)$displayoptions->marks >= \question_display_options::MARK_AND_MAX);
            $show_right = $is_teacher || !empty($displayoptions->rightanswer);
            $show_fb = $is_teacher || !empty($displayoptions->generalfeedback);

            $last_step = $qa->get_last_step();
            $fraction = $last_step->get_fraction();
            $state_str = (string)$last_step->get_state();
            $max_mark = (float)$qa->get_max_mark();

            $right_answer_text = null;
            if ($show_right && !empty($ans_recs)) {
                foreach ($ans_recs as $ar) {
                    if ((float)$ar->fraction > 0.0) {
                        $right_answer_text = response_service::normalize_answer_snapshot($ar->answer);
                        break;
                    }
                }
            } elseif ($show_right) {
                $right_answer_text = (string)$qver->correct_answer_text;
            }

            $slot_contexts[(int)$slot] = [
                'slot'                 => (int)$slot,
                'question_attempt_id'  => $qatt_id,
                'outer_div_id'         => $qa->get_outer_question_div_unique_id(),
                'question_id'          => (int)$qver->questionid,
                'qversion_id'          => (int)$qver->id,
                'version_num'          => (int)$qver->version_num,
                'document_id'          => (int)$doc->id,
                'doc_version'          => (int)$doc->doc_version,
                'question_text'        => (string)$qver->question_text,
                'displayed_options'    => $displayed_options,
                'selected_index'       => $selected_disp_idx,
                'selected_answer_text' => $selected_text,
                'was_unanswered'         => ($selected_disp_idx === null),
                'flagged'                => $flagged,
                'flag_dismissed'         => $flag_dismissed,
                'unconfirmed_flag'       => $unconfirmed_flag,
                'flagged_revisit_marker' => ($flagged && !$chal),
                'review_policy'        => [
                    'show_correctness' => (bool)$show_corr,
                    'show_marks'       => (bool)$show_marks,
                    'show_rightanswer' => (bool)$show_right,
                    'show_feedback'    => (bool)$show_fb,
                ],
                'outcome_summary'      => $show_corr ? $state_str : null,
                'awarded_marks'        => $show_marks && $fraction !== null ? round((float)$fraction * $max_mark, 5) : null,
                'max_marks'            => $show_marks ? $max_mark : null,
                'expected_answer'      => $show_right ? $right_answer_text : null,
                'explanation'          => $show_fb ? (string)$qver->explanation : null,
                'challenge'            => $chal ? [
                    'challenge_id'    => (int)$chal->id,
                    'qreview_id'      => $chal->qreviewid ? (int)$chal->qreviewid : null,
                    'reason'          => $chal->challenge_reason,
                    'reason_label'    => self::ALL_STORED_REASONS[$chal->challenge_reason] ?? $chal->challenge_reason,
                    'explanation'     => $chal->student_explanation,
                    'status'          => $chal->status,
                    'status_label'    => self::STATUS_LABELS[$chal->status] ?? $chal->status,
                    'resolution_note' => $chal->resolution_note,
                    'resolved_at'     => $chal->resolved_at ? (int)$chal->resolved_at : null,
                    'timecreated'     => (int)$chal->timecreated,
                ] : null,
                // Only share final approved findings when review is resolved (never draft AI findings).
                'approved_resolution'  => ($review && in_array($review->review_status, self::RESOLVED_REVIEW_STATUSES, true)) ? [
                    'review_status'  => $review->review_status,
                    'status_label'   => self::STATUS_LABELS[$review->review_status] ?? $review->review_status,
                    'teacher_note'   => $review->teacher_rationale,
                    'resolved_at'    => $review->resolved_at ? (int)$review->resolved_at : null,
                ] : null,
            ];
        }

        return [
            'status'          => 'ok',
            'course_id'       => $course_id,
            'quiz_id'         => (int)$quiz->id,
            'quiz_cmid'       => (int)$attemptobj->get_cmid(),
            'quiz_name'       => format_string($quiz->name),
            'quiz_attempt_id' => $quizattemptid,
            'assessment_id'   => $assessment ? (int)$assessment->id : null,
            'student_userid'  => (int)$attempt->userid,
            'is_studyquest'   => ($assessment !== null || $mapped_count > 0),
            'slots'           => $slot_contexts,
        ];
    }

    /**
     * Recompute consolidated counters, reason counts, and transparent priority score
     * for a `studyquestai_qreviews` record inside an active lock/transaction.
     */
    public static function refresh_qreview_aggregates(int $qreview_id): \stdClass {
        global $DB;

        $review = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id], '*', MUST_EXIST);
        $challenges = $DB->get_records('studyquestai_challenges', ['qreviewid' => $qreview_id], 'timecreated ASC');

        $total_challenges = count($challenges);
        $student_ids = [];
        $reasons = [];

        foreach ($challenges as $ch) {
            $smode = (string)($ch->source_mode ?? '');
            $creason = (string)($ch->challenge_reason ?? '');
            $is_promoted = in_array($smode, ['teacher_promoted_flag', 'teacher_flag_promotion'], true)
                || $creason === 'teacher_flag_promotion';
            if (!$is_promoted) {
                $student_ids[(int)$ch->userid] = true;
            }
            $reasons[$creason] = ($reasons[$creason] ?? 0) + 1;
        }

        $distinct_students = count($student_ids);
        $now = time();
        $priority = investigation_queue_service::compute_priority_score($review, $challenges, $now);

        $review->challenge_count        = $total_challenges;
        $review->distinct_student_count = $distinct_students;
        $review->reported_reasons_json  = json_encode($reasons, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $review->priority_score         = $priority;
        $review->timemodified           = $now;
        $DB->update_record('studyquestai_qreviews', $review);

        if ($DB->get_manager()->table_exists('studyquestai_inv_jobs')) {
            $DB->execute(
                "UPDATE {studyquestai_inv_jobs}
                    SET priority_score = ?, review_timecreated = ?, timemodified = ?
                  WHERE qreviewid = ? AND job_status IN ('queued', 'retry_scheduled')",
                [$priority, (int)$review->timecreated, $now, $qreview_id]
            );
        }

        return $review;
    }

    /**
     * Submit an explicit student challenge (for any attempted question, flagged or unflagged,
     * answered or unanswered) and consolidate cleanly into `studyquestai_qreviews`.
     */
    public static function submit_challenge(array $params): array {
        global $DB;

        $course_id     = (int)($params['course_id'] ?? 0);
        $actor_userid  = (int)($params['user_id'] ?? 0);
        $quizattemptid = (int)($params['quiz_attempt_id'] ?? ($params['attempt_id'] ?? 0));
        $slot          = isset($params['slot']) ? (int)$params['slot'] : 0;
        $qatt_id_param = isset($params['question_attempt_id']) ? (int)$params['question_attempt_id'] : 0;
        $reason        = strtolower(trim((string)($params['reason'] ?? '')));
        $explanation   = trim((string)($params['explanation'] ?? ''));
        $source_mode   = strtolower(trim((string)($params['source_mode'] ?? 'student_challenge')));
        $is_teacher_promote = !empty($params['is_teacher_promotion']);

        if ($course_id <= 0 || $actor_userid <= 0 || $quizattemptid <= 0 || ($slot <= 0 && $qatt_id_param <= 0)) {
            throw new \InvalidArgumentException('course_id, user_id, quiz_attempt_id, and slot (or question_attempt_id) are required', 400);
        }

        if ($is_teacher_promote) {
            $reason = $reason !== '' ? $reason : 'teacher_flag_promotion';
            $source_mode = 'teacher_promoted_flag';
            if (!array_key_exists($reason, self::ALL_STORED_REASONS)) {
                throw new \InvalidArgumentException("Invalid reason '$reason'", 400);
            }
        } else {
            if (!array_key_exists($reason, self::CHALLENGE_REASONS)) {
                throw new \InvalidArgumentException("Invalid challenge reason '$reason'", 400);
            }
            if ($reason === 'other' && mb_strlen($explanation, 'UTF-8') < 10) {
                throw new \InvalidArgumentException('Please provide a meaningful written explanation (at least 10 characters) when selecting "Other".', 400);
            }
            if (!in_array($source_mode, ['student_challenge', 'confirmed_flag'], true)) {
                $source_mode = 'student_challenge';
            }
        }

        $mapped = $qatt_id_param > 0
            ? self::resolve_attempt_slot_mapping($quizattemptid, $qatt_id_param, true)
            : self::resolve_attempt_slot_mapping($quizattemptid, $slot, false);

        if ((int)$mapped['course_id'] !== $course_id) {
            throw new \RuntimeException("Forbidden: attempt belongs to course {$mapped['course_id']}, not course {$course_id}", 403);
        }

        $attempt = $mapped['attempt'];
        if ((int)$attempt->preview !== 0) {
            throw new \InvalidArgumentException('Preview quiz attempts cannot be challenged.', 400);
        }
        if ($attempt->state !== 'finished') {
            throw new \RuntimeException('Forbidden: cannot submit a challenge while an assessment attempt is active.', 403);
        }

        $owner_userid = (int)$attempt->userid;
        if (!$is_teacher_promote && $owner_userid !== $actor_userid) {
            throw new \RuntimeException('Forbidden: students can only challenge questions from their own attempts.', 403);
        }

        // Ensure Step 8 response record exists cleanly before locking consolidation.
        $qatt = $mapped['qatt'];
        $qatt_id = (int)$qatt->id;
        if (!$mapped['existing_resp']) {
            response_service::extract_attempt($quizattemptid, ['expected_course_id' => $course_id, 'trigger' => 'pre_challenge']);
            $mapped['existing_resp'] = $DB->get_record('studyquestai_responses', ['questionattemptid' => $qatt_id]);
        }
        $resp = $mapped['existing_resp'];

        $qver = $mapped['qversion'];
        $question = $mapped['question'];
        $doc = $mapped['document'];
        $assessment = $mapped['assessment'];

        $lockkey = "sq9_review_{$course_id}_{$qver->id}_{$doc->id}_{$doc->doc_version}";
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_studyquestai');
        $lock = $lockfactory->get_lock($lockkey, 15);
        if (!$lock) {
            throw new \RuntimeException('Concurrent review consolidation in progress; please retry.', 409);
        }

        try {
            // Prevent duplicate formal challenge for same (student owner, questionattemptid).
            $dup = $DB->get_record('studyquestai_challenges', [
                'userid'            => $owner_userid,
                'questionattemptid' => $qatt_id,
            ]);
            if ($dup) {
                throw new \RuntimeException('A challenge has already been submitted for this question in this attempt.', 409);
            }

            // Determine whether student previously flagged this question and whether left unanswered.
            $was_flagged = $qatt->flagged ? 1 : ($resp ? (int)$resp->flagged : 0);
            if ($was_flagged && $source_mode === 'student_challenge' && !$is_teacher_promote) {
                $source_mode = 'confirmed_flag';
            }

            // Snapshot original selection and grading cleanly.
            $orig_sel_idx   = $resp && $resp->selected_index !== null ? (int)$resp->selected_index : null;
            $orig_canon_idx = $resp && $resp->canonical_answer_index !== null ? (int)$resp->canonical_answer_index : null;
            $orig_sel_text  = $resp ? $resp->selected_answer_text : null;
            $orig_state     = $resp ? $resp->grading_state : null;
            $orig_fraction  = $resp && $resp->fraction !== null ? (float)$resp->fraction : null;
            $orig_marks     = $resp && $resp->awarded_marks !== null ? (float)$resp->awarded_marks : null;
            $orig_max       = $resp ? (float)$resp->max_marks : (float)$qatt->maxmark;
            $was_unanswered = ($resp && $resp->response_outcome === response_service::OUTCOME_UNANSWERED)
                || ($orig_sel_idx === null);

            $now = time();
            $tx = $DB->start_delegated_transaction();
            try {
                // Find latest consolidated review for (courseid, qversionid, documentid, doc_version).
                $latest_reviews = $DB->get_records('studyquestai_qreviews', [
                    'courseid'    => $course_id,
                    'qversionid'  => (int)$qver->id,
                    'documentid'  => (int)$doc->id,
                    'doc_version' => (int)$doc->doc_version,
                ], 'review_round DESC, id DESC', '*', 0, 1);
                $latest = $latest_reviews ? reset($latest_reviews) : null;

                $reopened = false;
                $new_review_created = false;
                $qreview = null;

                if ($latest && in_array($latest->review_status, self::ACTIVE_REVIEW_STATUSES, true)) {
                    // Active unresolved consolidated review -> join it cleanly!
                    $qreview = $latest;
                } elseif ($latest && in_array($latest->review_status, self::RESOLVED_REVIEW_STATUSES, true)) {
                    // Already resolved review: reopen into a NEW round ONLY if genuinely new issue or substantive evidence!
                    $prior_reasons = json_decode((string)$latest->reported_reasons_json, true);
                    if (!is_array($prior_reasons)) {
                        $prior_reasons = [];
                    }
                    $is_new_issue = !array_key_exists($reason, $prior_reasons);
                    $has_substantive_evidence = mb_strlen($explanation, 'UTF-8') >= 15;
                    if (!$is_new_issue && !$has_substantive_evidence) {
                        throw new \RuntimeException(
                            'This question version was already reviewed and resolved (' .
                            (self::STATUS_LABELS[$latest->review_status] ?? $latest->review_status) .
                            '). To reopen, please report a materially different reason or provide new written evidence.',
                            409
                        );
                    }

                    $qreview = new \stdClass();
                    $qreview->courseid               = $course_id;
                    $qreview->questionid             = (int)$question->id;
                    $qreview->qversionid             = (int)$qver->id;
                    $qreview->documentid             = (int)$doc->id;
                    $qreview->doc_version            = (int)$doc->doc_version;
                    $qreview->review_round           = (int)$latest->review_round + 1;
                    $qreview->parent_qreviewid       = (int)$latest->id;
                    $qreview->review_status          = 'submitted';
                    $qreview->challenge_count        = 0;
                    $qreview->distinct_student_count = 0;
                    $qreview->priority_score         = 0;
                    $qreview->regrading_status       = 'not_needed';
                    $qreview->timecreated            = $now;
                    $qreview->timemodified           = $now;
                    $qreview->id = $DB->insert_record('studyquestai_qreviews', $qreview);
                    $reopened = true;
                    $new_review_created = true;
                } else {
                    // First consolidated review for this (qversionid, documentid, doc_version).
                    $qreview = new \stdClass();
                    $qreview->courseid               = $course_id;
                    $qreview->questionid             = (int)$question->id;
                    $qreview->qversionid             = (int)$qver->id;
                    $qreview->documentid             = (int)$doc->id;
                    $qreview->doc_version            = (int)$doc->doc_version;
                    $qreview->review_round           = 1;
                    $qreview->parent_qreviewid       = null;
                    $qreview->review_status          = 'submitted';
                    $qreview->challenge_count        = 0;
                    $qreview->distinct_student_count = 0;
                    $qreview->priority_score         = 0;
                    $qreview->regrading_status       = 'not_needed';
                    $qreview->timecreated            = $now;
                    $qreview->timemodified           = $now;
                    $qreview->id = $DB->insert_record('studyquestai_qreviews', $qreview);
                    $new_review_created = true;
                }

                // Insert individual challenge row.
                $ch = new \stdClass();
                $ch->courseid                 = $course_id;
                $ch->userid                   = $owner_userid;
                $ch->assessmentid             = $assessment ? (int)$assessment->id : ($resp && $resp->assessmentid ? (int)$resp->assessmentid : null);
                $ch->folderid                 = $assessment ? (int)$assessment->folderid : ($resp && $resp->folderid ? (int)$resp->folderid : null);
                $ch->quizid                   = (int)$mapped['quiz']->id;
                $ch->quizattemptid            = $quizattemptid;
                $ch->questionattemptid        = $qatt_id;
                $ch->slot_number              = (int)$mapped['slot'];
                $ch->questionid               = (int)$question->id;
                $ch->qversionid               = (int)$qver->id;
                $ch->moodle_questionid        = (int)$qatt->questionid;
                $ch->documentid               = (int)$doc->id;
                $ch->doc_version              = (int)$doc->doc_version;
                $ch->qreviewid                = (int)$qreview->id;
                $ch->source_mode              = $source_mode;
                $ch->challenge_reason         = $reason;
                $ch->student_explanation      = $explanation !== '' ? $explanation : null;
                $ch->original_selected_index  = $orig_sel_idx;
                $ch->original_canonical_index = $orig_canon_idx;
                $ch->original_selected_text   = $orig_sel_text;
                $ch->original_grading_state   = $orig_state;
                $ch->original_fraction        = $orig_fraction;
                $ch->original_awarded_marks   = $orig_marks;
                $ch->original_max_marks       = $orig_max;
                $ch->original_flagged         = $was_flagged ? 1 : 0;
                $ch->was_unanswered           = $was_unanswered ? 1 : 0;
                $ch->status                   = $qreview->review_status;
                $ch->timecreated              = $now;
                $ch->timemodified             = $now;
                $ch->id = $DB->insert_record('studyquestai_challenges', $ch);

                // Refresh consolidated counts & priority score.
                $qreview = self::refresh_qreview_aggregates((int)$qreview->id);

                // Sync Step 8 temporary evidence hold cleanly:
                // 1) Reporting student's response record.
                if ($resp) {
                    $old_ev = $resp->evidence_status;
                    $resp->challenge_status = 'challenged';
                    $resp->active_qreviewid = (int)$qreview->id;
                    $resp->resolution_status = 'pending_challenge_hold';
                    if ($was_unanswered) {
                        // Unanswered remains permanently excluded from mastery evidence.
                        $resp->evidence_status = response_service::EVIDENCE_EXCLUDED;
                        $resp->evidence_exclusion_reason = 'unanswered_response';
                    } else if ($resp->evidence_status !== response_service::EVIDENCE_EXCLUDED
                        || $resp->evidence_exclusion_reason === 'flagged_for_review'
                    ) {
                        $resp->evidence_status = response_service::EVIDENCE_PENDING_REVIEW;
                        $resp->evidence_exclusion_reason = 'challenge_pending_review';
                    }
                    $resp->timemodified = $now;
                    $DB->update_record('studyquestai_responses', $resp);

                    if ($old_ev !== $resp->evidence_status) {
                        self::log_audit($course_id, (int)$qreview->id, 'evidence_held', $actor_userid, [
                            'challengeid'              => (int)$ch->id,
                            'quizattemptid'            => $quizattemptid,
                            'questionattemptid'        => $qatt_id,
                            'responseid'               => (int)$resp->id,
                            'original_evidence_status' => $old_ev,
                            'new_evidence_status'      => $resp->evidence_status,
                        ]);
                    }
                }

                // 2) Step 9G requirement: temporarily hold OTHER students' graded responses to the SAME
                //    (courseid, qversionid, documentid, doc_version) while under explicit active investigation!
                $peer_resps = $DB->get_records_select(
                    'studyquestai_responses',
                    "courseid = :cid AND qversionid = :qvid AND documentid = :docid
                     AND questionattemptid <> :qattid
                     AND evidence_status = :elig",
                    [
                        'cid'    => $course_id,
                        'qvid'   => (int)$qver->id,
                        'docid'  => (int)$doc->id,
                        'qattid' => $qatt_id,
                        'elig'   => response_service::EVIDENCE_ELIGIBLE,
                    ]
                );
                foreach ($peer_resps as $pr) {
                    if ($pr->doc_version !== null && (int)$pr->doc_version !== (int)$doc->doc_version) {
                        continue;
                    }
                    $old_pev = $pr->evidence_status;
                    $pr->evidence_status = response_service::EVIDENCE_PENDING_REVIEW;
                    $pr->evidence_exclusion_reason = 'challenge_pending_review';
                    $pr->active_qreviewid = (int)$qreview->id;
                    $pr->resolution_status = 'pending_challenge_hold';
                    $pr->timemodified = $now;
                    $DB->update_record('studyquestai_responses', $pr);

                    self::log_audit($course_id, (int)$qreview->id, 'peer_evidence_held', $actor_userid, [
                        'quizattemptid'            => (int)$pr->quizattemptid,
                        'questionattemptid'        => (int)$pr->questionattemptid,
                        'responseid'               => (int)$pr->id,
                        'original_evidence_status' => $old_pev,
                        'new_evidence_status'      => response_service::EVIDENCE_PENDING_REVIEW,
                    ]);
                }

                // Audit log entry.
                $audit_action = $reopened
                    ? 'review_reopened'
                    : ($is_teacher_promote ? 'flag_promoted' : ($source_mode === 'confirmed_flag' ? 'flag_confirmed' : 'challenge_submitted'));
                self::log_audit($course_id, (int)$qreview->id, $audit_action, $actor_userid, [
                    'challengeid'       => (int)$ch->id,
                    'quizattemptid'     => $quizattemptid,
                    'questionattemptid' => $qatt_id,
                    'new_status'        => $qreview->review_status,
                    'original_qversionid' => (int)$qver->id,
                    'details'           => [
                        'reason'          => $reason,
                        'source_mode'     => $source_mode,
                        'was_unanswered'  => $was_unanswered,
                        'was_flagged'     => (bool)$was_flagged,
                        'review_round'    => (int)$qreview->review_round,
                        'peer_held_count' => count($peer_resps),
                    ],
                ]);

                mastery_service::request_course($course_id, 'formal_challenge');
                $tx->allow_commit();
            } catch (\Throwable $txe) {
                $tx->rollback($txe);
            }

            $out = [
                'status'                 => 'ok',
                'challenge_id'           => (int)$ch->id,
                'qreview_id'             => (int)$qreview->id,
                'review_round'           => (int)$qreview->review_round,
                'new_review_created'     => $new_review_created,
                'reopened'               => $reopened,
                'review_status'          => $qreview->review_status,
                'status_label'           => self::STATUS_LABELS[$qreview->review_status] ?? $qreview->review_status,
                'challenge_count'        => (int)$qreview->challenge_count,
                'distinct_student_count' => (int)$qreview->distinct_student_count,
                'was_unanswered'         => $was_unanswered,
                'question_id'            => (int)$question->id,
                'qversion_id'            => (int)$qver->id,
                'document_id'            => (int)$doc->id,
                'doc_version'            => (int)$doc->doc_version,
                'auto_enqueue'           => null,
            ];
        } finally {
            $lock->release();
        }

        // Step 9I.3: Course-level automatic investigation mode (never auto-approves verdicts or grades).
        if (empty($params['skip_auto_enqueue']) && class_exists('\local_studyquestai\local\investigation_queue_service')) {
            try {
                $auto_opts = [];
                if (array_key_exists('dispatch_worker', $params)) {
                    $auto_opts['dispatch_worker'] = !empty($params['dispatch_worker']);
                }
                if (!empty($params['force_spawn_cli'])) {
                    $auto_opts['force_spawn_cli'] = true;
                }
                $auto_res = investigation_queue_service::maybe_auto_enqueue_review(
                    $course_id,
                    (int)$out['qreview_id'],
                    $actor_userid,
                    $is_teacher_promote ? 'auto_teacher_promote' : 'auto_challenge',
                    $auto_opts
                );
                if ($auto_res) {
                    $out['auto_enqueue'] = $auto_res;
                    if (($auto_res['status'] ?? '') === 'queued') {
                        $out['review_status'] = 'queued';
                        $out['status_label'] = self::STATUS_LABELS['queued'] ?? 'Queued';
                    }
                }
            } catch (\Throwable $ae) {
                $out['auto_enqueue_warning'] = $ae->getMessage();
            }
        }

        return $out;
    }

    /**
     * Dismiss a Moodle flag as an ordinary revisit marker WITHOUT creating a question defect review.
     * Preserves native `flagged = 1` history while releasing any unconfirmed flag evidence hold.
     */
    public static function dismiss_flag_as_revisit(
        int $course_id,
        int $actor_userid,
        int $quizattemptid,
        int $slot_or_qatt_id,
        bool $by_qatt_id = false,
        bool $is_teacher = false
    ): array {
        global $DB;

        $mapped = self::resolve_attempt_slot_mapping($quizattemptid, $slot_or_qatt_id, $by_qatt_id);
        if ((int)$mapped['course_id'] !== $course_id) {
            throw new \RuntimeException('Forbidden: cross-course access denied', 403);
        }
        $attempt = $mapped['attempt'];
        if (!$is_teacher && (int)$attempt->userid !== $actor_userid) {
            throw new \RuntimeException('Forbidden: cannot dismiss another student\'s flag', 403);
        }
        if ($attempt->state !== 'finished' || (int)$attempt->preview !== 0) {
            throw new \InvalidArgumentException('Flags can only be triaged on completed non-preview attempts.', 400);
        }

        $qatt = $mapped['qatt'];
        $qatt_id = (int)$qatt->id;

        if ($DB->record_exists('studyquestai_challenges', ['questionattemptid' => $qatt_id])) {
            throw new \RuntimeException('Cannot dismiss flag: an explicit challenge is already attached to this question attempt.', 409);
        }

        if (!$mapped['existing_resp']) {
            response_service::extract_attempt($quizattemptid, ['expected_course_id' => $course_id, 'trigger' => 'dismiss_flag']);
            $mapped['existing_resp'] = $DB->get_record('studyquestai_responses', ['questionattemptid' => $qatt_id]);
        }
        $resp = $mapped['existing_resp'];
        if (!$resp) {
            throw new \RuntimeException('Response record could not be loaded for this slot.', 500);
        }
        if ((int)$resp->flagged !== 1 && (int)$qatt->flagged !== 1) {
            throw new \InvalidArgumentException('This question was not flagged.', 400);
        }

        $tx = $DB->start_delegated_transaction();
        try {
            $old_ev = $resp->evidence_status;
            $resp->flagged = 1; // Explicitly preserve historical flagged status!
            $resp->challenge_status = 'flag_dismissed';
            $resp->resolution_status = 'flag_dismissed';
            $resp->timemodified = time();
            $DB->update_record('studyquestai_responses', $resp);

            // Re-run Step 8 extraction idempotently so Step 8 evidence rules evaluate cleanly
            // (releasing ordinary flag to `eligible` if answered/graded/active, keeping `excluded` if unanswered/quarantined/active hold).
            mastery_service::request_course($course_id, 'flag_resolution');
            $tx->allow_commit();
        } catch (\Throwable $e) {
            $tx->rollback($e);
        }

        response_service::extract_attempt($quizattemptid, ['expected_course_id' => $course_id, 'trigger' => 'after_flag_dismiss']);
        $updated_resp = $DB->get_record('studyquestai_responses', ['questionattemptid' => $qatt_id], '*', MUST_EXIST);

        return [
            'status'            => 'ok',
            'quiz_attempt_id'   => $quizattemptid,
            'question_attempt_id' => $qatt_id,
            'slot'              => (int)$mapped['slot'],
            'flagged_preserved' => ((int)$updated_resp->flagged === 1),
            'challenge_status'  => $updated_resp->challenge_status,
            'old_evidence_status' => $old_ev ?? null,
            'new_evidence_status' => $updated_resp->evidence_status,
        ];
    }

    /**
     * Teacher action: promote one or more historical unconfirmed flagged responses into investigation.
     */
    public static function promote_flagged_responses(
        int $course_id,
        int $teacher_userid,
        array $response_ids,
        string $note = ''
    ): array {
        global $DB;

        $promoted = [];
        $skipped = [];
        foreach ($response_ids as $rid) {
            $rid = (int)$rid;
            $resp = $DB->get_record('studyquestai_responses', ['id' => $rid, 'courseid' => $course_id]);
            if (!$resp || (int)$resp->flagged !== 1) {
                $skipped[] = ['response_id' => $rid, 'reason' => 'not_found_or_not_flagged'];
                continue;
            }
            if ($DB->record_exists('studyquestai_challenges', ['questionattemptid' => (int)$resp->questionattemptid])) {
                $skipped[] = ['response_id' => $rid, 'reason' => 'already_challenged'];
                continue;
            }
            try {
                $res = self::submit_challenge([
                    'course_id'            => $course_id,
                    'user_id'              => $teacher_userid,
                    'quiz_attempt_id'      => (int)$resp->quizattemptid,
                    'question_attempt_id'  => (int)$resp->questionattemptid,
                    'reason'               => 'teacher_flag_promotion',
                    'explanation'          => trim($note) !== '' ? trim($note) : 'Promoted by instructor from unconfirmed student flag.',
                    'is_teacher_promotion' => true,
                ]);
                $promoted[] = $res;
            } catch (\Throwable $e) {
                $skipped[] = ['response_id' => $rid, 'reason' => $e->getMessage()];
            }
        }

        return [
            'status'         => 'ok',
            'promoted_count' => count($promoted),
            'promoted'       => $promoted,
            'skipped'        => $skipped,
        ];
    }

    /**
     * Student-scoped "My Question Reviews" data (own challenges + own historical unconfirmed flags ONLY).
     */
    public static function get_student_my_reviews(int $course_id, int $student_userid): array {
        global $DB;

        // 1. Own formal challenges.
        $sql_ch = "SELECT c.*,
                          qz.name AS quiz_name,
                          qv.question_text, qv.options_json, qv.version_num,
                          d.filename AS document_filename,
                          qr.review_status, qr.review_round, qr.teacher_rationale,
                          qr.resolution_policy, qr.resolved_at AS qreview_resolved_at
                     FROM {studyquestai_challenges} c
                     JOIN {quiz} qz ON qz.id = c.quizid
                     JOIN {studyquestai_qversions} qv ON qv.id = c.qversionid
                     JOIN {studyquestai_documents} d ON d.id = c.documentid
                LEFT JOIN {studyquestai_qreviews} qr ON qr.id = c.qreviewid
                    WHERE c.courseid = :cid AND c.userid = :uid
                 ORDER BY c.timecreated DESC, c.id DESC";
        $rows = $DB->get_records_sql($sql_ch, ['cid' => $course_id, 'uid' => $student_userid]);

        $challenges = [];
        foreach ($rows as $r) {
            $eff_status = $r->review_status ?: $r->status;
            $is_resolved = in_array($eff_status, self::RESOLVED_REVIEW_STATUSES, true);
            $challenges[] = [
                'challenge_id'         => (int)$r->id,
                'qreview_id'           => $r->qreviewid ? (int)$r->qreviewid : null,
                'review_round'         => $r->review_round ? (int)$r->review_round : 1,
                'quiz_id'              => (int)$r->quizid,
                'quiz_name'            => format_string($r->quiz_name),
                'assessment_id'        => $r->assessmentid ? (int)$r->assessmentid : null,
                'quiz_attempt_id'      => (int)$r->quizattemptid,
                'question_attempt_id'  => (int)$r->questionattemptid,
                'slot_number'          => (int)$r->slot_number,
                'document_filename'    => $r->document_filename,
                'doc_version'          => (int)$r->doc_version,
                'question_text'        => $r->question_text,
                'options'              => json_decode((string)$r->options_json, true) ?: [],
                'source_mode'          => $r->source_mode,
                'challenge_reason'     => $r->challenge_reason,
                'reason_label'         => self::ALL_STORED_REASONS[$r->challenge_reason] ?? $r->challenge_reason,
                'student_explanation'  => $r->student_explanation,
                'was_unanswered'       => (bool)$r->was_unanswered,
                'original_selected_text' => $r->original_selected_text,
                'original_marks'       => $r->original_awarded_marks !== null ? (float)$r->original_awarded_marks : null,
                'max_marks'            => (float)$r->original_max_marks,
                'revised_marks'        => $r->revised_awarded_marks !== null ? (float)$r->revised_awarded_marks : null,
                'review_status'        => $eff_status,
                'status_label'         => self::STATUS_LABELS[$eff_status] ?? $eff_status,
                'approved_explanation' => $is_resolved ? ($r->resolution_note ?: $r->teacher_rationale) : null,
                'resolved_at'          => $is_resolved ? ($r->resolved_at ?: $r->qreview_resolved_at) : null,
                'timecreated'          => (int)$r->timecreated,
            ];
        }

        // 2. Own historical flagged responses not yet confirmed as challenge OR dismissed as revisit.
        $sql_fl = "SELECT r.*,
                          qz.name AS quiz_name,
                          qv.question_text, qv.version_num,
                          d.filename AS document_filename,
                          sa.quiz_cmid
                     FROM {studyquestai_responses} r
                     JOIN {quiz} qz ON qz.id = r.quizid
                LEFT JOIN {studyquestai_qversions} qv ON qv.id = r.qversionid
                LEFT JOIN {studyquestai_documents} d ON d.id = r.documentid
                LEFT JOIN {studyquestai_assessments} sa ON sa.id = r.assessmentid
                    WHERE r.courseid = :cid
                      AND r.userid = :uid
                      AND r.flagged = 1
                      AND (r.challenge_status IS NULL OR r.challenge_status = '' OR r.challenge_status = 'none')
                      AND NOT EXISTS (
                          SELECT 1 FROM {studyquestai_challenges} c
                           WHERE c.questionattemptid = r.questionattemptid
                      )
                 ORDER BY r.submitted_at DESC, r.slot_number ASC";
        $frows = $DB->get_records_sql($sql_fl, ['cid' => $course_id, 'uid' => $student_userid]);
        $unconfirmed_flags = [];
        foreach ($frows as $fr) {
            $unconfirmed_flags[] = [
                'response_id'         => (int)$fr->id,
                'quiz_id'             => (int)$fr->quizid,
                'quiz_cmid'           => $fr->quizcmid ? (int)$fr->quizcmid : ($fr->quizcmid ? (int)$fr->quizcmid : null),
                'quiz_name'           => format_string($fr->quiz_name),
                'quiz_attempt_id'     => (int)$fr->quizattemptid,
                'question_attempt_id' => (int)$fr->questionattemptid,
                'slot_number'         => (int)$fr->slot_number,
                'question_text'       => $fr->question_text,
                'document_filename'   => $fr->document_filename,
                'selected_answer_text'=> $fr->selected_answer_text,
                'response_outcome'    => $fr->response_outcome,
                'evidence_status'     => $fr->evidence_status,
                'submitted_at'        => (int)$fr->submitted_at,
            ];
        }

        return [
            'status'            => 'ok',
            'course_id'         => $course_id,
            'user_id'           => $student_userid,
            'challenges'        => $challenges,
            'unconfirmed_flags' => $unconfirmed_flags,
        ];
    }

    /**
     * Teacher dashboard summary counters for a course.
     */
    /**
     * Teacher dashboard summary counters for a course (Step 9I exact counters + queue telemetry).
     */
    public static function get_teacher_dashboard_summary(int $course_id): array {
        global $DB;

        $total_challenges = (int)$DB->count_records('studyquestai_challenges', ['courseid' => $course_id]);
        $reviews = $DB->get_records('studyquestai_qreviews', ['courseid' => $course_id]);

        $unique_qversions = [];
        $counts = [
            'submitted_not_queued'  => 0,
            'queued_count'          => 0,
            'in_progress_count'     => 0,
            'retry_scheduled_count' => 0,
            'pending_ai'            => 0,
            'awaiting_teacher'      => 0,
            'confirmed_valid'       => 0,
            'confirmed_defective'   => 0,
            'corrected_count'       => 0,
            'invalidated_count'     => 0,
            'rejected_count'        => 0,
            'resolved'              => 0,
            'failed_count'          => 0,
            'failed_or_uncertain'   => 0,
            'deferred'              => 0,
            'unresolved_count'      => 0,
            'eligible_to_queue'     => 0,
            'ai_verdict_valid'      => 0,
            'ai_verdict_defective'  => 0,
            'ai_verdict_uncertain'  => 0,
        ];

        $jobs_map = class_exists('\local_studyquestai\local\investigation_queue_service')
            ? investigation_queue_service::get_latest_jobs_map($course_id)
            : [];

        foreach ($reviews as $rv) {
            $unique_qversions[(int)$rv->qversionid] = true;
            $st = (string)$rv->review_status;
            $verdict = (string)($rv->ai_verdict ?? '');

            if ($st === 'submitted') {
                $counts['submitted_not_queued']++;
            } elseif ($st === 'queued') {
                $counts['queued_count']++;
            } elseif ($st === 'ai_review_in_progress') {
                $counts['in_progress_count']++;
            } elseif ($st === 'retry_scheduled') {
                $counts['retry_scheduled_count']++;
            }

            if (in_array($st, ['submitted', 'queued', 'ai_review_in_progress', 'retry_scheduled'], true)) {
                $counts['pending_ai']++;
            }
            if ($st === 'awaiting_teacher_approval') {
                $counts['awaiting_teacher']++;
            }
            if ($st === 'question_verified') {
                $counts['confirmed_valid']++;
            }
            if ($st === 'corrected') {
                $counts['corrected_count']++;
            }
            if ($st === 'invalidated') {
                $counts['invalidated_count']++;
            }
            if ($st === 'rejected') {
                $counts['rejected_count']++;
            }
            if (in_array($st, ['corrected', 'invalidated'], true) || $verdict === 'defective') {
                $counts['confirmed_defective']++;
            }
            if (in_array($st, self::RESOLVED_REVIEW_STATUSES, true)) {
                $counts['resolved']++;
            } else {
                $counts['unresolved_count']++;
            }
            if ($st === 'review_failed') {
                $counts['failed_count']++;
            }
            if ($st === 'review_failed' || $verdict === 'uncertain' || $verdict === 'failed') {
                $counts['failed_or_uncertain']++;
            }
            if ($st === 'deferred') {
                $counts['deferred']++;
            }

            if ($verdict === 'valid') {
                $counts['ai_verdict_valid']++;
            } elseif ($verdict === 'defective') {
                $counts['ai_verdict_defective']++;
            } elseif ($verdict === 'uncertain') {
                $counts['ai_verdict_uncertain']++;
            }

            $lj = $jobs_map[(int)$rv->id] ?? null;
            $has_open_job = $lj && in_array($lj->job_status, ['queued', 'running', 'retry_scheduled'], true);
            if (!$has_open_job && $st === 'submitted') {
                $counts['eligible_to_queue']++;
            }
        }

        $unconfirmed_flags_count = (int)$DB->count_records_sql(
            "SELECT COUNT(r.id)
               FROM {studyquestai_responses} r
              WHERE r.courseid = :cid
                AND r.flagged = 1
                AND (r.challenge_status IS NULL OR r.challenge_status = '' OR r.challenge_status = 'none')
                AND NOT EXISTS (SELECT 1 FROM {studyquestai_challenges} c WHERE c.questionattemptid = r.questionattemptid)",
            ['cid' => $course_id]
        );

        $revisit_flags_only_count = (int)$DB->count_records_sql(
            "SELECT COUNT(r.id)
               FROM {studyquestai_responses} r
              WHERE r.courseid = :cid
                AND r.flagged = 1
                AND NOT EXISTS (SELECT 1 FROM {studyquestai_challenges} c WHERE c.questionattemptid = r.questionattemptid)",
            ['cid' => $course_id]
        );

        $telemetry = class_exists('\local_studyquestai\local\investigation_queue_service')
            ? investigation_queue_service::get_queue_telemetry($course_id)
            : [
                'investigation_mode'  => 'manual',
                'max_concurrent_jobs' => 2,
                'auto_retry_enabled'  => true,
                'max_retry_attempts'  => 3,
                'daily_job_limit'     => 50,
                'daily_jobs_used'     => 0,
                'active_total'        => 0,
            ];

        return [
            'total_challenges'             => $total_challenges,
            'unique_qversions_under_review'=> count($unique_qversions),
            'total_reviews'                => count($reviews),
            'unresolved_count'             => $counts['unresolved_count'],
            'submitted_not_queued'         => $counts['submitted_not_queued'],
            'queued_count'                 => $counts['queued_count'],
            'in_progress_count'            => $counts['in_progress_count'],
            'retry_scheduled_count'        => $counts['retry_scheduled_count'],
            'pending_ai'                   => $counts['pending_ai'],
            'awaiting_teacher_approval'    => $counts['awaiting_teacher'],
            'confirmed_valid'              => $counts['confirmed_valid'],
            'confirmed_defective'          => $counts['confirmed_defective'],
            'corrected_count'              => $counts['corrected_count'],
            'invalidated_count'            => $counts['invalidated_count'],
            'rejected_count'               => $counts['rejected_count'],
            'resolved'                     => $counts['resolved'],
            'failed_count'                 => $counts['failed_count'],
            'failed_or_uncertain'          => $counts['failed_or_uncertain'],
            'deferred'                     => $counts['deferred'],
            'eligible_to_queue_count'      => $counts['eligible_to_queue'],
            'ai_verdict_valid'             => $counts['ai_verdict_valid'],
            'ai_verdict_defective'         => $counts['ai_verdict_defective'],
            'ai_verdict_uncertain'         => $counts['ai_verdict_uncertain'],
            'unconfirmed_flags_count'      => $unconfirmed_flags_count,
            'revisit_flags_only_count'     => $revisit_flags_only_count,
            'investigation_mode'           => $telemetry['investigation_mode'],
            'max_concurrent_jobs'          => $telemetry['max_concurrent_jobs'],
            'auto_retry_enabled'           => $telemetry['auto_retry_enabled'],
            'max_retry_attempts'           => $telemetry['max_retry_attempts'],
            'daily_job_limit'              => $telemetry['daily_job_limit'],
            'daily_jobs_used'              => $telemetry['daily_jobs_used'],
            'active_jobs_total'            => $telemetry['active_total'],
        ];
    }

    /**
     * List consolidated reviews for the Teacher Dashboard with complete filter & sort support.
     */
    public static function list_teacher_reviews(int $course_id, array $filters = []): array {
        global $DB;

        $where = ['qr.courseid = :cid'];
        $params = ['cid' => $course_id];

        if (!empty($filters['document_id'])) {
            $where[] = 'qr.documentid = :docid';
            $params['docid'] = (int)$filters['document_id'];
        }
        if (!empty($filters['topic_id'])) {
            $where[] = 'q.topicid = :tid';
            $params['tid'] = (int)$filters['topic_id'];
        }
        if (!empty($filters['subtopic_id'])) {
            $where[] = 'q.subtopicid = :stid';
            $params['stid'] = (int)$filters['subtopic_id'];
        }
        $topic_q = trim((string)($filters['topic'] ?? ''));
        if ($topic_q !== '') {
            $like_topic = '%' . $DB->sql_like_escape($topic_q) . '%';
            $where[] = '(' . $DB->sql_like('t.canonical_name', ':top1', false)
                . ' OR ' . $DB->sql_like('st.canonical_name', ':top2', false)
                . ' OR ' . $DB->sql_like('qv.topic_label', ':top3', false)
                . ' OR ' . $DB->sql_like('qv.subtopic_label', ':top4', false) . ')';
            $params['top1'] = $like_topic;
            $params['top2'] = $like_topic;
            $params['top3'] = $like_topic;
            $params['top4'] = $like_topic;
        }
        if (!empty($filters['question_type'])) {
            $where[] = 'qv.question_type = :qtype';
            $params['qtype'] = trim((string)$filters['question_type']);
        }
        if (!empty($filters['difficulty'])) {
            $where[] = 'qv.difficulty = :diff';
            $params['diff'] = trim((string)$filters['difficulty']);
        }

        // Accept BOTH `status` (from UI filter bar) and `review_status` (from API callers).
        $status_val = trim((string)($filters['review_status'] ?? ($filters['status'] ?? '')));
        if ($status_val !== '') {
            if ($status_val === 'unresolved' || $status_val === 'active') {
                list($insql, $inparams) = $DB->get_in_or_equal(self::ACTIVE_REVIEW_STATUSES, SQL_PARAMS_NAMED, 'ust');
                $where[] = "qr.review_status {$insql}";
                $params += $inparams;
            } elseif ($status_val === 'resolved') {
                list($insql, $inparams) = $DB->get_in_or_equal(self::RESOLVED_REVIEW_STATUSES, SQL_PARAMS_NAMED, 'rst');
                $where[] = "qr.review_status {$insql}";
                $params += $inparams;
            } elseif ($status_val === 'pending_investigation') {
                list($insql, $inparams) = $DB->get_in_or_equal(['submitted', 'queued', 'ai_review_in_progress', 'retry_scheduled'], SQL_PARAMS_NAMED, 'pst');
                $where[] = "qr.review_status {$insql}";
                $params += $inparams;
            } elseif ($status_val === 'needs_teacher_action') {
                list($insql, $inparams) = $DB->get_in_or_equal(['awaiting_teacher_approval', 'review_failed', 'deferred'], SQL_PARAMS_NAMED, 'nst');
                $where[] = "qr.review_status {$insql}";
                $params += $inparams;
            } else {
                $where[] = 'qr.review_status = :rstatus';
                $params['rstatus'] = $status_val;
            }
        }

        if (!empty($filters['ai_verdict'])) {
            $where[] = 'qr.ai_verdict = :verdict';
            $params['verdict'] = trim((string)$filters['ai_verdict']);
        }
        if (!empty($filters['defect_category'])) {
            $where[] = $DB->sql_like('qr.ai_defect_categories_json', ':defcat', false);
            $params['defcat'] = '%' . $DB->sql_like_escape(trim((string)$filters['defect_category'])) . '%';
        }
        if (!empty($filters['reason'])) {
            $where[] = $DB->sql_like('qr.reported_reasons_json', ':rkey', false);
            $params['rkey'] = '%' . $DB->sql_like_escape('"' . trim((string)$filters['reason']) . '"') . '%';
        }
        if (!empty($filters['regrading_status'])) {
            $where[] = 'qr.regrading_status = :rgst';
            $params['rgst'] = trim((string)$filters['regrading_status']);
        }
        if (!empty($filters['min_challenges']) && (int)$filters['min_challenges'] > 0) {
            $where[] = 'qr.challenge_count >= :minch';
            $params['minch'] = (int)$filters['min_challenges'];
        }
        if (!empty($filters['min_students']) && (int)$filters['min_students'] > 0) {
            $where[] = 'qr.distinct_student_count >= :minstud';
            $params['minstud'] = (int)$filters['min_students'];
        }

        $sort_key = trim((string)($filters['sort'] ?? 'priority'));
        switch ($sort_key) {
            case 'newest':
                $order_sql = 'qr.timecreated DESC, qr.id DESC';
                break;
            case 'oldest':
                $order_sql = 'qr.timecreated ASC, qr.id ASC';
                break;
            case 'challenges':
                $order_sql = 'qr.challenge_count DESC, qr.priority_score DESC, qr.timecreated ASC, qr.id ASC';
                break;
            case 'students':
                $order_sql = 'qr.distinct_student_count DESC, qr.priority_score DESC, qr.timecreated ASC, qr.id ASC';
                break;
            case 'priority':
            default:
                $order_sql = 'qr.priority_score DESC, qr.timecreated ASC, qr.id ASC';
                break;
        }

        $sql = "SELECT qr.*,
                       q.status AS bank_status, q.topicid, q.subtopicid, q.current_versionid,
                       qv.question_text, qv.version_num, qv.question_type, qv.difficulty,
                       qv.topic_label, qv.subtopic_label,
                       d.filename AS document_filename,
                       t.canonical_name AS canonical_topic_name,
                       st.canonical_name AS canonical_subtopic_name
                  FROM {studyquestai_qreviews} qr
                  JOIN {studyquestai_questions} q ON q.id = qr.questionid
                  JOIN {studyquestai_qversions} qv ON qv.id = qr.qversionid
                  JOIN {studyquestai_documents} d ON d.id = qr.documentid
             LEFT JOIN {studyquestai_topics} t ON t.id = q.topicid
             LEFT JOIN {studyquestai_topics} st ON st.id = q.subtopicid
                 WHERE " . implode(' AND ', $where) . "
              ORDER BY {$order_sql}";

        $rows = $DB->get_records_sql($sql, $params);
        $jobs_map = class_exists('\local_studyquestai\local\investigation_queue_service')
            ? investigation_queue_service::get_latest_jobs_map($course_id)
            : [];

        $items = [];
        foreach ($rows as $r) {
            $lj = $jobs_map[(int)$r->id] ?? null;
            $has_open_job = $lj && in_array($lj->job_status, ['queued', 'running', 'retry_scheduled'], true);
            $queue_eligible = !$has_open_job && ($r->review_status === 'submitted');
            $retry_eligible = !$has_open_job && ($r->review_status === 'review_failed');
            $raw_reasons = json_decode((string)$r->reported_reasons_json, true) ?: [];
            $reason_labels = [];
            foreach ($raw_reasons as $rkey => $rcnt) {
                $reason_labels[$rkey] = [
                    'code'  => $rkey,
                    'label' => self::ALL_STORED_REASONS[$rkey] ?? ucwords(str_replace('_', ' ', (string)$rkey)),
                    'count' => (int)$rcnt,
                ];
            }

            $items[] = [
                'qreview_id'             => (int)$r->id,
                'course_id'              => (int)$r->courseid,
                'question_id'            => (int)$r->questionid,
                'qversion_id'            => (int)$r->qversionid,
                'version_num'            => (int)$r->version_num,
                'bank_status'            => $r->bank_status,
                'document_id'            => (int)$r->documentid,
                'doc_version'            => (int)$r->doc_version,
                'document_filename'      => $r->document_filename,
                'display_filename'       => rawurldecode((string)$r->document_filename),
                'topic_id'               => $r->topicid ? (int)$r->topicid : null,
                'subtopic_id'            => $r->subtopicid ? (int)$r->subtopicid : null,
                'topic'                  => $r->canonical_topic_name ?: $r->topic_label,
                'subtopic'               => $r->canonical_subtopic_name ?: $r->subtopic_label,
                'question_type'          => $r->question_type,
                'difficulty'             => $r->difficulty,
                'question_text'          => $r->question_text,
                'review_round'           => (int)$r->review_round,
                'review_status'          => $r->review_status,
                'status_label'           => self::STATUS_LABELS[$r->review_status] ?? $r->review_status,
                'challenge_count'        => (int)$r->challenge_count,
                'distinct_student_count' => (int)$r->distinct_student_count,
                'reported_reasons'       => $raw_reasons,
                'reported_reason_labels' => $reason_labels,
                'priority_score'         => (float)$r->priority_score,
                'ai_job_id'              => $r->ai_job_id,
                'ai_verdict'             => $r->ai_verdict,
                'ai_defect_categories'   => json_decode((string)$r->ai_defect_categories_json, true) ?: [],
                'ai_proposed_resolution' => $r->ai_proposed_resolution,
                'ai_provider'            => $r->ai_provider,
                'ai_model'               => $r->ai_model,
                'ai_error'               => $r->ai_error,
                'teacher_decision'       => $r->teacher_decision,
                'resolution_policy'      => $r->resolution_policy,
                'regrading_status'       => $r->regrading_status,
                'job_uid'                => $lj ? $lj->job_uid : $r->ai_job_id,
                'job_status'             => $lj ? $lj->job_status : null,
                'attempt_count'          => $lj ? (int)$lj->attempt_count : 0,
                'max_attempts'           => $lj ? (int)$lj->max_attempts : 0,
                'next_retry_at'          => ($lj && $lj->next_retry_at) ? (int)$lj->next_retry_at : null,
                'error_category'         => $lj ? $lj->error_category : null,
                'queue_eligible'         => $queue_eligible,
                'retry_eligible'         => $retry_eligible,
                'timecreated'            => (int)$r->timecreated,
                'timemodified'           => (int)$r->timemodified,
                'resolved_at'            => $r->resolved_at ? (int)$r->resolved_at : null,
            ];
        }

        return [
            'status'  => 'ok',
            'summary' => self::get_teacher_dashboard_summary($course_id),
            'reviews' => $items,
        ];
    }

    /**
     * List unconfirmed historical flagged responses for teacher discovery/triage.
     */
    public static function list_unconfirmed_flagged_reports(int $course_id): array {
        global $DB;

        $sql = "SELECT r.*,
                       u.username, u.firstname, u.lastname,
                       qz.name AS quiz_name,
                       qv.question_text, qv.version_num,
                       d.filename AS document_filename
                  FROM {studyquestai_responses} r
                  JOIN {user} u ON u.id = r.userid
                  JOIN {quiz} qz ON qz.id = r.quizid
             LEFT JOIN {studyquestai_qversions} qv ON qv.id = r.qversionid
             LEFT JOIN {studyquestai_documents} d ON d.id = r.documentid
                 WHERE r.courseid = :cid
                   AND r.flagged = 1
                   AND (r.challenge_status IS NULL OR r.challenge_status = '' OR r.challenge_status = 'none')
                   AND NOT EXISTS (SELECT 1 FROM {studyquestai_challenges} c WHERE c.questionattemptid = r.questionattemptid)
              ORDER BY r.submitted_at DESC, r.quizattemptid ASC, r.slot_number ASC";
        $rows = $DB->get_records_sql($sql, ['cid' => $course_id]);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'response_id'         => (int)$r->id,
                'user_id'             => (int)$r->userid,
                'student_name'        => trim($r->firstname . ' ' . $r->lastname),
                'quiz_id'             => (int)$r->quizid,
                'quiz_name'           => format_string($r->quiz_name),
                'quiz_attempt_id'     => (int)$r->quizattemptid,
                'question_attempt_id' => (int)$r->questionattemptid,
                'slot_number'         => (int)$r->slot_number,
                'question_id'         => $r->questionid ? (int)$r->questionid : null,
                'qversion_id'         => $r->qversionid ? (int)$r->qversionid : null,
                'version_num'         => $r->version_num ? (int)$r->version_num : null,
                'document_id'         => $r->documentid ? (int)$r->documentid : null,
                'document_filename'   => $r->document_filename,
                'question_text'       => $r->question_text,
                'response_outcome'    => $r->response_outcome,
                'awarded_marks'       => $r->awarded_marks !== null ? (float)$r->awarded_marks : null,
                'evidence_status'     => $r->evidence_status,
                'submitted_at'        => (int)$r->submitted_at,
            ];
        }
        return $out;
    }

    /**
     * Load complete detailed view of a consolidated review for Teacher Detailed Review Page.
     */
    public static function get_review_detail(int $course_id, int $qreview_id): array {
        global $DB;

        $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id, 'courseid' => $course_id]);
        if (!$rv) {
            throw new \InvalidArgumentException("Question review id={$qreview_id} not found in course {$course_id}", 404);
        }

        $question = $DB->get_record('studyquestai_questions', ['id' => $rv->questionid], '*', MUST_EXIST);
        $qver = $DB->get_record('studyquestai_qversions', ['id' => $rv->qversionid], '*', MUST_EXIST);
        $doc = $DB->get_record('studyquestai_documents', ['id' => $rv->documentid], '*', MUST_EXIST);
        $doc_assoc = $DB->get_record('studyquestai_doc_questions', [
            'documentid' => (int)$doc->id,
            'questionid' => (int)$question->id,
            'qversionid' => (int)$qver->id,
        ], '*', IGNORE_MULTIPLE);

        $doc_meta = question_bank_service::get_document($course_id, (int)$doc->id, false);

        // Challenges belonging to this consolidated review.
        $ch_sql = "SELECT c.*, u.username, u.firstname, u.lastname, qz.name AS quiz_name
                     FROM {studyquestai_challenges} c
                     JOIN {user} u ON u.id = c.userid
                     JOIN {quiz} qz ON qz.id = c.quizid
                    WHERE c.qreviewid = ?
                 ORDER BY c.timecreated ASC";
        $ch_rows = $DB->get_records_sql($ch_sql, [$qreview_id]);
        $challenges = [];
        foreach ($ch_rows as $c) {
            $challenges[] = [
                'challenge_id'            => (int)$c->id,
                'user_id'                 => (int)$c->userid,
                'student_name'            => trim($c->firstname . ' ' . $c->lastname),
                'quiz_id'                 => (int)$c->quizid,
                'quiz_name'               => format_string($c->quiz_name),
                'quiz_attempt_id'         => (int)$c->quizattemptid,
                'question_attempt_id'     => (int)$c->questionattemptid,
                'slot_number'             => (int)$c->slot_number,
                'source_mode'             => $c->source_mode,
                'reason'                  => $c->challenge_reason,
                'reason_label'            => self::ALL_STORED_REASONS[$c->challenge_reason] ?? $c->challenge_reason,
                'explanation'             => $c->student_explanation,
                'original_selected_index' => $c->original_selected_index !== null ? (int)$c->original_selected_index : null,
                'original_canonical_index'=> $c->original_canonical_index !== null ? (int)$c->original_canonical_index : null,
                'original_selected_text'  => $c->original_selected_text,
                'original_grading_state'  => $c->original_grading_state,
                'original_fraction'       => $c->original_fraction !== null ? (float)$c->original_fraction : null,
                'original_awarded_marks'  => $c->original_awarded_marks !== null ? (float)$c->original_awarded_marks : null,
                'revised_awarded_marks'   => $c->revised_awarded_marks !== null ? (float)$c->revised_awarded_marks : null,
                'original_flagged'        => (bool)$c->original_flagged,
                'was_unanswered'          => (bool)$c->was_unanswered,
                'timecreated'             => (int)$c->timecreated,
            ];
        }

        // Complete review audit trail across rounds for this (qversionid, documentid, doc_version) + current round.
        $audit_sql = "SELECT ra.*, u.firstname, u.lastname, u.username
                        FROM {studyquestai_review_audit} ra
                   LEFT JOIN {user} u ON u.id = ra.actor_userid
                       WHERE ra.qreviewid = ? OR ra.qreviewid IN (
                           SELECT r2.id FROM {studyquestai_qreviews} r2
                            WHERE r2.courseid = ? AND r2.qversionid = ? AND r2.documentid = ? AND r2.doc_version = ?
                       )
                    ORDER BY ra.timecreated DESC, ra.id DESC";
        $audit_rows = $DB->get_records_sql($audit_sql, [
            $qreview_id, $course_id, (int)$rv->qversionid, (int)$rv->documentid, (int)$rv->doc_version,
        ]);
        $audit = [];
        foreach ($audit_rows as $ar) {
            $audit[] = [
                'id'            => (int)$ar->id,
                'qreview_id'    => (int)$ar->qreviewid,
                'action'        => $ar->action,
                'actor_userid'  => (int)$ar->actor_userid,
                'actor_name'    => $ar->firstname ? trim($ar->firstname . ' ' . $ar->lastname) : 'System',
                'old_status'    => $ar->old_status,
                'new_status'    => $ar->new_status,
                'details'       => json_decode((string)$ar->details_json, true),
                'timecreated'   => (int)$ar->timecreated,
            ];
        }

        // Latest queue job record for UI status & retry telemetry.
        $latest_job = null;
        if ($DB->get_manager()->table_exists('studyquestai_inv_jobs')) {
            $jrows = $DB->get_records('studyquestai_inv_jobs', ['qreviewid' => $qreview_id], 'id DESC', '*', 0, 1);
            $jrec = $jrows ? reset($jrows) : null;
            if ($jrec) {
                $latest_job = [
                    'job_uid'        => $jrec->job_uid,
                    'job_status'     => $jrec->job_status,
                    'trigger_source' => $jrec->trigger_source,
                    'attempt_count'  => (int)$jrec->attempt_count,
                    'max_attempts'   => (int)$jrec->max_attempts,
                    'next_retry_at'  => $jrec->next_retry_at ? (int)$jrec->next_retry_at : null,
                    'error_category' => $jrec->error_category,
                    'last_error'     => $jrec->last_error,
                    'ai_provider'    => $jrec->ai_provider,
                    'ai_model'       => $jrec->ai_model,
                    'timecreated'    => (int)$jrec->timecreated,
                    'timestarted'    => $jrec->timestarted ? (int)$jrec->timestarted : null,
                    'timecompleted'  => $jrec->timecompleted ? (int)$jrec->timecompleted : null,
                ];
            }
        }
        if ($doc_meta && isset($doc_meta['filename'])) {
            $doc_meta['display_filename'] = rawurldecode((string)$doc_meta['filename']);
        }

        // Impact preview via regrading_service if class exists.
        $impact_preview = class_exists('\local_studyquestai\local\regrading_service')
            ? regrading_service::compute_impact_preview($course_id, $qreview_id)
            : null;

        return [
            'status'     => 'ok',
            'latest_job' => $latest_job,
            'review'   => [
                'qreview_id'                  => (int)$rv->id,
                'course_id'                   => (int)$rv->courseid,
                'question_id'                 => (int)$rv->questionid,
                'qversion_id'                 => (int)$rv->qversionid,
                'document_id'                 => (int)$rv->documentid,
                'doc_version'                 => (int)$rv->doc_version,
                'review_round'                => (int)$rv->review_round,
                'parent_qreviewid'            => $rv->parent_qreviewid ? (int)$rv->parent_qreviewid : null,
                'review_status'               => $rv->review_status,
                'status_label'                => self::STATUS_LABELS[$rv->review_status] ?? $rv->review_status,
                'challenge_count'             => (int)$rv->challenge_count,
                'distinct_student_count'      => (int)$rv->distinct_student_count,
                'reported_reasons'            => json_decode((string)$rv->reported_reasons_json, true) ?: [],
                'priority_score'              => (float)$rv->priority_score,
                'ai_job_id'                   => $rv->ai_job_id,
                'ai_verdict'                  => $rv->ai_verdict,
                'ai_defect_categories'        => json_decode((string)$rv->ai_defect_categories_json, true) ?: [],
                'ai_solved_indices'           => json_decode((string)$rv->ai_solved_indices_json, true) ?: [],
                'ai_original_key_assessment'  => $rv->ai_original_key_assessment,
                'ai_grounding_assessment'     => $rv->ai_grounding_assessment,
                'ai_justification'            => $rv->ai_justification,
                'ai_source_excerpts'          => json_decode((string)$rv->ai_source_excerpts_json, true) ?: [],
                'ai_proposed_resolution'      => $rv->ai_proposed_resolution,
                'ai_proposed_correction'      => json_decode((string)$rv->ai_proposed_correction_json, true),
                'ai_validation_result'        => json_decode((string)$rv->ai_validation_result_json, true),
                'ai_regrading_compatible'     => $rv->ai_regrading_compatible !== null ? (bool)$rv->ai_regrading_compatible : null,
                'ai_confidence_note'          => $rv->ai_confidence_note,
                'ai_provider'                 => $rv->ai_provider,
                'ai_model'                    => $rv->ai_model,
                'ai_reviewed_at'              => $rv->ai_reviewed_at ? (int)$rv->ai_reviewed_at : null,
                'ai_error'                    => $rv->ai_error,
                'teacher_decision'            => $rv->teacher_decision,
                'teacher_userid'              => $rv->teacher_userid ? (int)$rv->teacher_userid : null,
                'teacher_rationale'           => $rv->teacher_rationale,
                'teacher_edited'              => json_decode((string)$rv->teacher_edited_json, true),
                'teacher_decided_at'          => $rv->teacher_decided_at ? (int)$rv->teacher_decided_at : null,
                'resolution_policy'           => $rv->resolution_policy,
                'accepted_answer_indices'     => json_decode((string)$rv->accepted_answer_indices_json, true) ?: [],
                'corrected_qversionid'        => $rv->corrected_qversionid ? (int)$rv->corrected_qversionid : null,
                'replacement_questionid'      => $rv->replacement_questionid ? (int)$rv->replacement_questionid : null,
                'replacement_qversionid'      => $rv->replacement_qversionid ? (int)$rv->replacement_qversionid : null,
                'regrading_status'            => $rv->regrading_status,
                'affected_students_count'     => (int)$rv->affected_students_count,
                'affected_attempts_count'     => (int)$rv->affected_attempts_count,
                'regraded_attempts_count'     => (int)$rv->regraded_attempts_count,
                'deferred_attempts_count'     => (int)$rv->deferred_attempts_count,
                'regrade_summary'             => json_decode((string)$rv->regrade_summary_json, true),
                'timecreated'                 => (int)$rv->timecreated,
                'resolved_at'                 => $rv->resolved_at ? (int)$rv->resolved_at : null,
            ],
            'original_question' => [
                'question_id'        => (int)$question->id,
                'qversion_id'        => (int)$qver->id,
                'version_num'        => (int)$qver->version_num,
                'bank_status'        => $question->status,
                'doc_assoc_status'   => $doc_assoc ? ($doc_assoc->assoc_status ?? 'active') : 'active',
                'current_versionid'  => (int)$question->current_versionid,
                'question'           => (string)$qver->question_text,
                'options'            => json_decode((string)$qver->options_json, true) ?: [],
                'correct'            => (int)$qver->correct_index,
                'correct_answer_text'=> (string)$qver->correct_answer_text,
                'explanation'        => (string)$qver->explanation,
                'topic'              => (string)$qver->topic_label,
                'subtopic'           => (string)$qver->subtopic_label,
                'question_type'      => (string)$qver->question_type,
                'difficulty'         => (string)$qver->difficulty,
                'learning_objective' => (string)$qver->learning_objective,
                'chunk_id'           => $qver->chunk_id,
                'pages'              => json_decode((string)$qver->source_pages_json, true) ?: [],
            ],
            'document'       => $doc_meta,
            'challenges'     => $challenges,
            'impact_preview' => $impact_preview,
            'audit_history'  => $audit,
        ];
    }

    /**
     * Save structured AI reevaluation output back onto `studyquestai_qreviews` without
     * altering student grades or publishing question changes (teacher approval required!).
     * Enforces stale-callback rejection by resolution status, review_round, and job_uid.
     */
    public static function save_ai_investigation_result(
        int $course_id,
        int $qreview_id,
        array $result,
        int $actor_userid = 0,
        array $meta = []
    ): array {
        global $DB;

        $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id, 'courseid' => $course_id]);
        if (!$rv) {
            throw new \InvalidArgumentException("Question review id={$qreview_id} not found in course {$course_id}", 404);
        }

        $job_uid = trim((string)($meta['job_uid'] ?? ($result['job_uid'] ?? '')));
        $cb_round = isset($meta['review_round']) ? (int)$meta['review_round'] : (isset($result['review_round']) ? (int)$result['review_round'] : null);

        // Guard 1: Already teacher-resolved review cannot be overwritten by stale callback!
        if (in_array($rv->review_status, self::RESOLVED_REVIEW_STATUSES, true)) {
            self::log_audit($course_id, $qreview_id, 'stale_ai_callback_ignored', $actor_userid, [
                'new_status' => $rv->review_status,
                'details'    => ['reason' => 'already_resolved', 'job_uid' => $job_uid, 'callback_round' => $cb_round],
            ]);
            return [
                'status'        => 'ok',
                'ignored_stale' => true,
                'reason'        => 'already_resolved',
                'qreview_id'    => $qreview_id,
                'review_status' => $rv->review_status,
            ];
        }

        // Guard 2: Stale round check!
        if ($cb_round !== null && $cb_round > 0 && $cb_round !== (int)$rv->review_round) {
            self::log_audit($course_id, $qreview_id, 'stale_ai_callback_ignored', $actor_userid, [
                'new_status' => $rv->review_status,
                'details'    => ['reason' => 'round_mismatch', 'expected_round' => (int)$rv->review_round, 'callback_round' => $cb_round, 'job_uid' => $job_uid],
            ]);
            return [
                'status'        => 'ok',
                'ignored_stale' => true,
                'reason'        => 'round_mismatch',
                'qreview_id'    => $qreview_id,
                'review_status' => $rv->review_status,
            ];
        }

        // Guard 3: Persistent job matching + async retry/next-job orchestration when callback came from FastAPI!
        $job_rec = null;
        if ($job_uid !== '' && $DB->get_manager()->table_exists('studyquestai_inv_jobs')) {
            $job_rec = $DB->get_record('studyquestai_inv_jobs', ['job_uid' => $job_uid]);
            if ($job_rec) {
                if ((int)$job_rec->qreviewid !== $qreview_id || $job_rec->job_status === 'cancelled'
                    || (!empty($rv->ai_job_id) && strpos((string)$rv->ai_job_id, 'sq9i_') === 0 && $rv->ai_job_id !== $job_uid)) {
                    self::log_audit($course_id, $qreview_id, 'stale_ai_callback_ignored', $actor_userid, [
                        'new_status' => $rv->review_status,
                        'details'    => ['reason' => 'job_cancelled_or_superseded', 'job_uid' => $job_uid, 'active_job_uid' => $rv->ai_job_id],
                    ]);
                    return [
                        'status'        => 'ok',
                        'ignored_stale' => true,
                        'reason'        => 'job_cancelled_or_superseded',
                        'qreview_id'    => $qreview_id,
                        'review_status' => $rv->review_status,
                    ];
                }
                // Route failed async HTTP callback through persistent retry handler first!
                $is_failed_cb = (strtolower(trim((string)($result['verdict'] ?? ''))) === 'failed' || !empty($result['failed']));
                if ($is_failed_cb && empty($meta['from_queue_worker']) && class_exists('\local_studyquestai\local\investigation_queue_service')) {
                    $retry_res = investigation_queue_service::handle_job_failure(
                        $job_rec,
                        (string)($result['error'] ?? 'AI investigation failed across providers.'),
                        (int)($result['http_code'] ?? 0),
                        $actor_userid
                    );
                    if (($retry_res['job_status'] ?? '') === investigation_queue_service::JOB_STATUS_RETRY_SCHEDULED) {
                        return $retry_res;
                    }
                    // If handle_job_failure terminated cleanly, it already called save_ai_investigation_result with from_queue_worker=true.
                    return $retry_res;
                }
            }
        }

        $verdict = strtolower(trim((string)($result['verdict'] ?? 'uncertain')));
        $now = time();

        $tx = $DB->start_delegated_transaction();
        try {
            $old_status = $rv->review_status;

            if ($verdict === 'failed' || !empty($result['failed'])) {
                $rv->ai_verdict = 'failed';
                $rv->ai_error = (string)($result['error'] ?? 'AI reevaluation failed across providers.');
                $rv->review_status = 'review_failed';
            } else {
                $rv->ai_verdict = in_array($verdict, ['valid', 'defective', 'uncertain'], true) ? $verdict : 'uncertain';
                $rv->ai_defect_categories_json = json_encode(array_values($result['defect_categories'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $rv->ai_solved_indices_json = json_encode(array_values($result['independently_determined_correct_indices'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $rv->ai_original_key_assessment = (string)($result['original_key_assessment'] ?? '');
                $rv->ai_grounding_assessment = (string)($result['source_grounding_assessment'] ?? '');
                $rv->ai_justification = (string)($result['academic_justification'] ?? '');
                $rv->ai_source_excerpts_json = json_encode(array_values($result['supporting_excerpts'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $rv->ai_proposed_resolution = isset($result['proposed_resolution']) ? mb_substr((string)$result['proposed_resolution'], 0, 50, 'UTF-8') : null;
                $rv->ai_proposed_correction_json = !empty($result['proposed_correction'])
                    ? json_encode($result['proposed_correction'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : null;
                $rv->ai_validation_result_json = !empty($result['correction_validation'])
                    ? json_encode($result['correction_validation'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : null;
                $rv->ai_regrading_compatible = array_key_exists('regrading_compatible', $result)
                    ? (!empty($result['regrading_compatible']) ? 1 : 0)
                    : null;
                $rv->ai_confidence_note = (string)($result['confidence_note'] ?? '');
                $rv->ai_provider = isset($result['ai_provider']) ? mb_substr((string)$result['ai_provider'], 0, 50, 'UTF-8') : null;
                $rv->ai_model = isset($result['ai_model']) ? mb_substr((string)$result['ai_model'], 0, 100, 'UTF-8') : null;
                $rv->ai_error = null;
                $rv->review_status = 'awaiting_teacher_approval';
            }
            $rv->ai_reviewed_at = $now;
            $rv->timemodified = $now;
            $DB->update_record('studyquestai_qreviews', $rv);

            if ($job_rec && empty($meta['from_queue_worker']) && $job_rec->job_status !== 'cancelled') {
                $job_rec->job_status = ($rv->review_status === 'review_failed') ? 'failed' : 'completed';
                $job_rec->ai_provider = $rv->ai_provider ?? null;
                $job_rec->ai_model = $rv->ai_model ?? null;
                $job_rec->callback_synced = 1;
                $job_rec->lease_owner = null;
                $job_rec->lease_expires_at = null;
                $job_rec->timecompleted = $now;
                $job_rec->timemodified = $now;
                $DB->update_record('studyquestai_inv_jobs', $job_rec);
            }

            // Sync attached challenge display statuses (never changing student grades!).
            $DB->execute(
                "UPDATE {studyquestai_challenges} SET status = ?, timemodified = ? WHERE qreviewid = ?",
                [$rv->review_status, $now, $qreview_id]
            );

            self::log_audit($course_id, $qreview_id, $rv->review_status === 'review_failed' ? 'ai_review_failed' : 'ai_review_completed', $actor_userid, [
                'old_status' => $old_status,
                'new_status' => $rv->review_status,
                'details'    => [
                    'verdict'            => $rv->ai_verdict,
                    'defect_categories'  => json_decode((string)$rv->ai_defect_categories_json, true),
                    'proposed_resolution'=> $rv->ai_proposed_resolution,
                    'provider'           => $rv->ai_provider,
                    'model'              => $rv->ai_model,
                    'job_uid'            => $job_uid !== '' ? $job_uid : $rv->ai_job_id,
                ],
            ]);

            $tx->allow_commit();
        } catch (\Throwable $e) {
            $tx->rollback($e);
        }

        // Trigger next queued highest-priority review if capacity just freed from callback!
        if (empty($meta['from_queue_worker']) && class_exists('\local_studyquestai\local\investigation_queue_service')) {
            try {
                if ($DB->count_records('studyquestai_inv_jobs', ['courseid' => $course_id, 'job_status' => 'queued']) > 0) {
                    investigation_queue_service::trigger_async_worker($course_id);
                }
            } catch (\Throwable $te) {
                debugging('StudyQuest AI: next-job dispatch warning: ' . $te->getMessage(), DEBUG_DEVELOPER);
            }
        }

        return [
            'status'        => 'ok',
            'qreview_id'    => $qreview_id,
            'ai_verdict'    => $rv->ai_verdict,
            'review_status' => $rv->review_status,
        ];
    }
}
