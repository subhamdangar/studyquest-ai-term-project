<?php
/**
 * Student-Specific Diagnostic Assessment service (Step 7) for StudyQuest AI.
 *
 * Handles:
 *   - Student assessment history classification (new, returning unassessed topic,
 *     returning assessed topic) without fabricating mastery scores
 *   - Bank-readiness verification against the active source PDF version
 *   - Idempotent & concurrency-locked per-student diagnostic quiz preparation
 *   - Native Moodle quiz creation with per-student profile availability &
 *     after_require_login enforcement
 *   - Question version pinning & `studyquestai_assessment_questions` tracking
 *   - Opt-out access restriction preserving existing assessments & attempt history
 *
 * @package local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/local/studyquestai/lib.php');

class assessment_service {
    /** CLI-only fault injection for atomic adaptive publication regression tests. */
    public static ?\Closure $adaptive_testhook=null;

    public const DEFAULT_DIAGNOSTIC_COUNT = 10;
    public const PREPARATION_STALE_SECONDS = 600;

    /**
     * Find the current non-AI source PDF in a Moodle folder (matching ajax_toggle.php).
     */
    public static function get_folder_source_pdf(int $folder_cmid): ?\stored_file {
        $fs = get_file_storage();
        $modcontext = \context_module::instance($folder_cmid, IGNORE_MISSING);
        if (!$modcontext) {
            return null;
        }
        $files = $fs->get_area_files($modcontext->id, 'mod_folder', 'content', 0, 'filename', false);
        foreach ($files as $file) {
            $fname = $file->get_filename();
            if ($fname === 'AI_Study_Notes.pdf' || $fname === 'AI_Study_Notes.md') {
                continue;
            }
            if (strtolower(pathinfo($fname, PATHINFO_EXTENSION)) === 'pdf') {
                return $file;
            }
        }
        return null;
    }

    /**
     * Resolve the latest persisted source document for a folder, verifying whether
     * a modified PDF in the folder still awaits bank preparation.
     *
     * @param int $course_id
     * @param int $folder_id
     * @return array {document: \stdClass|null, folder_pdf_hash: string|null, matches_folder_pdf: bool}
     */
    public static function resolve_folder_document_status(int $course_id, int $folder_id): array {
        global $DB;

        $folder_pdf = self::get_folder_source_pdf($folder_id);
        $folder_hash = $folder_pdf ? hash('sha256', $folder_pdf->get_content()) : null;

        if ($folder_hash !== null) {
            $exact_doc = $DB->get_record('studyquestai_documents', [
                'courseid'    => $course_id,
                'contenthash' => $folder_hash,
            ]);
            if ($exact_doc) {
                return [
                    'document'           => $exact_doc,
                    'folder_pdf_hash'    => $folder_hash,
                    'matches_folder_pdf' => true,
                ];
            }
            // Folder PDF exists on disk/filearea with a hash NOT yet processed into bank.
            return [
                'document'           => null,
                'folder_pdf_hash'    => $folder_hash,
                'matches_folder_pdf' => false,
            ];
        }

        // Fallback if file was checked directly via folder.document_id or latest folder doc.
        $folder_rec = $DB->get_record('studyquestai_folder', ['folderid' => $folder_id]);
        if ($folder_rec && !empty($folder_rec->document_id)) {
            $doc = $DB->get_record('studyquestai_documents', ['id' => $folder_rec->document_id]);
            if ($doc) {
                return [
                    'document'           => $doc,
                    'folder_pdf_hash'    => $doc->contenthash,
                    'matches_folder_pdf' => true,
                ];
            }
        }

        $latest = $DB->get_records_select(
            'studyquestai_documents',
            'courseid = ? AND folderid = ? AND is_latest = 1',
            [$course_id, $folder_id],
            'doc_version DESC, id DESC',
            '*',
            0,
            1
        );
        $doc = $latest ? reset($latest) : null;
        return [
            'document'           => $doc ?: null,
            'folder_pdf_hash'    => $doc ? $doc->contenthash : null,
            'matches_folder_pdf' => ($doc !== null),
        ];
    }

    /**
     * Keep published assignments, potential exposure and graded performance separate.
     * Only non-preview finished attempts with a final graded question step can
     * establish assessed learning areas. This is not a mastery calculation.
     */
    public static function get_student_assessment_history(
        int $course_id,
        int $user_id,
        ?int $document_id = null
    ): array {
        global $DB;

        $params = ['userid' => $user_id, 'courseid' => $course_id];
        // Retain the published assessment count as operational history only.
        $mapped_assessment_count = (int)$DB->count_records_sql(
            "SELECT COUNT(a.id)
               FROM {studyquestai_assessments} a
              WHERE a.userid = :userid AND a.courseid = :courseid
                AND a.quiz_id IS NOT NULL
                AND a.status IN ('available', 'in_progress', 'completed', 'opted_out')",
            $params
        );

        // A stored assignment is not evidence that the student opened or answered it.
        $assigned_rows = $DB->get_records_sql(
            "SELECT DISTINCT aq.questionid
               FROM {studyquestai_assessment_questions} aq
               JOIN {studyquestai_assessments} a ON a.id = aq.assessmentid
              WHERE a.userid = :userid AND a.courseid = :courseid",
            $params
        );
        $assigned_question_ids = [];
        foreach ($assigned_rows as $r) {
            $assigned_question_ids[(int)$r->questionid] = true;
        }

        // Native question attempts indicate potential exposure (Moodle initializes
        // question attempts at quiz start, so this does not prove a question was viewed).
        // Includes mapped older common quizzes, e.g. Quiz 39, but not previews.
        // The first selected column is a unique question_attempt ID for Moodle DML.
        $sql_qattempts = "SELECT qatt.id AS questionattemptid, qa.id AS attemptid,
                                 qa.state AS attemptstate, q.id AS questionid,
                                 q.topicid, q.subtopicid, q.status AS questionstatus,
                                 qs.state AS finalstate, qs.fraction AS finalfraction
                            FROM {quiz_attempts} qa
                            JOIN {quiz} qz ON qz.id = qa.quiz
                            JOIN {question_attempts} qatt ON qatt.questionusageid = qa.uniqueid
                            JOIN {studyquestai_moodle_qmap} mq
                              ON mq.moodle_questionid = qatt.questionid AND mq.courseid = qz.course
                            JOIN {studyquestai_qversions} qv ON qv.id = mq.qversionid
                            JOIN {studyquestai_questions} q ON q.id = qv.questionid AND q.courseid = qz.course
                       LEFT JOIN {question_attempt_steps} qs ON qs.questionattemptid = qatt.id
                             AND qs.sequencenumber = (
                                 SELECT MAX(laststep.sequencenumber)
                                   FROM {question_attempt_steps} laststep
                                  WHERE laststep.questionattemptid = qatt.id
                             )
                           WHERE qa.userid = :userid AND qz.course = :courseid
                             AND qa.preview = 0";
        $attempt_mapped = $DB->get_records_sql($sql_qattempts, $params);

        $exposed_question_ids = [];
        $assessed_question_ids = [];
        $completed_attempt_ids = [];
        $graded_attempt_ids = [];
        $assessed_topic_ids = [];
        $assessed_subtopic_ids = [];
        $assessed_learning_areas = [];
        $graded_states = ['gradedright', 'gradedwrong', 'gradedpartial', 'mangrright', 'mangrwrong', 'mangrpartial'];
        foreach ($attempt_mapped as $r) {
            $exposed_question_ids[(int)$r->questionid] = true;
            if ($r->attemptstate !== 'finished') {
                continue;
            }
            $completed_attempt_ids[(int)$r->attemptid] = true;
            // No grade for a blank/gave-up/ungraded response; zero is a valid grade.
            // Quarantined questions remain exposure history, not assessed evidence.
            if ($r->finalfraction === null || !in_array($r->finalstate, $graded_states, true)
                    || $r->questionstatus === 'quarantined') {
                continue;
            }
            $graded_attempt_ids[(int)$r->attemptid] = true;
            $assessed_question_ids[(int)$r->questionid] = true;
            $topic = (int)$r->topicid;
            $subtopic = (int)$r->subtopicid;
            if ($topic > 0) {
                $assessed_topic_ids[$topic] = true;
                if ($subtopic > 0) {
                    $assessed_subtopic_ids[$subtopic] = true;
                }
                // Exact canonical pair; 0 means no subtopic, not a wildcard.
                $assessed_learning_areas[$topic . ':' . max(0, $subtopic)] = true;
            }
        }

        // Target learning areas must be drawn from this document's active bank.
        $target_topic_ids = [];
        $target_subtopic_ids = [];
        $target_learning_areas = [];
        if ($document_id !== null && $document_id > 0) {
            $sql_doc_topics = "SELECT DISTINCT q.id AS questionid, q.topicid, q.subtopicid
                                  FROM {studyquestai_questions} q
                             LEFT JOIN {studyquestai_doc_questions} dq
                                    ON dq.questionid = q.id AND dq.documentid = :docjoin
                                 WHERE q.courseid = :cid AND q.status = 'active'
                                   AND q.topicid IS NOT NULL
                                   AND COALESCE(dq.assoc_status, 'active') = 'active'
                                   AND (q.documentid = :doc1 OR dq.documentid = :doc2)";
            $doc_topics = $DB->get_records_sql($sql_doc_topics, [
                'cid' => $course_id, 'docjoin' => $document_id, 'doc1' => $document_id, 'doc2' => $document_id,
            ]);
            foreach ($doc_topics as $dt) {
                $topic = (int)$dt->topicid;
                $subtopic = (int)$dt->subtopicid;
                if ($topic <= 0) {
                    continue;
                }
                $target_topic_ids[$topic] = true;
                if ($subtopic > 0) {
                    $target_subtopic_ids[$subtopic] = true;
                }
                $target_learning_areas[$topic . ':' . max(0, $subtopic)] = true;
            }
        }

        $assessed_areas = array_keys($assessed_learning_areas);
        $target_areas = array_keys($target_learning_areas);
        sort($assessed_areas, SORT_STRING);
        sort($target_areas, SORT_STRING);
        $overlap_areas = array_values(array_intersect($target_areas, $assessed_areas));
        $unassessed_areas = array_values(array_diff($target_areas, $assessed_areas));
        $overlap_topics = [];
        foreach ($overlap_areas as $area) {
            $overlap_topics[(int)explode(':', $area, 2)[0]] = true;
        }
        $sorted_ids = static function(array $set): array {
            $ids = array_keys($set);
            sort($ids, SORT_NUMERIC);
            return $ids;
        };
        $target_topics_list = $sorted_ids($target_topic_ids);
        $overlap_topic_ids = $sorted_ids($overlap_topics);

        // Unmapped legacy attempts are counted neutrally, without inferred performance.
        $sql_legacy = "SELECT COUNT(DISTINCT qa.id)
                         FROM {quiz_attempts} qa
                         JOIN {quiz} qz ON qz.id = qa.quiz
                        WHERE qa.userid = :userid AND qz.course = :courseid
                          AND qa.preview = 0
                          AND NOT EXISTS (
                              SELECT 1 FROM {studyquestai_assessments} sa WHERE sa.quiz_id = qz.id
                          )
                          AND NOT EXISTS (
                              SELECT 1 FROM {question_attempts} qatt
                                JOIN {studyquestai_moodle_qmap} mq
                                  ON mq.moodle_questionid = qatt.questionid AND mq.courseid = qz.course
                               WHERE qatt.questionusageid = qa.uniqueid
                          )";
        $unmapped_legacy_count = (int)$DB->count_records_sql($sql_legacy, $params);

        if (!$graded_attempt_ids) {
            $history_category = 'new_student';
        } else if (!$overlap_areas) {
            $history_category = 'returning_unassessed_topic';
        } else {
            $history_category = 'returning_assessed_topic';
        }

        return [
            'status'                          => 'ok',
            'course_id'                       => $course_id,
            'user_id'                         => $user_id,
            'document_id'                     => $document_id,
            'history_category'                => $history_category,
            'prior_assessments_count'         => $mapped_assessment_count,
            'prior_mapped_question_exposures' => count($exposed_question_ids),
            'assigned_question_ids'           => $sorted_ids($assigned_question_ids),
            'exposed_question_ids'            => $sorted_ids($exposed_question_ids),
            'assessed_question_ids'           => $sorted_ids($assessed_question_ids),
            'completed_mapped_attempt_count'  => count($completed_attempt_ids),
            'graded_mapped_attempt_count'     => count($graded_attempt_ids),
            'assessed_topic_ids'              => $sorted_ids($assessed_topic_ids),
            'assessed_subtopic_ids'           => $sorted_ids($assessed_subtopic_ids),
            'target_topic_ids'                => $target_topics_list,
            'target_subtopic_ids'             => $sorted_ids($target_subtopic_ids),
            'assessed_learning_areas'         => $assessed_areas,
            'target_learning_areas'           => $target_areas,
            'overlap_learning_areas'          => $overlap_areas,
            'unassessed_target_learning_areas'=> $unassessed_areas,
            'overlap_topic_ids'               => $overlap_topic_ids,
            'unassessed_target_topic_ids'     => array_values(array_diff($target_topics_list, $overlap_topic_ids)),
            'unmapped_legacy_attempt_count'   => $unmapped_legacy_count,
        ];
    }

    /**
     * Build Moodle profile-condition availability JSON restricting access cleanly to one student
     * (and teachers via `moodle/course:ignoreavailabilityrestrictions`), or locked when opted out.
     */
    public static function build_student_quiz_availability(?string $student_email, bool $allow_student = true): ?string {
        if ($allow_student) {
            if ($student_email !== null && trim($student_email) !== '') {
                return json_encode([
                    'op'    => '&',
                    'c'     => [[
                        'type' => 'profile',
                        'op'   => 'isequalto',
                        'sf'   => 'email',
                        'v'    => trim($student_email),
                    ]],
                    'showc' => [false],
                ], JSON_UNESCAPED_SLASHES);
            }
            // No email on profile: rely on local_studyquestai_after_require_login() numeric userid guard.
            return null;
        }
        // Opted-out / blocked state: impossible profile match hides from student page & blocks direct URL
        // while teachers (ignoreavailabilityrestrictions) can still inspect history.
        return json_encode([
            'op'    => '&',
            'c'     => [[
                'type' => 'profile',
                'op'   => 'isequalto',
                'sf'   => 'idnumber',
                'v'    => '__SQAI_RESTRICTED_ACCESS__',
            ]],
            'showc' => [false],
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Apply availability restriction on a diagnostic quiz CM and rebuild Moodle course cache.
     */
    public static function sync_student_quiz_access(
        int $course_id,
        int $quiz_cmid,
        ?string $student_email,
        bool $allow_student
    ): void {
        global $DB;

        if ($quiz_cmid <= 0 || !$DB->record_exists('course_modules', ['id' => $quiz_cmid])) {
            return;
        }
        $availability = self::build_student_quiz_availability($student_email, $allow_student);
        $DB->set_field('course_modules', 'visible', 1, ['id' => $quiz_cmid]);
        $DB->set_field('course_modules', 'visibleoncoursepage', 1, ['id' => $quiz_cmid]);
        $DB->set_field('course_modules', 'availability', $availability, ['id' => $quiz_cmid]);
        rebuild_course_cache($course_id, true);
    }

    /**
     * Compute live student status of an assessment (checking native Moodle quiz_attempts).
     */
    public static function compute_effective_assessment_status(\stdClass $assessment, int $user_id): array {
        global $DB;

        $live_status = $assessment->status;
        $attempt_count = 0;
        $best_score_pct = null;

        if (!empty($assessment->quiz_id) && in_array($assessment->status, ['available', 'in_progress', 'completed', 'opted_out'], true)) {
            $quiz = $DB->get_record('quiz', ['id' => $assessment->quiz_id]);
            if ($quiz) {
                $finished = $DB->get_records('quiz_attempts', [
                    'quiz'   => $quiz->id,
                    'userid' => $user_id,
                    'state'  => 'finished',
                ], 'attempt ASC');
                $inprog = $DB->get_records_select(
                    'quiz_attempts',
                    "quiz = ? AND userid = ? AND state IN ('inprogress', 'overdue')",
                    [$quiz->id, $user_id]
                );
                $attempt_count = count($finished) + count($inprog);

                if (!empty($finished)) {
                    $best_raw = max(array_map(static fn($a) => (float)$a->sumgrades, $finished));
                    if ((float)$quiz->sumgrades > 0) {
                        $best_score_pct = round(($best_raw / (float)$quiz->sumgrades) * 100.0, 1);
                    }
                    if ($assessment->status !== 'opted_out') {
                        $live_status = 'completed';
                    }
                } else if (!empty($inprog) && $assessment->status !== 'opted_out') {
                    $live_status = 'in_progress';
                } else if ($assessment->status !== 'opted_out') {
                    $live_status = 'available';
                }

                // Sync persisted status when quiz progressed naturally in Moodle.
                if ($live_status !== $assessment->status && in_array($live_status, ['in_progress', 'completed', 'available'], true)) {
                    $DB->set_field('studyquestai_assessments', 'status', $live_status, ['id' => $assessment->id]);
                    $assessment->status = $live_status;
                }
            }
        }

        return [
            'status'         => $live_status,
            'attempt_count'  => $attempt_count,
            'best_score_pct' => $best_score_pct,
        ];
    }

    /**
     * Get authoritative student diagnostic panel state for a folder + current user.
     */
    public static function get_student_diagnostic_state(
        int $course_id,
        int $folder_id,
        int $user_id
    ): array {
        global $DB;

        $folder = $DB->get_record('studyquestai_folder', ['folderid' => $folder_id]);
        if (!$folder || empty($folder->ai_enabled)) {
            return [
                'ai_enabled'  => false,
                'bank_ready'  => false,
                'bank_status' => $folder ? ($folder->bank_status ?? 'idle') : 'idle',
            ];
        }

        $optin_rec = $DB->get_record('studyquestai_optin', ['folderid' => $folder_id, 'userid' => $user_id]);
        $opted_in = ($optin_rec !== false) ? (int)$optin_rec->optin : null;

        $doc_info = self::resolve_folder_document_status($course_id, $folder_id);
        $doc = $doc_info['document'];

        // Check notes file availability.
        $fs = get_file_storage();
        $modcontext = \context_module::instance($folder_id);
        $notes_file = $fs->get_file($modcontext->id, 'mod_folder', 'content', 0, '/', 'AI_Study_Notes.pdf')
            ?: $fs->get_file($modcontext->id, 'mod_folder', 'content', 0, '/', 'AI_Study_Notes.md');
        $notes_url = $notes_file
            ? \moodle_url::make_pluginfile_url(
                $modcontext->id, 'mod_folder', 'content', 0, '/', $notes_file->get_filename()
            )->out(false)
            : null;

        $bank_status = $folder->bank_status ?? 'idle';
        // Check active questions for this document if document exists.
        $active_bank_count = 0;
        if ($doc) {
            $active_bank_count = (int)$DB->count_records_sql(
                "SELECT COUNT(DISTINCT q.id)
                   FROM {studyquestai_questions} q
              LEFT JOIN {studyquestai_doc_questions} dq
                     ON dq.questionid = q.id AND dq.documentid = ?
                  WHERE q.courseid = ? AND q.status = 'active'
                    AND COALESCE(dq.assoc_status, 'active') = 'active'
                    AND (q.documentid = ? OR dq.documentid = ?)",
                [$doc->id, $course_id, $doc->id, $doc->id]
            );
        }

        // Handle teacher still preparing bank or folder PDF changed and awaiting bank update.
        $bank_ready = ($doc !== null)
            && ($bank_status !== 'preparing')
            && ($bank_status !== 'failed')
            && ($doc_info['matches_folder_pdf'] === true);

        // Legacy folder fallback: pre-Step 7 folder with a common quiz and no bank documents yet.
        $is_legacy_common = (!$doc && !empty($folder->quiz_id) && $bank_status !== 'preparing');

        // Look up student assessment for the current source document version (or latest in folder if opted out/pending).
        $assessment = null;
        if ($doc) {
            $assessment = $DB->get_record('studyquestai_assessments', [
                'userid'          => $user_id,
                'courseid'        => $course_id,
                'folderid'        => $folder_id,
                'documentid'      => $doc->id,
                'assessment_type' => 'diagnostic',
                'sequence_num'    => 1,
            ]);
        }

        $assessment_info = null;
        if ($assessment) {
            $eff = self::compute_effective_assessment_status($assessment, $user_id);
            $cm_exists = !empty($assessment->quiz_cmid)
                && $DB->record_exists('course_modules', ['id' => $assessment->quiz_cmid]);

            // If marked preparing too long without completion, flag failed safely for retry.
            if ($eff['status'] === 'preparing' && (time() - (int)$assessment->timemodified) > self::PREPARATION_STALE_SECONDS) {
                $eff['status'] = 'failed';
                $assessment->status = 'failed';
                $assessment->error_message = 'Diagnostic preparation timed out. Click retry to resume.';
                $DB->update_record('studyquestai_assessments', $assessment);
            }

            $quiz_url = ($cm_exists && in_array($eff['status'], ['available', 'in_progress', 'completed'], true) && $opted_in === 1)
                ? (new \moodle_url('/mod/quiz/view.php', ['id' => $assessment->quiz_cmid]))->out(false)
                : null;

            $assessment_info = [
                'assessment_id'     => (int)$assessment->id,
                'document_id'       => (int)$assessment->documentid,
                'doc_version'       => (int)$assessment->doc_version,
                'quiz_id'           => $assessment->quiz_id ? (int)$assessment->quiz_id : null,
                'quiz_cmid'         => $assessment->quiz_cmid ? (int)$assessment->quiz_cmid : null,
                'quiz_url'          => $quiz_url,
                'status'            => $eff['status'],
                'requested_count'   => (int)$assessment->requested_count,
                'actual_count'      => (int)$assessment->actual_count,
                'shortfall'         => (int)$assessment->shortfall,
                'bank_reused_count' => (int)$assessment->bank_reused_count,
                'generated_count'   => (int)$assessment->generated_count,
                'history_status'    => $assessment->history_status,
                'job_id'            => $assessment->job_id,
                'attempt_count'     => $eff['attempt_count'],
                'best_score_pct'    => $eff['best_score_pct'],
                'error_message'     => $assessment->error_message,
            ];
        }

        $legacy_quiz_url = ($is_legacy_common && !empty($folder->quiz_id))
            ? (new \moodle_url('/mod/quiz/view.php', ['id' => $folder->quiz_id]))->out(false)
            : null;

        return [
            'ai_enabled'        => true,
            'opted_in'          => $opted_in,
            'bank_ready'        => $bank_ready,
            'bank_status'       => $bank_status,
            'active_bank_count' => $active_bank_count,
            'document_id'       => $doc ? (int)$doc->id : null,
            'doc_version'       => $doc ? (int)$doc->doc_version : null,
            'matches_folder_pdf'=> $doc_info['matches_folder_pdf'],
            'notes_url'         => $notes_url,
            'is_legacy_common'  => $is_legacy_common,
            'legacy_quiz_url'   => $legacy_quiz_url,
            'assessment'        => $assessment_info,
        ];
    }

    /**
     * Concurrency-safe entry point when an authenticated student opts in or opens folder:
     * reuses any existing valid assessment for (student, course, folder, latest doc version),
     * checks bank readiness, and dispatches Python diagnostic prep job if needed.
     */
    public static function ensure_diagnostic_preparation_started(
        int $course_id,
        int $folder_id,
        int $user_id,
        int $requested_count = self::DEFAULT_DIAGNOSTIC_COUNT
    ): array {
        global $DB;

        $folder = $DB->get_record('studyquestai_folder', ['folderid' => $folder_id]);
        if (!$folder || empty($folder->ai_enabled)) {
            throw new \RuntimeException('StudyQuest AI is not enabled for this folder.', 400);
        }

        $user = $DB->get_record('user', ['id' => $user_id, 'deleted' => 0, 'suspended' => 0], '*', MUST_EXIST);
        $state = self::get_student_diagnostic_state($course_id, $folder_id, $user_id);

        if ($state['is_legacy_common']) {
            return [
                'status'     => 'legacy_ready',
                'notes_url'  => $state['notes_url'],
                'quiz_url'   => $state['legacy_quiz_url'],
            ];
        }

        if (!$state['bank_ready'] || empty($state['document_id'])) {
            return [
                'status'      => 'bank_not_ready',
                'bank_status' => $state['bank_status'],
                'notes_url'   => $state['notes_url'],
                'message'     => 'Question bank is not ready yet for the current PDF. Please wait for teacher preparation to complete.',
            ];
        }

        $doc_id = (int)$state['document_id'];
        $doc_ver = (int)$state['doc_version'];

        // Per-(student, course, folder, doc) Moodle lock prevents race conditions on double clicks.
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_studyquestai');
        $lockkey = "diag_{$course_id}_{$folder_id}_{$doc_id}_{$user_id}";
        $lock = $lockfactory->get_lock($lockkey, 15);
        if (!$lock) {
            return [
                'status'    => 'preparing',
                'notes_url' => $state['notes_url'],
                'message'   => 'Diagnostic preparation is already starting…',
            ];
        }

        try {
            $assessment = $DB->get_record('studyquestai_assessments', [
                'userid'          => $user_id,
                'courseid'        => $course_id,
                'folderid'        => $folder_id,
                'documentid'      => $doc_id,
                'assessment_type' => 'diagnostic',
                'sequence_num'    => 1,
            ]);

            if ($assessment) {
                $cm_valid = !empty($assessment->quiz_cmid)
                    && $DB->record_exists('course_modules', ['id' => $assessment->quiz_cmid]);

                // 1. Existing valid quiz (or re-opted-in student restoring access without recreating!).
                if ($cm_valid && in_array($assessment->status, ['available', 'in_progress', 'completed', 'opted_out'], true)) {
                    self::sync_student_quiz_access($course_id, (int)$assessment->quiz_cmid, $user->email, true);
                    if ($assessment->status === 'opted_out') {
                        $assessment->status = 'available';
                        $assessment->timemodified = time();
                        $DB->update_record('studyquestai_assessments', $assessment);
                    }
                    $eff = self::compute_effective_assessment_status($assessment, $user_id);
                    return [
                        'status'            => 'ready',
                        'assessment_status' => $eff['status'],
                        'assessment_id'     => (int)$assessment->id,
                        'quiz_cmid'         => (int)$assessment->quiz_cmid,
                        'quiz_url'          => (new \moodle_url('/mod/quiz/view.php', ['id' => $assessment->quiz_cmid]))->out(false),
                        'notes_url'         => $state['notes_url'],
                        'actual_count'      => (int)$assessment->actual_count,
                        'requested_count'   => (int)$assessment->requested_count,
                        'shortfall'         => (int)$assessment->shortfall,
                        'reused'            => true,
                    ];
                }

                // 2. Actively preparing (check freshness).
                if ($assessment->status === 'preparing' && !empty($assessment->job_id)
                    && (time() - (int)$assessment->timemodified) <= self::PREPARATION_STALE_SECONDS
                ) {
                    return [
                        'status'        => 'preparing',
                        'assessment_id' => (int)$assessment->id,
                        'job_id'        => $assessment->job_id,
                        'notes_url'     => $state['notes_url'],
                        'message'       => 'Preparing your personalized diagnostic assessment…',
                    ];
                }

                // 3. Prior failure, opted_out without quiz, or stale orphaned prep -> reset for retry.
                $assessment->status        = 'preparing';
                $assessment->error_message = null;
                $assessment->job_id        = null;
                $assessment->requested_count = $requested_count;
                $assessment->timemodified  = time();
                $DB->update_record('studyquestai_assessments', $assessment);
            } else {
                $now = time();
                $assessment = new \stdClass();
                $assessment->userid          = $user_id;
                $assessment->courseid        = $course_id;
                $assessment->folderid        = $folder_id;
                $assessment->documentid      = $doc_id;
                $assessment->doc_version     = $doc_ver;
                $assessment->assessment_type = 'diagnostic';
                $assessment->sequence_num    = 1;
                $assessment->status          = 'preparing';
                $assessment->requested_count = $requested_count;
                $assessment->actual_count    = 0;
                $assessment->shortfall       = 0;
                $assessment->bank_reused_count = 0;
                $assessment->generated_count = 0;
                $assessment->timecreated     = $now;
                $assessment->timemodified    = $now;
                $assessment->id = $DB->insert_record('studyquestai_assessments', $assessment);
            }

            // Trigger Python backend POST /assessments/diagnostic/prepare.
            $cm = get_coursemodule_from_id('folder', $folder_id, $course_id, false, MUST_EXIST);
            $section_num = (int)$DB->get_field('course_sections', 'section', ['id' => $cm->section]);

            $payload = json_encode([
                'assessment_id'   => (int)$assessment->id,
                'user_id'         => $user_id,
                'course_id'       => $course_id,
                'folder_id'       => $folder_id,
                'section_num'     => $section_num,
                'document_id'     => $doc_id,
                'doc_version'     => $doc_ver,
                'requested_count' => $requested_count,
            ]);

            $ch = curl_init(rtrim(STUDYQUESTAI_FLASK_URL, '/') . '/assessments/diagnostic/prepare');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
            ]);
            $resp = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curl_err = curl_error($ch);
            curl_close($ch);

            if ($curl_err || ($http_code !== 200 && $http_code !== 202)) {
                $err_msg = $curl_err ?: "AI backend returned HTTP $http_code: " . substr((string)$resp, 0, 250);
                $assessment->status = 'failed';
                $assessment->error_message = $err_msg;
                $assessment->timemodified = time();
                $DB->update_record('studyquestai_assessments', $assessment);
                return [
                    'status'        => 'failed',
                    'assessment_id' => (int)$assessment->id,
                    'notes_url'     => $state['notes_url'],
                    'error'         => $err_msg,
                ];
            }

            $decoded = json_decode((string)$resp, true);
            $job_id = $decoded['job_id'] ?? null;
            if (!$job_id) {
                $err_msg = 'AI backend did not return a valid job_id';
                $assessment->status = 'failed';
                $assessment->error_message = $err_msg;
                $assessment->timemodified = time();
                $DB->update_record('studyquestai_assessments', $assessment);
                return [
                    'status'        => 'failed',
                    'assessment_id' => (int)$assessment->id,
                    'notes_url'     => $state['notes_url'],
                    'error'         => $err_msg,
                ];
            }

            $assessment->job_id = $job_id;
            $assessment->timemodified = time();
            $DB->update_record('studyquestai_assessments', $assessment);

            return [
                'status'        => 'preparing',
                'assessment_id' => (int)$assessment->id,
                'job_id'        => $job_id,
                'notes_url'     => $state['notes_url'],
                'message'       => 'Preparing your personalized diagnostic assessment…',
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Restrict access on student opt-out WITHOUT deleting assessments or quiz attempts.
     */
    public static function handle_student_optout(int $course_id, int $folder_id, int $user_id): void {
        global $DB;

        $user = $DB->get_record('user', ['id' => $user_id]);
        $assessments = $DB->get_records('studyquestai_assessments', [
            'userid'   => $user_id,
            'courseid' => $course_id,
            'folderid' => $folder_id,
        ]);

        foreach ($assessments as $a) {
            if (!empty($a->quiz_cmid)) {
                self::sync_student_quiz_access($course_id, (int)$a->quiz_cmid, $user ? $user->email : null, false);
            }
            if ($a->status === 'preparing') {
                $a->status = 'opted_out';
                $a->timemodified = time();
                $DB->update_record('studyquestai_assessments', $a);
            }
        }
    }

    /**
     * Create a student-specific native Moodle quiz via `add_moduleinfo()`, map & reuse
     * questions via `quiz_mapper`, link `studyquestai_assessment_questions`, verify integrity,
     * and roll back cleanly on partial failure.
     *
     * Called by Python backend via `assessment_api.php` (`action = publish_quiz`).
     */
    public static function publish_student_diagnostic_quiz(array $payload): array {
        unset($payload['_adaptive']);
        // Serialize assignments with adaptive publication's last exposure check, across documents.
        $scope=adaptive_service::lock('adaptive_scope_'.(int)($payload['course_id']??0).'_'.(int)($payload['user_id']??0));
        try {
            return self::publish_student_quiz($payload);
        } finally {
            $scope->release();
        }
    }
    /** Only the authoritative adaptive service supplies a preallocated adaptive assessment row. */
    public static function publish_student_adaptive_quiz(array $payload): array {
        $payload['_adaptive']=true;
        return self::publish_student_quiz($payload);
    }
    private static function publish_student_quiz(array $payload): array {
        global $DB;

        $adaptive=!empty($payload['_adaptive']);
        if ($adaptive && !$DB->is_transaction_started()) {
            throw new \RuntimeException('Adaptive publication requires an outer transaction');
        }
        $assessment_id   = (int)($payload['assessment_id'] ?? 0);
        $user_id         = (int)($payload['user_id'] ?? 0);
        $course_id       = (int)($payload['course_id'] ?? 0);
        $folder_id       = (int)($payload['folder_id'] ?? 0);
        $document_id     = (int)($payload['document_id'] ?? 0);
        $questions       = $payload['questions'] ?? [];
        $requested_count = (int)($payload['requested_count'] ?? self::DEFAULT_DIAGNOSTIC_COUNT);
        $shortfall       = (int)($payload['shortfall'] ?? 0);
        $bank_reused     = (int)($payload['bank_reused_count'] ?? count($questions));
        $generated_cnt   = (int)($payload['generated_count'] ?? 0);
        $history_status  = isset($payload['history_status']) ? mb_substr((string)$payload['history_status'], 0, 40, 'UTF-8') : null;

        if ($user_id <= 0 || $course_id <= 0 || $folder_id <= 0 || $document_id <= 0 || !is_array($questions) || empty($questions)) {
            throw new \InvalidArgumentException('user_id, course_id, folder_id, document_id, and non-empty questions are required', 400);
        }

        $course = $DB->get_record('course', ['id' => $course_id], '*', MUST_EXIST);
        $coursecontext = \context_course::instance($course_id);
        $student = $DB->get_record('user', ['id' => $user_id, 'deleted' => 0, 'suspended' => 0], '*', MUST_EXIST);
        if (!is_siteadmin($student->id) && !is_enrolled($coursecontext, $student->id, '', true)) {
            throw new \RuntimeException("Forbidden: target student $user_id is not enrolled in course $course_id", 403);
        }

        $doc = $DB->get_record('studyquestai_documents', ['id' => $document_id, 'courseid' => $course_id], '*', MUST_EXIST);
        $folder_cm = get_coursemodule_from_id('folder', $folder_id, $course_id, false, MUST_EXIST);
        $section_num = isset($payload['section_num'])
            ? (int)$payload['section_num']
            : (int)$DB->get_field('course_sections', 'section', ['id' => $folder_cm->section]);

        $lockfactory = \core\lock\lock_config::get_lock_factory('local_studyquestai');
        $lock = $lockfactory->get_lock("publish_{$course_id}_{$folder_id}_{$document_id}_{$user_id}", 20);
        if (!$lock) {
            throw new \RuntimeException('Concurrent quiz publication already in progress', 409);
        }

        $created_cmid = 0;

        try {
            // Locate or create assessment row inside initial check.
            $assessment = $assessment_id > 0
                ? $DB->get_record('studyquestai_assessments', ['id' => $assessment_id, 'userid' => $user_id, 'courseid' => $course_id])
                : null;
            if ($assessment && $assessment->assessment_type!==($adaptive?'adaptive':'diagnostic')) {throw new \RuntimeException('Assessment type mismatch');}
            if ($adaptive && !$assessment) {throw new \RuntimeException('Adaptive publication requires an authorized construction row');}
            if (!$assessment) {
                $assessment = $DB->get_record('studyquestai_assessments', [
                    'userid'          => $user_id,
                    'courseid'        => $course_id,
                    'folderid'        => $folder_id,
                    'documentid'      => $document_id,
                    'assessment_type' => 'diagnostic',
                    'sequence_num'    => 1,
                ]);
            }

            if ($assessment && !empty($assessment->quiz_cmid)) {
                $cm_exists = $DB->record_exists('course_modules', ['id' => $assessment->quiz_cmid]);
                $assigned_cnt = $DB->count_records('studyquestai_assessment_questions', ['assessmentid' => $assessment->id]);
                if ($cm_exists && $assigned_cnt > 0 && in_array($assessment->status, ['available', 'in_progress', 'completed'], true)) {
                    self::sync_student_quiz_access($course_id, (int)$assessment->quiz_cmid, $student->email, true);
                    $rows = array_values($DB->get_records('studyquestai_assessment_questions', ['assessmentid' => $assessment->id], 'slot_number ASC'));
                    return [
                        'status'            => 'ok',
                        'reused_assessment' => true,
                        'assessment_id'     => (int)$assessment->id,
                        'quiz_id'           => (int)$assessment->quiz_id,
                        'quiz_cmid'         => (int)$assessment->quiz_cmid,
                        'actual_count'      => (int)$assessment->actual_count,
                        'shortfall'         => (int)$assessment->shortfall,
                        'assigned_questions'=> $rows,
                    ];
                }
            }

            $now = time();
            if (!$assessment) {
                $assessment = new \stdClass();
                $assessment->userid            = $user_id;
                $assessment->courseid          = $course_id;
                $assessment->folderid          = $folder_id;
                $assessment->documentid        = $document_id;
                $assessment->doc_version       = (int)$doc->doc_version;
                $assessment->assessment_type   = 'diagnostic';
                $assessment->sequence_num      = 1;
                $assessment->status            = 'preparing';
                $assessment->requested_count   = $requested_count;
                $assessment->actual_count      = 0;
                $assessment->shortfall         = $shortfall;
                $assessment->bank_reused_count = $bank_reused;
                $assessment->generated_count   = $generated_cnt;
                $assessment->history_status    = $history_status;
                $assessment->timecreated       = $now;
                $assessment->timemodified      = $now;
                $assessment->id = $DB->insert_record('studyquestai_assessments', $assessment);
            }

            // Respect opt-out if student opted out while generation was running!
            $optin_rec = $DB->get_record('studyquestai_optin', ['folderid' => $folder_id, 'userid' => $user_id]);
            $is_opted_in = !$optin_rec || ((int)$optin_rec->optin === 1);

            // 1. Create dedicated native Moodle quiz activity restricted to this student.
            $quizmodule = $DB->get_record('modules', ['name' => 'quiz'], '*', MUST_EXIST);
            $folder_inst = $DB->get_record('folder', ['id' => $folder_cm->instance]);
            $label_base = $folder_inst ? trim($folder_inst->name) : 'Module';
            $student_label = trim(fullname($student)) ?: $student->username;
            $quiz_name = \core_text::substr("AI Diagnostic: {$label_base} ({$student_label})", 0, 250);

            if ($adaptive) {
                $label=\local_studyquestai\output\learning_dashboard::filename($doc->filename);
                $quiz_name=\core_text::substr('AI Adaptive Assessment: '.pathinfo($label,PATHINFO_FILENAME),0,200).' — '.(int)$assessment->sequence_num;
            }
            $mod = new \stdClass();
            $mod->course               = $course_id;
            $mod->module               = $quizmodule->id;
            $mod->modulename           = 'quiz';
            $mod->name                 = $quiz_name;
            $mod->intro                = $adaptive?'<p>Personalized adaptive assessment prepared by StudyQuest AI.</p>':'<p>Personalized diagnostic assessment generated by StudyQuest AI.</p>';
            $mod->introformat          = FORMAT_HTML;
            $mod->section              = $section_num;
            $mod->visible              = 1;
            $mod->visibleoncoursepage  = 1;
            $mod->cmidnumber           = ($adaptive?'sqai_adaptive_':'sqai_diag_') . $assessment->id;
            $mod->availability         = self::build_student_quiz_availability($student->email, $is_opted_in);
            $mod->quizpassword         = '';
            $mod->grade                = (float)count($questions);
            $mod->sumgrades            = 0;
            $mod->questionsperpage     = 1;
            $mod->shuffleanswers       = 1;
            $mod->preferredbehaviour   = 'deferredfeedback';
            $mod->timeopen             = 0;
            $mod->timeclose            = 0;
            $mod->timelimit            = 0;
            $mod->attempts             = $adaptive ? (int)($payload['adaptive_attempts']??1) : 0;
            $mod->grademethod          = 1;
            $mod->decimalpoints        = 2;
            $mod->questiondecimalpoints = -1;
            quiz_review_service::populate_quiz_module_review_options($mod, $course_id);

            $modinfo = add_moduleinfo($mod, $course);
            $created_cmid = (int)$modinfo->coursemodule;
            $quiz_id      = (int)$modinfo->instance;
            $modcontext   = \context_module::instance($created_cmid);

            if($adaptive && defined('CLI_SCRIPT') && CLI_SCRIPT && self::$adaptive_testhook!==null){(self::$adaptive_testhook)($created_cmid);}

            // 2. Map & reuse native Moodle questions and pin version references.
            $map_result = quiz_mapper::add_questions_to_quiz(
                $course_id,
                $quiz_id,
                $created_cmid,
                (int)$modcontext->id,
                $questions
            );

            // 3. Persist studyquestai_assessment_questions + finalize assessment atomically.
            $transaction = $DB->start_delegated_transaction();
            try {
                // Clear stale partial rows if resetting an earlier failed attempt.
                $DB->delete_records('studyquestai_assessment_questions', ['assessmentid' => $assessment->id]);

                $assigned_rows = [];
                foreach ($map_result['mappings'] as $idx => $mp) {
                    $qid = !empty($mp['question_id']) ? (int)$mp['question_id'] : (int)($questions[$idx]['question_id'] ?? 0);
                    $qvid = !empty($mp['qversion_id']) ? (int)$mp['qversion_id'] : (int)($questions[$idx]['qversion_id'] ?? 0);
                    if ($qid <= 0 || $qvid <= 0) {
                        throw new \RuntimeException("Question at index $idx is missing persistent question_id or qversion_id");
                    }

                    $aq = new \stdClass();
                    $aq->assessmentid      = (int)$assessment->id;
                    $aq->questionid        = $qid;
                    $aq->qversionid        = $qvid;
                    $aq->moodle_questionid = (int)$mp['moodle_questionid'];
                    $aq->quiz_slot_id      = $mp['quiz_slot_id'] ?? null;
                    $aq->slot_number       = (int)($mp['slot_number'] ?? ($idx + 1));
                    $aq->timecreated       = time();
                    $aq->id = $DB->insert_record('studyquestai_assessment_questions', $aq);
                    $assigned_rows[] = $aq;
                }

                // Verify slot & question integrity before committing.
                $slot_count = (int)$DB->count_records('quiz_slots', ['quizid' => $quiz_id]);
                if ($slot_count !== count($questions) || count($assigned_rows) !== count($questions)) {
                    throw new \RuntimeException(
                        "Integrity check mismatch: expected " . count($questions) .
                        " slots/assignments, got slots=$slot_count assigned=" . count($assigned_rows)
                    );
                }

                $assessment->quiz_id           = $quiz_id;
                $assessment->quiz_cmid         = $created_cmid;
                $assessment->status            = $is_opted_in ? 'available' : 'opted_out';
                $assessment->requested_count   = $requested_count;
                $assessment->actual_count      = count($assigned_rows);
                $assessment->shortfall         = max(0, $requested_count - count($assigned_rows));
                $assessment->bank_reused_count = $bank_reused;
                $assessment->generated_count   = $generated_cnt;
                $assessment->history_status    = $history_status;
                $assessment->error_message     = null;
                $assessment->timemodified      = time();
                $DB->update_record('studyquestai_assessments', $assessment);

                $transaction->allow_commit();
            } catch (\Throwable $txe) {
                $transaction->rollback($txe);
            }

            rebuild_course_cache($course_id, true);

            return [
                'status'            => 'ok',
                'reused_assessment' => false,
                'assessment_id'     => (int)$assessment->id,
                'user_id'           => $user_id,
                'course_id'         => $course_id,
                'folder_id'         => $folder_id,
                'document_id'       => $document_id,
                'doc_version'       => (int)$doc->doc_version,
                'quiz_id'           => $quiz_id,
                'quiz_cmid'         => $created_cmid,
                'quiz_url'          => (new \moodle_url('/mod/quiz/view.php', ['id' => $created_cmid]))->out(false),
                'assessment_status' => $assessment->status,
                'actual_count'      => (int)$assessment->actual_count,
                'requested_count'   => (int)$assessment->requested_count,
                'shortfall'         => (int)$assessment->shortfall,
                'bank_reused_count' => (int)$assessment->bank_reused_count,
                'generated_count'   => (int)$assessment->generated_count,
                'moodle_reused_questions' => (int)$map_result['reused_count'],
                'moodle_created_questions' => (int)$map_result['created_count'],
                'assigned_questions'=> $assigned_rows,
            ];
        } catch (\Throwable $e) {
            // Adaptive publication owns an outer transaction. Core module deletion can
            // create recycle-bin temporary indexes and implicitly commit on MySQL.
            // Let the caller roll back all native and custom rows instead.
            if ($adaptive) { throw $e; }
            // Clean up partially created empty/broken Moodle quiz on failure!
            if ($created_cmid > 0 && $DB->record_exists('course_modules', ['id' => $created_cmid])) {
                try {
                    course_delete_module($created_cmid);
                } catch (\Throwable $cleanup_err) {
                    debugging('Failed cleaning up partial quiz cmid=' . $created_cmid . ': ' . $cleanup_err->getMessage(), DEBUG_DEVELOPER);
                }
            }
            if (!empty($assessment) && !empty($assessment->id)) {
                $DB->set_field('studyquestai_assessments', 'status', 'failed', ['id' => $assessment->id]);
                $DB->set_field('studyquestai_assessments', 'error_message', $e->getMessage(), ['id' => $assessment->id]);
                $DB->set_field('studyquestai_assessments', 'quiz_id', null, ['id' => $assessment->id]);
                $DB->set_field('studyquestai_assessments', 'quiz_cmid', null, ['id' => $assessment->id]);
                $DB->set_field('studyquestai_assessments', 'timemodified', time(), ['id' => $assessment->id]);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Record assessment failure cleanly in DB.
     */
    public static function mark_assessment_failed(int $assessment_id, int $course_id, string $error_message): array {
        global $DB;

        $rec = $DB->get_record('studyquestai_assessments', ['id' => $assessment_id, 'courseid' => $course_id]);
        if (!$rec) {
            throw new \InvalidArgumentException("Assessment id=$assessment_id not found in course $course_id", 404);
        }
        $rec->status = 'failed';
        $rec->error_message = $error_message;
        $rec->timemodified = time();
        $DB->update_record('studyquestai_assessments', $rec);
        return ['status' => 'ok', 'assessment_id' => $assessment_id, 'new_status' => 'failed'];
    }

    /**
     * List assessments for a course/folder, restricted to teacher or owning student.
     */
    public static function list_assessments(
        int $course_id,
        ?int $folder_id = null,
        ?int $filter_user_id = null,
        bool $include_questions = false,
        bool $include_answer_keys = false
    ): array {
        global $DB;

        $where = ['a.courseid = :courseid'];
        $params = ['courseid' => $course_id];
        if ($folder_id !== null && $folder_id > 0) {
            $where[] = 'a.folderid = :folderid';
            $params['folderid'] = $folder_id;
        }
        if ($filter_user_id !== null && $filter_user_id > 0) {
            $where[] = 'a.userid = :userid';
            $params['userid'] = $filter_user_id;
        }

        $sql = "SELECT a.*, u.username, u.firstname, u.lastname, d.filename AS document_filename
                  FROM {studyquestai_assessments} a
                  JOIN {user} u ON u.id = a.userid
                  JOIN {studyquestai_documents} d ON d.id = a.documentid
                 WHERE " . implode(' AND ', $where) . "
              ORDER BY a.timemodified DESC, a.id DESC";
        $recs = $DB->get_records_sql($sql, $params);

        $out = [];
        foreach ($recs as $r) {
            $eff = self::compute_effective_assessment_status($r, (int)$r->userid);
            $item = [
                'assessment_id'     => (int)$r->id,
                'user_id'           => (int)$r->userid,
                'username'          => $r->username,
                'student_name'      => trim($r->firstname . ' ' . $r->lastname),
                'course_id'         => (int)$r->courseid,
                'folder_id'         => (int)$r->folderid,
                'document_id'       => (int)$r->documentid,
                'doc_version'       => (int)$r->doc_version,
                'document_filename' => $r->document_filename,
                'quiz_id'           => $r->quiz_id ? (int)$r->quiz_id : null,
                'quiz_cmid'         => $r->quiz_cmid ? (int)$r->quiz_cmid : null,
                'quiz_url'          => $r->quiz_cmid
                    ? (new \moodle_url('/mod/quiz/view.php', ['id' => $r->quiz_cmid]))->out(false)
                    : null,
                'assessment_type'   => $r->assessment_type,
                'sequence_num'      => (int)$r->sequence_num,
                'status'            => $eff['status'],
                'attempt_count'     => $eff['attempt_count'],
                'best_score_pct'    => $eff['best_score_pct'],
                'requested_count'   => (int)$r->requested_count,
                'actual_count'      => (int)$r->actual_count,
                'shortfall'         => (int)$r->shortfall,
                'bank_reused_count' => (int)$r->bank_reused_count,
                'generated_count'   => (int)$r->generated_count,
                'history_status'    => $r->history_status,
                'timecreated'       => (int)$r->timecreated,
                'timemodified'      => (int)$r->timemodified,
            ];

            if ($include_questions) {
                $aq_sql = "SELECT aq.*, qv.question_text, qv.question_type, qv.difficulty, qv.correct_index,
                                  qv.topic_label, qv.subtopic_label, mq.moodle_qbankentryid, mq.moodle_version
                             FROM {studyquestai_assessment_questions} aq
                             JOIN {studyquestai_qversions} qv ON qv.id = aq.qversionid
                        LEFT JOIN {studyquestai_moodle_qmap} mq ON mq.qversionid = aq.qversionid
                            WHERE aq.assessmentid = ?
                         ORDER BY aq.slot_number ASC";
                $qrows = $DB->get_records_sql($aq_sql, [$r->id]);
                $item['questions'] = [];
                foreach ($qrows as $qr) {
                    $qentry = [
                        'id'                  => (int)$qr->id,
                        'question_id'         => (int)$qr->questionid,
                        'qversion_id'         => (int)$qr->qversionid,
                        'moodle_questionid'   => $qr->moodle_questionid ? (int)$qr->moodle_questionid : null,
                        'moodle_qbankentryid' => $qr->moodle_qbankentryid ? (int)$qr->moodle_qbankentryid : null,
                        'moodle_version'      => $qr->moodle_version ? (int)$qr->moodle_version : null,
                        'quiz_slot_id'        => $qr->quiz_slot_id ? (int)$qr->quiz_slot_id : null,
                        'slot_number'         => (int)$qr->slot_number,
                        'question'            => $qr->question_text,
                        'question_type'       => $qr->question_type,
                        'difficulty'          => $qr->difficulty,
                        'topic'               => $qr->topic_label,
                        'subtopic'            => $qr->subtopic_label,
                    ];
                    if ($include_answer_keys) {
                        $qentry['correct_index'] = (int)$qr->correct_index;
                    }
                    $item['questions'][] = $qentry;
                }
            }

            $out[] = $item;
        }

        return [
            'status'      => 'ok',
            'course_id'   => $course_id,
            'count'       => count($out),
            'assessments' => $out,
        ];
    }
}
