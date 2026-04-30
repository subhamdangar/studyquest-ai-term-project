<?php
// local/studyquestai/lib.php
defined('MOODLE_INTERNAL') || die();

define('STUDYQUESTAI_FLASK_URL',  getenv('STUDYQUESTAI_FLASK_URL')  ?: 'http://studyquest_ai:5001');
define('STUDYQUESTAI_MOODLE_URL', 'http://127.0.0.1:80');  // internal Docker URL
define('STUDYQUESTAI_ADMIN_USER', getenv('MOODLE_USER') ?: 'admin');
define('STUDYQUESTAI_ADMIN_PASS', getenv('MOODLE_PASS') ?: '');

/**
 * Get a Moodle WS token for the admin account using login/token.php.
 * No manual token setup required — works out of the box.
 */
function studyquestai_get_admin_ws_token(): ?string {
    $ch = curl_init(STUDYQUESTAI_MOODLE_URL . '/login/token.php');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'username' => STUDYQUESTAI_ADMIN_USER,
            'password' => STUDYQUESTAI_ADMIN_PASS,
            'service'  => 'moodle_mobile_app',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    if (!$response) return null;
    $data = json_decode($response, true);
    return $data['token'] ?? null;
}

/**
 * Inject the AI toggle into every folder module view.
 * Hook: mod_folder rendered → we inject via after_config or renderer override.
 * We use local plugin's page hook instead.
 */
function local_studyquestai_before_footer() {
    global $PAGE, $DB, $USER, $OUTPUT;

    // Only act on folder module pages
    if ($PAGE->pagetype !== 'mod-folder-view') {
        return '';
    }

    $cm      = $PAGE->cm;
    $course  = $PAGE->course;
    $context = $PAGE->context;

    $is_teacher = has_capability('mod/folder:managefiles', $context);
    $is_student = !$is_teacher && has_capability('mod/folder:view', $context);

    // Fetch or create folder AI record
    $record = $DB->get_record('studyquestai_folder', ['folderid' => $cm->id]);

    ob_start();

    if ($is_teacher) {
        $enabled   = $record ? (bool)$record->ai_enabled : false;
        $toggle_id = 'sqai_toggle_' . $cm->id;
        ?>
        <div id="studyquestai-panel" style="
            background:#f0f7ff; border:2px solid #0073aa; border-radius:10px;
            padding:20px; margin:20px 0; font-family:sans-serif;">
            <h4 style="margin:0 0 10px 0;">🤖 StudyQuest AI</h4>
            <label style="display:flex;align-items:center;gap:12px;cursor:pointer;">
                <div style="position:relative;display:inline-block;width:52px;height:28px;">
                    <input type="checkbox" id="<?= $toggle_id ?>"
                           <?= $enabled ? 'checked' : '' ?>
                           style="opacity:0;width:0;height:0;"
                           onchange="sqaiToggle(this)">
                    <span id="<?= $toggle_id ?>_slider" style="
                        position:absolute;cursor:pointer;top:0;left:0;right:0;bottom:0;
                        background:<?= $enabled ? '#0073aa' : '#ccc' ?>;
                        border-radius:28px;transition:.3s;">
                        <span style="
                            position:absolute;height:22px;width:22px;left:<?= $enabled ? '26px' : '3px' ?>;
                            bottom:3px;background:white;border-radius:50%;transition:.3s;"
                            id="<?= $toggle_id ?>_knob"></span>
                    </span>
                </div>
                <span id="<?= $toggle_id ?>_label" style="font-size:15px;font-weight:600;">
                    <?= $enabled ? 'AI ON' : 'AI OFF' ?>
                </span>
            </label>
            <p style="color:#555;font-size:13px;margin:10px 0 0 0;">
                When ON, StudyQuest AI will generate study notes and an MCQ quiz from the PDF in this folder.
            </p>
            <div id="sqai_status_<?= $cm->id ?>" style="margin-top:12px;font-size:14px;color:#333;"></div>

            <?php
            // Show preview links to professor when AI is enabled
            if ($enabled && $record) {
                $fs             = get_file_storage();
                $course_context = context_course::instance($course->id);

                $notes_file = $fs->get_file($course_context->id, 'local_studyquestai', 'notes',
                                             $cm->id, '/', 'AI_Study_Notes.pdf');
                if (!$notes_file) {
                    $notes_file = $fs->get_file($course_context->id, 'local_studyquestai', 'notes',
                                                 $cm->id, '/', 'AI_Study_Notes.md');
                }

                if ($notes_file || $record->quiz_id) {
                    echo '<div style="margin-top:14px;padding-top:12px;border-top:1px solid #c5d9e8;">';
                    echo '<p style="margin:0 0 8px 0;font-size:12px;color:#555;font-weight:600;">PREVIEW AI CONTENT</p>';

                    if ($notes_file) {
                        $notes_url = moodle_url::make_pluginfile_url(
                            $course_context->id, 'local_studyquestai', 'notes',
                            $cm->id, '/', $notes_file->get_filename()
                        );
                        echo '<p style="margin:4px 0;"><a href="' . $notes_url . '" target="_blank"
                                style="font-size:13px;color:#0073aa;">📄 Preview AI Study Notes</a></p>';
                    }

                    if ($record->quiz_id) {
                        $quiz_url = new moodle_url('/mod/quiz/view.php', ['id' => $record->quiz_id]);
                        echo '<p style="margin:4px 0;"><a href="' . $quiz_url . '" target="_blank"
                                style="font-size:13px;color:#0073aa;">📝 Preview AI Quiz</a></p>';
                    }

                    echo '</div>';
                }
            }
            ?>

            <div style="margin-top:12px;">
                <a href="<?= new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course->id]) ?>"
                   style="font-size:13px;color:#0073aa;">📊 View Student Analytics</a>
            </div>
        </div>

        <script>
        function sqaiToggle(checkbox) {
            const cmid     = <?= $cm->id ?>;
            const courseid = <?= $course->id ?>;
            const enabled  = checkbox.checked;
            const sliderId = 'sqai_toggle_' + cmid + '_slider';
            const knobId   = 'sqai_toggle_' + cmid + '_knob';
            const labelId  = 'sqai_toggle_' + cmid + '_label';
            const statusId = 'sqai_status_' + cmid;

            document.getElementById(sliderId).style.background = enabled ? '#0073aa' : '#ccc';
            document.getElementById(knobId).style.left         = enabled ? '26px' : '3px';
            document.getElementById(labelId).textContent       = enabled ? 'AI ON' : 'AI OFF';
            document.getElementById(statusId).textContent      = enabled
                ? '⏳ Generating AI content… (30–60 sec)' : '';

            fetch('<?= new moodle_url('/local/studyquestai/ajax_toggle.php') ?>?sesskey=<?= sesskey() ?>', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({
                    folder_id: cmid,
                    course_id: courseid,
                    enabled: enabled
                })
            })
            .then(r => r.json())
            .then(data => {
                if (data.status === 'ok') {
                    document.getElementById(statusId).textContent =
                        enabled ? '✅ AI content generated successfully!' : '✅ AI disabled.';
                } else {
                    document.getElementById(statusId).textContent =
                        '❌ Error: ' + (data.error || 'Unknown error');
                }
            })
            .catch(err => {
                document.getElementById(statusId).textContent = '❌ Network error: ' + err;
            });
        }
        </script>
        <?php
    } elseif ($is_student) {
        if (!$record || !$record->ai_enabled) {
            return ob_get_clean(); // AI not enabled for this folder
        }

        $optin_record = $DB->get_record('studyquestai_optin',
            ['folderid' => $cm->id, 'userid' => $USER->id]);
        // null = never decided, 1 = opted in, 0 = opted out
        $opted_in = ($optin_record !== false) ? (int)$optin_record->optin : null;
        ?>
        <div id="studyquestai-student-panel" style="
            background:#fff8e1; border:2px solid #ffa000; border-radius:10px;
            padding:20px; margin:20px 0; font-family:sans-serif;">
            <h4 style="margin:0 0 10px 0;">🤖 AI-Generated Content Available</h4>

            <?php if ($opted_in === 1): ?>
                <!-- Already opted in: show content directly, no buttons -->
                <?php local_studyquestai_render_student_content($record); ?>

            <?php elseif ($opted_in === 0): ?>
                <!-- Opted out: show message + allow change of mind -->
                <p style="margin:0 0 12px 0;font-size:14px;color:#777;">
                    You chose not to view AI-generated content for this folder.
                </p>
                <button onclick="sqaiOptin(<?= $cm->id ?>, true)" style="
                    padding:8px 20px;background:#0073aa;color:white;border:none;
                    border-radius:6px;cursor:pointer;font-size:14px;">
                    Changed your mind? View AI content
                </button>
                <div id="sqai_student_content_<?= $cm->id ?>" style="margin-top:16px;"></div>

            <?php else: ?>
                <!-- First visit: show opt-in prompt -->
                <p style="margin:0 0 12px 0;font-size:14px;">
                    Your professor has enabled AI-generated study notes and a quiz for this folder.
                    Would you like to view them?
                </p>
                <div style="display:flex;gap:12px;">
                    <button onclick="sqaiOptin(<?= $cm->id ?>, true)" style="
                        padding:8px 20px;background:#0073aa;color:white;border:none;
                        border-radius:6px;cursor:pointer;font-size:14px;">
                        ✅ Yes, show me
                    </button>
                    <button onclick="sqaiOptin(<?= $cm->id ?>, false)" style="
                        padding:8px 20px;background:#aaa;color:white;border:none;
                        border-radius:6px;cursor:pointer;font-size:14px;">
                        ❌ No thanks
                    </button>
                </div>
                <div id="sqai_student_content_<?= $cm->id ?>" style="margin-top:16px;"></div>

            <?php endif; ?>
        </div>

        <script>
        function sqaiOptin(cmid, choice) {
            fetch('<?= new moodle_url('/local/studyquestai/ajax_optin.php') ?>?sesskey=<?= sesskey() ?>', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({ folder_id: cmid, optin: choice })
            })
            .then(r => r.json())
            .then(data => {
                if (choice && data.notes_url) {
                    // Replace the whole panel content with just the links
                    document.getElementById('studyquestai-student-panel').innerHTML =
                        '<h4 style="margin:0 0 10px 0;">🤖 AI-Generated Content</h4>' +
                        '<p><a href="' + data.notes_url + '" target="_blank">📄 Open AI Study Notes</a></p>' +
                        (data.quiz_url
                            ? '<p><a href="' + data.quiz_url + '" target="_blank">📝 Attempt AI Quiz</a></p>'
                            : '');
                } else {
                    document.getElementById('studyquestai-student-panel').innerHTML =
                        '<h4 style="margin:0 0 10px 0;">🤖 AI-Generated Content</h4>' +
                        '<p style="color:#888;font-size:14px;">You chose not to view AI content. Reload the page if you change your mind.</p>';
                }
            });
        }
        </script>
        <?php
    }

    return ob_get_clean();
}

function local_studyquestai_render_student_content($record) {
    // Notes are stored in the plugin's own file area (local_studyquestai/notes)
    // so they never appear in the folder's file listing.
    $fs             = get_file_storage();
    $course_context = context_course::instance($record->courseid);

    $notes_file = $fs->get_file($course_context->id, 'local_studyquestai', 'notes',
                                 $record->folderid, '/', 'AI_Study_Notes.pdf');
    if (!$notes_file) {
        $notes_file = $fs->get_file($course_context->id, 'local_studyquestai', 'notes',
                                     $record->folderid, '/', 'AI_Study_Notes.md');
    }

    if ($notes_file) {
        $notes_url = moodle_url::make_pluginfile_url(
            $course_context->id, 'local_studyquestai', 'notes',
            $record->folderid, '/', $notes_file->get_filename()
        );
        echo '<p><a href="' . $notes_url . '" target="_blank">📄 Open AI Study Notes</a></p>';
    }

    if ($record->quiz_id) {
        $quiz_url = new moodle_url('/mod/quiz/view.php', ['id' => $record->quiz_id]);
        echo '<p><a href="' . $quiz_url . '" target="_blank">📝 Attempt AI Quiz</a></p>';
    }
}

/**
 * Pluginfile callback for local_studyquestai.
 * Serves AI study notes from the 'notes' file area.
 * Students must have opted in — teachers always have access.
 */
function local_studyquestai_pluginfile($course, $cm, $context, $filearea, $args,
                                        $forcedownload, array $options = []) {
    global $DB, $USER;

    require_login($course, true);

    if ($filearea !== 'notes') {
        send_file_not_found();
    }

    // URL format: /pluginfile.php/{ctxid}/local_studyquestai/notes/{folder_cmid}/filename.pdf
    $folder_cmid = (int)array_shift($args);
    $filename    = array_pop($args);
    $filepath    = $args ? '/' . implode('/', $args) . '/' : '/';

    // Teachers/managers bypass opt-in check
    $course_context = context_course::instance($course->id);
    $is_teacher     = has_capability('moodle/course:manageactivities', $course_context);

    if (!$is_teacher) {
        $opted_in = $DB->record_exists('studyquestai_optin', [
            'folderid' => $folder_cmid,
            'userid'   => $USER->id,
            'optin'    => 1,
        ]);
        if (!$opted_in) {
            send_file_not_found();
        }
    }

    $fs   = get_file_storage();
    $file = $fs->get_file($context->id, 'local_studyquestai', 'notes',
                           $folder_cmid, $filepath, $filename);
    if (!$file) {
        send_file_not_found();
    }

    send_stored_file($file, 86400, 0, $forcedownload, $options);
}
