<?php
/**
 * Authenticated Teacher Question Review, AI Reevaluation & Regrading API endpoint (Steps 9D–9G).
 *
 * Actions (via JSON body `action` or query `?action=`):
 *   - list_reviews          (GET/POST, requires reviewchallenges)
 *   - get_review_detail     (GET/POST, requires reviewchallenges)
 *   - preview_impact        (GET/POST, requires reviewchallenges)
 *   - unconfirmed_flags     (GET/POST, requires reviewchallenges)
 *   - promote_flags         (POST, requires reviewchallenges + sesskey)
 *   - dismiss_flag_teacher  (POST, requires reviewchallenges + sesskey)
 *   - start_ai_review       (POST, requires reviewchallenges + sesskey)
 *   - save_ai_review        (POST, requires reviewchallenges + sesskey/token — FastAPI callback)
 *   - apply_teacher_decision (POST, requires reviewchallenges + managequestionbank + sesskey)
 *   - rerun_regrade         (POST, requires reviewchallenges + managequestionbank + sesskey)
 *
 * @package    local_studyquestai
 */

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once('../../config.php');

use local_studyquestai\local\auth_helper;
use local_studyquestai\local\challenge_service;
use local_studyquestai\local\investigation_queue_service;
use local_studyquestai\local\question_correction_service;
use local_studyquestai\local\quiz_review_service;
use local_studyquestai\local\regrading_service;

header('Content-Type: application/json');

try {
    $raw = file_get_contents('php://input');
    $data = [];
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Invalid JSON body', 400);
        }
        $data = $decoded;
    }

    $action = strtolower(trim((string)($data['action'] ?? ($_GET['action'] ?? 'list_reviews'))));
    $course_id = (int)($data['course_id'] ?? ($_GET['course_id'] ?? 0));
    $qreview_id = (int)($data['qreview_id'] ?? ($_GET['qreview_id'] ?? 0));

    if ($course_id <= 0 && $qreview_id > 0) {
        $course_id = (int)$DB->get_field('studyquestai_qreviews', 'courseid', ['id' => $qreview_id]);
    }

    $read_actions = [
        'list_reviews',
        'get_review_detail',
        'preview_impact',
        'unconfirmed_flags',
        'queue_status',
        'get_investigation_settings',
    ];
    $write_bank_actions = [
        'apply_teacher_decision',
        'rerun_regrade',
        'save_investigation_settings',
    ];
    $require_sesskey = !in_array($action, $read_actions, true);
    $caps = ['local/studyquestai:reviewchallenges'];
    if (in_array($action, $write_bank_actions, true)) {
        $caps[] = 'local/studyquestai:managequestionbank';
    }

    $auth = auth_helper::authenticate_request($course_id, $data, $caps, $require_sesskey);

    if ($action === 'list_reviews') {
        $filters = [
            'status'          => $data['status'] ?? ($_GET['status'] ?? ''),
            'document_id'     => $data['document_id'] ?? ($_GET['document_id'] ?? 0),
            'ai_verdict'      => $data['ai_verdict'] ?? ($_GET['ai_verdict'] ?? ''),
            'defect_category' => $data['defect_category'] ?? ($_GET['defect_category'] ?? ''),
            'reason'          => $data['reason'] ?? ($_GET['reason'] ?? ''),
            'regrading_status'=> $data['regrading_status'] ?? ($_GET['regrading_status'] ?? ''),
            'topic'           => $data['topic'] ?? ($_GET['topic'] ?? ''),
            'min_challenges'  => $data['min_challenges'] ?? ($_GET['min_challenges'] ?? 0),
            'sort'            => $data['sort'] ?? ($_GET['sort'] ?? 'priority'),
        ];
        echo json_encode(challenge_service::list_teacher_reviews($course_id, $filters));
        exit;
    }

    if ($action === 'get_review_detail') {
        if ($qreview_id <= 0) {
            throw new InvalidArgumentException('qreview_id is required', 400);
        }
        echo json_encode(challenge_service::get_review_detail($course_id, $qreview_id));
        exit;
    }

    if ($action === 'preview_impact') {
        if ($qreview_id <= 0) {
            throw new InvalidArgumentException('qreview_id is required', 400);
        }
        $cand = is_array($data['candidate'] ?? null) ? $data['candidate'] : null;
        if ($cand === null && (isset($data['correct']) || isset($data['accepted_answer_indices']))) {
            $cand = [
                'question'                => $data['question'] ?? null,
                'options'                 => $data['options'] ?? null,
                'correct'                 => $data['correct'] ?? null,
                'accepted_answer_indices' => $data['accepted_answer_indices'] ?? null,
            ];
        }
        echo json_encode(regrading_service::compute_impact_preview($course_id, $qreview_id, $cand));
        exit;
    }

    if ($action === 'unconfirmed_flags') {
        echo json_encode([
            'status'  => 'ok',
            'course_id' => $course_id,
            'flags'   => challenge_service::list_unconfirmed_flagged_reports($course_id),
        ]);
        exit;
    }

    if ($action === 'promote_flags') {
        $response_ids = $data['response_ids'] ?? [];
        if (!is_array($response_ids) || empty($response_ids)) {
            throw new InvalidArgumentException('response_ids array is required', 400);
        }
        $note = (string)($data['note'] ?? '');
        $res = challenge_service::promote_flagged_responses($course_id, $auth->userid, $response_ids, $note);

        if (!empty($data['auto_trigger_ai']) && !empty($res['promoted'])) {
            $rids = array_values(array_unique(array_filter(array_map(
                static fn($pr) => (int)($pr['qreview_id'] ?? 0),
                $res['promoted']
            ))));
            if (!empty($rids)) {
                try {
                    if (!empty($data['sync_ai'])) {
                        foreach ($rids as $rid) {
                            question_correction_service::dispatch_ai_investigation($course_id, $rid, true, $auth->userid);
                        }
                    } else {
                        $res['queue_batch'] = investigation_queue_service::enqueue_bulk(
                            $course_id,
                            $rids,
                            $auth->userid,
                            'auto_teacher_promote',
                            ['mode' => 'bulk_selected']
                        );
                    }
                } catch (Throwable $e) {
                    $res['ai_dispatch_warnings'][] = $e->getMessage();
                }
            }
        }
        echo json_encode($res);
        exit;
    }

    if ($action === 'queue_status') {
        echo json_encode([
            'status'    => 'ok',
            'course_id' => $course_id,
            'telemetry' => investigation_queue_service::get_queue_telemetry($course_id),
            'summary'   => challenge_service::get_teacher_dashboard_summary($course_id),
        ]);
        exit;
    }

    if ($action === 'queue_selected') {
        $qreview_ids = $data['qreview_ids'] ?? [];
        if (!is_array($qreview_ids) || empty($qreview_ids)) {
            throw new InvalidArgumentException('qreview_ids array is required', 400);
        }
        echo json_encode(investigation_queue_service::enqueue_bulk(
            $course_id,
            $qreview_ids,
            $auth->userid,
            'manual_bulk',
            [
                'mode'               => 'bulk_selected',
                'allow_reinvestigate'=> !empty($data['allow_reinvestigate']),
                'dispatch_worker'    => !array_key_exists('dispatch_worker', $data) || !empty($data['dispatch_worker']),
            ]
        ));
        exit;
    }

    if ($action === 'queue_all_pending') {
        echo json_encode(investigation_queue_service::enqueue_all_pending(
            $course_id,
            $auth->userid,
            [
                'dispatch_worker' => !array_key_exists('dispatch_worker', $data) || !empty($data['dispatch_worker']),
            ]
        ));
        exit;
    }

    if ($action === 'retry_failed') {
        $qreview_ids = is_array($data['qreview_ids'] ?? null) ? $data['qreview_ids'] : [];
        echo json_encode(investigation_queue_service::retry_failed(
            $course_id,
            $qreview_ids,
            $auth->userid,
            [
                'dispatch_worker' => !array_key_exists('dispatch_worker', $data) || !empty($data['dispatch_worker']),
            ]
        ));
        exit;
    }

    if ($action === 'process_queue') {
        echo json_encode(investigation_queue_service::process_queue([
            'course_id'    => $course_id,
            'max_jobs'     => !empty($data['max_jobs']) ? (int)$data['max_jobs'] : 15,
            'sync'         => !empty($data['sync']),
            'worker_label' => 'api_user:' . $auth->userid,
        ]));
        exit;
    }

    if ($action === 'get_investigation_settings') {
        echo json_encode([
            'status'    => 'ok',
            'course_id' => $course_id,
            'settings'  => quiz_review_service::get_course_settings($course_id),
            'telemetry' => investigation_queue_service::get_queue_telemetry($course_id),
        ]);
        exit;
    }

    if ($action === 'save_investigation_settings') {
        $queue_backlog = !empty($data['queue_existing_backlog']);
        echo json_encode(investigation_queue_service::save_investigation_settings(
            $course_id,
            $data,
            $auth->userid,
            $queue_backlog,
            ['dispatch_worker' => !array_key_exists('dispatch_worker', $data) || !empty($data['dispatch_worker'])]
        ));
        exit;
    }

    if ($action === 'dismiss_flag_teacher') {
        $resp_id = (int)($data['response_id'] ?? 0);
        $qatt_id = (int)($data['question_attempt_id'] ?? 0);
        $quiz_attempt_id = (int)($data['quiz_attempt_id'] ?? 0);
        if ($resp_id > 0) {
            $resp = $DB->get_record('studyquestai_responses', ['id' => $resp_id, 'courseid' => $course_id], '*', MUST_EXIST);
            $qatt_id = (int)$resp->questionattemptid;
            $quiz_attempt_id = (int)$resp->quizattemptid;
        } elseif ($qatt_id > 0 && $quiz_attempt_id <= 0) {
            $qatt_rec = $DB->get_record_sql(
                "SELECT qa.id AS quizattemptid
                   FROM {question_attempts} qatt
                   JOIN {quiz_attempts} qa ON qa.uniqueid = qatt.questionusageid
                  WHERE qatt.id = ?",
                [$qatt_id],
                MUST_EXIST
            );
            $quiz_attempt_id = (int)$qatt_rec->quizattemptid;
        }
        if ($quiz_attempt_id <= 0 || $qatt_id <= 0) {
            throw new InvalidArgumentException('response_id or (quiz_attempt_id + question_attempt_id) is required', 400);
        }
        echo json_encode(challenge_service::dismiss_flag_as_revisit(
            $course_id,
            $auth->userid,
            $quiz_attempt_id,
            $qatt_id,
            true,
            true
        ));
        exit;
    }

    if ($action === 'start_ai_review') {
        if ($qreview_id <= 0) {
            throw new InvalidArgumentException('qreview_id is required', 400);
        }
        $sync = !empty($data['sync']);
        $force = !empty($data['force_restart']);
        echo json_encode(question_correction_service::dispatch_ai_investigation(
            $course_id,
            $qreview_id,
            $sync,
            $auth->userid,
            $force
        ));
        exit;
    }

    if ($action === 'save_ai_review') {
        if ($qreview_id <= 0) {
            throw new InvalidArgumentException('qreview_id is required', 400);
        }
        $result = $data['result'] ?? $data;
        if (!is_array($result)) {
            throw new InvalidArgumentException('result payload must be an object', 400);
        }
        $meta = [
            'job_uid'      => (string)($data['job_uid'] ?? ($result['job_uid'] ?? '')),
            'review_round' => isset($data['review_round']) ? (int)$data['review_round']
                : (isset($result['review_round']) ? (int)$result['review_round'] : null),
        ];
        echo json_encode(challenge_service::save_ai_investigation_result(
            $course_id,
            $qreview_id,
            $result,
            $auth->userid,
            $meta
        ));
        exit;
    }

    if ($action === 'apply_teacher_decision') {
        if ($qreview_id <= 0) {
            throw new InvalidArgumentException('qreview_id is required', 400);
        }
        $decision = trim((string)($data['decision'] ?? ''));
        if ($decision === '') {
            throw new InvalidArgumentException('decision is required', 400);
        }
        echo json_encode(question_correction_service::apply_teacher_decision(
            $course_id,
            $qreview_id,
            $decision,
            $auth->userid,
            [
                'rationale'               => $data['rationale'] ?? '',
                'resolution_policy'       => $data['resolution_policy'] ?? '',
                'accepted_answer_indices' => $data['accepted_answer_indices'] ?? [],
                'quarantine_scope'        => $data['quarantine_scope'] ?? 'global',
                'rejection_outcome'       => $data['rejection_outcome'] ?? 'valid',
                'edited_question'         => $data['edited_question'] ?? null,
                'sync_ai'                 => !empty($data['sync_ai']),
                'grade_comment'           => $data['grade_comment'] ?? null,
            ]
        ));
        exit;
    }

    if ($action === 'rerun_regrade') {
        if ($qreview_id <= 0) {
            throw new InvalidArgumentException('qreview_id is required', 400);
        }
        $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id, 'courseid' => $course_id], '*', MUST_EXIST);
        if (!$rv->resolution_policy) {
            throw new InvalidArgumentException('No approved resolution_policy is recorded yet for this review.', 400);
        }
        echo json_encode(regrading_service::apply_historical_resolution(
            $course_id,
            $qreview_id,
            (string)$rv->resolution_policy,
            $auth->userid,
            [
                'target_qversion_id'      => $rv->corrected_qversionid ? (int)$rv->corrected_qversionid : null,
                'accepted_answer_indices' => json_decode((string)$rv->accepted_answer_indices_json, true) ?: [],
                'grade_comment'           => (string)($data['grade_comment'] ?? ($rv->teacher_rationale ?: 'Re-synchronized via StudyQuest AI.')),
                'force_reapply'           => !empty($data['force_reapply']),
            ]
        ));
        exit;
    }

    throw new InvalidArgumentException("Unsupported action '$action'", 400);
} catch (Throwable $e) {
    auth_helper::send_error($e);
}
