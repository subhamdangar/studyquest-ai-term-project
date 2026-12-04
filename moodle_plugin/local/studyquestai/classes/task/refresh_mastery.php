<?php
namespace local_studyquestai\task;
defined('MOODLE_INTERNAL') || die();
class refresh_mastery extends \core\task\adhoc_task {
    public function execute(): void {
        global $DB;
        $d=$this->get_custom_data();
        if (!$DB->record_exists('course',['id'=>$d->courseid]) || !$DB->record_exists('user',['id'=>$d->userid,'deleted'=>0])) { return; }
        \local_studyquestai\local\mastery_service::refresh((int)$d->courseid,(int)$d->userid,'durable_retry');
    }
}
