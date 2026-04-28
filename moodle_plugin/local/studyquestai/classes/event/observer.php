<?php
// local/studyquestai/classes/event/observer.php
// Real-time event observer — fires when a Moodle course module is deleted.
// If the deleted module is a folder that StudyQuest AI knows about,
// we immediately clean up all associated AI data.

namespace local_studyquestai\event;

defined('MOODLE_INTERNAL') || die();

class observer {

    /**
     * Triggered whenever any course module is deleted.
     * We check whether it was a StudyQuest-AI-enabled folder and clean up.
     */
    public static function course_module_deleted(\core\event\course_module_deleted $event) {
        global $DB;

        $data = $event->get_data();

        // Only care about folder modules
        if ($data['other']['modulename'] !== 'folder') {
            return;
        }

        $cmid = (int)$data['objectid'];

        // Check if we have a record for this folder
        $folder_record = $DB->get_record('studyquestai_folder', ['folderid' => $cmid]);
        if (!$folder_record) {
            return; // Not an AI-enabled folder, nothing to do
        }

        // 1. If a quiz was generated, delete it too (if it still exists as a cm)
        if (!empty($folder_record->quiz_id)) {
            $quiz_cm = $DB->get_record('course_modules', ['id' => $folder_record->quiz_id]);
            if ($quiz_cm) {
                // Use Moodle's course_delete_module to properly remove the quiz
                // (handles grades, logs, files, etc.)
                course_delete_module($folder_record->quiz_id);
            }
        }

        // 2. Delete opt-in records for this folder
        $DB->delete_records('studyquestai_optin', ['folderid' => $cmid]);

        // 3. Delete the studyquestai_folder record itself
        $DB->delete_records('studyquestai_folder', ['folderid' => $cmid]);

        // Log what we cleaned up
        debugging(
            "StudyQuest AI: cleaned up folder cmid=$cmid " .
            "(quiz_id={$folder_record->quiz_id}, course={$folder_record->courseid})",
            DEBUG_DEVELOPER
        );
    }
}
