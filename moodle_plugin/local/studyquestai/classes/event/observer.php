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

        // 1b. Preserve extracted response evidence by unlinking deleted assessment references before cleanup.
        $assessments = $DB->get_records('studyquestai_assessments', ['folderid' => $cmid]);
        if ($DB->get_manager()->table_exists('studyquestai_responses')) {
            foreach ($assessments as $a) {
                $DB->set_field('studyquestai_responses', 'assessmentid', null, ['assessmentid' => $a->id]);
            }
            $DB->set_field('studyquestai_responses', 'folderid', null, ['folderid' => $cmid]);
        }

        // 1c. Clean up per-student diagnostic assessments for this deleted folder
        foreach ($assessments as $a) {
            if (!empty($a->quiz_cmid) && $DB->record_exists('course_modules', ['id' => $a->quiz_cmid])) {
                course_delete_module($a->quiz_cmid);
            }
            $DB->delete_records('studyquestai_assessment_questions', ['assessmentid' => $a->id]);
        }
        $DB->delete_records('studyquestai_assessments', ['folderid' => $cmid]);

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

    /**
     * Automatically extract and persist student responses when a Moodle quiz attempt
     * is submitted (Step 8E). Never throws back into Moodle quiz submission flow;
     * queues an adhoc retry task if real-time extraction fails.
     */
    public static function quiz_attempt_submitted(\mod_quiz\event\attempt_submitted $event): void {
        global $DB;
        $attemptid = (int)$event->objectid;
        self::safely_extract_attempt($attemptid, 'event_submitted');
        try {
            if ($attemptid > 0
                && $DB->get_manager()->table_exists('studyquestai_regrade_items')
                && class_exists('\local_studyquestai\local\regrading_service')
            ) {
                \local_studyquestai\local\regrading_service::process_deferred_attempt_regrades($attemptid);
            }
        } catch (\Throwable $e) {
            debugging(
                "StudyQuest AI: deferred regrade check failed for attemptid={$attemptid}: " . $e->getMessage(),
                DEBUG_DEVELOPER
            );
        }
    }

    /**
     * Re-extract authoritative grading and evidence status when an attempt is regraded.
     */
    public static function quiz_attempt_regraded(\mod_quiz\event\attempt_regraded $event): void {
        $attemptid = (int)$event->objectid;
        self::safely_extract_attempt($attemptid, 'event_regraded');
    }

    /**
     * Re-extract authoritative grading when a question inside an attempt is manually graded.
     */
    public static function question_manually_graded(\mod_quiz\event\question_manually_graded $event): void {
        $data = $event->get_data();
        $attemptid = (int)($data['other']['attemptid'] ?? 0);
        if ($attemptid > 0) {
            self::safely_extract_attempt($attemptid, 'event_manual_grade');
        }
    }

    /**
     * Execute response extraction defensively with adhoc retry recovery on failure.
     */
    protected static function safely_extract_attempt(int $attemptid, string $trigger): void {
        global $DB;
        if ($attemptid <= 0) {
            return;
        }
        try {
            if (!$DB->get_manager()->table_exists('studyquestai_responses')) {
                return;
            }
            \local_studyquestai\local\response_service::extract_attempt($attemptid, [
                'trigger'                     => $trigger,
                'skip_if_completely_unmapped' => true,
            ]);
        } catch (\Throwable $e) {
            debugging(
                "StudyQuest AI: automatic response extraction failed for attemptid={$attemptid} ({$trigger}): " . $e->getMessage(),
                DEBUG_DEVELOPER
            );
            \local_studyquestai\local\response_service::enqueue_retry_for_attempt($attemptid, $e->getMessage());
        }
    }
}
