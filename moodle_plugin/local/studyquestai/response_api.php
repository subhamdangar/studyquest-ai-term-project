<?php
/**
 * Authenticated Student Response & Flag Retrieval / Extraction API endpoint (Step 8E).
 *
 * Actions (via JSON body `action` or query `?action=`):
 *   - list            (GET/POST, requires viewquestionbank; students locked to own user_id without answer keys)
 *   - summary         (GET/POST, requires viewquestionbank; students locked to own user_id)
 *   - extract_attempt (POST, requires managequestionbank + sesskey on session)
 *   - backfill        (POST, requires managequestionbank + sesskey on session)
 *
 * Authentication:
 *   Valid unexpired Moodle WS token OR logged-in Moodle session (+ sesskey on writes).
 *   Enforces course boundaries, student ownership, and answer-key privacy strictly.
 *
 * @package    local_studyquestai
 */

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once('../../config.php');

use local_studyquestai\local\auth_helper;
use local_studyquestai\local\response_service;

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

    if ($action === 'list') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:viewquestionbank'],
            false
        );

        $filters = array_merge($_GET, $data);
        $filters['course_id'] = $course_id;
        $req_uid = isset($filters['user_id']) && $filters['user_id'] !== ''
            ? (int)$filters['user_id']
            : (isset($filters['student_id']) && $filters['student_id'] !== '' ? (int)$filters['student_id'] : null);

        if (!$auth->can_view_answers) {
            if ($req_uid !== null && $req_uid > 0 && $req_uid !== $auth->userid) {
                throw new RuntimeException('Forbidden: students cannot query other students\' responses', 403);
            }
            $filters['user_id'] = $auth->userid;
            unset($filters['student_id']);
        }

        echo json_encode(response_service::list_responses($filters, (bool)$auth->can_view_answers));
        exit;
    }

    if ($action === 'summary') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:viewquestionbank'],
            false
        );

        $filters = array_merge($_GET, $data);
        $filters['course_id'] = $course_id;
        $req_uid = isset($filters['user_id']) && $filters['user_id'] !== ''
            ? (int)$filters['user_id']
            : (isset($filters['student_id']) && $filters['student_id'] !== '' ? (int)$filters['student_id'] : null);

        if (!$auth->can_view_answers) {
            if ($req_uid !== null && $req_uid > 0 && $req_uid !== $auth->userid) {
                throw new RuntimeException('Forbidden: students cannot view other students\' response summaries', 403);
            }
            $filters['user_id'] = $auth->userid;
            unset($filters['student_id']);
        }

        echo json_encode(response_service::get_response_summary($filters));
        exit;
    }

    if ($action === 'extract_attempt') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:managequestionbank'],
            true
        );

        $attempt_id = (int)($data['attempt_id'] ?? ($data['quiz_attempt_id'] ?? ($_GET['attempt_id'] ?? 0)));
        if ($attempt_id <= 0) {
            throw new InvalidArgumentException('attempt_id is required', 400);
        }

        $res = response_service::extract_attempt($attempt_id, [
            'expected_course_id'          => $course_id,
            'skip_if_completely_unmapped' => !empty($data['skip_if_completely_unmapped']),
            'trigger'                     => 'api_extract_attempt',
        ]);
        // Omit verbose row objects if caller wants summary unless requested.
        if (empty($data['include_responses'])) {
            $res['responses_count'] = count($res['responses']);
            unset($res['responses']);
        }
        echo json_encode($res);
        exit;
    }

    if ($action === 'backfill') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:managequestionbank'],
            true
        );

        $opts = [
            'quiz_id'         => isset($data['quiz_id']) ? (int)$data['quiz_id'] : null,
            'assessment_id'   => isset($data['assessment_id']) ? (int)$data['assessment_id'] : null,
            'document_id'     => isset($data['document_id']) ? (int)$data['document_id'] : null,
            'diagnostic_only' => !empty($data['diagnostic_only']),
            'reprocess'       => !empty($data['reprocess']),
            'sync_stale_only' => !empty($data['sync_stale_only']),
        ];
        echo json_encode(response_service::backfill_course_responses($course_id, $opts));
        exit;
    }

    throw new InvalidArgumentException("Unknown action '$action'", 400);

} catch (Throwable $e) {
    auth_helper::send_error($e);
}
