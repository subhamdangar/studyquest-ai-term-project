<?php
/** Isolated Python-PHP end-to-end tests for Step 12 interrupted validation recovery, post-final-round deferral, and strict budget guards. */
$port = (int)($argv[1] ?? 0);
$control = $argv[2] ?? '';
if ($port < 1024 || $port === 5001 || !is_file($control)) {
    throw new RuntimeException('Provide a dedicated fixture server port and scenario file');
}
$mockurl = 'http://127.0.0.1:' . $port;
putenv('STUDYQUESTAI_FLASK_URL=' . $mockurl);
define('CLI_SCRIPT', true);
require_once(__DIR__ . '/../../../config.php');
foreach (['/course/lib.php', '/course/modlib.php', '/user/lib.php', '/mod/quiz/lib.php', '/mod/quiz/locallib.php', '/question/engine/lib.php', '/local/studyquestai/lib.php'] as $f) {
    require_once($CFG->dirroot . $f);
}
require_once(__DIR__ . '/fixtures/mastery_live_helpers.php');

use local_studyquestai\local\adaptive_service as A;
use local_studyquestai\local\question_bank_service as B;
use local_studyquestai\local\quiz_mapper as Q;
use local_studyquestai\local\response_service as R;

function vr_assert($cond, string $msg): void {
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}
function sq10_assert($v, string $m = 'assertion failed'): void {
    vr_assert((bool)$v, $m);
}

if (STUDYQUESTAI_FLASK_URL !== $mockurl || json_decode(file_get_contents($mockurl . '/fixture-identity'), true) !== ['mock_provider' => true]) {
    throw new RuntimeException('Aborting before database setup: isolated mock backend required');
}

$admin = get_admin();
\core\session\manager::set_user($admin);
$users = [];
$suffix = bin2hex(random_bytes(4));
$course = create_course((object)['fullname' => 'ValRecovery ' . $suffix, 'shortname' => 'SQVR_' . $suffix, 'category' => 1]);
$cid = (int)$course->id;

try {
    $source = $DB->get_record('studyquestai_documents', ['id' => 204, 'courseid' => 2], '*', MUST_EXIST);
    $archive = \local_studyquestai\local\source_support_service::archive($source);
    $pdf = base64_decode($archive['pdf_base64'], true);
    $snap = \local_studyquestai\local\recommendation_service::snapshot(2, 469, 204);
    $basequestions = [];
    foreach (A::inventory($snap) as $q) {
        if (!in_array($q['unavailable_reason'], [null, 'previously_exposed'], true)) {
            continue;
        }
        $q = array_intersect_key($q, array_flip(['question', 'options', 'correct', 'explanation', 'difficulty', 'question_type', 'learning_objective', 'chunk_id', 'pages', 'quality_score']));
        $basequestions[] = $q + ['topic' => 'KNN', 'subtopic' => 'KNN Classification and Regression', 'was_selected' => false];
    }

    $enrol = enrol_get_plugin('manual');
    $ei = $DB->get_record('enrol', ['courseid' => $cid, 'enrol' => 'manual']);
    $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);

    $seed_student_14plus1 = function (string $prefix) use (&$users, $cid, $course, $suffix, $enrol, $ei, $roleid, $pdf, $basequestions, $admin) {
        global $DB;
        $u = sq10_create_temp_user($prefix, $suffix, 'ValRec!fixture123', $users);
        $enrol->enrol_user($ei, $u->id, $roleid);
        $folder = add_moduleinfo((object)[
            'course' => $cid, 'module' => $DB->get_field('modules', 'id', ['name' => 'folder']),
            'modulename' => 'folder', 'name' => 'VR Folder ' . $prefix, 'intro' => '', 'introformat' => FORMAT_HTML,
            'section' => 0, 'visible' => 1, 'display' => 0, 'showexpanded' => 1, 'showdownloadfolder' => 1, 'forcedownload' => 1,
        ], $course);
        $fid = (int)$folder->coursemodule;
        $DB->insert_record('studyquestai_folder', (object)[
            'folderid' => $fid, 'courseid' => $cid, 'contextid' => context_module::instance($fid)->id,
            'ai_enabled' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->insert_record('studyquestai_optin', (object)['folderid' => $fid, 'userid' => $u->id, 'optin' => 1, 'timecreated' => time()]);
        $studentpdf = $pdf . "\n% " . $prefix;
        $batch = B::persist_question_batch([
            'course_id' => $cid, 'folder_id' => $fid, 'filename' => "KNN_{$prefix}.pdf",
            'content_hash' => hash('sha256', $studentpdf), 'pdf_base64' => base64_encode($studentpdf), 'questions' => $basequestions,
        ]);
        $did = (int)$batch['document']['document_id'];
        $uid = (int)$u->id;
        $auth = A::auth($cid, $uid);
        $mod = sq10_create_quiz_module($cid, 'Diagnostic ' . $prefix);
        $map = Q::add_questions_to_quiz($cid, (int)$mod->instance, (int)$mod->coursemodule, (int)context_module::instance($mod->coursemodule)->id, [$batch['questions'][0]]);
        $answer = $DB->get_record('question_answers', ['question' => $map['mappings'][0]['moodle_questionid'], 'fraction' => 1], '*', MUST_EXIST);
        $attempt = sq10_run_quiz_attempt($mod, $u, 1, [1 => [['choose_answerid' => (int)$answer->id]]], true, false);
        R::extract_attempt((int)$attempt->id);
        \core\session\manager::set_user($admin);
        \local_studyquestai\local\mastery_service::refresh($cid, $uid, 'fixture', true);

        $preview = A::preview($auth, $uid, $did, 15);
        $selected = $preview['selection']['selected'];
        vr_assert(count($selected) === 15, 'Fixture seed must cover 15 slots');
        $remove = null;
        $keep = [];
        foreach ($selected as $q) {
            if ($remove === null && $q['question_type'] === 'numerical') {
                $remove = $q['target'];
                continue;
            }
            $keep[] = $q['qversionid'];
        }
        $keep[] = $DB->get_field('studyquestai_questions', 'current_versionid', ['id' => $batch['questions'][0]['question_id']], MUST_EXIST);
        [$sql, $args] = $DB->get_in_or_equal($keep, SQL_PARAMS_QM, 'unused', false);
        $DB->set_field_select('studyquestai_doc_questions', 'assoc_status', 'inactive', "documentid=? AND qversionid $sql", array_merge([$did], $args));
        $preview2 = A::preview($auth, $uid, $did, 15);
        vr_assert(count($preview2['selection']['selected']) === 14 && array_filter($preview2['selection']['shortages']) === [$remove => 1], 'Expected 14+1 setup');
        return [$u, $auth, $did, $remove];
    };

    // =========================================================================
    // 1. Job 225 exact reproduction: post-final-round (round=2/2) repair + dedup deferral & recovery
    // =========================================================================
    [$u1, $auth1, $did1, $target1] = $seed_student_14plus1('postfinal');
    file_put_contents($control, 'vrec_postfinal_dedup');
    $req1 = A::request($auth1, (int)$u1->id, $did1, 15, false);
    $id1 = (int)$req1['job_id'];
    A::process($id1);
    $row1 = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id1], '*', MUST_EXIST);
    $p1 = json_decode($row1->payload, true);
    vr_assert($row1->status === 'retry_scheduled', 'Expected post-round-2 deferral retry_scheduled, got ' . $row1->status . ': ' . ($p1['message'] ?? ''));
    vr_assert(!$row1->assessmentid, 'No partial quiz during post-final deferral');
    vr_assert((int)$p1['round'] === 2 && (int)$p1['candidate_count'] === 4, 'Expected round=2 and candidate_count=4');
    vr_assert((int)$p1['reserved_calls'] === 6, 'Expected 6 exact provider calls before proactive dedup defer, got ' . $p1['reserved_calls']);
    vr_assert(count($p1['pending_candidates'] ?? []) === 1, 'Expected 1 pending candidate preserved');
    vr_assert($p1['pending_candidates'][0]['stage'] === 'needs_dedup', 'Expected stage=needs_dedup preserved, got ' . ($p1['pending_candidates'][0]['stage'] ?? 'null'));
    vr_assert((int)$p1['pending_candidates'][0]['repair_attempts'] === 1, 'Expected repair_attempts=1 preserved');
    vr_assert(empty($p1['generated_ids']), 'Pending candidate must NOT enter bank before dedup completes');

    // Resume via queue after simulated worker restart + cooldown expiry (cron-free run_queue).
    file_put_contents($control, 'resume:vrec_dedup_only');
    $DB->set_field('studyquestai_adaptive_jobs', 'nextretry', time() - 1, ['id' => $id1]);
    A::run_queue($cid);
    $row1b = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id1], '*', MUST_EXIST);
    $p1b = json_decode($row1b->payload, true);
    vr_assert($row1b->status === 'ready', 'Expected ready after post-final dedup recovery, got ' . $row1b->status . ': ' . ($p1b['message'] ?? '') . ' PAYLOAD=' . json_encode(['round'=>$p1b['round'],'generated'=>$p1b['generated_ids'],'rounds'=>$p1b['supply_rounds'],'audit'=>$p1b['audit'],'freshness'=>$p1b['selection']['freshness_counts']??null,'usage'=>$p1b['usage']]));
    vr_assert((int)$p1b['round'] === 2 && (int)$p1b['candidate_count'] === 4, 'Resume MUST NOT consume another round or candidate slot');
    vr_assert(count($p1b['usage']) === 3 && (int)$p1b['reserved_calls'] === array_sum(array_map('count', $p1b['usage'])) && (int)$p1b['reserved_calls'] >= 7, 'Expected exact cumulative dedup call reconciliation, got ' . $p1b['reserved_calls']);
    vr_assert(empty($p1b['pending_candidates']), 'Expected pending_candidates cleared after acceptance');
    $a1 = $DB->get_record('studyquestai_assessments', ['id' => $row1b->assessmentid], '*', MUST_EXIST);
    vr_assert((int)$a1->bank_reused_count === 14 && (int)$a1->generated_count === 1 && (int)$a1->actual_count === 15, 'Expected exact 14+1=15 publication');
    vr_assert($DB->count_records('quiz_slots', ['quizid' => $a1->quiz_id]) === 15, 'Expected 15 native quiz slots');
    vr_assert($p1b['final_exposure_overlap'] === 0, 'Expected zero prior exposure overlap');
    foreach ($p1b['usage'] as $st) {
        foreach ($st as $att) {
            vr_assert($att['provider'] === 'groq', 'Expected Groq-only execution');
        }
    }
    A::process($id1);
    vr_assert($DB->count_records('studyquestai_assessments', ['job_id' => 'adaptive_' . $id1]) === 1, 'Expected idempotent single assessment');
    echo "PASS job225 post-final-round repair & dedup deferral recovers to 15/15 without regeneration\n";

    // =========================================================================
    // 2. Round 1 validation 429 deferral -> resumes validation ONLY without touching Round 2
    // =========================================================================
    [$u2, $auth2, $did2, $target2] = $seed_student_14plus1('r1val');
    file_put_contents($control, 'validationdefer');
    $req2 = A::request($auth2, (int)$u2->id, $did2, 15, false);
    $id2 = (int)$req2['job_id'];
    A::process($id2);
    $row2 = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id2], '*', MUST_EXIST);
    $p2 = json_decode($row2->payload, true);
    vr_assert($row2->status === 'retry_scheduled' && (int)$p2['round'] === 1 && (int)$p2['candidate_count'] === 2 && (int)$p2['reserved_calls'] === 3, 'Expected Round 1 validation deferral');
    vr_assert(count($p2['pending_candidates']) === 1 && $p2['pending_candidates'][0]['stage'] === 'needs_validation', 'Expected pending candidate at needs_validation');

    file_put_contents($control, 'resume:vrec_accept_no_regen');
    $DB->set_field('studyquestai_adaptive_jobs', 'nextretry', time() - 1, ['id' => $id2]);
    A::run_queue($cid);
    $row2b = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id2], '*', MUST_EXIST);
    $p2b = json_decode($row2b->payload, true);
    vr_assert($row2b->status === 'ready', 'Expected Round 1 pending validation recovery to publish cleanly');
    vr_assert((int)$p2b['round'] === 1 && (int)$p2b['candidate_count'] === 2, 'Expected round=1 and candidate_count=2 preserved without regeneration');
    vr_assert((int)$p2b['reserved_calls'] === 4, 'Expected 1 validation call (total 4)');
    echo "PASS Round 1 validation 429 deferral resumes cleanly without Round 2 regeneration\n";

    // =========================================================================
    // 3. Interrupted repair -> resumed candidate confirmed semantic duplicate -> replaced in Round 2
    // =========================================================================
    [$u3, $auth3, $did3, $target3] = $seed_student_14plus1('reprej');
    file_put_contents($control, 'resume:vrec_repair_reject_then_replace');
    $req3 = A::request($auth3, (int)$u3->id, $did3, 15, false);
    $id3 = (int)$req3['job_id'];
    A::process($id3);
    $row3 = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id3], '*', MUST_EXIST);
    $p3 = json_decode($row3->payload, true);
    vr_assert($row3->status === 'retry_scheduled' && $p3['pending_candidates'][0]['stage'] === 'needs_repair', 'Expected interrupted repair checkpoint');

    file_put_contents($control, 'resume:vrec_dup_reject_then_ok');
    $DB->set_field('studyquestai_adaptive_jobs', 'nextretry', time() - 1, ['id' => $id3]);
    A::run_queue($cid);
    $row3b = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id3], '*', MUST_EXIST);
    $p3b = json_decode($row3b->payload, true);
    vr_assert($row3b->status === 'ready', 'Expected rejected repaired candidate to trigger Round 2 replacement and publish');
    vr_assert((int)$p3b['round'] === 2 && count($p3b['generated_ids']) === 1, 'Expected exactly 1 non-duplicate question persisted (rejected duplicate excluded)');
    vr_assert($DB->count_records('quiz_slots', ['quizid' => $DB->get_field('studyquestai_assessments', 'quiz_id', ['id' => $row3b->assessmentid])]) === 15, 'Expected 15 slots');
    echo "PASS interrupted repair resumes, rejects semantic duplicate, and publishes clean Round 2 replacement\n";

    // =========================================================================
    // 4. Exhaustion safeguards: daily quota, provider calls, and cumulative execution time
    // =========================================================================
    // 4a. Daily quota stops immediately without 6 deferral loops.
    [$u4, $auth4, $did4, $target4] = $seed_student_14plus1('dailyq');
    file_put_contents($control, 'resume:vrec_daily_quota');
    $req4 = A::request($auth4, (int)$u4->id, $did4, 15, false);
    $id4 = (int)$req4['job_id'];
    A::process($id4);
    $row4 = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id4], '*', MUST_EXIST);
    $p4 = json_decode($row4->payload, true);
    vr_assert($row4->status === 'failed' && !$row4->assessmentid && str_contains(strtolower($p4['message'] ?? ''), 'daily quota'), 'Expected immediate daily quota stop: ' . ($p4['message'] ?? ''));

    // 4b. Provider call exhaustion during deferred recovery terminates cleanly without resetting budget.
    [$u5, $auth5, $did5, $target5] = $seed_student_14plus1('callcap');
    $savedpol = get_config('local_studyquestai', 'adaptive_course_' . $cid);
    $cfg5 = A::config($cid);
    $cfg5['supply']['provider_calls'] = 3;
    set_config('adaptive_course_' . $cid, json_encode($cfg5), 'local_studyquestai');
    file_put_contents($control, 'resume:validationdefer');
    $req5 = A::request($auth5, (int)$u5->id, $did5, 15, false);
    $id5 = (int)$req5['job_id'];
    A::process($id5);
    $row5 = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id5], '*', MUST_EXIST);
    $p5 = json_decode($row5->payload, true);
    vr_assert($row5->status === 'failed' && !$row5->assessmentid && (int)$p5['reserved_calls'] === 3 && str_contains(strtolower($p5['message'] ?? ''), 'provider call budget'), 'Expected clean provider call budget stop, got ' . $row5->status . ': ' . ($p5['message'] ?? ''));

    // 4c. Cumulative active execution time (external_seconds_used) is preserved across deferral and stops at max_seconds.
    [$u6, $auth6, $did6, $target6] = $seed_student_14plus1('timecap');
    $cfg6 = A::config($cid);
    $cfg6['supply']['provider_calls'] = 48;
    $cfg6['supply']['max_seconds'] = 10;
    set_config('adaptive_course_' . $cid, json_encode($cfg6), 'local_studyquestai');
    file_put_contents($control, 'resume:validationdefer');
    $req6 = A::request($auth6, (int)$u6->id, $did6, 15, false);
    $id6 = (int)$req6['job_id'];
    A::process($id6);
    $row6 = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id6], '*', MUST_EXIST);
    $p6 = json_decode($row6->payload, true);
    vr_assert($row6->status === 'retry_scheduled' && isset($p6['external_seconds_used']) && (float)$p6['external_seconds_used'] > 0.0, 'Expected cumulative external_seconds_used tracked on deferral');
    $p6['external_seconds_used'] = 10.0;
    $DB->set_field('studyquestai_adaptive_jobs', 'payload', A::json($p6), ['id' => $id6]);
    $DB->set_field('studyquestai_adaptive_jobs', 'nextretry', time() - 1, ['id' => $id6]);
    A::run_queue($cid);
    $row6b = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $id6], '*', MUST_EXIST);
    $p6b = json_decode($row6b->payload, true);
    vr_assert($row6b->status === 'insufficient_supply' && !$row6b->assessmentid && str_contains(strtolower($p6b['message'] ?? ''), 'execution time'), 'Expected clean execution-time exhaustion stop');
    echo "PASS daily quota, provider-call exhaustion, and cumulative execution-time bounds verified\n";
    echo "ALL STEP 12 VALIDATION RECOVERY CHECKS PASSED\n";
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . ' at ' . $e->getTraceAsString() . PHP_EOL);
    throw $e;
} finally {
    A::$testtransport = null;
    if (isset($savedpol) && $savedpol !== false) {
        set_config('adaptive_course_' . $cid, $savedpol, 'local_studyquestai');
    } else {
        unset_config('adaptive_course_' . $cid, 'local_studyquestai');
    }
    \core\session\manager::set_user($admin);
    $DB->delete_records('studyquestai_adaptive_jobs', ['courseid' => $cid]);
    $DB->delete_records('studyquestai_source_support', ['courseid' => $cid]);
    $DB->delete_records_select('task_adhoc', "component = 'local_studyquestai' AND customdata = ?", [json_encode(['courseid' => $cid])]);
    sq10_cleanup_course_data($cid);
    delete_course($cid, false);
    foreach ($users as $id) {
        if ($u = $DB->get_record('user', ['id' => $id])) {
            delete_user($u);
        }
    }
}
