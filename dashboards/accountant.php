<?php
/** Accountant dashboard — included by dashboard.php */
$todayCol = row('SELECT COALESCE(SUM(amount), 0) AS total, COUNT(*) AS n FROM fee_payments WHERE paid_on = CURDATE()');
$month = (float) val("SELECT COALESCE(SUM(amount), 0) FROM fee_payments WHERE paid_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01')");
$lastMonth = (float) val("SELECT COALESCE(SUM(amount), 0) FROM fee_payments WHERE paid_on >= DATE_FORMAT(CURDATE() - INTERVAL 1 MONTH, '%Y-%m-01')
                          AND paid_on < DATE_FORMAT(CURDATE(), '%Y-%m-01')");
$tot = row("SELECT COALESCE(SUM(amount - discount), 0) AS net, COALESCE(SUM(paid), 0) AS paid,
                   COALESCE(SUM(CASE WHEN status <> 'paid' THEN amount - discount - paid END), 0) AS dues,
                   COALESCE(SUM(status <> 'paid' AND due_date < CURDATE()), 0) AS overdue_n,
                   COALESCE(SUM(CASE WHEN status <> 'paid' AND due_date < CURDATE() THEN amount - discount - paid END), 0) AS overdue_amt,
                   COUNT(*) AS invoices, COALESCE(SUM(status = 'paid'), 0) AS paid_n FROM fee_invoices");
$rate = pct($tot['paid'], $tot['net']);
[$labels, $values] = monthly_collection(12);
$methods = rows('SELECT method, SUM(amount) AS total, COUNT(*) AS n FROM fee_payments GROUP BY method ORDER BY total DESC');
$recent = rows('SELECT p.*, i.invoice_no, fs.title, u.name, u.avatar FROM fee_payments p JOIN fee_invoices i ON i.id = p.invoice_id
                JOIN fee_structures fs ON fs.id = i.fee_structure_id JOIN students s ON s.id = i.student_id JOIN users u ON u.id = s.user_id
                ORDER BY p.paid_on DESC, p.id DESC LIMIT 6');
$defaulters = rows("SELECT s.id, u.name, u.avatar, s.roll_no, c.code, SUM(i.amount - i.discount - i.paid) AS due, MIN(i.due_date) AS oldest
                    FROM fee_invoices i JOIN students s ON s.id = i.student_id JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id
                    WHERE i.status <> 'paid' AND i.due_date < CURDATE() GROUP BY s.id ORDER BY due DESC LIMIT 6");
$delta = $lastMonth > 0 ? round(($month - $lastMonth) / $lastMonth * 100) : null;
$methodLabels = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'cheque' => 'Cheque'];
?>
<section class="today">
    <div class="row align-items-center g-4">
        <div class="col-lg">
            <div class="today-date"><i class="bi bi-calendar-event"></i><?= e(date('l, j F Y')) ?></div>
            <h2><?= e(greeting()) ?>, <?= e(first_name($me['name'])) ?></h2>
            <p><?= (int) $todayCol['n'] ? e(money($todayCol['total'])) . ' collected today from ' . (int) $todayCol['n'] . ' ' . ((int) $todayCol['n'] === 1 ? 'payment' : 'payments') . '.' : 'No payments recorded yet today.' ?>
                <?= (int) $tot['overdue_n'] ?> invoices are past their due date.</p>
            <div class="today-actions">
                <a class="btn-today solid" href="<?= e(url('fees.php?status=unpaid')) ?>"><i class="bi bi-cash-coin"></i>Collect a payment</a>
                <a class="btn-today" href="<?= e(url('fees.php?tab=structures')) ?>"><i class="bi bi-diagram-3"></i>Fee structures</a>
                <a class="btn-today" href="<?= e(url('reports.php')) ?>"><i class="bi bi-file-earmark-spreadsheet"></i>Export dues</a>
            </div>
        </div>
        <div class="col-lg-auto">
            <div class="d-flex align-items-center gap-3">
                <div class="ring" style="--v:<?= $rate ?>;--size:116px"><div><strong><?= round($rate) ?>%</strong><small>collected</small></div></div>
                <div class="small" style="color:rgba(222,230,248,.7);max-width:180px"><?= e(money($tot['paid'])) ?> received of <?= e(money($tot['net'])) ?> billed this term.</div>
            </div>
        </div>
    </div>
</section>

<div class="kpis mb-4">
    <a class="kpi" href="<?= e(url('fees.php?tab=payments')) ?>">
        <div class="kpi-label"><i class="bi bi-cash-stack"></i>Collected this month</div>
        <div class="kpi-value"><?= e(money($month)) ?></div>
        <div class="kpi-foot"><?php if ($delta !== null): ?><span class="delta <?= $delta >= 0 ? 'up' : 'down' ?>"><i class="bi bi-arrow-<?= $delta >= 0 ? 'up' : 'down' ?>-short"></i><?= abs($delta) ?>%</span> vs last month<?php else: ?>First month of collections<?php endif; ?></div>
    </a>
    <a class="kpi" href="<?= e(url('fees.php?status=unpaid')) ?>">
        <div class="kpi-label"><i class="bi bi-hourglass-split"></i>Outstanding dues</div>
        <div class="kpi-value"><?= e(money($tot['dues'])) ?></div>
        <div class="kpi-foot"><?= (int) $tot['invoices'] - (int) $tot['paid_n'] ?> open invoices</div>
    </a>
    <a class="kpi" href="<?= e(url('fees.php?status=overdue')) ?>">
        <div class="kpi-label"><i class="bi bi-exclamation-octagon"></i>Overdue</div>
        <div class="kpi-value"><?= e(money($tot['overdue_amt'])) ?></div>
        <div class="kpi-foot"><span class="text-danger-2 fw-600"><?= (int) $tot['overdue_n'] ?> invoices</span> past due date</div>
    </a>
    <a class="kpi" href="<?= e(url('fees.php?status=paid')) ?>">
        <div class="kpi-label"><i class="bi bi-patch-check"></i>Invoices fully paid</div>
        <div class="kpi-value"><?= pct($tot['paid_n'], $tot['invoices'], 0) ?><small>%</small></div>
        <div class="kpi-foot"><?= (int) $tot['paid_n'] ?> of <?= (int) $tot['invoices'] ?> invoices</div>
    </a>
</div>

<div class="row grid-gap mb-4">
    <div class="col-xl-8">
        <div class="panel h-100">
            <div class="panel-head flat"><div><h3 class="panel-title">Monthly collection</h3><p class="panel-sub">Last 12 months</p></div>
                <a class="panel-link" href="<?= e(url('fees.php?tab=payments')) ?>">Payment register</a></div>
            <div class="panel-body pt-2"><div class="chart-box"><canvas id="monthChart" role="img" aria-label="Monthly collection"></canvas></div></div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="panel h-100">
            <div class="panel-head flat"><div><h3 class="panel-title">Payment methods</h3><p class="panel-sub">Share of amount received</p></div></div>
            <div class="panel-body pt-2">
                <div class="chart-box sm"><canvas id="methodChart" role="img" aria-label="Payment methods"></canvas></div>
                <table class="data-table compact mt-3">
                    <tbody>
                    <?php $mtot = array_sum(array_column($methods, 'total')) ?: 1; foreach ($methods as $i => $m): ?>
                        <tr><td><span class="legend"><span><i style="background:var(--series-<?= $i + 1 ?>)"></i><?= e($methodLabels[$m['method']] ?? $m['method']) ?></span></span></td>
                            <td class="num"><?= e(money($m['total'])) ?></td><td class="num text-muted-2"><?= round($m['total'] / $mtot * 100) ?>%</td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="row grid-gap">
    <div class="col-xl-7">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Recent payments</h3><a class="panel-link" href="<?= e(url('fees.php?tab=payments')) ?>">View all</a></div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Receipt</th><th>Student</th><th>Fee</th><th>Method</th><th class="text-end">Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $p): ?>
                        <tr>
                            <td><a class="code" href="<?= e(url('receipt.php?id=' . $p['id'])) ?>"><?= e($p['receipt_no']) ?></a><div class="small-2 text-muted-2 mt-1"><?= e(fdate($p['paid_on'])) ?></div></td>
                            <td><div class="cell-user"><?= avatar($p['name'], $p['avatar'], 'sm') ?><div class="cu-text"><strong><?= e($p['name']) ?></strong><small><?= e($p['invoice_no']) ?></small></div></div></td>
                            <td><?= e($p['title']) ?></td>
                            <td><?= e($methodLabels[$p['method']] ?? $p['method']) ?></td>
                            <td class="num fw-600 text-2"><?= e(money($p['amount'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-xl-5">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title">Largest overdue balances</h3><a class="panel-link" href="<?= e(url('fees.php?status=overdue')) ?>">Overdue invoices</a></div>
            <?php if (!$defaulters): ?><?= empty_state('emoji-smile', 'No overdue balances') ?><?php endif; ?>
            <?php foreach ($defaulters as $d): ?>
                <a class="list-row" href="<?= e(url('fees.php?q=' . urlencode($d['roll_no']))) ?>">
                    <?= avatar($d['name'], $d['avatar'], 'sm') ?>
                    <div class="list-main"><div class="list-title"><?= e($d['name']) ?></div><div class="list-sub"><?= e($d['roll_no']) ?>, <?= e($d['code']) ?>. Due since <?= e(fdate($d['oldest'], 'd M')) ?></div></div>
                    <div class="list-end"><strong class="text-danger-2 num"><?= e(money($d['due'])) ?></strong></div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php
script('
const C = window.EDXCharts;
C.make("monthChart", () => ({
    type: "bar",
    data: { labels: ' . json_encode(array_map(fn($l) => substr($l, 0, 3) . " '" . substr($l, -2), $labels)) . ', datasets: [{ label: "Collected", data: ' . json_encode($values) . ', backgroundColor: C.css("--series-1"), maxBarThickness: 32 }] },
    options: { scales: C.axes({ y: { ticks: { callback: v => C.money(v), padding: 8 } } }), plugins: { tooltip: { callbacks: { label: c => " Collected " + C.moneyFull(c.parsed.y) } } } }
}));
C.make("methodChart", () => ({
    type: "doughnut",
    data: { labels: ' . json_encode(array_map(fn($m) => $methodLabels[$m['method']] ?? $m['method'], $methods)) . ', datasets: [{ data: ' . json_encode(array_map('floatval', array_column($methods, 'total'))) . ', backgroundColor: C.series().slice(0, ' . count($methods) . '), hoverOffset: 4 }] },
    options: { cutout: "68%", interaction: { mode: "nearest", intersect: true }, plugins: { tooltip: { callbacks: { label: c => " " + c.label + " " + C.moneyFull(c.parsed) } } } }
}));
');
