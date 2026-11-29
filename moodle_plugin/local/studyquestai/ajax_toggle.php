<?php
// local/studyquestai/ajax_toggle.php
define('AJAX_SCRIPT', true);
require_once('../../config.php');
require_once($CFG->dirroot . '/local/studyquestai/lib.php');

require_login();
require_sesskey();

$data      = json_decode(file_get_contents('php://input'), true);
$folder_id = (int)($data['folder_id'] ?? 0);
$course_id = (int)($data['course_id'] ?? 0);
$enabled   = (bool)($data['enabled']  ?? false);

if (!$folder_id || !$course_id) {
    echo json_encode(['status' => 'error', 'error' => 'Missing folder_id or course_id']);
    exit;
}

$cm      = get_coursemodule_from_id('folder', $folder_id, $course_id, false, MUST_EXIST);
$context = context_module::instance($cm->id);
require_capability('mod/folder:managefiles', $context);

$record = $DB->get_record('studyquestai_folder', ['folderid' => $folder_id]);
if (!$record) {
    $record               = new stdClass();
    $record->folderid     = $folder_id;
    $record->courseid     = $course_id;
    $record->sectionid    = $cm->section;
    $record->contextid    = $context->id;
    $record->ai_enabled   = 0;
    $record->bank_status  = 'idle';
    $record->timecreated  = time();
    $record->timemodified = time();
    $record->id           = $DB->insert_record('studyquestai_folder', $record);
}

if (!$enabled) {
    $record->ai_enabled   = 0;
    $record->bank_status  = 'idle';
    $record->latest_job_id = null;
    $record->timemodified = time();
    $DB->update_record('studyquestai_folder', $record);
    echo json_encode(['status' => 'ok']);
    exit;
}

// Find the first non-AI PDF in the folder
$fs    = get_file_storage();
$files = $fs->get_area_files($context->id, 'mod_folder', 'content', 0, 'filename', false);

$pdf_url = null;
foreach ($files as $file) {
    $fname = $file->get_filename();
    if ($fname === 'AI_Study_Notes.pdf' || $fname === 'AI_Study_Notes.md') {
        continue;
    }
    if (strtolower(pathinfo($fname, PATHINFO_EXTENSION)) === 'pdf') {
        $pdf_url = (string) moodle_url::make_webservice_pluginfile_url(
            $context->id, 'mod_folder', 'content', 0,
            $file->get_filepath(), $fname
        );
        $record->pdf_url = $pdf_url;
        break;
    }
}

if (!$pdf_url) {
    echo json_encode(['status' => 'error', 'error' => 'No PDF found in this folder. Upload a PDF first.']);
    exit;
}

// Call Python backend /generate in diagnostic bank-preparation mode
// (generates notes + persistent question bank without creating a redundant common quiz).
$payload = json_encode([
    'pdf_url'             => $pdf_url,
    'folder_id'           => $cm->id,
    'course_id'           => $course_id,
    'section_id'          => (int)$cm->section,
    'folder_context_id'   => (int)$context->id,
    'publish_common_quiz' => false,
]);

$ch = curl_init(STUDYQUESTAI_FLASK_URL . '/generate');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 30,
]);
$response  = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_err  = curl_error($ch);
curl_close($ch);

if ($curl_err) {
    $record->bank_status  = 'failed';
    $record->last_error   = "AI backend cURL error: $curl_err";
    $record->timemodified = time();
    $DB->update_record('studyquestai_folder', $record);
    echo json_encode(['status' => 'error', 'error' => "AI backend cURL error: $curl_err"]);
    exit;
}

$result = is_string($response) ? json_decode($response, true) : null;

// Asynchronous path: HTTP 202 accepted
if ($http_code === 202 && isset($result['job_id'])) {
    $job_id = $result['job_id'];

    $record->ai_enabled    = 1;
    $record->bank_status   = 'preparing';
    $record->latest_job_id = $job_id;
    $record->last_error    = null;
    $record->timemodified  = time();
    $DB->update_record('studyquestai_folder', $record);

    if (!isset($SESSION->sqai_pending_jobs)) {
        $SESSION->sqai_pending_jobs = [];
    }
    $SESSION->sqai_pending_jobs[$folder_id] = [
        'job_id'    => $job_id,
        'course_id' => $course_id,
        'started'   => time(),
    ];

    echo json_encode([
        'status'    => 'processing',
        'job_id'    => $job_id,
        'folder_id' => $folder_id,
        'course_id' => $course_id,
        'message'   => 'Preparing study notes and persistent question bank…',
    ]);
    exit;
}

// Synchronous compatibility fallback
if ($http_code !== 200 || !$result) {
    $flask_body = is_string($response) ? substr($response, 0, 300) : '';
    $err_msg = $result['error'] ?? "AI backend error (HTTP $http_code): $flask_body";
    $record->bank_status  = 'failed';
    $record->last_error   = $err_msg;
    $record->timemodified = time();
    $DB->update_record('studyquestai_folder', $record);
    echo json_encode(['status' => 'error', 'error' => $err_msg]);
    exit;
}

$record->ai_enabled    = 1;
$record->bank_status   = 'ready';
$record->latest_job_id = null;
$record->last_error    = null;
if (!empty($result['document']['document_id'])) {
    $record->document_id = (int)$result['document']['document_id'];
}
if (!empty($result['quiz_cmid'])) {
    $record->quiz_id = (int)$result['quiz_cmid'];
}
$record->timemodified = time();
$DB->update_record('studyquestai_folder', $record);

echo json_encode([
    'status'      => 'ok',
    'bank_status' => 'ready',
    'document_id' => $record->document_id ?? null,
    'quiz_cmid'   => $result['quiz_cmid'] ?? null,
]);
exit;
