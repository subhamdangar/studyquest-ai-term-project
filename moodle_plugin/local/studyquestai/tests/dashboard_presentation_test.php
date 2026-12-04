<?php
/** Pure rendering checks; no Moodle bootstrap, database writes or providers. */
require_once(__DIR__.'/../classes/local/mastery_math.php');
require_once(__DIR__.'/../classes/local/mastery_engine.php');
require_once(__DIR__.'/../classes/local/recommendation_math.php');
require_once(__DIR__.'/../classes/local/recommendation_engine.php');
require_once(__DIR__.'/../classes/output/learning_dashboard.php');
define('MOODLE_INTERNAL',true);
$string=[];require(__DIR__.'/../lang/en/local_studyquestai.php');
function get_string_manager(){return new class {public function string_exists($key,$component){global $string;return isset($string[$key]);}};}
function get_string($key,$component){global $string;return $string[$key];}
function userdate($time,$format=null){return gmdate('Y-m-d H:i:s',$time);}
function ui_check($v,$message){if(!$v){throw new RuntimeException($message);}}
use local_studyquestai\output\learning_dashboard as V;
use local_studyquestai\local\mastery_math as M;
use local_studyquestai\local\recommendation_math as R;
use local_studyquestai\local\recommendation_engine as E;
$cases=['Decision%20Trees_%20Foundations%2C%20Theory.pdf'=>'Decision Trees_ Foundations, Theory.pdf',
 'Math+Science.pdf'=>'Math+Science.pdf','普通.pdf'=>'普通.pdf','%E6%99%AE%E9%80%9A.pdf'=>'普通.pdf','bad%ZZ.pdf'=>'bad%ZZ.pdf',
 'literal%2520.pdf'=>'literal%20.pdf','bad%FF.pdf'=>'bad%FF.pdf'];
foreach($cases as $raw=>$expected){ui_check(V::filename($raw)===$expected,'filename '.$raw);}
$malicious='%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E.pdf';$display=V::h(V::filename($malicious));ui_check(!str_contains($display,'<img') && str_contains($display,'&lt;img'),'decoded markup escaped');
ui_check(!str_contains(V::filename('a%00.pdf'),"\0"),'encoded control removed');
ui_check(V::count(1,'parent_topic')==='1 parent topic' && V::count(2,'parent_topic')==='2 parent topics','plural');
foreach(['supported_bank','supported_generation','requires_source_verification','not_assessed','response_extraction','initial_calculation','current','stale','resume_assessment'] as $code){ui_check(!str_contains(V::label($code),'_'),'human label '.$code);}
$prior=M::posterior(0,0);$unknown=V::interval_plot($prior);ui_check(str_contains($unknown,'Prior 95% credible interval: 2.50%–97.50%') && !str_contains($unknown,'50.00%'),'unknown prior distinction');
ui_check(str_contains(V::coverage('Test',null,0,0,'no observations'),'No eligible denominator yet'),'zero denominator');
$history=[['timestamp'=>100,'reason'=>'initial_calculation','overall'=>$prior],['timestamp'=>100,'reason'=>'response_extraction','overall'=>M::posterior(1,2)],['timestamp'=>200,'reason'=>'historical_regrade','overall'=>M::posterior(1,2)],['timestamp'=>300,'reason'=>'reconciliation','overall'=>$prior]];
$html=V::history($history);ui_check(str_contains($html,'New assessment responses') && str_contains($html,'Historical regrading') && !str_contains($html,'NaN'),'history events/identical times');
ui_check(str_contains(V::history([]),'No recorded snapshots') && str_contains(V::history([$history[0]]),'One recorded snapshot'),'history empty/single');
$score=R::score(M::posterior(1,9),M::posterior(1,7),M::posterior(0,3));
$target=['key'=>'90/application','learning_area_id'=>90,'learning_area_name'=>str_repeat('Long canonical subtopic ',25),'question_type'=>'application','level'=>'subtopic','support_status'=>'supported_bank','allocated_slots'=>3,'purpose'=>'Further assessment due to limited evidence']+$score;
$all=[$target,array_replace($target,['key'=>'90/interpretation','question_type'=>'interpretation','base_priority'=>.9]),array_replace($target,['key'=>'90/numerical','question_type'=>'numerical','support_status'=>'requires_source_verification','allocated_slots'=>0,'base_priority'=>.99]),array_replace($target,['key'=>'90/conceptual','question_type'=>'conceptual','allocated_slots'=>0,'base_priority'=>.95])];
$before=json_encode($all);$sorted=V::display_targets($all);
ui_check(array_column($sorted,'key')===['90/interpretation','90/application','90/conceptual','90/numerical'],'display groups and descending priority');ui_check(json_encode($all)===$before,'input untouched');
$config=R::DEFAULTS;$config['exploitation_weight']=.6;$math=V::math_details($target,$config);
ui_check(str_contains($math,'0.6000 ×') && str_contains($math,V::number($target['base_priority'],6)) && str_contains($math,'47.2996%'),'actual config/final priority/effective weights');
foreach(['D = Σ','R = r_joint','U = sqrt(12','G = P /','d = 1 + 2','F = 1 −','r(n) = n /'] as $equation){ui_check(str_contains($math,$equation),'equation '.$equation);}
$priorTarget=array_replace($target,R::score(null,null,null),['support_status'=>'requires_source_verification','question_type'=>'numerical']);
ui_check(str_contains(V::simple_explanation($priorTarget),'No validated source-linked numerical question exemplar') && str_contains(V::math_details($priorTarget,R::DEFAULTS),'maximum normalized uncertainty'),'source and prior explanation');
// Safeguard test records original decisions, not inferred final-count arithmetic.
$a=array_replace($target,['base_priority'=>1,'joint_observations'=>20]);$b=array_replace($priorTarget,['key'=>'90/numerical','support_status'=>'supported_generation','base_priority'=>.01]);
$plan=E::allocate([$a,$b],2);$rows=V::sequence_rows($plan);
ui_check($plan['safeguard']['applied'] && $rows[1]['original']['target']==='90/application' && $rows[1]['previous_slots']===0,'safeguard original and new prior count');
ui_check($rows[0]['label']===$target['learning_area_name'].' — Application','human sequence labels');
ui_check(str_contains(V::composition($all,6),'Requires source verification')===false,'single area chart remains compact');
echo "PASS filename single decoding, Unicode, malformed encoding, controls and HTML escaping\nPASS labels/plurals, unknown/prior, zero coverage, empty/single/coincident history\nPASS presentation-only priority sorting, configurable equation, effective weights and readable safeguard sequence\n";
