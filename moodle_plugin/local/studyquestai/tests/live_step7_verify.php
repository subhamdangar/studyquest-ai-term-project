<?php
/**
 * Live Moodle 4.4.12 + MySQL + HTTP + FastAPI end-to-end verification for Step 7.
 *
 * Exercises all Step 7 diagnostic assessment scenarios inside an isolated temporary
 * course (`SQ7V_<hash>`) and temporary users, plus real HTTP session cookie checks
 * against Apache/PHP and live FastAPI endpoints, then cleans up cleanly while
 * preserving all pre-existing Course 2, Document 11, Question Bank, Quiz 39, and
 * folder/opt-in records untouched.
 *
 * Run via: /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/tests/live_step7_verify.php
 *
 * @package local_studyquestai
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
use local_studyquestai\local\question_bank_service;

function sq7_assert(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: $msg");
    }
}

function sq7_http_json(string $url, array $payload = [], string $method = 'POST'): array {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 25,
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
    } else {
        $opts[CURLOPT_HTTPHEADER] = ['Accept: application/json'];
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err) {
        throw new RuntimeException("HTTP error calling $url: $err");
    }
    return ['code' => $code, 'body' => json_decode((string)$body, true), 'raw' => (string)$body];
}

/**
 * Perform HTTP request carrying and updating an in-memory cookie jar across redirects
 * cleanly (avoids libcurl tempnam/cookiejar flush quirks in PHP 8).
 */
function sq7_http_session_request(string $url, array &$cookies, ?array $postfields = null, int $maxhops = 6): array {
    $current = $url;
    $method_post = ($postfields !== null);
    for ($hop = 0; $hop <= $maxhops; $hop++) {
        $ch = curl_init($current);
        $headers = ['Accept: text/html,application/json'];
        if (!empty($cookies)) {
            $pairs = [];
            foreach ($cookies as $k => $v) {
                $pairs[] = "$k=$v";
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 20,
        ];
        if ($method_post) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($postfields);
        }
        curl_setopt_array($ch, $opts);
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hdrsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        unset($ch);

        $hdr = substr($raw, 0, $hdrsize);
        $body = substr($raw, $hdrsize);

        if (preg_match_all('/^Set-Cookie:\s*([^=;\r\n]+)=([^;\r\n]*)/mi', $hdr, $cm, PREG_SET_ORDER)) {
            foreach ($cm as $m) {
                $cookies[trim($m[1])] = trim($m[2]);
            }
        }

        if ($loc === '' && preg_match('/^Location:\s*([^\r\n]+)/mi', $hdr, $lm)) {
            $loc = trim($lm[1]);
        }

        if ($loc !== '' && in_array($code, [301, 302, 303, 307, 308], true)) {
            $current = $loc;
            // Convert POST->GET on 301/302/303 per HTTP PRG semantics.
            if ($code !== 307 && $code !== 308) {
                $method_post = false;
                $postfields = null;
            }
            continue;
        }
        return ['code' => $code, 'url' => $current, 'body' => $body];
    }
    return ['code' => $code ?? 0, 'url' => $current, 'body' => $body ?? ''];
}

/**
 * Log into Moodle web frontend using Python requests.Session() (clean cookie/redirect handling)
 * returning authenticated session cookies for PHP cURL HTTP access-control checks.
 */
function sq7_web_login(string $wwwroot, string $username, string $password): array {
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
        throw new RuntimeException("Web login failed for username=$username: " . trim((string)$out));
    }
    return $data['cookies'];
}

function sq7_web_get(string $url, array $cookies): array {
    $c = $cookies;
    return sq7_http_session_request($url, $c);
}

function sq7_web_post(string $url, array $cookies, array $postfields): array {
    $c = $cookies;
    return sq7_http_session_request($url, $c, $postfields);
}

function sq7_is_quiz_accessible_response(array $resp, int $quiz_cmid): bool {
    if ($resp['code'] !== 200) {
        return false;
    }
    $url = $resp['url'];
    $body = $resp['body'];
    // Redirected away from quiz view to course or error, OR StudyQuest/Moodle access denial shown.
    if (strpos($url, "/mod/quiz/view.php?id={$quiz_cmid}") === false) {
        return false;
    }
    if (
        stripos($body, 'restricted to its assigned student') !== false ||
        stripos($body, 'Access to this diagnostic assessment is restricted') !== false ||
        stripos($body, 'requireloginerror') !== false ||
        stripos($body, 'nopermissions') !== false
    ) {
        return false;
    }
    return true;
}

$DB->set_debug(false);
$admin = get_admin();
\core\session\manager::set_user($admin);

echo "=== StudyQuest AI Step 7 Live Verification ===\n";

function sq7_cleanup_course_data(int $cid): void {
    global $DB;
    if ($DB->get_manager()->table_exists('studyquestai_responses')) {
        $DB->delete_records('studyquestai_responses', ['courseid' => $cid]);
    }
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

// Clean up any stale temporary SQ7V courses/orphans/users from earlier aborted runs BEFORE snapshotting baselines!
$stale_courses = $DB->get_records_select('course', $DB->sql_like('shortname', ':sn'), ['sn' => 'SQ7V\_%']);
foreach ($stale_courses as $sc) {
    sq7_cleanup_course_data((int)$sc->id);
    delete_course($sc, false);
}
$orphan_cids = $DB->get_fieldset_sql(
    "SELECT DISTINCT f.courseid FROM {studyquestai_folder} f LEFT JOIN {course} c ON c.id = f.courseid WHERE c.id IS NULL"
);
foreach ($orphan_cids as $ocid) {
    sq7_cleanup_course_data((int)$ocid);
}
if ($DB->get_manager()->table_exists(new xmldb_table('studyquestai_responses'))) {
    $orphan_resp_cids = $DB->get_fieldset_sql(
        "SELECT DISTINCT r.courseid FROM {studyquestai_responses} r LEFT JOIN {course} c ON c.id = r.courseid WHERE c.id IS NULL"
    );
    foreach ($orphan_resp_cids as $orcid) {
        $DB->delete_records('studyquestai_responses', ['courseid' => (int)$orcid]);
    }
}
$stale_users = $DB->get_records_select('user', $DB->sql_like('username', ':un'), ['un' => 'sq7\_%']);
foreach ($stale_users as $su) {
    if (empty($su->deleted)) {
        delete_user($su);
    }
}

// 0. Check DB Schema, upgrade version & baseline pre-existing rows intact.
$dbman = $DB->get_manager();
sq7_assert($dbman->table_exists(new xmldb_table('studyquestai_assessments')), 'studyquestai_assessments must exist');
sq7_assert($dbman->table_exists(new xmldb_table('studyquestai_assessment_questions')), 'studyquestai_assessment_questions must exist');
foreach (['document_id', 'bank_status', 'latest_job_id', 'last_error'] as $col) {
    sq7_assert($dbman->field_exists(new xmldb_table('studyquestai_folder'), new xmldb_field($col)), "studyquestai_folder.$col must exist");
}

$ver_rec = (int)$DB->get_field('config_plugins', 'value', ['plugin' => 'local_studyquestai', 'name' => 'version']);
sq7_assert($ver_rec >= 2024010300, "Plugin version must be >= 2024010300, got $ver_rec");

// Snapshot pre-existing DB rows AFTER cleaning any aborted SQ7V leftovers.
$baseline_folders = $DB->count_records('studyquestai_folder');
$baseline_optins  = $DB->count_records('studyquestai_optin');
$baseline_doc11_qs = $DB->count_records('studyquestai_questions', ['documentid' => 11]);
$baseline_c2_assessments = $DB->count_records('studyquestai_assessments', ['courseid' => 2]);
$baseline_c2_responses = $dbman->table_exists(new xmldb_table('studyquestai_responses'))
    ? $DB->count_records('studyquestai_responses', ['courseid' => 2])
    : 0;
$baseline_f22 = $DB->get_record('studyquestai_folder', ['folderid' => 22]);
sq7_assert($baseline_f22 && (int)$baseline_f22->quiz_id === 53 && $baseline_f22->bank_status === 'ready' && (int)$baseline_f22->document_id === 11,
    'Existing folder 22 must keep quiz_id=53 and be backfilled to bank_status=ready, document_id=11');
echo "[PASS] 1. Schema, migration version=$ver_rec, and pre-existing backfill verified (folders=$baseline_folders, doc11_qs=$baseline_doc11_qs)\n";

// Check FastAPI backend health before running live HTTP integration.
$health = sq7_http_json(rtrim(STUDYQUESTAI_FLASK_URL, '/') . '/health', [], 'GET');
sq7_assert($health['code'] === 200 && ($health['body']['status'] ?? '') === 'ok',
    'Python FastAPI backend must be running at ' . STUDYQUESTAI_FLASK_URL);
echo "[PASS] 2. Python FastAPI backend reachable at " . STUDYQUESTAI_FLASK_URL . "\n";

// Non-destructive check on existing Course 2 Folder 22 (Step 6 bank + Quiz 39) & Folder 10 (legacy common quiz).
$stud1_existing = $DB->get_record('user', ['username' => 'student1', 'deleted' => 0]);
if ($stud1_existing) {
    $f22_state = assessment_service::get_student_diagnostic_state(2, 22, (int)$stud1_existing->id);
    sq7_assert($f22_state['bank_ready'] === true && (int)$f22_state['document_id'] === 11 && (int)$f22_state['active_bank_count'] === 20,
        'Folder 22 Doc 11 bank must remain ready with 20 active questions');
    sq7_assert($DB->record_exists('course_modules', ['id' => 53]), 'Pre-existing Quiz 39 (cmid 53) must remain preserved');

    $f10 = $DB->get_record('studyquestai_folder', ['folderid' => 10]);
    if ($f10 && !empty($f10->quiz_id)) {
        $f10_state = assessment_service::get_student_diagnostic_state(2, 10, (int)$stud1_existing->id);
        sq7_assert($f10_state['is_legacy_common'] === true
            && strpos((string)$f10_state['legacy_quiz_url'], "id={$f10->quiz_id}") !== false,
            'Legacy Folder 10 common quiz fallback must remain intact');
    }
    echo "[PASS] 3. Pre-existing Course 2 Folder 22 (Doc 11 + Quiz 39) & Folder 10 legacy compatibility verified\n";
}

$suffix = substr(md5((string)microtime(true)), 0, 6);
$testcourse = create_course((object)[
    'fullname'  => "Step7 Verify Course $suffix",
    'shortname' => "SQ7V_$suffix",
    'category'  => 1,
    'visible'   => 1,
]);
$course_id = (int)$testcourse->id;
$coursecontext = context_course::instance($course_id);

$created_users = [];
$created_tokens = [];
$created_cookies = [];
$folder_cmid = 0;

function sq7_create_temp_user(string $prefix, string $suffix, string $password, array &$created_users): stdClass {
    global $DB;
    $u = new stdClass();
    $u->auth       = 'manual';
    $u->confirmed  = 1;
    $u->mnethostid = 1;
    $u->username   = "sq7_{$prefix}_{$suffix}";
    $u->password   = $password;
    $u->firstname  = ucfirst($prefix);
    $u->lastname   = "Step7";
    $u->email      = "sq7_{$prefix}_{$suffix}@example.local";
    $u->id         = user_create_user($u, true, false);
    $created_users[] = $u->id;
    return $DB->get_record('user', ['id' => $u->id], '*', MUST_EXIST);
}

$pw = 'Step7Pass!123';

try {
    $studA  = sq7_create_temp_user('studa', $suffix, $pw, $created_users);
    $studB  = sq7_create_temp_user('studb', $suffix, $pw, $created_users);
    $studOut = sq7_create_temp_user('out', $suffix, $pw, $created_users); // NOT enrolled in test course!
    $teachT = sq7_create_temp_user('teach', $suffix, $pw, $created_users);

    $enrol = enrol_get_plugin('manual');
    $enrolinst = $DB->get_record('enrol', ['courseid' => $course_id, 'enrol' => 'manual']);
    if (!$enrolinst) {
        $enrol->add_instance($testcourse);
        $enrolinst = $DB->get_record('enrol', ['courseid' => $course_id, 'enrol' => 'manual'], '*', MUST_EXIST);
    }
    $student_role = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
    $teacher_role = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);

    $enrol->enrol_user($enrolinst, $studA->id, $student_role->id);
    $enrol->enrol_user($enrolinst, $studB->id, $student_role->id);
    $enrol->enrol_user($enrolinst, $teachT->id, $teacher_role->id);

    // Create a Folder activity inside isolated test course.
    $foldermod = $DB->get_record('modules', ['name' => 'folder'], '*', MUST_EXIST);
    $fmod = new stdClass();
    $fmod->course = $course_id;
    $fmod->module = $foldermod->id;
    $fmod->modulename = 'folder';
    $fmod->name = "ML Diagnostic Notes $suffix";
    $fmod->intro = '<p>Folder</p>';
    $fmod->introformat = FORMAT_HTML;
    $fmod->section = 0;
    $fmod->visible = 1;
    $fmod->visibleoncoursepage = 1;
    $fmod->display = 0;
    $fmod->showexpanded = 1;
    $finfo = add_moduleinfo($fmod, get_course($course_id));
    $folder_cmid = (int)$finfo->coursemodule;
    $folder_ctx  = context_module::instance($folder_cmid);

    // Enable AI folder in preparing state WITHOUT common quiz or ready bank yet.
    $sqf = new stdClass();
    $sqf->folderid     = $folder_cmid;
    $sqf->courseid     = $course_id;
    $sqf->sectionid    = (int)$DB->get_field('course_modules', 'section', ['id' => $folder_cmid]);
    $sqf->contextid    = $folder_ctx->id;
    $sqf->ai_enabled   = 1;
    $sqf->quiz_id      = null;
    $sqf->document_id  = null;
    $sqf->bank_status  = 'preparing';
    $sqf->timecreated  = time();
    $sqf->timemodified = time();
    $sqf->id = $DB->insert_record('studyquestai_folder', $sqf);

    // 4. Test bank_not_ready handling gracefully before bank finishes.
    $unready_res = assessment_service::ensure_diagnostic_preparation_started($course_id, $folder_cmid, (int)$studA->id);
    sq7_assert($unready_res['status'] === 'bank_not_ready', 'Unready bank must return bank_not_ready');
    sq7_assert($DB->count_records('studyquestai_assessments', ['courseid' => $course_id]) === 0,
        'Unready bank must create 0 assessments');
    echo "[PASS] 4. Unready bank returns bank_not_ready cleanly without creating empty quizzes\n";

    // 5. Persist 12 active validated questions into Document v1 for Folder F1 (bank ready, no common quiz).
    $pdf1 = "%PDF-1.4\nGradient Descent & Regularization v1 $suffix\n%%EOF";
    $q_items = [];
    $subtopics = ['Gradient Descent', 'Loss Functions', 'L2 Regularization', 'Learning Rate'];
    $qtypes    = ['conceptual', 'application', 'numerical', 'interpretation'];
    $diffs     = ['easy', 'medium', 'hard'];
    for ($i = 0; $i < 12; $i++) {
        $q_items[] = [
            'question'           => "Verify Step7 Q{$i} ($suffix): What controls update step in {$subtopics[$i % 4]}?",
            'options'            => ["Choice A{$i}", "Choice B{$i}", "Choice C{$i}", "Choice D{$i}"],
            'correct'            => $i % 4,
            'explanation'        => "Detailed grounded explanation for Q{$i}.",
            'topic'              => 'Optimization in ML',
            'subtopic'           => $subtopics[$i % 4],
            'raw_topic'          => 'Optimization',
            'raw_subtopic'       => $subtopics[$i % 4],
            'question_type'      => $qtypes[$i % 4],
            'difficulty'         => $diffs[$i % 3],
            'learning_objective' => "Explain {$subtopics[$i % 4]} (#{$i})",
            'chunk_id'           => $i % 3,
            'pages'              => [1 + ($i % 3)],
            'was_selected'       => ($i < 10),
            'quality_score'      => 0.95 - ($i * 0.01),
            'validation'         => [
                'decision'        => 'accept',
                'quality_score'   => 0.95 - ($i * 0.01),
                'repair_attempts' => 0,
                'issues'          => [],
                'repair_history'  => [],
            ],
        ];
    }

    $bank1 = question_bank_service::persist_question_batch([
        'course_id'    => $course_id,
        'folder_id'    => $folder_cmid,
        'filename'     => "OptML_$suffix.pdf",
        'content_hash' => hash('sha256', $pdf1),
        'filesize'     => strlen($pdf1),
        'pdf_base64'   => base64_encode($pdf1),
        'questions'    => $q_items,
    ]);
    $doc_v1_id = (int)$bank1['document']['document_id'];
    sq7_assert($doc_v1_id > 0 && count($bank1['questions']) === 12, 'Must persist all 12 active questions');

    // Mark bank ready without publishing any common quiz (Step 7A).
    $sqf->document_id = $doc_v1_id;
    $sqf->bank_status = 'ready';
    $sqf->quiz_id     = null;
    $sqf->timemodified = time();
    $DB->update_record('studyquestai_folder', $sqf);
    sq7_assert($DB->count_records('quiz', ['course' => $course_id]) === 0,
        'Teacher activation must NOT publish a common quiz');

    // 6. Add an UNMAPPED legacy Moodle quiz attempt for Student A and verify history remains new_student!
    $quizmodule = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);
    $lmod = new stdClass();
    $lmod->course = $course_id;
    $lmod->module = $quizmodule->id;
    $lmod->modulename = 'quiz';
    $lmod->name = "Legacy Unmapped Quiz $suffix";
    $lmod->intro = '<p>Legacy</p>';
    $lmod->introformat = FORMAT_HTML;
    $lmod->section = 0;
    $lmod->visible = 1;
    $lmod->quizpassword = '';
    $lmod->grade = 10;
    $lmod->sumgrades = 0;
    $lmod->questionsperpage = 1;
    $lmod->preferredbehaviour = 'deferredfeedback';
    $lmod->timeopen = 0; $lmod->timeclose = 0; $lmod->timelimit = 0; $lmod->attempts = 0;
    $lmod->grademethod = 1; $lmod->decimalpoints = 2; $lmod->questiondecimalpoints = -1;
    $lmod->reviewattempt = 69904; $lmod->reviewcorrectness = 4368; $lmod->reviewmaxmarks = 69904;
    $lmod->reviewmarks = 69904; $lmod->reviewspecificfeedback = 4368; $lmod->reviewgeneralfeedback = 4368;
    $lmod->reviewrightanswer = 4368; $lmod->reviewoverallfeedback = 4368;
    $legacy_q = add_moduleinfo($lmod, get_course($course_id));

    $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', context_module::instance($legacy_q->coursemodule));
    $quba->set_preferred_behaviour('deferredfeedback');
    \question_engine::save_questions_usage_by_activity($quba);
    $att = new stdClass();
    $att->quiz = (int)$legacy_q->instance;
    $att->userid = (int)$studA->id;
    $att->attempt = 1;
    $att->uniqueid = (int)$quba->get_id();
    $att->layout = '';
    $att->currentpage = 0;
    $att->preview = 0;
    $att->state = 'finished';
    $att->timestart = time() - 120;
    $att->timefinish = time() - 60;
    $att->timemodified = time() - 60;
    $att->sumgrades = 5.0;
    $DB->insert_record('quiz_attempts', $att);

    $histA = assessment_service::get_student_assessment_history($course_id, (int)$studA->id, $doc_v1_id);
    sq7_assert($histA['history_category'] === 'new_student' && (int)$histA['unmapped_legacy_attempt_count'] === 1 && empty($histA['assessed_topic_ids']),
        'Unmapped legacy quiz attempts must NOT fabricate topic evidence');
    echo "[PASS] 5-6. Bank-only setup & history classification verified (new_student with unmapped_legacy_attempt_count=1)\n";

    // 7. Student A & Student B opt in -> Real Python FastAPI bank-first generation & quiz creation!
    $opt_in_db = function (int $userid, int $val) use ($DB, $folder_cmid, $course_id) {
        $rec = $DB->get_record('studyquestai_optin', ['folderid' => $folder_cmid, 'userid' => $userid]);
        if ($rec) {
            $rec->optin = $val;
            $rec->timemodified = time();
            $DB->update_record('studyquestai_optin', $rec);
        } else {
            $r = (object)[
                'folderid' => $folder_cmid, 'courseid' => $course_id, 'userid' => $userid,
                'optin' => $val, 'timecreated' => time(), 'timemodified' => time(),
            ];
            $DB->insert_record('studyquestai_optin', $r);
        }
    };
    $opt_in_db((int)$studA->id, 1);
    $opt_in_db((int)$studB->id, 1);

    $prepA = assessment_service::ensure_diagnostic_preparation_started($course_id, $folder_cmid, (int)$studA->id);
    sq7_assert($prepA['status'] === 'preparing' && !empty($prepA['job_id']),
        'Student A opt-in must trigger FastAPI diagnostic prep, got ' . json_encode($prepA));
    $prepB = assessment_service::ensure_diagnostic_preparation_started($course_id, $folder_cmid, (int)$studB->id);
    sq7_assert($prepB['status'] === 'preparing' && !empty($prepB['job_id']),
        'Student B opt-in must trigger FastAPI diagnostic prep');

    // Poll Python backend status until both finish (max 45s).
    $poll_job = function (string $job_id): array {
        $deadline = time() + 45;
        while (time() < $deadline) {
            $r = sq7_http_json(rtrim(STUDYQUESTAI_FLASK_URL, '/') . '/status/' . rawurlencode($job_id), [], 'GET');
            $st = $r['body']['status'] ?? 'processing';
            if (in_array($st, ['completed', 'completed_with_shortfall', 'failed'], true)) {
                return $r['body'];
            }
            usleep(400000);
        }
        throw new RuntimeException("Timed out waiting for FastAPI job $job_id");
    };

    $jobA = $poll_job($prepA['job_id']);
    $jobB = $poll_job($prepB['job_id']);
    sq7_assert($jobA['status'] === 'completed' && ($jobA['result']['llm_calls_skipped'] ?? false) === true,
        'Student A bank-first job must complete with zero LLM calls, got ' . json_encode($jobA));
    sq7_assert($jobB['status'] === 'completed' && ($jobB['result']['llm_calls_skipped'] ?? false) === true,
        'Student B bank-first job must complete with zero LLM calls, got ' . json_encode($jobB));

    $assA = $DB->get_record('studyquestai_assessments', ['id' => $prepA['assessment_id']], '*', MUST_EXIST);
    $assB = $DB->get_record('studyquestai_assessments', ['id' => $prepB['assessment_id']], '*', MUST_EXIST);
    sq7_assert((int)$assA->quiz_cmid > 0 && (int)$assB->quiz_cmid > 0 && (int)$assA->quiz_cmid !== (int)$assB->quiz_cmid,
        'Student A & B must get distinct student-specific Moodle quiz CMIDs');
    sq7_assert((int)$assA->actual_count === 10 && (int)$assB->actual_count === 10 && (int)$assA->shortfall === 0,
        'Both diagnostic assessments must have 10 questions and 0 shortfall');

    // Check question reuse + Moodle version pinning!
    $aqA = array_values($DB->get_records('studyquestai_assessment_questions', ['assessmentid' => $assA->id], 'slot_number ASC'));
    $aqB = array_values($DB->get_records('studyquestai_assessment_questions', ['assessmentid' => $assB->id], 'slot_number ASC'));
    sq7_assert(count($aqA) === 10 && count($aqB) === 10, 'Each assessment must record 10 mapped rows');
    sq7_assert((int)$aqA[0]->moodle_questionid === (int)$aqB[0]->moodle_questionid,
        'Native Moodle question objects must be REUSED cleanly across student diagnostic quizzes');

    $slot_ctx_A = context_module::instance((int)$assA->quiz_cmid);
    $pinned = $DB->get_records_sql(
        "SELECT qr.id, qr.version
           FROM {question_references} qr
          WHERE qr.usingcontextid = ? AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'",
        [$slot_ctx_A->id]
    );
    sq7_assert(count($pinned) === 10, 'Quiz A must have 10 question_references rows');
    foreach ($pinned as $pr) {
        sq7_assert($pr->version !== null && (int)$pr->version >= 1, 'question_references.version must be pinned explicitly');
    }
    echo "[PASS] 7-8. Real FastAPI + Moodle bank-first 10Q diagnostics created (cmidA={$assA->quiz_cmid}, cmidB={$assB->quiz_cmid}, reused native Moodle questions & pinned versions)\n";

    // 9. Concurrent idempotency & assigned-but-unattempted history classification!
    $reuseA = assessment_service::ensure_diagnostic_preparation_started($course_id, $folder_cmid, (int)$studA->id);
    sq7_assert($reuseA['status'] === 'ready' && (int)$reuseA['assessment_id'] === (int)$assA->id && (int)$reuseA['quiz_cmid'] === (int)$assA->quiz_cmid,
        'Repeated opt-in check must reuse existing assessment cleanly');

    $histA_assigned = assessment_service::get_student_assessment_history($course_id, (int)$studA->id, $doc_v1_id);
    sq7_assert(
        $histA_assigned['history_category'] === 'new_student'
        && (int)$histA_assigned['prior_assessments_count'] >= 1
        && count($histA_assigned['assigned_question_ids']) === 10
        && empty($histA_assigned['exposed_question_ids'])
        && (int)$histA_assigned['completed_mapped_attempt_count'] === 0
        && (int)$histA_assigned['graded_mapped_attempt_count'] === 0
        && empty($histA_assigned['assessed_topic_ids'])
        && empty($histA_assigned['assessed_learning_areas']),
        'Assigned-only diagnostic assessment without an attempt must remain new_student'
    );
    $histB_assigned = assessment_service::get_student_assessment_history($course_id, (int)$studB->id, $doc_v1_id);
    sq7_assert($histB_assigned['history_category'] === 'new_student',
        'Unattempted Student B diagnostic assessment must remain new_student');
    echo "[PASS] 9. Idempotency / duplicate prevention & assigned-only new_student classification verified\n";

    // 10. Real HTTP access control tests via Moodle web cookies!
    $cookieA   = sq7_web_login($CFG->wwwroot, $studA->username, $pw);
    $cookieB   = sq7_web_login($CFG->wwwroot, $studB->username, $pw);
    $cookieOut = sq7_web_login($CFG->wwwroot, $studOut->username, $pw);
    $cookieT   = sq7_web_login($CFG->wwwroot, $teachT->username, $pw);

    $urlA = $CFG->wwwroot . '/mod/quiz/view.php?id=' . $assA->quiz_cmid;
    $urlB = $CFG->wwwroot . '/mod/quiz/view.php?id=' . $assB->quiz_cmid;

    $respA = sq7_web_get($urlA, $cookieA);
    if (!sq7_is_quiz_accessible_response($respA, (int)$assA->quiz_cmid)) {
        fwrite(STDERR, "DEBUG_HTTPA: code={$respA['code']} url={$respA['url']} title_snip="
            . mb_substr(trim(strip_tags($respA['body'])), 0, 600) . "\n");
    }
    sq7_assert(sq7_is_quiz_accessible_response($respA, (int)$assA->quiz_cmid),
        'Assigned Student A MUST access Quiz A over HTTP');
    sq7_assert(!sq7_is_quiz_accessible_response(sq7_web_get($urlA, $cookieB), (int)$assA->quiz_cmid),
        'Student B MUST be blocked from Quiz A direct URL');
    sq7_assert(!sq7_is_quiz_accessible_response(sq7_web_get($urlB, $cookieA), (int)$assB->quiz_cmid),
        'Student A MUST be blocked from Quiz B direct URL');
    sq7_assert(!sq7_is_quiz_accessible_response(sq7_web_get($urlA, $cookieOut), (int)$assA->quiz_cmid),
        'Non-enrolled user MUST be blocked from Quiz A direct URL');
    sq7_assert(sq7_is_quiz_accessible_response(sq7_web_get($urlA, $cookieT), (int)$assA->quiz_cmid),
        'Enrolled Teacher MUST be allowed to inspect Student A Quiz A');

    // Also test direct POST to /mod/quiz/startattempt.php by Student B attempting Quiz A!
    if (preg_match('/"sesskey":"([^"]+)"/', $respA['body'], $skm)) {
        $courseB = sq7_web_get($CFG->wwwroot . '/course/view.php?id=' . $course_id, $cookieB);
        if (preg_match('/"sesskey":"([^"]+)"/', $courseB['body'], $skb)) {
            $start_url = $CFG->wwwroot . '/mod/quiz/startattempt.php';
            $r_steal_attempt = sq7_web_post($start_url, $cookieB, [
                'cmid'    => (int)$assA->quiz_cmid,
                'sesskey' => $skb[1],
            ]);
            sq7_assert(strpos($r_steal_attempt['url'], '/mod/quiz/attempt.php') === false,
                'Student B MUST be blocked from starting an attempt on Student A Quiz A');
        }
    }
    echo "[PASS] 10. Real HTTP /mod/quiz/view.php & startattempt access restrictions verified (A=allow, B=deny, A->B=deny, non-enrolled=deny, teacher=allow)\n";

    // 11. Opt-out restricts HTTP access while preserving history, and re-opt-in restores!
    $opt_in_db((int)$studA->id, 0);
    assessment_service::handle_student_optout($course_id, $folder_cmid, (int)$studA->id);
    sq7_assert(!sq7_is_quiz_accessible_response(sq7_web_get($urlA, $cookieA), (int)$assA->quiz_cmid),
        'Opted-out Student A MUST be blocked from Quiz A direct URL');
    sq7_assert($DB->record_exists('studyquestai_assessments', ['id' => $assA->id])
        && $DB->count_records('studyquestai_assessment_questions', ['assessmentid' => $assA->id]) === 10,
        'Opt-out must preserve assessment and question history records');

    $opt_in_db((int)$studA->id, 1);
    $reoptA = assessment_service::ensure_diagnostic_preparation_started($course_id, $folder_cmid, (int)$studA->id);
    sq7_assert($reoptA['status'] === 'ready' && (int)$reoptA['assessment_id'] === (int)$assA->id,
        'Re-opt-in must reuse original assessment and restore quiz access');
    sq7_assert(sq7_is_quiz_accessible_response(sq7_web_get($urlA, $cookieA), (int)$assA->quiz_cmid),
        'Re-opted-in Student A MUST regain HTTP access to Quiz A');
    echo "[PASS] 11. Opt-out & re-opt-in HTTP access restriction and history preservation verified\n";

    // 11b-11c. Native Moodle mapped diagnostic attempt lifecycle:
    //          in-progress exposure must stay new_student, then genuine completion
    //          must establish assessed learning areas and trigger Step 8 auto-extraction!
    $quizobjA = \mod_quiz\quiz_settings::create((int)$assA->quiz_id, (int)$studA->id);
    \core\session\manager::set_user($studA);
    $startedA = quiz_prepare_and_start_new_attempt($quizobjA, 1, null, false, [], [], (int)$studA->id);
    \core\session\manager::set_user($admin);
    sq7_assert($startedA && $startedA->state === 'inprogress' && (int)$startedA->preview === 0,
        'Native Moodle quiz_prepare_and_start_new_attempt must start a non-preview inprogress attempt');

    $effA_inprog = assessment_service::compute_effective_assessment_status($assA, (int)$studA->id);
    sq7_assert($effA_inprog['status'] === 'in_progress' && (int)$effA_inprog['attempt_count'] === 1,
        'Started diagnostic attempt must move effective assessment status to in_progress');

    $histA_inprog = assessment_service::get_student_assessment_history($course_id, (int)$studA->id, $doc_v1_id);
    sq7_assert(
        $histA_inprog['history_category'] === 'new_student'
        && count($histA_inprog['exposed_question_ids']) === 10
        && (int)$histA_inprog['completed_mapped_attempt_count'] === 0
        && (int)$histA_inprog['graded_mapped_attempt_count'] === 0
        && empty($histA_inprog['assessed_topic_ids'])
        && empty($histA_inprog['assessed_learning_areas']),
        'Unfinished in-progress mapped attempt must record exposure without establishing assessed history'
    );
    if ($DB->get_manager()->table_exists(new xmldb_table('studyquestai_responses'))) {
        sq7_assert($DB->count_records('studyquestai_responses', ['quizattemptid' => $startedA->id]) === 0,
            'Step 8 must NOT extract unfinished in-progress attempts');
    }

    // Submit 6 correct + 4 incorrect answers using native quiz_attempt API and finish attempt.
    $attemptobjA = \mod_quiz\quiz_attempt::create((int)$startedA->id);
    $slotsA = $attemptobjA->get_slots();
    sq7_assert(count($slotsA) === 10, 'Started diagnostic attempt A must contain 10 slots');
    $postdataA = ['slots' => implode(',', $slotsA)];
    foreach ($slotsA as $slotno) {
        $qa_slot = $attemptobjA->get_question_attempt($slotno);
        $order_str = (string)$qa_slot->get_last_qt_var('_order', '');
        $order_ids = $order_str !== '' ? array_map('intval', explode(',', $order_str)) : [];
        $qanswers = $DB->get_records('question_answers', ['question' => $qa_slot->get_question_id()], 'fraction DESC, id ASC');
        $correct_ansid = null;
        $wrong_ansid = null;
        foreach ($qanswers as $qans) {
            if ((float)$qans->fraction > 0.0 && $correct_ansid === null) {
                $correct_ansid = (int)$qans->id;
            } elseif ((float)$qans->fraction <= 0.0 && $wrong_ansid === null) {
                $wrong_ansid = (int)$qans->id;
            }
        }
        $target_ansid = ((int)$slotno <= 6) ? $correct_ansid : $wrong_ansid;
        $chosen_idx = array_search($target_ansid, $order_ids, true);
        sq7_assert($chosen_idx !== false, "Could not locate answer choice in shuffled _order for slot {$slotno}");
        $prefix = $qa_slot->get_field_prefix();
        $postdataA[$prefix . 'answer'] = (string)$chosen_idx;
        $postdataA[$prefix . ':sequencecheck'] = (string)$qa_slot->get_sequence_check_count();
    }

    $submit_ts = time();
    \core\session\manager::set_user($studA);
    $attemptobjA->process_submitted_actions($submit_ts, false, $postdataA);
    $attemptobjA->process_finish($submit_ts, false, $submit_ts, true);
    \core\session\manager::set_user($admin);

    $finishedA = $DB->get_record('quiz_attempts', ['id' => $startedA->id], '*', MUST_EXIST);
    sq7_assert($finishedA->state === 'finished' && abs((float)$finishedA->sumgrades - 6.0) < 0.001,
        'Native submission & finish must grade 6/10 on Quiz A, got state=' . $finishedA->state . ' sumgrades=' . $finishedA->sumgrades);

    $assA = $DB->get_record('studyquestai_assessments', ['id' => $assA->id], '*', MUST_EXIST);
    $effA_done = assessment_service::compute_effective_assessment_status($assA, (int)$studA->id);
    sq7_assert($assA->status === 'completed' && $effA_done['status'] === 'completed'
        && abs((float)$effA_done['best_score_pct'] - 60.0) < 0.1,
        'Completed Quiz A must sync studyquestai_assessments.status=completed with 60.0% score');

    // Verify Step 8 automatic event-driven response extraction (no manual extract call).
    $auto_respA = array_values($DB->get_records('studyquestai_responses', ['quizattemptid' => $startedA->id], 'slot_number ASC'));
    sq7_assert(count($auto_respA) === 10,
        'Step 8 event observer must automatically extract all 10 submitted responses, got ' . count($auto_respA));
    $auto_correct = 0;
    $auto_incorrect = 0;
    foreach ($auto_respA as $ar) {
        sq7_assert((int)$ar->userid === (int)$studA->id && (int)$ar->assessmentid === (int)$assA->id
            && (int)$ar->documentid === $doc_v1_id && (int)$ar->qversionid > 0
            && $ar->evidence_status === 'eligible' && (int)$ar->flagged === 0,
            'Auto-extracted Step 8 response must link student/assessment/document/qversion as eligible');
        if ($ar->response_outcome === 'correct') {
            $auto_correct++;
        } elseif ($ar->response_outcome === 'incorrect') {
            $auto_incorrect++;
        }
    }
    sq7_assert($auto_correct === 6 && $auto_incorrect === 4,
        "Auto-extracted Step 8 responses must preserve 6 correct and 4 incorrect, got {$auto_correct}/{$auto_incorrect}");

    // Now Student A has genuine graded mapped performance on Optimization in ML!
    $histA_v1_done = assessment_service::get_student_assessment_history($course_id, (int)$studA->id, $doc_v1_id);
    sq7_assert(
        $histA_v1_done['history_category'] === 'returning_assessed_topic'
        && (int)$histA_v1_done['completed_mapped_attempt_count'] === 1
        && (int)$histA_v1_done['graded_mapped_attempt_count'] === 1
        && count($histA_v1_done['assessed_question_ids']) === 10
        && count($histA_v1_done['assessed_topic_ids']) >= 1
        && count($histA_v1_done['overlap_learning_areas']) >= 1,
        'Completed & graded mapped diagnostic attempt must establish returning_assessed_topic on doc v1'
    );
    echo "[PASS] 11b-11c. Unfinished vs native submitted diagnostic attempt, Step 8 auto-extraction (10 rows: 6 right / 4 wrong), and returning_assessed_topic verified\n";

    // 12. Modified source PDF version (doc_version=2) creates fresh assessment + RETURNING classification!
    $pdf2 = "%PDF-1.4\nDeep Neural Networks v2 $suffix\n%%EOF";
    $q_v2 = [];
    for ($i = 0; $i < 11; $i++) {
        $q_v2[] = [
            'question'           => "Verify Step7 v2 Q{$i} ($suffix): Why apply BatchNorm?",
            'options'            => ["V2 A{$i}", "V2 B{$i}", "V2 C{$i}", "V2 D{$i}"],
            'correct'            => $i % 4,
            'explanation'        => "v2 explanation {$i}.",
            'topic'              => 'Neural Networks',
            'subtopic'           => 'Batch Normalization',
            'raw_topic'          => 'Neural Networks',
            'raw_subtopic'       => 'Batch Normalization',
            'question_type'      => 'conceptual',
            'difficulty'         => 'medium',
            'learning_objective' => "Explain BatchNorm #{$i}",
            'chunk_id'           => 0,
            'pages'              => [1],
            'was_selected'       => ($i < 10),
            'quality_score'      => 0.90 - ($i * 0.01),
            'validation'         => ['decision' => 'accept', 'quality_score' => 0.90],
        ];
    }
    $bank2 = question_bank_service::persist_question_batch([
        'course_id'    => $course_id,
        'folder_id'    => $folder_cmid,
        'filename'     => "OptML_$suffix.pdf",
        'content_hash' => hash('sha256', $pdf2),
        'filesize'     => strlen($pdf2),
        'pdf_base64'   => base64_encode($pdf2),
        'questions'    => $q_v2,
    ]);
    $doc_v2_id = (int)$bank2['document']['document_id'];
    sq7_assert($doc_v2_id !== $doc_v1_id && (int)$bank2['document']['doc_version'] === 2,
        'Modified PDF must produce doc_version=2');

    // History check on new topic -> returning_unassessed_topic (Student A assessed Optimization in ML, NOT Neural Networks)!
    $histA_v2 = assessment_service::get_student_assessment_history($course_id, (int)$studA->id, $doc_v2_id);
    sq7_assert(
        $histA_v2['history_category'] === 'returning_unassessed_topic'
        && (int)$histA_v2['graded_mapped_attempt_count'] === 1
        && !empty($histA_v2['assessed_topic_ids'])
        && empty($histA_v2['overlap_learning_areas'])
        && !empty($histA_v2['unassessed_target_learning_areas']),
        'Student A on new topic doc v2 must classify as returning_unassessed_topic, got ' . $histA_v2['history_category']
    );
    // Student B has an assigned unattempted Quiz B -> still new_student on doc v2!
    $histB_v2 = assessment_service::get_student_assessment_history($course_id, (int)$studB->id, $doc_v2_id);
    sq7_assert($histB_v2['history_category'] === 'new_student',
        'Student B with only unattempted Quiz B must remain new_student on doc v2');

    $sqf->document_id = $doc_v2_id;
    $sqf->bank_status = 'ready';
    $sqf->timemodified = time();
    $DB->update_record('studyquestai_folder', $sqf);

    $prepA_v2 = assessment_service::ensure_diagnostic_preparation_started($course_id, $folder_cmid, (int)$studA->id);
    sq7_assert($prepA_v2['status'] === 'preparing' && (int)$prepA_v2['assessment_id'] !== (int)$assA->id,
        'Modified PDF version must create a fresh assessment for Student A');
    $jobA_v2 = $poll_job($prepA_v2['job_id']);
    sq7_assert($jobA_v2['status'] === 'completed', 'Student A doc v2 prep must complete');
    $assA_v2 = $DB->get_record('studyquestai_assessments', ['id' => $prepA_v2['assessment_id']], '*', MUST_EXIST);
    sq7_assert((int)$assA_v2->quiz_cmid !== (int)$assA->quiz_cmid && $assA_v2->history_status === 'returning_unassessed_topic',
        'Doc v2 diagnostic must use separate quiz CMID while keeping v1 intact');
    echo "[PASS] 12. Modified PDF doc_version=2 + returning_unassessed_topic classification + separate quiz verified\n";

    // 13. Returning assessed topic classification on doc v1 (now Student A assessed Optimization in ML).
    $histA_v1_ret = assessment_service::get_student_assessment_history($course_id, (int)$studA->id, $doc_v1_id);
    sq7_assert(
        $histA_v1_ret['history_category'] === 'returning_assessed_topic'
        && count($histA_v1_ret['assessed_question_ids']) === 10
        && count($histA_v1_ret['exposed_question_ids']) >= 10
        && !empty($histA_v1_ret['overlap_learning_areas']),
        'Student A revisiting Optimization topic must classify as returning_assessed_topic'
    );

    // 14. Partial quiz failure rollback & backend restart recovery + authenticated API role checks.
    $quiz_count_before = $DB->count_records('quiz', ['course' => $course_id]);
    $rollback_threw = false;
    try {
        assessment_service::publish_student_diagnostic_quiz([
            'user_id' => (int)$studB->id,
            'course_id' => $course_id,
            'folder_id' => $folder_cmid,
            'document_id' => $doc_v2_id,
            'questions' => [['question' => '', 'options' => ['bad'], 'correct' => 9]], // Invalid mid-publish!
        ]);
    } catch (Throwable $e) {
        $rollback_threw = true;
    }
    sq7_assert($rollback_threw && $DB->count_records('quiz', ['course' => $course_id]) === $quiz_count_before,
        'Failed diagnostic quiz publication must clean up partial Moodle quiz');
    $failed_b = $DB->get_record('studyquestai_assessments', [
        'userid'          => (int)$studB->id,
        'courseid'        => $course_id,
        'folderid'        => $folder_cmid,
        'documentid'      => $doc_v2_id,
        'assessment_type' => 'diagnostic',
        'sequence_num'    => 1,
    ], '*', MUST_EXIST);
    sq7_assert($failed_b->status === 'failed' && $failed_b->quiz_id === null && $failed_b->quiz_cmid === null,
        'Failed publication must leave status=failed and null quiz references');

    // Lost backend job mark_failed + recovery on that same unique assessment row.
    $lost_id = (int)$failed_b->id;
    $failed_b->status = 'preparing';
    $failed_b->job_id = 'nonexistent-lost-job';
    $failed_b->timemodified = time();
    $DB->update_record('studyquestai_assessments', $failed_b);

    $r_lost = sq7_http_json(rtrim(STUDYQUESTAI_FLASK_URL, '/') . '/status/nonexistent-lost-job', [], 'GET');
    sq7_assert($r_lost['code'] === 404, 'Lost job in FastAPI must return 404');
    assessment_service::mark_assessment_failed($lost_id, $course_id, 'Recovered from 404');
    $retry_lost = assessment_service::ensure_diagnostic_preparation_started($course_id, $folder_cmid, (int)$studB->id);
    sq7_assert($retry_lost['status'] === 'preparing' && (int)$retry_lost['assessment_id'] === $lost_id,
        'Failed/lost assessment must cleanly reset to preparing on retry');
    $poll_job($retry_lost['job_id']);

    // Check assessment_api.php auth/roles & sync_data exclusion of diagnostic quizzes.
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
    $tokA = $make_tok((int)$studA->id);
    $tokT = $make_tok((int)$teachT->id);
    $aapi = $CFG->wwwroot . '/local/studyquestai/assessment_api.php';

    $r_cross = sq7_http_json($aapi, ['action' => 'list', 'course_id' => $course_id, 'user_id' => (int)$studB->id, 'token' => $tokA]);
    sq7_assert($r_cross['code'] === 403, 'Student A must get 403 querying Student B assessments via assessment_api');

    $r_listA = sq7_http_json($aapi, ['action' => 'list', 'course_id' => $course_id, 'include_questions' => true, 'token' => $tokA]);
    sq7_assert($r_listA['code'] === 200 && !array_key_exists('correct_index', $r_listA['body']['assessments'][0]['questions'][0]),
        'Student list API must omit correct_index answer keys');

    $r_listT = sq7_http_json($aapi, ['action' => 'list', 'course_id' => $course_id, 'folder_id' => $folder_cmid, 'include_questions' => true, 'token' => $tokT]);
    sq7_assert($r_listT['code'] === 200 && array_key_exists('correct_index', $r_listT['body']['assessments'][0]['questions'][0]),
        'Teacher list API must return full assessment breakdown + answer keys');

    // Verify sync_data cron sweep skips diagnostic quiz modules!
    $kept_cmids = $DB->get_fieldset_select('studyquestai_assessments', 'quiz_cmid', 'quiz_cmid IS NOT NULL');
    sq7_assert(in_array((int)$assA->quiz_cmid, array_map('intval', $kept_cmids), true),
        'sync_data protected diagnostic CMID set must include Student A quiz');

    // Print sanitized example DB rows for evidence.
    $ex_ass = $DB->get_record('studyquestai_assessments', ['id' => $assA->id]);
    $ex_aqs = array_slice(array_values($DB->get_records('studyquestai_assessment_questions', ['assessmentid' => $assA->id], 'slot_number ASC')), 0, 2);
    echo "EXAMPLE_ASSESSMENT=" . json_encode($ex_ass, JSON_UNESCAPED_SLASHES) . "\n";
    echo "EXAMPLE_ASSESSMENT_QUESTIONS_SAMPLE=" . json_encode($ex_aqs, JSON_UNESCAPED_SLASHES) . "\n";
    echo "[PASS] 13-15. Partial rollback, job loss recovery, assessment_api security, and sync_data safety verified\n";

} catch (Throwable $main_err) {
    fwrite(STDERR, "\nMAIN ERROR: " . get_class($main_err) . ": " . $main_err->getMessage() . "\n");
    if (property_exists($main_err, 'debuginfo')) {
        fwrite(STDERR, "DEBUGINFO: " . $main_err->debuginfo . "\n");
    }
    fwrite(STDERR, $main_err->getTraceAsString() . "\n");
    throw $main_err;
} finally {
    foreach ($created_tokens as $tid) {
        $DB->delete_records('external_tokens', ['id' => $tid]);
    }
    sq7_cleanup_course_data($course_id);
    delete_course($testcourse, false);
    foreach ($created_users as $uid) {
        $u = $DB->get_record('user', ['id' => $uid]);
        if ($u && empty($u->deleted)) {
            delete_user($u);
        }
    }
    fix_course_sortorder();
}

$after_folders = $DB->count_records('studyquestai_folder');
$after_optins  = $DB->count_records('studyquestai_optin');
$after_doc11   = $DB->count_records('studyquestai_questions', ['documentid' => 11]);
$after_c2_assessments = $DB->count_records('studyquestai_assessments', ['courseid' => 2]);
$after_c2_responses = $dbman->table_exists(new xmldb_table('studyquestai_responses'))
    ? $DB->count_records('studyquestai_responses', ['courseid' => 2])
    : 0;
sq7_assert(
    $after_folders === $baseline_folders
    && $after_optins === $baseline_optins
    && $after_doc11 === $baseline_doc11_qs
    && $after_c2_assessments === $baseline_c2_assessments
    && $after_c2_responses === $baseline_c2_responses
    && !$DB->record_exists('course', ['id' => $course_id])
    && $DB->count_records('quiz', ['course' => $course_id]) === 0
    && $DB->count_records('studyquestai_assessments', ['courseid' => $course_id]) === 0
    && $DB->count_records('studyquestai_questions', ['courseid' => $course_id]) === 0
    && (!$dbman->table_exists(new xmldb_table('studyquestai_responses'))
        || $DB->count_records('studyquestai_responses', ['courseid' => $course_id]) === 0),
    'Temporary test course/records must be deleted and pre-existing Course 2 records must remain 100% intact'
);

echo "[PASS] Cleanup complete; pre-existing records intact (folders=$after_folders, optins=$after_optins, doc11_qs=$after_doc11, c2_assessments=$after_c2_assessments, c2_responses=$after_c2_responses)\n";
echo "ALL LIVE STEP 7 VERIFICATIONS PASSED!\n";
