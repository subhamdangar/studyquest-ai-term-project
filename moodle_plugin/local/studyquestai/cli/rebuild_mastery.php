<?php
/** Rebuild derived profiles only. No response, grade, flag or review writes. */
define('CLI_SCRIPT',true);
require_once(__DIR__.'/../../../config.php');
require_once($CFG->libdir.'/clilib.php');
use local_studyquestai\local\mastery_service;
[$options,$unknown]=cli_get_params(['courseid'=>null,'userid'=>null,'all'=>false,'dry-run'=>false,'json'=>false,'verbose'=>false,'help'=>false],['h'=>'help']);
if ($options['help']) {
    echo "Usage: php local/studyquestai/cli/rebuild_mastery.php --courseid=2 [--userid=4] [--dry-run] [--json] [--verbose]\n       --all rebuilds all existing assessment/profile pairs. JSON is one object per line.\n"; exit(0);
}
if ($unknown || (!$options['all'] && !$options['courseid']) || ($options['userid'] && !$options['courseid']) ||
    ($options['all'] && ($options['courseid'] || $options['userid']))) { cli_error('Specify --all OR --courseid with optional --userid.'); }
foreach (['courseid','userid'] as $k) {
    if ($options[$k]!==null && !filter_var($options[$k],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])) { cli_error("Invalid $k"); }
}
$pairs=$options['userid'] ? [(object)['courseid'=>(int)$options['courseid'],'userid'=>(int)$options['userid']]] : mastery_service::pairs($options['courseid']?(int)$options['courseid']:null);
$failed=0;
try {
    foreach ($pairs as $pair) {
        try {
            $p=mastery_service::refresh((int)$pair->courseid,(int)$pair->userid,'cli_rebuild',(bool)$options['dry-run']);
            if (!$options['verbose']) { unset($p['diagnostics']); }
            echo $options['json'] ? json_encode($p,JSON_THROW_ON_ERROR).PHP_EOL :
                "Course {$pair->courseid}, user {$pair->userid}: {$p['profile_status']}, n={$p['overall']['observations']}, " .
                \local_studyquestai\local\mastery_math::percent($p['overall']['mastery']).PHP_EOL;
        } catch (Throwable $e) { $failed++; fwrite(STDERR,"Profile {$pair->courseid}/{$pair->userid}: {$e->getMessage()}\n"); }
    }
} finally { if ($pairs instanceof moodle_recordset) { $pairs->close(); } }
exit($failed?1:0);
