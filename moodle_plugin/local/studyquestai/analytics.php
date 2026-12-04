<?php
// local/studyquestai/analytics.php
require_once('../../config.php');
require_once($CFG->libdir . '/tablelib.php');

require_login();

$course_id = required_param('courseid', PARAM_INT);
$course    = $DB->get_record('course', ['id' => $course_id], '*', MUST_EXIST);
$context   = context_course::instance($course_id);

require_capability('moodle/course:viewhiddenactivities', $context); // teachers only

$can_manage_review = has_capability('local/studyquestai:managequestionbank', $context);
$action_param = optional_param('action', '', PARAM_ALPHANUMEXT);
if ($action_param === 'save_review_settings') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new moodle_exception('invalidaccess', 'error');
    }
    require_sesskey();
    require_capability('local/studyquestai:managequestionbank', $context);

    $settings_payload = [
        'allow_attempt_review' => optional_param('allow_attempt_review', 0, PARAM_BOOL),
        'show_correctness'     => optional_param('show_correctness', 0, PARAM_BOOL),
        'show_marks'           => optional_param('show_marks', 0, PARAM_BOOL),
        'show_right_answer'    => optional_param('show_right_answer', 0, PARAM_BOOL),
        'show_feedback'        => optional_param('show_feedback', 0, PARAM_BOOL),
    ];
    $apply_existing = optional_param('apply_existing', 0, PARAM_BOOL)
        || (optional_param('submit_mode', '', PARAM_ALPHAEXT) === 'save_and_apply');
    $include_legacy = optional_param('include_legacy_ai', 0, PARAM_BOOL);

    $save_res = \local_studyquestai\local\quiz_review_service::save_course_settings(
        $course_id,
        $settings_payload,
        (int)$USER->id,
        $apply_existing,
        $include_legacy
    );

    $msg = 'Quiz review settings saved for future StudyQuest AI assessments.';
    if (!empty($save_res['apply_report'])) {
        $ar = $save_res['apply_report'];
        $msg = "Quiz review settings saved and applied to existing AI assessments ({$ar['updated_count']} updated, {$ar['unchanged_count']} already matching, {$ar['ordinary_quizzes_untouched_count']} ordinary quizzes untouched).";
    }
    redirect(
        new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course_id]),
        $msg,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course_id]));
$PAGE->set_title('StudyQuest AI Analytics');
$PAGE->set_heading($course->fullname . ' – AI Analytics');
$PAGE->set_pagelayout('standard');

echo $OUTPUT->header();
echo $OUTPUT->heading('🤖 StudyQuest AI Analytics Dashboard');
echo html_writer::link(new moodle_url('/local/studyquestai/mastery.php', ['courseid' => $course_id]), 'Mastery analytics', ['class' => 'btn btn-outline-primary']);
echo html_writer::link(new moodle_url('/local/studyquestai/recommendations.php', ['courseid' => $course_id]), 'Recommendation analytics', ['class' => 'btn btn-outline-primary']);


if ($can_manage_review) {
    $rev_cfg = \local_studyquestai\local\quiz_review_service::get_course_settings($course_id);
    $managed_preview = \local_studyquestai\local\quiz_review_service::apply_policy_to_existing_quizzes($course_id, ['dry_run' => true]);
    $form_url = new moodle_url('/local/studyquestai/analytics.php', ['courseid' => $course_id]);
    ?>
    <div id="sqai-review-settings" style="background:#f8fbff;border:1px solid #b6d4fe;border-radius:10px;padding:18px 22px;margin:16px 0 24px 0;">
        <h3 style="margin:0 0 6px 0;">⚙️ Quiz Review Settings</h3>
        <p style="margin:0 0 12px 0;font-size:13px;color:#555;">
            Configure course-wide post-submission review defaults for StudyQuest AI diagnostic and adaptive quizzes. Answers, correctness, marks, and feedback always remain disabled during active attempts.
        </p>
        <form method="post" action="<?= $form_url->out(false) ?>">
            <input type="hidden" name="action" value="save_review_settings">
            <input type="hidden" name="sesskey" value="<?= sesskey() ?>">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:10px;margin-bottom:14px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" name="allow_attempt_review" value="1" <?= !empty($rev_cfg['allow_attempt_review']) ? 'checked' : '' ?>>
                    <span>Allow review of completed attempts</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" name="show_correctness" value="1" <?= !empty($rev_cfg['show_correctness']) ? 'checked' : '' ?>>
                    <span>Show correctness after submission</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" name="show_marks" value="1" <?= !empty($rev_cfg['show_marks']) ? 'checked' : '' ?>>
                    <span>Show awarded marks</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" name="show_right_answer" value="1" <?= !empty($rev_cfg['show_right_answer']) ? 'checked' : '' ?>>
                    <span>Show correct answers after submission</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" name="show_feedback" value="1" <?= !empty($rev_cfg['show_feedback']) ? 'checked' : '' ?>>
                    <span>Show available answer explanations and feedback</span>
                </label>
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                    <input type="checkbox" name="apply_existing" value="1">
                    <span>Apply settings to existing AI-generated assessments (<?= (int)$managed_preview['updated_count'] ?> need update / <?= (int)$managed_preview['managed_quizzes_found'] ?> total)</span>
                </label>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                <button type="submit" name="submit_mode" value="save" class="btn btn-secondary">Save Settings</button>
                <button type="submit" name="submit_mode" value="save_and_apply" class="btn btn-primary">Save &amp; Apply to Existing AI Assessments</button>
                <span style="font-size:12px;color:#666;">
                    Managed diagnostic quizzes: <strong><?= (int)$managed_preview['managed_quizzes_found'] ?></strong>
                    &nbsp;|&nbsp; Ordinary Moodle quizzes untouched: <strong><?= (int)$managed_preview['ordinary_quizzes_untouched_count'] ?></strong>
                </span>
            </div>
        </form>
    </div>
    <?php
}

// ── Step 9E: Student Question Challenges & Flag Triage Summary ────────────────
if (has_capability('local/studyquestai:reviewchallenges', $context)
    && $DB->get_manager()->table_exists('studyquestai_qreviews')
) {
    $qrev_summary = \local_studyquestai\local\challenge_service::get_teacher_dashboard_summary($course_id);
    $qrev_url = new moodle_url('/local/studyquestai/question_reviews.php', ['courseid' => $course_id]);
    ?>
    <div style="background:#fff;border:1px solid #d5dbe6;border-radius:8px;padding:16px 20px;margin:0 0 24px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <div>
            <h4 style="margin:0 0 6px;">🛡️ Question Challenges, AI Audit &amp; Regrading Workbench</h4>
            <div style="font-size:13px;color:#444;">
                Pending / Queued AI: <strong><?= (int)$qrev_summary['pending_ai'] ?></strong>
                (Not queued: <?= (int)$qrev_summary['submitted_not_queued'] ?>, Queued/Running: <?= (int)$qrev_summary['queued_count'] + (int)$qrev_summary['in_progress_count'] + (int)$qrev_summary['retry_scheduled_count'] ?>)
                &nbsp;|&nbsp; Awaiting Approval: <strong><?= (int)$qrev_summary['awaiting_teacher_approval'] ?></strong>
                &nbsp;|&nbsp; AI Defective: <strong><?= (int)$qrev_summary['ai_verdict_defective'] ?></strong>
                &nbsp;|&nbsp; Corrected / Invalidated: <strong><?= (int)$qrev_summary['corrected_count'] + (int)$qrev_summary['invalidated_count'] ?></strong>
                &nbsp;|&nbsp; Mode: <strong><?= htmlspecialchars(ucfirst((string)$qrev_summary['investigation_mode'])) ?></strong>
                &nbsp;|&nbsp; Personal Revisit Flags: <strong><?= (int)$qrev_summary['revisit_flags_only_count'] ?></strong>
            </div>
        </div>
        <a href="<?= $qrev_url->out(false) ?>" class="btn btn-primary">Open Question Reviews Workbench →</a>
    </div>
    <?php
}

// ── Fetch all AI-enabled folders ──────────────────────────────────────────
$folders = $DB->get_records_sql("
    SELECT sqf.*, f.name AS folder_name
    FROM {studyquestai_folder} sqf
    JOIN {course_modules} cm ON cm.id = sqf.folderid
    JOIN {folder} f ON f.id = cm.instance
    WHERE sqf.courseid = ? AND sqf.ai_enabled = 1
", [$course_id]);

if (empty($folders)) {
    echo $OUTPUT->notification('No AI-enabled folders found in this course.', 'info');
    echo $OUTPUT->footer();
    exit;
}

// ── Fetch students once (same for all folders — same course context) ───────
$student_role   = $DB->get_record('role', ['shortname' => 'student']);
$students       = $student_role
    ? get_role_users($student_role->id, $context, false,
          'u.id, u.firstname, u.lastname, u.email, u.username')
    : get_enrolled_users($context, 'mod/quiz:attempt');
$total_students = count($students);

// ── PHASE 1: Collect all per-folder data ──────────────────────────────────
// We run through every folder first (no HTML output yet) so we can build
// the cross-folder data needed by the two charts.
$collected = [];

foreach ($folders as $folder) {

    $d              = [];
    $d['folder']    = $folder;
    $d['folder_name'] = $folder->folder_name;

    // ── Opt-ins ────────────────────────────────────────────────────────────
    $optins           = $DB->get_records('studyquestai_optin',
                            ['folderid' => $folder->folderid, 'optin' => 1]);
    $opted_in_ids     = array_column($optins, 'userid');
    $d['total_optins']  = count($opted_in_ids);
    $d['opted_in_ids']  = $opted_in_ids;

    // ── Quiz stats ─────────────────────────────────────────────────────────
    $quiz_stats    = [];
    $quiz_attempts = 0;
    $avg_score     = 'N/A';
    $avg_score_pct = null;   // float used by Chart 1
    $quiz          = null;

    if ($folder->quiz_id) {
        $quiz_cm = get_coursemodule_from_id('quiz', $folder->quiz_id);
        $quiz    = $quiz_cm ? $DB->get_record('quiz', ['id' => $quiz_cm->instance]) : null;

        if ($quiz) {
            $attempts = $DB->get_records_sql("
                SELECT qa.userid, MAX(qa.sumgrades) AS best_sumgrades
                FROM {quiz_attempts} qa
                WHERE qa.quiz = ? AND qa.state = 'finished'
                GROUP BY qa.userid
            ", [$quiz->id]);

            $quiz_attempts = count($attempts);

            if ($quiz_attempts > 0) {
                $quiz_max  = $quiz->sumgrades ?: 1;
                $grade_max = $quiz->grade    ?: 100;
                $total_pct = 0;

                foreach ($attempts as $a) {
                    // Convert raw sumgrades → scaled grade value
                    $a->best_grade = round(($a->best_sumgrades / $quiz_max) * $grade_max, 5);
                    $total_pct    += ($a->best_sumgrades / $quiz_max) * 100;
                }
                $avg_score_pct = round($total_pct / $quiz_attempts, 1);
                $avg_score     = $avg_score_pct . '%';
                $quiz_stats    = $attempts;
            }
        }
    }

    $d['quiz']          = $quiz;
    $d['quiz_attempts'] = $quiz_attempts;
    $d['avg_score']     = $avg_score;
    $d['avg_score_pct'] = $avg_score_pct;
    $d['quiz_stats']    = $quiz_stats;

    // ── Per-student score map (userid → percentage 0-100, or null) ─────────
    // Algorithm: scale best_sumgrades against quiz.sumgrades to get a percentage.
    // null = student never finished an attempt on this topic's quiz.
    $student_scores_map = [];
    foreach ($students as $student) {
        if (isset($quiz_stats[$student->id])) {
            $max = ($quiz && $quiz->grade) ? $quiz->grade : 100;
            $student_scores_map[$student->id] = round(
                ($quiz_stats[$student->id]->best_grade / $max) * 100, 1
            );
        } else {
            $student_scores_map[$student->id] = null; // not attempted
        }
    }
    $d['student_scores_map'] = $student_scores_map;

    // ── Files ──────────────────────────────────────────────────────────────
    $fs           = get_file_storage();
    $fctx         = context_module::instance($folder->folderid);
    $d['files']   = $fs->get_area_files($fctx->id, 'mod_folder', 'content', 0, 'filename', false);

    $collected[] = $d;
}

// ── PHASE 2: Build chart data ──────────────────────────────────────────────

// ── Chart 1: Topic Performance ─────────────────────────────────────────────
// Algorithm: for each topic, record the average score percentage.
// Topics are sorted by average score ASCENDING so the weakest appear first —
// making it immediately obvious where students need the most help.
// Topics with no quiz or no attempts get a null value (shown as grey bar).
$chart1_unsorted = [];
foreach ($collected as $d) {
    $chart1_unsorted[] = [
        'name' => $d['folder_name'],
        'avg'  => $d['avg_score_pct'],  // null if no data
    ];
}
// Sort ascending (lowest first) so weakest topics stand out at the left
usort($chart1_unsorted, function($a, $b) {
    if ($a['avg'] === null && $b['avg'] === null) return 0;
    if ($a['avg'] === null) return 1;   // nulls go to the right
    if ($b['avg'] === null) return -1;
    return $a['avg'] <=> $b['avg'];     // ascending
});

$chart1_labels = array_map(fn($x) => $x['name'], $chart1_unsorted);
$chart1_avgs   = array_map(fn($x) => $x['avg'],  $chart1_unsorted);

// ── Chart 2: Per-Student Performance Across Topics ─────────────────────────
// Algorithm: build a matrix [student × topic] of score percentages.
// Topics appear in their original order (chronological — Week 1, Week 2…).
// Students who did not attempt a topic get null → shows as a gap in the line,
// making it easy to spot which topics a student skipped entirely.
$chart2_topic_labels = array_map(fn($d) => $d['folder_name'], $collected);
$chart2_datasets     = [];

foreach ($students as $s) {
    $scores = [];
    foreach ($collected as $d) {
        $scores[] = $d['student_scores_map'][$s->id]; // float or null
    }
    $chart2_datasets[] = [
        'label' => $s->firstname . ' ' . $s->lastname,
        'data'  => $scores,
    ];
}

// Chart.js colour palette (8 distinct colours, cycles if more students)
$palette = ['#2196F3','#E91E63','#4CAF50','#FF9800','#9C27B0','#00BCD4','#FF5722','#795548'];

// JSON-encode for inline JS
$js_c1_labels   = json_encode($chart1_labels);
$js_c1_avgs     = json_encode($chart1_avgs);
$js_c2_labels   = json_encode($chart2_topic_labels);
$js_c2_datasets = json_encode($chart2_datasets);
$js_palette     = json_encode($palette);

?>
<!-- ════════════════════════════════════════════════════════════════════════
     Charts Section
     ════════════════════════════════════════════════════════════════════════ -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<style>
.sq-charts-row {
    display: flex;
    gap: 24px;
    flex-wrap: wrap;
    margin: 20px 0 36px;
}
.sq-chart-box {
    flex: 1;
    min-width: 320px;
    background: #fff;
    border-radius: 12px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.09);
    padding: 20px 24px 16px;
}
.sq-chart-box h3 {
    margin: 0 0 4px;
    font-size: 15px;
    font-weight: 700;
    color: #333;
}
.sq-chart-subtitle {
    font-size: 12px;
    color: #888;
    margin: 0 0 14px;
}
.sq-legend-row {
    display: flex;
    gap: 14px;
    flex-wrap: wrap;
    margin-top: 10px;
    font-size: 11.5px;
    color: #666;
}
.sq-dot {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 50%;
    margin-right: 4px;
    vertical-align: middle;
}
</style>

<div class="sq-charts-row">

    <!-- Chart 1: Topic averages bar chart -->
    <div class="sq-chart-box">
        <h3>📊 Topic Performance — Average Scores</h3>
        <p class="sq-chart-subtitle">Sorted lowest → highest &nbsp;|&nbsp; Focus on the red bars first</p>
        <canvas id="sqTopicChart"></canvas>
        <div class="sq-legend-row">
            <span><span class="sq-dot" style="background:#F44336"></span>Needs focus (&lt;50%)</span>
            <span><span class="sq-dot" style="background:#FF9800"></span>Average (50–69%)</span>
            <span><span class="sq-dot" style="background:#4CAF50"></span>Strong (≥70%)</span>
            <span><span class="sq-dot" style="background:#B0BEC5"></span>No data</span>
        </div>
    </div>

    <!-- Chart 2: Per-student performance line chart -->
    <div class="sq-chart-box">
        <h3>👤 Individual Student Performance</h3>
        <p class="sq-chart-subtitle">Each line = one student &nbsp;|&nbsp; Gaps = topic not attempted</p>
        <canvas id="sqStudentChart"></canvas>
    </div>

</div>

<script>
(function () {

    /* ── shared data ────────────────────────────────────────── */
    const c1Labels   = <?= $js_c1_labels ?>;
    const c1Avgs     = <?= $js_c1_avgs ?>;
    const c2Labels   = <?= $js_c2_labels ?>;
    const c2Datasets = <?= $js_c2_datasets ?>;
    const palette    = <?= $js_palette ?>;

    /* ── Chart 1: Topic Performance Bar Chart ───────────────────────────────
     *
     * Algorithm:
     *  1. Map each avg to a colour: null → grey, <50 → red, <70 → orange, ≥70 → green
     *  2. Replace null with 0 for rendering; tooltip shows "No data" for those bars
     *  3. Draw a dashed horizontal reference line at 70% (passing threshold)
     * ──────────────────────────────────────────────────────────────────── */
    const barColors = c1Avgs.map(v =>
        v === null ? '#B0BEC5' : v >= 70 ? '#4CAF50' : v >= 50 ? '#FF9800' : '#F44336'
    );
    const barData = c1Avgs.map(v => v === null ? 0 : v);

    // Plugin: draws a dashed 70% threshold line
    const thresholdLinePlugin = {
        id: 'thresholdLine',
        afterDraw(chart) {
            const { ctx, chartArea: { left, right }, scales: { y } } = chart;
            const yPos = y.getPixelForValue(70);
            ctx.save();
            ctx.setLineDash([6, 4]);
            ctx.strokeStyle = '#9E9E9E';
            ctx.lineWidth = 1.5;
            ctx.beginPath();
            ctx.moveTo(left, yPos);
            ctx.lineTo(right, yPos);
            ctx.stroke();
            ctx.setLineDash([]);
            // label
            ctx.fillStyle = '#9E9E9E';
            ctx.font = '11px sans-serif';
            ctx.fillText('70% threshold', right - 90, yPos - 5);
            ctx.restore();
        }
    };

    new Chart(document.getElementById('sqTopicChart'), {
        type: 'bar',
        plugins: [thresholdLinePlugin],
        data: {
            labels: c1Labels,
            datasets: [{
                label: 'Average Score (%)',
                data: barData,
                backgroundColor: barColors,
                borderRadius: 6,
                borderSkipped: false,
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: ctx =>
                            c1Avgs[ctx.dataIndex] === null
                                ? 'No quiz data'
                                : 'Avg: ' + ctx.raw.toFixed(1) + '%'
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    max: 100,
                    ticks: { callback: v => v + '%' },
                    grid: { color: '#f0f0f0' }
                },
                x: {
                    grid: { display: false },
                    ticks: {
                        maxRotation: 30,
                        callback: function(val) {
                            // Truncate long names
                            const label = this.getLabelForValue(val);
                            return label.length > 20 ? label.slice(0, 18) + '…' : label;
                        }
                    }
                }
            }
        }
    });

    /* ── Chart 2: Per-Student Performance Line Chart ────────────────────────
     *
     * Algorithm:
     *  1. Each dataset = one student, data array indexed by topic (same order as c2Labels)
     *  2. null values = student did not attempt that topic → spanGaps: false creates
     *     visible breaks in the line so the professor immediately sees skipped topics
     *  3. Each student gets a colour from the palette (cycles if more than 8 students)
     *  4. Points are rendered with radius 5 so individual scores are easy to click/hover
     * ──────────────────────────────────────────────────────────────────── */
    const styledDatasets = c2Datasets.map((ds, i) => ({
        label:           ds.label,
        data:            ds.data,
        borderColor:     palette[i % palette.length],
        backgroundColor: palette[i % palette.length] + '33',
        pointBackgroundColor: palette[i % palette.length],
        tension:         0.35,
        pointRadius:     5,
        pointHoverRadius: 8,
        spanGaps:        false,   // gaps for null = topic not attempted
        borderWidth:     2.5,
    }));

    new Chart(document.getElementById('sqStudentChart'), {
        type: 'line',
        data: {
            labels: c2Labels,
            datasets: styledDatasets,
        },
        options: {
            responsive: true,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: {
                    position: 'bottom',
                    labels: { boxWidth: 12, font: { size: 11 }, padding: 10 }
                },
                tooltip: {
                    callbacks: {
                        label: ctx =>
                            ctx.raw === null
                                ? ctx.dataset.label + ': Not attempted'
                                : ctx.dataset.label + ': ' + ctx.raw + '%'
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    max: 100,
                    ticks: { callback: v => v + '%' },
                    grid: { color: '#f0f0f0' }
                },
                x: {
                    grid: { display: false },
                    ticks: {
                        maxRotation: 30,
                        callback: function(val) {
                            const label = this.getLabelForValue(val);
                            return label.length > 20 ? label.slice(0, 18) + '…' : label;
                        }
                    }
                }
            }
        }
    });

})();
</script>

<?php
// ── PHASE 3: Per-folder detail tables ─────────────────────────────────────
foreach ($collected as $d) {
    $folder    = $d['folder'];
    $quiz      = $d['quiz'];
    $quiz_stats = $d['quiz_stats'];

    echo html_writer::tag('h3', '📁 ' . htmlspecialchars($d['folder_name']));

    // Summary cards
    $cards = [
        ['📚 Total Students', $total_students,       '#e3f2fd'],
        ['✅ Notes Accessed', $d['total_optins'],     '#e8f5e9'],
        ['📝 Quiz Attempted', $d['quiz_attempts'],    '#fff3e0'],
        ['⭐ Avg Score',      $d['avg_score'],        '#f3e5f5'],
    ];

    echo html_writer::start_div('', ['style' =>
        'display:flex;gap:16px;flex-wrap:wrap;margin:12px 0;']);

    foreach ($cards as [$label, $val, $bg]) {
        echo html_writer::tag('div',
            html_writer::tag('div', $label,
                ['style' => 'font-size:12px;color:#555;margin-bottom:4px;']) .
            html_writer::tag('div', $val,
                ['style' => 'font-size:26px;font-weight:bold;color:#333;']),
            ['style' => "background:$bg;border-radius:10px;padding:16px 24px;
                         min-width:130px;text-align:center;box-shadow:0 1px 4px #0001;"]);
    }
    echo html_writer::end_div();

    // Per-student breakdown table
    echo html_writer::tag('h4', 'Student Breakdown');
    $table = new html_table();
    $table->head = ['Student', 'Opted In?', 'Quiz Attempted?', 'Best Score'];
    $table->attributes['class'] = 'generaltable';

    foreach ($students as $student) {
        $opted   = in_array($student->id, $d['opted_in_ids']) ? '✅ Yes' : '❌ No';
        $attempt = '❌ No';
        $score   = '—';

        if (isset($quiz_stats[$student->id])) {
            $attempt = '✅ Yes';
            $max     = ($quiz && $quiz->grade) ? $quiz->grade : 100;
            $score   = round(($quiz_stats[$student->id]->best_grade / $max) * 100, 1) . '%';
        }

        $table->data[] = [fullname($student), $opted, $attempt, $score];
    }
    echo html_writer::table($table);

    // Individual Diagnostic Assessments (Step 7)
    $diag_assessments = $DB->get_records_sql("
        SELECT a.*, u.firstname, u.lastname, d.doc_version
          FROM {studyquestai_assessments} a
          JOIN {user} u ON u.id = a.userid
          JOIN {studyquestai_documents} d ON d.id = a.documentid
         WHERE a.courseid = ? AND a.folderid = ?
      ORDER BY u.lastname ASC, a.doc_version DESC
    ", [$course_id, $folder->folderid]);

    if (!empty($diag_assessments)) {
        echo html_writer::tag('h4', 'Student Diagnostic Assessments');
        $dtable = new html_table();
        $dtable->head = ['Student', 'Doc Version', 'History Class', 'Status', 'Questions (Bank/Gen)', 'Best Score', 'Extracted Responses (Elig/Flag/Excl)', 'Inspect Quiz'];
        $dtable->attributes['class'] = 'generaltable';

        $has_resp_table = $DB->get_manager()->table_exists('studyquestai_responses');
        foreach ($diag_assessments as $da) {
            $eff = \local_studyquestai\local\assessment_service::compute_effective_assessment_status($da, (int)$da->userid);
            $score_str = $eff['best_score_pct'] !== null ? ($eff['best_score_pct'] . '%') : '—';
            $resp_cell = '—';
            if ($has_resp_table) {
                $rcounts = $DB->get_records_sql(
                    "SELECT evidence_status, COUNT(id) AS cnt
                       FROM {studyquestai_responses}
                      WHERE assessmentid = ?
                   GROUP BY evidence_status",
                    [$da->id]
                );
                $el = isset($rcounts['eligible']) ? (int)$rcounts['eligible']->cnt : 0;
                $fl = isset($rcounts['pending_review']) ? (int)$rcounts['pending_review']->cnt : 0;
                $ex = isset($rcounts['excluded']) ? (int)$rcounts['excluded']->cnt : 0;
                if (($el + $fl + $ex) > 0) {
                    $resp_cell = "{$el} / {$fl} / {$ex}";
                }
            }
            $inspect = !empty($da->quiz_cmid)
                ? html_writer::link(new moodle_url('/mod/quiz/view.php', ['id' => $da->quiz_cmid]), '🔍 Open Quiz', ['target' => '_blank'])
                : '—';
            $dtable->data[] = [
                htmlspecialchars(trim($da->firstname . ' ' . $da->lastname)),
                'v' . (int)$da->doc_version,
                htmlspecialchars($da->history_status ?: '—'),
                htmlspecialchars($eff['status']),
                (int)$da->actual_count . ' (' . (int)$da->bank_reused_count . '/' . (int)$da->generated_count . ')',
                $score_str,
                $resp_cell,
                $inspect,
            ];
        }
        echo html_writer::table($dtable);
    }

    // Files in folder
    if ($d['files']) {
        echo html_writer::tag('h4', 'Files in This Folder');
        $ul = '';
        foreach ($d['files'] as $file) {
            $icon = pathinfo($file->get_filename(), PATHINFO_EXTENSION) === 'pdf' ? '📄' : '📎';
            $ul  .= html_writer::tag('li', $icon . ' ' . htmlspecialchars($file->get_filename()));
        }
        echo html_writer::tag('ul', $ul);
    }

    echo html_writer::tag('hr', '');
}

echo $OUTPUT->footer();
