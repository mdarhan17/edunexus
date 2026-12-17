<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'faculty', 'student', 'parent');

$STATUSES = ['present' => 'Present', 'absent' => 'Absent', 'late' => 'Late', 'excused' => 'Excused'];
$staff = is_role('admin', 'faculty');
$fac = my_faculty();

/** Subjects the current staff member may mark. */
function attendance_subjects(): array
{
    $sql = 'SELECT sb.id, sb.name, sb.code, sb.course_id, sb.semester, sb.faculty_id, c.code AS course_code
            FROM subjects sb JOIN courses c ON c.id = sb.course_id';
    if (is_role('faculty')) return rows($sql . ' WHERE sb.faculty_id = ? ORDER BY c.code, sb.semester, sb.code', [my_faculty()['id'] ?? 0]);
    return rows($sql . ' ORDER BY c.code, sb.semester, sb.code');
}

function subject_optgroups(array $subjects, $selected): string
{
    $groups = [];
    foreach ($subjects as $s) $groups[$s['course_code'] . ' semester ' . $s['semester']][] = $s;
    $html = '';
    foreach ($groups as $label => $list) {
        $html .= '<optgroup label="' . e($label) . '">';
        foreach ($list as $s) $html .= '<option value="' . (int) $s['id'] . '"' . ((int) $selected === (int) $s['id'] ? ' selected' : '') . '>' . e($s['code'] . ' ' . $s['name']) . '</option>';
        $html .= '</optgroup>';
    }
    return $html;
}

// ------------------------------------------------------------------ save register
if (is_post()) {
    verify_csrf();
    if (!$staff) deny();
    try {
        $subjectId = post_int('subject_id');
        $date = post('date');
        $subject = row('SELECT sb.*, c.code AS course_code FROM subjects sb JOIN courses c ON c.id = sb.course_id WHERE sb.id = ?', [$subjectId]);
        need((bool) $subject, 'Choose a subject.');
        need(is_role('admin') || (int) $subject['faculty_id'] === (int) ($fac['id'] ?? 0), 'You can only mark attendance for your own subjects.');
        need(valid_date($date) && $date <= date('Y-m-d'), 'Attendance cannot be marked for a future date.');
        need(is_role('admin') || $date >= date('Y-m-d', strtotime('-30 days')), 'Faculty can edit attendance for the last 30 days only. Ask the administrator for older corrections.');
        need(date('N', strtotime($date)) != 7, 'Sunday is not a working day.');
        $marks = is_array($_POST['status'] ?? null) ? $_POST['status'] : [];
        need(count($marks) > 0, 'There are no students to mark.');

        $valid = array_map('intval', array_column(rows("SELECT id FROM students WHERE course_id = ? AND semester = ? AND status = 'active'",
            [$subject['course_id'], $subject['semester']]), 'id'));
        $before = [];
        foreach (rows('SELECT student_id, status FROM attendance WHERE subject_id = ? AND att_date = ?', [$subjectId, $date]) as $r) $before[(int) $r['student_id']] = $r['status'];

        db()->beginTransaction();
        $stmt = db()->prepare('INSERT INTO attendance (student_id, subject_id, att_date, status, marked_by) VALUES (?, ?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE status = VALUES(status), marked_by = VALUES(marked_by)');
        $count = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0];
        $newAbsent = [];
        foreach ($marks as $sid => $status) {
            $sid = (int) $sid;
            if (!in_array($sid, $valid, true) || !isset($STATUSES[$status])) continue;
            $stmt->execute([$sid, $subjectId, $date, $status, uid()]);
            $count[$status]++;
            if ($status === 'absent' && ($before[$sid] ?? null) !== 'absent') $newAbsent[] = $sid;
        }
        db()->commit();

        if ($newAbsent) {
            foreach (rows('SELECT s.parent_id, s.user_id, u.name FROM students s JOIN users u ON u.id = s.user_id WHERE s.id IN (' . in_marks($newAbsent) . ')', $newAbsent) as $st) {
                $msg = "{$st['name']} was marked absent in {$subject['name']} on " . fdate($date) . '.';
                if ($st['parent_id']) notify($st['parent_id'], 'Absence recorded', $msg, 'attendance.php', 'person-x');
                notify($st['user_id'], 'Marked absent', "You were marked absent in {$subject['name']} on " . fdate($date) . '.', 'attendance.php', 'person-x');
            }
        }
        log_activity('attendance.mark', "Marked attendance for {$subject['name']} on $date");
        flash('success', sprintf('Attendance saved for %s on %s: %d present, %d absent, %d late, %d excused.',
            $subject['code'], fdate($date), $count['present'], $count['absent'], $count['late'], $count['excused']));
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error', friendly_error($e));
    }
    redirect('attendance.php?subject_id=' . post_int('subject_id') . '&date=' . urlencode(post('date')));
}

$pageTitle = 'Attendance';
$activeNav = 'attendance';
$useCharts = true;

// ================================================================== STAFF VIEW
if ($staff) {
    $tab = get('tab') === 'report' ? 'report' : 'mark';
    $subjects = attendance_subjects();
    $subjectId = get_int('subject_id', (int) ($subjects[0]['id'] ?? 0));
    $subject = null;
    foreach ($subjects as $s) if ((int) $s['id'] === $subjectId) $subject = $s;
    if (!$subject && $subjects) { $subject = $subjects[0]; $subjectId = (int) $subject['id']; }

    if ($tab === 'mark') {
        $date = valid_date(get('date')) && get('date') <= date('Y-m-d') ? get('date') : date('Y-m-d');
        $students = $subject ? rows("SELECT s.id, s.roll_no, u.name, u.avatar, a.status,
                    (SELECT ROUND(100 * SUM(x.status IN ('present','late')) / NULLIF(COUNT(*), 0), 1) FROM attendance x WHERE x.student_id = s.id AND x.subject_id = ?) AS pct
                FROM students s JOIN users u ON u.id = s.user_id
                LEFT JOIN attendance a ON a.student_id = s.id AND a.subject_id = ? AND a.att_date = ?
                WHERE s.course_id = ? AND s.semester = ? AND s.status = 'active' ORDER BY s.roll_no",
            [$subjectId, $subjectId, $date, $subject['course_id'], $subject['semester']]) : [];
        $marked = count(array_filter($students, fn($s) => $s['status']));
    } else {
        $from = valid_date(get('from')) ? get('from') : date('Y-m-d', strtotime('-30 days'));
        $to = valid_date(get('to')) ? get('to') : date('Y-m-d');
        if ($from > $to) [$from, $to] = [$to, $from];
        $report = $subject ? rows("SELECT s.id, s.roll_no, u.name, u.avatar, COUNT(a.id) AS total,
                    COALESCE(SUM(a.status = 'present'), 0) AS present, COALESCE(SUM(a.status = 'absent'), 0) AS absent,
                    COALESCE(SUM(a.status = 'late'), 0) AS late, COALESCE(SUM(a.status = 'excused'), 0) AS excused
                FROM students s JOIN users u ON u.id = s.user_id
                LEFT JOIN attendance a ON a.student_id = s.id AND a.subject_id = ? AND a.att_date BETWEEN ? AND ?
                WHERE s.course_id = ? AND s.semester = ? AND s.status = 'active' GROUP BY s.id ORDER BY s.roll_no",
            [$subjectId, $from, $to, $subject['course_id'], $subject['semester']]) : [];
        foreach ($report as &$r) $r['pct'] = pct((int) $r['present'] + (int) $r['late'], $r['total']);
        unset($r);
        if (get('sort') === 'pct') usort($report, fn($a, $b) => $a['pct'] <=> $b['pct']);
        if (get('export') === 'csv' && $subject) {
            csv_out("attendance-{$subject['code']}-$from-to-$to.csv", ['Roll no', 'Student', 'Classes', 'Present', 'Late', 'Absent', 'Excused', 'Attendance %'],
                array_map(fn($r) => [$r['roll_no'], $r['name'], $r['total'], $r['present'], $r['late'], $r['absent'], $r['excused'], $r['pct']], $report));
        }
        $daily = $subject ? rows("SELECT att_date, COUNT(*) AS total, SUM(status IN ('present','late')) AS attended FROM attendance
                                  WHERE subject_id = ? AND att_date BETWEEN ? AND ? GROUP BY att_date ORDER BY att_date", [$subjectId, $from, $to]) : [];
        $sessions = count($daily);
        $avg = $report ? round(array_sum(array_column($report, 'pct')) / count($report), 1) : 0;
        $below = count(array_filter($report, fn($r) => $r['total'] > 0 && $r['pct'] < MIN_ATTENDANCE));
    }

    require __DIR__ . '/includes/header.php';
    echo page_head('Attendance', $tab === 'mark' ? 'Mark the class register for a subject and date.' : 'Attendance summary per student for a date range.',
        tabs(['mark' => ['Mark register', 'check2-square'], 'report' => ['Report', 'bar-chart']], $tab), ['Attendance' => null]);

    if (!$subjects): ?>
        <div class="panel"><?= empty_state('book', 'No subjects assigned', 'Subjects assigned to you will appear here for attendance.') ?></div>
    <?php elseif ($tab === 'mark'): ?>
        <div class="panel">
            <form class="filters auto-submit" method="get">
                <input type="hidden" name="tab" value="mark">
                <select class="form-select" name="subject_id" aria-label="Subject" style="min-width:280px"><?= subject_optgroups($subjects, $subjectId) ?></select>
                <input class="form-control" type="date" name="date" value="<?= e($date) ?>" max="<?= date('Y-m-d') ?>" aria-label="Date">
                <span class="spacer"></span>
                <?php if ($marked): ?><span class="pill pill-success">Register saved for <?= e(fdate($date, 'd M')) ?></span><?php else: ?><span class="pill pill-warning">Not marked yet</span><?php endif; ?>
            </form>
            <?php if (date('N', strtotime($date)) == 7): ?>
                <?= empty_state('calendar-x', 'Sunday', 'Choose a working day to mark attendance.') ?>
            <?php elseif (!$students): ?>
                <?= empty_state('people', 'No active students', 'No active students are enrolled in ' . $subject['course_code'] . ' semester ' . $subject['semester'] . '.') ?>
            <?php else: ?>
            <form method="post" id="attendanceForm">
                <?= csrf_field() ?>
                <input type="hidden" name="subject_id" value="<?= (int) $subjectId ?>">
                <input type="hidden" name="date" value="<?= e($date) ?>">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 px-4 py-3" style="border-bottom:1px solid var(--border)">
                    <div class="att-summary">
                        <span><b id="cnt-present">0</b> present</span><span><b id="cnt-absent">0</b> absent</span><span><b id="cnt-late">0</b> late</span><span><b id="cnt-excused">0</b> excused</span>
                        <span class="text-muted-2"><?= count($students) ?> students in <?= e($subject['course_code']) ?> semester <?= (int) $subject['semester'] ?></span>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-soft-success" data-mark-all="present"><i class="bi bi-check-all"></i>All present</button>
                        <button type="button" class="btn btn-sm btn-soft-danger" data-mark-all="absent"><i class="bi bi-x"></i>All absent</button>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th style="width:60px">Roll</th><th>Student</th><th style="width:180px">Attendance so far</th><th class="text-end">Mark</th></tr></thead>
                        <tbody>
                        <?php foreach ($students as $s): $cur = $s['status'] ?: 'present'; ?>
                            <tr>
                                <td><span class="code"><?= e(substr($s['roll_no'], -3)) ?></span></td>
                                <td><div class="cell-user"><?= avatar($s['name'], $s['avatar'], 'sm') ?><div class="cu-text"><strong><?= e($s['name']) ?></strong><small><?= e($s['roll_no']) ?></small></div></div></td>
                                <td><?= $s['pct'] !== null ? meter_cell((float) $s['pct']) : '<span class="text-muted-2 small">No records</span>' ?></td>
                                <td class="text-end">
                                    <div class="att-toggle" role="radiogroup" aria-label="Attendance for <?= e($s['name']) ?>">
                                        <?php foreach ($STATUSES as $k => $label): $rid = "a{$s['id']}_$k"; ?>
                                            <input type="radio" name="status[<?= (int) $s['id'] ?>]" id="<?= $rid ?>" value="<?= $k ?>"<?= $cur === $k ? ' checked' : '' ?>><label for="<?= $rid ?>"><?= $label ?></label>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="panel-foot d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="small text-muted-2"><?= $marked ? 'Saving again updates the existing register.' : 'Unmarked students default to present.' ?> Parents are notified of new absences.</span>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-check2-circle"></i><?= $marked ? 'Update register' : 'Save register' ?></button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    <?php else: /* report */ ?>
        <div class="panel mb-4">
            <form class="filters auto-submit" method="get">
                <input type="hidden" name="tab" value="report">
                <select class="form-select" name="subject_id" aria-label="Subject" style="min-width:280px"><?= subject_optgroups($subjects, $subjectId) ?></select>
                <input class="form-control" type="date" name="from" value="<?= e($from) ?>" aria-label="From">
                <input class="form-control" type="date" name="to" value="<?= e($to) ?>" aria-label="To">
                <select class="form-select" name="sort" aria-label="Sort"><?= opts_map(['roll' => 'Sort by roll number', 'pct' => 'Lowest attendance first'], get('sort', 'roll')) ?></select>
                <span class="spacer"></span>
                <a class="btn btn-outline" href="<?= e(qs(['export' => 'csv'])) ?>"><i class="bi bi-download"></i>Export CSV</a>
            </form>
            <div class="kpis kpis-3" style="border:0;border-radius:0;box-shadow:none;border-bottom:1px solid var(--border)">
                <div class="kpi"><div class="kpi-label"><i class="bi bi-calendar3"></i>Sessions held</div><div class="kpi-value"><?= $sessions ?></div><div class="kpi-foot"><?= e(fdate($from, 'd M')) ?> to <?= e(fdate($to, 'd M Y')) ?></div></div>
                <div class="kpi"><div class="kpi-label"><i class="bi bi-graph-up"></i>Class average</div><div class="kpi-value"><?= $avg ?><small>%</small></div></div>
                <div class="kpi"><div class="kpi-label"><i class="bi bi-exclamation-triangle"></i>Below <?= MIN_ATTENDANCE ?>%</div><div class="kpi-value <?= $below ? 'text-danger-2' : '' ?>"><?= $below ?></div><div class="kpi-foot">students</div></div>
            </div>
            <div class="panel-body">
                <h3 class="panel-title mb-1">Daily attendance, <?= e($subject['code']) ?></h3>
                <p class="panel-sub mb-3">Share of students present or late in each session</p>
                <?php if ($daily): ?><div class="chart-box sm"><canvas id="dailyChart" role="img" aria-label="Daily attendance"></canvas></div>
                <?php else: ?><?= empty_state('calendar-x', 'No sessions in this range') ?><?php endif; ?>
            </div>
        </div>
        <div class="panel">
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th>Student</th><th class="text-end">Sessions</th><th class="text-end">Present</th><th class="text-end">Late</th><th class="text-end">Absent</th><th class="text-end">Excused</th><th style="width:200px">Attendance</th></tr></thead>
                    <tbody>
                    <?php foreach ($report as $r): ?>
                        <tr class="<?= $r['total'] && $r['pct'] < MIN_ATTENDANCE ? 'tr-warn' : '' ?>">
                            <td><a class="cell-user" href="<?= e(url('student_view.php?id=' . $r['id'])) ?>"><?= avatar($r['name'], $r['avatar'], 'sm') ?><span class="cu-text"><strong><?= e($r['name']) ?></strong><small><?= e($r['roll_no']) ?></small></span></a></td>
                            <td class="num"><?= (int) $r['total'] ?></td><td class="num"><?= (int) $r['present'] ?></td><td class="num"><?= (int) $r['late'] ?></td>
                            <td class="num"><?= (int) $r['absent'] ?></td><td class="num"><?= (int) $r['excused'] ?></td>
                            <td><?= $r['total'] ? meter_cell($r['pct']) : '<span class="text-muted-2 small">No sessions</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
        script('
        const C = window.EDXCharts;
        C.make("dailyChart", () => ({
            type: "line",
            data: { labels: ' . json_encode(array_map(fn($d) => date('d M', strtotime($d['att_date'])), $daily)) . ', datasets: [{ label: "Attendance", data: ' . json_encode(array_map(fn($d) => pct($d['attended'], $d['total']), $daily)) . ',
                borderColor: C.css("--series-1"), backgroundColor: C.alpha(C.css("--series-1"), .08), fill: true, pointRadius: 3, pointBackgroundColor: C.css("--series-1") }] },
            options: { scales: C.axes({ y: { min: 0, max: 100, ticks: { callback: v => v + "%", stepSize: 25, padding: 8 } } }),
                plugins: { tooltip: { callbacks: { label: c => " Attendance " + c.parsed.y + "%" } } } }
        }));');
    endif;
    require __DIR__ . '/includes/footer.php';
    exit;
}

// ================================================================== STUDENT / PARENT VIEW
$s = viewer_student();
if (!$s) deny('No student record is linked to this account.');
$sid = (int) $s['id'];
$overall = attendance_overall($sid);
$bySubject = attendance_by_subject($sid, (int) $s['course_id'], (int) $s['semester']);
$recent = [];
foreach (rows('SELECT subject_id, att_date, status FROM attendance WHERE student_id = ? AND att_date >= CURDATE() - INTERVAL 30 DAY ORDER BY att_date', [$sid]) as $r) {
    $recent[$r['subject_id']][] = $r;
}

$where = ['a.student_id = ?'];
$params = [$sid];
if ($sub = get_int('subject')) { $where[] = 'a.subject_id = ?'; $params[] = $sub; }
if (isset($STATUSES[get('status')])) { $where[] = 'a.status = ?'; $params[] = get('status'); }
if (preg_match('/^\d{4}-\d{2}$/', get('month'))) { $where[] = "DATE_FORMAT(a.att_date, '%Y-%m') = ?"; $params[] = get('month'); }
$from = 'FROM attendance a JOIN subjects sb ON sb.id = a.subject_id WHERE ' . implode(' AND ', $where);
$total = (int) val("SELECT COUNT(*) $from", $params);
$p = paginate($total, 15);
$records = rows("SELECT a.*, sb.name, sb.code $from ORDER BY a.att_date DESC, sb.code LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
$who = is_role('parent') ? $s['name'] . '’s' : 'Your';

require __DIR__ . '/includes/header.php';
echo page_head('Attendance', "$who attendance for {$s['course_code']} semester {$s['semester']}. At least " . MIN_ATTENDANCE . '% is required in every subject.', '', ['Attendance' => null]);
?>
<div class="row grid-gap mb-4">
    <div class="col-xl-3 col-md-4">
        <div class="panel h-100 d-flex flex-column align-items-center justify-content-center text-center p-4">
            <div class="ring" style="--v:<?= $overall['pct'] ?>;--size:150px;--c:<?= $overall['pct'] >= MIN_ATTENDANCE ? 'var(--success)' : 'var(--danger)' ?>"><div><strong style="font-size:2rem"><?= $overall['pct'] ?>%</strong><small>overall</small></div></div>
            <p class="mt-3 mb-0 small text-muted-2"><?= (int) $overall['attended'] ?> of <?= (int) $overall['total'] ?> classes attended. <?= (int) $overall['absent'] ?> absences.</p>
        </div>
    </div>
    <div class="col-xl-9 col-md-8">
        <div class="row grid-gap">
            <?php foreach ($bySubject as $r): $ok = !$r['total'] || $r['pct'] >= MIN_ATTENDANCE; ?>
                <div class="col-xl-6">
                    <div class="panel subject-card">
                        <div class="sc-head">
                            <div class="mw-0"><h4 class="truncate"><?= e($r['name']) ?></h4><div class="small-2 text-muted-2"><?= e($r['code']) ?>, <?= e($r['faculty_name'] ?? 'Unassigned') ?></div></div>
                            <div class="text-end"><div class="sc-pct <?= $ok ? '' : 'text-danger-2' ?>"><?= $r['pct'] ?>%</div><?= $ok ? '' : badge('fail', 'Below ' . MIN_ATTENDANCE . '%') ?></div>
                        </div>
                        <?= progress_bar($r['pct']) ?>
                        <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
                            <span class="small-2 text-muted-2"><?= (int) $r['attended'] ?>/<?= (int) $r['total'] ?> attended, <?= (int) $r['absent'] ?> absent, <?= (int) $r['late'] ?> late</span>
                            <div class="day-dots" title="Last 30 days">
                                <?php foreach (array_slice($recent[$r['id']] ?? [], -18) as $d): ?><span class="day-dot <?= e($d['status']) ?>" title="<?= e(fdate($d['att_date'], 'd M') . ': ' . $STATUSES[$d['status']]) ?>"></span><?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><h3 class="panel-title">Attendance records</h3>
        <div class="legend"><span><i style="background:var(--success)"></i>Present</span><span><i style="background:var(--danger)"></i>Absent</span><span><i style="background:#d48b12"></i>Late</span><span><i style="background:var(--info)"></i>Excused</span></div>
    </div>
    <form class="filters auto-submit" method="get">
        <select class="form-select" name="subject" aria-label="Subject"><option value="">All subjects</option><?= opts($bySubject, get('subject')) ?></select>
        <select class="form-select" name="status" aria-label="Status"><option value="">Any status</option><?= opts_map($STATUSES, get('status')) ?></select>
        <input class="form-control" type="month" name="month" value="<?= e(get('month')) ?>" aria-label="Month">
        <?php if (get('subject') || get('status') || get('month')): ?><a class="filter-reset" href="<?= e(url('attendance.php')) ?>"><i class="bi bi-x-circle"></i>Clear filters</a><?php endif; ?>
    </form>
    <?php if (!$records): ?><?= empty_state('calendar-x', 'No records match', 'Try another subject, status or month.') ?><?php else: ?>
    <div class="table-wrap"><table class="data-table">
        <thead><tr><th>Date</th><th>Day</th><th>Subject</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($records as $r): ?>
            <tr><td class="text-nowrap fw-500 text-2"><?= e(fdate($r['att_date'])) ?></td><td><?= e(date('l', strtotime($r['att_date']))) ?></td>
                <td><?= e($r['name']) ?> <span class="code ms-1"><?= e($r['code']) ?></span></td><td><?= badge($r['status']) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?= pager($p) ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
