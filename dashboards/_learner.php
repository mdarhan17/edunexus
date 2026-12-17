<?php
/**
 * Shared dashboard body for students and parents. Expects $s (student row) and $isParent.
 */
$sid = (int) $s['id'];
$overall = attendance_overall($sid);
$subjectsAtt = attendance_by_subject($sid, (int) $s['course_id'], (int) $s['semester']);
$exams = student_exam_summaries($sid);
$latest = $exams ? end($exams) : null;
$fees = fee_summary($sid);
$periods = periods_today('t.course_id = ? AND t.semester = ? AND t.section = ?', [$s['course_id'], $s['semester'], $s['section']]);
$pendingAsg = rows("SELECT a.*, sb.name AS subject_name, sb.code FROM assignments a JOIN subjects sb ON sb.id = a.subject_id
                    LEFT JOIN assignment_submissions sm ON sm.assignment_id = a.id AND sm.student_id = ?
                    WHERE sb.course_id = ? AND sb.semester = ? AND sm.id IS NULL AND a.due_date >= NOW() ORDER BY a.due_date LIMIT 5",
    [$sid, $s['course_id'], $s['semester']]);
$pendingCount = (int) val("SELECT COUNT(*) FROM assignments a JOIN subjects sb ON sb.id = a.subject_id
                           LEFT JOIN assignment_submissions sm ON sm.assignment_id = a.id AND sm.student_id = ?
                           WHERE sb.course_id = ? AND sb.semester = ? AND sm.id IS NULL AND a.due_date >= NOW()", [$sid, $s['course_id'], $s['semester']]);
$upcomingExams = rows('SELECT * FROM exams WHERE course_id = ? AND semester = ? AND end_date >= CURDATE() ORDER BY start_date LIMIT 3', [$s['course_id'], $s['semester']]);
$aud = $isParent ? 'parent' : 'student';
$notices = rows("SELECT * FROM notices WHERE audience IN ('all', ?) AND publish_date <= CURDATE() AND (expiry_date IS NULL OR expiry_date >= CURDATE())
                 ORDER BY FIELD(priority, 'urgent', 'important', 'normal'), publish_date DESC LIMIT 4", [$aud]);
$absences = rows("SELECT a.att_date, a.status, sb.name FROM attendance a JOIN subjects sb ON sb.id = a.subject_id
                  WHERE a.student_id = ? AND a.status IN ('absent','late') ORDER BY a.att_date DESC LIMIT 5", [$sid]);
$low = array_filter($subjectsAtt, fn($r) => $r['total'] > 0 && $r['pct'] < MIN_ATTENDANCE);
$who = $isParent ? first_name($s['name']) : 'You';
?>
<section class="today">
    <div class="row g-4 align-items-center">
        <div class="col-lg mw-0">
            <div class="today-date"><i class="bi bi-calendar-event"></i><?= e(date('l, j F Y')) ?></div>
            <h2><?= e(greeting()) ?>, <?= e(first_name($me['name'])) ?></h2>
            <p class="mb-3">
                <?php if ($isParent): ?>
                    <?= e($s['name']) ?> is in <?= e($s['course_code']) ?> semester <?= (int) $s['semester'] ?>, section <?= e($s['section']) ?> (roll <?= e($s['roll_no']) ?>). Here is the timetable for today.
                <?php else: ?>
                    <?= e($s['course_name']) ?>, semester <?= (int) $s['semester'] ?>, section <?= e($s['section']) ?>. Roll number <?= e($s['roll_no']) ?>.
                <?php endif; ?>
            </p>
            <?= render_periods($periods) ?>
        </div>
        <div class="col-lg-auto">
            <div class="ring" style="--v:<?= $overall['pct'] ?>;--size:124px">
                <div><strong><?= $overall['pct'] ?>%</strong><small>attendance</small></div>
            </div>
        </div>
    </div>
</section>

<?php if ($low): ?>
    <div class="callout warning mb-4"><i class="bi bi-exclamation-triangle"></i>
        <div><strong><?= e($who) ?> <?= $isParent ? 'is' : 'are' ?> below <?= MIN_ATTENDANCE ?>% in <?= count($low) ?> <?= count($low) === 1 ? 'subject' : 'subjects' ?>:</strong>
            <?= e(implode(', ', array_map(fn($r) => $r['name'] . ' (' . $r['pct'] . '%)', $low))) ?>. Students below the requirement may not be allowed to sit end semester exams.</div>
    </div>
<?php endif; ?>

<div class="kpis mb-4">
    <a class="kpi" href="<?= e(url('attendance.php')) ?>">
        <div class="kpi-label"><i class="bi bi-check2-square"></i>Attendance</div>
        <div class="kpi-value"><?= $overall['pct'] ?><small>%</small></div>
        <div class="kpi-foot"><?= (int) $overall['attended'] ?> of <?= (int) $overall['total'] ?> classes attended</div>
    </a>
    <a class="kpi" href="<?= e(url('results.php')) ?>">
        <div class="kpi-label"><i class="bi bi-award"></i>Latest result</div>
        <div class="kpi-value"><?= $latest ? $latest['pct'] . '<small>%</small>' : '—' ?></div>
        <div class="kpi-foot"><?= $latest ? e($latest['name']) . ', grade ' . e(grade_for($latest['pct'])) : 'No results published yet' ?></div>
    </a>
    <a class="kpi" href="<?= e(url('assignments.php')) ?>">
        <div class="kpi-label"><i class="bi bi-journal-text"></i>Assignments due</div>
        <div class="kpi-value"><?= $pendingCount ?></div>
        <div class="kpi-foot"><?= $pendingAsg ? 'Next: ' . e(fdate($pendingAsg[0]['due_date'], 'd M, g:i A')) : 'Nothing pending' ?></div>
    </a>
    <a class="kpi" href="<?= e(url('fees.php')) ?>">
        <div class="kpi-label"><i class="bi bi-wallet2"></i>Fee balance</div>
        <div class="kpi-value"><?= e(money($fees['balance'])) ?></div>
        <div class="kpi-foot"><?= (float) $fees['overdue'] > 0 ? '<span class="text-danger-2 fw-600">' . e(money($fees['overdue'])) . ' overdue</span>' : ($fees['balance'] > 0 ? 'Not yet due' : 'All fees paid') ?></div>
    </a>
</div>

<div class="row grid-gap mb-4">
    <div class="col-xl-6">
        <div class="panel h-100">
            <div class="panel-head flat"><div><h3 class="panel-title">Attendance by subject</h3><p class="panel-sub">This semester. Dashed line: <?= MIN_ATTENDANCE ?>% requirement.</p></div>
                <a class="panel-link" href="<?= e(url('attendance.php')) ?>">Full record</a></div>
            <div class="panel-body pt-2"><div class="chart-box"><canvas id="subAtt" role="img" aria-label="Attendance by subject"></canvas></div></div>
        </div>
    </div>
    <div class="col-xl-6">
        <div class="panel h-100">
            <div class="panel-head flat"><div><h3 class="panel-title">Exam performance</h3><p class="panel-sub">Percentage in each published exam compared with the class average</p></div>
                <a class="panel-link" href="<?= e(url('results.php')) ?>">Report card</a></div>
            <div class="panel-body pt-2">
                <?php if ($exams): ?>
                    <div class="legend mb-2"><span><i style="background:var(--series-1)"></i><?= $isParent ? e(first_name($s['name'])) : 'You' ?></span><span><i style="background:var(--series-2)"></i>Class average</span></div>
                    <div class="chart-box" style="height:240px"><canvas id="examTrend" role="img" aria-label="Exam performance"></canvas></div>
                <?php else: ?>
                    <?= empty_state('award', 'No published results', 'Results appear here once the examination cell publishes them.') ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="row grid-gap">
    <div class="col-lg-4">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Assignments due</h3><a class="panel-link" href="<?= e(url('assignments.php')) ?>">All assignments</a></div>
            <?php if (!$pendingAsg): ?><?= empty_state('check2-circle', 'Nothing due', 'New assignments from faculty will appear here.') ?><?php endif; ?>
            <?php foreach ($pendingAsg as $a):
                $hours = (strtotime($a['due_date']) - time()) / 3600; ?>
                <a class="list-row" href="<?= e(url('assignments.php')) ?>">
                    <span class="icon-chip <?= $hours < 48 ? 'warning' : '' ?>"><i class="bi bi-journal-text"></i></span>
                    <div class="list-main"><div class="list-title"><?= e($a['title']) ?></div><div class="list-sub"><?= e($a['code']) ?>, due <?= e(fdate($a['due_date'], 'd M, g:i A')) ?></div></div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="panel h-100">
            <?php if ($isParent): ?>
                <div class="panel-head"><h3 class="panel-title">Recent absences</h3><a class="panel-link" href="<?= e(url('attendance.php')) ?>">Attendance</a></div>
                <?php if (!$absences): ?><?= empty_state('emoji-smile', 'No absences', 'Absent and late marks will be listed here.') ?><?php endif; ?>
                <?php foreach ($absences as $ab): ?>
                    <div class="list-row">
                        <div class="date-chip"><span><?= e(date('M', strtotime($ab['att_date']))) ?></span><strong><?= e(date('d', strtotime($ab['att_date']))) ?></strong></div>
                        <div class="list-main"><div class="list-title"><?= e($ab['name']) ?></div><div class="list-sub"><?= e(date('l', strtotime($ab['att_date']))) ?></div></div>
                        <?= badge($ab['status']) ?>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="panel-head"><h3 class="panel-title">Upcoming exams</h3><a class="panel-link" href="<?= e(url('exams.php')) ?>">Schedule</a></div>
                <?php if (!$upcomingExams): ?><?= empty_state('clipboard-check', 'No exams scheduled') ?><?php endif; ?>
                <?php foreach ($upcomingExams as $x): ?>
                    <div class="list-row">
                        <div class="date-chip"><span><?= e(date('M', strtotime($x['start_date']))) ?></span><strong><?= e(date('d', strtotime($x['start_date']))) ?></strong></div>
                        <div class="list-main"><div class="list-title"><?= e($x['name']) ?></div><div class="list-sub"><?= e(fdate($x['start_date'], 'd M')) ?> to <?= e(fdate($x['end_date'], 'd M')) ?>, <?= (int) $x['max_marks'] ?> marks</div></div>
                        <?= badge($x['status']) ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Notices</h3><a class="panel-link" href="<?= e(url('notices.php')) ?>">Notice board</a></div>
            <?php if (!$notices): ?><?= empty_state('megaphone', 'No notices') ?><?php endif; ?>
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
script('
const C = window.EDXCharts;
const thresholdLine = { id: "threshold", afterDatasetsDraw(chart) {
    const x = chart.scales.x.getPixelForValue(' . MIN_ATTENDANCE . '), { top, bottom } = chart.chartArea, ctx = chart.ctx;
    ctx.save(); ctx.setLineDash([5, 4]); ctx.strokeStyle = C.css("--status-critical"); ctx.lineWidth = 1.5;
    ctx.beginPath(); ctx.moveTo(x, top); ctx.lineTo(x, bottom); ctx.stroke(); ctx.restore(); } };
C.make("subAtt", () => ({
    type: "bar",
    data: { labels: ' . json_encode(array_column($subjectsAtt, 'name')) . ', datasets: [{ label: "Attendance", data: ' . json_encode(array_column($subjectsAtt, 'pct')) . ', backgroundColor: C.css("--series-1"), maxBarThickness: 22 }] },
    options: { indexAxis: "y", scales: C.axes({ x: { min: 0, max: 100, grid: { color: C.css("--border"), drawTicks: false }, border: { display: false }, ticks: { callback: v => v + "%", stepSize: 25 } }, y: { grid: { display: false } } }),
        plugins: { tooltip: { callbacks: { label: c => " Attendance " + c.parsed.x + "%" } } } },
    plugins: [thresholdLine]
}));
C.make("examTrend", () => ({
    type: "line",
    data: { labels: ' . json_encode(array_map(fn($x) => $x['name'], $exams)) . ', datasets: [
        { label: ' . json_encode($isParent ? first_name($s['name']) : 'You') . ', data: ' . json_encode(array_column($exams, 'pct')) . ', borderColor: C.css("--series-1"), backgroundColor: C.css("--series-1"), pointRadius: 5, pointBorderColor: C.css("--surface"), pointBorderWidth: 2 },
        { label: "Class average", data: ' . json_encode(array_column($exams, 'class_pct')) . ', borderColor: C.css("--series-2"), backgroundColor: C.css("--series-2"), pointRadius: 5, pointBorderColor: C.css("--surface"), pointBorderWidth: 2 }
    ] },
    options: { scales: C.axes({ y: { min: 0, max: 100, ticks: { callback: v => v + "%", stepSize: 25, padding: 8 } } }),
        plugins: { tooltip: { callbacks: { label: c => " " + c.dataset.label + " " + c.parsed.y + "%" } } } }
}));
');
