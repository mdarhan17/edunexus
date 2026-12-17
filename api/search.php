<?php
require __DIR__ . '/../includes/bootstrap.php';
require_login();

$q = get('q');
if (mb_strlen($q) < 2) json_out(['results' => []]);
$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
$out = [];
$add = function (string $group, string $icon, array $list, callable $map) use (&$out) {
    foreach ($list as $r) $out[] = ['group' => $group, 'icon' => $icon] + $map($r);
};

if (is_role('admin', 'accountant', 'faculty')) {
    $sql = 'SELECT s.id, u.name, s.roll_no, c.code, s.semester FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id
            WHERE (u.name LIKE ? OR s.roll_no LIKE ? OR u.email LIKE ? OR s.admission_no LIKE ?)';
    $params = [$like, $like, $like, $like];
    if (is_role('faculty')) {
        $sql .= ' AND EXISTS (SELECT 1 FROM subjects sb WHERE sb.course_id = s.course_id AND sb.semester = s.semester AND sb.faculty_id = ?)';
        $params[] = my_faculty()['id'] ?? 0;
    }
    $add('Students', 'person', rows($sql . ' ORDER BY u.name LIMIT 6', $params), fn($r) => [
        'title' => $r['name'], 'sub' => $r['roll_no'] . ', ' . $r['code'] . ' semester ' . $r['semester'], 'url' => url('student_view.php?id=' . $r['id'])]);
}
if (is_role('admin')) {
    $add('Faculty', 'person-badge', rows('SELECT f.id, u.name, f.designation, f.employee_code FROM faculty f JOIN users u ON u.id = f.user_id
            WHERE u.name LIKE ? OR f.employee_code LIKE ? OR u.email LIKE ? ORDER BY u.name LIMIT 5', [$like, $like, $like]),
        fn($r) => ['title' => $r['name'], 'sub' => $r['employee_code'] . ', ' . $r['designation'], 'url' => url('faculty.php?q=' . urlencode($r['employee_code']))]);
    $add('Courses', 'journal-bookmark', rows('SELECT id, name, code FROM courses WHERE name LIKE ? OR code LIKE ? LIMIT 4', [$like, $like]),
        fn($r) => ['title' => $r['name'], 'sub' => $r['code'], 'url' => url('courses.php?q=' . urlencode($r['code']))]);
}
if (is_role('admin', 'faculty')) {
    $sql = 'SELECT s.id, s.name, s.code, s.semester, c.code AS cc FROM subjects s JOIN courses c ON c.id = s.course_id WHERE (s.name LIKE ? OR s.code LIKE ?)';
    $params = [$like, $like];
    if (is_role('faculty')) { $sql .= ' AND s.faculty_id = ?'; $params[] = my_faculty()['id'] ?? 0; }
    $add('Subjects', 'book', rows($sql . ' LIMIT 5', $params),
        fn($r) => ['title' => $r['name'], 'sub' => $r['code'] . ', ' . $r['cc'] . ' semester ' . $r['semester'], 'url' => url('subjects.php?q=' . urlencode($r['code']))]);
}
if (is_role('student', 'parent') && ($s = viewer_student())) {
    $add('Subjects', 'book', rows('SELECT name, code FROM subjects WHERE course_id = ? AND semester = ? AND (name LIKE ? OR code LIKE ?) LIMIT 5',
        [$s['course_id'], $s['semester'], $like, $like]), fn($r) => ['title' => $r['name'], 'sub' => $r['code'], 'url' => url('attendance.php')]);
    $add('Assignments', 'journal-text', rows('SELECT a.title, sb.name FROM assignments a JOIN subjects sb ON sb.id = a.subject_id
            WHERE sb.course_id = ? AND sb.semester = ? AND a.title LIKE ? ORDER BY a.due_date DESC LIMIT 5', [$s['course_id'], $s['semester'], $like]),
        fn($r) => ['title' => $r['title'], 'sub' => $r['name'], 'url' => url('assignments.php')]);
}
if (is_role('accountant', 'admin')) {
    $add('Invoices', 'receipt', rows('SELECT i.invoice_no, u.name, fs.title FROM fee_invoices i JOIN students s ON s.id = i.student_id JOIN users u ON u.id = s.user_id
            JOIN fee_structures fs ON fs.id = i.fee_structure_id WHERE i.invoice_no LIKE ? LIMIT 4', [$like]),
        fn($r) => ['title' => $r['invoice_no'], 'sub' => $r['name'] . ', ' . $r['title'], 'url' => url('fees.php?q=' . urlencode($r['invoice_no']))]);
}
$aud = is_role('admin') ? "1=1" : "(n.audience = 'all' OR n.audience = " . db()->quote(role()) . ") AND n.publish_date <= CURDATE()";
$add('Notices', 'megaphone', rows("SELECT n.id, n.title, n.publish_date FROM notices n WHERE $aud AND (n.title LIKE ? OR n.body LIKE ?) ORDER BY n.publish_date DESC LIMIT 4", [$like, $like]),
    fn($r) => ['title' => $r['title'], 'sub' => 'Published ' . fdate($r['publish_date']), 'url' => url('notices.php?q=' . urlencode($r['title']))]);

json_out(['results' => $out]);
