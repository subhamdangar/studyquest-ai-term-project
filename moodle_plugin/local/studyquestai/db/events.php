<?php
// local/studyquestai/db/events.php
// Registers real-time event observers for the StudyQuest AI plugin.

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname'   => '\core\event\course_module_deleted',
        'callback'    => '\local_studyquestai\event\observer::course_module_deleted',
        'includefile' => null,
        'internal'    => false,
        'priority'    => 200,
    ],
];
