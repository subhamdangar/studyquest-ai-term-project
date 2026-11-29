<?php
/**
 * CLI utility for safe idempotent historical response backfill & reprocessing (Step 8E).
 *
 * Examples:
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/backfill_responses.php --courseid=2
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/backfill_responses.php --courseid=2 --diagnostic-only --reprocess
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/backfill_responses.php --attemptid=39
 *
 * @package    local_studyquestai
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_studyquestai\local\response_service;

list($options, $unrecognized) = cli_get_params(
    [
        'courseid'        => 0,
        'attemptid'       => 0,
        'quizid'          => 0,
        'assessmentid'    => 0,
        'documentid'      => 0,
        'diagnostic-only' => false,
        'reprocess'       => false,
        'json'            => false,
        'help'            => false,
    ],
    [
        'c' => 'courseid',
        'a' => 'attemptid',
        'q' => 'quizid',
        'r' => 'reprocess',
        'h' => 'help',
    ]
);

if (!empty($unrecognized)) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

if (!empty($options['help']) || (empty($options['courseid']) && empty($options['attemptid']))) {
    $help = <<<EOT
Backfill and/or reprocess completed student quiz responses into studyquestai_responses.

Options:
  -c, --courseid=<int>     Backfill completed attempts in a course
  -a, --attemptid=<int>    Extract or reprocess a single Moodle quiz_attempts.id
  -q, --quizid=<int>       Restrict backfill to a single quiz ID
      --assessmentid=<int> Restrict backfill to a single studyquestai_assessments.id
      --documentid=<int>   Restrict backfill to a single studyquestai_documents.id
      --diagnostic-only    Backfill only personalized diagnostic quizzes
  -r, --reprocess          Re-evaluate already extracted attempts (regrades/flags)
      --json               Print raw JSON output
  -h, --help               Print this help message
EOT;
    echo $help . "\n";
    exit(0);
}

$admin = get_admin();
if ($admin) {
    \core\session\manager::set_user($admin);
}

if ((int)$options['attemptid'] > 0) {
    $res = response_service::extract_attempt((int)$options['attemptid'], [
        'expected_course_id'          => (int)$options['courseid'] > 0 ? (int)$options['courseid'] : null,
        'skip_if_completely_unmapped' => false,
        'trigger'                     => 'cli_attempt',
    ]);
    unset($res['responses']);
} else {
    $res = response_service::backfill_course_responses((int)$options['courseid'], [
        'quiz_id'         => (int)$options['quizid'] > 0 ? (int)$options['quizid'] : null,
        'assessment_id'   => (int)$options['assessmentid'] > 0 ? (int)$options['assessmentid'] : null,
        'document_id'     => (int)$options['documentid'] > 0 ? (int)$options['documentid'] : null,
        'diagnostic_only' => !empty($options['diagnostic-only']),
        'reprocess'       => !empty($options['reprocess']),
    ]);
}

if (!empty($options['json'])) {
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    foreach ($res as $k => $v) {
        if (is_array($v)) {
            echo "$k: " . json_encode($v, JSON_UNESCAPED_SLASHES) . "\n";
        } else {
            echo "$k: $v\n";
        }
    }
}
exit(0);
