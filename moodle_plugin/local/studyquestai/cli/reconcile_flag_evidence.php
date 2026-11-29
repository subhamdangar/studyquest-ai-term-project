<?php
/**
 * CLI utility for Step 9I.1 safe ordinary-flag evidence reconciliation.
 *
 * Promotes historical ordinary-flag holds (`evidence_exclusion_reason = 'flagged_for_review'`
 * without any active formal challenge or unresolved consolidated review hold) to `eligible`
 * while strictly preserving native Moodle `flagged = 1`, student grades, unanswered exclusions,
 * and active formal challenge holds.
 *
 * Usage:
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/reconcile_flag_evidence.php --dry-run
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/reconcile_flag_evidence.php --apply
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/reconcile_flag_evidence.php --apply --courseid=2
 *
 * @package    local_studyquestai
 */

define('CLI_SCRIPT', true);
require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

list($options, $unrecognized) = cli_get_params(
    [
        'courseid' => 0,
        'dry-run'  => false,
        'apply'    => false,
        'help'     => false,
    ],
    [
        'c' => 'courseid',
        'd' => 'dry-run',
        'a' => 'apply',
        'h' => 'help',
    ]
);

if (!empty($options['help'])) {
    echo "StudyQuest AI Ordinary-Flag Evidence Reconciliation (Step 9I.1)\n";
    echo "Options:\n";
    echo "  --courseid=<int>   Limit reconciliation to one course (0 = all courses)\n";
    echo "  --dry-run          Report matching records without mutating DB (default unless --apply)\n";
    echo "  --apply            Commit safe reconciliation updates + immutable audit rows\n";
    exit(0);
}

$dry_run = empty($options['apply']) || !empty($options['dry-run']);
$course_id = (int)$options['courseid'] > 0 ? (int)$options['courseid'] : null;

$report = \local_studyquestai\local\response_service::reconcile_ordinary_flag_evidence($course_id, $dry_run, 0);
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
