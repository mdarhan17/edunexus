<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$canPost = is_role('admin', 'faculty', 'accountant');
$AUD = ['all' => 'Everyone', 'student' => 'Students', 'parent' => 'Parents', 'faculty' => 'Faculty', 'accountant' => 'Accounts staff'];
$PRI = ['normal' => 'Normal', 'important' => 'Important', 'urgent' => 'Urgent'];
$allowedAud = is_role('admin') ? $AUD : array_intersect_key($AUD, array_flip(['all', 'student', 'parent']));
$FILE_TYPES = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'xlsx', 'pptx'];

function can_edit_notice(array $n): bool
{
    return is_role('admin') || (int) $n['posted_by'] === uid();
}

if (is_post()) {
    verify_csrf();
    if (!$canPost) deny();
    try {
        if (post('action') === 'save') {
            $id = post_int('id');
            $existing = $id ? row('SELECT * FROM notices WHERE id = ?', [$id]) : null;
            need(!$id || ($existing && can_edit_notice($existing)), 'You can only edit notices you posted.');
            $title = post('title');
            need($title !== '' && mb_strlen($title) <= 160, 'Enter a title of up to 160 characters.');
            need(post('body') !== '', 'Write the notice text.');
            $aud = one_of(post('audience'), array_keys($allowedAud), 'audience');
            $pri = one_of(post('priority'), array_keys($PRI), 'priority');
            $pub = post('publish_date') ?: date('Y-m-d');
            $exp = post('expiry_date') ?: null;
            need(valid_date($pub), 'Enter a valid publish date.');
            need($exp === null || (valid_date($exp) && $exp >= $pub), 'The expiry date must be on or after the publish date.');
            $file = upload('attachment', 'notices', $FILE_TYPES);
            if ($existing) {
                q('UPDATE notices SET title = ?, body = ?, audience = ?, priority = ?, publish_date = ?, expiry_date = ? WHERE id = ?', [$title, post('body'), $aud, $pri, $pub, $exp, $id]);
                if ($file) {
                    delete_upload($existing['attachment']);
                    q('UPDATE notices SET attachment = ?, attachment_name = ? WHERE id = ?', [$file['path'], $file['name'], $id]);
                }
                flash('success', 'Notice updated.');
            } else {
                q('INSERT INTO notices (title, body, audience, priority, attachment, attachment_name, posted_by, publish_date, expiry_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$title, post('body'), $aud, $pri, $file['path'] ?? null, $file['name'] ?? null, uid(), $pub, $exp]);
                if ($pub <= date('Y-m-d')) {
                    $ids = $aud === 'all' ? rows("SELECT id FROM users WHERE status = 'active' AND id <> ?", [uid()])
                        : rows("SELECT id FROM users WHERE status = 'active' AND role = ? AND id <> ?", [$aud, uid()]);
                    notify(array_column($ids, 'id'), ($pri === 'urgent' ? 'Urgent: ' : 'New notice: ') . $title, mb_strimwidth(post('body'), 0, 160, '…'), 'notices.php', 'megaphone');
                }
                flash('success', $pub > date('Y-m-d') ? 'Notice scheduled for ' . fdate($pub) . '.' : 'Notice published to ' . strtolower($AUD[$aud]) . '.');
            }
            log_activity('notice.save', "Saved notice: $title");
        } elseif (post('action') === 'delete') {
            $n = row('SELECT * FROM notices WHERE id = ?', [post_int('id')]);
            need($n && can_edit_notice($n), 'You can only delete notices you posted.');
            delete_upload($n['attachment']);
            q('DELETE FROM notices WHERE id = ?', [$n['id']]);
            log_activity('notice.delete', "Deleted notice: {$n['title']}");
            flash('success', 'Notice deleted.');
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    back('notices.php');
}

$where = ['1=1'];
$params = [];
if (!is_role('admin')) {
    $where[] = "((n.audience IN ('all', ?) AND n.publish_date <= CURDATE() AND (n.expiry_date IS NULL OR n.expiry_date >= CURDATE())) OR n.posted_by = ?)";
    array_push($params, role(), uid());
}
if ($q = get('q')) { $where[] = '(n.title LIKE ? OR n.body LIKE ?)'; array_push($params, "%$q%", "%$q%"); }
if (isset($PRI[get('priority')])) { $where[] = 'n.priority = ?'; $params[] = get('priority'); }
if (is_role('admin') && isset($AUD[get('audience')])) { $where[] = 'n.audience = ?'; $params[] = get('audience'); }
if (get('mine') === '1') { $where[] = 'n.posted_by = ?'; $params[] = uid(); }
$from = 'FROM notices n LEFT JOIN users u ON u.id = n.posted_by WHERE ' . implode(' AND ', $where);
$total = (int) val("SELECT COUNT(*) $from", $params);
$p = paginate($total, 10);
$list = rows("SELECT n.*, u.name AS poster, u.avatar AS poster_avatar, u.role AS poster_role $from
              ORDER BY (n.expiry_date IS NOT NULL AND n.expiry_date < CURDATE()), FIELD(n.priority, 'urgent', 'important', 'normal'), n.publish_date DESC, n.id DESC
              LIMIT {$p['per']} OFFSET {$p['offset']}", $params);

$pageTitle = 'Notice board';
$activeNav = 'notices';
require __DIR__ . '/includes/header.php';
echo page_head('Notice board', 'Announcements from the administration, departments and accounts office.',
    $canPost ? '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#noticeModal"><i class="bi bi-megaphone"></i>Post notice</button>' : '', ['Notice board' => null]);
?>
<div class="panel">
    <form class="filters auto-submit" method="get">
        <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Search notices"></div>
        <select class="form-select" name="priority" aria-label="Priority"><option value="">Any priority</option><?= opts_map($PRI, get('priority')) ?></select>
        <?php if (is_role('admin')): ?><select class="form-select" name="audience" aria-label="Audience"><option value="">Any audience</option><?= opts_map($AUD, get('audience')) ?></select><?php endif; ?>
        <?php if ($canPost): ?><select class="form-select" name="mine" aria-label="Author"><?= opts_map(['' => 'All notices', '1' => 'Posted by me'], get('mine')) ?></select><?php endif; ?>
        <?php if (get('q') || get('priority') || get('audience') || get('mine')): ?><a class="filter-reset" href="<?= e(url('notices.php')) ?>"><i class="bi bi-x-circle"></i>Clear filters</a><?php endif; ?>
    </form>
    <?php if (!$list): ?><?= empty_state('megaphone', 'No notices', get('q') ? 'No notice matches your search.' : 'Announcements will appear here.') ?><?php endif; ?>
    <?php foreach ($list as $n):
        $expired = $n['expiry_date'] && $n['expiry_date'] < date('Y-m-d');
        $scheduled = $n['publish_date'] > date('Y-m-d'); ?>
        <article class="notice <?= $n['priority'] !== 'normal' ? e($n['priority']) : '' ?>" <?= $expired ? 'style="opacity:.6"' : '' ?>>
            <div class="date-chip"><span><?= e(date('M', strtotime($n['publish_date']))) ?></span><strong><?= e(date('d', strtotime($n['publish_date']))) ?></strong></div>
            <div class="notice-body">
                <h3><?= e($n['title']) ?>
                    <?php if ($n['priority'] !== 'normal'): ?><?= badge($n['priority']) ?><?php endif; ?>
                    <?php if ($expired): ?><?= badge('inactive', 'Expired') ?><?php elseif ($scheduled): ?><?= badge('scheduled', 'Scheduled') ?><?php endif; ?></h3>
                <p class="notice-text"><?= e($n['body']) ?></p>
                <div class="notice-meta">
                    <span><?= avatar($n['poster'] ?? 'Office', $n['poster_avatar'], 'xs') ?><?= e($n['poster'] ?? 'Office') ?></span>
                    <span><i class="bi bi-people"></i>For <?= e(strtolower($AUD[$n['audience']])) ?></span>
                    <?php if ($n['expiry_date']): ?><span><i class="bi bi-calendar-x"></i><?= $expired ? 'Expired' : 'Until' ?> <?= e(fdate($n['expiry_date'], 'd M Y')) ?></span><?php endif; ?>
                    <?php if ($n['attachment']): ?><a href="<?= e(url('download.php?type=notice&id=' . $n['id'])) ?>"><i class="bi bi-paperclip"></i><?= e($n['attachment_name']) ?></a><?php endif; ?>
                </div>
            </div>
            <?php if ($canPost && can_edit_notice($n)): ?>
                <div class="row-actions align-self-start">
                    <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#noticeModal" data-record="<?= rec(['id' => $n['id'], 'title' => $n['title'], 'body' => $n['body'], 'audience' => $n['audience'], 'priority' => $n['priority'], 'publish_date' => $n['publish_date'], 'expiry_date' => $n['expiry_date']]) ?>" aria-label="Edit notice"><i class="bi bi-pencil"></i></button>
                    <form method="post" data-confirm="Delete this notice?" data-confirm-text="It disappears from every notice board immediately.">
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
                        <button class="btn-icon danger" type="submit" aria-label="Delete notice"><i class="bi bi-trash3"></i></button></form>
                </div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if ($list): ?><?= pager($p) ?><?php endif; ?>
</div>

<?php if ($canPost): ?>
<div class="modal fade crud-modal" id="noticeModal" tabindex="-1" aria-hidden="true" data-title-add="Post a notice" data-title-edit="Edit notice">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" method="post" enctype="multipart/form-data">
            <div class="modal-header"><div><h5 class="modal-title">Post a notice</h5><p class="modal-subtitle">Everyone in the chosen audience is notified when it is published.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="" data-reset="">
                <div class="row g-3">
                    <div class="col-12"><label class="form-label">Title<span class="req">*</span></label><input class="form-control" name="title" required maxlength="160"></div>
                    <div class="col-12"><label class="form-label">Notice<span class="req">*</span></label><textarea class="form-control" name="body" rows="6" required></textarea></div>
                    <div class="col-md-6"><label class="form-label">Audience</label><select class="form-select" name="audience"><?= opts_map($allowedAud, 'all') ?></select></div>
                    <div class="col-md-6"><label class="form-label">Priority</label><select class="form-select" name="priority"><?= opts_map($PRI, 'normal') ?></select></div>
                    <div class="col-md-6"><label class="form-label">Publish on</label><input class="form-control" type="date" name="publish_date" value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-6"><label class="form-label">Expires on <span class="text-muted-2 fw-500">(optional)</span></label><input class="form-control" type="date" name="expiry_date"></div>
                    <div class="col-12"><label class="form-label">Attachment</label><input class="form-control" type="file" name="attachment" accept=".<?= implode(',.', $FILE_TYPES) ?>"><div class="form-text">PDF, Word, Excel, PowerPoint or image, up to <?= MAX_UPLOAD_MB ?> MB.</div></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-send"></i>Publish notice</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
