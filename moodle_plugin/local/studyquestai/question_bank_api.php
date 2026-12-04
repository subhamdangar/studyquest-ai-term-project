<?php
/**
 * Authenticated Question Bank API endpoint for StudyQuest AI (Step 6B, 6C, 6E).
 *
 * Actions (via JSON body `action` or query `?action=`):
 *   - persist_batch  (POST, requires managequestionbank & course:manageactivities)
 *   - query          (GET/POST, requires viewquestionbank; strips answer keys unless viewanswers)
 *   - update_status  (POST, requires managequestionbank)
 *   - topics         (GET/POST, requires viewquestionbank)
 *
 * Authentication:
 *   Valid unexpired Moodle WS token OR logged-in Moodle session (+ sesskey on writes).
 *
 * @package    local_studyquestai
 */

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once('../../config.php');

use local_studyquestai\local\auth_helper;
use local_studyquestai\local\question_bank_service;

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

    $action = strtolower(trim((string)($data['action'] ?? ($_GET['action'] ?? 'query'))));
    $course_id = (int)($data['course_id'] ?? ($_GET['course_id'] ?? 0));

    if ($action === 'persist_batch') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:managequestionbank', 'moodle/course:manageactivities'],
            true
        );
        $res = question_bank_service::persist_question_batch($data);
        echo json_encode($res);
        exit;
    }

    if ($action === 'update_status') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:managequestionbank'],
            true
        );
        $question_id = (int)($data['question_id'] ?? 0);
        $status = (string)($data['status'] ?? '');
        if ($question_id <= 0 || $status === '') {
            throw new InvalidArgumentException('question_id and status are required', 400);
        }
        $res = question_bank_service::update_question_status($course_id, $question_id, $status);
        echo json_encode($res);
        exit;
    }

    if ($action === 'topics') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:viewquestionbank'],
            false
        );
        echo json_encode(question_bank_service::get_course_topics($course_id));
        exit;
    }

    if ($action === 'get_document') {
        auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:managequestionbank'],
            false
        );
        $document_id = (int)($data['document_id'] ?? ($_GET['document_id'] ?? 0));
        if ($document_id <= 0) {
            throw new InvalidArgumentException('document_id is required', 400);
        }
        $include_content = !empty($data['include_content']) || !empty($_GET['include_content']);
        echo json_encode(question_bank_service::get_document($course_id, $document_id, $include_content));
        exit;
    }

    if ($action === 'query') {
        $auth = auth_helper::authenticate_request(
            $course_id,
            $data,
            ['local/studyquestai:viewquestionbank'],
            false
        );

        // Merge GET params with JSON body filters safely.
        $filters = array_merge($_GET, $data);
        $filters['course_id'] = $course_id;
        if (isset($filters['exclude_question_ids']) && is_string($filters['exclude_question_ids'])) {
            $filters['exclude_question_ids'] = array_filter(
                array_map('intval', explode(',', $filters['exclude_question_ids']))
            );
        }
        if (isset($filters['selected_only']) && is_string($filters['selected_only'])) {
            $filters['selected_only'] = in_array(strtolower($filters['selected_only']), ['1', 'true', 'yes'], true);
        }

        $res = question_bank_service::retrieve_questions($filters, (bool)$auth->can_view_answers);
        if (!$auth->can_view_answers) {
            // A catalogue lookup is not a quiz exposure. Return metadata only;
            // individual assessment/review endpoints provide assigned content.
            $assigned=$DB->get_fieldset_sql('SELECT DISTINCT aq.questionid FROM {studyquestai_assessment_questions} aq
                JOIN {studyquestai_assessments} a ON a.id=aq.assessmentid WHERE a.courseid=? AND a.userid=?',
                [$course_id,$auth->userid]);
            $visible=array_fill_keys($assigned,true);
            foreach ($res['questions'] as &$entry) {
                if (!isset($visible[$entry['question_id']])) {
                    unset($entry['question'], $entry['options'], $entry['validation'], $entry['moodle_mapping']);
                }
            }
            unset($entry);
        }
        echo json_encode($res);
        exit;
    }

    throw new InvalidArgumentException("Unknown action '$action'", 400);

} catch (Throwable $e) {
    auth_helper::send_error($e);
}
