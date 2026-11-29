<?php
/**
 * Authenticated Course-Level Quiz Review Settings API endpoint (Step 9A).
 *
 * Actions (via JSON body `action` or query `?action=`):
 *   - get            (GET/POST, requires local/studyquestai:managequestionbank)
 *   - update         (POST, requires local/studyquestai:managequestionbank + sesskey on session)
 *   - apply_existing (POST, requires local/studyquestai:managequestionbank + sesskey on session)
 *
 * @package    local_studyquestai
 */

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once('../../config.php');

use local_studyquestai\local\auth_helper;
use local_studyquestai\local\quiz_review_service;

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

    $action = strtolower(trim((string)($data['action'] ?? ($_GET['action'] ?? 'get'))));
    $course_id = (int)($data['course_id'] ?? ($_GET['course_id'] ?? 0));

    if ($action === 'get') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:managequestionbank'],
            false
        );

        $settings = quiz_review_service::get_course_settings($course_id);
        $diag_quizzes = quiz_review_service::find_managed_quizzes($course_id, false);
        $all_with_legacy = quiz_review_service::find_managed_quizzes($course_id, true);

        echo json_encode([
            'status'                   => 'ok',
            'course_id'                => $course_id,
            'settings'                 => $settings,
            'managed_diagnostic_count' => count($diag_quizzes),
            'legacy_folder_quiz_count' => max(0, count($all_with_legacy) - count($diag_quizzes)),
        ]);
        exit;
    }

    if ($action === 'update') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:managequestionbank'],
            true
        );

        $settings_input = [];
        foreach ([
            'allow_attempt_review',
            'show_correctness',
            'show_marks',
            'show_right_answer',
            'show_feedback',
            'investigation_mode',
            'max_concurrent_jobs',
            'auto_retry_enabled',
            'max_retry_attempts',
            'daily_job_limit',
        ] as $key) {
            if (array_key_exists($key, $data)) {
                $settings_input[$key] = $data[$key];
            }
        }

        $apply_existing = !empty($data['apply_existing']);
        $include_legacy_ai = !empty($data['include_legacy_ai']);

        echo json_encode(quiz_review_service::save_course_settings(
            $course_id,
            $settings_input,
            (int)$auth->userid,
            $apply_existing,
            $include_legacy_ai
        ));
        exit;
    }

    if ($action === 'apply_existing') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:managequestionbank'],
            true
        );

        $opts = [
            'dry_run'           => !empty($data['dry_run']),
            'include_legacy_ai' => !empty($data['include_legacy_ai']),
            'quiz_id'           => !empty($data['quiz_id']) ? (int)$data['quiz_id'] : null,
            'assessment_id'     => !empty($data['assessment_id']) ? (int)$data['assessment_id'] : null,
        ];

        echo json_encode(quiz_review_service::apply_policy_to_existing_quizzes($course_id, $opts));
        exit;
    }

    throw new InvalidArgumentException("Unknown action '$action'", 400);

} catch (Throwable $e) {
    auth_helper::send_error($e);
}
