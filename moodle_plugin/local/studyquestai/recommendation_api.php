<?php
/** Authorized recommendation plans and strictly read-only previews. */
define('AJAX_SCRIPT',true);define('NO_DEBUG_DISPLAY',true);
require_once('../../config.php');
use local_studyquestai\local\auth_helper as A;
use local_studyquestai\local\recommendation_service as S;
header('Content-Type: application/json');header('Cache-Control: no-store');
try {
    $raw=file_get_contents('php://input');$body=trim($raw)===''?[]:json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($body)){throw new InvalidArgumentException('JSON object required',400);}
    $data=array_merge($_GET,$body);$action=$data['action']??'plan';
    if(!in_array($action,['plan','preview','rebuild'],true)){throw new InvalidArgumentException('Unknown action',400);}
    if($action==='rebuild' && $_SERVER['REQUEST_METHOD']!=='POST'){throw new InvalidArgumentException('POST required for rebuild',400);}
    $positive=static function($v,$name){$n=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$n){throw new InvalidArgumentException('Positive '.$name.' required',400);}return $n;};
    $cid=$positive($data['course_id']??null,'course_id');$did=$positive($data['document_id']??null,'document_id');$n=$positive($data['questions']??10,'questions');
    \local_studyquestai\local\recommendation_engine::length($n);
    $auth=A::authenticate_request($cid,$data,['local/studyquestai:viewquestionbank'],$action==='rebuild');
    $uid=$positive($data['user_id']??$auth->userid,'user_id');S::authorize($auth,$uid,$did,$action==='rebuild');
    $plan=$action==='preview'?S::preview($cid,$uid,$did,$n):S::get($cid,$uid,$did,$n);
    echo json_encode(['status'=>'ok','plan'=>$plan],JSON_THROW_ON_ERROR);
}catch(Throwable $e){A::send_error($e);}
