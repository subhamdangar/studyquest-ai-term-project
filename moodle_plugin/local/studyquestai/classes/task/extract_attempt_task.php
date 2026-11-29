<?php
/**
 * Adhoc retry task for recovering failed student response extractions (Step 8E).
 *
 * Queued automatically when real-time quiz submission / regrade event observers
 * encounter a transient failure, ensuring Moodle quiz submission never fails and
 * extraction recovers automatically during cron execution.
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\task;

defined('MOODLE_INTERNAL') || die();

class extract_attempt_task extends \core\task\adhoc_task {

    public function get_component(): string {
        return 'local_studyquestai';
    }

    public function execute(): void {
        $data = $this->get_custom_data();
        $attemptid = (int)($data->attemptid ?? 0);
        if ($attemptid <= 0) {
            mtrace('StudyQuest AI extract_attempt_task: skipped invalid attemptid.');
            return;
        }

        $res = \local_studyquestai\local\response_service::extract_attempt($attemptid, [
            'trigger'                     => (string)($data->trigger ?? 'adhoc_retry'),
            'skip_if_completely_unmapped' => true,
        ]);

        mtrace(
            "StudyQuest AI extract_attempt_task: attemptid={$attemptid} status={$res['status']}"
            . " created=" . ($res['created'] ?? 0) . " updated=" . ($res['updated'] ?? 0)
        );
    }
}
