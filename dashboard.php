<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();

$pageTitle = 'Dashboard';
$activeNav = 'dashboard';
$useCharts = true;
$me = user();

require __DIR__ . '/includes/header.php';
require __DIR__ . '/dashboards/' . $me['role'] . '.php';
require __DIR__ . '/includes/footer.php';
