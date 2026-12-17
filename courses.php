<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin');

if (is_post()) {
    verify_csrf();
    try {
        if (post('action') === 'save') {
            $id = post_int('id');
            $name = post('name');
            $code = strtoupper(post('code'));
            $years = post_int('duration_years');
            $sems = post_int('total_semesters');
            need($name !== '' && $code !== '', 'Course name and code are required.');
            need((bool) val('SELECT 1 FROM departments WHERE id = ?', [post_int('department_id')]), 'Choose a department.');
            need($years >= 1 && $years <= 6, 'Duration must be between 1 and 6 years.');
            need($sems >= 1 && $sems <= 12, 'Semesters must be between 1 and 12.');
            if ($id) {
                $maxSem = (int) val('SELECT COALESCE(MAX(semester), 0) FROM students WHERE course_id = ?', [$id]);
                need($sems >= $maxSem, "Students are enrolled up to semester $maxSem, so the course needs at least $maxSem semesters.");
                q('UPDATE courses SET department_id = ?, name = ?, code = ?, duration_years = ?, total_semesters = ?, description = ? WHERE id = ?',
                    [post_int('department_id'), $name, $code, $years, $sems, post('description') ?: null, $id]);
                flash('success', "Saved changes to $code.");
            } else {
                q('INSERT INTO courses (department_id, name, code, duration_years, total_semesters, description) VALUES (?, ?, ?, ?, ?, ?)',
                    [post_int('department_id'), $name, $code, $years, $sems, post('description') ?: null]);
                flash('success', "$code course created.");
            }
            log_activity('course.save', "Saved course $code");
        } elseif (post('action') === 'delete') {
            $c = row('SELECT * FROM courses WHERE id = ?', [post_int('id')]);
            need((bool) $c, 'That course no longer exists.');
            need(!val('SELECT 1 FROM students WHERE course_id = ? LIMIT 1', [$c['id']]), "{$c['code']} has enrolled students. Move or remove them first.");
            q('DELETE FROM courses WHERE id = ?', [$c['id']]);
            log_activity('course.delete', "Deleted course {$c['code']}");
            flash('success', "{$c['code']} and its subjects, timetable and fee structures were deleted.");
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    back('courses.php');
}

$where = ['1=1'];
$params = [];
if ($q = get('q')) { $where[] = '(c.name LIKE ? OR c.code LIKE ?)'; array_push($params, "%$q%", "%$q%"); }
if ($d = get_int('department')) { $where[] = 'c.department_id = ?'; $params[] = $d; }
$from = 'FROM courses c JOIN departments d ON d.id = c.department_id WHERE ' . implode(' AND ', $where);
$total = (int) val("SELECT COUNT(*) $from", $params);
$p = paginate($total, 12);
$list = rows("SELECT c.*, d.name AS department_name,
                     (SELECT COUNT(*) FROM subjects s WHERE s.course_id = c.id) AS subjects,
                     (SELECT COUNT(*) FROM students s WHERE s.course_id = c.id AND s.status = 'active') AS students
              $from ORDER BY " . sort_sql(['code' => 'c.code', 'name' => 'c.name', 'dept' => 'd.name', 'students' => 'students'], 'code') .
    " LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
$depts = rows('SELECT id, name FROM departments ORDER BY name');

$pageTitle = 'Courses';
$activeNav = 'courses';
require __DIR__ . '/includes/header.php';
echo page_head('Courses', 'Degree programmes offered by each department.',
    '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#courseModal"><i class="bi bi-plus-lg"></i>New course</button>', ['Courses' => null]);
?>
<div class="panel">
    <form class="filters auto-submit" method="get">
        <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Course name or code"></div>
        <select class="form-select" name="department" aria-label="Department"><option value="">All departments</option><?= opts($depts, get('department')) ?></select>
        <button class="btn btn-outline" type="submit"><i class="bi bi-funnel"></i>Apply</button>
    </form>
    <?php if (!$list): ?>
        <?= empty_state('journal-bookmark', 'No courses found', 'Create a course to add subjects and enrol students.') ?>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th><?= th_sort('name', 'Course', 'code') ?></th><th><?= th_sort('code', 'Code', 'code') ?></th><th><?= th_sort('dept', 'Department', 'code') ?></th>
                    <th class="text-end">Duration</th><th class="text-end">Subjects</th><th class="text-end"><?= th_sort('students', 'Students', 'code') ?></th><th class="text-end">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($list as $c): ?>
                    <tr>
                        <td><strong class="text-2 fw-600"><?= e($c['name']) ?></strong><div class="small-2 text-muted-2 truncate" style="max-width:380px"><?= e($c['description']) ?></div></td>
                        <td><span class="code"><?= e($c['code']) ?></span></td>
                        <td><?= e($c['department_name']) ?></td>
                        <td class="num"><?= (int) $c['duration_years'] ?> yrs, <?= (int) $c['total_semesters'] ?> sem</td>
                        <td class="num"><a href="<?= e(url('subjects.php?course=' . $c['id'])) ?>"><?= (int) $c['subjects'] ?></a></td>
                        <td class="num"><a href="<?= e(url('students.php?course=' . $c['id'])) ?>"><?= (int) $c['students'] ?></a></td>
                        <td><div class="row-actions">
                            <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#courseModal" data-record="<?= rec(['id' => $c['id'], 'department_id' => $c['department_id'], 'name' => $c['name'], 'code' => $c['code'], 'duration_years' => $c['duration_years'], 'total_semesters' => $c['total_semesters'], 'description' => $c['description']]) ?>" aria-label="Edit"><i class="bi bi-pencil"></i></button>
                            <form method="post" data-confirm="Delete <?= e($c['code']) ?>?" data-confirm-text="Subjects, timetable entries, exams and fee structures of this course are deleted too. Courses with students cannot be deleted.">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                <button class="btn-icon danger" type="submit" aria-label="Delete"><i class="bi bi-trash3"></i></button>
                            </form>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pager($p) ?>
    <?php endif; ?>
</div>

<div class="modal fade crud-modal" id="courseModal" tabindex="-1" aria-hidden="true" data-title-add="New course" data-title-edit="Edit course">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header"><h5 class="modal-title">New course</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="" data-reset="">
                <div class="row g-3">
                    <div class="col-12"><label class="form-label">Department<span class="req">*</span></label><select class="form-select" name="department_id" required><option value="">Choose…</option><?= opts($depts) ?></select></div>
                    <div class="col-8"><label class="form-label">Course name<span class="req">*</span></label><input class="form-control" name="name" required></div>
                    <div class="col-4"><label class="form-label">Code<span class="req">*</span></label><input class="form-control text-uppercase" name="code" required maxlength="20"></div>
                    <div class="col-6"><label class="form-label">Duration (years)</label><input class="form-control" type="number" name="duration_years" min="1" max="6" value="3" required></div>
                    <div class="col-6"><label class="form-label">Total semesters</label><input class="form-control" type="number" name="total_semesters" min="1" max="12" value="6" required></div>
                    <div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description" rows="3"></textarea></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save course</button></div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
