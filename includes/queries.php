<?php
/**
 * Reusable domain queries shared by dashboards and modules.
 */

/** Per-subject attendance for one student in their current class. */
function attendance_by_subject(int $studentId, int $courseId, int $semester, ?string $from = null, ?string $to = null): array
{
    $dateSql = '';
    $params = [$studentId];
    if ($from) { $dateSql .= ' AND a.att_date >= ?'; $params[] = $from; }
    if ($to) { $dateSql .= ' AND a.att_date <= ?'; $params[] = $to; }
    $params[] = $courseId;
    $params[] = $semester;
    $list = rows("SELECT sb.id, sb.name, sb.code, u.name AS faculty_name,
                         COUNT(a.id) AS total,
                         COALESCE(SUM(a.status IN ('present','late')), 0) AS attended,
                         COALESCE(SUM(a.status = 'absent'), 0) AS absent,
                         COALESCE(SUM(a.status = 'late'), 0) AS late,
                         COALESCE(SUM(a.status = 'excused'), 0) AS excused
                  FROM subjects sb
                  LEFT JOIN attendance a ON a.subject_id = sb.id AND a.student_id = ? $dateSql
                  LEFT JOIN faculty f ON f.id = sb.faculty_id LEFT JOIN users u ON u.id = f.user_id
                  WHERE sb.course_id = ? AND sb.semester = ?
                  GROUP BY sb.id ORDER BY sb.code", $params);
    foreach ($list as &$r) $r['pct'] = pct($r['attended'], $r['total']);
    return $list;
}

function attendance_overall(int $studentId): array
{
    $r = row("SELECT COUNT(*) AS total, COALESCE(SUM(status IN ('present','late')), 0) AS attended,
                     COALESCE(SUM(status = 'absent'), 0) AS absent FROM attendance WHERE student_id = ?", [$studentId]);
    $r['pct'] = pct($r['attended'], $r['total']);
    return $r;
}

/** Published exam summaries for a student, oldest first, with class average. */
function student_exam_summaries(int $studentId, bool $publishedOnly = true): array
{
    $list = rows('SELECT e.id, e.name, e.exam_type, e.start_date, e.max_marks, e.pass_marks, e.course_id, e.semester,
                         COUNT(r.id) AS subjects, SUM(r.marks) AS total, SUM(r.marks < e.pass_marks) AS fails
                  FROM exams e JOIN results r ON r.exam_id = e.id AND r.student_id = ?
                  WHERE ' . ($publishedOnly ? 'e.is_published = 1' : '1=1') . '
                  GROUP BY e.id ORDER BY e.start_date, e.id', [$studentId]);
    if (!$list) return [];
    $ids = array_column($list, 'id');
    $avg = [];
    foreach (rows('SELECT exam_id, AVG(marks) AS a FROM results WHERE exam_id IN (' . in_marks($ids) . ') GROUP BY exam_id', $ids) as $a) {
        $avg[$a['exam_id']] = (float) $a['a'];
    }
    foreach ($list as &$e) {
        $max = (float) $e['max_marks'] * (int) $e['subjects'];
        $e['out_of'] = $max;
        $e['pct'] = pct($e['total'], $max);
        $e['class_pct'] = pct($avg[$e['id']] ?? 0, (float) $e['max_marks']);
        $e['passed'] = (int) $e['fails'] === 0;
    }
    return $list;
}

function fee_summary(int $studentId): array
{
    $r = row("SELECT COALESCE(SUM(amount - discount), 0) AS net, COALESCE(SUM(paid), 0) AS paid,
                     COALESCE(SUM(CASE WHEN status <> 'paid' AND due_date < CURDATE() THEN amount - discount - paid ELSE 0 END), 0) AS overdue
              FROM fee_invoices WHERE student_id = ?", [$studentId]);
    $r['balance'] = max(0, (float) $r['net'] - (float) $r['paid']);
    return $r;
}

/** Today's timetable rows filtered by a WHERE fragment on alias t. */
function periods_today(string $where, array $params): array
{
    $dow = (int) date('N');
    if ($dow === 7) return [];
    return rows("SELECT t.*, sb.name AS subject_name, sb.code AS subject_code, c.code AS course_code, u.name AS faculty_name
                 FROM timetable t JOIN subjects sb ON sb.id = t.subject_id JOIN courses c ON c.id = t.course_id
                 LEFT JOIN faculty f ON f.id = t.faculty_id LEFT JOIN users u ON u.id = f.user_id
                 WHERE t.day_of_week = ? AND $where ORDER BY t.start_time", array_merge([$dow], $params));
}

/** Horizontal day timeline used in the dashboard "today" panel. */
function render_periods(array $periods, bool $showClass = false): string
{
    if (!$periods) {
        return '<div class="periods-empty"><i class="bi bi-cup-hot me-1"></i>' . (date('N') == 7 ? 'It is Sunday. No classes are scheduled today.' : 'No classes are scheduled for the rest of today.') . '</div>';
    }
    $now = date('H:i:s');
    $html = '<div class="periods">';
    foreach ($periods as $p) {
        $state = $now >= $p['end_time'] ? ' done' : ($now >= $p['start_time'] ? ' now' : '');
        $html .= '<div class="period' . $state . '"><div class="period-time"><span>' . e(ftime($p['start_time'])) . ' – ' . e(ftime($p['end_time'])) . '</span>'
            . ($state === ' now' ? '<span>Now</span>' : '') . '</div>'
            . '<div class="period-name">' . e($p['subject_name']) . '</div>'
            . '<div class="period-meta">' . e($showClass ? $p['course_code'] . ' sem ' . $p['semester'] . ', room ' . $p['room'] : ($p['faculty_name'] ?? '') . ($p['room'] ? ', room ' . $p['room'] : '')) . '</div></div>';
    }
    return $html . '</div>';
}

function greeting(): string
{
    $h = (int) date('G');
    return $h < 12 ? 'Good morning' : ($h < 17 ? 'Good afternoon' : 'Good evening');
}

function first_name(string $name): string
{
    $n = preg_replace('/^(Dr\.|Prof\.|Mr\.|Mrs\.|Ms\.)\s+/i', '', $name);
    return explode(' ', $n)[0];
}

/** Monthly fee collection for the last $months months (oldest first). */
function monthly_collection(int $months = 6): array
{
    $start = date('Y-m-01', strtotime('-' . ($months - 1) . ' months', strtotime(date('Y-m-01'))));
    $data = [];
    foreach (rows("SELECT DATE_FORMAT(paid_on, '%Y-%m') AS ym, SUM(amount) AS total FROM fee_payments WHERE paid_on >= ? GROUP BY ym", [$start]) as $r) {
        $data[$r['ym']] = (float) $r['total'];
    }
    $labels = $values = [];
    for ($i = 0; $i < $months; $i++) {
        $ts = strtotime("+$i months", strtotime($start));
        $labels[] = date('M Y', $ts);
        $values[] = $data[date('Y-m', $ts)] ?? 0;
    }
    return [$labels, $values];
}

/** Daily attendance rate (present + late) for the last $days days, optional subject filter. */
function attendance_trend(int $days = 14, ?array $subjectIds = null): array
{
    $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $sql = "SELECT att_date, COUNT(*) AS total, SUM(status IN ('present','late')) AS attended FROM attendance WHERE att_date >= ?";
    $params = [$from];
    if ($subjectIds !== null) {
        $sql .= ' AND subject_id IN (' . in_marks($subjectIds) . ')';
        $params = array_merge($params, $subjectIds);
    }
    $map = [];
    foreach (rows($sql . ' GROUP BY att_date', $params) as $r) $map[$r['att_date']] = pct($r['attended'], $r['total']);
    $labels = $values = [];
    for ($i = 0; $i < $days; $i++) {
        $d = date('Y-m-d', strtotime("$from +$i days"));
        if (date('N', strtotime($d)) == 7) continue;
        $labels[] = date('d M', strtotime($d));
        $values[] = $map[$d] ?? null;
    }
    return [$labels, $values];
}

/** Raise an invoice for a student against a fee structure. Returns false if one already exists. */
function create_invoice(int $studentId, array $fs): bool
{
    $st = q('INSERT IGNORE INTO fee_invoices (invoice_no, student_id, fee_structure_id, amount, due_date) VALUES (?, ?, ?, ?, ?)',
        ['TMP-' . bin2hex(random_bytes(8)), $studentId, $fs['id'], $fs['amount'], $fs['due_date']]);
    if ($st->rowCount() === 0) return false;
    $id = last_id();
    q('UPDATE fee_invoices SET invoice_no = ? WHERE id = ?', [sprintf('INV-%06d', $id), $id]);
    return true;
}

/** Recalculate paid/status of an invoice from its payments. */
function refresh_invoice(int $invoiceId): void
{
    q("UPDATE fee_invoices i SET i.paid = (SELECT COALESCE(SUM(p.amount), 0) FROM fee_payments p WHERE p.invoice_id = i.id),
         i.status = CASE WHEN (SELECT COALESCE(SUM(p.amount), 0) FROM fee_payments p WHERE p.invoice_id = i.id) >= i.amount - i.discount THEN 'paid'
                         WHEN (SELECT COALESCE(SUM(p.amount), 0) FROM fee_payments p WHERE p.invoice_id = i.id) > 0 THEN 'partial' ELSE 'unpaid' END
       WHERE i.id = ?", [$invoiceId]);
}
