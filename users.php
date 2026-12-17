<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin');

$managedRoles = ['admin' => 'Super Admin', 'accountant' => 'Accountant', 'parent' => 'Parent'];

if (is_post()) {
    verify_csrf();
    $action = post('action');
    try {
        $id = post_int('id');
        $target = $id ? row('SELECT * FROM users WHERE id = ?', [$id]) : null;
        if ($action === 'save') {
            $name = post('name');
            $email = strtolower(post('email'));
            $password = $_POST['password'] ?? '';
            need($name !== '', 'Enter a name.');
            need(valid_email($email), 'Enter a valid email address.');
            $status = one_of(post('status', 'active'), ['active', 'inactive'], 'status');
            if ($target) {
                need(isset($managedRoles[$target['role']]), 'Edit students and faculty from their own pages.');
                need(!($target['id'] == uid() && $status !== 'active'), 'You cannot deactivate your own account.');
                need($password === '' || strong_password($password), 'The new password needs at least 8 characters with letters and numbers.');
                q('UPDATE users SET name = ?, email = ?, phone = ?, status = ? WHERE id = ?', [$name, $email, post('phone') ?: null, $status, $id]);
                if ($password !== '') q('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
                flash('success', "Saved changes to $name.");
            } else {
                $role = one_of(post('role'), array_keys($managedRoles), 'role');
                need(strong_password($password), 'Set a password of at least 8 characters with letters and numbers.');
                q('INSERT INTO users (name, email, password, role, phone, status) VALUES (?, ?, ?, ?, ?, ?)',
                    [$name, $email, password_hash($password, PASSWORD_DEFAULT), $role, post('phone') ?: null, $status]);
                $newId = last_id();
                if ($role === 'parent' && !empty($_POST['children']) && is_array($_POST['children'])) {
                    $kids = array_map('intval', $_POST['children']);
                    q('UPDATE students SET parent_id = ? WHERE id IN (' . in_marks($kids) . ')', array_merge([$newId], $kids));
                }
                flash('success', "{$managedRoles[$role]} account created for $name.");
            }
            log_activity('user.save', "Saved user $email");
        } elseif ($action === 'toggle') {
            need((bool) $target, 'That account no longer exists.');
            need($target['id'] != uid(), 'You cannot deactivate your own account.');
            $new = $target['status'] === 'active' ? 'inactive' : 'active';
            q('UPDATE users SET status = ? WHERE id = ?', [$new, $id]);
            log_activity('user.status', "Set {$target['email']} to $new");
            flash('success', "{$target['name']} is now " . ($new === 'active' ? 'active and can sign in.' : 'inactive and cannot sign in.'));
        } elseif ($action === 'reset') {
            need((bool) $target, 'That account no longer exists.');
            $pw = $_POST['new_password'] ?? '';
            need(strong_password($pw), 'The password needs at least 8 characters with letters and numbers.');
            q('UPDATE users SET password = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
            q('DELETE FROM login_attempts WHERE email = ?', [$target['email']]);
            notify($id, 'Password changed', 'An administrator reset your password. Contact the office if this was unexpected.', 'profile.php', 'key');
            log_activity('user.reset', "Reset password for {$target['email']}");
            flash('success', "Password reset for {$target['name']}. Share it with them securely.");
        } elseif ($action === 'delete') {
            need((bool) $target, 'That account no longer exists.');
            need($target['id'] != uid(), 'You cannot delete your own account.');
            if ($target['role'] === 'admin') need((int) val("SELECT COUNT(*) FROM users WHERE role = 'admin'") > 1, 'At least one Super Admin account must remain.');
            q('DELETE FROM users WHERE id = ?', [$id]);
            delete_upload($target['avatar'], true);
            log_activity('user.delete', "Deleted user {$target['email']}");
            flash('success', "{$target['name']}'s account was deleted.");
        } elseif ($action === 'link') {
            need($target && $target['role'] === 'parent', 'Choose a parent account.');
            q('UPDATE students SET parent_id = NULL WHERE parent_id = ?', [$id]);
            $kids = array_map('intval', (array) ($_POST['children'] ?? []));
            if ($kids) q('UPDATE students SET parent_id = ? WHERE id IN (' . in_marks($kids) . ')', array_merge([$id], $kids));
            flash('success', 'Linked ' . count($kids) . ' ' . (count($kids) === 1 ? 'student' : 'students') . " to {$target['name']}.");
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    back('users.php');
}

$where = ['1=1'];
$params = [];
if ($q = get('q')) { $where[] = '(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)'; array_push($params, "%$q%", "%$q%", "%$q%"); }
if (in_array(get('role'), ROLES, true)) { $where[] = 'u.role = ?'; $params[] = get('role'); }
if (in_array(get('status'), ['active', 'inactive'], true)) { $where[] = 'u.status = ?'; $params[] = get('status'); }
$from = 'FROM users u WHERE ' . implode(' AND ', $where);
$total = (int) val("SELECT COUNT(*) $from", $params);
$p = paginate($total, 15);
$list = rows("SELECT u.*, (SELECT GROUP_CONCAT(su.name ORDER BY su.name SEPARATOR ', ') FROM students s JOIN users su ON su.id = s.user_id WHERE s.parent_id = u.id) AS children,
                     (SELECT GROUP_CONCAT(s.id) FROM students s WHERE s.parent_id = u.id) AS child_ids,
                     (SELECT s.id FROM students s WHERE s.user_id = u.id) AS student_id
              $from ORDER BY " . sort_sql(['name' => 'u.name', 'role' => 'u.role', 'login' => 'u.last_login', 'created' => 'u.created_at'], 'name') .
    " LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
$counts = [];
foreach (rows('SELECT role, COUNT(*) AS n FROM users GROUP BY role') as $r) $counts[$r['role']] = (int) $r['n'];
$students = rows("SELECT s.id, CONCAT(u.name, ' (', s.roll_no, ')') AS name FROM students s JOIN users u ON u.id = s.user_id ORDER BY u.name");

$pageTitle = 'User accounts';
$activeNav = 'users';
require __DIR__ . '/includes/header.php';
echo page_head('User accounts', 'Every login in the system. Create admin, accountant and parent accounts here.',
    '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#userModal"><i class="bi bi-person-plus"></i>New account</button>', ['User accounts' => null]);
?>
<div class="kpis kpis-5 mb-4">
    <?php foreach (ROLES as $r): $m = role_meta($r); ?>
        <a class="kpi" href="<?= e(qs(['role' => $r, 'page' => null])) ?>"><div class="kpi-label"><i class="bi bi-<?= e($m['icon']) ?>"></i><?= e(['admin' => 'Super Admins', 'faculty' => 'Faculty', 'student' => 'Students', 'accountant' => 'Accountants', 'parent' => 'Parents'][$r]) ?></div><div class="kpi-value"><?= $counts[$r] ?? 0 ?></div></a>
    <?php endforeach; ?>
</div>
<div class="panel">
    <form class="filters auto-submit" method="get">
        <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Name, email or phone"></div>
        <select class="form-select" name="role" aria-label="Role"><option value="">All roles</option><?php foreach (ROLES as $r): ?><option value="<?= $r ?>"<?= get('role') === $r ? ' selected' : '' ?>><?= e(role_meta($r)['label']) ?></option><?php endforeach; ?></select>
        <select class="form-select" name="status" aria-label="Status"><option value="">Any status</option><?= opts_map(['active' => 'Active', 'inactive' => 'Inactive'], get('status')) ?></select>
        <button class="btn btn-outline" type="submit"><i class="bi bi-funnel"></i>Apply</button>
        <?php if (get('q') || get('role') || get('status')): ?><a class="filter-reset" href="<?= e(url('users.php')) ?>"><i class="bi bi-x-circle"></i>Clear filters</a><?php endif; ?>
    </form>
    <div class="table-wrap">
        <table class="data-table">
            <thead><tr><th><?= th_sort('name', 'User', 'name') ?></th><th><?= th_sort('role', 'Role', 'name') ?></th><th>Phone</th><th>Linked students</th><th><?= th_sort('login', 'Last sign-in', 'name') ?></th><th>Status</th><th class="text-end">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($list as $u): $self = (int) $u['id'] === uid(); ?>
                <tr>
                    <td><div class="cell-user"><?= avatar($u['name'], $u['avatar']) ?><div class="cu-text"><strong><?= e($u['name']) ?><?= $self ? ' <span class="pill pill-primary pill-plain ms-1">You</span>' : '' ?></strong><small><?= e($u['email']) ?></small></div></div></td>
                    <td><?= role_badge($u['role']) ?></td>
                    <td><?= e($u['phone'] ?: '—') ?></td>
                    <td class="small-2" style="max-width:220px"><?= $u['role'] === 'parent' ? e($u['children'] ?: 'None') : '<span class="text-muted-2">—</span>' ?></td>
                    <td class="text-nowrap"><?= $u['last_login'] ? e(ago($u['last_login'])) : '<span class="text-muted-2">Never</span>' ?></td>
                    <td><?= badge($u['status']) ?></td>
                    <td><div class="row-actions">
                        <?php if (isset($managedRoles[$u['role']])): ?>
                            <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#userModal" data-record="<?= rec(['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'phone' => $u['phone'], 'role' => $u['role'], 'status' => $u['status']]) ?>" title="Edit" aria-label="Edit"><i class="bi bi-pencil"></i></button>
                        <?php elseif ($u['role'] === 'student'): ?>
                            <a class="btn-icon primary" href="<?= e(url('student_view.php?id=' . $u['student_id'])) ?>" title="Student profile" aria-label="Student profile"><i class="bi bi-person-vcard"></i></a>
                        <?php else: ?>
                            <a class="btn-icon primary" href="<?= e(url('faculty.php?q=' . urlencode($u['email']))) ?>" title="Faculty record" aria-label="Faculty record"><i class="bi bi-person-vcard"></i></a>
                        <?php endif; ?>
                        <?php if ($u['role'] === 'parent'): ?>
                            <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#linkModal" data-record="<?= rec(['id' => $u['id'], 'name' => $u['name'], 'child_ids' => $u['child_ids']]) ?>" title="Link students" aria-label="Link students"><i class="bi bi-link-45deg"></i></button>
                        <?php endif; ?>
                        <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#resetModal" data-record="<?= rec(['id' => $u['id'], 'name' => $u['name']]) ?>" title="Reset password" aria-label="Reset password"><i class="bi bi-key"></i></button>
                        <?php if (!$self): ?>
                            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                <button class="btn-icon <?= $u['status'] === 'active' ? 'danger' : 'primary' ?>" type="submit" title="<?= $u['status'] === 'active' ? 'Deactivate' : 'Activate' ?>" aria-label="<?= $u['status'] === 'active' ? 'Deactivate' : 'Activate' ?>" data-no-spin="1"><i class="bi bi-<?= $u['status'] === 'active' ? 'pause-circle' : 'play-circle' ?>"></i></button></form>
                            <form method="post" data-confirm="Delete <?= e($u['name']) ?>?" data-confirm-text="<?= $u['role'] === 'student' ? 'The student record, attendance, marks and fees are deleted too.' : 'This sign-in is removed permanently.' ?>">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                                <button class="btn-icon danger" type="submit" title="Delete" aria-label="Delete"><i class="bi bi-trash3"></i></button></form>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pager($p) ?>
</div>

<div class="modal fade crud-modal" id="userModal" tabindex="-1" aria-hidden="true" data-title-add="New account" data-title-edit="Edit account">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header"><h5 class="modal-title">New account</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="" data-reset="">
                <div class="row g-3">
                    <div class="col-12" data-show-on="add"><label class="form-label">Role<span class="req">*</span></label><select class="form-select" name="role" id="newRole"><?= opts_map($managedRoles, 'parent') ?></select>
                        <div class="form-text">Students and faculty are created from their own pages so their academic records exist.</div></div>
                    <div class="col-12"><label class="form-label">Full name<span class="req">*</span></label><input class="form-control" name="name" required></div>
                    <div class="col-md-7"><label class="form-label">Email (login)<span class="req">*</span></label><input class="form-control" type="email" name="email" required></div>
                    <div class="col-md-5"><label class="form-label">Phone</label><input class="form-control" name="phone"></div>
                    <div class="col-md-7"><label class="form-label">Password<span class="req" data-show-on="add">*</span></label><input class="form-control" type="password" name="password" autocomplete="new-password" data-required-on-add minlength="8"><div class="form-text" data-show-on="edit">Leave blank to keep it.</div></div>
                    <div class="col-md-5"><label class="form-label">Status</label><select class="form-select" name="status"><?= opts_map(['active' => 'Active', 'inactive' => 'Inactive']) ?></select></div>
                    <div class="col-12" data-show-on="add" id="childPick"><label class="form-label">Link students (parents only)</label><select class="form-select" name="children[]" multiple size="5"><?= opts($students) ?></select><div class="form-text">Hold Ctrl (or Cmd) to choose more than one.</div></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save account</button></div>
        </form>
    </div>
</div>

<div class="modal fade crud-modal" id="resetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post">
            <div class="modal-header"><div><h5 class="modal-title">Reset password</h5><p class="modal-subtitle">For <strong data-text-from="name"></strong></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="">
                <label class="form-label">New password</label>
                <div class="input-group"><input class="form-control" type="text" name="new_password" id="genPass" required minlength="8" autocomplete="off">
                    <button class="btn btn-outline" type="button" id="genBtn"><i class="bi bi-shuffle"></i>Generate</button></div>
                <div class="form-text">At least 8 characters with letters and numbers. The user is notified that it changed.</div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Reset password</button></div>
        </form>
    </div>
</div>

<div class="modal fade crud-modal" id="linkModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header"><div><h5 class="modal-title">Link students</h5><p class="modal-subtitle">Students visible to <strong data-text-from="name"></strong> in the parent portal</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="link"><input type="hidden" name="id" value="">
                <select class="form-select" name="children[]" id="linkChildren" multiple size="10"><?= opts($students) ?></select>
                <div class="form-text">Hold Ctrl (or Cmd) to choose more than one. Deselect all to unlink.</div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save links</button></div>
        </form>
    </div>
</div>
<?php
script('
document.getElementById("genBtn").addEventListener("click", () => {
    const chars = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789";
    const arr = crypto.getRandomValues(new Uint32Array(10));
    let p = Array.from(arr, n => chars[n % chars.length]).join("");
    p = p.slice(0, 8) + "@" + (arr[0] % 90 + 10);
    document.getElementById("genPass").value = p;
});
const role = document.getElementById("newRole"), pick = document.getElementById("childPick");
role.addEventListener("change", () => { if (!pick.hidden || role.value === "parent") pick.style.display = role.value === "parent" ? "" : "none"; });
document.getElementById("linkModal").addEventListener("show.bs.modal", (e) => {
    const rec = JSON.parse(e.relatedTarget.dataset.record || "{}");
    const ids = String(rec.child_ids || "").split(",");
    Array.from(document.getElementById("linkChildren").options).forEach(o => o.selected = ids.includes(o.value));
});
');
require __DIR__ . '/includes/footer.php';
