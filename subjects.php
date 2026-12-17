<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'faculty');
$canEdit = is_role('admin');
$fac = my_faculty();

if (is_post()) {
    verify_csrf();
    if (!$canEdit) deny();
    try {
        if (post('action') === 'save') {
            $id = post_int('id');
            $name = post('name');
            $code = strtoupper(post('code'));
            $course = row('SELECT * FROM courses WHERE id = ?', [post_int('course_id')]);
            $sem = post_int('semester');
            need($name !== '' && $code !== '', 'Subject name and code are required.');
            need((bool) $course, 'Choose a course.');
            need($sem >= 1 && $sem <= (int) $course['total_semesters'], "Semester must be between 1 and {$course['total_semesters']}.");
            $credits = post_int('credits', 4);
            need($credits >= 1 && $credits <= 10, 'Credits must be between 1 and 10.');
            $type = one_of(post('type', 'theory'), ['theory', 'lab', 'elective'], 'subject type');
            $facId = post_int('faculty_id') ?: null;
            if ($id) {
                q('UPDATE subjects SET course_id = ?, semester = ?, name = ?, code = ?, credits = ?, type = ?, faculty_id = ? WHERE id = ?',
                    [$course['id'], $sem, $name, $code, $credits, $type, $facId, $id]);
                q('UPDATE timetable SET faculty_id = ? WHERE subject_id = ?', [$facId, $id]);
                flash('success', "Saved changes to $code.");
            } else {
                q('INSERT INTO subjects (course_id, semester, name, code, credits, type, faculty_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$course['id'], $sem, $name, $code, $credits, $type, $facId]);
                flash('success', "$code $name added.");
            }
            if ($facId) {
                notify(val('SELECT user_id FROM faculty WHERE id = ?', [$facId]), 'Subject assigned', "You are teaching $name ($code) for {$course['code']} semester $sem.", 'subjects.php', 'book');
            }
            log_activity('subject.save', "Saved subject $code");
        } elseif (post('action') === 'delete') {
            $s = row('SELECT * FROM subjects WHERE id = ?', [post_int('id')]);
            need((bool) $s, 'That subject no longer exists.');
            q('DELETE FROM subjects WHERE id = ?', [$s['id']]);
            log_activity('subject.delete', "Deleted subject {$s['code']}");
            flash('success', "{$s['code']} was deleted with its attendance, marks and assignments.");
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    back('subjects.php');
}

$where = ['1=1'];
$params = [];
if ($fac) { $where[] = 's.faculty_id = ?'; $params[] = $fac['id']; }
if ($q = get('q')) { $where[] = '(s.name LIKE ? OR s.code LIKE ?)'; array_push($params, "%$q%", "%$q%"); }
if ($c = get_int('course')) { $where[] = 's.course_id = ?'; $params[] = $c; }
if ($sem = get_int('semester')) { $where[] = 's.semester = ?'; $params[] = $sem; }
if ($canEdit && ($f = get('faculty')) !== '') {
    if ($f === 'none') $where[] = 's.faculty_id IS NULL';
    elseif (ctype_digit($f)) { $where[] = 's.faculty_id = ?'; $params[] = (int) $f; }
}
$from = 'FROM subjects s JOIN courses c ON c.id = s.course_id LEFT JOIN faculty f ON f.id = s.faculty_id LEFT JOIN users u ON u.id = f.user_id WHERE ' . implode(' AND ', $where);
$total = (int) val("SELECT COUNT(*) $from", $params);
$p = paginate($total, 15);
$list = rows("SELECT s.*, c.code AS course_code, c.name AS course_name, u.name AS faculty_name, u.avatar AS faculty_avatar,
                     (SELECT COUNT(*) FROM students st WHERE st.course_id = s.course_id AND st.semester = s.semester AND st.status = 'active') AS students,
                     (SELECT ROUND(100 * SUM(a.status IN ('present','late')) / NULLIF(COUNT(*), 0), 1) FROM attendance a WHERE a.subject_id = s.id) AS att
              $from ORDER BY " . sort_sql(['code' => 's.code', 'name' => 's.name', 'class' => 'c.code, s.semester', 'faculty' => 'u.name'], 'class') .
    " LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
$courses = rows('SELECT id, code, name FROM courses ORDER BY code');
$facultyOpts = rows("SELECT f.id, u.name FROM faculty f JOIN users u ON u.id = f.user_id WHERE u.status = 'active' ORDER BY u.name");

$pageTitle = $fac ? 'My subjects' : 'Subjects';
$activeNav = 'subjects';
require __DIR__ . '/includes/header.php';
echo page_head($pageTitle, $fac ? 'Subjects assigned to you this semester, with quick links to attendance and marks.' : 'Subjects per course and semester, and who teaches them.',
    $canEdit ? '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#subjectModal"><i class="bi bi-plus-lg"></i>New subject</button>' : '', [$pageTitle => null]);
?>
<div class="panel">
    <form class="filters auto-submit" method="get">
        <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Subject name or code"></div>
        <select class="form-select" name="course" aria-label="Course"><option value="">All courses</option><?= opts($courses, get('course'), 'id', 'code') ?></select>
        <select class="form-select" name="semester" aria-label="Semester"><option value="">All semesters</option><?php for ($i = 1; $i <= 8; $i++): ?><option value="<?= $i ?>"<?= get_int('semester') === $i ? ' selected' : '' ?>>Semester <?= $i ?></option><?php endfor; ?></select>
        <?php if ($canEdit): ?><select class="form-select" name="faculty" aria-label="Faculty"><option value="">Any faculty</option><option value="none"<?= get('faculty') === 'none' ? ' selected' : '' ?>>Unassigned</option><?= opts($facultyOpts, get('faculty')) ?></select><?php endif; ?>
        <button class="btn btn-outline" type="submit"><i class="bi bi-funnel"></i>Apply</button>
    </form>
    <?php if (!$list): ?>
        <?= empty_state('book', 'No subjects found', $fac ? 'No subjects are assigned to you yet. The administrator assigns subjects.' : 'Add subjects to a course and semester.') ?>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th><?= th_sort('name', 'Subject', 'class') ?></th><th><?= th_sort('class', 'Class', 'class') ?></th><th>Type</th><th class="text-end">Credits</th>
                    <th><?= th_sort('faculty', 'Faculty', 'class') ?></th><th class="text-end">Students</th><th style="min-width:150px">Attendance</th><th class="text-end">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($list as $s): ?>
                    <tr>
                        <td><strong class="text-2 fw-600"><?= e($s['name']) ?></strong><div><span class="code"><?= e($s['code']) ?></span></div></td>
                        <td><?= e($s['course_code']) ?><div class="small-2 text-muted-2">Semester <?= (int) $s['semester'] ?></div></td>
                        <td><?= badge($s['type']) ?></td>
                        <td class="num"><?= (int) $s['credits'] ?></td>
                        <td><?php if ($s['faculty_name']): ?><div class="cell-user"><?= avatar($s['faculty_name'], $s['faculty_avatar'], 'xs') ?><span class="cu-text"><?= e($s['faculty_name']) ?></span></div><?php else: ?><?= badge('pending', 'Unassigned') ?><?php endif; ?></td>
                        <td class="num"><?= (int) $s['students'] ?></td>
                        <td><?= $s['att'] !== null ? meter_cell((float) $s['att']) : '<span class="text-muted-2">No records</span>' ?></td>
                        <td><div class="row-actions">
                            <a class="btn-icon primary" href="<?= e(url('attendance.php?subject_id=' . $s['id'])) ?>" title="Attendance" aria-label="Attendance"><i class="bi bi-check2-square"></i></a>
                            <a class="btn-icon primary" href="<?= e(url('assignments.php?subject=' . $s['id'])) ?>" title="Assignments" aria-label="Assignments"><i class="bi bi-journal-text"></i></a>
                            <?php if ($canEdit): ?>
                                <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#subjectModal" data-record="<?= rec(['id' => $s['id'], 'course_id' => $s['course_id'], 'semester' => $s['semester'], 'name' => $s['name'], 'code' => $s['code'], 'credits' => $s['credits'], 'type' => $s['type'], 'faculty_id' => $s['faculty_id']]) ?>" title="Edit" aria-label="Edit"><i class="bi bi-pencil"></i></button>
                                <form method="post" data-confirm="Delete <?= e($s['code']) ?>?" data-confirm-text="Attendance, marks, timetable entries and assignments for this subject are deleted too.">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                                    <button class="btn-icon danger" type="submit" title="Delete" aria-label="Delete"><i class="bi bi-trash3"></i></button>
                                </form>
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
<div class="modal fade crud-modal" id="subjectModal" tabindex="-1" aria-hidden="true" data-title-add="New subject" data-title-edit="Edit subject">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header"><h5 class="modal-title">New subject</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="" data-reset="">
                <div class="row g-3">
                    <div class="col-8"><label class="form-label">Course<span class="req">*</span></label><select class="form-select" name="course_id" required><option value="">Choose…</option><?= opts($courses, null, 'id', 'name') ?></select></div>
                    <div class="col-4"><label class="form-label">Semester<span class="req">*</span></label><select class="form-select" name="semester"><?php for ($i = 1; $i <= 8; $i++): ?><option value="<?= $i ?>"><?= $i ?></option><?php endfor; ?></select></div>
                    <div class="col-8"><label class="form-label">Subject name<span class="req">*</span></label><input class="form-control" name="name" required></div>
                    <div class="col-4"><label class="form-label">Code<span class="req">*</span></label><input class="form-control text-uppercase" name="code" required maxlength="20"></div>
                    <div class="col-4"><label class="form-label">Credits</label><input class="form-control" type="number" name="credits" min="1" max="10" value="4"></div>
                    <div class="col-8"><label class="form-label">Type</label><select class="form-select" name="type"><?= opts_map(['theory' => 'Theory', 'lab' => 'Lab', 'elective' => 'Elective']) ?></select></div>
                    <div class="col-12"><label class="form-label">Faculty</label><select class="form-select" name="faculty_id"><option value="">Unassigned</option><?= opts($facultyOpts) ?></select></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save subject</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
