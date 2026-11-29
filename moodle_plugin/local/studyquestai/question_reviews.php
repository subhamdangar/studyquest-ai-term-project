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
                throw new InvalidArgumentException('Select at least one consolidated review to queue.');
            }
            $allow_reinv = (bool)optional_param('allow_reinvestigate', 0, PARAM_INT);
            $res = investigation_queue_service::enqueue_bulk(
                $course_id,
                $selected_qids,
                (int)$USER->id,
                'manual_bulk',
                ['mode' => 'bulk_selected', 'allow_reinvestigate' => $allow_reinv]
            );
            redirect(
                $queue_url,
                "Queued {$res['queued_count']} investigation(s); skipped {$res['skipped_count']}.",
                null,
                $res['queued_count'] > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
            );
        } elseif ($op === 'queue_all_pending') {
            $res = investigation_queue_service::enqueue_all_pending($course_id, (int)$USER->id);
            redirect(
                $queue_url,
                "Queued {$res['queued_count']} pending investigation(s) in priority order (skipped: {$res['skipped_count']}).",
                null,
                $res['queued_count'] > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_INFO
            );
        } elseif ($op === 'retry_failed') {
            $selected_qids = optional_param_array('qreview_ids', [], PARAM_INT);
            $res = investigation_queue_service::retry_failed($course_id, $selected_qids, (int)$USER->id);
            redirect(
                $queue_url,
                "Re-queued {$res['queued_count']} failed investigation(s) (skipped: {$res['skipped_count']}).",
                null,
                $res['queued_count'] > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_INFO
            );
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

echo $OUTPUT->header();
?>
<style>
.sq-wrap { max-width: 100%; overflow-x: hidden; }
.sq-card { background:#fff; border:1px solid #dee2e6; border-radius:8px; padding:16px 18px; margin-bottom:18px; box-shadow: 0 1px 2px rgba(0,0,0,0.03); }
.sq-badge { display:inline-block; padding:3px 9px; border-radius:12px; font-size:12px; font-weight:600; line-height:1.3; white-space:nowrap; }
.sq-kpi-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(175px, 1fr)); gap:12px; margin-bottom:16px; }
.sq-kpi { background:#f8f9fa; border:1px solid #dee2e6; border-radius:8px; padding:12px 14px; }
.sq-kpi .num { font-size:22px; font-weight:700; color:#1f2937; line-height:1.2; }
.sq-kpi .lbl { font-size:12px; font-weight:600; color:#4b5563; margin-top:4px; }
.sq-kpi .sub { font-size:11px; color:#6b7280; margin-top:3px; line-height:1.35; }
.sq-table-wrap { width:100%; overflow-x:auto; -webkit-overflow-scrolling:touch; }
.sq-tbl { width:100%; border-collapse:collapse; font-size:13px; table-layout:auto; }
.sq-tbl th, .sq-tbl td { border:1px solid #e5e7eb; padding:8px 10px; vertical-align:top; text-align:left; overflow-wrap:anywhere; word-break:break-word; }
.sq-tbl th { background:#f8f9fa; font-weight:600; white-space:nowrap; }
.sq-opt { padding:8px 12px; border:1px solid #e5e7eb; border-radius:6px; margin-bottom:6px; background:#fafafa; overflow-wrap:anywhere; }
.sq-opt.is-correct { background:#ecfdf5; border-color:#10b981; font-weight:600; }
.sq-grid-2 { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
.sq-meta-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px; }
.sq-meta-item { background:#f9fafb; border:1px solid #eef0f3; border-radius:6px; padding:8px 10px; font-size:12.5px; overflow-wrap:anywhere; }
.sq-rec-box { border:2px solid #cbd5e1; border-radius:8px; padding:14px 16px; margin-bottom:14px; }
details.sq-details { border:1px solid #e5e7eb; border-radius:6px; padding:10px 14px; background:#fafafa; margin-top:12px; }
details.sq-details summary { cursor:pointer; font-weight:600; font-size:13.5px; color:#1f2937; }
@media (max-width: 900px) { .sq-grid-2 { grid-template-columns:1fr; } }
</style>

<div class="sq-wrap">
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px;">
    <div>
        <h2 style="margin:0;">🛡️ StudyQuest AI — Question Reviews &amp; Correction Workbench</h2>
        <div style="color:#666;font-size:13px;margin-top:4px;">Course: <?php echo format_string($course->fullname); ?></div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php if ($qreview_id > 0): ?>
            <a class="btn btn-secondary btn-sm" href="<?php echo (new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id]))->out(false); ?>">← Back to Queue</a>
        <?php endif; ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?php echo (new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course_id]))->out(false); ?>">AI Analytics &amp; Folders</a>
    </div>
</div>

<?php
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
                <?php echo s($rv['status_label']); ?>
            </span>
            <span class="sq-badge" style="background:#eef2f7;color:#1f2937;">
                Review #<?php echo (int)$rv['qreview_id']; ?> · Round <?php echo (int)$rv['review_round']; ?>
            </span>
            <?php if (!empty($rv['ai_verdict'])): ?>
                <span class="sq-badge" style="<?php echo $badge_for_status($rv['ai_verdict']); ?>">
                    AI Verdict: <?php echo s(strtoupper($rv['ai_verdict'])); ?>
                </span>
            <?php endif; ?>
            <?php if (!empty($rv['resolution_policy'])): ?>
                <span class="sq-badge" style="background:#f3e8ff;color:#5b21b6;">
                    Policy: <?php echo s($rv['resolution_policy']); ?>
                </span>
            <?php endif; ?>
            <?php if ($latest_job): ?>
                <span class="sq-badge" style="background:#f1f5f9;color:#334155;">
                    Job: <?php echo s($latest_job['job_status']); ?> (<?php echo (int)$latest_job['attempt_count']; ?>/<?php echo (int)$latest_job['max_attempts']; ?>)
                </span>
            <?php endif; ?>
        </div>
        <div style="font-size:13px;color:#555;">
            Priority: <strong><?php echo number_format((float)$rv['priority_score'], 2); ?></strong> ·
            Challenges: <strong><?php echo (int)$rv['challenge_count']; ?></strong>
            (<?php echo (int)$rv['distinct_student_count']; ?> distinct student(s))
        </div>
    </div>

    <!-- Section 2 Full-Width: Original Question & Answer Key -->
    <div class="sq-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
            <h4 style="margin:0;">2. Original Question Content &amp; Answer Key</h4>
            <span class="sq-badge" style="background:#eef2f7;color:#1f2937;">Q#<?php echo (int)$oq['question_id']; ?> · v<?php echo (int)$oq['version_num']; ?></span>
        </div>
        <div style="font-size:15px;font-weight:600;margin-bottom:12px;line-height:1.5;overflow-wrap:anywhere;">
            <?php echo s($oq['question']); ?>
        </div>
        <?php foreach ($oq['options'] as $idx => $opttext): ?>
            <div class="sq-opt <?php echo ($idx === (int)$oq['correct']) ? 'is-correct' : ''; ?>">
                <strong><?php echo $letters[$idx] ?? $idx; ?>.</strong> <?php echo s($opttext); ?>
                <?php if ($idx === (int)$oq['correct']): ?>
                    <span class="sq-badge" style="background:#d1fae5;color:#065f46;margin-left:8px;">Stored Correct Key</span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <div style="margin-top:10px;padding:10px 12px;background:#f8f9fa;border-radius:6px;font-size:13px;overflow-wrap:anywhere;">
            <strong>Stored Explanation:</strong> <?php echo s($oq['explanation'] ?: '—'); ?>
        </div>
    </div>

    <!-- Section 1: Question Identity & Source Metadata -->
    <div class="sq-card">
        <h4 style="margin-top:0;">1. Question Identity &amp; Source Metadata</h4>
        <div class="sq-meta-grid">
            <div class="sq-meta-item">
                <strong>Persistent Question</strong><br>
                Q#<?php echo (int)$oq['question_id']; ?> · Bank Status: <strong><?php echo s($oq['bank_status']); ?></strong><br>
                Reviewed Version: v<?php echo (int)$oq['version_num']; ?> (qv=<?php echo (int)$oq['qversion_id']; ?>, current=<?php echo (int)$oq['current_versionid']; ?>)
            </div>
            <div class="sq-meta-item">
                <strong>Source Archived PDF</strong><br>
                <?php echo s($display_filename); ?> (doc_id=<?php echo (int)$doc['document_id']; ?>, v<?php echo (int)$doc['doc_version']; ?>)<br>
                Assoc: <strong><?php echo s($oq['doc_assoc_status']); ?></strong>
                <?php if (!empty($doc['pluginfile_url'])): ?>
                    · <a href="<?php echo s($doc['pluginfile_url']); ?>" target="_blank" rel="noopener">📄 Open Archived PDF</a>
                <?php endif; ?>
            </div>
            <div class="sq-meta-item">
                <strong>Classification</strong><br>
                Topic: <?php echo s($oq['topic']); ?> → <?php echo s($oq['subtopic']); ?><br>
                <?php echo s($oq['question_type']); ?> · <?php echo s($oq['difficulty']); ?>
            </div>
            <div class="sq-meta-item">
                <strong>Grounding &amp; Learning Objective</strong><br>
                Chunk: <?php echo s($oq['chunk_id'] ?? '—'); ?> · Pages: <?php echo s(!empty($oq['pages']) ? implode(', ', $oq['pages']) : '—'); ?><br>
                LO: <?php echo s($oq['learning_objective'] ?: '—'); ?>
            </div>
        </div>
    </div>

    <!-- Section 3 -->
    <div class="sq-card">
        <h4 style="margin-top:0;">3. Consolidated Student Challenges (<?php echo count($challenges); ?>)</h4>
        <?php if (empty($challenges)): ?>
            <p class="text-muted">No attached challenges recorded yet.</p>
        <?php else: ?>
            <div class="sq-table-wrap">
                <table class="sq-tbl">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Quiz &amp; Slot</th>
                            <th>Mode</th>
                            <th>Reason</th>
                            <th>Student Selected Option / Snapshot</th>
                            <th>Student Explanation</th>
                            <th>Submitted</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($challenges as $c): ?>
                            <tr>
                                <td><?php echo s($c['student_name']); ?><br><small class="text-muted">uid=<?php echo (int)$c['user_id']; ?></small></td>
                                <td><?php echo s($c['quiz_name']); ?><br><small>Attempt #<?php echo (int)$c['quiz_attempt_id']; ?> · Slot <?php echo (int)$c['slot_number']; ?></small></td>
                                <td><span class="sq-badge" style="background:#eef2f7;"><?php echo s($c['source_mode']); ?></span><?php if ($c['original_flagged']): ?> ⚑<?php endif; ?></td>
                                <td><strong><?php echo s($c['reason_label']); ?></strong></td>
                                <td>
                                    <?php if ($c['was_unanswered']): ?>
                                        <em>Unanswered</em>
                                    <?php else: ?>
                                        Option <?php echo $c['original_canonical_index'] !== null ? ($letters[$c['original_canonical_index']] ?? '?') : '?'; ?>:
                                        <?php echo s(mb_substr((string)$c['original_selected_text'], 0, 80, 'UTF-8')); ?>
                                    <?php endif; ?>
                                    <br><small>Orig mark: <?php echo $c['original_awarded_marks'] !== null ? number_format((float)$c['original_awarded_marks'], 2) : '—'; ?> (<?php echo s($c['original_grading_state'] ?: ''); ?>)
                                    <?php if ($c['revised_awarded_marks'] !== null): ?>
                                        → <strong>Revised: <?php echo number_format((float)$c['revised_awarded_marks'], 2); ?></strong>
                                    <?php endif; ?></small>
                                </td>
                                <td><?php echo s($c['explanation'] ?: '—'); ?></td>
                                <td><?php echo userdate((int)$c['timecreated'], '%d %b %Y %H:%M'); ?></td>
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
                <h4 style="margin:0;">4. AI Source-Grounded Reevaluation Analysis</h4>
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
                <div class="alert alert-danger" style="margin-top:10px;overflow-wrap:anywhere;">
                    <strong>AI Investigation Error:</strong> <?php echo s($rv['ai_error']); ?>
                </div>
            <?php endif; ?>

            <?php if (empty($rv['ai_verdict']) || $rv['ai_verdict'] === 'failed'): ?>
                <p style="margin-top:12px;color:#666;">
                    AI reevaluation status: <strong><?php echo s($rv['status_label']); ?></strong>.
                    Click "Run AI Audit (Sync)" or "Queue Async" above (Job ID: <?php echo s($rv['ai_job_id'] ?: '—'); ?>).
                </p>
            <?php else: ?>
                <div class="sq-table-wrap" style="margin-top:12px;">
                    <table class="sq-tbl">
                        <tr><th>AI Verdict</th><td><span class="sq-badge" style="<?php echo $badge_for_status($rv['ai_verdict']); ?>"><?php echo s(strtoupper($rv['ai_verdict'])); ?></span></td></tr>
                        <tr><th>Defect Categories</th><td><?php echo s(!empty($rv['ai_defect_categories']) ? implode(', ', $rv['ai_defect_categories']) : '—'); ?></td></tr>
                        <tr><th>AI Blind-Solved Index(es)</th><td><?php
                            $sidx = array_map(static fn($x) => ($letters[$x] ?? $x) . " ({$x})", $rv['ai_solved_indices'] ?? []);
                            echo s(!empty($sidx) ? implode(', ', $sidx) : 'None defensible');
                        ?></td></tr>
                        <tr><th>Original Key Assessment</th><td><?php echo s($rv['ai_original_key_assessment'] ?: '—'); ?></td></tr>
                        <tr><th>Source Grounding</th><td><?php echo s($rv['ai_grounding_assessment'] ?: '—'); ?></td></tr>
                        <tr><th>Academic Justification</th><td><?php echo s($rv['ai_justification'] ?: '—'); ?></td></tr>
                        <tr><th>Proposed Resolution</th><td><strong><?php echo s($rv['ai_proposed_resolution'] ?: '—'); ?></strong> (Regrading compatible: <?php echo $rv['ai_regrading_compatible'] === true ? 'Yes' : ($rv['ai_regrading_compatible'] === false ? 'No' : '—'); ?>)</td></tr>
                        <tr><th>Confidence &amp; Model</th><td><?php echo s($rv['ai_confidence_note'] ?: '—'); ?><br><small class="text-muted">Provider: <?php echo s($rv['ai_provider'] ?: '—'); ?> · Model: <?php echo s($rv['ai_model'] ?: '—'); ?></small></td></tr>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="sq-card">
            <h4 style="margin-top:0;">5. Verified Archived-PDF Source Excerpts</h4>
            <?php if (empty($rv['ai_source_excerpts'])): ?>
                <p class="text-muted">No verified source excerpts recorded yet.</p>
            <?php else: ?>
                <?php foreach ($rv['ai_source_excerpts'] as $ex): ?>
                    <div style="border-left:4px solid #3b82f6;background:#f8fafc;padding:10px 12px;margin-bottom:10px;border-radius:4px;overflow-wrap:anywhere;">
                        <div style="font-size:12px;font-weight:700;color:#1e40af;">Page <?php echo (int)($ex['page'] ?? 0); ?></div>
                        <blockquote style="margin:4px 0 0;font-size:13px;color:#1f2937;">“<?php echo s($ex['excerpt'] ?? ($ex['quote'] ?? '')); ?>”</blockquote>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Section 6 -->
    <div class="sq-card">
        <h4 style="margin-top:0;">6. Proposed Corrected Version / Replacement Question &amp; Validation Check</h4>
        <?php if (empty($prop)): ?>
            <p class="text-muted">No replacement or revised text payload was proposed by AI (or question was judged valid / uncertain). Expand the editor below if manual edits are needed.</p>
        <?php else: ?>
            <div style="padding:12px;background:#f8f9fa;border-radius:6px;overflow-wrap:anywhere;">
                <p><strong>Proposed Stem:</strong> <?php echo s($prop['question'] ?? ''); ?></p>
                <ol type="A" style="margin-bottom:8px;">
                    <?php foreach ((array)($prop['options'] ?? []) as $oi => $otext): ?>
                        <li style="<?php echo ((int)($prop['correct'] ?? -1) === $oi) ? 'font-weight:700;color:#065f46;' : ''; ?>">
                            <?php echo s($otext); ?> <?php echo ((int)($prop['correct'] ?? -1) === $oi) ? '✓' : ''; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <p style="margin:4px 0;"><strong>Proposed Explanation:</strong> <?php echo s($prop['explanation'] ?? ''); ?></p>
                <?php if (!empty($valres)): ?>
                    <div style="margin-top:8px;font-size:12px;color:#374151;">
                        <strong>Step 4/5 Validation:</strong>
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
    </div>

    <!-- Section 7 -->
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

            <div class="sq-table-wrap">
                <table class="sq-tbl" id="sq-impact-table">
                    <thead>
                        <tr>
                            <th>Resolution Policy</th>
                            <th>Compatible?</th>
                            <th>Score Increases</th>
                            <th>Score Decreases</th>
                            <th>Unchanged</th>
                            <th>Unanswered</th>
                            <th>Evidence Effect</th>
                            <th>Consequence</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($impact['policy_simulations'] as $pkey => $sim): ?>
                            <tr data-policy="<?php echo s($pkey); ?>">
                                <td><code><?php echo s($pkey); ?></code><br><small><?php echo s(regrading_service::ALL_POLICIES[$pkey] ?? $pkey); ?></small></td>
                                <td class="sq-sim-compat"><?php echo $sim['compatible'] ? '<span style="color:#065f46;font-weight:700;">Yes</span>' : '<span style="color:#b91c1c;">No</span><br><small>' . s($sim['incompatibility_reason']) . '</small>'; ?></td>
                                <td class="sq-sim-inc"><?php echo (int)$sim['score_increases_count']; ?></td>
                                <td class="sq-sim-dec"><?php echo (int)$sim['score_decreases_count']; ?></td>
                                <td class="sq-sim-unc"><?php echo (int)$sim['score_unchanged_count']; ?></td>
                                <td class="sq-sim-una"><?php echo (int)$sim['unanswered_unchanged_count']; ?></td>
                                <td class="sq-sim-ev">Eligible: <?php echo (int)$sim['evidence_eligible_count']; ?><br>Excluded: <?php echo (int)$sim['evidence_excluded_count']; ?></td>
                                <td class="sq-sim-note"><small><?php echo s($sim['consequence_note']); ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- Section 8 & Section 9: Verdict-Aware Primary Recommendation + Progressive Disclosure -->
    <div class="sq-card">
        <h4 style="margin-top:0;">8 &amp; 9. Instructor Review Decision, Question Editor &amp; Historical Resolution</h4>
        <?php if (!$can_manage_bank): ?>
            <div class="alert alert-info">You have read-only review access; modifying question versions or regrading requires <code>local/studyquestai:managequestionbank</code>.</div>
        <?php else: ?>
            <div class="sq-rec-box" style="background:<?php echo $guidance['badge_bg']; ?>22;border-color:<?php echo $guidance['badge_fg']; ?>55;">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                    <strong style="color:<?php echo $guidance['badge_fg']; ?>;"><?php echo s($guidance['headline']); ?></strong>
                    <span class="sq-badge" style="background:<?php echo $guidance['badge_bg']; ?>;color:<?php echo $guidance['badge_fg']; ?>;">
                        Recommended Action: <?php echo s(question_correction_service::ALL_DECISIONS[$guidance['decision']] ?? $guidance['decision']); ?>
                    </span>
                </div>
                <p style="margin:6px 0 0;font-size:13px;color:#374151;"><?php echo s($guidance['summary']); ?></p>
                <div id="sq-live-impact-pill" style="margin-top:8px;font-size:12.5px;color:#1e3a8a;background:#eff6ff;padding:6px 10px;border-radius:6px;">
                    Live Historical Preview matches active selection below.
                </div>
            </div>

            <form method="post" id="sq-decision-form">
                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                <input type="hidden" name="op" value="apply_decision">
                <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">

                <div style="margin-bottom:12px;">
                    <label style="font-weight:600;display:block;margin-bottom:4px;">Action to Apply *</label>
                    <select name="decision" id="sq-decision-select" class="form-control" required>
                        <?php foreach (question_correction_service::ALL_DECISIONS as $dkey => $dlbl): ?>
                            <?php if ($dkey === question_correction_service::DECISION_REINVESTIGATE) continue; ?>
                            <option value="<?php echo s($dkey); ?>" <?php echo ($guidance['decision'] === $dkey) ? 'selected' : ''; ?>>
                                <?php echo s($dlbl . ($guidance['decision'] === $dkey ? ' (Recommended)' : '')); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if ($guidance['show_multi'] || !empty($rv['ai_solved_indices'])): ?>
                    <div id="sq-multi-indices-panel" style="margin-bottom:12px;padding:10px;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;">
                        <label style="font-weight:600;display:block;margin-bottom:4px;">Accepted Answer Indices (for <code>accept_multiple_answers</code>):</label>
                        <?php foreach ($letters as $li => $let): ?>
                            <label style="margin-right:14px;">
                                <input type="checkbox" class="sq-preview-trigger sq-acc-idx" name="accepted_answer_indices[]" value="<?php echo $li; ?>"
                                    <?php echo in_array($li, $rv['ai_solved_indices'] ?? [], true) ? 'checked' : ''; ?>>
                                Option <?php echo $let; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div style="margin-bottom:12px;">
                    <label style="font-weight:600;display:block;margin-bottom:4px;">Historical Regrading &amp; Evidence Policy</label>
                    <select name="resolution_policy" id="sq-policy-select" class="form-control sq-preview-trigger">
                        <option value="">-- Recommended default for chosen decision --</option>
                        <?php foreach (regrading_service::ALL_POLICIES as $pk => $pl):
                            $is_rec = ($pk === $guidance['policy']);
                        ?>
                            <option value="<?php echo s($pk); ?>" <?php echo $is_rec ? 'selected' : ''; ?>>
                                <?php echo s(($is_rec ? '★ Recommended: ' : '') . "{$pl} ({$pk})"); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="margin-bottom:12px;">
                    <label style="font-weight:600;display:block;margin-bottom:4px;">
                        Instructor Rationale <?php echo $guidance['rationale_req'] ? '*' : '<small class="text-muted">(Required for quarantine, retire, reject, defer, or overriding AI)</small>'; ?>
                    </label>
                    <textarea name="rationale" rows="3" class="form-control" placeholder="Record academic reasoning grounded in the source PDF..."><?php echo s($rv['teacher_rationale'] ?? ''); ?></textarea>
                </div>

                <!-- Progressive Disclosure: Advanced Options & Manual Question Editor -->
                <details class="sq-details" <?php echo ($guidance['prefill_edit'] && in_array($guidance['scenario'], ['B', 'C', 'E', 'F'], true)) ? 'open' : ''; ?>>
                    <summary>Advanced Options &amp; Question / Key Editor (Optional overrides, Quarantine scope, Metadata &amp; Wording)</summary>
                    <div style="margin-top:12px;">
                        <?php if (!$guidance['show_multi'] && empty($rv['ai_solved_indices'])): ?>
                            <div style="margin-bottom:10px;">
                                <label style="font-weight:600;display:block;margin-bottom:4px;">Accepted Answer Indices (for <code>accept_multiple_answers</code>)</label>
                                <?php foreach ($letters as $li => $let): ?>
                                    <label style="margin-right:12px;">
                                        <input type="checkbox" class="sq-preview-trigger sq-acc-idx" name="accepted_answer_indices[]" value="<?php echo $li; ?>">
                                        Option <?php echo $let; ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <div style="display:flex;gap:14px;flex-wrap:wrap;margin-bottom:12px;">
                            <div style="flex:1 1 200px;">
                                <label style="font-weight:600;display:block;margin-bottom:4px;">Quarantine Scope</label>
                                <select name="quarantine_scope" class="form-control form-control-sm">
                                    <option value="global">Global across course</option>
                                    <option value="document">This document association only</option>
                                </select>
                            </div>
                            <div style="flex:1 1 200px;">
                                <label style="font-weight:600;display:block;margin-bottom:4px;">If Rejecting Proposal</label>
                                <select name="rejection_outcome" class="form-control form-control-sm">
                                    <option value="valid">Keep question active (valid)</option>
                                    <option value="quarantine">Quarantine &amp; exclude evidence</option>
                                </select>
                            </div>
                        </div>

                        <div style="background:#fff;padding:12px;border:1px solid #e5e7eb;border-radius:6px;">
                            <label style="font-weight:700;display:block;margin-bottom:8px;">
                                <input type="checkbox" id="sq-include-edited" name="include_edited_question" value="1" <?php echo $guidance['prefill_edit'] ? 'checked' : ''; ?>>
                                Apply Question / Metadata / Key Payload Below (pre-filled from AI or Original)
                            </label>

                            <label style="font-size:12px;font-weight:600;">Question Stem</label>
                            <textarea name="edit_question" id="sq-edit-question" rows="2" class="form-control sq-preview-trigger" style="margin-bottom:6px;"><?php echo s($pre_stem); ?></textarea>

                            <?php for ($j = 0; $j < 4; $j++): ?>
                                <label style="font-size:12px;font-weight:600;">Option <?php echo $letters[$j]; ?></label>
                                <input type="text" name="edit_opt_<?php echo $j; ?>" class="form-control form-control-sm sq-edit-opt sq-preview-trigger" style="margin-bottom:4px;" value="<?php echo s($pre_opts[$j] ?? ''); ?>">
                            <?php endfor; ?>

                            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;">
                                <div style="flex:1 1 130px;">
                                    <label style="font-size:12px;font-weight:600;">Correct Index</label>
                                    <select name="edit_correct" id="sq-edit-correct" class="form-control form-control-sm sq-preview-trigger">
                                        <?php foreach ($letters as $li => $let): ?>
                                            <option value="<?php echo $li; ?>" <?php echo ($pre_correct === $li) ? 'selected' : ''; ?>><?php echo $let . " ({$li})"; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div style="flex:1 1 130px;">
                                    <label style="font-size:12px;font-weight:600;">Question Type</label>
                                    <input type="text" name="edit_question_type" class="form-control form-control-sm" value="<?php echo s($pre_qtype); ?>">
                                </div>
                                <div style="flex:1 1 130px;">
                                    <label style="font-size:12px;font-weight:600;">Difficulty</label>
                                    <input type="text" name="edit_difficulty" class="form-control form-control-sm" value="<?php echo s($pre_diff); ?>">
                                </div>
                            </div>

                            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;">
                                <div style="flex:1 1 180px;">
                                    <label style="font-size:12px;font-weight:600;">Topic</label>
                                    <input type="text" name="edit_topic" class="form-control form-control-sm" value="<?php echo s($pre_topic); ?>">
                                </div>
                                <div style="flex:1 1 180px;">
                                    <label style="font-size:12px;font-weight:600;">Subtopic</label>
                                    <input type="text" name="edit_subtopic" class="form-control form-control-sm" value="<?php echo s($pre_subtopic); ?>">
                                </div>
                            </div>

                            <label style="font-size:12px;font-weight:600;margin-top:6px;display:block;">Learning Objective</label>
                            <input type="text" name="edit_learning_objective" class="form-control form-control-sm" value="<?php echo s($pre_lo); ?>">

                            <label style="font-size:12px;font-weight:600;margin-top:6px;display:block;">Explanation</label>
                            <textarea name="edit_explanation" rows="2" class="form-control form-control-sm"><?php echo s($pre_expl); ?></textarea>
                        </div>
                    </div>
                </details>

                <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:14px;">
                    <button type="submit" class="btn btn-success">✔ <?php echo s($guidance['button_label']); ?></button>
                </div>
            </form>

            <?php if (!empty($rv['resolution_policy'])): ?>
                <form method="post" style="margin-top:10px;display:inline-block;">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="rerun_regrade">
                    <input type="hidden" name="qreview_id" value="<?php echo (int)$rv['qreview_id']; ?>">
                    <button type="submit" class="btn btn-sm btn-outline-primary">↻ Re-check / Reconcile Deferred Regrades</button>
                </form>
            <?php endif; ?>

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
        <?php endif; ?>
    </div>

    <!-- Section 10 -->
    <div class="sq-card">
        <h4 style="margin-top:0;">10. Regrading Summary &amp; Immutable Audit Log</h4>
        <p style="font-size:13px;">
            Regrading Status: <strong><?php echo s($rv['regrading_status']); ?></strong> ·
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

        <div class="sq-table-wrap">
            <table class="sq-tbl">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Actor</th>
                        <th>Action</th>
                        <th>Status Transition</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($audit as $ar): ?>
                        <tr>
                            <td style="white-space:nowrap;"><?php echo userdate((int)$ar['timecreated'], '%d %b %Y %H:%M:%S'); ?></td>
                            <td><?php echo s($ar['actor_name']); ?></td>
                            <td><code><?php echo s($ar['action']); ?></code></td>
                            <td><?php echo s(($ar['old_status'] ?: '—') . ' → ' . ($ar['new_status'] ?: '—')); ?></td>
                            <td><small><code><?php echo s($ar['details'] ? json_encode($ar['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '—'); ?></code></small></td>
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

    <!-- Accurate Step 9I KPI Strip -->
    <div class="sq-kpi-grid" id="sq-kpi-grid">
        <div class="sq-kpi">
            <div class="num" id="kpi-total-reviews"><?php echo (int)$summary['total_reviews']; ?></div>
            <div class="lbl">Consolidated Reviews</div>
            <div class="sub">Unresolved: <strong><?php echo (int)$summary['unresolved_count']; ?></strong> · Challenges: <?php echo (int)$summary['total_challenges']; ?></div>
        </div>
        <div class="sq-kpi">
            <div class="num" id="kpi-pending-ai"><?php echo (int)$summary['pending_ai']; ?></div>
            <div class="lbl">Pending / In Queue</div>
            <div class="sub">Not queued: <?php echo (int)$summary['submitted_not_queued']; ?> · Queued: <?php echo (int)$summary['queued_count']; ?> · Running: <?php echo (int)$summary['in_progress_count']; ?> · Retry: <?php echo (int)$summary['retry_scheduled_count']; ?></div>
        </div>
        <div class="sq-kpi">
            <div class="num" id="kpi-awaiting"><?php echo (int)$summary['awaiting_teacher_approval']; ?></div>
            <div class="lbl">Awaiting Teacher Approval</div>
            <div class="sub">Failed: <?php echo (int)$summary['failed_count']; ?> · Deferred: <?php echo (int)$summary['deferred']; ?></div>
        </div>
        <div class="sq-kpi">
            <div class="num" id="kpi-verdicts"><?php echo (int)$summary['ai_verdict_defective']; ?> / <?php echo (int)$summary['ai_verdict_valid']; ?></div>
            <div class="lbl">AI Defective / Valid</div>
            <div class="sub">Uncertain: <?php echo (int)$summary['ai_verdict_uncertain']; ?></div>
        </div>
        <div class="sq-kpi">
            <div class="num" id="kpi-resolved"><?php echo (int)$summary['resolved']; ?></div>
            <div class="lbl">Resolved Reviews</div>
            <div class="sub">Verified: <?php echo (int)$summary['confirmed_valid']; ?> · Corrected: <?php echo (int)$summary['corrected_count']; ?> · Invalidated: <?php echo (int)$summary['invalidated_count']; ?></div>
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
            </div>
            <div style="display:flex;gap:8px;align-items:center;">
                <form method="post" style="display:inline;">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="process_queue_now">
                    <button type="submit" class="btn btn-xs btn-outline-primary">↻ Dispatch Due Jobs Now</button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- Course Investigation Mode & Concurrency Config (Collapsed unless expanded) -->
    <?php if ($can_manage_bank): ?>
        <div class="sq-card">
            <details class="sq-details" style="margin-top:0;background:#fff;border:none;padding:0;">
                <summary>⚙️ Investigation Automation &amp; Priority Queue Settings (Current: <?php echo s(ucfirst((string)$inv_cfg['investigation_mode'])); ?> Mode, Concurrency <?php echo (int)$inv_cfg['max_concurrent_jobs']; ?>)</summary>
                <form method="post" style="margin-top:12px;padding-top:12px;border-top:1px solid #e5e7eb;">
                    <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                    <input type="hidden" name="op" value="save_investigation_settings">
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin-bottom:10px;">
                        <div>
                            <label style="font-size:12px;font-weight:600;">Investigation Mode</label>
                            <select name="investigation_mode" class="form-control form-control-sm">
                                <option value="manual" <?php echo ($inv_cfg['investigation_mode'] === 'manual') ? 'selected' : ''; ?>>Manual (Default)</option>
                                <option value="automatic" <?php echo ($inv_cfg['investigation_mode'] === 'automatic') ? 'selected' : ''; ?>>Automatic (AI Investigate Only, Never Auto-Approve)</option>
                            </select>
                        </div>
                        <div>
                            <label style="font-size:12px;font-weight:600;">Max Concurrent Jobs (1–5)</label>
                            <input type="number" name="max_concurrent_jobs" min="1" max="5" class="form-control form-control-sm" value="<?php echo (int)$inv_cfg['max_concurrent_jobs']; ?>">
                        </div>
                        <div>
                            <label style="font-size:12px;font-weight:600;">Max Retry Attempts (1–5)</label>
                            <input type="number" name="max_retry_attempts" min="1" max="5" class="form-control form-control-sm" value="<?php echo (int)$inv_cfg['max_retry_attempts']; ?>">
                        </div>
                        <div>
                            <label style="font-size:12px;font-weight:600;">Daily Job Cap</label>
                            <input type="number" name="daily_job_limit" min="1" max="1000" class="form-control form-control-sm" value="<?php echo (int)$inv_cfg['daily_job_limit']; ?>">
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

    <!-- Complete Filter Bar -->
    <div class="sq-card">
        <h4 style="margin-top:0;">Filter &amp; Sort Consolidated Review Queue</h4>
        <form method="get" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
            <input type="hidden" name="courseid" value="<?php echo (int)$course_id; ?>">
            <div>
                <label style="font-size:12px;">Status</label>
                <select name="status" class="form-control form-control-sm">
                    <option value="">All Statuses</option>
                    <option value="unresolved" <?php echo ($filters['status'] === 'unresolved') ? 'selected' : ''; ?>>All Unresolved</option>
                    <option value="pending_investigation" <?php echo ($filters['status'] === 'pending_investigation') ? 'selected' : ''; ?>>Pending / Queued / Running</option>
                    <option value="needs_teacher_action" <?php echo ($filters['status'] === 'needs_teacher_action') ? 'selected' : ''; ?>>Needs Teacher Action</option>
                    <option value="resolved" <?php echo ($filters['status'] === 'resolved') ? 'selected' : ''; ?>>All Resolved</option>
                    <?php foreach (challenge_service::STATUS_LABELS as $sk => $sl): ?>
                        <option value="<?php echo s($sk); ?>" <?php echo ($filters['status'] === $sk) ? 'selected' : ''; ?>><?php echo s($sl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="font-size:12px;">Source Document</label>
                <select name="document_id" class="form-control form-control-sm" style="max-width:220px;">
                    <option value="0">All Documents</option>
                    <?php foreach ($docs as $d): ?>
                        <option value="<?php echo (int)$d->id; ?>" <?php echo ((int)$filters['document_id'] === (int)$d->id) ? 'selected' : ''; ?>>
                            <?php echo s(rawurldecode((string)$d->filename) . ' (v' . $d->doc_version . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="font-size:12px;">AI Verdict</label>
                <select name="ai_verdict" class="form-control form-control-sm">
                    <option value="">All</option>
                    <?php foreach (['valid', 'defective', 'uncertain', 'failed'] as $av): ?>
                        <option value="<?php echo s($av); ?>" <?php echo ($filters['ai_verdict'] === $av) ? 'selected' : ''; ?>><?php echo s(ucfirst($av)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="font-size:12px;">Reason</label>
                <select name="reason" class="form-control form-control-sm" style="max-width:170px;">
                    <option value="">All Reasons</option>
                    <?php foreach (challenge_service::ALL_STORED_REASONS as $rk => $rl): ?>
                        <option value="<?php echo s($rk); ?>" <?php echo ($filters['reason'] === $rk) ? 'selected' : ''; ?>><?php echo s($rl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="font-size:12px;">Regrade State</label>
                <select name="regrading_status" class="form-control form-control-sm">
                    <option value="">All</option>
                    <?php foreach (['not_needed', 'completed', 'partial_deferred', 'deferred_active'] as $rgs): ?>
                        <option value="<?php echo s($rgs); ?>" <?php echo ($filters['regrading_status'] === $rgs) ? 'selected' : ''; ?>><?php echo s($rgs); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="font-size:12px;">Topic</label>
                <input type="text" name="topic" class="form-control form-control-sm" value="<?php echo s($filters['topic']); ?>" placeholder="Search topic...">
            </div>
            <div>
                <label style="font-size:12px;">Min Challenges</label>
                <input type="number" name="min_challenges" min="0" class="form-control form-control-sm" style="width:82px;" value="<?php echo (int)$filters['min_challenges']; ?>">
            </div>
            <div>
                <label style="font-size:12px;">Sort</label>
                <select name="sort" class="form-control form-control-sm">
                    <option value="priority" <?php echo ($filters['sort'] === 'priority') ? 'selected' : ''; ?>>Priority (Highest First)</option>
                    <option value="challenges" <?php echo ($filters['sort'] === 'challenges') ? 'selected' : ''; ?>>Most Challenged</option>
                    <option value="students" <?php echo ($filters['sort'] === 'students') ? 'selected' : ''; ?>>Most Distinct Students</option>
                    <option value="newest" <?php echo ($filters['sort'] === 'newest') ? 'selected' : ''; ?>>Newest First</option>
                    <option value="oldest" <?php echo ($filters['sort'] === 'oldest') ? 'selected' : ''; ?>>Oldest First</option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                <a class="btn btn-sm btn-outline-secondary" href="<?php echo (new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id]))->out(false); ?>">Reset</a>
            </div>
        </form>
    </div>

    <!-- Bulk Investigation Actions + Consolidated Reviews Table -->
    <div class="sq-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:10px;">
            <h4 style="margin:0;">Consolidated Question Reviews (<?php echo count($reviews); ?>)</h4>
            <div style="font-size:12px;color:#555;" id="sq-selection-counter">
                Selected: <strong>0</strong> (0 eligible) · Pending backlog: <strong><?php echo (int)$summary['submitted_not_queued']; ?></strong> · Failed: <strong><?php echo (int)$summary['failed_count']; ?></strong>
            </div>
        </div>

        <form method="post" id="sq-bulk-queue-form">
            <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
            <input type="hidden" name="op" id="sq-bulk-op" value="queue_selected">

            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px;padding:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;">
                <button type="button" id="sq-select-all-btn" class="btn btn-sm btn-outline-secondary">Select All Visible</button>
                <button type="button" id="sq-clear-sel-btn" class="btn btn-sm btn-outline-secondary">Clear Selection</button>
                <button type="submit" name="op" value="queue_selected" id="sq-queue-sel-btn" class="btn btn-sm btn-primary"
                    onclick="return confirm('Queue AI source-grounded investigation for the selected eligible review(s)? Note: AI never auto-approves verdicts or modifies grades.');">
                    🚀 Queue Selected Investigations
                </button>
                <button type="submit" name="op" value="queue_all_pending" class="btn btn-sm btn-outline-primary"
                    <?php echo ((int)$summary['submitted_not_queued'] === 0) ? 'disabled' : ''; ?>
                    onclick="return confirm('Queue AI investigation for all <?php echo (int)$summary['submitted_not_queued']; ?> pending consolidated review(s) in priority order?');">
                    Queue All Pending Investigations (<?php echo (int)$summary['submitted_not_queued']; ?>)
                </button>
                <button type="submit" name="op" value="retry_failed" class="btn btn-sm btn-outline-danger"
                    <?php echo ((int)$summary['failed_count'] === 0) ? 'disabled' : ''; ?>
                    onclick="return confirm('Retry selected failed investigation(s) (or all failed if none selected)?');">
                    ↻ Retry Selected Failed Investigations (<?php echo (int)$summary['failed_count']; ?>)
                </button>
            </div>

            <?php if (empty($reviews)): ?>
                <p class="text-muted">No question reviews match the active filters.</p>
            <?php else: ?>
                <div class="sq-table-wrap">
                    <table class="sq-tbl">
                        <thead>
                            <tr>
                                <th style="width:34px;text-align:center;"><input type="checkbox" id="sq-master-chk" aria-label="Select all visible reviews"></th>
                                <th>ID</th>
                                <th>Question &amp; Document</th>
                                <th>Topic</th>
                                <th>Challenges</th>
                                <th>Reasons &amp; Priority</th>
                                <th>AI Verdict / Queue</th>
                                <th>Status / Regrade</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reviews as $rv): ?>
                                <tr>
                                    <td style="text-align:center;">
                                        <input type="checkbox" class="sq-row-chk" name="qreview_ids[]" value="<?php echo (int)$rv['qreview_id']; ?>"
                                            data-eligible="<?php echo !empty($rv['queue_eligible']) ? '1' : '0'; ?>"
                                            data-retryable="<?php echo !empty($rv['retry_eligible']) ? '1' : '0'; ?>">
                                    </td>
                                    <td>#<?php echo (int)$rv['qreview_id']; ?><br><small>R<?php echo (int)$rv['review_round']; ?></small></td>
                                    <td style="min-width:210px;">
                                        <strong>Q#<?php echo (int)$rv['question_id']; ?> v<?php echo (int)$rv['version_num']; ?></strong>:
                                        <?php echo s(mb_substr($rv['question_text'], 0, 120, 'UTF-8')); ?>...
                                        <br><small class="text-muted"><?php echo s($rv['display_filename'] ?? rawurldecode((string)$rv['document_filename'])); ?> (doc v<?php echo (int)$rv['doc_version']; ?>)</small>
                                    </td>
                                    <td><?php echo s($rv['topic']); ?><br><small class="text-muted"><?php echo s($rv['subtopic']); ?></small></td>
                                    <td><strong><?php echo (int)$rv['challenge_count']; ?></strong><br><small><?php echo (int)$rv['distinct_student_count']; ?> student(s)</small></td>
                                    <td><?php echo s(implode(', ', array_keys($rv['reported_reasons']))); ?><br><small>Priority: <strong><?php echo number_format((float)$rv['priority_score'], 2); ?></strong></small></td>
                                    <td>
                                        <?php if ($rv['ai_verdict']): ?>
                                            <span class="sq-badge" style="<?php echo $badge_for_status($rv['ai_verdict']); ?>"><?php echo s($rv['ai_verdict']); ?></span>
                                            <?php if (!empty($rv['ai_defect_categories'])): ?>
                                                <br><small><?php echo s(implode(', ', $rv['ai_defect_categories'])); ?></small>
                                            <?php endif; ?>
                                        <?php elseif (!empty($rv['job_status'])): ?>
                                            <span class="sq-badge" style="<?php echo $badge_for_status($rv['job_status']); ?>"><?php echo s($rv['job_status']); ?></span>
                                            <br><small>Attempt <?php echo (int)$rv['attempt_count']; ?>/<?php echo (int)$rv['max_attempts']; ?></small>
                                        <?php else: ?>
                                            <span class="text-muted">Not queued</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="sq-badge" style="<?php echo $badge_for_status($rv['review_status']); ?>"><?php echo s($rv['status_label']); ?></span>
                                        <br><small>Regrade: <?php echo s($rv['regrading_status']); ?></small>
                                    </td>
                                    <td>
                                        <a class="btn btn-sm btn-primary" href="<?php echo (new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id, 'qreviewid' => (int)$rv['qreview_id']]))->out(false); ?>">Inspect →</a>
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
                        <div class="sq-table-wrap">
                            <table class="sq-tbl">
                                <thead>
                                    <tr>
                                        <th>Sel</th>
                                        <th>Student</th>
                                        <th>Quiz / Attempt / Slot</th>
                                        <th>Question &amp; Document</th>
                                        <th>Outcome / Evidence</th>
                                        <th>Quick Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($unconfirmed_flags as $fl): ?>
                                        <tr>
                                            <td><input type="checkbox" name="response_ids[]" value="<?php echo (int)$fl['response_id']; ?>"></td>
                                            <td><?php echo s($fl['student_name']); ?></td>
                                            <td><?php echo s($fl['quiz_name']); ?><br><small>Att #<?php echo (int)$fl['quiz_attempt_id']; ?> · Slot <?php echo (int)$fl['slot_number']; ?></small></td>
                                            <td>
                                                <strong>Q#<?php echo (int)$fl['question_id']; ?> v<?php echo (int)$fl['version_num']; ?>:</strong>
                                                <?php echo s(mb_substr((string)$fl['question_text'], 0, 110, 'UTF-8')); ?>...
                                                <br><small class="text-muted"><?php echo s(rawurldecode((string)($fl['document_filename'] ?: 'Unmapped'))); ?></small>
                                            </td>
                                            <td><?php echo s($fl['response_outcome']); ?> (<?php echo $fl['awarded_marks'] !== null ? number_format((float)$fl['awarded_marks'], 2) : '—'; ?>)<br><small>Evidence: <strong><?php echo s($fl['evidence_status']); ?></strong></small></td>
                                            <td>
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
        var selBtn = document.getElementById('sq-select-all-btn');
        var clrBtn = document.getElementById('sq-clear-sel-btn');
        var cntEl = document.getElementById('sq-selection-counter');
        var pendingBacklog = <?php echo (int)$summary['submitted_not_queued']; ?>;
        var failedCount = <?php echo (int)$summary['failed_count']; ?>;

        function updateCounter() {
            var checked = rows.filter(function (c) { return c.checked; });
            var elig = checked.filter(function (c) { return c.getAttribute('data-eligible') === '1'; }).length;
            if (cntEl) {
                cntEl.innerHTML = 'Selected: <strong>' + checked.length + '</strong> (' + elig + ' eligible) · Pending backlog: <strong>' + pendingBacklog + '</strong> · Failed: <strong>' + failedCount + '</strong>';
            }
            if (master && rows.length > 0) {
                master.checked = (checked.length === rows.length);
            }
        }
        rows.forEach(function (c) { c.addEventListener('change', updateCounter); });
        if (master) {
            master.addEventListener('change', function () {
                rows.forEach(function (c) { c.checked = master.checked; });
                updateCounter();
            });
        }
        if (selBtn) {
            selBtn.addEventListener('click', function () {
                rows.forEach(function (c) { c.checked = true; });
                updateCounter();
            });
        }
        if (clrBtn) {
            clrBtn.addEventListener('click', function () {
                rows.forEach(function (c) { c.checked = false; });
                updateCounter();
            });
        }
        updateCounter();

        // Bounded live polling ONLY while background jobs remain queued/running/retry_scheduled!
        var activeTotal = <?php echo (int)$telemetry['active_total']; ?>;
        if (activeTotal > 0) {
            var pollUrl = <?php echo json_encode($api_url); ?> + '?action=queue_status&course_id=' + <?php echo (int)$course_id; ?>;
            var pollsLeft = 30;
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
                        var el = document.getElementById('sq-live-counts');
                        if (el) {
                            el.textContent = 'Running: ' + tel.running + ' · Queued: ' + tel.queued + ' · Retry Scheduled: ' + tel.retry_scheduled;
                        }
                        if (tel.active_total === 0) {
                            clearInterval(iv);
                            location.reload();
                        }
                    })
                    .catch(function () {});
            }, 4000);
        }
    })();
    </script>
<?php
}
echo '</div>';
echo $OUTPUT->footer();
