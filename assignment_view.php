<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'faculty');

$a = row('SELECT a.*, sb.name AS subject_name, sb.code AS subject_code, sb.course_id, sb.semester, sb.faculty_id, c.code AS course_code
          FROM assignments a JOIN subjects sb ON sb.id = a.subject_id JOIN courses c ON c.id = sb.course_id WHERE a.id = ?', [get_int('id', post_int('assignment_id'))]);
if (!$a) deny('That assignment does not exist.');
if (is_role('faculty') && (int) $a['faculty_id'] !== (int) (my_faculty()['id'] ?? 0)) deny('You can only review assignments for your own subjects.');

if (is_post()) {
    verify_csrf();
    try {
        if (post('action') === 'grade') {
            $sub = row('SELECT sm.*, s.user_id, s.parent_id FROM assignment_submissions sm JOIN students s ON s.id = sm.student_id WHERE sm.id = ? AND sm.assignment_id = ?',
                [post_int('submission_id'), $a['id']]);
            need((bool) $sub, 'That submission no longer exists.');
            $marks = post('marks');
            need(is_numeric($marks) && (float) $marks >= 0 && (float) $marks <= (float) $a['max_marks'], "Marks must be between 0 and {$a['max_marks']}.");
            q("UPDATE assignment_submissions SET marks = ?, feedback = ?, status = 'graded', graded_by = ?, graded_at = NOW() WHERE id = ?",
                [round((float) $marks * 2) / 2, post('feedback') ?: null, uid(), $sub['id']]);
            notify($sub['user_id'], 'Assignment graded', "“{$a['title']}”: " . rtrim(rtrim((string) round((float) $marks, 1), '0'), '.') . "/{$a['max_marks']}.", 'assignments.php?tab=graded', 'journal-check');
            log_activity('assignment.grade', "Graded submission for {$a['title']}");
            flash('success', 'Grade saved and the student notified.');
        } elseif (post('action') === 'reopen') {
            q("UPDATE assignment_submissions SET status = IF(submitted_at > ?, 'late', 'submitted'), marks = NULL, feedback = NULL, graded_by = NULL, graded_at = NULL
               WHERE id = ? AND assignment_id = ?", [$a['due_date'], post_int('submission_id'), $a['id']]);
            flash('success', 'Grade removed. The student can resubmit.');
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    redirect('assignment_view.php?id=' . $a['id'] . (get('filter') ? '&filter=' . urlencode(get('filter')) : ''));
}

$students = rows('SELECT s.id, s.roll_no, u.name, u.avatar, sm.id AS sub_id, sm.status, sm.submitted_at, sm.marks, sm.feedback, sm.notes, sm.file_name
                  FROM students s JOIN users u ON u.id = s.user_id
                  LEFT JOIN assignment_submissions sm ON sm.student_id = s.id AND sm.assignment_id = ?
                  WHERE s.course_id = ? AND s.semester = ? AND s.status = \'active\' ORDER BY s.roll_no', [$a['id'], $a['course_id'], $a['semester']]);
$c = ['all' => count($students), 'ungraded' => 0, 'graded' => 0, 'missing' => 0, 'late' => 0];
foreach ($students as $s) {
    if (!$s['status']) $c['missing']++;
    elseif ($s['status'] === 'graded') $c['graded']++;
    else $c['ungraded']++;
    if ($s['status'] === 'late') $c['late']++;
}
$filter = in_array(get('filter'), ['ungraded', 'graded', 'missing'], true) ? get('filter') : 'all';
$shown = array_filter($students, fn($s) => $filter === 'all' || ($filter === 'missing' && !$s['status']) || ($filter === 'graded' && $s['status'] === 'graded')
    || ($filter === 'ungraded' && $s['status'] && $s['status'] !== 'graded'));
$graded = array_filter($students, fn($s) => $s['status'] === 'graded');
$avg = $graded ? array_sum(array_column($graded, 'marks')) / count($graded) : null;
$open = strtotime($a['due_date']) >= time();

$pageTitle = $a['title'];
$activeNav = 'assignments';
require __DIR__ . '/includes/header.php';
echo page_head($a['title'], "{$a['subject_code']} {$a['subject_name']}, {$a['course_code']} semester {$a['semester']}. Due " . fdate($a['due_date'], 'D d M Y, g:i A') . '.',
    '<a class="btn btn-outline" href="' . e(url('assignments.php')) . '"><i class="bi bi-arrow-left"></i>All assignments</a>', ['Assignments' => 'assignments.php', 'Submissions' => null]);
?>
<div class="kpis mb-4">
    <div class="kpi"><div class="kpi-label"><i class="bi bi-inbox"></i>Submitted</div><div class="kpi-value"><?= $c['all'] - $c['missing'] ?><small>/<?= $c['all'] ?></small></div><div class="kpi-foot"><?= $c['late'] ?> late</div></div>
    <div class="kpi"><div class="kpi-label"><i class="bi bi-hourglass-split"></i>Waiting for a grade</div><div class="kpi-value"><?= $c['ungraded'] ?></div></div>
    <div class="kpi"><div class="kpi-label"><i class="bi bi-award"></i>Average mark</div><div class="kpi-value"><?= $avg !== null ? round($avg, 1) . '<small>/' . (int) $a['max_marks'] . '</small>' : '—' ?></div><div class="kpi-foot"><?= $c['graded'] ?> graded</div></div>
    <div class="kpi"><div class="kpi-label"><i class="bi bi-clock"></i>Status</div><div class="kpi-value" style="font-size:1.2rem;margin-top:.6rem"><?= $open ? badge('open', 'Accepting submissions') : badge('completed', 'Closed') ?></div></div>
</div>

<div class="row grid-gap">
    <div class="col-xl-4">
        <div class="panel">
            <div class="panel-head"><h3 class="panel-title"><i class="bi bi-file-text"></i>Brief</h3></div>
            <div class="panel-body">
                <p class="text-2" style="white-space:pre-line"><?= e($a['description'] ?: 'No instructions were added.') ?></p>
                <dl class="facts mt-3">
                    <div><dt>Maximum marks</dt><dd><?= (int) $a['max_marks'] ?></dd></div>
                    <div><dt>Published</dt><dd><?= e(fdate($a['created_at'])) ?></dd></div>
                </dl>
                <?php if ($a['attachment']): ?><a class="btn btn-outline w-100 mt-3" href="<?= e(url('download.php?type=assignment&id=' . $a['id'])) ?>"><i class="bi bi-paperclip"></i><?= e($a['attachment_name']) ?></a><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-8">
        <div class="panel">
            <div class="panel-head">
                <?= tabs(['all' => ['Everyone', null, $c['all']], 'ungraded' => ['To grade', null, $c['ungraded']], 'graded' => ['Graded', null, $c['graded']], 'missing' => ['Not submitted', null, $c['missing']]], $filter, 'filter') ?>
            </div>
            <?php if (!$shown): ?><?= empty_state('inbox', 'No students in this view') ?><?php endif; ?>
            <?php foreach ($shown as $s): ?>
                <div class="list-row align-items-start">
                    <?= avatar($s['name'], $s['avatar'], 'sm') ?>
                    <div class="list-main">
                        <div class="d-flex align-items-center gap-2 flex-wrap"><span class="list-title"><?= e($s['name']) ?></span><span class="small-2 text-muted-2"><?= e($s['roll_no']) ?></span>
                            <?= $s['status'] ? badge($s['status'] === 'graded' ? 'graded' : $s['status'], $s['status'] === 'late' ? 'Late' : null) : badge($open ? 'pending' : 'missing', $open ? 'Not yet' : 'Missing') ?></div>
                        <?php if ($s['status']): ?>
                            <div class="small-2 text-muted-2 mt-1">Submitted <?= e(fdate($s['submitted_at'], 'd M, g:i A')) ?></div>
                            <?php if ($s['notes']): ?><p class="small text-2 mt-2 mb-1" style="white-space:pre-line;max-width:70ch"><?= e(mb_strimwidth($s['notes'], 0, 400, '…')) ?></p><?php endif; ?>
                            <?php if ($s['file_name']): ?><a class="small" href="<?= e(url('download.php?type=submission&id=' . $s['sub_id'])) ?>"><i class="bi bi-file-earmark-arrow-down"></i> <?= e($s['file_name']) ?></a><?php endif; ?>
                            <?php if ($s['feedback']): ?><div class="asg-feedback mt-2"><strong>Feedback:</strong> <?= e($s['feedback']) ?></div><?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <div class="list-end d-flex align-items-center gap-2">
                        <?php if ($s['status'] === 'graded'): ?>
                            <strong class="num text-2" style="font-size:1rem"><?= e(rtrim(rtrim((string) $s['marks'], '0'), '.')) ?>/<?= (int) $a['max_marks'] ?></strong>
                            <button class="btn-icon primary" data-bs-toggle="modal" data-bs-target="#gradeModal" data-record="<?= rec(['submission_id' => $s['sub_id'], 'name' => $s['name'], 'marks' => (float) $s['marks'], 'feedback' => $s['feedback'] ?? '']) ?>" aria-label="Edit grade"><i class="bi bi-pencil"></i></button>
                            <form method="post" data-confirm="Remove this grade?" data-confirm-text="The student will be able to resubmit." data-confirm-button="Remove grade">
                                <?= csrf_field() ?><input type="hidden" name="action" value="reopen"><input type="hidden" name="submission_id" value="<?= (int) $s['sub_id'] ?>">
                                <button class="btn-icon danger" type="submit" aria-label="Remove grade"><i class="bi bi-arrow-counterclockwise"></i></button></form>
                        <?php elseif ($s['status']): ?>
                            <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#gradeModal" data-record="<?= rec(['submission_id' => $s['sub_id'], 'name' => $s['name'], 'marks' => '', 'feedback' => '']) ?>"><i class="bi bi-check2-square"></i>Grade</button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="modal fade crud-modal" id="gradeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post">
            <div class="modal-header"><div><h5 class="modal-title">Grade submission</h5><p class="modal-subtitle" data-text-from="name"></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="grade"><input type="hidden" name="submission_id" value="">
                <div class="mb-3"><label class="form-label">Marks (out of <?= (int) $a['max_marks'] ?>)</label><input class="form-control" type="number" step="0.5" min="0" max="<?= (int) $a['max_marks'] ?>" name="marks" required></div>
                <label class="form-label">Feedback for the student</label><textarea class="form-control" name="feedback" rows="4" placeholder="What went well and what to improve"></textarea>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save grade</button></div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
