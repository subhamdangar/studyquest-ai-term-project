<?php
/** Subprocess probe used only by live_step10_verify.php. */
define('CLI_SCRIPT',true);
require_once(__DIR__.'/../../../config.php');
$cid=(int)($argv[1]??0);$uid=(int)($argv[2]??0);$action=$argv[3]??'';
if (!$DB->record_exists_select('course','id=? AND shortname LIKE ?',[$cid,'SQ10_%'])) { throw new RuntimeException('Only isolated Step10 courses allowed'); }
if ($action==='hold') {
    $lock=\core\lock\lock_config::get_lock_factory('local_studyquestai')->get_lock("mastery_{$cid}_{$uid}",2);
    if (!$lock) { exit(1); }
    echo "LOCKED\n";fflush(STDOUT);fgets(STDIN);$lock->release();
} else {
    echo "READY\n";fflush(STDOUT);
    $p=\local_studyquestai\local\mastery_service::refresh($cid,$uid,'concurrent_test');
    echo json_encode($p['overall']).PHP_EOL;
}
