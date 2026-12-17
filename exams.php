<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'faculty', 'student', 'parent');
$canEdit = is_role('admin');
$TYPES = ['internal' => 'Internal assessment', 'midterm' => 'Mid-semester', 'final' => 'End semester', 'practical' => 'Practical'];
$STATUS = ['scheduled' => 'Scheduled', 'ongoing' => 'Ongoing', 'completed' => 'Completed'];

if (is_post()) {
    verify_csrf();
    if (!$canEdit) deny();
    try {
        $action = post('action');
        if ($action === 'save') {
            $id = post_int('id');
            $course = row('SELECT * FROM courses WHERE id = ?', [post_int('course_id')]);
            $sem = post_int('semester');
            $max = post_int('max_marks');
            $pass = post_int('pass_marks');
            need(post('name') !== '', 'Enter the exam name.');
            need((bool) $course, 'Choose a course.');
            need($sem >= 1 && $sem <= (int) $course['total_semesters'], "Semester must be between 1 and {$course['total_semesters']}.");
            need(valid_date(post('start_date')) && valid_date(post('end_date')), 'Enter start and end dates.');
            need(post('end_date') >= post('start_date'), 'The end date cannot be before the start date.');
            need($max >= 1 && $max <= 1000, 'Maximum marks must be between 1 and 1000.');
            need($pass >= 0 && $pass <= $max, 'Pass marks must be between 0 and the maximum.');
            $type = one_of(post('exam_type'), array_keys($TYPES), 'exam type');
            $status = one_of(post('status'), array_keys($STATUS), 'status');
            if ($id) {
                $highest = (float) val('SELECT COALESCE(MAX(marks), 0) FROM results WHERE exam_id = ?', [$id]);
                need($max >= $highest, "Marks up to $highest are already entered, so the maximum cannot be lower.");
                q('UPDATE exams SET name = ?, course_id = ?, semester = ?, exam_type = ?, start_date = ?, end_date = ?, max_marks = ?, pass_marks = ?, status = ? WHERE id = ?',
                    [post('name'), $course['id'], $sem, $type, post('start_date'), post('end_date'), $max, $pass, $status, $id]);
                q("UPDATE results r JOIN exams e ON e.id = r.exam_id SET r.grade = CASE
                     WHEN r.marks / e.max_marks >= .9 THEN 'O' WHEN r.marks / e.max_marks >= .8 THEN 'A+' WHEN r.marks / e.max_marks >= .7 THEN 'A'
                     WHEN r.marks / e.max_marks >= .6 THEN 'B+' WHEN r.marks / e.max_marks >= .5 THEN 'B' WHEN r.marks / e.max_marks >= .4 THEN 'C' ELSE 'F' END
                   WHERE r.exam_id = ?", [$id]);
                flash('success', 'Exam updated.');
            } else {
                q('INSERT INTO exams (name, course_id, semester, exam_type, start_date, end_date, max_marks, pass_marks, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [post('name'), $course['id'], $sem, $type, post('start_date'), post('end_date'), $max, $pass, $status]);
                $users = array_column(rows("SELECT user_id FROM students WHERE course_id = ? AND semester = ? AND status = 'active'", [$course['id'], $sem]), 'user_id');
                notify($users, 'Exam scheduled', post('name') . ' starts on ' . fdate(post('start_date')) . '.', 'exams.php', 'clipboard-check');
                flash('success', post('name') . " scheduled for {$course['code']} semester $sem.");
            }
            log_activity('exam.save', 'Saved exam ' . post('name'));
        } elseif ($action === 'publish' || $action === 'unpublish') {
            $exam = row('SELECT e.*, c.code FROM exams e JOIN courses c ON c.id = e.course_id WHERE e.id = ?', [post_int('id')]);
            need((bool) $exam, 'That exam no longer exists.');
            if ($action === 'publish') {
                need((bool) val('SELECT 1 FROM results WHERE exam_id = ? LIMIT 1', [$exam['id']]), 'Enter marks before publishing results.');
                q("UPDATE exams SET is_published = 1, status = 'completed' WHERE id = ?", [$exam['id']]);
                $st = rows('SELECT user_id, parent_id FROM students WHERE course_id = ? AND semester = ?', [$exam['course_id'], $exam['semester']]);
                notify(array_column($st, 'user_id'), 'Results published', "{$exam['name']} results are now available.", 'results.php?exam_id=' . $exam['id'], 'award');
                notify(array_filter(array_column($st, 'parent_id')), 'Results published', "{$exam['name']} results for {$exam['code']} semester {$exam['semester']} are available.", 'results.php?exam_id=' . $exam['id'], 'award');
                flash('success', "{$exam['name']} results published. Students and parents have been notified.");
            } else {
                q('UPDATE exams SET is_published = 0 WHERE id = ?', [$exam['id']]);
                flash('success', "{$exam['name']} results are hidden from students and parents again.");
            }
            log_activity('exam.' . $action, $exam['name'] . " ({$exam['code']} sem {$exam['semester']})");
        } elseif ($action === 'delete') {
            $exam = row('SELECT * FROM exams WHERE id = ?', [post_int('id')]);
            need((bool) $exam, 'That exam no longer exists.');
            q('DELETE FROM exams WHERE id = ?', [$exam['id']]);
            log_activity('exam.delete', 'Deleted exam ' . $exam['name']);
            flash('success', "{$exam['name']} and its marks were deleted.");
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    back('exams.php');
}

$where = ['1=1'];
$params = [];
$learner = is_role('student', 'parent') ? viewer_student() : null;
if (is_role('student', 'parent')) {
    if (!$learner) deny('No student record is linked to this account.');
    $where[] = 'e.course_id = ? AND e.semester = ?';
    array_push($params, $learner['course_id'], $learner['semester']);
} elseif (is_role('faculty')) {
    $where[] = 'EXISTS (SELECT 1 FROM subjects sb WHERE sb.course_id = e.course_id AND sb.semester = e.semester AND sb.faculty_id = ?)';
    $params[] = my_faculty()['id'] ?? 0;
}
if ($c = get_int('course')) { $where[] = 'e.course_id = ?'; $params[] = $c; }
if (isset($STATUS[get('status')])) { $where[] = 'e.status = ?'; $params[] = get('status'); }
if (isset($TYPES[get('type')])) { $where[] = 'e.exam_type = ?'; $params[] = get('type'); }
if ($q = get('q')) { $where[] = 'e.name LIKE ?'; $params[] = "%$q%"; }
$from = 'FROM exams e JOIN courses c ON c.id = e.course_id WHERE ' . implode(' AND ', $where);
$total = (int) val("SELECT COUNT(*) $from", $params);
$p = paginate($total, 15);
$list = rows("SELECT e.*, c.code AS course_code, c.name AS course_name,
                     (SELECT COUNT(*) FROM results r WHERE r.exam_id = e.id) AS entered,
                     (SELECT COUNT(*) FROM subjects sb WHERE sb.course_id = e.course_id AND sb.semester = e.semester) *
                     (SELECT COUNT(*) FROM students s WHERE s.course_id = e.course_id AND s.semester = e.semester AND s.status = 'active') AS expected
              $from ORDER BY (e.end_date < CURDATE()), CASE WHEN e.end_date >= CURDATE() THEN e.start_date END ASC, e.start_date DESC
              LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
$courses = rows('SELECT id, code, name FROM courses ORDER BY code');

$pageTitle = 'Examinations';
$activeNav = 'exams';
require __DIR__ . '/includes/header.php';
echo page_head($learner ? 'Exam schedule' : 'Examinations',
    $learner ? "Examinations for {$learner['course_code']} semester {$learner['semester']}." : 'Schedule exams, track marks entry and publish results.',
    $canEdit ? '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#examModal"><i class="bi bi-plus-lg"></i>Schedule exam</button>' : '', ['Examinations' => null]);
?>
<div class="panel">
    <form class="filters auto-submit" method="get">
        <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Exam name"></div>
        <?php if (!$learner): ?><select class="form-select" name="course" aria-label="Course"><option value="">All courses</option><?= opts($courses, get('course'), 'id', 'code') ?></select><?php endif; ?>
        <select class="form-select" name="type" aria-label="Type"><option value="">All types</option><?= opts_map($TYPES, get('type')) ?></select>
        <select class="form-select" name="status" aria-label="Status"><option value="">Any status</option><?= opts_map($STATUS, get('status')) ?></select>
        <button class="btn btn-outline" type="submit"><i class="bi bi-funnel"></i>Apply</button>
    </form>
    <?php if (!$list): ?>
        <?= empty_state('clipboard-check', 'No examinations', $canEdit ? 'Schedule an exam to start collecting marks.' : 'Scheduled exams will appear here.') ?>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Exam</th><?php if (!$learner): ?><th>Class</th><?php endif; ?><th>Dates</th><th class="text-end">Max / pass</th><th>Status</th><?php if (!$learner): ?><th style="min-width:150px">Marks entered</th><?php endif; ?><th>Results</th><th class="text-end">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($list as $x):
                    $progress = pct($x['entered'], $x['expected'], 0);
                    $upcoming = $x['start_date'] > date('Y-m-d'); ?>
                    <tr>
                        <td><strong class="text-2 fw-600"><?= e($x['name']) ?></strong><div class="small-2 text-muted-2"><?= e($TYPES[$x['exam_type']]) ?></div></td>
                        <?php if (!$learner): ?><td><?= e($x['course_code']) ?><div class="small-2 text-muted-2">Semester <?= (int) $x['semester'] ?></div></td><?php endif; ?>
                        <td class="text-nowrap"><?= e(fdate($x['start_date'], 'd M')) ?> – <?= e(fdate($x['end_date'], 'd M Y')) ?>
                            <?php if ($upcoming): $days = (int) ceil((strtotime($x['start_date']) - strtotime(date('Y-m-d'))) / 86400); ?><div class="small-2 <?= $days <= 7 ? 'due-soon' : 'text-muted-2' ?>">In <?= $days ?> <?= $days === 1 ? 'day' : 'days' ?></div><?php endif; ?></td>
                        <td class="num"><?= (int) $x['max_marks'] ?> / <?= (int) $x['pass_marks'] ?></td>
                        <td><?= badge($x['status'], $STATUS[$x['status']]) ?></td>
                        <?php if (!$learner): ?><td><?= $x['expected'] ? meter_cell($progress, $progress >= 100 ? 'success' : 'warning') : '<span class="text-muted-2 small">No students</span>' ?></td><?php endif; ?>
                        <td><?= $x['is_published'] ? badge('published') : badge('draft', $learner ? 'Not published' : 'Draft') ?></td>
                        <td><div class="row-actions">
                            <?php if ($learner): ?>
                                <?php if ($x['is_published']): ?><a class="btn btn-sm btn-soft" href="<?= e(url('results.php?exam_id=' . $x['id'])) ?>"><i class="bi bi-award"></i>View result</a><?php endif; ?>
                            <?php else: ?>
                                <a class="btn-icon primary" href="<?= e(url('results.php?exam_id=' . $x['id'])) ?>" title="Enter marks" aria-label="Enter marks"><i class="bi bi-pencil-square"></i></a>
                                <a class="btn-icon primary" href="<?= e(url('results.php?exam_id=' . $x['id'] . '&view=summary')) ?>" title="Result sheet" aria-label="Result sheet"><i class="bi bi-table"></i></a>
                                <?php if ($canEdit): ?>
                                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $x['is_published'] ? 'unpublish' : 'publish' ?>"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
                                        <button class="btn-icon primary" type="submit" title="<?= $x['is_published'] ? 'Unpublish results' : 'Publish results' ?>" aria-label="<?= $x['is_published'] ? 'Unpublish' : 'Publish' ?>" data-no-spin="1"><i class="bi bi-<?= $x['is_published'] ? 'eye-slash' : 'send-check' ?>"></i></button></form>
                                    <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#examModal" data-record="<?= rec(['id' => $x['id'], 'name' => $x['name'], 'course_id' => $x['course_id'], 'semester' => $x['semester'], 'exam_type' => $x['exam_type'], 'start_date' => $x['start_date'], 'end_date' => $x['end_date'], 'max_marks' => $x['max_marks'], 'pass_marks' => $x['pass_marks'], 'status' => $x['status']]) ?>" title="Edit" aria-label="Edit"><i class="bi bi-pencil"></i></button>
                                    <form method="post" data-confirm="Delete <?= e($x['name']) ?>?" data-confirm-text="All marks entered for this exam are deleted too.">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
                                        <button class="btn-icon danger" type="submit" title="Delete" aria-label="Delete"><i class="bi bi-trash3"></i></button></form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pager($p) ?>
    <?php endif; ?>
</div>

<?php if ($canEdit): ?>
<div class="modal fade crud-modal" id="examModal" tabindex="-1" aria-hidden="true" data-title-add="Schedule exam" data-title-edit="Edit exam">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header"><h5 class="modal-title">Schedule exam</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="" data-reset="">
                <div class="row g-3">
                    <div class="col-12"><label class="form-label">Exam name<span class="req">*</span></label><input class="form-control" name="name" required placeholder="Internal Assessment I"></div>
                    <div class="col-8"><label class="form-label">Course<span class="req">*</span></label><select class="form-select" name="course_id" required><option value="">Choose…</option><?= opts($courses, null, 'id', 'name') ?></select></div>
                    <div class="col-4"><label class="form-label">Semester</label><select class="form-select" name="semester"><?php for ($i = 1; $i <= 8; $i++): ?><option value="<?= $i ?>"><?= $i ?></option><?php endfor; ?></select></div>
                    <div class="col-6"><label class="form-label">Type</label><select class="form-select" name="exam_type"><?= opts_map($TYPES) ?></select></div>
                    <div class="col-6"><label class="form-label">Status</label><select class="form-select" name="status"><?= opts_map($STATUS) ?></select></div>
                    <div class="col-6"><label class="form-label">Starts</label><input class="form-control" type="date" name="start_date" required></div>
                    <div class="col-6"><label class="form-label">Ends</label><input class="form-control" type="date" name="end_date" required></div>
                    <div class="col-6"><label class="form-label">Maximum marks (per subject)</label><input class="form-control" type="number" name="max_marks" value="100" min="1" max="1000" required></div>
                    <div class="col-6"><label class="form-label">Pass marks</label><input class="form-control" type="number" name="pass_marks" value="40" min="0" required></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save exam</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
