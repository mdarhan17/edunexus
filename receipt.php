<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();

$p = row('SELECT p.*, i.invoice_no, i.amount AS inv_amount, i.discount, i.paid AS inv_paid, i.student_id, i.due_date, fs.title, fs.semester AS fee_sem,
                 s.roll_no, s.semester, s.section, u.name, c.name AS course_name, c.code AS course_code, cu.name AS collector
          FROM fee_payments p JOIN fee_invoices i ON i.id = p.invoice_id JOIN fee_structures fs ON fs.id = i.fee_structure_id
          JOIN students s ON s.id = i.student_id JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id
          LEFT JOIN users cu ON cu.id = p.collected_by WHERE p.id = ?', [get_int('id')]);
if (!$p) deny('That receipt does not exist.');
if (!is_role('admin', 'accountant') && !(is_role('student', 'parent') && can_view_student((int) $p['student_id']))) deny('You can only view your own receipts.');

$METHODS = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'cheque' => 'Cheque'];
$balance = max(0, (float) $p['inv_amount'] - (float) $p['discount'] - (float) $p['inv_paid']);

$pageTitle = 'Receipt ' . $p['receipt_no'];
$activeNav = 'fees';
require __DIR__ . '/includes/header.php';
echo page_head('Fee receipt', '', '<a class="btn btn-outline" href="' . e(url(is_role('admin', 'accountant') ? 'fees.php?tab=payments' : 'fees.php')) . '"><i class="bi bi-arrow-left"></i>Back to fees</a>'
    . '<button class="btn btn-primary" data-print><i class="bi bi-printer"></i>Print receipt</button>', ['Fees' => 'fees.php', $p['receipt_no'] => null]);
?>
<div class="doc">
    <div class="doc-head">
        <div class="doc-brand"><img src="<?= e(asset('img/logo.svg')) ?>" alt=""><div><h2><?= e(INSTITUTION_NAME) ?></h2><p><?= e(INSTITUTION_ADDRESS) ?></p></div></div>
        <div class="doc-title"><h3>Fee receipt</h3><p><?= e($p['receipt_no']) ?></p><p><?= e(fdate($p['paid_on'], 'd F Y')) ?></p></div>
    </div>
    <dl class="facts mb-4" style="grid-template-columns:repeat(3,minmax(0,1fr))">
        <div><dt>Received from</dt><dd><?= e($p['name']) ?></dd></div>
        <div><dt>Roll number</dt><dd><?= e($p['roll_no']) ?></dd></div>
        <div><dt>Class</dt><dd><?= e($p['course_code']) ?>, semester <?= (int) $p['semester'] ?>, section <?= e($p['section']) ?></dd></div>
        <div><dt>Invoice</dt><dd><?= e($p['invoice_no']) ?></dd></div>
        <div><dt>Payment method</dt><dd><?= e($METHODS[$p['method']]) ?></dd></div>
        <div><dt>Reference</dt><dd><?= e($p['reference'] ?: '—') ?></dd></div>
    </dl>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th>Particulars</th><th class="text-end">Invoice amount</th><th class="text-end">Concession</th><th class="text-end">This payment</th></tr></thead>
            <tbody><tr><td class="fw-500 text-2"><?= e($p['title']) ?><div class="small-2 text-muted-2">Due <?= e(fdate($p['due_date'])) ?></div></td>
                <td class="num"><?= e(money($p['inv_amount'], true)) ?></td><td class="num"><?= e(money($p['discount'], true)) ?></td><td class="num fw-600"><?= e(money($p['amount'], true)) ?></td></tr></tbody>
        </table>
    </div>
    <div class="doc-total">
        <div><div class="small text-muted-2">Amount received</div><strong><?= e(money($p['amount'], true)) ?></strong><div class="small text-muted-2 mt-1"><?= e(amount_in_words((float) $p['amount'])) ?></div></div>
        <div class="text-end"><div class="small text-muted-2">Balance on invoice</div><strong class="<?= $balance > 0 ? 'text-danger-2' : 'text-success-2' ?>"><?= e(money($balance, true)) ?></strong></div>
    </div>
    <?php if ($p['remarks']): ?><p class="mt-3 small text-muted-2">Remarks: <?= e($p['remarks']) ?></p><?php endif; ?>
    <div class="doc-sign"><span>Received by <?= e($p['collector'] ?? 'Accounts office') ?></span><span>Authorised signatory</span></div>
    <p class="small text-muted-2 mt-4 mb-0">This is a computer-generated receipt from <?= e(APP_NAME) ?>. Keep it for your records.</p>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
