<?php
// local/studyquestai/db/tasks.php
// Registers Moodle scheduled tasks for the StudyQuest AI plugin.

defined('MOODLE_INTERNAL') || die();

$tasks = [
    ['classname'=>'\\local_studyquestai\\task\\recover_adaptive','blocking'=>0,'minute'=>'*','hour'=>'*','day'=>'*','month'=>'*','dayofweek'=>'*'],
    [
        'classname'   => '\local_studyquestai\task\sync_data',
        'blocking'    => 0,
        'minute'      => '0',
        'hour'        => '2',      // 2 AM daily
        'day'         => '*',
        'month'       => '*',
        'dayofweek'   => '*',
        'disabled'    => 0,
    ],
    [
        'classname'   => '\local_studyquestai\task\refresh_investigation_queue',
        'blocking'    => 0,
        'minute'      => '*',
        'hour'        => '*',
        'day'         => '*',
        'month'       => '*',
        'dayofweek'   => '*',
        'disabled'    => 0,
    ],
    ['classname' => '\\local_studyquestai\\task\\reconcile_mastery', 'blocking' => 0,
     'minute' => '*/5', 'hour' => '*', 'day' => '*', 'month' => '*', 'dayofweek' => '*'],
];
