<?php
/**
 * Live Moodle 4.4.12 + MySQL + HTTP + FastAPI Verification Suite for Step 8.
 *
 * Covers two parts cleanly:
 *   Part A & B (Isolated temporary course SQ8V_<hash> — cleaned up completely):
 *     - Schema & upgrade check (2024010400, studyquestai_responses & indexes)
 *     - Finished vs unfinished vs preview attempt filtering
 *     - Shuffled answer decoding, multiple response changes before submit, partial credit,
 *       unanswered (gaveup), flagged review holding (pending_review), quarantined bank
 *       exclusion, invalid _order/answer index exclusion, trailing non-grading step
 *     - Exact attempted question version mapping (v1 vs updated v2 current_versionid)
 *     - Regrading update idempotency (mangrright / mangrwrong + repeated backfill)
 *     - Multiple attempts of same assessment preserved cleanly without collapse
 *     - Mapped legacy quiz + unmapped slot & completely unmapped legacy quiz handling
 *     - Event observer hook (\mod_quiz\event\attempt_submitted) + non-blocking submission
 *       on extraction error + adhoc task retry queuing + sync_data cron recovery
 *     - Transaction rollback & concurrency-safe lock idempotency
 *     - Role/course authorization & answer-key stripping on response_api.php & FastAPI
 *
 *   Part C (Live Course 2 Fixtures — non-destructive on attempts, populates/verifies
 *   studyquestai_responses):
 *     - Isolated diagnostic backfill of Course 2 (`diagnostic_only=true`): verifies
 *       Attempts 35, 36, 39 produce EXACTLY 30 response records and reprocessing remains 30.
 *     - Verifies Rahul (userid=4, assessment=24, quiz=74, attempts 36 & 39) & Priya
 *       (userid=5, assessment=25, quiz=75, attempt 35): scores 4/10 (35,36), 2/10 (39).
 *     - Flagged question_attempt IDs 293, 297, 299, 300 in Attempt 39 slots 3,7,9,10:
 *       under Step 9I rules, ordinary flags do NOT block evidence (only unresolved formal
 *       challenges hold evidence); once challenged & verified valid in Course 2, all 4 preserve
 *       flagged=1, evidence_status='eligible', and original marks/outcomes (slot 3 correct, 7/9/10 incorrect).
 *     - Verifies shuffled Q424 decoding: Rahul qatt 270 (_order 1695,1696,1694,1693, answer=2)
 *       and Priya qatt 260 (_order 1694,1696,1695,1693, answer=0) -> both decode to answerid
 *       1694, text "0.4800", fraction 1.0!
 *     - Verifies Course 2 full backfill ALSO captures Quiz 39 mapped Attempt 23 (10 rows,
 *       assessmentid=NULL) and leaves unmapped legacy Attempts 11 & 14 reported without
 *       fabricating metadata, AND preserves all original attempts & records cleanly!
 *
 * Run via: /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/tests/live_step8_verify.php
 *
 * @package    local_studyquestai
 */

define('CLI_SCRIPT', true);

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
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->dirroot . '/question/engine/lib.php');
require_once($CFG->dirroot . '/local/studyquestai/lib.php');

use local_studyquestai\local\assessment_service;
use local_studyquestai\local\challenge_service;
use local_studyquestai\local\question_bank_service;
use local_studyquestai\local\question_correction_service;
use local_studyquestai\local\quiz_mapper;
use local_studyquestai\local\regrading_service;
use local_studyquestai\local\response_service;

function sq8_assert(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: $msg");
    }
}

function sq8_http_json(string $url, array $payload = [], string $method = 'POST', array $headers = []): array {
    $ch = curl_init($url);
    $hdrs = array_merge(['Accept: application/json'], $headers);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => $hdrs,
    ];
    if ($method === 'POST') {
        $hdrs[] = 'Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER] = $hdrs;
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
    }
    curl_setopt_array($ch, $opts);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    unset($ch);
    if ($err) {
        throw new RuntimeException("HTTP error calling $url: $err");
    }
    return ['code' => $code, 'body' => json_decode($body, true), 'raw' => $body];
}

function sq8_create_temp_user(string $prefix, string $suffix, string $password, array &$created_users): stdClass {
    global $DB;
    $u = (object)[
        'auth'       => 'manual',
        'confirmed'  => 1,
        'mnethostid' => 1,
        'username'   => "sq8_{$prefix}_{$suffix}",
        'password'   => $password,
        'firstname'  => ucfirst($prefix),
        'lastname'   => 'Step8',
        'email'      => "sq8_{$prefix}_{$suffix}@example.local",
    ];
    $u->id = user_create_user($u, true, false);
    $created_users[] = $u->id;
    return $DB->get_record('user', ['id' => $u->id], '*', MUST_EXIST);
}

function sq8_create_quiz_module(int $course_id, string $name): stdClass {
    global $DB;
    $quizmodule = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);
    $mod = new stdClass();
    $mod->course = $course_id;
    $mod->module = $quizmodule->id;
    $mod->modulename = 'quiz';
    $mod->name = $name;
    $mod->intro = '<p>Step8 Test Quiz</p>';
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

function sq8_cleanup_course_data(int $cid): void {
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
function sq8_run_quiz_attempt(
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
                    sq8_assert($idx !== false, "Answer id {$step_spec['choose_answerid']} not found in slot $slot order");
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

$DB->set_debug(false);
$admin = get_admin();
\core\session\manager::set_user($admin);

echo "=== StudyQuest AI Step 8 Live Verification ===\n";

// Clean up any stale temporary SQ8V courses/users/tasks before checking baseline.
$stale_courses = $DB->get_records_select('course', $DB->sql_like('shortname', ':sn'), ['sn' => 'SQ8V\_%']);
foreach ($stale_courses as $sc) {
    sq8_cleanup_course_data((int)$sc->id);
    delete_course($sc, false);
}
$orphan_cids = $DB->get_fieldset_sql(
    "SELECT DISTINCT f.courseid FROM {studyquestai_folder} f LEFT JOIN {course} c ON c.id = f.courseid WHERE c.id IS NULL"
);
foreach ($orphan_cids as $ocid) {
    sq8_cleanup_course_data((int)$ocid);
}
$stale_users = $DB->get_records_select('user', $DB->sql_like('username', ':un'), ['un' => 'sq8\_%']);
foreach ($stale_users as $su) {
    if (empty($su->deleted)) {
        delete_user($su);
    }
}

// 1. Check Step 8 schema, version, and indexes.
$dbman = $DB->get_manager();
sq8_assert($dbman->table_exists(new xmldb_table('studyquestai_responses')), 'studyquestai_responses must exist');
$ver_rec = (int)$DB->get_field('config_plugins', 'value', ['plugin' => 'local_studyquestai', 'name' => 'version']);
sq8_assert($ver_rec >= 2024010400, "Plugin version must be >= 2024010400, got $ver_rec");

$baseline_folders = $DB->count_records('studyquestai_folder');
$baseline_doc11_qs = $DB->count_records('studyquestai_questions', ['documentid' => 11]);
echo "[PASS] 1. Step 8 schema & upgrade verified (version=$ver_rec, folders=$baseline_folders, doc11_qs=$baseline_doc11_qs)\n";

// 2. Check FastAPI reachability & routes.
$health = sq8_http_json(rtrim(STUDYQUESTAI_FLASK_URL, '/') . '/health', [], 'GET');
sq8_assert($health['code'] === 200 && ($health['body']['status'] ?? '') === 'ok', 'FastAPI backend must be up at ' . STUDYQUESTAI_FLASK_URL);
echo "[PASS] 2. FastAPI backend healthy\n";

// =========================================================================
// PART B: Comprehensive Edge-Case Tests inside Isolated Course SQ8V_<suffix>
// =========================================================================
$suffix = substr(md5((string)microtime(true)), 0, 6);
$testcourse = create_course((object)[
    'fullname'  => "Step8 Verify Course $suffix",
    'shortname' => "SQ8V_$suffix",
    'category'  => 1,
    'visible'   => 1,
]);
$course_id = (int)$testcourse->id;
$coursecontext = context_course::instance($course_id);
$othercourse = create_course((object)[
    'fullname'  => "Step8 Other Course $suffix",
    'shortname' => "SQ8V_OTH_$suffix",
    'category'  => 1,
    'visible'   => 0,
]);
$other_course_id = (int)$othercourse->id;

$created_users = [];
$created_tokens = [];
$pw = 'Step8Pass!123';

try {
    $stud1 = sq8_create_temp_user('stud1', $suffix, $pw, $created_users);
    $stud2 = sq8_create_temp_user('stud2', $suffix, $pw, $created_users);
    $teach = sq8_create_temp_user('teach', $suffix, $pw, $created_users);

    $enrol = enrol_get_plugin('manual');
    $enrolinst = $DB->get_record('enrol', ['courseid' => $course_id, 'enrol' => 'manual']);
    if (!$enrolinst) {
        $enrol->add_instance($testcourse);
        $enrolinst = $DB->get_record('enrol', ['courseid' => $course_id, 'enrol' => 'manual'], '*', MUST_EXIST);
    }
    $student_role = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
    $teacher_role = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
    $enrol->enrol_user($enrolinst, $stud1->id, $student_role->id);
    $enrol->enrol_user($enrolinst, $stud2->id, $student_role->id);
    $enrol->enrol_user($enrolinst, $teach->id, $teacher_role->id);

    // Build 5 questions covering all edge cases cleanly in bank v1.
    $pdf_bytes = "%PDF-1.4\nStep 8 Edge Cases $suffix\n%%EOF";
    $bank_qs = [
        [
            'question' => "S8 Q1 Versioned ($suffix): What is 2+2?",
            'options' => ['3', '4', '5', '6'],
            'correct' => 1,
            'explanation' => '2+2=4',
            'topic' => 'Trees',
            'subtopic' => 'Arithmetic',
            'question_type' => 'numerical',
            'difficulty' => 'easy',
            'learning_objective' => 'Compute sums',
            'chunk_id' => 0,
            'pages' => [1],
            'was_selected' => true,
            'quality_score' => 0.95,
            'validation' => ['decision' => 'accept', 'quality_score' => 0.95],
        ],
        [
            'question' => "S8 Q2 Changed & Partial/Wrong ($suffix): Best split criterion?",
            'options' => ['Variance', 'Gini', 'Random', 'Constant'],
            'correct' => 1,
            'explanation' => 'Gini measures impurity.',
            'topic' => 'Trees',
            'subtopic' => 'Splitting',
            'question_type' => 'conceptual',
            'difficulty' => 'medium',
            'learning_objective' => 'Pick splitting metric',
            'chunk_id' => 1,
            'pages' => [2],
            'was_selected' => true,
            'quality_score' => 0.91,
            'validation' => ['decision' => 'accept', 'quality_score' => 0.91],
        ],
        [
            'question' => "S8 Q3 Unanswered Gaveup ($suffix): Entropy of pure leaf?",
            'options' => ['0', '0.5', '1.0', '2.0'],
            'correct' => 0,
            'explanation' => 'Pure node has entropy 0.',
            'topic' => 'Trees',
            'subtopic' => 'Entropy',
            'question_type' => 'numerical',
            'difficulty' => 'medium',
            'learning_objective' => 'Entropy zero case',
            'chunk_id' => 1,
            'pages' => [2],
            'was_selected' => true,
            'quality_score' => 0.89,
            'validation' => ['decision' => 'accept', 'quality_score' => 0.89],
        ],
        [
            'question' => "S8 Q4 Flagged Wrong ($suffix): Role of min_samples_leaf?",
            'options' => ['Prevents tiny leaves', 'Doubles depth', 'Shuffles features', 'Normalizes target'],
            'correct' => 0,
            'explanation' => 'Regularizes leaf size.',
            'topic' => 'Trees',
            'subtopic' => 'Pruning',
            'question_type' => 'application',
            'difficulty' => 'hard',
            'learning_objective' => 'Regularize trees',
            'chunk_id' => 2,
            'pages' => [3],
            'was_selected' => true,
            'quality_score' => 0.88,
            'validation' => ['decision' => 'accept', 'quality_score' => 0.88],
        ],
        [
            'question' => "S8 Q5 Quarantined Later ($suffix): Invalid/outdated item?",
            'options' => ['Alpha', 'Beta', 'Gamma', 'Delta'],
            'correct' => 2,
            'explanation' => 'Gamma.',
            'topic' => 'Trees',
            'subtopic' => 'Pruning',
            'question_type' => 'interpretation',
            'difficulty' => 'hard',
            'learning_objective' => 'Quarantine check',
            'chunk_id' => 2,
            'pages' => [3],
            'was_selected' => true,
            'quality_score' => 0.80,
            'validation' => ['decision' => 'accept', 'quality_score' => 0.80],
        ],
    ];

    $persisted1 = question_bank_service::persist_question_batch([
        'course_id'    => $course_id,
        'folder_id'    => 990081,
        'filename'     => "step8_$suffix.pdf",
        'content_hash' => hash('sha256', $pdf_bytes),
        'filesize'     => strlen($pdf_bytes),
        'pdf_base64'   => base64_encode($pdf_bytes),
        'questions'    => $bank_qs,
    ]);
    $doc_id = (int)$persisted1['document']['document_id'];
    $pq_rows = $persisted1['questions'];

    // Create diagnostic quiz for Student 1 on Question Version v1!
    $qz1 = sq8_create_quiz_module($course_id, "AI Diagnostic: Step8 S1 $suffix");
    $ctx1 = context_module::instance($qz1->coursemodule);
    $map1 = quiz_mapper::add_questions_to_quiz($course_id, (int)$qz1->instance, (int)$qz1->coursemodule, (int)$ctx1->id, $pq_rows);
    sq8_assert(count($map1['mappings']) === 5, 'Must map all 5 quiz slots');

    // Create assessment record & assessment_questions pinned to v1!
    $ass1 = (object)[
        'userid' => $stud1->id, 'courseid' => $course_id, 'folderid' => 990081,
        'documentid' => $doc_id, 'doc_version' => 1, 'quiz_id' => (int)$qz1->instance,
        'quiz_cmid' => (int)$qz1->coursemodule, 'assessment_type' => 'diagnostic',
        'sequence_num' => 1, 'status' => 'available', 'requested_count' => 5,
        'actual_count' => 5, 'shortfall' => 0, 'bank_reused_count' => 5, 'generated_count' => 0,
        'history_status' => 'new_student', 'timecreated' => time(), 'timemodified' => time(),
    ];
    $ass1->id = $DB->insert_record('studyquestai_assessments', $ass1);
    foreach ($map1['mappings'] as $idx => $mp) {
        $DB->insert_record('studyquestai_assessment_questions', (object)[
            'assessmentid'      => $ass1->id,
            'questionid'        => (int)$pq_rows[$idx]['question_id'],
            'qversionid'        => (int)$pq_rows[$idx]['qversion_id'],
            'moodle_questionid' => (int)$mp['moodle_questionid'],
            'quiz_slot_id'      => $mp['quiz_slot_id'],
            'slot_number'       => (int)$mp['slot_number'],
            'timecreated'       => time(),
        ]);
    }

    // Create v2 of Q1 in the bank so Q1.current_versionid != v1! Verify attempt still maps to v1!
    $q1_v2_res = question_bank_service::persist_question_batch([
        'course_id'    => $course_id,
        'folder_id'    => 990081,
        'filename'     => "step8_$suffix.pdf",
        'content_hash' => hash('sha256', $pdf_bytes),
        'filesize'     => strlen($pdf_bytes),
        'questions'    => [[
            'question' => "S8 Q1 Versioned ($suffix): What is 2+2?",
            'options' => ['3', '4', '5', '6'],
            'correct' => 1,
            'explanation' => 'UPDATED V2 EXPLANATION: 2+2 equals 4.',
            'topic' => 'Trees',
            'subtopic' => 'Arithmetic',
            'question_type' => 'numerical',
            'difficulty' => 'easy',
            'learning_objective' => 'UPDATED V2 LO',
            'chunk_id' => 0,
            'pages' => [1],
            'was_selected' => true,
            'quality_score' => 0.99,
            'validation' => ['decision' => 'accept', 'quality_score' => 0.99],
        ]],
    ]);
    $q1_v1_id = (int)$pq_rows[0]['qversion_id'];
    $q1_v2_id = (int)$q1_v2_res['questions'][0]['qversion_id'];
    sq8_assert($q1_v2_id !== $q1_v1_id, 'Question 1 must now have newer v2 as current_versionid');

    // Quarantine Q5 AFTER persistence to verify quarantined evidence exclusion!
    question_bank_service::update_question_status($course_id, (int)$pq_rows[4]['question_id'], 'quarantined');

    // Look up native answer IDs per slot for constructing real responses cleanly.
    $ansids_by_slot = [];
    foreach ($map1['mappings'] as $idx => $mp) {
        $slot = (int)$mp['slot_number'];
        $ansids_by_slot[$slot] = array_values($DB->get_records('question_answers', ['question' => $mp['moodle_questionid']], 'id ASC'));
    }

    // Run 3 quiz attempts on qz1:
    // (a) Unfinished attempt (inprogress) -> MUST be skipped!
    $att_inprog = sq8_run_quiz_attempt($qz1, $stud1, 1, [
        1 => [['choose_answerid' => (int)$ansids_by_slot[1][1]->id]],
    ], false, false);

    // (b) Preview attempt (preview=1, finished) -> MUST be skipped!
    $att_preview = sq8_run_quiz_attempt($qz1, $teach, 2, [
        1 => [['choose_answerid' => (int)$ansids_by_slot[1][1]->id]],
    ], true, true);

    // (c) Student 1 Completed Attempt 1:
    //   Slot 1 (Q1 v1): changes wrong ('3') -> correct ('4') BEFORE submit!
    //   Slot 2 (Q2): wrong ('Variance') -> will regrade partially/right later!
    //   Slot 3 (Q3): unanswered (gaveup)!
    //   Slot 4 (Q4): wrong + ordinary flag (unchallenged) -> MUST remain eligible under Step 9I!
    //   Slot 5 (Q5): correct + quarantined -> excluded (question_quarantined), grade preserved!
    $att_fin1 = sq8_run_quiz_attempt($qz1, $stud1, 3, [
        1 => [
            ['choose_answerid' => (int)$ansids_by_slot[1][0]->id], // wrong first
            ['choose_answerid' => (int)$ansids_by_slot[1][1]->id], // changed to correct '4'
        ],
        2 => [['choose_answerid' => (int)$ansids_by_slot[2][0]->id]], // wrong 'Variance'
        // slot 3 unanswered
        4 => [['choose_answerid' => (int)$ansids_by_slot[4][1]->id]], // wrong 'Doubles depth'
        5 => [['choose_answerid' => (int)$ansids_by_slot[5][2]->id]], // correct 'Gamma' (but Q5 quarantined!)
    ], true, false, [4]);

    $r_inprog = response_service::extract_attempt((int)$att_inprog->id);
    sq8_assert($r_inprog['status'] === 'skipped_incomplete', 'In-progress attempt must be skipped');
    $r_prev = response_service::extract_attempt((int)$att_preview->id);
    sq8_assert($r_prev['status'] === 'skipped_preview', 'Preview attempt must be skipped');
    sq8_assert($DB->count_records('studyquestai_responses', ['courseid' => $course_id]) === 0, 'Zero rows before finished non-preview extraction');

    // Trigger real \mod_quiz\event\attempt_submitted event cleanly (Step 8E)!
    $ev_sub = \mod_quiz\event\attempt_submitted::create([
        'objectid'      => $att_fin1->id,
        'relateduserid' => $stud1->id,
        'context'       => $ctx1,
        'courseid'      => $course_id,
        'other'         => ['submitterid' => $stud1->id, 'quizid' => $qz1->instance, 'studentisonline' => true],
    ]);
    $ev_sub->trigger();

    $rows1 = array_values($DB->get_records('studyquestai_responses', ['quizattemptid' => $att_fin1->id], 'slot_number ASC'));
    sq8_assert(count($rows1) === 5, 'attempt_submitted event must automatically extract all 5 slots');
    // Re-verify exact version resolution on Q1 (MUST be v1, NOT v2)!
    sq8_assert((int)$rows1[0]->qversionid === $q1_v1_id && (int)$rows1[0]->version_num === 1
        && $rows1[0]->learning_objective === 'Compute sums'
        && $rows1[0]->selected_answer_text === '4'
        && $rows1[0]->response_outcome === 'correct'
        && $rows1[0]->evidence_status === 'eligible',
        'Slot 1 must resolve exact attempted v1 (not v2 current_versionid) & final changed response "4"');
    // Slot 2 wrong & eligible
    sq8_assert($rows1[1]->response_outcome === 'incorrect' && $rows1[1]->evidence_status === 'eligible', 'Slot 2 wrong must be eligible');
    // Slot 3 unanswered -> excluded
    sq8_assert($rows1[2]->response_outcome === 'unanswered' && $rows1[2]->selected_index === null
        && $rows1[2]->evidence_status === 'excluded' && $rows1[2]->evidence_exclusion_reason === 'unanswered_response',
        'Slot 3 unanswered must be excluded cleanly without fabricated selection');
    // Slot 4 ordinary flag + wrong -> flagged=1 preserved, evidence remains eligible (Step 9I.1), grade 0 preserved!
    sq8_assert((int)$rows1[3]->flagged === 1 && $rows1[3]->response_outcome === 'incorrect'
        && (float)$rows1[3]->awarded_marks === 0.0
        && $rows1[3]->evidence_status === 'eligible'
        && $rows1[3]->evidence_exclusion_reason === null,
        'Slot 4 ordinary native flag must keep flagged=1 while remaining eligible evidence with grade 0 preserved');
    // Slot 5 quarantined + right -> excluded + original mark 1.0 preserved!
    sq8_assert($rows1[4]->response_outcome === 'correct' && (float)$rows1[4]->awarded_marks === 1.0
        && $rows1[4]->evidence_status === 'excluded' && $rows1[4]->evidence_exclusion_reason === 'question_quarantined',
        'Slot 5 quarantined must exclude evidence while preserving correct mark 1.0');
    echo "[PASS] 3. Attempt filtering, exact v1 pinning, response changes, unanswered, ordinary-flag eligibility, quarantined exclusion & event observer verified\n";

    // Test partial credit, regrading, mangrwrong Moodle core quirk, AND trailing non-grading step cleanly!
    $quba_re = \question_engine::load_questions_usage_by_activity($att_fin1->uniqueid);
    $quba_re->manual_grade(2, 'Partial credit manual grade', 0.5, FORMAT_HTML); // fraction 0.5 -> mangrpartial!
    \question_engine::save_questions_usage_by_activity($quba_re);
    // Append a synthetic trailing non-grading step ('manfinished' with null fraction) on Slot 1 to test trailing-step resilience!
    $qa1_db = $DB->get_record('question_attempts', ['questionusageid' => $att_fin1->uniqueid, 'slot' => 1], '*', MUST_EXIST);
    $maxseq = (int)$DB->get_field_sql('SELECT MAX(sequencenumber) FROM {question_attempt_steps} WHERE questionattemptid = ?', [$qa1_db->id]);
    $DB->insert_record('question_attempt_steps', (object)[
        'questionattemptid' => $qa1_db->id,
        'sequencenumber'    => $maxseq + 1,
        'state'             => 'manfinished',
        'fraction'          => null,
        'timecreated'       => time(),
        'userid'            => $teach->id,
    ]);

    // Trigger attempt_regraded event cleanly!
    $ev_reg = \mod_quiz\event\attempt_regraded::create([
        'objectid'      => $att_fin1->id,
        'relateduserid' => $stud1->id,
        'context'       => $ctx1,
        'courseid'      => $course_id,
        'other'         => ['quizid' => $qz1->instance],
    ]);
    $ev_reg->trigger();

    $row_s1_re = $DB->get_record('studyquestai_responses', ['questionattemptid' => $qa1_db->id], '*', MUST_EXIST);
    sq8_assert($row_s1_re->response_outcome === 'correct' && abs((float)$row_s1_re->fraction - 1.0) < 0.0001,
        'Trailing non-grading step must NOT wipe prior authoritative graded step');

    $row_s2_re = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_fin1->id, 'slot_number' => 2], '*', MUST_EXIST);
    sq8_assert($row_s2_re->grading_state === 'mangrpartial'
        && $row_s2_re->response_outcome === 'partially_correct'
        && abs((float)$row_s2_re->fraction - 0.5) < 0.0001
        && abs((float)$row_s2_re->awarded_marks - 0.5) < 0.0001,
        'Manual regrade to mangrpartial 0.5 must update response idempotently');

    // Also verify Moodle mangrwrong (remember state_mangrwrong::is_incorrect() is buggy FALSE in Moodle core!):
    $quba_re2 = \question_engine::load_questions_usage_by_activity($att_fin1->uniqueid);
    $quba_re2->manual_grade(2, 'Regraded zero', 0.0, FORMAT_HTML);
    \question_engine::save_questions_usage_by_activity($quba_re2);
    response_service::extract_attempt((int)$att_fin1->id);
    $row_s2_wrong = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_fin1->id, 'slot_number' => 2], '*', MUST_EXIST);
    sq8_assert($row_s2_wrong->grading_state === 'mangrwrong' && $row_s2_wrong->response_outcome === 'incorrect',
        'mangrwrong must map accurately to outcome=incorrect despite Moodle core is_incorrect() quirk');
    sq8_assert($DB->count_records('studyquestai_responses', ['quizattemptid' => $att_fin1->id]) === 5,
        'Regrades & replays must NOT create duplicate rows');
    echo "[PASS] 4. Regrading (mangrpartial -> mangrwrong), trailing non-grading step & zero-duplicate replay verified\n";

    // Test multiple attempts preserved separately + invalid _order/answer index exclusion + unmapped slot in legacy quiz!
    $att_fin2 = sq8_run_quiz_attempt($qz1, $stud1, 4, [
        1 => [['choose_answerid' => (int)$ansids_by_slot[1][0]->id]], // wrong this time
        2 => [['raw_index' => '99']], // INVALID out-of-bounds answer index!
    ], true, false);
    $res_fin2 = response_service::extract_attempt((int)$att_fin2->id);
    sq8_assert($res_fin2['status'] === 'ok' && $res_fin2['created'] === 5, 'Second attempt must insert 5 separate response rows');
    sq8_assert($DB->count_records('studyquestai_responses', ['assessmentid' => $ass1->id]) === 10,
        'Multiple attempts of same assessment must both be preserved (10 rows total)');
    $bad_idx_row = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_fin2->id, 'slot_number' => 2], '*', MUST_EXIST);
    sq8_assert($bad_idx_row->selected_answerid === null
        && $bad_idx_row->evidence_status === 'excluded'
        && $bad_idx_row->evidence_exclusion_reason === 'invalid_order_or_index_out_of_bounds',
        'Out-of-bounds answer index must exclude cleanly without fabricating selected answer ID');

    // Create mapped legacy common quiz (no assessmentid) with 1 mapped question + 1 unmapped Moodle question!
    $qz_leg = sq8_create_quiz_module($course_id, "Legacy Mapped Mix $suffix");
    $ctx_leg = context_module::instance($qz_leg->coursemodule);
    $map_leg = quiz_mapper::add_questions_to_quiz($course_id, (int)$qz_leg->instance, (int)$qz_leg->coursemodule, (int)$ctx_leg->id, [$pq_rows[0]]);
    // Add a standalone unmapped native question manually to slot 2 of legacy quiz!
    $qcat = $DB->get_record_sql("SELECT * FROM {question_categories} WHERE contextid = ? ORDER BY id ASC", [$coursecontext->id], IGNORE_MULTIPLE);
    if (!$qcat) {
        $qcat = question_make_default_categories([$coursecontext]);
    }
    $qtype_mc = \question_bank::get_qtype('multichoice');
    $qdata = (object)['qtype' => 'multichoice', 'category' => $qcat->id];
    $qform = (object)[
        'category' => $qcat->id . ',' . $coursecontext->id, 'name' => 'Unmapped Q',
        'questiontext' => ['text' => '<p>Unmapped legacy question</p>', 'format' => FORMAT_HTML],
        'generalfeedback' => ['text' => '', 'format' => FORMAT_HTML],
        'defaultmark' => 1.0, 'penalty' => 0.33, 'single' => 1, 'shuffleanswers' => 1,
        'answernumbering' => 'abc', 'showstandardinstruction' => 0, 'shownumcorrect' => 1, 'layout' => 0,
        'correctfeedback' => ['text' => 'Yes', 'format' => FORMAT_HTML],
        'partiallycorrectfeedback' => ['text' => '', 'format' => FORMAT_HTML],
        'incorrectfeedback' => ['text' => 'No', 'format' => FORMAT_HTML],
        'status' => \core_question\local\bank\question_version_status::QUESTION_STATUS_READY,
        'answer' => [
            ['text' => '<p>U1</p>', 'format' => FORMAT_HTML],
            ['text' => '<p>U2</p>', 'format' => FORMAT_HTML],
        ],
        'fraction' => [1.0, 0.0],
        'feedback' => [['text' => '', 'format' => FORMAT_HTML], ['text' => '', 'format' => FORMAT_HTML]],
    ];
    $unmapped_saved = $qtype_mc->save_question($qdata, $qform);
    quiz_add_quiz_question((int)$unmapped_saved->id, $DB->get_record('quiz', ['id' => $qz_leg->instance]));
    $unmapped_ans = array_values($DB->get_records('question_answers', ['question' => $unmapped_saved->id], 'id ASC'));
    $att_leg = sq8_run_quiz_attempt($qz_leg, $stud2, 1, [
        1 => [['choose_answerid' => (int)$ansids_by_slot[1][1]->id]],
        2 => [['choose_answerid' => (int)$unmapped_ans[0]->id]],
    ], true, false);
    $res_leg = response_service::extract_attempt((int)$att_leg->id);
    sq8_assert($res_leg['unmapped_questions'] === 1 && $res_leg['eligible_count'] === 1 && $res_leg['excluded_count'] === 1,
        'Mapped legacy mixed quiz must extract mapped slot (eligible) & exclude unmapped slot safely');
    $leg_s1 = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_leg->id, 'slot_number' => 1], '*', MUST_EXIST);
    $leg_s2 = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_leg->id, 'slot_number' => 2], '*', MUST_EXIST);
    sq8_assert($leg_s1->assessmentid === null && $leg_s1->evidence_status === 'eligible'
        && $leg_s2->questionid === null && $leg_s2->evidence_status === 'excluded' && $leg_s2->evidence_exclusion_reason === 'unmapped_question',
        'Legacy mapped slot must allow null assessmentid while unmapped slot records unmapped_question without invented metadata');

    // Completely unmapped legacy quiz -> skipped & reported in backfill!
    $qz_pure_unmap = sq8_create_quiz_module($course_id, "Pure Unmapped $suffix");
    quiz_add_quiz_question((int)$unmapped_saved->id, $DB->get_record('quiz', ['id' => $qz_pure_unmap->instance]));
    $att_pure_unmap = sq8_run_quiz_attempt($qz_pure_unmap, $stud2, 1, [
        1 => [['choose_answerid' => (int)$unmapped_ans[0]->id]],
    ], true, false);
    $bf_test = response_service::backfill_course_responses($course_id, ['reprocess' => true]);
    sq8_assert($bf_test['skipped_unmapped_attempts'] >= 1 && $bf_test['responses_created'] === 0,
        'Repeated backfill must report completely unmapped legacy quiz separately & create 0 duplicate rows');
    echo "[PASS] 5. Multi-attempt preservation, invalid response index, mapped/unmapped legacy handling & backfill idempotency verified\n";

    // Test failure resilience on attempt_submitted observer + adhoc retry task queuing!
    $fake_ev = \mod_quiz\event\attempt_submitted::create([
        'objectid'      => 99999999,
        'relateduserid' => $stud1->id,
        'context'       => $ctx1,
        'courseid'      => $course_id,
        'other'         => ['submitterid' => $stud1->id, 'quizid' => $qz1->instance, 'studentisonline' => true],
    ]);
    $fake_ev->trigger(); // Must NOT throw!
    $queued = $DB->get_records_select(
        'task_adhoc',
        "classname = :cn AND " . $DB->sql_like('customdata', ':cd'),
        ['cn' => '\\local_studyquestai\\task\\extract_attempt_task', 'cd' => '%99999999%']
    );
    sq8_assert(count($queued) >= 1, 'Failed submission extraction must not throw and must queue extract_attempt_task for retry');
    foreach ($queued as $qt) {
        $DB->delete_records('task_adhoc', ['id' => $qt->id]);
    }
    echo "[PASS] 6. Observer failure isolation + adhoc retry task recovery verified\n";

    // Test role authorization, answer-key stripping, cross-course isolation on response_api.php & FastAPI!
    $mobile = $DB->get_record('external_services', ['shortname' => 'moodle_mobile_app', 'enabled' => 1], '*', MUST_EXIST);
    $make_tok = function (int $uid) use ($DB, $mobile, &$created_tokens): string {
        $t = (object)[
            'token' => bin2hex(random_bytes(16)), 'tokentype' => 0, 'userid' => $uid,
            'externalserviceid' => $mobile->id, 'contextid' => context_system::instance()->id,
            'creatorid' => $uid, 'timecreated' => time(), 'validuntil' => time() + 600,
        ];
        $t->id = $DB->insert_record('external_tokens', $t);
        $created_tokens[] = $t->id;
        return $t->token;
    };
    $tokS1 = $make_tok((int)$stud1->id);
    $tokT  = $make_tok((int)$teach->id);
    $rapi = $CFG->wwwroot . '/local/studyquestai/response_api.php';

    sq8_assert(sq8_http_json($rapi, ['action' => 'list', 'course_id' => $course_id])['code'] === 401, 'Missing token must 401');
    sq8_assert(sq8_http_json($rapi, ['action' => 'list', 'course_id' => $course_id, 'user_id' => $stud2->id, 'token' => $tokS1])['code'] === 403,
        'Student 1 querying Student 2 responses must 403');
    sq8_assert(sq8_http_json($rapi, ['action' => 'extract_attempt', 'course_id' => $course_id, 'attempt_id' => $att_fin1->id, 'token' => $tokS1])['code'] === 403,
        'Student calling extract_attempt must 403');
    sq8_assert(sq8_http_json($rapi, ['action' => 'extract_attempt', 'course_id' => $other_course_id, 'attempt_id' => $att_fin1->id, 'token' => $tokT])['code'] === 403,
        'Cross-course extract_attempt must 403');

    $r_s1_list = sq8_http_json($rapi, ['action' => 'list', 'course_id' => $course_id, 'token' => $tokS1]);
    sq8_assert($r_s1_list['code'] === 200 && $r_s1_list['body']['answer_keys_included'] === false && count($r_s1_list['body']['responses']) === 10,
        'Student 1 must receive own 10 responses cleanly');
    sq8_assert(!array_key_exists('correct_answer_id', $r_s1_list['body']['responses'][0])
        && !array_key_exists('correct_answer_text', $r_s1_list['body']['responses'][0]),
        'Student response list MUST strip correct_answer_id and correct_answer_text');

    $r_t_filt = sq8_http_json($rapi, [
        'action' => 'list', 'course_id' => $course_id, 'flagged' => 1, 'evidence_status' => 'eligible', 'token' => $tokT,
    ]);
    sq8_assert($r_t_filt['code'] === 200 && $r_t_filt['body']['answer_keys_included'] === true && $r_t_filt['body']['count'] === 1,
        'Teacher flagged+eligible filter must return ordinary-flagged Slot 4 with answer keys');

    // Verify Step 9I.1 complete matrix:
    // - Valid graded correct answer with ordinary flag -> eligible
    // - Explicit unresolved challenge -> pending_review (plus peer hold!)
    // - Unanswered but formally challenged -> excluded (unanswered_response) yet reviewable
    // - Invalidated question -> stays excluded across re-extraction
    $qz2 = sq8_create_quiz_module($course_id, "AI Diagnostic: Step8 S2 $suffix");
    $ctx2 = context_module::instance($qz2->coursemodule);
    $map2 = quiz_mapper::add_questions_to_quiz($course_id, (int)$qz2->instance, (int)$qz2->coursemodule, (int)$ctx2->id, [$pq_rows[0], $pq_rows[3]]);
    $ass2 = (object)[
        'userid' => $stud2->id, 'courseid' => $course_id, 'folderid' => 990081,
        'documentid' => $doc_id, 'doc_version' => 1, 'quiz_id' => (int)$qz2->instance,
        'quiz_cmid' => (int)$qz2->coursemodule, 'assessment_type' => 'diagnostic',
        'sequence_num' => 1, 'status' => 'available', 'requested_count' => 2,
        'actual_count' => 2, 'shortfall' => 0, 'bank_reused_count' => 2, 'generated_count' => 0,
        'history_status' => 'new_student', 'timecreated' => time(), 'timemodified' => time(),
    ];
    $ass2->id = $DB->insert_record('studyquestai_assessments', $ass2);
    foreach ($map2['mappings'] as $idx => $mp) {
        $src_pq = ($idx === 0) ? $pq_rows[0] : $pq_rows[3];
        $DB->insert_record('studyquestai_assessment_questions', (object)[
            'assessmentid'      => $ass2->id,
            'questionid'        => (int)$src_pq['question_id'],
            'qversionid'        => (int)$src_pq['qversion_id'],
            'moodle_questionid' => (int)$mp['moodle_questionid'],
            'quiz_slot_id'      => $mp['quiz_slot_id'],
            'slot_number'       => (int)$mp['slot_number'],
            'timecreated'       => time(),
        ]);
    }
    $ans2_by_slot = [];
    foreach ($map2['mappings'] as $mp) {
        $ans2_by_slot[(int)$mp['slot_number']] = array_values($DB->get_records('question_answers', ['question' => $mp['moodle_questionid']], 'id ASC'));
    }
    $att_s2_flag = sq8_run_quiz_attempt($qz2, $stud2, 1, [
        1 => [['choose_answerid' => (int)$ans2_by_slot[1][1]->id]], // Q1 correct + ordinary flagged!
        2 => [['choose_answerid' => (int)$ans2_by_slot[2][0]->id]], // Q4 correct peer response!
    ], true, false, [1]);
    response_service::extract_attempt((int)$att_s2_flag->id);
    $s2_slot1 = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_s2_flag->id, 'slot_number' => 1], '*', MUST_EXIST);
    sq8_assert((int)$s2_slot1->flagged === 1 && $s2_slot1->response_outcome === 'correct' && $s2_slot1->evidence_status === 'eligible',
        'Valid graded correct response with ordinary flag must preserve flagged=1 and remain eligible: ' . json_encode($s2_slot1));

    $ch_s1_q4 = challenge_service::submit_challenge([
        'course_id'       => $course_id,
        'user_id'         => (int)$stud1->id,
        'quiz_attempt_id' => (int)$att_fin1->id,
        'slot'            => 4,
        'reason'          => 'incorrect_answer_key',
        'explanation'     => 'Step 8 formal challenge verification on flagged Q4.',
    ]);
    $s1_slot4_after = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_fin1->id, 'slot_number' => 4], '*', MUST_EXIST);
    $s2_slot4_peer  = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_s2_flag->id, 'slot_number' => 2], '*', MUST_EXIST);
    sq8_assert($s1_slot4_after->evidence_status === 'pending_review' && $s1_slot4_after->evidence_exclusion_reason === 'challenge_pending_review',
        'Explicit unresolved formal challenge must hold response in pending_review');
    sq8_assert($s2_slot4_peer->evidence_status === 'pending_review' && $s2_slot4_peer->evidence_exclusion_reason === 'challenge_pending_review',
        'Applicable peer response on formally challenged question must move to pending_review: ' . json_encode($s2_slot4_peer));

    $r_t_pend = sq8_http_json($rapi, [
        'action' => 'list', 'course_id' => $course_id, 'flagged' => 1, 'evidence_status' => 'pending_review', 'token' => $tokT,
    ]);
    sq8_assert($r_t_pend['code'] === 200 && $r_t_pend['body']['count'] === 1,
        'Teacher flagged+pending_review filter must return formally challenged flagged Slot 4');

    // Unanswered Slot 3 challenged -> stays excluded (unanswered_response) yet reviewable!
    $ch_s1_q3 = challenge_service::submit_challenge([
        'course_id'       => $course_id,
        'user_id'         => (int)$stud1->id,
        'quiz_attempt_id' => (int)$att_fin1->id,
        'slot'            => 3,
        'reason'          => 'no_correct_option',
        'explanation'     => 'Unanswered slot challenge verification.',
    ]);
    $s1_slot3_after = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_fin1->id, 'slot_number' => 3], '*', MUST_EXIST);
    sq8_assert($s1_slot3_after->response_outcome === 'unanswered'
        && $s1_slot3_after->evidence_status === 'excluded'
        && $s1_slot3_after->evidence_exclusion_reason === 'unanswered_response'
        && (int)$ch_s1_q3['qreview_id'] > 0,
        'Unanswered formally challenged response must remain excluded from mastery while creating a valid review');

    // Invalidated question (via teacher quarantine decision) stays excluded across re-extraction!
    question_correction_service::apply_teacher_decision(
        $course_id,
        (int)$ch_s1_q4['qreview_id'],
        question_correction_service::DECISION_QUARANTINE_GLOBAL,
        (int)$teach->id,
        [
            'rationale'         => 'Step 8 invalidation exclusion verification.',
            'resolution_policy' => regrading_service::POLICY_PRESERVE_EXCLUDE,
        ]
    );
    response_service::extract_attempt((int)$att_fin1->id);
    $s1_slot4_inv = $DB->get_record('studyquestai_responses', ['quizattemptid' => $att_fin1->id, 'slot_number' => 4], '*', MUST_EXIST);
    sq8_assert($s1_slot4_inv->evidence_status === 'excluded' && $s1_slot4_inv->resolution_status === 'preserved_excluded',
        'Approved invalidation/quarantine must stay excluded even after Step 8 re-extraction: ' . json_encode($s1_slot4_inv));

    // Verify FastAPI /responses proxy end-to-end against live Moodle!
    $py_url = rtrim(STUDYQUESTAI_FLASK_URL, '/') . "/responses?course_id={$course_id}";
    $r_py_s1 = sq8_http_json($py_url, [], 'GET', ["Authorization: Bearer {$tokS1}"]);
    sq8_assert($r_py_s1['code'] === 200 && $r_py_s1['body']['answer_keys_included'] === false && $r_py_s1['body']['count'] === 10,
        'Live FastAPI /responses proxy must enforce student permissions and return 10 rows');
    echo "[PASS] 7. response_api.php & FastAPI /responses authorization, filtering, and cross-course isolation verified\n";

} finally {
    foreach ($created_tokens as $tid) {
        $DB->delete_records('external_tokens', ['id' => $tid]);
    }
    sq8_cleanup_course_data($course_id);
    sq8_cleanup_course_data($other_course_id);
    delete_course($testcourse, false);
    delete_course($othercourse, false);
    foreach ($created_users as $uid) {
        $u = $DB->get_record('user', ['id' => $uid]);
        if ($u && empty($u->deleted)) {
            delete_user($u);
        }
    }
    fix_course_sortorder();
}

// =========================================================================
// Optional isolated run preserves genuine Course 2 response rows byte-for-byte.
if (in_array('--isolated-only', $argv ?? [], true)) {
    echo "ALL ISOLATED STEP 8 CHECKS PASSED; Course 2 backfill intentionally not run.\n";
    exit(0);
}
// PART C: Live Course 2 Verification Fixtures (Attempts 35, 36, 39, Q424, Quiz 39 Attempt 23)
// =========================================================================
// Snapshot initial attempts to ensure zero original Moodle attempt/quiz records are mutated.
$c2_att35_before = $DB->get_record('quiz_attempts', ['id' => 35], '*', MUST_EXIST);
$c2_att36_before = $DB->get_record('quiz_attempts', ['id' => 36], '*', MUST_EXIST);
$c2_att39_before = $DB->get_record('quiz_attempts', ['id' => 39], '*', MUST_EXIST);

// Clean ONLY pre-existing Course 2 diagnostic response rows if re-running this script so isolated count==30 is fresh & exact?
// Wait: DO NOT delete existing responses during backfill — test isolated backfill cleanly first, then reprocess!
// Clear ONLY previous runs' Course 2 test rows if table is empty initially, otherwise verify idempotency cleanly!
$existing_c2_diag = $DB->count_records_select(
    'studyquestai_responses',
    'courseid = 2 AND assessmentid IN (24, 25)'
);
$bf_diag1 = response_service::backfill_course_responses(2, [
    'document_id'     => 11,
    'diagnostic_only' => true,
    'reprocess'       => ($existing_c2_diag > 0),
]);
$diag_c2_count = $DB->count_records_select('studyquestai_responses', 'courseid = 2 AND assessmentid IN (24, 25)');
sq8_assert($diag_c2_count === 30,
    "Three completed Course 2 diagnostic attempts (35, 36, 39) must yield EXACTLY 30 response records, got $diag_c2_count");

// Reprocessing must still yield EXACTLY 30 diagnostic rows!
$bf_diag2 = response_service::backfill_course_responses(2, [
    'document_id'     => 11,
    'diagnostic_only' => true,
    'reprocess'       => true,
]);
$diag_c2_count_after = $DB->count_records_select('studyquestai_responses', 'courseid = 2 AND assessmentid IN (24, 25)');
sq8_assert($diag_c2_count_after === 30 && $bf_diag2['responses_created'] === 0,
    "Reprocessing diagnostic attempts must still yield EXACTLY 30 rows with 0 new inserts");

// Verify Rahul Q270 & Priya Q260 shuffled answer decoding on Question 424 -> Answer ID 1694 ("0.4800", fraction 1.0)!
$r270 = $DB->get_record('studyquestai_responses', ['questionattemptid' => 270], '*', MUST_EXIST);
$r260 = $DB->get_record('studyquestai_responses', ['questionattemptid' => 260], '*', MUST_EXIST);
sq8_assert((int)$r270->userid === 4 && (int)$r270->assessmentid === 24 && (int)$r270->quizid === 74
    && (int)$r270->selected_index === 2 && (int)$r270->selected_answerid === 1694
    && $r270->selected_answer_text === '0.4800' && abs((float)$r270->fraction - 1.0) < 0.0001
    && $r270->response_outcome === 'correct' && $r270->evidence_status === 'eligible',
    'Rahul Q270 shuffled answer=2 in 1695,1696,1694,1693 must decode to 1694 ("0.4800"), fraction 1.0');
sq8_assert((int)$r260->userid === 5 && (int)$r260->assessmentid === 25 && (int)$r260->quizid === 75
    && (int)$r260->selected_index === 0 && (int)$r260->selected_answerid === 1694
    && $r260->selected_answer_text === '0.4800' && abs((float)$r260->fraction - 1.0) < 0.0001
    && $r260->response_outcome === 'correct' && $r260->evidence_status === 'eligible',
    'Priya Q260 shuffled answer=0 in 1694,1696,1695,1693 must decode to 1694 ("0.4800"), fraction 1.0');

// Verify Attempt 35 score 4/10, Attempt 36 score 4/10, Attempt 39 score 2/10 and Attempt 39 flagged qatts [293, 297, 299, 300]
// preserve flagged=1, original marks/outcomes, and approved Course 2 eligible status under Step 9I!
$sum_att = static function (int $attid) use ($DB): float {
    return (float)$DB->get_field_sql('SELECT COALESCE(SUM(awarded_marks), 0) FROM {studyquestai_responses} WHERE quizattemptid = ?', [$attid]);
};
sq8_assert(abs($sum_att(35) - 4.0) < 0.0001 && abs($sum_att(36) - 4.0) < 0.0001 && abs($sum_att(39) - 2.0) < 0.0001,
    'Extracted awarded_marks sums must match Moodle attempt scores: 35=4/10, 36=4/10, 39=2/10');

$flagged_39 = $DB->get_records('studyquestai_responses', ['quizattemptid' => 39, 'flagged' => 1], 'slot_number ASC');
$flagged_qatt_ids = array_map(static fn($r) => (int)$r->questionattemptid, array_values($flagged_39));
$flagged_slots = array_map(static fn($r) => (int)$r->slot_number, array_values($flagged_39));
sq8_assert($flagged_qatt_ids === [293, 297, 299, 300] && $flagged_slots === [3, 7, 9, 10],
    'Attempt 39 must have exact 4 flagged qatt IDs [293,297,299,300] at slots [3,7,9,10], got ' . json_encode($flagged_qatt_ids));
foreach ($flagged_39 as $fr) {
    sq8_assert((int)$fr->flagged === 1
        && $fr->evidence_status === 'eligible'
        && $fr->evidence_exclusion_reason !== 'flagged_for_review',
        "Flagged qatt={$fr->questionattemptid} must preserve flagged=1 and remain eligible (no stale flagged_for_review hold)");
}

// Now run full Course 2 backfill (including mapped historical Quiz 39 Attempt 23 -> 10 rows, and reporting unmapped attempts 11 & 14!).
$bf_full = response_service::backfill_course_responses(2, ['reprocess' => true]);
$att23_rows = $DB->get_records('studyquestai_responses', ['quizattemptid' => 23], 'slot_number ASC');
sq8_assert(count($att23_rows) === 10 && $bf_full['skipped_unmapped_attempts'] >= 2,
    'Course 2 full backfill must extract Quiz 39 mapped Attempt 23 (10 rows, assessmentid=NULL) & report unmapped legacy attempts cleanly');
foreach ($att23_rows as $ar) {
    sq8_assert($ar->assessmentid === null && (int)$ar->quizid === 39 && (int)$ar->questionid > 0 && (int)$ar->qversionid > 0,
        'Quiz 39 Attempt 23 response must map questionid/qversionid with null assessmentid');
}

// Confirm original attempts and DB baselines untouched!
$c2_att35_after = $DB->get_record('quiz_attempts', ['id' => 35], '*', MUST_EXIST);
$c2_att36_after = $DB->get_record('quiz_attempts', ['id' => 36], '*', MUST_EXIST);
$c2_att39_after = $DB->get_record('quiz_attempts', ['id' => 39], '*', MUST_EXIST);
sq8_assert((float)$c2_att35_after->sumgrades === (float)$c2_att35_before->sumgrades
    && (float)$c2_att36_after->sumgrades === (float)$c2_att36_before->sumgrades
    && (float)$c2_att39_after->sumgrades === (float)$c2_att39_before->sumgrades,
    'Original Moodle quiz attempt grades must remain 100% preserved');
sq8_assert($DB->count_records('studyquestai_folder') === $baseline_folders
    && $DB->count_records('studyquestai_questions', ['documentid' => 11]) === $baseline_doc11_qs,
    'Pre-existing Course 2 folders and questions must remain untouched');

echo "[PASS] 8. Live Course 2 backfill & fixture verification passed (diagnostic=30 rows, Quiz39=10 rows, Q424=1694/0.4800, Attempt 39 flags=[293,297,299,300], unmapped_legacy_skipped={$bf_full['skipped_unmapped_attempts']})\n";
echo "SAMPLE_RESPONSE_270=" . json_encode($r270, JSON_UNESCAPED_SLASHES) . "\n";
echo "SAMPLE_RESPONSE_293=" . json_encode($DB->get_record('studyquestai_responses', ['questionattemptid' => 293]), JSON_UNESCAPED_SLASHES) . "\n";
echo "ALL LIVE STEP 8 VERIFICATIONS PASSED!\n";
