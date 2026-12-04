<?php
define('CLI_SCRIPT',true);require_once(__DIR__.'/../../../config.php');
\core\session\manager::set_user(get_admin());
\local_studyquestai\local\adaptive_service::process((int)$argv[1]);
