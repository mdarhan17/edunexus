<?php
/** Super Admin dashboard — included by dashboard.php */
$students = (int) val("SELECT COUNT(*) FROM students WHERE status = 'active'");
$newStudents = (int) val("SELECT COUNT(*) FROM students WHERE admission_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')");
$facultyCount = (int) val("SELECT COUNT(*) FROM faculty f JOIN users u ON u.id = f.user_id WHERE u.status = 'active'");
$deptCount = (int) val('SELECT COUNT(*) FROM departments');
$courseCount = (int) val('SELECT COUNT(*) FROM courses');
$collectedMonth = (float) val("SELECT COALESCE(SUM(amount), 0) FROM fee_payments WHERE paid_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01')");
$collectedLast = (float) val("SELECT COALESCE(SUM(amount), 0) FROM fee_payments
                               WHERE paid_on >= DATE_FORMAT(CURDATE() - INTERVAL 1 MONTH, '%Y-%m-01') AND paid_on < DATE_FORMAT(CURDATE(), '%Y-%m-01')");
$dues = (float) val("SELECT COALESCE(SUM(amount - discount - paid), 0) FROM fee_invoices WHERE status <> 'paid'");
$overdue = (int) val("SELECT COUNT(*) FROM fee_invoices WHERE status <> 'paid' AND due_date < CURDATE()");
$todayAtt = row("SELECT COUNT(*) AS total, COALESCE(SUM(status IN ('present','late')), 0) AS attended, COUNT(DISTINCT subject_id) AS subjects
                 FROM attendance WHERE att_date = CURDATE()");
$classesToday = (int) val('SELECT COUNT(DISTINCT subject_id) FROM timetable WHERE day_of_week = ?', [date('N')]);
$pendingCount = (int) val("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'");
$pendingLeaves = rows("SELECT l.*, u.name, u.avatar, u.role FROM leave_requests l JOIN users u ON u.id = l.user_id
                       WHERE l.status = 'pending' ORDER BY l.from_date LIMIT 5");
$exams = rows("SELECT e.*, c.code AS course_code FROM exams e JOIN courses c ON c.id = e.course_id
               WHERE e.end_date >= CURDATE() ORDER BY e.start_date, c.code LIMIT 5");
$notices = rows('SELECT n.*, u.name AS poster FROM notices n LEFT JOIN users u ON u.id = n.posted_by ORDER BY n.publish_date DESC, n.id DESC LIMIT 4');
$activity = rows('SELECT l.*, u.name, u.avatar FROM activity_logs l LEFT JOIN users u ON u.id = l.user_id ORDER BY l.created_at DESC, l.id DESC LIMIT 6');
$byDept = rows("SELECT d.code, d.name, COUNT(s.id) AS n FROM departments d LEFT JOIN courses c ON c.department_id = d.id
                LEFT JOIN students s ON s.course_id = c.id AND s.status = 'active' GROUP BY d.id ORDER BY n DESC");
[$attLabels, $attValues] = attendance_trend(21);
[$feeLabels, $feeValues] = monthly_collection(6);

$todayPct = pct($todayAtt['attended'], $todayAtt['total']);
$delta = $collectedLast > 0 ? round(($collectedMonth - $collectedLast) / $collectedLast * 100) : null;
?>
<section class="today">
    <div class="row align-items-center g-4">
        <div class="col-lg">
            <div class="today-date"><i class="bi bi-calendar-event"></i><?= e(date('l, j F Y')) ?></div>
            <h2><?= e(greeting()) ?>, <?= e(first_name($me['name'])) ?></h2>
            <p>
                <?php if ($classesToday): ?>
                    Attendance is in for <?= (int) $todayAtt['subjects'] ?> of <?= $classesToday ?> subjects scheduled today.
                <?php else: ?>
                    No classes are scheduled today.
                <?php endif; ?>
                <?= $pendingCount ? $pendingCount . ' leave ' . ($pendingCount === 1 ? 'request is' : 'requests are') . ' waiting for a decision.' : 'No leave requests are waiting.' ?>
            </p>
            <div class="today-actions">
                <a class="btn-today solid" href="<?= e(url('students.php?open=studentModal')) ?>"><i class="bi bi-person-plus"></i>Admit a student</a>
                <a class="btn-today" href="<?= e(url('notices.php?open=noticeModal')) ?>"><i class="bi bi-megaphone"></i>Post a notice</a>
                <a class="btn-today" href="<?= e(url('reports.php')) ?>"><i class="bi bi-bar-chart-line"></i>Open reports</a>
            </div>
        </div>
        <div class="col-lg-auto">
            <div class="d-flex align-items-center gap-3">
                <div class="ring" style="--v:<?= $todayPct ?>;--size:116px">
                    <div><strong><?= $todayAtt['total'] ? round($todayPct) . '%' : '—' ?></strong><small>present today</small></div>
                </div>
                <div class="small" style="color:rgba(222,230,248,.7);max-width:170px">
                    <?= $todayAtt['total'] ? number_format((int) $todayAtt['attended']) . ' of ' . number_format((int) $todayAtt['total']) . ' marked students were in class.' : 'Faculty have not marked attendance yet today.' ?>
                </div>
            </div>
        </div>
    </div>
</section>

<div class="kpis mb-4">
    <a class="kpi" href="<?= e(url('students.php')) ?>">
        <div class="kpi-label"><i class="bi bi-people"></i>Active students</div>
        <div class="kpi-value"><?= number_format($students) ?></div>
        <div class="kpi-foot"><?= $newStudents ?> admitted this month, <?= $courseCount ?> courses</div>
    </a>
    <a class="kpi" href="<?= e(url('faculty.php')) ?>">
        <div class="kpi-label"><i class="bi bi-person-badge"></i>Faculty</div>
        <div class="kpi-value"><?= number_format($facultyCount) ?></div>
        <div class="kpi-foot">Across <?= $deptCount ?> departments</div>
    </a>
    <a class="kpi" href="<?= e(url('fees.php?tab=payments')) ?>">
        <div class="kpi-label"><i class="bi bi-cash-coin"></i>Collected this month</div>
        <div class="kpi-value"><?= e(money($collectedMonth)) ?></div>
        <div class="kpi-foot">
            <?php if ($delta !== null): ?><span class="delta <?= $delta >= 0 ? 'up' : 'down' ?>"><i class="bi bi-arrow-<?= $delta >= 0 ? 'up' : 'down' ?>-short"></i><?= abs($delta) ?>%</span> vs last month<?php else: ?>No collections last month<?php endif; ?>
        </div>
    </a>
    <a class="kpi" href="<?= e(url('fees.php?status=overdue')) ?>">
        <div class="kpi-label"><i class="bi bi-hourglass-split"></i>Outstanding dues</div>
        <div class="kpi-value"><?= e(money($dues)) ?></div>
        <div class="kpi-foot"><span class="<?= $overdue ? 'text-danger-2 fw-600' : '' ?>"><?= $overdue ?> overdue invoices</span></div>
    </a>
</div>

<div class="row grid-gap mb-4">
    <div class="col-xl-8">
        <div class="panel h-100">
            <div class="panel-head flat">
                <div><h3 class="panel-title">Daily attendance rate</h3><p class="panel-sub">All classes, last three weeks. Late arrivals count as present.</p></div>
                <a class="panel-link" href="<?= e(url('attendance.php?tab=report')) ?>">Attendance report</a>
            </div>
            <div class="panel-body pt-2"><div class="chart-box"><canvas id="attChart" aria-label="Daily attendance rate chart" role="img"></canvas></div></div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="panel h-100">
            <div class="panel-head flat">
                <div><h3 class="panel-title">Students by department</h3><p class="panel-sub">Active enrolment</p></div>
            </div>
            <div class="panel-body pt-2"><div class="chart-box"><canvas id="deptChart" aria-label="Students by department chart" role="img"></canvas></div></div>
        </div>
    </div>
</div>

<div class="row grid-gap mb-4">
    <div class="col-xl-7">
        <div class="panel h-100">
            <div class="panel-head flat">
                <div><h3 class="panel-title">Fee collection</h3><p class="panel-sub">Payments received per month</p></div>
                <a class="panel-link" href="<?= e(url('fees.php?tab=payments')) ?>">All payments</a>
            </div>
            <div class="panel-body pt-2"><div class="chart-box"><canvas id="feeChart" aria-label="Monthly fee collection chart" role="img"></canvas></div></div>
        </div>
    </div>
    <div class="col-xl-5">
        <div class="panel h-100">
            <div class="panel-head">
                <h3 class="panel-title">Leave requests waiting</h3>
                <a class="panel-link" href="<?= e(url('leaves.php?tab=review')) ?>">Review all</a>
            </div>
            <?php if (!$pendingLeaves): ?>
                <?= empty_state('calendar2-check', 'Nothing to review', 'New leave requests from students and staff will appear here.') ?>
            <?php else: foreach ($pendingLeaves as $l): ?>
                <a class="list-row" href="<?= e(url('leaves.php?tab=review')) ?>">
                    <?= avatar($l['name'], $l['avatar'], 'sm') ?>
                    <div class="list-main">
                        <div class="list-title"><?= e($l['name']) ?></div>
                        <div class="list-sub"><?= e(ucfirst($l['leave_type'])) ?> leave, <?= e(fdate($l['from_date'], 'd M')) ?><?= $l['to_date'] !== $l['from_date'] ? ' to ' . e(fdate($l['to_date'], 'd M')) : '' ?></div>
                    </div>
                    <?= role_badge($l['role']) ?>
                </a>
            <?php endforeach; endif; ?>
        </div>
    </div>
</div>

<div class="row grid-gap">
    <div class="col-lg-4">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Upcoming examinations</h3><a class="panel-link" href="<?= e(url('exams.php')) ?>">Schedule</a></div>
            <?php if (!$exams): ?><?= empty_state('clipboard-check', 'No upcoming exams') ?><?php endif; ?>
            <?php foreach ($exams as $x): ?>
                <a class="list-row" href="<?= e(url('exams.php')) ?>">
                    <div class="date-chip"><span><?= e(date('M', strtotime($x['start_date']))) ?></span><strong><?= e(date('d', strtotime($x['start_date']))) ?></strong></div>
                    <div class="list-main"><div class="list-title"><?= e($x['name']) ?></div><div class="list-sub"><?= e($x['course_code']) ?> semester <?= (int) $x['semester'] ?></div></div>
                    <?= badge($x['status']) ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Latest notices</h3><a class="panel-link" href="<?= e(url('notices.php')) ?>">Notice board</a></div>
            <?php foreach ($notices as $n): ?>
                <a class="list-row" href="<?= e(url('notices.php')) ?>">
                    <span class="icon-chip <?= $n['priority'] === 'urgent' ? 'danger' : ($n['priority'] === 'important' ? 'warning' : '') ?>"><i class="bi bi-megaphone"></i></span>
                    <div class="list-main"><div class="list-title"><?= e($n['title']) ?></div><div class="list-sub">For <?= e($n['audience'] === 'all' ? 'everyone' : $n['audience'] . 's') ?>, <?= e(fdate($n['publish_date'], 'd M')) ?></div></div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Recent activity</h3></div>
            <?php foreach ($activity as $a): ?>
                <div class="list-row">
                    <?= avatar($a['name'] ?? 'System', $a['avatar'] ?? null, 'sm') ?>
                    <div class="list-main"><div class="list-title"><?= e($a['description'] ?: $a['action']) ?></div><div class="list-sub"><?= e($a['name'] ?? 'System') ?>, <?= e(ago($a['created_at'])) ?></div></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php
script('
const C = window.EDXCharts;
C.make("attChart", () => ({
    type: "line",
    data: { labels: ' . json_encode($attLabels) . ', datasets: [{ label: "Attendance", data: ' . json_encode($attValues) . ', borderColor: C.css("--series-1"),
        backgroundColor: C.alpha(C.css("--series-1"), .08), fill: true, spanGaps: true, pointBackgroundColor: C.css("--series-1") }] },
    options: { scales: C.axes({ y: { min: 50, max: 100, ticks: { callback: v => v + "%", padding: 8 } } }),
        plugins: { tooltip: { callbacks: { label: c => " Attendance " + (c.parsed.y ?? 0).toFixed(1) + "%" } } } }
}));
C.make("deptChart", () => ({
    type: "bar",
    data: { labels: ' . json_encode(array_column($byDept, 'name')) . ', datasets: [{ label: "Students", data: ' . json_encode(array_map('intval', array_column($byDept, 'n'))) . ',
        backgroundColor: C.css("--series-1"), maxBarThickness: 26 }] },
    options: { indexAxis: "y", scales: C.axes({ x: { grid: { color: C.css("--border"), drawTicks: false }, border: { display: false }, ticks: { precision: 0 } }, y: { grid: { display: false }, beginAtZero: true } }),
        plugins: { tooltip: { callbacks: { label: c => " " + c.parsed.x + " students" } } } }
}));
C.make("feeChart", () => ({
    type: "bar",
    data: { labels: ' . json_encode($feeLabels) . ', datasets: [{ label: "Collected", data: ' . json_encode($feeValues) . ', backgroundColor: C.css("--series-1"), maxBarThickness: 40 }] },
    options: { scales: C.axes({ y: { ticks: { callback: v => C.money(v), padding: 8 } } }),
        plugins: { tooltip: { callbacks: { label: c => " Collected " + C.moneyFull(c.parsed.y) } } } }
}));
');
