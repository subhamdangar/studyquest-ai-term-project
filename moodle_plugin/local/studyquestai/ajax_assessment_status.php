<?php
/**
 * Browser-to-Moodle polling endpoint for per-student diagnostic assessment status (Step 7G/7H).
 *
 * Authenticates the student, checks active opt-in status, verifies ownership of the
 * assessment record, checks Python backend job status if preparing, and returns current
 * diagnostic assessment status, quiz link, and question counts.
 */

define('AJAX_SCRIPT', true);
require_once('../../config.php');
require_once($CFG->dirroot . '/local/studyquestai/lib.php');

use local_studyquestai\local\assessment_service;

require_login();
require_sesskey();

$folder_id = required_param('folder_id', PARAM_INT);
$course_id = required_param('course_id', PARAM_INT);

if (!$folder_id || !$course_id) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'error' => 'Missing folder_id or course_id']);
    exit;
}

$cm      = get_coursemodule_from_id('folder', $folder_id, $course_id, false, MUST_EXIST);
$course  = $DB->get_record('course', ['id' => $course_id], '*', MUST_EXIST);
$context = context_module::instance($cm->id);
require_login($course, false, $cm);
require_capability('mod/folder:view', $context);

$userid = (int)$USER->id;
$state = assessment_service::get_student_diagnostic_state($course_id, $folder_id, $userid);

if (!$state['ai_enabled'] || $state['opted_in'] !== 1) {
    echo json_encode(['status' => 'opted_out', 'message' => 'Student has not opted in.']);
    exit;
}

if (!$state['bank_ready'] && !$state['is_legacy_common']) {
    echo json_encode([
        'status'      => 'bank_not_ready',
        'bank_status' => $state['bank_status'],
        'notes_url'   => $state['notes_url'],
        'message'     => 'Question bank is still being prepared.',
    ]);
    exit;
}

if ($state['is_legacy_common']) {
    echo json_encode([
        'status'    => 'legacy_ready',
        'notes_url' => $state['notes_url'],
        'quiz_url'  => $state['legacy_quiz_url'],
    ]);
    exit;
}

$assessment = $state['assessment'];
if (!$assessment) {
    // Bank became ready after earlier check -> kick off preparation idempotently.
    $started = assessment_service::ensure_diagnostic_preparation_started($course_id, $folder_id, $userid);
    $started['optin'] = true;
    echo json_encode($started);
    exit;
}

// If preparing, check Python backend /status/{job_id} to catch crashes/failures promptly.
if ($assessment['status'] === 'preparing' && !empty($assessment['job_id'])) {
    $status_url = rtrim(STUDYQUESTAI_FLASK_URL, '/') . '/status/' . rawurlencode($assessment['job_id']);
    $ch = curl_init($status_url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http === 404) {
        assessment_service::mark_assessment_failed(
            $assessment['assessment_id'],
            $course_id,
            'Backend diagnostic preparation job was lost (backend may have restarted). Click retry to resume.'
        );
        echo json_encode([
            'status'        => 'failed',
            'assessment_id' => $assessment['assessment_id'],
            'notes_url'     => $state['notes_url'],
            'error'         => 'Backend job lost after restart. Please retry.',
        ]);
        exit;
    }

    if ($http === 200 && is_string($resp)) {
        $job = json_decode($resp, true);
        if (is_array($job) && ($job['status'] ?? '') === 'failed') {
            $err = $job['message'] ?? 'Diagnostic preparation failed.';
            assessment_service::mark_assessment_failed($assessment['assessment_id'], $course_id, $err);
            echo json_encode([
                'status'        => 'failed',
                'assessment_id' => $assessment['assessment_id'],
                'notes_url'     => $state['notes_url'],
                'error'         => $err,
            ]);
            exit;
        }
        // Re-fetch DB state in case Python finished publishing milliseconds before our HTTP check.
        $state = assessment_service::get_student_diagnostic_state($course_id, $folder_id, $userid);
        $assessment = $state['assessment'] ?? $assessment;
    }
}

if (in_array($assessment['status'], ['available', 'in_progress', 'completed'], true)) {
    echo json_encode([
        'status'            => 'ready',
        'assessment_status' => $assessment['status'],
        'assessment_id'     => $assessment['assessment_id'],
        'quiz_cmid'         => $assessment['quiz_cmid'],
        'quiz_url'          => $assessment['quiz_url'],
        'notes_url'         => $state['notes_url'],
        'actual_count'      => $assessment['actual_count'],
        'requested_count'   => $assessment['requested_count'],
        'shortfall'         => $assessment['shortfall'],
        'attempt_count'     => $assessment['attempt_count'],
        'best_score_pct'    => $assessment['best_score_pct'],
    ]);
    exit;
}

if ($assessment['status'] === 'failed') {
    echo json_encode([
        'status'        => 'failed',
        'assessment_id' => $assessment['assessment_id'],
        'notes_url'     => $state['notes_url'],
        'error'         => $assessment['error_message'] ?: 'Diagnostic assessment generation failed.',
    ]);
    exit;
}

echo json_encode([
    'status'        => 'preparing',
    'assessment_id' => $assessment['assessment_id'],
    'job_id'        => $assessment['job_id'],
    'notes_url'     => $state['notes_url'],
    'message'       => 'Preparing your personalized diagnostic assessment…',
]);
exit;
