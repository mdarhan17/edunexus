<?php
/**
 * EduNexus - application configuration.
 * Default values match a fresh XAMPP install (MySQL user "root", empty password).
 */

// ---- Database -------------------------------------------------------------
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'sms_db');
define('DB_USER', 'root');
define('DB_PASS', '');

// ---- Application ----------------------------------------------------------
define('APP_NAME', 'EduNexus');
define('APP_TAGLINE', 'Student Management System');
define('INSTITUTION_NAME', 'EduNexus College of Science & Management');
define('INSTITUTION_ADDRESS', 'Kadri Hills Road, Mangaluru, Karnataka 575004');
define('APP_VERSION', '1.0.0');
define('APP_TIMEZONE', 'Asia/Kolkata');
define('APP_DEBUG', false);          // true shows detailed errors (development only)
define('CURRENCY', '₹');

// ---- Security -------------------------------------------------------------
define('SESSION_TIMEOUT', 3600);     // seconds of inactivity before auto logout
define('LOGIN_MAX_ATTEMPTS', 5);     // failed attempts allowed ...
define('LOGIN_LOCK_MINUTES', 15);    // ... within this window
define('MAX_UPLOAD_MB', 5);
define('MIN_ATTENDANCE', 75);        // % threshold for low-attendance alerts
