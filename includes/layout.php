<?php
/**
 * Navigation definition and small layout helpers shared by header/footer and pages.
 */

function nav_sections(): array
{
    $isFaculty = is_role('faculty');
    $self = is_role('student', 'parent');
    return [
        ['Overview', [
            ['dashboard', 'dashboard.php', 'Dashboard', 'grid-1x2', ROLES],
        ]],
        ['People', [
            ['students', 'students.php', $isFaculty ? 'My students' : 'Students', 'people', ['admin', 'faculty', 'accountant']],
            ['faculty', 'faculty.php', 'Faculty', 'person-badge', ['admin']],
            ['users', 'users.php', 'User accounts', 'person-gear', ['admin']],
        ]],
        ['Academics', [
            ['departments', 'departments.php', 'Departments', 'buildings', ['admin']],
            ['courses', 'courses.php', 'Courses', 'journal-bookmark', ['admin']],
            ['subjects', 'subjects.php', $isFaculty ? 'My subjects' : 'Subjects', 'book', ['admin', 'faculty']],
            ['timetable', 'timetable.php', 'Timetable', 'calendar3-week', ['admin', 'faculty', 'student', 'parent']],
            ['attendance', 'attendance.php', 'Attendance', 'check2-square', ['admin', 'faculty', 'student', 'parent']],
            ['assignments', 'assignments.php', 'Assignments', 'journal-text', ['admin', 'faculty', 'student', 'parent']],
        ]],
        ['Examinations', [
            ['exams', 'exams.php', $self ? 'Exam schedule' : 'Examinations', 'clipboard-check', ['admin', 'faculty', 'student', 'parent']],
            ['results', 'results.php', $self ? 'Report card' : 'Results & marks', 'award', ['admin', 'faculty', 'student', 'parent']],
        ]],
        ['Finance', [
            ['fees', 'fees.php', $self ? 'Fees & receipts' : 'Fees & payments', 'wallet2', ['admin', 'accountant', 'student', 'parent']],
        ]],
        ['Communication', [
            ['notices', 'notices.php', 'Notice board', 'megaphone', ROLES],
            ['leaves', 'leaves.php', 'Leave requests', 'calendar2-check', ROLES],
        ]],
        ['Insights', [
            ['reports', 'reports.php', 'Reports & analytics', 'bar-chart-line', ['admin', 'accountant']],
        ]],
    ];
}

/** Count badges shown next to nav items. */
function nav_counts(): array
{
    $c = [];
    if (is_role('admin')) {
        $c['leaves'] = (int) val("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'");
    } elseif (is_role('faculty')) {
        $c['leaves'] = (int) val("SELECT COUNT(*) FROM leave_requests l JOIN users u ON u.id = l.user_id
                                  WHERE l.status = 'pending' AND u.role = 'student'");
        $f = my_faculty();
        if ($f) {
            $c['assignments'] = (int) val("SELECT COUNT(*) FROM assignment_submissions sm JOIN assignments a ON a.id = sm.assignment_id
                                           JOIN subjects s ON s.id = a.subject_id WHERE s.faculty_id = ? AND sm.status <> 'graded'", [$f['id']]);
        }
    } elseif (is_role('student') && ($s = my_student())) {
        $c['assignments'] = (int) val("SELECT COUNT(*) FROM assignments a JOIN subjects sb ON sb.id = a.subject_id
              LEFT JOIN assignment_submissions sm ON sm.assignment_id = a.id AND sm.student_id = ?
              WHERE sb.course_id = ? AND sb.semester = ? AND sm.id IS NULL AND a.due_date >= NOW()", [$s['id'], $s['course_id'], $s['semester']]);
    }
    return array_filter($c);
}

function page_head(string $title, string $subtitle = '', string $actions = '', array $crumbs = []): string
{
    $html = '<div class="page-head"><div class="page-head-text">';
    if ($crumbs) {
        $html .= '<nav class="crumbs" aria-label="Breadcrumb"><a href="' . e(url('dashboard.php')) . '">Home</a>';
        foreach ($crumbs as $label => $href) {
            $html .= '<i class="bi bi-chevron-right"></i>' . ($href ? '<a href="' . e(url($href)) . '">' . e($label) . '</a>' : '<span>' . e($label) . '</span>');
        }
        $html .= '</nav>';
    }
    $html .= '<h1 class="page-title">' . e($title) . '</h1>';
    if ($subtitle) $html .= '<p class="page-sub">' . e($subtitle) . '</p>';
    $html .= '</div>';
    if ($actions) $html .= '<div class="page-actions">' . $actions . '</div>';
    return $html . '</div>';
}

/** Queue an inline script to be printed after the libraries in the footer. */
function script(string $js): void
{
    $GLOBALS['__page_scripts'][] = $js;
}

/** Segmented tab navigation built from links. */
function tabs(array $items, string $active, string $param = 'tab'): string
{
    $html = '<nav class="seg" role="tablist">';
    foreach ($items as $key => $item) {
        [$label, $icon, $count] = array_pad((array) $item, 3, null);
        $html .= '<a role="tab" class="seg-item' . ((string) $key === (string) $active ? ' active' : '') . '" href="' . e(qs([$param => $key, 'page' => null])) . '">'
            . ($icon ? '<i class="bi bi-' . e($icon) . '"></i>' : '') . e($label)
            . ($count !== null ? '<span class="seg-count">' . (int) $count . '</span>' : '') . '</a>';
    }
    return $html . '</nav>';
}
