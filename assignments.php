<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'faculty', 'student', 'parent');
$staff = is_role('admin', 'faculty');
$fac = my_faculty();
$FILE_TYPES = ['pdf', 'doc', 'docx', 'pptx', 'xlsx', 'zip', 'txt', 'jpg', 'jpeg', 'png'];

function can_manage_subject(array $subject): bool
{
    return is_role('admin') || (is_role('faculty') && (int) $subject['faculty_id'] === (int) (my_faculty()['id'] ?? 0));
}

if (is_post()) {
    verify_csrf();
    $action = post('action');
    try {
        if ($action === 'save') {
            if (!$staff) deny();
            $id = post_int('id');
            $existing = $id ? row('SELECT a.*, sb.faculty_id FROM assignments a JOIN subjects sb ON sb.id = a.subject_id WHERE a.id = ?', [$id]) : null;
            need(!$id || ($existing && can_manage_subject($existing)), 'You can only edit assignments for your own subjects.');
            $subject = row('SELECT sb.*, c.code AS course_code FROM subjects sb JOIN courses c ON c.id = sb.course_id WHERE sb.id = ?', [post_int('subject_id')]);
            need($subject && can_manage_subject($subject), 'Choose one of your subjects.');
            $title = post('title');
            need($title !== '' && mb_strlen($title) <= 160, 'Enter a title of up to 160 characters.');
            $due = str_replace('T', ' ', post('due_date'));
            $dt = DateTime::createFromFormat('Y-m-d H:i', substr($due, 0, 16));
            need((bool) $dt, 'Enter a valid due date and time.');
            need($id || $dt > new DateTime(), 'The due date must be in the future.');
            $max = post_int('max_marks');
            need($max >= 1 && $max <= 100, 'Maximum marks must be between 1 and 100.');
            $file = upload('attachment', 'assignments', $FILE_TYPES);
            if ($existing) {
                q('UPDATE assignments SET subject_id = ?, title = ?, description = ?, due_date = ?, max_marks = ? WHERE id = ?',
                    [$subject['id'], $title, post('description') ?: null, $dt->format('Y-m-d H:i:00'), $max, $id]);
                if ($file) {
                    delete_upload($existing['attachment']);
                    q('UPDATE assignments SET attachment = ?, attachment_name = ? WHERE id = ?', [$file['path'], $file['name'], $id]);
                } elseif (post('remove_attachment') === '1') {
                    delete_upload($existing['attachment']);
                    q('UPDATE assignments SET attachment = NULL, attachment_name = NULL WHERE id = ?', [$id]);
                }
                flash('success', "Saved changes to “{$title}”.");
            } else {
                q('INSERT INTO assignments (subject_id, title, description, due_date, max_marks, attachment, attachment_name, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$subject['id'], $title, post('description') ?: null, $dt->format('Y-m-d H:i:00'), $max, $file['path'] ?? null, $file['name'] ?? null, uid()]);
                $users = array_column(rows("SELECT user_id FROM students WHERE course_id = ? AND semester = ? AND status = 'active'", [$subject['course_id'], $subject['semester']]), 'user_id');
                notify($users, 'New assignment', "$title ({$subject['code']}) is due " . $dt->format('d M, g:i A') . '.', 'assignments.php', 'journal-plus');
                flash('success', "“{$title}” published to {$subject['course_code']} semester {$subject['semester']}.");
            }
            log_activity('assignment.save', "Saved assignment $title");
        } elseif ($action === 'delete') {
            if (!$staff) deny();
            $a = row('SELECT a.*, sb.faculty_id FROM assignments a JOIN subjects sb ON sb.id = a.subject_id WHERE a.id = ?', [post_int('id')]);
            need($a && can_manage_subject($a), 'You can only delete assignments for your own subjects.');
            foreach (rows('SELECT file_path FROM assignment_submissions WHERE assignment_id = ?', [$a['id']]) as $f) delete_upload($f['file_path']);
            delete_upload($a['attachment']);
            q('DELETE FROM assignments WHERE id = ?', [$a['id']]);
            log_activity('assignment.delete', "Deleted assignment {$a['title']}");
            flash('success', "“{$a['title']}” and its submissions were deleted.");
        } elseif ($action === 'submit') {
            if (!is_role('student')) deny('Only students can submit assignments.');
            $me = my_student();
            $a = row('SELECT a.*, sb.course_id, sb.semester, sb.faculty_id, sb.code FROM assignments a JOIN subjects sb ON sb.id = a.subject_id WHERE a.id = ?', [post_int('assignment_id')]);
            need($a && (int) $a['course_id'] === (int) $me['course_id'] && (int) $a['semester'] === (int) $me['semester'], 'That assignment is not for your class.');
            $prev = row('SELECT * FROM assignment_submissions WHERE assignment_id = ? AND student_id = ?', [$a['id'], $me['id']]);
            need(!$prev || $prev['status'] !== 'graded', 'This submission has already been graded and cannot be changed.');
            $file = upload('file', 'submissions', $FILE_TYPES);
            $notes = post('notes');
            need($file || $notes !== '' || ($prev && $prev['file_path']), 'Attach a file or write your answer before submitting.');
            $late = strtotime($a['due_date']) < time();
            if ($prev) {
                if ($file) delete_upload($prev['file_path']);
                q('UPDATE assignment_submissions SET file_path = ?, file_name = ?, notes = ?, submitted_at = NOW(), status = ? WHERE id = ?',
                    [$file['path'] ?? $prev['file_path'], $file['name'] ?? $prev['file_name'], $notes ?: null, $late ? 'late' : 'submitted', $prev['id']]);
            } else {
                q('INSERT INTO assignment_submissions (assignment_id, student_id, file_path, file_name, notes, submitted_at, status) VALUES (?, ?, ?, ?, ?, NOW(), ?)',
                    [$a['id'], $me['id'], $file['path'] ?? null, $file['name'] ?? null, $notes ?: null, $late ? 'late' : 'submitted']);
            }
            if ($a['faculty_id']) notify(val('SELECT user_id FROM faculty WHERE id = ?', [$a['faculty_id']]), 'New submission', user()['name'] . " submitted “{$a['title']}”" . ($late ? ' after the due date.' : '.'), 'assignment_view.php?id=' . $a['id'], 'journal-check');
            log_activity('assignment.submit', "Submitted {$a['title']}");
            flash($late ? 'warning' : 'success', $late ? 'Submitted after the due date. It is marked as late.' : ($prev ? 'Your submission has been updated.' : 'Assignment submitted.'));
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    back('assignments.php');
}

$pageTitle = 'Assignments';
$activeNav = 'assignments';

// ================================================================== STAFF
if ($staff) {
    $where = ['1=1'];
    $params = [];
    if ($fac) { $where[] = 'sb.faculty_id = ?'; $params[] = $fac['id']; }
    if ($sub = get_int('subject')) { $where[] = 'a.subject_id = ?'; $params[] = $sub; }
    if (get('status') === 'open') $where[] = 'a.due_date >= NOW()';
    if (get('status') === 'closed') $where[] = 'a.due_date < NOW()';
    if ($q = get('q')) { $where[] = 'a.title LIKE ?'; $params[] = "%$q%"; }
    $from = 'FROM assignments a JOIN subjects sb ON sb.id = a.subject_id JOIN courses c ON c.id = sb.course_id WHERE ' . implode(' AND ', $where);
    $total = (int) val("SELECT COUNT(*) $from", $params);
    $p = paginate($total, 12);
    $list = rows("SELECT a.*, sb.name AS subject_name, sb.code AS subject_code, sb.semester, c.code AS course_code,
                         (SELECT COUNT(*) FROM students s WHERE s.course_id = sb.course_id AND s.semester = sb.semester AND s.status = 'active') AS class_size,
                         (SELECT COUNT(*) FROM assignment_submissions sm WHERE sm.assignment_id = a.id) AS submitted,
                         (SELECT COUNT(*) FROM assignment_submissions sm WHERE sm.assignment_id = a.id AND sm.status <> 'graded') AS to_grade
                  $from ORDER BY (a.due_date < NOW()), CASE WHEN a.due_date >= NOW() THEN a.due_date END ASC, a.due_date DESC LIMIT {$p['per']} OFFSET {$p['offset']}", $params);
    $subjects = rows("SELECT sb.id, CONCAT(sb.code, ' ', sb.name, ' (', c.code, ' S', sb.semester, ')') AS name FROM subjects sb JOIN courses c ON c.id = sb.course_id"
        . ($fac ? ' WHERE sb.faculty_id = ' . (int) $fac['id'] : '') . ' ORDER BY c.code, sb.semester, sb.code');

    require __DIR__ . '/includes/header.php';
    echo page_head('Assignments', 'Publish coursework, collect submissions and grade them.',
        $subjects ? '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#assignmentModal"><i class="bi bi-journal-plus"></i>New assignment</button>' : '', ['Assignments' => null]);
    ?>
    <div class="panel">
        <form class="filters auto-submit" method="get">
            <div class="search-field"><i class="bi bi-search"></i><input class="form-control" type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Assignment title"></div>
            <select class="form-select" name="subject" aria-label="Subject"><option value="">All subjects</option><?= opts($subjects, get('subject')) ?></select>
            <select class="form-select" name="status" aria-label="Status"><option value="">Open and closed</option><?= opts_map(['open' => 'Open', 'closed' => 'Past due'], get('status')) ?></select>
            <button class="btn btn-outline" type="submit"><i class="bi bi-funnel"></i>Apply</button>
        </form>
        <?php if (!$list): ?><?= empty_state('journal-text', 'No assignments', 'Publish an assignment and students in the class are notified.') ?><?php else: ?>
        <div class="table-wrap"><table class="data-table">
            <thead><tr><th>Assignment</th><th>Subject</th><th>Due</th><th style="min-width:170px">Submissions</th><th class="text-end">To grade</th><th class="text-end">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($list as $a):
                $open = strtotime($a['due_date']) >= time();
                $hours = (strtotime($a['due_date']) - time()) / 3600; ?>
                <tr>
                    <td><a class="fw-600 text-2" href="<?= e(url('assignment_view.php?id=' . $a['id'])) ?>"><?= e($a['title']) ?></a>
                        <div class="small-2 text-muted-2"><?= (int) $a['max_marks'] ?> marks<?= $a['attachment'] ? ', <i class="bi bi-paperclip"></i> ' . e($a['attachment_name']) : '' ?></div></td>
                    <td><?= e($a['subject_code']) ?><div class="small-2 text-muted-2"><?= e($a['course_code']) ?> semester <?= (int) $a['semester'] ?></div></td>
                    <td class="text-nowrap"><?= e(fdate($a['due_date'], 'd M, g:i A')) ?><div class="small-2 <?= $open ? ($hours < 48 ? 'due-soon' : 'text-muted-2') : 'text-muted-2' ?>"><?= $open ? 'Open, ' . ($hours < 24 ? max(1, (int) $hours) . ' hrs left' : (int) ceil($hours / 24) . ' days left') : 'Closed' ?></div></td>
                    <td><?= meter_cell(pct($a['submitted'], $a['class_size'], 0), 'success') ?><div class="small-2 text-muted-2"><?= (int) $a['submitted'] ?> of <?= (int) $a['class_size'] ?> students</div></td>
                    <td class="num"><?= (int) $a['to_grade'] ? '<span class="pill pill-warning">' . (int) $a['to_grade'] . '</span>' : '<span class="text-muted-2">0</span>' ?></td>
                    <td><div class="row-actions">
                        <a class="btn btn-sm btn-soft" href="<?= e(url('assignment_view.php?id=' . $a['id'])) ?>"><i class="bi bi-journal-check"></i>Submissions</a>
                        <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#assignmentModal" data-record="<?= rec(['id' => $a['id'], 'subject_id' => $a['subject_id'], 'title' => $a['title'], 'description' => $a['description'], 'due_date' => $a['due_date'], 'max_marks' => $a['max_marks']]) ?>" aria-label="Edit"><i class="bi bi-pencil"></i></button>
                        <form method="post" data-confirm="Delete “<?= e($a['title']) ?>”?" data-confirm-text="All student submissions and grades for it are deleted too.">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                            <button class="btn-icon danger" type="submit" aria-label="Delete"><i class="bi bi-trash3"></i></button></form>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?= pager($p) ?>
        <?php endif; ?>
    </div>

    <div class="modal fade crud-modal" id="assignmentModal" tabindex="-1" aria-hidden="true" data-title-add="New assignment" data-title-edit="Edit assignment">
        <div class="modal-dialog modal-lg">
            <form class="modal-content" method="post" enctype="multipart/form-data">
                <div class="modal-header"><div><h5 class="modal-title">New assignment</h5><p class="modal-subtitle">Students in the class are notified when you publish.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="" data-reset="">
                    <div class="row g-3">
                        <div class="col-md-7"><label class="form-label">Subject<span class="req">*</span></label><select class="form-select" name="subject_id" required><option value="">Choose…</option><?= opts($subjects) ?></select></div>
                        <div class="col-md-5"><label class="form-label">Due date and time<span class="req">*</span></label><input class="form-control" type="datetime-local" name="due_date" required value="<?= date('Y-m-d\T23:59', strtotime('+7 days')) ?>"></div>
                        <div class="col-md-9"><label class="form-label">Title<span class="req">*</span></label><input class="form-control" name="title" required maxlength="160"></div>
                        <div class="col-md-3"><label class="form-label">Maximum marks</label><input class="form-control" type="number" name="max_marks" min="1" max="100" value="10" required></div>
                        <div class="col-12"><label class="form-label">Instructions</label><textarea class="form-control" name="description" rows="4" placeholder="What students should do, format, and how it will be assessed"></textarea></div>
                        <div class="col-12"><label class="form-label">Attachment</label><input class="form-control" type="file" name="attachment" accept=".<?= implode(',.', $FILE_TYPES) ?>">
                            <div class="form-text">PDF, Word, PowerPoint, Excel, ZIP, text or image, up to <?= MAX_UPLOAD_MB ?> MB.</div>
                            <div class="form-check mt-2" data-show-on="edit"><input class="form-check-input" type="checkbox" name="remove_attachment" value="1" id="rmAtt"><label class="form-check-label small" for="rmAtt">Remove the current attachment</label></div></div>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-send"></i>Publish</button></div>
            </form>
        </div>
    </div>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

// ================================================================== STUDENT / PARENT
$s = viewer_student();
if (!$s) deny('No student record is linked to this account.');
$isStudent = is_role('student');
$all = rows('SELECT a.*, sb.name AS subject_name, sb.code AS subject_code, u.name AS faculty_name,
                    sm.id AS sub_id, sm.status AS sub_status, sm.submitted_at, sm.marks, sm.feedback, sm.file_name, sm.notes
             FROM assignments a JOIN subjects sb ON sb.id = a.subject_id LEFT JOIN faculty f ON f.id = sb.faculty_id LEFT JOIN users u ON u.id = f.user_id
             LEFT JOIN assignment_submissions sm ON sm.assignment_id = a.id AND sm.student_id = ?
             WHERE sb.course_id = ? AND sb.semester = ? ORDER BY (a.due_date < NOW()), a.due_date', [$s['id'], $s['course_id'], $s['semester']]);
$state = function (array $a): string {
    if ($a['sub_status'] === 'graded') return 'graded';
    if ($a['sub_status']) return 'submitted';
    return strtotime($a['due_date']) < time() ? 'missing' : 'pending';
};
$counts = ['all' => count($all), 'pending' => 0, 'submitted' => 0, 'graded' => 0, 'missing' => 0];
foreach ($all as $a) $counts[$state($a)]++;
$filter = isset($counts[get('tab')]) ? get('tab') : 'all';
$list = $filter === 'all' ? $all : array_values(array_filter($all, fn($a) => $state($a) === $filter));
$subjects = rows('SELECT id, name FROM subjects WHERE course_id = ? AND semester = ? ORDER BY code', [$s['course_id'], $s['semester']]);
if ($sub = get_int('subject')) $list = array_values(array_filter($list, fn($a) => (int) $a['subject_id'] === $sub));

require __DIR__ . '/includes/header.php';
echo page_head('Assignments', $isStudent ? 'Coursework for your subjects. You can resubmit until your work is graded.' : "Coursework status for {$s['name']}.", '', ['Assignments' => null]);
?>
<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
    <?= tabs(['all' => ['All', null, $counts['all']], 'pending' => ['To do', null, $counts['pending']], 'submitted' => ['Submitted', null, $counts['submitted']], 'graded' => ['Graded', null, $counts['graded']], 'missing' => ['Missed', null, $counts['missing']]], $filter) ?>
    <form method="get" class="auto-submit"><input type="hidden" name="tab" value="<?= e($filter) ?>"><select class="form-select" name="subject" aria-label="Subject"><option value="">All subjects</option><?= opts($subjects, get('subject')) ?></select></form>
</div>
<div class="panel">
    <?php if (!$list): ?><?= empty_state('journal-check', 'Nothing here', $filter === 'pending' ? 'You have no assignments to do right now.' : 'No assignments match this view.') ?><?php endif; ?>
    <?php foreach ($list as $a):
        $st = $state($a);
        $hours = (strtotime($a['due_date']) - time()) / 3600; ?>
        <div class="asg">
            <div class="mw-0">
                <div class="d-flex align-items-center gap-2 flex-wrap"><h4><?= e($a['title']) ?></h4><?= badge($st === 'submitted' && $a['sub_status'] === 'late' ? 'late' : $st, ['pending' => 'To do', 'submitted' => 'Submitted', 'graded' => 'Graded', 'missing' => 'Missed'][$st] . ($a['sub_status'] === 'late' ? ' late' : '')) ?></div>
                <p><?= e($a['subject_code']) ?> <?= e($a['subject_name']) ?>, <?= e($a['faculty_name'] ?? '') ?></p>
                <?php if ($a['description']): ?><p class="mt-2 text-2" style="max-width:80ch"><?= nl2br(e($a['description'])) ?></p><?php endif; ?>
                <div class="asg-meta">
                    <span class="<?= $st === 'pending' && $hours < 48 ? 'due-soon' : ($st === 'missing' ? 'overdue' : '') ?>"><i class="bi bi-calendar-event"></i>Due <?= e(fdate($a['due_date'], 'D, d M, g:i A')) ?><?= $st === 'pending' ? ' (' . ($hours < 24 ? max(1, (int) $hours) . ' hours left' : (int) ceil($hours / 24) . ' days left') . ')' : '' ?></span>
                    <span><i class="bi bi-award"></i><?= (int) $a['max_marks'] ?> marks</span>
                    <?php if ($a['attachment']): ?><a href="<?= e(url('download.php?type=assignment&id=' . $a['id'])) ?>"><i class="bi bi-paperclip"></i><?= e($a['attachment_name']) ?></a><?php endif; ?>
                    <?php if ($a['submitted_at']): ?><span><i class="bi bi-check2"></i>Submitted <?= e(fdate($a['submitted_at'], 'd M, g:i A')) ?></span><?php endif; ?>
                    <?php if ($a['file_name']): ?><a href="<?= e(url('download.php?type=submission&id=' . $a['sub_id'])) ?>"><i class="bi bi-file-earmark-arrow-down"></i><?= e($a['file_name']) ?></a><?php endif; ?>
                </div>
            </div>
            <div class="text-end">
                <?php if ($st === 'graded'): ?>
                    <div class="kpi-value" style="font-size:1.5rem"><?= e(rtrim(rtrim((string) $a['marks'], '0'), '.')) ?><small>/<?= (int) $a['max_marks'] ?></small></div>
                <?php elseif ($isStudent): ?>
                    <button class="btn <?= $st === 'submitted' ? 'btn-outline' : 'btn-primary' ?>" data-bs-toggle="modal" data-bs-target="#submitModal" data-record="<?= rec(['assignment_id' => $a['id'], 'title' => $a['title'], 'notes' => $a['notes'] ?? '', 'file_name' => $a['file_name'] ? 'Current file: ' . $a['file_name'] . '. Upload a new one to replace it.' : '']) ?>">
                        <i class="bi bi-<?= $st === 'submitted' ? 'arrow-repeat' : 'upload' ?>"></i><?= $st === 'submitted' ? 'Resubmit' : ($st === 'missing' ? 'Submit late' : 'Submit') ?></button>
                <?php endif; ?>
            </div>
            <?php if ($st === 'graded' && $a['feedback']): ?><div class="asg-feedback"><i class="bi bi-chat-left-quote me-1"></i><strong>Feedback:</strong> <?= e($a['feedback']) ?></div><?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($isStudent): ?>
<div class="modal fade crud-modal" id="submitModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="post" enctype="multipart/form-data">
            <div class="modal-header"><div><h5 class="modal-title">Submit assignment</h5><p class="modal-subtitle" data-text-from="title"></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="submit"><input type="hidden" name="assignment_id" value="">
                <div class="mb-3"><label class="form-label">Your answer or notes</label><textarea class="form-control" name="notes" rows="5" placeholder="Write your answer, or add notes for your teacher"></textarea></div>
                <label class="form-label">File</label>
                <input class="form-control" type="file" name="file" accept=".<?= implode(',.', $FILE_TYPES) ?>">
                <div class="form-text"><span data-text-from="file_name"></span> PDF, Word, PowerPoint, Excel, ZIP, text or image, up to <?= MAX_UPLOAD_MB ?> MB.</div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" data-loading="Uploading…"><i class="bi bi-send"></i>Submit</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
