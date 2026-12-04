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
    [
        'eventname'   => '\mod_quiz\event\attempt_submitted',
        'callback'    => '\local_studyquestai\event\observer::quiz_attempt_submitted',
        'includefile' => null,
        'internal'    => false,
        'priority'    => 200,
    ],
    [
        'eventname'   => '\mod_quiz\event\attempt_regraded',
        'callback'    => '\local_studyquestai\event\observer::quiz_attempt_regraded',
        'includefile' => null,
        'internal'    => false,
        'priority'    => 200,
    ],
    [
        'eventname'   => '\mod_quiz\event\question_manually_graded',
        'callback'    => '\local_studyquestai\event\observer::question_manually_graded',
        'includefile' => null,
        'internal'    => false,
        'priority'    => 200,
    ],
    ['eventname' => '\\local_studyquestai\\event\\mastery_evidence_changed',
     'callback' => '\\local_studyquestai\\local\\mastery_observer::changed', 'internal' => false],
    ['eventname' => '\\mod_quiz\\event\\attempt_started',
     'callback' => '\\local_studyquestai\\local\\mastery_observer::attempt_changed', 'internal' => false],
    ['eventname' => '\\mod_quiz\\event\\attempt_deleted',
     'callback' => '\\local_studyquestai\\local\\mastery_observer::attempt_changed', 'internal' => false],
    ['eventname' => '\\core\\event\\user_deleted',
     'callback' => '\\local_studyquestai\\local\\mastery_observer::deleted', 'internal' => false],
    ['eventname' => '\\core\\event\\course_deleted',
     'callback' => '\\local_studyquestai\\local\\mastery_observer::deleted', 'internal' => false],
];
