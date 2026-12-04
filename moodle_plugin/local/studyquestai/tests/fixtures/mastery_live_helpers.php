<?php
/** Native Moodle fixtures adapted from live_step8_verify.php; isolated test data only. */
function sq10_create_temp_user(string $prefix, string $suffix, string $password, array &$created_users): stdClass {
    global $DB;
    $u = (object)[
        'auth'       => 'manual',
        'confirmed'  => 1,
        'mnethostid' => 1,
        'username'   => "sq10_{$prefix}_{$suffix}",
        'password'   => $password,
        'firstname'  => ucfirst($prefix),
        'lastname'   => 'Step10',
        'email'      => "sq10_{$prefix}_{$suffix}@example.local",
    ];
    $u->id = user_create_user($u, true, false);
    $created_users[] = $u->id;
    return $DB->get_record('user', ['id' => $u->id], '*', MUST_EXIST);
}

function sq10_create_quiz_module(int $course_id, string $name): stdClass {
    global $DB;
    $quizmodule = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);
    $mod = new stdClass();
    $mod->course = $course_id;
    $mod->module = $quizmodule->id;
    $mod->modulename = 'quiz';
    $mod->name = $name;
    $mod->intro = '<p>Step10 Test Quiz</p>';
    $mod->introformat = FORMAT_HTML;
    $mod->section = 0;
    $mod->visible = 1;
    $mod->visibleoncoursepage = 1;
    $mod->quizpassword = '';
    $mod->grade = 10;
    $mod->sumgrades = 0;
    $mod->questionsperpage = 1;
    $mod->shuffleanswers = 1;
    $mod->preferredbehaviour = 'deferredfeedback';
    $mod->timeopen = 0; $mod->timeclose = 0; $mod->timelimit = 0; $mod->attempts = 0;
    $mod->grademethod = 1; $mod->decimalpoints = 2; $mod->questiondecimalpoints = -1;
    $mod->reviewattempt = 69904; $mod->reviewcorrectness = 69904; $mod->reviewmaxmarks = 69904;
    $mod->reviewmarks = 69904; $mod->reviewspecificfeedback = 69904; $mod->reviewgeneralfeedback = 69904;
    $mod->reviewrightanswer = 69904; $mod->reviewoverallfeedback = 69904;
    return add_moduleinfo($mod, get_course($course_id));
}

function sq10_cleanup_course_data(int $cid): void {
    global $DB;
    $dbman = $DB->get_manager();
    foreach (['studyquestai_inv_jobs', 'studyquestai_regrade_items', 'studyquestai_review_audit', 'studyquestai_challenges', 'studyquestai_qreviews', 'studyquestai_review_cfg'] as $tbl) {
        if ($dbman->table_exists(new xmldb_table($tbl))) {
            $DB->delete_records($tbl, ['courseid' => $cid]);
        }
    }
    $DB->delete_records('studyquestai_responses', ['courseid' => $cid]);
    foreach ($DB->get_records('studyquestai_assessments', ['courseid' => $cid]) as $ad) {
        if (!empty($ad->quiz_cmid) && $DB->record_exists('course_modules', ['id' => $ad->quiz_cmid])) {
            @course_delete_module((int)$ad->quiz_cmid);
        }
        $DB->delete_records('studyquestai_assessment_questions', ['assessmentid' => $ad->id]);
    }
    $DB->delete_records('studyquestai_assessments', ['courseid' => $cid]);

    $folderids = $DB->get_fieldset_select('studyquestai_folder', 'folderid', 'courseid = ?', [$cid]);
    foreach ($folderids as $fid) {
        $DB->delete_records('studyquestai_optin', ['folderid' => $fid]);
    }
    $DB->delete_records('studyquestai_folder', ['courseid' => $cid]);

    foreach ($DB->get_records('studyquestai_questions', ['courseid' => $cid]) as $q) {
        foreach ($DB->get_records('studyquestai_qversions', ['questionid' => $q->id]) as $qv) {
            $DB->delete_records('studyquestai_moodle_qmap', ['qversionid' => $qv->id]);
            $DB->delete_records('studyquestai_validation', ['qversionid' => $qv->id]);
            $DB->delete_records('studyquestai_doc_questions', ['qversionid' => $qv->id]);
        }
        $DB->delete_records('studyquestai_qversions', ['questionid' => $q->id]);
    }
    $DB->delete_records('studyquestai_questions', ['courseid' => $cid]);
    $DB->delete_records('studyquestai_topic_aliases', ['courseid' => $cid]);
    $DB->delete_records('studyquestai_topics', ['courseid' => $cid]);
    $DB->delete_records('studyquestai_documents', ['courseid' => $cid]);

    $coursectx = context_course::instance($cid, IGNORE_MISSING);
    if ($coursectx) {
        get_file_storage()->delete_area_files($coursectx->id, 'local_studyquestai');
    }
}

/**
 * Helper to create a real Moodle quiz attempt through Moodle's question engine
 * (simulating multiple answer changes before finish, unanswered slots, flags, etc.).
 */
function sq10_run_quiz_attempt(
    stdClass $quiz_mod,
    stdClass $user,
    int $attemptnum,
    array $actions_by_slot,
    bool $finish = true,
    bool $preview = false,
    array $flagged_slots = []
): stdClass {
    global $DB;
    $quiz = $DB->get_record('quiz', ['id' => $quiz_mod->instance], '*', MUST_EXIST);
    $cm = get_coursemodule_from_id('quiz', $quiz_mod->coursemodule, $quiz->course, false, MUST_EXIST);
    $quizobj = new \mod_quiz\quiz_settings($quiz, $cm, get_course($quiz->course));

    $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
    $quba->set_preferred_behaviour($quiz->preferredbehaviour);

    $slots = $DB->get_records_sql(
        "SELECT qs.slot, qs.maxmark, qr.questionbankentryid, qr.version, qv.questionid AS moodle_qid
           FROM {quiz_slots} qs
           JOIN {question_references} qr ON qr.itemid = qs.id AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
           JOIN {question_versions} qv ON qv.questionbankentryid = qr.questionbankentryid
            AND qv.version = COALESCE(qr.version, (SELECT MAX(v2.version) FROM {question_versions} v2 WHERE v2.questionbankentryid = qr.questionbankentryid))
          WHERE qs.quizid = ?
       ORDER BY qs.slot ASC",
        [$quiz->id]
    );

    $now = time();
    foreach ($slots as $s) {
        $q = \question_bank::load_question((int)$s->moodle_qid);
        $slot = $quba->add_question($q, (float)$s->maxmark);
        $quba->start_question($slot);
    }
    \question_engine::save_questions_usage_by_activity($quba);

    // Reload to ensure slot question_attempt DB IDs are populated cleanly.
    $quba = \question_engine::load_questions_usage_by_activity($quba->get_id());

    // Process multiple answer transitions per slot cleanly in question engine!
    $layout = [];
    foreach ($quba->get_slots() as $slot) {
        $layout[] = $slot;
        $layout[] = 0;
        $qa = $quba->get_question_attempt($slot);
        $order_str = $qa->get_last_qt_var('_order', '');
        $order_ids = $order_str !== '' ? array_map('intval', explode(',', $order_str)) : [];

        if (isset($actions_by_slot[$slot])) {
            foreach ($actions_by_slot[$slot] as $step_spec) {
                $submitted = [];
                if (isset($step_spec['choose_answerid'])) {
                    $idx = array_search((int)$step_spec['choose_answerid'], $order_ids, true);
                    sq10_assert($idx !== false, "Answer id {$step_spec['choose_answerid']} not found in slot $slot order");
                    $submitted['answer'] = (string)$idx;
                } elseif (isset($step_spec['raw_index'])) {
                    $submitted['answer'] = (string)$step_spec['raw_index'];
                }
                if (!empty($submitted)) {
                    $quba->process_action($slot, $submitted, $now, $user->id);
                }
            }
        }
        if (in_array((int)$slot, $flagged_slots, true)) {
            $qa->set_flagged(true);
        }
    }

    if ($finish) {
        $quba->finish_all_questions($now);
    }
    \question_engine::save_questions_usage_by_activity($quba);

    $attempt = new stdClass();
    $attempt->quiz = (int)$quiz->id;
    $attempt->userid = (int)$user->id;
    $attempt->attempt = $attemptnum;
    $attempt->uniqueid = (int)$quba->get_id();
    $attempt->layout = implode(',', $layout);
    $attempt->currentpage = 0;
    $attempt->preview = $preview ? 1 : 0;
    $attempt->state = $finish ? 'finished' : 'inprogress';
    $attempt->timestart = $now - 30;
    $attempt->timefinish = $finish ? $now : 0;
    $attempt->timemodified = $now;
    $attempt->sumgrades = $finish ? $quba->get_total_mark() : null;
    $attempt->id = $DB->insert_record('quiz_attempts', $attempt);

    return $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
}

