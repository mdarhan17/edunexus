<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$me = user();

if (is_post()) {
    verify_csrf();
    try {
        if (post('action') === 'profile') {
            $name = post('name');
            $email = strtolower(post('email'));
            need($name !== '' && mb_strlen($name) <= 120, 'Enter your name.');
            need(valid_email($email), 'Enter a valid email address.');
            $avatar = upload('avatar', 'avatars', ['jpg', 'jpeg', 'png', 'webp'], true, 2);
            q('UPDATE users SET name = ?, email = ?, phone = ? WHERE id = ?', [$name, $email, post('phone') ?: null, uid()]);
            if ($avatar) {
                delete_upload($me['avatar'], true);
                q('UPDATE users SET avatar = ? WHERE id = ?', [$avatar['path'], uid()]);
            } elseif (post('remove_avatar') === '1') {
                delete_upload($me['avatar'], true);
                q('UPDATE users SET avatar = NULL WHERE id = ?', [uid()]);
            }
            log_activity('profile.update', 'Updated own profile');
            flash('success', 'Your profile has been updated.');
        } elseif (post('action') === 'password') {
            $current = $_POST['current_password'] ?? '';
            $new = $_POST['new_password'] ?? '';
            $hash = val('SELECT password FROM users WHERE id = ?', [uid()]);
            need(password_verify($current, (string) $hash), 'Your current password is incorrect.');
            need(strong_password($new), 'The new password needs at least 8 characters with letters and numbers.');
            need($new === ($_POST['confirm_password'] ?? ''), 'The new passwords do not match.');
            need(!password_verify($new, (string) $hash), 'Choose a password different from the current one.');
            q('UPDATE users SET password = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), uid()]);
            session_regenerate_id(true);
            log_activity('profile.password', 'Changed password');
            flash('success', 'Your password has been changed.');
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    redirect('profile.php');
}

$extra = [];
if (is_role('student') && ($s = my_student())) {
    $extra = ['Roll number' => $s['roll_no'], 'Admission number' => $s['admission_no'], 'Course' => $s['course_name'], 'Semester' => 'Semester ' . $s['semester'] . ', section ' . $s['section'], 'Department' => $s['department_name']];
} elseif (is_role('faculty') && ($f = my_faculty())) {
    $extra = ['Employee code' => $f['employee_code'], 'Department' => $f['department_name'] ?? '—', 'Designation' => $f['designation'], 'Qualification' => $f['qualification'] ?: '—', 'Joined' => fdate($f['joining_date'])];
} elseif (is_role('parent')) {
    $extra = ['Linked students' => implode(', ', array_column(my_children(), 'name')) ?: 'None'];
}
$activity = rows('SELECT * FROM activity_logs WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 8', [uid()]);

$pageTitle = 'My profile';
$activeNav = '';
require __DIR__ . '/includes/header.php';
echo page_head('My profile', 'Your contact details, photo and password.', '', ['My profile' => null]);
?>
<div class="row grid-gap">
    <div class="col-xl-4">
        <div class="panel">
            <div class="panel-body text-center pt-4">
                <?= avatar($me['name'], $me['avatar'], 'xl') ?>
                <h2 class="h5 mt-3 mb-1"><?= e($me['name']) ?></h2>
                <div class="mb-3"><?= role_badge($me['role']) ?></div>
                <dl class="facts text-start mt-4">
                    <div><dt>Email</dt><dd><?= e($me['email']) ?></dd></div>
                    <div><dt>Phone</dt><dd><?= e($me['phone'] ?: '—') ?></dd></div>
                    <div><dt>Member since</dt><dd><?= e(fdate($me['created_at'])) ?></dd></div>
                    <div><dt>Last sign-in</dt><dd><?= e($me['last_login'] ? fdate($me['last_login'], 'd M Y, g:i A') : '—') ?></dd></div>
                    <?php foreach ($extra as $k => $v): ?><div><dt><?= e($k) ?></dt><dd><?= e($v) ?></dd></div><?php endforeach; ?>
                </dl>
                <?php if (is_role('student')): ?><a class="btn btn-outline w-100 mt-4" href="<?= e(url('student_view.php')) ?>"><i class="bi bi-person-vcard"></i>Full academic record</a><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-8">
        <form class="panel" method="post" enctype="multipart/form-data">
            <div class="panel-head"><h3 class="panel-title"><i class="bi bi-person"></i>Personal details</h3></div>
            <div class="panel-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="profile">
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label" for="pName">Full name</label><input class="form-control" id="pName" name="name" value="<?= e($me['name']) ?>" required></div>
                    <div class="col-md-6"><label class="form-label" for="pPhone">Phone</label><input class="form-control" id="pPhone" name="phone" value="<?= e($me['phone']) ?>"></div>
                    <div class="col-md-6"><label class="form-label" for="pEmail">Email (used to sign in)</label><input class="form-control" type="email" id="pEmail" name="email" value="<?= e($me['email']) ?>" required></div>
                    <div class="col-md-6"><label class="form-label" for="pAvatar">Photo</label><input class="form-control" type="file" id="pAvatar" name="avatar" accept=".jpg,.jpeg,.png,.webp">
                        <?php if ($me['avatar']): ?><div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="remove_avatar" value="1" id="rmAv"><label class="form-check-label small" for="rmAv">Remove current photo</label></div><?php else: ?><div class="form-text">JPG, PNG or WebP, up to 2 MB.</div><?php endif; ?></div>
                </div>
            </div>
            <div class="panel-foot d-flex justify-content-end"><button class="btn btn-primary" type="submit"><i class="bi bi-check2"></i>Save details</button></div>
        </form>

        <form class="panel" method="post" id="security">
            <div class="panel-head"><h3 class="panel-title"><i class="bi bi-shield-lock"></i>Change password</h3></div>
            <div class="panel-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="password">
                <div class="row g-3">
                    <div class="col-md-12"><label class="form-label" for="cur">Current password</label>
                        <div class="input-icon"><i class="bi bi-lock"></i><input class="form-control" type="password" id="cur" name="current_password" required autocomplete="current-password">
                            <button type="button" class="btn-icon toggle-pass" data-toggle-password="cur" aria-label="Show password"><i class="bi bi-eye"></i></button></div></div>
                    <div class="col-md-6"><label class="form-label" for="np">New password</label>
                        <div class="input-icon"><i class="bi bi-key"></i><input class="form-control" type="password" id="np" name="new_password" required minlength="8" autocomplete="new-password" data-strength="pwBar">
                            <button type="button" class="btn-icon toggle-pass" data-toggle-password="np" aria-label="Show password"><i class="bi bi-eye"></i></button></div>
                        <div class="strength" id="pwBar"><span></span></div><div class="form-text d-flex justify-content-between"><span>8+ characters with letters and numbers</span><span id="pwBarText"></span></div></div>
                    <div class="col-md-6"><label class="form-label" for="cp">Confirm new password</label>
                        <div class="input-icon"><i class="bi bi-key"></i><input class="form-control" type="password" id="cp" name="confirm_password" required autocomplete="new-password"></div></div>
                </div>
            </div>
            <div class="panel-foot d-flex justify-content-end"><button class="btn btn-primary" type="submit"><i class="bi bi-shield-check"></i>Update password</button></div>
        </form>

        <div class="panel">
            <div class="panel-head"><h3 class="panel-title"><i class="bi bi-clock-history"></i>Recent activity</h3></div>
            <?php if (!$activity): ?><?= empty_state('clock-history', 'No activity yet') ?><?php endif; ?>
            <?php foreach ($activity as $a): ?>
                <div class="list-row"><span class="icon-chip"><i class="bi bi-<?= str_starts_with($a['action'], 'login') ? 'box-arrow-in-right' : 'activity' ?>"></i></span>
                    <div class="list-main"><div class="list-title"><?= e($a['description'] ?: $a['action']) ?></div><div class="list-sub">From <?= e($a['ip'] ?: 'unknown') ?></div></div>
                    <div class="list-end"><?= e(ago($a['created_at'])) ?></div></div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
