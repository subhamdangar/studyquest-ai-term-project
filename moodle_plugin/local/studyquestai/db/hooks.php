<?php
// local/studyquestai/db/hooks.php  (extend navigation for Moodle 4.x)
// This file is required by Moodle 4.3+ hook system. For older 4.x use local_extend_navigation below.

defined('MOODLE_INTERNAL') || die();

// For Moodle 4.0-4.2: extend navigation tree
function local_studyquestai_extend_navigation_course($navigation, $course, $context) {
    if (!has_capability('moodle/course:viewhiddenactivities', $context)) {
        return;
    }
    $url  = new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course->id]);
    $node = navigation_node::create(
        '🤖 AI Analytics',
        $url,
        navigation_node::TYPE_CUSTOM,
        null, null,
        new pix_icon('i/report', '')
    );
    $navigation->add_node($node);
}
