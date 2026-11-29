<?php
/**
 * Dedicated Student Question Challenge / Flag Confirmation Page (Step 9B).
 *
 * Displays question text, options, student's submitted answer (if any), original
 * grading outcome & right answer strictly subject to Moodle review options,
 * and allows submitting a structured challenge or dismissing a revisit flag.
 *
 * @package    local_studyquestai
 */

require_once('../../config.php');

use local_studyquestai\local\challenge_service;

require_login();

$attempt_id = required_param('attemptid', PARAM_INT);
$slot       = required_param('slot', PARAM_INT);
$returnurl_raw = optional_param('returnurl', '', PARAM_LOCALURL);

$attempt = $DB->get_record('quiz_attempts', ['id' => $attempt_id], '*', MUST_EXIST);
$quiz    = $DB->get_record('quiz', ['id' => $attempt->quiz], '*', MUST_EXIST);
$course  = $DB->get_record('course', ['id' => $quiz->course], '*', MUST_EXIST);
$context = context_course::instance($course->id);

require_login($course);
require_capability('local/studyquestai:challengequestion', $context);

$is_teacher = has_capability('local/studyquestai:reviewchallenges', $context);
if (!$is_teacher && (int)$attempt->userid !== (int)$USER->id) {
    throw new moodle_exception('nopermissions', 'error', '', 'You cannot challenge another student\'s quiz attempt.');
}
if ((int)$attempt->preview !== 0) {
    throw new moodle_exception('invalidaccess', 'error', '', 'Preview quiz attempts cannot be challenged.');
}
if ($attempt->state !== 'finished') {
    throw new moodle_exception('nopermissions', 'error', '', 'Questions can only be challenged after submitting the assessment.');
}

$slotctx_all = challenge_service::get_attempt_review_context($attempt_id, (int)$USER->id, $is_teacher, $slot);
$slotctx = $slotctx_all['slots'][$slot] ?? null;
if (!$slotctx) {
    throw new moodle_exception('invalidrecord', 'error', '', 'No mappable StudyQuest AI question found for this slot.');
}

$default_return = new moodle_url('/mod/quiz/review.php', ['attempt' => $attempt_id]);
$returnurl = $returnurl_raw !== '' ? new moodle_url($returnurl_raw) : $default_return;

$error_msg = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_sesskey();
    $op = required_param('op', PARAM_ALPHANUMEXT);

    try {
        if ($op === 'dismiss_flag') {
            challenge_service::dismiss_flag_as_revisit((int)$course->id, (int)$USER->id, $attempt_id, $slot, false, $is_teacher);
            redirect(
                new moodle_url('/local/studyquestai/my_reviews.php', ['courseid' => $course->id]),
                'Flag recorded as a revisit marker and response evidence restored.',
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        } elseif ($op === 'submit_challenge') {
            $reason = required_param('reason', PARAM_ALPHANUMEXT);
            $explanation = optional_param('explanation', '', PARAM_RAW);
            $mode = !empty($slotctx['flagged']) ? 'confirmed_flag' : 'student_challenge';

            challenge_service::submit_challenge([
                'course_id'       => (int)$course->id,
                'user_id'         => (int)$USER->id,
                'quiz_attempt_id' => $attempt_id,
                'slot'            => $slot,
                'reason'          => $reason,
                'explanation'     => $explanation,
                'source_mode'     => $mode,
            ]);

            redirect(
                new moodle_url('/local/studyquestai/my_reviews.php', ['courseid' => $course->id]),
                'Your question challenge has been submitted for academic review.',
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
    } catch (\Throwable $e) {
        $error_msg = $e->getMessage();
    }
}

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/studyquestai/challenge_question.php', ['attemptid' => $attempt_id, 'slot' => $slot]));
$PAGE->set_title('Challenge Question ' . $slot);
$PAGE->set_heading($course->fullname . ' — Challenge Question');
$PAGE->set_pagelayout('standard');

echo $OUTPUT->header();
echo $OUTPUT->heading('🚩 Challenge Question (Slot #' . (int)$slot . ')');

echo '<p><a href="' . $returnurl->out(false) . '" class="btn btn-link">&larr; Back to Quiz Review</a> '
    . '<a href="' . (new moodle_url('/local/studyquestai/my_reviews.php', ['courseid' => $course->id]))->out(false) . '" class="btn btn-outline-secondary btn-sm">📋 My Question Reviews</a></p>';

if ($error_msg !== '') {
    echo $OUTPUT->notification($error_msg, \core\output\notification::NOTIFY_ERROR);
}

$policy = $slotctx['review_policy'];
?>

<div style="background:#fff;border:1px solid #d0d7de;border-radius:10px;padding:20px;margin-bottom:20px;max-width:860px;">
    <div style="font-size:13px;color:#555;margin-bottom:8px;">
        Assessment: <strong><?= htmlspecialchars($slotctx_all['quiz_name']) ?></strong>
        &nbsp;|&nbsp; Question v<?= (int)$slotctx['version_num'] ?>
        <?php if (!empty($slotctx['flagged'])): ?>
            &nbsp;|&nbsp; <span style="background:#fff3cd;color:#856404;padding:2px 8px;border-radius:12px;font-weight:600;">⚑ Previously Flagged</span>
        <?php endif; ?>
        <?php if (!empty($slotctx['was_unanswered'])): ?>
            &nbsp;|&nbsp; <span style="background:#f8d7da;color:#721c24;padding:2px 8px;border-radius:12px;font-weight:600;">Unanswered</span>
        <?php endif; ?>
    </div>

    <h4 style="margin:8px 0 12px 0;"><?= htmlspecialchars($slotctx['question_text']) ?></h4>

    <ul style="list-style:none;padding-left:0;margin:0 0 14px 0;">
        <?php foreach ($slotctx['displayed_options'] as $idx => $opt):
            $is_selected = ($slotctx['selected_index'] !== null && (int)$slotctx['selected_index'] === (int)$idx);
            $letter = chr(65 + (int)$idx);
            $border = $is_selected ? '2px solid #0073aa' : '1px solid #e0e0e0';
            $bg = $is_selected ? '#eef6fc' : '#fafafa';
        ?>
            <li style="padding:8px 12px;margin-bottom:6px;border:<?= $border ?>;background:<?= $bg ?>;border-radius:6px;">
                <strong><?= $letter ?>.</strong> <?= htmlspecialchars($opt['text']) ?>
                <?php if ($is_selected): ?>
                    <span style="margin-left:8px;font-size:12px;color:#0073aa;font-weight:600;">(Your submitted answer)</span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>

    <div style="font-size:13px;color:#333;background:#f8f9fa;padding:10px 14px;border-radius:6px;">
        <div><strong>Your Submission:</strong>
            <?= $slotctx['selected_answer_text'] !== null ? htmlspecialchars($slotctx['selected_answer_text']) : '<em>Unanswered</em>' ?>
        </div>
        <?php if (!empty($policy['show_correctness']) || !empty($policy['show_marks'])): ?>
            <div style="margin-top:4px;">
                <?php if (!empty($policy['show_correctness'])): ?>
                    <strong>Outcome:</strong> <?= htmlspecialchars((string)($slotctx['outcome_summary'] ?? '—')) ?>
                <?php endif; ?>
                <?php if (!empty($policy['show_marks']) && $slotctx['awarded_marks'] !== null): ?>
                    &nbsp;|&nbsp; <strong>Marks:</strong> <?= htmlspecialchars((string)$slotctx['awarded_marks']) ?> / <?= htmlspecialchars((string)$slotctx['max_marks']) ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($policy['show_rightanswer']) && $slotctx['expected_answer'] !== null): ?>
            <div style="margin-top:4px;"><strong>Expected Answer Key:</strong> <?= htmlspecialchars($slotctx['expected_answer']) ?></div>
        <?php endif; ?>
        <?php if (!empty($policy['show_feedback']) && !empty($slotctx['explanation'])): ?>
            <div style="margin-top:4px;"><strong>Stored Explanation:</strong> <?= htmlspecialchars($slotctx['explanation']) ?></div>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($slotctx['challenge'])):
    $ch = $slotctx['challenge'];
?>
    <div style="background:#e8f4fd;border:1px solid #90caf9;border-radius:10px;padding:18px;max-width:860px;">
        <h4 style="margin:0 0 8px 0;">Challenge Already Submitted</h4>
        <p style="margin:4px 0;"><strong>Reason:</strong> <?= htmlspecialchars($ch['reason_label']) ?></p>
        <p style="margin:4px 0;"><strong>Status:</strong> <span class="badge badge-info" style="background:#0073aa;color:#fff;padding:3px 10px;border-radius:12px;"><?= htmlspecialchars($ch['status_label']) ?></span></p>
        <?php if (!empty($ch['explanation'])): ?>
            <p style="margin:4px 0;"><strong>Your Explanation:</strong> <?= htmlspecialchars($ch['explanation']) ?></p>
        <?php endif; ?>
        <?php if (!empty($ch['resolution_note'])): ?>
            <p style="margin:4px 0;"><strong>Approved Resolution Note:</strong> <?= htmlspecialchars($ch['resolution_note']) ?></p>
        <?php endif; ?>
    </div>
<?php else: ?>

    <?php if (!empty($slotctx['unconfirmed_flag'])): ?>
        <div style="background:#f8f9fa;border:1px solid #dee2e6;border-radius:10px;padding:14px 16px;margin-bottom:18px;max-width:860px;">
            <h4 style="margin:0 0 6px 0;">⚑ Personal Revisit Flag Active</h4>
            <p style="margin:0 0 8px 0;font-size:13px;color:#555;">
                This question carries your native Moodle revisit flag. Native flags are personal revision bookmarks and do <strong>not</strong> hold your mastery evidence or automatically trigger AI investigation. Submit the form below only if you want to formally challenge this question.
            </p>
        </div>
    <?php endif; ?>

    <div style="background:#fff;border:1px solid #d0d7de;border-radius:10px;padding:20px;max-width:860px;">
        <h4 style="margin:0 0 10px 0;">Submit Question Challenge</h4>
        <p style="margin:0 0 14px 0;font-size:13px;color:#555;">
            You do not need to rewrite or solve the question yourself — simply select the issue you noticed. Written explanations are optional unless you choose <strong>Other</strong>.
        </p>
        <form method="post" action="<?= $PAGE->url->out(false) ?>">
            <input type="hidden" name="sesskey" value="<?= sesskey() ?>">
            <input type="hidden" name="op" value="submit_challenge">
            <div style="margin-bottom:14px;">
                <label for="sqai_reason" style="display:block;font-weight:600;margin-bottom:4px;">Challenge Reason *</label>
                <select id="sqai_reason" name="reason" required style="width:100%;max-width:460px;padding:8px;border:1px solid #ccc;border-radius:6px;">
                    <option value="">-- Select a reason --</option>
                    <?php foreach (challenge_service::CHALLENGE_REASONS as $key => $label): ?>
                        <option value="<?= s($key) ?>"><?= htmlspecialchars($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom:14px;">
                <label for="sqai_expl" style="display:block;font-weight:600;margin-bottom:4px;">
                    Supporting Explanation / Calculation <span style="font-weight:400;color:#666;">(optional; required if selecting Other)</span>
                </label>
                <textarea id="sqai_expl" name="explanation" rows="4"
                    placeholder="Optional notes, formula step, or page reference where the source PDF differs..."
                    style="width:100%;padding:10px;border:1px solid #ccc;border-radius:6px;"></textarea>
            </div>
            <button type="submit" class="btn btn-primary">🚩 Submit Challenge</button>
        </form>
    </div>
<?php endif; ?>

<?php
echo $OUTPUT->footer();
