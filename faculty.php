<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin');

if (is_post()) {
    verify_csrf();
    $action = post('action');
    try {
        if ($action === 'save') {
            $id = post_int('id');
            $existing = $id ? row('SELECT * FROM faculty WHERE id = ?', [$id]) : null;
            need(!$id || $existing, 'That faculty member no longer exists.');
            $name = post('name');
            $email = strtolower(post('email'));
            $password = $_POST['password'] ?? '';
            need($name !== '', 'Enter the faculty member’s name.');
            need(valid_email($email), 'Enter a valid email address.');
            need(post('employee_code') !== '', 'Enter the employee code.');
            need($id || strong_password($password), 'Set a password of at least 8 characters with letters and numbers.');
            need($password === '' || strong_password($password), 'The new password needs at least 8 characters with letters and numbers.');
            foreach (['dob', 'joining_date'] as $d) need(post($d) === '' || valid_date(post($d)), 'Enter valid dates.');
            $gender = one_of(post('gender', 'male'), ['male', 'female', 'other'], 'gender');
            $status = one_of(post('status', 'active'), ['active', 'inactive'], 'status');
            $dept = post_int('department_id') ?: null;
            $avatar = upload('avatar', 'avatars', ['jpg', 'jpeg', 'png', 'webp'], true, 2);

            db()->beginTransaction();
            $fields = [post('employee_code'), $dept, post('designation') ?: 'Assistant Professor', post('qualification') ?: null, $gender,
                post('dob') ?: null, post('joining_date') ?: null, post('address') ?: null];
            if ($existing) {
                q('UPDATE users SET name = ?, email = ?, phone = ?, status = ? WHERE id = ?', [$name, $email, post('phone') ?: null, $status, $existing['user_id']]);
                if ($password !== '') q('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $existing['user_id']]);
                if ($avatar) {
                    delete_upload(val('SELECT avatar FROM users WHERE id = ?', [$existing['user_id']]), true);
                    q('UPDATE users SET avatar = ? WHERE id = ?', [$avatar['path'], $existing['user_id']]);
                }
                q('UPDATE faculty SET employee_code = ?, department_id = ?, designation = ?, qualification = ?, gender = ?, dob = ?, joining_date = ?, address = ? WHERE id = ?',
                    array_merge($fields, [$id]));
                log_activity('faculty.update', "Updated faculty $name");
                $msg = "Saved changes to $name.";
            } else {
                q("INSERT INTO users (name, email, password, role, phone, avatar, status) VALUES (?, ?, ?, 'faculty', ?, ?, ?)",
                    [$name, $email, password_hash($password, PASSWORD_DEFAULT), post('phone') ?: null, $avatar['path'] ?? null, $status]);
                $uid = last_id();
                q('INSERT INTO faculty (employee_code, department_id, designation, qualification, gender, dob, joining_date, address, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    array_merge($fields, [$uid]));
                notify($uid, 'Welcome to ' . APP_NAME, 'Your faculty account is ready. Subjects assigned to you appear under My subjects.', 'subjects.php', 'stars');
                log_activity('faculty.create', "Added faculty $name");
                $msg = "$name has been added.";
            }
            db()->commit();
            flash('success', $msg);
        } elseif ($action === 'delete') {
            $f = row('SELECT f.user_id, u.name, u.avatar FROM faculty f JOIN users u ON u.id = f.user_id WHERE f.id = ?', [post_int('id')]);
            need((bool) $f, 'That faculty member no longer exists.');
            q('DELETE FROM users WHERE id = ?', [$f['user_id']]);
            delete_upload($f['avatar'], true);
            log_activity('faculty.delete', "Removed faculty {$f['name']}");
            flash('success', "{$f['name']} was removed. Their subjects are now unassigned.");
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error', friendly_error($e));
    }
    back('faculty.php');
}

$where = ['1=1'];
$params = [];
if ($q = get('q')) {
    $where[] = '(u.name LIKE ? OR u.email LIKE ? OR f.employee_code LIKE ? OR f.designation LIKE ?)';
    array_push($params, ...array_fill(0, 4, "%$q%"));
}
if ($d = get_int('department')) { $where[] = 'f.department_id = ?'; $params[] = $d; }
if (in_array(get('status'), ['active', 'inactive'], true)) { $where[] = 'u.status = ?'; $params[] = get('status'); }
$from = 'FROM faculty f JOIN users u ON u.id = f.user_id LEFT JOIN departments d ON d.id = f.department_id WHERE ' . implode(' AND ', $where);
$order = sort_sql(['name' => 'u.name', 'code' => 'f.employee_code', 'dept' => 'd.name', 'joined' => 'f.joining_date'], 'name');

if (get('export') === 'csv') {
    csv_out('faculty-' . date('Ymd') . '.csv', ['Employee code', 'Name', 'Email', 'Phone', 'Department', 'Designation', 'Qualification', 'Joined', 'Status'],
        rows("SELECT f.employee_code, u.name, u.email, u.phone, d.name AS dept, f.designation, f.qualification, f.joining_date, u.status $from ORDER BY $order", $params));
}

$total = (int) val("SELECT COUNT(*) $from", $params);
$p = paginate($total, 12);
$list = rows("SELECT f.*, u.name, u.email, u.phone, u.avatar, u.status, d.name AS department_name, d.code AS department_code,
                     (SELECT COUNT(*) FROM subjects s WHERE s.faculty_id = f.id) AS subject_count,
                     (SELECT GROUP_CONCAT(s.code ORDER BY s.code SEPARATOR ', ') FROM subjects s WHERE s.faculty_id = f.id) AS subject_codes
              $from ORDER BY $order LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
$depts = rows('SELECT id, name FROM departments ORDER BY name');

$pageTitle = 'Faculty';
$activeNav = 'faculty';
require __DIR__ . '/includes/header.php';
echo page_head('Faculty', 'Teaching staff, their departments and subject load.',
    '<a class="btn btn-outline" href="' . e(qs(['export' => 'csv'])) . '"><i class="bi bi-download"></i>Export CSV</a>'
    . '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#facultyModal"><i class="bi bi-person-plus"></i>Add faculty</button>', ['Faculty' => null]);
?>
<div class="panel">
    <form class="filters auto-submit" method="get">
        <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Name, email, code or designation"></div>
        <select class="form-select" name="department" aria-label="Department"><option value="">All departments</option><?= opts($depts, get('department')) ?></select>
        <select class="form-select" name="status" aria-label="Status"><option value="">Any status</option><?= opts_map(['active' => 'Active', 'inactive' => 'Inactive'], get('status')) ?></select>
        <button class="btn btn-outline" type="submit"><i class="bi bi-funnel"></i>Apply</button>
        <?php if (get('q') || get('department') || get('status')): ?><a class="filter-reset" href="<?= e(url('faculty.php')) ?>"><i class="bi bi-x-circle"></i>Clear filters</a><?php endif; ?>
    </form>
    <?php if (!$list): ?>
        <?= empty_state('person-badge', 'No faculty found', 'Try a different search, or add a faculty member.') ?>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th><?= th_sort('name', 'Faculty member', 'name') ?></th><th><?= th_sort('code', 'Employee code', 'name') ?></th><th><?= th_sort('dept', 'Department', 'name') ?></th>
                    <th>Subjects</th><th><?= th_sort('joined', 'Joined', 'name') ?></th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($list as $f):
                    $record = ['id' => $f['id'], 'name' => $f['name'], 'email' => $f['email'], 'phone' => $f['phone'], 'employee_code' => $f['employee_code'],
                        'department_id' => $f['department_id'], 'designation' => $f['designation'], 'qualification' => $f['qualification'], 'gender' => $f['gender'],
                        'dob' => $f['dob'], 'joining_date' => $f['joining_date'], 'address' => $f['address'], 'status' => $f['status']]; ?>
                    <tr>
                        <td><div class="cell-user"><?= avatar($f['name'], $f['avatar']) ?><div class="cu-text"><strong><?= e($f['name']) ?></strong><small><?= e($f['designation']) ?></small></div></div></td>
                        <td><span class="code"><?= e($f['employee_code']) ?></span></td>
                        <td><?= e($f['department_name'] ?? 'Unassigned') ?><div class="small-2 text-muted-2"><?= e($f['qualification']) ?></div></td>
                        <td><span class="fw-600 text-2"><?= (int) $f['subject_count'] ?></span><div class="small-2 text-muted-2"><?= e($f['subject_codes'] ?: 'None assigned') ?></div></td>
                        <td class="text-nowrap"><?= e(fdate($f['joining_date'])) ?></td>
                        <td><?= badge($f['status']) ?></td>
                        <td><div class="row-actions">
                            <a class="btn-icon primary" href="mailto:<?= e($f['email']) ?>" title="Email" aria-label="Email <?= e($f['name']) ?>"><i class="bi bi-envelope"></i></a>
                            <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#facultyModal" data-record="<?= rec($record) ?>" title="Edit" aria-label="Edit"><i class="bi bi-pencil"></i></button>
                            <form method="post" data-confirm="Remove <?= e($f['name']) ?>?" data-confirm-text="The login is deleted and their subjects become unassigned. Attendance and marks they recorded are kept.">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                                <button class="btn-icon danger" type="submit" title="Delete" aria-label="Delete"><i class="bi bi-trash3"></i></button>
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

<div class="modal fade crud-modal" id="facultyModal" tabindex="-1" aria-hidden="true" data-title-add="Add faculty member" data-title-edit="Edit faculty member">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form class="modal-content" method="post" enctype="multipart/form-data">
            <div class="modal-header"><div><h5 class="modal-title">Add faculty member</h5><p class="modal-subtitle" data-show-on="add">Creates the staff record and a login for the faculty portal.</p><p class="modal-subtitle" data-show-on="edit" hidden>Changes apply to the staff record and their portal login.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="" data-reset="">
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label">Full name<span class="req">*</span></label><input class="form-control" name="name" required placeholder="Dr. Jane Doe"></div>
                    <div class="col-md-3"><label class="form-label">Employee code<span class="req">*</span></label><input class="form-control" name="employee_code" required maxlength="30"></div>
                    <div class="col-md-3"><label class="form-label">Gender</label><select class="form-select" name="gender"><?= opts_map(['male' => 'Male', 'female' => 'Female', 'other' => 'Other']) ?></select></div>
                    <div class="col-md-6"><label class="form-label">Email (login)<span class="req">*</span></label><input class="form-control" type="email" name="email" required></div>
                    <div class="col-md-6"><label class="form-label">Phone</label><input class="form-control" name="phone" maxlength="20"></div>
                    <div class="col-md-6"><label class="form-label">Department</label><select class="form-select" name="department_id"><option value="">Unassigned</option><?= opts($depts) ?></select></div>
                    <div class="col-md-6"><label class="form-label">Designation</label>
                        <select class="form-select" name="designation"><?= opts_map(array_combine($ds = ['Professor & HOD', 'Professor', 'Associate Professor', 'Assistant Professor', 'Guest Lecturer', 'Lab Instructor'], $ds), 'Assistant Professor') ?></select></div>
                    <div class="col-md-6"><label class="form-label">Qualification</label><input class="form-control" name="qualification" placeholder="Ph.D. Computer Science"></div>
                    <div class="col-md-3"><label class="form-label">Date of birth</label><input class="form-control" type="date" name="dob"></div>
                    <div class="col-md-3"><label class="form-label">Joining date</label><input class="form-control" type="date" name="joining_date" value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-12"><label class="form-label">Address</label><input class="form-control" name="address"></div>
                    <div class="col-md-4"><label class="form-label">Status</label><select class="form-select" name="status"><?= opts_map(['active' => 'Active', 'inactive' => 'Inactive']) ?></select></div>
                    <div class="col-md-4"><label class="form-label">Password<span class="req" data-show-on="add">*</span></label><input class="form-control" type="password" name="password" autocomplete="new-password" data-required-on-add minlength="8"><div class="form-text" data-show-on="edit">Leave blank to keep it.</div></div>
                    <div class="col-md-4"><label class="form-label">Photo</label><input class="form-control" type="file" name="avatar" accept=".jpg,.jpeg,.png,.webp"></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save faculty member</button></div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
