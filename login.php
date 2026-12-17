<?php
require __DIR__ . '/includes/bootstrap.php';

if (user()) redirect('dashboard.php');

$role = in_array(get('role'), ROLES, true) ? get('role') : 'admin';
$email = '';
$error = '';

if (is_post()) {
    verify_csrf();
    $role = in_array(post('role'), ROLES, true) ? post('role') : 'admin';
    $email = strtolower(post('email'));
    $password = $_POST['password'] ?? '';
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    $recent = (int) val('SELECT COUNT(*) FROM login_attempts WHERE (email = ? OR ip = ?) AND attempted_at > (NOW() - INTERVAL ? MINUTE)',
        [$email, $ip, LOGIN_LOCK_MINUTES]);

    if ($recent >= LOGIN_MAX_ATTEMPTS * 2 || (int) val('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > (NOW() - INTERVAL ? MINUTE)', [$email, LOGIN_LOCK_MINUTES]) >= LOGIN_MAX_ATTEMPTS) {
        $error = 'Too many failed attempts. Wait ' . LOGIN_LOCK_MINUTES . ' minutes before trying again.';
    } elseif (!valid_email($email) || $password === '') {
        $error = 'Enter your email address and password.';
    } else {
        $u = row('SELECT * FROM users WHERE email = ?', [$email]);
        if ($u && password_verify($password, $u['password']) && $u['role'] === $role) {
            if ($u['status'] !== 'active') {
                $error = 'This account is inactive. Contact the administrator.';
            } else {
                if (password_needs_rehash($u['password'], PASSWORD_DEFAULT)) {
                    q('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
                }
                q('DELETE FROM login_attempts WHERE email = ?', [$email]);
                login_user($u);
                log_activity('login', 'Signed in to the ' . role_meta($u['role'])['portal'] . ' portal');
                flash('success', 'Welcome back, ' . explode(' ', preg_replace('/^(Dr\.|Prof\.)\s+/', '', $u['name']))[0] . '.');
                redirect('dashboard.php');
            }
        } else {
            q('INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?, ?, NOW())', [$email, $ip]);
            $error = $u && password_verify($password, $u['password'])
                ? 'This account is not registered for the ' . role_meta($role)['portal'] . ' portal. Choose the ' . role_meta($u['role'])['label'] . ' tab.'
                : 'The email or password is incorrect.';
        }
    }
}

$demo = [
    'admin'      => ['admin@edunexus.edu', 'Admin@123'],
    'faculty'    => ['faculty@edunexus.edu', 'Faculty@123'],
    'student'    => ['student@edunexus.edu', 'Student@123'],
    'accountant' => ['accountant@edunexus.edu', 'Accountant@123'],
    'parent'     => ['parent@edunexus.edu', 'Parent@123'],
];
$roleCopy = [
    'admin'      => 'Manage the institution: people, academics, finance and reports.',
    'faculty'    => 'Take attendance, run assignments and enter marks for your subjects.',
    'student'    => 'Check your timetable, attendance, assignments, results and fees.',
    'accountant' => 'Collect fees, issue receipts and track outstanding dues.',
    'parent'     => 'Follow your child’s attendance, results, fees and notices.',
];
$flashes = take_flashes();
?><!doctype html>
<html lang="en" data-theme="light" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in | <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= e(asset('img/logo.svg')) ?>">
    <script>(function(){try{var t=localStorage.getItem('edx-theme')||(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light');document.documentElement.setAttribute('data-theme',t);document.documentElement.setAttribute('data-bs-theme',t);}catch(e){}})();</script>
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body>
<div class="auth">
    <section class="auth-aside" aria-hidden="true">
        <div class="brand">
            <img src="<?= e(asset('img/logo.svg')) ?>" alt="" class="brand-mark">
            <span class="brand-text"><strong><?= e(APP_NAME) ?></strong><small><?= e(INSTITUTION_NAME) ?></small></span>
        </div>
        <div class="auth-pitch">
            <h1>One place for every class, mark and fee receipt.</h1>
            <p>Attendance, timetables, examinations, assignments and accounts, shared with the people who need them and nobody else.</p>
            <div class="auth-roles">
                <div class="auth-role"><i class="bi bi-person-workspace"></i><div><strong>Faculty</strong><span>Mark a class register in under a minute.</span></div></div>
                <div class="auth-role"><i class="bi bi-mortarboard"></i><div><strong>Students</strong><span>Submit work and see marks the day they publish.</span></div></div>
                <div class="auth-role"><i class="bi bi-calculator"></i><div><strong>Accounts</strong><span>Receipts with invoice history and dues.</span></div></div>
                <div class="auth-role"><i class="bi bi-people"></i><div><strong>Parents</strong><span>Absence alerts and report cards for each child.</span></div></div>
            </div>
        </div>
        <div class="auth-foot"><?= e(INSTITUTION_ADDRESS) ?></div>
    </section>

    <main class="auth-main">
        <button class="icon-btn auth-theme" type="button" data-theme-toggle aria-label="Switch colour theme">
            <i class="bi bi-moon-stars theme-icon-light"></i><i class="bi bi-sun theme-icon-dark"></i>
        </button>
        <div class="auth-box">
            <div class="d-lg-none brand mb-4" style="color:var(--text)">
                <img src="<?= e(asset('img/logo.svg')) ?>" alt="" class="brand-mark">
                <span class="brand-text"><strong><?= e(APP_NAME) ?></strong></span>
            </div>
            <h2><?= e(role_meta($role)['portal']) ?> portal</h2>
            <p class="lead"><?= e($roleCopy[$role]) ?></p>

            <nav class="role-tabs" aria-label="Choose portal">
                <?php foreach (ROLES as $r): $m = role_meta($r); ?>
                    <a href="?role=<?= e($r) ?>" class="role-tab<?= $r === $role ? ' active' : '' ?>" <?= $r === $role ? 'aria-current="page"' : '' ?>>
                        <i class="bi bi-<?= e($m['icon']) ?>"></i><span><?= e($r === 'admin' ? 'Admin' : $m['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php if ($error): ?>
                <div class="callout danger mb-3" role="alert"><i class="bi bi-exclamation-octagon"></i><div><?= e($error) ?></div></div>
            <?php endif; ?>
            <?php foreach ($flashes as $f): ?>
                <div class="callout <?= $f['type'] === 'error' ? 'danger' : e($f['type']) ?> mb-3"><i class="bi bi-info-circle"></i><div><?= e($f['message']) ?></div></div>
            <?php endforeach; ?>

            <form method="post" novalidate autocomplete="on">
                <?= csrf_field() ?>
                <input type="hidden" name="role" value="<?= e($role) ?>">
                <div class="mb-3">
                    <label class="form-label" for="email">Email address</label>
                    <div class="input-icon">
                        <i class="bi bi-envelope"></i>
                        <input type="email" class="form-control" id="email" name="email" value="<?= e($email) ?>" placeholder="you@edunexus.edu" required autofocus>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="password">Password</label>
                    <div class="input-icon">
                        <i class="bi bi-lock"></i>
                        <input type="password" class="form-control" id="password" name="password" placeholder="Your password" required>
                        <button type="button" class="btn-icon toggle-pass" data-toggle-password="password" aria-label="Show password"><i class="bi bi-eye"></i></button>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary btn-lg w-100 mt-2" data-loading="Signing in…">Sign in to <?= e(role_meta($role)['portal']) ?></button>
            </form>

            <div class="demo">
                <div class="demo-head">Demo accounts <small>Select a row to fill the form</small></div>
                <?php foreach ($demo as $r => [$de, $dp]): ?>
                    <button type="button" class="demo-row" data-demo-role="<?= e($r) ?>" data-demo-email="<?= e($de) ?>" data-demo-pass="<?= e($dp) ?>">
                        <strong><i class="bi bi-<?= e(role_meta($r)['icon']) ?>"></i><?= e(role_meta($r)['label']) ?></strong>
                        <code><?= e($de) ?></code>
                        <i class="bi bi-arrow-return-left"></i>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>
    </main>
</div>
<div class="toast-stack" id="toastStack"></div>
<script>window.EDX = {base: <?= json_encode(BASE_URL) ?>, csrf: '', flashes: []};</script>
<script src="<?= e(asset('vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<script>
    document.querySelectorAll('[data-demo-role]').forEach(function (b) {
        b.addEventListener('click', function () {
            var role = b.dataset.demoRole;
            if (document.querySelector('input[name=role]').value !== role) {
                location.href = '?role=' + role + '&demo=1';
                return;
            }
            document.getElementById('email').value = b.dataset.demoEmail;
            document.getElementById('password').value = b.dataset.demoPass;
            document.getElementById('password').focus();
        });
    });
    if (new URLSearchParams(location.search).get('demo') === '1') {
        var row = document.querySelector('[data-demo-role="<?= e($role) ?>"]');
        if (row) row.click();
    }
</script>
</body>
</html>
