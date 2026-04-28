<?php
// local/studyquestai/db/install.xml  (use XMLDB editor to regenerate if needed)
// Below is the raw PHP install script instead — easier to maintain.
defined('MOODLE_INTERNAL') || die();

function xmldb_local_studyquestai_install() {
    global $DB;

    $dbman = $DB->get_manager();

    // Table: ai_folder_settings  (professor toggle state per folder)
    $table = new xmldb_table('studyquestai_folder');
    $table->add_field('id',         XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $table->add_field('folderid',   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $table->add_field('courseid',   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $table->add_field('sectionid',  XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $table->add_field('contextid',  XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $table->add_field('ai_enabled', XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 0);
    $table->add_field('quiz_id',    XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $table->add_field('notes_url',  XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $table->add_field('pdf_url',    XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $table->add_field('timecreated',XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $table->add_field('timemodified',XMLDB_TYPE_INTEGER,'10', null, XMLDB_NOTNULL, null, 0);
    $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $table->add_index('folderid', XMLDB_INDEX_UNIQUE, ['folderid']);

    if (!$dbman->table_exists($table)) {
        $dbman->create_table($table);
    }

    // Table: ai_student_optin  (per student per folder)
    $table2 = new xmldb_table('studyquestai_optin');
    $table2->add_field('id',       XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $table2->add_field('folderid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $table2->add_field('userid',   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $table2->add_field('optin',    XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 0);
    $table2->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $table2->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $table2->add_index('folder_user', XMLDB_INDEX_UNIQUE, ['folderid', 'userid']);

    if (!$dbman->table_exists($table2)) {
        $dbman->create_table($table2);
    }

    return true;
}
