<?php
namespace local_studyquestai\local;
defined('MOODLE_INTERNAL') || die();
/** Source-only cache shared across students; bank exemplars are always revalidated by Step 11. */
final class source_support_service {
    public const POLICY='source_suitability_v1';
    public static function key(array $doc,array $target): string {
        global $DB;
        $area=$DB->get_record('studyquestai_topics',['id'=>$target['learning_area_id'],'courseid'=>$doc['courseid']]);
        $parent=!empty($area->parent_topicid)?$DB->get_record('studyquestai_topics',['id'=>$area->parent_topicid,'courseid'=>$doc['courseid']]):null;
        return hash('sha256',json_encode([$doc['courseid'],$doc['id'],$doc['doc_version'],$doc['contenthash'],$area,$parent,$target['question_type'],self::POLICY],JSON_THROW_ON_ERROR));
    }
    public static function apply(array $doc,array $targets): array {
        global $DB;
        foreach($targets as &$t){
            $key=self::key($doc,$t);$row=$DB->get_record('studyquestai_source_support',['cachekey'=>$key]);
            if(!$row){continue;}$p=json_decode($row->payload,true,512,JSON_THROW_ON_ERROR);
            $t['source_verification']=['status'=>$row->status,'cachekey'=>$key,'evidence'=>$p['supporting_evidence']??[],'reason'=>$p['reason']??''];
            if($t['support_status']==='requires_source_verification' && $row->status==='supported'){
                $t['support_status']='supported_generation';$t['source_refs']=$p['supporting_evidence']??[];
            }
        }unset($t);return $targets;
    }
    public static function archive(\stdClass $doc): array {
        $f=get_file_storage()->get_file_by_id($doc->moodle_fileid);
        if(!$f || $f->get_component()!=='local_studyquestai' || $f->get_filearea()!=='source_pdf' || (int)$f->get_itemid()!==(int)$doc->id || (int)$f->get_contextid()!==\context_course::instance($doc->courseid)->id){throw new \RuntimeException('Exact archived source unavailable');}
        $bytes=$f->get_content();if(hash('sha256',$bytes)!==$doc->contenthash){throw new \RuntimeException('Archived source fingerprint mismatch');}
        return ['pdf_base64'=>base64_encode($bytes),'document'=>['filename'=>$doc->filename,'doc_version'=>(int)$doc->doc_version,'source_hash'=>$doc->contenthash]];
    }
    public static function save(array $doc,array $target,array $result): void {
        global $DB;
        if(!in_array($result['status']??'', ['supported','insufficient_source_support','uncertain','verification_unavailable','requires_source_verification'],true)){throw new \InvalidArgumentException('Invalid verification status');}
        if($result['status']==='supported' && empty($result['supporting_evidence'])){throw new \InvalidArgumentException('Missing verified source evidence');}
        $key=self::key($doc,$target);$old=$DB->get_record('studyquestai_source_support',['cachekey'=>$key]);
        $row=(object)['courseid'=>(int)$doc['courseid'],'documentid'=>(int)$doc['id'],'cachekey'=>$key,'targetkey'=>$target['learning_area_id'].'/'.$target['question_type'],'status'=>$result['status'],'leaseowner'=>'','leaseuntil'=>0,'payload'=>json_encode($result,JSON_THROW_ON_ERROR),'timecreated'=>$old?$old->timecreated:time(),'timemodified'=>time()];
        if($old){$row->id=$old->id;$DB->update_record('studyquestai_source_support',$row);}else{$DB->insert_record('studyquestai_source_support',$row);}
    }
}
