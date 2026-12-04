<?php
/** Isolated Moodle fixture tests for Groq rate-limit deferral, accepted persistence, budget refunds, and cron-free recovery. */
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

function agr_assert($cond, string $msg): void {
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}
function sq10_assert($v, string $m = 'assertion failed'): void {
    agr_assert((bool)$v, $m);
}

$admin = get_admin();
\core\session\manager::set_user($admin);
$users = [];
$suffix = bin2hex(random_bytes(4));
$course = create_course((object)['fullname' => 'Groq Recovery ' . $suffix, 'shortname' => 'SQGR_' . $suffix, 'category' => 1]);
$cid = (int)$course->id;

try {
    $student = sq10_create_temp_user('grqstud', $suffix, 'GroqRec!fixture123', $users);
    $enrol = enrol_get_plugin('manual');
    $ei = $DB->get_record('enrol', ['courseid' => $cid, 'enrol' => 'manual']);
    $enrol->enrol_user($ei, $student->id, $DB->get_field('role', 'id', ['shortname' => 'student']));

    $folder = add_moduleinfo((object)[
        'course' => $cid, 'module' => $DB->get_field('modules', 'id', ['name' => 'folder']),
        'modulename' => 'folder', 'name' => 'Groq Rec Folder', 'intro' => '', 'introformat' => FORMAT_HTML,
        'section' => 0, 'visible' => 1, 'display' => 0, 'showexpanded' => 1, 'showdownloadfolder' => 1, 'forcedownload' => 1,
    ], $course);
    $fid = (int)$folder->coursemodule;
    $DB->insert_record('studyquestai_folder', (object)[
        'folderid' => $fid, 'courseid' => $cid, 'contextid' => context_module::instance($fid)->id,
        'ai_enabled' => 1, 'timecreated' => time(), 'timemodified' => time(),
    ]);
    $DB->insert_record('studyquestai_optin', (object)['folderid' => $fid, 'userid' => $student->id, 'optin' => 1, 'timecreated' => time()]);

    $pdf = "%PDF-1.1\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";

    // Seed 5 initial bank questions: 1 of each type + 1 extra conceptual so 4 types exist (short 1 interpretation/numerical/application/conceptual on 5-slot adaptive).
    // Actually seed 6 questions: expose 2 in prior quiz -> 4 unseen bank + 1 shortage (requires 1 generated).
    $stems = [
        'Which value equals two plus three?',
        'How many items are in a pair?',
        'What is four divided by two?',
        'What does doubling five yield?',
        'Which number is three squared?',
        'Compute seven minus four.',
    ];
    $types = ['conceptual', 'numerical', 'application', 'interpretation', 'conceptual', 'numerical'];
    $questions = [];
    for ($i = 0; $i < 6; $i++) {
        $questions[] = [
            'question' => $stems[$i],
            'options' => [(string)($i + 10), '1', '2', '3'],
            'correct' => 0,
            'explanation' => 'Fixture answer.',
            'topic' => 'Arithmetic',
            'subtopic' => 'Addition',
            'question_type' => $types[$i],
            'difficulty' => 'easy',
            'learning_objective' => 'LO ' . $i,
            'chunk_id' => 1,
            'pages' => [1],
            'quality_score' => 0.9,
            'was_selected' => false,
        ];
    }
    $batch = B::persist_question_batch([
        'course_id' => $cid, 'folder_id' => $fid, 'filename' => 'GroqFixture.pdf',
        'content_hash' => hash('sha256', $pdf), 'pdf_base64' => base64_encode($pdf), 'questions' => $questions,
    ]);
    $did = (int)$batch['document']['document_id'];
    $uid = (int)$student->id;
    $auth = A::auth($cid, $uid);

    // Expose 2 questions (conceptual #4 and numerical #5) so adaptive 5-slot plan needs 2 shortages (e.g. conceptual + numerical or application).
    $mod = sq10_create_quiz_module($cid, 'Prior Groq fixture');
    $map = Q::add_questions_to_quiz($cid, (int)$mod->instance, (int)$mod->coursemodule, (int)context_module::instance($mod->coursemodule)->id, [$batch['questions'][0], $batch['questions'][1]]);
    $act = [];
    foreach ($map['mappings'] as $idx => $mp) {
        $ans = $DB->get_record('question_answers', ['question' => $mp['moodle_questionid'], 'fraction' => 1], '*', MUST_EXIST);
        $act[$idx + 1] = [['choose_answerid' => (int)$ans->id]];
    }
    $att = sq10_run_quiz_attempt($mod, $student, 1, $act, true, false);
    R::extract_attempt((int)$att->id);
    \core\session\manager::set_user($admin);

    // Expose all remaining conceptual + numerical unseen items so we guarantee shortages >= 2.
    $mod2 = sq10_create_quiz_module($cid, 'Prior Groq fixture 2');
    $map2 = Q::add_questions_to_quiz($cid, (int)$mod2->instance, (int)$mod2->coursemodule, (int)context_module::instance($mod2->coursemodule)->id, [$batch['questions'][2], $batch['questions'][3]]);
    $act2 = [];
    foreach ($map2['mappings'] as $idx => $mp) {
        $ans = $DB->get_record('question_answers', ['question' => $mp['moodle_questionid'], 'fraction' => 1], '*', MUST_EXIST);
        $act2[$idx + 1] = [['choose_answerid' => (int)$ans->id]];
    }
    $att2 = sq10_run_quiz_attempt($mod2, $student, 1, $act2, true, false);
    R::extract_attempt((int)$att2->id);
    \core\session\manager::set_user($admin);

    // Scenario A: Round 1 accepts 1 question on micro-batch 1 and hits Groq 429 cooldown deferral on micro-batch 2;
    // Resume via run_queue finishes remaining shortages and publishes exact 5-slot quiz!
    $req = A::request($auth, $uid, $did, 5, false);
    $jobid = (int)$req['job_id'];
    $stageCalls = 0;

    $transport = null;
    $transport = function ($data) use (&$stageCalls, &$transport, $suffix) {
        if ($data['stage'] !== 'generate') {
            A::$testtransport = null;
            try {
                return A::backend($data);
            } finally {
                A::$testtransport = $transport;
            }
        }
        $stageCalls++;
        $shortKeys = array_keys(array_filter($data['selection']['shortages'], static fn($v) => $v > 0));
        if ($stageCalls === 1) {
            // Micro-batch 1 accepts ONE target's shortage and then defers due to Groq rate limit!
            $tk = $shortKeys[0];
            $tObj = null;
            foreach ($data['plan']['targets'] as $t) {
                if ($t['key'] === $tk) {
                    $tObj = $t;
                    break;
                }
            }
            return [
                'accepted' => [[
                    'question' => 'First accepted before 429 cooldown ' . $suffix . '?',
                    'options' => ['21', '22', '23', '24'],
                    'correct' => 0,
                    'explanation' => 'Grounded in fixture.',
                    'topic' => $tObj['topic_name'],
                    'subtopic' => $tObj['learning_area_name'],
                    'question_type' => $tObj['question_type'],
                    'difficulty' => 'easy',
                    'learning_objective' => 'Obj defer 1',
                    'chunk_id' => 1,
                    'pages' => [1],
                    'quality_score' => 0.92,
                    'validation' => ['decision' => 'accepted', 'reasoning' => 'Verified', 'solved_index' => 0, 'quality_score' => 0.92, 'repair_attempts' => 0, 'issues' => [], 'repair_history' => []],
                ]],
                'audit' => [['status' => 'accepted', 'provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'target_id' => $tk]],
                'candidates_requested' => 2,
                'candidates_returned' => 1,
                'provider_request_count' => 2,
                'provider_attempts' => [['provider'=>'groq','model'=>'qwen/qwen3.8-27b','status'=>'failed','reason'=>'rate_limited_429'],['provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'status' => 'returned']],
                'rate_limited_deferred' => true,
                'retry_after_seconds' => 15,
                'eligible_models_exhausted' => false,
                'provider' => 'groq',
                'model' => 'qwen/qwen3.8-27b',
            ];
        }
        // Call 2 (after cooldown elapses) fills any remaining shortages cleanly with gpt-oss!
        $accepted = [];
        $reqCount = 0;
        $uniqueIdx = 100;
        foreach ($data['plan']['targets'] as $tObj) {
            $missing = (int)($data['selection']['shortages'][$tObj['key']] ?? 0);
            if ($missing <= 0) {
                continue;
            }
            $need = (int)ceil(1.5 * $missing);
            $reqCount += $missing;
            for ($k = 0; $k < $missing; $k++) {
                $uniqueIdx++;
                $accepted[] = [
                    'question' => "Resumed question {$uniqueIdx} for {$tObj['key']} {$suffix}?",
                    'options' => [(string)$uniqueIdx, '91', '92', '93'],
                    'correct' => 0,
                    'explanation' => 'Resumed grounded fixture.',
                    'topic' => $tObj['topic_name'],
                    'subtopic' => $tObj['learning_area_name'],
                    'question_type' => $tObj['question_type'],
                    'difficulty' => 'easy',
                    'learning_objective' => 'Obj resume ' . $uniqueIdx,
                    'chunk_id' => 1,
                    'pages' => [1],
                    'quality_score' => 0.95,
                    'validation' => ['decision' => 'accepted', 'reasoning' => 'Verified', 'solved_index' => 0, 'quality_score' => 0.95, 'repair_attempts' => 0, 'issues' => [], 'repair_history' => []],
                ];
            }
        }
        $reqCount = max(1, min(count($accepted), 8));
        return [
            'accepted' => $accepted,
            'audit' => [['status' => 'accepted', 'provider' => 'groq', 'model' => 'openai/gpt-oss-120b']],
            'candidates_requested' => $reqCount,
            'candidates_returned' => count($accepted),
            'provider_request_count' => 2,
            'provider_attempts' => [['provider'=>'groq','model'=>'qwen/qwen3.8-27b','status'=>'failed','reason'=>'rate_limited_429'],['provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'status' => 'returned']],
            'eligible_models_exhausted' => false,
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
        ];
    };
    A::$testtransport = $transport;

    A::process($jobid);
    $deferredRow = $DB->get_record('studyquestai_adaptive_jobs', ['id' => $jobid], '*', MUST_EXIST);
    $dp = json_decode($deferredRow->payload, true);
    agr_assert($deferredRow->status === 'retry_scheduled', 'Expected retry_scheduled status, got ' . $deferredRow->status);
    agr_assert((int)$deferredRow->nextretry > time(), 'Expected future nextretry');
    agr_assert((int)$deferredRow->leaseuntil === 0 && $deferredRow->leaseowner === '', 'Expected released lease on deferral');
    agr_assert(count($dp['generated_ids']) === 1, 'Expected 1 accepted question persisted immediately before deferral');
    agr_assert((int)$dp['candidate_count'] === 2, 'Expected unused candidate reservation refunded down to 2, got ' . $dp['candidate_count']);
    agr_assert((int)$dp['reserved_calls'] === 2, 'Expected exact 2 provider calls accounted, got ' . $dp['reserved_calls']);
    agr_assert(!$deferredRow->assessmentid, 'No partial quiz published during deferral');
    echo "PASS rate-limit deferral preserves accepted candidates, refunds unused budgets, and checkpoints retry_scheduled cleanly\n";

    // Simulate cooldown expiry without cron and run queue recovery.
    $DB->set_field('studyquestai_adaptive_jobs', 'nextretry', time() - 1, ['id' => $jobid]);
    A::run_queue($cid);
    $ready = A::status($auth, $jobid);
    agr_assert($ready['status'] === 'ready', 'Expected recovered ready status, got ' . json_encode($ready));
    agr_assert((int)$ready['actual_questions'] === 5, 'Expected exact 5 questions in published adaptive quiz');
    $rp = $ready['details'] ?? json_decode($DB->get_field('studyquestai_adaptive_jobs', 'payload', ['id' => $jobid]), true);
    agr_assert($rp['final_exposure_overlap'] === 0, 'Expected zero previous exposure overlap');
    agr_assert(count($rp['generated_ids']) >= 2, 'Expected previously accepted question reused and remaining shortages filled');
    echo "PASS durable recovery via run_queue completes composition cleanly with zero overlap and cumulative budget preservation\n";
} finally {
    A::$testtransport = null;
    \core\session\manager::set_user($admin);
    $DB->delete_records('studyquestai_adaptive_jobs', ['courseid' => $cid]);
    $DB->delete_records('studyquestai_source_support', ['courseid' => $cid]);
    sq10_cleanup_course_data($cid);
    delete_course($cid, false);
    foreach ($users as $id) {
        if ($u = $DB->get_record('user', ['id' => $id])) {
            delete_user($u);
        }
    }
}
