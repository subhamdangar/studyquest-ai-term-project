<?php
/** Isolated source-cache and construction-freshness checks; no external providers. */
define('CLI_SCRIPT',true);require(__DIR__.'/../../../config.php');require_once($CFG->dirroot.'/course/lib.php');
require_once(__DIR__.'/fixtures/mastery_live_helpers.php');
use local_studyquestai\local\source_support_service as S;
use local_studyquestai\local\adaptive_service as A;
use local_studyquestai\local\question_bank_service as B;
function ac($ok,$why){if(!$ok){throw new RuntimeException($why);}}
\core\session\manager::set_user(get_admin());$course=create_course((object)['fullname'=>'Step12 cache fixture','shortname'=>'SQ12C_'.bin2hex(random_bytes(4)),'category'=>1]);$cid=(int)$course->id;
try{
 $b=B::persist_question_batch(['course_id'=>$cid,'folder_id'=>990012,'filename'=>'cache.pdf','content_hash'=>hash('sha256','cache fixture'),'questions'=>[['question'=>'What is two plus three?','options'=>['5','4','6','7'],'correct'=>0,'explanation'=>'2+3=5','topic'=>'Arithmetic','subtopic'=>'Addition','question_type'=>'numerical','difficulty'=>'easy','learning_objective'=>'Add integers','chunk_id'=>1,'pages'=>[1]]]]);
 $doc=(array)$DB->get_record('studyquestai_documents',['id'=>$b['document']['document_id']]);$area=$DB->get_record('studyquestai_topics',['courseid'=>$cid,'level'=>'subtopic']);
 $target=['learning_area_id'=>(int)$area->id,'question_type'=>'numerical','support_status'=>'requires_source_verification'];$key=S::key($doc,$target);
 ac(S::key($doc+['userid'=>5],$target)===$key,'user-independent source key');
 ac(S::key(array_replace($doc,['doc_version'=>2]),$target)!==$key,'version invalidation');
 ac(S::key(array_replace($doc,['contenthash'=>'changed']),$target)!==$key,'hash invalidation');
 S::save($doc,$target,['status'=>'supported','supporting_evidence'=>[['page'=>1,'chunk_id'=>1,'excerpt'=>'Adding two and three gives five.']]]);
 ac(S::apply($doc,[$target])[0]['support_status']==='supported_generation','cached verified support enabled');
 ac(S::apply(array_replace($doc,['doc_version'=>2]),[$target])[0]['support_status']==='requires_source_verification','new version cannot inherit support');
 $DB->set_field('studyquestai_topics','canonical_name','Changed scope',['id'=>$area->id]);ac(S::key($doc,$target)!==$key,'canonical metadata invalidation');$DB->set_field('studyquestai_topics','canonical_name',$area->canonical_name,['id'=>$area->id]);
 $parent=$DB->get_record('studyquestai_topics',['id'=>$area->parent_topicid]);$DB->set_field('studyquestai_topics','canonical_name','Different parent',['id'=>$parent->id]);ac(S::key($doc,$target)!==$key,'parent metadata invalidation');$DB->set_field('studyquestai_topics','canonical_name',$parent->canonical_name,['id'=>$parent->id]);
 S::save($doc,$target,['status'=>'uncertain']);ac(S::apply($doc,[$target])[0]['support_status']==='requires_source_verification','uncertainty never forces allocation');
 echo "PASS shared cached suitability; source hash/version, canonical and parent changes invalidate; uncertainty excludes support\n";
 $p=['mastery_fingerprint'=>'evidence','doc_version'=>1,'mastery_model_version'=>'m','evidence_policy'=>'first','algorithm_version'=>'rec','fingerprints'=>['configuration'=>'config','exposure_assignment'=>'history'],'workflow'=>['actionable'=>true,'assessment_id'=>null],'targets'=>[['key'=>'1/numerical','allocated_slots'=>1,'support_status'=>'supported_bank','learning_area_name'=>'Addition']]];
 A::check_fresh($p,$p);
 foreach(['mastery_fingerprint','doc_version','mastery_model_version','evidence_policy','algorithm_version'] as $field){$changed=$p;$changed[$field]='changed';try{A::check_fresh($p,$changed);throw new LogicException('accepted '.$field);}catch(RuntimeException $e){}}
 foreach(['configuration','exposure_assignment'] as $field){$changed=$p;$changed['fingerprints'][$field]='changed';try{A::check_fresh($p,$changed);throw new LogicException('accepted '.$field);}catch(RuntimeException $e){}}
 foreach(['support_status'=>'requires_source_verification','learning_area_name'=>'Another area'] as $field=>$value){$changed=$p;$changed['targets'][0][$field]=$value;try{A::check_fresh($p,$changed);throw new LogicException('accepted '.$field);}catch(RuntimeException $e){}}
 echo "PASS freshness rejects changed evidence, version, models, configuration, exposure history, support and canonical scope\n";
}finally{$DB->delete_records('studyquestai_source_support',['courseid'=>$cid]);sq10_cleanup_course_data($cid);delete_course($cid,false);}
