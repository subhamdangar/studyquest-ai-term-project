<?php
/**
 * Student opt-in and diagnostic assessment launcher (Step 7A, 7G, 7H).
 *
 * Derives student identity strictly from authenticated Moodle $USER->id,
 * persists opt-in state, checks question bank readiness, reuses any existing
 * diagnostic assessment for the current source document version, or initiates
 * asynchronous diagnostic quiz preparation cleanly without creating duplicates.
 */

define('AJAX_SCRIPT', true);
require_once('../../config.php');

use local_studyquestai\local\assessment_service;

require_login();
require_sesskey();

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'error' => 'Invalid JSON request']);
    exit;
}

$folder_id = (int)($data['folder_id'] ?? 0);
$optin     = (bool)($data['optin'] ?? false);

if (!$folder_id) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'error' => 'Missing folder_id']);
    exit;
}

$cm      = get_coursemodule_from_id('folder', $folder_id, 0, false, MUST_EXIST);
$course  = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$context = context_module::instance($cm->id);
$coursecontext = context_course::instance($course->id);

// Verify login to course + folder view capability (blocks un-enrolled/unauthorized users server-side).
require_login($course, false, $cm);
require_capability('mod/folder:view', $context);

$folder_record = $DB->get_record('studyquestai_folder', ['folderid' => $folder_id]);
if (!$folder_record || empty($folder_record->ai_enabled)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'error' => 'StudyQuest AI is not enabled for this folder']);
    exit;
}

// Derive student identity strictly from $USER->id (never trust client-supplied user_id).
$userid = (int)$USER->id;
if (isguestuser($userid) || (!is_siteadmin($userid) && !is_enrolled($coursecontext, $userid, '', true))) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'error' => 'Forbidden: active course enrollment required']);
    exit;
}

// Upsert student optin record.
$existing = $DB->get_record('studyquestai_optin', ['folderid' => $folder_id, 'userid' => $userid]);
if ($existing) {
    $existing->optin = $optin ? 1 : 0;
    $DB->update_record('studyquestai_optin', $existing);
} else {
    $rec = new stdClass();
    $rec->folderid    = $folder_id;
    $rec->userid      = $userid;
    $rec->optin       = $optin ? 1 : 0;
    $rec->timecreated = time();
    $DB->insert_record('studyquestai_optin', $rec);
}

if (!$optin) {
    // Restrict existing diagnostic quiz access while preserving assessments and attempt history.
    assessment_service::handle_student_optout((int)$course->id, $folder_id, $userid);
    echo json_encode([
        'status'  => 'ok',
        'optin'   => false,
        'message' => 'You opted out of AI content. Existing assessment history is preserved.',
    ]);
    exit;
}

// Opted IN -> prepare/reuse individual diagnostic assessment (or return bank_not_ready / legacy quiz).
$requested_count = isset($data['requested_count']) && (int)$data['requested_count'] > 0
    ? (int)$data['requested_count']
    : assessment_service::DEFAULT_DIAGNOSTIC_COUNT;

try {
    $res = assessment_service::ensure_diagnostic_preparation_started(
        (int)$course->id,
        $folder_id,
        $userid,
        $requested_count
    );
    $res['optin'] = true;
    echo json_encode($res);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'optin'  => true,
        'error'  => $e->getMessage(),
    ]);
}
exit;
