<?php
/**
 * Authenticated Student Challenge & Flag Triage API endpoint (Step 9B, 9C).
 *
 * Actions (via JSON body `action` or query `?action=`):
 *   - attempt_context  (GET/POST, requires challengequestion; enforces ownership & review policy)
 *   - submit_challenge (POST, requires challengequestion + sesskey; prevents duplicates & consolidates)
 *   - confirm_flag     (POST, requires challengequestion + sesskey)
 *   - dismiss_flag     (POST, requires challengequestion + sesskey; releases revisit flag hold)
 *   - my_reviews       (GET/POST, requires challengequestion; strictly scoped to caller's own records)
 *
 * @package    local_studyquestai
 */

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once('../../config.php');

use local_studyquestai\local\auth_helper;
use local_studyquestai\local\challenge_service;

header('Content-Type: application/json');

try {
    $raw = file_get_contents('php://input');
    $data = [];
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Invalid JSON body', 400);
        }
        $data = $decoded;
    }

    $action = strtolower(trim((string)($data['action'] ?? ($_GET['action'] ?? 'my_reviews'))));
    $course_id = (int)($data['course_id'] ?? ($_GET['course_id'] ?? 0));

    // Resolve course_id cleanly from attempt_id if omitted on quiz review UI requests.
    $attempt_id = (int)($data['quiz_attempt_id'] ?? ($data['attempt_id'] ?? ($_GET['quiz_attempt_id'] ?? ($_GET['attempt_id'] ?? 0))));
    if ($course_id <= 0 && $attempt_id > 0) {
        $course_id = (int)$DB->get_field_sql(
            "SELECT q.course FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz WHERE qa.id = ?",
            [$attempt_id]
        );
    }

    if ($action === 'attempt_context') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:challengequestion'],
            false
        );
        if ($attempt_id <= 0) {
            throw new InvalidArgumentException('attempt_id is required', 400);
        }
        $is_teacher = has_capability('local/studyquestai:reviewchallenges', $auth->coursecontext, $auth->userid)
            || has_capability('local/studyquestai:managequestionbank', $auth->coursecontext, $auth->userid);
        $slot = isset($data['slot']) ? (int)$data['slot'] : (isset($_GET['slot']) ? (int)$_GET['slot'] : null);
        echo json_encode(challenge_service::get_attempt_review_context($attempt_id, $auth->userid, $is_teacher, $slot));
        exit;
    }

    if ($action === 'submit_challenge' || $action === 'confirm_flag') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:challengequestion'],
            true
        );

        $slot = isset($data['slot']) ? (int)$data['slot'] : (isset($_GET['slot']) ? (int)$_GET['slot'] : 0);
        $qatt_id = isset($data['question_attempt_id']) ? (int)$data['question_attempt_id'] : 0;

        $res = challenge_service::submit_challenge([
            'course_id'           => $course_id,
            'user_id'             => $auth->userid,
            'quiz_attempt_id'     => $attempt_id,
            'slot'                => $slot,
            'question_attempt_id' => $qatt_id,
            'reason'              => (string)($data['reason'] ?? ''),
            'explanation'         => (string)($data['explanation'] ?? ''),
            'source_mode'         => $action === 'confirm_flag' ? 'confirmed_flag' : 'student_challenge',
        ]);

        // Course-level automatic investigation mode is strictly governed inside
        // challenge_service::submit_challenge() + investigation_queue_service; never allow
        // unprivileged student API requests to override investigation_mode directly.
        echo json_encode($res);
        exit;
    }

    if ($action === 'dismiss_flag') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:challengequestion'],
            true
        );
        $slot = isset($data['slot']) ? (int)$data['slot'] : 0;
        $qatt_id = isset($data['question_attempt_id']) ? (int)$data['question_attempt_id'] : 0;
        if ($attempt_id <= 0 || ($slot <= 0 && $qatt_id <= 0)) {
            throw new InvalidArgumentException('attempt_id and slot (or question_attempt_id) are required', 400);
        }
        $is_teacher = has_capability('local/studyquestai:reviewchallenges', $auth->coursecontext, $auth->userid);
        $res = challenge_service::dismiss_flag_as_revisit(
            $course_id,
            $auth->userid,
            $attempt_id,
            $qatt_id > 0 ? $qatt_id : $slot,
            $qatt_id > 0,
            $is_teacher
        );
        echo json_encode($res);
        exit;
    }

    if ($action === 'my_reviews') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:challengequestion'],
            false
        );

        // Enforce strict privacy: students MUST NEVER query another student's challenges/flags!
        $req_uid = isset($data['user_id']) ? (int)$data['user_id'] : (isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0);
        if ($req_uid > 0 && $req_uid !== $auth->userid) {
            throw new RuntimeException('Forbidden: students can only view their own question reviews.', 403);
        }

        echo json_encode(challenge_service::get_student_my_reviews($course_id, $auth->userid));
        exit;
    }

    throw new InvalidArgumentException("Unknown action '$action'", 400);

} catch (Throwable $e) {
    auth_helper::send_error($e);
}
