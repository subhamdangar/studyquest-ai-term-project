<?php
/**
 * Moodle 4.4 native Question Bank mapper & Quiz slot linker (Step 6D).
 *
 * Uses Moodle's native question_bank::get_qtype('multichoice')->save_question(),
 * course-scoped question categories, quiz_add_quiz_question(), and
 * grade_calculator inside delegated DB transactions.
 *
 * Persists mappings (moodle_questionid, moodle_qbankentryid, moodle_version,
 * moodle_categoryid, moodle_answerids_json) in `studyquestai_moodle_qmap`,
 * reuses already-mapped Moodle questions, pins quiz slot `question_references`
 * to the intended Moodle question version, and prevents duplicate quiz slots.
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

class quiz_mapper {

    public const COURSE_CATEGORY_NAME = 'StudyQuest AI Question Bank';

    /**
     * Find or create a reusable course-scoped Moodle question category under the
     * course context's top category.
     *
     * @param int $course_id
     * @return \stdClass question_categories record
     */
    public static function ensure_course_question_category(int $course_id): \stdClass {
        global $DB;

        $coursecontext = \context_course::instance($course_id);
        require_capability('moodle/question:add', $coursecontext);

        $top = question_get_top_category($coursecontext->id, true);

        $cat = $DB->get_record('question_categories', [
            'contextid' => $coursecontext->id,
            'parent'    => $top->id,
            'name'      => self::COURSE_CATEGORY_NAME,
        ]);
        if ($cat) {
            return $cat;
        }

        // Ensure default categories exist too, or create dedicated reusable StudyQuest AI category.
        $cat = new \stdClass();
        $cat->name       = self::COURSE_CATEGORY_NAME;
        $cat->info       = 'Course-scoped question bank managed by StudyQuest AI.';
        $cat->infoformat = FORMAT_HTML;
        $cat->contextid  = $coursecontext->id;
        $cat->parent     = $top->id;
        $cat->sortorder  = 999;
        $cat->stamp      = make_unique_id_code();
        $cat->id         = $DB->insert_record('question_categories', $cat);

        return $cat;
    }

    /**
     * Validate strict consistency between course, quiz, course-module, and context.
     *
     * @param int $course_id
     * @param int $quiz_id
     * @param int $quiz_cmid
     * @param int $context_id
     * @return array {\stdClass $quiz, \stdClass $cm, \context_module $modulecontext, \context_course $coursecontext}
     */
    public static function validate_quiz_context(
        int $course_id,
        int $quiz_id,
        int $quiz_cmid,
        int $context_id
    ): array {
        global $DB;

        if ($course_id <= 0 || $quiz_id <= 0 || $context_id <= 0) {
            throw new \InvalidArgumentException('Valid course_id, quiz_id, and context_id are required', 400);
        }

        $quiz = $DB->get_record('quiz', ['id' => $quiz_id]);
        if (!$quiz) {
            throw new \InvalidArgumentException("Quiz id=$quiz_id not found", 404);
        }
        if ((int)$quiz->course !== $course_id) {
            throw new \InvalidArgumentException(
                "Quiz id=$quiz_id does not belong to course_id=$course_id",
                400
            );
        }

        $cm = get_coursemodule_from_instance('quiz', $quiz->id, $course_id, false, MUST_EXIST);
        if ($quiz_cmid > 0 && (int)$cm->id !== $quiz_cmid) {
            throw new \InvalidArgumentException(
                "quiz_cmid=$quiz_cmid does not match course module id={$cm->id} for quiz=$quiz_id",
                400
            );
        }

        $modulecontext = \context_module::instance($cm->id);
        if ((int)$modulecontext->id !== $context_id) {
            throw new \InvalidArgumentException(
                "context_id=$context_id does not match quiz module context {$modulecontext->id}",
                400
            );
        }

        require_capability('mod/quiz:manage', $modulecontext);
        $coursecontext = \context_course::instance($course_id);
        require_capability('moodle/question:add', $coursecontext);

        return [$quiz, $cm, $modulecontext, $coursecontext];
    }

    /**
     * Create or reuse native Moodle questions for each question, map them in
     * `studyquestai_moodle_qmap`, attach to the quiz with pinned version
     * `question_references`, and recompute quiz grades.
     *
     * @param int   $course_id
     * @param int   $quiz_id
     * @param int   $quiz_cmid
     * @param int   $context_id
     * @param array $questions
     * @return array
     */
    public static function add_questions_to_quiz(
        int $course_id,
        int $quiz_id,
        int $quiz_cmid,
        int $context_id,
        array $questions
    ): array {
        global $DB;

        if (empty($questions)) {
            throw new \InvalidArgumentException('questions array must not be empty', 400);
        }

        list($quiz, $cm, $modulecontext, $coursecontext) = self::validate_quiz_context(
            $course_id,
            $quiz_id,
            $quiz_cmid,
            $context_id
        );

        // Attach cmid to $quiz object so quiz_add_quiz_question uses it directly.
        $quiz->cmid = (int)$cm->id;

        $category = self::ensure_course_question_category($course_id);
        $qtype = \question_bank::get_qtype('multichoice');

        $transaction = $DB->start_delegated_transaction();

        try {
            $created_or_reused_ids = [];
            $mappings = [];
            $reused_count = 0;
            $created_count = 0;
            $slots_added = 0;
            $slots_skipped_duplicate = 0;

            foreach ($questions as $i => $q) {
                if (!is_array($q)) {
                    throw new \InvalidArgumentException("Question at index $i must be an object", 400);
                }

                $qversion_id = !empty($q['qversion_id']) ? (int)$q['qversion_id'] : 0;
                $question_id = !empty($q['question_id']) ? (int)$q['question_id'] : 0;

                // Load canonical fields from DB version if qversion_id supplied, else from payload.
                $qver_rec = $qversion_id > 0
                    ? $DB->get_record('studyquestai_qversions', ['id' => $qversion_id])
                    : null;

                if ($qver_rec) {
                    $question_id = (int)$qver_rec->questionid;
                    $qtext = (string)$qver_rec->question_text;
                    $options = json_decode((string)$qver_rec->options_json, true);
                    if (!is_array($options)) {
                        $options = $q['options'] ?? [];
                    }
                    $correct = (int)$qver_rec->correct_index;
                    $expl = (string)$qver_rec->explanation;
                } else {
                    $qtext = trim((string)($q['question'] ?? ''));
                    $options = $q['options'] ?? [];
                    $correct = (int)($q['correct'] ?? -1);
                    $expl = trim((string)($q['explanation'] ?? ''));
                }

                if ($qtext === '' || !is_array($options) || count($options) !== 4 || $correct < 0 || $correct > 3) {
                    throw new \InvalidArgumentException("Invalid MCQ payload at index $i", 400);
                }

                // 1. Check if this StudyQuest question version is already mapped to a valid native Moodle question.
                $map = $qversion_id > 0
                    ? $DB->get_record('studyquestai_moodle_qmap', ['qversionid' => $qversion_id])
                    : null;

                $moodle_questionid = 0;
                $moodle_qbankentryid = 0;
                $moodle_version = 1;
                $answer_ids = [];
                $reused_moodle_question = false;

                if ($map) {
                    $existing_mq = $DB->get_record('question', ['id' => $map->moodle_questionid]);
                    $existing_qv = $DB->get_record('question_versions', [
                        'questionid'          => $map->moodle_questionid,
                        'questionbankentryid' => $map->moodle_qbankentryid,
                    ]);
                    if ($existing_mq && $existing_qv) {
                        $moodle_questionid   = (int)$map->moodle_questionid;
                        $moodle_qbankentryid = (int)$map->moodle_qbankentryid;
                        $moodle_version      = (int)$existing_qv->version;
                        $decoded_ans = json_decode((string)$map->moodle_answerids_json, true);
                        if (is_array($decoded_ans) && count($decoded_ans) === 4) {
                            $answer_ids = $decoded_ans;
                        } else {
                            $ans_recs = $DB->get_records('question_answers', ['question' => $moodle_questionid], 'id ASC', 'id');
                            $answer_ids = array_values(array_map(static function ($r) {
                                return (int)$r->id;
                            }, $ans_recs));
                        }
                        $reused_moodle_question = true;
                        $reused_count++;
                    }
                }

                // 2. Otherwise create native Moodle question (or next version on existing bank entry).
                if (!$reused_moodle_question) {
                    $saved_info = self::save_studyquest_mcq_to_moodle(
                        $course_id,
                        $category,
                        $coursecontext,
                        $qtype,
                        $question_id,
                        $qversion_id,
                        $qtext,
                        $options,
                        $correct,
                        $expl,
                        true,
                        $i + 1
                    );
                    $moodle_questionid   = $saved_info['moodle_questionid'];
                    $moodle_qbankentryid = $saved_info['moodle_qbankentryid'];
                    $moodle_version      = $saved_info['moodle_version'];
                    $answer_ids          = $saved_info['moodle_answerids'];
                    $created_count++;
                }

                // 3. Add question to quiz slot (Moodle helper returns false if already in quiz, null/true on insert).
                $add_res = quiz_add_quiz_question($moodle_questionid, $quiz);
                $added = ($add_res !== false);
                if ($added) {
                    $slots_added++;
                } else {
                    $slots_skipped_duplicate++;
                }

                // 4. Pin question_references.version to the exact Moodle question version!
                $qref = $DB->get_record_sql(
                    "SELECT qr.id, qr.version, qs.id AS quiz_slot_id, qs.slot AS slot_number
                       FROM {question_references} qr
                       JOIN {quiz_slots} qs ON qs.id = qr.itemid
                      WHERE qs.quizid = ?
                        AND qr.usingcontextid = ?
                        AND qr.component = 'mod_quiz'
                        AND qr.questionarea = 'slot'
                        AND qr.questionbankentryid = ?",
                    [$quiz->id, $modulecontext->id, $moodle_qbankentryid]
                );
                if ($qref && (int)$qref->version !== $moodle_version) {
                    $DB->set_field('question_references', 'version', $moodle_version, ['id' => $qref->id]);
                }

                $created_or_reused_ids[] = $moodle_questionid;
                $mappings[] = [
                    'qversion_id'         => $qversion_id ?: null,
                    'question_id'         => $question_id ?: null,
                    'moodle_questionid'   => $moodle_questionid,
                    'moodle_qbankentryid' => $moodle_qbankentryid,
                    'moodle_version'      => $moodle_version,
                    'moodle_categoryid'   => (int)$category->id,
                    'moodle_answerids'    => $answer_ids,
                    'correct_answerid'    => $answer_ids[$correct] ?? null,
                    'quiz_slot_id'        => $qref ? (int)$qref->quiz_slot_id : null,
                    'slot_number'         => $qref ? (int)$qref->slot_number : ($i + 1),
                    'reused'              => $reused_moodle_question,
                    'slot_added'          => (bool)$added,
                ];
            }

            // Recompute quiz sumgrades using Moodle 4.4 grade calculator API.
            $gradecalc = \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator();
            $gradecalc->recompute_quiz_sumgrades();
            $gradecalc->recompute_all_attempt_sumgrades();

            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        return [
            'status'                  => 'ok',
            'quiz_id'                 => (int)$quiz->id,
            'quiz_cmid'               => (int)$cm->id,
            'course_id'               => $course_id,
            'category_id'             => (int)$category->id,
            'question_ids'            => $created_or_reused_ids,
            'created_count'           => $created_count,
            'reused_count'            => $reused_count,
            'slots_added'             => $slots_added,
            'slots_skipped_duplicate' => $slots_skipped_duplicate,
            'mappings'                => $mappings,
        ];
    }

    /**
     * Ensure a StudyQuest question version (`studyquestai_qversions`) is mapped to
     * a native Moodle question + version and persisted in `studyquestai_moodle_qmap`.
     *
     * When `$preserve_same_qbe` is true (default for corrected versions / key fixes),
     * Moodle creates `version + 1` under the same `questionbankentryid` as prior versions
     * of `$qver->questionid` so native quiz attempt version-regrading works cleanly.
     * When false (e.g., distinct replacement question), Moodle allocates a fresh QBE.
     *
     * @param int  $course_id
     * @param int  $qversion_id
     * @param bool $preserve_same_qbe
     * @return array
     */
    public static function ensure_moodle_question_version(
        int $course_id,
        int $qversion_id,
        bool $preserve_same_qbe = true
    ): array {
        global $DB;

        $qver = $DB->get_record('studyquestai_qversions', ['id' => $qversion_id], '*', MUST_EXIST);
        $question_id = (int)$qver->questionid;
        $options = json_decode((string)$qver->options_json, true);
        if (!is_array($options) || count($options) !== 4) {
            throw new \RuntimeException("Invalid options_json for qversion {$qversion_id}");
        }
        $correct = (int)$qver->correct_index;

        $existing_map = $DB->get_record('studyquestai_moodle_qmap', ['qversionid' => $qversion_id]);
        if ($existing_map) {
            $existing_mq = $DB->get_record('question', ['id' => $existing_map->moodle_questionid]);
            $existing_qv = $DB->get_record('question_versions', [
                'questionid'          => $existing_map->moodle_questionid,
                'questionbankentryid' => $existing_map->moodle_qbankentryid,
            ]);
            if ($existing_mq && $existing_qv) {
                $decoded_ans = json_decode((string)$existing_map->moodle_answerids_json, true);
                if (!is_array($decoded_ans) || count($decoded_ans) !== 4) {
                    $ans_recs = $DB->get_records('question_answers', ['question' => (int)$existing_map->moodle_questionid], 'id ASC', 'id');
                    $decoded_ans = array_values(array_map(static fn($r) => (int)$r->id, $ans_recs));
                }
                return [
                    'qversion_id'         => $qversion_id,
                    'question_id'         => $question_id,
                    'moodle_questionid'   => (int)$existing_map->moodle_questionid,
                    'moodle_qbankentryid' => (int)$existing_map->moodle_qbankentryid,
                    'moodle_version'      => (int)$existing_qv->version,
                    'moodle_categoryid'   => (int)$existing_map->moodle_categoryid,
                    'moodle_answerids'    => $decoded_ans,
                    'correct_answerid'    => $decoded_ans[$correct] ?? null,
                    'reused'              => true,
                ];
            }
        }

        $coursecontext = \context_course::instance($course_id);
        $category = self::ensure_course_question_category($course_id);
        $qtype = \question_bank::get_qtype('multichoice');

        $saved_info = self::save_studyquest_mcq_to_moodle(
            $course_id,
            $category,
            $coursecontext,
            $qtype,
            $question_id,
            $qversion_id,
            (string)$qver->question_text,
            $options,
            $correct,
            (string)$qver->explanation,
            $preserve_same_qbe,
            1
        );
        $saved_info['qversion_id'] = $qversion_id;
        $saved_info['question_id'] = $question_id;
        $saved_info['moodle_categoryid'] = (int)$category->id;
        $saved_info['correct_answerid'] = $saved_info['moodle_answerids'][$correct] ?? null;
        $saved_info['reused'] = false;
        return $saved_info;
    }

    /**
     * Save a StudyQuest MCQ payload to Moodle's native question bank and update
     * `studyquestai_moodle_qmap` when a `$qversion_id` is supplied.
     */
    protected static function save_studyquest_mcq_to_moodle(
        int $course_id,
        \stdClass $category,
        \context_course $coursecontext,
        \question_type $qtype,
        int $question_id,
        int $qversion_id,
        string $qtext,
        array $options,
        int $correct,
        string $expl,
        bool $preserve_same_qbe = true,
        int $ordinal = 1
    ): array {
        global $DB;

        $question_data = new \stdClass();
        $question_data->qtype = 'multichoice';
        $question_data->category = $category->id;

        if ($preserve_same_qbe && $question_id > 0) {
            $prior_map = $DB->get_record_sql(
                "SELECT mq.*
                   FROM {studyquestai_moodle_qmap} mq
                   JOIN {studyquestai_qversions} qv ON qv.id = mq.qversionid
                  WHERE qv.questionid = ?
               ORDER BY mq.moodle_version DESC, mq.id DESC",
                [$question_id],
                IGNORE_MULTIPLE
            );
            if ($prior_map && $DB->record_exists('question', ['id' => $prior_map->moodle_questionid])) {
                $question_data->id = (int)$prior_map->moodle_questionid;
            }
        }

        $fromform = new \stdClass();
        $fromform->category = $category->id . ',' . $coursecontext->id;
        $short = \core_text::substr(trim(strip_tags($qtext)), 0, 75);
        $prefix = $question_id > 0 ? "SQ-{$question_id}: " : 'Q' . $ordinal . ': ';
        $fromform->name = $prefix . $short;
        $fromform->questiontext = [
            'text'   => '<p>' . htmlspecialchars($qtext, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>',
            'format' => FORMAT_HTML,
        ];
        $fromform->generalfeedback = [
            'text'   => $expl !== '' ? '<p>' . htmlspecialchars($expl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>' : '',
            'format' => FORMAT_HTML,
        ];
        $fromform->defaultmark = 1.0;
        $fromform->penalty = 0.3333333;
        $fromform->single = 1;
        $fromform->shuffleanswers = 1;
        $fromform->answernumbering = 'abc';
        $fromform->showstandardinstruction = 0;
        $fromform->shownumcorrect = 1;
        $fromform->layout = 0;
        $fromform->correctfeedback = ['text' => 'Correct.', 'format' => FORMAT_HTML];
        $fromform->partiallycorrectfeedback = ['text' => '', 'format' => FORMAT_HTML];
        $fromform->incorrectfeedback = ['text' => 'Incorrect.', 'format' => FORMAT_HTML];
        $fromform->status = \core_question\local\bank\question_version_status::QUESTION_STATUS_READY;

        $fromform->answer = [];
        $fromform->fraction = [];
        $fromform->feedback = [];
        foreach (array_values($options) as $j => $opt) {
            $fromform->answer[$j] = [
                'text'   => '<p>' . htmlspecialchars((string)$opt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>',
                'format' => FORMAT_HTML,
            ];
            $fromform->fraction[$j] = ($j === $correct) ? 1.0 : 0.0;
            $fromform->feedback[$j] = ['text' => '', 'format' => FORMAT_HTML];
        }

        $saved = $qtype->save_question($question_data, $fromform);
        if (!empty($saved->errors)) {
            throw new \RuntimeException('Moodle save_question failed: ' . json_encode($saved->errors));
        }

        $moodle_questionid = (int)$saved->id;
        $qbe = get_question_bank_entry($moodle_questionid);
        $moodle_qbankentryid = (int)$qbe->id;
        $qv_rec = $DB->get_record('question_versions', [
            'questionid'          => $moodle_questionid,
            'questionbankentryid' => $moodle_qbankentryid,
        ], '*', MUST_EXIST);
        $moodle_version = (int)$qv_rec->version;

        $ans_recs = $DB->get_records('question_answers', ['question' => $moodle_questionid], 'id ASC', 'id, fraction');
        $answer_ids = array_values(array_map(static function ($r) {
            return (int)$r->id;
        }, $ans_recs));

        if ($qversion_id > 0) {
            self::upsert_moodle_qmap(
                $course_id,
                $qversion_id,
                $moodle_questionid,
                $moodle_qbankentryid,
                $moodle_version,
                (int)$category->id,
                $answer_ids
            );
        }

        return [
            'moodle_questionid'   => $moodle_questionid,
            'moodle_qbankentryid' => $moodle_qbankentryid,
            'moodle_version'      => $moodle_version,
            'moodle_answerids'    => $answer_ids,
        ];
    }

    /**
     * Persist or update `studyquestai_moodle_qmap` idempotently.
     */
    public static function upsert_moodle_qmap(
        int $course_id,
        int $qversion_id,
        int $moodle_questionid,
        int $moodle_qbankentryid,
        int $moodle_version,
        int $moodle_categoryid,
        array $answer_ids
    ): void {
        global $DB;

        $answerids_json = json_encode(array_values($answer_ids));
        $existing = $DB->get_record('studyquestai_moodle_qmap', ['qversionid' => $qversion_id]);
        if ($existing) {
            $existing->courseid              = $course_id;
            $existing->moodle_questionid     = $moodle_questionid;
            $existing->moodle_qbankentryid   = $moodle_qbankentryid;
            $existing->moodle_version        = $moodle_version;
            $existing->moodle_categoryid     = $moodle_categoryid;
            $existing->moodle_answerids_json = $answerids_json;
            $DB->update_record('studyquestai_moodle_qmap', $existing);
            return;
        }

        $rec = new \stdClass();
        $rec->courseid              = $course_id;
        $rec->qversionid            = $qversion_id;
        $rec->moodle_questionid     = $moodle_questionid;
        $rec->moodle_qbankentryid   = $moodle_qbankentryid;
        $rec->moodle_version        = $moodle_version;
        $rec->moodle_categoryid     = $moodle_categoryid;
        $rec->moodle_answerids_json = $answerids_json;
        $rec->timecreated           = time();

        try {
            $DB->insert_record('studyquestai_moodle_qmap', $rec);
        } catch (\dml_write_exception $e) {
            // Concurrent duplicate insert — harmless.
        }
    }
}
