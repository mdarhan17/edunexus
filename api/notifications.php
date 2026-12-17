<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

if (is_post()) {
    verify_csrf();
    if (post('action') === 'read_all') {
        q('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0', [uid()]);
        json_out(['ok' => true]);
    }
    json_out(['error' => 'Unknown action'], 400);
}

$items = rows('SELECT id, title, message, link, icon, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 8', [uid()]);
foreach ($items as &$n) {
    $n['is_read'] = (bool) $n['is_read'];
    $n['ago'] = ago($n['created_at']);
}
json_out(['unread' => unread_notifications(), 'items' => $items]);
