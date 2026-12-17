<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();

// Open a notification: mark it read, then follow its link (internal links only).
if ($open = get_int('open')) {
    $n = row('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [$open, uid()]);
    if ($n) {
        q('UPDATE notifications SET is_read = 1 WHERE id = ?', [$n['id']]);
        $link = (string) $n['link'];
        if ($link !== '' && preg_match('#^[a-z_]+\.php(\?[\w=&%.\-]*)?(\#[\w-]+)?$#i', $link)) redirect($link);
    }
    redirect('notifications.php');
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    if ($action === 'read_all') {
        q('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [uid()]);
        flash('success', 'All notifications marked as read.');
    } elseif ($action === 'delete') {
        q('DELETE FROM notifications WHERE id = ? AND user_id = ?', [post_int('id'), uid()]);
        flash('success', 'Notification removed.');
    } elseif ($action === 'clear_read') {
        $n = q('DELETE FROM notifications WHERE user_id = ? AND is_read = 1', [uid()])->rowCount();
        flash('success', "Removed $n read notifications.");
    }
    redirect('notifications.php' . qs(['page' => get('page')]));
}

$filter = get('filter') === 'unread' ? 'unread' : 'all';
$where = 'user_id = ?' . ($filter === 'unread' ? ' AND is_read = 0' : '');
$total = (int) val("SELECT COUNT(*) FROM notifications WHERE $where", [uid()]);
$p = paginate($total, 15);
$items = rows("SELECT * FROM notifications WHERE $where ORDER BY created_at DESC, id DESC LIMIT {$p['per']} OFFSET {$p['offset']}", [uid()]);
$unread = unread_notifications();

$pageTitle = 'Notifications';
$activeNav = '';
require __DIR__ . '/includes/header.php';

echo page_head('Notifications', 'Updates about your classes, marks, fees and requests.',
    '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="action" value="clear_read"><button class="btn btn-outline" type="submit"><i class="bi bi-trash3"></i>Clear read</button></form>'
    . '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="action" value="read_all"><button class="btn btn-primary" type="submit"' . ($unread ? '' : ' disabled') . '><i class="bi bi-check2-all"></i>Mark all as read</button></form>',
    ['Notifications' => null]);
?>
<div class="panel">
    <div class="panel-head">
        <?= tabs(['all' => ['All', null, null], 'unread' => ['Unread', null, $unread]], $filter, 'filter') ?>
    </div>
    <?php if (!$items): ?>
        <?= empty_state('bell-slash', $filter === 'unread' ? 'No unread notifications' : 'No notifications yet', 'New marks, notices, fee receipts and leave decisions will appear here.') ?>
    <?php else: ?>
        <div>
            <?php foreach ($items as $n): ?>
                <div class="list-row<?= $n['is_read'] ? '' : ' fw-500' ?>" style="<?= $n['is_read'] ? '' : 'background:color-mix(in srgb,var(--primary-soft) 50%,transparent)' ?>">
                    <span class="icon-chip"><i class="bi bi-<?= e($n['icon']) ?>"></i></span>
                    <a class="list-main" href="<?= e(url('notifications.php?open=' . $n['id'])) ?>" style="color:inherit">
                        <div class="list-title"><?= e($n['title']) ?><?= $n['is_read'] ? '' : ' <span class="pill pill-primary ms-1">New</span>' ?></div>
                        <div class="list-sub" style="white-space:normal"><?= e($n['message']) ?></div>
                    </a>
                    <div class="list-end"><?= e(ago($n['created_at'])) ?></div>
                    <form method="post" class="ms-1">
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
                        <button class="btn-icon danger" type="submit" aria-label="Remove notification" data-no-spin="1"><i class="bi bi-x-lg"></i></button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
        <?= pager($p) ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
