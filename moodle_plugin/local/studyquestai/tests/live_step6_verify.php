<?php
/**
 * Live Moodle CLI integration & schema verification script for Step 6.
 *
 * Exercises scenarios 1-14 against the real Moodle 4.4.12 runtime and MySQL DB
 * inside an isolated temporary course created and cleaned up by this script.
 * Never modifies or deletes pre-existing studyquestai_folder / studyquestai_optin data.
 *
 * Run via: php local/studyquestai/tests/live_step6_verify.php
 *
 * @package local_studyquestai
 */

define('CLI_SCRIPT', true);

// Locate Moodle config.php relative to installed plugin or dev path.
$configpaths = [
    __DIR__ . '/../../../config.php',
    '/Users/subham/Desktop/Term Project/moodle/config.php',
];
$loaded = false;
foreach ($configpaths as $cp) {
    if (file_exists($cp)) {
        require_once($cp);
        $loaded = true;
        break;
    }
}
if (!$loaded) {
    fwrite(STDERR, "Could not locate Moodle config.php\n");
    exit(1);
}

require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->libdir . '/adminlib.php');

use local_studyquestai\local\question_bank_service;
use local_studyquestai\local\quiz_mapper;

function sq_assert(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: $msg");
    }
}

function sq_http_json(string $url, array $payload = [], string $method = 'POST'): array {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err) {
        throw new RuntimeException("HTTP error calling $url: $err");
    }
    return ['code' => $code, 'body' => json_decode((string)$body, true), 'raw' => $body];
}

$DB->set_debug(false);

// Set CLI user as primary site admin.
$admin = get_admin();
\core\session\manager::set_user($admin);

echo "=== StudyQuest AI Step 6 Live Verification ===\n";

// 0. Check pre-existing data intact & schema present.
$dbman = $DB->get_manager();
$expected_tables = [
    'studyquestai_folder',
    'studyquestai_optin',
    'studyquestai_documents',
    'studyquestai_topics',
    'studyquestai_topic_aliases',
    'studyquestai_questions',
    'studyquestai_qversions',
    'studyquestai_validation',
    'studyquestai_moodle_qmap',
    'studyquestai_doc_questions',
];
foreach ($expected_tables as $tbl) {
    sq_assert($dbman->table_exists(new xmldb_table($tbl)), "Table $tbl must exist");
}
$folder_before = $DB->count_records('studyquestai_folder');
$optin_before  = $DB->count_records('studyquestai_optin');
$ver_rec = $DB->get_field('config_plugins', 'value', ['plugin' => 'local_studyquestai', 'name' => 'version']);
sq_assert((int)$ver_rec >= 2024010200, "Installed plugin version must be >= 2024010200, got $ver_rec");
echo "[PASS] 1-2. Schema & migration verified (version=$ver_rec, preserved folders=$folder_before, optins=$optin_before)\n";

// Clean up any aborted prior SQ6V_% temporary verification courses if present.
$stale = $DB->get_records_select('course', $DB->sql_like('shortname', ':sn'), ['sn' => 'SQ6V\_%']);
foreach ($stale as $sc) {
    delete_course($sc, false);
}

// Create an isolated temporary test course & users for verification.
$suffix = substr(md5((string)microtime(true)), 0, 8);
$testcourse = create_course((object)[
    'fullname'  => "Step6 Verify Course $suffix",
    'shortname' => "SQ6V_$suffix",
    'category'  => 1,
    'visible'   => 0,
]);
$course_id = (int)$testcourse->id;
$coursecontext = context_course::instance($course_id);

// Find an existing student & teacher or enrol student1/teacher1 temporarily.
$student = $DB->get_record('user', ['username' => 'student1', 'deleted' => 0]);
$teacher = $DB->get_record('user', ['username' => 'teacher1', 'deleted' => 0]);
$created_tokens = [];

$enrol = enrol_get_plugin('manual');
$enrolinst = $DB->get_record('enrol', ['courseid' => $course_id, 'enrol' => 'manual']);
if (!$enrolinst) {
    $enrol->add_instance($testcourse);
    $enrolinst = $DB->get_record('enrol', ['courseid' => $course_id, 'enrol' => 'manual'], '*', MUST_EXIST);
}
$student_role = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
$teacher_role = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);

$created_quizzes = [];
$quiz1_cmid = 0;
$quiz2_cmid = 0;

try {
    if ($student) {
        $enrol->enrol_user($enrolinst, $student->id, $student_role->id);
    }
    if ($teacher) {
        $enrol->enrol_user($enrolinst, $teacher->id, $teacher_role->id);
    }

    // Create two native Moodle quiz modules inside the isolated test course.
    $quizmodule = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);
    $make_quiz = function (string $name) use ($course_id, $quizmodule) {
        $mod = new stdClass();
        $mod->course = $course_id;
        $mod->module = $quizmodule->id;
        $mod->modulename = 'quiz';
        $mod->name = $name;
        $mod->intro = '<p>Test quiz</p>';
        $mod->introformat = FORMAT_HTML;
        $mod->section = 0;
        $mod->visible = 1;
        $mod->quizpassword = '';
        $mod->grade = 100;
        $mod->sumgrades = 0;
        $mod->questionsperpage = 1;
        $mod->preferredbehaviour = 'deferredfeedback';
        $mod->timeopen = 0;
        $mod->timeclose = 0;
        $mod->timelimit = 0;
        $mod->attempts = 0;
        $mod->grademethod = 1;
        $mod->decimalpoints = 2;
        $mod->questiondecimalpoints = -1;
        $mod->reviewattempt = 69904;
        $mod->reviewcorrectness = 4368;
        $mod->reviewmaxmarks = 69904;
        $mod->reviewmarks = 69904;
        $mod->reviewspecificfeedback = 4368;
        $mod->reviewgeneralfeedback = 4368;
        $mod->reviewrightanswer = 4368;
        $mod->reviewoverallfeedback = 4368;
        return add_moduleinfo($mod, get_course($course_id));
    };

    $q1_mod = $make_quiz('Step6 Verify Quiz 1');
    $q2_mod = $make_quiz('Step6 Verify Quiz 2');
    $quiz1_cmid = (int)$q1_mod->coursemodule;
    $quiz2_cmid = (int)$q2_mod->coursemodule;
    $ctx1 = context_module::instance($quiz1_cmid);
    $ctx2 = context_module::instance($quiz2_cmid);

    // 3 & 5. Persist initial unique pool (2 selected + 2 unselected banked = 4 total).
    $pdf1_bytes = "%PDF-1.4\nSynthetic Decision Trees v1\n%%EOF";
    $pdf1_hash  = hash('sha256', $pdf1_bytes);

    $batch1 = [
        'course_id'    => $course_id,
        'folder_id'    => 999001,
        'filename'     => 'Decision_Trees.pdf',
        'content_hash' => $pdf1_hash,
        'filesize'     => strlen($pdf1_bytes),
        'pdf_base64'   => base64_encode($pdf1_bytes),
        'questions'    => [
            [
                'question'           => 'What is Gini Impurity for a 50/50 binary split?',
                'options'            => ['0.50', '0.00', '0.25', '1.00'],
                'correct'            => 0,
                'explanation'        => '1 - (0.5^2 + 0.5^2) = 0.50.',
                'topic'              => 'Decision Trees',
                'subtopic'           => 'Impurity Measures',
                'raw_topic'          => 'DT Overview',
                'raw_subtopic'       => 'Gini and Entropy',
                'question_type'      => 'numerical',
                'difficulty'         => 'medium',
                'learning_objective' => 'Calculate Gini impurity',
                'chunk_id'           => 0,
                'pages'              => [1, 2],
                'was_selected'       => true,
                'quality_score'      => 0.95,
                'validation'         => [
                    'decision'        => 'repaired',
                    'reasoning'       => 'Verified 0.50 after fixing correct index.',
                    'solved_index'    => 0,
                    'quality_score'   => 0.95,
                    'repair_attempts' => 1,
                    'issues'          => ['Initial index off by one'],
                    'repair_history'  => ['Fixed correct answer index to 0'],
                ],
            ],
            [
                'question'           => 'Why does Random Forest sample features at each split?',
                'options'            => ['To decorrelate trees', 'To increase depth', 'To skip training', 'To remove labels'],
                'correct'            => 0,
                'explanation'        => 'Feature subsampling reduces correlation among trees.',
                'topic'              => 'Decision Trees',
                'subtopic'           => 'Random Forests',
                'question_type'      => 'conceptual',
                'difficulty'         => 'easy',
                'learning_objective' => 'Explain variance reduction',
                'chunk_id'           => 1,
                'pages'              => [3],
                'was_selected'       => true,
                'quality_score'      => 0.91,
                'validation'         => ['decision' => 'accepted', 'reasoning' => 'Grounded', 'solved_index' => 0, 'quality_score' => 0.91, 'repair_attempts' => 0, 'issues' => [], 'repair_history' => []],
            ],
            [
                'question'           => 'How does cost-complexity pruning simplify a tree?',
                'options'            => ['Penalizes leaf count', 'Adds extra depth', 'Deletes root node', 'Doubles learning rate'],
                'correct'            => 0,
                'explanation'        => 'Alpha * |T| penalizes excessive leaves.',
                'topic'              => 'Decision Tree', // singular variant -> should conservatively resolve to Decision Trees!
                'subtopic'           => 'Pruning',
                'question_type'      => 'conceptual',
                'difficulty'         => 'hard',
                'learning_objective' => 'Analyze tree regularization',
                'chunk_id'           => 2,
                'pages'              => [4],
                'was_selected'       => false, // Banked only!
                'quality_score'      => 0.87,
                'validation'         => ['decision' => 'accepted', 'reasoning' => 'Valid', 'solved_index' => 0, 'quality_score' => 0.87, 'repair_attempts' => 0, 'issues' => [], 'repair_history' => []],
            ],
            [
                'question'           => 'How do Classification Trees differ from Regression Trees?',
                'options'            => ['Discrete class vs continuous value predictions', 'Same split criterion', 'Only binary features', 'No leaf nodes'],
                'correct'            => 0,
                'explanation'        => 'Classification predicts classes; regression predicts continuous outputs.',
                'topic'              => 'Classification Trees',
                'subtopic'           => 'Regression Trees',
                'question_type'      => 'interpretation',
                'difficulty'         => 'medium',
                'learning_objective' => 'Distinguish tree tasks',
                'chunk_id'           => 3,
                'pages'              => [5],
                'was_selected'       => false, // Banked only!
                'quality_score'      => 0.84,
                'validation'         => ['decision' => 'accepted', 'reasoning' => 'Valid', 'solved_index' => 0, 'quality_score' => 0.84, 'repair_attempts' => 0, 'issues' => [], 'repair_history' => []],
            ],
        ],
    ];

    $res1 = question_bank_service::persist_question_batch($batch1);
    sq_assert(count($res1['questions']) === 4, 'All 4 unique questions (selected + unselected) must persist');
    sq_assert($res1['document']['doc_version'] === 1, 'Initial doc_version must be 1');
    sq_assert(!empty($res1['document']['moodle_file_id']), 'PDF bytes must be archived in Moodle file_storage');
    $doc1_info = question_bank_service::get_document($course_id, $res1['document']['document_id'], true);
    sq_assert(base64_decode($doc1_info['pdf_base64']) === $pdf1_bytes, 'Archived PDF bytes must match exact original PDF');
    echo "[PASS] 3. Complete unique pool persisted (selected + banked) & exact source PDF archived in Moodle file_storage\n";

    // 5 & 7 & 8. Repeated PDF upload + reordered options + conservative topic consistency!
    $batch_repeat = $batch1;
    // Reorder options of Q0 so '0.50' moves from index 0 -> index 3!
    $batch_repeat['questions'][0]['options'] = ['1.00', '0.25', '0.00', '0.50'];
    $batch_repeat['questions'][0]['correct'] = 3;
    $res_repeat = question_bank_service::persist_question_batch($batch_repeat);

    sq_assert($res_repeat['document']['document_id'] === $res1['document']['document_id'], 'Repeated PDF must reuse document record');
    sq_assert($res_repeat['document']['created'] === false, 'Repeated PDF must not create duplicate document');
    sq_assert($res_repeat['questions'][0]['question_id'] === $res1['questions'][0]['question_id'], 'Reordered options must produce identical fingerprint & reuse question_id');
    sq_assert($res_repeat['questions'][0]['reused_question'] === true, 'Reordered question must be reused');
    sq_assert($res_repeat['questions'][2]['topic_id'] === $res_repeat['questions'][0]['topic_id'], "'Decision Tree' must conservatively map to 'Decision Trees' topic_id");
    sq_assert($res_repeat['questions'][3]['topic_id'] !== $res_repeat['questions'][0]['topic_id'], "'Classification Trees' must NOT auto-merge with 'Decision Trees'");
    sq_assert($res_repeat['questions'][3]['topic_id'] !== $res_repeat['questions'][3]['subtopic_id'], 'Topic and subtopic hierarchy levels must stay distinct');
    echo "[PASS] 5, 7, 8. Repeated PDF dedup, order-independent fingerprinting, & conservative topic IDs verified\n";

    // 6. Modified PDF version detection!
    $pdf2_bytes = "%PDF-1.4\nSynthetic Decision Trees v2 UPDATED\n%%EOF";
    $batch_v2 = $batch1;
    $batch_v2['content_hash'] = hash('sha256', $pdf2_bytes);
    $batch_v2['filesize']     = strlen($pdf2_bytes);
    $batch_v2['pdf_base64']   = base64_encode($pdf2_bytes);
    $res_v2 = question_bank_service::persist_question_batch($batch_v2);
    sq_assert($res_v2['document']['doc_version'] === 2, 'Modified PDF must increment doc_version to 2');
    sq_assert($res_v2['document']['parent_document_id'] === $res1['document']['document_id'], 'doc v2 must reference parent_document_id');
    $doc1_after = question_bank_service::get_document($course_id, $res1['document']['document_id'], true);
    $doc2_after = question_bank_service::get_document($course_id, $res_v2['document']['document_id'], true);
    sq_assert($doc1_after['is_latest'] === false && $doc2_after['is_latest'] === true, 'is_latest flag must move to v2');
    sq_assert(base64_decode($doc1_after['pdf_base64']) === $pdf1_bytes, 'Exact PDF v1 remains accessible after v2 upload');
    sq_assert(base64_decode($doc2_after['pdf_base64']) === $pdf2_bytes, 'Exact PDF v2 independently accessible');
    echo "[PASS] 6. Modified PDF v2 detected and both exact PDF versions remain accessible\n";

    // 7b. Question versioning: explicit update/repair creates version_num = 2 preserving question_id.
    $qid0 = $res1['questions'][0]['question_id'];
    $qv1_id = $res1['questions'][0]['qversion_id'];
    $res_q_v2 = question_bank_service::persist_question_batch([
        'course_id'    => $course_id,
        'folder_id'    => 999001,
        'filename'     => 'Decision_Trees.pdf',
        'content_hash' => $pdf1_hash,
        'questions'    => [
            [
                'question_id'        => $qid0,
                'question'           => 'What is Gini Impurity for a 50/50 binary split?',
                'options'            => ['0.50', '0.00', '0.25', '1.00'],
                'correct'            => 0,
                'explanation'        => 'Updated v2 detailed explanation: Gini = 1 - (0.25 + 0.25) = 0.50.',
                'topic'              => 'Decision Trees',
                'subtopic'           => 'Impurity Measures',
                'question_type'      => 'numerical',
                'difficulty'         => 'medium',
                'learning_objective' => 'Calculate Gini impurity',
                'chunk_id'           => 0,
                'pages'              => [1, 2],
                'was_selected'       => true,
                'quality_score'      => 0.99,
            ],
        ],
    ]);
    $qv2_id = $res_q_v2['questions'][0]['qversion_id'];
    sq_assert($res_q_v2['questions'][0]['question_id'] === $qid0, 'Version 2 must keep same permanent question_id');
    sq_assert($res_q_v2['questions'][0]['version_num'] === 2, 'Updated question must increment version_num to 2');

    // 9 & 10. Moodle Quiz Mapping, Reuse, Pinning, Answer IDs, No Duplicate Slots!
    $q_for_quiz1 = [
        ['question' => $batch1['questions'][0]['question'], 'options' => $batch1['questions'][0]['options'], 'correct' => 0, 'explanation' => $batch1['questions'][0]['explanation'], 'qversion_id' => $qv1_id, 'question_id' => $qid0],
        ['question' => $batch1['questions'][1]['question'], 'options' => $batch1['questions'][1]['options'], 'correct' => 0, 'explanation' => $batch1['questions'][1]['explanation'], 'qversion_id' => $res1['questions'][1]['qversion_id'], 'question_id' => $res1['questions'][1]['question_id']],
    ];
    $map1 = quiz_mapper::add_questions_to_quiz($course_id, $q1_mod->instance, $quiz1_cmid, $ctx1->id, $q_for_quiz1);
    sq_assert($map1['created_count'] === 2 && $map1['slots_added'] === 2, 'Quiz 1 creates 2 native Moodle questions');
    sq_assert(count($map1['mappings'][0]['moodle_answerids']) === 4, 'All 4 native Moodle answer IDs must be mapped');
    $qbe_id_0 = $map1['mappings'][0]['moodle_qbankentryid'];

    // Retry adding SAME questions to Quiz 1 -> must reuse Moodle questions AND skip duplicate slots!
    $map1_retry = quiz_mapper::add_questions_to_quiz($course_id, $q1_mod->instance, $quiz1_cmid, $ctx1->id, $q_for_quiz1);
    sq_assert($map1_retry['reused_count'] === 2 && $map1_retry['slots_added'] === 0 && $map1_retry['slots_skipped_duplicate'] === 2,
        'Retry on Quiz 1 must reuse Moodle questions and prevent duplicate quiz slots');

    // Add qversion v2 of question 0 to Quiz 2 (plus reuse question 1 v1!).
    $q_for_quiz2 = [
        ['question' => 'v2', 'options' => ['0.50', '0.00', '0.25', '1.00'], 'correct' => 0, 'explanation' => 'v2', 'qversion_id' => $qv2_id, 'question_id' => $qid0],
        $q_for_quiz1[1],
    ];
    $map2 = quiz_mapper::add_questions_to_quiz($course_id, $q2_mod->instance, $quiz2_cmid, $ctx2->id, $q_for_quiz2);
    sq_assert($map2['mappings'][0]['moodle_qbankentryid'] === $qbe_id_0, 'qversion v2 must attach to SAME Moodle question_bank_entries id');
    sq_assert($map2['mappings'][0]['moodle_version'] === 2, 'qversion v2 must create Moodle question_versions version=2');
    sq_assert($map2['mappings'][1]['reused'] === true && $map2['mappings'][1]['moodle_questionid'] === $map1['mappings'][1]['moodle_questionid'],
        'Question 1 v1 must be reused in Quiz 2 without creating a duplicate mdl_question');

    // Verify Quiz 1 slot reference stayed PINNED to Moodle version 1 while Quiz 2 is pinned to version 2!
    $ref1_ver = $DB->get_field('question_references', 'version', [
        'usingcontextid' => $ctx1->id, 'component' => 'mod_quiz', 'questionarea' => 'slot', 'questionbankentryid' => $qbe_id_0,
    ]);
    $ref2_ver = $DB->get_field('question_references', 'version', [
        'usingcontextid' => $ctx2->id, 'component' => 'mod_quiz', 'questionarea' => 'slot', 'questionbankentryid' => $qbe_id_0,
    ]);
    sq_assert((int)$ref1_ver === 1 && (int)$ref2_ver === 2, "Quiz 1 reference must stay pinned at v1 ($ref1_ver) while Quiz 2 uses v2 ($ref2_ver)");

    // Verify correct answer ID in Moodle question_answers has fraction = 1.0 even with shuffleanswers=1!
    $correct_aid = $map1['mappings'][0]['correct_answerid'];
    $ans_frac = (float)$DB->get_field('question_answers', 'fraction', ['id' => $correct_aid]);
    $shuffle_flag = (int)$DB->get_field('qtype_multichoice_options', 'shuffleanswers', ['questionid' => $map1['mappings'][0]['moodle_questionid']]);
    sq_assert(abs($ans_frac - 1.0) < 0.0001 && $shuffle_flag === 1, 'Mapped correct_answerid must have fraction=1.0 with shuffleanswers=1');
    echo "[PASS] 9-10. Moodle 4.4 mapping, reuse, version pinning, shuffled answer IDs, & slot deduplication verified\n";

    // 11. Retrieval, filtering, and lifecycle statuses!
    $ret_hard = question_bank_service::retrieve_questions([
        'course_id'         => $course_id,
        'difficulty'        => 'hard',
        'min_quality_score' => 0.85,
        'exclude_question_ids' => [$qid0],
    ], true);
    sq_assert($ret_hard['count'] === 1 && $ret_hard['questions'][0]['was_selected'] === false, 'Filter must return banked unselected hard question');

    question_bank_service::update_question_status($course_id, $res1['questions'][2]['question_id'], 'quarantined');
    $ret_active = question_bank_service::retrieve_questions(['course_id' => $course_id, 'status' => 'active'], true);
    $ret_quar = question_bank_service::retrieve_questions(['course_id' => $course_id, 'status' => 'quarantined'], true);
    sq_assert($ret_active['count'] === 3 && $ret_quar['count'] === 1, 'Lifecycle status filtering (active vs quarantined) must work');

    // Role permission filtering: student-mode retrieval MUST strip answer keys!
    $ret_student = question_bank_service::retrieve_questions(['course_id' => $course_id], false);
    sq_assert($ret_student['answer_keys_included'] === false, 'Student retrieval must mark answer_keys_included=false');
    sq_assert(!array_key_exists('correct', $ret_student['questions'][0])
        && !array_key_exists('correct_index', $ret_student['questions'][0])
        && !array_key_exists('solved_index', $ret_student['questions'][0]['validation']),
        'Student retrieval must strip correct answer keys and solved_index');
    echo "[PASS] 11. Retrieval, multi-filtering, lifecycle statuses, and answer key stripping verified\n";

    // 12. Transaction rollback verification!
    $qcount_before_fail = $DB->count_records('studyquestai_questions', ['courseid' => $course_id]);
    $rollback_threw = false;
    try {
        $bad_batch = $batch1;
        $bad_batch['questions'] = [
            $batch1['questions'][0],
            ['question' => '', 'options' => ['only1'], 'correct' => 9], // Invalid item mid-batch!
        ];
        question_bank_service::persist_question_batch($bad_batch);
    } catch (Throwable $e) {
        $rollback_threw = true;
    }
    $qcount_after_fail = $DB->count_records('studyquestai_questions', ['courseid' => $course_id]);
    sq_assert($rollback_threw && $qcount_after_fail === $qcount_before_fail, 'Failed mid-batch transaction must roll back cleanly');
    echo "[PASS] 12. Transaction rollback on mid-batch error verified\n";

    // 4 & 13. Real HTTP endpoint checks against localhost:8080 (across separate HTTP process!).
    $mobile_service = $DB->get_record('external_services', ['shortname' => 'moodle_mobile_app', 'enabled' => 1], '*', MUST_EXIST);
    $make_temp_token = function (int $userid, int $validuntil = 0) use ($DB, $mobile_service, &$created_tokens) {
        $t = new stdClass();
        $t->token = bin2hex(random_bytes(16));
        $t->tokentype = 0;
        $t->userid = $userid;
        $t->externalserviceid = $mobile_service->id;
        $t->contextid = context_system::instance()->id;
        $t->creatorid = $userid;
        $t->timecreated = time();
        $t->validuntil = $validuntil;
        $t->id = $DB->insert_record('external_tokens', $t);
        $created_tokens[] = $t->id;
        return $t->token;
    };

    $api_url = $CFG->wwwroot . '/local/studyquestai/question_bank_api.php';
    $r_noauth = sq_http_json($api_url, ['action' => 'query', 'course_id' => $course_id]);
    sq_assert($r_noauth['code'] === 401, "Missing token must return 401, got {$r_noauth['code']}");

    $r_badtok = sq_http_json($api_url, ['action' => 'query', 'course_id' => $course_id, 'token' => 'bogus-token']);
    sq_assert($r_badtok['code'] === 401, "Invalid token must return 401, got {$r_badtok['code']}");

    $admin_tok = $make_temp_token($admin->id, time() + 600);
    $expired_tok = $make_temp_token($admin->id, time() - 60);
    $r_exp = sq_http_json($api_url, ['action' => 'query', 'course_id' => $course_id, 'token' => $expired_tok]);
    sq_assert($r_exp['code'] === 401, "Expired token must return 401, got {$r_exp['code']}");

    if ($student) {
        $stud_tok = $make_temp_token($student->id, time() + 600);
        $r_stud_write = sq_http_json($api_url, [
            'action' => 'update_status', 'course_id' => $course_id, 'question_id' => $qid0, 'status' => 'retired', 'token' => $stud_tok,
        ]);
        sq_assert($r_stud_write['code'] === 403, "Student write must be rejected 403, got {$r_stud_write['code']} body={$r_stud_write['raw']}");

        $r_stud_read = sq_http_json($api_url, ['action' => 'query', 'course_id' => $course_id, 'token' => $stud_tok]);
        sq_assert($r_stud_read['code'] === 200 && $r_stud_read['body']['answer_keys_included'] === false,
            'Student HTTP query must succeed without answer keys');
        sq_assert(!array_key_exists('correct', $r_stud_read['body']['questions'][0]),
            'Student HTTP query JSON must omit answer key');
    }

    $r_admin_read = sq_http_json($api_url, ['action' => 'query', 'course_id' => $course_id, 'token' => $admin_tok, 'limit' => 2]);
    sq_assert($r_admin_read['code'] === 200 && $r_admin_read['body']['answer_keys_included'] === true && $r_admin_read['body']['count'] === 2,
        'Admin HTTP query across separate process must persist & return answer keys + limit');

    echo "EXAMPLE_STORED_RECORD=" . json_encode($r_admin_read['body']['questions'][0], JSON_UNESCAPED_SLASHES) . "\n";

    // Mismatched quiz/course check in create_quiz_questions.php!
    $cq_url = $CFG->wwwroot . '/local/studyquestai/create_quiz_questions.php';
    $r_mismatch = sq_http_json($cq_url, [
        'token' => $admin_tok, 'course_id' => $course_id, 'quiz_id' => $q1_mod->instance, 'quiz_cmid' => $quiz2_cmid, 'context_id' => $ctx1->id,
        'questions' => [$q_for_quiz1[0]],
    ]);
    sq_assert($r_mismatch['code'] === 400, "Mismatched quiz_cmid/quiz_id must fail 400, got {$r_mismatch['code']}");
    echo "[PASS] 4, 13, 14. Separate HTTP process persistence, token/capability security & context validation verified\n";

} finally {
    // Clean up ONLY the temporary verification course, tokens, and records we created.
    foreach ($created_tokens as $tid) {
        $DB->delete_records('external_tokens', ['id' => $tid]);
    }
    if ($quiz1_cmid) {
        @course_delete_module($quiz1_cmid);
    }
    if ($quiz2_cmid) {
        @course_delete_module($quiz2_cmid);
    }
    $qs = $DB->get_records('studyquestai_questions', ['courseid' => $course_id]);
    foreach ($qs as $q) {
        $qvs = $DB->get_records('studyquestai_qversions', ['questionid' => $q->id]);
        foreach ($qvs as $qv) {
            $DB->delete_records('studyquestai_moodle_qmap', ['qversionid' => $qv->id]);
            $DB->delete_records('studyquestai_validation', ['qversionid' => $qv->id]);
            $DB->delete_records('studyquestai_doc_questions', ['qversionid' => $qv->id]);
        }
        $DB->delete_records('studyquestai_qversions', ['questionid' => $q->id]);
    }
    $DB->delete_records('studyquestai_questions', ['courseid' => $course_id]);
    $DB->delete_records('studyquestai_topic_aliases', ['courseid' => $course_id]);
    $DB->delete_records('studyquestai_topics', ['courseid' => $course_id]);
    $DB->delete_records('studyquestai_documents', ['courseid' => $course_id]);

    $fs = get_file_storage();
    $fs->delete_area_files($coursecontext->id, 'local_studyquestai');

    delete_course($testcourse, false);
    fix_course_sortorder();
}

$folder_after = $DB->count_records('studyquestai_folder');
$optin_after  = $DB->count_records('studyquestai_optin');
sq_assert($folder_after === $folder_before && $optin_after === $optin_before, 'Pre-existing plugin tables must remain untouched');
echo "[PASS] Cleanup complete; pre-existing records intact (folders=$folder_after, optins=$optin_after)\n";
echo "ALL LIVE STEP 6 VERIFICATIONS PASSED!\n";
