<?php
// local/studyquestai/ajax_optin.php
define('AJAX_SCRIPT', true);
require_once('../../config.php');

require_login();
require_sesskey();

$data = json_decode(file_get_contents('php://input'), true);

$folder_id = (int)($data['folder_id'] ?? 0);
$optin     = (bool)($data['optin'] ?? false);

if (!$folder_id) {
    echo json_encode(['error' => 'Missing folder_id']);
    exit;
}

$cm      = get_coursemodule_from_id('folder', $folder_id, 0, false, MUST_EXIST);
$context = context_module::instance($cm->id);
require_capability('mod/folder:view', $context);

// Upsert student optin record
$existing = $DB->get_record('studyquestai_optin',
    ['folderid' => $folder_id, 'userid' => $USER->id]);

if ($existing) {
    $existing->optin = $optin ? 1 : 0;
    $DB->update_record('studyquestai_optin', $existing);
} else {
    $rec = new stdClass();
    $rec->folderid    = $folder_id;
    $rec->userid      = $USER->id;
    $rec->optin       = $optin ? 1 : 0;
    $rec->timecreated = time();
    $DB->insert_record('studyquestai_optin', $rec);
}

if (!$optin) {
    echo json_encode(['status' => 'ok', 'optin' => false]);
    exit;
}

// Return links for study notes and quiz
$folder_record = $DB->get_record('studyquestai_folder', ['folderid' => $folder_id]);
$notes_url = null;
$quiz_url  = null;

if ($folder_record) {
    // Notes live in the plugin's own file area (local_studyquestai/notes),
    // NOT in mod_folder/content — this keeps them hidden from the folder listing.
    $fs             = get_file_storage();
    $course_context = context_course::instance($folder_record->courseid);

    $notes_file = $fs->get_file($course_context->id, 'local_studyquestai', 'notes',
                                 $folder_record->folderid, '/', 'AI_Study_Notes.pdf');
    if (!$notes_file) {
        $notes_file = $fs->get_file($course_context->id, 'local_studyquestai', 'notes',
                                     $folder_record->folderid, '/', 'AI_Study_Notes.md');
    }

    if ($notes_file) {
        $notes_url = moodle_url::make_pluginfile_url(
            $course_context->id, 'local_studyquestai', 'notes',
            $folder_record->folderid, '/', $notes_file->get_filename()
        )->out(false);
    }

    if ($folder_record->quiz_id) {
        // quiz_id is the cmid; quiz is in stealth mode (accessible by URL, not listed in course)
        $quiz_url = (new moodle_url('/mod/quiz/view.php', ['id' => $folder_record->quiz_id]))->out(false);
    }
}

echo json_encode([
    'status'    => 'ok',
    'optin'     => true,
    'notes_url' => $notes_url,
    'quiz_url'  => $quiz_url,
]);
exit;
