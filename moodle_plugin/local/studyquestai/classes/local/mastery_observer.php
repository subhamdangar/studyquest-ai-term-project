<?php
namespace local_studyquestai\local;
defined('MOODLE_INTERNAL') || die();
class mastery_observer {
    public static function changed(\local_studyquestai\event\mastery_evidence_changed $event): void {
        try { mastery_service::refresh((int)$event->courseid,(int)$event->relateduserid,$event->other['reason']); }
        catch (\Throwable $e) {
            // The durable task was committed with invalidation. Never abort submission/review.
            debugging('StudyQuest mastery refresh deferred to durable retry.',DEBUG_DEVELOPER);
        }
    }
    public static function attempt_changed(\core\event\base $event): void {
        $userid=(int)($event->relateduserid ?: $event->userid);
        if ($userid && $event->courseid) { mastery_service::request_refresh((int)$event->courseid,$userid,'native_exposure_change'); }
    }
    public static function deleted(\core\event\base $event): void {
        global $DB;
        $where=$event->eventname==='\\core\\event\\user_deleted' ? ['userid'=>(int)$event->objectid] : ['courseid'=>(int)$event->objectid];
        if(isset($where['courseid'])){$DB->delete_records('studyquestai_source_support',$where);}
        foreach (['studyquestai_mastery','studyquestai_mastery_state','studyquestai_mastery_history','studyquestai_recommendations','studyquestai_adaptive_jobs'] as $table) { $DB->delete_records($table,$where); }
    }
}
