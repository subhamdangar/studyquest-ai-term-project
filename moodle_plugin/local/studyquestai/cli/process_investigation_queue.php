<?php
/**
 * Background CLI runner for Step 9I persistent priority-based AI investigation queue.
 *
 * Drains queued & due retry_scheduled jobs up to concurrency/daily bounds, sleeping briefly
 * between dispatches when asynchronous FastAPI jobs are still occupying slots so all queued
 * items in a batch progress in deterministic priority order without needing system cron.
 *
 * Usage:
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/process_investigation_queue.php --courseid=2
 *
 * @package    local_studyquestai
 */

define('CLI_SCRIPT', true);
require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

list($options, $unrecognized) = cli_get_params(
    [
        'courseid' => 0,
        'max-jobs' => 25,
        'sync'     => false,
        'oneshot'  => false,
        'help'     => false,
    ],
    [
        'c' => 'courseid',
        'm' => 'max-jobs',
        's' => 'sync',
        'o' => 'oneshot',
        'h' => 'help',
    ]
);

if (!empty($options['help'])) {
    echo "StudyQuest AI Persistent Priority Investigation Queue Worker (Step 9I)\n";
    exit(0);
}

$course_id = (int)$options['courseid'] > 0 ? (int)$options['courseid'] : null;
$max_jobs = max(1, min(100, (int)$options['max-jobs']));
$sync_exec = !empty($options['sync']);
$oneshot = !empty($options['oneshot']);

$deadline = time() + 300;
$last_res = null;

do {
    $res = \local_studyquestai\local\investigation_queue_service::process_queue([
        'course_id'    => $course_id,
        'max_jobs'     => $max_jobs,
        'sync'         => $sync_exec,
        'worker_label' => 'cli_runner:' . getmypid(),
    ]);
    $last_res = $res;

    if ($oneshot || time() >= $deadline) {
        break;
    }

    // Continue watching while queued/running jobs OR retries due within 45 seconds remain for the scoped course(s).
    $now = time();
    $retry_horizon = min($deadline, $now + 45);
    $where = "(job_status IN ('queued', 'running') OR (job_status = 'retry_scheduled' AND (next_retry_at IS NULL OR next_retry_at <= ?)))";
    $params = [$retry_horizon];
    if ($course_id !== null) {
        $where = "courseid = ? AND " . $where;
        array_unshift($params, $course_id);
    }
    $remaining = (int)$DB->count_records_select('studyquestai_inv_jobs', $where, $params);
    if ($remaining <= 0) {
        break;
    }
    sleep(2);
} while (true);

echo json_encode($last_res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
