<?php
/**
 * local/studyquestai/ajax_job_status.php
 *
 * Browser-to-Moodle polling endpoint for teacher-triggered AI notes + question bank jobs.
 */

define('AJAX_SCRIPT', true);
require_once('../../config.php');
require_once($CFG->dirroot . '/local/studyquestai/lib.php');

require_login();
require_sesskey();

$folder_id = (int)required_param('folder_id', PARAM_INT);
$course_id = (int)required_param('course_id', PARAM_INT);
$job_id    = required_param('job_id', PARAM_ALPHANUMEXT);

if (!$folder_id || !$course_id || !$job_id) {
    echo json_encode(['status' => 'error', 'error' => 'Missing required parameters']);
    exit;
}

$cm      = get_coursemodule_from_id('folder', $folder_id, $course_id, false, MUST_EXIST);
$context = context_module::instance($cm->id);
require_capability('mod/folder:managefiles', $context);

$session_job = $SESSION->sqai_pending_jobs[$folder_id] ?? null;
$record = $DB->get_record('studyquestai_folder', ['folderid' => $folder_id]);

// Allow recovery via folder.latest_job_id in addition to session job tracking.
$expected_job = $session_job['job_id'] ?? ($record ? $record->latest_job_id : null);
if (!$expected_job || $expected_job !== $job_id) {
    echo json_encode(['status' => 'error', 'error' => 'Invalid or expired job reference']);
    exit;
}

if ($session_job && (time() - ($session_job['started'] ?? 0)) > 600) {
    unset($SESSION->sqai_pending_jobs[$folder_id]);
    if ($record) {
        $record->bank_status = 'failed';
        $record->last_error = 'Job polling timed out (>10 min).';
        $record->timemodified = time();
        $DB->update_record('studyquestai_folder', $record);
    }
    echo json_encode(['status' => 'failed', 'error' => 'Job polling timed out (>10 min). Please try again.']);
    exit;
}

$status_url = rtrim(STUDYQUESTAI_FLASK_URL, '/') . '/status/' . rawurlencode($job_id);
$ch = curl_init($status_url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 10,
    CURLOPT_HTTPHEADER     => ['Accept: application/json'],
]);
$flask_response = curl_exec($ch);
$flask_http     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_err       = curl_error($ch);
curl_close($ch);

if ($curl_err || $flask_http === 0) {
    echo json_encode([
        'status'  => 'processing',
        'message' => 'Connecting to AI backend…',
    ]);
    exit;
}

if ($flask_http === 404) {
    unset($SESSION->sqai_pending_jobs[$folder_id]);
    if ($record) {
        $record->bank_status = 'failed';
        $record->last_error = 'Job not found in AI backend.';
        $record->timemodified = time();
        $DB->update_record('studyquestai_folder', $record);
    }
    echo json_encode(['status' => 'failed', 'error' => 'Job not found in AI backend. It may have restarted.']);
    exit;
}

$job = json_decode($flask_response, true);
if (!is_array($job)) {
    echo json_encode(['status' => 'processing', 'message' => 'Waiting for AI backend…']);
    exit;
}

$flask_status = $job['status'] ?? 'processing';

if ($flask_status === 'queued' || $flask_status === 'processing') {
    echo json_encode([
        'status'  => 'processing',
        'message' => $job['message'] ?? 'Preparing study notes and question bank…',
    ]);
    exit;
}

if ($flask_status === 'failed') {
    unset($SESSION->sqai_pending_jobs[$folder_id]);
    if ($record) {
        $record->bank_status = 'failed';
        $record->last_error = $job['message'] ?? 'AI generation failed.';
        $record->latest_job_id = null;
        $record->timemodified = time();
        $DB->update_record('studyquestai_folder', $record);
    }
    echo json_encode([
        'status' => 'failed',
        'error'  => $job['message'] ?? 'AI generation failed.',
    ]);
    exit;
}

if ($flask_status !== 'completed' && $flask_status !== 'completed_with_shortfall') {
    echo json_encode(['status' => 'processing', 'message' => 'Waiting for AI backend…']);
    exit;
}

$result = $job['result'] ?? [];
$quiz_cmid       = !empty($result['quiz_cmid']) ? (int)$result['quiz_cmid'] : null;
$notes_uploaded  = !empty($result['notes_uploaded']);
$persisted_count = (int)($result['persisted_count'] ?? 0);
$doc_id          = !empty($result['document']['document_id']) ? (int)$result['document']['document_id'] : null;

if (!$notes_uploaded || (!$quiz_cmid && !$doc_id && $persisted_count <= 0)) {
    unset($SESSION->sqai_pending_jobs[$folder_id]);
    if ($record) {
        $record->bank_status = 'failed';
        $record->last_error = $job['message'] ?? 'Preparation did not produce valid notes or question bank.';
        $record->latest_job_id = null;
        $record->timemodified = time();
        $DB->update_record('studyquestai_folder', $record);
    }
    echo json_encode([
        'status' => 'failed',
        'error'  => $job['message'] ?? 'Preparation did not produce valid notes or question bank.',
    ]);
    exit;
}

if (!$record) {
    $record               = new stdClass();
    $record->folderid     = $folder_id;
    $record->courseid     = $course_id;
    $record->sectionid    = $cm->section;
    $record->contextid    = $context->id;
    $record->ai_enabled   = 0;
    $record->timecreated  = time();
    $record->timemodified = time();
    $record->id           = $DB->insert_record('studyquestai_folder', $record);
}

$record->ai_enabled    = 1;
$record->bank_status   = 'ready';
$record->latest_job_id = null;
$record->last_error    = null;
if ($doc_id) {
    $record->document_id = $doc_id;
}
if ($quiz_cmid) {
    $record->quiz_id = $quiz_cmid;
}
$record->timemodified = time();
$DB->update_record('studyquestai_folder', $record);

unset($SESSION->sqai_pending_jobs[$folder_id]);

echo json_encode([
    'status'          => 'completed',
    'bank_status'     => 'ready',
    'document_id'     => $doc_id,
    'persisted_count' => $persisted_count,
    'quiz_cmid'       => $quiz_cmid,
    'message'         => $job['message'] ?? 'Study notes and question bank prepared successfully.',
]);
exit;
