<?php
require __DIR__ . '/includes/bootstrap.php';

if (is_post() && user()) {
    verify_csrf();
    $role = role();
    log_activity('logout', 'Signed out');
    logout_user();
    session_start();
    flash('success', 'You have been signed out.');
    redirect('login.php?role=' . urlencode($role));
}
redirect(user() ? 'dashboard.php' : 'login.php');
