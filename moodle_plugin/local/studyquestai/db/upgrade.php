<?php
/**
 * local/studyquestai/db/upgrade.php
 *
 * Upgrade script for StudyQuest AI — adds Step 6 Question Bank tables.
 * Preserves existing studyquestai_folder and studyquestai_optin tables and data.
 */
defined('MOODLE_INTERNAL') || die();

/**
 * Helper returning Step 6 table definitions shared by install.php and upgrade.php.
 *
 * @return xmldb_table[]
 */
function local_studyquestai_step6_tables(): array {
    $tables = [];

    // 1. studyquestai_documents
    $t = new xmldb_table('studyquestai_documents');
    $t->add_field('id',                  XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('courseid',            XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, null);
    $t->add_field('folderid',            XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('filename',            XMLDB_TYPE_CHAR,    '255', null, XMLDB_NOTNULL, null, null);
    $t->add_field('contenthash',         XMLDB_TYPE_CHAR,    '64',  null, XMLDB_NOTNULL, null, null);
    $t->add_field('filesize',            XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('doc_version',         XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 1);
    $t->add_field('parent_documentid',   XMLDB_TYPE_INTEGER, '10',  null, null,          null, null);
    $t->add_field('moodle_fileid',       XMLDB_TYPE_INTEGER, '10',  null, null,          null, null);
    $t->add_field('moodle_pathnamehash', XMLDB_TYPE_CHAR,    '40',  null, null,          null, null);
    $t->add_field('source_contextid',    XMLDB_TYPE_INTEGER, '10',  null, null,          null, null);
    $t->add_field('source_filearea',     XMLDB_TYPE_CHAR,    '50',  null, null,          null, null);
    $t->add_field('source_itemid',       XMLDB_TYPE_INTEGER, '10',  null, null,          null, null);
    $t->add_field('is_latest',           XMLDB_TYPE_INTEGER, '1',   null, XMLDB_NOTNULL, null, 1);
    $t->add_field('timecreated',         XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timemodified',        XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_index('course_hash', XMLDB_INDEX_UNIQUE, ['courseid', 'contenthash']);
    $t->add_index('course_folder', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'folderid']);
    $t->add_index('course_filename', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'filename']);
    $tables[] = $t;

    // 2. studyquestai_topics
    $t = new xmldb_table('studyquestai_topics');
    $t->add_field('id',             XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('courseid',       XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, null);
    $t->add_field('canonical_name', XMLDB_TYPE_CHAR,    '255', null, XMLDB_NOTNULL, null, null);
    $t->add_field('canonical_key',  XMLDB_TYPE_CHAR,    '255', null, XMLDB_NOTNULL, null, null);
    $t->add_field('parent_topicid', XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('level',          XMLDB_TYPE_CHAR,    '20',  null, XMLDB_NOTNULL, null, 'topic');
    $t->add_field('timecreated',    XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timemodified',   XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_index('course_level_parent_key', XMLDB_INDEX_UNIQUE, ['courseid', 'level', 'parent_topicid', 'canonical_key']);
    $t->add_index('courseid', XMLDB_INDEX_NOTUNIQUE, ['courseid']);
    $tables[] = $t;

    // 3. studyquestai_topic_aliases
    $t = new xmldb_table('studyquestai_topic_aliases');
    $t->add_field('id',             XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('courseid',       XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, null);
    $t->add_field('topicid',        XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, null);
    $t->add_field('level',          XMLDB_TYPE_CHAR,    '20',  null, XMLDB_NOTNULL, null, 'topic');
    $t->add_field('parent_topicid', XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('raw_label',      XMLDB_TYPE_CHAR,    '255', null, XMLDB_NOTNULL, null, null);
    $t->add_field('normalized_key', XMLDB_TYPE_CHAR,    '255', null, XMLDB_NOTNULL, null, null);
    $t->add_field('documentid',     XMLDB_TYPE_INTEGER, '10',  null, null,          null, null);
    $t->add_field('match_method',   XMLDB_TYPE_CHAR,    '50',  null, XMLDB_NOTNULL, null, 'created');
    $t->add_field('timecreated',    XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_topic', XMLDB_KEY_FOREIGN, ['topicid'], 'studyquestai_topics', ['id']);
    $t->add_index('course_level_parent_raw', XMLDB_INDEX_UNIQUE, ['courseid', 'level', 'parent_topicid', 'normalized_key']);
    $tables[] = $t;

    // 4. studyquestai_questions
    $t = new xmldb_table('studyquestai_questions');
    $t->add_field('id',                  XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('courseid',            XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('documentid',          XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('topicid',             XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $t->add_field('subtopicid',          XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $t->add_field('content_fingerprint', XMLDB_TYPE_CHAR,    '64', null, XMLDB_NOTNULL, null, null);
    $t->add_field('status',              XMLDB_TYPE_CHAR,    '20', null, XMLDB_NOTNULL, null, 'active');
    $t->add_field('current_versionid',   XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $t->add_field('was_selected',        XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('quality_score',       XMLDB_TYPE_NUMBER,  '5, 2', null, null,        null, null);
    $t->add_field('timecreated',         XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timemodified',        XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_document', XMLDB_KEY_FOREIGN, ['documentid'], 'studyquestai_documents', ['id']);
    $t->add_key('fk_topic', XMLDB_KEY_FOREIGN, ['topicid'], 'studyquestai_topics', ['id']);
    $t->add_key('fk_subtopic', XMLDB_KEY_FOREIGN, ['subtopicid'], 'studyquestai_topics', ['id']);
    $t->add_index('course_fingerprint', XMLDB_INDEX_UNIQUE, ['courseid', 'content_fingerprint']);
    $t->add_index('course_status', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'status']);
    $tables[] = $t;

    // 5. studyquestai_qversions
    $t = new xmldb_table('studyquestai_qversions');
    $t->add_field('id',                  XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('questionid',          XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, null);
    $t->add_field('version_num',         XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 1);
    $t->add_field('documentid',          XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('doc_version',         XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 1);
    $t->add_field('question_text',       XMLDB_TYPE_TEXT,    null,  null, XMLDB_NOTNULL, null, null);
    $t->add_field('options_json',        XMLDB_TYPE_TEXT,    null,  null, XMLDB_NOTNULL, null, null);
    $t->add_field('correct_index',       XMLDB_TYPE_INTEGER, '2',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('correct_answer_text', XMLDB_TYPE_TEXT,    null,  null, null,          null, null);
    $t->add_field('explanation',         XMLDB_TYPE_TEXT,    null,  null, null,          null, null);
    $t->add_field('topic_label',         XMLDB_TYPE_CHAR,    '255', null, null,          null, null);
    $t->add_field('subtopic_label',      XMLDB_TYPE_CHAR,    '255', null, null,          null, null);
    $t->add_field('raw_topic_label',     XMLDB_TYPE_CHAR,    '255', null, null,          null, null);
    $t->add_field('raw_subtopic_label',  XMLDB_TYPE_CHAR,    '255', null, null,          null, null);
    $t->add_field('question_type',       XMLDB_TYPE_CHAR,    '50',  null, null,          null, null);
    $t->add_field('difficulty',          XMLDB_TYPE_CHAR,    '20',  null, null,          null, null);
    $t->add_field('learning_objective',  XMLDB_TYPE_TEXT,    null,  null, null,          null, null);
    $t->add_field('chunk_id',            XMLDB_TYPE_CHAR,    '50',  null, null,          null, null);
    $t->add_field('source_pages_json',   XMLDB_TYPE_TEXT,    null,  null, null,          null, null);
    $t->add_field('quality_score',       XMLDB_TYPE_NUMBER,  '5, 2', null, null,         null, null);
    $t->add_field('timecreated',         XMLDB_TYPE_INTEGER, '10',  null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_question', XMLDB_KEY_FOREIGN, ['questionid'], 'studyquestai_questions', ['id']);
    $t->add_index('question_version', XMLDB_INDEX_UNIQUE, ['questionid', 'version_num']);
    $tables[] = $t;

    // 6. studyquestai_validation
    $t = new xmldb_table('studyquestai_validation');
    $t->add_field('id',                  XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('qversionid',          XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('decision',            XMLDB_TYPE_CHAR,    '20', null, XMLDB_NOTNULL, null, null);
    $t->add_field('reasoning',           XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $t->add_field('solved_index',        XMLDB_TYPE_INTEGER, '2',  null, null,          null, null);
    $t->add_field('quality_score',       XMLDB_TYPE_NUMBER,  '5, 2', null, null,        null, null);
    $t->add_field('repair_attempts',     XMLDB_TYPE_INTEGER, '5',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('issues_json',         XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $t->add_field('repair_history_json', XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $t->add_field('timecreated',         XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_qversion', XMLDB_KEY_FOREIGN, ['qversionid'], 'studyquestai_qversions', ['id']);
    $tables[] = $t;

    // 7. studyquestai_moodle_qmap
    $t = new xmldb_table('studyquestai_moodle_qmap');
    $t->add_field('id',                    XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('courseid',              XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('qversionid',            XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('moodle_questionid',     XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('moodle_qbankentryid',   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('moodle_version',        XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 1);
    $t->add_field('moodle_categoryid',     XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('moodle_answerids_json', XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $t->add_field('timecreated',           XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_qversion', XMLDB_KEY_FOREIGN_UNIQUE, ['qversionid'], 'studyquestai_qversions', ['id']);
    $t->add_index('moodle_qbankentry', XMLDB_INDEX_NOTUNIQUE, ['moodle_qbankentryid']);
    $t->add_index('moodle_questionid', XMLDB_INDEX_NOTUNIQUE, ['moodle_questionid']);
    $tables[] = $t;

    // 8. studyquestai_doc_questions
    $t = new xmldb_table('studyquestai_doc_questions');
    $t->add_field('id',                XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('documentid',        XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('questionid',        XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('qversionid',        XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('was_selected',      XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 0);
    $t->add_field('chunk_id',          XMLDB_TYPE_CHAR,    '50', null, null,          null, null);
    $t->add_field('source_pages_json', XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $t->add_field('timecreated',       XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_document', XMLDB_KEY_FOREIGN, ['documentid'], 'studyquestai_documents', ['id']);
    $t->add_key('fk_question', XMLDB_KEY_FOREIGN, ['questionid'], 'studyquestai_questions', ['id']);
    $t->add_key('fk_qversion', XMLDB_KEY_FOREIGN, ['qversionid'], 'studyquestai_qversions', ['id']);
    $t->add_index('doc_question_version', XMLDB_INDEX_UNIQUE, ['documentid', 'questionid', 'qversionid']);
    $tables[] = $t;

    return $tables;
}

/**
 * Helper returning Step 7 assessment table definitions shared by install.php and upgrade.php.
 *
 * @return xmldb_table[]
 */
function local_studyquestai_step7_tables(): array {
    $tables = [];

    // 1. studyquestai_assessments
    $t = new xmldb_table('studyquestai_assessments');
    $t->add_field('id',                XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('userid',            XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('courseid',          XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('folderid',          XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('documentid',        XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('doc_version',       XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 1);
    $t->add_field('quiz_id',           XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $t->add_field('quiz_cmid',         XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $t->add_field('assessment_type',   XMLDB_TYPE_CHAR,    '30', null, XMLDB_NOTNULL, null, 'diagnostic');
    $t->add_field('sequence_num',      XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 1);
    $t->add_field('status',            XMLDB_TYPE_CHAR,    '20', null, XMLDB_NOTNULL, null, 'preparing');
    $t->add_field('requested_count',   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 10);
    $t->add_field('actual_count',      XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('shortfall',         XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('bank_reused_count', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('generated_count',   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('history_status',    XMLDB_TYPE_CHAR,    '40', null, null,          null, null);
    $t->add_field('job_id',            XMLDB_TYPE_CHAR,    '64', null, null,          null, null);
    $t->add_field('error_message',     XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $t->add_field('timecreated',       XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timemodified',      XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_document', XMLDB_KEY_FOREIGN, ['documentid'], 'studyquestai_documents', ['id']);
    $t->add_index(
        'student_doc_assessment_uniq',
        XMLDB_INDEX_UNIQUE,
        ['userid', 'courseid', 'folderid', 'documentid', 'assessment_type', 'sequence_num']
    );
    $t->add_index('course_user_status', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'userid', 'status']);
    $t->add_index('quiz_cmid', XMLDB_INDEX_NOTUNIQUE, ['quiz_cmid']);
    $t->add_index('job_id', XMLDB_INDEX_NOTUNIQUE, ['job_id']);
    $tables[] = $t;

    // 2. studyquestai_assessment_questions
    $t = new xmldb_table('studyquestai_assessment_questions');
    $t->add_field('id',                XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('assessmentid',      XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('questionid',        XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('qversionid',        XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('moodle_questionid', XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $t->add_field('quiz_slot_id',      XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $t->add_field('slot_number',       XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 1);
    $t->add_field('timecreated',       XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_assessment', XMLDB_KEY_FOREIGN, ['assessmentid'], 'studyquestai_assessments', ['id']);
    $t->add_key('fk_question', XMLDB_KEY_FOREIGN, ['questionid'], 'studyquestai_questions', ['id']);
    $t->add_key('fk_qversion', XMLDB_KEY_FOREIGN, ['qversionid'], 'studyquestai_qversions', ['id']);
    $t->add_index('assessment_question_uniq', XMLDB_INDEX_UNIQUE, ['assessmentid', 'questionid']);
    $t->add_index('assessment_slot_uniq', XMLDB_INDEX_UNIQUE, ['assessmentid', 'slot_number']);
    $tables[] = $t;

    return $tables;
}

/**
 * Helper returning Step 8 student response table definition shared by install.php and upgrade.php.
 *
 * @return xmldb_table[]
 */
function local_studyquestai_step8_tables(): array {
    $tables = [];

    $t = new xmldb_table('studyquestai_responses');
    $t->add_field('id',                        XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('userid',                    XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('courseid',                  XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('assessmentid',              XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('folderid',                  XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('documentid',                XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('doc_version',               XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('quizid',                    XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('quizcmid',                  XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('quizattemptid',             XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('attempt_number',            XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, 1);
    $t->add_field('questionusageid',           XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('questionattemptid',         XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('slot_number',               XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('questionid',                XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('qversionid',                XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('version_num',               XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('moodle_questionid',         XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('topicid',                   XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('subtopicid',                XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('question_type',             XMLDB_TYPE_CHAR,    '50',     null, null,          null, null);
    $t->add_field('difficulty',                XMLDB_TYPE_CHAR,    '20',     null, null,          null, null);
    $t->add_field('learning_objective',        XMLDB_TYPE_TEXT,    null,     null, null,          null, null);
    $t->add_field('selected_index',            XMLDB_TYPE_INTEGER, '5',      null, null,          null, null);
    $t->add_field('canonical_answer_index',    XMLDB_TYPE_INTEGER, '5',      null, null,          null, null);
    $t->add_field('selected_answerid',         XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('selected_answer_text',      XMLDB_TYPE_TEXT,    null,     null, null,          null, null);
    $t->add_field('shuffle_order_json',        XMLDB_TYPE_TEXT,    null,     null, null,          null, null);
    $t->add_field('correct_answerid',          XMLDB_TYPE_INTEGER, '10',     null, null,          null, null);
    $t->add_field('correct_answer_text',       XMLDB_TYPE_TEXT,    null,     null, null,          null, null);
    $t->add_field('grading_state',             XMLDB_TYPE_CHAR,    '30',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('fraction',                  XMLDB_TYPE_NUMBER,  '10, 7',  null, null,          null, null);
    $t->add_field('awarded_marks',             XMLDB_TYPE_NUMBER,  '10, 5',  null, null,          null, null);
    $t->add_field('max_marks',                 XMLDB_TYPE_NUMBER,  '10, 5',  null, XMLDB_NOTNULL, null, '1.00000');
    $t->add_field('response_outcome',          XMLDB_TYPE_CHAR,    '20',     null, XMLDB_NOTNULL, null, null);
    $t->add_field('flagged',                   XMLDB_TYPE_INTEGER, '1',      null, XMLDB_NOTNULL, null, 0);
    $t->add_field('evidence_status',           XMLDB_TYPE_CHAR,    '20',     null, XMLDB_NOTNULL, null, 'excluded');
    $t->add_field('evidence_exclusion_reason', XMLDB_TYPE_CHAR,    '100',    null, null,          null, null);
    $t->add_field('submitted_at',              XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timecreated',               XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timemodified',              XMLDB_TYPE_INTEGER, '10',     null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary',       XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_assessment', XMLDB_KEY_FOREIGN, ['assessmentid'], 'studyquestai_assessments', ['id']);
    $t->add_key('fk_document',   XMLDB_KEY_FOREIGN, ['documentid'],   'studyquestai_documents',   ['id']);
    $t->add_key('fk_question',   XMLDB_KEY_FOREIGN, ['questionid'],   'studyquestai_questions',   ['id']);
    $t->add_key('fk_qversion',   XMLDB_KEY_FOREIGN, ['qversionid'],   'studyquestai_qversions',   ['id']);
    $t->add_key('fk_topic',      XMLDB_KEY_FOREIGN, ['topicid'],      'studyquestai_topics',      ['id']);
    $t->add_key('fk_subtopic',   XMLDB_KEY_FOREIGN, ['subtopicid'],   'studyquestai_topics',      ['id']);
    $t->add_index('questionattemptid_uniq', XMLDB_INDEX_UNIQUE,    ['questionattemptid']);
    $t->add_index('course_user',            XMLDB_INDEX_NOTUNIQUE, ['courseid', 'userid']);
    $t->add_index('course_topic_type',      XMLDB_INDEX_NOTUNIQUE, ['courseid', 'topicid', 'question_type']);
    $t->add_index('user_topic_subtopic',    XMLDB_INDEX_NOTUNIQUE, ['userid', 'courseid', 'topicid', 'subtopicid']);
    $t->add_index('course_qversion',        XMLDB_INDEX_NOTUNIQUE, ['courseid', 'qversionid']);
    $t->add_index('quizattempt_idx',        XMLDB_INDEX_NOTUNIQUE, ['quizattemptid']);
    $t->add_index('course_assessment',      XMLDB_INDEX_NOTUNIQUE, ['courseid', 'assessmentid']);
    $t->add_index('evidence_flag_idx',      XMLDB_INDEX_NOTUNIQUE, ['courseid', 'evidence_status', 'flagged']);
    $tables[] = $t;

    return $tables;
}

/**
 * Step 9A tables (reconciled with install.xml).
 */
function local_studyquestai_step9a_tables(): array {
    $tables = [];

    $t = new xmldb_table('studyquestai_review_cfg');
    $t->add_field('id',                   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('courseid',             XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $t->add_field('allow_attempt_review', XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 1);
    $t->add_field('show_correctness',     XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 1);
    $t->add_field('show_marks',           XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 1);
    $t->add_field('show_right_answer',    XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 1);
    $t->add_field('show_feedback',        XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 1);
    $t->add_field('investigation_mode',   XMLDB_TYPE_CHAR,    '20', null, XMLDB_NOTNULL, null, 'manual');
    $t->add_field('max_concurrent_jobs',  XMLDB_TYPE_INTEGER, '4',  null, XMLDB_NOTNULL, null, 2);
    $t->add_field('auto_retry_enabled',   XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 1);
    $t->add_field('max_retry_attempts',   XMLDB_TYPE_INTEGER, '4',  null, XMLDB_NOTNULL, null, 3);
    $t->add_field('daily_job_limit',      XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 50);
    $t->add_field('modifiedby',           XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $t->add_field('timecreated',          XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timemodified',         XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $t->add_index('courseid_uniq', XMLDB_INDEX_UNIQUE, ['courseid']);
    $tables[] = $t;

    return $tables;
}

/**
 * Step 9B-9H tables (reconciled with install.xml).
 *
 * @return xmldb_table[]
 */
function local_studyquestai_step9b_tables(): array {
    $tables = [];

    // 1. studyquestai_qreviews
    $t = new xmldb_table('studyquestai_qreviews');
    $t->add_field('id',                           XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('courseid',                     XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('questionid',                   XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('qversionid',                   XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('documentid',                   XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('doc_version',                  XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 1);
    $t->add_field('review_round',                 XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 1);
    $t->add_field('parent_qreviewid',             XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('review_status',                XMLDB_TYPE_CHAR,    '35',   null, XMLDB_NOTNULL, null, 'submitted');
    $t->add_field('challenge_count',              XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('distinct_student_count',       XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('reported_reasons_json',        XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('priority_score',               XMLDB_TYPE_NUMBER,  '8, 4', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('ai_job_id',                    XMLDB_TYPE_CHAR,    '64',   null, null,          null, null);
    $t->add_field('ai_verdict',                   XMLDB_TYPE_CHAR,    '20',   null, null,          null, null);
    $t->add_field('ai_defect_categories_json',    XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('ai_solved_indices_json',       XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('ai_original_key_assessment',   XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('ai_grounding_assessment',      XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('ai_justification',             XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('ai_source_excerpts_json',      XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('ai_proposed_resolution',       XMLDB_TYPE_CHAR,    '50',   null, null,          null, null);
    $t->add_field('ai_proposed_correction_json',  XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('ai_validation_result_json',    XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('ai_regrading_compatible',      XMLDB_TYPE_INTEGER, '1',    null, null,          null, null);
    $t->add_field('ai_confidence_note',           XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('ai_provider',                  XMLDB_TYPE_CHAR,    '50',   null, null,          null, null);
    $t->add_field('ai_model',                     XMLDB_TYPE_CHAR,    '100',  null, null,          null, null);
    $t->add_field('ai_reviewed_at',               XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('ai_error',                     XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('teacher_decision',             XMLDB_TYPE_CHAR,    '40',   null, null,          null, null);
    $t->add_field('teacher_userid',               XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('teacher_rationale',            XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('teacher_edited_json',          XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('teacher_decided_at',           XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('resolution_policy',            XMLDB_TYPE_CHAR,    '50',   null, null,          null, null);
    $t->add_field('accepted_answer_indices_json', XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('corrected_qversionid',         XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('replacement_questionid',       XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('replacement_qversionid',       XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('regrading_status',             XMLDB_TYPE_CHAR,    '30',   null, XMLDB_NOTNULL, null, 'not_needed');
    $t->add_field('affected_students_count',      XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('affected_attempts_count',      XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('regraded_attempts_count',      XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('deferred_attempts_count',      XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('regrade_summary_json',         XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('timecreated',                  XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timemodified',                 XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('resolved_at',                  XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_key('primary',     XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_question', XMLDB_KEY_FOREIGN, ['questionid'], 'studyquestai_questions', ['id']);
    $t->add_key('fk_qversion', XMLDB_KEY_FOREIGN, ['qversionid'], 'studyquestai_qversions', ['id']);
    $t->add_key('fk_document', XMLDB_KEY_FOREIGN, ['documentid'], 'studyquestai_documents', ['id']);
    $t->add_index('qver_doc_round_uniq', XMLDB_INDEX_UNIQUE,    ['courseid', 'qversionid', 'documentid', 'doc_version', 'review_round']);
    $t->add_index('course_status',       XMLDB_INDEX_NOTUNIQUE, ['courseid', 'review_status']);
    $t->add_index('ai_job_idx',          XMLDB_INDEX_NOTUNIQUE, ['ai_job_id']);
    $tables[] = $t;

    // 2. studyquestai_challenges
    $t = new xmldb_table('studyquestai_challenges');
    $t->add_field('id',                       XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('courseid',                 XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('userid',                   XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('assessmentid',             XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('folderid',                 XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('quizid',                   XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('quizattemptid',            XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('questionattemptid',        XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('slot_number',              XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('questionid',               XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('qversionid',               XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('moodle_questionid',        XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('documentid',               XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('doc_version',              XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, 1);
    $t->add_field('qreviewid',                XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('source_mode',              XMLDB_TYPE_CHAR,    '30',    null, XMLDB_NOTNULL, null, 'student_challenge');
    $t->add_field('challenge_reason',         XMLDB_TYPE_CHAR,    '50',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('student_explanation',      XMLDB_TYPE_TEXT,    null,    null, null,          null, null);
    $t->add_field('original_selected_index',  XMLDB_TYPE_INTEGER, '5',     null, null,          null, null);
    $t->add_field('original_canonical_index', XMLDB_TYPE_INTEGER, '5',     null, null,          null, null);
    $t->add_field('original_selected_text',   XMLDB_TYPE_TEXT,    null,    null, null,          null, null);
    $t->add_field('original_grading_state',   XMLDB_TYPE_CHAR,    '30',    null, null,          null, null);
    $t->add_field('original_fraction',        XMLDB_TYPE_NUMBER,  '10, 7', null, null,          null, null);
    $t->add_field('original_awarded_marks',   XMLDB_TYPE_NUMBER,  '10, 5', null, null,          null, null);
    $t->add_field('original_max_marks',       XMLDB_TYPE_NUMBER,  '10, 5', null, XMLDB_NOTNULL, null, '1.00000');
    $t->add_field('revised_fraction',         XMLDB_TYPE_NUMBER,  '10, 7', null, null,          null, null);
    $t->add_field('revised_awarded_marks',    XMLDB_TYPE_NUMBER,  '10, 5', null, null,          null, null);
    $t->add_field('original_flagged',         XMLDB_TYPE_INTEGER, '1',     null, XMLDB_NOTNULL, null, 0);
    $t->add_field('was_unanswered',           XMLDB_TYPE_INTEGER, '1',     null, XMLDB_NOTNULL, null, 0);
    $t->add_field('status',                   XMLDB_TYPE_CHAR,    '35',    null, XMLDB_NOTNULL, null, 'submitted');
    $t->add_field('resolution_note',          XMLDB_TYPE_TEXT,    null,    null, null,          null, null);
    $t->add_field('resolved_at',              XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('timecreated',              XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timemodified',             XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary',     XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_qreview',  XMLDB_KEY_FOREIGN, ['qreviewid'],  'studyquestai_qreviews',  ['id']);
    $t->add_key('fk_question', XMLDB_KEY_FOREIGN, ['questionid'], 'studyquestai_questions', ['id']);
    $t->add_key('fk_qversion', XMLDB_KEY_FOREIGN, ['qversionid'], 'studyquestai_qversions', ['id']);
    $t->add_key('fk_document', XMLDB_KEY_FOREIGN, ['documentid'], 'studyquestai_documents', ['id']);
    $t->add_index('user_qatt_uniq',     XMLDB_INDEX_UNIQUE,    ['userid', 'questionattemptid']);
    $t->add_index('course_user_status', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'userid', 'status']);
    $t->add_index('course_qreview',     XMLDB_INDEX_NOTUNIQUE, ['courseid', 'qreviewid']);
    $t->add_index('course_qver_doc',    XMLDB_INDEX_NOTUNIQUE, ['courseid', 'qversionid', 'documentid', 'doc_version']);
    $t->add_index('quizattempt_idx',    XMLDB_INDEX_NOTUNIQUE, ['quizattemptid']);
    $tables[] = $t;

    // 3. studyquestai_review_audit
    $t = new xmldb_table('studyquestai_review_audit');
    $t->add_field('id',                       XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('courseid',                 XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('qreviewid',                XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('challengeid',              XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('actor_userid',             XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, 0);
    $t->add_field('action',                   XMLDB_TYPE_CHAR,    '60',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('old_status',               XMLDB_TYPE_CHAR,    '40',    null, null,          null, null);
    $t->add_field('new_status',               XMLDB_TYPE_CHAR,    '40',    null, null,          null, null);
    $t->add_field('quizattemptid',            XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('questionattemptid',        XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('responseid',               XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('original_qversionid',      XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('new_qversionid',           XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('original_fraction',        XMLDB_TYPE_NUMBER,  '10, 7', null, null,          null, null);
    $t->add_field('new_fraction',             XMLDB_TYPE_NUMBER,  '10, 7', null, null,          null, null);
    $t->add_field('original_evidence_status', XMLDB_TYPE_CHAR,    '20',    null, null,          null, null);
    $t->add_field('new_evidence_status',      XMLDB_TYPE_CHAR,    '20',    null, null,          null, null);
    $t->add_field('details_json',             XMLDB_TYPE_TEXT,    null,    null, null,          null, null);
    $t->add_field('timecreated',              XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary',    XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_qreview', XMLDB_KEY_FOREIGN, ['qreviewid'], 'studyquestai_qreviews', ['id']);
    $t->add_index('course_qreview', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'qreviewid']);
    $t->add_index('challenge_idx',  XMLDB_INDEX_NOTUNIQUE, ['challengeid']);
    $t->add_index('action_time',    XMLDB_INDEX_NOTUNIQUE, ['courseid', 'action', 'timecreated']);
    $tables[] = $t;

    // 4. studyquestai_regrade_items
    $t = new xmldb_table('studyquestai_regrade_items');
    $t->add_field('id',                         XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('qreviewid',                  XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('courseid',                   XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('userid',                     XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('assessmentid',               XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('quizid',                     XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('quizattemptid',              XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('questionusageid',            XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('questionattemptid',          XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('slot_number',                XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('responseid',                 XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('original_qversionid',        XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('original_moodle_questionid', XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('original_grading_state',     XMLDB_TYPE_CHAR,    '30',    null, null,          null, null);
    $t->add_field('original_fraction',          XMLDB_TYPE_NUMBER,  '10, 7', null, null,          null, null);
    $t->add_field('original_awarded_marks',     XMLDB_TYPE_NUMBER,  '10, 5', null, null,          null, null);
    $t->add_field('original_max_marks',         XMLDB_TYPE_NUMBER,  '10, 5', null, XMLDB_NOTNULL, null, '1.00000');
    $t->add_field('original_evidence_status',   XMLDB_TYPE_CHAR,    '20',    null, null,          null, null);
    $t->add_field('applied_qversionid',         XMLDB_TYPE_INTEGER, '10',    null, null,          null, null);
    $t->add_field('new_grading_state',          XMLDB_TYPE_CHAR,    '30',    null, null,          null, null);
    $t->add_field('new_fraction',               XMLDB_TYPE_NUMBER,  '10, 7', null, null,          null, null);
    $t->add_field('new_awarded_marks',          XMLDB_TYPE_NUMBER,  '10, 5', null, null,          null, null);
    $t->add_field('new_max_marks',              XMLDB_TYPE_NUMBER,  '10, 5', null, null,          null, null);
    $t->add_field('new_evidence_status',        XMLDB_TYPE_CHAR,    '20',    null, null,          null, null);
    $t->add_field('resolution_policy',          XMLDB_TYPE_CHAR,    '50',    null, XMLDB_NOTNULL, null, null);
    $t->add_field('status',                     XMLDB_TYPE_CHAR,    '35',    null, XMLDB_NOTNULL, null, 'pending');
    $t->add_field('note',                       XMLDB_TYPE_TEXT,    null,    null, null,          null, null);
    $t->add_field('attempt_was_active',         XMLDB_TYPE_INTEGER, '1',     null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timecreated',                XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timemodified',               XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary',    XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_qreview', XMLDB_KEY_FOREIGN, ['qreviewid'], 'studyquestai_qreviews', ['id']);
    $t->add_index('qreview_qatt_uniq', XMLDB_INDEX_UNIQUE,    ['qreviewid', 'questionattemptid']);
    $t->add_index('course_status',     XMLDB_INDEX_NOTUNIQUE, ['courseid', 'status']);
    $t->add_index('quizattempt_idx',   XMLDB_INDEX_NOTUNIQUE, ['quizattemptid']);
    $t->add_index('response_idx',      XMLDB_INDEX_NOTUNIQUE, ['responseid']);
    $tables[] = $t;

    return $tables;
}

/**
 * Step 9I tables (reconciled with install.xml).
 *
 * @return xmldb_table[]
 */
function local_studyquestai_step9i_tables(): array {
    $tables = [];

    $t = new xmldb_table('studyquestai_inv_jobs');
    $t->add_field('id',                 XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $t->add_field('job_uid',            XMLDB_TYPE_CHAR,    '64',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('courseid',           XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('qreviewid',          XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('review_round',       XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 1);
    $t->add_field('qversionid',         XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('documentid',         XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, null);
    $t->add_field('doc_version',        XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 1);
    $t->add_field('priority_score',     XMLDB_TYPE_NUMBER,  '8, 4', null, XMLDB_NOTNULL, null, 0);
    $t->add_field('review_timecreated', XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('job_status',         XMLDB_TYPE_CHAR,    '30',   null, XMLDB_NOTNULL, null, 'queued');
    $t->add_field('trigger_source',     XMLDB_TYPE_CHAR,    '40',   null, XMLDB_NOTNULL, null, 'manual_single');
    $t->add_field('requested_by',       XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('attempt_count',      XMLDB_TYPE_INTEGER, '4',    null, XMLDB_NOTNULL, null, 0);
    $t->add_field('max_attempts',       XMLDB_TYPE_INTEGER, '4',    null, XMLDB_NOTNULL, null, 3);
    $t->add_field('next_retry_at',      XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('lease_owner',        XMLDB_TYPE_CHAR,    '64',   null, null,          null, null);
    $t->add_field('lease_expires_at',   XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('backend_job_id',     XMLDB_TYPE_CHAR,    '64',   null, null,          null, null);
    $t->add_field('last_error',         XMLDB_TYPE_TEXT,    null,   null, null,          null, null);
    $t->add_field('error_category',     XMLDB_TYPE_CHAR,    '30',   null, null,          null, null);
    $t->add_field('ai_provider',        XMLDB_TYPE_CHAR,    '50',   null, null,          null, null);
    $t->add_field('ai_model',           XMLDB_TYPE_CHAR,    '100',  null, null,          null, null);
    $t->add_field('callback_synced',    XMLDB_TYPE_INTEGER, '1',    null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timecreated',        XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_field('timestarted',        XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('timecompleted',      XMLDB_TYPE_INTEGER, '10',   null, null,          null, null);
    $t->add_field('timemodified',       XMLDB_TYPE_INTEGER, '10',   null, XMLDB_NOTNULL, null, 0);
    $t->add_key('primary',    XMLDB_KEY_PRIMARY, ['id']);
    $t->add_key('fk_qreview', XMLDB_KEY_FOREIGN, ['qreviewid'], 'studyquestai_qreviews', ['id']);
    $t->add_index('job_uid_uniq',       XMLDB_INDEX_UNIQUE,    ['job_uid']);
    $t->add_index('course_status_prio', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'job_status', 'priority_score']);
    $t->add_index('qreview_status_idx', XMLDB_INDEX_NOTUNIQUE, ['qreviewid', 'job_status']);
    $t->add_index('retry_due_idx',      XMLDB_INDEX_NOTUNIQUE, ['job_status', 'next_retry_at']);
    $tables[] = $t;

    return $tables;
}

function xmldb_local_studyquestai_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2024010200) {
        foreach (local_studyquestai_step6_tables() as $table) {
            if (!$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }
        upgrade_plugin_savepoint(true, 2024010200, 'local', 'studyquestai');
    }

    if ($oldversion < 2024010201) {
        $table = new xmldb_table('studyquestai_topics');
        $field = new xmldb_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0, 'timecreated');
        if ($dbman->table_exists($table) && !$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2024010201, 'local', 'studyquestai');
    }

    if ($oldversion < 2024010300) {
        // 1. Extend studyquestai_folder safely without losing any rows.
        $folder_table = new xmldb_table('studyquestai_folder');
        $new_fields = [
            new xmldb_field('document_id',   XMLDB_TYPE_INTEGER, '10', null, null,          null, null,   'quiz_id'),
            new xmldb_field('bank_status',   XMLDB_TYPE_CHAR,    '20', null, XMLDB_NOTNULL, null, 'idle', 'document_id'),
            new xmldb_field('latest_job_id', XMLDB_TYPE_CHAR,    '64', null, null,          null, null,   'bank_status'),
            new xmldb_field('last_error',    XMLDB_TYPE_TEXT,    null, null, null,          null, null,   'latest_job_id'),
        ];
        foreach ($new_fields as $field) {
            if ($dbman->table_exists($folder_table) && !$dbman->field_exists($folder_table, $field)) {
                $dbman->add_field($folder_table, $field);
            }
        }

        // 2. Create Step 7 tables.
        foreach (local_studyquestai_step7_tables() as $table) {
            if (!$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }

        // 3. Backfill bank_status and document_id for existing folders that already have documents.
        $folders = $DB->get_records('studyquestai_folder');
        foreach ($folders as $f) {
            $docs = $DB->get_records(
                'studyquestai_documents',
                ['courseid' => $f->courseid, 'folderid' => $f->folderid, 'is_latest' => 1],
                'doc_version DESC, id DESC',
                '*',
                0,
                1
            );
            $doc = $docs ? reset($docs) : null;
            $upd = new stdClass();
            $upd->id = $f->id;
            if ($doc) {
                $upd->document_id = $doc->id;
                $upd->bank_status = 'ready';
            } else if (!empty($f->ai_enabled) && !empty($f->quiz_id)) {
                $upd->bank_status = 'legacy_quiz_only';
            } else {
                $upd->bank_status = 'idle';
            }
            $DB->update_record('studyquestai_folder', $upd);
        }

        upgrade_plugin_savepoint(true, 2024010300, 'local', 'studyquestai');
    }

    if ($oldversion < 2024010400) {
        foreach (local_studyquestai_step8_tables() as $table) {
            if (!$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }
        upgrade_plugin_savepoint(true, 2024010400, 'local', 'studyquestai');
    }

    if ($oldversion < 2024010500) {
        foreach (local_studyquestai_step9a_tables() as $table) {
            if (!$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }
        upgrade_plugin_savepoint(true, 2024010500, 'local', 'studyquestai');
    }

    if ($oldversion < 2024010600) {
        // 1. Extend studyquestai_doc_questions safely with per-document quarantine status.
        $docq_table = new xmldb_table('studyquestai_doc_questions');
        $docq_fields = [
            new xmldb_field('assoc_status',      XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'active', 'source_pages_json'),
            new xmldb_field('quarantine_reason', XMLDB_TYPE_TEXT, null, null, null,          null, null,     'assoc_status'),
        ];
        foreach ($docq_fields as $field) {
            if ($dbman->table_exists($docq_table) && !$dbman->field_exists($docq_table, $field)) {
                $dbman->add_field($docq_table, $field);
            }
        }

        // 2. Extend studyquestai_responses safely (all nullable fields; existing Course 2 rows untouched).
        $resp_table = new xmldb_table('studyquestai_responses');
        $resp_fields = [
            new xmldb_field('original_qversionid',    XMLDB_TYPE_INTEGER, '10',    null, null, null, null, 'timemodified'),
            new xmldb_field('original_grading_state', XMLDB_TYPE_CHAR,    '30',    null, null, null, null, 'original_qversionid'),
            new xmldb_field('original_fraction',      XMLDB_TYPE_NUMBER,  '10, 7', null, null, null, null, 'original_grading_state'),
            new xmldb_field('original_awarded_marks', XMLDB_TYPE_NUMBER,  '10, 5', null, null, null, null, 'original_fraction'),
            new xmldb_field('challenge_status',       XMLDB_TYPE_CHAR,    '30',    null, null, null, null, 'original_awarded_marks'),
            new xmldb_field('resolution_status',      XMLDB_TYPE_CHAR,    '40',    null, null, null, null, 'challenge_status'),
            new xmldb_field('active_qreviewid',       XMLDB_TYPE_INTEGER, '10',    null, null, null, null, 'resolution_status'),
            new xmldb_field('synced_from_review_at',  XMLDB_TYPE_INTEGER, '10',    null, null, null, null, 'active_qreviewid'),
        ];
        foreach ($resp_fields as $field) {
            if ($dbman->table_exists($resp_table) && !$dbman->field_exists($resp_table, $field)) {
                $dbman->add_field($resp_table, $field);
            }
        }

        // 3. Create Step 9B-9H tables.
        foreach (local_studyquestai_step9b_tables() as $table) {
            if (!$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }

        upgrade_plugin_savepoint(true, 2024010600, 'local', 'studyquestai');
    }

    if ($oldversion < 2024010700) {
        // 1. Extend studyquestai_review_cfg with Step 9I automatic/queue investigation settings.
        $cfg_table = new xmldb_table('studyquestai_review_cfg');
        $cfg_fields = [
            new xmldb_field('investigation_mode',  XMLDB_TYPE_CHAR,    '20', null, XMLDB_NOTNULL, null, 'manual', 'show_feedback'),
            new xmldb_field('max_concurrent_jobs', XMLDB_TYPE_INTEGER, '4',  null, XMLDB_NOTNULL, null, 2,        'investigation_mode'),
            new xmldb_field('auto_retry_enabled',  XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 1,        'max_concurrent_jobs'),
            new xmldb_field('max_retry_attempts',  XMLDB_TYPE_INTEGER, '4',  null, XMLDB_NOTNULL, null, 3,        'auto_retry_enabled'),
            new xmldb_field('daily_job_limit',     XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 50,       'max_retry_attempts'),
        ];
        foreach ($cfg_fields as $field) {
            if ($dbman->table_exists($cfg_table) && !$dbman->field_exists($cfg_table, $field)) {
                $dbman->add_field($cfg_table, $field);
            }
        }

        // 2. Make studyquestai_review_audit.qreviewid nullable for course-level system audit logs (e.g. reconciliation).
        $audit_table = new xmldb_table('studyquestai_review_audit');
        if ($dbman->table_exists($audit_table)) {
            $idx_cq = new xmldb_index('course_qreview', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'qreviewid']);
            if ($dbman->index_exists($audit_table, $idx_cq)) {
                $dbman->drop_index($audit_table, $idx_cq);
            }
            $fk_qrev = new xmldb_key('fk_qreview', XMLDB_KEY_FOREIGN, ['qreviewid'], 'studyquestai_qreviews', ['id']);
            $dbman->drop_key($audit_table, $fk_qrev);
            $qrev_field = new xmldb_field('qreviewid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'courseid');
            $dbman->change_field_notnull($audit_table, $qrev_field);
            $dbman->add_key($audit_table, $fk_qrev);
            $dbman->add_index($audit_table, $idx_cq);
        }

        // 3. Create Step 9I persistent investigation queue table.
        foreach (local_studyquestai_step9i_tables() as $table) {
            if (!$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }

        upgrade_plugin_savepoint(true, 2024010700, 'local', 'studyquestai');
    }

    if ($oldversion < 2026112900) {
        // Load the same XMLDB definitions used by clean installation.
        $file = new xmldb_file(__DIR__ . '/install.xml');
        if (!$file->loadXMLStructure()) { throw new moodle_exception('ddlxmlfileerror'); }
        foreach ($file->getStructure()->getTables() as $table) {
            if (strpos($table->getName(), 'studyquestai_mastery') === 0 && !$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }
        upgrade_plugin_savepoint(true, 2026112900, 'local', 'studyquestai');
    }

    if ($oldversion < 2026112901) {
        $file = new xmldb_file(__DIR__ . '/install.xml');
        if (!$file->loadXMLStructure()) { throw new moodle_exception('ddlxmlfileerror'); }
        foreach ($file->getStructure()->getTables() as $table) {
            if ($table->getName() === 'studyquestai_recommendations' && !$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }
        upgrade_plugin_savepoint(true, 2026112901, 'local', 'studyquestai');
    }

    if ($oldversion < 2026112902) {
        $file = new xmldb_file(__DIR__ . '/install.xml');
        if (!$file->loadXMLStructure()) { throw new moodle_exception('ddlxmlfileerror'); }
        foreach ($file->getStructure()->getTables() as $table) {
            if (in_array($table->getName(), ['studyquestai_source_support','studyquestai_adaptive_jobs']) && !$dbman->table_exists($table)) {
                $dbman->create_table($table);
            }
        }
        upgrade_plugin_savepoint(true, 2026112902, 'local', 'studyquestai');
    }

    return true;
}
