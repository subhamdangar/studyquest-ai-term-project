<?php
/** Session/caller-token API. No question contents or keys in student responses. */
define('AJAX_SCRIPT',true);define('NO_DEBUG_DISPLAY',true);require_once('../../config.php');
use local_studyquestai\local\adaptive_service as A;
use local_studyquestai\local\auth_helper as H;
header('Content-Type: application/json');
try{
    $raw=file_get_contents('php://input');$data=$raw!==''?json_decode($raw,true,512,JSON_THROW_ON_ERROR):[];
    if(!is_array($data)){throw new InvalidArgumentException('JSON object required',400);}
    $action=$data['action']??($_GET['action']??'status');$cid=(int)($data['course_id']??($_GET['course_id']??0));
    $mutation=in_array($action,['request','retry','configure'],true);
    if($mutation&&($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){http_response_code(405);echo A::json(['status'=>'error','error'=>'POST required']);exit;}
    $auth=H::authenticate_request($cid,$data,['local/studyquestai:viewquestionbank'],$mutation);
    $uid=(int)($data['user_id']??($_GET['user_id']??$auth->userid));$did=(int)($data['document_id']??($_GET['document_id']??0));
    $length=$data['questions']??($_GET['questions']??10);
    if(in_array($action,['request','preview'],true) && !(is_int($length)||(is_string($length)&&ctype_digit($length)))){throw new InvalidArgumentException('Question count must be an integer',400);}
    if($action==='request'){$out=A::request($auth,$uid,$did,(int)($data['questions']??10));}
    elseif($action==='status'){$out=A::status($auth,(int)($data['job_id']??($_GET['job_id']??0)));}
    elseif($action==='retry'){$out=A::retry($auth,(int)($data['job_id']??0));}
    elseif($action==='preview'){
        $out=A::preview($auth,$uid,$did,(int)($data['questions']??($_GET['questions']??10)));
        if(!$auth->can_view_answers){unset($out['selection']['selected']);}
    }elseif($action==='configure'){
        require_capability('local/studyquestai:managequestionbank',$auth->coursecontext,$auth->userid);
        $policy=A::config($cid,$data['configuration']??[]);set_config('adaptive_course_'.$cid,A::json($policy),'local_studyquestai');$out=['status'=>'saved','configuration'=>$policy];
    }else{throw new InvalidArgumentException('Unknown adaptive action',400);}
    echo A::json($out);
}catch(Throwable $e){H::send_error($e);}
