<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'accountant', 'student', 'parent');
$staff = is_role('admin', 'accountant');
$METHODS = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card', 'bank_transfer' => 'Bank transfer', 'cheque' => 'Cheque'];

if (is_post()) {
    verify_csrf();
    if (!$staff) deny();
    $action = post('action');
    try {
        if ($action === 'collect') {
            $inv = row('SELECT i.*, fs.title, s.user_id, s.parent_id, u.name FROM fee_invoices i JOIN fee_structures fs ON fs.id = i.fee_structure_id
                        JOIN students s ON s.id = i.student_id JOIN users u ON u.id = s.user_id WHERE i.id = ?', [post_int('invoice_id')]);
            need((bool) $inv, 'That invoice no longer exists.');
            $balance = round((float) $inv['amount'] - (float) $inv['discount'] - (float) $inv['paid'], 2);
            $amount = round((float) post('amount'), 2);
            need($balance > 0, 'This invoice is already fully paid.');
            need($amount > 0 && $amount <= $balance, 'Enter an amount between ₹1 and the balance of ' . money($balance, true) . '.');
            $method = one_of(post('method'), array_keys($METHODS), 'payment method');
            $paidOn = post('paid_on') ?: date('Y-m-d');
            need(valid_date($paidOn) && $paidOn <= date('Y-m-d'), 'The payment date cannot be in the future.');
            need($method === 'cash' || post('reference') !== '', 'Enter the transaction or cheque reference.');

            db()->beginTransaction();
            q('INSERT INTO fee_payments (receipt_no, invoice_id, amount, method, reference, paid_on, collected_by, remarks) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                ['TMP-' . bin2hex(random_bytes(8)), $inv['id'], $amount, $method, post('reference') ?: null, $paidOn, uid(), post('remarks') ?: null]);
            $pid = last_id();
            $receipt = sprintf('RCP-%06d', $pid);
            q('UPDATE fee_payments SET receipt_no = ? WHERE id = ?', [$receipt, $pid]);
            refresh_invoice((int) $inv['id']);
            db()->commit();

            $msg = money($amount) . " received for {$inv['title']}. Receipt $receipt.";
            notify($inv['user_id'], 'Payment received', $msg, 'receipt.php?id=' . $pid, 'cash-coin');
            if ($inv['parent_id']) notify($inv['parent_id'], 'Payment received', "{$inv['name']}: $msg", 'receipt.php?id=' . $pid, 'cash-coin');
            log_activity('fee.payment', "Recorded payment $receipt of " . money($amount) . " from {$inv['name']}");
            flash('success', "Payment recorded. Receipt $receipt is ready to print.");
            redirect('receipt.php?id=' . $pid);
        } elseif ($action === 'discount') {
            $inv = row('SELECT * FROM fee_invoices WHERE id = ?', [post_int('invoice_id')]);
            need((bool) $inv, 'That invoice no longer exists.');
            $disc = round((float) post('discount'), 2);
            need($disc >= 0 && $disc <= (float) $inv['amount'] - (float) $inv['paid'], 'The concession cannot exceed the unpaid amount.');
            q('UPDATE fee_invoices SET discount = ? WHERE id = ?', [$disc, $inv['id']]);
            refresh_invoice((int) $inv['id']);
            log_activity('fee.discount', "Set concession of " . money($disc) . " on {$inv['invoice_no']}");
            flash('success', "Concession on {$inv['invoice_no']} set to " . money($disc) . '.');
        } elseif ($action === 'delete_invoice') {
            $inv = row('SELECT * FROM fee_invoices WHERE id = ?', [post_int('invoice_id')]);
            need((bool) $inv, 'That invoice no longer exists.');
            need((float) $inv['paid'] == 0.0, 'Invoices with payments cannot be deleted. Apply a concession instead.');
            q('DELETE FROM fee_invoices WHERE id = ?', [$inv['id']]);
            log_activity('fee.invoice_delete', "Deleted invoice {$inv['invoice_no']}");
            flash('success', "Invoice {$inv['invoice_no']} deleted.");
        } elseif ($action === 'save_structure') {
            $id = post_int('id');
            $course = row('SELECT * FROM courses WHERE id = ?', [post_int('course_id')]);
            $sem = post_int('semester');
            $amount = round((float) post('amount'), 2);
            need(post('title') !== '', 'Enter a title for the fee.');
            need((bool) $course, 'Choose a course.');
            need($sem >= 1 && $sem <= (int) $course['total_semesters'], "Semester must be between 1 and {$course['total_semesters']}.");
            need($amount > 0, 'Enter an amount greater than zero.');
            need(valid_date(post('due_date')), 'Enter a due date.');
            if ($id) {
                q('UPDATE fee_structures SET title = ?, course_id = ?, semester = ?, amount = ?, due_date = ?, description = ? WHERE id = ?',
                    [post('title'), $course['id'], $sem, $amount, post('due_date'), post('description') ?: null, $id]);
                if (post('sync') === '1') {
                    $n = q("UPDATE fee_invoices SET amount = ?, due_date = ? WHERE fee_structure_id = ? AND paid = 0", [$amount, post('due_date'), $id])->rowCount();
                    foreach (rows('SELECT id FROM fee_invoices WHERE fee_structure_id = ?', [$id]) as $i) refresh_invoice((int) $i['id']);
                    flash('success', "Fee structure updated. $n unpaid invoices were updated too.");
                } else {
                    flash('success', 'Fee structure updated. Existing invoices were left unchanged.');
                }
            } else {
                q('INSERT INTO fee_structures (title, course_id, semester, amount, due_date, description) VALUES (?, ?, ?, ?, ?, ?)',
                    [post('title'), $course['id'], $sem, $amount, post('due_date'), post('description') ?: null]);
                flash('success', post('title') . " created for {$course['code']} semester $sem. Generate invoices to bill students.");
            }
            log_activity('fee.structure', 'Saved fee structure ' . post('title'));
        } elseif ($action === 'generate') {
            $fs = row('SELECT fs.*, c.code FROM fee_structures fs JOIN courses c ON c.id = fs.course_id WHERE fs.id = ?', [post_int('id')]);
            need((bool) $fs, 'That fee structure no longer exists.');
            $students = rows("SELECT id, user_id, parent_id FROM students WHERE course_id = ? AND semester = ? AND status = 'active'", [$fs['course_id'], $fs['semester']]);
            $created = [];
            db()->beginTransaction();
            foreach ($students as $st) if (create_invoice((int) $st['id'], $fs)) $created[] = $st;
            db()->commit();
            $msg = "{$fs['title']} of " . money($fs['amount']) . ' is due on ' . fdate($fs['due_date']) . '.';
            notify(array_column($created, 'user_id'), 'New fee invoice', $msg, 'fees.php', 'receipt');
            notify(array_filter(array_column($created, 'parent_id')), 'New fee invoice', $msg, 'fees.php', 'receipt');
            log_activity('fee.generate', "Generated " . count($created) . " invoices for {$fs['title']}");
            flash('success', count($created) ? count($created) . " invoices raised for {$fs['code']} semester {$fs['semester']}." : 'Every active student in this class already has this invoice.');
        } elseif ($action === 'delete_structure') {
            $fs = row('SELECT * FROM fee_structures WHERE id = ?', [post_int('id')]);
            need((bool) $fs, 'That fee structure no longer exists.');
            need(!val('SELECT 1 FROM fee_invoices WHERE fee_structure_id = ? AND paid > 0 LIMIT 1', [$fs['id']]), 'Payments exist against this fee, so it cannot be deleted.');
            q('DELETE FROM fee_structures WHERE id = ?', [$fs['id']]);
            flash('success', "{$fs['title']} and its unpaid invoices were deleted.");
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error', friendly_error($e));
    }
    back('fees.php');
}

$pageTitle = 'Fees';
$activeNav = 'fees';
$courses = rows('SELECT id, code, name, total_semesters FROM courses ORDER BY code');

// ================================================================== STAFF
if ($staff) {
    $tab = in_array(get('tab'), ['invoices', 'structures', 'payments'], true) ? get('tab') : 'invoices';
    $totals = row("SELECT COALESCE(SUM(amount - discount), 0) AS net, COALESCE(SUM(paid), 0) AS paid,
                          COALESCE(SUM(CASE WHEN status <> 'paid' THEN amount - discount - paid END), 0) AS due,
                          COALESCE(SUM(CASE WHEN status <> 'paid' AND due_date < CURDATE() THEN amount - discount - paid END), 0) AS overdue FROM fee_invoices");

    if ($tab === 'invoices') {
        $where = ['1=1'];
        $params = [];
        if ($q = get('q')) { $where[] = '(u.name LIKE ? OR s.roll_no LIKE ? OR i.invoice_no LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
        if ($c = get_int('course')) { $where[] = 's.course_id = ?'; $params[] = $c; }
        $st = get('status');
        if (in_array($st, ['unpaid', 'partial', 'paid'], true)) { $where[] = 'i.status = ?'; $params[] = $st; }
        if ($st === 'overdue') $where[] = "i.status <> 'paid' AND i.due_date < CURDATE()";
        if ($fsid = get_int('structure')) { $where[] = 'i.fee_structure_id = ?'; $params[] = $fsid; }
        $from = 'FROM fee_invoices i JOIN students s ON s.id = i.student_id JOIN users u ON u.id = s.user_id JOIN fee_structures fs ON fs.id = i.fee_structure_id
                 JOIN courses c ON c.id = s.course_id WHERE ' . implode(' AND ', $where);
        $order = sort_sql(['due' => "(i.status = 'paid'), i.due_date", 'student' => 'u.name', 'balance' => '(i.amount - i.discount - i.paid)', 'invoice' => 'i.id'], 'due', 'asc');
        if (get('export') === 'csv') {
            csv_out('invoices-' . date('Ymd') . '.csv', ['Invoice', 'Roll no', 'Student', 'Class', 'Fee', 'Amount', 'Concession', 'Paid', 'Balance', 'Due date', 'Status'],
                rows("SELECT i.invoice_no, s.roll_no, u.name, CONCAT(c.code, ' sem ', s.semester), fs.title, i.amount, i.discount, i.paid, (i.amount - i.discount - i.paid), i.due_date, i.status $from ORDER BY $order", $params));
        }
        $total = (int) val("SELECT COUNT(*) $from", $params);
        $p = paginate($total, 15);
        $list = rows("SELECT i.*, (i.amount - i.discount - i.paid) AS balance, u.name, u.avatar, s.roll_no, c.code AS course_code, s.semester, fs.title
                      $from ORDER BY $order LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
        $structs = rows("SELECT fs.id, CONCAT(c.code, ' S', fs.semester, ': ', fs.title) AS name FROM fee_structures fs JOIN courses c ON c.id = fs.course_id ORDER BY c.code, fs.semester");
    } elseif ($tab === 'structures') {
        $list = rows('SELECT fs.*, c.code AS course_code, c.name AS course_name,
                             (SELECT COUNT(*) FROM fee_invoices i WHERE i.fee_structure_id = fs.id) AS invoices,
                             (SELECT COALESCE(SUM(i.paid), 0) FROM fee_invoices i WHERE i.fee_structure_id = fs.id) AS collected,
                             (SELECT COALESCE(SUM(i.amount - i.discount), 0) FROM fee_invoices i WHERE i.fee_structure_id = fs.id) AS billed,
                             (SELECT COUNT(*) FROM students s WHERE s.course_id = fs.course_id AND s.semester = fs.semester AND s.status = \'active\') AS students
                      FROM fee_structures fs JOIN courses c ON c.id = fs.course_id ' . (get_int('course') ? 'WHERE fs.course_id = ' . get_int('course') : '') . '
                      ORDER BY c.code, fs.semester, fs.due_date');
    } else {
        $where = ['1=1'];
        $params = [];
        $from_d = valid_date(get('from')) ? get('from') : '';
        $to_d = valid_date(get('to')) ? get('to') : '';
        if ($from_d) { $where[] = 'p.paid_on >= ?'; $params[] = $from_d; }
        if ($to_d) { $where[] = 'p.paid_on <= ?'; $params[] = $to_d; }
        if (isset($METHODS[get('method')])) { $where[] = 'p.method = ?'; $params[] = get('method'); }
        if ($q = get('q')) { $where[] = '(u.name LIKE ? OR p.receipt_no LIKE ? OR i.invoice_no LIKE ? OR p.reference LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%", "%$q%"); }
        $from = 'FROM fee_payments p JOIN fee_invoices i ON i.id = p.invoice_id JOIN fee_structures fs ON fs.id = i.fee_structure_id JOIN students s ON s.id = i.student_id
                 JOIN users u ON u.id = s.user_id LEFT JOIN users cu ON cu.id = p.collected_by WHERE ' . implode(' AND ', $where);
        if (get('export') === 'csv') {
            csv_out('payments-' . date('Ymd') . '.csv', ['Receipt', 'Date', 'Student', 'Roll no', 'Invoice', 'Fee', 'Method', 'Reference', 'Amount', 'Collected by'],
                rows("SELECT p.receipt_no, p.paid_on, u.name, s.roll_no, i.invoice_no, fs.title, p.method, p.reference, p.amount, cu.name $from ORDER BY p.paid_on DESC, p.id DESC", $params));
        }
        $sum = (float) val("SELECT COALESCE(SUM(p.amount), 0) $from", $params);
        $total = (int) val("SELECT COUNT(*) $from", $params);
        $p = paginate($total, 15);
        $list = rows("SELECT p.*, u.name, u.avatar, s.roll_no, i.invoice_no, fs.title, cu.name AS collector $from ORDER BY p.paid_on DESC, p.id DESC LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
    }

    require __DIR__ . '/includes/header.php';
    $actions = tabs(['invoices' => ['Invoices', 'receipt'], 'structures' => ['Fee structures', 'diagram-3'], 'payments' => ['Payments', 'cash-stack']], $tab);
    echo page_head('Fees & payments', 'Bill students, collect payments and issue receipts.', $actions, ['Fees' => null]);
    ?>
    <div class="kpis mb-4">
        <div class="kpi"><div class="kpi-label"><i class="bi bi-receipt"></i>Billed</div><div class="kpi-value"><?= e(money($totals['net'])) ?></div><div class="kpi-foot">After concessions</div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-cash-stack"></i>Collected</div><div class="kpi-value"><?= e(money($totals['paid'])) ?></div><div class="kpi-foot"><?= pct($totals['paid'], $totals['net'], 0) ?>% of billed</div></div>
        <a class="kpi" href="<?= e(url('fees.php?status=unpaid')) ?>"><div class="kpi-label"><i class="bi bi-hourglass-split"></i>Outstanding</div><div class="kpi-value"><?= e(money($totals['due'])) ?></div><div class="kpi-foot">Unpaid and partial invoices</div></a>
        <a class="kpi" href="<?= e(url('fees.php?status=overdue')) ?>"><div class="kpi-label"><i class="bi bi-exclamation-octagon"></i>Overdue</div><div class="kpi-value text-danger-2"><?= e(money($totals['overdue'])) ?></div><div class="kpi-foot">Past due date</div></a>
    </div>

    <?php if ($tab === 'invoices'): ?>
        <div class="panel">
            <form class="filters auto-submit" method="get">
                <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Student, roll no or invoice no"></div>
                <select class="form-select" name="course" aria-label="Course"><option value="">All courses</option><?= opts($courses, get('course'), 'id', 'code') ?></select>
                <select class="form-select" name="structure" aria-label="Fee"><option value="">All fees</option><?= opts($structs, get('structure')) ?></select>
                <select class="form-select" name="status" aria-label="Status"><option value="">Any status</option><?= opts_map(['unpaid' => 'Unpaid', 'partial' => 'Partly paid', 'paid' => 'Paid', 'overdue' => 'Overdue'], get('status')) ?></select>
                <span class="spacer"></span>
                <a class="btn btn-outline" href="<?= e(qs(['export' => 'csv'])) ?>"><i class="bi bi-download"></i>Export</a>
            </form>
            <?php if (!$list): ?><?= empty_state('receipt', 'No invoices match', 'Create a fee structure and generate invoices, or change the filters.') ?><?php else: ?>
            <div class="table-wrap"><table class="data-table">
                <thead><tr><th><?= th_sort('invoice', 'Invoice', 'due') ?></th><th><?= th_sort('student', 'Student', 'due') ?></th><th style="min-width:180px">Fee</th><th class="text-end">Net amount</th><th class="text-end">Paid</th>
                    <th class="text-end"><?= th_sort('balance', 'Balance', 'due') ?></th><th><?= th_sort('due', 'Due', 'due') ?></th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($list as $i):
                    $overdue = $i['status'] !== 'paid' && $i['due_date'] < date('Y-m-d');
                    $r = ['invoice_id' => $i['id'], 'invoice_no' => $i['invoice_no'], 'name' => $i['name'], 'title' => $i['title'], 'amount' => round((float) $i['balance'], 2),
                        'balance' => round((float) $i['balance'], 2), 'balance_text' => money($i['balance'], true), 'discount' => (float) $i['discount'], 'max_discount' => round((float) $i['amount'] - (float) $i['paid'], 2)]; ?>
                    <tr>
                        <td><span class="code"><?= e($i['invoice_no']) ?></span></td>
                        <td><a class="cell-user" href="<?= e(url('student_view.php?id=' . $i['student_id'])) ?>"><?= avatar($i['name'], $i['avatar'], 'sm') ?><span class="cu-text"><strong><?= e($i['name']) ?></strong><small><?= e($i['roll_no']) ?>, <?= e($i['course_code']) ?> S<?= (int) $i['semester'] ?></small></span></a></td>
                        <td><?= e($i['title']) ?><?= (float) $i['discount'] > 0 ? '<div class="small-2 text-success-2">Concession ' . e(money($i['discount'])) . '</div>' : '' ?></td>
                        <td class="num"><?= e(money($i['amount'] - $i['discount'])) ?></td>
                        <td class="num"><?= e(money($i['paid'])) ?></td>
                        <td class="num fw-600 <?= $i['balance'] > 0 ? 'text-2' : 'text-muted-2' ?>"><?= e(money($i['balance'])) ?></td>
                        <td class="text-nowrap <?= $overdue ? 'overdue' : '' ?>"><?= e(fdate($i['due_date'])) ?></td>
                        <td><?= $overdue ? badge('overdue') : badge($i['status'], $i['status'] === 'partial' ? 'Partly paid' : null) ?></td>
                        <td><div class="row-actions">
                            <?php if ($i['balance'] > 0): ?><button class="btn btn-sm btn-soft" data-bs-toggle="modal" data-bs-target="#collectModal" data-record="<?= rec($r) ?>"><i class="bi bi-cash-coin"></i>Collect</button><?php endif; ?>
                            <div class="dropdown">
                                <button class="btn-icon" data-bs-toggle="dropdown" aria-label="More actions"><i class="bi bi-three-dots-vertical"></i></button>
                                <div class="dropdown-menu dropdown-menu-end">
                                    <a class="dropdown-item" href="<?= e(url('fees.php?tab=payments&q=' . urlencode($i['invoice_no']))) ?>"><i class="bi bi-clock-history"></i>Payment history</a>
                                    <?php if ($i['status'] !== 'paid'): ?><button class="dropdown-item" data-bs-toggle="modal" data-bs-target="#discountModal" data-record="<?= rec($r) ?>"><i class="bi bi-percent"></i>Set concession</button><?php endif; ?>
                                    <?php if ((float) $i['paid'] == 0.0): ?>
                                        <form method="post" data-confirm="Delete invoice <?= e($i['invoice_no']) ?>?" data-confirm-text="Only invoices without payments can be deleted.">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="delete_invoice"><input type="hidden" name="invoice_id" value="<?= (int) $i['id'] ?>">
                                            <button class="dropdown-item text-danger-2" type="submit"><i class="bi bi-trash3"></i>Delete invoice</button></form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?= pager($p) ?>
            <?php endif; ?>
        </div>

        <div class="modal fade crud-modal" id="collectModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <form class="modal-content" method="post">
                    <div class="modal-header"><div><h5 class="modal-title">Collect payment</h5><p class="modal-subtitle"><span data-text-from="name"></span>, <span data-text-from="title"></span> (<span data-text-from="invoice_no"></span>)</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body">
                        <?= csrf_field() ?><input type="hidden" name="action" value="collect"><input type="hidden" name="invoice_id" value="">
                        <div class="callout info mb-3"><i class="bi bi-wallet2"></i><div>Balance due: <strong data-text-from="balance_text"></strong></div></div>
                        <div class="row g-3">
                            <div class="col-6"><label class="form-label">Amount (₹)<span class="req">*</span></label><input class="form-control" type="number" step="0.01" min="1" name="amount" data-max-from="balance" required></div>
                            <div class="col-6"><label class="form-label">Payment date</label><input class="form-control" type="date" name="paid_on" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                            <div class="col-6"><label class="form-label">Method</label><select class="form-select" name="method" id="payMethod"><?= opts_map($METHODS, 'cash') ?></select></div>
                            <div class="col-6"><label class="form-label">Reference <span class="text-muted-2 fw-500" id="refHint">(optional for cash)</span></label><input class="form-control" name="reference" maxlength="80" placeholder="UTR / cheque no"></div>
                            <div class="col-12"><label class="form-label">Remarks</label><input class="form-control" name="remarks" maxlength="255"></div>
                        </div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" data-loading="Recording…"><i class="bi bi-check2-circle"></i>Record payment</button></div>
                </form>
            </div>
        </div>
        <div class="modal fade crud-modal" id="discountModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-sm modal-dialog-centered">
                <form class="modal-content" method="post">
                    <div class="modal-header"><div><h5 class="modal-title">Set concession</h5><p class="modal-subtitle" data-text-from="invoice_no"></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body">
                        <?= csrf_field() ?><input type="hidden" name="action" value="discount"><input type="hidden" name="invoice_id" value="">
                        <label class="form-label">Concession amount (₹)</label><input class="form-control" type="number" step="0.01" min="0" name="discount" data-max-from="max_discount" required>
                        <div class="form-text">Scholarships, waivers or sibling concessions. Set 0 to remove.</div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div>
                </form>
            </div>
        </div>
        <?php script('const pm = document.getElementById("payMethod"); if (pm) pm.addEventListener("change", () => { document.getElementById("refHint").textContent = pm.value === "cash" ? "(optional for cash)" : "(required)"; });'); ?>

    <?php elseif ($tab === 'structures'): ?>
        <div class="panel">
            <div class="filters">
                <form class="d-flex gap-2 auto-submit" method="get"><input type="hidden" name="tab" value="structures">
                    <select class="form-select" name="course" aria-label="Course"><option value="">All courses</option><?= opts($courses, get('course'), 'id', 'code') ?></select></form>
                <span class="spacer"></span>
                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#fsModal"><i class="bi bi-plus-lg"></i>New fee structure</button>
            </div>
            <?php if (!$list): ?><?= empty_state('diagram-3', 'No fee structures', 'Define tuition, exam and other fees per class, then generate invoices.') ?><?php else: ?>
            <div class="table-wrap"><table class="data-table">
                <thead><tr><th>Fee</th><th>Class</th><th class="text-end">Amount</th><th>Due date</th><th class="text-end">Invoices</th><th style="min-width:170px">Collected</th><th class="text-end">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($list as $f): $missing = (int) $f['students'] - (int) $f['invoices']; ?>
                    <tr>
                        <td><strong class="text-2 fw-600"><?= e($f['title']) ?></strong><div class="small-2 text-muted-2"><?= e($f['description']) ?></div></td>
                        <td><?= e($f['course_code']) ?><div class="small-2 text-muted-2">Semester <?= (int) $f['semester'] ?></div></td>
                        <td class="num fw-600 text-2"><?= e(money($f['amount'])) ?></td>
                        <td class="text-nowrap"><?= e(fdate($f['due_date'])) ?></td>
                        <td class="num"><?= (int) $f['invoices'] ?>/<?= (int) $f['students'] ?></td>
                        <td><?= meter_cell(pct($f['collected'], $f['billed']), 'success') ?><div class="small-2 text-muted-2"><?= e(money($f['collected'])) ?> of <?= e(money($f['billed'])) ?></div></td>
                        <td><div class="row-actions">
                            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="generate"><input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                                <button class="btn btn-sm <?= $missing > 0 ? 'btn-soft' : 'btn-ghost' ?>" type="submit" <?= $missing > 0 ? '' : 'disabled' ?> data-loading="Generating…"><i class="bi bi-receipt"></i><?= $missing > 0 ? "Invoice $missing" : 'All invoiced' ?></button></form>
                            <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#fsModal" data-record="<?= rec(['id' => $f['id'], 'title' => $f['title'], 'course_id' => $f['course_id'], 'semester' => $f['semester'], 'amount' => $f['amount'], 'due_date' => $f['due_date'], 'description' => $f['description']]) ?>" aria-label="Edit"><i class="bi bi-pencil"></i></button>
                            <form method="post" data-confirm="Delete <?= e($f['title']) ?>?" data-confirm-text="Unpaid invoices for this fee are deleted too. Fees with payments cannot be deleted.">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete_structure"><input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                                <button class="btn-icon danger" type="submit" aria-label="Delete"><i class="bi bi-trash3"></i></button></form>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
        <div class="modal fade crud-modal" id="fsModal" tabindex="-1" aria-hidden="true" data-title-add="New fee structure" data-title-edit="Edit fee structure">
            <div class="modal-dialog">
                <form class="modal-content" method="post">
                    <div class="modal-header"><h5 class="modal-title">New fee structure</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body">
                        <?= csrf_field() ?><input type="hidden" name="action" value="save_structure"><input type="hidden" name="id" value="" data-reset="">
                        <div class="row g-3">
                            <div class="col-12"><label class="form-label">Title<span class="req">*</span></label><input class="form-control" name="title" required placeholder="Tuition Fee - Semester 1"></div>
                            <div class="col-8"><label class="form-label">Course<span class="req">*</span></label><select class="form-select" name="course_id" required><option value="">Choose…</option><?= opts($courses, null, 'id', 'name') ?></select></div>
                            <div class="col-4"><label class="form-label">Semester</label><select class="form-select" name="semester"><?php for ($i = 1; $i <= 8; $i++): ?><option value="<?= $i ?>"><?= $i ?></option><?php endfor; ?></select></div>
                            <div class="col-6"><label class="form-label">Amount (₹)<span class="req">*</span></label><input class="form-control" type="number" step="0.01" min="1" name="amount" required></div>
                            <div class="col-6"><label class="form-label">Due date<span class="req">*</span></label><input class="form-control" type="date" name="due_date" required></div>
                            <div class="col-12"><label class="form-label">Description</label><input class="form-control" name="description" maxlength="255"></div>
                            <div class="col-12" data-show-on="edit"><div class="form-check"><input class="form-check-input" type="checkbox" name="sync" value="1" id="syncInv"><label class="form-check-label small" for="syncInv">Also update amount and due date on invoices with no payments yet</label></div></div>
                        </div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save fee</button></div>
                </form>
            </div>
        </div>

    <?php else: /* payments */ ?>
        <div class="panel">
            <form class="filters auto-submit" method="get">
                <input type="hidden" name="tab" value="payments">
                <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Student, receipt, invoice or reference"></div>
                <input class="form-control" type="date" name="from" value="<?= e($from_d) ?>" aria-label="From date">
                <input class="form-control" type="date" name="to" value="<?= e($to_d) ?>" aria-label="To date">
                <select class="form-select" name="method" aria-label="Method"><option value="">All methods</option><?= opts_map($METHODS, get('method')) ?></select>
                <span class="spacer"></span>
                <a class="btn btn-outline" href="<?= e(qs(['export' => 'csv'])) ?>"><i class="bi bi-download"></i>Export</a>
            </form>
            <?php if (!$list): ?><?= empty_state('cash-stack', 'No payments match', 'Change the dates or filters.') ?><?php else: ?>
            <div class="table-wrap"><table class="data-table">
                <thead><tr><th>Receipt</th><th>Date</th><th>Student</th><th>Fee</th><th>Method</th><th>Collected by</th><th class="text-end">Amount</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($list as $py): ?>
                    <tr>
                        <td><span class="code"><?= e($py['receipt_no']) ?></span></td>
                        <td class="text-nowrap"><?= e(fdate($py['paid_on'])) ?></td>
                        <td><div class="cell-user"><?= avatar($py['name'], $py['avatar'], 'sm') ?><div class="cu-text"><strong><?= e($py['name']) ?></strong><small><?= e($py['roll_no']) ?></small></div></div></td>
                        <td><?= e($py['title']) ?><div class="small-2 text-muted-2"><?= e($py['invoice_no']) ?></div></td>
                        <td><?= e($METHODS[$py['method']]) ?><div class="small-2 text-muted-2"><?= e($py['reference']) ?></div></td>
                        <td><?= e($py['collector'] ?? '—') ?></td>
                        <td class="num fw-600 text-2"><?= e(money($py['amount'], true)) ?></td>
                        <td><a class="btn btn-sm btn-ghost" href="<?= e(url('receipt.php?id=' . $py['id'])) ?>"><i class="bi bi-printer"></i>Receipt</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><td colspan="6">Total for this filter</td><td class="num"><?= e(money($sum, true)) ?></td><td></td></tr></tfoot>
            </table></div>
            <?= pager($p) ?>
            <?php endif; ?>
        </div>
    <?php endif;
    require __DIR__ . '/includes/footer.php';
    exit;
}

// ================================================================== STUDENT / PARENT
$s = viewer_student();
if (!$s) deny('No student record is linked to this account.');
$sum = fee_summary((int) $s['id']);
$invoices = rows('SELECT i.*, fs.title, fs.description, (i.amount - i.discount - i.paid) AS balance FROM fee_invoices i JOIN fee_structures fs ON fs.id = i.fee_structure_id
                  WHERE i.student_id = ? ORDER BY i.status = \'paid\', i.due_date', [$s['id']]);
$payments = rows('SELECT p.*, i.invoice_no, fs.title FROM fee_payments p JOIN fee_invoices i ON i.id = p.invoice_id JOIN fee_structures fs ON fs.id = i.fee_structure_id
                  WHERE i.student_id = ? ORDER BY p.paid_on DESC, p.id DESC', [$s['id']]);

require __DIR__ . '/includes/header.php';
echo page_head('Fees & receipts', is_role('parent') ? "Fee invoices and receipts for {$s['name']}." : 'Your fee invoices, balance and payment receipts.', '', ['Fees' => null]);
?>
<div class="kpis kpis-3 mb-4">
    <div class="kpi"><div class="kpi-label"><i class="bi bi-receipt"></i>Total fees</div><div class="kpi-value"><?= e(money($sum['net'])) ?></div><div class="kpi-foot">After concessions</div></div>
    <div class="kpi"><div class="kpi-label"><i class="bi bi-check2-circle"></i>Paid</div><div class="kpi-value"><?= e(money($sum['paid'])) ?></div><div class="kpi-foot"><?= count($payments) ?> payments</div></div>
    <div class="kpi"><div class="kpi-label"><i class="bi bi-hourglass-split"></i>Balance</div><div class="kpi-value <?= $sum['overdue'] > 0 ? 'text-danger-2' : '' ?>"><?= e(money($sum['balance'])) ?></div><div class="kpi-foot"><?= $sum['overdue'] > 0 ? e(money($sum['overdue'])) . ' is overdue' : ($sum['balance'] > 0 ? 'Not yet due' : 'Nothing to pay') ?></div></div>
</div>
<?php if ($sum['balance'] > 0): ?>
    <div class="callout info mb-4"><i class="bi bi-info-circle"></i><div>Pay at the accounts office (cash, UPI or card) or by bank transfer quoting the invoice number. Receipts appear here as soon as the accounts office records the payment.</div></div>
<?php endif; ?>
<div class="row grid-gap">
    <div class="col-xl-7">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title"><i class="bi bi-receipt"></i>Invoices</h3></div>
            <?php if (!$invoices): ?><?= empty_state('receipt', 'No invoices yet') ?><?php else: ?>
            <div class="table-wrap"><table class="data-table">
                <thead><tr><th>Fee</th><th>Due</th><th class="text-end">Amount</th><th class="text-end">Balance</th><th>Status</th></tr></thead>
                <tbody><?php foreach ($invoices as $i): $overdue = $i['status'] !== 'paid' && $i['due_date'] < date('Y-m-d'); ?>
                    <tr><td><strong class="text-2 fw-600"><?= e($i['title']) ?></strong><div class="small-2 text-muted-2"><?= e($i['invoice_no']) ?><?= (float) $i['discount'] > 0 ? ', concession ' . e(money($i['discount'])) : '' ?></div></td>
                        <td class="text-nowrap <?= $overdue ? 'overdue' : '' ?>"><?= e(fdate($i['due_date'])) ?></td>
                        <td class="num"><?= e(money($i['amount'] - $i['discount'])) ?></td><td class="num fw-600"><?= e(money($i['balance'])) ?></td>
                        <td><?= $overdue ? badge('overdue') : badge($i['status'], $i['status'] === 'partial' ? 'Partly paid' : null) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-xl-5">
        <div class="panel h-100">
            <div class="panel-head"><h3 class="panel-title"><i class="bi bi-cash-stack"></i>Receipts</h3></div>
            <?php if (!$payments): ?><?= empty_state('cash-stack', 'No payments yet') ?><?php endif; ?>
            <?php foreach ($payments as $py): ?>
                <a class="list-row" href="<?= e(url('receipt.php?id=' . $py['id'])) ?>">
                    <span class="icon-chip success"><i class="bi bi-receipt-cutoff"></i></span>
                    <div class="list-main"><div class="list-title"><?= e($py['title']) ?></div><div class="list-sub"><?= e($py['receipt_no']) ?>, <?= e(fdate($py['paid_on'])) ?>, <?= e($METHODS[$py['method']]) ?></div></div>
                    <div class="list-end"><strong class="num text-2"><?= e(money($py['amount'])) ?></strong><div><i class="bi bi-printer"></i></div></div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
