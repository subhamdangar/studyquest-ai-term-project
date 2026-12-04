<?php
// local/studyquestai/lib.php
defined('MOODLE_INTERNAL') || die();

global $CFG;

define('STUDYQUESTAI_FLASK_URL', getenv('STUDYQUESTAI_FLASK_URL') ?: 'http://127.0.0.1:5001');
define('STUDYQUESTAI_MOODLE_URL', !empty($CFG->wwwroot) ? $CFG->wwwroot : 'http://localhost:8080');
define('STUDYQUESTAI_ADMIN_USER', getenv('MOODLE_USER') ?: 'subhamdangar');
define('STUDYQUESTAI_ADMIN_PASS', getenv('MOODLE_PASS') ?: 'Subham@123');
define('STUDYQUESTAI_INTERNAL_SECRET', getenv('STUDYQUESTAI_INTERNAL_SECRET') ?: '');

/**
 * Get a Moodle WS token for the admin account using login/token.php.
 */
function studyquestai_get_admin_ws_token(): ?string
{
    $ch = curl_init(STUDYQUESTAI_MOODLE_URL . '/login/token.php');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'username' => STUDYQUESTAI_ADMIN_USER,
            'password' => STUDYQUESTAI_ADMIN_PASS,
            'service' => 'moodle_mobile_app',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    if (!$response)
        return null;
    $data = json_decode($response, true);
    return $data['token'] ?? null;
}

/**
 * Server-side Moodle hook enforced on every `require_login(..., $cm)` call,
 * including direct quiz URLs, attempt starts, attempt pages, summaries, and reviews.
 *
 * Ensures individual diagnostic quizzes can ONLY be accessed by the assigned
 * enrolled student (while actively opted in) or authorized teaching staff.
 */
function local_studyquestai_after_require_login($courseorid, $autologinguest, $cm, $setwantsurltome, $preventredirect)
{
    global $DB, $USER;

    if (empty($cm) || empty($cm->id) || empty($USER) || empty($USER->id)) {
        return;
    }

    // Only intercept quiz modules when Step 7 assessments table is installed.
    $modname = $cm->modname ?? null;
    if ($modname !== null && $modname !== 'quiz') {
        return;
    }

    try {
        if (!$DB->get_manager()->table_exists('studyquestai_assessments')) {
            return;
        }
        $assessment = $DB->get_record('studyquestai_assessments', ['quiz_cmid' => (int)$cm->id]);
    } catch (\Throwable $e) {
        return;
    }

    if (!$assessment) {
        return; // Not a per-student StudyQuest assessment quiz (e.g., regular or legacy common quiz).
    }

    $course_id = (int)$assessment->courseid;
    $coursecontext = context_course::instance($course_id);
    $cmcontext = context_module::instance((int)$cm->id);

    // Authorized teaching/admin staff can inspect any student's diagnostic quiz.
    if (
        is_siteadmin($USER->id)
        || has_capability('local/studyquestai:managequestionbank', $coursecontext, $USER->id)
        || has_capability('mod/quiz:viewreports', $cmcontext, $USER->id)
    ) {
        return;
    }

    $denial_reason = null;
    if ((int)$assessment->userid !== (int)$USER->id) {
        $denial_reason = 'This personalized assessment belongs to another student.';
    } else {
        $opted_in = $DB->record_exists('studyquestai_optin', [
            'folderid' => (int)$assessment->folderid,
            'userid'   => (int)$USER->id,
            'optin'    => 1,
        ]);
        if (!$opted_in || !in_array($assessment->status, ['available', 'in_progress', 'completed'], true)) {
            $denial_reason = 'Your StudyQuest AI opt-in must be enabled to access this personalized assessment.';
        }
    }

    if ($denial_reason !== null) {
        if ($preventredirect) {
            throw new \require_login_exception($denial_reason);
        }
        throw new \moodle_exception('nopermissions', 'error', course_get_url($course_id), $denial_reason);
    }
}

/**
 * Inject the StudyQuest AI panel into every Moodle Folder module view page.
 */
function local_studyquestai_before_footer()
{
    global $PAGE, $DB, $USER;

    if ($PAGE->pagetype === 'mod-quiz-review') {
        return local_studyquestai_render_quiz_review_challenge_ui();
    }

    if ($PAGE->pagetype !== 'mod-folder-view') {
        return '';
    }

    $cm = $PAGE->cm;
    $course = $PAGE->course;
    $context = $PAGE->context;

    $is_teacher = has_capability('mod/folder:managefiles', $context);
    $is_student = !$is_teacher && has_capability('mod/folder:view', $context);

    $record = $DB->get_record('studyquestai_folder', ['folderid' => $cm->id]);

    ob_start();

    if ($is_teacher) {
        $enabled = $record ? (bool)$record->ai_enabled : false;
        $toggle_id = 'sqai_toggle_' . $cm->id;

        $doc_info = \local_studyquestai\local\assessment_service::resolve_folder_document_status($course->id, $cm->id);
        $doc = $doc_info['document'];
        $bank_status = $record ? ($record->bank_status ?? 'idle') : 'idle';
        $active_q_count = 0;
        if ($doc) {
            $active_q_count = (int)$DB->count_records_sql(
                "SELECT COUNT(DISTINCT q.id)
                   FROM {studyquestai_questions} q
              LEFT JOIN {studyquestai_doc_questions} dq ON dq.questionid = q.id AND dq.documentid = ?
                  WHERE q.courseid = ? AND q.status = 'active'
                    AND COALESCE(dq.assoc_status, 'active') = 'active'
                    AND (q.documentid = ? OR dq.documentid = ?)",
                [$doc->id, $course->id, $doc->id, $doc->id]
            );
        }
        $diag_count = (int)$DB->count_records('studyquestai_assessments', [
            'courseid'        => $course->id,
            'folderid'        => $cm->id,
            'assessment_type' => 'diagnostic',
        ]);
        ?>
        <div id="studyquestai-panel" style="
            background:#f0f7ff; border:2px solid #0073aa; border-radius:10px;
            padding:20px; margin:20px 0; font-family:sans-serif;">
            <h4 style="margin:0 0 10px 0;">🤖 StudyQuest AI</h4>
            <label style="display:flex;align-items:center;gap:12px;cursor:pointer;">
                <div style="position:relative;display:inline-block;width:52px;height:28px;">
                    <input type="checkbox" id="<?= $toggle_id ?>" <?= $enabled ? 'checked' : '' ?>
                        style="opacity:0;width:0;height:0;" onchange="sqaiToggle(this)">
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
                When ON, StudyQuest AI generates study notes and prepares the persistent question bank. Students who opt in receive an individual 10-question diagnostic assessment.
            </p>
            <div id="sqai_status_<?= $cm->id ?>" style="margin-top:12px;font-size:14px;color:#333;">
                <?php if ($enabled && $bank_status === 'preparing'): ?>
                    ⏳ Preparing study notes and question bank…
                <?php elseif ($enabled && $bank_status === 'failed' && !empty($record->last_error)): ?>
                    ❌ Last preparation error: <?= s($record->last_error) ?>
                <?php endif; ?>
            </div>

            <?php if ($enabled && $record): ?>
                <div style="margin-top:12px;padding:10px 12px;background:#e3f1fc;border-radius:6px;font-size:13px;">
                    <strong>Question Bank:</strong>
                    <?php if ($doc && $doc_info['matches_folder_pdf']): ?>
                        ✅ Ready (<?= $active_q_count ?> active questions · Document v<?= (int)$doc->doc_version ?>)
                    <?php elseif ($bank_status === 'preparing'): ?>
                        ⏳ Preparing question bank…
                    <?php elseif (!empty($record->quiz_id) && !$doc): ?>
                        ℹ️ Legacy common quiz active
                    <?php else: ?>
                        ⚠️ Not prepared for current PDF (toggle AI OFF → ON to regenerate)
                    <?php endif; ?>
                    <?php if ($diag_count > 0): ?>
                        &nbsp;|&nbsp; Student diagnostic quizzes created: <strong><?= $diag_count ?></strong>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php
            if ($enabled && $record) {
                $fs = get_file_storage();
                $modcontext = context_module::instance($cm->id);
                $notes_file = $fs->get_file($modcontext->id, 'mod_folder', 'content', 0, '/', 'AI_Study_Notes.pdf')
                    ?: $fs->get_file($modcontext->id, 'mod_folder', 'content', 0, '/', 'AI_Study_Notes.md');

                if ($notes_file || $record->quiz_id) {
                    echo '<div style="margin-top:14px;padding-top:12px;border-top:1px solid #c5d9e8;">';
                    echo '<p style="margin:0 0 8px 0;font-size:12px;color:#555;font-weight:600;">PREVIEW AI CONTENT</p>';

                    if ($notes_file) {
                        $notes_url = moodle_url::make_pluginfile_url(
                            $modcontext->id, 'mod_folder', 'content', 0, '/', $notes_file->get_filename()
                        );
                        echo '<p style="margin:4px 0;"><a href="' . $notes_url . '" target="_blank" style="font-size:13px;color:#0073aa;">📄 Preview AI Study Notes</a></p>';
                    }

                    if ($record->quiz_id) {
                        $quiz_url = new moodle_url('/mod/quiz/view.php', ['id' => $record->quiz_id]);
                        echo '<p style="margin:4px 0;"><a href="' . $quiz_url . '" target="_blank" style="font-size:13px;color:#0073aa;">📝 Preview Legacy Common AI Quiz</a></p>';
                    }
                    echo '</div>';
                }
            }
            ?>

            <div style="margin-top:12px;">
                <a href="<?= new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course->id]) ?>"
                    style="font-size:13px;color:#0073aa;">📊 View Student Analytics &amp; Diagnostic Assessments</a>
                &nbsp;|&nbsp;
                <a href="<?= new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course->id]) ?>"
                    style="font-size:13px;color:#0073aa;">🔍 Question Reviews</a>
                &nbsp;|&nbsp;
                <a href="<?= new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course->id], 'sqai-review-settings') ?>"
                    style="font-size:13px;color:#0073aa;">⚙️ Quiz Review Settings</a>
            </div>
        </div>

        <script>
            function sqaiToggle(checkbox) {
                const cmid = <?= $cm->id ?>;
                const courseid = <?= $course->id ?>;
                const enabled = checkbox.checked;
                const sliderId = 'sqai_toggle_' + cmid + '_slider';
                const knobId = 'sqai_toggle_' + cmid + '_knob';
                const labelId = 'sqai_toggle_' + cmid + '_label';
                const statusId = 'sqai_status_' + cmid;

                document.getElementById(sliderId).style.background = enabled ? '#0073aa' : '#ccc';
                document.getElementById(knobId).style.left = enabled ? '26px' : '3px';
                document.getElementById(labelId).textContent = enabled ? 'AI ON' : 'AI OFF';
                document.getElementById(statusId).textContent = enabled
                    ? '⏳ Generating study notes and preparing question bank…' : '';

                fetch('<?= new moodle_url('/local/studyquestai/ajax_toggle.php') ?>?sesskey=<?= sesskey() ?>', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ folder_id: cmid, course_id: courseid, enabled: enabled })
                })
                    .then(r => r.json())
                    .then(data => {
                        if (data.status === 'ok') {
                            document.getElementById(statusId).textContent =
                                enabled ? '✅ Study notes and question bank prepared!' : '✅ AI disabled.';
                            if (enabled) { setTimeout(function () { location.reload(); }, 1500); }
                        } else if (data.status === 'processing' && data.job_id) {
                            document.getElementById(statusId).textContent =
                                '⏳ AI is preparing study notes and question bank…';
                            pollStudyQuestJob(data.job_id, data.folder_id, data.course_id, statusId);
                        } else {
                            document.getElementById(statusId).textContent =
                                '❌ Error: ' + (data.error || 'Unknown error');
                        }
                    })
                    .catch(err => {
                        document.getElementById(statusId).textContent = '❌ Network error: ' + err;
                    });
            }

            function pollStudyQuestJob(jobId, folderId, courseId, statusId) {
                var MAX_ATTEMPTS = 300;
                var INTERVAL_MS = 2000;
                var attempt = 0;
                var statusUrl = '<?= new moodle_url('/local/studyquestai/ajax_job_status.php') ?>?sesskey=<?= sesskey() ?>';

                function poll() {
                    attempt++;
                    if (attempt > MAX_ATTEMPTS) {
                        document.getElementById(statusId).textContent =
                            '❌ Generation timed out. Please check AI backend logs and reload.';
                        return;
                    }
                    fetch(statusUrl + '&job_id=' + encodeURIComponent(jobId) + '&folder_id=' + encodeURIComponent(folderId) + '&course_id=' + encodeURIComponent(courseId))
                        .then(r => r.json())
                        .then(d => {
                            if (d.status === 'processing') {
                                document.getElementById(statusId).textContent =
                                    '⏳ ' + (d.message || 'Preparing…') + ' (check ' + attempt + '/' + MAX_ATTEMPTS + ')';
                                setTimeout(poll, INTERVAL_MS);
                            } else if (d.status === 'completed') {
                                document.getElementById(statusId).textContent =
                                    '✅ Study notes and question bank ready! Reloading…';
                                setTimeout(function () { location.reload(); }, 1500);
                            } else {
                                document.getElementById(statusId).textContent =
                                    '❌ ' + (d.error || d.message || 'Generation failed.');
                            }
                        })
                        .catch(err => {
                            document.getElementById(statusId).textContent =
                                '⏳ Waiting for AI backend… (' + err + ')';
                            setTimeout(poll, INTERVAL_MS);
                        });
                }
                setTimeout(poll, INTERVAL_MS);
            }

            <?php if ($enabled && $bank_status === 'preparing' && !empty($record->latest_job_id)): ?>
            pollStudyQuestJob('<?= s($record->latest_job_id) ?>', <?= (int)$cm->id ?>, <?= (int)$course->id ?>, 'sqai_status_<?= (int)$cm->id ?>');
            <?php endif; ?>
        </script>
        <?php
    } elseif ($is_student) {
        $state = \local_studyquestai\local\assessment_service::get_student_diagnostic_state($course->id, $cm->id, $USER->id);
        if (empty($state['ai_enabled'])) {
            return ob_get_clean();
        }
        $opted_in = $state['opted_in'];
        ?>
        <div id="studyquestai-student-panel" style="
            background:#fff8e1; border:2px solid #ffa000; border-radius:10px;
            padding:20px; margin:20px 0; font-family:sans-serif;">
            <h4 style="margin:0 0 10px 0;">🤖 StudyQuest AI — Personalized Diagnostic Learning</h4>
            <div id="sqai_student_body_<?= $cm->id ?>">
            <?php if (!$state['bank_ready'] && !$state['is_legacy_common']): ?>
                <p style="margin:0 0 8px 0;font-size:14px;color:#5d4037;">
                    ⏳ Study notes and question bank are currently being prepared by your instructor's AI setup (status: <strong><?= s($state['bank_status']) ?></strong>).
                </p>
                <p style="margin:0;font-size:13px;color:#777;">Please check back shortly before starting your diagnostic assessment.</p>
                <?php if ($opted_in === 1): ?>
                    <div style="margin-top:12px;">
                        <button onclick="sqaiOptin(<?= $cm->id ?>, false)" style="padding:6px 14px;background:#bbb;color:white;border:none;border-radius:6px;cursor:pointer;font-size:13px;">Opt out of AI content</button>
                    </div>
                <?php endif; ?>

            <?php elseif ($opted_in === 1): ?>
                <?php local_studyquestai_render_student_diagnostic_view($cm->id, $course->id, $state); ?>

            <?php elseif ($opted_in === 0): ?>
                <p style="margin:0 0 12px 0;font-size:14px;color:#777;">
                    You opted out of AI-generated content for this folder. Any previous assessment history is preserved.
                </p>
                <button onclick="sqaiOptin(<?= $cm->id ?>, true)" style="
                    padding:8px 20px;background:#0073aa;color:white;border:none;
                    border-radius:6px;cursor:pointer;font-size:14px;">
                    Changed your mind? Opt in to AI content
                </button>

            <?php else: ?>
                <p style="margin:0 0 12px 0;font-size:14px;">
                    Your professor has enabled StudyQuest AI for this folder. Opt in to view AI study notes and generate your personalized diagnostic assessment.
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
            <?php endif; ?>
            </div>
        </div>

        <script>
            function sqaiRenderAssessmentResult(cmid, courseid, data) {
                var box = document.getElementById('sqai_student_body_' + cmid);
                if (!box) return;

                if (!data.optin) {
                    box.innerHTML =
                        '<p style="margin:0 0 12px 0;font-size:14px;color:#777;">You opted out of AI-generated content for this folder. Existing assessment history is preserved.</p>' +
                        '<button onclick="sqaiOptin(' + cmid + ', true)" style="padding:8px 20px;background:#0073aa;color:white;border:none;border-radius:6px;cursor:pointer;font-size:14px;">Changed your mind? Opt in to AI content</button>';
                    return;
                }

                var html = '';
                if (data.notes_url) {
                    html += '<p style="margin:0 0 10px 0;"><a href="' + data.notes_url + '" target="_blank" style="font-weight:600;color:#0073aa;">📄 Open AI Study Notes</a></p>';
                }

                if (data.status === 'bank_not_ready') {
                    html += '<p style="margin:0;font-size:14px;color:#5d4037;">⏳ ' + (data.message || 'Question bank is not ready yet.') + '</p>';
                } else if (data.status === 'preparing') {
                    html += '<p id="sqai_diag_status_' + cmid + '" style="margin:0 0 10px 0;font-size:14px;">⏳ ' + (data.message || 'Preparing your personalized diagnostic assessment…') + '</p>';
                    setTimeout(function () { sqaiPollDiagnostic(cmid, courseid); }, 2000);
                } else if (data.status === 'ready' || data.status === 'legacy_ready') {
                    var badge = 'Available';
                    var cta = '📝 Attempt Diagnostic Assessment';
                    if (data.assessment_status === 'completed') {
                        badge = 'Completed' + (data.best_score_pct !== null && data.best_score_pct !== undefined ? ' (' + data.best_score_pct + '%)' : '');
                        cta = '📝 Review / Retake Diagnostic Assessment';
                    } else if (data.assessment_status === 'in_progress') {
                        badge = 'In Progress';
                        cta = '📝 Continue Diagnostic Assessment';
                    }
                    var countInfo = data.actual_count ? (' · <strong>' + data.actual_count + ' questions</strong>') : '';
                    html += '<div style="padding:12px;background:#fff;border:1px solid #ffd54f;border-radius:8px;margin-top:8px;">';
                    html += '<div style="font-size:13px;color:#555;margin-bottom:6px;">Status: <strong>' + badge + '</strong>' + countInfo + '</div>';
                    if (data.quiz_url) {
                        html += '<a href="' + data.quiz_url + '" style="display:inline-block;padding:8px 16px;background:#0073aa;color:#fff;text-decoration:none;border-radius:6px;font-weight:600;">' + cta + '</a>';
                    }
                    html += '</div>';
                } else if (data.status === 'failed' || data.status === 'error') {
                    html += '<p style="color:#c62828;font-size:14px;margin:8px 0;">❌ ' + (data.error || 'Could not prepare diagnostic quiz.') + '</p>';
                    html += '<button onclick="sqaiOptin(' + cmid + ', true)" style="padding:7px 16px;background:#0073aa;color:white;border:none;border-radius:6px;cursor:pointer;font-size:13px;">🔄 Retry Diagnostic Preparation</button>';
                }

                html += '<div style="margin-top:12px;"><button onclick="sqaiOptin(' + cmid + ', false)" style="padding:6px 14px;background:#bbb;color:white;border:none;border-radius:6px;cursor:pointer;font-size:12px;">Opt out of AI content</button></div>';
                box.innerHTML = html;
            }

            function sqaiOptin(cmid, choice) {
                var box = document.getElementById('sqai_student_body_' + cmid);
                if (choice && box) {
                    box.innerHTML = '<p style="font-size:14px;">⏳ Loading notes and preparing your diagnostic assessment…</p>';
                }
                fetch('<?= new moodle_url('/local/studyquestai/ajax_optin.php') ?>?sesskey=<?= sesskey() ?>', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ folder_id: cmid, optin: choice })
                })
                    .then(r => r.json())
                    .then(data => sqaiRenderAssessmentResult(cmid, <?= (int)$course->id ?>, data))
                    .catch(err => {
                        if (box) box.innerHTML = '<p style="color:#c62828;">❌ Request failed: ' + err + '</p>';
                    });
            }

            function sqaiPollDiagnostic(cmid, courseid) {
                var url = '<?= new moodle_url('/local/studyquestai/ajax_assessment_status.php') ?>?sesskey=<?= sesskey() ?>&folder_id=' + encodeURIComponent(cmid) + '&course_id=' + encodeURIComponent(courseid);
                fetch(url)
                    .then(r => r.json())
                    .then(data => {
                        data.optin = (data.status !== 'opted_out');
                        sqaiRenderAssessmentResult(cmid, courseid, data);
                    })
                    .catch(() => {
                        setTimeout(function () { sqaiPollDiagnostic(cmid, courseid); }, 3000);
                    });
            }

            <?php if ($opted_in === 1 && $state['bank_ready'] && empty($state['assessment']) && empty($state['is_legacy_common'])): ?>
            sqaiOptin(<?= (int)$cm->id ?>, true);
            <?php elseif ($opted_in === 1 && !empty($state['assessment']) && $state['assessment']['status'] === 'preparing'): ?>
            setTimeout(function () { sqaiPollDiagnostic(<?= (int)$cm->id ?>, <?= (int)$course->id ?>); }, 2000);
            <?php endif; ?>
        </script>
        <?php
    }

    return ob_get_clean();
}

/**
 * Server-rendered panel content when a student has already opted in.
 */
function local_studyquestai_render_student_diagnostic_view(int $folder_cmid, int $course_id, array $state): void
{
    if (!empty($state['notes_url'])) {
        echo '<p style="margin:0 0 10px 0;"><a href="' . s($state['notes_url']) . '" target="_blank" style="font-weight:600;color:#0073aa;">📄 Open AI Study Notes</a></p>';
    }

    if (!empty($state['is_legacy_common']) && !empty($state['legacy_quiz_url'])) {
        echo '<p style="margin:0 0 10px 0;"><a href="' . s($state['legacy_quiz_url']) . '" target="_blank" style="font-weight:600;color:#0073aa;">📝 Attempt AI Quiz</a></p>';
    } elseif (!empty($state['assessment'])) {
        $a = $state['assessment'];
        $status = $a['status'];

        if ($status === 'preparing') {
            echo '<p id="sqai_diag_status_' . $folder_cmid . '" style="margin:0 0 10px 0;font-size:14px;">⏳ Preparing your personalized diagnostic assessment…</p>';
        } elseif ($status === 'failed') {
            echo '<p style="color:#c62828;font-size:14px;margin:8px 0;">❌ ' . s($a['error_message'] ?: 'Diagnostic assessment generation failed.') . '</p>';
            echo '<button onclick="sqaiOptin(' . $folder_cmid . ', true)" style="padding:7px 16px;background:#0073aa;color:white;border:none;border-radius:6px;cursor:pointer;font-size:13px;">🔄 Retry Diagnostic Preparation</button>';
        } else {
            $badge = 'Available';
            $cta = '📝 Attempt Diagnostic Assessment';
            if ($status === 'completed') {
                $score_txt = $a['best_score_pct'] !== null ? ' (' . $a['best_score_pct'] . '%)' : '';
                $badge = 'Completed' . $score_txt;
                $cta = '📝 Review / Retake Diagnostic Assessment';
            } elseif ($status === 'in_progress') {
                $badge = 'In Progress';
                $cta = '📝 Continue Diagnostic Assessment';
            }
            echo '<div style="padding:12px;background:#fff;border:1px solid #ffd54f;border-radius:8px;margin-top:8px;">';
            echo '<div style="font-size:13px;color:#555;margin-bottom:6px;">Status: <strong>' . s($badge) . '</strong> · <strong>' . (int)$a['actual_count'] . ' questions</strong>';
            if ((int)$a['shortfall'] > 0) {
                echo ' <span style="color:#e65100;">(shortfall of ' . (int)$a['shortfall'] . ' due to limited source material)</span>';
            }
            echo '</div>';
            if (!empty($a['quiz_url'])) {
                echo '<a href="' . s($a['quiz_url']) . '" style="display:inline-block;padding:8px 16px;background:#0073aa;color:#fff;text-decoration:none;border-radius:6px;font-weight:600;">' . s($cta) . '</a>';
            }
            echo '</div>';
        }
    } else {
        echo '<p style="margin:0 0 10px 0;font-size:14px;">⏳ Initializing your personalized diagnostic assessment…</p>';
    }

    echo '<div style="margin-top:12px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">';
    echo '<a href="' . (new moodle_url('/local/studyquestai/mastery.php', ['courseid' => $course_id]))->out(false) . '">My Learning Progress</a> ';
    echo '<a href="' . (new moodle_url('/local/studyquestai/recommendations.php', ['courseid' => $course_id]))->out(false) . '">My Recommended Learning Plan</a> ';
    echo '<a href="' . (new moodle_url('/local/studyquestai/my_reviews.php', ['courseid' => $course_id]))->out(false) . '" style="font-size:13px;font-weight:600;color:#0073aa;">📝 My Question Reviews</a>';
    echo '<button onclick="sqaiOptin(' . $folder_cmid . ', false)" style="padding:6px 14px;background:#bbb;color:white;border:none;border-radius:6px;cursor:pointer;font-size:12px;">Opt out of AI content</button>';
    echo '</div>';
}

/**
 * Extend Moodle course navigation with StudyQuest AI links (invoked by Moodle core from lib.php).
 */
function local_studyquestai_extend_navigation_course($navigation, $course, $context)
{
    if (has_capability('local/studyquestai:viewquestionbank', $context)) {
        $navigation->add_node(navigation_node::create(
            'My Learning Progress', new moodle_url('/local/studyquestai/mastery.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM, null, 'sqai_mastery'));
        $navigation->add_node(navigation_node::create('Recommended learning plan',
            new moodle_url('/local/studyquestai/recommendations.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM, null, 'sqai_recommendations'));
    }

    if (has_capability('moodle/course:viewhiddenactivities', $context)) {
        $navigation->add_node(navigation_node::create(
            '🤖 AI Analytics',
            new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM,
            null,
            'sqai_analytics',
            new pix_icon('i/report', '')
        ));
    }
    if (has_capability('local/studyquestai:reviewchallenges', $context)) {
        $navigation->add_node(navigation_node::create(
            '🔍 Question Reviews',
            new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM,
            null,
            'sqai_question_reviews',
            new pix_icon('i/flagged', '')
        ));
    }
    if (has_capability('local/studyquestai:challengequestion', $context)) {
        $navigation->add_node(navigation_node::create(
            '📝 My Question Reviews',
            new moodle_url('/local/studyquestai/my_reviews.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM,
            null,
            'sqai_my_reviews',
            new pix_icon('i/info', '')
        ));
    }
}

/**
 * Render non-invasive "Challenge this question" & flag-confirmation controls on completed
 * Moodle `/mod/quiz/review.php` pages for StudyQuest AI assessments. Never executes on
 * active attempt pages (`mod-quiz-attempt`).
 */
function local_studyquestai_render_quiz_review_challenge_ui(): string
{
    global $DB, $USER;

    if (!isloggedin() || isguestuser()) {
        return '';
    }
    $attemptid = optional_param('attempt', 0, PARAM_INT);
    if ($attemptid <= 0) {
        return '';
    }

    try {
        if (!$DB->get_manager()->table_exists('studyquestai_challenges')) {
            return '';
        }
        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid]);
        if (!$attempt || (int)$attempt->preview !== 0 || $attempt->state !== 'finished') {
            return '';
        }
        $quiz = $DB->get_record('quiz', ['id' => $attempt->quiz]);
        if (!$quiz) {
            return '';
        }
        $coursecontext = context_course::instance((int)$quiz->course);
        $is_teacher = has_capability('local/studyquestai:reviewchallenges', $coursecontext, $USER->id)
            || has_capability('local/studyquestai:managequestionbank', $coursecontext, $USER->id);
        $is_owner = ((int)$attempt->userid === (int)$USER->id);
        if (!$is_owner && !$is_teacher) {
            return '';
        }
        if (!$is_teacher && !has_capability('local/studyquestai:challengequestion', $coursecontext, $USER->id)) {
            return '';
        }

        $ctx = \local_studyquestai\local\challenge_service::get_attempt_review_context($attemptid, (int)$USER->id, $is_teacher);
        if (empty($ctx['is_studyquest']) || empty($ctx['slots'])) {
            return '';
        }
    } catch (\Throwable $e) {
        return '';
    }

    $course_id = (int)$ctx['course_id'];
    $reasons = \local_studyquestai\local\challenge_service::CHALLENGE_REASONS;
    $my_reviews_url = (new moodle_url('/local/studyquestai/my_reviews.php', ['courseid' => $course_id]))->out(false);
    $teacher_reviews_url = (new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id]))->out(false);
    $api_url = (new moodle_url('/local/studyquestai/challenge_api.php'))->out(false);
    $challenge_page_base = (new moodle_url('/local/studyquestai/challenge_question.php', ['attemptid' => $attemptid]))->out(false);

    $js_payload = json_encode([
        'course_id'           => $course_id,
        'quiz_attempt_id'     => $attemptid,
        'sesskey'             => sesskey(),
        'is_owner'            => $is_owner,
        'is_teacher'          => $is_teacher,
        'api_url'             => $api_url,
        'challenge_page_base' => $challenge_page_base,
        'my_reviews_url'      => $my_reviews_url,
        'reasons'             => $reasons,
        'slots'               => array_values($ctx['slots']),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    ob_start();
    ?>
    <div id="sqai-review-challenge-bar" style="
        background:#f0f7ff;border:1px solid #90caf9;border-radius:10px;padding:14px 18px;margin:18px auto;max-width:1100px;font-family:sans-serif;">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
            <div>
                <strong>🤖 StudyQuest AI — Question Quality Review</strong>
                <div style="font-size:13px;color:#444;margin-top:3px;">
                    Notice an answer-key error, missing info, or unsupported question? Click <strong>Challenge this question</strong> under any item below. Native Moodle flags remain personal revisit bookmarks and do NOT block your mastery evidence or automatically trigger error reports.
                </div>
            </div>
            <div>
                <?php if ($is_owner): ?>
                    <a href="<?= s($my_reviews_url) ?>" class="btn btn-outline-primary btn-sm">📝 My Question Reviews</a>
                <?php endif; ?>
                <?php if ($is_teacher): ?>
                    <a href="<?= s($teacher_reviews_url) ?>" class="btn btn-outline-secondary btn-sm" style="margin-left:6px;">🔍 Teacher Review Dashboard</a>
                <?php endif; ?>
            </div>
        </div>
        <div id="sqai-flagged-triage-summary" style="margin-top:8px;"></div>
    </div>

    <div id="sqai-challenge-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;">
        <div style="background:#fff;border-radius:10px;max-width:560px;width:92%;padding:22px;box-shadow:0 8px 30px rgba(0,0,0,0.25);max-height:90vh;overflow-y:auto;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
                <h4 style="margin:0;">🚩 Challenge Question <span id="sqai-modal-slot-label"></span></h4>
                <button type="button" onclick="sqaiCloseChallengeModal()" style="border:none;background:transparent;font-size:20px;cursor:pointer;">&times;</button>
            </div>
            <div id="sqai-modal-question-preview" style="background:#f8f9fa;border-radius:6px;padding:10px;font-size:13px;margin-bottom:12px;"></div>
            <div id="sqai-modal-answer-context" style="font-size:12.5px;color:#444;margin-bottom:12px;"></div>
            <div style="margin-bottom:12px;">
                <label for="sqai-modal-reason" style="display:block;font-weight:600;margin-bottom:4px;">Reason *</label>
                <select id="sqai-modal-reason" style="width:100%;padding:8px;border:1px solid #ccc;border-radius:6px;">
                    <option value="">-- Select a reason --</option>
                    <?php foreach ($reasons as $rkey => $rlabel): ?>
                        <option value="<?= s($rkey) ?>"><?= htmlspecialchars($rlabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom:12px;">
                <label for="sqai-modal-explanation" style="display:block;font-weight:600;margin-bottom:4px;">Written Explanation / Calculation <span style="font-weight:400;color:#666;">(optional unless "Other")</span></label>
                <textarea id="sqai-modal-explanation" rows="3" style="width:100%;padding:8px;border:1px solid #ccc;border-radius:6px;"></textarea>
            </div>
            <div id="sqai-modal-error" style="color:#c62828;font-size:13px;margin-bottom:8px;display:none;"></div>
            <div style="display:flex;gap:10px;justify-content:flex-end;">
                <button type="button" onclick="sqaiCloseChallengeModal()" class="btn btn-secondary btn-sm">Cancel</button>
                <button type="button" id="sqai-modal-submit-btn" onclick="sqaiSubmitModalChallenge()" class="btn btn-primary btn-sm">Submit Challenge</button>
            </div>
        </div>
    </div>

    <script>
    (function () {
        var CFG = <?= $js_payload ?>;
        var activeSlot = null;

        function escHtml(str) {
            return String(str === null || str === undefined ? '' : str)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        function mountSlotControls() {
            var reviewForm = document.querySelector('.questionflagsaveform') || document.getElementById('region-main');
            var topBar = document.getElementById('sqai-review-challenge-bar');
            if (reviewForm && topBar && reviewForm.parentNode) {
                reviewForm.parentNode.insertBefore(topBar, reviewForm);
            }

            var flaggedSlots = [];
            CFG.slots.forEach(function (s) {
                if (s.unconfirmed_flag) {
                    flaggedSlots.push('Q' + s.slot);
                }
                var outer = document.getElementById(s.outer_div_id);
                if (!outer) return;
                var container = outer.querySelector('.content') || outer;
                if (container.querySelector('.sqai-slot-action-bar')) return;

                var bar = document.createElement('div');
                bar.className = 'sqai-slot-action-bar';
                bar.style.cssText = 'margin-top:10px;padding:8px 12px;background:#f8fbff;border:1px solid #cfe2ff;border-radius:6px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:13px;';

                var html = '';
                if (s.challenge) {
                    html += '<span>🚩 <strong>Challenged:</strong> ' + escHtml(s.challenge.reason_label) +
                        ' · Status: <span style="background:#0073aa;color:#fff;padding:2px 8px;border-radius:10px;font-size:11.5px;">' +
                        escHtml(s.challenge.status_label) + '</span></span>';
                    if (s.approved_resolution && s.approved_resolution.teacher_note) {
                        html += '<span style="color:#155724;"> · Resolution: ' + escHtml(s.approved_resolution.teacher_note) + '</span>';
                    }
                    html += '<a href="' + escHtml(CFG.my_reviews_url) + '" style="margin-left:auto;font-size:12px;">View in My Question Reviews</a>';
                } else if (CFG.is_owner) {
                    var sep = CFG.challenge_page_base.indexOf('?') >= 0 ? '&' : '?';
                    var fullPageUrl = CFG.challenge_page_base + sep + 'slot=' + encodeURIComponent(s.slot);
                    if (s.unconfirmed_flag) {
                        html += '<span style="color:#664d03;font-weight:600;">⚑ Bookmarked for revisit (counts in mastery unless challenged)</span>';
                        html += '<button type="button" class="btn btn-outline-primary btn-sm sqai-open-challenge" data-slot="' + s.slot + '">🚩 Challenge this question</button>';
                    } else {
                        html += '<button type="button" class="btn btn-outline-primary btn-sm sqai-open-challenge" data-slot="' + s.slot + '">🚩 Challenge this question</button>';
                    }
                    html += '<a href="' + escHtml(fullPageUrl) + '" style="margin-left:auto;font-size:12px;color:#555;">Open full challenge form</a>';
                } else {
                    html += '<span style="color:#666;">StudyQuest Question v' + escHtml(s.version_num) + '</span>';
                }

                bar.innerHTML = html;
                container.appendChild(bar);
            });

            var sumEl = document.getElementById('sqai-flagged-triage-summary');
            if (sumEl && CFG.is_owner && flaggedSlots.length > 0) {
                sumEl.innerHTML = '<div style="background:#f8f9fa;border:1px solid #dee2e6;color:#495057;padding:8px 12px;border-radius:6px;font-size:12.5px;">' +
                    '⚑ Bookmarked for personal revisit: <strong>' + escHtml(flaggedSlots.join(', ')) + '</strong>. Flags never hold your score or mastery profile; click <strong>Challenge this question</strong> only if you suspect a defect.' +
                    '</div>';
            }

            document.querySelectorAll('.sqai-open-challenge').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var sl = parseInt(this.getAttribute('data-slot'), 10);
                    openChallengeModal(sl);
                });
            });
            document.querySelectorAll('.sqai-dismiss-flag').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var sl = parseInt(this.getAttribute('data-slot'), 10);
                    dismissFlag(sl, this);
                });
            });
        }

        function findSlot(slotNum) {
            return CFG.slots.find(function (x) { return x.slot === slotNum; }) || null;
        }

        function openChallengeModal(slotNum) {
            activeSlot = findSlot(slotNum);
            if (!activeSlot) return;
            document.getElementById('sqai-modal-slot-label').textContent = '(Slot ' + slotNum + ')';
            document.getElementById('sqai-modal-question-preview').innerHTML = '<strong>Question:</strong> ' + escHtml(activeSlot.question_text);

            var ctxHtml = '<strong>Your answer:</strong> ' + (activeSlot.selected_answer_text !== null ? escHtml(activeSlot.selected_answer_text) : '<em>Unanswered</em>');
            if (activeSlot.review_policy && activeSlot.review_policy.show_correctness && activeSlot.outcome_summary) {
                ctxHtml += ' &nbsp;|&nbsp; <strong>Outcome:</strong> ' + escHtml(activeSlot.outcome_summary);
            }
            if (activeSlot.review_policy && activeSlot.review_policy.show_rightanswer && activeSlot.expected_answer) {
                ctxHtml += ' &nbsp;|&nbsp; <strong>Expected answer:</strong> ' + escHtml(activeSlot.expected_answer);
            }
            document.getElementById('sqai-modal-answer-context').innerHTML = ctxHtml;
            document.getElementById('sqai-modal-reason').value = '';
            document.getElementById('sqai-modal-explanation').value = '';
            document.getElementById('sqai-modal-error').style.display = 'none';
            document.getElementById('sqai-challenge-modal').style.display = 'flex';
        }

        window.sqaiCloseChallengeModal = function () {
            document.getElementById('sqai-challenge-modal').style.display = 'none';
            activeSlot = null;
        };

        window.sqaiSubmitModalChallenge = function () {
            if (!activeSlot) return;
            var reason = document.getElementById('sqai-modal-reason').value;
            var expl = document.getElementById('sqai-modal-explanation').value.trim();
            var errEl = document.getElementById('sqai-modal-error');
            if (!reason) {
                errEl.textContent = 'Please select a challenge reason.';
                errEl.style.display = 'block';
                return;
            }
            if (reason === 'other' && expl.length < 10) {
                errEl.textContent = 'Please provide a written explanation (at least 10 characters) when selecting Other.';
                errEl.style.display = 'block';
                return;
            }
            var btn = document.getElementById('sqai-modal-submit-btn');
            btn.disabled = true;
            errEl.style.display = 'none';

            fetch(CFG.api_url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: activeSlot.unconfirmed_flag ? 'confirm_flag' : 'submit_challenge',
                    sesskey: CFG.sesskey,
                    course_id: CFG.course_id,
                    quiz_attempt_id: CFG.quiz_attempt_id,
                    slot: activeSlot.slot,
                    reason: reason,
                    explanation: expl
                })
            })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                btn.disabled = false;
                if (res.status === 'ok') {
                    window.sqaiCloseChallengeModal();
                    location.reload();
                } else {
                    errEl.textContent = res.error || 'Could not submit challenge.';
                    errEl.style.display = 'block';
                }
            })
            .catch(function (err) {
                btn.disabled = false;
                errEl.textContent = 'Network error: ' + err;
                errEl.style.display = 'block';
            });
        };

        function dismissFlag(slotNum, btn) {
            btn.disabled = true;
            fetch(CFG.api_url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'dismiss_flag',
                    sesskey: CFG.sesskey,
                    course_id: CFG.course_id,
                    quiz_attempt_id: CFG.quiz_attempt_id,
                    slot: slotNum
                })
            })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res.status === 'ok') {
                    location.reload();
                } else {
                    btn.disabled = false;
                    alert(res.error || 'Failed to dismiss flag');
                }
            })
            .catch(function (err) {
                btn.disabled = false;
                alert('Network error: ' + err);
            });
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', mountSlotControls);
        } else {
            mountSlotControls();
        }
    })();
    </script>
    <?php
    return ob_get_clean();
}

/**
 * Legacy helper kept for backward compatibility.
 */
function local_studyquestai_render_student_content($record)
{
    global $USER;
    $state = \local_studyquestai\local\assessment_service::get_student_diagnostic_state(
        (int)$record->courseid,
        (int)$record->folderid,
        (int)$USER->id
    );
    local_studyquestai_render_student_diagnostic_view((int)$record->folderid, (int)$record->courseid, $state);
}

/**
 * Pluginfile callback for local_studyquestai.
 */
function local_studyquestai_pluginfile(
    $course,
    $cm,
    $context,
    $filearea,
    $args,
    $forcedownload,
    array $options = []
) {
    global $DB, $USER;

    require_login($course, true);

    if ($filearea === 'source_pdf') {
        $course_context = context_course::instance($course->id);
        require_capability('local/studyquestai:managequestionbank', $course_context);

        $doc_id = (int) array_shift($args);
        $filename = array_pop($args);
        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

        $fs = get_file_storage();
        $file = $fs->get_file(
            $course_context->id,
            'local_studyquestai',
            'source_pdf',
            $doc_id,
            $filepath,
            $filename
        );
        if (!$file) {
            send_file_not_found();
        }
        send_stored_file($file, 86400, 0, $forcedownload, $options);
    }

    if ($filearea !== 'notes') {
        send_file_not_found();
    }

    $folder_cmid = (int) array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $course_context = context_course::instance($course->id);
    $is_teacher = has_capability('moodle/course:manageactivities', $course_context);

    if (!$is_teacher) {
        $opted_in = $DB->record_exists('studyquestai_optin', [
            'folderid' => $folder_cmid,
            'userid' => $USER->id,
            'optin' => 1,
        ]);
        if (!$opted_in) {
            send_file_not_found();
        }
    }

    $fs = get_file_storage();
    $file = $fs->get_file(
        $context->id,
        'local_studyquestai',
        'notes',
        $folder_cmid,
        $filepath,
        $filename
    );
    if (!$file) {
        send_file_not_found();
    }

    send_stored_file($file, 86400, 0, $forcedownload, $options);
}
