<?php
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'faculty', 'student', 'parent');
$canEdit = is_role('admin');

if (is_post()) {
    verify_csrf();
    if (!$canEdit) deny();
    try {
        if (post('action') === 'save') {
            $id = post_int('id');
            $courseId = post_int('course_id');
            $sem = post_int('semester');
            $section = strtoupper(post('section', 'A')) ?: 'A';
            $day = post_int('day_of_week');
            $start = post('start_time');
            $end = post('end_time');
            $subject = row('SELECT * FROM subjects WHERE id = ?', [post_int('subject_id')]);
            need($day >= 1 && $day <= 6, 'Choose a day from Monday to Saturday.');
            need((bool) preg_match('/^\d{2}:\d{2}$/', $start) && (bool) preg_match('/^\d{2}:\d{2}$/', $end), 'Enter start and end times.');
            need($end > $start, 'The end time must be after the start time.');
            need($subject && (int) $subject['course_id'] === $courseId && (int) $subject['semester'] === $sem, 'Choose a subject that belongs to this class.');
            $facId = post_int('faculty_id') ?: ($subject['faculty_id'] ? (int) $subject['faculty_id'] : null);
            $room = post('room') ?: null;
            $start .= ':00';
            $end .= ':00';

            $clash = row('SELECT t.*, sb.code FROM timetable t JOIN subjects sb ON sb.id = t.subject_id
                          WHERE t.course_id = ? AND t.semester = ? AND t.section = ? AND t.day_of_week = ? AND t.id <> ? AND t.start_time < ? AND t.end_time > ?',
                [$courseId, $sem, $section, $day, $id, $end, $start]);
            need(!$clash, 'This class already has ' . ($clash['code'] ?? '') . ' from ' . ftime($clash['start_time'] ?? '') . ' to ' . ftime($clash['end_time'] ?? '') . '.');
            if ($facId) {
                $fc = row('SELECT t.*, c.code AS cc FROM timetable t JOIN courses c ON c.id = t.course_id
                           WHERE t.faculty_id = ? AND t.day_of_week = ? AND t.id <> ? AND t.start_time < ? AND t.end_time > ?', [$facId, $day, $id, $end, $start]);
                need(!$fc, 'The faculty member is already teaching ' . ($fc['cc'] ?? '') . ' semester ' . ($fc['semester'] ?? '') . ' at that time.');
            }
            if ($room) {
                $rc = row('SELECT t.*, c.code AS cc FROM timetable t JOIN courses c ON c.id = t.course_id
                           WHERE t.room = ? AND t.day_of_week = ? AND t.id <> ? AND t.start_time < ? AND t.end_time > ?', [$room, $day, $id, $end, $start]);
                need(!$rc, "Room $room is booked by " . ($rc['cc'] ?? '') . ' semester ' . ($rc['semester'] ?? '') . ' at that time.');
            }
            if ($id) {
                q('UPDATE timetable SET course_id = ?, semester = ?, section = ?, day_of_week = ?, start_time = ?, end_time = ?, subject_id = ?, faculty_id = ?, room = ? WHERE id = ?',
                    [$courseId, $sem, $section, $day, $start, $end, $subject['id'], $facId, $room, $id]);
                flash('success', 'Period updated.');
            } else {
                q('INSERT INTO timetable (course_id, semester, section, day_of_week, start_time, end_time, subject_id, faculty_id, room) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$courseId, $sem, $section, $day, $start, $end, $subject['id'], $facId, $room]);
                flash('success', 'Period added to the timetable.');
            }
            log_activity('timetable.save', "Saved period {$subject['code']} on " . day_name($day));
        } elseif (post('action') === 'delete') {
            q('DELETE FROM timetable WHERE id = ?', [post_int('id')]);
            flash('success', 'Period removed.');
        }
    } catch (Throwable $e) {
        flash('error', friendly_error($e));
    }
    back('timetable.php');
}

// ------------------------------------------------------------------ which timetable
$mode = 'class';
$title = 'Timetable';
$where = '';
$params = [];
$courses = rows('SELECT id, code, name, total_semesters FROM courses ORDER BY code');
$courseId = $sem = 0;
$section = 'A';

if (is_role('faculty')) {
    $mode = 'faculty';
    $where = 't.faculty_id = ?';
    $params = [my_faculty()['id'] ?? 0];
    $subtitle = 'Your weekly teaching schedule across all classes.';
} elseif (is_role('student', 'parent')) {
    $s = viewer_student();
    if (!$s) deny('No student record is linked to this account.');
    [$courseId, $sem, $section] = [(int) $s['course_id'], (int) $s['semester'], $s['section']];
    $where = 't.course_id = ? AND t.semester = ? AND t.section = ?';
    $params = [$courseId, $sem, $section];
    $subtitle = ($s['course_name']) . ', semester ' . $sem . ', section ' . $section . '.';
} else {
    $classes = rows('SELECT DISTINCT s.course_id, s.semester, s.section, c.code FROM students s JOIN courses c ON c.id = s.course_id
                     UNION SELECT DISTINCT t.course_id, t.semester, t.section, c.code FROM timetable t JOIN courses c ON c.id = t.course_id ORDER BY code, semester, section');
    $courseId = get_int('course_id', (int) ($classes[0]['course_id'] ?? ($courses[0]['id'] ?? 0)));
    $sem = get_int('semester', (int) ($classes[0]['semester'] ?? 1));
    $section = strtoupper(get('section', 'A')) ?: 'A';
    $where = 't.course_id = ? AND t.semester = ? AND t.section = ?';
    $params = [$courseId, $sem, $section];
    $subtitle = 'Build each class timetable. Clashes for the class, faculty and rooms are checked on save.';
}

$entries = rows("SELECT t.*, sb.name AS subject_name, sb.code AS subject_code, c.code AS course_code, u.name AS faculty_name
                 FROM timetable t JOIN subjects sb ON sb.id = t.subject_id JOIN courses c ON c.id = t.course_id
                 LEFT JOIN faculty f ON f.id = t.faculty_id LEFT JOIN users u ON u.id = f.user_id
                 WHERE $where ORDER BY t.start_time, t.day_of_week", $params);
$slots = [];
$grid = [];
$colour = [];
foreach ($entries as $e) {
    $key = substr($e['start_time'], 0, 5) . '-' . substr($e['end_time'], 0, 5);
    $slots[$key] = [$e['start_time'], $e['end_time']];
    $grid[$key][(int) $e['day_of_week']] = $e;
    if (!isset($colour[$e['subject_id']])) $colour[$e['subject_id']] = count($colour) % 8 + 1;
}
ksort($slots);
$today = (int) date('N');
$classSubjects = $canEdit ? rows('SELECT sb.id, sb.code, sb.name, sb.faculty_id FROM subjects sb WHERE sb.course_id = ? AND sb.semester = ? ORDER BY sb.code', [$courseId, $sem]) : [];
$facultyOpts = $canEdit ? rows("SELECT f.id, u.name FROM faculty f JOIN users u ON u.id = f.user_id WHERE u.status = 'active' ORDER BY u.name") : [];
$weeklyHours = array_sum(array_map(fn($e) => (strtotime($e['end_time']) - strtotime($e['start_time'])) / 3600, $entries));

$pageTitle = 'Timetable';
$activeNav = 'timetable';
require __DIR__ . '/includes/header.php';
echo page_head('Timetable', $subtitle, '<button class="btn btn-outline" data-print><i class="bi bi-printer"></i>Print</button>'
    . ($canEdit ? '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#ttModal"><i class="bi bi-plus-lg"></i>Add period</button>' : ''), ['Timetable' => null]);
?>
<div class="panel">
    <?php if ($canEdit): ?>
        <form class="filters auto-submit" method="get">
            <select class="form-select" name="course_id" aria-label="Course"><?= opts($courses, $courseId, 'id', 'name') ?></select>
            <select class="form-select" name="semester" aria-label="Semester"><?php for ($i = 1; $i <= 8; $i++): ?><option value="<?= $i ?>"<?= $sem === $i ? ' selected' : '' ?>>Semester <?= $i ?></option><?php endfor; ?></select>
            <input class="form-control" name="section" value="<?= e($section) ?>" maxlength="5" style="max-width:110px;min-width:90px" aria-label="Section" placeholder="Section">
            <button class="btn btn-outline" type="submit">Show</button>
            <span class="spacer"></span>
            <span class="small text-muted-2"><?= count($entries) ?> periods, <?= rtrim(rtrim(number_format($weeklyHours, 1), '0'), '.') ?> hours a week</span>
        </form>
    <?php else: ?>
        <div class="panel-head"><h3 class="panel-title"><i class="bi bi-calendar3-week"></i>Week view</h3><span class="small text-muted-2"><?= count($entries) ?> periods, <?= rtrim(rtrim(number_format($weeklyHours, 1), '0'), '.') ?> hours a week</span></div>
    <?php endif; ?>

    <?php if (!$entries && !$canEdit): ?>
        <?= empty_state('calendar3-week', 'No timetable yet', 'The timetable has not been published for this class.') ?>
    <?php else: ?>
        <div class="table-wrap p-2">
            <table class="tt">
                <thead><tr><th style="width:104px">Time</th><?php for ($d = 1; $d <= 6; $d++): ?><th class="<?= $d === $today ? 'today-col' : '' ?>"><?= day_name($d) ?></th><?php endfor; ?></tr></thead>
                <tbody>
                <?php if (!$slots): ?>
                    <tr><td colspan="7"><?= empty_state('calendar-plus', 'This class has no periods yet', 'Add the first period to start building the week.', '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#ttModal"><i class="bi bi-plus-lg"></i>Add period</button>') ?></td></tr>
                <?php endif; ?>
                <?php foreach ($slots as $key => [$st, $en]): ?>
                    <tr>
                        <td class="slot-time"><strong><?= e(ftime($st)) ?></strong><?= e(ftime($en)) ?></td>
                        <?php for ($d = 1; $d <= 6; $d++): $cell = $grid[$key][$d] ?? null; ?>
                            <td class="<?= $d === $today ? 'today-col' : '' ?>">
                                <?php if ($cell):
                                    $meta = $mode === 'faculty' ? $cell['course_code'] . ' semester ' . $cell['semester'] : ($cell['faculty_name'] ?? 'Unassigned');
                                    $inner = '<strong>' . e($cell['subject_name']) . '</strong><span class="tt-meta">' . e($cell['subject_code']) . ($cell['room'] ? ', room ' . e($cell['room']) : '') . '</span><span class="tt-meta">' . e($meta) . '</span>'; ?>
                                    <?php if ($canEdit): ?>
                                        <button type="button" class="tt-cell filled tt-c<?= $colour[$cell['subject_id']] ?>" data-bs-toggle="modal" data-bs-target="#ttModal"
                                            data-record="<?= rec(['id' => $cell['id'], 'course_id' => $cell['course_id'], 'semester' => $cell['semester'], 'section' => $cell['section'], 'day_of_week' => $cell['day_of_week'], 'start_time' => $cell['start_time'], 'end_time' => $cell['end_time'], 'subject_id' => $cell['subject_id'], 'faculty_id' => $cell['faculty_id'], 'room' => $cell['room']]) ?>"><?= $inner ?></button>
                                    <?php else: ?>
                                        <div class="tt-cell filled tt-c<?= $colour[$cell['subject_id']] ?>"><?= $inner ?></div>
                                    <?php endif; ?>
                                <?php elseif ($canEdit): ?>
                                    <button type="button" class="tt-cell empty" data-bs-toggle="modal" data-bs-target="#ttModal" data-keep="0"
                                        data-record="<?= rec(['course_id' => $courseId, 'semester' => $sem, 'section' => $section, 'day_of_week' => $d, 'start_time' => $st, 'end_time' => $en]) ?>" aria-label="Add period on <?= day_name($d) ?> at <?= ftime($st) ?>"><i class="bi bi-plus"></i></button>
                                <?php else: ?>
                                    <div class="tt-cell empty"><span class="small-2">Free</span></div>
                                <?php endif; ?>
                            </td>
                        <?php endfor; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($canEdit): ?>
<div class="modal fade crud-modal" id="ttModal" tabindex="-1" aria-hidden="true" data-title-add="Add period" data-title-edit="Edit period">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <div class="modal-header"><div><h5 class="modal-title">Add period</h5><p class="modal-subtitle"><?= e(($courses[array_search($courseId, array_column($courses, 'id'))]['code'] ?? '') . ' semester ' . $sem . ', section ' . $section) ?></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="" data-reset="">
                <input type="hidden" name="course_id" value="<?= (int) $courseId ?>" data-reset="<?= (int) $courseId ?>">
                <input type="hidden" name="semester" value="<?= (int) $sem ?>" data-reset="<?= (int) $sem ?>">
                <input type="hidden" name="section" value="<?= e($section) ?>" data-reset="<?= e($section) ?>">
                <?php if (!$classSubjects): ?><div class="callout warning mb-3"><i class="bi bi-exclamation-triangle"></i><div>This class has no subjects yet. <a href="<?= e(url('subjects.php')) ?>">Add subjects</a> first.</div></div><?php endif; ?>
                <div class="row g-3">
                    <div class="col-12"><label class="form-label">Day</label><select class="form-select" name="day_of_week" required><?php for ($d = 1; $d <= 6; $d++): ?><option value="<?= $d ?>"><?= day_name($d) ?></option><?php endfor; ?></select></div>
                    <div class="col-6"><label class="form-label">Starts</label><input class="form-control" type="time" name="start_time" value="09:00" required></div>
                    <div class="col-6"><label class="form-label">Ends</label><input class="form-control" type="time" name="end_time" value="09:55" required></div>
                    <div class="col-12"><label class="form-label">Subject</label>
                        <select class="form-select" name="subject_id" required data-faculty-from="ttFaculty"><option value="">Choose…</option>
                            <?php foreach ($classSubjects as $cs): ?><option value="<?= (int) $cs['id'] ?>" data-faculty="<?= (int) $cs['faculty_id'] ?>"><?= e($cs['code'] . ' ' . $cs['name']) ?></option><?php endforeach; ?>
                        </select></div>
                    <div class="col-7"><label class="form-label">Faculty</label><select class="form-select" name="faculty_id" id="ttFaculty"><option value="">Subject’s assigned faculty</option><?= opts($facultyOpts) ?></select></div>
                    <div class="col-5"><label class="form-label">Room</label><input class="form-control" name="room" maxlength="30" placeholder="CA-301"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" form="ttDelete" class="btn btn-soft-danger me-auto" data-show-on="edit"><i class="bi bi-trash3"></i>Remove</button>
                <button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i>Save period</button>
            </div>
        </form>
        <form method="post" id="ttDelete"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" id="ttDeleteId"></form>
    </div>
</div>
<?php script('document.getElementById("ttModal").addEventListener("show.bs.modal", e => { const r = JSON.parse((e.relatedTarget && e.relatedTarget.dataset.record) || "{}"); document.getElementById("ttDeleteId").value = r.id || ""; });'); ?>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
