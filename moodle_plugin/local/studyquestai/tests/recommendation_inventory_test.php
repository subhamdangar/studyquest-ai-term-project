<?php
/** Read-only Moodle predicate checks; no database mutations. */
define('CLI_SCRIPT',true);require_once(__DIR__.'/../../../config.php');
require_once(__DIR__.'/recommendation_test.php');
use local_studyquestai\local\recommendation_service as S;
use local_studyquestai\local\mastery_engine as ME;
$doc=(object)['id'=>7,'courseid'=>2,'doc_version'=>2];
$q=['courseid'=>2,'documentid'=>7,'doc_version'=>2,'questionid'=>10,'version_questionid'=>10,'bank_status'=>'active','assoc_status'=>'active','current_versionid'=>20,'qversionid'=>20,'validation_decision'=>'accepted'];
$root=ME::identity_resolver([[10,11],[11,12]]);
sq11check(S::candidate_reason($q,$doc,[],[],$root)===null,'unseen eligible');
foreach ([['courseid'=>3],['documentid'=>8],['doc_version'=>1],['version_questionid'=>99],['bank_status'=>'quarantined'],['assoc_status'=>'quarantined'],['current_versionid'=>21],['validation_decision'=>'rejected']] as $change) {
 sq11check(S::candidate_reason(array_replace($q,$change),$doc,[],[],$root)!==null,'candidate eligibility rejection');
}
sq11check(S::candidate_reason($q,$doc,[],[$root(12)=>true],$root)==='previously_exposed','replacement component exposed');
sq11check(S::candidate_reason($q+['flagged'=>1],$doc,[],[],$root)===null,'ordinary flags ignored');
$review=(object)['questionid'=>10,'qversionid'=>20,'doc_version'=>2,'review_status'=>'submitted','corrected_qversionid'=>null];
sq11check(S::candidate_reason($q,$doc,[$review],[],$root)==='pending_review','formal hold');
$review->doc_version=1;sq11check(S::candidate_reason($q,$doc,[$review],[],$root)===null,'unrelated document version review');
$review->doc_version=2;$review->review_status='corrected';$review->corrected_qversionid=21;
sq11check(S::candidate_reason($q,$doc,[$review],[],$root)==='quarantined_or_invalidated','superseded defective key');
$q['qversionid']=21;$q['current_versionid']=21;
sq11check(S::candidate_reason($q,$doc,[$review],[],$root)===null,'new approved version fresh for unexposed student');
sq11check(S::candidate_reason($q,$doc,[$review],[10=>true],$root)==='previously_exposed','new version not fresh for exposed student');
echo "PASS candidate eligibility: scope/version/validation/quarantine/reviews/flags/corrected versions/replacement lineage\n";
