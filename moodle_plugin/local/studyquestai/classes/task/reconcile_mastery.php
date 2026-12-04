<?php
namespace local_studyquestai\task;
defined('MOODLE_INTERNAL') || die();
class reconcile_mastery extends \core\task\scheduled_task {
    public function get_name() { return get_string('masteryreconcile','local_studyquestai'); }
    public function execute(): void {
        $pairs=\local_studyquestai\local\mastery_service::pairs();
        try {
            foreach ($pairs as $p) {
                try { \local_studyquestai\local\mastery_service::refresh((int)$p->courseid,(int)$p->userid,'scheduled_reconciliation'); }
                catch (\Throwable $e) { mtrace('Mastery retry required: course '.$p->courseid.', user '.$p->userid); }
            }
        } finally { $pairs->close(); }
    }
}
