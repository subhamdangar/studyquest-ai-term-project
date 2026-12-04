<?php
/**
 * Persistent Priority-Based AI Investigation Queue, Bulk Dispatch & Auto-Retry Service (Step 9I.2–9I.4).
 *
 * Manages durable background investigation jobs in `studyquestai_inv_jobs`:
 *   - Strict per-review consolidation & duplicate active-job prevention
 *   - Transparent priority score calculation & dynamic age recalculation
 *   - Deterministic descending priority scheduling (`priority_score DESC, review_timecreated ASC, id ASC`)
 *   - Course-level automatic vs manual investigation mode + concurrency & daily limits
 *   - Lease-based crash/restart recovery & stale callback rejection
 *   - Bounded exponential retry for transient failures (429/timeouts/network/5xx/callback errors)
 *     and immediate terminal failure for permanent payload/config/source errors
 *   - Never auto-approves verdicts, mutates grades, or publishes question versions
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

class investigation_queue_service {

    public const JOB_STATUS_QUEUED          = 'queued';
    public const JOB_STATUS_RUNNING         = 'running';
    public const JOB_STATUS_RETRY_SCHEDULED = 'retry_scheduled';
    public const JOB_STATUS_COMPLETED       = 'completed';
    public const JOB_STATUS_FAILED          = 'failed';
    public const JOB_STATUS_CANCELLED       = 'cancelled';

    public const OPEN_JOB_STATUSES = [
        self::JOB_STATUS_QUEUED,
        self::JOB_STATUS_RUNNING,
        self::JOB_STATUS_RETRY_SCHEDULED,
    ];

    public const LEASE_SECONDS = 180;

    /**
     * Compute transparent priority score using the exact Step 9C/9I formula:
     *   Priority = 10 * distinct_students + 0.5 * total_challenges + max_severity + min(5, review_age_days)
     * Excluding teacher-promoted flags from independent distinct_students count.
     */
    public static function compute_priority_score(\stdClass $review, array $challenges, ?int $now = null): float {
        $now = $now ?? time();
        $total_challenges = count($challenges);
        $student_ids = [];
        $max_sev = 1.0;

        foreach ($challenges as $ch) {
            $smode = (string)($ch->source_mode ?? '');
            $creason = (string)($ch->challenge_reason ?? '');
            $is_promoted = in_array($smode, ['teacher_promoted_flag', 'teacher_flag_promotion'], true)
                || $creason === 'teacher_flag_promotion';
            if (!$is_promoted) {
                $student_ids[(int)$ch->userid] = true;
            }
            $sev = challenge_service::SEVERITY_WEIGHTS[$creason] ?? 2.0;
            if ($sev > $max_sev) {
                $max_sev = $sev;
            }
        }

        $distinct_students = count($student_ids);
        $age_days = max(0.0, ($now - (int)$review->timecreated) / 86400.0);
        return round(($distinct_students * 10.0) + ($total_challenges * 0.5) + $max_sev + min(5.0, $age_days), 4);
    }

    /**
     * Refresh priority_score dynamically (e.g. as review age_days grows) on active reviews and
     * queued/retry_scheduled jobs so aging backlog naturally rises in scheduling priority.
     */
    public static function recalculate_course_priorities(?int $course_id = null, ?int $now = null): int {
        global $DB;

        $now = $now ?? time();
        $dbman = $DB->get_manager();
        $has_jobs_table = $dbman->table_exists('studyquestai_inv_jobs');

        list($res_sql, $res_params) = $DB->get_in_or_equal(challenge_service::RESOLVED_REVIEW_STATUSES, SQL_PARAMS_QM, 'res', false);
        $where = "review_status {$res_sql}";
        $params = $res_params;
        if ($course_id !== null && $course_id > 0) {
            $where = "courseid = ? AND " . $where;
            array_unshift($params, $course_id);
        }

        $reviews = $DB->get_records_select('studyquestai_qreviews', $where, $params);
        $updated = 0;

        foreach ($reviews as $rv) {
            $challenges = $DB->get_records('studyquestai_challenges', ['qreviewid' => (int)$rv->id]);
            $new_prio = self::compute_priority_score($rv, $challenges, $now);
            if (abs((float)$rv->priority_score - $new_prio) >= 0.0001) {
                $DB->set_field('studyquestai_qreviews', 'priority_score', $new_prio, ['id' => (int)$rv->id]);
                $updated++;
            }
            if ($has_jobs_table) {
                $DB->execute(
                    "UPDATE {studyquestai_inv_jobs}
                        SET priority_score = ?, review_timecreated = ?, timemodified = ?
                      WHERE qreviewid = ? AND job_status IN ('queued', 'retry_scheduled')",
                    [$new_prio, (int)$rv->timecreated, $now, (int)$rv->id]
                );
            }
        }

        return $updated;
    }

    /**
     * Load latest persistent job per qreviewid in a course (avoids N+1 queries on UI).
     */
    public static function get_latest_jobs_map(int $course_id): array {
        global $DB;
        if (!$DB->get_manager()->table_exists('studyquestai_inv_jobs')) {
            return [];
        }
        $rows = $DB->get_records('studyquestai_inv_jobs', ['courseid' => $course_id], 'id DESC');
        $map = [];
        foreach ($rows as $r) {
            $qid = (int)$r->qreviewid;
            if (!isset($map[$qid])) {
                $map[$qid] = $r;
            }
        }
        return $map;
    }

    /**
     * Return live course queue telemetry for dashboard status pills & bounded polling.
     */
    public static function get_queue_telemetry(int $course_id): array {
        global $DB;

        $cfg = quiz_review_service::get_course_settings($course_id);
        $base = [
            'investigation_mode'  => $cfg['investigation_mode'],
            'max_concurrent_jobs' => (int)$cfg['max_concurrent_jobs'],
            'auto_retry_enabled'  => (bool)$cfg['auto_retry_enabled'],
            'max_retry_attempts'  => (int)$cfg['max_retry_attempts'],
            'daily_job_limit'     => (int)$cfg['daily_job_limit'],
            'daily_jobs_used'     => 0,
            'queued'              => 0,
            'running'             => 0,
            'retry_scheduled'     => 0,
            'failed'              => 0,
            'completed_today'     => 0,
            'active_total'        => 0,
            'active_jobs'         => [],
        ];

        if (!$DB->get_manager()->table_exists('studyquestai_inv_jobs')) {
            return $base;
        }

        $midnight = strtotime('today midnight');
        $rows = $DB->get_records('studyquestai_inv_jobs', ['courseid' => $course_id], 'priority_score DESC, review_timecreated ASC, id ASC');
        foreach ($rows as $j) {
            $st = (string)$j->job_status;
            if ($st === self::JOB_STATUS_QUEUED) {
                $base['queued']++;
            } elseif ($st === self::JOB_STATUS_RUNNING) {
                $base['running']++;
            } elseif ($st === self::JOB_STATUS_RETRY_SCHEDULED) {
                $base['retry_scheduled']++;
            } elseif ($st === self::JOB_STATUS_FAILED) {
                $base['failed']++;
            } elseif ($st === self::JOB_STATUS_COMPLETED && (int)$j->timecompleted >= $midnight) {
                $base['completed_today']++;
            }
            if ((int)$j->attempt_count > 0 && (int)$j->timestarted >= $midnight && $st !== self::JOB_STATUS_CANCELLED) {
                $base['daily_jobs_used']++;
            }
            if (in_array($st, self::OPEN_JOB_STATUSES, true) && count($base['active_jobs']) < 25) {
                $base['active_jobs'][] = [
                    'job_uid'        => $j->job_uid,
                    'qreview_id'     => (int)$j->qreviewid,
                    'priority_score' => (float)$j->priority_score,
                    'job_status'     => $st,
                    'attempt_count'  => (int)$j->attempt_count,
                    'max_attempts'   => (int)$j->max_attempts,
                    'next_retry_at'  => $j->next_retry_at ? (int)$j->next_retry_at : null,
                    'trigger_source' => $j->trigger_source,
                ];
            }
        }
        $base['active_total'] = $base['queued'] + $base['running'] + $base['retry_scheduled'];
        return $base;
    }

    /**
     * Check whether a consolidated review is eligible to be enqueued for AI investigation.
     */
    public static function assess_enqueue_eligibility(\stdClass $rv, array $opts = []): array {
        global $DB;

        if (in_array($rv->review_status, challenge_service::RESOLVED_REVIEW_STATUSES, true)) {
            return ['eligible' => false, 'reason' => 'already_resolved'];
        }

        $mode = (string)($opts['mode'] ?? 'bulk_selected');
        $allow_reinvestigate = !empty($opts['allow_reinvestigate']);
        $force_restart = !empty($opts['force_restart']);

        if ($mode === 'all_pending' || $mode === 'auto') {
            if ($rv->review_status !== 'submitted') {
                return ['eligible' => false, 'reason' => self::map_ineligible_reason($rv->review_status)];
            }
        } elseif ($mode === 'retry_failed') {
            if ($rv->review_status !== 'review_failed') {
                return ['eligible' => false, 'reason' => 'not_failed'];
            }
        } elseif ($mode === 'bulk_selected') {
            $allowed = ['submitted'];
            if (!empty($opts['allow_deferred'])) {
                $allowed[] = 'deferred';
            }
            if (!empty($opts['include_failed']) || $allow_reinvestigate) {
                $allowed[] = 'review_failed';
            }
            if ($allow_reinvestigate) {
                $allowed[] = 'awaiting_teacher_approval';
            }
            if (!in_array($rv->review_status, $allowed, true)) {
                return ['eligible' => false, 'reason' => self::map_ineligible_reason($rv->review_status)];
            }
        }

        if ($DB->get_manager()->table_exists('studyquestai_inv_jobs') && !$force_restart) {
            list($in_sql, $in_params) = $DB->get_in_or_equal(self::OPEN_JOB_STATUSES, SQL_PARAMS_QM);
            $open_jobs = $DB->get_records_select(
                'studyquestai_inv_jobs',
                "qreviewid = ? AND job_status {$in_sql}",
                array_merge([(int)$rv->id], $in_params),
                'id DESC',
                '*',
                0,
                1
            );
            if (!empty($open_jobs)) {
                $oj = reset($open_jobs);
                return [
                    'eligible'      => false,
                    'reason'        => 'active_job_exists',
                    'skip_category' => self::map_job_status_skip_category((string)$oj->job_status),
                    'existing_job'  => $oj,
                ];
            }
        }

        if (!$DB->record_exists('studyquestai_documents', ['id' => (int)$rv->documentid, 'courseid' => (int)$rv->courseid])) {
            return ['eligible' => false, 'reason' => 'missing_archived_document_record'];
        }

        return ['eligible' => true, 'reason' => null];
    }

    /**
     * Enqueue a single consolidated question review onto the persistent priority queue.
     */
    public static function enqueue_review(
        int $course_id,
        int $qreview_id,
        int $actor_userid = 0,
        string $trigger_source = 'manual_single',
        array $opts = []
    ): array {
        global $DB;

        if ($course_id <= 0 || $qreview_id <= 0) {
            throw new \InvalidArgumentException('Valid course_id and qreview_id are required', 400);
        }

        $lockfactory = \core\lock\lock_config::get_lock_factory('local_studyquestai');
        $lock = $lockfactory->get_lock("sq9i_enqueue_{$qreview_id}", 15);
        if (!$lock) {
            throw new \RuntimeException("Could not acquire investigation queue lock for review {$qreview_id}", 409);
        }

        $created_job = null;
        try {
            $rv = $DB->get_record('studyquestai_qreviews', ['id' => $qreview_id, 'courseid' => $course_id]);
            if (!$rv) {
                throw new \InvalidArgumentException("Question review id={$qreview_id} not found in course {$course_id}", 404);
            }

            // Refresh priority right before eligibility + queueing so priority_score matches current state.
            $rv = challenge_service::refresh_qreview_aggregates($qreview_id);
            $elig = self::assess_enqueue_eligibility($rv, $opts);
            if (!$elig['eligible']) {
                return [
                    'status'              => 'skipped',
                    'qreview_id'          => $qreview_id,
                    'reason'              => $elig['reason'],
                    'skip_category'       => $elig['skip_category'] ?? $elig['reason'],
                    'review_status'       => $rv->review_status,
                    'review_status_label' => challenge_service::STATUS_LABELS[$rv->review_status] ?? $rv->review_status,
                    'job_uid'             => !empty($elig['existing_job']) ? $elig['existing_job']->job_uid : $rv->ai_job_id,
                ];
            }

            $cfg = quiz_review_service::get_course_settings($course_id);
            $max_attempts = !empty($cfg['auto_retry_enabled']) ? (int)$cfg['max_retry_attempts'] : 1;
            if (!empty($opts['max_attempts'])) {
                $max_attempts = max(1, min(5, (int)$opts['max_attempts']));
            }

            $now = time();
            $job_uid = 'sq9i_' . bin2hex(random_bytes(12));

            $tx = $DB->start_delegated_transaction();
            try {
                if (!empty($opts['force_restart'])) {
                    self::cancel_open_jobs_for_review($qreview_id, 'Superseded by manual force_restart investigation request.');
                }

                $job = new \stdClass();
                $job->job_uid            = $job_uid;
                $job->courseid           = $course_id;
                $job->qreviewid          = $qreview_id;
                $job->review_round       = (int)$rv->review_round;
                $job->qversionid         = (int)$rv->qversionid;
                $job->documentid         = (int)$rv->documentid;
                $job->doc_version        = (int)$rv->doc_version;
                $job->priority_score     = (float)$rv->priority_score;
                $job->review_timecreated = (int)$rv->timecreated;
                $job->job_status         = self::JOB_STATUS_QUEUED;
                $job->trigger_source     = mb_substr($trigger_source, 0, 40, 'UTF-8');
                $job->requested_by       = $actor_userid;
                $job->attempt_count      = 0;
                $job->max_attempts       = $max_attempts;
                $job->next_retry_at      = null;
                $job->lease_owner        = null;
                $job->lease_expires_at   = null;
                $job->backend_job_id     = null;
                $job->last_error         = null;
                $job->error_category     = null;
                $job->ai_provider        = null;
                $job->ai_model           = null;
                $job->callback_synced    = 0;
                $job->timecreated        = $now;
                $job->timestarted        = null;
                $job->timecompleted      = null;
                $job->timemodified       = $now;
                $job->id = $DB->insert_record('studyquestai_inv_jobs', $job);
                $created_job = $job;

                $old_status = $rv->review_status;
                $rv->review_status = 'queued';
                $rv->ai_job_id = $job_uid;
                $rv->ai_error = null;
                $rv->timemodified = $now;
                $DB->update_record('studyquestai_qreviews', $rv);

                $DB->execute(
                    "UPDATE {studyquestai_challenges} SET status = 'queued', timemodified = ? WHERE qreviewid = ?",
                    [$now, $qreview_id]
                );

                challenge_service::log_audit($course_id, $qreview_id, 'ai_review_queued', $actor_userid, [
                    'old_status' => $old_status,
                    'new_status' => 'queued',
                    'details'    => [
                        'job_uid'        => $job_uid,
                        'priority_score' => (float)$rv->priority_score,
                        'trigger_source' => $trigger_source,
                        'max_attempts'   => $max_attempts,
                        'batch_uid'      => $opts['batch_uid'] ?? null,
                    ],
                ]);

                $tx->allow_commit();
            } catch (\Throwable $e) {
                $tx->rollback($e);
            }
        } finally {
            $lock->release();
        }

        if ($created_job && empty($opts['skip_worker_trigger'])) {
            self::trigger_async_worker($course_id, $opts);
        }

        return [
            'status'         => 'queued',
            'qreview_id'     => $qreview_id,
            'job_id'         => $created_job->job_uid,
            'job_uid'        => $created_job->job_uid,
            'priority_score' => (float)$created_job->priority_score,
            'review_status'  => 'queued',
        ];
    }

    /**
     * Bulk enqueue a list of consolidated reviews safely (validates course ownership,
     * eligibility, deduplication, and schedules a single async worker sweep afterward).
     */
    public static function enqueue_bulk(
        int $course_id,
        array $qreview_ids,
        int $actor_userid = 0,
        string $trigger_source = 'manual_bulk',
        array $opts = []
    ): array {
        global $DB;

        $unique_ids = array_values(array_unique(array_filter(array_map('intval', $qreview_ids), static fn($id) => $id > 0)));
        $batch_uid = 'batch_' . bin2hex(random_bytes(6));

        $queued = [];
        $skipped = [];
        $inner_opts = array_merge($opts, [
            'skip_worker_trigger' => true,
            'batch_uid'           => $batch_uid,
        ]);

        foreach ($unique_ids as $rid) {
            $rv = $DB->get_record('studyquestai_qreviews', ['id' => $rid]);
            if (!$rv) {
                $skipped[] = ['qreview_id' => $rid, 'reason' => 'not_found'];
                continue;
            }
            if ((int)$rv->courseid !== $course_id) {
                $skipped[] = ['qreview_id' => $rid, 'reason' => 'cross_course_forbidden'];
                continue;
            }
            try {
                $res = self::enqueue_review($course_id, $rid, $actor_userid, $trigger_source, $inner_opts);
                if (($res['status'] ?? '') === 'queued') {
                    $queued[] = $res;
                } else {
                    $skipped[] = $res;
                }
            } catch (\Throwable $e) {
                $skipped[] = ['qreview_id' => $rid, 'reason' => $e->getMessage()];
            }
        }

        if (!empty($queued) && empty($opts['skip_worker_trigger'])) {
            self::trigger_async_worker($course_id, $opts);
        }

        $result = [
            'status'           => 'ok',
            'course_id'        => $course_id,
            'batch_uid'        => $batch_uid,
            'total_requested'  => count($qreview_ids),
            'unique_requested' => count($unique_ids),
            'queued_count'     => count($queued),
            'skipped_count'    => count($skipped),
            'queued'           => $queued,
            'skipped'          => $skipped,
        ];
        $fmt = self::summarize_enqueue_outcome($result, (string)($opts['mode'] ?? 'bulk_selected'));
        $result['message'] = $fmt['message'];
        $result['skip_summary'] = $fmt['skip_summary'];
        $result['skip_details'] = $fmt['skip_details'];
        return $result;
    }

    /**
     * Map an ineligible review_status to a specific semantic reason code.
     */
    protected static function map_ineligible_reason(string $review_status): string {
        switch ($review_status) {
            case 'awaiting_teacher_approval':
                return 'already_investigated';
            case 'queued':
                return 'already_queued';
            case 'ai_review_in_progress':
                return 'investigation_running';
            case 'retry_scheduled':
                return 'retry_scheduled';
            case 'review_failed':
                return 'failed_use_retry';
            case 'deferred':
                return 'status_deferred';
            default:
                return 'status_' . $review_status;
        }
    }

    /**
     * Map an open job_status to a human skip category.
     */
    protected static function map_job_status_skip_category(string $job_status): string {
        if ($job_status === self::JOB_STATUS_RUNNING) {
            return 'investigation_running';
        }
        if ($job_status === self::JOB_STATUS_RETRY_SCHEDULED) {
            return 'retry_scheduled';
        }
        return 'already_queued';
    }

    /**
     * Build clear, user-friendly bulk queue notification copy & categorized per-review explanations
     * (never exposes stack traces, API keys, Moodle tokens, or auth secrets).
     */
    public static function summarize_enqueue_outcome(array $res, string $mode = 'bulk_selected'): array {
        $qcnt = (int)($res['queued_count'] ?? 0);
        $skipped = (array)($res['skipped'] ?? []);
        $scnt = count($skipped);

        $cat_counts = [
            'already_resolved'         => 0,
            'already_queued'           => 0,
            'investigation_running'    => 0,
            'retry_scheduled'          => 0,
            'already_investigated'     => 0,
            'failed_use_retry'         => 0,
            'ineligible'               => 0,
            'submission_error'         => 0,
        ];
        $details = [];

        $reason_labels = [
            'already_resolved'               => 'Previously resolved',
            'already_queued'                 => 'Already queued',
            'investigation_running'          => 'Currently running',
            'retry_scheduled'                => 'Retry already scheduled',
            'already_investigated'           => 'Awaiting teacher approval',
            'failed_use_retry'               => 'Failed investigation (use Retry Failed control)',
            'status_deferred'                => 'Deferred pending further evidence',
            'not_failed'                     => 'Not in failed state',
            'cross_course_forbidden'         => 'Ineligible (belongs to another course)',
            'not_found'                      => 'Ineligible (review record not found)',
            'missing_archived_document_record' => 'Ineligible (archived PDF source missing)',
        ];

        foreach ($skipped as $item) {
            $rid = (int)($item['qreview_id'] ?? 0);
            $cat = (string)($item['skip_category'] ?? ($item['reason'] ?? 'ineligible'));
            if ($cat === 'active_job_exists') {
                $cat = 'already_queued';
            }
            $st_lbl = (string)($item['review_status_label'] ?? '');

            if ($cat === 'already_resolved') {
                $cat_counts['already_resolved']++;
                $lbl = 'Already resolved' . ($st_lbl !== '' ? " ({$st_lbl})" : '');
            } elseif ($cat === 'already_queued' || $cat === 'status_queued') {
                $cat_counts['already_queued']++;
                $lbl = 'Already queued for investigation';
            } elseif ($cat === 'investigation_running' || $cat === 'status_ai_review_in_progress') {
                $cat_counts['investigation_running']++;
                $lbl = 'Investigation already running';
            } elseif ($cat === 'retry_scheduled' || $cat === 'status_retry_scheduled') {
                $cat_counts['retry_scheduled']++;
                $lbl = 'Retry already scheduled';
            } elseif ($cat === 'already_investigated') {
                $cat_counts['already_investigated']++;
                $lbl = 'Already investigated (awaiting teacher approval)';
            } elseif ($cat === 'failed_use_retry') {
                $cat_counts['failed_use_retry']++;
                $lbl = 'Failed earlier — use Retry Selected Failed Investigations';
            } elseif (isset($reason_labels[$cat])) {
                $cat_counts['ineligible']++;
                $lbl = $reason_labels[$cat];
            } else {
                // Sanitize unknown errors cleanly without exposing tokens/paths.
                $cat_counts['submission_error']++;
                $lbl = 'Ineligible or could not be queued';
            }

            $details[] = [
                'qreview_id' => $rid,
                'category'   => $cat,
                'explanation'=> $lbl,
            ];
        }

        $plural = static function (int $n, string $singular, string $plural_word): string {
            return $n . ' ' . ($n === 1 ? $singular : $plural_word);
        };

        $skip_parts = [];
        if ($cat_counts['already_resolved'] > 0) {
            $skip_parts[] = $plural($cat_counts['already_resolved'], 'previously resolved review', 'previously resolved reviews');
        }
        if ($cat_counts['already_queued'] > 0) {
            $skip_parts[] = $plural($cat_counts['already_queued'], 'already queued review', 'already queued reviews');
        }
        if ($cat_counts['investigation_running'] > 0) {
            $skip_parts[] = $plural($cat_counts['investigation_running'], 'currently running investigation', 'currently running investigations');
        }
        if ($cat_counts['retry_scheduled'] > 0) {
            $skip_parts[] = $plural($cat_counts['retry_scheduled'], 'scheduled retry', 'scheduled retries');
        }
        if ($cat_counts['already_investigated'] > 0) {
            $skip_parts[] = $plural($cat_counts['already_investigated'], 'review awaiting teacher approval', 'reviews awaiting teacher approval');
        }
        if ($cat_counts['failed_use_retry'] > 0) {
            $skip_parts[] = $plural($cat_counts['failed_use_retry'], 'failed review (use Retry Failed)', 'failed reviews (use Retry Failed)');
        }
        if ($cat_counts['ineligible'] > 0) {
            $skip_parts[] = $plural($cat_counts['ineligible'], 'ineligible review', 'ineligible reviews');
        }
        if ($cat_counts['submission_error'] > 0) {
            $skip_parts[] = $plural($cat_counts['submission_error'], 'submission error', 'submission errors');
        }

        if ($qcnt > 0) {
            $action_word = ($mode === 'retry_failed') ? 'retry investigation' : 'investigation';
            $action_plural = ($mode === 'retry_failed') ? 'retry investigations' : 'investigations';
            $verb = ($qcnt === 1) ? 'was' : 'were';
            $msg = $plural($qcnt, $action_word, $action_plural) . " {$verb} queued successfully.";
            if ($scnt > 0 && !empty($skip_parts)) {
                $msg .= ' Skipped ' . implode(', ', $skip_parts) . '.';
            }
        } else {
            if ($scnt === 0) {
                $msg = ($mode === 'retry_failed')
                    ? 'No failed investigations were queued because none were selected or eligible.'
                    : 'No pending investigations are currently eligible to queue.';
            } elseif ($cat_counts['already_resolved'] === $scnt) {
                $msg = 'No new investigations were queued because the selected '
                    . ($scnt === 1 ? 'review has' : 'reviews have')
                    . ' already been resolved.';
            } else {
                $msg = 'No new investigations were queued. Skipped ' . implode(', ', $skip_parts) . '.';
            }
        }

        return [
            'message'      => $msg,
            'skip_summary' => $cat_counts,
            'skip_details' => $details,
        ];
    }

    /**
     * Enqueue ALL currently uninvestigated pending (`submitted`) reviews in a course,
     * ordered highest priority first.
     */
    public static function enqueue_all_pending(
        int $course_id,
        int $actor_userid = 0,
        array $opts = []
    ): array {
        global $DB;

        self::recalculate_course_priorities($course_id);
        $ids = $DB->get_fieldset_select(
            'studyquestai_qreviews',
            'id',
            "courseid = ? AND review_status = 'submitted'",
            [$course_id],
            'priority_score DESC, timecreated ASC, id ASC'
        );
        $trigger = (string)($opts['trigger_source'] ?? 'manual_all_pending');
        return self::enqueue_bulk($course_id, $ids, $actor_userid, $trigger, array_merge($opts, ['mode' => 'all_pending']));
    }

    /**
     * Retry selected (or all if empty) `review_failed` reviews cleanly onto the queue.
     */
    public static function retry_failed(
        int $course_id,
        array $qreview_ids = [],
        int $actor_userid = 0,
        array $opts = []
    ): array {
        global $DB;

        self::recalculate_course_priorities($course_id);
        if (empty($qreview_ids)) {
            $qreview_ids = $DB->get_fieldset_select(
                'studyquestai_qreviews',
                'id',
                "courseid = ? AND review_status = 'review_failed'",
                [$course_id],
                'priority_score DESC, timecreated ASC, id ASC'
            );
        }
        return self::enqueue_bulk(
            $course_id,
            $qreview_ids,
            $actor_userid,
            'manual_retry_failed',
            array_merge($opts, ['mode' => 'retry_failed'])
        );
    }

    /**
     * Automatic Investigation Mode hook called after new challenge submission or reopen.
     * NEVER auto-approves verdicts, mutates grades, or publishes versions.
     */
    public static function maybe_auto_enqueue_review(
        int $course_id,
        int $qreview_id,
        int $actor_userid = 0,
        string $trigger_source = 'auto_challenge',
        array $opts = []
    ): ?array {
        $cfg = quiz_review_service::get_course_settings($course_id);
        if (($cfg['investigation_mode'] ?? 'manual') !== 'automatic') {
            return null;
        }
        return self::enqueue_review(
            $course_id,
            $qreview_id,
            $actor_userid,
            $trigger_source,
            array_merge($opts, ['mode' => 'auto'])
        );
    }

    /**
     * Persist course-level investigation mode and queue limits (never retroactively
     * queues existing backlog unless `$queue_existing_backlog === true`).
     */
    public static function save_investigation_settings(
        int $course_id,
        array $input,
        int $actor_userid = 0,
        bool $queue_existing_backlog = false,
        array $opts = []
    ): array {
        $before = quiz_review_service::get_course_settings($course_id);
        $allowed_keys = [
            'investigation_mode',
            'max_concurrent_jobs',
            'auto_retry_enabled',
            'max_retry_attempts',
            'daily_job_limit',
        ];
        $filtered = [];
        foreach ($allowed_keys as $k) {
            if (array_key_exists($k, $input)) {
                $filtered[$k] = $input[$k];
            }
        }
        $save_res = quiz_review_service::save_course_settings($course_id, $filtered, $actor_userid, false, false);
        $after = $save_res['settings'];

        challenge_service::log_audit($course_id, null, 'investigation_settings_updated', $actor_userid, [
            'old_status' => (string)$before['investigation_mode'],
            'new_status' => (string)$after['investigation_mode'],
            'details'    => [
                'before'                 => [
                    'investigation_mode'  => $before['investigation_mode'],
                    'max_concurrent_jobs' => $before['max_concurrent_jobs'],
                    'auto_retry_enabled'  => $before['auto_retry_enabled'],
                    'max_retry_attempts'  => $before['max_retry_attempts'],
                    'daily_job_limit'     => $before['daily_job_limit'],
                ],
                'after'                  => [
                    'investigation_mode'  => $after['investigation_mode'],
                    'max_concurrent_jobs' => $after['max_concurrent_jobs'],
                    'auto_retry_enabled'  => $after['auto_retry_enabled'],
                    'max_retry_attempts'  => $after['max_retry_attempts'],
                    'daily_job_limit'     => $after['daily_job_limit'],
                ],
                'queue_existing_backlog' => $queue_existing_backlog,
            ],
        ]);

        $backlog_report = null;
        if ($queue_existing_backlog && $after['investigation_mode'] === 'automatic') {
            $backlog_report = self::enqueue_all_pending(
                $course_id,
                $actor_userid,
                array_merge($opts, ['trigger_source' => 'auto_backlog_confirm'])
            );
        }

        return [
            'status'         => 'ok',
            'settings'       => $after,
            'backlog_report' => $backlog_report,
        ];
    }

    /**
     * Classify backend/network errors into transient retryable vs permanent failures.
     */
    public static function classify_error(string $err_msg, int $http_code = 0): array {
        $lower = strtolower($err_msg);

        // Explicit permanent errors should NEVER burn retry budget.
        $permanent_patterns = [
            'archived source pdf',
            'missing document_id',
            'document_id',
            'not found in course',
            'course_id and question payload are required',
            'invalid api key',
            'invalid_api_key',
            'unauthorized',
            'forbidden',
            'capability',
            'permanent',
            'malformed pdf',
            'corrupt pdf',
        ];
        foreach ($permanent_patterns as $pat) {
            if (strpos($lower, $pat) !== false) {
                $cat = (strpos($lower, 'pdf') !== false || strpos($lower, 'document') !== false)
                    ? 'permanent_source'
                    : (in_array($http_code, [401, 403], true) ? 'permanent_config' : 'permanent_payload');
                return ['transient' => false, 'category' => $cat];
            }
        }
        if (in_array($http_code, [400, 401, 403], true)) {
            return ['transient' => false, 'category' => $http_code === 400 ? 'permanent_payload' : 'permanent_config'];
        }

        // Transient rate limit / timeout / network / 5xx / callback / crash patterns.
        if ($http_code === 429 || strpos($lower, '429') !== false || strpos($lower, 'rate limit') !== false
            || strpos($lower, 'quota') !== false || strpos($lower, 'resource_exhausted') !== false) {
            return ['transient' => true, 'category' => 'transient_rate_limit'];
        }
        if (strpos($lower, 'timed out') !== false || strpos($lower, 'timeout') !== false) {
            return ['transient' => true, 'category' => 'transient_timeout'];
        }
        if (strpos($lower, 'callback') !== false) {
            return ['transient' => true, 'category' => 'callback_error'];
        }
        if ($http_code === 0 || strpos($lower, 'transport error') !== false || strpos($lower, 'connect') !== false
            || strpos($lower, 'restarted') !== false || strpos($lower, 'lease expired') !== false
            || in_array($http_code, [500, 502, 503, 504], true)) {
            return ['transient' => true, 'category' => ($http_code >= 500 ? 'transient_backend_5xx' : 'transient_network')];
        }

        return ['transient' => false, 'category' => 'permanent_unknown'];
    }

    /**
     * Cancel any still-open queue jobs for a review (e.g., when resolved manually by teacher).
     */
    public static function cancel_open_jobs_for_review(int $qreview_id, string $reason = 'Cancelled by teacher resolution.'): int {
        global $DB;
        if (!$DB->get_manager()->table_exists('studyquestai_inv_jobs')) {
            return 0;
        }
        list($in_sql, $in_params) = $DB->get_in_or_equal(self::OPEN_JOB_STATUSES, SQL_PARAMS_QM);
        $jobs = $DB->get_records_select('studyquestai_inv_jobs', "qreviewid = ? AND job_status {$in_sql}", array_merge([$qreview_id], $in_params));
        $now = time();
        $cnt = 0;
        foreach ($jobs as $j) {
            $j->job_status = self::JOB_STATUS_CANCELLED;
            $j->lease_owner = null;
            $j->lease_expires_at = null;
            $j->last_error = $reason;
            $j->timecompleted = $now;
            $j->timemodified = $now;
            $DB->update_record('studyquestai_inv_jobs', $j);
            $cnt++;
        }
        return $cnt;
    }

    /**
     * Recover running jobs whose worker lease expired (process crash, restart, or lost callback).
     */
    public static function recover_stale_jobs(?int $course_id = null, ?int $now = null, array $opts = []): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('studyquestai_inv_jobs')) {
            return ['recovered_completed' => 0, 'retry_scheduled' => 0, 'failed' => 0];
        }

        $now = $now ?? time();
        $where = "job_status = 'running' AND lease_expires_at IS NOT NULL AND lease_expires_at < ?";
        $params = [$now];
        if ($course_id !== null && $course_id > 0) {
            $where = "courseid = ? AND " . $where;
            array_unshift($params, $course_id);
        }

        $stale = $DB->get_records_select('studyquestai_inv_jobs', $where, $params, 'priority_score DESC, id ASC');
        $counts = ['recovered_completed' => 0, 'retry_scheduled' => 0, 'failed' => 0];

        foreach ($stale as $job) {
            $rv = $DB->get_record('studyquestai_qreviews', ['id' => (int)$job->qreviewid]);
            if (!$rv || in_array($rv->review_status, challenge_service::RESOLVED_REVIEW_STATUSES, true)) {
                $job->job_status = self::JOB_STATUS_CANCELLED;
                $job->lease_owner = null;
                $job->lease_expires_at = null;
                $job->timecompleted = $now;
                $job->timemodified = $now;
                $DB->update_record('studyquestai_inv_jobs', $job);
                continue;
            }

            // Optional reconciliation against FastAPI job endpoint if backend_job_id was recorded.
            if (!empty($job->backend_job_id) && empty($opts['skip_backend_poll'])) {
                $poll = self::poll_backend_job_status((string)$job->backend_job_id);
                if (is_array($poll) && ($poll['status'] ?? '') === 'completed' && !empty($poll['result']) && is_array($poll['result'])) {
                    self::sync_job_from_result($job, $poll['result'], 0, array_merge($opts, ['now' => $now]));
                    $counts['recovered_completed']++;
                    continue;
                }
            }

            $out = self::handle_job_failure(
                $job,
                'Worker lease expired (process interrupted or callback lost before completion).',
                0,
                0,
                array_merge($opts, ['now' => $now, 'force_transient' => true])
            );
            if (($out['job_status'] ?? '') === self::JOB_STATUS_RETRY_SCHEDULED) {
                $counts['retry_scheduled']++;
            } else {
                $counts['failed']++;
            }
        }

        return $counts;
    }

    /**
     * Dispatch due queued/retry_scheduled jobs strictly in descending priority order:
     *   priority_score DESC, review_timecreated ASC, id ASC
     * respecting `max_concurrent_jobs` and `daily_job_limit`.
     */
    public static function process_queue(array $opts = []): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('studyquestai_inv_jobs')) {
            return ['status' => 'ok', 'dispatched' => 0, 'completed' => 0, 'retried' => 0, 'failed' => 0, 'items' => []];
        }

        $course_filter = !empty($opts['course_id']) ? (int)$opts['course_id'] : null;
        $max_jobs = max(1, min(100, (int)($opts['max_jobs'] ?? 20)));
        $sync_exec = !empty($opts['sync']);
        $now = isset($opts['now']) ? (int)$opts['now'] : time();
        $worker_label = (string)($opts['worker_label'] ?? ('sq9i_worker:' . getmypid()));

        $lockfactory = \core\lock\lock_config::get_lock_factory('local_studyquestai');
        $lock_key = $course_filter ? "sq9i_dispatch_c{$course_filter}" : "sq9i_dispatch_all";
        $lock = $lockfactory->get_lock($lock_key, 10);
        if (!$lock) {
            return ['status' => 'locked', 'dispatched' => 0, 'items' => []];
        }

        $summary = [
            'status'      => 'ok',
            'dispatched'  => 0,
            'completed'   => 0,
            'retried'     => 0,
            'failed'      => 0,
            'skipped_cap' => 0,
            'items'       => [],
        ];

        try {
            self::recalculate_course_priorities($course_filter, $now);
            self::recover_stale_jobs($course_filter, $now, $opts);

            // Identify candidate courses with due jobs.
            $cwhere = "(job_status = 'queued' OR (job_status = 'retry_scheduled' AND (next_retry_at IS NULL OR next_retry_at <= ?)))";
            $cparams = [$now];
            if ($course_filter !== null) {
                $cwhere = "courseid = ? AND " . $cwhere;
                array_unshift($cparams, $course_filter);
            }
            $course_ids = $DB->get_fieldset_sql("SELECT DISTINCT courseid FROM {studyquestai_inv_jobs} WHERE {$cwhere} ORDER BY courseid ASC", $cparams);

            $midnight = strtotime('today midnight', $now);

            foreach ($course_ids as $cid) {
                $cid = (int)$cid;
                $cfg = quiz_review_service::get_course_settings($cid);
                $max_conc = (int)$cfg['max_concurrent_jobs'];
                $daily_lim = (int)$cfg['daily_job_limit'];

                $running_now = (int)$DB->count_records_select(
                    'studyquestai_inv_jobs',
                    "courseid = ? AND job_status = 'running' AND (lease_expires_at IS NULL OR lease_expires_at >= ?)",
                    [$cid, $now]
                );
                $slots_free = max(0, $max_conc - $running_now);
                if ($slots_free <= 0) {
                    continue;
                }

                $used_today = (int)$DB->count_records_select(
                    'studyquestai_inv_jobs',
                    "courseid = ? AND attempt_count > 0 AND timestarted >= ? AND job_status <> 'cancelled'",
                    [$cid, $midnight]
                );
                $daily_remaining = empty($opts['ignore_daily_limit']) ? max(0, $daily_lim - $used_today) : 999999;
                if ($daily_remaining <= 0) {
                    $summary['skipped_cap']++;
                    continue;
                }

                $take = min($slots_free, $daily_remaining, $max_jobs - $summary['dispatched']);
                if ($take <= 0) {
                    break;
                }

                // STRICT Priority Scheduling Order: highest priority_score DESC, then oldest review FIFO, then job id ASC!
                $due_jobs = $DB->get_records_select(
                    'studyquestai_inv_jobs',
                    "courseid = ? AND (job_status = 'queued' OR (job_status = 'retry_scheduled' AND (next_retry_at IS NULL OR next_retry_at <= ?)))",
                    [$cid, $now],
                    'priority_score DESC, review_timecreated ASC, id ASC',
                    '*',
                    0,
                    $take
                );

                foreach ($due_jobs as $job) {
                    $rv = $DB->get_record('studyquestai_qreviews', ['id' => (int)$job->qreviewid]);
                    if (!$rv || in_array($rv->review_status, challenge_service::RESOLVED_REVIEW_STATUSES, true)) {
                        $job->job_status = self::JOB_STATUS_CANCELLED;
                        $job->last_error = 'Review no longer unresolved prior to dispatch.';
                        $job->timecompleted = $now;
                        $job->timemodified = $now;
                        $DB->update_record('studyquestai_inv_jobs', $job);
                        continue;
                    }
                    if (!empty($rv->ai_job_id) && $rv->ai_job_id !== $job->job_uid) {
                        $job->job_status = self::JOB_STATUS_CANCELLED;
                        $job->last_error = 'Superseded by newer job.';
                        $job->timecompleted = $now;
                        $job->timemodified = $now;
                        $DB->update_record('studyquestai_inv_jobs', $job);
                        continue;
                    }

                    // Acquire lease atomically.
                    $job->job_status = self::JOB_STATUS_RUNNING;
                    $job->attempt_count = (int)$job->attempt_count + 1;
                    $job->timestarted = $job->timestarted ?: $now;
                    $job->lease_owner = mb_substr($worker_label, 0, 64, 'UTF-8');
                    $job->lease_expires_at = $now + self::LEASE_SECONDS;
                    $job->next_retry_at = null;
                    $job->timemodified = $now;
                    $DB->update_record('studyquestai_inv_jobs', $job);

                    $old_rv_status = $rv->review_status;
                    $rv->review_status = 'ai_review_in_progress';
                    $rv->ai_error = null;
                    $rv->timemodified = $now;
                    $DB->update_record('studyquestai_qreviews', $rv);
                    $DB->execute(
                        "UPDATE {studyquestai_challenges} SET status = 'ai_review_in_progress', timemodified = ? WHERE qreviewid = ?",
                        [$now, (int)$rv->id]
                    );
                    challenge_service::log_audit($cid, (int)$rv->id, 'ai_review_started', (int)$job->requested_by, [
                        'old_status' => $old_rv_status,
                        'new_status' => 'ai_review_in_progress',
                        'details'    => [
                            'job_uid'        => $job->job_uid,
                            'attempt'        => (int)$job->attempt_count,
                            'max_attempts'   => (int)$job->max_attempts,
                            'priority_score' => (float)$job->priority_score,
                            'sync'           => $sync_exec,
                        ],
                    ]);

                    $summary['dispatched']++;

                    // Execute against FastAPI (or injected test transport!).
                    $disp = self::send_job_to_backend($cid, $rv, $job, $sync_exec, $opts);
                    if ($disp['outcome'] === 'completed') {
                        $summary['completed']++;
                        $summary['items'][] = [
                            'job_uid'        => $job->job_uid,
                            'qreview_id'     => (int)$rv->id,
                            'priority_score' => (float)$job->priority_score,
                            'outcome'        => 'completed',
                            'verdict'        => $disp['verdict'] ?? null,
                        ];
                    } elseif ($disp['outcome'] === 'retry_scheduled') {
                        $summary['retried']++;
                        $summary['items'][] = [
                            'job_uid'        => $job->job_uid,
                            'qreview_id'     => (int)$rv->id,
                            'priority_score' => (float)$job->priority_score,
                            'outcome'        => 'retry_scheduled',
                            'error_category' => $disp['error_category'] ?? null,
                        ];
                    } elseif ($disp['outcome'] === 'failed') {
                        $summary['failed']++;
                        $summary['items'][] = [
                            'job_uid'        => $job->job_uid,
                            'qreview_id'     => (int)$rv->id,
                            'priority_score' => (float)$job->priority_score,
                            'outcome'        => 'failed',
                            'error_category' => $disp['error_category'] ?? null,
                        ];
                    } else {
                        // Async FastAPI job started -> running until callback completes.
                        $summary['items'][] = [
                            'job_uid'        => $job->job_uid,
                            'qreview_id'     => (int)$rv->id,
                            'priority_score' => (float)$job->priority_score,
                            'outcome'        => 'accepted_async',
                            'backend_job_id' => $disp['backend_job_id'] ?? null,
                        ];
                    }
                }
            }
        } finally {
            $lock->release();
        }

        return $summary;
    }

    /**
     * Dispatch one leased job to FastAPI `/reevaluation/investigate`.
     */
    protected static function send_job_to_backend(
        int $course_id,
        \stdClass $rv,
        \stdClass $job,
        bool $sync_exec,
        array $opts = []
    ): array {
        global $DB;

        try {
            $payload = question_correction_service::build_investigation_payload($course_id, $rv, [
                'sync'              => $sync_exec,
                'job_uid'           => $job->job_uid,
                'review_round'      => (int)$job->review_round,
                'priority_score'    => (float)$job->priority_score,
                'provider_override' => $opts['provider_override'] ?? null,
            ]);

            if (!empty($opts['transport']) && is_callable($opts['transport'])) {
                $t_res = call_user_func($opts['transport'], $payload, $job, $rv);
                $http_code = (int)($t_res['http_code'] ?? 200);
                $curl_err = (string)($t_res['curl_error'] ?? '');
                $decoded = $t_res['decoded'] ?? null;
                $raw_resp = (string)($t_res['raw'] ?? '');
            } else {
                $flask_base = defined('STUDYQUESTAI_FLASK_URL') ? STUDYQUESTAI_FLASK_URL : 'http://127.0.0.1:5001';
                $endpoint = rtrim($flask_base, '/') . '/reevaluation/investigate';
                $headers = self::build_backend_headers();

                $ch = curl_init($endpoint);
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    CURLOPT_HTTPHEADER     => $headers,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => $sync_exec ? 105 : 20,
                    CURLOPT_CONNECTTIMEOUT => 5,
                ]);
                $raw_resp = curl_exec($ch);
                $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curl_err = curl_error($ch);
                curl_close($ch);
                $decoded = is_string($raw_resp) ? json_decode($raw_resp, true) : null;
            }

            if ($curl_err !== '' || $http_code < 200 || $http_code >= 300 || !is_array($decoded)) {
                $err_msg = $curl_err !== ''
                    ? "AI backend transport error: {$curl_err}"
                    : "AI backend returned HTTP {$http_code}: " . mb_substr((string)$raw_resp, 0, 300, 'UTF-8');
                $fail_out = self::handle_job_failure($job, $err_msg, $http_code, (int)$job->requested_by, $opts);
                return [
                    'outcome'        => ($fail_out['job_status'] === self::JOB_STATUS_RETRY_SCHEDULED) ? 'retry_scheduled' : 'failed',
                    'error_category' => $fail_out['error_category'] ?? null,
                ];
            }

            if ($sync_exec) {
                $synced = self::sync_job_from_result($job, $decoded, (int)$job->requested_by, $opts);
                return [
                    'outcome' => ($synced['review_status'] ?? '') === 'review_failed' ? 'failed' : (($synced['review_status'] ?? '') === 'retry_scheduled' ? 'retry_scheduled' : 'completed'),
                    'verdict' => $synced['ai_verdict'] ?? null,
                    'error_category' => $synced['error_category'] ?? null,
                ];
            }

            $backend_job_id = (string)($decoded['job_id'] ?? '');
            if ($backend_job_id !== '') {
                $DB->set_field('studyquestai_inv_jobs', 'backend_job_id', $backend_job_id, ['id' => (int)$job->id]);
            }
            return [
                'outcome'        => 'accepted_async',
                'backend_job_id' => $backend_job_id,
            ];
        } catch (\Throwable $e) {
            $fail_out = self::handle_job_failure($job, $e->getMessage(), (int)$e->getCode(), (int)$job->requested_by, $opts);
            return [
                'outcome'        => ($fail_out['job_status'] === self::JOB_STATUS_RETRY_SCHEDULED) ? 'retry_scheduled' : 'failed',
                'error_category' => $fail_out['error_category'] ?? null,
            ];
        }
    }

    /**
     * Sync an investigation job + review record from a callback or synchronous backend result.
     */
    public static function sync_job_from_result(
        \stdClass $job,
        array $result,
        int $actor_userid = 0,
        array $opts = []
    ): array {
        global $DB;

        $verdict = strtolower(trim((string)($result['verdict'] ?? 'uncertain')));
        if ($verdict === 'failed' || !empty($result['failed'])) {
            $err = (string)($result['error'] ?? 'AI investigation failed across providers.');
            $http_code = (int)($result['http_code'] ?? 0);
            return self::handle_job_failure($job, $err, $http_code, $actor_userid, $opts);
        }

        $now = isset($opts['now']) ? (int)$opts['now'] : time();
        $res = challenge_service::save_ai_investigation_result(
            (int)$job->courseid,
            (int)$job->qreviewid,
            $result,
            $actor_userid,
            [
                'job_uid'          => $job->job_uid,
                'review_round'     => (int)$job->review_round,
                'from_queue_worker'=> true,
            ]
        );

        if (empty($res['ignored_stale'])) {
            $job_fresh = $DB->get_record('studyquestai_inv_jobs', ['id' => (int)$job->id]);
            if ($job_fresh && $job_fresh->job_status !== self::JOB_STATUS_CANCELLED) {
                $job_fresh->job_status = self::JOB_STATUS_COMPLETED;
                $job_fresh->ai_provider = isset($result['ai_provider']) ? mb_substr((string)$result['ai_provider'], 0, 50, 'UTF-8') : null;
                $job_fresh->ai_model = isset($result['ai_model']) ? mb_substr((string)$result['ai_model'], 0, 100, 'UTF-8') : null;
                $job_fresh->callback_synced = 1;
                $job_fresh->lease_owner = null;
                $job_fresh->lease_expires_at = null;
                $job_fresh->next_retry_at = null;
                $job_fresh->last_error = null;
                $job_fresh->error_category = null;
                $job_fresh->timecompleted = $now;
                $job_fresh->timemodified = $now;
                $DB->update_record('studyquestai_inv_jobs', $job_fresh);
            }
        }

        return $res;
    }

    /**
     * Handle transient vs permanent job failure cleanly (bounded retry or terminal review_failed).
     */
    public static function handle_job_failure(
        \stdClass $job,
        string $err_msg,
        int $http_code = 0,
        int $actor_userid = 0,
        array $opts = []
    ): array {
        global $DB;

        $now = isset($opts['now']) ? (int)$opts['now'] : time();
        $cfg = quiz_review_service::get_course_settings((int)$job->courseid);
        $classified = self::classify_error($err_msg, $http_code);
        if (!empty($opts['force_transient'])) {
            $classified['transient'] = true;
            if ($classified['category'] === 'permanent_unknown') {
                $classified['category'] = 'transient_network';
            }
        }

        $job_fresh = $DB->get_record('studyquestai_inv_jobs', ['id' => (int)$job->id]);
        if (!$job_fresh || $job_fresh->job_status === self::JOB_STATUS_CANCELLED) {
            return ['status' => 'ok', 'job_status' => self::JOB_STATUS_CANCELLED, 'ignored_stale' => true];
        }

        $can_retry = $classified['transient']
            && !empty($cfg['auto_retry_enabled'])
            && ((int)$job_fresh->attempt_count < (int)$job_fresh->max_attempts);

        if ($can_retry) {
            $delay = isset($opts['retry_delay_override'])
                ? max(0, (int)$opts['retry_delay_override'])
                : min(300, 15 * (int)(2 ** max(0, (int)$job_fresh->attempt_count - 1)));
            $next_retry = $now + $delay;

            $rv = $DB->get_record('studyquestai_qreviews', ['id' => (int)$job_fresh->qreviewid]);
            if ($rv && !in_array($rv->review_status, challenge_service::RESOLVED_REVIEW_STATUSES, true)) {
                $old_st = $rv->review_status;
                $rv->review_status = 'retry_scheduled';
                $rv->ai_error = mb_substr($err_msg, 0, 1000, 'UTF-8');
                $rv->timemodified = $now;
                $DB->update_record('studyquestai_qreviews', $rv);
                $DB->execute(
                    "UPDATE {studyquestai_challenges} SET status = 'retry_scheduled', timemodified = ? WHERE qreviewid = ?",
                    [$now, (int)$rv->id]
                );
                challenge_service::log_audit((int)$job_fresh->courseid, (int)$rv->id, 'ai_review_retry_scheduled', $actor_userid, [
                    'old_status' => $old_st,
                    'new_status' => 'retry_scheduled',
                    'details'    => [
                        'job_uid'        => $job_fresh->job_uid,
                        'attempt'        => (int)$job_fresh->attempt_count,
                        'max_attempts'   => (int)$job_fresh->max_attempts,
                        'next_retry_at'  => $next_retry,
                        'delay_seconds'  => $delay,
                        'error_category' => $classified['category'],
                        'error'          => mb_substr($err_msg, 0, 300, 'UTF-8'),
                    ],
                ]);
            }

            $job_fresh->job_status = self::JOB_STATUS_RETRY_SCHEDULED;
            $job_fresh->next_retry_at = $next_retry;
            $job_fresh->lease_owner = null;
            $job_fresh->lease_expires_at = null;
            $job_fresh->last_error = $err_msg;
            $job_fresh->error_category = $classified['category'];
            $job_fresh->timemodified = $now;
            $DB->update_record('studyquestai_inv_jobs', $job_fresh);

            return [
                'status'         => 'ok',
                'job_status'     => self::JOB_STATUS_RETRY_SCHEDULED,
                'review_status'  => 'retry_scheduled',
                'error_category' => $classified['category'],
                'next_retry_at'  => $next_retry,
            ];
        }

        // Terminal failure (retries exhausted or permanent error).
        $job_fresh->job_status = self::JOB_STATUS_FAILED;
        $job_fresh->lease_owner = null;
        $job_fresh->lease_expires_at = null;
        $job_fresh->next_retry_at = null;
        $job_fresh->last_error = $err_msg;
        $job_fresh->error_category = $classified['category'];
        $job_fresh->callback_synced = 1;
        $job_fresh->timecompleted = $now;
        $job_fresh->timemodified = $now;
        $DB->update_record('studyquestai_inv_jobs', $job_fresh);

        $save_res = challenge_service::save_ai_investigation_result(
            (int)$job_fresh->courseid,
            (int)$job_fresh->qreviewid,
            [
                'verdict' => 'failed',
                'failed'  => true,
                'error'   => "[{$classified['category']}] {$err_msg}",
            ],
            $actor_userid,
            [
                'job_uid'          => $job_fresh->job_uid,
                'review_round'     => (int)$job_fresh->review_round,
                'from_queue_worker'=> true,
            ]
        );
        $save_res['job_status'] = self::JOB_STATUS_FAILED;
        $save_res['error_category'] = $classified['category'];
        return $save_res;
    }

    /**
     * Build internal HTTP headers for Moodle -> FastAPI calls cleanly (sending WS token + optional shared secret).
     */
    public static function build_backend_headers(): array {
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if (defined('STUDYQUESTAI_INTERNAL_SECRET') && STUDYQUESTAI_INTERNAL_SECRET !== '') {
            $headers[] = 'X-StudyQuest-Internal-Secret: ' . STUDYQUESTAI_INTERNAL_SECRET;
        }
        if (function_exists('studyquestai_get_admin_ws_token')) {
            try {
                $tok = studyquestai_get_admin_ws_token();
                if (is_string($tok) && $tok !== '') {
                    $headers[] = 'Authorization: Bearer ' . $tok;
                }
            } catch (\Throwable $e) {
                // Non-fatal fallback; local service secret or test env handles auth.
            }
        }
        return $headers;
    }

    /**
     * Best-effort status check against FastAPI `/reevaluation/status/{backend_job_id}` for lease recovery.
     */
    protected static function poll_backend_job_status(string $backend_job_id): ?array {
        $flask_base = defined('STUDYQUESTAI_FLASK_URL') ? STUDYQUESTAI_FLASK_URL : 'http://127.0.0.1:5001';
        $url = rtrim($flask_base, '/') . '/reevaluation/status/' . rawurlencode($backend_job_id);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => self::build_backend_headers(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code >= 200 && $code < 300 && is_string($raw)) {
            $dec = json_decode($raw, true);
            return is_array($dec) ? $dec : null;
        }
        return null;
    }

    /**
     * Schedule non-blocking Moodle adhoc task AND launch detached PHP CLI runner when running
     * inside HTTP requests (so macOS dev Apache without system cron still runs immediately!).
     */
    public static function trigger_async_worker(int $course_id, array $opts = []): void {
        global $CFG;

        try {
            $task = new \local_studyquestai\task\process_investigation_queue();
            $task->set_custom_data((object)['courseid' => $course_id, 'max_jobs' => 15]);
            \core\task\manager::queue_adhoc_task($task, true);
        } catch (\Throwable $e) {
            debugging('StudyQuest AI: could not queue adhoc investigation task: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        $should_spawn = array_key_exists('dispatch_worker', $opts)
            ? !empty($opts['dispatch_worker'])
            : (!defined('CLI_SCRIPT') && !defined('PHPUNIT_TEST'));
        if (!empty($opts['force_spawn_cli'])) {
            $should_spawn = true;
        }
        if (!$should_spawn) {
            return;
        }

        $cli_script = $CFG->dirroot . '/local/studyquestai/cli/process_investigation_queue.php';
        if (!file_exists($cli_script)) {
            return;
        }
        $php_cli = self::find_php_cli_binary();
        if ($php_cli === null || !function_exists('exec')) {
            return;
        }

        $cmd = 'nohup ' . escapeshellarg($php_cli) . ' ' . escapeshellarg($cli_script)
            . ' --courseid=' . (int)$course_id . ' >/dev/null 2>&1 &';
        @exec($cmd);
    }

    /** Locate PHP CLI executable safely (avoids httpd/php-fpm binaries under web SAPIs). */
    protected static function find_php_cli_binary(): ?string {
        $candidates = [
            '/opt/homebrew/opt/php@8.3/bin/php',
            '/opt/homebrew/bin/php',
            '/usr/local/bin/php',
            '/usr/bin/php',
        ];
        if (defined('PHP_BINARY') && PHP_BINARY) {
            $base = basename(PHP_BINARY);
            if (strpos($base, 'php') !== false && strpos($base, 'fpm') === false && strpos($base, 'httpd') === false) {
                $candidates[] = PHP_BINARY;
            }
        }
        foreach ($candidates as $path) {
            if (@is_executable($path)) {
                return $path;
            }
        }
        return null;
    }
}
