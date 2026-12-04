<?php
namespace local_studyquestai\privacy;
defined('MOODLE_INTERNAL') || die();
use core_privacy\local\metadata\collection;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\writer;
/** Privacy lifecycle for Step 10–12 derived data (earlier services retain their existing lifecycle). */
class provider implements \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider, \core_privacy\local\request\core_userlist_provider {
    private const TABLES=['studyquestai_mastery','studyquestai_mastery_state','studyquestai_mastery_history','studyquestai_recommendations','studyquestai_adaptive_jobs'];
    public static function get_metadata(collection $items): collection {
        foreach (self::TABLES as $t) {
            $fields=['userid'=>'masteryprivacy:userid','courseid'=>'masteryprivacy:courseid','payload'=>'masteryprivacy:payload',
                'timecreated'=>'masteryprivacy:timecreated','timemodified'=>'masteryprivacy:timemodified'];
            if ($t==='studyquestai_recommendations') {
                $fields+=['documentid'=>'recommendationprivacy:documentid','requested_questions'=>'recommendationprivacy:questions',
                    'workflow_status'=>'recommendationprivacy:workflow'];
            }
            if($t==='studyquestai_adaptive_jobs'){$fields+=['documentid'=>'recommendationprivacy:documentid','requested_questions'=>'recommendationprivacy:questions','status'=>'recommendationprivacy:workflow','intentkey'=>'adaptiveprivacy:intent'];$fields['payload']='adaptiveprivacy:payload';}
            $items->add_database_table($t,$fields,'masteryprivacy');
        }
        return $items;
    }
    public static function get_contexts_for_userid(int $userid): contextlist {
        $list=new contextlist();
        foreach (self::TABLES as $t) { $list->add_from_sql("SELECT c.id FROM {context} c JOIN {{$t}} m ON m.courseid=c.instanceid WHERE c.contextlevel=:level AND m.userid=:uid",['level'=>CONTEXT_COURSE,'uid'=>$userid]); }
        return $list;
    }
    public static function get_users_in_context(userlist $userlist) {
        $c=$userlist->get_context(); if ($c->contextlevel!==CONTEXT_COURSE) { return; }
        foreach (self::TABLES as $t) { $userlist->add_from_sql('userid',"SELECT userid FROM {{$t}} WHERE courseid=?",[$c->instanceid]); }
    }
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist->get_contexts() as $c) {
            if ($c->contextlevel!==CONTEXT_COURSE) { continue; }
            foreach (self::TABLES as $t) {
                $rows=array_values($DB->get_records($t,['userid'=>$contextlist->get_user()->id,'courseid'=>$c->instanceid]));
                if($t==='studyquestai_adaptive_jobs'){foreach($rows as $row){$payload=json_decode($row->payload,true);unset($payload['accepted_checkpoint'],$payload['audit']);$row->payload=json_encode($payload);}}
                writer::with_context($c)->export_data(['StudyQuest AI',$t],(object)['records'=>$rows]);
            }
        }
    }
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context->contextlevel!==CONTEXT_COURSE) { return; }
        foreach (self::TABLES as $t) { $DB->delete_records($t,['courseid'=>$context->instanceid]); }
    }
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist->get_contexts() as $c) {
            if ($c->contextlevel!==CONTEXT_COURSE) { continue; }
            foreach (self::TABLES as $t) { $DB->delete_records($t,['courseid'=>$c->instanceid,'userid'=>$contextlist->get_user()->id]); }
        }
    }
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        $c=$userlist->get_context();$users=$userlist->get_userids();
        if ($c->contextlevel!==CONTEXT_COURSE || !$users) { return; }
        [$sql,$params]=$DB->get_in_or_equal($users,SQL_PARAMS_NAMED);
        foreach (self::TABLES as $t) { $DB->delete_records_select($t,"courseid=:courseid AND userid $sql",['courseid'=>$c->instanceid]+$params); }
    }
}
