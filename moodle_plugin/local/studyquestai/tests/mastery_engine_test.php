<?php
require_once(__DIR__.'/../classes/local/mastery_math.php');
require_once(__DIR__.'/../classes/local/mastery_engine.php');
use local_studyquestai\local\mastery_engine as E;
function ok($v,$m) { if (!$v) { throw new RuntimeException($m); } }
function fixture(): array {
    $x=['topics'=>[],'lineage'=>[],'responses'=>[],'exposures'=>[]];
    foreach ([[1,'A',0,'topic'],[2,'A1',1,'subtopic'],[3,'A2',1,'subtopic'],[4,'B',0,'topic'],[5,'B1',4,'subtopic']] as [$id,$name,$parent,$level]) {
        $x['topics'][]=['id'=>$id,'canonical_name'=>$name,'parent_topicid'=>$parent,'level'=>$level];
    }
    foreach ([[1,2,'conceptual','correct'],[1,2,'numerical','incorrect'],[1,3,'numerical','correct'],[4,5,'numerical','incorrect'],[4,5,'conceptual','correct']] as $i=>[$topic,$sub,$type,$outcome]) {
        $id=$i+1;
        $r=['id'=>$id,'questionattemptid'=>$id,'questionid'=>$id,'topicid'=>$topic,'subtopicid'=>$sub,
            'question_type'=>$type,'difficulty'=>'medium','response_outcome'=>$outcome,'evidence_status'=>'eligible'];
        $x['responses'][]=$r;
        $x['exposures'][]=$r+['started'=>10,'created'=>10,'attempt_number'=>1,'attemptid'=>1,'state'=>'finished','finished'=>20,'preview'=>0];
    }
    return $x;
}
$x=fixture(); $p=E::calculate($x);
ok($p['overall']['correct']===3 && $p['overall']['incorrect']===2,'overall');
foreach (['topics'=>['1'=>[2,1],'4'=>[1,1]],'subtopics'=>['2'=>[1,1],'3'=>[1,0]],
    'question_types'=>['conceptual'=>[2,0],'numerical'=>[1,2]],'joint_topic_type'=>['1/numerical'=>[1,1],'4/numerical'=>[0,1]]] as $dim=>$expected) {
    foreach ($p[$dim] as $r) { if(isset($expected[$r['key']])) { ok([$r['correct'],$r['incorrect']]===$expected[$r['key']],$dim.$r['key']); } }
}
foreach (['correct','incorrect','unanswered','partially_correct','ungraded'] as $first) {
    foreach (['eligible','pending_review','excluded'] as $quality) {
        $x=fixture(); $x['responses'][0]['response_outcome']=$first; $x['responses'][0]['evidence_status']=$quality;
        $r=$x['responses'][0]; $r['id']=6; $r['questionattemptid']=6; $r['response_outcome']='correct'; $r['evidence_status']='eligible';
        $e=$x['exposures'][0]; $e['id']=6; $e['started']=30; $e['attemptid']=2;
        $x['responses'][]=$r; $x['exposures'][]=$e;
        $p=E::calculate($x);
        $binary=$quality==='eligible' && in_array($first,['correct','incorrect']);
        ok($p['overall']['observations']===($binary?5:4),'first exposure cannot be promoted');
        ok($p['repeated_practice']['correct']===1,'practice preserved');
    }
}
$x=fixture(); $x['exposures'][0]['state']='inprogress'; unset($x['responses'][0]);
$e=$x['exposures'][0]; $e['id']=6; $e['started']=30; $e['state']='finished'; $e['attemptid']=2;
$r=fixture()['responses'][0]; $r['id']=6;$r['questionattemptid']=6;
$x['exposures'][]=$e;$x['responses'][]=$r;
ok(E::calculate($x)['overall']['observations']===4,'unfinished cannot be promoted');
$x=fixture(); $x['lineage']=[[1,2],[2,3]];
ok(E::calculate($x)['overall']['observations']===3,'replacement lineage');
$x=fixture(); $x['exposures'][0]['identity_uncertain']=true;
ok(E::calculate($x)['overall']['observations']===4,'uncertain mapping');
$x=fixture(); $x['responses'][0]['flagged']=1;
ok(E::calculate($x)['overall']['observations']===5,'ordinary flag');
foreach (['pending_review'=>4,'eligible'=>5,'excluded'=>4] as $status=>$count) {
    $x['responses'][0]['evidence_status']=$status;
    ok(E::calculate($x)['overall']['observations']===$count,'review lifecycle');
}
$x=fixture(); $x['responses'][0]['topicid']=999; $x['responses'][0]['subtopicid']=0;
ok(E::calculate($x)['overall']['observations']===5,'missing metadata preserves overall');
$x=fixture(); $x['responses']=[]; $x['exposures']=[];
ok(E::calculate($x)['overall']['mastery']===null && E::calculate($x)['coverage']['skip_rate']===null,'assigned only unknown');
echo "PASS: multidimensional reference, 15 repeat/quality combinations, unfinished, lineage, uncertainty, flags, reviews, missing metadata, zero denominators\n";
