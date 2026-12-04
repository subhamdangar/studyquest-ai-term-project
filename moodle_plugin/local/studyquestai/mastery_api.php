<?php
/** Authorized Moodle session / caller-token profile API. */
define('AJAX_SCRIPT',true);
define('NO_DEBUG_DISPLAY',true);
require_once('../../config.php');
use local_studyquestai\local\auth_helper;
use local_studyquestai\local\mastery_service;
header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    $raw=file_get_contents('php://input');
    $data=trim($raw)==='' ? [] : json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($data)) { throw new InvalidArgumentException('Invalid JSON object',400); }
    $data=array_merge($_GET,$data);
    $cid=filter_var($data['course_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$cid) { throw new InvalidArgumentException('Positive course_id required',400); }
    $action=$data['action'] ?? 'profile';
    if (!in_array($action,['profile','rebuild'],true)) { throw new InvalidArgumentException('Unknown action',400); }
    if ($action==='rebuild' && $_SERVER['REQUEST_METHOD']!=='POST') { throw new InvalidArgumentException('POST required',400); }
    $auth=auth_helper::authenticate_request($cid,$data,[$action==='rebuild'?'local/studyquestai:managequestionbank':'local/studyquestai:viewquestionbank'],$action==='rebuild');
    $uid=filter_var($data['user_id'] ?? $auth->userid,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$uid) { throw new InvalidArgumentException('Positive user_id required',400); }
    mastery_service::authorize($auth,$uid);
    if ($action==='rebuild') { mastery_service::request_refresh($cid,$uid,'administrative_rebuild'); }
    echo json_encode(['status'=>'ok','profile'=>mastery_service::get($cid,$uid,
        has_capability('local/studyquestai:viewanswers',$auth->coursecontext,$auth->userid))],JSON_THROW_ON_ERROR);
} catch (Throwable $e) { auth_helper::send_error($e); }
