<?php
/**
 * Authenticated Assessment API endpoint for StudyQuest AI (Step 7).
 *
 * Actions (via JSON body `action` or query `?action=`):
 *   - history      (GET/POST, requires viewquestionbank; students restricted to own user_id)
 *   - publish_quiz (POST, requires managequestionbank, course:manageactivities, mod/quiz:manage, question:add)
 *   - mark_failed  (POST, requires managequestionbank)
 *   - list         (GET/POST, requires viewquestionbank; students see only their own without answer keys)
 *
 * Authentication:
 *   Valid unexpired Moodle WS token OR logged-in Moodle session (+ sesskey on mutations).
 *   Never trusts arbitrary student IDs supplied by unprivileged callers.
 *
 * @package local_studyquestai
 */

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once('../../config.php');

use local_studyquestai\local\assessment_service;
use local_studyquestai\local\auth_helper;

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

    $action = strtolower(trim((string)($data['action'] ?? ($_GET['action'] ?? 'list'))));
    $course_id = (int)($data['course_id'] ?? ($_GET['course_id'] ?? 0));

    if ($action === 'history') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:viewquestionbank'],
            false
        );
        $requested_uid = (int)($data['user_id'] ?? ($_GET['user_id'] ?? $auth->userid));
        // Non-teachers cannot inspect another student's assessment history!
        if (!$auth->can_view_answers && $requested_uid !== $auth->userid) {
            throw new RuntimeException('Forbidden: students may only query their own assessment history', 403);
        }
        $doc_id = isset($data['document_id']) ? (int)$data['document_id']
            : (isset($_GET['document_id']) ? (int)$_GET['document_id'] : null);

        echo json_encode(assessment_service::get_student_assessment_history($course_id, $requested_uid, $doc_id));
        exit;
    }

    if ($action === 'publish_quiz') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            [
                'local/studyquestai:managequestionbank',
                'moodle/course:manageactivities',
                'moodle/question:add',
            ],
            true
        );
        $res = assessment_service::publish_student_diagnostic_quiz($data);
        echo json_encode($res);
        exit;
    }

    if ($action === 'mark_failed') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:managequestionbank'],
            true
        );
        $assessment_id = (int)($data['assessment_id'] ?? 0);
        $error_msg = (string)($data['error_message'] ?? 'Diagnostic generation failed');
        if ($assessment_id <= 0) {
            throw new InvalidArgumentException('assessment_id is required', 400);
        }
        echo json_encode(assessment_service::mark_assessment_failed($assessment_id, $course_id, $error_msg));
        exit;
    }

    if ($action === 'list') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:viewquestionbank'],
            false
        );
        $folder_id = isset($data['folder_id']) ? (int)$data['folder_id']
            : (isset($_GET['folder_id']) ? (int)$_GET['folder_id'] : null);
        $req_uid = isset($data['user_id']) ? (int)$data['user_id']
            : (isset($_GET['user_id']) ? (int)$_GET['user_id'] : null);

        if (!$auth->can_view_answers) {
            // Always lock student listing strictly to authenticated user & strip answer keys.
            if ($req_uid !== null && $req_uid > 0 && $req_uid !== $auth->userid) {
                throw new RuntimeException('Forbidden: students cannot list other students\' assessments', 403);
            }
            $req_uid = $auth->userid;
        }

        $include_questions = !empty($data['include_questions']) || !empty($_GET['include_questions']);
        echo json_encode(assessment_service::list_assessments(
            $course_id,
            $folder_id,
            $req_uid,
            $include_questions,
            (bool)$auth->can_view_answers
        ));
        exit;
    }

    throw new InvalidArgumentException("Unknown action '$action'", 400);

} catch (Throwable $e) {
    auth_helper::send_error($e);
}
