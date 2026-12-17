<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$TYPES = ['sick' => 'Sick', 'casual' => 'Casual', 'personal' => 'Personal', 'emergency' => 'Emergency', 'other' => 'Other'];
$canReview = is_role('admin', 'faculty');
$canApply = !is_role('admin');
$kids = my_children();

/** User ids whose requests the current user owns (self, or children for parents). */
function own_leave_users(): array
{
    if (is_role('parent')) return array_map('intval', array_column(my_children(), 'user_id'));
    return [uid()];
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    try {
        if ($action === 'apply') {
            need($canApply, 'Administrators do not file leave requests here.');
            $target = uid();
            if (is_role('parent')) {
                $child = null;
                foreach ($kids as $k) if ((int) $k['id'] === post_int('child_id')) $child = $k;
                need((bool) $child, 'Choose your child.');
                $target = (int) $child['user_id'];
            }
            $type = one_of(post('leave_type'), array_keys($TYPES), 'leave type');
            $from = post('from_date');
            $to = post('to_date');
            need(valid_date($from) && valid_date($to), 'Enter the leave dates.');
            need($to >= $from, 'The end date cannot be before the start date.');
            need($from >= date('Y-m-d', strtotime('-7 days')), 'Leave can be applied up to 7 days after the fact.');
            need((strtotime($to) - strtotime($from)) / 86400 < 30, 'A single request can cover at most 30 days.');
            need(mb_strlen(post('reason')) >= 10, 'Describe the reason in a sentence or two.');
            need(!val("SELECT 1 FROM leave_requests WHERE user_id = ? AND status <> 'rejected' AND from_date <= ? AND to_date >= ?", [$target, $to, $from]),
                'There is already a leave request covering some of these dates.');
            q('INSERT INTO leave_requests (user_id, applied_by, leave_type, from_date, to_date, reason) VALUES (?, ?, ?, ?, ?, ?)',
                [$target, uid(), $type, $from, $to, post('reason')]);
            $who = (string) val('SELECT name FROM users WHERE id = ?', [$target]);
            $role = (string) val('SELECT role FROM users WHERE id = ?', [$target]);
            $period = fdate($from, 'd M') . ($to !== $from ? ' to ' . fdate($to, 'd M') : '');
            $reviewers = array_column(rows("SELECT id FROM users WHERE role = 'admin' AND status = 'active'"), 'id');
            if ($role === 'student') {
                $st = row('SELECT course_id, semester FROM students WHERE user_id = ?', [$target]);
                $reviewers = array_merge($reviewers, array_column(rows('SELECT DISTINCT f.user_id FROM subjects sb JOIN faculty f ON f.id = sb.faculty_id
                                                                     WHERE sb.course_id = ? AND sb.semester = ?', [$st['course_id'], $st['semester']]), 'user_id'));
            }
            notify($reviewers, 'New leave request', "$who applied for " . strtolower($TYPES[$type]) . " leave, $period.", 'leaves.php?tab=review', 'calendar2-week');
            log_activity('leave.apply', "Leave request for $who, $period");
            flash('success', 'Leave request submitted. You will be notified when it is reviewed.');
        } elseif ($action === 'cancel') {
            $l = row("SELECT * FROM leave_requests WHERE id = ? AND status = 'pending'", [post_int('id')]);
            need($l && in_array((int) $l['user_id'], own_leave_users(), true), 'Only your own pending requests can be withdrawn.');
            q('DELETE FROM leave_requests WHERE id = ?', [$l['id']]);
            flash('success', 'Leave request withdrawn.');
        } elseif ($action === 'review') {
            need($canReview, 'You cannot review leave requests.');
            $l = row('SELECT l.*, u.name, u.role FROM leave_requests l JOIN users u ON u.id = l.user_id WHERE l.id = ?', [post_int('id')]);
            need((bool) $l, 'That request no longer exists.');
            need(is_role('admin') || $l['role'] === 'student', 'Faculty can review student leave only.');
            need((int) $l['user_id'] !== uid(), 'You cannot review your own request.');
            $decision = one_of(post('decision'), ['approved', 'rejected'], 'decision');
            need($decision === 'approved' || post('review_note') !== '', 'Add a note explaining why the request is rejected.');
            q('UPDATE leave_requests SET status = ?, reviewed_by = ?, review_note = ?, reviewed_at = NOW() WHERE id = ?', [$decision, uid(), post('review_note') ?: null, $l['id']]);
            $period = fdate($l['from_date'], 'd M') . ($l['to_date'] !== $l['from_date'] ? ' to ' . fdate($l['to_date'], 'd M') : '');
            $msg = "Leave for $period was $decision" . (post('review_note') ? ': ' . post('review_note') : '.');
            $to = [$l['user_id'], $l['applied_by']];
            if ($l['role'] === 'student') $to[] = val('SELECT parent_id FROM students WHERE user_id = ?', [$l['user_id']]);
            notify($to, 'Leave ' . $decision, ($l['role'] === 'student' ? $l['name'] . ': ' : '') . $msg, 'leaves.php', $decision === 'approved' ? 'calendar2-check' : 'calendar2-x');
            log_activity('leave.' . $decision, "{$l['name']}, $period");
            flash('success', "{$l['name']}’s leave was $decision.");
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    back('leaves.php');
}

$tab = $canReview && (get('tab') === 'review' || !$canApply) ? 'review' : 'mine';
$listSql = 'SELECT l.*, u.name, u.avatar, u.role, ab.name AS applied_by_name, rv.name AS reviewer_name, DATEDIFF(l.to_date, l.from_date) + 1 AS days
            FROM leave_requests l JOIN users u ON u.id = l.user_id LEFT JOIN users ab ON ab.id = l.applied_by LEFT JOIN users rv ON rv.id = l.reviewed_by';
if ($tab === 'mine') {
    $ids = own_leave_users();
    $where = ['l.user_id IN (' . in_marks($ids) . ')'];
    $params = $ids;
} else {
    $where = ['l.user_id <> ?'];
    $params = [uid()];
    if (is_role('faculty')) $where[] = "u.role = 'student'";
    if (in_array(get('role'), ROLES, true) && is_role('admin')) { $where[] = 'u.role = ?'; $params[] = get('role'); }
    if ($q = get('q')) { $where[] = 'u.name LIKE ?'; $params[] = "%$q%"; }
}
$status = in_array(get('status'), ['pending', 'approved', 'rejected', 'all'], true) ? get('status') : ($tab === 'review' ? 'pending' : 'all');
if ($status !== 'all') { $where[] = 'l.status = ?'; $params[] = $status; }
$whereSql = implode(' AND ', $where);
$total = (int) val("SELECT COUNT(*) FROM leave_requests l JOIN users u ON u.id = l.user_id WHERE $whereSql", $params);
$p = paginate($total, 12);
$list = rows("$listSql WHERE $whereSql ORDER BY l.status = 'pending' DESC, l.from_date DESC LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
$pendingReview = $canReview ? (int) val("SELECT COUNT(*) FROM leave_requests l JOIN users u ON u.id = l.user_id WHERE l.status = 'pending' AND l.user_id <> ?" . (is_role('faculty') ? " AND u.role = 'student'" : ''), [uid()]) : 0;
$mineStats = $canApply ? row("SELECT COALESCE(SUM(status = 'pending'), 0) AS pending, COALESCE(SUM(status = 'approved'), 0) AS approved,
                                     COALESCE(SUM(CASE WHEN status = 'approved' AND YEAR(from_date) = YEAR(CURDATE()) THEN DATEDIFF(to_date, from_date) + 1 END), 0) AS days
                              FROM leave_requests WHERE user_id IN (" . in_marks(own_leave_users()) . ')', own_leave_users()) : null;

$pageTitle = 'Leave requests';
$activeNav = 'leaves';
require __DIR__ . '/includes/header.php';
$tabItems = [];
if ($canApply) $tabItems['mine'] = [is_role('parent') ? 'My children' : 'My requests', 'person'];
if ($canReview) $tabItems['review'] = ['To review', 'inbox', $pendingReview];
echo page_head('Leave requests', $tab === 'review' ? 'Approve or reject leave applications.' : (is_role('parent') ? 'Apply for leave on behalf of your child and follow the decision.' : 'Apply for leave and follow each decision.'),
    (count($tabItems) > 1 ? tabs($tabItems, $tab) : '') . ($canApply && ($kids || !is_role('parent')) ? '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#leaveModal"><i class="bi bi-calendar-plus"></i>Apply for leave</button>' : ''),
    ['Leave requests' => null]);
?>
<?php if ($tab === 'mine' && $mineStats): ?>
    <div class="kpis kpis-3 mb-4">
        <div class="kpi"><div class="kpi-label"><i class="bi bi-hourglass-split"></i>Waiting for decision</div><div class="kpi-value"><?= (int) $mineStats['pending'] ?></div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-calendar2-check"></i>Approved requests</div><div class="kpi-value"><?= (int) $mineStats['approved'] ?></div></div>
        <div class="kpi"><div class="kpi-label"><i class="bi bi-calendar3"></i>Days on leave this year</div><div class="kpi-value"><?= (int) $mineStats['days'] ?></div></div>
    </div>
<?php endif; ?>
<div class="panel">
    <form class="filters auto-submit" method="get">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <?php if ($tab === 'review'): ?><div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Applicant name"></div><?php endif; ?>
        <select class="form-select" name="status" aria-label="Status"><?= opts_map(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All requests'], $status) ?></select>
        <?php if ($tab === 'review' && is_role('admin')): ?><select class="form-select" name="role" aria-label="Role"><option value="">All applicants</option><?php foreach (['student', 'faculty', 'accountant'] as $r): ?><option value="<?= $r ?>"<?= get('role') === $r ? ' selected' : '' ?>><?= e(role_meta($r)['label']) ?>s</option><?php endforeach; ?></select><?php endif; ?>
    </form>
    <?php if (!$list): ?>
        <?= empty_state('calendar2-check', $tab === 'review' ? 'Nothing to review' : 'No leave requests', $tab === 'review' ? 'Requests matching this filter will appear here.' : 'Requests you submit appear here with their decision.') ?>
    <?php else: ?>
    <div class="table-wrap"><table class="data-table">
        <thead><tr><th>Applicant</th><th>Type</th><th>Dates</th><th>Reason</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($list as $l): ?>
            <tr>
                <td><div class="cell-user"><?= avatar($l['name'], $l['avatar'], 'sm') ?><div class="cu-text"><strong><?= e($l['name']) ?></strong><small><?= e(role_meta($l['role'])['label']) ?><?= $l['applied_by'] && (int) $l['applied_by'] !== (int) $l['user_id'] ? ', applied by ' . e($l['applied_by_name']) : '' ?></small></div></div></td>
                <td><?= e($TYPES[$l['leave_type']]) ?></td>
                <td class="text-nowrap"><?= e(fdate($l['from_date'], 'd M')) ?><?= $l['to_date'] !== $l['from_date'] ? ' – ' . e(fdate($l['to_date'], 'd M Y')) : e(fdate($l['from_date'], ' Y')) ?><div class="small-2 text-muted-2"><?= (int) $l['days'] ?> <?= (int) $l['days'] === 1 ? 'day' : 'days' ?>, applied <?= e(ago($l['created_at'])) ?></div></td>
                <td style="max-width:320px"><span class="d-block text-2" style="white-space:normal"><?= e($l['reason']) ?></span>
                    <?php if ($l['review_note'] || $l['reviewer_name']): ?><div class="small-2 text-muted-2 mt-1"><i class="bi bi-chat-left-text"></i> <?= e($l['reviewer_name'] ?? '') ?><?= $l['review_note'] ? ': ' . e($l['review_note']) : '' ?></div><?php endif; ?></td>
                <td><?= badge($l['status']) ?></td>
                <td><div class="row-actions">
                    <?php if ($tab === 'review' && $l['status'] === 'pending'): ?>
                        <button class="btn btn-sm btn-soft-success" data-bs-toggle="modal" data-bs-target="#reviewModal" data-record="<?= rec(['id' => $l['id'], 'decision' => 'approved', 'name' => $l['name'], 'summary' => $TYPES[$l['leave_type']] . ' leave, ' . fdate($l['from_date'], 'd M') . ($l['to_date'] !== $l['from_date'] ? ' to ' . fdate($l['to_date'], 'd M') : '')]) ?>"><i class="bi bi-check2"></i>Approve</button>
                        <button class="btn btn-sm btn-soft-danger" data-bs-toggle="modal" data-bs-target="#reviewModal" data-record="<?= rec(['id' => $l['id'], 'decision' => 'rejected', 'name' => $l['name'], 'summary' => $TYPES[$l['leave_type']] . ' leave, ' . fdate($l['from_date'], 'd M') . ($l['to_date'] !== $l['from_date'] ? ' to ' . fdate($l['to_date'], 'd M') : '')]) ?>"><i class="bi bi-x"></i>Reject</button>
                    <?php elseif ($tab === 'mine' && $l['status'] === 'pending'): ?>
                        <form method="post" data-confirm="Withdraw this request?" data-confirm-text="The request is removed and reviewers will no longer see it." data-confirm-button="Withdraw">
                            <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                            <button class="btn btn-sm btn-ghost" type="submit"><i class="bi bi-x-circle"></i>Withdraw</button></form>
                    <?php elseif ($l['reviewed_at']): ?>
                        <span class="small-2 text-muted-2">Reviewed <?= e(fdate($l['reviewed_at'], 'd M')) ?></span>
                    <?php endif; ?>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?= pager($p) ?>
    <?php endif; ?>
</div>

<?php if ($canApply): ?>
<div class="modal fade crud-modal" id="leaveModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header"><div><h5 class="modal-title">Apply for leave</h5><p class="modal-subtitle"><?= is_role('student') ? 'Your class faculty and the administrator will be notified.' : 'The administrator will be notified.' ?></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="apply">
                <div class="row g-3">
                    <?php if (is_role('parent')): ?><div class="col-12"><label class="form-label">Student</label><select class="form-select" name="child_id" required><?= opts($kids, current_child()['id'] ?? null) ?></select></div><?php endif; ?>
                    <div class="col-12"><label class="form-label">Leave type</label><select class="form-select" name="leave_type"><?= opts_map($TYPES, 'casual') ?></select></div>
                    <div class="col-6"><label class="form-label">From</label><input class="form-control" type="date" name="from_date" required min="<?= date('Y-m-d', strtotime('-7 days')) ?>" value="<?= date('Y-m-d', strtotime('+1 day')) ?>"></div>
                    <div class="col-6"><label class="form-label">To</label><input class="form-control" type="date" name="to_date" required min="<?= date('Y-m-d', strtotime('-7 days')) ?>" value="<?= date('Y-m-d', strtotime('+1 day')) ?>"></div>
                    <div class="col-12"><label class="form-label">Reason</label><textarea class="form-control" name="reason" rows="3" required minlength="10" maxlength="1000" placeholder="Briefly explain the reason for leave"></textarea></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-send"></i>Submit request</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php if ($canReview): ?>
<div class="modal fade crud-modal" id="reviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post">
            <div class="modal-header"><div><h5 class="modal-title">Review leave</h5><p class="modal-subtitle"><strong data-text-from="name"></strong>, <span data-text-from="summary"></span></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="review"><input type="hidden" name="id" value="">
                <label class="form-label">Decision</label>
                <select class="form-select mb-3" name="decision"><?= opts_map(['approved' => 'Approve', 'rejected' => 'Reject']) ?></select>
                <label class="form-label">Note to the applicant <span class="text-muted-2 fw-500">(required when rejecting)</span></label>
                <textarea class="form-control" name="review_note" rows="3" maxlength="255"></textarea>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save decision</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
