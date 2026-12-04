<?php
/** Trusted local administrator CLI; no quiz creation or provider requests. */
define('CLI_SCRIPT',true);require_once(__DIR__.'/../../../config.php');require_once($CFG->libdir.'/clilib.php');
use local_studyquestai\local\recommendation_service as S;
[$o,$unknown]=cli_get_params(['courseid'=>null,'userid'=>null,'documentid'=>null,'questions'=>10,'dry-run'=>false,'json'=>false,'verbose'=>false,'help'=>false],['h'=>'help']);
if($o['help']){echo "Usage: php local/studyquestai/cli/rebuild_recommendations.php --courseid=2 --userid=4 --documentid=25 [--questions=10] [--dry-run] [--json] [--verbose]\nDry-run writes no source, mastery or recommendation rows.\n";exit;}
try {
    if($unknown){throw new InvalidArgumentException('Unknown options');}
    foreach(['courseid','userid','documentid','questions'] as $key){if(!filter_var($o[$key],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])){throw new InvalidArgumentException('Positive '.$key.' required');}$o[$key]=(int)$o[$key];}
    \core\session\manager::set_user(get_admin());
    $auth=(object)['userid'=>(int)get_admin()->id,'coursecontext'=>context_course::instance($o['courseid'])];
    S::authorize($auth,$o['userid'],$o['documentid'],true);
    $p=$o['dry-run']?S::preview($o['courseid'],$o['userid'],$o['documentid'],$o['questions']):S::get($o['courseid'],$o['userid'],$o['documentid'],$o['questions']);
    if(!$o['verbose']){unset($p['difficulty_context']);}
    echo $o['json']?json_encode($p,JSON_THROW_ON_ERROR).PHP_EOL:
        "{$p['plan_status']}: ".($p['workflow']['status']??'unknown').'; allocated '.($p['total_allocated']??0).'; estimated bank reuse '.($p['estimated_bank_reuse']??0).'; shortfall '.($p['estimated_generation_shortfall']??0).PHP_EOL;
    exit(in_array($p['plan_status'],['stale','pending'],true)?1:0);
}catch(Throwable $e){cli_error($e->getMessage());}
