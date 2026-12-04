<?php
define('CLI_SCRIPT',true);require_once(__DIR__.'/../../../config.php');
[$cid,$uid,$did]=array_map('intval',array_slice($argv,1,3));$action=$argv[4]??'get';
if(!$DB->record_exists_select('course','id=? AND shortname LIKE ?',[$cid,'SQ11_%'])){throw new RuntimeException('Isolated Step11 courses only');}
if(in_array($action,['hold','masteryhold'],true)){
 $name=$action==='hold'?"recommendation_{$cid}_{$uid}_{$did}_10":"mastery_{$cid}_{$uid}";
 $lock=\core\lock\lock_config::get_lock_factory('local_studyquestai')->get_lock($name,2);
 if(!$lock){exit(1);}echo "LOCKED\n";fflush(STDOUT);fgets(STDIN);$lock->release();
}else{echo "READY\n";fflush(STDOUT);$p=\local_studyquestai\local\recommendation_service::get($cid,$uid,$did,10);echo json_encode($p).PHP_EOL;}
