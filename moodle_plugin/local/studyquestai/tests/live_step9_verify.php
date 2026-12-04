<?php
/**
 * Live Moodle 4.4.12 + MySQL + HTTP + Live FastAPI Step 9B–9H Verification Suite.
 *
 * Tests every Step 9 requirement end-to-end inside isolated temporary courses
 * (completely cleaned up in `finally`) PLUS non-destructive verification of live Course 2:
 *   1. Schema, upgrade (2024010600), and Course 2 baseline preservation snapshot
 *   2. Student challenge HTTP UI, ownership/active-attempt/cross-course/duplicate guards
 *   3. Separation of native revisit flags (`dismiss_flag`) vs formal challenges & Step 8 holds
 *   4. Consolidation by `(courseid, qversionid, documentid, doc_version, review_round)`,
 *      slot-independence, peer holds, unanswered exclusion, and Round-2 reopening
 *   5. Live FastAPI Step 9D source-grounded LLM audit against real archived PDF bytes + callback
 *   6. Teacher dashboard/API RBAC, mandatory rationale on override/reject/quarantine
 *   7. Scenarios 1–6: key-only fix (upward & downward regrades), multi-answer manual grading,
 *      replacement + quarantine, per-document quarantine, metadata fix, confirm_valid
 *   8. Multi-attempt & active-attempt deferral + auto-reconcile on submission, transaction
 *      rollback atomicity, idempotent re-run, Step 8 re-extraction stability
 *   9. Non-destructive verification of Course 2 unconfirmed flags (Attempts 38 & 39)
 *
 * Run via: /opt/homebrew/opt/php@8.3/bin/php moodle/local/studyquestai/tests/live_step9_verify.php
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
set_debugging(DEBUG_DEVELOPER, true);

use local_studyquestai\local\assessment_service;
use local_studyquestai\local\challenge_service;
use local_studyquestai\local\investigation_queue_service;
use local_studyquestai\local\question_bank_service;
use local_studyquestai\local\question_correction_service;
use local_studyquestai\local\quiz_mapper;
use local_studyquestai\local\quiz_review_service;
use local_studyquestai\local\regrading_service;
use local_studyquestai\local\response_service;

function sq9_assert(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: $msg");
    }
}

function sq9_make_pdf_b64(array $page_texts): string {
    $py = '/Users/subham/Desktop/Term Project/DTSC484-Project-StudyQuestAI/ai_backend/venv/bin/python';
    $tmp = tempnam(sys_get_temp_dir(), 'sq9pdf_');
    $script = 'import json, sys, fitz; '
        . 'pages = json.loads(sys.argv[1]); '
        . 'doc = fitz.open(); '
        . '[doc.new_page().insert_text((72, 72), t) for t in pages]; '
        . 'open(sys.argv[2], "wb").write(doc.tobytes())';
    $cmd = escapeshellarg($py) . ' -W ignore -c ' . escapeshellarg($script) . ' '
        . escapeshellarg(json_encode($page_texts)) . ' ' . escapeshellarg($tmp);
    shell_exec($cmd);
    $raw = file_exists($tmp) ? file_get_contents($tmp) : false;
    @unlink($tmp);
    if (!is_string($raw) || strlen($raw) < 20) {
        throw new RuntimeException('Failed creating test PDF bytes via PyMuPDF');
    }
    return base64_encode($raw);
}

function sq9_web_login(string $wwwroot, string $username, string $password): array {
    $py = '/Users/subham/Desktop/Term Project/DTSC484-Project-StudyQuestAI/ai_backend/venv/bin/python';
    $script = 'import json, re, sys, requests; '
        . 'base, u, p = sys.argv[1].rstrip("/"), sys.argv[2], sys.argv[3]; '
        . 's = requests.Session(); '
        . 'r1 = s.get(base + "/login/index.php", timeout=15); '
        . 'm = re.search(r"name=\\"logintoken\\"\\s+value=\\"([^\\"]+)\\"", r1.text); '
        . 'r2 = s.post(base + "/login/index.php", data={"anchor":"","logintoken":(m.group(1) if m else ""),"username":u,"password":p}, allow_redirects=True, timeout=15); '
        . 'ok = ("logout.php" in r2.text) and ("loginerrormessage" not in r2.text); '
        . 'print(json.dumps({"ok": ok, "url": r2.url, "cookies": s.cookies.get_dict()}))';
    $cmd = escapeshellarg($py) . ' -c ' . escapeshellarg($script) . ' '
        . escapeshellarg($wwwroot) . ' ' . escapeshellarg($username) . ' ' . escapeshellarg($password);
    $out = shell_exec($cmd);
    $data = json_decode((string)$out, true);
    if (!is_array($data) || empty($data['ok']) || empty($data['cookies'])) {
        throw new RuntimeException("Web login failed for $username: " . trim((string)$out));
    }
    return $data['cookies'];
}

function sq9_http_request(string $url, array $cookies = [], ?string $json_body = null, string $method = 'GET'): array {
    $ch = curl_init($url);
    $hdrs = ['Accept: text/html,application/json'];
    if (!empty($cookies)) {
        $pairs = [];
        foreach ($cookies as $k => $v) {
            $pairs[] = "$k=$v";
        }
        $hdrs[] = 'Cookie: ' . implode('; ', $pairs);
    }
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $hdrs,
    ];
    if ($method === 'POST' || $json_body !== null) {
        $hdrs[] = 'Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER] = $hdrs;
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $json_body ?? '{}';
    }
    curl_setopt_array($ch, $opts);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    unset($ch);
    if ($err) {
        throw new RuntimeException("HTTP error for $url: $err");
    }
    return ['code' => $code, 'raw' => $raw, 'json' => json_decode($raw, true)];
}

function sq9_extract_sesskey(string $html): string {
    if (preg_match('/"sesskey"\s*:\s*"([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/name="sesskey"\s+value="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    if (preg_match('/sesskey=([A-Za-z0-9]+)/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function sq9_create_temp_user(string $prefix, string $suffix, string $password, array &$created_users): stdClass {
    global $DB;
    $u = (object)[
        'auth'       => 'manual',
        'confirmed'  => 1,
        'mnethostid' => 1,
        'username'   => "sq9_{$prefix}_{$suffix}",
        'password'   => $password,
        'firstname'  => ucfirst($prefix),
        'lastname'   => 'Step9Verify',
        'email'      => "sq9_{$prefix}_{$suffix}@example.local",
    ];
    $u->id = user_create_user($u, true, false);
    $created_users[] = $u->id;
    return $DB->get_record('user', ['id' => $u->id], '*', MUST_EXIST);
}

/**
 * Create a mapped personalized diagnostic quiz + attempt for a student using StudyQuest AI's
 * real production publication service (`publish_student_diagnostic_quiz`) and Moodle's quiz engine.
 */
function sq9_create_and_take_quiz(
    int $course_id,
    int $folder_cmid,
    int $doc_id,
    int $doc_version,
    stdClass $student,
    array $questions_for_slots,
    array $canon_choices_by_qid,
    array $flagged_by_qid = [],
    bool $finish_attempt = true,
    string $suffix = ''
): array {
    global $DB;

    if (!$DB->record_exists('studyquestai_optin', ['folderid' => $folder_cmid, 'userid' => (int)$student->id])) {
        $DB->insert_record('studyquestai_optin', (object)[
            'folderid'    => $folder_cmid,
            'userid'      => (int)$student->id,
            'optin'       => 1,
            'timecreated' => time(),
        ]);
    }

    $pub = assessment_service::publish_student_diagnostic_quiz([
        'user_id'         => (int)$student->id,
        'course_id'       => $course_id,
        'folder_id'       => $folder_cmid,
        'document_id'     => $doc_id,
        'requested_count' => count($questions_for_slots),
        'questions'       => $questions_for_slots,
    ]);
    $assessment_id = (int)$pub['assessment_id'];
    $quizid = (int)$pub['quiz_id'];
    $cmid = (int)$pub['quiz_cmid'];

    $aq_rows = $DB->get_records_sql(
        "SELECT aq.questionid AS question_id, aq.qversionid AS qversion_id,
                aq.moodle_questionid, aq.quiz_slot_id, aq.slot_number,
                mq.moodle_answerids_json
           FROM {studyquestai_assessment_questions} aq
           JOIN {studyquestai_moodle_qmap} mq ON mq.qversionid = aq.qversionid
          WHERE aq.assessmentid = ?
       ORDER BY aq.slot_number ASC",
        [$assessment_id]
    );
    $mappings = [];
    foreach ($aq_rows as $r) {
        $mappings[] = [
            'question_id'       => (int)$r->question_id,
            'qversion_id'       => (int)$r->qversion_id,
            'moodle_questionid' => (int)$r->moodle_questionid,
            'quiz_slot_id'      => (int)$r->quiz_slot_id,
            'slot_number'       => (int)$r->slot_number,
            'moodle_answerids'  => json_decode((string)$r->moodle_answerids_json, true) ?: [],
        ];
    }

    if ($canon_choices_by_qid === ['__UNATTEMPTED__']) {
        return [
            'assessment_id' => $assessment_id,
            'quiz_id'       => $quizid,
            'quiz_cmid'     => $cmid,
            'attempt_id'    => null,
            'mappings'      => $mappings,
        ];
    }

    $attempt_info = sq9_take_additional_attempt(
        $quizid,
        $student,
        $mappings,
        $canon_choices_by_qid,
        $flagged_by_qid,
        $finish_attempt,
        1
    );

    return [
        'assessment_id' => $assessment_id,
        'quiz_id'       => $quizid,
        'quiz_cmid'     => $cmid,
        'attempt_id'    => $attempt_info['attempt_id'],
        'slot_by_qid'   => $attempt_info['slot_by_qid'],
        'qatt_by_qid'   => $attempt_info['qatt_by_qid'],
        'mappings'      => $mappings,
    ];
}

function sq9_take_additional_attempt(
    int $quizid,
    stdClass $student,
    array $mappings,
    array $canon_choices_by_qid,
    array $flagged_by_qid = [],
    bool $finish_attempt = true,
    int $attemptnumber = 1
): array {
    global $DB;

    $prev_user = $GLOBALS['USER'];
    \core\session\manager::set_user($student);
    try {
        $quizobj = \mod_quiz\quiz_settings::create($quizid, (int)$student->id);
        $attempt = quiz_prepare_and_start_new_attempt($quizobj, $attemptnumber, null, false, [], [], (int)$student->id);
        $attemptobj = \mod_quiz\quiz_attempt::create((int)$attempt->id);

        $slot_by_qid = [];
        $submitted = ['slots' => implode(',', $attemptobj->get_slots())];
        foreach ($mappings as $m) {
            $slot_by_qid[(int)$m['question_id']] = (int)$m['slot_number'];
        }

        $has_any_choice = false;
        foreach ($mappings as $m) {
            $qid = (int)$m['question_id'];
            $slot = (int)$m['slot_number'];
            $qa = $attemptobj->get_question_attempt($slot);
            $pfx = $qa->get_field_prefix();
            $submitted[$pfx . ':sequencecheck'] = (string)$qa->get_sequence_check_count();

            if (array_key_exists($qid, $canon_choices_by_qid) && $canon_choices_by_qid[$qid] !== null) {
                $canon_idx = (int)$canon_choices_by_qid[$qid];
                $target_ansid = (int)$m['moodle_answerids'][$canon_idx];
                $order_str = $qa->get_last_qt_var('_order', '');
                $order_ids = array_map('intval', array_filter(explode(',', (string)$order_str)));
                $pos_idx = array_search($target_ansid, $order_ids, true);
                sq9_assert($pos_idx !== false, "Target answer id {$target_ansid} must exist in attempt _order");
                $submitted[$pfx . 'answer'] = (string)$pos_idx;
                $has_any_choice = true;
            }
        }

        if ($has_any_choice) {
            $attemptobj->process_submitted_actions(time(), false, $submitted);
        }

        if ($finish_attempt) {
            $attemptobj = \mod_quiz\quiz_attempt::create((int)$attempt->id);
            $attemptobj->process_finish(time(), false, time(), true);
        }

        $qatt_by_qid = [];
        foreach ($slot_by_qid as $qid => $sl) {
            $qa_row = $DB->get_record('question_attempts', [
                'questionusageid' => $attempt->uniqueid,
                'slot'            => $sl,
            ], '*', MUST_EXIST);
            $qatt_by_qid[$qid] = (int)$qa_row->id;
            if (!empty($flagged_by_qid[$qid])) {
                $DB->set_field('question_attempts', 'flagged', 1, ['id' => (int)$qa_row->id]);
            }
        }

        return [
            'attempt_id'  => (int)$attempt->id,
            'slot_by_qid' => $slot_by_qid,
            'qatt_by_qid' => $qatt_by_qid,
        ];
    } finally {
        \core\session\manager::set_user($prev_user);
    }
}

function sq9_cleanup_course_data(int $cid): void {
    global $DB;
    $tables = [
        'studyquestai_inv_jobs',
        'studyquestai_review_audit',
        'studyquestai_regrade_items',
        'studyquestai_challenges',
        'studyquestai_qreviews',
        'studyquestai_review_cfg',
        'studyquestai_responses',
    ];
    foreach ($tables as $t) {
        if ($DB->get_manager()->table_exists(new xmldb_table($t))) {
            $DB->delete_records($t, ['courseid' => $cid]);
        }
    }
    $ass_ids = $DB->get_fieldset_select('studyquestai_assessments', 'id', 'courseid = ?', [$cid]);
    if (!empty($ass_ids)) {
        list($in_sql, $in_params) = $DB->get_in_or_equal($ass_ids);
        $DB->delete_records_select('studyquestai_assessment_questions', "assessmentid $in_sql", $in_params);
        $DB->delete_records('studyquestai_assessments', ['courseid' => $cid]);
    }
    $q_ids = $DB->get_fieldset_select('studyquestai_questions', 'id', 'courseid = ?', [$cid]);
    if (!empty($q_ids)) {
        list($qin, $qparams) = $DB->get_in_or_equal($q_ids);
        $qv_ids = $DB->get_fieldset_select('studyquestai_qversions', 'id', "questionid $qin", $qparams);
        if (!empty($qv_ids)) {
            list($qvin, $qvparams) = $DB->get_in_or_equal($qv_ids);
            $DB->delete_records_select('studyquestai_validation', "qversionid $qvin", $qvparams);
            $DB->delete_records_select('studyquestai_moodle_qmap', "qversionid $qvin", $qvparams);
        }
        $DB->delete_records_select('studyquestai_doc_questions', "questionid $qin", $qparams);
        $DB->delete_records_select('studyquestai_qversions', "questionid $qin", $qparams);
        $DB->delete_records('studyquestai_questions', ['courseid' => $cid]);
    }
    $folder_ids = $DB->get_fieldset_select('studyquestai_folder', 'folderid', 'courseid = ?', [$cid]);
    if (!empty($folder_ids)) {
        list($fin, $fparams) = $DB->get_in_or_equal($folder_ids);
        $DB->delete_records_select('studyquestai_optin', "folderid $fin", $fparams);
        $DB->delete_records('studyquestai_folder', ['courseid' => $cid]);
    }
    $DB->delete_records('studyquestai_topic_aliases', ['courseid' => $cid]);
    $DB->delete_records('studyquestai_topics', ['courseid' => $cid]);
    $DB->delete_records('studyquestai_documents', ['courseid' => $cid]);
    $ctx = context_course::instance($cid, IGNORE_MISSING);
    if ($ctx) {
        get_file_storage()->delete_area_files($ctx->id, 'local_studyquestai');
    }
}

$DB->set_debug(false);
$admin = get_admin();
\core\session\manager::set_user($admin);

echo "=== StudyQuest AI Step 9B-9H Live Verification ===\n";

// Pre-clean leftover SQ9 test data from earlier aborted runs.
foreach ($DB->get_records_select('course', $DB->sql_like('shortname', ':sn'), ['sn' => 'SQ9\_%']) as $sc) {
    sq9_cleanup_course_data((int)$sc->id);
    delete_course($sc, false);
}
foreach ($DB->get_records_select('user', $DB->sql_like('username', ':un'), ['un' => 'sq9\_%']) as $su) {
    if (empty($su->deleted)) {
        delete_user($su);
    }
}

// ---------------------------------------------------------------------------
// Group 1: Schema, Capabilities & Course 2 Baseline Snapshot
// ---------------------------------------------------------------------------
$dbman = $DB->get_manager();
foreach (['studyquestai_qreviews', 'studyquestai_challenges', 'studyquestai_review_audit', 'studyquestai_regrade_items', 'studyquestai_inv_jobs'] as $tbl) {
    sq9_assert($dbman->table_exists(new xmldb_table($tbl)), "Table $tbl must exist");
}
$ver = (int)$DB->get_field('config_plugins', 'value', ['plugin' => 'local_studyquestai', 'name' => 'version']);
sq9_assert($ver >= 2024010700, "Plugin version must be >= 2024010700, got $ver");

$c2_baseline = [
    'assessments' => $DB->count_records('studyquestai_assessments', ['courseid' => 2]),
    'responses'   => $DB->count_records('studyquestai_responses', ['courseid' => 2]),
    'documents'   => $DB->count_records('studyquestai_documents', ['courseid' => 2]),
    'questions'   => $DB->count_records('studyquestai_questions', ['courseid' => 2]),
    'qversions'   => $DB->count_records_sql("SELECT COUNT(*) FROM {studyquestai_qversions} qv JOIN {studyquestai_questions} q ON q.id = qv.questionid WHERE q.courseid = 2"),
    'folders'     => $DB->count_records('studyquestai_folder', ['courseid' => 2]),
    'att39_sum'   => (float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => 39]),
    'att38_sum'   => (float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => 38]),
];
echo "[PASS] 1. Step 9 schema (v={$ver}) & Course 2 baseline snapshot recorded (c2_responses={$c2_baseline['responses']})\n";

$suffix = substr(md5((string)microtime(true)), 0, 6);
$course1 = create_course((object)[
    'fullname' => "Step9 Verify Course $suffix", 'shortname' => "SQ9_$suffix", 'category' => 1, 'visible' => 1,
]);
$course_other = create_course((object)[
    'fullname' => "Step9 Other Course $suffix", 'shortname' => "SQ9_OTH_$suffix", 'category' => 1, 'visible' => 1,
]);
$cid = (int)$course1->id;
$other_cid = (int)$course_other->id;

$created_users = [];
$pw = 'Step9Pass!123';

try {
    $studA = sq9_create_temp_user('studa', $suffix, $pw, $created_users);
    $studB = sq9_create_temp_user('studb', $suffix, $pw, $created_users);
    $studC = sq9_create_temp_user('studc', $suffix, $pw, $created_users);
    $studD = sq9_create_temp_user('studd', $suffix, $pw, $created_users);
    $teachT = sq9_create_temp_user('teach', $suffix, $pw, $created_users);

    $enrol = enrol_get_plugin('manual');
    $enrolinst = $DB->get_record('enrol', ['courseid' => $cid, 'enrol' => 'manual']);
    if (!$enrolinst) {
        $enrol->add_instance($course1);
        $enrolinst = $DB->get_record('enrol', ['courseid' => $cid, 'enrol' => 'manual'], '*', MUST_EXIST);
    }
    $stud_role = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
    $teach_role = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
    foreach ([$studA, $studB, $studC, $studD] as $st) {
        $enrol->enrol_user($enrolinst, $st->id, $stud_role->id);
    }
    $enrol->enrol_user($enrolinst, $teachT->id, $teach_role->id);

    $enrolinst2 = $DB->get_record('enrol', ['courseid' => $other_cid, 'enrol' => 'manual']);
    if (!$enrolinst2) {
        $enrol->add_instance($course_other);
        $enrolinst2 = $DB->get_record('enrol', ['courseid' => $other_cid, 'enrol' => 'manual'], '*', MUST_EXIST);
    }
    $enrol->enrol_user($enrolinst2, $studA->id, $stud_role->id);

    // Create Folder + real Archived PDF + 6 structured questions.
    $foldermod = $DB->get_record('modules', ['name' => 'folder'], '*', MUST_EXIST);
    $finfo = add_moduleinfo((object)[
        'course' => $cid, 'module' => $foldermod->id, 'modulename' => 'folder',
        'name' => "Step9 Notes $suffix", 'intro' => '<p>Notes</p>', 'introformat' => FORMAT_HTML,
        'section' => 0, 'visible' => 1, 'display' => 0,
    ], get_course($cid));
    $folder_cmid = (int)$finfo->coursemodule;
    $DB->insert_record('studyquestai_folder', (object)[
        'folderid' => $folder_cmid, 'courseid' => $cid,
        'sectionid' => (int)$DB->get_field('course_modules', 'section', ['id' => $folder_cmid]),
        'contextid' => context_module::instance($folder_cmid)->id,
        'ai_enabled' => 1, 'bank_status' => 'ready', 'timecreated' => time(), 'timemodified' => time(),
    ]);

    $pdf1_text = [
        "Decision Tree Impurity: For any completely pure leaf node where class probability p=1.0, the Gini impurity is 1 - 1.0^2 = 0.0, and the Shannon entropy is also 0.0.",
        "Gradient Boosting and Random Forests combine decision trees: Random Forests train independent trees using bootstrap samples, while Gradient Boosting fits residual errors sequentially."
    ];
    $pdf1_b64 = sq9_make_pdf_b64($pdf1_text);
    $pdf1_raw = base64_decode($pdf1_b64);

    $bank_res = question_bank_service::persist_question_batch([
        'course_id'    => $cid,
        'folder_id'    => $folder_cmid,
        'filename'     => "trees_verify_{$suffix}.pdf",
        'content_hash' => hash('sha256', $pdf1_raw),
        'filesize'     => strlen($pdf1_raw),
        'pdf_base64'   => $pdf1_b64,
        'questions'    => [
            [
                // Q1 (index 0): Wrong stored key (stored 0="1.0", true per PDF is 2="0.0")
                'question'           => 'According to the course notes, what is the Gini impurity of a completely pure leaf node (p = 1.0)?',
                'options'            => ['1.0', '0.5', '0.0', '2.0'],
                'correct'            => 0,
                'explanation'        => 'Initially miskeyed as 1.0.',
                'topic'              => 'Decision Trees',
                'subtopic'           => 'Impurity',
                'question_type'      => 'numerical',
                'difficulty'         => 'easy',
                'learning_objective' => 'Compute Gini impurity for pure nodes.',
                'pages'              => [1],
                'was_selected'       => 1,
                'quality_score'      => 8.0,
            ],
            [
                // Q2 (index 1): Multiple defensible answers (0 & 1)
                'question'           => 'Which impurity metric evaluates to 0.0 for a completely pure node?',
                'options'            => ['Gini impurity', 'Shannon entropy', 'Accuracy', 'Tree depth'],
                'correct'            => 0,
                'explanation'        => 'Pure node has 0 impurity.',
                'topic'              => 'Decision Trees',
                'subtopic'           => 'Impurity Metrics',
                'question_type'      => 'conceptual',
                'difficulty'         => 'medium',
                'learning_objective' => 'Compare purity measures.',
                'pages'              => [1],
                'was_selected'       => 1,
                'quality_score'      => 7.5,
            ],
            [
                // Q3 (index 2): Defective missing-diagram item requiring brand-new replacement
                'question'           => 'Based on Diagram 4.2 in your handout, what split threshold is shown on the root edge?',
                'options'            => ['0.25', '0.75', '1.50', '3.00'],
                'correct'            => 1,
                'explanation'        => 'Diagram threshold.',
                'topic'              => 'Decision Trees',
                'subtopic'           => 'Tree Splits',
                'question_type'      => 'application',
                'difficulty'         => 'medium',
                'learning_objective' => 'Interpret decision tree splits.',
                'pages'              => [1],
                'was_selected'       => 1,
                'quality_score'      => 6.5,
            ],
            [
                // Q4 (index 3): Metadata/explanation defect (correct key 0 is valid, explanation mentions SVM wrongly)
                'question'           => 'How do Random Forests construct their ensemble of decision trees?',
                'options'            => ['Independent trees on bootstrap samples', 'Sequential residual fitting', 'Linear kernel mapping', 'PCA components'],
                'correct'            => 0,
                'explanation'        => 'Stored wrong explanation mentioning PCA.',
                'topic'              => 'Linear Models',
                'subtopic'           => 'PCA',
                'question_type'      => 'conceptual',
                'difficulty'         => 'easy',
                'learning_objective' => 'Explain Random Forest bagging.',
                'pages'              => [2],
                'was_selected'       => 1,
                'quality_score'      => 8.2,
            ],
            [
                // Q5 (index 4): Valid question (used for revisit flag dismiss + confirm_valid + Round 2 reopen)
                'question'           => 'Which ensemble method trains trees sequentially by fitting residual errors?',
                'options'            => ['Gradient Boosting', 'Bootstrap sampling only', 'Single pruned tree', 'K-Means'],
                'correct'            => 0,
                'explanation'        => 'Gradient Boosting fits residuals sequentially across stages.',
                'topic'              => 'Ensembles',
                'subtopic'           => 'Boosting',
                'question_type'      => 'conceptual',
                'difficulty'         => 'easy',
                'learning_objective' => 'Distinguish bagging vs boosting.',
                'pages'              => [2],
                'was_selected'       => 1,
                'quality_score'      => 9.0,
            ],
            [
                // Q6 (index 5): Document-scoped quarantine test question
                'question'           => 'What value does Shannon entropy take when all samples belong to a single class?',
                'options'            => ['0.0', '1.0', '0.693', 'Infinity'],
                'correct'            => 0,
                'explanation'        => 'Zero uncertainty means zero entropy.',
                'topic'              => 'Decision Trees',
                'subtopic'           => 'Entropy',
                'question_type'      => 'conceptual',
                'difficulty'         => 'easy',
                'learning_objective' => 'Evaluate entropy at purity.',
                'pages'              => [1],
                'was_selected'       => 1,
                'quality_score'      => 8.4,
            ],
        ],
    ]);

    $doc_id = (int)$bank_res['document']['document_id'];
    $doc_ver = (int)$bank_res['document']['doc_version'];
    sq9_assert(!empty($bank_res['document']['moodle_file_id']), 'Archived test PDF must have moodle_file_id in StudyQuest documents');
    $DB->set_field('studyquestai_folder', 'document_id', $doc_id, ['folderid' => $folder_cmid]);
    $qs = $bank_res['questions'];
    $q1 = $qs[0]; $q2 = $qs[1]; $q3 = $qs[2]; $q4 = $qs[3]; $q5 = $qs[4]; $q6 = $qs[5];

    // Also link Q6 to a SECOND folder/document so we can verify per-document quarantine leaves Doc 2 active!
    $pdf2_b64 = sq9_make_pdf_b64(["Information theory refresher: Shannon entropy of a pure distribution is 0."]);
    $pdf2_raw = base64_decode($pdf2_b64);
    $doc2_res = question_bank_service::register_or_get_document(
        $cid, $folder_cmid, "entropy_refresher_{$suffix}.pdf", hash('sha256', $pdf2_raw), strlen($pdf2_raw), $pdf2_b64
    );
    $doc2_id = (int)$doc2_res['document']->id;
    $DB->insert_record('studyquestai_doc_questions', (object)[
        'documentid'   => $doc2_id,
        'questionid'   => (int)$q6['question_id'],
        'qversionid'   => (int)$q6['qversion_id'],
        'was_selected' => 1,
        'assoc_status' => 'active',
        'timecreated'  => time(),
    ]);

    // Student A: slot order [Q1..Q6]
    $resA = sq9_create_and_take_quiz(
        $cid, $folder_cmid, $doc_id, $doc_ver, $studA,
        [$q1, $q2, $q3, $q4, $q5, $q6],
        [
            $q1['question_id'] => 2, // Chose "0.0" (initially graded WRONG 0, becomes RIGHT 1!)
            $q2['question_id'] => 1, // Chose "Shannon entropy" (initially WRONG 0, becomes RIGHT 1 under accept_multiple!)
            $q3['question_id'] => 3, // Chose "3.00" (initially WRONG 0 -> invalidated credit 1!)
            $q4['question_id'] => 0, // Right 1
            $q5['question_id'] => 0, // Right 1 (flagged as revisit marker!)
            $q6['question_id'] => 0, // Right 1
        ],
        [$q5['question_id'] => true],
        true,
        $suffix
    );
    // Give Student A an additional completed attempt #2 to test multi-attempt regrading!
    $attA2 = sq9_take_additional_attempt(
        $resA['quiz_id'],
        $studA,
        $resA['mappings'],
        [
            $q1['question_id'] => 2, // Chose "0.0" too -> BOTH attempts A1 and A2 must increase!
            $q2['question_id'] => 0,
            $q3['question_id'] => 0,
            $q4['question_id'] => 0,
            $q5['question_id'] => 0,
            $q6['question_id'] => 0,
        ],
        [],
        true,
        2
    );

    // Student B: DIFFERENT slot order [Q6, Q5, Q4, Q3, Q2, Q1] to prove slot-independent consolidation!
    $resB = sq9_create_and_take_quiz(
        $cid, $folder_cmid, $doc_id, $doc_ver, $studB,
        [$q6, $q5, $q4, $q3, $q2, $q1],
        [
            $q1['question_id'] => 0,    // Chose "1.0" (initially graded RIGHT 1 -> MUST drop 1->0 cleanly!)
            $q2['question_id'] => null, // UNANSWERED (must stay unanswered & excluded even if challenged/regraded!)
            $q3['question_id'] => 0,    // Wrong 0
            $q4['question_id'] => 0,    // Right 1 (non-challenger)
            $q5['question_id'] => 0,    // Right 1
            $q6['question_id'] => 0,    // Right 1
        ],
        [],
        true,
        $suffix
    );

    // Student C: ACTIVE IN-PROGRESS Attempt (must defer regrading until finished!)
    $resC = sq9_create_and_take_quiz(
        $cid, $folder_cmid, $doc_id, $doc_ver, $studC,
        [$q1, $q2, $q3, $q4, $q5, $q6],
        [
            $q1['question_id'] => 2, // Chose "0.0" mid-attempt
        ],
        [],
        false, // inprogress!
        $suffix
    );

    // Student D: UNATTEMPTED 0-attempt quiz (receives corrected QV2 / replacement / quarantine slot cleanup!)
    $resD = sq9_create_and_take_quiz(
        $cid, $folder_cmid, $doc_id, $doc_ver, $studD,
        [$q1, $q2, $q3, $q4, $q5, $q6],
        ['__UNATTEMPTED__'],
        [],
        false,
        $suffix
    );

    // Extract responses via Step 8 engine for completed attempts A1, A2, B1
    response_service::extract_attempt($resA['attempt_id'], ['expected_course_id' => $cid]);
    response_service::extract_attempt($attA2['attempt_id'], ['expected_course_id' => $cid]);
    response_service::extract_attempt($resB['attempt_id'], ['expected_course_id' => $cid]);

    // Step 9I.1: Ordinary native revisit flags NEVER block mastery evidence or create reviews automatically!
    $respA_q5 = $DB->get_record('studyquestai_responses', ['questionattemptid' => $resA['qatt_by_qid'][$q5['question_id']]], '*', MUST_EXIST);
    sq9_assert((int)$respA_q5->flagged === 1
        && $respA_q5->evidence_status === 'eligible'
        && $respA_q5->evidence_exclusion_reason === null,
        'Step 9I.1: Flagged-only Q5 must remain eligible for mastery evidence without blocking');
    sq9_assert(!$DB->record_exists('studyquestai_qreviews', ['courseid' => $cid, 'qversionid' => $q5['qversion_id']]),
        'Step 9I.1: Ordinary flag must NOT create a defect review');
    echo "[PASS] 2. Multi-student assessments, archived PDF, shuffled slots, active attempt, & Step 8/9I.1 flag decoupling verified\n";

    // -----------------------------------------------------------------------
    // Group 3: Student HTTP UI + API Auth + Flag Triage + Consolidation
    // -----------------------------------------------------------------------
    $wwwroot = rtrim($CFG->wwwroot, '/');
    $cookiesA = sq9_web_login($wwwroot, $studA->username, $pw);
    $cookiesC = sq9_web_login($wwwroot, $studC->username, $pw);
    $cookiesT = sq9_web_login($wwwroot, $teachT->username, $pw);

    // 3A. Student A opens Moodle native review.php & challenge UI pages via real HTTP!
    $rev_html = sq9_http_request("{$wwwroot}/mod/quiz/review.php?attempt={$resA['attempt_id']}", $cookiesA);
    sq9_assert($rev_html['code'] === 200, "review.php must return 200, got {$rev_html['code']}");
    sq9_assert(strpos($rev_html['raw'], 'You are not allowed to review this quiz') === false, 'review.php must allow post-submission review');
    sq9_assert(strpos($rev_html['raw'], 'sqai-open-challenge') !== false
        && strpos($rev_html['raw'], 'sqai-review-challenge-bar') !== false
        && strpos($rev_html['raw'], 'challenge_api.php') !== false,
        'review.php must inject Step 9B challenge buttons and flag triage UI');

    $ch_page = sq9_http_request("{$wwwroot}/local/studyquestai/challenge_question.php?attemptid={$resA['attempt_id']}&slot=" . $resA['slot_by_qid'][$q1['question_id']], $cookiesA);
    sq9_assert($ch_page['code'] === 200 && strpos($ch_page['raw'], 'Challenge Question') !== false, 'challenge_question.php HTTP 200 check failed');

    $myrev_page = sq9_http_request("{$wwwroot}/local/studyquestai/my_reviews.php?courseid={$cid}", $cookiesA);
    sq9_assert($myrev_page['code'] === 200 && strpos($myrev_page['raw'], 'My Question Reviews') !== false, 'my_reviews.php HTTP 200 check failed');

    // 3B. Unauthenticated request blocked 401; Cross-student & active-attempt blocked 403/400; Student blocked from teacher dashboard
    $unauth_api = sq9_http_request("{$wwwroot}/local/studyquestai/challenge_api.php?action=attempt_context&attempt_id={$resA['attempt_id']}&course_id={$cid}");
    sq9_assert($unauth_api['code'] === 401, "Unauthenticated challenge_api must return 401, got {$unauth_api['code']}");

    $sessA = sq9_extract_sesskey($rev_html['raw']);
    sq9_assert($sessA !== '', 'Could not extract Student A sesskey');
    $cross_stud = sq9_http_request("{$wwwroot}/local/studyquestai/challenge_api.php", $cookiesA, json_encode([
        'action' => 'submit_challenge', 'sesskey' => $sessA, 'course_id' => $cid,
        'quiz_attempt_id' => $resB['attempt_id'], 'slot' => $resB['slot_by_qid'][$q1['question_id']],
        'reason' => 'incorrect_answer_key', 'explanation' => 'Trying to challenge peer attempt',
    ]), 'POST');
    sq9_assert($cross_stud['code'] === 403, "Cross-student challenge must return 403, got {$cross_stud['code']}");

    $sessC = sq9_extract_sesskey(sq9_http_request("{$wwwroot}/local/studyquestai/my_reviews.php?courseid={$cid}", $cookiesC)['raw']);
    $active_ch = sq9_http_request("{$wwwroot}/local/studyquestai/challenge_api.php", $cookiesC, json_encode([
        'action' => 'submit_challenge', 'sesskey' => $sessC, 'course_id' => $cid,
        'quiz_attempt_id' => $resC['attempt_id'], 'slot' => $resC['slot_by_qid'][$q1['question_id']],
        'reason' => 'incorrect_answer_key', 'explanation' => 'Active attempt challenge blocked',
    ]), 'POST');
    sq9_assert(in_array($active_ch['code'], [400, 403], true), "Active attempt challenge must be rejected (got {$active_ch['code']})");

    $stud_teacher_ui = sq9_http_request("{$wwwroot}/local/studyquestai/question_reviews.php?courseid={$cid}", $cookiesA);
    sq9_assert(strpos($stud_teacher_ui['raw'], 'Consolidated Question Reviews') === false, 'Student must NOT access Teacher dashboard');

    // 3C. Flag dismissal: Student A dismisses revisit flag on Q5 via HTTP API (preserves native flag, frees evidence!)
    $dism = sq9_http_request("{$wwwroot}/local/studyquestai/challenge_api.php", $cookiesA, json_encode([
        'action' => 'dismiss_flag', 'sesskey' => $sessA, 'course_id' => $cid,
        'quiz_attempt_id' => $resA['attempt_id'], 'slot' => $resA['slot_by_qid'][$q5['question_id']],
    ]), 'POST');
    sq9_assert($dism['code'] === 200 && $dism['json']['flagged_preserved'] === true && $dism['json']['new_evidence_status'] === 'eligible',
        'Flag dismiss must preserve native flag and release evidence to eligible');
    sq9_assert(!$DB->record_exists('studyquestai_qreviews', ['courseid' => $cid, 'qversionid' => $q5['qversion_id']]),
        'Ordinary revisit flag dismissal must NOT create a defect review');

    // 3D. Formal challenges by Student A on Q1, Q2, Q3, Q4, Q6 (including unflagged challenges!)
    $post_ch = static function (array $cookies, string $sesskey, int $course_id, int $att_id, int $slot, string $reason, string $expl) use ($wwwroot) {
        return sq9_http_request("{$wwwroot}/local/studyquestai/challenge_api.php", $cookies, json_encode([
            'action' => 'submit_challenge', 'sesskey' => $sesskey, 'course_id' => $course_id,
            'quiz_attempt_id' => $att_id, 'slot' => $slot, 'reason' => $reason, 'explanation' => $expl,
        ]), 'POST');
    };
    $chA1 = $post_ch($cookiesA, $sessA, $cid, $resA['attempt_id'], $resA['slot_by_qid'][$q1['question_id']], 'incorrect_answer_key', 'PDF page 1 proves Gini impurity of pure node is 0.0, not 1.0.');
    sq9_assert($chA1['code'] === 200, 'Student A Q1 challenge failed: ' . $chA1['raw']);
    $qr_q1 = (int)$chA1['json']['qreview_id'];

    // Duplicate challenge on same (userid, questionattemptid) must fail 409!
    $dupA1 = $post_ch($cookiesA, $sessA, $cid, $resA['attempt_id'], $resA['slot_by_qid'][$q1['question_id']], 'other', 'Duplicate try');
    sq9_assert($dupA1['code'] === 409, "Duplicate challenge must return 409, got {$dupA1['code']}");

    $chA2 = $post_ch($cookiesA, $sessA, $cid, $resA['attempt_id'], $resA['slot_by_qid'][$q2['question_id']], 'multiple_correct_options', 'Both Gini and Shannon entropy equal 0.0.');
    $qr_q2 = (int)$chA2['json']['qreview_id'];
    $chA3 = $post_ch($cookiesA, $sessA, $cid, $resA['attempt_id'], $resA['slot_by_qid'][$q3['question_id']], 'missing_info_or_diagram', 'Diagram 4.2 is missing.');
    $qr_q3 = (int)$chA3['json']['qreview_id'];
    $chA4 = $post_ch($cookiesA, $sessA, $cid, $resA['attempt_id'], $resA['slot_by_qid'][$q4['question_id']], 'incorrect_explanation', 'Explanation talks about PCA instead of Random Forests.');
    $qr_q4 = (int)$chA4['json']['qreview_id'];
    $chA6 = $post_ch($cookiesA, $sessA, $cid, $resA['attempt_id'], $resA['slot_by_qid'][$q6['question_id']], 'not_supported_by_pdf', 'Quarantine test for Doc 1 only.');
    $qr_q6 = (int)$chA6['json']['qreview_id'];

    // Student B challenges Q1 (different slot!) and Q2 (unanswered!)
    $cookiesB = sq9_web_login($wwwroot, $studB->username, $pw);
    $sessB = sq9_extract_sesskey(sq9_http_request("{$wwwroot}/local/studyquestai/my_reviews.php?courseid={$cid}", $cookiesB)['raw']);
    $chB1 = $post_ch($cookiesB, $sessB, $cid, $resB['attempt_id'], $resB['slot_by_qid'][$q1['question_id']], 'incorrect_answer_key', 'Student B confirming Q1 key issue on different slot.');
    $chB2 = $post_ch($cookiesB, $sessB, $cid, $resB['attempt_id'], $resB['slot_by_qid'][$q2['question_id']], 'ambiguous_question', 'Skipped Q2 because multiple answers look true.');
    sq9_assert((int)$chB1['json']['qreview_id'] === $qr_q1, 'Student B Q1 challenge MUST consolidate into Student A Q1 qreview_id even across different slots!');
    sq9_assert((int)$chB1['json']['distinct_student_count'] === 2 && (int)$chB1['json']['challenge_count'] === 2, 'Q1 consolidation counts must equal 2');
    sq9_assert($chB2['json']['was_unanswered'] === true && (int)$chB2['json']['qreview_id'] === $qr_q2, 'Unanswered Q2 challenge must record was_unanswered=true and consolidate');

    // Verify peer holds: Student A's Attempt #2 response on Q1 (NOT challenged itself!) moved to `pending_review` (`challenge_pending_review`)!
    $respA2_q1 = $DB->get_record('studyquestai_responses', ['questionattemptid' => $attA2['qatt_by_qid'][$q1['question_id']]], '*', MUST_EXIST);
    sq9_assert($respA2_q1->evidence_status === 'pending_review' && $respA2_q1->evidence_exclusion_reason === 'challenge_pending_review',
        'Peer non-challenger response on challenged Q1 must move to pending_review');

    // Privacy check: My Reviews for Student A does NOT leak Student B's explanation
    $myA = sq9_http_request("{$wwwroot}/local/studyquestai/challenge_api.php?action=my_reviews&course_id={$cid}", $cookiesA);
    sq9_assert(strpos($myA['raw'], 'Student B confirming') === false, 'Student My Reviews must NEVER expose peer challenge text');
    echo "[PASS] 3. Student HTTP review/challenge UI, auth/409/403 guards, flag triage, peer holds & qversion consolidation verified\n";

    // -----------------------------------------------------------------------
    // Group 4: Live FastAPI Step 9D Source-Grounded Investigation + Teacher HTTP Workbench
    // -----------------------------------------------------------------------
    // Run LIVE FastAPI/LLM reevaluation synchronously on Q1 against real archived PDF!
    $ai_res_q1 = question_correction_service::dispatch_ai_investigation($cid, $qr_q1, true, (int)$teachT->id);
    $rv_q1_diag = $DB->get_record('studyquestai_qreviews', ['id' => $qr_q1]);
    sq9_assert(($ai_res_q1['status'] ?? '') === 'ok' && $ai_res_q1['review_status'] === 'awaiting_teacher_approval',
        'Live FastAPI Q1 audit must reach awaiting_teacher_approval cleanly: ' . json_encode($ai_res_q1)
        . ' ai_error=' . ($rv_q1_diag->ai_error ?? 'none'));
    $rv_q1_after_ai = $DB->get_record('studyquestai_qreviews', ['id' => $qr_q1], '*', MUST_EXIST);
    sq9_assert(in_array($rv_q1_after_ai->ai_verdict, ['defective', 'valid', 'uncertain'], true), 'Valid AI verdict required');
    sq9_assert($rv_q1_after_ai->ai_provider !== 'deterministic_guard',
        'Live LLM investigation must retrieve archived PDF cleanly, got: ' . ($rv_q1_after_ai->ai_justification ?? ''));
    sq9_assert(!empty($rv_q1_after_ai->ai_justification) && !empty($rv_q1_after_ai->ai_provider),
        'Live LLM provider & justification must be recorded');
    // Crucial safety invariant: quiz grades MUST remain UNCHANGED until teacher approves!
    $attA_before = (float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => $resA['attempt_id']]);
    sq9_assert(abs($attA_before - 3.0) < 0.001, "AI investigation must NEVER auto-modify quiz grades (expected 3.0, got {$attA_before})");

    // Verify Teacher HTTP Dashboard, Analytics Banner & Detailed 10-Section Page!
    $t_dash = sq9_http_request("{$wwwroot}/local/studyquestai/question_reviews.php?courseid={$cid}", $cookiesT);
    sq9_assert($t_dash['code'] === 200 && strpos($t_dash['raw'], "Q#{$q1['question_id']}") !== false, 'Teacher dashboard HTML must render consolidated queue');
    $t_det = sq9_http_request("{$wwwroot}/local/studyquestai/question_reviews.php?courseid={$cid}&qreviewid={$qr_q1}", $cookiesT);
    sq9_assert($t_det['code'] === 200 && strpos($t_det['raw'], '7. Affected Students, Quizzes &amp; Historical Regrade Impact Preview') !== false,
        'Teacher detailed 10-section review page must render impact preview');
    $t_ana = sq9_http_request("{$wwwroot}/local/studyquestai/analytics.php?courseid={$cid}", $cookiesT);
    sq9_assert($t_ana['code'] === 200 && strpos($t_ana['raw'], 'Open Question Reviews Workbench') !== false,
        'Analytics page must surface Question Reviews workbench button');
    echo "[PASS] 4. Live FastAPI/LLM archived-PDF investigation (provider={$rv_q1_after_ai->ai_provider}, verdict={$rv_q1_after_ai->ai_verdict}) & Teacher HTTP UI verified\n";

    // -----------------------------------------------------------------------
    // Group 5: Impact Preview, Rollback Atomicity, Scenarios 1–6 & Regrading
    // -----------------------------------------------------------------------
    // 5A. Impact Preview for Q1 (key=2): Student A A1 (+1) + Student A A2 (+1) = 2 increases; Student B (-1) = 1 decrease; Student C active_deferred=1; Student D unattempted=1!
    $preview_q1 = regrading_service::compute_impact_preview($cid, $qr_q1, [
        'question' => $q1['question'] ?? null, 'correct' => 2,
    ]);
    $sim_key = $preview_q1['policy_simulations'][regrading_service::POLICY_REGRADE_CORRECTED_KEY];
    sq9_assert($sim_key['compatible'] === true && (int)$sim_key['score_increases_count'] === 2 && (int)$sim_key['score_decreases_count'] === 1
        && (int)$preview_q1['active_attempts_count'] === 1 && (int)$preview_q1['unattempted_quizzes_count'] === 1,
        'Impact preview counts mismatch: ' . json_encode($preview_q1));

    // Material stem change must mark regrade_corrected_key incompatible!
    $preview_incompat = regrading_service::compute_impact_preview($cid, $qr_q1, [
        'question' => 'Completely rewritten stem wording?', 'options' => ['A', 'B', 'C', 'D'], 'correct' => 2,
    ]);
    sq9_assert($preview_incompat['policy_simulations'][regrading_service::POLICY_REGRADE_CORRECTED_KEY]['compatible'] === false,
        'Material wording edit must block regrade_corrected_key');

    // 5B. Atomic Transaction Rollback check!
    $rollback_caught = false;
    try {
        question_correction_service::apply_teacher_decision($cid, $qr_q1, question_correction_service::DECISION_APPROVE_KEY_FIX, (int)$teachT->id, [
            'rationale'                     => 'Testing atomic rollback safety.',
            'edited_question'               => ['correct' => 2, 'explanation' => 'Corrected per PDF p.1: Gini=0.0'],
            'test_force_rollback_exception' => true,
        ]);
    } catch (Throwable $rb_ex) {
        $rollback_caught = true;
    }
    sq9_assert($rollback_caught, 'Rollback test exception must bubble cleanly');
    sq9_assert(abs((float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => $resA['attempt_id']]) - 3.0) < 0.001,
        'Rollback MUST revert quiz_attempts sumgrades cleanly');
    sq9_assert($DB->count_records('studyquestai_regrade_items', ['qreviewid' => $qr_q1]) === 0,
        'Rollback MUST revert regrade_items cleanly');
    sq9_assert($DB->count_records('studyquestai_qversions', ['questionid' => $q1['question_id']]) === 1,
        'Rollback MUST revert StudyQuest QV2 creation cleanly');

    // 5C. Scenario 2: Execute approve_key_correction cleanly on Q1 (`0` -> `2`)!
    $dec_q1 = question_correction_service::apply_teacher_decision(
        $cid, $qr_q1, question_correction_service::DECISION_APPROVE_KEY_FIX, (int)$teachT->id, [
            'rationale'       => 'Archived PDF page 1 proves Gini impurity of p=1.0 node is 0.0.',
            'edited_question' => ['correct' => 2, 'explanation' => 'For p=1.0, Gini = 1 - 1^2 = 0.0.'],
        ]
    );
    sq9_assert($dec_q1['review_status'] === 'corrected' && (int)$dec_q1['corrected_qversionid'] > (int)$q1['qversion_id'],
        'Scenario 2 must create corrected QV2');
    // Verify SAME QBE in Moodle & unattempted quiz D updated to QV2
    $q1_qv2_map = $DB->get_record('studyquestai_moodle_qmap', ['qversionid' => $dec_q1['corrected_qversionid']], '*', MUST_EXIST);
    $q1_qv1_map = $DB->get_record('studyquestai_moodle_qmap', ['qversionid' => $q1['qversion_id']], '*', MUST_EXIST);
    sq9_assert((int)$q1_qv2_map->moodle_qbankentryid === (int)$q1_qv1_map->moodle_qbankentryid && (int)$q1_qv2_map->moodle_version === 2,
        'Corrected Q1 key must produce Moodle version 2 under SAME questionbankentryid');
    $d_aq_q1 = $DB->get_record('studyquestai_assessment_questions', ['assessmentid' => $resD['assessment_id'], 'questionid' => $q1['question_id']], '*', MUST_EXIST);
    sq9_assert((int)$d_aq_q1->qversionid === (int)$dec_q1['corrected_qversionid'], 'Unattempted quiz D must point to QV2');

    // Verify Student A attempts 1 & 2 increased (+1 each!), Student B dropped (4 -> 3!), gradebook updated!
    sq9_assert(abs((float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => $resA['attempt_id']]) - 4.0) < 0.001, 'Student A Att 1 must increase 3->4');
    sq9_assert(abs((float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => $attA2['attempt_id']]) - 5.0) < 0.001, 'Student A Att 2 must increase 4->5');
    sq9_assert(abs((float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => $resB['attempt_id']]) - 3.0) < 0.001, 'Student B must decrease 4->3');
    sq9_assert(abs((float)$DB->get_field('quiz_grades', 'grade', ['quiz' => $resB['quiz_id'], 'userid' => $studB->id]) - 3.0) < 0.001, 'Student B quiz_grades must update to 3.0');
    $rA_q1 = $DB->get_record('studyquestai_responses', ['questionattemptid' => $resA['qatt_by_qid'][$q1['question_id']]], '*', MUST_EXIST);
    sq9_assert((int)$rA_q1->original_qversionid === (int)$q1['qversion_id'] && (float)$rA_q1->original_fraction === 0.0
        && (float)$rA_q1->fraction === 1.0 && $rA_q1->evidence_status === 'eligible' && $rA_q1->resolution_status === 'corrected_regraded',
        'Response A Q1 must retain original snapshot while updating current marks & eligible evidence');

    // Verify Student C active attempt deferred (`deferred_active_attempt`), then finish Student C -> auto-reconciles!
    $def_item_C = $DB->get_record('studyquestai_regrade_items', ['qreviewid' => $qr_q1, 'questionattemptid' => $resC['qatt_by_qid'][$q1['question_id']]], '*', MUST_EXIST);
    sq9_assert($def_item_C->status === 'deferred_active_attempt', 'Active Student C attempt must stay deferred');

    \core\session\manager::set_user($studC);
    $attC_obj = \mod_quiz\quiz_attempt::create($resC['attempt_id']);
    $attC_obj->process_finish(time(), false);
    \core\session\manager::set_user($admin);
    $def_item_C_after = $DB->get_record('studyquestai_regrade_items', ['id' => $def_item_C->id], '*', MUST_EXIST);
    sq9_assert($def_item_C_after->status === 'applied' && (float)$def_item_C_after->new_fraction === 1.0,
        'Submitting deferred active attempt must automatically reconcile deferred regrade!');

    // Idempotency re-run check:
    $idem = regrading_service::apply_historical_resolution($cid, $qr_q1, regrading_service::POLICY_REGRADE_CORRECTED_KEY, (int)$teachT->id, [
        'target_qversion_id' => $dec_q1['corrected_qversionid'],
    ]);
    sq9_assert((int)$idem['summary']['regraded_count'] === 0 && (int)$idem['summary']['already_applied'] >= 4,
        'Re-running historical resolution must be strictly idempotent');

    // 5D. Scenario 3: Multi-answer ambiguity (`accept_multiple_answers` = [0, 1]) + QV2 rewrite on Q2
    $dec_q2 = question_correction_service::apply_teacher_decision(
        $cid, $qr_q2, question_correction_service::DECISION_APPROVE_CORRECTED, (int)$teachT->id, [
            'rationale'               => 'Both Gini & Entropy equal 0.0; clarifying future version while granting credit to both options.',
            'resolution_policy'       => regrading_service::POLICY_ACCEPT_MULTIPLE,
            'accepted_answer_indices' => [0, 1],
            'edited_question'         => [
                'question'    => 'Which entropy formula evaluates to 0.0 for a pure leaf node?',
                'options'     => ['Shannon entropy', 'Squared sum > 1', 'Precision', 'Recall'],
                'correct'     => 0,
                'explanation' => 'Shannon entropy (-sum p log p) equals 0.0 when p=1.0.',
            ],
        ]
    );
    // Student A had answered Q2 option 1 (Shannon entropy) -> becomes 1.0 (A1 sumgrades 4 -> 5!); Student B left Q2 UNANSWERED -> stays 0 / excluded!
    sq9_assert(abs((float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => $resA['attempt_id']]) - 5.0) < 0.001,
        'Multi-answer resolution must grant full credit to Student A (sumgrades 4->5)');
    $rB_q2 = $DB->get_record('studyquestai_responses', ['questionattemptid' => $resB['qatt_by_qid'][$q2['question_id']]], '*', MUST_EXIST);
    sq9_assert($rB_q2->response_outcome === 'unanswered' && $rB_q2->evidence_status === 'excluded',
        'Unanswered Student B Q2 must remain unanswered & excluded');
    // Historical Q2 question text on Attempt A1 must NOT be substituted with rewritten QV2!
    $orig_qatt_q2 = $DB->get_field('question_attempts', 'questionid', ['id' => $resA['qatt_by_qid'][$q2['question_id']]]);
    $q2_qv1_mqid = $DB->get_field('studyquestai_moodle_qmap', 'moodle_questionid', ['qversionid' => $q2['qversion_id']]);
    sq9_assert((int)$orig_qatt_q2 === (int)$q2_qv1_mqid, 'Rewritten wording must NEVER replace historical attempt stem');

    // 5E. Scenario 4: Brand-new Replacement Question + Quarantine Q3 + Grant Credit (`invalidate_grant_credit`)
    $dec_q3 = question_correction_service::apply_teacher_decision(
        $cid, $qr_q3, question_correction_service::DECISION_APPROVE_REPLACEMENT, (int)$teachT->id, [
            'rationale'         => 'Diagram missing; replacing Q3 with grounded bagging question and compensating past attempts.',
            'resolution_policy' => regrading_service::POLICY_INVALIDATE_GRANT_CREDIT,
            'edited_question'   => [
                'question'    => 'How does Random Forest create training sets for each independent tree?',
                'options'     => ['Bootstrap sampling from original data', 'Fitting residuals step-by-step', 'Eigen-decomposition', 'Gradient ascent'],
                'correct'     => 0,
                'explanation' => 'Random Forests train independent trees on bootstrap samples.',
                'topic'       => 'Decision Trees',
                'subtopic'    => 'Random Forests',
            ],
        ]
    );
    sq9_assert((int)$dec_q3['replacement_questionid'] > 0 && (int)$dec_q3['replacement_questionid'] !== (int)$q3['question_id'],
        'Replacement must create distinct persistent questionid');
    sq9_assert($DB->get_field('studyquestai_questions', 'status', ['id' => $q3['question_id']]) === 'quarantined',
        'Replaced Q3 must be quarantined');
    // Student A A1 gets Q3 invalidated credit (5 -> 6!), Student B gets Q3 invalidated credit (3 -> 4!), BOTH with `evidence_status = excluded`!
    sq9_assert(abs((float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => $resA['attempt_id']]) - 6.0) < 0.001, 'Q3 grant credit must raise A1 5->6');
    $rA_q3 = $DB->get_record('studyquestai_responses', ['questionattemptid' => $resA['qatt_by_qid'][$q3['question_id']]], '*', MUST_EXIST);
    sq9_assert($rA_q3->evidence_status === 'excluded' && $rA_q3->evidence_exclusion_reason === 'question_invalidated',
        'Invalidated granted-credit Q3 must stay evidence_status=excluded');
    // Unattempted D now holds replacement question!
    $d_aq_repl = $DB->get_record('studyquestai_assessment_questions', ['assessmentid' => $resD['assessment_id'], 'questionid' => $dec_q3['replacement_questionid']], '*', IGNORE_MISSING);
    sq9_assert(!empty($d_aq_repl), 'Unattempted quiz D must swap onto replacement question');

    // 5F. Scenario 6: Metadata / Explanation fix on Q4 without changing grades
    $dec_q4 = question_correction_service::apply_teacher_decision(
        $cid, $qr_q4, question_correction_service::DECISION_APPROVE_METADATA, (int)$teachT->id, [
            'rationale'       => 'Fix topic & explanation without changing key or grades.',
            'edited_question' => [
                'explanation' => 'Random Forests use bootstrap sampling to train independent trees (PDF p.2).',
                'topic'       => 'Ensemble Methods',
                'subtopic'    => 'Random Forests',
            ],
        ]
    );
    sq9_assert($dec_q4['review_status'] === 'corrected' && $dec_q4['resolution_policy'] === 'metadata_only_sync',
        'Q4 metadata update must complete without changing grades');
    $rB_q4 = $DB->get_record('studyquestai_responses', ['questionattemptid' => $resB['qatt_by_qid'][$q4['question_id']]], '*', MUST_EXIST);
    sq9_assert($rB_q4->resolution_status === 'metadata_only_sync' && $rB_q4->evidence_status === 'eligible',
        'Metadata sync must keep response eligible');

    // 5G. Scenario 5: Per-document quarantine on Q6 (Doc 1 quarantined, Doc 2 & global bank active!)
    $dec_q6 = question_correction_service::apply_teacher_decision(
        $cid, $qr_q6, question_correction_service::DECISION_QUARANTINE_DOCUMENT, (int)$teachT->id, [
            'rationale'         => 'Duplicate overlap within Doc 1 only; valid in Doc 2.',
            'resolution_policy' => regrading_service::POLICY_PRESERVE_EXCLUDE,
        ]
    );
    sq9_assert($dec_q6['review_status'] === 'invalidated', 'Per-doc quarantine must invalidate Doc 1 review');
    sq9_assert($DB->get_field('studyquestai_questions', 'status', ['id' => $q6['question_id']]) === 'active',
        'Global bank status of Q6 must stay active');
    sq9_assert($DB->get_field('studyquestai_doc_questions', 'assoc_status', ['documentid' => $doc_id, 'questionid' => $q6['question_id']]) === 'quarantined',
        'Doc 1 association for Q6 must be quarantined');
    sq9_assert($DB->get_field('studyquestai_doc_questions', 'assoc_status', ['documentid' => $doc2_id, 'questionid' => $q6['question_id']]) === 'active',
        'Doc 2 association for Q6 MUST remain active!');

    // 5H. Mandatory rationale enforcement + Scenario 1 + Round 2 Reopen check
    $missing_rat = false;
    try {
        question_correction_service::apply_teacher_decision($cid, $qr_q4, question_correction_service::DECISION_REJECT_PROPOSAL, (int)$teachT->id, ['rationale' => '']);
    } catch (Throwable $ex) {
        $missing_rat = true;
    }
    sq9_assert($missing_rat, 'Rejecting/quarantining without rationale must be rejected cleanly');

    // Challenge Q5 (was valid), resolve via confirm_valid (Round 1), then reopen via Student B Round 2!
    $chA5 = $post_ch($cookiesA, $sessA, $cid, $resA['attempt_id'], $resA['slot_by_qid'][$q5['question_id']], 'other', 'Double check residuals phrasing');
    $qr_q5_r1 = (int)$chA5['json']['qreview_id'];
    question_correction_service::apply_teacher_decision($cid, $qr_q5_r1, question_correction_service::DECISION_CONFIRM_VALID, (int)$teachT->id, [
        'rationale' => 'Confirmed accurate per page 2.',
    ]);
    $chB5 = $post_ch($cookiesB, $sessB, $cid, $resB['attempt_id'], $resB['slot_by_qid'][$q5['question_id']], 'ambiguous_question', 'Reopening Q5 with new objection');
    sq9_assert($chB5['json']['reopened'] === true && (int)$chB5['json']['review_round'] === 2 && (int)$chB5['json']['qreview_id'] !== $qr_q5_r1,
        'New challenge after resolution must open Review Round 2 preserving Round 1!');

    // Step 8 backfill keeps Q5 held while Round 2 is open:
    response_service::backfill_course_responses($cid, ['reprocess' => true]);
    sq9_assert($DB->get_field('studyquestai_responses', 'evidence_status', ['questionattemptid' => $resA['qatt_by_qid'][$q5['question_id']]]) === 'pending_review',
        'After Round 2 reopen on Q5, Step 8 backfill keeps Q5 held pending Round 2!');

    // Resolve Round 2 via `retire_question` + `neutralize_drop_item` (verifies retire + maxmark=0 + sumgrades drop!):
    $qr_q5_r2 = (int)$chB5['json']['qreview_id'];
    $dec_q5_r2 = question_correction_service::apply_teacher_decision(
        $cid, $qr_q5_r2, question_correction_service::DECISION_RETIRE_QUESTION, (int)$teachT->id, [
            'rationale'         => 'Retiring Q5 in Round 2 and neutralizing item weight fairly.',
            'resolution_policy' => regrading_service::POLICY_NEUTRALIZE_DROP_ITEM,
        ]
    );
    sq9_assert($dec_q5_r2['review_status'] === 'invalidated' && $DB->get_field('studyquestai_questions', 'status', ['id' => $q5['question_id']]) === 'retired',
        'Round 2 retire_question must set status=retired');
    sq9_assert(abs((float)$DB->get_field('quiz', 'sumgrades', ['id' => $resA['quiz_id']]) - 5.0) < 0.001,
        'neutralize_drop_item must drop quiz.sumgrades from 6.0 to 5.0 fairly');
    sq9_assert(abs((float)$DB->get_field('quiz_grades', 'grade', ['quiz' => $resA['quiz_id'], 'userid' => $studA->id]) - 6.0) < 0.001,
        'Student A getting 5/5 remaining items must keep 100% (grade=6.0 on 6-pt quiz)!');

    // 5I. Step 8 cron / full backfill replay MUST NEVER overwrite approved Step 9 statuses!
    response_service::backfill_course_responses($cid, ['reprocess' => true]);
    sq9_assert($DB->get_field('studyquestai_responses', 'evidence_status', ['questionattemptid' => $resA['qatt_by_qid'][$q1['question_id']]]) === 'eligible',
        'Step 8 backfill must keep corrected Q1 eligible');
    sq9_assert($DB->get_field('studyquestai_responses', 'evidence_status', ['questionattemptid' => $resA['qatt_by_qid'][$q3['question_id']]]) === 'excluded',
        'Step 8 backfill must keep invalidated Q3 excluded');
    sq9_assert($DB->get_field('studyquestai_responses', 'evidence_status', ['questionattemptid' => $resA['qatt_by_qid'][$q5['question_id']]]) === 'excluded',
        'After Round 2 retire/neutralize on Q5, Step 8 backfill must keep Q5 excluded!');

    echo "[PASS] 5. Scenarios 1–6, all 7 policies, multi-attempt & active deferral, rollback atomicity, idempotency, doc isolation, Round-2 reopen & Step 8 preservation verified\n";

    // -----------------------------------------------------------------------
    // Group 6: Non-Destructive Live Course 2 Verification
    // -----------------------------------------------------------------------
    // All 7 historically flagged Course 2 question attempts must retain flagged = 1;
    // since 282/284/285 were dismissed as ordinary flags and 293/297/299/300 were formally challenged,
    // unconfirmed flag discovery must exclude triaged/challenged rows cleanly.
    $c2_flagged_rows = $DB->get_records_sql(
        "SELECT questionattemptid, flagged, challenge_status, evidence_status
           FROM {studyquestai_responses}
          WHERE courseid = 2 AND flagged = 1"
    );
    $c2_flagged_qatts = array_map(static fn($x) => (int)$x->questionattemptid, array_values($c2_flagged_rows));
    foreach ([293, 297, 299, 300, 282, 284, 285] as $exp_qatt) {
        sq9_assert(in_array($exp_qatt, $c2_flagged_qatts, true), "Expected Course 2 flagged qatt {$exp_qatt} to retain flagged=1");
    }
    $c2_unconfirmed = challenge_service::list_unconfirmed_flagged_reports(2);
    $c2_unconfirmed_qatts = array_map(static fn($x) => (int)$x['question_attempt_id'], $c2_unconfirmed);
    foreach ([293, 297, 299, 300, 282, 284, 285] as $triaged_qatt) {
        sq9_assert(!in_array($triaged_qatt, $c2_unconfirmed_qatts, true),
            "Already triaged/challenged Course 2 qatt {$triaged_qatt} must not reappear in unconfirmed discovery");
    }
    $rahul_ctx = challenge_service::get_attempt_review_context(39, 4, false, null);
    sq9_assert(!empty($rahul_ctx['is_studyquest']) && count($rahul_ctx['slots']) === 10,
        'Live Course 2 Rahul Attempt 39 challenge context must be readable cleanly');

    // Verify zero writes touched Course 2!
    sq9_assert($DB->count_records('studyquestai_assessments', ['courseid' => 2]) === $c2_baseline['assessments'], 'Course 2 assessments count altered!');
    sq9_assert($DB->count_records('studyquestai_responses', ['courseid' => 2]) === $c2_baseline['responses'], 'Course 2 responses count altered!');
    sq9_assert($DB->count_records('studyquestai_documents', ['courseid' => 2]) === $c2_baseline['documents'], 'Course 2 documents count altered!');
    sq9_assert($DB->count_records('studyquestai_questions', ['courseid' => 2]) === $c2_baseline['questions'], 'Course 2 questions count altered!');
    sq9_assert($DB->count_records('studyquestai_folder', ['courseid' => 2]) === $c2_baseline['folders'], 'Course 2 folders count altered!');
    sq9_assert(abs((float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => 39]) - $c2_baseline['att39_sum']) < 0.0001, 'Attempt 39 sumgrades altered!');
    sq9_assert(abs((float)$DB->get_field('quiz_attempts', 'sumgrades', ['id' => 38]) - $c2_baseline['att38_sum']) < 0.0001, 'Attempt 38 sumgrades altered!');
    echo "[PASS] 6. Live Course 2 non-destructive check passed (flagged qatts=[282,284,285,293,297,299,300], responses={$c2_baseline['responses']})\n";

    // -----------------------------------------------------------------------
    // Group 7: Step 9I Priority Queue, Auto/Manual Mode, Lease Recovery, Retry & Reconciliation
    // -----------------------------------------------------------------------
    $sessT = sq9_extract_sesskey($t_dash['raw']);
    sq9_assert($sessT !== '', 'Could not extract Teacher sesskey from question_reviews.php');

    // 7A. Save Investigation Automation Settings via Teacher HTTP API (`automatic` mode)
    $save_cfg_resp = sq9_http_request("{$wwwroot}/local/studyquestai/teacher_review_api.php", $cookiesT, json_encode([
        'action'              => 'save_investigation_settings',
        'sesskey'             => $sessT,
        'course_id'           => $cid,
        'investigation_mode'  => 'automatic',
        'max_concurrent_jobs' => 3,
        'auto_retry_enabled'  => true,
        'max_retry_attempts'  => 3,
        'daily_job_limit'     => 25,
    ]), 'POST');
    sq9_assert($save_cfg_resp['code'] === 200
        && ($save_cfg_resp['json']['settings']['investigation_mode'] ?? '') === 'automatic'
        && (int)($save_cfg_resp['json']['settings']['max_concurrent_jobs'] ?? 0) === 3,
        'Teacher save_investigation_settings API failed: ' . $save_cfg_resp['raw']);

    // Create a fresh temporary Folder + archived PDF + Q7/Q8 + isolated quiz for queue lifecycle testing.
    $finfo_9i = add_moduleinfo((object)[
        'course' => $cid, 'module' => $foldermod->id, 'modulename' => 'folder',
        'name' => "Step9I Notes $suffix", 'intro' => '<p>9I Notes</p>', 'introformat' => FORMAT_HTML,
        'section' => 0, 'visible' => 1, 'display' => 0,
    ], get_course($cid));
    $folder_9i_cmid = (int)$finfo_9i->coursemodule;
    $DB->insert_record('studyquestai_folder', (object)[
        'folderid' => $folder_9i_cmid, 'courseid' => $cid,
        'sectionid' => (int)$DB->get_field('course_modules', 'section', ['id' => $folder_9i_cmid]),
        'contextid' => context_module::instance($folder_9i_cmid)->id,
        'ai_enabled' => 1, 'bank_status' => 'ready', 'timecreated' => time(), 'timemodified' => time(),
    ]);
    $pdf_9i_raw = $pdf1_raw . "\n% Step 9I isolated doc {$suffix}\n";
    $pdf_9i_b64 = base64_encode($pdf_9i_raw);
    $fresh_res = question_bank_service::persist_question_batch([
        'course_id'    => $cid,
        'folder_id'    => $folder_9i_cmid,
        'filename'     => "trees_9i_{$suffix}.pdf",
        'content_hash' => hash('sha256', $pdf_9i_raw),
        'filesize'     => strlen($pdf_9i_raw),
        'pdf_base64'   => $pdf_9i_b64,
        'questions'    => [
            [
                'question'           => 'Step 9I test Q7: Which splitting criterion uses squared class probabilities?',
                'options'            => ['Gini impurity', 'Euclidean norm', 'Cosine margin', 'F1 score'],
                'correct'            => 0,
                'explanation'        => 'Gini impurity equals 1 - sum(p_i^2).',
                'topic'              => 'Decision Trees',
                'subtopic'           => 'Impurity',
                'question_type'      => 'conceptual',
                'difficulty'         => 'easy',
                'learning_objective' => 'Identify Gini impurity formula.',
                'pages'              => [1],
                'was_selected'       => 1,
                'quality_score'      => 8.0,
            ],
            [
                'question'           => 'Step 9I test Q8: Which loss is commonly used in classification trees?',
                'options'            => ['Cross-entropy', 'Mean pixel hue', 'BLEU', 'PageRank'],
                'correct'            => 0,
                'explanation'        => 'Cross-entropy / log-loss measures impurity.',
                'topic'              => 'Decision Trees',
                'subtopic'           => 'Entropy',
                'question_type'      => 'conceptual',
                'difficulty'         => 'easy',
                'learning_objective' => 'Identify classification tree criteria.',
                'pages'              => [1],
                'was_selected'       => 1,
                'quality_score'      => 8.0,
            ],
        ],
    ]);
    $doc_9i_id = (int)($fresh_res['document']['document_id'] ?? 0);
    sq9_assert($doc_9i_id > 0 && $doc_9i_id !== $doc_id, 'Fresh Step 9I PDF must persist distinct document_id');
    $DB->set_field('studyquestai_folder', 'document_id', $doc_9i_id, ['folderid' => $folder_9i_cmid]);
    $q7 = $fresh_res['questions'][0];
    $q8 = $fresh_res['questions'][1];
    // Publish dedicated quiz for Q7 & Q8 under distinct folder_9i_cmid + doc_9i_id so studB has clean questionattemptids!
    $pub_9i = assessment_service::publish_student_diagnostic_quiz([
        'user_id'         => (int)$studB->id,
        'course_id'       => $cid,
        'folder_id'       => $folder_9i_cmid,
        'document_id'     => $doc_9i_id,
        'requested_count' => 2,
        'questions'       => [$q7, $q8],
    ]);
    sq9_assert(empty($pub_9i['reused_assessment']) && (int)$pub_9i['quiz_id'] !== (int)$resB['quiz_id'],
        'Step 9I test quiz must not reuse resB quiz');
    $aq9i_rows = $DB->get_records_sql(
        "SELECT aq.questionid AS question_id, aq.qversionid AS qversion_id, aq.moodle_questionid,
                aq.quiz_slot_id, aq.slot_number, mq.moodle_answerids_json
           FROM {studyquestai_assessment_questions} aq
           JOIN {studyquestai_moodle_qmap} mq ON mq.qversionid = aq.qversionid
          WHERE aq.assessmentid = ?
       ORDER BY aq.slot_number ASC",
        [(int)$pub_9i['assessment_id']]
    );
    $maps_9i = [];
    foreach ($aq9i_rows as $r) {
        $maps_9i[] = [
            'question_id'       => (int)$r->question_id,
            'qversion_id'       => (int)$r->qversion_id,
            'moodle_questionid' => (int)$r->moodle_questionid,
            'quiz_slot_id'      => (int)$r->quiz_slot_id,
            'slot_number'       => (int)$r->slot_number,
            'moodle_answerids'  => json_decode((string)$r->moodle_answerids_json, true) ?: [],
        ];
    }
    $att9i = sq9_take_additional_attempt((int)$pub_9i['quiz_id'], $studB, $maps_9i, [
        $q7['question_id'] => 1,
        $q8['question_id'] => 2,
    ], [], true, 1);
    response_service::extract_attempt($att9i['attempt_id'], ['expected_course_id' => $cid]);

    // Automatic mode auto-enqueues Q7 on student challenge submission (without dispatching CLI worker synchronously here)!
    // Switch briefly via service submit_challenge -> verifies auto_enqueue result + queued status + zero grade changes!
    $ch9i_q7 = challenge_service::submit_challenge([
        'course_id'       => $cid,
        'user_id'         => (int)$studB->id,
        'quiz_attempt_id' => $att9i['attempt_id'],
        'slot'            => $att9i['slot_by_qid'][$q7['question_id']],
        'reason'          => 'incorrect_answer_key',
        'explanation'     => 'Automatic mode queue test for Q7.',
        'dispatch_worker' => false,
    ]);
    sq9_assert(!empty($ch9i_q7['auto_enqueue']) && ($ch9i_q7['auto_enqueue']['status'] ?? '') === 'queued'
        && ($ch9i_q7['review_status'] ?? '') === 'queued',
        'Automatic mode must auto-enqueue Q7 cleanly into studyquestai_inv_jobs: ' . json_encode($ch9i_q7));
    $qr_q7 = (int)$ch9i_q7['qreview_id'];

    // Switch back to manual mode and verify Q8 challenge stays in `submitted` without auto-enqueuing!
    investigation_queue_service::save_investigation_settings($cid, ['investigation_mode' => 'manual'], (int)$teachT->id);
    $ch9i_q8 = challenge_service::submit_challenge([
        'course_id'       => $cid,
        'user_id'         => (int)$studB->id,
        'quiz_attempt_id' => $att9i['attempt_id'],
        'slot'            => $att9i['slot_by_qid'][$q8['question_id']],
        'reason'          => 'ambiguous_question',
        'explanation'     => 'Manual mode test for Q8.',
        'dispatch_worker' => false,
    ]);
    sq9_assert($ch9i_q8['auto_enqueue'] === null && ($ch9i_q8['review_status'] ?? '') === 'submitted',
        'Manual mode must keep Q8 in submitted without auto-enqueuing: ' . json_encode($ch9i_q8));
    $qr_q8 = (int)$ch9i_q8['qreview_id'];

    // Test Teacher Bulk Enqueue (`enqueue_bulk` on Q7+Q8 with skip_worker_trigger=true, and queue_status HTTP GET)
    $q_sel = investigation_queue_service::enqueue_bulk($cid, [$qr_q7, $qr_q8], (int)$teachT->id, 'manual_selected', [
        'skip_worker_trigger' => true,
        'dispatch_worker'     => false,
    ]);
    sq9_assert((int)($q_sel['queued_count'] ?? -1) === 1 && (int)($q_sel['skipped_count'] ?? -1) === 1,
        'enqueue_bulk must queue Q8 and skip duplicate open Q7 job: ' . json_encode($q_sel));

    $q_stat_http = sq9_http_request("{$wwwroot}/local/studyquestai/teacher_review_api.php?action=queue_status&course_id={$cid}", $cookiesT);
    sq9_assert($q_stat_http['code'] === 200 && (int)($q_stat_http['json']['telemetry']['queued'] ?? 0) >= 2,
        'queue_status HTTP API must report queued jobs: ' . $q_stat_http['raw']);

    // Verify transient failure -> bounded exponential retry_scheduled -> recovery!
    $job_q8 = $DB->get_record('studyquestai_inv_jobs', ['qreviewid' => $qr_q8, 'job_status' => 'queued'], '*', MUST_EXIST);
    $job_q8->attempt_count = 1;
    $DB->update_record('studyquestai_inv_jobs', $job_q8);
    $retry_res = investigation_queue_service::handle_job_failure($job_q8, 'HTTP 429 Too Many Requests', 429, (int)$teachT->id, [
        'retry_delay_override' => 0,
    ]);
    sq9_assert(($retry_res['job_status'] ?? '') === 'retry_scheduled' && ($retry_res['review_status'] ?? '') === 'retry_scheduled',
        'Transient HTTP 429 must transition Q8 job & review to retry_scheduled');

    // Verify stale lease recovery!
    $job_q7 = $DB->get_record('studyquestai_inv_jobs', ['qreviewid' => $qr_q7, 'job_status' => 'queued'], '*', MUST_EXIST);
    $job_q7->job_status = 'running';
    $job_q7->lease_owner = 'crashed_worker:99999';
    $job_q7->lease_expires_at = time() - 600;
    $job_q7->attempt_count = 1;
    $DB->update_record('studyquestai_inv_jobs', $job_q7);
    $rec_res = investigation_queue_service::recover_stale_jobs($cid, time(), ['skip_backend_poll' => true, 'retry_delay_override' => 0]);
    sq9_assert((int)($rec_res['retry_scheduled'] ?? 0) >= 1, 'Expired running lease must be recovered to retry_scheduled: ' . json_encode($rec_res));

    // Verify Teacher Decision cancels open jobs on Q7/Q8 cleanly!
    question_correction_service::apply_teacher_decision($cid, $qr_q7, question_correction_service::DECISION_CONFIRM_VALID, (int)$teachT->id, [
        'rationale' => 'Teacher decision before queue finish cancels open Q7 job cleanly.',
    ]);
    $q7_open_left = $DB->count_records_select('studyquestai_inv_jobs', "qreviewid = ? AND job_status IN ('queued','running','retry_scheduled')", [$qr_q7]);
    sq9_assert($q7_open_left === 0, 'Applying teacher decision must cancel open investigation jobs for that review');

    // Test Historical Ordinary-Flag Evidence Reconciliation (`reconcile_ordinary_flag_evidence`) safely:
    // Simulate legacy `flagged_for_review` rows on Q8 (challenged -> must STAY pending_review) and Q7 (unchallenged/verified -> must promote -> eligible!).
    $resp_q8_id = (int)$DB->get_field('studyquestai_responses', 'id', ['questionattemptid' => $att9i['qatt_by_qid'][$q8['question_id']]]);
    $DB->set_field('studyquestai_responses', 'flagged', 1, ['id' => $resp_q8_id]);
    $DB->set_field('studyquestai_responses', 'evidence_status', 'pending_review', ['id' => $resp_q8_id]);
    $DB->set_field('studyquestai_responses', 'evidence_exclusion_reason', 'flagged_for_review', ['id' => $resp_q8_id]);

    $resp_q7_id = (int)$DB->get_field('studyquestai_responses', 'id', ['questionattemptid' => $att9i['qatt_by_qid'][$q7['question_id']]]);
    $DB->set_field('studyquestai_responses', 'flagged', 1, ['id' => $resp_q7_id]);
    $DB->set_field('studyquestai_responses', 'evidence_status', 'pending_review', ['id' => $resp_q7_id]);
    $DB->set_field('studyquestai_responses', 'evidence_exclusion_reason', 'flagged_for_review', ['id' => $resp_q7_id]);

    $rec_flag_res = response_service::reconcile_ordinary_flag_evidence($cid, false, (int)$teachT->id);
    sq9_assert($DB->get_field('studyquestai_responses', 'evidence_status', ['id' => $resp_q7_id]) === 'eligible'
        && (int)$DB->get_field('studyquestai_responses', 'flagged', ['id' => $resp_q7_id]) === 1,
        'Reconciliation must promote unchallenged/valid ordinary flag Q7 to eligible while preserving flagged=1');
    sq9_assert($DB->get_field('studyquestai_responses', 'evidence_status', ['id' => $resp_q8_id]) === 'pending_review',
        'Reconciliation must retain hold on formally challenged Q8!');

    // Verify Dashboard UI eligibility + grouped notification copy cleanly!
    $t_dash2 = sq9_http_request("{$wwwroot}/local/studyquestai/question_reviews.php?courseid={$cid}", $cookiesT);
    sq9_assert($t_dash2['code'] === 200
        && strpos($t_dash2['raw'], 'Select All Eligible Visible') !== false
        && strpos($t_dash2['raw'], 'sqai-reviews-page') !== false
        && strpos($t_dash2['raw'], 'Retry Selected Failed Investigations') !== false,
        'Refined Step 9I dashboard HTML must include scoped width class, eligible selection button, and retry controls');

    // Verify improved enqueue_bulk notification summary when mixing queued/resolved/ineligible reviews!
    $mix_res = investigation_queue_service::enqueue_bulk($cid, [$qr_q1, $qr_q7, $qr_q8], (int)$teachT->id, 'manual_selected', [
        'skip_worker_trigger' => true,
        'dispatch_worker'     => false,
    ]);
    sq9_assert((int)$mix_res['queued_count'] === 0 && (int)$mix_res['skipped_count'] === 3
        && strpos((string)($mix_res['message'] ?? ''), 'previously resolved') !== false
        && !empty($mix_res['skip_details']),
        'Mixed skipped enqueue_bulk must return explanatory notification & per-review skip_details: ' . json_encode($mix_res));

    // Verify automatic background CLI worker drains a queued investigation without clicking Dispatch Due Jobs Now!
    // Re-queue Q8 cleanly (reset from retry_scheduled to queued with real archived PDF Q8) and invoke trigger_async_worker with force_spawn_cli=true.
    $DB->set_field('studyquestai_inv_jobs', 'job_status', 'queued', ['id' => $job_q8->id]);
    $DB->set_field('studyquestai_inv_jobs', 'next_retry_at', null, ['id' => $job_q8->id]);
    $DB->set_field('studyquestai_inv_jobs', 'attempt_count', 0, ['id' => $job_q8->id]);
    $DB->set_field('studyquestai_qreviews', 'review_status', 'queued', ['id' => $qr_q8]);
    investigation_queue_service::trigger_async_worker($cid, ['force_spawn_cli' => true, 'dispatch_worker' => true]);
    $deadline_9i = time() + 45;
    $q8_final_status = '';
    while (time() < $deadline_9i) {
        $q8_final_status = (string)$DB->get_field('studyquestai_qreviews', 'review_status', ['id' => $qr_q8]);
        if ($q8_final_status === 'awaiting_teacher_approval' || $q8_final_status === 'review_failed') {
            break;
        }
        sleep(2);
    }
    sq9_assert($q8_final_status === 'awaiting_teacher_approval',
        "Background detached CLI worker must automatically complete Q8 to awaiting_teacher_approval without manual tick, got {$q8_final_status}");

    // Dry-run reconciliation on Course 2 verifies read-only safety without writing to Course 2!
    $c2_dry = response_service::reconcile_ordinary_flag_evidence(2, true, 0);
    sq9_assert(($c2_dry['status'] ?? '') === 'ok' && $c2_dry['dry_run'] === true, 'Course 2 dry-run reconciliation must succeed cleanly');
    sq9_assert($DB->count_records('studyquestai_responses', ['courseid' => 2]) === $c2_baseline['responses'], 'Dry-run reconciliation must not alter Course 2!');
    echo "[PASS] 7. Step 9I persistent queue, auto/manual modes, bulk enqueue, retry/stale recovery, & flag reconciliation verified\n";
} finally {
    \core\session\manager::set_user($admin);
    sq9_cleanup_course_data($cid);
    sq9_cleanup_course_data($other_cid);
    delete_course($course1, false);
    delete_course($course_other, false);
    foreach ($created_users as $uid) {
        $u = $DB->get_record('user', ['id' => $uid]);
        if ($u && empty($u->deleted)) {
            delete_user($u);
        }
    }
    purge_all_caches();
}

echo "ALL LIVE STEP 9B-9H VERIFICATIONS PASSED!\n";
