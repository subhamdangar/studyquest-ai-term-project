<?php
require_once(__DIR__.'/../classes/local/mastery_math.php');require_once(__DIR__.'/../classes/local/mastery_engine.php');
use local_studyquestai\local\mastery_engine as E;
$x=['topics'=>[['id'=>1,'canonical_name'=>'SVM','parent_topicid'=>0,'level'=>'topic']],'responses'=>[],'exposures'=>[],'lineage'=>[]];$out=[];
for($i=1;$i<=20;$i++){
 $r=['id'=>$i,'questionattemptid'=>$i,'questionid'=>$i,'topicid'=>1,'subtopicid'=>0,'question_type'=>'numerical','difficulty'=>'easy','response_outcome'=>($i===1||($i>=11&&$i<=17))?'correct':'incorrect','evidence_status'=>'eligible'];
 $x['responses'][]=$r;$x['exposures'][]=$r+['started'=>$i<=10?10:30,'created'=>10,'attempt_number'=>1,'attemptid'=>$i<=10?1:2,'state'=>'finished','finished'=>$i<=10?20:40,'preview'=>0];
 if(in_array($i,[10,20])){$p=E::calculate($x);$n=$p['overall'];$expected=$i===10?[1,9,2,10]:[8,12,9,13];if([$n['correct'],$n['incorrect'],$n['alpha'],$n['beta']]!==$expected){throw new RuntimeException('Wrong posterior');}foreach(['topics','question_types','joint_topic_type','difficulty'] as $dimension){foreach($p[$dimension] as $row){if($row['observations']&&$row['mastery']!==$n['mastery']){throw new RuntimeException('Dimension did not update');}}}$out[$i]=$n;}
}
echo json_encode($out,JSON_PRETTY_PRINT).PHP_EOL;
