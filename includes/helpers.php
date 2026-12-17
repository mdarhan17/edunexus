<?php
/**
 * General helpers: output escaping, routing, CSRF, flash messages, formatting,
 * pagination, sorting, uploads, notifications, audit log, CSV export.
 */

// ---------------------------------------------------------------- output & routing
function e($v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    return url('assets/' . ltrim($path, '/')) . '?v=' . APP_VERSION;
}

function redirect(string $path): void
{
    header('Location: ' . (preg_match('#^https?://#', $path) ? $path : url($path)));
    exit;
}

/** Redirect to the page the request came from (same host only). */
function back(string $fallback = 'dashboard.php'): void
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($ref && parse_url($ref, PHP_URL_HOST) === parse_url('http://' . $host, PHP_URL_HOST)) {
        header('Location: ' . $ref);
        exit;
    }
    redirect($fallback);
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function post(string $key, $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : (string) $default;
}

function post_int(string $key, int $default = 0): int
{
    $v = $_POST[$key] ?? null;
    return is_scalar($v) && filter_var($v, FILTER_VALIDATE_INT) !== false ? (int) $v : $default;
}

function get(string $key, $default = ''): string
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : (string) $default;
}

function get_int(string $key, int $default = 0): int
{
    $v = $_GET[$key] ?? null;
    return is_scalar($v) && filter_var($v, FILTER_VALIDATE_INT) !== false ? (int) $v : $default;
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------- validation
/** Throws a user-facing validation error when the condition fails. */
function need(bool $condition, string $message): void
{
    if (!$condition) {
        throw new InvalidArgumentException($message);
    }
}

function valid_date(?string $d): bool
{
    if (!$d) return false;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

function valid_email(string $email): bool
{
    return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
}

function strong_password(string $pw): bool
{
    return strlen($pw) >= 8 && preg_match('/[A-Za-z]/', $pw) && preg_match('/\d/', $pw);
}

function one_of(string $v, array $allowed, string $label): string
{
    need(in_array($v, $allowed, true), "Choose a valid $label.");
    return $v;
}

/** Human-friendly message for anything thrown inside a POST handler. */
function friendly_error(Throwable $e): string
{
    if ($e instanceof PDOException) {
        $code = (int) ($e->errorInfo[1] ?? 0);
        if ($code === 1062) {
            if (preg_match("/for key '(?:[^.']+\.)?([^']+)'/", $e->getMessage(), $m)) {
                $map = ['uq_users_email' => 'email address', 'uq_stu_roll' => 'roll number', 'uq_stu_adm' => 'admission number',
                        'uq_fac_code' => 'employee code', 'uq_dept_code' => 'department code', 'uq_course_code' => 'course code',
                        'uq_sub_code' => 'subject code'];
                if (isset($map[$m[1]])) return 'That ' . $map[$m[1]] . ' is already in use.';
            }
            return 'A record with the same unique value already exists.';
        }
        if ($code === 1451) return 'This record is linked to other data. Remove or reassign the linked records first.';
        if ($code === 1452) return 'One of the selected references no longer exists.';
        error_log((string) $e);
        return APP_DEBUG ? $e->getMessage() : 'A database error occurred. Please try again.';
    }
    if ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) {
        return $e->getMessage();
    }
    error_log((string) $e);
    return APP_DEBUG ? $e->getMessage() : 'Something went wrong. Please try again.';
}

// ---------------------------------------------------------------- CSRF
function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) {
            json_out(['error' => 'Invalid security token'], 403);
        }
        flash('error', 'Your session token expired. Please try again.');
        back(empty($_SESSION['uid']) ? 'login.php' : 'dashboard.php');
    }
}

// ---------------------------------------------------------------- flash messages
function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

// ---------------------------------------------------------------- formatting
function money($amount, bool $decimals = false): string
{
    $n = (float) $amount;
    $neg = $n < 0;
    $n = abs($n);
    $int = (string) floor($n);
    // Indian digit grouping: 12,34,567
    $last3 = substr($int, -3);
    $rest = substr($int, 0, -3);
    if ($rest !== '') {
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $int = $rest . ',' . $last3;
    }
    $dec = $decimals ? '.' . str_pad((string) round(($n - floor($n)) * 100), 2, '0', STR_PAD_LEFT) : '';
    return ($neg ? '-' : '') . CURRENCY . $int . $dec;
}

function fdate($d, string $format = 'd M Y'): string
{
    if (!$d || str_starts_with((string) $d, '0000')) return '—';
    return date($format, strtotime((string) $d));
}

function ftime($t): string
{
    return $t ? date('g:i A', strtotime((string) $t)) : '';
}

function ago($datetime): string
{
    $diff = time() - strtotime((string) $datetime);
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff / 60) . ' min ago';
    if ($diff < 86400) return floor($diff / 3600) . ' hr ago';
    if ($diff < 172800) return 'yesterday';
    if ($diff < 604800) return floor($diff / 86400) . ' days ago';
    return fdate($datetime);
}

function pct($part, $whole, int $dec = 1): float
{
    return (float) $whole > 0 ? round(((float) $part / (float) $whole) * 100, $dec) : 0.0;
}

function initials(string $name): string
{
    $name = preg_replace('/^(Dr\.|Prof\.|Mr\.|Mrs\.|Ms\.)\s+/i', '', trim($name));
    $parts = preg_split('/\s+/', $name);
    $i = mb_substr($parts[0] ?? '', 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '');
    return mb_strtoupper($i ?: '?');
}

function avatar(string $name, ?string $image = null, string $size = ''): string
{
    $cls = 'avatar' . ($size ? ' avatar-' . $size : '');
    if ($image && is_file(ROOT_PATH . '/' . $image)) {
        return '<span class="' . $cls . '"><img src="' . e(url($image)) . '" alt=""></span>';
    }
    $tone = (abs(crc32($name)) % 6) + 1;
    return '<span class="' . $cls . ' av-' . $tone . '" aria-hidden="true">' . e(initials($name)) . '</span>';
}

/** Status pill: colour is always paired with a text label. */
function badge(string $status, ?string $label = null): string
{
    $map = [
        'success' => ['active', 'present', 'paid', 'approved', 'published', 'completed', 'graded', 'pass', 'submitted', 'normal_ok'],
        'warning' => ['pending', 'partial', 'late', 'ongoing', 'important', 'draft', 'excused'],
        'danger'  => ['inactive', 'absent', 'unpaid', 'rejected', 'suspended', 'dropped', 'fail', 'overdue', 'urgent', 'missing'],
        'info'    => ['scheduled', 'graduated', 'upcoming', 'open'],
        'primary' => ['admin', 'internal', 'midterm', 'final', 'practical', 'theory'],
        'violet'  => ['lab', 'elective'],
    ];
    $tone = 'neutral';
    foreach ($map as $t => $list) {
        if (in_array(strtolower($status), $list, true)) { $tone = $t; break; }
    }
    $label ??= ucwords(str_replace('_', ' ', $status));
    return '<span class="pill pill-' . $tone . '">' . e($label) . '</span>';
}

function role_badge(string $role): string
{
    $m = role_meta($role);
    return '<span class="pill pill-role pill-role-' . e($role) . '"><i class="bi bi-' . e($m['icon']) . '"></i>' . e($m['label']) . '</span>';
}

function day_name(int $d, bool $short = false): string
{
    $days = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    $n = $days[$d] ?? '';
    return $short ? substr($n, 0, 3) : $n;
}

function grade_for(float $percent): string
{
    return match (true) {
        $percent >= 90 => 'O',
        $percent >= 80 => 'A+',
        $percent >= 70 => 'A',
        $percent >= 60 => 'B+',
        $percent >= 50 => 'B',
        $percent >= 40 => 'C',
        default        => 'F',
    };
}

/** <option> list from rows */
function opts(array $rows, $selected = null, string $valueKey = 'id', string $labelKey = 'name'): string
{
    $html = '';
    foreach ($rows as $r) {
        $v = (string) $r[$valueKey];
        $sel = ((string) $selected === $v) ? ' selected' : '';
        $html .= '<option value="' . e($v) . '"' . $sel . '>' . e($r[$labelKey]) . '</option>';
    }
    return $html;
}

/** <option> list from a value => label map */
function opts_map(array $map, $selected = null): string
{
    $html = '';
    foreach ($map as $v => $l) {
        $sel = ((string) $selected === (string) $v) ? ' selected' : '';
        $html .= '<option value="' . e($v) . '"' . $sel . '>' . e($l) . '</option>';
    }
    return $html;
}

/** JSON for data-record attributes used by edit modals */
function rec(array $r): string
{
    return e(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS));
}

/** Amount in words (Indian numbering), used on receipts */
function amount_in_words(float $amount): string
{
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen',
             'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $two = function (int $n) use ($ones, $tens): string {
        return $n < 20 ? $ones[$n] : trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]);
    };
    $three = function (int $n) use ($two, $ones): string {
        $h = intdiv($n, 100);
        $r = $n % 100;
        return trim(($h ? $ones[$h] . ' Hundred ' : '') . ($r ? $two($r) : ''));
    };
    $n = (int) floor($amount);
    $paise = (int) round(($amount - $n) * 100);
    if ($n === 0) $words = 'Zero';
    else {
        $parts = [];
        $crore = intdiv($n, 10000000); $n %= 10000000;
        $lakh = intdiv($n, 100000); $n %= 100000;
        $thousand = intdiv($n, 1000); $n %= 1000;
        if ($crore) $parts[] = ($crore >= 100 ? $three($crore) : $two($crore)) . ' Crore';
        if ($lakh) $parts[] = $two($lakh) . ' Lakh';
        if ($thousand) $parts[] = $two($thousand) . ' Thousand';
        if ($n) $parts[] = $three($n);
        $words = implode(' ', $parts);
    }
    return 'Rupees ' . trim($words) . ($paise ? ' and ' . $two($paise) . ' Paise' : '') . ' Only';
}

// ---------------------------------------------------------------- pagination & sorting
function paginate(int $total, int $perPage = 12): array
{
    $per = get_int('per', $perPage);
    if (!in_array($per, [10, 12, 15, 25, 50, 100], true)) $per = $perPage;
    $pages = max(1, (int) ceil($total / $per));
    $page = min(max(1, get_int('page', 1)), $pages);
    return ['page' => $page, 'per' => $per, 'pages' => $pages, 'total' => $total, 'offset' => ($page - 1) * $per];
}

/** Current query string with overrides (empty values removed). */
function qs(array $override = []): string
{
    $params = array_merge($_GET, $override);
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null);
    return $params ? '?' . http_build_query($params) : '?';
}

function pager(array $p): string
{
    $from = $p['total'] ? $p['offset'] + 1 : 0;
    $to = min($p['offset'] + $p['per'], $p['total']);
    $html = '<div class="pager"><div class="pager-info">Showing <strong>' . $from . '–' . $to . '</strong> of <strong>' . number_format($p['total']) . '</strong></div>';
    if ($p['pages'] > 1) {
        $html .= '<nav class="pager-nav" aria-label="Pagination">';
        $cur = $p['page'];
        $html .= $cur > 1 ? '<a class="pg" href="' . e(qs(['page' => $cur - 1])) . '" aria-label="Previous"><i class="bi bi-chevron-left"></i></a>'
            : '<span class="pg disabled"><i class="bi bi-chevron-left"></i></span>';
        $window = array_unique(array_filter([1, $cur - 1, $cur, $cur + 1, $p['pages']], fn($n) => $n >= 1 && $n <= $p['pages']));
        sort($window);
        $prev = 0;
        foreach ($window as $n) {
            if ($n - $prev > 1) $html .= '<span class="pg gap">…</span>';
            $html .= $n === $cur ? '<span class="pg active" aria-current="page">' . $n . '</span>'
                : '<a class="pg" href="' . e(qs(['page' => $n])) . '">' . $n . '</a>';
            $prev = $n;
        }
        $html .= $cur < $p['pages'] ? '<a class="pg" href="' . e(qs(['page' => $cur + 1])) . '" aria-label="Next"><i class="bi bi-chevron-right"></i></a>'
            : '<span class="pg disabled"><i class="bi bi-chevron-right"></i></span>';
        $html .= '</nav>';
    }
    return $html . '</div>';
}

/** ORDER BY clause from ?sort=key&dir=asc|desc using a whitelist (key => SQL column). */
function sort_sql(array $allowed, string $defaultKey, string $defaultDir = 'asc'): string
{
    $key = get('sort', $defaultKey);
    if (!isset($allowed[$key])) $key = $defaultKey;
    $dir = strtolower(get('dir', $defaultDir)) === 'desc' ? 'DESC' : 'ASC';
    return $allowed[$key] . ' ' . $dir;
}

function th_sort(string $key, string $label, string $defaultKey = '', string $defaultDir = 'asc'): string
{
    $cur = get('sort', $defaultKey);
    $dir = strtolower(get('dir', $cur === $key ? $defaultDir : 'asc'));
    $active = $cur === $key;
    $next = $active && $dir === 'asc' ? 'desc' : 'asc';
    $icon = $active ? ($dir === 'asc' ? 'bi-arrow-up' : 'bi-arrow-down') : 'bi-arrow-down-up';
    return '<a class="th-sort' . ($active ? ' active' : '') . '" href="' . e(qs(['sort' => $key, 'dir' => $next, 'page' => null])) . '">'
        . e($label) . ' <i class="bi ' . $icon . '"></i></a>';
}

// ---------------------------------------------------------------- uploads
/**
 * Validates and stores an uploaded file. Returns ['path' => relative path, 'name' => original name] or null when
 * no file was sent. Files are renamed to random names; the type is checked by extension AND real MIME type.
 */
function upload(string $field, string $dir, array $allowedExt, bool $public = false, int $maxMb = MAX_UPLOAD_MB): ?array
{
    if (empty($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $f = $_FILES[$field];
    if (is_array($f['error'])) throw new RuntimeException('Upload one file at a time.');
    if ($f['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE
            ? "The file is larger than the server allows ({$maxMb} MB)." : 'The file could not be uploaded. Please try again.');
    }
    if ($f['size'] > $maxMb * 1024 * 1024) throw new RuntimeException("The file must be {$maxMb} MB or smaller.");
    if (!is_uploaded_file($f['tmp_name'])) throw new RuntimeException('Invalid upload.');

    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        throw new RuntimeException('Allowed file types: ' . strtoupper(implode(', ', $allowedExt)) . '.');
    }
    $mimeMap = [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'webp' => ['image/webp'], 'gif' => ['image/gif'],
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'zip' => ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'],
        'txt' => ['text/plain'],
    ];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!in_array($mime, $mimeMap[$ext] ?? [], true)) {
        throw new RuntimeException('The file content does not match its extension.');
    }
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) && @getimagesize($f['tmp_name']) === false) {
        throw new RuntimeException('The image file is not valid.');
    }

    $base = $public ? ROOT_PATH . '/assets/uploads/' . $dir : STORAGE_PATH . '/' . $dir;
    if (!is_dir($base) && !mkdir($base, 0775, true)) throw new RuntimeException('Upload folder is not writable.');
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $base . '/' . $name)) throw new RuntimeException('Could not save the uploaded file.');

    $original = preg_replace('/[^\w.\- ]+/u', '_', basename($f['name']));
    return ['path' => ($public ? 'assets/uploads/' : '') . $dir . '/' . $name, 'name' => mb_substr($original, 0, 200)];
}

function delete_upload(?string $path, bool $public = false): void
{
    if (!$path) return;
    $full = ($public ? ROOT_PATH . '/' : STORAGE_PATH . '/') . $path;
    $real = realpath($full);
    $root = realpath($public ? ROOT_PATH . '/assets/uploads' : STORAGE_PATH);
    if ($real && $root && str_starts_with($real, $root) && is_file($real)) @unlink($real);
}

// ---------------------------------------------------------------- notifications & audit
function notify($userIds, string $title, string $message, string $link = '', string $icon = 'bell'): void
{
    $ids = array_unique(array_filter(array_map('intval', (array) $userIds)));
    if (!$ids) return;
    $stmt = db()->prepare('INSERT INTO notifications (user_id, title, message, link, icon) VALUES (?, ?, ?, ?, ?)');
    foreach ($ids as $id) {
        $stmt->execute([$id, mb_substr($title, 0, 160), mb_substr($message, 0, 255), $link, $icon]);
    }
}

function log_activity(string $action, string $description = ''): void
{
    try {
        q('INSERT INTO activity_logs (user_id, action, description, ip) VALUES (?, ?, ?, ?)',
            [$_SESSION['uid'] ?? null, $action, mb_substr($description, 0, 255), $_SERVER['REMOTE_ADDR'] ?? '']);
    } catch (Throwable $e) {
        error_log('activity log failed: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------- CSV export
function csv_out(string $filename, array $headers, array $rows): void
{
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^\w.\-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel
    fputcsv($out, $headers, ',', '"', '\\');
    foreach ($rows as $r) {
        $line = array_map(function ($v) {
            $v = (string) ($v ?? '');
            return preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v; // prevent formula injection
        }, array_values($r));
        fputcsv($out, $line, ',', '"', '\\');
    }
    fclose($out);
    exit;
}

// ---------------------------------------------------------------- UI fragments
function empty_state(string $icon, string $title, string $text = '', string $action = ''): string
{
    return '<div class="empty-state"><div class="empty-icon"><i class="bi bi-' . e($icon) . '"></i></div><h3>' . e($title) . '</h3>'
        . ($text ? '<p>' . e($text) . '</p>' : '') . $action . '</div>';
}

function progress_bar(float $value, ?string $tone = null): string
{
    $tone ??= $value >= MIN_ATTENDANCE ? 'success' : ($value >= 60 ? 'warning' : 'danger');
    return '<div class="meter meter-' . $tone . '" role="progressbar" aria-valuenow="' . $value . '" aria-valuemin="0" aria-valuemax="100"><span style="width:' . min(100, max(0, $value)) . '%"></span></div>';
}

function grade_pill(?string $g): string
{
    if (!$g) return '<span class="text-muted-2">—</span>';
    return '<span class="grade grade-' . e(str_replace('+', 'plus', $g)) . '">' . e($g) . '</span>';
}

/** Coloured percentage with a label-free meter, used in tables. */
function meter_cell(float $value, ?string $tone = null): string
{
    return '<div class="meter-row">' . progress_bar($value, $tone) . '<b>' . rtrim(rtrim(number_format($value, 1), '0'), '.') . '%</b></div>';
}
