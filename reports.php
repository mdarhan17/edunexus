<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'accountant');
$admin = is_role('admin');
$days = in_array(get_int('days'), [7, 30, 90, 180], true) ? get_int('days') : 30;
$since = date('Y-m-d', strtotime("-$days days"));

// ---------------------------------------------------------------- finance (both roles)
$fin = row("SELECT COALESCE(SUM(amount - discount), 0) AS net, COALESCE(SUM(paid), 0) AS paid, COALESCE(SUM(status = 'paid'), 0) AS paid_n,
                   COALESCE(SUM(status = 'partial'), 0) AS partial_n, COALESCE(SUM(status = 'unpaid'), 0) AS unpaid_n,
                   COALESCE(SUM(CASE WHEN status <> 'paid' AND due_date < CURDATE() THEN amount - discount - paid END), 0) AS overdue FROM fee_invoices");
[$mLabels, $mValues] = monthly_collection(12);
$periodCollected = (float) val('SELECT COALESCE(SUM(amount), 0) FROM fee_payments WHERE paid_on >= ?', [$since]);
$byCourseFee = rows('SELECT c.code, COALESCE(SUM(i.amount - i.discount), 0) AS billed, COALESCE(SUM(i.paid), 0) AS paid
                     FROM courses c JOIN students s ON s.course_id = c.id JOIN fee_invoices i ON i.student_id = s.id GROUP BY c.id ORDER BY c.code');
$defaulters = rows("SELECT s.id, u.name, s.roll_no, c.code, s.semester, SUM(i.amount - i.discount - i.paid) AS due, MIN(i.due_date) AS oldest, p.phone AS parent_phone
                    FROM fee_invoices i JOIN students s ON s.id = i.student_id JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id
                    LEFT JOIN users p ON p.id = s.parent_id
                    WHERE i.status <> 'paid' AND i.due_date < CURDATE() GROUP BY s.id ORDER BY due DESC LIMIT 10");

// ---------------------------------------------------------------- academics (admin)
if ($admin) {
    $students = (int) val("SELECT COUNT(*) FROM students WHERE status = 'active'");
    $att = row("SELECT COUNT(*) AS total, COALESCE(SUM(status IN ('present','late')), 0) AS attended FROM attendance WHERE att_date >= ?", [$since]);
    $byCourse = rows("SELECT c.code, c.name, COUNT(s.id) AS students, COALESCE(SUM(s.gender = 'female'), 0) AS female, COALESCE(SUM(s.gender = 'male'), 0) AS male
                      FROM courses c LEFT JOIN students s ON s.course_id = c.id AND s.status = 'active' GROUP BY c.id ORDER BY c.code");
    $attByCourse = rows("SELECT c.code, COUNT(a.id) AS total, COALESCE(SUM(a.status IN ('present','late')), 0) AS attended
                         FROM courses c JOIN students s ON s.course_id = c.id JOIN attendance a ON a.student_id = s.id AND a.att_date >= ? GROUP BY c.id ORDER BY c.code", [$since]);
    // Pass rate in the latest published exam of each class
    $passRows = rows("SELECT e.id, e.name, c.code, e.semester, e.pass_marks,
                             COUNT(DISTINCT r.student_id) AS sat,
                             COUNT(DISTINCT CASE WHEN r.marks < e.pass_marks THEN r.student_id END) AS failed
                      FROM exams e JOIN courses c ON c.id = e.course_id JOIN results r ON r.exam_id = e.id
                      WHERE e.is_published = 1 AND e.start_date = (SELECT MAX(e2.start_date) FROM exams e2 WHERE e2.course_id = e.course_id AND e2.semester = e.semester AND e2.is_published = 1)
                      GROUP BY e.id ORDER BY c.code, e.semester");
    $sat = array_sum(array_column($passRows, 'sat'));
    $passRate = pct($sat - array_sum(array_column($passRows, 'failed')), $sat);
    $low = rows("SELECT s.id, u.name, s.roll_no, c.code, s.semester, COUNT(a.id) AS total, SUM(a.status IN ('present','late')) AS attended,
                        ROUND(100 * SUM(a.status IN ('present','late')) / COUNT(a.id), 1) AS pct
                 FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id JOIN attendance a ON a.student_id = s.id
                 WHERE s.status = 'active' GROUP BY s.id HAVING pct < ? ORDER BY pct LIMIT 10", [MIN_ATTENDANCE]);
    $top = rows('SELECT s.id, u.name, s.roll_no, c.code, s.semester, ROUND(100 * SUM(r.marks) / SUM(e.max_marks), 1) AS pct, COUNT(DISTINCT e.id) AS exams
                 FROM results r JOIN exams e ON e.id = r.exam_id AND e.is_published = 1 JOIN students s ON s.id = r.student_id
                 JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id GROUP BY s.id ORDER BY pct DESC LIMIT 10');
}

$pageTitle = 'Reports & analytics';
$activeNav = 'reports';
$useCharts = true;
require __DIR__ . '/includes/header.php';
echo page_head('Reports & analytics', $admin ? 'Enrolment, attendance, results and finance across the institution.' : 'Collections, dues and payment trends.',
    tabs([7 => ['7 days'], 30 => ['30 days'], 90 => ['90 days'], 180 => ['180 days']], (string) $days, 'days') . '<button class="btn btn-outline" data-print><i class="bi bi-printer"></i>Print</button>',
    ['Reports' => null]);
?>
<div class="kpis mb-4">
    <?php if ($admin): ?>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-people"></i>Active students</div><div class="kpi-value"><?= $students ?></div><div class="kpi-foot"><?= count($byCourse) ?> courses</div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-check2-square"></i>Attendance rate</div><div class="kpi-value"><?= pct($att['attended'], $att['total']) ?><small>%</small></div><div class="kpi-foot">Last <?= $days ?> days</div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-patch-check"></i>Pass rate</div><div class="kpi-value"><?= $passRate ?><small>%</small></div><div class="kpi-foot">Latest published exam per class</div></div>
    <?php else: ?>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-cash-stack"></i>Collected, last <?= $days ?> days</div><div class="kpi-value"><?= e(money($periodCollected)) ?></div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-hourglass-split"></i>Outstanding</div><div class="kpi-value"><?= e(money($fin['net'] - $fin['paid'])) ?></div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-exclamation-octagon"></i>Overdue</div><div class="kpi-value text-danger-2"><?= e(money($fin['overdue'])) ?></div></div>
    <?php endif; ?>
    <div class="kpi"><div class="kpi-label"><i class="bi bi-wallet2"></i>Fee collection rate</div><div class="kpi-value"><?= pct($fin['paid'], $fin['net']) ?><small>%</small></div><div class="kpi-foot"><?= e(money($fin['paid'])) ?> of <?= e(money($fin['net'])) ?></div></div>
</div>

<?php if ($admin): ?>
<div class="row grid-gap mb-4">
    <div class="col-xl-6">
        <div class="panel h-100">
            <div class="panel-head flat"><div><h3 class="panel-title">Enrolment by course</h3><p class="panel-sub">Active students, split by gender</p></div></div>
            <div class="panel-body pt-2">
                <div class="legend mb-2"><span><i style="background:var(--series-1)"></i>Male</span><span><i style="background:var(--series-2)"></i>Female</span></div>
                <div class="chart-box"><canvas id="enrolChart" role="img" aria-label="Enrolment by course"></canvas></div>
            </div>
        </div>
    </div>
    <div class="col-xl-6">
        <div class="panel h-100">
            <div class="panel-head flat"><div><h3 class="panel-title">Attendance rate by course</h3><p class="panel-sub">Last <?= $days ?> days. Dashed line: <?= MIN_ATTENDANCE ?>% requirement.</p></div></div>
            <div class="panel-body pt-2"><div class="chart-box"><canvas id="attCourse" role="img" aria-label="Attendance by course"></canvas></div></div>
        </div>
    </div>
</div>
<div class="row grid-gap mb-4">
    <div class="col-xl-6">
        <div class="panel h-100">
            <div class="panel-head flat"><div><h3 class="panel-title">Pass rate by class</h3><p class="panel-sub">Students who passed every subject in the latest published exam</p></div></div>
            <div class="panel-body pt-2"><div class="chart-box"><canvas id="passChart" role="img" aria-label="Pass rate by class"></canvas></div></div>
        </div>
    </div>
    <div class="col-xl-6">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Top performers</h3><span class="small text-muted-2">Across published exams</span></div>
            <div class="table-wrap"><table class="data-table compact">
                <thead><tr><th class="text-end">#</th><th>Student</th><th>Class</th><th class="text-end">Average</th></tr></thead>
                <tbody><?php foreach ($top as $i => $t): ?>
                    <tr><td class="num fw-600"><?= $i + 1 ?></td><td><a href="<?= e(url('student_view.php?id=' . $t['id'])) ?>" class="fw-500 text-2"><?= e($t['name']) ?></a><div class="small-2 text-muted-2"><?= e($t['roll_no']) ?></div></td>
                        <td><?= e($t['code']) ?> S<?= (int) $t['semester'] ?></td><td class="num fw-600"><?= $t['pct'] ?>%</td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="row grid-gap mb-4">
    <div class="col-xl-8">
        <div class="panel h-100">
            <div class="panel-head flat"><div><h3 class="panel-title">Monthly fee collection</h3><p class="panel-sub">Last 12 months</p></div></div>
            <div class="panel-body pt-2"><div class="chart-box"><canvas id="feeMonth" role="img" aria-label="Monthly fee collection"></canvas></div></div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="panel h-100">
            <div class="panel-head flat"><div><h3 class="panel-title">Invoice status</h3><p class="panel-sub">Count of invoices</p></div></div>
            <div class="panel-body pt-2">
                <div class="chart-box sm"><canvas id="invStatus" role="img" aria-label="Invoice status"></canvas></div>
                <div class="legend justify-content-center mt-3">
                    <span><i style="background:var(--status-good)"></i>Paid <?= (int) $fin['paid_n'] ?></span>
                    <span><i style="background:var(--status-warn)"></i>Partly paid <?= (int) $fin['partial_n'] ?></span>
                    <span><i style="background:var(--status-critical)"></i>Unpaid <?= (int) $fin['unpaid_n'] ?></span>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row grid-gap mb-4">
    <?php if ($admin): ?>
    <div class="col-xl-6">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Below <?= MIN_ATTENDANCE ?>% attendance</h3><a class="panel-link" href="<?= e(url('export.php?type=attendance')) ?>">Export all</a></div>
            <?php if (!$low): ?><?= empty_state('emoji-smile', 'Everyone meets the requirement') ?><?php else: ?>
            <div class="table-wrap"><table class="data-table compact">
                <thead><tr><th>Student</th><th>Class</th><th style="width:180px">Attendance</th></tr></thead>
                <tbody><?php foreach ($low as $l): ?>
                    <tr><td><a href="<?= e(url('student_view.php?id=' . $l['id'])) ?>" class="fw-500 text-2"><?= e($l['name']) ?></a><div class="small-2 text-muted-2"><?= e($l['roll_no']) ?></div></td>
                        <td><?= e($l['code']) ?> S<?= (int) $l['semester'] ?></td><td><?= meter_cell((float) $l['pct']) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-xl-<?= $admin ? 6 : 12 ?>">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Largest overdue balances</h3><a class="panel-link" href="<?= e(url('export.php?type=dues')) ?>">Export all dues</a></div>
            <?php if (!$defaulters): ?><?= empty_state('emoji-smile', 'No overdue balances') ?><?php else: ?>
            <div class="table-wrap"><table class="data-table compact">
                <thead><tr><th>Student</th><th>Class</th><th>Due since</th><th>Parent phone</th><th class="text-end">Overdue</th></tr></thead>
                <tbody><?php foreach ($defaulters as $d): ?>
                    <tr><td><a href="<?= e(url('fees.php?q=' . urlencode($d['roll_no']))) ?>" class="fw-500 text-2"><?= e($d['name']) ?></a><div class="small-2 text-muted-2"><?= e($d['roll_no']) ?></div></td>
                        <td><?= e($d['code']) ?> S<?= (int) $d['semester'] ?></td><td class="overdue"><?= e(fdate($d['oldest'])) ?></td><td><?= e($d['parent_phone'] ?: '—') ?></td>
                        <td class="num fw-600 text-danger-2"><?= e(money($d['due'])) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="panel no-print">
    <div class="panel-head"><h3 class="panel-title"><i class="bi bi-file-earmark-spreadsheet"></i>Data exports</h3><span class="small text-muted-2">CSV files open in Excel, Google Sheets or LibreOffice</span></div>
    <?php
    $exports = $admin ? [
        ['students', 'people', 'Student register', 'Every student with class, guardian and status'],
        ['attendance', 'check2-square', 'Attendance summary', 'Classes attended per student and subject'],
        ['results', 'award', 'Published results', 'Marks and grades for every published exam'],
        ['dues', 'hourglass-split', 'Outstanding dues', 'Open invoices with balances and due dates'],
        ['payments', 'cash-stack', 'Payment register', 'Every payment with receipt and method'],
    ] : [
        ['dues', 'hourglass-split', 'Outstanding dues', 'Open invoices with balances and due dates'],
        ['payments', 'cash-stack', 'Payment register', 'Every payment with receipt and method'],
    ]; ?>
    <?php foreach ($exports as [$type, $icon, $label, $desc]): ?>
        <a class="list-row" href="<?= e(url('export.php?type=' . $type)) ?>">
            <span class="icon-chip"><i class="bi bi-<?= e($icon) ?>"></i></span>
            <div class="list-main"><div class="list-title"><?= e($label) ?></div><div class="list-sub"><?= e($desc) ?></div></div>
            <span class="btn btn-sm btn-outline"><i class="bi bi-download"></i>Download CSV</span>
        </a>
    <?php endforeach; ?>
</div>
<?php
$js = '
const C = window.EDXCharts;
C.make("feeMonth", () => ({
    type: "bar",
    data: { labels: ' . json_encode(array_map(fn($l) => substr($l, 0, 3) . " '" . substr($l, -2), $mLabels)) . ', datasets: [{ label: "Collected", data: ' . json_encode($mValues) . ', backgroundColor: C.css("--series-1"), maxBarThickness: 32 }] },
    options: { scales: C.axes({ y: { ticks: { callback: v => C.money(v), padding: 8 } } }), plugins: { tooltip: { callbacks: { label: c => " Collected " + C.moneyFull(c.parsed.y) } } } }
}));
C.make("invStatus", () => { const s = C.status(); return {
    type: "doughnut",
    data: { labels: ["Paid", "Partly paid", "Unpaid"], datasets: [{ data: ' . json_encode([(int) $fin['paid_n'], (int) $fin['partial_n'], (int) $fin['unpaid_n']]) . ', backgroundColor: [s.good, s.warn, s.critical] }] },
    options: { cutout: "66%", interaction: { mode: "nearest", intersect: true }, plugins: { tooltip: { callbacks: { label: c => " " + c.label + ": " + c.parsed + " invoices" } } } }
}; });';
if ($admin) {
    $js .= '
const threshold = (axis) => ({ id: "threshold", afterDatasetsDraw(chart) {
    const y = chart.scales.y.getPixelForValue(' . MIN_ATTENDANCE . '), { left, right } = chart.chartArea, ctx = chart.ctx;
    ctx.save(); ctx.setLineDash([5, 4]); ctx.strokeStyle = C.css("--status-critical"); ctx.lineWidth = 1.5; ctx.beginPath(); ctx.moveTo(left, y); ctx.lineTo(right, y); ctx.stroke(); ctx.restore(); } });
C.make("enrolChart", () => ({
    type: "bar",
    data: { labels: ' . json_encode(array_column($byCourse, 'code')) . ', datasets: [
        { label: "Male", data: ' . json_encode(array_map('intval', array_column($byCourse, 'male'))) . ', backgroundColor: C.css("--series-1"), maxBarThickness: 28 },
        { label: "Female", data: ' . json_encode(array_map('intval', array_column($byCourse, 'female'))) . ', backgroundColor: C.css("--series-2"), maxBarThickness: 28 }] },
    options: { scales: C.axes({ y: { ticks: { precision: 0, padding: 8 } } }), plugins: { tooltip: { callbacks: { label: c => " " + c.dataset.label + " " + c.parsed.y } } } }
}));
C.make("attCourse", () => ({
    type: "bar",
    data: { labels: ' . json_encode(array_column($attByCourse, 'code')) . ', datasets: [{ label: "Attendance", data: ' . json_encode(array_map(fn($r) => pct($r['attended'], $r['total']), $attByCourse)) . ', backgroundColor: C.css("--series-1"), maxBarThickness: 40 }] },
    options: { scales: C.axes({ y: { min: 0, max: 100, ticks: { callback: v => v + "%", stepSize: 25, padding: 8 } } }), plugins: { tooltip: { callbacks: { label: c => " Attendance " + c.parsed.y + "%" } } } },
    plugins: [threshold()]
}));
C.make("passChart", () => ({
    type: "bar",
    data: { labels: ' . json_encode(array_map(fn($r) => $r['code'] . ' S' . $r['semester'], $passRows)) . ', datasets: [{ label: "Pass rate", data: ' . json_encode(array_map(fn($r) => pct($r['sat'] - $r['failed'], $r['sat']), $passRows)) . ', backgroundColor: C.css("--series-1"), maxBarThickness: 40 }] },
    options: { scales: C.axes({ y: { min: 0, max: 100, ticks: { callback: v => v + "%", stepSize: 25, padding: 8 } } }),
        plugins: { tooltip: { callbacks: { afterTitle: i => ' . json_encode(array_column($passRows, 'name')) . '[i[0].dataIndex], label: c => " Passed " + c.parsed.y + "%" } } } }
}));';
}
script($js);
require __DIR__ . '/includes/footer.php';
