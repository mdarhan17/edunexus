# EduNexus — Student Management System

A complete, database-driven Student Management System built with **Core PHP 8, MySQL (PDO), Bootstrap 5, Chart.js, HTML5, CSS3 and vanilla JavaScript**. It runs on XAMPP with no framework and no internet connection (all libraries and fonts are bundled).

Five roles each get their own login portal and dashboard: **Super Admin, Faculty, Student, Accountant and Parent**.

---

## 1. Quick start on XAMPP (Windows, macOS or Linux)

1. Install XAMPP 8.x from apachefriends.org (it includes PHP 8 and MySQL/MariaDB).
2. Copy the **sms** folder into the XAMPP web root:
   - Windows: C:\xampp\htdocs\sms
   - macOS: /Applications/XAMPP/htdocs/sms
   - Linux: /opt/lampp/htdocs/sms
3. Open the XAMPP Control Panel and start **Apache** and **MySQL**.
4. Open phpMyAdmin at http://localhost/phpmyadmin, choose **Import**, select **database.sql** from the sms folder and click **Go**.
   The script creates the **sms_db** database, all tables, relationships and sample data.
5. Open http://localhost/sms in your browser and sign in with a demo account below.

Prefer the command line? From the sms folder run:

```bash
# Windows (XAMPP shell)
mysql -u root < database.sql

# macOS / Linux
/Applications/XAMPP/bin/mysql -u root < database.sql      # macOS
/opt/lampp/bin/mysql -u root < database.sql               # Linux
```

If your MySQL root user has a password, or you use another database name, edit **config/config.php**.

## 2. Demo credentials

On the login page, pick the portal tab and select a row in the **Demo accounts** box to fill the form.

| Portal | Email | Password |
|---|---|---|
| Super Admin | admin@edunexus.edu | Admin@123 |
| Faculty | faculty@edunexus.edu | Faculty@123 |
| Student | student@edunexus.edu | Student@123 |
| Accountant | accountant@edunexus.edu | Accountant@123 |
| Parent | parent@edunexus.edu | Parent@123 |

Every generated faculty member, student and parent uses the same password as their role (for example, any student account uses Student@123). The demo parent has two children (Arjun in BCA semester 5 and Diya in BBA semester 1) so you can try the child switcher.

Sample dates (attendance, exams, fee due dates, payments, assignments) are written relative to the day you import the database, so dashboards always look current. Re-import database.sql at any time to reset the demo.

## 3. Features by module

| Module | What it does |
|---|---|
| Secure authentication | Separate portal per role, bcrypt password hashing, session fixation protection, idle timeout, login rate limiting (5 failed attempts per 15 minutes), CSRF tokens on every form |
| Student management | Admit, edit, delete, search, filter, sort, paginate, CSV export, photo upload, parent linking, class promotion (final semester students become graduated), full student profile with attendance, results, fees and assignments |
| Faculty management | Staff records with department, designation, subject load, login account and photo |
| Departments | Card view with head of department and course, faculty and student counts |
| Courses | Programmes per department with duration and semesters |
| Subjects | Per course and semester, credits, type, assigned faculty and attendance health |
| Attendance | Faculty mark a class register (present, absent, late, excused) with one-click "all present"; parents and students are notified of absences; date-range report per subject with chart and CSV; students and parents see per-subject percentages and history |
| Timetable | Weekly grid per class; click a free slot to add a period; class, faculty and room clashes are blocked; faculty see their own week; students and parents see their class |
| Examinations | Schedule exams per class, track how many marks are entered, publish or unpublish results (students and parents are notified) |
| Results | Faculty enter marks per subject with live grade preview; result sheet with totals, percentage, grade, rank, pass/fail, grade distribution chart, print and CSV; students and parents get a printable statement of marks and a progress chart |
| Fees | Fee structures per class, one-click invoice generation, payment collection with receipts (amount in words), concessions, overdue tracking, payment register with CSV |
| Assignments | Faculty publish work with attachments, students submit files or text and can resubmit until graded, late submissions are flagged, faculty grade with feedback |
| Leave management | Students, faculty and accountants apply; parents apply for their child; overlapping requests are blocked; faculty review student leave and the admin reviews everyone; applicants and parents are notified |
| Notices | Audience (everyone, students, parents, faculty, accounts), priority, scheduled publish and expiry dates, attachments, notifications to the audience |
| Parent dashboard | Child switcher, today's timetable, attendance ring, absences, results trend, fee balance and notices |
| Reports and analytics | Enrolment, attendance by course, pass rate by class, top performers, students below 75% attendance, monthly collection, invoice status, largest overdue balances, five CSV exports |
| Notifications and search | Bell with live unread count and dropdown, full notification page; global search (Ctrl K) across students, faculty, subjects, invoices and notices, filtered by role |

## 4. Folder structure

```
sms/
├── index.php, login.php, logout.php, dashboard.php
├── students.php, student_view.php, faculty.php, users.php, profile.php
├── departments.php, courses.php, subjects.php, timetable.php
├── attendance.php, exams.php, results.php
├── fees.php, receipt.php, assignments.php, assignment_view.php
├── leaves.php, notices.php, notifications.php, reports.php, export.php, download.php
├── api/              search.php, notifications.php (JSON endpoints)
├── dashboards/       admin, faculty, student, accountant, parent (+ shared _learner.php)
├── includes/         bootstrap, db (PDO), auth (RBAC), helpers, queries, layout, header, footer
├── config/           config.php (database and app settings)
├── assets/
│   ├── css/app.css   design system (tokens, components, dark theme, responsive, print)
│   ├── js/app.js     modals, toasts, theme, search, notifications, charts
│   ├── img/          logo
│   ├── uploads/      public avatars (script execution blocked)
│   └── vendor/       Bootstrap 5.3, Bootstrap Icons, Chart.js 4, IBM Plex Sans (offline)
├── storage/          private uploads, served only through download.php after a permission check
└── database.sql      schema, foreign keys and sample data
```

## 5. Database design

20 InnoDB tables with foreign keys: users, departments, courses, faculty, students, subjects, attendance, timetable, exams, results, fee_structures, fee_invoices, fee_payments, assignments, assignment_submissions, leave_requests, notices, notifications, activity_logs, login_attempts.

Key relationships:

- users 1–1 students / faculty (each student and faculty member has one login)
- users (parent) 1–many students
- departments 1–many courses 1–many subjects; faculty 1–many subjects
- students many–many subjects through attendance and results
- exams belong to a course and semester; results are unique per exam, subject and student
- fee_structures 1–many fee_invoices 1–many fee_payments
- assignments 1–many assignment_submissions (unique per student)

Deletes cascade where data belongs to a parent record (a student's attendance, marks and fees) and are blocked where deletion would orphan live data (a department that still has courses, a course with enrolled students, a fee with payments).

## 6. Security

- PDO prepared statements everywhere (real prepares, emulation off)
- password_hash / password_verify with automatic rehash
- CSRF token on every POST form and AJAX call
- Role checks on every page and every action, plus ownership checks (faculty can only mark or grade their own subjects; parents only see their own children)
- Output escaping with htmlspecialchars; JSON embedded safely
- Uploads checked by extension and real MIME type, size-limited, renamed randomly; private files live in storage/ (blocked by .htaccess) and are streamed by download.php only to permitted users; script execution is disabled in assets/uploads
- Session cookie is HttpOnly and SameSite=Lax; session ID regenerated at login and password change; idle timeout
- Login throttling, account deactivation, audit log of key actions
- CSV exports guard against spreadsheet formula injection
- Security headers: X-Frame-Options, X-Content-Type-Options, Referrer-Policy

## 7. Configuration

Edit **config/config.php**:

```php
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'sms_db');
define('DB_USER', 'root');
define('DB_PASS', '');           // XAMPP default is empty
define('APP_DEBUG', false);      // true shows detailed errors while developing
define('SESSION_TIMEOUT', 3600); // seconds
define('MIN_ATTENDANCE', 75);    // attendance requirement in %
```

The app detects its own URL, so it works in any htdocs sub-folder (for example http://localhost/my-project).

## 8. Troubleshooting

| Problem | Fix |
|---|---|
| "Cannot connect to the database" | Start MySQL in XAMPP, import database.sql, and check the credentials in config/config.php |
| Port 80 or 3306 already in use | Stop Skype/IIS/another MySQL, or change the port in XAMPP and use http://localhost:PORT/sms |
| Uploads fail | Make sure the storage/ and assets/uploads/ folders are writable, and that the fileinfo extension is enabled in php.ini (it is on by default in XAMPP) |
| Login says too many attempts | Wait 15 minutes, or run: DELETE FROM login_attempts; in phpMyAdmin |
| Blank page | Set APP_DEBUG to true in config/config.php to see the error |

## 9. Requirements

- PHP 8.0 or newer with pdo_mysql and fileinfo (both enabled in XAMPP)
- MySQL 5.7+ or MariaDB 10.3+
- Any modern browser; the interface is responsive from phones to wide desktop screens and has a light and dark theme
