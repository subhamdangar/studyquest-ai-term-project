<?php
namespace local_studyquestai\task;
defined('MOODLE_INTERNAL') || die();
class prepare_adaptive extends \core\task\adhoc_task {
    public function execute(){global $USER;$old=$USER;\core\session\manager::set_user(get_admin());try{\local_studyquestai\local\adaptive_service::run_queue((int)($this->get_custom_data()->courseid??0));}finally{\core\session\manager::set_user($old);}}
}
