<?php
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
    $record->timecreated  = time();
    $record->timemodified = time();
    $record->id           = $DB->insert_record('studyquestai_folder', $record);
}

if (!$enabled) {
    $record->ai_enabled   = 0;
    $record->timemodified = time();
    $DB->update_record('studyquestai_folder', $record);
    echo json_encode(['status' => 'ok']);
    exit;
}

// Find the first PDF in the folder
$fs    = get_file_storage();
$files = $fs->get_area_files($context->id, 'mod_folder', 'content', 0, 'filename', false);

$pdf_url = null;
foreach ($files as $file) {
    if (strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)) === 'pdf') {
        // Build the webservice pluginfile URL — Flask will auth with its own token
        $pdf_url = (string) moodle_url::make_webservice_pluginfile_url(
            $context->id, 'mod_folder', 'content', 0,
            $file->get_filepath(), $file->get_filename()
        );
        $record->pdf_url = $pdf_url;
        break;
    }
}

if (!$pdf_url) {
    echo json_encode(['status' => 'error', 'error' => 'No PDF found in this folder. Upload a PDF first.']);
    exit;
}

// Call Flask /generate — Flask handles its own Moodle auth
$payload = json_encode([
    'pdf_url'           => $pdf_url,
    'folder_id'         => $cm->id,
    'course_id'         => $course_id,
    'section_id'        => (int)$cm->section,
    'folder_context_id' => (int)$context->id,
]);

$ch = curl_init(STUDYQUESTAI_FLASK_URL . '/generate');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Host: localhost'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 180,
]);
$response  = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_err  = curl_error($ch);
curl_close($ch);

if ($curl_err || $http_code !== 200) {
    $flask_body = is_string($response) ? substr($response, 0, 300) : '';
    echo json_encode(['status' => 'error', 'error' => "Flask error (HTTP $http_code): $curl_err | $flask_body"]);
    exit;
}

$result = json_decode($response, true);
if (!$result) {
    echo json_encode(['status' => 'error', 'error' => 'Invalid JSON from Flask']);
    exit;
}

$record->ai_enabled   = 1;
$record->quiz_id      = $result['quiz_cmid'] ?? null;
$record->timemodified = time();
$DB->update_record('studyquestai_folder', $record);

// ── Move AI notes out of folder content → plugin file area ────────────────
// Flask uploads notes into mod_folder/content, which makes the file visible
// to all students in the folder listing. We move it to local_studyquestai/notes
// so only opted-in students can access it (via the pluginfile callback).
if (!empty($result['notes_uploaded'])) {
    $course_context = context_course::instance($course_id);
    $folder_files   = $fs->get_area_files($context->id, 'mod_folder', 'content',
                                           0, 'filename', false);
    foreach ($folder_files as $ffile) {
        $fname = $ffile->get_filename();
        if ($fname === 'AI_Study_Notes.pdf' || $fname === 'AI_Study_Notes.md') {
            // Clear any previous notes for this folder in the plugin area
            $fs->delete_area_files($course_context->id, 'local_studyquestai', 'notes', $cm->id);
            // Copy to plugin-managed file area
            $fs->create_file_from_storedfile([
                'contextid' => $course_context->id,
                'component' => 'local_studyquestai',
                'filearea'  => 'notes',
                'itemid'    => $cm->id,
                'filepath'  => '/',
                'filename'  => $fname,
            ], $ffile);
            // Remove from folder content (hides it from folder listing)
            $ffile->delete();
            break;
        }
    }
}

// ── Set quiz to stealth mode ───────────────────────────────────────────────
// visibleoncoursepage=0 means the quiz won't appear in the course section
// listing, but students who have the URL (from opting in) can still access it.
if (!empty($result['quiz_cmid'])) {
    $DB->set_field('course_modules', 'visibleoncoursepage', 0,
                   ['id' => $result['quiz_cmid']]);
}

echo json_encode(['status' => 'ok', 'quiz_cmid' => $result['quiz_cmid'] ?? null]);
exit;
