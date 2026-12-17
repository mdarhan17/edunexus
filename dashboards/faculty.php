<?php
/** Faculty dashboard — included by dashboard.php */
$fac = my_faculty();
$fid = (int) ($fac['id'] ?? 0);
$subjects = rows('SELECT sb.*, c.code AS course_code,
                         (SELECT COUNT(*) FROM students s WHERE s.course_id = sb.course_id AND s.semester = sb.semester AND s.status = \'active\') AS students
                  FROM subjects sb JOIN courses c ON c.id = sb.course_id WHERE sb.faculty_id = ? ORDER BY c.code, sb.semester', [$fid]);
$subjectIds = array_map('intval', array_column($subjects, 'id'));
$studentCount = (int) val("SELECT COUNT(DISTINCT s.id) FROM students s JOIN subjects sb ON sb.course_id = s.course_id AND sb.semester = s.semester
                           WHERE sb.faculty_id = ? AND s.status = 'active'", [$fid]);
$toGrade = (int) val("SELECT COUNT(*) FROM assignment_submissions sm JOIN assignments a ON a.id = sm.assignment_id
                      JOIN subjects sb ON sb.id = a.subject_id WHERE sb.faculty_id = ? AND sm.status <> 'graded'", [$fid]);
$avgAtt = row("SELECT COUNT(*) AS total, COALESCE(SUM(status IN ('present','late')), 0) AS attended FROM attendance
               WHERE subject_id IN (" . in_marks($subjectIds) . ") AND att_date >= CURDATE() - INTERVAL 30 DAY", $subjectIds);
$periods = periods_today('t.faculty_id = ?', [$fid]);
$markedToday = $subjectIds ? array_map('intval', array_column(rows('SELECT DISTINCT subject_id FROM attendance WHERE att_date = CURDATE() AND subject_id IN (' . in_marks($subjectIds) . ')', $subjectIds), 'subject_id')) : [];
$unmarked = array_filter($periods, fn($p) => !in_array((int) $p['subject_id'], $markedToday, true));
$bySubject = $subjectIds ? rows("SELECT sb.code, sb.name, COUNT(a.id) AS total, COALESCE(SUM(a.status IN ('present','late')), 0) AS attended
                                 FROM subjects sb LEFT JOIN attendance a ON a.subject_id = sb.id AND a.att_date >= CURDATE() - INTERVAL 30 DAY
                                 WHERE sb.faculty_id = ? GROUP BY sb.id ORDER BY sb.code", [$fid]) : [];
$submissions = rows("SELECT sm.*, a.title, a.id AS assignment_id, sb.code, u.name, u.avatar FROM assignment_submissions sm
                     JOIN assignments a ON a.id = sm.assignment_id JOIN subjects sb ON sb.id = a.subject_id
                     JOIN students s ON s.id = sm.student_id JOIN users u ON u.id = s.user_id
                     WHERE sb.faculty_id = ? AND sm.status <> 'graded' ORDER BY sm.submitted_at DESC LIMIT 6", [$fid]);
$exams = rows("SELECT DISTINCT e.*, c.code AS course_code FROM exams e JOIN courses c ON c.id = e.course_id
               JOIN subjects sb ON sb.course_id = e.course_id AND sb.semester = e.semester
               WHERE sb.faculty_id = ? AND e.end_date >= CURDATE() - INTERVAL 7 DAY ORDER BY e.start_date LIMIT 5", [$fid]);
$pendingMarks = rows("SELECT e.id AS exam_id, e.name, sb.id AS subject_id, sb.code, c.code AS course_code
                      FROM exams e JOIN subjects sb ON sb.course_id = e.course_id AND sb.semester = e.semester JOIN courses c ON c.id = e.course_id
                      WHERE sb.faculty_id = ? AND e.status = 'completed' AND e.is_published = 0
                        AND NOT EXISTS (SELECT 1 FROM results r WHERE r.exam_id = e.id AND r.subject_id = sb.id) LIMIT 4", [$fid]);
$leaves = (int) val("SELECT COUNT(*) FROM leave_requests l JOIN users u ON u.id = l.user_id WHERE l.status = 'pending' AND u.role = 'student'");
$notices = rows("SELECT * FROM notices WHERE audience IN ('all','faculty') AND publish_date <= CURDATE() AND (expiry_date IS NULL OR expiry_date >= CURDATE())
                 ORDER BY publish_date DESC LIMIT 3");
?>
<section class="today">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
        <div>
            <div class="today-date"><i class="bi bi-calendar-event"></i><?= e(date('l, j F Y')) ?></div>
            <h2><?= e(greeting()) ?>, <?= e($me['name']) ?></h2>
            <p>
                <?= count($periods) ? 'You teach ' . count($periods) . ' ' . (count($periods) === 1 ? 'class' : 'classes') . ' today.' : 'You have no classes today.' ?>
                <?= $unmarked ? count($unmarked) . ' still need attendance.' : (count($periods) ? 'Attendance is complete for today.' : '') ?>
            </p>
        </div>
        <div class="today-actions mt-0">
            <a class="btn-today solid" href="<?= e(url('attendance.php')) ?>"><i class="bi bi-check2-square"></i>Mark attendance</a>
            <a class="btn-today" href="<?= e(url('results.php')) ?>"><i class="bi bi-pencil-square"></i>Enter marks</a>
            <a class="btn-today" href="<?= e(url('assignments.php?open=assignmentModal')) ?>"><i class="bi bi-journal-plus"></i>New assignment</a>
        </div>
    </div>
    <?= render_periods($periods, true) ?>
</section>

<div class="kpis mb-4">
    <a class="kpi" href="<?= e(url('subjects.php')) ?>">
        <div class="kpi-label"><i class="bi bi-book"></i>My subjects</div>
        <div class="kpi-value"><?= count($subjects) ?></div>
        <div class="kpi-foot"><?= e($fac['department_name'] ?? '') ?></div>
    </a>
    <a class="kpi" href="<?= e(url('students.php')) ?>">
        <div class="kpi-label"><i class="bi bi-people"></i>My students</div>
        <div class="kpi-value"><?= $studentCount ?></div>
        <div class="kpi-foot">In classes you teach</div>
    </a>
    <a class="kpi" href="<?= e(url('assignments.php')) ?>">
        <div class="kpi-label"><i class="bi bi-journal-check"></i>Submissions to grade</div>
        <div class="kpi-value"><?= $toGrade ?></div>
        <div class="kpi-foot"><?= $toGrade ? 'Waiting for marks and feedback' : 'All caught up' ?></div>
    </a>
    <a class="kpi" href="<?= e(url('attendance.php?tab=report')) ?>">
        <div class="kpi-label"><i class="bi bi-graph-up"></i>Average attendance</div>
        <div class="kpi-value"><?= pct($avgAtt['attended'], $avgAtt['total']) ?><small>%</small></div>
        <div class="kpi-foot">Your subjects, last 30 days</div>
    </a>
</div>

<div class="row grid-gap mb-4">
    <div class="col-xl-7">
        <div class="panel h-100">
            <div class="panel-head flat">
                <div><h3 class="panel-title">Attendance by subject</h3><p class="panel-sub">Last 30 days. The dashed line marks the <?= MIN_ATTENDANCE ?>% requirement.</p></div>
                <a class="panel-link" href="<?= e(url('attendance.php?tab=report')) ?>">Detailed report</a>
            </div>
            <div class="panel-body pt-2"><div class="chart-box"><canvas id="subChart" role="img" aria-label="Attendance by subject"></canvas></div></div>
        </div>
    </div>
    <div class="col-xl-5">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Submissions to grade</h3><a class="panel-link" href="<?= e(url('assignments.php')) ?>">All assignments</a></div>
            <?php if (!$submissions): ?>
                <?= empty_state('journal-check', 'Nothing to grade', 'Student submissions will appear here as they arrive.') ?>
            <?php endif; ?>
            <?php foreach ($submissions as $s): ?>
                <a class="list-row" href="<?= e(url('assignment_view.php?id=' . $s['assignment_id'])) ?>">
                    <?= avatar($s['name'], $s['avatar'], 'sm') ?>
                    <div class="list-main"><div class="list-title"><?= e($s['name']) ?></div><div class="list-sub"><?= e($s['code']) ?>: <?= e($s['title']) ?></div></div>
                    <div class="list-end"><?= badge($s['status']) ?><div class="mt-1"><?= e(ago($s['submitted_at'])) ?></div></div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="row grid-gap">
    <div class="col-lg-4">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Marks to enter</h3><a class="panel-link" href="<?= e(url('results.php')) ?>">Marks entry</a></div>
            <?php if (!$pendingMarks): ?><?= empty_state('check2-circle', 'All marks entered', 'Completed exams with missing marks for your subjects appear here.') ?><?php endif; ?>
            <?php foreach ($pendingMarks as $pm): ?>
                <a class="list-row" href="<?= e(url('results.php?exam_id=' . $pm['exam_id'] . '&subject_id=' . $pm['subject_id'])) ?>">
                    <span class="icon-chip warning"><i class="bi bi-pencil-square"></i></span>
                    <div class="list-main"><div class="list-title"><?= e($pm['name']) ?></div><div class="list-sub"><?= e($pm['course_code']) ?>, <?= e($pm['code']) ?></div></div>
                    <i class="bi bi-chevron-right text-muted-2"></i>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Examinations</h3><a class="panel-link" href="<?= e(url('exams.php')) ?>">Schedule</a></div>
            <?php if (!$exams): ?><?= empty_state('clipboard-check', 'No exams this week') ?><?php endif; ?>
            <?php foreach ($exams as $x): ?>
                <div class="list-row">
                    <div class="date-chip"><span><?= e(date('M', strtotime($x['start_date']))) ?></span><strong><?= e(date('d', strtotime($x['start_date']))) ?></strong></div>
                    <div class="list-main"><div class="list-title"><?= e($x['name']) ?></div><div class="list-sub"><?= e($x['course_code']) ?> semester <?= (int) $x['semester'] ?></div></div>
                    <?= badge($x['status']) ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Notices for staff</h3><a class="panel-link" href="<?= e(url('notices.php')) ?>">Notice board</a></div>
            <?php if ($leaves): ?>
                <a class="list-row" href="<?= e(url('leaves.php?tab=review')) ?>">
                    <span class="icon-chip violet"><i class="bi bi-calendar2-week"></i></span>
                    <div class="list-main"><div class="list-title"><?= $leaves ?> student leave <?= $leaves === 1 ? 'request' : 'requests' ?></div><div class="list-sub">Waiting for review</div></div>
                    <i class="bi bi-chevron-right text-muted-2"></i>
                </a>
            <?php endif; ?>
            <?php foreach ($notices as $n): ?>
                <a class="list-row" href="<?= e(url('notices.php')) ?>">
                    <span class="icon-chip <?= $n['priority'] === 'urgent' ? 'danger' : ($n['priority'] === 'important' ? 'warning' : '') ?>"><i class="bi bi-megaphone"></i></span>
                    <div class="list-main"><div class="list-title"><?= e($n['title']) ?></div><div class="list-sub"><?= e(fdate($n['publish_date'])) ?></div></div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php
$labels = array_column($bySubject, 'code');
$vals = array_map(fn($r) => pct($r['attended'], $r['total']), $bySubject);
script('
const C = window.EDXCharts;
const thresholdLine = { id: "threshold", afterDatasetsDraw(chart) {
    const y = chart.scales.y.getPixelForValue(' . MIN_ATTENDANCE . '), { left, right } = chart.chartArea, ctx = chart.ctx;
    ctx.save(); ctx.setLineDash([5, 4]); ctx.strokeStyle = C.css("--status-critical"); ctx.lineWidth = 1.5;
    ctx.beginPath(); ctx.moveTo(left, y); ctx.lineTo(right, y); ctx.stroke(); ctx.restore(); } };
C.make("subChart", () => ({
    type: "bar",
    data: { labels: ' . json_encode($labels) . ', datasets: [{ label: "Attendance", data: ' . json_encode($vals) . ', backgroundColor: C.css("--series-1"), maxBarThickness: 44 }] },
    options: { scales: C.axes({ y: { min: 0, max: 100, ticks: { callback: v => v + "%", stepSize: 25, padding: 8 } } }),
        plugins: { tooltip: { callbacks: { title: i => ' . json_encode(array_column($bySubject, 'name')) . '[i[0].dataIndex], label: c => " Attendance " + c.parsed.y + "%" } } } },
    plugins: [thresholdLine]
}));
');
