<?php
// local/studyquestai/classes/task/sync_data.php
// Daily scheduled task: scans all StudyQuest AI folder records and removes
// any that belong to course modules that no longer exist in Moodle.
// Also removes orphaned opt-in records for folders that are no longer tracked.

namespace local_studyquestai\task;

defined('MOODLE_INTERNAL') || die();

class sync_data extends \core\task\scheduled_task {

    public function get_name() {
        return get_string('task_sync_data', 'local_studyquestai');
    }

    public function execute() {
        global $DB;

        mtrace('StudyQuest AI: starting daily sync...');

        // ── 1. Find orphaned studyquestai_folder rows ─────────────────────
        // A row is orphaned if its folderid no longer exists in course_modules.
        $all_folders = $DB->get_records('studyquestai_folder', [], '', 'id, folderid, quiz_id, courseid');

        $deleted_folder_count = 0;
        $deleted_quiz_count   = 0;

        foreach ($all_folders as $f) {
            $cm_exists = $DB->record_exists('course_modules', ['id' => $f->folderid]);
            if ($cm_exists) {
                continue; // Folder still alive — skip
            }

            // Folder was deleted outside our observer (e.g., course reset, bulk delete)
            mtrace("  Orphaned folder found: cmid={$f->folderid} (course {$f->courseid}) — cleaning up.");

            // Delete the AI quiz if it was generated and still exists
            if (!empty($f->quiz_id)) {
                $quiz_cm_exists = $DB->record_exists('course_modules', ['id' => $f->quiz_id]);
                if ($quiz_cm_exists) {
                    course_delete_module($f->quiz_id);
                    $deleted_quiz_count++;
                    mtrace("    Deleted AI quiz cmid={$f->quiz_id}");
                }
            }

            // Delete opt-in records
            $DB->delete_records('studyquestai_optin', ['folderid' => $f->folderid]);

            // Delete the folder record itself
            $DB->delete_records('studyquestai_folder', ['id' => $f->id]);

            $deleted_folder_count++;
        }

        // ── 2. Find orphaned opt-in rows ──────────────────────────────────
        // An opt-in row is orphaned if its folderid no longer has a row in studyquestai_folder.
        $orphan_optins = $DB->get_records_sql("
            SELECT o.id, o.folderid
            FROM {studyquestai_optin} o
            LEFT JOIN {studyquestai_folder} f ON f.folderid = o.folderid
            WHERE f.id IS NULL
        ");

        $deleted_optin_count = 0;
        foreach ($orphan_optins as $o) {
            $DB->delete_records('studyquestai_optin', ['id' => $o->id]);
            $deleted_optin_count++;
        }

        // ── 3. Find quizzes whose source folder has AI disabled ───────────
        // If a professor turns off AI for a folder, the quiz_id is set to null.
        // Those quiz course-modules would then be detached. This step does nothing
        // extra for now — the toggle already handles deletion — but we double-check.
        $detached_quizzes = $DB->get_records_sql("
            SELECT cm.id AS cmid
            FROM {course_modules} cm
            JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
            JOIN {quiz} q ON q.id = cm.instance
            WHERE q.name LIKE 'AI Generated Quiz%'
              AND NOT EXISTS (
                  SELECT 1 FROM {studyquestai_folder} sqf WHERE sqf.quiz_id = cm.id
              )
        ");

        $detached_count = 0;
        foreach ($detached_quizzes as $dq) {
            mtrace("  Detached AI quiz cmid={$dq->cmid} found — deleting.");
            course_delete_module($dq->cmid);
            $detached_count++;
        }

        // ── Summary ───────────────────────────────────────────────────────
        mtrace("StudyQuest AI: sync complete.");
        mtrace("  Orphaned folders cleaned:  $deleted_folder_count");
        mtrace("  Orphaned quizzes deleted:  $deleted_quiz_count");
        mtrace("  Orphaned opt-ins removed:  $deleted_optin_count");
        mtrace("  Detached quizzes removed:  $detached_count");
    }
}
