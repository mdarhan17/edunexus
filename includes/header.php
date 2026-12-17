<?php
/** @var string $pageTitle  @var string $activeNav  @var bool $useCharts */
$hdrUser = user();
$pageTitle = $pageTitle ?? 'Dashboard';
$activeNav = $activeNav ?? '';
$hdrMeta = role_meta($hdrUser['role']);
$hdrCounts = nav_counts();
$hdrUnread = unread_notifications();
$hdrKids = is_role('parent') ? my_children() : [];
$hdrChild = is_role('parent') ? current_child() : null;
?><!doctype html>
<html lang="en" data-theme="light" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e($pageTitle) ?> | <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= e(asset('img/logo.svg')) ?>">
    <script>
        (function () {
            try {
                var t = localStorage.getItem('edx-theme') || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
                document.documentElement.setAttribute('data-theme', t);
                document.documentElement.setAttribute('data-bs-theme', t);
                if (localStorage.getItem('edx-sidebar') === 'collapsed') document.documentElement.classList.add('sidebar-collapsed');
            } catch (e) {}
        })();
    </script>
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="role-<?= e($hdrUser['role']) ?>">
<a class="skip-link" href="#main">Skip to content</a>
<div class="app">
    <aside class="sidebar" id="sidebar" aria-label="Main navigation">
        <div class="sidebar-brand">
            <a href="<?= e(url('dashboard.php')) ?>" class="brand">
                <img src="<?= e(asset('img/logo.svg')) ?>" alt="" class="brand-mark">
                <span class="brand-text"><strong><?= e(APP_NAME) ?></strong><small><?= e($hdrMeta['portal']) ?> portal</small></span>
            </a>
            <button class="sidebar-close d-lg-none" type="button" data-sidebar-close aria-label="Close menu"><i class="bi bi-x-lg"></i></button>
        </div>
        <nav class="sidebar-nav">
            <?php foreach (nav_sections() as [$hdrSection, $hdrItems]):
                $hdrVisible = array_filter($hdrItems, fn($i) => in_array($hdrUser['role'], $i[4], true));
                if (!$hdrVisible) continue; ?>
                <div class="nav-group">
                    <div class="nav-label"><?= e($hdrSection) ?></div>
                    <?php foreach ($hdrVisible as [$hdrKey, $hdrHref, $hdrLabel, $hdrIcon]): ?>
                        <a href="<?= e(url($hdrHref)) ?>" class="nav-item<?= $activeNav === $hdrKey ? ' active' : '' ?>" <?= $activeNav === $hdrKey ? 'aria-current="page"' : '' ?> data-tip="<?= e($hdrLabel) ?>">
                            <i class="bi bi-<?= e($hdrIcon) ?>"></i><span class="nav-text"><?= e($hdrLabel) ?></span>
                            <?php if (!empty($hdrCounts[$hdrKey])): ?><span class="nav-count"><?= (int) $hdrCounts[$hdrKey] ?></span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-foot">
            <a href="<?= e(url('profile.php')) ?>" class="sidebar-user">
                <?= avatar($hdrUser['name'], $hdrUser['avatar'], 'sm') ?>
                <span class="sidebar-user-text"><strong><?= e($hdrUser['name']) ?></strong><small><?= e($hdrMeta['label']) ?></small></span>
            </a>
        </div>
    </aside>
    <div class="sidebar-scrim" data-sidebar-close></div>

    <div class="main">
        <header class="topbar">
            <button class="icon-btn d-lg-none" type="button" data-sidebar-open aria-label="Open menu"><i class="bi bi-list"></i></button>
            <button class="icon-btn d-none d-lg-inline-grid" type="button" data-sidebar-collapse aria-label="Collapse sidebar" title="Collapse sidebar"><i class="bi bi-layout-sidebar"></i></button>

            <div class="global-search" role="search">
                <i class="bi bi-search"></i>
                <input type="search" id="globalSearch" placeholder="Search students, subjects, notices…" autocomplete="off" aria-label="Search">
                <kbd class="d-none d-md-inline">Ctrl K</kbd>
                <div class="search-panel" id="searchPanel" role="listbox"></div>
            </div>

            <div class="topbar-actions">
                <?php if ($hdrKids): ?>
                    <div class="dropdown">
                        <button class="child-switch" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <?= avatar($hdrChild['name'], $hdrChild['avatar'], 'xs') ?>
                            <span class="d-none d-md-inline"><?= e(explode(' ', $hdrChild['name'])[0]) ?></span><i class="bi bi-chevron-down"></i>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end">
                            <h6 class="dropdown-header">Viewing records for</h6>
                            <?php foreach ($hdrKids as $hdrK): ?>
                                <a class="dropdown-item d-flex align-items-center gap-2<?= (int) $hdrK['id'] === (int) $hdrChild['id'] ? ' active' : '' ?>" href="<?= e(qs(['child' => $hdrK['id']])) ?>">
                                    <?= avatar($hdrK['name'], $hdrK['avatar'], 'xs') ?>
                                    <span><?= e($hdrK['name']) ?><small class="d-block text-muted-2"><?= e($hdrK['course_code']) ?>, semester <?= (int) $hdrK['semester'] ?></small></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <button class="icon-btn" type="button" data-theme-toggle aria-label="Switch colour theme" title="Switch theme">
                    <i class="bi bi-moon-stars theme-icon-light"></i><i class="bi bi-sun theme-icon-dark"></i>
                </button>

                <div class="dropdown">
                    <button class="icon-btn" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notifications" id="notifToggle">
                        <i class="bi bi-bell"></i>
                        <span class="dot-count" id="notifCount" <?= $hdrUnread ? '' : 'hidden' ?>><?= $hdrUnread > 9 ? '9+' : $hdrUnread ?></span>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end notif-menu">
                        <div class="notif-head">
                            <strong>Notifications</strong>
                            <button type="button" class="link-btn" id="notifReadAll">Mark all as read</button>
                        </div>
                        <div class="notif-list" id="notifList"><div class="notif-empty">Loading…</div></div>
                        <a class="notif-foot" href="<?= e(url('notifications.php')) ?>">View all notifications</a>
                    </div>
                </div>

                <div class="dropdown">
                    <button class="profile-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <?= avatar($hdrUser['name'], $hdrUser['avatar'], 'sm') ?>
                        <span class="profile-meta d-none d-xl-flex"><strong><?= e($hdrUser['name']) ?></strong><small><?= e($hdrMeta['label']) ?></small></span>
                        <i class="bi bi-chevron-down d-none d-xl-inline"></i>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end profile-menu">
                        <div class="profile-menu-head">
                            <?= avatar($hdrUser['name'], $hdrUser['avatar']) ?>
                            <div><strong><?= e($hdrUser['name']) ?></strong><small><?= e($hdrUser['email']) ?></small></div>
                        </div>
                        <a class="dropdown-item" href="<?= e(url('profile.php')) ?>"><i class="bi bi-person"></i>My profile</a>
                        <a class="dropdown-item" href="<?= e(url('profile.php#security')) ?>"><i class="bi bi-key"></i>Change password</a>
                        <a class="dropdown-item" href="<?= e(url('notifications.php')) ?>"><i class="bi bi-bell"></i>Notifications</a>
                        <div class="dropdown-divider"></div>
                        <form method="post" action="<?= e(url('logout.php')) ?>">
                            <?= csrf_field() ?>
                            <button type="submit" class="dropdown-item text-danger-2"><i class="bi bi-box-arrow-right"></i>Sign out</button>
                        </form>
                    </div>
                </div>
            </div>
        </header>

        <main class="content" id="main" tabindex="-1">
