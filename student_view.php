<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();

$id = get_int('id');
if (!$id && ($vs = viewer_student())) $id = (int) $vs['id'];
if (!$id || !can_view_student($id)) deny('You can only view student records you are responsible for.');
$s = student_by_id($id);
if (!$s) deny('That student record does not exist.');

$overall = attendance_overall($id);
$bySubject = attendance_by_subject($id, (int) $s['course_id'], (int) $s['semester']);
$exams = student_exam_summaries($id, !is_role('admin', 'faculty'));
$fees = fee_summary($id);
$invoices = rows('SELECT i.*, fs.title FROM fee_invoices i JOIN fee_structures fs ON fs.id = i.fee_structure_id WHERE i.student_id = ? ORDER BY i.due_date', [$id]);
$assign = rows("SELECT a.title, a.due_date, a.max_marks, sb.code, sm.status, sm.marks, sm.submitted_at FROM assignments a
                JOIN subjects sb ON sb.id = a.subject_id LEFT JOIN assignment_submissions sm ON sm.assignment_id = a.id AND sm.student_id = ?
                WHERE sb.course_id = ? AND sb.semester = ? ORDER BY a.due_date DESC", [$id, $s['course_id'], $s['semester']]);
$submitted = count(array_filter($assign, fn($a) => $a['status']));
$canSeeFees = is_role('admin', 'accountant', 'student', 'parent');

$pageTitle = $s['name'];
$activeNav = is_role('admin', 'faculty', 'accountant') ? 'students' : 'dashboard';
require __DIR__ . '/includes/header.php';

$crumbs = is_role('admin', 'faculty', 'accountant') ? ['Students' => 'students.php', $s['name'] => null] : ['Profile' => null];
echo page_head('Student profile', '', is_role('admin') ? '<a class="btn btn-outline" href="' . e(url('students.php?q=' . urlencode($s['roll_no']))) . '"><i class="bi bi-pencil"></i>Edit in students</a>' : '', $crumbs);
?>
<div class="panel mb-4">
    <div class="profile-hero">
        <?= avatar($s['name'], $s['avatar'], 'xl') ?>
        <div class="flex-grow-1 mw-0">
            <div class="d-flex align-items-center gap-2 flex-wrap"><h2><?= e($s['name']) ?></h2><?= badge($s['status']) ?></div>
            <div class="meta">
                <span><i class="bi bi-hash"></i><?= e($s['roll_no']) ?></span>
                <span><i class="bi bi-mortarboard"></i><?= e($s['course_name']) ?>, semester <?= (int) $s['semester'] ?>, section <?= e($s['section']) ?></span>
                <span><i class="bi bi-building"></i><?= e($s['department_name']) ?></span>
                <span><i class="bi bi-envelope"></i><?= e($s['email']) ?></span>
                <?php if ($s['phone']): ?><span><i class="bi bi-telephone"></i><?= e($s['phone']) ?></span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="kpis" style="border-radius:0 0 var(--r-lg) var(--r-lg);border-width:1px 0 0;box-shadow:none">
        <div class="kpi"><div class="kpi-label"><i class="bi bi-check2-square"></i>Attendance</div><div class="kpi-value"><?= $overall['pct'] ?><small>%</small></div><div class="kpi-foot"><?= (int) $overall['attended'] ?> of <?= (int) $overall['total'] ?> classes</div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-award"></i>Average score</div><div class="kpi-value"><?= $exams ? round(array_sum(array_column($exams, 'pct')) / count($exams), 1) . '<small>%</small>' : '—' ?></div><div class="kpi-foot"><?= count($exams) ?> exams</div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-journal-check"></i>Assignments submitted</div><div class="kpi-value"><?= $submitted ?><small>/<?= count($assign) ?></small></div><div class="kpi-foot">This semester</div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-wallet2"></i>Fee balance</div><div class="kpi-value"><?= $canSeeFees ? e(money($fees['balance'])) : '—' ?></div><div class="kpi-foot"><?= $canSeeFees && $fees['overdue'] > 0 ? '<span class="text-danger-2 fw-600">' . e(money($fees['overdue'])) . ' overdue</span>' : '&nbsp;' ?></div></div>
    </div>
</div>

<div class="row grid-gap">
    <div class="col-xl-4">
        <div class="panel">
            <div class="panel-head"><h3 class="panel-title"><i class="bi bi-person-vcard"></i>Details</h3></div>
            <div class="panel-body">
                <dl class="facts">
                    <div><dt>Admission number</dt><dd><?= e($s['admission_no']) ?></dd></div>
                    <div><dt>Admitted on</dt><dd><?= e(fdate($s['admission_date'])) ?></dd></div>
                    <div><dt>Date of birth</dt><dd><?= e(fdate($s['dob'])) ?></dd></div>
                    <div><dt>Gender</dt><dd><?= e(ucfirst($s['gender'])) ?></dd></div>
                    <div><dt>Blood group</dt><dd><?= e($s['blood_group'] ?: '—') ?></dd></div>
                    <div><dt>Guardian</dt><dd><?= e($s['guardian_name'] ?: '—') ?></dd></div>
                    <div><dt>Guardian phone</dt><dd><?= e($s['guardian_phone'] ?: '—') ?></dd></div>
                    <div><dt>Parent login</dt><dd><?= e($s['parent_email'] ?: 'Not linked') ?></dd></div>
                    <div style="grid-column:1/-1"><dt>Address</dt><dd><?= e($s['address'] ?: '—') ?></dd></div>
                </dl>
            </div>
        </div>
    </div>
    <div class="col-xl-8">
        <div class="panel">
            <nav class="nav-underline-x" role="tablist">
                <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#t-att" type="button" role="tab">Attendance</button>
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#t-res" type="button" role="tab">Results</button>
                <?php if ($canSeeFees): ?><button class="nav-link" data-bs-toggle="tab" data-bs-target="#t-fee" type="button" role="tab">Fees</button><?php endif; ?>
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#t-asg" type="button" role="tab">Assignments</button>
            </nav>
            <div class="tab-content">
                <div class="tab-pane fade show active" id="t-att" role="tabpanel">
                    <div class="table-wrap"><table class="data-table">
                        <thead><tr><th>Subject</th><th class="text-end">Attended</th><th class="text-end">Absent</th><th style="width:34%">Rate</th></tr></thead>
                        <tbody><?php foreach ($bySubject as $r): ?>
                            <tr class="<?= $r['total'] && $r['pct'] < MIN_ATTENDANCE ? 'tr-warn' : '' ?>"><td><strong class="text-2 fw-600"><?= e($r['name']) ?></strong><div class="small-2 text-muted-2"><?= e($r['code']) ?>, <?= e($r['faculty_name'] ?? 'Unassigned') ?></div></td>
                                <td class="num"><?= (int) $r['attended'] ?>/<?= (int) $r['total'] ?></td><td class="num"><?= (int) $r['absent'] ?></td><td><?= meter_cell($r['pct']) ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                </div>
                <div class="tab-pane fade" id="t-res" role="tabpanel">
                    <?php if (!$exams): ?><?= empty_state('award', 'No results yet') ?><?php else: ?>
                    <div class="table-wrap"><table class="data-table">
                        <thead><tr><th>Exam</th><th class="text-end">Marks</th><th class="text-end">Score</th><th class="text-end">Class average</th><th>Grade</th><th>Result</th></tr></thead>
                        <tbody><?php foreach (array_reverse($exams) as $x): ?>
                            <tr><td><strong class="text-2 fw-600"><?= e($x['name']) ?></strong><div class="small-2 text-muted-2"><?= e(fdate($x['start_date'])) ?></div></td>
                                <td class="num"><?= rtrim(rtrim(number_format((float) $x['total'], 1), '0'), '.') ?>/<?= (int) $x['out_of'] ?></td>
                                <td class="num fw-600"><?= $x['pct'] ?>%</td><td class="num text-muted-2"><?= $x['class_pct'] ?>%</td>
                                <td><?= grade_pill(grade_for($x['pct'])) ?></td><td><?= badge($x['passed'] ? 'pass' : 'fail') ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                    <?php endif; ?>
                </div>
                <?php if ($canSeeFees): ?>
                <div class="tab-pane fade" id="t-fee" role="tabpanel">
                    <div class="table-wrap"><table class="data-table">
                        <thead><tr><th>Invoice</th><th>Fee</th><th>Due</th><th class="text-end">Net</th><th class="text-end">Paid</th><th>Status</th></tr></thead>
                        <tbody><?php foreach ($invoices as $i): ?>
                            <tr><td><span class="code"><?= e($i['invoice_no']) ?></span></td><td><?= e($i['title']) ?></td><td><?= e(fdate($i['due_date'])) ?></td>
                                <td class="num"><?= e(money($i['amount'] - $i['discount'])) ?></td><td class="num"><?= e(money($i['paid'])) ?></td><td><?= badge($i['status']) ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                </div>
                <?php endif; ?>
                <div class="tab-pane fade" id="t-asg" role="tabpanel">
                    <?php if (!$assign): ?><?= empty_state('journal-text', 'No assignments yet') ?><?php else: ?>
                    <div class="table-wrap"><table class="data-table">
                        <thead><tr><th>Assignment</th><th>Due</th><th>Status</th><th class="text-end">Marks</th></tr></thead>
                        <tbody><?php foreach ($assign as $a):
                            $st = $a['status'] ?: (strtotime($a['due_date']) < time() ? 'missing' : 'pending'); ?>
                            <tr><td><strong class="text-2 fw-600"><?= e($a['title']) ?></strong><div class="small-2 text-muted-2"><?= e($a['code']) ?></div></td>
                                <td class="text-nowrap"><?= e(fdate($a['due_date'], 'd M, g:i A')) ?></td><td><?= badge($st) ?></td>
                                <td class="num"><?= $a['marks'] !== null ? e(rtrim(rtrim((string) $a['marks'], '0'), '.')) . '/' . (int) $a['max_marks'] : '—' ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
