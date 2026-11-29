<?php
// local/studyquestai/db/install.php
// Safely ensures all plugin tables exist on fresh install (reconciled with install.xml & upgrade.php).
defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/upgrade.php');

function xmldb_local_studyquestai_install() {
    global $DB;

    $dbman = $DB->get_manager();

    // Existing table: studyquestai_folder
    $table = new xmldb_table('studyquestai_folder');
    $table->add_field('id',            XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
    $table->add_field('folderid',      XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $table->add_field('courseid',      XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
    $table->add_field('sectionid',     XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $table->add_field('contextid',     XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $table->add_field('ai_enabled',    XMLDB_TYPE_INTEGER, '1',  null, XMLDB_NOTNULL, null, 0);
    $table->add_field('quiz_id',       XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $table->add_field('document_id',   XMLDB_TYPE_INTEGER, '10', null, null,          null, null);
    $table->add_field('bank_status',   XMLDB_TYPE_CHAR,    '20', null, XMLDB_NOTNULL, null, 'idle');
    $table->add_field('latest_job_id', XMLDB_TYPE_CHAR,    '64', null, null,          null, null);
    $table->add_field('last_error',    XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $table->add_field('notes_url',     XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $table->add_field('pdf_url',       XMLDB_TYPE_TEXT,    null, null, null,          null, null);
    $table->add_field('timecreated',   XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $table->add_field('timemodified',  XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, 0);
    $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $table->add_index('folderid', XMLDB_INDEX_UNIQUE, ['folderid']);
    if (!$dbman->table_exists($table)) {
        $dbman->create_table($table);
    }

    // Existing table: studyquestai_optin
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

    // Step 6, Step 7, Step 8, Step 9A, Step 9B-9H, and Step 9I tables (guarded by table_exists so install.xml + install.php never conflict)
    foreach (array_merge(
        local_studyquestai_step6_tables(),
        local_studyquestai_step7_tables(),
        local_studyquestai_step8_tables(),
        local_studyquestai_step9a_tables(),
        local_studyquestai_step9b_tables(),
        local_studyquestai_step9i_tables()
    ) as $t) {
        if (!$dbman->table_exists($t)) {
            $dbman->create_table($t);
        }
    }

    return true;
}
