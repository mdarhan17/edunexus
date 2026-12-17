<?php
/**
 * Authentication, session lifecycle and role-based access control.
 */

const ROLES = ['admin', 'faculty', 'student', 'accountant', 'parent'];

function role_meta(string $role): array
{
    return [
        'admin'      => ['label' => 'Super Admin', 'icon' => 'shield-lock', 'portal' => 'Administration'],
        'faculty'    => ['label' => 'Faculty', 'icon' => 'person-workspace', 'portal' => 'Faculty'],
        'student'    => ['label' => 'Student', 'icon' => 'mortarboard', 'portal' => 'Student'],
        'accountant' => ['label' => 'Accountant', 'icon' => 'calculator', 'portal' => 'Accounts'],
        'parent'     => ['label' => 'Parent', 'icon' => 'people', 'portal' => 'Parent'],
    ][$role] ?? ['label' => ucfirst($role), 'icon' => 'person', 'portal' => ucfirst($role)];
}

/** The signed-in user row (cached per request), or null. */
function user(): ?array
{
    static $cache = false;
    if ($cache !== false) return $cache;
    if (empty($_SESSION['uid'])) return $cache = null;
    $u = row('SELECT id, name, email, role, phone, avatar, status, last_login, created_at FROM users WHERE id = ?', [$_SESSION['uid']]);
    if (!$u || $u['status'] !== 'active') {
        logout_user();
        return $cache = null;
    }
    return $cache = $u;
}

function uid(): int
{
    return (int) ($_SESSION['uid'] ?? 0);
}

function role(): string
{
    return (string) ($_SESSION['role'] ?? '');
}

function is_role(string ...$roles): bool
{
    return in_array(role(), $roles, true);
}

function login_user(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $u['id'];
    $_SESSION['role'] = $u['role'];
    $_SESSION['last_activity'] = time();
    unset($_SESSION['_csrf'], $_SESSION['child_id']);
    q('UPDATE users SET last_login = NOW() WHERE id = ?', [$u['id']]);
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function enforce_session_timeout(): void
{
    if (!empty($_SESSION['uid'])) {
        if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > SESSION_TIMEOUT) {
            logout_user();
            session_start();
            flash('warning', 'You were signed out after a period of inactivity.');
            return;
        }
        $_SESSION['last_activity'] = time();
    }
}

function require_login(): void
{
    if (!user()) {
        if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) json_out(['error' => 'Unauthenticated'], 401);
        redirect('login.php');
    }
}

/** Gate a page (or action) to the given roles; renders a 403 page otherwise. */
function require_role(string ...$roles): void
{
    require_login();
    if (!is_role(...$roles)) deny();
}

function deny(string $message = 'Your role does not have access to this page.'): void
{
    if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) json_out(['error' => 'Forbidden'], 403);
    http_response_code(403);
    $pageTitle = 'Access denied';
    $activeNav = '';
    require ROOT_PATH . '/includes/header.php';
    echo '<div class="panel">' . empty_state('shield-exclamation', 'Access denied', $message,
            '<a class="btn btn-primary" href="' . e(url('dashboard.php')) . '">Go to dashboard</a>') . '</div>';
    require ROOT_PATH . '/includes/footer.php';
    exit;
}

// ---------------------------------------------------------------- role profiles
function student_by_user(int $userId): ?array
{
    return row('SELECT s.*, u.name, u.email, u.phone, u.avatar, c.name AS course_name, c.code AS course_code, c.total_semesters,
                       d.name AS department_name
                FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id
                JOIN departments d ON d.id = c.department_id WHERE s.user_id = ?', [$userId]);
}

function student_by_id(int $id): ?array
{
    return row('SELECT s.*, u.name, u.email, u.phone, u.avatar, u.status AS account_status, c.name AS course_name, c.code AS course_code,
                       c.total_semesters, d.name AS department_name, p.name AS parent_name, p.email AS parent_email, p.phone AS parent_phone
                FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id
                JOIN departments d ON d.id = c.department_id LEFT JOIN users p ON p.id = s.parent_id WHERE s.id = ?', [$id]);
}

function my_student(): ?array
{
    static $s = false;
    if ($s === false) $s = is_role('student') ? student_by_user(uid()) : null;
    return $s;
}

function my_faculty(): ?array
{
    static $f = false;
    if ($f === false) {
        $f = is_role('faculty') ? row('SELECT f.*, d.name AS department_name FROM faculty f LEFT JOIN departments d ON d.id = f.department_id
                                        WHERE f.user_id = ?', [uid()]) : null;
    }
    return $f;
}

function my_children(): array
{
    static $c = null;
    if ($c === null) {
        $c = is_role('parent') ? rows('SELECT s.id, s.user_id, u.name, u.avatar, s.roll_no, s.semester, s.section, c.code AS course_code
                                       FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id
                                       WHERE s.parent_id = ? ORDER BY u.name', [uid()]) : [];
    }
    return $c;
}

/** For parents: the currently selected child (full student row). Switch with ?child=ID. */
function current_child(): ?array
{
    static $child = false;
    if ($child !== false) return $child;
    $kids = my_children();
    if (!$kids) return $child = null;
    $ids = array_column($kids, 'id');
    if (isset($_GET['child']) && in_array((int) $_GET['child'], $ids, true)) {
        $_SESSION['child_id'] = (int) $_GET['child'];
    }
    $id = in_array((int) ($_SESSION['child_id'] ?? 0), $ids, true) ? (int) $_SESSION['child_id'] : (int) $ids[0];
    return $child = student_by_id($id);
}

/** The student whose data a student/parent is looking at. */
function viewer_student(): ?array
{
    if (is_role('student')) return my_student() ? student_by_id((int) my_student()['id']) : null;
    if (is_role('parent')) return current_child();
    return null;
}

/** Can the current user view this student's record? */
function can_view_student(int $studentId): bool
{
    if (is_role('admin', 'accountant')) return true;
    if (is_role('faculty')) {
        $f = my_faculty();
        return $f && (bool) val('SELECT 1 FROM students s JOIN subjects sb ON sb.course_id = s.course_id AND sb.semester = s.semester
                                 WHERE s.id = ? AND sb.faculty_id = ? LIMIT 1', [$studentId, $f['id']]);
    }
    if (is_role('student')) return my_student() && (int) my_student()['id'] === $studentId;
    if (is_role('parent')) return in_array($studentId, array_map('intval', array_column(my_children(), 'id')), true);
    return false;
}

/** Subject ids taught by the current faculty member. */
function my_subject_ids(): array
{
    $f = my_faculty();
    return $f ? array_map('intval', array_column(rows('SELECT id FROM subjects WHERE faculty_id = ?', [$f['id']]), 'id')) : [];
}

function unread_notifications(): int
{
    return uid() ? (int) val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [uid()]) : 0;
}
