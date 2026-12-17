<?php
/**
 * Serves private files from /storage after checking the viewer's permission.
 * Direct web access to /storage is blocked by .htaccess.
 */
require __DIR__ . '/includes/bootstrap.php';
require_login();

$type = get('type');
$id = get_int('id');
$file = null;

switch ($type) {
    case 'assignment':
        $a = row('SELECT a.attachment AS path, a.attachment_name AS name, sb.course_id, sb.semester, sb.faculty_id
                  FROM assignments a JOIN subjects sb ON sb.id = a.subject_id WHERE a.id = ?', [$id]);
        if ($a) {
            $ok = is_role('admin')
                || (is_role('faculty') && (int) $a['faculty_id'] === (int) (my_faculty()['id'] ?? 0))
                || (($s = viewer_student()) && (int) $s['course_id'] === (int) $a['course_id'] && (int) $s['semester'] === (int) $a['semester']);
            if ($ok) $file = $a;
        }
        break;
    case 'submission':
        $sm = row('SELECT sm.file_path AS path, sm.file_name AS name, sm.student_id, sb.faculty_id
                   FROM assignment_submissions sm JOIN assignments a ON a.id = sm.assignment_id JOIN subjects sb ON sb.id = a.subject_id
                   WHERE sm.id = ?', [$id]);
        if ($sm) {
            $ok = is_role('admin')
                || (is_role('faculty') && (int) $sm['faculty_id'] === (int) (my_faculty()['id'] ?? 0))
                || (($s = viewer_student()) && (int) $s['id'] === (int) $sm['student_id']);
            if ($ok) $file = $sm;
        }
        break;
    case 'notice':
        $n = row('SELECT attachment AS path, attachment_name AS name, audience, posted_by FROM notices WHERE id = ?', [$id]);
        if ($n && (is_role('admin') || $n['audience'] === 'all' || $n['audience'] === role() || (int) $n['posted_by'] === uid())) $file = $n;
        break;
}

if (!$file || empty($file['path'])) {
    http_response_code(404);
    flash('error', 'That file is not available, or you do not have access to it.');
    back();
}

$base = realpath(STORAGE_PATH);
$full = realpath(STORAGE_PATH . '/' . $file['path']);
if (!$full || !$base || !str_starts_with($full, $base) || !is_file($full)) {
    flash('error', 'The file could not be found on the server.');
    back();
}

while (ob_get_level()) ob_end_clean();
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($full) ?: 'application/octet-stream';
$name = $file['name'] ?: basename($full);
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($full));
header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($full);
exit;
