<?php
/** CSV exports used by Reports & analytics. */
require __DIR__ . '/includes/bootstrap.php';
require_role('admin', 'accountant');

$type = get('type');
$stamp = date('Ymd');
$finance = ['dues', 'payments'];
if (!in_array($type, $finance, true) && !is_role('admin')) deny('Only administrators can export academic data.');
log_activity('export', "Exported $type CSV");

switch ($type) {
    case 'students':
        csv_out("students-$stamp.csv", ['Roll no', 'Admission no', 'Name', 'Email', 'Phone', 'Course', 'Semester', 'Section', 'Gender', 'Date of birth', 'Guardian', 'Guardian phone', 'Admission date', 'Status'],
            rows('SELECT s.roll_no, s.admission_no, u.name, u.email, u.phone, c.code, s.semester, s.section, s.gender, s.dob, s.guardian_name, s.guardian_phone, s.admission_date, s.status
                  FROM students s JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id ORDER BY c.code, s.semester, s.roll_no'));
    case 'attendance':
        csv_out("attendance-summary-$stamp.csv", ['Roll no', 'Student', 'Course', 'Semester', 'Subject code', 'Subject', 'Classes', 'Attended', 'Absent', 'Attendance %'],
            rows("SELECT s.roll_no, u.name, c.code, s.semester, sb.code AS sc, sb.name AS sn, COUNT(a.id), SUM(a.status IN ('present','late')), SUM(a.status = 'absent'),
                         ROUND(100 * SUM(a.status IN ('present','late')) / COUNT(a.id), 1)
                  FROM attendance a JOIN students s ON s.id = a.student_id JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id JOIN subjects sb ON sb.id = a.subject_id
                  GROUP BY a.student_id, a.subject_id ORDER BY c.code, s.semester, s.roll_no, sb.code"));
    case 'results':
        csv_out("results-$stamp.csv", ['Exam', 'Course', 'Semester', 'Roll no', 'Student', 'Subject code', 'Subject', 'Marks', 'Max marks', 'Grade', 'Result'],
            rows("SELECT e.name, c.code, e.semester, s.roll_no, u.name AS student, sb.code AS sc, sb.name AS sn, r.marks, e.max_marks, r.grade,
                         IF(r.marks >= e.pass_marks, 'Pass', 'Fail')
                  FROM results r JOIN exams e ON e.id = r.exam_id AND e.is_published = 1 JOIN students s ON s.id = r.student_id JOIN users u ON u.id = s.user_id
                  JOIN subjects sb ON sb.id = r.subject_id JOIN courses c ON c.id = e.course_id ORDER BY e.start_date, c.code, s.roll_no, sb.code"));
    case 'dues':
        csv_out("fee-dues-$stamp.csv", ['Invoice', 'Roll no', 'Student', 'Course', 'Semester', 'Fee', 'Net amount', 'Paid', 'Balance', 'Due date', 'Days overdue', 'Parent phone'],
            rows("SELECT i.invoice_no, s.roll_no, u.name, c.code, s.semester, fs.title, i.amount - i.discount, i.paid, i.amount - i.discount - i.paid, i.due_date,
                         GREATEST(DATEDIFF(CURDATE(), i.due_date), 0), p.phone
                  FROM fee_invoices i JOIN students s ON s.id = i.student_id JOIN users u ON u.id = s.user_id JOIN courses c ON c.id = s.course_id
                  JOIN fee_structures fs ON fs.id = i.fee_structure_id LEFT JOIN users p ON p.id = s.parent_id
                  WHERE i.status <> 'paid' ORDER BY i.due_date, c.code, s.roll_no"));
    case 'payments':
        csv_out("payments-$stamp.csv", ['Receipt', 'Date', 'Roll no', 'Student', 'Invoice', 'Fee', 'Method', 'Reference', 'Amount', 'Collected by'],
            rows('SELECT p.receipt_no, p.paid_on, s.roll_no, u.name, i.invoice_no, fs.title, p.method, p.reference, p.amount, cu.name
                  FROM fee_payments p JOIN fee_invoices i ON i.id = p.invoice_id JOIN fee_structures fs ON fs.id = i.fee_structure_id
                  JOIN students s ON s.id = i.student_id JOIN users u ON u.id = s.user_id LEFT JOIN users cu ON cu.id = p.collected_by ORDER BY p.paid_on DESC, p.id DESC'));
    default:
        flash('error', 'Unknown export.');
        redirect('reports.php');
}
