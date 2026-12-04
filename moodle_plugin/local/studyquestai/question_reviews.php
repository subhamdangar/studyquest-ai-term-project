<?php
/**
 * Teacher Question Challenge Queue, Persistent Priority Investigation & Verdict-Aware Workbench (Step 9E–9I).
 *
 * Views:
 *   - ?courseid=X             : Accurate KPIs, Bulk Async Priority Queueing, Automation Settings,
 *                               Complete Filtering/Sorting, Live Queue Progress Polling, and
 *                               Collapsed Historical Personal Revisit Bookmarks.
 *   - ?courseid=X&qreviewid=Y : Responsive Full-Width Question Card + Source Metadata,
 *                               AI Source-Grounded Audit, Verified Excerpts, Dynamic Impact Preview,
 *                               Verdict-Aware Recommended Decision + Progressive Disclosure Advanced Options,
 *                               and Immutable Audit Trail.
 *
 * @package    local_studyquestai
 */

require_once('../../config.php');

use local_studyquestai\local\challenge_service;
use local_studyquestai\local\investigation_queue_service;
use local_studyquestai\local\question_correction_service;
use local_studyquestai\local\quiz_review_service;
use local_studyquestai\local\regrading_service;

$course_id  = required_param('courseid', PARAM_INT);
$qreview_id = optional_param('qreviewid', 0, PARAM_INT);

$course  = $DB->get_record('course', ['id' => $course_id], '*', MUST_EXIST);
$context = context_course::instance($course_id);

require_login($course);
require_capability('local/studyquestai:reviewchallenges', $context);
$can_manage_bank = has_capability('local/studyquestai:managequestionbank', $context);

$PAGE->set_context($context);
$url_params = ['courseid' => $course_id];
if ($qreview_id > 0) {
    $url_params['qreviewid'] = $qreview_id;
}
$PAGE->set_url(new moodle_url('/local/studyquestai/question_reviews.php', $url_params));
$PAGE->set_title($qreview_id > 0 ? "Question Review #{$qreview_id}" : 'Question Reviews — StudyQuest AI');
$PAGE->set_heading($course->fullname . ' — StudyQuest AI Question Reviews');
$PAGE->set_pagelayout('standard');
$PAGE->add_body_class('sqai-reviews-page');

$store_queue_notice = static function (int $cid, array $res, string $type = 'info'): void {
    global $SESSION;
    if (!isset($SESSION->sq_queue_notices) || !is_array($SESSION->sq_queue_notices)) {
        $SESSION->sq_queue_notices = [];
    }
    $SESSION->sq_queue_notices[$cid] = [
        'type'         => $type,
        'message'      => (string)($res['message'] ?? ''),
        'queued_count' => (int)($res['queued_count'] ?? 0),
        'skipped_count'=> (int)($res['skipped_count'] ?? 0),
        'skip_summary' => (array)($res['skip_summary'] ?? []),
        'skip_details' => (array)($res['skip_details'] ?? []),
        'created_at'   => time(),
    ];
};

// Handle POST instructor actions safely with CSRF protection and capability checks.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_sesskey();
    $op = required_param('op', PARAM_ALPHANUMEXT);
    $queue_url = new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id]);

    try {
        if ($op === 'promote_flags') {
            $selected_ids = optional_param_array('response_ids', [], PARAM_INT);
            $note = optional_param('promotion_note', '', PARAM_TEXT);
            $auto_ai = (bool)optional_param('auto_trigger_ai', 0, PARAM_INT);
            if (empty($selected_ids)) {
                throw new InvalidArgumentException('Select at least one flagged response to promote.');
            }
            $res = challenge_service::promote_flagged_responses($course_id, (int)$USER->id, $selected_ids, $note);
            if ($auto_ai && !empty($res['promoted'])) {
                $rids = array_values(array_unique(array_filter(array_map(
                    static fn($pr) => (int)($pr['qreview_id'] ?? 0),
                    $res['promoted']
                ))));
                if (!empty($rids)) {
                    investigation_queue_service::enqueue_bulk($course_id, $rids, (int)$USER->id, 'auto_teacher_promote', [
                        'mode' => 'bulk_selected',
                    ]);
                }
            }
            redirect(
                $queue_url,
                "Promoted {$res['promoted_count']} flagged response(s) into question review (native flags preserved).",
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        } elseif ($op === 'dismiss_flag_teacher') {
            $resp_id = required_param('response_id', PARAM_INT);
            $resp = $DB->get_record('studyquestai_responses', ['id' => $resp_id, 'courseid' => $course_id], '*', MUST_EXIST);
            challenge_service::dismiss_flag_as_revisit(
                $course_id,
                (int)$USER->id,
                (int)$resp->quizattemptid,
                (int)$resp->questionattemptid,
                true,
                true
            );
            redirect($queue_url, 'Flag acknowledged as personal revisit marker.', null, \core\output\notification::NOTIFY_SUCCESS);
        } elseif ($op === 'queue_selected') {
            $selected_qids = optional_param_array('qreview_ids', [], PARAM_INT);
            if (empty($selected_qids)) {
                throw new InvalidArgumentException('Select at least one eligible review to queue.');
            }
            $allow_reinv = (bool)optional_param('allow_reinvestigate', 0, PARAM_INT);
            $res = investigation_queue_service::enqueue_bulk(
                $course_id,
                $selected_qids,
                (int)$USER->id,
                'manual_bulk',
                ['mode' => 'bulk_selected', 'allow_reinvestigate' => $allow_reinv]
            );
            $has_errors = !empty($res['skip_summary']['submission_error']);
            $ntype = $res['queued_count'] > 0
                ? \core\output\notification::NOTIFY_SUCCESS
                : ($has_errors ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_INFO);
            $store_queue_notice($course_id, $res, $res['queued_count'] > 0 ? 'success' : ($has_errors ? 'warning' : 'info'));
            redirect($queue_url, $res['message'], null, $ntype);
        } elseif ($op === 'queue_all_pending') {
            $res = investigation_queue_service::enqueue_all_pending($course_id, (int)$USER->id);
            $ntype = $res['queued_count'] > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_INFO;
            $store_queue_notice($course_id, $res, $res['queued_count'] > 0 ? 'success' : 'info');
            redirect($queue_url, $res['message'], null, $ntype);
        } elseif ($op === 'retry_failed') {
            $selected_qids = optional_param_array('retry_qreview_ids', [], PARAM_INT);
            if (empty($selected_qids)) {
                $selected_qids = optional_param_array('qreview_ids', [], PARAM_INT);
            }
            if (empty($selected_qids)) {
                throw new InvalidArgumentException('Select at least one failed investigation to retry.');
            }
            $res = investigation_queue_service::retry_failed($course_id, $selected_qids, (int)$USER->id);
            $has_errors = !empty($res['skip_summary']['submission_error']);
            $ntype = $res['queued_count'] > 0
                ? \core\output\notification::NOTIFY_SUCCESS
                : ($has_errors ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_INFO);
            $store_queue_notice($course_id, $res, $res['queued_count'] > 0 ? 'success' : ($has_errors ? 'warning' : 'info'));
            redirect($queue_url, $res['message'], null, $ntype);
        } elseif ($op === 'process_queue_now') {
            $res = investigation_queue_service::process_queue([
                'course_id'    => $course_id,
                'max_jobs'     => 10,
                'sync'         => false,
                'worker_label' => 'manual_ui_tick:' . (int)$USER->id,
            ]);
            redirect(
                $queue_url,
                "Dispatcher ran: {$res['dispatched']} job(s) dispatched.",
                null,
                \core\output\notification::NOTIFY_INFO
            );
        } elseif ($op === 'save_investigation_settings') {
            if (!$can_manage_bank) {
                throw new required_capability_exception($context, 'local/studyquestai:managequestionbank', 'nopermissions', '');
            }
            $input = [
                'investigation_mode'  => required_param('investigation_mode', PARAM_ALPHA),
                'max_concurrent_jobs' => optional_param('max_concurrent_jobs', 2, PARAM_INT),
                'auto_retry_enabled'  => optional_param('auto_retry_enabled', 0, PARAM_INT),
                'max_retry_attempts'  => optional_param('max_retry_attempts', 3, PARAM_INT),
                'daily_job_limit'     => optional_param('daily_job_limit', 50, PARAM_INT),
            ];
            $queue_backlog = (bool)optional_param('queue_existing_backlog', 0, PARAM_INT);
            $res = investigation_queue_service::save_investigation_settings(
                $course_id,
                $input,
                (int)$USER->id,
                $queue_backlog
            );
            $extra = !empty($res['backlog_report'])
                ? (' Also queued ' . (int)$res['backlog_report']['queued_count'] . ' existing pending item(s).')
                : '';
            redirect(
                $queue_url,
                'Investigation automation settings saved (mode: ' . $res['settings']['investigation_mode'] . ').' . $extra,
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        } elseif ($op === 'start_ai_review') {
            $rid = required_param('qreview_id', PARAM_INT);
            $sync_ai = (bool)optional_param('sync_ai', 0, PARAM_INT);
            $force_restart = (bool)optional_param('force_restart', 0, PARAM_INT);
            $res = question_correction_service::dispatch_ai_investigation(
                $course_id,
                $rid,
                $sync_ai,
                (int)$USER->id,
                $force_restart
            );
            $msg = $sync_ai
                ? ('AI investigation completed (verdict: ' . ($res['ai_verdict'] ?? 'unknown') . ').')
                : 'AI source-grounded investigation queued (job ' . ($res['job_id'] ?? '') . ').';
            redirect(
                new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id, 'qreviewid' => $rid]),
                $msg,
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        } elseif ($op === 'apply_decision') {
            if (!$can_manage_bank) {
                throw new required_capability_exception($context, 'local/studyquestai:managequestionbank', 'nopermissions', '');
            }
            $rid = required_param('qreview_id', PARAM_INT);
            $decision = required_param('decision', PARAM_ALPHANUMEXT);
            $rationale = optional_param('rationale', '', PARAM_TEXT);
            $policy = optional_param('resolution_policy', '', PARAM_ALPHANUMEXT);
            $qscope = optional_param('quarantine_scope', 'global', PARAM_ALPHA);
            $rej_outcome = optional_param('rejection_outcome', 'valid', PARAM_ALPHA);
            $acc_indices = optional_param_array('accepted_answer_indices', [], PARAM_INT);

            $use_edited = (bool)optional_param('include_edited_question', 0, PARAM_INT);
            $edited_q = null;
            if ($use_edited) {
                $edited_q = [
                    'question'           => optional_param('edit_question', '', PARAM_TEXT),
                    'options'            => [
                        optional_param('edit_opt_0', '', PARAM_TEXT),
                        optional_param('edit_opt_1', '', PARAM_TEXT),
                        optional_param('edit_opt_2', '', PARAM_TEXT),
                        optional_param('edit_opt_3', '', PARAM_TEXT),
                    ],
                    'correct'            => optional_param('edit_correct', 0, PARAM_INT),
                    'explanation'        => optional_param('edit_explanation', '', PARAM_TEXT),
                    'topic'              => optional_param('edit_topic', '', PARAM_TEXT),
                    'subtopic'           => optional_param('edit_subtopic', '', PARAM_TEXT),
                    'question_type'      => optional_param('edit_question_type', 'conceptual', PARAM_ALPHANUMEXT),
                    'difficulty'         => optional_param('edit_difficulty', 'medium', PARAM_ALPHA),
                    'learning_objective' => optional_param('edit_learning_objective', '', PARAM_TEXT),
                ];
            }

            $res = question_correction_service::apply_teacher_decision(
                $course_id,
                $rid,
                $decision,
                (int)$USER->id,
                [
                    'rationale'               => $rationale,
                    'resolution_policy'       => $policy,
                    'accepted_answer_indices' => $acc_indices,
                    'quarantine_scope'        => $qscope,
                    'rejection_outcome'       => $rej_outcome,
                    'edited_question'         => $edited_q,
                ]
            );
            $regraded_cnt = (int)($res['regrade_result']['summary']['regraded_count'] ?? 0);
            $def_cnt = (int)($res['regrade_result']['summary']['deferred_count'] ?? 0);
            $msg = "Decision '{$decision}' applied (status: {$res['review_status']}, regraded: {$regraded_cnt}, deferred active: {$def_cnt}).";
            redirect(
                new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id, 'qreviewid' => $rid]),
                $msg,
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        } elseif ($op === 'rerun_regrade') {
            if (!$can_manage_bank) {
                throw new required_capability_exception($context, 'local/studyquestai:managequestionbank', 'nopermissions', '');
            }
            $rid = required_param('qreview_id', PARAM_INT);
            $rv = $DB->get_record('studyquestai_qreviews', ['id' => $rid, 'courseid' => $course_id], '*', MUST_EXIST);
            if (!$rv->resolution_policy) {
                throw new InvalidArgumentException('No resolution policy recorded yet for this review.');
            }
            $res = regrading_service::apply_historical_resolution(
                $course_id,
                $rid,
                (string)$rv->resolution_policy,
                (int)$USER->id,
                [
                    'target_qversion_id'      => $rv->corrected_qversionid ? (int)$rv->corrected_qversionid : null,
                    'accepted_answer_indices' => json_decode((string)$rv->accepted_answer_indices_json, true) ?: [],
                    'grade_comment'           => (string)($rv->teacher_rationale ?: 'Re-synchronized from dashboard.'),
                    'force_reapply'           => false,
                ]
            );
            $sum = $res['summary'];
            redirect(
                new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id, 'qreviewid' => $rid]),
                "Regrade sync complete (regraded: {$sum['regraded_count']}, already applied: {$sum['already_applied']}, deferred: {$sum['deferred_count']}).",
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
    } catch (Throwable $e) {
        \core\notification::error($e->getMessage());
    }
}

$badge_for_status = static function (string $st): string {
    switch ($st) {
        case 'corrected':
        case 'valid':
        case 'completed':
            return 'background:#d4edda;color:#155724;';
        case 'question_verified':
            return 'background:#e2f0fb;color:#0c5460;';
        case 'invalidated':
        case 'defective':
        case 'review_failed':
        case 'failed':
        case 'rejected':
            return 'background:#f8d7da;color:#721c24;';
        case 'awaiting_teacher_approval':
        case 'uncertain':
        case 'retry_scheduled':
            return 'background:#fff3cd;color:#856404;';
        case 'ai_review_in_progress':
        case 'running':
        case 'queued':
        case 'submitted':
            return 'background:#e8eaf6;color:#283593;';
        default:
            return 'background:#eee;color:#333;';
    }
};

/**
 * Determine verdict-aware guidance (Scenarios A–G) for detailed Section 8 & 9 UI.
 */
$compute_verdict_guidance = static function (array $rv): array {
    $verdict = strtolower((string)($rv['ai_verdict'] ?? ''));
    $cats = (array)($rv['ai_defect_categories'] ?? []);
    $ai_prop = strtolower((string)($rv['ai_proposed_resolution'] ?? ''));
    $compat = !empty($rv['ai_regrading_compatible']);

    if ($verdict === 'valid') {
        return [
            'scenario'       => 'A',
            'badge_bg'       => '#d1fae5',
            'badge_fg'       => '#065f46',
            'headline'       => 'Scenario A — AI Verified Question as Valid',
            'summary'        => 'Independent blind solve and archived PDF excerpts support the stored answer key.',
            'decision'       => question_correction_service::DECISION_CONFIRM_VALID,
            'policy'         => regrading_service::POLICY_NO_GRADE_CHANGE,
            'button_label'   => 'Confirm Valid (No Grade Change)',
            'rationale_req'  => false,
            'prefill_edit'   => false,
            'show_multi'     => false,
            'show_qscope'    => false,
            'alt_policies'   => [regrading_service::POLICY_NO_GRADE_CHANGE, regrading_service::POLICY_PRESERVE_EXCLUDE],
        ];
    }

    if ($verdict === 'defective') {
        if ($ai_prop === 'fix_answer_key_only' && $compat) {
            return [
                'scenario'       => 'B',
                'badge_bg'       => '#fef3c7',
                'badge_fg'       => '#92400e',
                'headline'       => 'Scenario B — Wrong Answer Key (Regrading Safe)',
                'summary'        => 'Stem and options match the source; updating only the stored answer key permits fair automatic regrading.',
                'decision'       => question_correction_service::DECISION_APPROVE_KEY_FIX,
                'policy'         => regrading_service::POLICY_REGRADE_CORRECTED_KEY,
                'button_label'   => 'Approve Corrected Answer Key (QV2) & Regrade',
                'rationale_req'  => false,
                'prefill_edit'   => true,
                'show_multi'     => false,
                'show_qscope'    => false,
                'alt_policies'   => [
                    regrading_service::POLICY_REGRADE_CORRECTED_KEY,
                    regrading_service::POLICY_PRESERVE_EXCLUDE,
                    regrading_service::POLICY_INVALIDATE_GRANT_CREDIT,
                    regrading_service::POLICY_NEUTRALIZE_DROP_ITEM,
                ],
            ];
        }
        if (in_array('multiple_correct_options', $cats, true) || in_array('ambiguous_question', $cats, true) || count((array)($rv['ai_solved_indices'] ?? [])) > 1) {
            return [
                'scenario'       => 'C',
                'badge_bg'       => '#fef3c7',
                'badge_fg'       => '#92400e',
                'headline'       => 'Scenario C — Ambiguous / Multiple Defensible Options',
                'summary'        => 'Multiple options can be defended from the source PDF. Accept all defensible answers on historical attempts while publishing QV2.',
                'decision'       => question_correction_service::DECISION_APPROVE_CORRECTED,
                'policy'         => regrading_service::POLICY_ACCEPT_MULTIPLE,
                'button_label'   => 'Approve Revision & Accept Multiple Correct Options',
                'rationale_req'  => false,
                'prefill_edit'   => true,
                'show_multi'     => true,
                'show_qscope'    => false,
                'alt_policies'   => [
                    regrading_service::POLICY_ACCEPT_MULTIPLE,
                    regrading_service::POLICY_INVALIDATE_GRANT_CREDIT,
                    regrading_service::POLICY_NEUTRALIZE_DROP_ITEM,
                    regrading_service::POLICY_PRESERVE_EXCLUDE,
                ],
            ];
        }
        if (in_array('not_supported_by_pdf', $cats, true) || in_array('out_of_scope', $cats, true) || $ai_prop === 'quarantine_question') {
            return [
                'scenario'       => 'D',
                'badge_bg'       => '#fee2e2',
                'badge_fg'       => '#991b1b',
                'headline'       => 'Scenario D — Unsupported by Archived PDF',
                'summary'        => 'Question lacks grounding in the archived PDF. Quarantine globally or per-document, or replace with a grounded question.',
                'decision'       => !empty($rv['ai_proposed_correction'])
                    ? question_correction_service::DECISION_APPROVE_REPLACEMENT
                    : question_correction_service::DECISION_QUARANTINE_GLOBAL,
                'policy'         => regrading_service::POLICY_INVALIDATE_GRANT_CREDIT,
                'button_label'   => !empty($rv['ai_proposed_correction'])
                    ? 'Approve Replacement & Credit/Exclude Defective Attempts'
                    : 'Quarantine Question & Exclude/Credit Prior Attempts',
                'rationale_req'  => empty($rv['ai_proposed_correction']),
                'prefill_edit'   => !empty($rv['ai_proposed_correction']),
                'show_multi'     => false,
                'show_qscope'    => true,
                'alt_policies'   => [
                    regrading_service::POLICY_INVALIDATE_GRANT_CREDIT,
                    regrading_service::POLICY_NEUTRALIZE_DROP_ITEM,
                    regrading_service::POLICY_PRESERVE_EXCLUDE,
                ],
            ];
        }
        if (in_array('incorrect_explanation', $cats, true) && count($cats) === 1) {
            return [
                'scenario'       => 'F',
                'badge_bg'       => '#e0f2fe',
                'badge_fg'       => '#075985',
                'headline'       => 'Scenario F — Explanation / Metadata Issue Only',
                'summary'        => 'Answer key and options remain sound; update explanation/topic metadata without altering prior grades.',
                'decision'       => question_correction_service::DECISION_APPROVE_METADATA,
                'policy'         => regrading_service::POLICY_METADATA_ONLY,
                'button_label'   => 'Approve Explanation / Metadata Update (No Regrade)',
                'rationale_req'  => false,
                'prefill_edit'   => true,
                'show_multi'     => false,
                'show_qscope'    => false,
                'alt_policies'   => [regrading_service::POLICY_METADATA_ONLY],
            ];
        }
        return [
            'scenario'       => 'E',
            'badge_bg'       => '#fee2e2',
            'badge_fg'       => '#991b1b',
            'headline'       => 'Scenario E — Missing Info / Structural Wording Defect',
            'summary'        => 'Wording or options require structural correction. Historical positional regrading is blocked; grant credit, drop item, or preserve grades and exclude evidence.',
            'decision'       => !empty($rv['ai_proposed_correction'])
                ? question_correction_service::DECISION_APPROVE_CORRECTED
                : question_correction_service::DECISION_APPROVE_REPLACEMENT,
            'policy'         => regrading_service::POLICY_INVALIDATE_GRANT_CREDIT,
            'button_label'   => 'Approve Revision & Apply Fair Historical Resolution',
            'rationale_req'  => false,
            'prefill_edit'   => true,
            'show_multi'     => false,
            'show_qscope'    => false,
            'alt_policies'   => [
                regrading_service::POLICY_INVALIDATE_GRANT_CREDIT,
                regrading_service::POLICY_NEUTRALIZE_DROP_ITEM,
                regrading_service::POLICY_PRESERVE_EXCLUDE,
            ],
        ];
    }

    return [
        'scenario'       => 'G',
        'badge_bg'       => '#f3f4f6',
        'badge_fg'       => '#374151',
        'headline'       => $verdict === 'uncertain'
            ? 'Scenario G — AI Verdict Uncertain (Manual Review Recommended)'
            : 'Scenario G — Awaiting AI Audit or Manual Decision',
        'summary'        => 'Inspect the archived PDF directly or run AI investigation before choosing an explicit resolution.',
        'decision'       => question_correction_service::DECISION_DEFER,
        'policy'         => regrading_service::POLICY_NO_GRADE_CHANGE,
        'button_label'   => 'Save Manual Decision',
        'rationale_req'  => true,
        'prefill_edit'   => false,
        'show_multi'     => false,
        'show_qscope'    => true,
        'alt_policies'   => array_keys(regrading_service::ALL_POLICIES),
    ];
};

$workflow_label = static function (string $st): string {
    $map = [
        'submitted'                 => 'Submitted',
        'queued'                    => 'Queued',
        'ai_review_in_progress'     => 'Investigation running',
        'retry_scheduled'           => 'Retry scheduled',
        'awaiting_teacher_approval' => 'Awaiting teacher approval',
        'question_verified'         => 'Verified valid',
        'corrected'                 => 'Corrected',
        'invalidated'               => 'Invalidated',
        'rejected'                  => 'Proposal rejected',
        'deferred'                  => 'Deferred',
        'review_failed'             => 'Failed',
    ];
    return $map[$st] ?? (challenge_service::STATUS_LABELS[$st] ?? ucfirst($st));
};

$format_regrade_label = static function (?string $st): string {
    $map = [
        'not_needed'       => 'No grade change needed',
        'completed'        => 'Regrade complete',
        'partial_deferred' => 'Partially deferred (active)',
        'deferred_active'  => 'Deferred until submit',
    ];
    $k = (string)($st ?? 'not_needed');
    return $map[$k] ?? ucwords(str_replace('_', ' ', $k));
};

$split_filename = static function (string $fname): array {
    $clean = rawurldecode(trim($fname));
    $dot = strrpos($clean, '.');
    if ($dot !== false && $dot > 0 && (strlen($clean) - $dot) <= 8) {
        return [substr($clean, 0, $dot), substr($clean, $dot)];
    }
    return [$clean, ''];
};

echo $OUTPUT->header();
?>
<style>
/* Scope layout expansion exclusively to StudyQuest AI Question Reviews page */
@media (min-width: 768px) {
    body.sqai-reviews-page #page.drawers .main-inner,
    body.sqai-reviews-page.pagelayout-standard #page.drawers .main-inner,
    body.sqai-reviews-page .header-maxwidth,
    body.sqai-reviews-page #page.drawers .secondary-navigation .navigation {
        max-width: min(1480px, 100%);
    }
}
body.sqai-reviews-page .sq-wrap { max-width: 100%; min-width: 0; }
body.sqai-reviews-page .sq-wrap :where(a, button, input, select, textarea, summary):focus-visible {
    outline: 3px solid #2563eb;
    outline-offset: 2px;
}
body.sqai-reviews-page .sq-page-hdr {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 16px;
    flex-wrap: wrap;
    gap: 12px;
}
body.sqai-reviews-page .sq-card {
    background: #fff;
    border: 1px solid #dee2e6;
    border-radius: 10px;
    padding: 16px 20px;
    margin-bottom: 18px;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
    min-width: 0;
}
body.sqai-reviews-page .sq-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    line-height: 1.35;
    white-space: nowrap;
}
body.sqai-reviews-page .sq-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(205px, 1fr));
    gap: 12px;
    margin-bottom: 16px;
}
body.sqai-reviews-page .sq-kpi {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 14px 16px;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    min-width: 0;
}
body.sqai-reviews-page .sq-kpi .num { font-size: 22px; font-weight: 700; color: #0f172a; line-height: 1.2; }
body.sqai-reviews-page .sq-kpi .lbl { font-size: 12.5px; font-weight: 600; color: #334155; margin-top: 4px; }
body.sqai-reviews-page .sq-kpi .sub { font-size: 11.5px; color: #64748b; margin-top: 6px; line-height: 1.4; }
body.sqai-reviews-page .sq-filter-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(175px, 1fr));
    gap: 12px;
    align-items: end;
}
body.sqai-reviews-page .sq-filter-field { min-width: 0; display: flex; flex-direction: column; gap: 4px; }
body.sqai-reviews-page .sq-filter-field label { font-size: 12px; font-weight: 600; color: #475569; margin: 0; }
body.sqai-reviews-page .sq-filter-actions { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
body.sqai-reviews-page .sq-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 14px;
    padding: 12px 14px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
}
body.sqai-reviews-page .sq-toolbar-btns { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
body.sqai-reviews-page .sq-table-wrap {
    width: 100%;
    max-inline-size: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    container-type: inline-size;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
}
body.sqai-reviews-page .sq-tbl {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
    table-layout: auto;
    background: #fff;
}
body.sqai-reviews-page .sq-tbl th,
body.sqai-reviews-page .sq-tbl td {
    border-bottom: 1px solid #e5e7eb;
    border-right: 1px solid #f1f5f9;
    padding: 10px 12px;
    vertical-align: top;
    text-align: left;
    word-break: normal;
    overflow-wrap: break-word;
}
body.sqai-reviews-page .sq-tbl th:last-child,
body.sqai-reviews-page .sq-tbl td:last-child { border-right: none; }
body.sqai-reviews-page .sq-tbl tbody tr:last-child td { border-bottom: none; }
body.sqai-reviews-page .sq-tbl tbody tr:hover { background: #f8fafc; }
body.sqai-reviews-page .sq-tbl th {
    background: #f1f5f9;
    font-weight: 600;
    color: #1e293b;
    white-space: nowrap;
    font-size: 12.5px;
}
body.sqai-reviews-page .sq-col-sel { width: 92px; min-width: 82px; text-align: center !important; }
body.sqai-reviews-page .sq-col-question { min-width: 300px; }
body.sqai-reviews-page .sq-col-challenges { min-width: 185px; }
body.sqai-reviews-page .sq-col-priority { width: 96px; min-width: 86px; white-space: nowrap; font-variant-numeric: tabular-nums; }
body.sqai-reviews-page .sq-col-status { min-width: 215px; }
body.sqai-reviews-page .sq-col-action { width: 112px; min-width: 106px; text-align: right !important; white-space: nowrap; }
body.sqai-reviews-page .sq-inspect-btn { white-space: nowrap; min-height: 32px; display: inline-flex; align-items: center; justify-content: center; }
body.sqai-reviews-page .sq-qmeta { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 5px; font-size: 12px; }
body.sqai-reviews-page .sq-topic-pill {
    display: inline-block;
    background: #eef2ff;
    color: #3730a3;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    max-width: 100%;
    white-space: normal;
}
body.sqai-reviews-page .sq-qpreview { font-size: 13.5px; color: #111827; line-height: 1.45; margin-bottom: 6px; }
body.sqai-reviews-page .sq-source-row { display: flex; align-items: center; gap: 6px; font-size: 12px; color: #64748b; max-width: 460px; min-width: 0; }
body.sqai-reviews-page .sq-filename { display: inline-flex; min-width: 0; max-width: 100%; white-space: nowrap; }
body.sqai-reviews-page .sq-filename > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
body.sqai-reviews-page .sq-reason-list { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 5px; }
body.sqai-reviews-page .sq-reason-chip {
    display: inline-block;
    background: #f1f5f9;
    border: 1px solid #e2e8f0;
    color: #334155;
    padding: 2px 7px;
    border-radius: 6px;
    font-size: 11.5px;
    line-height: 1.3;
}
body.sqai-reviews-page .sq-chk-cell { display: flex; flex-direction: column; align-items: center; gap: 4px; }
body.sqai-reviews-page .sq-chk-input { width: 18px; height: 18px; cursor: pointer; }
body.sqai-reviews-page .sq-chk-input:disabled { cursor: not-allowed; opacity: 0.45; }
body.sqai-reviews-page .sq-chk-hint { font-size: 10.5px; color: #64748b; line-height: 1.2; max-width: 82px; text-align: center; }
body.sqai-reviews-page .sq-retry-pill {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 6px;
    border-radius: 6px;
    border: 1px solid #fca5a5;
    background: #fef2f2;
    color: #991b1b;
    font-size: 11px;
    font-weight: 600;
    margin: 0;
    cursor: pointer;
}
body.sqai-reviews-page .sq-status-stack { display: flex; flex-direction: column; align-items: flex-start; gap: 5px; }
body.sqai-reviews-page .sq-code-wrap { overflow-wrap: anywhere; word-break: break-word; }
body.sqai-reviews-page .sq-opt { padding: 10px 14px; border: 1px solid #e5e7eb; border-radius: 8px; margin-bottom: 8px; background: #fafafa; }
body.sqai-reviews-page .sq-opt.is-correct { background: #ecfdf5; border-color: #10b981; font-weight: 600; }
body.sqai-reviews-page .sq-grid-2 { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 0.85fr); gap: 16px; }
body.sqai-reviews-page .sq-meta-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 12px; }
body.sqai-reviews-page .sq-meta-item { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 12px; font-size: 13px; min-width: 0; }
body.sqai-reviews-page .sq-rec-box { border: 2px solid #cbd5e1; border-radius: 10px; padding: 16px 18px; margin-bottom: 14px; }
body.sqai-reviews-page .sq-diff-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 10px; }
body.sqai-reviews-page .sq-diff-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; min-width: 0; }
body.sqai-reviews-page details.sq-details { border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 14px; background: #fafafa; margin-top: 12px; }
body.sqai-reviews-page details.sq-details summary { cursor: pointer; font-weight: 600; font-size: 13.5px; color: #1f2937; }
body.sqai-reviews-page pre.sq-audit-json {
    margin: 6px 0 0;
    padding: 8px 10px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 6px;
    font-size: 11.5px;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    max-width: 520px;
}

@media (max-width: 980px) {
    body.sqai-reviews-page .sq-grid-2,
    body.sqai-reviews-page .sq-diff-grid { grid-template-columns: 1fr; }
}

/* Responsive stacked cards for narrow containers / mobile screens */
@container (width < 760px) {
    body.sqai-reviews-page .sq-tbl-responsive,
    body.sqai-reviews-page .sq-tbl-responsive thead,
    body.sqai-reviews-page .sq-tbl-responsive tbody,
    body.sqai-reviews-page .sq-tbl-responsive tr,
    body.sqai-reviews-page .sq-tbl-responsive th,
    body.sqai-reviews-page .sq-tbl-responsive td {
        display: block;
        width: 100% !important;
        min-width: 0 !important;
    }
    body.sqai-reviews-page .sq-tbl-responsive thead { display: none; }
    body.sqai-reviews-page .sq-tbl-responsive tbody tr {
        margin-bottom: 12px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        padding: 6px;
        background: #fff;
    }
    body.sqai-reviews-page .sq-tbl-responsive td {
        border: none;
        border-bottom: 1px solid #f1f5f9;
        padding: 8px 10px;
        text-align: left !important;
    }
    body.sqai-reviews-page .sq-tbl-responsive td:last-child { border-bottom: none; }
    body.sqai-reviews-page .sq-tbl-responsive td::before {
        content: attr(data-label);
        display: block;
        font-size: 11px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.03em;
        color: #64748b;
        margin-bottom: 4px;
    }
    body.sqai-reviews-page .sq-chk-cell { flex-direction: row; justify-content: flex-start; gap: 10px; }
    body.sqai-reviews-page .sq-source-row { max-width: 100%; }
}
@media (max-width: 640px) {
    body.sqai-reviews-page .sq-card { padding: 12px 14px; }
    body.sqai-reviews-page .sq-kpi-grid { grid-template-columns: 1fr 1fr; }
    body.sqai-reviews-page .sq-toolbar-btns .btn { width: 100%; justify-content: center; }
}
</style>

<div class="sq-wrap">
<div class="sq-page-hdr">
    <div>
        <h2 style="margin:0;">🛡️ StudyQuest AI — Question Reviews &amp; Correction Workbench</h2>
        <div style="color:#64748b;font-size:13px;margin-top:4px;">Course: <?php echo format_string($course->fullname); ?></div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php if ($qreview_id > 0): ?>
            <a class="btn btn-secondary btn-sm" href="<?php echo (new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id]))->out(false); ?>">← Back to Queue</a>
        <?php endif; ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?php echo (new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course_id]))->out(false); ?>">AI Analytics &amp; Folders</a>
    </div>
</div>

<?php
if (!empty($SESSION->sq_queue_notices[$course_id]) && $qreview_id <= 0) {
    $qn = $SESSION->sq_queue_notices[$course_id];
    unset($SESSION->sq_queue_notices[$course_id]);
    if (!empty($qn['skip_details'])) {
        $det_count = count($qn['skip_details']);
        echo '<div class="sq-card" style="padding:12px 16px;background:#f8fafc;border-color:#cbd5e1;">';
        echo '<details class="sq-details" style="margin-top:0;border:none;padding:0;background:transparent;">';
        echo '<summary>Queue Batch Details — ' . (int)$qn['queued_count'] . ' queued, ' . $det_count . ' skipped (click to inspect per-review reasons)</summary>';
        echo '<ul style="margin:8px 0 0;padding-left:20px;font-size:13px;">';
        foreach ($qn['skip_details'] as $sd) {
            $srid = (int)($sd['qreview_id'] ?? 0);
            $surl = (new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id, 'qreviewid' => $srid]))->out(false);
            echo '<li><a href="' . s($surl) . '">Review #' . $srid . '</a> — ' . s((string)($sd['explanation'] ?? 'Skipped')) . '</li>';
        }
        echo '</ul></details></div>';
    }
}
if ($qreview_id > 0) {
    $detail = challenge_service::get_review_detail($course_id, $qreview_id);
    $rv = $detail['review'];
    $oq = $detail['original_question'];
    $doc = $detail['document'];
    $latest_job = $detail['latest_job'] ?? null;
    $challenges = $detail['challenges'];
    $impact = $detail['impact_preview'];
    $audit = $detail['audit_history'];
    $prop = $rv['ai_proposed_correction'] ?? [];
    $valres = $rv['ai_validation_result'] ?? [];
    $guidance = $compute_verdict_guidance($rv);

    $letters = ['A', 'B', 'C', 'D'];
    $pre_stem = $prop['question'] ?? $oq['question'];
    $pre_opts = (isset($prop['options']) && is_array($prop['options']) && count($prop['options']) === 4)
        ? array_values($prop['options'])
        : $oq['options'];
    $pre_correct = isset($prop['correct']) ? (int)$prop['correct'] : (int)$oq['correct'];
    $pre_expl = $prop['explanation'] ?? $oq['explanation'];
    $pre_topic = $prop['topic'] ?? $oq['topic'];
    $pre_subtopic = $prop['subtopic'] ?? $oq['subtopic'];
    $pre_qtype = $prop['question_type'] ?? ($oq['question_type'] ?: 'conceptual');
    $pre_diff = $prop['difficulty'] ?? ($oq['difficulty'] ?: 'medium');
    $pre_lo = $prop['learning_objective'] ?? $oq['learning_objective'];
    $display_filename = $doc['display_filename'] ?? rawurldecode((string)$doc['filename']);
    $api_url = (new moodle_url('/local/studyquestai/teacher_review_api.php'))->out(false);
    ?>

    <!-- Status Strip -->
    <div class="sq-card" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
            <span class="sq-badge" style="<?php echo $badge_for_status($rv['review_status']); ?>">
                <?php echo s($workflow_label((string)$rv['review_status'])); ?>
            </span>
            <span class="sq-badge" style="background:#eef2f7;color:#1f2937;">
                Review #<?php echo (int)$rv['qreview_id']; ?> · Round <?php echo (int)$rv['review_round']; ?>
            </span>
            <?php if (!empty($rv['ai_verdict'])): ?>
                <span class="sq-badge" style="<?php echo $badge_for_status($rv['ai_verdict']); ?>">
                    AI Verdict: <?php echo s(ucfirst((string)$rv['ai_verdict'])); ?>
                </span>
            <?php endif; ?>
            <?php if (!empty($rv['resolution_policy'])): ?>
                <span class="sq-badge" style="background:#f3e8ff;color:#5b21b6;">
                    Policy: <?php echo s(regrading_service::ALL_POLICIES[$rv['resolution_policy']] ?? $rv['resolution_policy']); ?>
                </span>
            <?php endif; ?>
            <?php if ($latest_job): ?>
                <span class="sq-badge" style="background:#f1f5f9;color:#334155;">
                    Job: <?php echo s($workflow_label((string)$latest_job['job_status'])); ?> (<?php echo (int)$latest_job['attempt_count']; ?>/<?php echo (int)$latest_job['max_attempts']; ?>)
                </span>
            <?php endif; ?>
        </div>
        <div style="font-size:13px;color:#475569;">
            Priority: <strong><?php echo number_format((float)$rv['priority_score'], 2); ?></strong> ·
            Challenges: <strong><?php echo (int)$rv['challenge_count']; ?></strong>
            (<?php echo (int)$rv['distinct_student_count']; ?> distinct student(s))
        </div>
    </div>

    <!-- Section 1: Question Identity & Source Metadata -->
    <div class="sq-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px;">
            <h4 style="margin:0;">1. Question Identity &amp; Source Metadata</h4>
            <span class="sq-badge" style="background:#eef2f7;color:#1f2937;">Q#<?php echo (int)$oq['question_id']; ?> · v<?php echo (int)$oq['version_num']; ?></span>
        </div>
        <div class="sq-meta-grid">
            <div class="sq-meta-item">
                <strong>Persistent Question</strong><br>
                Q#<?php echo (int)$oq['question_id']; ?> · Bank Status: <strong><?php echo s(ucfirst((string)$oq['bank_status'])); ?></strong><br>
                Reviewed Version: v<?php echo (int)$oq['version_num']; ?> (qv=<?php echo (int)$oq['qversion_id']; ?>, current=<?php echo (int)$oq['current_versionid']; ?>)
            </div>
            <div class="sq-meta-item">
                <strong>Source Archived PDF</strong><br>
                <span class="sq-code-wrap"><?php echo s($display_filename); ?></span> (doc #<?php echo (int)$doc['document_id']; ?>, v<?php echo (int)$doc['doc_version']; ?>)<br>
                Association: <strong><?php echo s($oq['doc_assoc_status']); ?></strong>
                <?php if (!empty($doc['pluginfile_url'])): ?>
                    · <a href="<?php echo s($doc['pluginfile_url']); ?>" target="_blank" rel="noopener">📄 Open Archived PDF</a>
                <?php endif; ?>
            </div>
            <div class="sq-meta-item">
                <strong>Topic &amp; Classification</strong><br>
                <?php echo s($oq['topic']); ?><?php echo !empty($oq['subtopic']) ? ' → ' . s($oq['subtopic']) : ''; ?><br>
                <small style="color:#475569;"><?php echo s(ucfirst((string)$oq['question_type'])); ?> · <?php echo s(ucfirst((string)$oq['difficulty'])); ?></small>
            </div>
            <div class="sq-meta-item">
                <strong>Grounding &amp; Learning Objective</strong><br>
                Chunk: <?php echo s($oq['chunk_id'] ?? '—'); ?> · Pages: <?php echo s(!empty($oq['pages']) ? implode(', ', $oq['pages']) : '—'); ?><br>
                LO: <?php echo s($oq['learning_objective'] ?: '—'); ?>
            </div>
        </div>
    </div>

    <!-- Section 2: Original Question, Answer Options & Stored Key -->
    <div class="sq-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
            <h4 style="margin:0;">2. Original Question, Answer Options &amp; Stored Answer Key</h4>
            <span class="sq-badge" style="background:#d1fae5;color:#065f46;">Stored Correct Key: <?php echo s($letters[(int)$oq['correct']] ?? (string)$oq['correct']); ?></span>
        </div>
        <div style="font-size:15.5px;font-weight:600;margin-bottom:12px;line-height:1.55;">
            <?php echo s($oq['question']); ?>
        </div>
        <?php foreach ($oq['options'] as $idx => $opttext): ?>
            <div class="sq-opt <?php echo ($idx === (int)$oq['correct']) ? 'is-correct' : ''; ?>">
                <strong><?php echo $letters[$idx] ?? $idx; ?>.</strong> <?php echo s($opttext); ?>
                <?php if ($idx === (int)$oq['correct']): ?>
                    <span class="sq-badge" style="background:#d1fae5;color:#065f46;margin-left:8px;">Stored Correct Answer</span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <div style="margin-top:12px;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:13.5px;line-height:1.5;">
            <strong>Stored Explanation:</strong> <?php echo s($oq['explanation'] ?: '—'); ?>
        </div>
    </div>

    <!-- Section 3: Consolidated Student Challenges -->
    <div class="sq-card">
        <h4 style="margin-top:0;">3. Consolidated Student Challenges (<?php echo count($challenges); ?>)</h4>
        <?php if (empty($challenges)): ?>
            <p class="text-muted">No attached challenges recorded yet.</p>
        <?php else: ?>
            <div class="sq-table-wrap" tabindex="0" role="region" aria-label="Consolidated student challenges">
                <table class="sq-tbl sq-tbl-responsive">
                    <thead>
                        <tr>
                            <th scope="col">Student</th>
                            <th scope="col">Quiz &amp; Slot</th>
                            <th scope="col">Mode</th>
                            <th scope="col">Challenge Reason</th>
                            <th scope="col">Student Answer &amp; Marks</th>
                            <th scope="col">Student Explanation</th>
                            <th scope="col">Submitted</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($challenges as $c): ?>
                            <tr>
                                <td data-label="Student"><?php echo s($c['student_name']); ?><br><small class="text-muted">uid=<?php echo (int)$c['user_id']; ?></small></td>
                                <td data-label="Quiz &amp; Slot"><?php echo s($c['quiz_name']); ?><br><small>Attempt #<?php echo (int)$c['quiz_attempt_id']; ?> · Slot <?php echo (int)$c['slot_number']; ?></small></td>
                                <td data-label="Mode"><span class="sq-badge" style="background:#eef2f7;color:#1e293b;"><?php echo s(ucwords(str_replace('_', ' ', (string)$c['source_mode']))); ?></span><?php if ($c['original_flagged']): ?> <span title="Originally flagged in quiz">⚑</span><?php endif; ?></td>
                                <td data-label="Reason"><strong><?php echo s($c['reason_label']); ?></strong></td>
                                <td data-label="Answer &amp; Marks">
                                    <?php if ($c['was_unanswered']): ?>
                                        <em>Unanswered</em>
                                    <?php else: ?>
                                        Option <?php echo $c['original_canonical_index'] !== null ? ($letters[$c['original_canonical_index']] ?? '?') : '?'; ?>:
                                        <?php echo s(mb_substr((string)$c['original_selected_text'], 0, 100, 'UTF-8')); ?>
                                    <?php endif; ?>
                                    <br><small>Orig mark: <?php echo $c['original_awarded_marks'] !== null ? number_format((float)$c['original_awarded_marks'], 2) : '—'; ?> (<?php echo s($c['original_grading_state'] ?: ''); ?>)
                                    <?php if ($c['revised_awarded_marks'] !== null): ?>
                                        → <strong>Revised: <?php echo number_format((float)$c['revised_awarded_marks'], 2); ?></strong>
                                    <?php endif; ?></small>
                                </td>
                                <td data-label="Explanation"><?php echo s($c['explanation'] ?: '—'); ?></td>
                                <td data-label="Submitted" style="white-space:nowrap;"><?php echo userdate((int)$c['timecreated'], '%d %b %Y %H:%M'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- Section 4 & Section 5 -->
    <div class="sq-grid-2">
        <div class="sq-card">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                <h4 style="margin:0;">4. AI Reevaluation Findings</h4>
                <?php if (!in_array($rv['review_status'], challenge_service::RESOLVED_REVIEW_STATUSES, true)): ?>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                        <form method="post" style="display:inline;">
                            <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                            <input type="hidden" name="op" value="start_ai_review">
                            <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                            <input type="hidden" name="sync_ai" value="1">
                            <input type="hidden" name="force_restart" value="1">
                            <button type="submit" class="btn btn-sm btn-primary">⚡ Run AI Audit (Sync)</button>
                        </form>
                        <form method="post" style="display:inline;">
                            <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                            <input type="hidden" name="op" value="start_ai_review">
                            <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                            <input type="hidden" name="sync_ai" value="0">
                            <input type="hidden" name="force_restart" value="1">
                            <button type="submit" class="btn btn-sm btn-outline-secondary">Queue Async</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($rv['ai_error'])): ?>
                <div class="alert alert-danger" style="margin-top:12px;">
                    <strong>AI Investigation Failed:</strong> <?php echo s($rv['ai_error']); ?>
                </div>
            <?php endif; ?>

            <?php if (empty($rv['ai_verdict']) || $rv['ai_verdict'] === 'failed'): ?>
                <p style="margin-top:12px;color:#475569;">
                    Current workflow status: <strong><?php echo s($workflow_label((string)$rv['review_status'])); ?></strong>.
                    Click "Run AI Audit (Sync)" or "Queue Async" above to generate source-grounded findings (Job ID: <?php echo s($rv['ai_job_id'] ?: '—'); ?>).
                </p>
            <?php else: ?>
                <div class="sq-table-wrap" style="margin-top:12px;" tabindex="0" role="region" aria-label="AI reevaluation findings">
                    <table class="sq-tbl">
                        <tr><th scope="row" style="width:170px;">AI Verdict</th><td><span class="sq-badge" style="<?php echo $badge_for_status($rv['ai_verdict']); ?>"><?php echo s(ucfirst((string)$rv['ai_verdict'])); ?></span></td></tr>
                        <tr><th scope="row">Defect Categories</th><td><?php
                            $dcats = array_map(static fn($dc) => ucwords(str_replace('_', ' ', (string)$dc)), (array)($rv['ai_defect_categories'] ?? []));
                            echo s(!empty($dcats) ? implode(', ', $dcats) : 'None');
                        ?></td></tr>
                        <tr><th scope="row">Blind-Solved Key(s)</th><td><?php
                            $sidx = array_map(static fn($x) => ($letters[$x] ?? $x) . ' — ' . mb_substr((string)($oq['options'][(int)$x] ?? ''), 0, 80, 'UTF-8'), $rv['ai_solved_indices'] ?? []);
                            echo s(!empty($sidx) ? implode(' | ', $sidx) : 'None defensible');
                        ?></td></tr>
                        <tr><th scope="row">Original Key Check</th><td><?php echo s($rv['ai_original_key_assessment'] ?: '—'); ?></td></tr>
                        <tr><th scope="row">Source Grounding</th><td><?php echo s(ucwords(str_replace('_', ' ', (string)($rv['ai_grounding_assessment'] ?: '—')))); ?></td></tr>
                        <tr><th scope="row">Academic Justification</th><td><?php echo s($rv['ai_justification'] ?: '—'); ?></td></tr>
                        <tr><th scope="row">Proposed Resolution</th><td><strong><?php echo s(ucwords(str_replace('_', ' ', (string)($rv['ai_proposed_resolution'] ?: '—')))); ?></strong> (Regrading compatible: <?php echo $rv['ai_regrading_compatible'] === true ? 'Yes' : ($rv['ai_regrading_compatible'] === false ? 'No' : '—'); ?>)</td></tr>
                        <tr><th scope="row">Confidence &amp; Provider</th><td><?php echo s($rv['ai_confidence_note'] ?: '—'); ?><br><small class="text-muted">Provider: <?php echo s($rv['ai_provider'] ?: '—'); ?> · Model: <?php echo s($rv['ai_model'] ?: '—'); ?></small></td></tr>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="sq-card">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                <h4 style="margin:0;">5. Verified Archived PDF Excerpts</h4>
                <?php if (!empty($doc['pluginfile_url'])): ?>
                    <a class="btn btn-xs btn-outline-secondary" href="<?php echo s($doc['pluginfile_url']); ?>" target="_blank" rel="noopener">📄 Inspect Archived PDF</a>
                <?php endif; ?>
            </div>
            <?php if (empty($rv['ai_source_excerpts'])): ?>
                <p class="text-muted" style="margin-top:12px;">No verified source excerpts recorded yet.</p>
            <?php else: ?>
                <div style="margin-top:12px;">
                <?php foreach ($rv['ai_source_excerpts'] as $ex): ?>
                    <div style="border-left:4px solid #3b82f6;background:#f8fafc;padding:10px 12px;margin-bottom:10px;border-radius:4px;">
                        <div style="font-size:12px;font-weight:700;color:#1e40af;">Page <?php echo (int)($ex['page'] ?? 0); ?></div>
                        <blockquote style="margin:4px 0 0;font-size:13px;color:#1f2937;line-height:1.45;">“<?php echo s($ex['excerpt'] ?? ($ex['quote'] ?? '')); ?>”</blockquote>
                    </div>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Section 6: Proposed Correction or Replacement -->
    <div class="sq-card">
        <h4 style="margin-top:0;">6. Proposed Correction or Replacement</h4>
        <?php if (empty($prop)): ?>
            <p class="text-muted" style="margin-bottom:0;">No replacement or rewritten question payload was proposed (question was judged valid, uncertain, or awaiting audit). Expand Section 9 below if manual edits are needed.</p>
        <?php else: ?>
            <?php if ($guidance['scenario'] === 'F'): ?>
                <div class="sq-diff-grid">
                    <div class="sq-diff-box">
                        <div style="font-size:12px;font-weight:700;color:#64748b;margin-bottom:6px;">ORIGINAL METADATA &amp; EXPLANATION</div>
                        <div><strong>Topic:</strong> <?php echo s($oq['topic']); ?> → <?php echo s($oq['subtopic']); ?></div>
                        <div><strong>Explanation:</strong> <?php echo s($oq['explanation'] ?: '—'); ?></div>
                    </div>
                    <div class="sq-diff-box" style="background:#f0fdf4;border-color:#86efac;">
                        <div style="font-size:12px;font-weight:700;color:#166534;margin-bottom:6px;">PROPOSED CORRECTION</div>
                        <div><strong>Topic:</strong> <?php echo s($prop['topic'] ?? $oq['topic']); ?> → <?php echo s($prop['subtopic'] ?? $oq['subtopic']); ?></div>
                        <div><strong>Explanation:</strong> <?php echo s($prop['explanation'] ?? $oq['explanation']); ?></div>
                    </div>
                </div>
            <?php else: ?>
                <div style="padding:14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
                    <p style="margin-top:0;"><strong>Proposed Stem:</strong> <?php echo s($prop['question'] ?? ''); ?></p>
                    <ol type="A" style="margin-bottom:8px;">
                        <?php foreach ((array)($prop['options'] ?? []) as $oi => $otext): ?>
                            <li style="<?php echo ((int)($prop['correct'] ?? -1) === $oi) ? 'font-weight:700;color:#065f46;' : ''; ?>">
                                <?php echo s($otext); ?> <?php echo ((int)($prop['correct'] ?? -1) === $oi) ? '✓' : ''; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <p style="margin:4px 0;"><strong>Proposed Explanation:</strong> <?php echo s($prop['explanation'] ?? ''); ?></p>
                    <?php if (!empty($valres)): ?>
                        <div style="margin-top:8px;font-size:12.5px;color:#374151;">
                            <strong>Validation &amp; Deduplication:</strong>
                            Validated=<?php echo !empty($valres['validated']) ? '✅ Yes' : '⚠️ Review Needed'; ?> ·
                            Rules Passed=<?php echo !empty($valres['rule_passed']) ? 'Yes' : 'No'; ?> ·
                            Bank Duplicate=<?php echo !empty($valres['is_duplicate_in_bank']) ? 'Yes (' . s($valres['duplicate_details'] ?? '') . ')' : 'No'; ?>
                            <?php if (!empty($valres['rule_issues'])): ?>
                                <br><span style="color:#b91c1c;">Rule issues: <?php echo s(implode('; ', $valres['rule_issues'])); ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- Section 7: Historical Grading Impact -->
    <div class="sq-card">
        <h4 style="margin-top:0;">7. Affected Students, Quizzes &amp; Historical Regrade Impact Preview</h4>
        <?php if (!empty($impact) && ($impact['status'] ?? '') === 'ok'): ?>
            <div class="sq-kpi-grid" id="sq-impact-kpis">
                <div class="sq-kpi"><div class="num"><?php echo (int)$impact['affected_students_count']; ?></div><div class="lbl">Affected Students</div></div>
                <div class="sq-kpi"><div class="num"><?php echo (int)$impact['finished_attempts_count']; ?></div><div class="lbl">Finished Attempts</div></div>
                <div class="sq-kpi"><div class="num"><?php echo (int)$impact['active_attempts_count']; ?></div><div class="lbl">Active (In-Progress) Attempts</div></div>
                <div class="sq-kpi"><div class="num"><?php echo (int)$impact['unattempted_quizzes_count']; ?></div><div class="lbl">Unattempted 0-Attempt Quizzes</div></div>
            </div>

            <?php if ((int)$impact['active_attempts_count'] > 0): ?>
                <div class="alert alert-warning">
                    ⚠️ <strong><?php echo (int)$impact['active_attempts_count']; ?> active attempt(s)</strong> currently in progress will NOT be disrupted mid-attempt; any approved regrade will defer automatically until submission.
                </div>
            <?php endif; ?>

            <div class="sq-table-wrap" tabindex="0" role="region" aria-label="Historical regrade impact preview">
                <table class="sq-tbl sq-tbl-responsive" id="sq-impact-table">
                    <thead>
                        <tr>
                            <th scope="col">Resolution Policy</th>
                            <th scope="col">Compatible?</th>
                            <th scope="col">Increases</th>
                            <th scope="col">Decreases</th>
                            <th scope="col">Unchanged</th>
                            <th scope="col">Unanswered</th>
                            <th scope="col">Evidence Effect</th>
                            <th scope="col">Consequence</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($impact['policy_simulations'] as $pkey => $sim): ?>
                            <tr data-policy="<?php echo s($pkey); ?>">
                                <td data-label="Policy"><strong><?php echo s(regrading_service::ALL_POLICIES[$pkey] ?? $pkey); ?></strong><br><small class="sq-code-wrap"><code><?php echo s($pkey); ?></code></small></td>
                                <td data-label="Compatible" class="sq-sim-compat"><?php echo $sim['compatible'] ? '<span style="color:#065f46;font-weight:700;">Yes</span>' : '<span style="color:#b91c1c;">No</span><br><small>' . s($sim['incompatibility_reason']) . '</small>'; ?></td>
                                <td data-label="Increases" class="sq-sim-inc"><?php echo (int)$sim['score_increases_count']; ?></td>
                                <td data-label="Decreases" class="sq-sim-dec"><?php echo (int)$sim['score_decreases_count']; ?></td>
                                <td data-label="Unchanged" class="sq-sim-unc"><?php echo (int)$sim['score_unchanged_count']; ?></td>
                                <td data-label="Unanswered" class="sq-sim-una"><?php echo (int)$sim['unanswered_unchanged_count']; ?></td>
                                <td data-label="Evidence Effect" class="sq-sim-ev">Eligible: <?php echo (int)$sim['evidence_eligible_count']; ?><br>Excluded: <?php echo (int)$sim['evidence_excluded_count']; ?></td>
                                <td data-label="Consequence" class="sq-sim-note"><small><?php echo s($sim['consequence_note']); ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php
    $no_grade_sim = $impact['policy_simulations'][regrading_service::POLICY_NO_GRADE_CHANGE] ?? [];
    $key_fix_sim  = $impact['policy_simulations'][regrading_service::POLICY_REGRADE_CORRECTED_KEY] ?? [];
    $solved_idx_first = !empty($rv['ai_solved_indices']) ? (int)$rv['ai_solved_indices'][0] : $pre_correct;
    $orig_key_idx = (int)$oq['correct'];
    ?>

    <!-- Section 8: Verdict-Specific Teacher Decision -->
    <div class="sq-card">
        <h4 style="margin-top:0;">8. Teacher Decision</h4>
        <?php if (!$can_manage_bank): ?>
            <div class="alert alert-info">You have read-only review access; modifying question versions or regrading requires <code>local/studyquestai:managequestionbank</code>.</div>
        <?php else: ?>
            <div class="sq-rec-box" style="background:<?php echo $guidance['badge_bg']; ?>22;border-color:<?php echo $guidance['badge_fg']; ?>55;">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                    <strong style="color:<?php echo $guidance['badge_fg']; ?>;"><?php echo s($guidance['headline']); ?></strong>
                    <span class="sq-badge" style="background:<?php echo $guidance['badge_bg']; ?>;color:<?php echo $guidance['badge_fg']; ?>;">
                        <?php echo s(question_correction_service::ALL_DECISIONS[$guidance['decision']] ?? $guidance['decision']); ?>
                    </span>
                </div>
                <p style="margin:6px 0 0;font-size:13.5px;color:#334155;"><?php echo s($guidance['summary']); ?></p>
                <div id="sq-live-impact-pill" style="margin-top:8px;font-size:12.5px;color:#1e3a8a;background:#eff6ff;padding:6px 10px;border-radius:6px;">
                    Live Impact Summary: <?php echo (int)($impact['finished_attempts_count'] ?? 0); ?> finished attempt(s) inspected.
                </div>
            </div>

            <?php if ($guidance['scenario'] === 'A'): ?>
                <!-- Scenario A: Valid question -> Dedicated simple confirmation form (no irrelevant fields!) -->
                <div class="sq-meta-grid" style="margin-bottom:12px;">
                    <div class="sq-meta-item"><strong>AI Verdict</strong><br>Valid</div>
                    <div class="sq-meta-item"><strong>Verified Evidence Excerpts</strong><br><?php echo count((array)($rv['ai_source_excerpts'] ?? [])); ?> excerpt(s)</div>
                    <div class="sq-meta-item"><strong>Expected Grade Changes</strong><br>None (original grades preserved)</div>
                    <div class="sq-meta-item"><strong>Expected Evidence Restoration</strong><br><?php echo (int)($no_grade_sim['evidence_eligible_count'] ?? 0); ?> eligible response(s)</div>
                </div>
                <form method="post" id="sq-primary-valid-form">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="apply_decision">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                    <input type="hidden" name="decision" value="<?php echo s(question_correction_service::DECISION_CONFIRM_VALID); ?>">
                    <input type="hidden" name="resolution_policy" value="<?php echo s(regrading_service::POLICY_NO_GRADE_CHANGE); ?>">
                    <div style="margin-bottom:10px;">
                        <label for="sq-primary-rationale-a" style="font-weight:600;display:block;margin-bottom:4px;">Optional Confirmation Note</label>
                        <textarea id="sq-primary-rationale-a" name="rationale" rows="2" class="form-control" placeholder="Optional confirmation note (archived PDF supports the original answer key)..."><?php echo s($rv['teacher_rationale'] ?? ''); ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-success">✔ Confirm Original Question Valid</button>
                </form>

            <?php elseif ($guidance['scenario'] === 'B'): ?>
                <!-- Scenario B: Incorrect answer key -> Canonical key comparison + grading consequences confirmation -->
                <div class="sq-diff-grid" style="margin-bottom:12px;">
                    <div class="sq-diff-box" style="background:#fef2f2;border-color:#fca5a5;">
                        <div style="font-size:12px;font-weight:700;color:#991b1b;">ORIGINAL STORED CORRECT KEY</div>
                        <div style="margin-top:4px;"><strong>Option <?php echo s($letters[$orig_key_idx] ?? (string)$orig_key_idx); ?>:</strong> <?php echo s($oq['options'][$orig_key_idx] ?? ''); ?></div>
                    </div>
                    <div class="sq-diff-box" style="background:#f0fdf4;border-color:#86efac;">
                        <div style="font-size:12px;font-weight:700;color:#166534;">INDEPENDENTLY DETERMINED KEY (CANONICAL)</div>
                        <div style="margin-top:4px;"><strong>Option <?php echo s($letters[$solved_idx_first] ?? (string)$solved_idx_first); ?>:</strong> <?php echo s($oq['options'][$solved_idx_first] ?? ''); ?></div>
                    </div>
                </div>
                <div style="padding:10px 12px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;margin-bottom:12px;font-size:13px;">
                    <strong>Historical Regrading Impact:</strong>
                    Compatible: <strong><?php echo !empty($key_fix_sim['compatible']) ? 'Yes' : 'No'; ?></strong> ·
                    Score increases: <strong>+<?php echo (int)($key_fix_sim['score_increases_count'] ?? 0); ?></strong> ·
                    Score decreases: <strong>-<?php echo (int)($key_fix_sim['score_decreases_count'] ?? 0); ?></strong> ·
                    Unchanged: <strong><?php echo (int)($key_fix_sim['score_unchanged_count'] ?? 0); ?></strong>
                </div>
                <form method="post" id="sq-primary-keyfix-form">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="apply_decision">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                    <input type="hidden" name="decision" value="<?php echo s(question_correction_service::DECISION_APPROVE_KEY_FIX); ?>">
                    <input type="hidden" name="resolution_policy" value="<?php echo s(regrading_service::POLICY_REGRADE_CORRECTED_KEY); ?>">
                    <input type="hidden" name="include_edited_question" value="1">
                    <input type="hidden" name="edit_question" value="<?php echo s($oq['question']); ?>">
                    <?php for ($j = 0; $j < 4; $j++): ?>
                        <input type="hidden" name="edit_opt_<?php echo $j; ?>" value="<?php echo s($oq['options'][$j] ?? ''); ?>">
                    <?php endfor; ?>
                    <input type="hidden" name="edit_correct" value="<?php echo (int)$solved_idx_first; ?>">
                    <input type="hidden" name="edit_explanation" value="<?php echo s($pre_expl); ?>">
                    <input type="hidden" name="edit_topic" value="<?php echo s($oq['topic']); ?>">
                    <input type="hidden" name="edit_subtopic" value="<?php echo s($oq['subtopic']); ?>">
                    <input type="hidden" name="edit_question_type" value="<?php echo s($oq['question_type'] ?: 'conceptual'); ?>">
                    <input type="hidden" name="edit_difficulty" value="<?php echo s($oq['difficulty'] ?: 'medium'); ?>">
                    <input type="hidden" name="edit_learning_objective" value="<?php echo s($oq['learning_objective']); ?>">
                    <div style="margin-bottom:10px;">
                        <label for="sq-primary-rationale-b" style="font-weight:600;display:block;margin-bottom:4px;">Teacher Rationale (Optional)</label>
                        <textarea id="sq-primary-rationale-b" name="rationale" rows="2" class="form-control" placeholder="Confirm corrected canonical key and grading adjustments..."><?php echo s($rv['teacher_rationale'] ?? ''); ?></textarea>
                    </div>
                    <label style="display:flex;align-items:center;gap:8px;margin-bottom:10px;font-size:13px;">
                        <input type="checkbox" required> I confirm publishing Question Version v<?php echo (int)$oq['version_num'] + 1; ?> with canonical Option <?php echo s($letters[$solved_idx_first] ?? (string)$solved_idx_first); ?> and regrading affected attempts.
                    </label>
                    <button type="submit" class="btn btn-success">✔ Approve Key Correction &amp; Regrade Attempts</button>
                </form>

            <?php elseif ($guidance['scenario'] === 'C'): ?>
                <!-- Scenario C: Ambiguous / Multiple valid -> Do NOT silently pre-select one consequential grading policy -->
                <form method="post" id="sq-primary-multi-form">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="apply_decision">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                    <input type="hidden" name="decision" value="<?php echo s(question_correction_service::DECISION_APPROVE_CORRECTED); ?>">
                    <input type="hidden" name="include_edited_question" value="1">
                    <input type="hidden" name="edit_question" value="<?php echo s($pre_stem); ?>">
                    <?php for ($j = 0; $j < 4; $j++): ?>
                        <input type="hidden" name="edit_opt_<?php echo $j; ?>" value="<?php echo s($pre_opts[$j] ?? ''); ?>">
                    <?php endfor; ?>
                    <input type="hidden" name="edit_correct" value="<?php echo (int)$pre_correct; ?>">
                    <input type="hidden" name="edit_explanation" value="<?php echo s($pre_expl); ?>">
                    <input type="hidden" name="edit_topic" value="<?php echo s($pre_topic); ?>">
                    <input type="hidden" name="edit_subtopic" value="<?php echo s($pre_subtopic); ?>">
                    <input type="hidden" name="edit_question_type" value="<?php echo s($pre_qtype); ?>">
                    <input type="hidden" name="edit_difficulty" value="<?php echo s($pre_diff); ?>">
                    <input type="hidden" name="edit_learning_objective" value="<?php echo s($pre_lo); ?>">

                    <div style="margin-bottom:12px;padding:10px 12px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;">
                        <div style="font-weight:600;margin-bottom:6px;">Academically Defensible Original Options:</div>
                        <?php foreach ($letters as $li => $let): ?>
                            <label style="display:block;margin-bottom:4px;font-size:13px;">
                                <input type="checkbox" name="accepted_answer_indices[]" value="<?php echo $li; ?>"
                                    <?php echo in_array($li, $rv['ai_solved_indices'] ?? [], true) ? 'checked' : ''; ?>>
                                <strong>Option <?php echo $let; ?>:</strong> <?php echo s($oq['options'][$li] ?? ''); ?>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <div style="margin-bottom:12px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
                        <div style="font-weight:600;margin-bottom:6px;">Select Historical Grading Policy (Required — Choose Explicitly): *</div>
                        <?php foreach ($guidance['alt_policies'] as $cpk):
                            $csim = $impact['policy_simulations'][$cpk] ?? null;
                        ?>
                            <label style="display:block;margin-bottom:6px;font-size:13px;">
                                <input type="radio" name="resolution_policy" value="<?php echo s($cpk); ?>" required>
                                <strong><?php echo s(regrading_service::ALL_POLICIES[$cpk] ?? $cpk); ?></strong>
                                <?php if ($csim): ?>
                                    <span style="color:#64748b;">(<?php echo '+' . (int)$csim['score_increases_count'] . ' increases, ' . (int)$csim['evidence_eligible_count'] . ' eligible'; ?>)</span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <div style="margin-bottom:10px;">
                        <label for="sq-primary-rationale-c" style="font-weight:600;display:block;margin-bottom:4px;">Instructor Rationale (Optional)</label>
                        <textarea id="sq-primary-rationale-c" name="rationale" rows="2" class="form-control" placeholder="Note academic reasoning for accepting multiple options or clarifying future wording..."><?php echo s($rv['teacher_rationale'] ?? ''); ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-success">✔ Approve Clarified Question &amp; Selected Grading Policy</button>
                </form>

            <?php elseif ($guidance['scenario'] === 'D'): ?>
                <!-- Scenario D: Unsupported / Defective -> Keep replacement/quarantine separate from historical grading -->
                <div class="alert alert-info" style="font-size:13px;">
                    Future question bank action (replacing or quarantining this item) never retroactively substitutes newly generated wording into completed student attempts.
                </div>
                <form method="post" id="sq-primary-defective-form">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="apply_decision">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                    <?php if (!empty($prop)): ?>
                        <input type="hidden" name="include_edited_question" value="1">
                        <input type="hidden" name="edit_question" value="<?php echo s($pre_stem); ?>">
                        <?php for ($j = 0; $j < 4; $j++): ?>
                            <input type="hidden" name="edit_opt_<?php echo $j; ?>" value="<?php echo s($pre_opts[$j] ?? ''); ?>">
                        <?php endfor; ?>
                        <input type="hidden" name="edit_correct" value="<?php echo (int)$pre_correct; ?>">
                        <input type="hidden" name="edit_explanation" value="<?php echo s($pre_expl); ?>">
                        <input type="hidden" name="edit_topic" value="<?php echo s($pre_topic); ?>">
                        <input type="hidden" name="edit_subtopic" value="<?php echo s($pre_subtopic); ?>">
                        <input type="hidden" name="edit_question_type" value="<?php echo s($pre_qtype); ?>">
                        <input type="hidden" name="edit_difficulty" value="<?php echo s($pre_diff); ?>">
                        <input type="hidden" name="edit_learning_objective" value="<?php echo s($pre_lo); ?>">
                    <?php endif; ?>

                    <div class="sq-diff-grid" style="margin-bottom:12px;">
                        <div class="sq-diff-box">
                            <label for="sq-d-future-action" style="font-weight:600;display:block;margin-bottom:4px;">Future Question Bank Action *</label>
                            <select id="sq-d-future-action" name="decision" class="form-control form-control-sm" required>
                                <?php if (!empty($prop)): ?>
                                    <option value="<?php echo s(question_correction_service::DECISION_APPROVE_REPLACEMENT); ?>" selected>Approve Proposed Replacement &amp; Quarantine Old</option>
                                <?php endif; ?>
                                <option value="<?php echo s(question_correction_service::DECISION_QUARANTINE_GLOBAL); ?>" <?php echo empty($prop) ? 'selected' : ''; ?>>Quarantine Question Globally Across Course</option>
                                <option value="<?php echo s(question_correction_service::DECISION_QUARANTINE_DOCUMENT); ?>">Quarantine Question for This Document Only</option>
                            </select>
                        </div>
                        <div class="sq-diff-box">
                            <label for="sq-d-hist-policy" style="font-weight:600;display:block;margin-bottom:4px;">Historical Attempt Resolution *</label>
                            <select id="sq-d-hist-policy" name="resolution_policy" class="form-control form-control-sm" required>
                                <option value="">-- Choose historical grading resolution --</option>
                                <?php foreach ($guidance['alt_policies'] as $dpk): ?>
                                    <option value="<?php echo s($dpk); ?>"><?php echo s(regrading_service::ALL_POLICIES[$dpk] ?? $dpk); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div style="margin-bottom:10px;">
                        <label for="sq-primary-rationale-d" style="font-weight:600;display:block;margin-bottom:4px;">Instructor Rationale *</label>
                        <textarea id="sq-primary-rationale-d" name="rationale" rows="2" class="form-control" required placeholder="Document why the question is unsupported/defective and the chosen historical grading policy..."><?php echo s($rv['teacher_rationale'] ?? ''); ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-danger">✔ Apply Bank Action &amp; Historical Resolution</button>
                </form>

            <?php elseif ($guidance['scenario'] === 'F'): ?>
                <!-- Scenario E/F: Metadata / explanation only (no grade change) -->
                <form method="post" id="sq-primary-meta-form">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="apply_decision">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                    <input type="hidden" name="decision" value="<?php echo s(question_correction_service::DECISION_APPROVE_METADATA); ?>">
                    <input type="hidden" name="resolution_policy" value="<?php echo s(regrading_service::POLICY_METADATA_ONLY); ?>">
                    <input type="hidden" name="include_edited_question" value="1">
                    <input type="hidden" name="edit_question" value="<?php echo s($oq['question']); ?>">
                    <?php for ($j = 0; $j < 4; $j++): ?>
                        <input type="hidden" name="edit_opt_<?php echo $j; ?>" value="<?php echo s($oq['options'][$j] ?? ''); ?>">
                    <?php endfor; ?>
                    <input type="hidden" name="edit_correct" value="<?php echo (int)$oq['correct']; ?>">
                    <input type="hidden" name="edit_explanation" value="<?php echo s($pre_expl); ?>">
                    <input type="hidden" name="edit_topic" value="<?php echo s($pre_topic); ?>">
                    <input type="hidden" name="edit_subtopic" value="<?php echo s($pre_subtopic); ?>">
                    <input type="hidden" name="edit_question_type" value="<?php echo s($pre_qtype); ?>">
                    <input type="hidden" name="edit_difficulty" value="<?php echo s($pre_diff); ?>">
                    <input type="hidden" name="edit_learning_objective" value="<?php echo s($pre_lo); ?>">
                    <div style="margin-bottom:10px;">
                        <label for="sq-primary-rationale-f" style="font-weight:600;display:block;margin-bottom:4px;">Teacher Note (Optional)</label>
                        <textarea id="sq-primary-rationale-f" name="rationale" rows="2" class="form-control" placeholder="Approve explanation/metadata correction without altering historical grades..."><?php echo s($rv['teacher_rationale'] ?? ''); ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary">✔ Approve Explanation / Metadata Update (No Grade Change)</button>
                </form>

            <?php elseif ($guidance['scenario'] === 'E'): ?>
                <!-- Scenario E: Structural wording defect -->
                <form method="post" id="sq-primary-struct-form">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="apply_decision">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                    <input type="hidden" name="decision" value="<?php echo s($guidance['decision']); ?>">
                    <?php if (!empty($prop)): ?>
                        <input type="hidden" name="include_edited_question" value="1">
                        <input type="hidden" name="edit_question" value="<?php echo s($pre_stem); ?>">
                        <?php for ($j = 0; $j < 4; $j++): ?>
                            <input type="hidden" name="edit_opt_<?php echo $j; ?>" value="<?php echo s($pre_opts[$j] ?? ''); ?>">
                        <?php endfor; ?>
                        <input type="hidden" name="edit_correct" value="<?php echo (int)$pre_correct; ?>">
                        <input type="hidden" name="edit_explanation" value="<?php echo s($pre_expl); ?>">
                        <input type="hidden" name="edit_topic" value="<?php echo s($pre_topic); ?>">
                        <input type="hidden" name="edit_subtopic" value="<?php echo s($pre_subtopic); ?>">
                        <input type="hidden" name="edit_question_type" value="<?php echo s($pre_qtype); ?>">
                        <input type="hidden" name="edit_difficulty" value="<?php echo s($pre_diff); ?>">
                        <input type="hidden" name="edit_learning_objective" value="<?php echo s($pre_lo); ?>">
                    <?php endif; ?>
                    <div style="margin-bottom:10px;">
                        <label for="sq-e-hist-policy" style="font-weight:600;display:block;margin-bottom:4px;">Select Fair Historical Grading Resolution *</label>
                        <select id="sq-e-hist-policy" name="resolution_policy" class="form-control form-control-sm" required>
                            <option value="">-- Choose historical grading policy --</option>
                            <?php foreach ($guidance['alt_policies'] as $epk): ?>
                                <option value="<?php echo s($epk); ?>"><?php echo s(regrading_service::ALL_POLICIES[$epk] ?? $epk); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="margin-bottom:10px;">
                        <label for="sq-primary-rationale-e" style="font-weight:600;display:block;margin-bottom:4px;">Instructor Rationale *</label>
                        <textarea id="sq-primary-rationale-e" name="rationale" rows="2" class="form-control" required placeholder="Document structural revision & historical resolution..."><?php echo s($rv['teacher_rationale'] ?? ''); ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-success">✔ Approve Structural Revision &amp; Resolution</button>
                </form>

            <?php else: ?>
                <!-- Scenario G: Uncertain / Failed / Pending -> Re-investigate, Inspect PDF, Defer, or open Section 9 manual override -->
                <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;">
                    <form method="post" style="display:inline;">
                        <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                        <input type="hidden" name="op" value="start_ai_review">
                        <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                        <input type="hidden" name="sync_ai" value="1">
                        <input type="hidden" name="force_restart" value="1">
                        <button type="submit" class="btn btn-sm btn-primary">↻ Request Another Investigation (Sync)</button>
                    </form>
                    <form method="post" style="display:inline;">
                        <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                        <input type="hidden" name="op" value="start_ai_review">
                        <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                        <input type="hidden" name="sync_ai" value="0">
                        <input type="hidden" name="force_restart" value="1">
                        <button type="submit" class="btn btn-sm btn-outline-primary">Queue Re-Investigation (Async)</button>
                    </form>
                    <?php if (!empty($doc['pluginfile_url'])): ?>
                        <a class="btn btn-sm btn-outline-secondary" href="<?php echo s($doc['pluginfile_url']); ?>" target="_blank" rel="noopener">📄 Inspect Archived PDF</a>
                    <?php endif; ?>
                </div>
                <form method="post" id="sq-primary-defer-form">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="apply_decision">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                    <input type="hidden" name="decision" value="<?php echo s(question_correction_service::DECISION_DEFER); ?>">
                    <input type="hidden" name="resolution_policy" value="<?php echo s(regrading_service::POLICY_NO_GRADE_CHANGE); ?>">
                    <div style="margin-bottom:10px;">
                        <label for="sq-primary-rationale-g" style="font-weight:600;display:block;margin-bottom:4px;">Deferral Rationale *</label>
                        <textarea id="sq-primary-rationale-g" name="rationale" rows="2" class="form-control" required placeholder="Explain why the decision is deferred or open Section 9 below for an explicit manual override..."><?php echo s($rv['teacher_rationale'] ?? ''); ?></textarea>
                    </div>
                    <button type="submit" class="btn btn-secondary btn-sm">⏸ Defer Decision</button>
                </form>
            <?php endif; ?>

            <?php if (!empty($rv['resolution_policy'])): ?>
                <form method="post" style="margin-top:12px;">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="rerun_regrade">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                    <button type="submit" class="btn btn-sm btn-outline-primary">↻ Re-check / Reconcile Deferred Regrades</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- Section 9: Advanced Options & Manual Override (Collapsed by default, isolated form!) -->
    <?php if ($can_manage_bank): ?>
        <div class="sq-card">
            <h4 style="margin-top:0;">9. Advanced Options &amp; Manual Override</h4>
            <details class="sq-details" id="sq-advanced-options">
                <summary>⚙️ Open Manual Decision, Regrading Policy Override &amp; Question Editor</summary>
                <form method="post" id="sq-decision-form" style="margin-top:14px;">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="apply_decision">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">

                    <div class="sq-diff-grid" style="margin-bottom:12px;">
                        <div>
                            <label for="sq-decision-select" style="font-weight:600;display:block;margin-bottom:4px;">Manual Decision *</label>
                            <select name="decision" id="sq-decision-select" class="form-control" required>
                                <?php foreach (question_correction_service::ALL_DECISIONS as $dkey => $dlbl): ?>
                                    <?php if ($dkey === question_correction_service::DECISION_REINVESTIGATE) continue; ?>
                                    <option value="<?php echo s($dkey); ?>" <?php echo ($guidance['decision'] === $dkey) ? 'selected' : ''; ?>>
                                        <?php echo s($dlbl); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="sq-policy-select" style="font-weight:600;display:block;margin-bottom:4px;">Historical Regrading &amp; Evidence Policy</label>
                            <select name="resolution_policy" id="sq-policy-select" class="form-control sq-preview-trigger">
                                <option value="">-- Recommended default for chosen decision --</option>
                                <?php foreach (regrading_service::ALL_POLICIES as $pk => $pl): ?>
                                    <option value="<?php echo s($pk); ?>"><?php echo s("{$pl} ({$pk})"); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div id="sq-multi-indices-panel" style="margin-bottom:12px;padding:10px;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;">
                        <span style="font-weight:600;display:block;margin-bottom:4px;">Accepted Answer Indices (for <code>accept_multiple_answers</code>):</span>
                        <?php foreach ($letters as $li => $let): ?>
                            <label style="margin-right:14px;">
                                <input type="checkbox" class="sq-preview-trigger sq-acc-idx" name="accepted_answer_indices[]" value="<?php echo $li; ?>"
                                    <?php echo in_array($li, $rv['ai_solved_indices'] ?? [], true) ? 'checked' : ''; ?>>
                                Option <?php echo $let; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <div style="display:flex;gap:14px;flex-wrap:wrap;margin-bottom:12px;">
                        <div style="flex:1 1 200px;">
                            <label for="sq-adv-qscope" style="font-weight:600;display:block;margin-bottom:4px;">Quarantine Scope</label>
                            <select id="sq-adv-qscope" name="quarantine_scope" class="form-control form-control-sm">
                                <option value="global">Global across course</option>
                                <option value="document">This document association only</option>
                            </select>
                        </div>
                        <div style="flex:1 1 200px;">
                            <label for="sq-adv-reject" style="font-weight:600;display:block;margin-bottom:4px;">If Rejecting Proposal</label>
                            <select id="sq-adv-reject" name="rejection_outcome" class="form-control form-control-sm">
                                <option value="valid">Keep question active (valid)</option>
                                <option value="quarantine">Quarantine &amp; exclude evidence</option>
                            </select>
                        </div>
                    </div>

                    <div style="margin-bottom:12px;">
                        <label for="sq-adv-rationale" style="font-weight:600;display:block;margin-bottom:4px;">
                            Instructor Rationale <small class="text-muted">(Required for quarantine, retire, reject, defer, or overriding AI)</small>
                        </label>
                        <textarea id="sq-adv-rationale" name="rationale" rows="3" class="form-control" placeholder="Record academic reasoning grounded in the archived source PDF..."><?php echo s($rv['teacher_rationale'] ?? ''); ?></textarea>
                    </div>

                    <div style="background:#fff;padding:12px;border:1px solid #e5e7eb;border-radius:6px;margin-bottom:12px;">
                        <label style="font-weight:700;display:block;margin-bottom:8px;">
                            <input type="checkbox" id="sq-include-edited" name="include_edited_question" value="1">
                            Apply Question / Metadata / Key Edits Below
                        </label>

                        <label for="sq-edit-question" style="font-size:12px;font-weight:600;">Question Stem</label>
                        <textarea name="edit_question" id="sq-edit-question" rows="2" class="form-control sq-preview-trigger" style="margin-bottom:6px;"><?php echo s($pre_stem); ?></textarea>

                        <?php for ($j = 0; $j < 4; $j++): ?>
                            <label for="sq-edit-opt-<?php echo $j; ?>" style="font-size:12px;font-weight:600;">Option <?php echo $letters[$j]; ?></label>
                            <input type="text" id="sq-edit-opt-<?php echo $j; ?>" name="edit_opt_<?php echo $j; ?>" class="form-control form-control-sm sq-edit-opt sq-preview-trigger" style="margin-bottom:4px;" value="<?php echo s($pre_opts[$j] ?? ''); ?>">
                        <?php endfor; ?>

                        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;">
                            <div style="flex:1 1 130px;">
                                <label for="sq-edit-correct" style="font-size:12px;font-weight:600;">Correct Index</label>
                                <select name="edit_correct" id="sq-edit-correct" class="form-control form-control-sm sq-preview-trigger">
                                    <?php foreach ($letters as $li => $let): ?>
                                        <option value="<?php echo $li; ?>" <?php echo ($pre_correct === $li) ? 'selected' : ''; ?>><?php echo $let . " ({$li})"; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div style="flex:1 1 130px;">
                                <label for="sq-edit-qtype" style="font-size:12px;font-weight:600;">Question Type</label>
                                <input type="text" id="sq-edit-qtype" name="edit_question_type" class="form-control form-control-sm" value="<?php echo s($pre_qtype); ?>">
                            </div>
                            <div style="flex:1 1 130px;">
                                <label for="sq-edit-diff" style="font-size:12px;font-weight:600;">Difficulty</label>
                                <input type="text" id="sq-edit-diff" name="edit_difficulty" class="form-control form-control-sm" value="<?php echo s($pre_diff); ?>">
                            </div>
                        </div>

                        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;">
                            <div style="flex:1 1 180px;">
                                <label for="sq-edit-topic" style="font-size:12px;font-weight:600;">Topic</label>
                                <input type="text" id="sq-edit-topic" name="edit_topic" class="form-control form-control-sm" value="<?php echo s($pre_topic); ?>">
                            </div>
                            <div style="flex:1 1 180px;">
                                <label for="sq-edit-subtopic" style="font-size:12px;font-weight:600;">Subtopic</label>
                                <input type="text" id="sq-edit-subtopic" name="edit_subtopic" class="form-control form-control-sm" value="<?php echo s($pre_subtopic); ?>">
                            </div>
                        </div>

                        <label for="sq-edit-lo" style="font-size:12px;font-weight:600;margin-top:6px;display:block;">Learning Objective</label>
                        <input type="text" id="sq-edit-lo" name="edit_learning_objective" class="form-control form-control-sm" value="<?php echo s($pre_lo); ?>">

                        <label for="sq-edit-expl" style="font-size:12px;font-weight:600;margin-top:6px;display:block;">Explanation</label>
                        <textarea id="sq-edit-expl" name="edit_explanation" rows="2" class="form-control form-control-sm"><?php echo s($pre_expl); ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-outline-primary">Apply Manual Decision / Override</button>
                </form>

                <script>
                (function () {
                    var apiUrl = <?php echo json_encode($api_url); ?>;
                    var courseId = <?php echo (int)$course_id; ?>;
                    var qreviewId = <?php echo (int)$rv['qreview_id']; ?>;
                    var timer = null;

                    function refreshPreview() {
                        var stemEl = document.getElementById('sq-edit-question');
                        var corrEl = document.getElementById('sq-edit-correct');
                        var optEls = document.querySelectorAll('.sq-edit-opt');
                        var accEls = document.querySelectorAll('.sq-acc-idx:checked');
                        var acc = [];
                        accEls.forEach(function (el) { acc.push(parseInt(el.value, 10)); });
                        var opts = [];
                        optEls.forEach(function (el) { opts.push(el.value); });

                        fetch(apiUrl, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({
                                action: 'preview_impact',
                                course_id: courseId,
                                qreview_id: qreviewId,
                                candidate: {
                                    question: stemEl ? stemEl.value : '',
                                    options: opts,
                                    correct: corrEl ? parseInt(corrEl.value, 10) : 0,
                                    accepted_answer_indices: acc
                                }
                            })
                        })
                        .then(function (r) { return r.json(); })
                        .then(function (res) {
                            if (!res || res.status !== 'ok' || !res.policy_simulations) return;
                            var polSel = document.getElementById('sq-policy-select');
                            var chosenPol = polSel && polSel.value ? polSel.value : '';
                            Object.keys(res.policy_simulations).forEach(function (pkey) {
                                var sim = res.policy_simulations[pkey];
                                var tr = document.querySelector('#sq-impact-table tr[data-policy="' + pkey + '"]');
                                if (!tr) return;
                                tr.querySelector('.sq-sim-compat').innerHTML = sim.compatible
                                    ? '<span style="color:#065f46;font-weight:700;">Yes</span>'
                                    : '<span style="color:#b91c1c;">No</span><br><small>' + (sim.incompatibility_reason || '') + '</small>';
                                tr.querySelector('.sq-sim-inc').textContent = sim.score_increases_count;
                                tr.querySelector('.sq-sim-dec').textContent = sim.score_decreases_count;
                                tr.querySelector('.sq-sim-unc').textContent = sim.score_unchanged_count;
                                tr.querySelector('.sq-sim-una').textContent = sim.unanswered_unchanged_count;
                                tr.querySelector('.sq-sim-ev').innerHTML = 'Eligible: ' + sim.evidence_eligible_count + '<br>Excluded: ' + sim.evidence_excluded_count;
                            });
                            var pill = document.getElementById('sq-live-impact-pill');
                            var activeSim = chosenPol && res.policy_simulations[chosenPol]
                                ? res.policy_simulations[chosenPol]
                                : (res.policy_simulations.regrade_corrected_key || res.policy_simulations.accept_multiple_answers);
                            if (pill && activeSim) {
                                pill.textContent = 'Live Preview (' + (chosenPol || 'default') + '): ' +
                                    (activeSim.compatible ? 'Compatible' : 'Blocked — ' + activeSim.incompatibility_reason) +
                                    ' · +' + activeSim.score_increases_count + ' increases, -' + activeSim.score_decreases_count +
                                    ' decreases, ' + activeSim.evidence_eligible_count + ' eligible evidence.';
                            }
                        })
                        .catch(function () {});
                    }

                    document.querySelectorAll('.sq-preview-trigger').forEach(function (el) {
                        el.addEventListener('change', function () {
                            clearTimeout(timer);
                            timer = setTimeout(refreshPreview, 180);
                        });
                    });
                })();
                </script>
            </details>
        </div>
    <?php endif; ?>

    <!-- Section 10: Audit History -->
    <div class="sq-card">
        <h4 style="margin-top:0;">10. Regrading Summary &amp; Immutable Audit History</h4>
        <p style="font-size:13px;">
            Regrading Status: <strong><?php echo s($format_regrade_label($rv['regrading_status'])); ?></strong> ·
            Affected Students: <?php echo (int)$rv['affected_students_count']; ?> ·
            Affected Attempts: <?php echo (int)$rv['affected_attempts_count']; ?> ·
            Regraded: <?php echo (int)$rv['regraded_attempts_count']; ?> ·
            Deferred Active: <?php echo (int)$rv['deferred_attempts_count']; ?>
            <?php if ($rv['corrected_qversionid']): ?>
                · Corrected QV ID: <strong>#<?php echo (int)$rv['corrected_qversionid']; ?></strong>
            <?php endif; ?>
            <?php if ($rv['replacement_questionid']): ?>
                · Replacement Question ID: <strong>#<?php echo (int)$rv['replacement_questionid']; ?></strong> (QV #<?php echo (int)$rv['replacement_qversionid']; ?>)
            <?php endif; ?>
        </p>

        <div class="sq-table-wrap" tabindex="0" role="region" aria-label="Immutable audit history">
            <table class="sq-tbl sq-tbl-responsive">
                <thead>
                    <tr>
                        <th scope="col">Time</th>
                        <th scope="col">Actor</th>
                        <th scope="col">Action</th>
                        <th scope="col">Status Transition</th>
                        <th scope="col">Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($audit as $ar): ?>
                        <tr>
                            <td data-label="Time" style="white-space:nowrap;"><?php echo userdate((int)$ar['timecreated'], '%d %b %Y %H:%M:%S'); ?></td>
                            <td data-label="Actor"><?php echo s($ar['actor_name']); ?></td>
                            <td data-label="Action"><code><?php echo s($ar['action']); ?></code></td>
                            <td data-label="Transition"><?php echo s(($ar['old_status'] ?: '—') . ' → ' . ($ar['new_status'] ?: '—')); ?></td>
                            <td data-label="Details">
                                <?php if (!empty($ar['details'])): ?>
                                    <details class="sq-details" style="margin-top:0;padding:4px 8px;">
                                        <summary style="font-size:12px;">Inspect JSON details</summary>
                                        <pre class="sq-audit-json"><?php echo s(json_encode($ar['details'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?></pre>
                                    </details>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php
} else {
    // Consolidated Course Queue Dashboard + Bulk Actions + Automation Config
    $filters = [
        'status'          => optional_param('status', '', PARAM_ALPHANUMEXT),
        'document_id'     => optional_param('document_id', 0, PARAM_INT),
        'ai_verdict'      => optional_param('ai_verdict', '', PARAM_ALPHA),
        'defect_category' => optional_param('defect_category', '', PARAM_ALPHANUMEXT),
        'reason'          => optional_param('reason', '', PARAM_ALPHANUMEXT),
        'regrading_status'=> optional_param('regrading_status', '', PARAM_ALPHANUMEXT),
        'topic'           => optional_param('topic', '', PARAM_TEXT),
        'min_challenges'  => optional_param('min_challenges', 0, PARAM_INT),
        'sort'            => optional_param('sort', 'priority', PARAM_ALPHA),
    ];
    $list_data = challenge_service::list_teacher_reviews($course_id, $filters);
    $summary = $list_data['summary'];
    $reviews = $list_data['reviews'];
    $unconfirmed_flags = challenge_service::list_unconfirmed_flagged_reports($course_id);
    $docs = $DB->get_records('studyquestai_documents', ['courseid' => $course_id], 'filename ASC, doc_version DESC');
    $inv_cfg = quiz_review_service::get_course_settings($course_id);
    $telemetry = investigation_queue_service::get_queue_telemetry($course_id);
    $api_url = (new moodle_url('/local/studyquestai/teacher_review_api.php'))->out(false);
    ?>

    <?php
    $eligible_visible_cnt = 0;
    $retry_visible_cnt = 0;
    foreach ($reviews as $rv_cnt_row) {
        if (!empty($rv_cnt_row['queue_eligible'])) {
            $eligible_visible_cnt++;
        }
        if (!empty($rv_cnt_row['retry_eligible'])) {
            $retry_visible_cnt++;
        }
    }
    $ineligible_reason_text = static function (array $rv) use ($workflow_label): string {
        $st = (string)($rv['review_status'] ?? '');
        if (!empty($rv['job_status']) && in_array($rv['job_status'], ['queued', 'running', 'retry_scheduled'], true)) {
            $st = $rv['job_status'];
        }
        switch ($st) {
            case 'queued':
                return 'Already queued';
            case 'running':
            case 'ai_review_in_progress':
                return 'Running now';
            case 'retry_scheduled':
                return 'Retry scheduled';
            case 'awaiting_teacher_approval':
                return 'Awaiting decision';
            case 'review_failed':
                return 'Use Retry checkbox';
            case 'deferred':
                return 'Deferred';
            default:
                return $workflow_label($st);
        }
    };
    ?>

    <!-- Balanced KPI Summary Strip (Workflow Status vs AI Verdicts clearly separated) -->
    <div class="sq-kpi-grid" id="sq-kpi-grid">
        <div class="sq-kpi">
            <div class="num" id="kpi-total-reviews"><?php echo (int)$summary['total_reviews']; ?></div>
            <div class="lbl">Consolidated Reviews</div>
            <div class="sub">Unresolved: <strong><?php echo (int)$summary['unresolved_count']; ?></strong> · Challenges: <?php echo (int)$summary['total_challenges']; ?></div>
        </div>
        <div class="sq-kpi">
            <div class="num" id="kpi-pending-ai"><?php echo (int)$summary['pending_ai']; ?></div>
            <div class="lbl">Investigation Pipeline</div>
            <div class="sub">Submitted: <strong id="kpi-submitted-cnt"><?php echo (int)$summary['submitted_not_queued']; ?></strong> · Queued: <span id="kpi-queued-cnt"><?php echo (int)$summary['queued_count']; ?></span> · Running: <span id="kpi-running-cnt"><?php echo (int)$summary['in_progress_count']; ?></span> · Retry: <span id="kpi-retry-cnt"><?php echo (int)$summary['retry_scheduled_count']; ?></span></div>
        </div>
        <div class="sq-kpi">
            <div class="num" id="kpi-awaiting"><?php echo (int)$summary['awaiting_teacher_approval']; ?></div>
            <div class="lbl">Awaiting Teacher Approval</div>
            <div class="sub">Failed: <strong id="kpi-failed-cnt"><?php echo (int)$summary['failed_count']; ?></strong> · Deferred: <?php echo (int)$summary['deferred']; ?></div>
        </div>
        <div class="sq-kpi">
            <div class="num" id="kpi-verdicts"><?php echo (int)$summary['ai_verdict_valid']; ?> / <?php echo (int)$summary['ai_verdict_defective']; ?></div>
            <div class="lbl">AI Verdicts (Valid / Defective)</div>
            <div class="sub">Uncertain: <?php echo (int)$summary['ai_verdict_uncertain']; ?></div>
        </div>
        <div class="sq-kpi">
            <div class="num" id="kpi-resolved"><?php echo (int)$summary['resolved']; ?></div>
            <div class="lbl">Resolved Reviews</div>
            <div class="sub">Verified valid: <?php echo (int)$summary['confirmed_valid']; ?> · Corrected: <?php echo (int)$summary['corrected_count']; ?> · Invalidated: <?php echo (int)$summary['invalidated_count']; ?></div>
        </div>
        <div class="sq-kpi">
            <div class="num"><?php echo s(ucfirst((string)$inv_cfg['investigation_mode'])); ?></div>
            <div class="lbl">Investigation Mode</div>
            <div class="sub">Concurrency: <?php echo (int)$inv_cfg['max_concurrent_jobs']; ?> · Today: <?php echo (int)$telemetry['daily_jobs_used']; ?>/<?php echo (int)$inv_cfg['daily_job_limit']; ?></div>
        </div>
    </div>

    <?php if ((int)$telemetry['active_total'] > 0): ?>
        <div class="alert alert-info" id="sq-queue-live-banner" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
            <div>
                ⏳ <strong>Background Investigation Queue Active:</strong>
                <span id="sq-live-counts">
                    Running: <?php echo (int)$telemetry['running']; ?> ·
                    Queued: <?php echo (int)$telemetry['queued']; ?> ·
                    Retry Scheduled: <?php echo (int)$telemetry['retry_scheduled']; ?>
                </span>
                <div style="font-size:12px;color:#0c5460;margin-top:2px;">Background workers process queued items automatically in priority order even if you leave this page.</div>
            </div>
            <div style="display:flex;gap:8px;align-items:center;">
                <form method="post" style="display:inline;">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="process_queue_now">
                    <button type="submit" class="btn btn-sm btn-outline-primary">↻ Dispatch Due Jobs Now (Optional)</button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- Course Investigation Mode & Concurrency Config (Collapsed by default) -->
    <?php if ($can_manage_bank): ?>
        <div class="sq-card">
            <details class="sq-details" style="margin-top:0;background:#fff;border:none;padding:0;">
                <summary>⚙️ Investigation Automation &amp; Priority Queue Settings (Current: <?php echo s(ucfirst((string)$inv_cfg['investigation_mode'])); ?> Mode, Concurrency <?php echo (int)$inv_cfg['max_concurrent_jobs']; ?>)</summary>
                <form method="post" style="margin-top:12px;padding-top:12px;border-top:1px solid #e5e7eb;">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="save_investigation_settings">
                    <div class="sq-filter-grid" style="margin-bottom:10px;">
                        <div class="sq-filter-field">
                            <label for="sq-cfg-mode">Investigation Mode</label>
                            <select id="sq-cfg-mode" name="investigation_mode" class="form-control form-control-sm">
                                <option value="manual" <?php echo ($inv_cfg['investigation_mode'] === 'manual') ? 'selected' : ''; ?>>Manual (Default)</option>
                                <option value="automatic" <?php echo ($inv_cfg['investigation_mode'] === 'automatic') ? 'selected' : ''; ?>>Automatic (AI Investigate Only, Never Auto-Approve)</option>
                            </select>
                        </div>
                        <div class="sq-filter-field">
                            <label for="sq-cfg-conc">Max Concurrent Jobs (1–5)</label>
                            <input id="sq-cfg-conc" type="number" name="max_concurrent_jobs" min="1" max="5" class="form-control form-control-sm" value="<?php echo (int)$inv_cfg['max_concurrent_jobs']; ?>">
                        </div>
                        <div class="sq-filter-field">
                            <label for="sq-cfg-retry">Max Retry Attempts (1–5)</label>
                            <input id="sq-cfg-retry" type="number" name="max_retry_attempts" min="1" max="5" class="form-control form-control-sm" value="<?php echo (int)$inv_cfg['max_retry_attempts']; ?>">
                        </div>
                        <div class="sq-filter-field">
                            <label for="sq-cfg-daily">Daily Job Cap</label>
                            <input id="sq-cfg-daily" type="number" name="daily_job_limit" min="1" max="1000" class="form-control form-control-sm" value="<?php echo (int)$inv_cfg['daily_job_limit']; ?>">
                        </div>
                    </div>
                    <div style="display:flex;gap:18px;flex-wrap:wrap;align-items:center;margin-bottom:10px;font-size:13px;">
                        <label style="margin:0;"><input type="checkbox" name="auto_retry_enabled" value="1" <?php echo !empty($inv_cfg['auto_retry_enabled']) ? 'checked' : ''; ?>> Enable bounded auto-retry for transient failures (429 / timeouts / 5xx)</label>
                        <label style="margin:0;"><input type="checkbox" name="queue_existing_backlog" value="1"> Also enqueue existing uninvestigated pending backlog (<?php echo (int)$summary['submitted_not_queued']; ?>) when Automatic mode is active</label>
                    </div>
                    <button type="submit" class="btn btn-sm btn-secondary">Save Automation Settings</button>
                </form>
            </details>
        </div>
    <?php endif; ?>

    <!-- Complete Responsive Filter Grid -->
    <div class="sq-card">
        <h4 style="margin-top:0;margin-bottom:12px;">Filter &amp; Sort Consolidated Review Queue</h4>
        <form method="get" class="sq-filter-grid">
            <input type="hidden" name="courseid" value="<?php echo (int)$course_id; ?>">
            <div class="sq-filter-field">
                <label for="sq-flt-status">Review Status</label>
                <select id="sq-flt-status" name="status" class="form-control form-control-sm">
                    <option value="">All Statuses</option>
                    <option value="unresolved" <?php echo ($filters['status'] === 'unresolved') ? 'selected' : ''; ?>>All Unresolved</option>
                    <option value="pending_investigation" <?php echo ($filters['status'] === 'pending_investigation') ? 'selected' : ''; ?>>Submitted / Queued / Running</option>
                    <option value="needs_teacher_action" <?php echo ($filters['status'] === 'needs_teacher_action') ? 'selected' : ''; ?>>Needs Teacher Action</option>
                    <option value="resolved" <?php echo ($filters['status'] === 'resolved') ? 'selected' : ''; ?>>All Resolved</option>
                    <?php foreach (challenge_service::STATUS_LABELS as $sk => $sl): ?>
                        <option value="<?php echo s($sk); ?>" <?php echo ($filters['status'] === $sk) ? 'selected' : ''; ?>><?php echo s($workflow_label((string)$sk)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sq-filter-field">
                <label for="sq-flt-doc">Source Document</label>
                <select id="sq-flt-doc" name="document_id" class="form-control form-control-sm">
                    <option value="0">All Documents</option>
                    <?php foreach ($docs as $d): ?>
                        <option value="<?php echo (int)$d->id; ?>" <?php echo ((int)$filters['document_id'] === (int)$d->id) ? 'selected' : ''; ?>>
                            <?php echo s(rawurldecode((string)$d->filename) . ' (v' . $d->doc_version . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sq-filter-field">
                <label for="sq-flt-verdict">AI Verdict</label>
                <select id="sq-flt-verdict" name="ai_verdict" class="form-control form-control-sm">
                    <option value="">All Verdicts</option>
                    <?php foreach (['valid', 'defective', 'uncertain', 'failed'] as $av): ?>
                        <option value="<?php echo s($av); ?>" <?php echo ($filters['ai_verdict'] === $av) ? 'selected' : ''; ?>><?php echo s(ucfirst($av)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sq-filter-field">
                <label for="sq-flt-reason">Challenge Reason</label>
                <select id="sq-flt-reason" name="reason" class="form-control form-control-sm">
                    <option value="">All Reasons</option>
                    <?php foreach (challenge_service::ALL_STORED_REASONS as $rk => $rl): ?>
                        <option value="<?php echo s($rk); ?>" <?php echo ($filters['reason'] === $rk) ? 'selected' : ''; ?>><?php echo s($rl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sq-filter-field">
                <label for="sq-flt-regrade">Regrade State</label>
                <select id="sq-flt-regrade" name="regrading_status" class="form-control form-control-sm">
                    <option value="">All States</option>
                    <?php foreach (['not_needed', 'completed', 'partial_deferred', 'deferred_active'] as $rgs): ?>
                        <option value="<?php echo s($rgs); ?>" <?php echo ($filters['regrading_status'] === $rgs) ? 'selected' : ''; ?>><?php echo s($format_regrade_label($rgs)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sq-filter-field">
                <label for="sq-flt-topic">Topic</label>
                <input id="sq-flt-topic" type="text" name="topic" class="form-control form-control-sm" value="<?php echo s($filters['topic']); ?>" placeholder="Search topic...">
            </div>
            <div class="sq-filter-field">
                <label for="sq-flt-minch">Min Challenges</label>
                <input id="sq-flt-minch" type="number" name="min_challenges" min="0" class="form-control form-control-sm" value="<?php echo (int)$filters['min_challenges']; ?>">
            </div>
            <div class="sq-filter-field">
                <label for="sq-flt-sort">Sort Order</label>
                <select id="sq-flt-sort" name="sort" class="form-control form-control-sm">
                    <option value="priority" <?php echo ($filters['sort'] === 'priority') ? 'selected' : ''; ?>>Priority (Highest First)</option>
                    <option value="challenges" <?php echo ($filters['sort'] === 'challenges') ? 'selected' : ''; ?>>Most Challenged</option>
                    <option value="students" <?php echo ($filters['sort'] === 'students') ? 'selected' : ''; ?>>Most Distinct Students</option>
                    <option value="newest" <?php echo ($filters['sort'] === 'newest') ? 'selected' : ''; ?>>Newest First</option>
                    <option value="oldest" <?php echo ($filters['sort'] === 'oldest') ? 'selected' : ''; ?>>Oldest First</option>
                </select>
            </div>
            <div class="sq-filter-actions">
                <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo (new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id]))->out(false); ?>">Reset</a>
            </div>
        </form>
    </div>

    <!-- Bulk Investigation Actions + Consolidated Reviews Table -->
    <div class="sq-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
            <h4 id="sq-queue-heading" style="margin:0;">Consolidated Question Reviews (<?php echo count($reviews); ?>)</h4>
            <div style="font-size:13px;color:#475569;" id="sq-selection-counter" aria-live="polite">
                Selected: <strong>0 eligible reviews</strong> · Eligible visible: <strong><?php echo $eligible_visible_cnt; ?></strong> · Course backlog: <strong><?php echo (int)$summary['eligible_to_queue_count']; ?></strong> · Failed: <strong><?php echo (int)$summary['failed_count']; ?></strong>
            </div>
        </div>

        <form method="post" id="sq-bulk-queue-form">
            <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">

            <div class="sq-toolbar">
                <div class="sq-toolbar-btns">
                    <button type="button" id="sq-select-all-btn" class="btn btn-sm btn-outline-secondary" <?php echo ($eligible_visible_cnt === 0) ? 'disabled' : ''; ?>>
                        Select All Eligible Visible (<?php echo $eligible_visible_cnt; ?>)
                    </button>
                    <button type="button" id="sq-clear-sel-btn" class="btn btn-sm btn-outline-secondary" disabled>
                        Clear Selection
                    </button>
                    <button type="submit" name="op" value="queue_selected" id="sq-queue-sel-btn" class="btn btn-sm btn-primary" disabled
                        onclick="return confirm('Queue AI source-grounded investigation for the selected eligible review(s)? AI never auto-approves verdicts or modifies grades.');">
                        🚀 Queue Selected Investigations
                    </button>
                    <button type="submit" name="op" value="queue_all_pending" id="sq-queue-all-btn" class="btn btn-sm btn-outline-primary"
                        <?php echo ((int)$summary['eligible_to_queue_count'] === 0) ? 'disabled' : ''; ?>
                        onclick="return confirm('Queue AI investigation for all <?php echo (int)$summary['eligible_to_queue_count']; ?> pending eligible review(s) across this course in priority order?');">
                        Queue All Pending Investigations (<?php echo (int)$summary['eligible_to_queue_count']; ?> in course)
                    </button>
                    <?php if ($retry_visible_cnt > 0): ?>
                        <button type="button" id="sq-select-failed-btn" class="btn btn-sm btn-outline-danger">
                            Select Failed Visible (<?php echo $retry_visible_cnt; ?>)
                        </button>
                    <?php endif; ?>
                    <button type="submit" name="op" value="retry_failed" id="sq-retry-sel-btn" class="btn btn-sm btn-outline-danger" disabled
                        onclick="return confirm('Retry the selected failed investigation(s)?');">
                        ↻ Retry Selected Failed Investigations (<span id="sq-retry-sel-count">0</span> / <?php echo (int)$summary['failed_count']; ?> failed)
                    </button>
                </div>
            </div>

            <?php if (empty($reviews)): ?>
                <p class="text-muted">No question reviews match the active filters.</p>
            <?php else: ?>
                <div class="sq-table-wrap" tabindex="0" role="region" aria-labelledby="sq-queue-heading">
                    <table class="sq-tbl sq-tbl-responsive">
                        <thead>
                            <tr>
                                <th scope="col" class="sq-col-sel">
                                    <input type="checkbox" id="sq-master-chk" class="sq-chk-input"
                                        aria-label="Select all eligible visible reviews"
                                        <?php echo ($eligible_visible_cnt === 0) ? 'disabled title="No eligible submitted reviews in current view"' : ''; ?>>
                                </th>
                                <th scope="col" class="sq-col-question">Question &amp; Source</th>
                                <th scope="col" class="sq-col-challenges">Challenges</th>
                                <th scope="col" class="sq-col-priority">Priority</th>
                                <th scope="col" class="sq-col-status">Verdict &amp; Status</th>
                                <th scope="col" class="sq-col-action">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reviews as $rv):
                                $is_elig = !empty($rv['queue_eligible']);
                                $is_retry = !empty($rv['retry_eligible']);
                                $full_fname = (string)($rv['display_filename'] ?? rawurldecode((string)$rv['document_filename']));
                                [$fname_base, $fname_ext] = $split_filename($full_fname);
                                $age_days = max(0, (int)floor((time() - (int)$rv['timecreated']) / 86400));
                                $reason_chips = (array)($rv['reported_reason_labels'] ?? []);
                                if (empty($reason_chips) && !empty($rv['reported_reasons'])) {
                                    foreach ($rv['reported_reasons'] as $rk => $rcnt) {
                                        $reason_chips[$rk] = [
                                            'label' => challenge_service::ALL_STORED_REASONS[$rk] ?? ucwords(str_replace('_', ' ', (string)$rk)),
                                            'count' => (int)$rcnt,
                                        ];
                                    }
                                }
                                $wf_text = $workflow_label((string)$rv['review_status']);
                                $dis_reason = $ineligible_reason_text($rv);
                                ?>
                                <tr data-qreview-id="<?php echo (int)$rv['qreview_id']; ?>"
                                    data-status="<?php echo s((string)$rv['review_status']); ?>"
                                    data-eligible="<?php echo $is_elig ? '1' : '0'; ?>"
                                    data-retryable="<?php echo $is_retry ? '1' : '0'; ?>">
                                    <td data-label="Selection" class="sq-col-sel">
                                        <div class="sq-chk-cell">
                                            <?php if ($is_elig): ?>
                                                <input type="checkbox" class="sq-row-chk sq-chk-input" name="qreview_ids[]" value="<?php echo (int)$rv['qreview_id']; ?>"
                                                    data-eligible="1"
                                                    aria-label="Select Review #<?php echo (int)$rv['qreview_id']; ?> for AI investigation">
                                            <?php else: ?>
                                                <input type="checkbox" class="sq-row-chk sq-chk-input" value="<?php echo (int)$rv['qreview_id']; ?>"
                                                    data-eligible="0" disabled
                                                    title="<?php echo s('Unavailable for normal queue: ' . $dis_reason); ?>"
                                                    aria-label="Review #<?php echo (int)$rv['qreview_id']; ?> unavailable for normal queue: <?php echo s($dis_reason); ?>">
                                                <span class="sq-chk-hint"><?php echo s($dis_reason); ?></span>
                                            <?php endif; ?>
                                            <?php if ($is_retry): ?>
                                                <label class="sq-retry-pill" title="Select failed Review #<?php echo (int)$rv['qreview_id']; ?> to retry">
                                                    <input type="checkbox" class="sq-retry-chk" name="retry_qreview_ids[]" value="<?php echo (int)$rv['qreview_id']; ?>"
                                                        aria-label="Select failed Review #<?php echo (int)$rv['qreview_id']; ?> for retry">
                                                    Retry
                                                </label>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td data-label="Question &amp; Source" class="sq-col-question">
                                        <div class="sq-qmeta">
                                            <strong>#<?php echo (int)$rv['qreview_id']; ?></strong>
                                            <span style="color:#64748b;">Round <?php echo (int)$rv['review_round']; ?></span>
                                            <span style="color:#64748b;">·</span>
                                            <strong>Q#<?php echo (int)$rv['question_id']; ?> (v<?php echo (int)$rv['version_num']; ?>)</strong>
                                            <?php if (!empty($rv['topic'])): ?>
                                                <span class="sq-topic-pill"><?php echo s($rv['topic']); ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="sq-qpreview">
                                            <?php
                                            $qtxt = trim((string)$rv['question_text']);
                                            $qprev = mb_strlen($qtxt, 'UTF-8') > 155 ? (mb_substr($qtxt, 0, 155, 'UTF-8') . '…') : $qtxt;
                                            echo s($qprev);
                                            ?>
                                        </div>
                                        <div class="sq-source-row" title="<?php echo s($full_fname . ' (doc v' . (int)$rv['doc_version'] . ')'); ?>">
                                            <span>📄</span>
                                            <span class="sq-filename"><span><?php echo s($fname_base); ?></span><?php echo s($fname_ext); ?></span>
                                            <small style="white-space:nowrap;">(doc v<?php echo (int)$rv['doc_version']; ?>)</small>
                                        </div>
                                    </td>
                                    <td data-label="Challenges" class="sq-col-challenges">
                                        <div>
                                            <strong><?php echo (int)$rv['distinct_student_count']; ?> distinct student<?php echo ((int)$rv['distinct_student_count'] === 1) ? '' : 's'; ?></strong>
                                        </div>
                                        <div style="font-size:12px;color:#475569;margin-top:2px;">
                                            <?php echo (int)$rv['challenge_count']; ?> total challenge<?php echo ((int)$rv['challenge_count'] === 1) ? '' : 's'; ?>
                                        </div>
                                        <?php if (!empty($reason_chips)): ?>
                                            <div class="sq-reason-list">
                                                <?php foreach ($reason_chips as $rc): ?>
                                                    <span class="sq-reason-chip">
                                                        <?php echo s($rc['label']); ?><?php echo ((int)$rc['count'] > 1) ? ' (' . (int)$rc['count'] . ')' : ''; ?>
                                                    </span>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Priority" class="sq-col-priority">
                                        <strong style="font-size:14px;"><?php echo number_format((float)$rv['priority_score'], 2); ?></strong>
                                        <div style="font-size:11.5px;color:#64748b;margin-top:2px;">Age: <?php echo $age_days; ?>d</div>
                                    </td>
                                    <td data-label="Verdict &amp; Status" class="sq-col-status">
                                        <div class="sq-status-stack">
                                            <div>
                                                <span class="sq-badge" style="<?php echo $badge_for_status($rv['review_status']); ?>">
                                                    <?php echo s($wf_text); ?>
                                                </span>
                                            </div>
                                            <?php if (!empty($rv['ai_verdict']) && $rv['ai_verdict'] !== 'failed'): ?>
                                                <div>
                                                    <span class="sq-badge" style="<?php echo $badge_for_status($rv['ai_verdict']); ?>">
                                                        AI Verdict: <?php echo s(ucfirst((string)$rv['ai_verdict'])); ?>
                                                    </span>
                                                </div>
                                            <?php elseif (!empty($rv['job_status']) && in_array($rv['job_status'], ['queued', 'running', 'retry_scheduled'], true)): ?>
                                                <small style="color:#475569;">Job: <?php echo s($workflow_label((string)$rv['job_status'])); ?> · Attempt <?php echo (int)$rv['attempt_count']; ?>/<?php echo (int)$rv['max_attempts']; ?></small>
                                            <?php elseif ($rv['review_status'] === 'review_failed'): ?>
                                                <small style="color:#991b1b;">Investigation failed (check detail or retry)</small>
                                            <?php else: ?>
                                                <small style="color:#64748b;">AI Verdict: Not run yet</small>
                                            <?php endif; ?>
                                            <?php if (!empty($rv['regrading_status']) && $rv['regrading_status'] !== 'not_needed'): ?>
                                                <small style="color:#475569;"><?php echo s($format_regrade_label((string)$rv['regrading_status'])); ?></small>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td data-label="Action" class="sq-col-action">
                                        <a class="btn btn-sm btn-primary sq-inspect-btn" href="<?php echo (new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id, 'qreviewid' => (int)$rv['qreview_id']]))->out(false); ?>">Inspect →</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </form>
    </div>

    <!-- Optional / Secondary Panel: Historical Flagged Responses (Personal Revisit Bookmarks — Do Not Hold Evidence) -->
    <div class="sq-card" id="unconfirmed-flags">
        <details class="sq-details" style="margin-top:0;background:#fff;border:none;padding:0;">
            <summary>⚑ Optional: Personal Revisit Flags Without Formal Challenge (<?php echo count($unconfirmed_flags); ?> — Do NOT Hold Mastery Evidence)</summary>
            <div style="margin-top:10px;padding-top:10px;border-top:1px solid #e5e7eb;">
                <p style="font-size:13px;color:#555;">
                    Under Step 9I rules, native Moodle flags remain personal revisit bookmarks and already count normally as mastery evidence when graded.
                    Instructors only need this secondary panel if optionally promoting a bookmarked item for formal defect investigation.
                </p>
                <?php if (empty($unconfirmed_flags)): ?>
                    <p class="text-muted">No unconfirmed flagged responses in this course.</p>
                <?php else: ?>
                    <form method="post" id="dismiss-flag-helper-form">
                        <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                        <input type="hidden" name="op" value="dismiss_flag_teacher">
                    </form>
                    <form method="post" id="promote-flags-form">
                        <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                        <input type="hidden" name="op" value="promote_flags">
                        <div style="display:flex;gap:10px;align-items:center;margin-bottom:10px;flex-wrap:wrap;">
                            <input type="text" name="promotion_note" class="form-control form-control-sm" style="max-width:340px;" placeholder="Optional instructor note for promotion...">
                            <label style="margin:0;font-size:13px;"><input type="checkbox" name="auto_trigger_ai" value="1"> Auto-queue AI Investigation</label>
                            <button type="submit" class="btn btn-sm btn-warning">Promote Selected to Investigation</button>
                        </div>
                        <div class="sq-table-wrap" tabindex="0" role="region" aria-label="Personal revisit flags without challenge">
                            <table class="sq-tbl sq-tbl-responsive">
                                <thead>
                                    <tr>
                                        <th scope="col">Sel</th>
                                        <th scope="col">Student</th>
                                        <th scope="col">Quiz / Attempt / Slot</th>
                                        <th scope="col">Question &amp; Document</th>
                                        <th scope="col">Outcome / Evidence</th>
                                        <th scope="col">Quick Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($unconfirmed_flags as $fl): ?>
                                        <tr>
                                            <td data-label="Select"><input type="checkbox" name="response_ids[]" value="<?php echo (int)$fl['response_id']; ?>" aria-label="Select flagged response"></td>
                                            <td data-label="Student"><?php echo s($fl['student_name']); ?></td>
                                            <td data-label="Quiz"><?php echo s($fl['quiz_name']); ?><br><small>Att #<?php echo (int)$fl['quiz_attempt_id']; ?> · Slot <?php echo (int)$fl['slot_number']; ?></small></td>
                                            <td data-label="Question">
                                                <strong>Q#<?php echo (int)$fl['question_id']; ?> v<?php echo (int)$fl['version_num']; ?>:</strong>
                                                <?php echo s(mb_substr((string)$fl['question_text'], 0, 110, 'UTF-8')); ?>...
                                                <br><small class="text-muted"><?php echo s(rawurldecode((string)($fl['document_filename'] ?: 'Unmapped'))); ?></small>
                                            </td>
                                            <td data-label="Outcome"><?php echo s($fl['response_outcome']); ?> (<?php echo $fl['awarded_marks'] !== null ? number_format((float)$fl['awarded_marks'], 2) : '—'; ?>)<br><small>Evidence: <strong><?php echo s($fl['evidence_status']); ?></strong></small></td>
                                            <td data-label="Action">
                                                <button type="submit" form="dismiss-flag-helper-form" name="response_id" value="<?php echo (int)$fl['response_id']; ?>" class="btn btn-sm btn-outline-secondary">Acknowledge Bookmark</button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </details>
    </div>

    <script>
    (function () {
        var master = document.getElementById('sq-master-chk');
        var rows = Array.prototype.slice.call(document.querySelectorAll('.sq-row-chk'));
        var eligibleRows = rows.filter(function (c) { return !c.disabled && c.getAttribute('data-eligible') === '1'; });
        var retryRows = Array.prototype.slice.call(document.querySelectorAll('.sq-retry-chk'));

        var selBtn = document.getElementById('sq-select-all-btn');
        var clrBtn = document.getElementById('sq-clear-sel-btn');
        var queueSelBtn = document.getElementById('sq-queue-sel-btn');
        var queueAllBtn = document.getElementById('sq-queue-all-btn');
        var selFailedBtn = document.getElementById('sq-select-failed-btn');
        var retrySelBtn = document.getElementById('sq-retry-sel-btn');
        var retryCntEl = document.getElementById('sq-retry-sel-count');
        var cntEl = document.getElementById('sq-selection-counter');

        var eligibleBacklog = <?php echo (int)$summary['eligible_to_queue_count']; ?>;
        var failedCount = <?php echo (int)$summary['failed_count']; ?>;

        function updateCounter() {
            var checkedElig = eligibleRows.filter(function (c) { return c.checked; });
            var checkedRetry = retryRows.filter(function (c) { return c.checked; });
            var totalSelected = checkedElig.length + checkedRetry.length;

            if (cntEl) {
                var eligWord = checkedElig.length === 1 ? 'eligible review' : 'eligible reviews';
                var retryPart = checkedRetry.length > 0 ? (' · Retry selected: <strong>' + checkedRetry.length + '</strong>') : '';
                cntEl.innerHTML = 'Selected: <strong>' + checkedElig.length + ' ' + eligWord + '</strong>' + retryPart +
                    ' · Eligible visible: <strong>' + eligibleRows.length + '</strong> · Course backlog: <strong>' + eligibleBacklog + '</strong> · Failed: <strong>' + failedCount + '</strong>';
            }
            if (master) {
                master.disabled = (eligibleRows.length === 0);
                master.checked = (eligibleRows.length > 0 && checkedElig.length === eligibleRows.length);
                master.indeterminate = (checkedElig.length > 0 && checkedElig.length < eligibleRows.length);
            }
            if (selBtn) {
                selBtn.disabled = (eligibleRows.length === 0);
            }
            if (clrBtn) {
                clrBtn.disabled = (totalSelected === 0);
            }
            if (queueSelBtn) {
                queueSelBtn.disabled = (checkedElig.length === 0);
            }
            if (queueAllBtn) {
                queueAllBtn.disabled = (eligibleBacklog === 0);
            }
            if (retryCntEl) {
                retryCntEl.textContent = checkedRetry.length;
            }
            if (retrySelBtn) {
                retrySelBtn.disabled = (checkedRetry.length === 0);
            }
        }

        eligibleRows.forEach(function (c) { c.addEventListener('change', updateCounter); });
        retryRows.forEach(function (c) { c.addEventListener('change', updateCounter); });

        if (master) {
            master.addEventListener('change', function () {
                eligibleRows.forEach(function (c) { c.checked = master.checked; });
                updateCounter();
            });
        }
        if (selBtn) {
            selBtn.addEventListener('click', function () {
                eligibleRows.forEach(function (c) { c.checked = true; });
                updateCounter();
            });
        }
        if (selFailedBtn) {
            selFailedBtn.addEventListener('click', function () {
                retryRows.forEach(function (c) { c.checked = true; });
                updateCounter();
            });
        }
        if (clrBtn) {
            clrBtn.addEventListener('click', function () {
                rows.forEach(function (c) { c.checked = false; });
                retryRows.forEach(function (c) { c.checked = false; });
                updateCounter();
            });
        }
        updateCounter();

        // Bounded live polling ONLY while background jobs remain queued/running/retry_scheduled!
        var activeTotal = <?php echo (int)$telemetry['active_total']; ?>;
        if (activeTotal > 0) {
            var pollUrl = <?php echo json_encode($api_url); ?> + '?action=queue_status&course_id=' + <?php echo (int)$course_id; ?>;
            var pollsLeft = 36;
            var iv = setInterval(function () {
                pollsLeft--;
                if (pollsLeft <= 0) {
                    clearInterval(iv);
                    return;
                }
                fetch(pollUrl, { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (!res || res.status !== 'ok' || !res.telemetry) return;
                        var tel = res.telemetry;
                        var sum = res.summary || null;
                        var el = document.getElementById('sq-live-counts');
                        if (el) {
                            el.textContent = 'Running: ' + tel.running + ' · Queued: ' + tel.queued + ' · Retry Scheduled: ' + tel.retry_scheduled;
                        }
                        if (sum) {
                            eligibleBacklog = parseInt(sum.eligible_to_queue_count || 0, 10);
                            failedCount = parseInt(sum.failed_count || 0, 10);
                            var pEl = document.getElementById('kpi-pending-ai');
                            var aEl = document.getElementById('kpi-awaiting');
                            var sEl = document.getElementById('kpi-submitted-cnt');
                            var qEl = document.getElementById('kpi-queued-cnt');
                            var rEl = document.getElementById('kpi-running-cnt');
                            var rtEl = document.getElementById('kpi-retry-cnt');
                            var fEl = document.getElementById('kpi-failed-cnt');
                            if (pEl) pEl.textContent = sum.pending_ai;
                            if (aEl) aEl.textContent = sum.awaiting_teacher_approval;
                            if (sEl) sEl.textContent = sum.submitted_not_queued;
                            if (qEl) qEl.textContent = sum.queued_count;
                            if (rEl) rEl.textContent = sum.in_progress_count;
                            if (rtEl) rtEl.textContent = sum.retry_scheduled_count;
                            if (fEl) fEl.textContent = sum.failed_count;
                            updateCounter();
                        }
                        if (tel.active_total === 0) {
                            clearInterval(iv);
                            rows.forEach(function (c) { c.checked = false; });
                            retryRows.forEach(function (c) { c.checked = false; });
                            location.reload();
                        }
                    })
                    .catch(function () {});
            }, 5000);
        }
    })();
    </script>
<?php
}
echo '</div>';
echo $OUTPUT->footer();
