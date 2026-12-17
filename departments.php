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
            need($name !== '' && $code !== '', 'Department name and code are required.');
            need(preg_match('/^[A-Z0-9\-]{2,20}$/', $code) === 1, 'Use 2–20 letters, numbers or hyphens for the code.');
            $hod = post_int('hod_id') ?: null;
            if ($id) {
                q('UPDATE departments SET name = ?, code = ?, hod_id = ?, description = ? WHERE id = ?', [$name, $code, $hod, post('description') ?: null, $id]);
                flash('success', "Saved changes to $name.");
            } else {
                q('INSERT INTO departments (name, code, hod_id, description) VALUES (?, ?, ?, ?)', [$name, $code, $hod, post('description') ?: null]);
                flash('success', "$name department created.");
            }
            log_activity('department.save', "Saved department $name");
        } elseif (post('action') === 'delete') {
            $d = row('SELECT * FROM departments WHERE id = ?', [post_int('id')]);
            need((bool) $d, 'That department no longer exists.');
            need(!val('SELECT 1 FROM courses WHERE department_id = ? LIMIT 1', [$d['id']]), "Move or delete the courses in {$d['name']} before deleting it.");
            q('DELETE FROM departments WHERE id = ?', [$d['id']]);
            log_activity('department.delete', "Deleted department {$d['name']}");
            flash('success', "{$d['name']} was deleted.");
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    back('departments.php');
}

$q = get('q');
$list = rows("SELECT d.*, hu.name AS hod_name, hu.avatar AS hod_avatar, hf.designation AS hod_designation,
                     (SELECT COUNT(*) FROM courses c WHERE c.department_id = d.id) AS courses,
                     (SELECT COUNT(*) FROM faculty f WHERE f.department_id = d.id) AS faculty,
                     (SELECT COUNT(*) FROM students s JOIN courses c ON c.id = s.course_id WHERE c.department_id = d.id AND s.status = 'active') AS students
              FROM departments d LEFT JOIN faculty hf ON hf.id = d.hod_id LEFT JOIN users hu ON hu.id = hf.user_id
              WHERE (? = '' OR d.name LIKE ? OR d.code LIKE ?) ORDER BY d.name", [$q, "%$q%", "%$q%"]);
$facultyOpts = rows("SELECT f.id, CONCAT(u.name, ' (', COALESCE(d.code, 'No dept'), ')') AS name FROM faculty f JOIN users u ON u.id = f.user_id
                     LEFT JOIN departments d ON d.id = f.department_id ORDER BY u.name");

$pageTitle = 'Departments';
$activeNav = 'departments';
require __DIR__ . '/includes/header.php';
echo page_head('Departments', 'Academic departments, their heads and size.',
    '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#deptModal"><i class="bi bi-plus-lg"></i>New department</button>', ['Departments' => null]);
?>
<form class="mb-3 d-flex gap-2" method="get" style="max-width:420px">
    <div class="input-icon flex-grow-1"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search departments"></div>
    <button class="btn btn-outline" type="submit">Search</button>
</form>

<?php if (!$list): ?>
    <div class="panel"><?= empty_state('buildings', 'No departments', $q ? 'No department matches your search.' : 'Create the first department to start adding courses.') ?></div>
<?php else: ?>
<div class="row grid-gap">
    <?php foreach ($list as $d): ?>
        <div class="col-md-6 col-xxl-4">
            <article class="panel dept-card">
                <div class="d-flex justify-content-between align-items-start">
                    <span class="tag"><i class="bi bi-buildings"></i><?= e($d['code']) ?></span>
                    <div class="dropdown">
                        <button class="btn-icon" data-bs-toggle="dropdown" aria-label="Department actions"><i class="bi bi-three-dots"></i></button>
                        <div class="dropdown-menu dropdown-menu-end">
                            <button class="dropdown-item" data-bs-toggle="modal" data-bs-target="#deptModal" data-record="<?= rec(['id' => $d['id'], 'name' => $d['name'], 'code' => $d['code'], 'hod_id' => $d['hod_id'], 'description' => $d['description']]) ?>"><i class="bi bi-pencil"></i>Edit</button>
                            <a class="dropdown-item" href="<?= e(url('courses.php?department=' . $d['id'])) ?>"><i class="bi bi-journal-bookmark"></i>View courses</a>
                            <a class="dropdown-item" href="<?= e(url('faculty.php?department=' . $d['id'])) ?>"><i class="bi bi-person-badge"></i>View faculty</a>
                            <div class="dropdown-divider"></div>
                            <form method="post" data-confirm="Delete <?= e($d['name']) ?>?" data-confirm-text="Only departments without courses can be deleted.">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
                                <button class="dropdown-item text-danger-2" type="submit"><i class="bi bi-trash3"></i>Delete</button>
                            </form>
                        </div>
                    </div>
                </div>
                <h3><?= e($d['name']) ?></h3>
                <p><?= e($d['description'] ?: 'No description yet.') ?></p>
                <div class="dept-stats">
                    <div><strong><?= (int) $d['courses'] ?></strong><small>Courses</small></div>
                    <div><strong><?= (int) $d['faculty'] ?></strong><small>Faculty</small></div>
                    <div><strong><?= (int) $d['students'] ?></strong><small>Students</small></div>
                </div>
                <div class="dept-hod">
                    <?php if ($d['hod_name']): ?>
                        <?= avatar($d['hod_name'], $d['hod_avatar'], 'sm') ?><div><strong><?= e($d['hod_name']) ?></strong>Head of department</div>
                    <?php else: ?>
                        <span class="icon-chip warning" style="width:32px;height:32px"><i class="bi bi-person-dash"></i></span><div><strong>No head assigned</strong>Edit to choose one</div>
                    <?php endif; ?>
                </div>
            </article>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="modal fade crud-modal" id="deptModal" tabindex="-1" aria-hidden="true" data-title-add="New department" data-title-edit="Edit department">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header"><h5 class="modal-title">New department</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="" data-reset="">
                <div class="row g-3">
                    <div class="col-8"><label class="form-label">Name<span class="req">*</span></label><input class="form-control" name="name" required maxlength="120"></div>
                    <div class="col-4"><label class="form-label">Code<span class="req">*</span></label><input class="form-control text-uppercase" name="code" required maxlength="20" placeholder="DCA"></div>
                    <div class="col-12"><label class="form-label">Head of department</label><select class="form-select" name="hod_id"><option value="">Not assigned</option><?= opts($facultyOpts) ?></select></div>
                    <div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description" rows="3"></textarea></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save department</button></div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
