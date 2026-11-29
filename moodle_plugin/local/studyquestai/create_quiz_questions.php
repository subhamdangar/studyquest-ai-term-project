<?php
/**
 * Authenticated helper called by StudyQuest AI backend to map/create MCQ questions
 * in a Moodle quiz via Moodle 4.4's native question & quiz APIs.
 *
 * Replaces raw token checking with full Moodle authentication & capability checks,
 * validates course/quiz/cm/context relationships, uses course-scoped reusable
 * categories, reuses already-mapped questions, pins slot versions, and prevents
 * duplicate quiz slots.
 *
 * POST JSON body:
 *   {
 *     "token":      "<WS token>" (or active Moodle session + sesskey),
 *     "quiz_id":    <quiz instance id>,
 *     "quiz_cmid":  <course module id of quiz>,
 *     "course_id":  <course id>,
 *     "context_id": <quiz module contextid>,
 *     "questions":  [ {"question","options":["A","B","C","D"],"correct":0,"explanation":"","qversion_id":...} ... ]
 *   }
 *
 * @package    local_studyquestai
 */

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once('../../config.php');

use local_studyquestai\local\auth_helper;
use local_studyquestai\local\quiz_mapper;

header('Content-Type: application/json');

try {
    $body = file_get_contents('php://input');
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new InvalidArgumentException('Invalid JSON body', 400);
    }

    $quiz_id    = (int)($data['quiz_id']    ?? 0);
    $quiz_cmid  = (int)($data['quiz_cmid']  ?? 0);
    $course_id  = (int)($data['course_id']  ?? 0);
    $context_id = (int)($data['context_id'] ?? 0);
    $questions  = $data['questions'] ?? [];

    auth_helper::authenticate_request(
        $course_id,
        $data,
        ['moodle/course:manageactivities', 'mod/quiz:manage', 'moodle/question:add']
    );

    $result = quiz_mapper::add_questions_to_quiz(
        $course_id,
        $quiz_id,
        $quiz_cmid,
        $context_id,
        $questions
    );

    echo json_encode($result);

} catch (Throwable $e) {
    auth_helper::send_error($e);
}
