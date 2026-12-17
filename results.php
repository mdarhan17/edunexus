<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'faculty', 'student', 'parent');
$staff = is_role('admin', 'faculty');
$fac = my_faculty();

/** Exams the current staff member can work with. */
function staff_exams(): array
{
    $sql = 'SELECT e.*, c.code AS course_code FROM exams e JOIN courses c ON c.id = e.course_id';
    if (is_role('faculty')) {
        return rows($sql . ' WHERE EXISTS (SELECT 1 FROM subjects sb WHERE sb.course_id = e.course_id AND sb.semester = e.semester AND sb.faculty_id = ?)
                     ORDER BY e.start_date DESC', [my_faculty()['id'] ?? 0]);
    }
    return rows($sql . ' ORDER BY e.start_date DESC, c.code');
}

// ------------------------------------------------------------------ save marks
if (is_post()) {
    verify_csrf();
    if (!$staff) deny();
    try {
        $exam = row('SELECT * FROM exams WHERE id = ?', [post_int('exam_id')]);
        $subject = row('SELECT * FROM subjects WHERE id = ?', [post_int('subject_id')]);
        need($exam && $subject, 'Choose an exam and subject.');
        need((int) $subject['course_id'] === (int) $exam['course_id'] && (int) $subject['semester'] === (int) $exam['semester'], 'That subject is not part of this exam.');
        need(is_role('admin') || (int) $subject['faculty_id'] === (int) ($fac['id'] ?? 0), 'You can only enter marks for your own subjects.');
        need(is_role('admin') || !$exam['is_published'], 'Results are published. Ask the administrator to unpublish before changing marks.');
        need($exam['start_date'] <= date('Y-m-d'), 'Marks can be entered once the exam has started.');
        $valid = array_map('intval', array_column(rows('SELECT id FROM students WHERE course_id = ? AND semester = ?', [$exam['course_id'], $exam['semester']]), 'id'));
        $marks = is_array($_POST['marks'] ?? null) ? $_POST['marks'] : [];
        $remarks = is_array($_POST['remarks'] ?? null) ? $_POST['remarks'] : [];
        $max = (float) $exam['max_marks'];

        db()->beginTransaction();
        $up = db()->prepare('INSERT INTO results (exam_id, subject_id, student_id, marks, grade, remarks, entered_by) VALUES (?, ?, ?, ?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE marks = VALUES(marks), grade = VALUES(grade), remarks = VALUES(remarks), entered_by = VALUES(entered_by)');
        $del = db()->prepare('DELETE FROM results WHERE exam_id = ? AND subject_id = ? AND student_id = ?');
        $saved = $cleared = 0;
        foreach ($marks as $sid => $m) {
            $sid = (int) $sid;
            if (!in_array($sid, $valid, true)) continue;
            $m = trim((string) $m);
            if ($m === '') { $del->execute([$exam['id'], $subject['id'], $sid]); $cleared += $del->rowCount(); continue; }
            need(is_numeric($m) && (float) $m >= 0 && (float) $m <= $max, "Marks must be between 0 and $max.");
            $val = round((float) $m * 2) / 2;
            $up->execute([$exam['id'], $subject['id'], $sid, $val, grade_for($val / $max * 100), mb_substr(trim((string) ($remarks[$sid] ?? '')), 0, 255) ?: null, uid()]);
            $saved++;
        }
        db()->commit();
        log_activity('results.save', "Saved {$exam['name']} marks for {$subject['name']}");
        flash('success', "Saved $saved marks for {$subject['code']}" . ($cleared ? ", cleared $cleared" : '') . '.');
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error', friendly_error($e));
    }
    redirect('results.php?exam_id=' . post_int('exam_id') . '&subject_id=' . post_int('subject_id'));
}

$pageTitle = 'Results';
$activeNav = 'results';
$useCharts = true;

// ================================================================== STAFF
if ($staff) {
    $exams = staff_exams();
    $examId = get_int('exam_id');
    if (!$examId) {
        foreach ($exams as $x) if ($x['status'] === 'completed' && !$x['is_published']) { $examId = (int) $x['id']; break; }
        if (!$examId && $exams) $examId = (int) $exams[0]['id'];
    }
    $exam = null;
    foreach ($exams as $x) if ((int) $x['id'] === $examId) $exam = $x;
    $view = get('view') === 'summary' ? 'summary' : 'entry';

    require __DIR__ . '/includes/header.php';
    if (!$exam) {
        echo page_head('Results & marks', 'Enter marks and review result sheets.', '', ['Results' => null]);
        echo '<div class="panel">' . empty_state('clipboard-check', 'No examinations yet', 'Exams for your classes appear here once they are scheduled.') . '</div>';
        require __DIR__ . '/includes/footer.php';
        exit;
    }

    $subjects = rows('SELECT sb.*, u.name AS faculty_name FROM subjects sb LEFT JOIN faculty f ON f.id = sb.faculty_id LEFT JOIN users u ON u.id = f.user_id
                      WHERE sb.course_id = ? AND sb.semester = ?' . (is_role('faculty') ? ' AND sb.faculty_id = ' . (int) $fac['id'] : '') . ' ORDER BY sb.code',
        [$exam['course_id'], $exam['semester']]);
    $students = rows("SELECT s.id, s.roll_no, u.name, u.avatar FROM students s JOIN users u ON u.id = s.user_id
                      WHERE s.course_id = ? AND s.semester = ? AND s.status = 'active' ORDER BY s.roll_no", [$exam['course_id'], $exam['semester']]);
    $examGroups = [];
    foreach ($exams as $x) $examGroups[$x['course_code'] . ' semester ' . $x['semester']][] = $x;
    $examSelect = '<select class="form-select" name="exam_id" aria-label="Exam" style="min-width:300px">';
    foreach ($examGroups as $g => $list) {
        $examSelect .= '<optgroup label="' . e($g) . '">';
        foreach ($list as $x) $examSelect .= '<option value="' . (int) $x['id'] . '"' . ((int) $x['id'] === $examId ? ' selected' : '') . '>' . e($x['name'] . ($x['is_published'] ? ' (published)' : '')) . '</option>';
        $examSelect .= '</optgroup>';
    }
    $examSelect .= '</select>';

    echo page_head('Results & marks', $exam['course_code'] . ' semester ' . $exam['semester'] . ', ' . $exam['name'] . '. Maximum ' . $exam['max_marks'] . ', pass mark ' . $exam['pass_marks'] . ' per subject.',
        tabs(['entry' => ['Marks entry', 'pencil-square'], 'summary' => ['Result sheet', 'table']], $view, 'view'), ['Examinations' => 'exams.php', 'Results' => null]);

    if ($view === 'entry'):
        $subjectId = get_int('subject_id');
        if (!$subjectId) { // default to the first subject that still needs marks
            foreach ($subjects as $sb) {
                if ((int) val('SELECT COUNT(*) FROM results WHERE exam_id = ? AND subject_id = ?', [$examId, $sb['id']]) < count($students)) { $subjectId = (int) $sb['id']; break; }
            }
            $subjectId = $subjectId ?: (int) ($subjects[0]['id'] ?? 0);
        }
        $subject = null;
        foreach ($subjects as $sb) if ((int) $sb['id'] === $subjectId) $subject = $sb;
        if (!$subject && $subjects) { $subject = $subjects[0]; $subjectId = (int) $subject['id']; }
        $existing = [];
        if ($subject) foreach (rows('SELECT * FROM results WHERE exam_id = ? AND subject_id = ?', [$examId, $subjectId]) as $r) $existing[(int) $r['student_id']] = $r;
        $locked = $exam['is_published'] && !is_role('admin');
        $notStarted = $exam['start_date'] > date('Y-m-d');
        $entered = array_filter($existing);
        $avg = $entered ? array_sum(array_column($entered, 'marks')) / count($entered) : 0;
        $fails = count(array_filter($entered, fn($r) => $r['marks'] < $exam['pass_marks']));
        ?>
        <div class="panel">
            <form class="filters auto-submit" method="get">
                <?= $examSelect ?>
                <select class="form-select" name="subject_id" aria-label="Subject" style="min-width:240px"><?php foreach ($subjects as $sb): ?><option value="<?= (int) $sb['id'] ?>"<?= (int) $sb['id'] === $subjectId ? ' selected' : '' ?>><?= e($sb['code'] . ' ' . $sb['name']) ?></option><?php endforeach; ?></select>
                <span class="spacer"></span>
                <span class="small text-muted-2"><?= count($entered) ?>/<?= count($students) ?> entered<?= $entered ? ', average ' . round($avg, 1) . ', ' . $fails . ' below pass' : '' ?></span>
            </form>
            <?php if (!$subject): ?>
                <?= empty_state('book', 'No subjects', 'No subjects for this class are assigned to you.') ?>
            <?php elseif ($notStarted): ?>
                <?= empty_state('hourglass', 'Exam has not started', 'Marks can be entered from ' . fdate($exam['start_date']) . '.') ?>
            <?php elseif (!$students): ?>
                <?= empty_state('people', 'No active students in this class') ?>
            <?php else: ?>
                <?php if ($locked): ?><div class="callout info m-3"><i class="bi bi-lock"></i><div>Results for this exam are published, so marks are read-only. Ask the administrator to unpublish them to make corrections.</div></div><?php endif; ?>
                <form method="post">
                    <?= csrf_field() ?><input type="hidden" name="exam_id" value="<?= (int) $examId ?>"><input type="hidden" name="subject_id" value="<?= (int) $subjectId ?>">
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead><tr><th>Student</th><th class="text-end" style="width:150px">Marks (of <?= (int) $exam['max_marks'] ?>)</th><th style="width:90px">Grade</th><th>Remarks</th></tr></thead>
                            <tbody>
                            <?php foreach ($students as $s): $r = $existing[(int) $s['id']] ?? null; ?>
                                <tr>
                                    <td><div class="cell-user"><?= avatar($s['name'], $s['avatar'], 'sm') ?><div class="cu-text"><strong><?= e($s['name']) ?></strong><small><?= e($s['roll_no']) ?></small></div></div></td>
                                    <td class="text-end"><input class="form-control form-control-sm marks-input ms-auto" type="number" step="0.5" min="0" max="<?= (int) $exam['max_marks'] ?>" name="marks[<?= (int) $s['id'] ?>]" value="<?= $r ? e(rtrim(rtrim((string) $r['marks'], '0'), '.')) : '' ?>" <?= $locked ? 'disabled' : '' ?> aria-label="Marks for <?= e($s['name']) ?>" data-max="<?= (int) $exam['max_marks'] ?>" data-pass="<?= (int) $exam['pass_marks'] ?>"></td>
                                    <td class="grade-cell"><?= grade_pill($r['grade'] ?? null) ?></td>
                                    <td><input class="form-control form-control-sm" name="remarks[<?= (int) $s['id'] ?>]" value="<?= e($r['remarks'] ?? '') ?>" maxlength="255" placeholder="Optional" <?= $locked ? 'disabled' : '' ?>></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (!$locked): ?>
                        <div class="panel-foot d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <span class="small text-muted-2">Grades are calculated automatically. Leave a box empty to clear that mark.</span>
                            <button class="btn btn-primary" type="submit"><i class="bi bi-check2-circle"></i>Save marks</button>
                        </div>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
        script('
        const gradeFor = p => p >= 90 ? "O" : p >= 80 ? "A+" : p >= 70 ? "A" : p >= 60 ? "B+" : p >= 50 ? "B" : p >= 40 ? "C" : "F";
        document.querySelectorAll(".marks-input").forEach(inp => inp.addEventListener("input", () => {
            const cell = inp.closest("tr").querySelector(".grade-cell"), v = parseFloat(inp.value), max = +inp.dataset.max;
            inp.classList.toggle("is-invalid", !isNaN(v) && (v < 0 || v > max));
            if (isNaN(v)) { cell.innerHTML = "<span class=\"text-muted-2\">—</span>"; return; }
            const g = gradeFor(v / max * 100);
            cell.innerHTML = "<span class=\"grade grade-" + g.replace("+", "plus") + "\">" + g + "</span>";
        }));');
    else: /* summary sheet */
        $allSubjects = rows('SELECT * FROM subjects WHERE course_id = ? AND semester = ? ORDER BY code', [$exam['course_id'], $exam['semester']]);
        $res = [];
        foreach (rows('SELECT * FROM results WHERE exam_id = ?', [$examId]) as $r) $res[(int) $r['student_id']][(int) $r['subject_id']] = $r;
        $sheet = [];
        foreach ($students as $s) {
            $row = ['s' => $s, 'marks' => [], 'total' => 0, 'count' => 0, 'fail' => false];
            foreach ($allSubjects as $sb) {
                $r = $res[(int) $s['id']][(int) $sb['id']] ?? null;
                $row['marks'][$sb['id']] = $r;
                if ($r) { $row['total'] += (float) $r['marks']; $row['count']++; if ($r['marks'] < $exam['pass_marks']) $row['fail'] = true; }
            }
            $row['complete'] = $row['count'] === count($allSubjects);
            $row['pct'] = pct($row['total'], $exam['max_marks'] * max(1, count($allSubjects)));
            $sheet[] = $row;
        }
        $ranked = array_filter($sheet, fn($r) => $r['complete']);
        usort($ranked, fn($a, $b) => $b['total'] <=> $a['total']);
        $rank = [];
        $prev = null; $pos = 0;
        foreach ($ranked as $i => $r) { if ($r['total'] !== $prev) $pos = $i + 1; $rank[$r['s']['id']] = $pos; $prev = $r['total']; }
        $passCount = count(array_filter($ranked, fn($r) => !$r['fail']));
        $dist = array_fill_keys(['O', 'A+', 'A', 'B+', 'B', 'C', 'F'], 0);
        foreach ($ranked as $r) $dist[$r['fail'] ? 'F' : grade_for($r['pct'])]++;

        if (get('export') === 'csv') {
            $head = array_merge(['Rank', 'Roll no', 'Student'], array_column($allSubjects, 'code'), ['Total', 'Percent', 'Grade', 'Result']);
            $out = [];
            foreach ($sheet as $r) {
                $line = [$rank[$r['s']['id']] ?? '', $r['s']['roll_no'], $r['s']['name']];
                foreach ($allSubjects as $sb) $line[] = $r['marks'][$sb['id']]['marks'] ?? '';
                $out[] = array_merge($line, [$r['total'], $r['pct'], $r['complete'] ? ($r['fail'] ? 'F' : grade_for($r['pct'])) : '', $r['complete'] ? ($r['fail'] ? 'Fail' : 'Pass') : 'Incomplete']);
            }
            csv_out('results-' . preg_replace('/\W+/', '-', $exam['name']) . "-{$exam['course_code']}-sem{$exam['semester']}.csv", $head, $out);
        }
        ?>
        <div class="panel mb-4">
            <form class="filters auto-submit" method="get">
                <input type="hidden" name="view" value="summary">
                <?= $examSelect ?>
                <span class="spacer"></span>
                <a class="btn btn-outline" href="<?= e(qs(['export' => 'csv'])) ?>"><i class="bi bi-download"></i>Export CSV</a>
                <button class="btn btn-outline" type="button" data-print><i class="bi bi-printer"></i>Print</button>
                <?php if (is_role('admin')): ?>
                    <button class="btn <?= $exam['is_published'] ? 'btn-outline' : 'btn-primary' ?>" type="submit" form="pubForm"><i class="bi bi-<?= $exam['is_published'] ? 'eye-slash' : 'send-check' ?>"></i><?= $exam['is_published'] ? 'Unpublish' : 'Publish results' ?></button>
                <?php endif; ?>
            </form>
            <div class="row g-0">
                <div class="col-lg-8">
                    <div class="kpis kpis-3" style="border:0;border-radius:0;box-shadow:none">
                        <div class="kpi"><div class="kpi-label"><i class="bi bi-people"></i>Results complete</div><div class="kpi-value"><?= count($ranked) ?><small>/<?= count($students) ?></small></div><div class="kpi-foot">All subjects entered</div></div>
                        <div class="kpi"><div class="kpi-label"><i class="bi bi-patch-check"></i>Pass rate</div><div class="kpi-value"><?= pct($passCount, count($ranked), 0) ?><small>%</small></div><div class="kpi-foot"><?= $passCount ?> passed in every subject</div></div>
                        <div class="kpi"><div class="kpi-label"><i class="bi bi-graph-up"></i>Class average</div><div class="kpi-value"><?= $ranked ? round(array_sum(array_column($ranked, 'pct')) / count($ranked), 1) : 0 ?><small>%</small></div><div class="kpi-foot"><?= $exam['is_published'] ? 'Published' : 'Not yet published' ?></div></div>
                    </div>
                </div>
                <div class="col-lg-4" style="border-left:1px solid var(--border)">
                    <div class="p-3"><div class="small fw-600 text-2 mb-1">Grade distribution</div><div class="chart-box" style="height:120px"><canvas id="gradeChart" role="img" aria-label="Grade distribution"></canvas></div></div>
                </div>
            </div>
        </div>
        <?php if (is_role('admin')): ?><form method="post" action="<?= e(url('exams.php')) ?>" id="pubForm"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $exam['is_published'] ? 'unpublish' : 'publish' ?>"><input type="hidden" name="id" value="<?= (int) $examId ?>"></form><?php endif; ?>
        <div class="panel">
            <div class="table-wrap">
                <table class="data-table">
                    <thead><tr><th class="text-end">Rank</th><th>Student</th><?php foreach ($allSubjects as $sb): ?><th class="text-end" title="<?= e($sb['name']) ?>"><?= e($sb['code']) ?></th><?php endforeach; ?><th class="text-end">Total</th><th class="text-end">%</th><th>Grade</th><th>Result</th></tr></thead>
                    <tbody>
                    <?php foreach ($sheet as $r): ?>
                        <tr>
                            <td class="num fw-600"><?= $rank[$r['s']['id']] ?? '—' ?></td>
                            <td><a class="cell-user" href="<?= e(url('student_view.php?id=' . $r['s']['id'])) ?>"><span class="cu-text"><strong><?= e($r['s']['name']) ?></strong><small><?= e($r['s']['roll_no']) ?></small></span></a></td>
                            <?php foreach ($allSubjects as $sb): $m = $r['marks'][$sb['id']]; ?>
                                <td class="num <?= $m && $m['marks'] < $exam['pass_marks'] ? 'text-danger-2 fw-600' : '' ?>"><?= $m ? e(rtrim(rtrim((string) $m['marks'], '0'), '.')) : '<span class="text-muted-2">—</span>' ?></td>
                            <?php endforeach; ?>
                            <td class="num fw-600 text-2"><?= rtrim(rtrim(number_format($r['total'], 1), '0'), '.') ?></td>
                            <td class="num"><?= $r['complete'] ? $r['pct'] : '—' ?></td>
                            <td><?= $r['complete'] ? grade_pill($r['fail'] ? 'F' : grade_for($r['pct'])) : '' ?></td>
                            <td><?= $r['complete'] ? badge($r['fail'] ? 'fail' : 'pass') : badge('pending', 'Incomplete') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
        script('
        const C = window.EDXCharts;
        C.make("gradeChart", () => ({
            type: "bar",
            data: { labels: ' . json_encode(array_keys($dist)) . ', datasets: [{ label: "Students", data: ' . json_encode(array_values($dist)) . ', backgroundColor: C.css("--series-1"), maxBarThickness: 22 }] },
            options: { scales: C.axes({ y: { display: false }, x: { grid: { display: false }, border: { display: false } } }), plugins: { tooltip: { callbacks: { title: i => "Grade " + i[0].label, label: c => " " + c.parsed.y + " students" } } } }
        }));');
    endif;
    require __DIR__ . '/includes/footer.php';
    exit;
}

// ================================================================== STUDENT / PARENT: report card
$s = viewer_student();
if (!$s) deny('No student record is linked to this account.');
$summaries = student_exam_summaries((int) $s['id']);
$examId = get_int('exam_id', $summaries ? (int) end($summaries)['id'] : 0);
$exam = null;
foreach ($summaries as $x) if ((int) $x['id'] === $examId) $exam = $x;

require __DIR__ . '/includes/header.php';
echo page_head('Report card', is_role('parent') ? "Published results for {$s['name']}." : 'Your published examination results.',
    $exam ? '<button class="btn btn-outline" data-print><i class="bi bi-printer"></i>Print report card</button>' : '', ['Report card' => null]);

if (!$exam): ?>
    <div class="panel"><?= empty_state('award', 'No results published yet', 'Results appear here as soon as the examination cell publishes them.') ?></div>
<?php else:
    $lines = rows('SELECT r.*, sb.name, sb.code, sb.credits FROM results r JOIN subjects sb ON sb.id = r.subject_id WHERE r.exam_id = ? AND r.student_id = ? ORDER BY sb.code', [$examId, $s['id']]);
    $totals = rows('SELECT student_id, SUM(marks) AS t FROM results WHERE exam_id = ? GROUP BY student_id ORDER BY t DESC', [$examId]);
    $rank = 0;
    foreach ($totals as $i => $t) if ((int) $t['student_id'] === (int) $s['id']) { $rank = $i + 1; break; }
    $highest = rows('SELECT subject_id, MAX(marks) AS m FROM results WHERE exam_id = ? GROUP BY subject_id', [$examId]);
    $high = array_column($highest, 'm', 'subject_id');
    ?>
    <div class="seg mb-3 no-print">
        <?php foreach (array_reverse($summaries) as $x): ?>
            <a class="seg-item<?= (int) $x['id'] === $examId ? ' active' : '' ?>" href="<?= e(qs(['exam_id' => $x['id']])) ?>"><?= e($x['name']) ?></a>
        <?php endforeach; ?>
    </div>
    <div class="row grid-gap">
        <div class="col-xl-8">
            <div class="doc">
                <div class="doc-head">
                    <div class="doc-brand"><img src="<?= e(asset('img/logo.svg')) ?>" alt=""><div><h2><?= e(INSTITUTION_NAME) ?></h2><p><?= e(INSTITUTION_ADDRESS) ?></p></div></div>
                    <div class="doc-title"><h3>Statement of marks</h3><p><?= e($exam['name']) ?></p><p><?= e(fdate($exam['start_date'], 'F Y')) ?></p></div>
                </div>
                <dl class="facts mb-4" style="grid-template-columns:repeat(3,minmax(0,1fr))">
                    <div><dt>Student</dt><dd><?= e($s['name']) ?></dd></div>
                    <div><dt>Roll number</dt><dd><?= e($s['roll_no']) ?></dd></div>
                    <div><dt>Class</dt><dd><?= e($s['course_code']) ?>, semester <?= (int) $s['semester'] ?></dd></div>
                </dl>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Code</th><th>Subject</th><th class="text-end">Marks</th><th class="text-end">Class highest</th><th>Grade</th><th>Result</th></tr></thead>
                        <tbody>
                        <?php foreach ($lines as $l): ?>
                            <tr><td><span class="code"><?= e($l['code']) ?></span></td><td class="fw-500 text-2"><?= e($l['name']) ?><?= $l['remarks'] ? '<div class="small-2 text-muted-2">' . e($l['remarks']) . '</div>' : '' ?></td>
                                <td class="num fw-600"><?= e(rtrim(rtrim((string) $l['marks'], '0'), '.')) ?> / <?= (int) $exam['max_marks'] ?></td>
                                <td class="num text-muted-2"><?= e(rtrim(rtrim((string) ($high[$l['subject_id']] ?? ''), '0'), '.')) ?></td>
                                <td><?= grade_pill($l['grade']) ?></td><td><?= badge($l['marks'] >= $exam['pass_marks'] ? 'pass' : 'fail') ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="doc-total">
                    <div><div class="small text-muted-2">Total</div><strong><?= rtrim(rtrim(number_format((float) $exam['total'], 1), '0'), '.') ?> / <?= (int) $exam['out_of'] ?></strong></div>
                    <div><div class="small text-muted-2">Percentage</div><strong><?= $exam['pct'] ?>%</strong></div>
                    <div><div class="small text-muted-2">Overall grade</div><strong><?= e($exam['passed'] ? grade_for($exam['pct']) : 'F') ?></strong></div>
                    <div><div class="small text-muted-2">Class rank</div><strong><?= $rank ?> <span class="small text-muted-2 fw-500">of <?= count($totals) ?></span></strong></div>
                    <div><?= badge($exam['passed'] ? 'pass' : 'fail', $exam['passed'] ? 'Passed' : 'Failed in ' . $exam['fails'] . ' subject' . ($exam['fails'] > 1 ? 's' : '')) ?></div>
                </div>
                <div class="doc-sign"><span>Class mentor</span><span>Controller of examinations</span></div>
            </div>
        </div>
        <div class="col-xl-4 no-print">
            <div class="panel">
                <div class="panel-head flat"><div><h3 class="panel-title">Progress across exams</h3><p class="panel-sub">Percentage scored vs class average</p></div></div>
                <div class="panel-body pt-2">
                    <div class="legend mb-2"><span><i style="background:var(--series-1)"></i><?= is_role('parent') ? e(first_name($s['name'])) : 'You' ?></span><span><i style="background:var(--series-2)"></i>Class average</span></div>
                    <div class="chart-box"><canvas id="trend" role="img" aria-label="Progress across exams"></canvas></div>
                </div>
            </div>
            <div class="panel">
                <div class="panel-head"><h3 class="panel-title">Grading scale</h3></div>
                <table class="data-table compact"><tbody>
                    <?php foreach (['O' => '90% and above', 'A+' => '80% to 89%', 'A' => '70% to 79%', 'B+' => '60% to 69%', 'B' => '50% to 59%', 'C' => '40% to 49%', 'F' => 'Below the pass mark'] as $g => $r): ?>
                        <tr><td><?= grade_pill($g) ?></td><td class="text-end text-muted-2"><?= e($r) ?></td></tr>
                    <?php endforeach; ?>
                </tbody></table>
            </div>
        </div>
    </div>
    <?php
    script('
    const C = window.EDXCharts;
    C.make("trend", () => ({
        type: "line",
        data: { labels: ' . json_encode(array_column($summaries, 'name')) . ', datasets: [
            { label: "Score", data: ' . json_encode(array_column($summaries, 'pct')) . ', borderColor: C.css("--series-1"), backgroundColor: C.css("--series-1"), pointRadius: 5, pointBorderColor: C.css("--surface"), pointBorderWidth: 2 },
            { label: "Class average", data: ' . json_encode(array_column($summaries, 'class_pct')) . ', borderColor: C.css("--series-2"), backgroundColor: C.css("--series-2"), pointRadius: 5, pointBorderColor: C.css("--surface"), pointBorderWidth: 2 }] },
        options: { scales: C.axes({ y: { min: 0, max: 100, ticks: { callback: v => v + "%", stepSize: 25, padding: 8 } }, x: { ticks: { callback: function (v) { const l = this.getLabelForValue(v); return l.length > 14 ? l.slice(0, 13) + "…" : l; } } } }),
            plugins: { tooltip: { callbacks: { label: c => " " + c.dataset.label + " " + c.parsed.y + "%" } } } }
    }));');
endif;
require __DIR__ . '/includes/footer.php';
