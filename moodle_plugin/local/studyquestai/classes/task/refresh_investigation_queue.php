<?php
/**
 * Scheduled maintenance task for Step 9I persistent investigation queue:
 *   - Recovers expired leases / stale jobs cleanly
 *   - Recalculates priority scores so age_days increases cleanly over time
 *   - Dispatches due retry_scheduled and queued jobs within concurrency/budget caps
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\task;

defined('MOODLE_INTERNAL') || die();

class refresh_investigation_queue extends \core\task\scheduled_task {

    public function get_name() {
        return get_string('task_refresh_investigation_queue', 'local_studyquestai');
    }

    public function execute() {
        global $DB;
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('studyquestai_inv_jobs') || !$dbman->table_exists('studyquestai_qreviews')) {
            return;
        }

        \local_studyquestai\local\investigation_queue_service::recalculate_course_priorities(null);
        \local_studyquestai\local\investigation_queue_service::recover_stale_jobs();
        \local_studyquestai\local\investigation_queue_service::process_queue([
            'max_jobs'     => 10,
            'worker_label' => 'moodle_cron:' . getmypid(),
        ]);
    }
}
