<?php
/**
 * Safe idempotent CLI migration utility for Step 9A automated quiz review configuration.
 *
 * Identifies StudyQuest AI diagnostic quizzes strictly via persistent mappings
 * (`studyquestai_assessments` — and optionally `studyquestai_folder` only when
 * `--include-legacy-ai` is passed), never touches ordinary teacher-created quizzes,
 * preserves all quiz IDs, CMIDs, attempts, marks, flags, and Step 8 responses, and
 * supports `--dry-run` inspection.
 *
 * Examples:
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/apply_quiz_review_policy.php --courseid=2 --dry-run --json
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/apply_quiz_review_policy.php --courseid=2 --json
 *   /opt/homebrew/opt/php@8.3/bin/php local/studyquestai/cli/apply_quiz_review_policy.php --all-courses --dry-run
 *
 * @package    local_studyquestai
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_studyquestai\local\quiz_review_service;

list($options, $unrecognized) = cli_get_params(
    [
        'courseid'          => 0,
        'all-courses'       => false,
        'quizid'            => 0,
        'assessmentid'      => 0,
        'dry-run'           => false,
        'include-legacy-ai' => false,
        'json'              => false,
        'help'              => false,
    ],
    [
        'c' => 'courseid',
        'A' => 'all-courses',
        'q' => 'quizid',
        'a' => 'assessmentid',
        'd' => 'dry-run',
        'h' => 'help',
    ]
);

if (!empty($unrecognized)) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

$course_id = (int)$options['courseid'];
$all_courses = !empty($options['all-courses']);

if (!empty($options['help']) || ($course_id <= 0 && !$all_courses)) {
    $help = <<<EOT
Apply centralized StudyQuest AI quiz review policy to existing StudyQuest AI quizzes.

Options:
  -c, --courseid=<int>      Target a single course ID
  -A, --all-courses         Target all courses containing mapped StudyQuest AI assessments
  -q, --quizid=<int>        Restrict update to a single quiz ID (must still be StudyQuest-mapped)
  -a, --assessmentid=<int>  Restrict update to a single studyquestai_assessments.id
  -d, --dry-run             Report intended changes without modifying the database
      --include-legacy-ai   Also include legacy common quizzes linked in studyquestai_folder.quiz_id
      --json                Print structured JSON output
  -h, --help                Print this help message
EOT;
    echo $help . "\n";
    exit(0);
}

$admin = get_admin();
if ($admin) {
    \core\session\manager::set_user($admin);
}

$res = quiz_review_service::apply_policy_to_existing_quizzes(
    $all_courses ? null : $course_id,
    [
        'dry_run'           => !empty($options['dry-run']),
        'include_legacy_ai' => !empty($options['include-legacy-ai']),
        'quiz_id'           => (int)$options['quizid'] > 0 ? (int)$options['quizid'] : null,
        'assessment_id'     => (int)$options['assessmentid'] > 0 ? (int)$options['assessmentid'] : null,
    ]
);

if (!empty($options['json'])) {
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    $mode = $res['dry_run'] ? 'DRY-RUN' : 'APPLIED';
    echo "=== StudyQuest AI Quiz Review Policy Migration ($mode) ===\n";
    echo "managed_quizzes_found: {$res['managed_quizzes_found']}\n";
    echo "updated_count: {$res['updated_count']}\n";
    echo "unchanged_count: {$res['unchanged_count']}\n";
    echo "ordinary_quizzes_untouched_count: {$res['ordinary_quizzes_untouched_count']}\n";
    foreach ($res['quizzes'] as $q) {
        $changed = empty($q['changed_fields']) ? 'none' : implode(',', $q['changed_fields']);
        echo "  - quiz={$q['quiz_id']} cmid={$q['cmid']} course={$q['course_id']} source={$q['source']} action={$q['action']} changed=[$changed] name=\"{$q['name']}\"\n";
    }
}
exit(0);
