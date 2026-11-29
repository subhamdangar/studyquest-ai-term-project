<?php
/**
 * Centralized Quiz Review Configuration & Migration Service (Step 9A) for StudyQuest AI.
 *
 * Uses Moodle 4.4.12's native `\mod_quiz\question\display_options` constants cleanly so all
 * future and migrated StudyQuest AI diagnostic/adaptive quizzes apply consistent, course-level
 * review policies while keeping answers, correctness, marks, and feedback strictly hidden during
 * active attempts.
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

use mod_quiz\question\display_options;

class quiz_review_service {

    /** Native Moodle review fields mapped to `{quiz}.review*` column names. */
    public const REVIEW_COLUMNS = [
        'attempt'          => 'reviewattempt',
        'correctness'      => 'reviewcorrectness',
        'maxmarks'         => 'reviewmaxmarks',
        'marks'            => 'reviewmarks',
        'specificfeedback' => 'reviewspecificfeedback',
        'generalfeedback'  => 'reviewgeneralfeedback',
        'rightanswer'      => 'reviewrightanswer',
        'overallfeedback'  => 'reviewoverallfeedback',
    ];

    /** Moodle mod_form / quiz_process_options time suffixes -> display_options bitmasks. */
    public static function get_time_bitmasks(): array {
        return [
            'during'      => display_options::DURING,
            'immediately' => display_options::IMMEDIATELY_AFTER,
            'open'        => display_options::LATER_WHILE_OPEN,
            'closed'      => display_options::AFTER_CLOSE,
        ];
    }

    /** Bitmask covering all post-submission phases (no closing date & closed quizzes alike). */
    public static function get_post_submission_mask(): int {
        return display_options::IMMEDIATELY_AFTER
            | display_options::LATER_WHILE_OPEN
            | display_options::AFTER_CLOSE;
    }

    /** Automatic default Step 9A + Step 9I review and investigation policy. */
    public static function get_default_settings(): array {
        return [
            'allow_attempt_review' => true,
            'show_correctness'     => true,
            'show_marks'           => true,
            'show_right_answer'    => true,
            'show_feedback'        => true,
            'preferredbehaviour'   => 'deferredfeedback',
            'investigation_mode'   => 'manual',
            'max_concurrent_jobs'  => 2,
            'auto_retry_enabled'   => true,
            'max_retry_attempts'   => 3,
            'daily_job_limit'      => 50,
        ];
    }

    /** Normalize raw boolean flags and investigation queue bounds cleanly over a base configuration. */
    public static function normalize_settings(array $input, ?array $base = null): array {
        $defaults = $base ?? self::get_default_settings();
        $bool_keys = [
            'allow_attempt_review',
            'show_correctness',
            'show_marks',
            'show_right_answer',
            'show_feedback',
            'auto_retry_enabled',
        ];

        $out = [
            'preferredbehaviour' => 'deferredfeedback',
        ];
        foreach ($bool_keys as $k) {
            if (array_key_exists($k, $input)) {
                $v = $input[$k];
                if (is_bool($v)) {
                    $out[$k] = $v;
                } elseif (is_int($v) || is_float($v)) {
                    $out[$k] = ((int)$v) !== 0;
                } else {
                    $str = strtolower(trim((string)$v));
                    $out[$k] = in_array($str, ['1', 'true', 'yes', 'on'], true);
                }
            } else {
                $out[$k] = (bool)($defaults[$k] ?? true);
            }
        }

        $mode = strtolower(trim((string)($input['investigation_mode'] ?? ($defaults['investigation_mode'] ?? 'manual'))));
        if (!in_array($mode, ['manual', 'automatic'], true)) {
            throw new \InvalidArgumentException("Invalid investigation_mode '{$mode}'; expected manual or automatic.", 400);
        }
        $out['investigation_mode'] = $mode;

        $conc = isset($input['max_concurrent_jobs'])
            ? (int)$input['max_concurrent_jobs']
            : (int)($defaults['max_concurrent_jobs'] ?? 2);
        $out['max_concurrent_jobs'] = max(1, min(5, $conc));

        $retries = isset($input['max_retry_attempts'])
            ? (int)$input['max_retry_attempts']
            : (int)($defaults['max_retry_attempts'] ?? 3);
        $out['max_retry_attempts'] = max(1, min(5, $retries));

        $daily = isset($input['daily_job_limit'])
            ? (int)$input['daily_job_limit']
            : (int)($defaults['daily_job_limit'] ?? 50);
        $out['daily_job_limit'] = max(1, min(1000, $daily));

        return $out;
    }

    /**
     * Convert coarse teacher-friendly settings into Moodle's 8 `{quiz}.review*` bitmasks.
     * Answers, correctness, marks, and feedback are NEVER enabled during an active attempt.
     */
    public static function compute_review_bitmasks(array $settings): array {
        $norm = self::normalize_settings($settings);
        $post = self::get_post_submission_mask();

        $allow_review = $norm['allow_attempt_review'];
        $corr_mask    = ($allow_review && $norm['show_correctness'])  ? $post : 0;
        $marks_mask   = ($allow_review && $norm['show_marks'])        ? $post : 0;
        $right_mask   = ($allow_review && $norm['show_right_answer']) ? $post : 0;
        $fb_mask      = ($allow_review && $norm['show_feedback'])     ? $post : 0;

        return [
            'reviewattempt'          => display_options::DURING | ($allow_review ? $post : 0),
            'reviewcorrectness'      => $corr_mask,
            'reviewmaxmarks'         => $marks_mask,
            'reviewmarks'            => $marks_mask,
            'reviewspecificfeedback' => $fb_mask,
            'reviewgeneralfeedback'  => $fb_mask,
            'reviewrightanswer'      => $right_mask,
            'reviewoverallfeedback'  => $fb_mask,
        ];
    }

    /** Decode quiz review bitmasks into an explicit per-phase boolean matrix for reporting/APIs. */
    public static function describe_policy_matrix(array $row_or_masks): array {
        $times = self::get_time_bitmasks();
        $matrix = [];
        foreach (self::REVIEW_COLUMNS as $field => $col) {
            $val = is_array($row_or_masks)
                ? (int)($row_or_masks[$col] ?? 0)
                : (int)($row_or_masks->$col ?? 0);
            $phases = ['value' => $val];
            foreach ($times as $tname => $tbit) {
                $phases[$tname] = (($val & $tbit) !== 0);
            }
            $matrix[$field] = $phases;
        }
        return $matrix;
    }

    /** Retrieve effective course-level review configuration (falls back cleanly to Step 9A defaults). */
    public static function get_course_settings(int $course_id): array {
        global $DB;

        if ($course_id <= 0) {
            throw new \InvalidArgumentException('Valid course_id is required', 400);
        }
        if (!$DB->record_exists('course', ['id' => $course_id])) {
            throw new \InvalidArgumentException("Course id={$course_id} not found", 404);
        }

        $rec = null;
        if ($DB->get_manager()->table_exists(new \xmldb_table('studyquestai_review_cfg'))) {
            $rec = $DB->get_record('studyquestai_review_cfg', ['courseid' => $course_id]);
        }

        if ($rec) {
            $raw_cfg = [
                'allow_attempt_review' => (int)$rec->allow_attempt_review === 1,
                'show_correctness'     => (int)$rec->show_correctness === 1,
                'show_marks'           => (int)$rec->show_marks === 1,
                'show_right_answer'    => (int)$rec->show_right_answer === 1,
                'show_feedback'        => (int)$rec->show_feedback === 1,
            ];
            if (property_exists($rec, 'investigation_mode') && $rec->investigation_mode !== null) {
                $raw_cfg['investigation_mode'] = (string)$rec->investigation_mode;
            }
            if (property_exists($rec, 'max_concurrent_jobs') && $rec->max_concurrent_jobs !== null) {
                $raw_cfg['max_concurrent_jobs'] = (int)$rec->max_concurrent_jobs;
            }
            if (property_exists($rec, 'auto_retry_enabled') && $rec->auto_retry_enabled !== null) {
                $raw_cfg['auto_retry_enabled'] = (int)$rec->auto_retry_enabled === 1;
            }
            if (property_exists($rec, 'max_retry_attempts') && $rec->max_retry_attempts !== null) {
                $raw_cfg['max_retry_attempts'] = (int)$rec->max_retry_attempts;
            }
            if (property_exists($rec, 'daily_job_limit') && $rec->daily_job_limit !== null) {
                $raw_cfg['daily_job_limit'] = (int)$rec->daily_job_limit;
            }
            $settings = self::normalize_settings($raw_cfg);
            $is_default = false;
            $modifiedby = $rec->modifiedby ? (int)$rec->modifiedby : null;
            $timemodified = (int)$rec->timemodified;
        } else {
            $settings = self::get_default_settings();
            $is_default = true;
            $modifiedby = null;
            $timemodified = 0;
        }

        $bitmasks = self::compute_review_bitmasks($settings);

        return array_merge($settings, [
            'course_id'    => $course_id,
            'is_default'   => $is_default,
            'modifiedby'   => $modifiedby,
            'timemodified' => $timemodified,
            'bitmasks'     => $bitmasks,
            'matrix'       => self::describe_policy_matrix($bitmasks),
        ]);
    }

    /**
     * Populate BOTH Moodle's `quiz_process_options()` form checkbox properties
     * (`attemptduring`, `attemptimmediately`, `attemptopen`, `attemptclosed`, ...)
     * AND the `{quiz}.review*` fields on `$mod` prior to `add_moduleinfo()`, so
     * `quiz_add_instance()` never zeroes out post-submission review permissions.
     */
    public static function populate_quiz_module_review_options(\stdClass $mod, int $course_id): array {
        $cfg = self::get_course_settings($course_id);
        $masks = $cfg['bitmasks'];
        $times = self::get_time_bitmasks();

        $mod->preferredbehaviour = 'deferredfeedback';

        foreach (self::REVIEW_COLUMNS as $field => $col) {
            $mask = (int)$masks[$col];
            $mod->$col = $mask;
            foreach ($times as $whenname => $whenbit) {
                $formprop = $field . $whenname;
                $mod->$formprop = (($mask & $whenbit) !== 0) ? 1 : 0;
            }
        }

        return $masks;
    }

    /** Persist course-level quiz review configuration and optionally apply to existing managed quizzes. */
    public static function save_course_settings(
        int $course_id,
        array $settings_input,
        int $actor_userid = 0,
        bool $apply_existing = false,
        bool $include_legacy_ai = false
    ): array {
        global $DB;

        $current = self::get_course_settings($course_id);
        $merged = self::normalize_settings($settings_input, $current);
        $now = time();

        $transaction = $DB->start_delegated_transaction();
        try {
            $existing = $DB->get_record('studyquestai_review_cfg', ['courseid' => $course_id]);
            $row = (object)[
                'courseid'             => $course_id,
                'allow_attempt_review' => $merged['allow_attempt_review'] ? 1 : 0,
                'show_correctness'     => $merged['show_correctness'] ? 1 : 0,
                'show_marks'           => $merged['show_marks'] ? 1 : 0,
                'show_right_answer'    => $merged['show_right_answer'] ? 1 : 0,
                'show_feedback'        => $merged['show_feedback'] ? 1 : 0,
                'modifiedby'           => $actor_userid > 0 ? $actor_userid : null,
                'timemodified'         => $now,
            ];
            if ($DB->get_manager()->field_exists('studyquestai_review_cfg', 'investigation_mode')) {
                $row->investigation_mode  = $merged['investigation_mode'];
                $row->max_concurrent_jobs = $merged['max_concurrent_jobs'];
                $row->auto_retry_enabled  = $merged['auto_retry_enabled'] ? 1 : 0;
                $row->max_retry_attempts  = $merged['max_retry_attempts'];
                $row->daily_job_limit     = $merged['daily_job_limit'];
            }
            if ($existing) {
                $row->id = (int)$existing->id;
                $row->timecreated = (int)$existing->timecreated;
                $DB->update_record('studyquestai_review_cfg', $row);
            } else {
                $row->timecreated = $now;
                $DB->insert_record('studyquestai_review_cfg', $row);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        $saved = self::get_course_settings($course_id);
        $apply_report = null;
        if ($apply_existing) {
            $apply_report = self::apply_policy_to_existing_quizzes($course_id, [
                'dry_run'           => false,
                'include_legacy_ai' => $include_legacy_ai,
            ]);
        }

        return [
            'status'       => 'ok',
            'settings'     => $saved,
            'apply_report' => $apply_report,
        ];
    }

    /**
     * Discover StudyQuest AI quizzes strictly via persistent StudyQuest mappings
     * (never by matching quiz name alone, so ordinary teacher quizzes are untouched).
     *
     * @return array Keyed by quiz.id
     */
    public static function find_managed_quizzes(
        ?int $course_id = null,
        bool $include_legacy_ai = false,
        ?int $quiz_id = null,
        ?int $assessment_id = null
    ): array {
        global $DB;

        $where = ['sa.quiz_id IS NOT NULL'];
        $params = [];
        if ($course_id !== null && $course_id > 0) {
            $where[] = 'q.course = :cid';
            $params['cid'] = $course_id;
        }
        if ($quiz_id !== null && $quiz_id > 0) {
            $where[] = 'q.id = :qid';
            $params['qid'] = $quiz_id;
        }
        if ($assessment_id !== null && $assessment_id > 0) {
            $where[] = 'sa.id = :aid';
            $params['aid'] = $assessment_id;
        }

        $sql = "SELECT sa.id AS assessmentid,
                       sa.userid AS studentid,
                       sa.folderid,
                       sa.documentid,
                       sa.quiz_cmid,
                       sa.status AS assessment_status,
                       q.*
                  FROM {studyquestai_assessments} sa
                  JOIN {quiz} q ON q.id = sa.quiz_id AND q.course = sa.courseid
                 WHERE " . implode(' AND ', $where) . "
              ORDER BY q.course ASC, q.id ASC, sa.id ASC";

        $rows = $DB->get_records_sql($sql, $params);
        $managed = [];
        foreach ($rows as $r) {
            $qid = (int)$r->id;
            if (!isset($managed[$qid])) {
                $managed[$qid] = (object)[
                    'quiz'           => $r,
                    'source'         => 'diagnostic_assessment',
                    'cmid'           => $r->quiz_cmid ? (int)$r->quiz_cmid : null,
                    'assessment_ids' => [(int)$r->assessmentid],
                    'folder_ids'     => $r->folderid ? [(int)$r->folderid] : [],
                ];
            } else {
                $managed[$qid]->assessment_ids[] = (int)$r->assessmentid;
            }
        }

        // Historical legacy common quizzes linked via `studyquestai_folder.quiz_id` are
        // untouched unless explicitly opted in.
        if ($include_legacy_ai && ($assessment_id === null || $assessment_id <= 0)) {
            $lwhere = ['sf.quiz_id IS NOT NULL', 'sf.quiz_id > 0'];
            $lparams = [];
            if ($course_id !== null && $course_id > 0) {
                $lwhere[] = 'q.course = :lcid';
                $lparams['lcid'] = $course_id;
            }
            if ($quiz_id !== null && $quiz_id > 0) {
                $lwhere[] = 'q.id = :lqid';
                $lparams['lqid'] = $quiz_id;
            }
            $lsql = "SELECT sf.id AS sqfid,
                            sf.folderid,
                            cm.id AS legacy_cmid,
                            q.*
                       FROM {studyquestai_folder} sf
                       JOIN {course_modules} cm ON cm.id = sf.quiz_id
                       JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                       JOIN {quiz} q ON q.id = cm.instance AND q.course = sf.courseid
                      WHERE " . implode(' AND ', $lwhere) . "
                   ORDER BY q.course ASC, q.id ASC";
            $lrows = $DB->get_records_sql($lsql, $lparams);
            foreach ($lrows as $lr) {
                $qid = (int)$lr->id;
                if (!isset($managed[$qid])) {
                    $managed[$qid] = (object)[
                        'quiz'           => $lr,
                        'source'         => 'legacy_folder_common',
                        'cmid'           => (int)$lr->legacy_cmid,
                        'assessment_ids' => [],
                        'folder_ids'     => [(int)$lr->folderid],
                    ];
                }
            }
        }

        return $managed;
    }

    /** Extract raw 8-column `review*` map from a `{quiz}` record. */
    public static function extract_quiz_bitmasks(\stdClass $quiz): array {
        $out = [];
        foreach (self::REVIEW_COLUMNS as $col) {
            $out[$col] = (int)($quiz->$col ?? 0);
        }
        return $out;
    }

    /**
     * Safely and idempotently apply course review settings to existing StudyQuest AI quizzes.
     * Preserves quiz IDs, CMIDs, attempts, answers, marks, flags, availability restrictions,
     * preferredbehaviour, and Step 8 responses.
     */
    public static function apply_policy_to_existing_quizzes(?int $course_id = null, array $options = []): array {
        global $DB;

        $dry_run = !empty($options['dry_run']);
        $include_legacy_ai = !empty($options['include_legacy_ai']);
        $quiz_id = !empty($options['quiz_id']) ? (int)$options['quiz_id'] : null;
        $assessment_id = !empty($options['assessment_id']) ? (int)$options['assessment_id'] : null;

        if ($course_id !== null && $course_id > 0 && !$DB->record_exists('course', ['id' => $course_id])) {
            throw new \InvalidArgumentException("Course id={$course_id} not found", 404);
        }

        $managed = self::find_managed_quizzes($course_id, $include_legacy_ai, $quiz_id, $assessment_id);

        // Count unmanaged quizzes cleanly for verification/reporting.
        $ordinary_untouched = 0;
        if ($course_id !== null && $course_id > 0) {
            $all_course_quiz_ids = array_map('intval', $DB->get_fieldset_select('quiz', 'id', 'course = ?', [$course_id]));
            foreach ($all_course_quiz_ids as $cqid) {
                if (!isset($managed[$cqid])) {
                    $ordinary_untouched++;
                }
            }
        }

        $course_masks_cache = [];
        $courses_to_rebuild = [];
        $updated_count = 0;
        $unchanged_count = 0;
        $items = [];

        foreach ($managed as $qid => $entry) {
            $quiz = $DB->get_record('quiz', ['id' => $qid], '*', MUST_EXIST);
            $cid = (int)$quiz->course;
            if (!isset($course_masks_cache[$cid])) {
                $course_masks_cache[$cid] = self::get_course_settings($cid)['bitmasks'];
            }
            $target = $course_masks_cache[$cid];
            $before = self::extract_quiz_bitmasks($quiz);

            $changed_fields = [];
            foreach (self::REVIEW_COLUMNS as $col) {
                if ((int)$before[$col] !== (int)$target[$col]) {
                    $changed_fields[] = $col;
                }
            }

            $needs_update = !empty($changed_fields);
            if ($needs_update && !$dry_run) {
                $tx = $DB->start_delegated_transaction();
                try {
                    $upd = (object)['id' => $qid, 'timemodified' => time()];
                    foreach (self::REVIEW_COLUMNS as $col) {
                        $upd->$col = (int)$target[$col];
                    }
                    $DB->update_record('quiz', $upd);

                    // Sync grade item visibility (reviewmarks/maxmarks affects hidden state).
                    $fresh = $DB->get_record('quiz', ['id' => $qid], '*', MUST_EXIST);
                    $cm = get_coursemodule_from_instance('quiz', $qid, $cid, false, IGNORE_MISSING);
                    if ($cm) {
                        $fresh->visible = (int)$cm->visible;
                        $fresh->cmidnumber = $cm->idnumber;
                    }
                    quiz_grade_item_update($fresh);

                    $tx->allow_commit();
                } catch (\Throwable $e) {
                    $tx->rollback($e);
                }

                $courses_to_rebuild[$cid] = true;
                $updated_count++;
                $status = 'updated';
            } elseif ($needs_update && $dry_run) {
                $updated_count++;
                $status = 'would_update';
            } else {
                $unchanged_count++;
                $status = 'unchanged';
            }

            $cmid = $entry->cmid;
            if (!$cmid) {
                $cm = get_coursemodule_from_instance('quiz', $qid, $cid, false, IGNORE_MISSING);
                $cmid = $cm ? (int)$cm->id : null;
            }

            $items[] = [
                'quiz_id'            => $qid,
                'cmid'               => $cmid,
                'course_id'          => $cid,
                'name'               => $quiz->name,
                'source'             => $entry->source,
                'assessment_ids'     => $entry->assessment_ids,
                'preferredbehaviour' => $quiz->preferredbehaviour,
                'action'             => $status,
                'changed_fields'     => $changed_fields,
                'before'             => $before,
                'after'              => $needs_update ? $target : $before,
            ];
        }

        if (!$dry_run) {
            foreach (array_keys($courses_to_rebuild) as $cid) {
                rebuild_course_cache((int)$cid, true);
            }
        }

        return [
            'status'                         => 'ok',
            'dry_run'                        => $dry_run,
            'course_id'                      => $course_id,
            'include_legacy_ai'              => $include_legacy_ai,
            'managed_quizzes_found'          => count($managed),
            'updated_count'                  => $updated_count,
            'unchanged_count'                => $unchanged_count,
            'ordinary_quizzes_untouched_count' => $ordinary_untouched,
            'quizzes'                        => $items,
        ];
    }
}
