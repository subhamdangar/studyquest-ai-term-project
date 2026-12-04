<?php
require_once(__DIR__.'/../classes/local/mastery_math.php');
require_once(__DIR__.'/../classes/local/mastery_engine.php');
require_once(__DIR__.'/../classes/local/recommendation_math.php');
require_once(__DIR__.'/../classes/local/recommendation_engine.php');
use local_studyquestai\local\mastery_math as M;
use local_studyquestai\local\recommendation_math as R;
use local_studyquestai\local\recommendation_engine as E;
function sq11check($v,$m): void {if (!$v) {throw new RuntimeException($m);}}
function sq11near($a,$b,$m): void {sq11check(abs($a-$b)<1e-12,$m.': '.var_export($a,true).' vs '.var_export($b,true));}
foreach ([0=>0,1=>1/6,5=>.5,10=>2/3,20=>.8] as $n=>$v) {sq11near(R::reliability($n),$v,'reliability');}
$prev=-1;for($i=0;$i<100;$i++){ $r=R::reliability($i);sq11check($r>$prev && $r<1,'monotonic reliability');$prev=$r; }
$s=R::score(null,null,null);sq11check($s['combined_deficit']===null && $s['components']['joint']['mastery']===null,'unknown');
sq11near($s['base_priority'],.225,'prior priority');sq11near($s['normalized_uncertainty'],1,'prior uncertainty');sq11near($s['preferred_difficulty'],2,'neutral');
foreach ([[0,1],[.5,2],[1,3],[null,2]] as [$m,$d]) { $x=R::difficulty($m);sq11near($x['preferred_difficulty'],$d,'difficulty');foreach($x['difficulty_ranking'] as $rank){sq11check($rank['suitability']>=0 && $rank['suitability']<=1,'suitability');} }
foreach ([[],['learning_area_weight'=>-1],['reliability_k'=>0],['reliability_k'=>INF],['exploitation_weight'=>2],['joint_weight'=>.5],['exploration_safeguard_enabled'=>1],['unknown'=>1]] as $bad) {
 if (!$bad) {continue;}try{R::config($bad);throw new RuntimeException('accepted invalid config');}catch(InvalidArgumentException $e){}
}
foreach ([['alpha'=>1e300,'beta'=>1e300,'observations'=>2e300,'variance'=>0,'mastery'=>.5],['alpha'=>2,'beta'=>1,'observations'=>0,'variance'=>1/12,'mastery'=>null],array_replace(M::posterior(1,1),['variance'=>.8]),array_replace(M::posterior(1,1),['mastery'=>null])] as $bad) {try{R::score($bad,null,null);throw new RuntimeException('invalid posterior accepted');}catch(InvalidArgumentException $e){}}
foreach ([[null,null,null],[M::posterior(1,2),null,null],[null,M::posterior(3,2),null],[null,null,M::posterior(2,3)],[M::posterior(1,2),M::posterior(3,2),M::posterior(2,3)]] as $ps) {
 $v=R::score(...$ps);$sum=array_sum(array_column($v['components'],'effective_weight'));sq11near($sum,$v['combined_deficit']===null?0:1,'weights redistributed');
}
$refs=json_decode(file_get_contents(__DIR__.'/fixtures/recommendation_references.json'),true)['rahul_svm'];$targets=[];
foreach ($refs as $ref) {
 $s=R::score(M::posterior(1,9),M::posterior($ref['type_c'],$ref['type_w']),M::posterior($ref['joint_c'],$ref['joint_w']));
 foreach(['combined_deficit','exploitation_score','normalized_uncertainty','exploration_score','base_priority','preferred_difficulty'] as $k){sq11near($s[$k],$ref[$k],$ref['type'].' '.$k);}
 $targets[]=['key'=>'90/'.$ref['type'],'learning_area_id'=>90,'question_type'=>$ref['type'],'support_status'=>'supported_generation']+$s;
}
$p=E::allocate($targets,10);$dist=[];foreach($p['targets'] as $t){$dist[$t['question_type']]=$t['allocated_slots'];}
sq11check($dist===['conceptual'=>2,'numerical'=>2,'application'=>3,'interpretation'=>3],'reference distribution');
foreach ([1,2,5,10,100] as $n) { $p=E::allocate($targets,$n);sq11check($p['total_allocated']===$n,'length');sq11check($p===E::allocate(array_reverse(array_reverse($targets)),$n),'deterministic');foreach($p['allocation_sequence'] as $s){sq11check($s['marginal_priority']>=0,'nonnegative');} }
$strong=$targets[0];$strong['base_priority']=1;$strong['joint_observations']=20;
$unknown=$targets[1];$unknown['base_priority']=.01;$unknown['joint_observations']=0;
$p=E::allocate([$strong,$unknown],2);sq11check($p['safeguard']['applied'] && $p['targets'][1]['allocated_slots']===1,'safeguard');
sq11check(!E::allocate([$strong,$unknown],1)['safeguard']['applied'],'one slot');
$unknown['support_status']='requires_source_verification';sq11check(!E::allocate([$strong,$unknown],2)['safeguard']['applied'],'unsupported safeguard');
sq11check(E::allocate([$unknown],10)['total_allocated']===0,'unallocated unsupported');
$cold=[];foreach([1,2] as $area){foreach(['conceptual','numerical','application','interpretation'] as $type){$cold[]=['key'=>"$area/$type",'learning_area_id'=>$area,'question_type'=>$type,'support_status'=>'supported_generation']+R::score(null,null,null);}}
$p=E::allocate($cold,8);sq11check(count(array_filter($p['targets'],fn($t)=>$t['allocated_slots']===1))===8,'broad cold start');
sq11check($p['allocation_sequence']===E::allocate(array_reverse($cold),8)['allocation_sequence'],'stable tie order');
$slots=[['target'=>'a'],['target'=>'b']];$ts=[['key'=>'a'],['key'=>'b']];
$qs=[['identity'=>1,'questionid'=>1,'qversionid'=>1,'target_keys'=>['a','b'],'difficulty'=>'easy','unavailable_reason'=>null],['identity'=>2,'questionid'=>2,'qversionid'=>2,'target_keys'=>['a'],'difficulty'=>'hard','unavailable_reason'=>null]];
sq11check(E::inventory($ts,$slots,$qs)['total_reuse']===2,'augmenting reassignment');$qs[1]['identity']=1;
sq11check(E::inventory($ts,$slots,$qs)['total_reuse']===1,'equivalent identity deduplication');
$qs[0]['unavailable_reason']='previously_exposed';$qs[1]['unavailable_reason']='pending_review';sq11check(E::inventory($ts,$slots,$qs)['total_reuse']===0,'excluded inventory');
sq11check(E::inventory($ts,$slots,[])['total_reuse']===0,'empty bank');
echo "PASS recommendation math: independent exact references, invalid inputs, missing evidence, difficulty and uncertainty\nPASS allocation: reference distribution, lengths 1/2/5/10/100, deterministic ties, cold start, safeguard, unsupported targets\nPASS inventory: identity uniqueness, matching reassignment, exclusions and empty bank\n";

$fake=['model_version'=>'wrong','evidence_policy'=>'first_exposure_v1'];
try{E::plan($fake,[],10);throw new RuntimeException('model version accepted');}catch(InvalidArgumentException $e){}
$fake['model_version']='beta_bernoulli_v1';
$t=['learning_area_id'=>1,'question_type'=>'conceptual','level'=>'subtopic','support_status'=>'supported_generation'];
try{E::plan($fake,[$t,$t],10);throw new RuntimeException('duplicate target accepted');}catch(InvalidArgumentException $e){}
echo "PASS incompatible model, oversized posterior and duplicate logical-target rejection\n";
