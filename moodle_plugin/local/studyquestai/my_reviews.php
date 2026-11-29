<?php
/**
 * Student Course-Level "My Question Reviews" Page (Step 9B).
 *
 * Shows ONLY the logged-in student's own challenges, status, approved resolution
 * explanation, original vs revised marks, resolution date, and historical
 * unconfirmed flagged responses (allowing confirmation or revisit dismissal).
 *
 * @package    local_studyquestai
 */

require_once('../../config.php');

use local_studyquestai\local\challenge_service;

$course_id = required_param('courseid', PARAM_INT);
$course    = $DB->get_record('course', ['id' => $course_id], '*', MUST_EXIST);
$context   = context_course::instance($course_id);

require_login($course);
require_capability('local/studyquestai:challengequestion', $context);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/studyquestai/my_reviews.php', ['courseid' => $course_id]));
$PAGE->set_title('My Question Reviews');
$PAGE->set_heading($course->fullname . ' — My Question Reviews');
$PAGE->set_pagelayout('standard');

// Handle POST dismissal of own unconfirmed revisit flag cleanly with CSRF check.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_sesskey();
    $op = optional_param('op', '', PARAM_ALPHANUMEXT);
    if ($op === 'dismiss_flag') {
        $att_id = required_param('attempt_id', PARAM_INT);
        $slot   = required_param('slot', PARAM_INT);
        challenge_service::dismiss_flag_as_revisit($course_id, (int)$USER->id, $att_id, $slot, false, false);
        redirect(
            $PAGE->url,
            'Flag marked as a revisit marker and excluded hold released.',
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
}

$data = challenge_service::get_student_my_reviews($course_id, (int)$USER->id);
$challenges = $data['challenges'];
$flags = $data['unconfirmed_flags'];

$counts = ['total' => count($challenges), 'open' => 0, 'verified' => 0, 'corrected' => 0, 'invalidated' => 0];
foreach ($challenges as $c) {
    if (in_array($c['review_status'], challenge_service::ACTIVE_REVIEW_STATUSES, true)) {
        $counts['open']++;
    } elseif ($c['review_status'] === 'question_verified') {
        $counts['verified']++;
    } elseif ($c['review_status'] === 'corrected') {
        $counts['corrected']++;
    } elseif ($c['review_status'] === 'invalidated') {
        $counts['invalidated']++;
    }
}

$status_badge_style = static function (string $status): string {
    switch ($status) {
        case 'corrected':
            return 'background:#d4edda;color:#155724;';
        case 'question_verified':
            return 'background:#e2f0fb;color:#0c5460;';
        case 'invalidated':
            return 'background:#f8d7da;color:#721c24;';
        case 'awaiting_teacher_approval':
            return 'background:#fff3cd;color:#856404;';
        case 'ai_review_in_progress':
        case 'submitted':
            return 'background:#e8eaf6;color:#283593;';
        case 'review_failed':
        case 'rejected':
            return 'background:#fdecea;color:#a71d2a;';
        default:
            return 'background:#eee;color:#333;';
    }
};

echo $OUTPUT->header();
echo $OUTPUT->heading('📝 My Question Reviews');
echo '<p style="color:#555;font-size:14px;">Track your submitted formal question challenges and instructor-approved resolutions. Native Moodle quiz flags stay personal revisit bookmarks and do not block your mastery profile.</p>';
?>

<div style="display:flex;gap:14px;flex-wrap:wrap;margin:14px 0 24px 0;">
    <div style="background:#e3f2fd;border-radius:10px;padding:14px 20px;min-width:130px;text-align:center;">
        <div style="font-size:12px;color:#555;">Submitted Challenges</div>
        <div style="font-size:24px;font-weight:700;"><?= (int)$counts['total'] ?></div>
    </div>
    <div style="background:#fff8e1;border-radius:10px;padding:14px 20px;min-width:130px;text-align:center;">
        <div style="font-size:12px;color:#555;">Under Investigation</div>
        <div style="font-size:24px;font-weight:700;"><?= (int)$counts['open'] ?></div>
    </div>
    <div style="background:#e8f5e9;border-radius:10px;padding:14px 20px;min-width:130px;text-align:center;">
        <div style="font-size:12px;color:#555;">Corrected / Adjusted</div>
        <div style="font-size:24px;font-weight:700;"><?= (int)$counts['corrected'] ?></div>
    </div>
    <div style="background:#f3e5f5;border-radius:10px;padding:14px 20px;min-width:130px;text-align:center;">
        <div style="font-size:12px;color:#555;">Revisit Bookmarks</div>
        <div style="font-size:24px;font-weight:700;"><?= count($flags) ?></div>
    </div>
</div>

<h4>1. My Submitted Question Challenges</h4>
<?php if (empty($challenges)): ?>
    <div class="alert alert-info">You have not submitted any question challenges in this course yet. After submitting any assessment, open Quiz Review and click <strong>Challenge this question</strong> on any slot.</div>
<?php else: ?>
    <div style="overflow-x:auto;">
        <table class="generaltable" style="width:100%;">
            <thead>
                <tr>
                    <th>Question</th>
                    <th>Assessment &amp; Attempt</th>
                    <th>Reason</th>
                    <th>Status</th>
                    <th>Approved Findings / Explanation</th>
                    <th>Marks (Orig &rarr; Rev)</th>
                    <th>Resolved On</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($challenges as $ch):
                    $orig_m = $ch['original_marks'] !== null ? number_format((float)$ch['original_marks'], 2) : '—';
                    $rev_m  = $ch['revised_marks'] !== null ? number_format((float)$ch['revised_marks'], 2) : '—';
                    $marks_str = $ch['revised_marks'] !== null
                        ? "{$orig_m} &rarr; <strong>{$rev_m}</strong> / " . number_format((float)$ch['max_marks'], 2)
                        : ($ch['was_unanswered'] ? 'Unanswered' : "{$orig_m} / " . number_format((float)$ch['max_marks'], 2));
                    $rev_url = new moodle_url('/mod/quiz/review.php', ['attempt' => $ch['quiz_attempt_id']]);
                ?>
                <tr>
                    <td style="max-width:260px;">
                        <div><?= htmlspecialchars(\core_text::substr($ch['question_text'], 0, 120)) ?></div>
                        <div style="font-size:11px;color:#666;">Doc: <?= htmlspecialchars($ch['document_filename']) ?> (v<?= (int)$ch['doc_version'] ?>)</div>
                    </td>
                    <td>
                        <div><?= htmlspecialchars($ch['quiz_name']) ?></div>
                        <div style="font-size:12px;">
                            <a href="<?= $rev_url->out(false) ?>">Attempt #<?= (int)$ch['quiz_attempt_id'] ?>, Slot <?= (int)$ch['slot_number'] ?></a>
                        </div>
                    </td>
                    <td>
                        <strong><?= htmlspecialchars($ch['reason_label']) ?></strong>
                        <?php if (!empty($ch['student_explanation'])): ?>
                            <div style="font-size:12px;color:#555;margin-top:3px;"><?= htmlspecialchars($ch['student_explanation']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span style="display:inline-block;padding:3px 10px;border-radius:12px;font-size:12px;font-weight:600;<?= $status_badge_style($ch['review_status']) ?>">
                            <?= htmlspecialchars($ch['status_label']) ?>
                        </span>
                    </td>
                    <td style="max-width:260px;">
                        <?= $ch['approved_explanation'] ? htmlspecialchars($ch['approved_explanation']) : '<span style="color:#888;">Pending final review</span>' ?>
                    </td>
                    <td><?= $marks_str ?></td>
                    <td><?= !empty($ch['resolved_at']) ? userdate((int)$ch['resolved_at'], '%Y-%m-%d %H:%M') : '—' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<h4 style="margin-top:28px;">2. Personal Revisit Bookmarks (Flagged Without Formal Challenge)</h4>
<?php if (empty($flags)): ?>
    <div class="alert alert-light" style="border:1px solid #ddd;">No flagged revisit bookmarks without a challenge.</div>
<?php else: ?>
    <p style="font-size:13px;color:#555;">
        Flags placed during a quiz remain personal study bookmarks and already count normally as mastery evidence (when answered and graded). Click <strong>Challenge Question</strong> only if you want an instructor/AI review for a possible question defect.
    </p>
    <div style="overflow-x:auto;">
        <table class="generaltable" style="width:100%;">
            <thead>
                <tr>
                    <th>Assessment &amp; Slot</th>
                    <th>Question</th>
                    <th>Your Answer &amp; Evidence Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($flags as $fl):
                    $chal_url = new moodle_url('/local/studyquestai/challenge_question.php', [
                        'attemptid' => $fl['quiz_attempt_id'],
                        'slot'      => $fl['slot_number'],
                        'returnurl' => $PAGE->url->out_as_local_url(false),
                    ]);
                ?>
                <tr>
                    <td>
                        <div><?= htmlspecialchars($fl['quiz_name']) ?></div>
                        <div style="font-size:12px;color:#666;">Attempt #<?= (int)$fl['quiz_attempt_id'] ?>, Slot <?= (int)$fl['slot_number'] ?></div>
                    </td>
                    <td style="max-width:300px;"><?= htmlspecialchars(\core_text::substr((string)$fl['question_text'], 0, 140)) ?></td>
                    <td>
                        <div><?= $fl['selected_answer_text'] !== null ? htmlspecialchars($fl['selected_answer_text']) : '<em>Unanswered</em>' ?></div>
                        <div style="font-size:11px;color:#666;">Evidence: <?= htmlspecialchars($fl['evidence_status']) ?></div>
                    </td>
                    <td>
                        <a href="<?= $chal_url->out(false) ?>" class="btn btn-primary btn-sm">🚩 Confirm Challenge</a>
                        <form method="post" action="<?= $PAGE->url->out(false) ?>" style="display:inline;margin-left:6px;">
                            <input type="hidden" name="sesskey" value="<?= sesskey() ?>">
                            <input type="hidden" name="op" value="dismiss_flag">
                            <input type="hidden" name="attempt_id" value="<?= (int)$fl['quiz_attempt_id'] ?>">
                            <input type="hidden" name="slot" value="<?= (int)$fl['slot_number'] ?>">
                            <button type="submit" class="btn btn-outline-secondary btn-sm">✓ Dismiss as Revisit Marker</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php
echo $OUTPUT->footer();
