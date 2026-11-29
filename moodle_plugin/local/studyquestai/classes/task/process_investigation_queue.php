<?php
/**
 * Adhoc worker task that processes due jobs in the persistent priority-based
 * Step 9I investigation queue (`studyquestai_inv_jobs`).
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\task;

defined('MOODLE_INTERNAL') || die();

class process_investigation_queue extends \core\task\adhoc_task {

    public function execute() {
        global $DB;
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('studyquestai_inv_jobs')) {
            return;
        }
        $data = $this->get_custom_data();
        $course_id = !empty($data->courseid) ? (int)$data->courseid : 0;
        $max_jobs = !empty($data->max_jobs) ? (int)$data->max_jobs : 10;

        \local_studyquestai\local\investigation_queue_service::process_queue([
            'course_id'    => $course_id > 0 ? $course_id : null,
            'max_jobs'     => $max_jobs,
            'worker_label' => 'moodle_adhoc:' . getmypid(),
        ]);
    }
}
