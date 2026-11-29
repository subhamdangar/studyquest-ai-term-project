<?php
/**
 * Live Moodle 4.4.12 + MySQL + HTTP Step 9A Verification Suite.
 *
 * Covers all 12 Step 9A requirements in isolated temporary courses (cleaned up completely)
 * plus non-destructive verification of live Course 2 fixtures (Assessments 24-27 /
 * Quizzes 74-77 / Attempts 35, 36, 38, 39 / 50 Step 8 responses).
 *
 * Run via: /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/tests/live_step9a_verify.php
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
use local_studyquestai\local\question_bank_service;
use local_studyquestai\local\quiz_mapper;
use local_studyquestai\local\quiz_review_service;
use mod_quiz\question\display_options;

function sq9a_assert(bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: $msg");
    }
}

function sq9a_http_json(string $url, array $payload = [], string $method = 'POST', array $headers = []): array {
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

function sq9a_http_session_request(string $url, array &$cookies, ?array $postfields = null, int $maxhops = 6): array {
    $current = $url;
    $method_post = ($postfields !== null);
    $trace = [];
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
            $opts[CURLOPT_POSTFIELDS] = http_build_query($postfields, '', '&');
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
        $trace[] = "h{$hop}:" . ($method_post ? 'POST' : 'GET') . "={$code}@{$current}" . ($loc ? "->{$loc}" : '');
        if ($loc !== '' && in_array($code, [301, 302, 303, 307, 308], true)) {
            $current = $loc;
            if ($code !== 307 && $code !== 308) {
                $method_post = false;
                $postfields = null;
            }
            continue;
        }
        return ['code' => $code, 'url' => $current, 'body' => $body, 'trace' => $trace];
    }
    return ['code' => $code ?? 0, 'url' => $current, 'body' => $body ?? '', 'trace' => $trace];
}

function sq9a_web_login(string $wwwroot, string $username, string $password): array {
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

function sq9a_web_get(string $url, array $cookies): array {
    $c = $cookies;
    return sq9a_http_session_request($url, $c);
}

function sq9a_web_post(string $url, array $cookies, array $postfields): array {
    $c = $cookies;
    return sq9a_http_session_request($url, $c, $postfields);
}

function sq9a_create_temp_user(string $prefix, string $suffix, string $password, array &$created_users): stdClass {
    global $DB;
    $u = (object)[
        'auth'       => 'manual',
        'confirmed'  => 1,
        'mnethostid' => 1,
        'username'   => "sq9a_{$prefix}_{$suffix}",
        'password'   => $password,
        'firstname'  => ucfirst($prefix),
        'lastname'   => 'Step9A',
        'email'      => "sq9a_{$prefix}_{$suffix}@example.local",
    ];
    $u->id = user_create_user($u, true, false);
    $created_users[] = $u->id;
    return $DB->get_record('user', ['id' => $u->id], '*', MUST_EXIST);
}

function sq9a_cleanup_course_data(int $cid): void {
    global $DB;
    if ($DB->get_manager()->table_exists(new xmldb_table('studyquestai_review_cfg'))) {
        $DB->delete_records('studyquestai_review_cfg', ['courseid' => $cid]);
    }
    if ($DB->get_manager()->table_exists(new xmldb_table('studyquestai_responses'))) {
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

$DB->set_debug(false);
$admin = get_admin();
\core\session\manager::set_user($admin);

echo "=== StudyQuest AI Step 9A Live Verification ===\n";

// Pre-clean stale SQ9A temp courses/users from earlier aborted runs.
foreach ($DB->get_records_select('course', $DB->sql_like('shortname', ':sn'), ['sn' => 'SQ9A\_%']) as $sc) {
    sq9a_cleanup_course_data((int)$sc->id);
    delete_course($sc, false);
}
foreach ($DB->get_records_select('user', $DB->sql_like('username', ':un'), ['un' => 'sq9a\_%']) as $su) {
    if (empty($su->deleted)) {
        delete_user($su);
    }
}

// 1. Check Step 9A schema & version.
$dbman = $DB->get_manager();
sq9a_assert($dbman->table_exists(new xmldb_table('studyquestai_review_cfg')), 'studyquestai_review_cfg table must exist');
$ver = (int)$DB->get_field('config_plugins', 'value', ['plugin' => 'local_studyquestai', 'name' => 'version']);
sq9a_assert($ver >= 2024010500, "Plugin version must be >= 2024010500, got $ver");

$baseline_folders = $DB->count_records('studyquestai_folder');
$baseline_c2_assessments = $DB->count_records('studyquestai_assessments', ['courseid' => 2]);
$baseline_c2_responses = $DB->count_records('studyquestai_responses', ['courseid' => 2]);

// Bitmask sanity check using Moodle display_options constants.
$expected_attempt_default = display_options::DURING | display_options::IMMEDIATELY_AFTER | display_options::LATER_WHILE_OPEN | display_options::AFTER_CLOSE;
$expected_post_default = display_options::IMMEDIATELY_AFTER | display_options::LATER_WHILE_OPEN | display_options::AFTER_CLOSE;
sq9a_assert($expected_attempt_default === 69904 && $expected_post_default === 4368, 'Native Moodle display_options constants must match 69904 / 4368');
echo "[PASS] 1. Step 9A schema (version=$ver) & native Moodle display_options bitmasks verified\n";

$suffix = substr(md5((string)microtime(true)), 0, 6);
$testcourse = create_course((object)[
    'fullname'  => "Step9A Verify Course $suffix",
    'shortname' => "SQ9A_$suffix",
    'category'  => 1,
    'visible'   => 1,
]);
$othercourse = create_course((object)[
    'fullname'  => "Step9A Other Course $suffix",
    'shortname' => "SQ9A_OTHER_$suffix",
    'category'  => 1,
    'visible'   => 1,
]);
$course_id = (int)$testcourse->id;
$other_course_id = (int)$othercourse->id;
$coursecontext = context_course::instance($course_id);

$created_users = [];
$created_tokens = [];
$pw = 'Step9APass!123';

try {
    $studA   = sq9a_create_temp_user('studa', $suffix, $pw, $created_users);
    $studB   = sq9a_create_temp_user('studb', $suffix, $pw, $created_users);
    $studOut = sq9a_create_temp_user('out', $suffix, $pw, $created_users);
    $teachT  = sq9a_create_temp_user('teach', $suffix, $pw, $created_users);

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

    // Create folder + 10 bank questions inside temporary course.
    $foldermod = $DB->get_record('modules', ['name' => 'folder'], '*', MUST_EXIST);
    $fmod = (object)[
        'course' => $course_id, 'module' => $foldermod->id, 'modulename' => 'folder',
        'name' => "Step9A Notes $suffix", 'intro' => '<p>Folder</p>', 'introformat' => FORMAT_HTML,
        'section' => 0, 'visible' => 1, 'visibleoncoursepage' => 1, 'display' => 0, 'showexpanded' => 1,
    ];
    $finfo = add_moduleinfo($fmod, get_course($course_id));
    $folder_cmid = (int)$finfo->coursemodule;
    $DB->insert_record('studyquestai_folder', (object)[
        'folderid' => $folder_cmid, 'courseid' => $course_id,
        'sectionid' => (int)$DB->get_field('course_modules', 'section', ['id' => $folder_cmid]),
        'contextid' => context_module::instance($folder_cmid)->id,
        'ai_enabled' => 1, 'quiz_id' => null, 'bank_status' => 'ready',
        'timecreated' => time(), 'timemodified' => time(),
    ]);
    $DB->insert_record('studyquestai_optin', (object)[
        'folderid' => $folder_cmid, 'userid' => (int)$studA->id, 'optin' => 1, 'timecreated' => time(),
    ]);
    $DB->insert_record('studyquestai_optin', (object)[
        'folderid' => $folder_cmid, 'userid' => (int)$studB->id, 'optin' => 1, 'timecreated' => time(),
    ]);

    $pdf1 = "%PDF-1.4\nStep9A Linear Models $suffix\n%%EOF";
    $qs1 = [];
    for ($i = 0; $i < 10; $i++) {
        $qs1[] = [
            'question'           => "Step9A Q{$i} ($suffix): Concept verification prompt {$i}?",
            'options'            => ["RightAns {$i}", "DistA {$i}", "DistB {$i}", "DistC {$i}"],
            'correct'            => 0,
            'explanation'        => "Explanation9A_{$i}_UniqueToken",
            'topic'              => 'Linear Models',
            'subtopic'           => ($i < 5) ? 'Ridge Regression' : 'Lasso',
            'raw_topic'          => 'Linear Models',
            'raw_subtopic'       => ($i < 5) ? 'Ridge Regression' : 'Lasso',
            'question_type'      => 'conceptual',
            'difficulty'         => 'medium',
            'learning_objective' => "Explain Linear Models #{$i}",
            'chunk_id'           => 0,
            'pages'              => [1],
            'was_selected'       => true,
            'quality_score'      => 0.95,
            'validation'         => ['decision' => 'accept', 'quality_score' => 0.95],
        ];
    }
    $batch1 = question_bank_service::persist_question_batch([
        'course_id'    => $course_id,
        'folder_id'    => $folder_cmid,
        'filename'     => "LinMod_$suffix.pdf",
        'content_hash' => hash('sha256', $pdf1),
        'filesize'     => strlen($pdf1),
        'pdf_base64'   => base64_encode($pdf1),
        'questions'    => $qs1,
    ]);
    $doc1_id = (int)$batch1['document']['document_id'];
    $DB->set_field('studyquestai_folder', 'document_id', $doc1_id, ['folderid' => $folder_cmid]);
    $pq_list = array_map(static fn($q) => array_merge($q, ['correct' => 0]), $batch1['questions']);

    // Scenario 1: Newly generated diagnostic quiz for Student A inherits default policy cleanly!
    $pubA = assessment_service::publish_student_diagnostic_quiz([
        'user_id'         => (int)$studA->id,
        'course_id'       => $course_id,
        'folder_id'       => $folder_cmid,
        'document_id'     => $doc1_id,
        'requested_count' => 10,
        'questions'       => $pq_list,
    ]);
    $quizA = $DB->get_record('quiz', ['id' => $pubA['quiz_id']], '*', MUST_EXIST);
    sq9a_assert((int)$quizA->reviewattempt === 69904
        && (int)$quizA->reviewcorrectness === 4368
        && (int)$quizA->reviewmarks === 4368
        && (int)$quizA->reviewmaxmarks === 4368
        && (int)$quizA->reviewspecificfeedback === 4368
        && (int)$quizA->reviewgeneralfeedback === 4368
        && (int)$quizA->reviewrightanswer === 4368
        && (int)$quizA->reviewoverallfeedback === 4368
        && $quizA->preferredbehaviour === 'deferredfeedback'
        && (int)$quizA->timeclose === 0,
        'Scenario 1: New diagnostic quiz must inherit exact default review bitmasks (69904 / 4368) with deferredfeedback & timeclose=0');
    echo "[PASS] 2. Scenario 1: New diagnostic quiz inherits centralized default policy cleanly\n";

    // Create Student B diagnostic quiz, then simulate pre-fix broken review settings (65536 / 0) + finished flagged attempt!
    $pubB = assessment_service::publish_student_diagnostic_quiz([
        'user_id'         => (int)$studB->id,
        'course_id'       => $course_id,
        'folder_id'       => $folder_cmid,
        'document_id'     => $doc1_id,
        'requested_count' => 10,
        'questions'       => $pq_list,
    ]);
    $quizB_id = (int)$pubB['quiz_id'];
    $quizB_cmid = (int)$pubB['quiz_cmid'];

    // Submit completed attempt for Student B with slot 2 flagged & break Quiz B bitmasks to pre-fix state (65536/0).
    $quizobjB = \mod_quiz\quiz_settings::create($quizB_id, (int)$studB->id);
    \core\session\manager::set_user($studB);
    $attB = quiz_prepare_and_start_new_attempt($quizobjB, 1, null, false, [], [], (int)$studB->id);
    $attObjB = \mod_quiz\quiz_attempt::create((int)$attB->id);
    $postB = ['slots' => implode(',', $attObjB->get_slots())];
    foreach ($attObjB->get_slots() as $sno) {
        $qas = $attObjB->get_question_attempt($sno);
        $ord = array_map('intval', explode(',', (string)$qas->get_last_qt_var('_order', '')));
        $ansrows = $DB->get_records('question_answers', ['question' => $qas->get_question_id()], 'fraction DESC, id ASC');
        $right = null;
        foreach ($ansrows as $ar) {
            if ((float)$ar->fraction > 0) {
                $right = (int)$ar->id;
                break;
            }
        }
        $idx = array_search($right, $ord, true);
        $pfx = $qas->get_field_prefix();
        $postB[$pfx . 'answer'] = (string)$idx;
        $postB[$pfx . ':sequencecheck'] = (string)$qas->get_sequence_check_count();
    }
    $attObjB->process_submitted_actions(time(), false, $postB);
    $attObjB->process_finish(time(), false, time(), true);
    \core\session\manager::set_user($admin);
    // Flag slot 2 natively.
    $qa_slot2 = $DB->get_record('question_attempts', ['questionusageid' => $attB->uniqueid, 'slot' => 2], '*', MUST_EXIST);
    $DB->set_field('question_attempts', 'flagged', 1, ['id' => $qa_slot2->id]);
    \local_studyquestai\local\response_service::extract_attempt((int)$attB->id, ['trigger' => 'test_flag_sync']);
    $resp_b_before = $DB->count_records('studyquestai_responses', ['quizattemptid' => $attB->id]);
    sq9a_assert($resp_b_before === 10, 'Student B attempt must have 10 Step 8 responses');

    // Break Quiz B bitmasks to reproduce pre-Step-9A broken state (65536 / 0) while keeping existing attempt!
    $DB->update_record('quiz', (object)[
        'id' => $quizB_id, 'reviewattempt' => 65536, 'reviewcorrectness' => 0,
        'reviewmaxmarks' => 0, 'reviewmarks' => 0, 'reviewspecificfeedback' => 0,
        'reviewgeneralfeedback' => 0, 'reviewrightanswer' => 0, 'reviewoverallfeedback' => 0,
    ]);

    // Also create TWO ordinary Moodle quizzes (one normal name, one unmapped lookalike "AI Generated Quiz").
    $quizmodule = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);
    $make_ordinary_quiz = static function (string $name) use ($DB, $course_id, $quizmodule) {
        $m = (object)[
            'course' => $course_id, 'module' => $quizmodule->id, 'modulename' => 'quiz',
            'name' => $name, 'intro' => '<p>Teacher quiz</p>', 'introformat' => FORMAT_HTML,
            'section' => 0, 'visible' => 1, 'visibleoncoursepage' => 1,
            'quizpassword' => '', 'grade' => 10, 'sumgrades' => 0, 'questionsperpage' => 1,
            'preferredbehaviour' => 'deferredfeedback',
        ];
        $res = add_moduleinfo($m, get_course($course_id));
        // Leave broken reviewattempt=65536/0 deliberately to verify ordinary quizzes are NOT touched!
        return $DB->get_record('quiz', ['id' => (int)$res->instance], '*', MUST_EXIST);
    };
    $ord_quiz1 = $make_ordinary_quiz("Teacher Midterm $suffix");
    $ord_quiz2 = $make_ordinary_quiz("AI Generated Quiz"); // unmapped lookalike!

    // Scenario 2 & 10 & 11: Dry-run detects ONLY Quiz B; live apply fixes ONLY Quiz B without touching Quiz A/ordinary quizzes/history!
    $dry = quiz_review_service::apply_policy_to_existing_quizzes($course_id, ['dry_run' => true]);
    sq9a_assert($dry['dry_run'] === true
        && $dry['managed_quizzes_found'] === 2
        && $dry['updated_count'] === 1
        && $dry['unchanged_count'] === 1
        && $dry['ordinary_quizzes_untouched_count'] === 2,
        'Scenario 2/11: Dry-run must identify exact 1 needing update, 1 unchanged, and 2 ordinary untouched');
    $qb_after_dry = $DB->get_record('quiz', ['id' => $quizB_id], '*', MUST_EXIST);
    sq9a_assert((int)$qb_after_dry->reviewattempt === 65536, 'Dry-run must NOT mutate database');

    $avail_b_before = $DB->get_field('course_modules', 'availability', ['id' => $quizB_cmid]);
    $applied = quiz_review_service::apply_policy_to_existing_quizzes($course_id, ['dry_run' => false]);
    sq9a_assert($applied['updated_count'] === 1 && $applied['unchanged_count'] === 1, 'Migration must update Quiz B');

    $qb_fixed = $DB->get_record('quiz', ['id' => $quizB_id], '*', MUST_EXIST);
    sq9a_assert((int)$qb_fixed->reviewattempt === 69904
        && (int)$qb_fixed->reviewcorrectness === 4368
        && (int)$qb_fixed->reviewmarks === 4368
        && (int)$qb_fixed->reviewmaxmarks === 4368
        && (int)$qb_fixed->reviewrightanswer === 4368
        && (int)$qb_fixed->reviewspecificfeedback === 4368
        && (int)$qb_fixed->reviewgeneralfeedback === 4368
        && (int)$qb_fixed->reviewoverallfeedback === 4368
        && $DB->get_field('course_modules', 'availability', ['id' => $quizB_cmid]) === $avail_b_before
        && $DB->count_records('studyquestai_responses', ['quizattemptid' => $attB->id]) === 10
        && (int)$DB->get_field('studyquestai_responses', 'flagged', ['quizattemptid' => $attB->id, 'slot_number' => 2]) === 1,
        'Scenario 2/12: Fixed quiz preserves availability, attempt, responses, and flags cleanly');

    // Scenario 10: Repeated migration is idempotent!
    $reapplied = quiz_review_service::apply_policy_to_existing_quizzes($course_id, ['dry_run' => false]);
    sq9a_assert($reapplied['updated_count'] === 0 && $reapplied['unchanged_count'] === 2,
        'Scenario 10: Repeated migration must be idempotent (0 updated)');

    // Scenario 11: Ordinary quizzes remain untouched!
    $ord1_after = $DB->get_record('quiz', ['id' => $ord_quiz1->id], '*', MUST_EXIST);
    $ord2_after = $DB->get_record('quiz', ['id' => $ord_quiz2->id], '*', MUST_EXIST);
    sq9a_assert((int)$ord1_after->reviewattempt === 65536 && (int)$ord1_after->reviewcorrectness === 0
        && (int)$ord2_after->reviewattempt === 65536 && (int)$ord2_after->reviewcorrectness === 0,
        'Scenario 11: Ordinary Moodle quizzes (even lookalike names) must remain completely untouched');
    echo "[PASS] 3. Scenarios 2, 10, 11, 12: Dry-run, idempotent migration, ordinary quiz protection & Step 8 preservation verified\n";

    // Now log in over real HTTP as Student A, Student B, Outsider, and Teacher!
    $cookieA   = sq9a_web_login($CFG->wwwroot, $studA->username, $pw);
    $cookieB   = sq9a_web_login($CFG->wwwroot, $studB->username, $pw);
    $cookieOut = sq9a_web_login($CFG->wwwroot, $studOut->username, $pw);
    $cookieT   = sq9a_web_login($CFG->wwwroot, $teachT->username, $pw);

    // Scenario 6: Start unfinished attempt on Quiz A for Student A -> active attempt MUST NOT reveal right answers/correctness!
    $quizobjA = \mod_quiz\quiz_settings::create((int)$pubA['quiz_id'], (int)$studA->id);
    \core\session\manager::set_user($studA);
    $attA_inprog = quiz_prepare_and_start_new_attempt($quizobjA, 1, null, false, [], [], (int)$studA->id);
    \core\session\manager::set_user($admin);

    $attObjA_prog = \mod_quiz\quiz_attempt::create((int)$attA_inprog->id);
    $optsA_prog = $attObjA_prog->get_display_options(false);
    sq9a_assert($optsA_prog->correctness === 0 && $optsA_prog->marks === 0 && $optsA_prog->rightanswer === 0
        && $optsA_prog->feedback === 0 && $optsA_prog->generalfeedback === 0 && $optsA_prog->overallfeedback === 0,
        'Scenario 6: Unfinished attempt display options must hide correctness, marks, right answers, and feedback');

    $r_inprog_rev = sq9a_web_get($CFG->wwwroot . '/mod/quiz/review.php?attempt=' . $attA_inprog->id, $cookieA);
    sq9a_assert(strpos($r_inprog_rev['url'], '/mod/quiz/attempt.php') !== false
        && strpos($r_inprog_rev['body'], 'Explanation9A_0_UniqueToken') === false,
        'Scenario 6: Visiting review.php for an unfinished attempt redirects away & reveals zero explanations (code='
        . $r_inprog_rev['code'] . ' url=' . $r_inprog_rev['url'] . ' has_expl='
        . (strpos($r_inprog_rev['body'], 'Explanation9A_0_UniqueToken') !== false ? '1' : '0')
        . ' snip=' . mb_substr(trim(strip_tags($r_inprog_rev['body'])), 0, 220) . ')');

    // Submit & finish Student A Attempt 1 cleanly!
    $postA = ['slots' => implode(',', $attObjA_prog->get_slots())];
    foreach ($attObjA_prog->get_slots() as $sno) {
        $qas = $attObjA_prog->get_question_attempt($sno);
        $ord = array_map('intval', explode(',', (string)$qas->get_last_qt_var('_order', '')));
        $ansrows = $DB->get_records('question_answers', ['question' => $qas->get_question_id()], 'fraction DESC, id ASC');
        $right = null;
        foreach ($ansrows as $ar) {
            if ((float)$ar->fraction > 0) {
                $right = (int)$ar->id;
                break;
            }
        }
        $idx = array_search($right, $ord, true);
        $pfx = $qas->get_field_prefix();
        $postA[$pfx . 'answer'] = (string)$idx;
        $postA[$pfx . ':sequencecheck'] = (string)$qas->get_sequence_check_count();
    }
    \core\session\manager::set_user($studA);
    $attObjA_prog->process_submitted_actions(time(), false, $postA);
    $attObjA_prog->process_finish(time(), false, time(), true);
    \core\session\manager::set_user($admin);

    // Scenario 3: Immediate review over REAL HTTP as Student A!
    $r_revA_imm = sq9a_web_get($CFG->wwwroot . '/mod/quiz/review.php?attempt=' . $attA_inprog->id . '&showall=1', $cookieA);
    sq9a_assert($r_revA_imm['code'] === 200
        && strpos($r_revA_imm['url'], '/mod/quiz/review.php') !== false
        && stripos($r_revA_imm['body'], 'Review not permitted') === false
        && stripos($r_revA_imm['body'], 'not allowed to review') === false
        && strpos($r_revA_imm['body'], 'Explanation9A_0_UniqueToken') !== false
        && strpos($r_revA_imm['body'], 'RightAns 0') !== false,
        'Scenario 3: Immediate post-submission HTTP review must succeed with marks, right answer, and feedback visible');

    // Scenario 4 & 5: Beyond immediate period (>120s) with timeclose = 0, and also AFTER_CLOSE!
    $DB->set_field('quiz_attempts', 'timefinish', time() - 3600, ['id' => $attA_inprog->id]);
    $DB->set_field('quiz', 'timeclose', 0, ['id' => $pubA['quiz_id']]);
    $r_revA_later = sq9a_web_get($CFG->wwwroot . '/mod/quiz/review.php?attempt=' . $attA_inprog->id . '&showall=1', $cookieA);
    sq9a_assert($r_revA_later['code'] === 200
        && strpos($r_revA_later['url'], '/mod/quiz/review.php') !== false
        && stripos($r_revA_later['body'], 'Review not permitted') === false
        && strpos($r_revA_later['body'], 'Explanation9A_0_UniqueToken') !== false,
        'Scenario 4 & 5: Later-while-open review (no closing date) must remain accessible over HTTP');

    $DB->set_field('quiz', 'timeclose', time() - 60, ['id' => $pubA['quiz_id']]);
    $r_revA_closed = sq9a_web_get($CFG->wwwroot . '/mod/quiz/review.php?attempt=' . $attA_inprog->id . '&showall=1', $cookieA);
    sq9a_assert($r_revA_closed['code'] === 200
        && strpos($r_revA_closed['body'], 'Explanation9A_0_UniqueToken') !== false,
        'Scenario 4: Review after quiz close date (AFTER_CLOSE) must remain accessible over HTTP');
    $DB->set_field('quiz', 'timeclose', 0, ['id' => $pubA['quiz_id']]);

    // Scenario 7: Cross-student & outsider blocked from Student A's review; teacher allowed; also Student B can review fixed Quiz B!
    $r_B_steals_A = sq9a_web_get($CFG->wwwroot . '/mod/quiz/review.php?attempt=' . $attA_inprog->id, $cookieB);
    sq9a_assert(strpos($r_B_steals_A['body'], 'Explanation9A_0_UniqueToken') === false
        && (stripos($r_B_steals_A['body'], 'belongs to another student') !== false
            || stripos($r_B_steals_A['body'], 'Sorry, you can only review') !== false
            || $r_B_steals_A['code'] >= 400
            || strpos($r_B_steals_A['url'], '/mod/quiz/review.php') === false),
        'Scenario 7: Student B MUST be blocked from reviewing Student A attempt');

    $r_Out_steals_A = sq9a_web_get($CFG->wwwroot . '/mod/quiz/review.php?attempt=' . $attA_inprog->id, $cookieOut);
    sq9a_assert(strpos($r_Out_steals_A['body'], 'Explanation9A_0_UniqueToken') === false,
        'Scenario 7: Non-enrolled user MUST be blocked from reviewing Student A attempt');

    $r_B_own_fixed = sq9a_web_get($CFG->wwwroot . '/mod/quiz/review.php?attempt=' . $attB->id . '&showall=1', $cookieB);
    sq9a_assert($r_B_own_fixed['code'] === 200
        && strpos($r_B_own_fixed['url'], '/mod/quiz/review.php') !== false
        && strpos($r_B_own_fixed['body'], 'Explanation9A_0_UniqueToken') !== false,
        'Scenario 2/3: Student B MUST now review previously-blocked attempt on migrated Quiz B');

    $r_T_inspects_A = sq9a_web_get($CFG->wwwroot . '/mod/quiz/review.php?attempt=' . $attA_inprog->id, $cookieT);
    sq9a_assert($r_T_inspects_A['code'] === 200
        && strpos($r_T_inspects_A['url'], '/mod/quiz/review.php') !== false
        && strpos($r_T_inspects_A['body'], 'RightAns 0') !== false,
        'Scenario 7: Enrolled teacher MUST retain access to inspect Student A attempt review');

    // Verify opt-out still blocks quiz/review access while preserving history, and re-opt-in restores!
    $DB->set_field('studyquestai_optin', 'optin', 0, ['folderid' => $folder_cmid, 'userid' => (int)$studB->id]);
    assessment_service::handle_student_optout($course_id, $folder_cmid, (int)$studB->id);
    $r_B_optout_rev = sq9a_web_get($CFG->wwwroot . '/mod/quiz/review.php?attempt=' . $attB->id, $cookieB);
    sq9a_assert(strpos($r_B_optout_rev['body'], 'Explanation9A_0_UniqueToken') === false,
        'Scenario 7: Opted-out student must remain blocked from reviewing diagnostic quiz');
    $DB->set_field('studyquestai_optin', 'optin', 1, ['folderid' => $folder_cmid, 'userid' => (int)$studB->id]);
    assessment_service::ensure_diagnostic_preparation_started($course_id, $folder_cmid, (int)$studB->id);
    echo "[PASS] 4. Scenarios 3, 4, 5, 6, 7: Real HTTP immediate/open/closed review, active-attempt protection, opt-out guard, cross-student isolation, and teacher access verified\n";

    // Scenario 8 & 9: Teacher UI (analytics.php) + review_settings_api.php permissions, CSRF, cross-course, inheritance!
    $r_analytics_stud = sq9a_web_get($CFG->wwwroot . '/local/studyquestai/analytics.php?courseid=' . $course_id, $cookieA);
    sq9a_assert(strpos($r_analytics_stud['body'], 'Quiz Review Settings') === false,
        'Scenario 9: Student must NOT access analytics.php Quiz Review Settings panel');

    $r_analytics_T = sq9a_web_get($CFG->wwwroot . '/local/studyquestai/analytics.php?courseid=' . $course_id, $cookieT);
    sq9a_assert($r_analytics_T['code'] === 200 && strpos($r_analytics_T['body'], 'Quiz Review Settings') !== false,
        'Scenario 8: Teacher must see Quiz Review Settings section in analytics.php');
    sq9a_assert((bool)preg_match('/name="sesskey"\s+value="([^"]+)"/', $r_analytics_T['body'], $skm),
        'Analytics Quiz Review Settings form must include CSRF sesskey');
    $teach_sesskey = $skm[1];

    // Student POST with forged sesskey attempt -> must NOT alter settings!
    $r_stud_post = sq9a_web_post($CFG->wwwroot . '/local/studyquestai/analytics.php?courseid=' . $course_id, $cookieA, [
        'action' => 'save_review_settings', 'sesskey' => $teach_sesskey, 'allow_attempt_review' => '0',
    ]);
    sq9a_assert(!$DB->record_exists('studyquestai_review_cfg', ['courseid' => $course_id]),
        'Scenario 9: Unauthorized student POST to analytics.php must NOT persist settings');

    // Teacher saves custom config (hide right answer, keep correctness & marks) AND applies to existing!
    $r_teach_save = sq9a_web_post($CFG->wwwroot . '/local/studyquestai/analytics.php?courseid=' . $course_id, $cookieT, [
        'action' => 'save_review_settings', 'sesskey' => $teach_sesskey,
        'allow_attempt_review' => '1', 'show_correctness' => '1', 'show_marks' => '1',
        'show_feedback' => '1', 'submit_mode' => 'save_and_apply',
    ]);
    sq9a_assert($r_teach_save['code'] === 200, 'Teacher POST to analytics.php must succeed, got HTTP ' . $r_teach_save['code']);
    $saved_cfg = quiz_review_service::get_course_settings($course_id);
    sq9a_assert($saved_cfg['show_right_answer'] === false && $saved_cfg['show_correctness'] === true,
        'Scenario 8: Persisted course config must reflect show_right_answer=false');
    sq9a_assert((int)$DB->get_field('quiz', 'reviewrightanswer', ['id' => $pubA['quiz_id']]) === 0
        && (int)$DB->get_field('quiz', 'reviewcorrectness', ['id' => $pubA['quiz_id']]) === 4368,
        'Scenario 8: Teacher save_and_apply must update Quiz A reviewrightanswer=0');

    // Publish doc v2 quiz -> MUST inherit updated course setting (reviewrightanswer=0)!
    $pdf2 = "%PDF-1.4\nStep9A Tree Ensembles v2 $suffix\n%%EOF";
    $qs2 = [];
    for ($i = 0; $i < 10; $i++) {
        $qs2[] = [
            'question' => "Step9A v2 Q{$i} ($suffix)?", 'options' => ["R{$i}", "D1{$i}", "D2{$i}", "D3{$i}"],
            'correct' => 0, 'explanation' => "ExpV2_{$i}", 'topic' => 'Trees', 'subtopic' => 'Boosting',
            'raw_topic' => 'Trees', 'raw_subtopic' => 'Boosting', 'question_type' => 'conceptual',
            'difficulty' => 'easy', 'learning_objective' => "Explain Boosting #{$i}",
            'chunk_id' => 0, 'pages' => [1], 'was_selected' => true, 'quality_score' => 0.9,
            'validation' => ['decision' => 'accept', 'quality_score' => 0.9],
        ];
    }
    $batch2 = question_bank_service::persist_question_batch([
        'course_id' => $course_id, 'folder_id' => $folder_cmid, 'filename' => "LinMod_$suffix.pdf",
        'content_hash' => hash('sha256', $pdf2), 'filesize' => strlen($pdf2),
        'pdf_base64' => base64_encode($pdf2), 'questions' => $qs2,
    ]);
    $pq_v2 = array_map(static fn($q) => array_merge($q, ['correct' => 0]), $batch2['questions']);
    $pubC = assessment_service::publish_student_diagnostic_quiz([
        'user_id' => (int)$studA->id, 'course_id' => $course_id, 'folder_id' => $folder_cmid,
        'document_id' => (int)$batch2['document']['document_id'], 'requested_count' => 10, 'questions' => $pq_v2,
    ]);
    sq9a_assert((int)$DB->get_field('quiz', 'reviewrightanswer', ['id' => $pubC['quiz_id']]) === 0
        && (int)$DB->get_field('quiz', 'reviewcorrectness', ['id' => $pubC['quiz_id']]) === 4368,
        'Scenario 1/8: Future diagnostic quiz must inherit persisted course review setting (show_right_answer=false)');

    // API authorization checks on review_settings_api.php!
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
    $tokS = $make_tok((int)$studA->id);
    $tokT = $make_tok((int)$teachT->id);
    $rapi = $CFG->wwwroot . '/local/studyquestai/review_settings_api.php';

    sq9a_assert(sq9a_http_json($rapi, ['action' => 'get', 'course_id' => $course_id])['code'] === 401, 'Missing token must 401');
    sq9a_assert(sq9a_http_json($rapi, ['action' => 'get', 'course_id' => $course_id, 'token' => $tokS])['code'] === 403, 'Student API get must 403');
    sq9a_assert(sq9a_http_json($rapi, ['action' => 'update', 'course_id' => $course_id, 'show_right_answer' => true, 'token' => $tokS])['code'] === 403, 'Student API update must 403');
    sq9a_assert(sq9a_http_json($rapi, ['action' => 'update', 'course_id' => $other_course_id, 'show_right_answer' => true, 'token' => $tokT])['code'] === 403, 'Cross-course teacher update must 403');

    $r_api_restore = sq9a_http_json($rapi, [
        'action' => 'update', 'course_id' => $course_id, 'show_right_answer' => true,
        'apply_existing' => true, 'token' => $tokT,
    ]);
    sq9a_assert($r_api_restore['code'] === 200
        && $r_api_restore['body']['settings']['show_right_answer'] === true
        && (int)$r_api_restore['body']['apply_report']['updated_count'] === 3,
        'Teacher API update restoring show_right_answer=true must apply to all 3 course diagnostic quizzes');
    echo "[PASS] 5. Scenarios 8 & 9: Teacher UI, API capability/cross-course security, and setting inheritance verified\n";

} finally {
    foreach ($created_tokens as $tid) {
        $DB->delete_records('external_tokens', ['id' => $tid]);
    }
    sq9a_cleanup_course_data($course_id);
    sq9a_cleanup_course_data($other_course_id);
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
// Live Course 2 Fixture Verification (Non-destructive; run AFTER CLI apply)
// =========================================================================
$c2_diag_map = [
    ['assessmentid' => 24, 'quizid' => 74, 'cmid' => 107, 'attemptid' => 36, 'label' => 'Rahul DT #1'],
    ['assessmentid' => 24, 'quizid' => 74, 'cmid' => 107, 'attemptid' => 39, 'label' => 'Rahul DT #2'],
    ['assessmentid' => 25, 'quizid' => 75, 'cmid' => 108, 'attemptid' => 35, 'label' => 'Priya DT #1'],
    ['assessmentid' => 26, 'quizid' => 76, 'cmid' => 110, 'attemptid' => 38, 'label' => 'Rahul SVM #1'],
    ['assessmentid' => 27, 'quizid' => 77, 'cmid' => 111, 'attemptid' => null, 'label' => 'Priya SVM'],
];
foreach ($c2_diag_map as $fx) {
    $ass = $DB->get_record('studyquestai_assessments', ['id' => $fx['assessmentid'], 'courseid' => 2], '*', MUST_EXIST);
    sq9a_assert((int)$ass->quiz_id === $fx['quizid'] && (int)$ass->quiz_cmid === $fx['cmid'],
        "{$fx['label']}: Assessment quiz/cmid mapping must remain intact");
    $qz = $DB->get_record('quiz', ['id' => $fx['quizid'], 'course' => 2], '*', MUST_EXIST);
    sq9a_assert((int)$qz->reviewattempt === 69904
        && (int)$qz->reviewcorrectness === 4368
        && (int)$qz->reviewmarks === 4368
        && (int)$qz->reviewmaxmarks === 4368
        && (int)$qz->reviewspecificfeedback === 4368
        && (int)$qz->reviewgeneralfeedback === 4368
        && (int)$qz->reviewrightanswer === 4368
        && (int)$qz->reviewoverallfeedback === 4368
        && $qz->preferredbehaviour === 'deferredfeedback',
        "{$fx['label']}: Live Course 2 quiz {$fx['quizid']} must match default review policy (69904 / 4368)");

    if ($fx['attemptid'] !== null) {
        $att_obj = \mod_quiz\quiz_attempt::create((int)$fx['attemptid']);
        $stud = $DB->get_record('user', ['id' => $att_obj->get_userid()], '*', MUST_EXIST);
        \core\session\manager::set_user($stud);
        $dopts = $att_obj->get_display_options(true);
        \core\session\manager::set_user($admin);
        sq9a_assert((bool)$dopts->attempt === true
            && $dopts->correctness === 1
            && $dopts->marks === \question_display_options::MARK_AND_MAX
            && $dopts->rightanswer === 1
            && $dopts->feedback === 1
            && $dopts->generalfeedback === 1
            && $dopts->overallfeedback === 1,
            "{$fx['label']}: Attempt {$fx['attemptid']} must allow full review for student");
    }
}
\core\session\manager::set_user($admin);

// Verify Course 2 attempt 37 (Priya SVM inprogress) still keeps active attempt secrets hidden!
$att37 = \mod_quiz\quiz_attempt::create(37);
$priya = $DB->get_record('user', ['id' => 5], '*', MUST_EXIST);
\core\session\manager::set_user($priya);
$opts37 = $att37->get_display_options(false);
\core\session\manager::set_user($admin);
sq9a_assert($opts37->correctness === 0 && $opts37->marks === 0 && $opts37->rightanswer === 0 && $opts37->feedback === 0,
    'Course 2 unfinished Attempt 37 (Priya SVM) MUST still hide answers & correctness');

// Confirm cleanup & Course 2 baselines 100% preserved.
sq9a_assert($DB->count_records('studyquestai_folder') === $baseline_folders
    && $DB->count_records('studyquestai_assessments', ['courseid' => 2]) === $baseline_c2_assessments
    && $DB->count_records('studyquestai_responses', ['courseid' => 2]) === $baseline_c2_responses
    && !$DB->record_exists('course', ['id' => $course_id]),
    'Course 2 assessments, responses, and folders must remain 100% intact after cleanup');

echo "[PASS] 6. Live Course 2 Quizzes 74-77, Attempts 35/36/38/39 review permissions, unfinished Attempt 37 safety & Step 8 preservation verified (c2_responses=$baseline_c2_responses)\n";
echo "ALL LIVE STEP 9A VERIFICATIONS PASSED!\n";
