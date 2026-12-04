<?php
define('CLI_SCRIPT',true);require(__DIR__.'/../../../config.php');require_once($CFG->libdir.'/clilib.php');
[$options,$unused]=cli_get_params(['courseid'=>0,'help'=>false],['h'=>'help']);
if($options['help']){echo "Prepare queued adaptive jobs: --courseid=N (optional)\n";exit;}
\core\session\manager::set_user(get_admin());
\local_studyquestai\local\adaptive_service::run_queue((int)$options['courseid']);
