<?php
/**
 * PHP helper called by Flask to create MCQ questions in a Moodle quiz.
 * Access is secured by the admin WS token.
 *
 * POST JSON body:
 *   {
 *     "token":      "<admin WS token>",
 *     "quiz_id":    <quiz instance id>,
 *     "quiz_cmid":  <course module id of quiz>,
 *     "course_id":  <course id>,
 *     "context_id": <quiz module contextid>,
 *     "questions":  [ {"question","options":["A","B","C","D"],"correct":0,"explanation":""} ... ]
 *   }
 *
 * Returns JSON: {"status":"ok","question_ids":[...]} or {"status":"error","error":"..."}
 */
define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once('../../config.php');
require_once($CFG->dirroot . '/lib/questionlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

header('Content-Type: application/json');

try {
    $body = file_get_contents('php://input');
    $data = json_decode($body, true);
    if (!$data) {
        throw new Exception('Invalid JSON body');
    }

    // Validate token against DB
    $token_val = $data['token'] ?? '';
    $tok_rec = $DB->get_record('external_tokens', ['token' => $token_val]);
    if (!$tok_rec) {
        throw new Exception('Invalid token');
    }

    $quiz_id    = (int)($data['quiz_id']    ?? 0);
    $quiz_cmid  = (int)($data['quiz_cmid']  ?? 0);
    $course_id  = (int)($data['course_id']  ?? 0);
    $context_id = (int)($data['context_id'] ?? 0);
    $questions  = $data['questions'] ?? [];

    if (!$quiz_id || !$course_id || !$context_id || empty($questions)) {
        throw new Exception("Missing quiz_id, course_id, context_id or questions");
    }

    $quiz = $DB->get_record('quiz', ['id' => $quiz_id], '*', MUST_EXIST);
    $course = $DB->get_record('course', ['id' => $course_id], '*', MUST_EXIST);
    $context = context::instance_by_id($context_id);

    // Create or reuse a question category for this quiz context
    $cat = $DB->get_record('question_categories', ['contextid' => $context_id, 'parent' => 0]);
    if (!$cat) {
        $cat = new stdClass();
        $cat->name         = get_string('defaultfor', 'question', $quiz->name);
        $cat->info         = '';
        $cat->infoformat   = FORMAT_HTML;
        $cat->contextid    = $context_id;
        $cat->parent       = 0;
        $cat->sortorder    = 999;
        $cat->stamp        = make_unique_id_code();
        $cat->id           = $DB->insert_record('question_categories', $cat);
    }

    $created_ids = [];
    $slot_num    = $DB->count_records('quiz_slots', ['quizid' => $quiz_id]);

    foreach ($questions as $i => $q) {
        $qtext   = clean_param($q['question'],    PARAM_TEXT);
        $options = $q['options']  ?? ['A', 'B', 'C', 'D'];
        $correct = (int)($q['correct'] ?? 0);
        $expl    = clean_param($q['explanation'] ?? '', PARAM_TEXT);

        // 1. question_bank_entries row
        $qbe               = new stdClass();
        $qbe->questioncategoryid = $cat->id;
        $qbe->idnumber     = null;
        $qbe->ownerid      = $tok_rec->userid;
        $qbe_id            = $DB->insert_record('question_bank_entries', $qbe);

        // 2. question row
        $question                       = new stdClass();
        $question->category             = $cat->id;
        $question->qtype                = 'multichoice';
        $question->name                 = 'Q' . ($i + 1) . ': ' . substr($qtext, 0, 80);
        $question->questiontext         = '<p>' . htmlspecialchars($qtext) . '</p>';
        $question->questiontextformat   = FORMAT_HTML;
        $question->generalfeedback      = $expl ? '<p>' . htmlspecialchars($expl) . '</p>' : '';
        $question->generalfeedbackformat = FORMAT_HTML;
        $question->defaultmark          = 1.0;
        $question->penalty              = 0.3333333;
        $question->timecreated          = time();
        $question->timemodified         = time();
        $question->createdby            = $tok_rec->userid;
        $question->modifiedby           = $tok_rec->userid;
        $question->stamp                = make_unique_id_code();
        $question->version              = 1;
        $question->hidden               = 0;
        $question->idnumber             = null;
        $question->id                   = $DB->insert_record('question', $question);

        // 3. question_versions row
        $qv                        = new stdClass();
        $qv->questionbankentryid   = $qbe_id;
        $qv->version               = 1;
        $qv->questionid            = $question->id;
        $qv->status                = 'ready';
        $DB->insert_record('question_versions', $qv);

        // 4. multichoice options row
        $mc                              = new stdClass();
        $mc->questionid                  = $question->id;
        $mc->layout                      = 0;
        $mc->single                      = 1;
        $mc->shuffleanswers              = 1;
        $mc->correctfeedback             = 'Correct.';
        $mc->correctfeedbackformat       = FORMAT_HTML;
        $mc->partiallycorrectfeedback    = '';
        $mc->partiallycorrectfeedbackformat = FORMAT_HTML;
        $mc->incorrectfeedback           = 'Incorrect.';
        $mc->incorrectfeedbackformat     = FORMAT_HTML;
        $mc->answernumbering             = 'abc';
        $mc->showstandardinstruction     = 0;
        $DB->insert_record('qtype_multichoice_options', $mc);

        // 5. question_answers
        foreach ($options as $j => $opt) {
            $ans                  = new stdClass();
            $ans->question        = $question->id;
            $ans->answer          = '<p>' . htmlspecialchars($opt) . '</p>';
            $ans->answerformat    = FORMAT_HTML;
            $ans->fraction        = ($j === $correct) ? 1.0 : 0.0;
            $ans->feedback        = '';
            $ans->feedbackformat  = FORMAT_HTML;
            $DB->insert_record('question_answers', $ans);
        }

        // 6. quiz_slots row
        $slot_num++;
        $slot                 = new stdClass();
        $slot->slot           = $slot_num;
        $slot->quizid         = $quiz_id;
        $slot->page           = ceil($slot_num / $quiz->questionsperpage ?: 1);
        $slot->requireprevious = 0;
        $slot->maxmark        = 1.0;
        $slot_id              = $DB->insert_record('quiz_slots', $slot);

        // 7. question_references — links this specific slot to a specific question bank entry
        // (question_set_references is for RANDOM questions only; don't use it here)
        $qref                      = new stdClass();
        $qref->usingcontextid      = $context_id;
        $qref->component           = 'mod_quiz';
        $qref->questionarea        = 'slot';
        $qref->itemid              = $slot_id;
        $qref->questionbankentryid = $qbe_id;
        $qref->version             = null;  // null = always use latest version
        $DB->insert_record('question_references', $qref);

        $created_ids[] = $question->id;
    }

    // Recalculate quiz grade
    quiz_update_sumgrades($quiz);
    quiz_update_all_attempt_sumgrades($quiz);

    echo json_encode(['status' => 'ok', 'question_ids' => $created_ids]);

} catch (Throwable $e) {
    echo json_encode(['status' => 'error', 'error' => $e->getMessage()]);
}
