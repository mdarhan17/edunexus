<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'faculty', 'accountant');

$canEdit = is_role('admin');
$fac = my_faculty();

// ------------------------------------------------------------------ actions (admin only)
if (is_post()) {
    verify_csrf();
    if (!$canEdit) deny();
    $action = post('action');
    try {
        if ($action === 'save') {
            $id = post_int('id');
            $existing = $id ? row('SELECT * FROM students WHERE id = ?', [$id]) : null;
            need(!$id || $existing, 'That student no longer exists.');

            $name = post('name');
            $email = strtolower(post('email'));
            $password = $_POST['password'] ?? '';
            $courseId = post_int('course_id');
            $semester = post_int('semester');
            need($name !== '' && mb_strlen($name) <= 120, 'Enter the student’s full name.');
            need(valid_email($email), 'Enter a valid email address.');
            $course = row('SELECT * FROM courses WHERE id = ?', [$courseId]);
            need((bool) $course, 'Choose a course.');
            need($semester >= 1 && $semester <= (int) $course['total_semesters'], 'Semester must be between 1 and ' . $course['total_semesters'] . ' for ' . $course['code'] . '.');
            need(post('roll_no') !== '' && post('admission_no') !== '', 'Roll number and admission number are required.');
            need($id || strong_password($password), 'Set a password of at least 8 characters with letters and numbers.');
            need($password === '' || strong_password($password), 'The new password needs at least 8 characters with letters and numbers.');
            foreach (['dob', 'admission_date'] as $d) need(post($d) === '' || valid_date(post($d)), 'Enter valid dates.');
            $gender = one_of(post('gender', 'male'), ['male', 'female', 'other'], 'gender');
            $status = one_of(post('status', 'active'), ['active', 'graduated', 'suspended', 'dropped'], 'status');
            $parentId = post_int('parent_id') ?: null;
            if ($parentId) need((bool) val("SELECT 1 FROM users WHERE id = ? AND role = 'parent'", [$parentId]), 'Choose a valid parent account.');

            $avatar = upload('avatar', 'avatars', ['jpg', 'jpeg', 'png', 'webp'], true, 2);

            db()->beginTransaction();
            $fields = [post('roll_no'), post('admission_no'), $courseId, $semester, strtoupper(post('section', 'A')) ?: 'A', $gender,
                post('dob') ?: null, post('blood_group') ?: null, post('address') ?: null, post('guardian_name') ?: null,
                post('guardian_phone') ?: null, post('admission_date') ?: null, $status, $parentId];
            if ($existing) {
                q('UPDATE users SET name = ?, email = ?, phone = ?, status = ? WHERE id = ?',
                    [$name, $email, post('phone') ?: null, $status === 'active' ? 'active' : 'inactive', $existing['user_id']]);
                if ($password !== '') q('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $existing['user_id']]);
                if ($avatar) {
                    delete_upload(val('SELECT avatar FROM users WHERE id = ?', [$existing['user_id']]), true);
                    q('UPDATE users SET avatar = ? WHERE id = ?', [$avatar['path'], $existing['user_id']]);
                }
                q('UPDATE students SET roll_no = ?, admission_no = ?, course_id = ?, semester = ?, section = ?, gender = ?, dob = ?, blood_group = ?,
                   address = ?, guardian_name = ?, guardian_phone = ?, admission_date = ?, status = ?, parent_id = ? WHERE id = ?', array_merge($fields, [$id]));
                log_activity('student.update', "Updated student $name");
                $msg = "Saved changes to $name.";
            } else {
                q("INSERT INTO users (name, email, password, role, phone, avatar) VALUES (?, ?, ?, 'student', ?, ?)",
                    [$name, $email, password_hash($password, PASSWORD_DEFAULT), post('phone') ?: null, $avatar['path'] ?? null]);
                $uid = last_id();
                q('INSERT INTO students (roll_no, admission_no, course_id, semester, section, gender, dob, blood_group, address, guardian_name,
                   guardian_phone, admission_date, status, parent_id, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', array_merge($fields, [$uid]));
                // Raise invoices for fee structures that already exist for this class.
                $sidNew = last_id();
                foreach (rows('SELECT * FROM fee_structures WHERE course_id = ? AND semester = ?', [$courseId, $semester]) as $fs) {
                    create_invoice($sidNew, $fs);
                }
                notify($uid, 'Welcome to ' . APP_NAME, 'Your student account is ready. Check your timetable and subjects.', 'dashboard.php', 'stars');
                log_activity('student.create', "Admitted $name to {$course['code']} semester $semester");
                $msg = "$name has been admitted to {$course['code']} semester $semester.";
            }
            db()->commit();
            flash('success', $msg);
        } elseif ($action === 'delete') {
            $st = row('SELECT s.user_id, u.name, u.avatar FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = ?', [post_int('id')]);
            need((bool) $st, 'That student no longer exists.');
            q('DELETE FROM users WHERE id = ?', [$st['user_id']]);
            delete_upload($st['avatar'], true);
            log_activity('student.delete', "Deleted student {$st['name']}");
            flash('success', "{$st['name']} and all related records were deleted.");
        } elseif ($action === 'promote') {
            $courseId = post_int('course_id');
            $sem = post_int('semester');
            $course = row('SELECT * FROM courses WHERE id = ?', [$courseId]);
            need($course && $sem >= 1, 'Choose the class to promote.');
            if ($sem >= (int) $course['total_semesters']) {
                $n = q("UPDATE students SET status = 'graduated' WHERE course_id = ? AND semester = ? AND status = 'active'", [$courseId, $sem])->rowCount();
                $msg = "$n students of {$course['code']} semester $sem marked as graduated.";
            } else {
                $n = q("UPDATE students SET semester = semester + 1 WHERE course_id = ? AND semester = ? AND status = 'active'", [$courseId, $sem])->rowCount();
                $msg = "$n students promoted from {$course['code']} semester $sem to semester " . ($sem + 1) . '.';
            }
            log_activity('student.promote', $msg);
            flash('success', $msg);
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error', friendly_error($e));
    }
    back('students.php');
}

// ------------------------------------------------------------------ listing
$where = ['1=1'];
$params = [];
if ($fac) {
    $where[] = 'EXISTS (SELECT 1 FROM subjects sb WHERE sb.course_id = s.course_id AND sb.semester = s.semester AND sb.faculty_id = ?)';
    $params[] = $fac['id'];
}
if ($q = get('q')) {
    $where[] = '(u.name LIKE ? OR u.email LIKE ? OR s.roll_no LIKE ? OR s.admission_no LIKE ? OR u.phone LIKE ?)';
    array_push($params, ...array_fill(0, 5, "%$q%"));
}
if ($c = get_int('course')) { $where[] = 's.course_id = ?'; $params[] = $c; }
if ($sem = get_int('semester')) { $where[] = 's.semester = ?'; $params[] = $sem; }
if (($st = get('status')) && in_array($st, ['active', 'graduated', 'suspended', 'dropped'], true)) { $where[] = 's.status = ?'; $params[] = $st; }
if (($g = get('gender')) && in_array($g, ['male', 'female', 'other'], true)) { $where[] = 's.gender = ?'; $params[] = $g; }
$whereSql = implode(' AND ', $where);
$from = "FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id LEFT JOIN users p ON p.id = s.parent_id WHERE $whereSql";
$order = sort_sql(['name' => 'u.name', 'roll' => 's.roll_no', 'course' => 'c.code, s.semester', 'admitted' => 's.admission_date', 'status' => 's.status'], 'name');

if (get('export') === 'csv') {
    $data = rows("SELECT s.roll_no, s.admission_no, u.name, u.email, u.phone, c.code, s.semester, s.section, s.gender, s.dob, s.blood_group,
                         s.guardian_name, s.guardian_phone, p.name AS parent, s.admission_date, s.status $from ORDER BY $order", $params);
    csv_out('students-' . date('Ymd') . '.csv', ['Roll no', 'Admission no', 'Name', 'Email', 'Phone', 'Course', 'Semester', 'Section', 'Gender',
        'Date of birth', 'Blood group', 'Guardian', 'Guardian phone', 'Parent account', 'Admission date', 'Status'], $data);
}

$total = (int) val("SELECT COUNT(*) $from", $params);
$p = paginate($total, 12);
$list = rows("SELECT s.*, u.name, u.email, u.phone, u.avatar, c.code AS course_code, c.name AS course_name, p.name AS parent_name
              $from ORDER BY $order LIMIT {$p['per']} OFFSET {$p['offset']}", $params);

$courses = rows('SELECT id, code, name, total_semesters FROM courses ORDER BY code');
$parents = $canEdit ? rows("SELECT id, CONCAT(name, ' (', email, ')') AS name FROM users WHERE role = 'parent' ORDER BY name") : [];
$summaryParams = $fac ? [$fac['id']] : [];
$summaryWhere = $fac ? 'WHERE EXISTS (SELECT 1 FROM subjects sb WHERE sb.course_id = s.course_id AND sb.semester = s.semester AND sb.faculty_id = ?)' : '';
$summary = row("SELECT COUNT(*) AS total, COALESCE(SUM(status = 'active'), 0) AS active, COALESCE(SUM(gender = 'female'), 0) AS female,
                       COALESCE(SUM(admission_date >= CURDATE() - INTERVAL 30 DAY), 0) AS recent FROM students s $summaryWhere", $summaryParams);

$pageTitle = $fac ? 'My students' : 'Students';
$activeNav = 'students';
require __DIR__ . '/includes/header.php';

$actions = '<a class="btn btn-outline" href="' . e(qs(['export' => 'csv'])) . '"><i class="bi bi-download"></i>Export CSV</a>';
if ($canEdit) {
    $actions .= '<button class="btn btn-outline" data-bs-toggle="modal" data-bs-target="#promoteModal"><i class="bi bi-arrow-up-circle"></i>Promote class</button>'
        . '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#studentModal"><i class="bi bi-person-plus"></i>Admit student</button>';
}
echo page_head($pageTitle, $fac ? 'Students enrolled in the classes you teach.' : 'Admissions, enrolment details and guardian contacts.', $actions, [$pageTitle => null]);
?>
<div class="kpis mb-4">
    <div class="kpi"><div class="kpi-label"><i class="bi bi-people"></i>Total students</div><div class="kpi-value"><?= (int) $summary['total'] ?></div></div>
    <div class="kpi"><div class="kpi-label"><i class="bi bi-person-check"></i>Active</div><div class="kpi-value"><?= (int) $summary['active'] ?></div></div>
    <div class="kpi"><div class="kpi-label"><i class="bi bi-gender-ambiguous"></i>Women</div><div class="kpi-value"><?= pct($summary['female'], $summary['total'], 0) ?><small>%</small></div></div>
    <div class="kpi"><div class="kpi-label"><i class="bi bi-person-plus"></i>Admitted in last 30 days</div><div class="kpi-value"><?= (int) $summary['recent'] ?></div></div>
</div>

<div class="panel">
    <form class="filters auto-submit" method="get">
        <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Name, roll no, email or phone"></div>
        <select class="form-select" name="course" aria-label="Course"><option value="">All courses</option><?= opts($courses, get('course'), 'id', 'code') ?></select>
        <select class="form-select" name="semester" aria-label="Semester"><option value="">All semesters</option><?php for ($i = 1; $i <= 6; $i++): ?><option value="<?= $i ?>"<?= get_int('semester') === $i ? ' selected' : '' ?>>Semester <?= $i ?></option><?php endfor; ?></select>
        <select class="form-select" name="status" aria-label="Status"><option value="">Any status</option><?= opts_map(['active' => 'Active', 'graduated' => 'Graduated', 'suspended' => 'Suspended', 'dropped' => 'Dropped'], get('status')) ?></select>
        <select class="form-select" name="gender" aria-label="Gender"><option value="">Any gender</option><?= opts_map(['male' => 'Male', 'female' => 'Female', 'other' => 'Other'], get('gender')) ?></select>
        <button class="btn btn-outline" type="submit"><i class="bi bi-funnel"></i>Apply</button>
        <?php if (get('q') || get('course') || get('semester') || get('status') || get('gender')): ?><a class="filter-reset" href="<?= e(url('students.php')) ?>"><i class="bi bi-x-circle"></i>Clear filters</a><?php endif; ?>
    </form>

    <?php if (!$list): ?>
        <?= empty_state('people', 'No students found', 'Try a different search or clear the filters.', $canEdit ? '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#studentModal"><i class="bi bi-person-plus"></i>Admit student</button>' : '') ?>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr>
                    <th><?= th_sort('name', 'Student', 'name') ?></th>
                    <th><?= th_sort('roll', 'Roll no', 'name') ?></th>
                    <th><?= th_sort('course', 'Class', 'name') ?></th>
                    <th>Guardian</th>
                    <th><?= th_sort('admitted', 'Admitted', 'name') ?></th>
                    <th><?= th_sort('status', 'Status', 'name') ?></th>
                    <th class="text-end">Actions</th>
                </tr></thead>
                <tbody>
                <?php foreach ($list as $s):
                    $record = ['id' => $s['id'], 'name' => $s['name'], 'email' => $s['email'], 'phone' => $s['phone'], 'roll_no' => $s['roll_no'],
                        'admission_no' => $s['admission_no'], 'course_id' => $s['course_id'], 'semester' => $s['semester'], 'section' => $s['section'],
                        'gender' => $s['gender'], 'dob' => $s['dob'], 'blood_group' => $s['blood_group'], 'address' => $s['address'],
                        'guardian_name' => $s['guardian_name'], 'guardian_phone' => $s['guardian_phone'], 'admission_date' => $s['admission_date'],
                        'status' => $s['status'], 'parent_id' => $s['parent_id']]; ?>
                    <tr>
                        <td><a class="cell-user" href="<?= e(url('student_view.php?id=' . $s['id'])) ?>"><?= avatar($s['name'], $s['avatar']) ?><span class="cu-text"><strong><?= e($s['name']) ?></strong><small><?= e($s['email']) ?></small></span></a></td>
                        <td><span class="code"><?= e($s['roll_no']) ?></span></td>
                        <td><span class="fw-500 text-2"><?= e($s['course_code']) ?></span><div class="small-2 text-muted-2">Semester <?= (int) $s['semester'] ?>, section <?= e($s['section']) ?></div></td>
                        <td><?= e($s['guardian_name'] ?: '—') ?><div class="small-2 text-muted-2"><?= e($s['guardian_phone'] ?: ($s['parent_name'] ? 'Linked parent login' : '')) ?></div></td>
                        <td class="text-nowrap"><?= e(fdate($s['admission_date'])) ?></td>
                        <td><?= badge($s['status']) ?></td>
                        <td>
                            <div class="row-actions">
                                <a class="btn-icon primary" href="<?= e(url('student_view.php?id=' . $s['id'])) ?>" title="View profile" aria-label="View <?= e($s['name']) ?>"><i class="bi bi-eye"></i></a>
                                <?php if ($canEdit): ?>
                                    <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#studentModal" data-record="<?= rec($record) ?>" title="Edit" aria-label="Edit <?= e($s['name']) ?>"><i class="bi bi-pencil"></i></button>
                                    <form method="post" data-confirm="Delete <?= e($s['name']) ?>?" data-confirm-text="Attendance, marks, fees, submissions and the login account will be removed permanently.">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                                        <button class="btn-icon danger" type="submit" title="Delete" aria-label="Delete <?= e($s['name']) ?>"><i class="bi bi-trash3"></i></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pager($p) ?>
    <?php endif; ?>
</div>

<?php if ($canEdit): ?>
<div class="modal fade crud-modal" id="studentModal" tabindex="-1" aria-hidden="true" data-title-add="Admit a student" data-title-edit="Edit student">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form class="modal-content" method="post" enctype="multipart/form-data">
            <div class="modal-header">
                <div><h5 class="modal-title">Admit a student</h5><p class="modal-subtitle" data-show-on="add">Creates the student record and a login for the student portal.</p><p class="modal-subtitle" data-show-on="edit" hidden>Changes apply to the student record and their portal login.</p></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="" data-reset="">
                <div class="form-section">Personal details</div>
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label">Full name<span class="req">*</span></label><input class="form-control" name="name" required maxlength="120"></div>
                    <div class="col-md-3"><label class="form-label">Gender</label><select class="form-select" name="gender"><?= opts_map(['male' => 'Male', 'female' => 'Female', 'other' => 'Other']) ?></select></div>
                    <div class="col-md-3"><label class="form-label">Date of birth</label><input class="form-control" type="date" name="dob" max="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-6"><label class="form-label">Email (login)<span class="req">*</span></label><input class="form-control" type="email" name="email" required></div>
                    <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="phone" inputmode="tel" maxlength="20"></div>
                    <div class="col-md-3"><label class="form-label">Blood group</label><select class="form-select" name="blood_group"><option value="">—</option><?= opts_map(array_combine($bg = ['A+', 'A-', 'B+', 'B-', 'O+', 'O-', 'AB+', 'AB-'], $bg)) ?></select></div>
                    <div class="col-12"><label class="form-label">Address</label><input class="form-control" name="address" maxlength="255"></div>
                </div>
                <div class="form-section mt-4">Enrolment</div>
                <div class="row g-3">
                    <div class="col-md-4"><label class="form-label">Course<span class="req">*</span></label><select class="form-select" name="course_id" required><option value="">Choose…</option><?= opts($courses, null, 'id', 'name') ?></select></div>
                    <div class="col-md-2"><label class="form-label">Semester<span class="req">*</span></label><select class="form-select" name="semester" required><?php for ($i = 1; $i <= 8; $i++): ?><option value="<?= $i ?>"><?= $i ?></option><?php endfor; ?></select></div>
                    <div class="col-md-2"><label class="form-label">Section</label><input class="form-control" name="section" value="A" maxlength="5"></div>
                    <div class="col-md-4"><label class="form-label">Status</label><select class="form-select" name="status"><?= opts_map(['active' => 'Active', 'graduated' => 'Graduated', 'suspended' => 'Suspended', 'dropped' => 'Dropped']) ?></select></div>
                    <div class="col-md-4"><label class="form-label">Roll number<span class="req">*</span></label><input class="form-control" name="roll_no" required maxlength="30"></div>
                    <div class="col-md-4"><label class="form-label">Admission number<span class="req">*</span></label><input class="form-control" name="admission_no" required maxlength="30"></div>
                    <div class="col-md-4"><label class="form-label">Admission date</label><input class="form-control" type="date" name="admission_date" value="<?= date('Y-m-d') ?>"></div>
                </div>
                <div class="form-section mt-4">Guardian and parent portal</div>
                <div class="row g-3">
                    <div class="col-md-4"><label class="form-label">Guardian name</label><input class="form-control" name="guardian_name" maxlength="120"></div>
                    <div class="col-md-4"><label class="form-label">Guardian phone</label><input class="form-control" name="guardian_phone" maxlength="20"></div>
                    <div class="col-md-4"><label class="form-label">Parent login</label><select class="form-select" name="parent_id"><option value="">Not linked</option><?= opts($parents) ?></select>
                        <div class="form-text">Create parent logins under <a href="<?= e(url('users.php')) ?>">User accounts</a>.</div></div>
                </div>
                <div class="form-section mt-4">Account</div>
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label">Password<span class="req" data-show-on="add">*</span></label>
                        <input class="form-control" type="password" name="password" autocomplete="new-password" data-required-on-add minlength="8">
                        <div class="form-text" data-show-on="edit">Leave blank to keep the current password.</div>
                        <div class="form-text" data-show-on="add">At least 8 characters with letters and numbers.</div></div>
                    <div class="col-md-6"><label class="form-label">Photo</label><input class="form-control" type="file" name="avatar" accept=".jpg,.jpeg,.png,.webp"><div class="form-text">JPG, PNG or WebP, up to 2 MB.</div></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save student</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="promoteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header"><div><h5 class="modal-title">Promote a class</h5><p class="modal-subtitle">Every active student in the class moves to the next semester. Students in the final semester are marked as graduated.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="promote">
                <div class="row g-3">
                    <div class="col-7"><label class="form-label">Course</label><select class="form-select" name="course_id" required><?= opts($courses, null, 'id', 'name') ?></select></div>
                    <div class="col-5"><label class="form-label">Current semester</label><select class="form-select" name="semester" required><?php for ($i = 1; $i <= 8; $i++): ?><option value="<?= $i ?>"><?= $i ?></option><?php endfor; ?></select></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Promote students</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
