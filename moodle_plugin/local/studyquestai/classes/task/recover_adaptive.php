<?php
namespace local_studyquestai\task;
defined('MOODLE_INTERNAL') || die();
class recover_adaptive extends \core\task\scheduled_task {
    public function get_name(){return 'Recover adaptive assessment preparation';}
    public function execute(){global $USER;$old=$USER;\core\session\manager::set_user(get_admin());try{\local_studyquestai\local\adaptive_service::run_queue();}finally{\core\session\manager::set_user($old);}}
}
