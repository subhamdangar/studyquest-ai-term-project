<?php
namespace local_studyquestai\event;
defined('MOODLE_INTERNAL') || die();
class mastery_evidence_changed extends \core\event\base {
    protected function init() { $this->data['crud']='u'; $this->data['edulevel']=self::LEVEL_OTHER; }
    public static function get_name() { return get_string('masteryevidencechanged','local_studyquestai'); }
    public function get_description() { return 'StudyQuest mastery evidence changed; derived profile refresh requested.'; }
}
