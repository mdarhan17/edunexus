<?php
/**
 * Bootstraps every request: config, error handling, secure session, DB, helpers, auth.
 */
require_once __DIR__ . '/../config/config.php';

date_default_timezone_set(APP_TIMEZONE);
mb_internal_encoding('UTF-8');
error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');

ob_start(); // lets pages send headers (redirects, CSV downloads) after the layout has started
define('ROOT_PATH', dirname(__DIR__));
define('STORAGE_PATH', ROOT_PATH . '/storage');

// Base URL is detected from the script location so the app works in any htdocs sub-folder.
$__base = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
if (basename($__base) === 'api') {
    $__base = str_replace('\\', '/', dirname($__base));
}
define('BASE_URL', rtrim($__base, '/'));
unset($__base);

// Security headers
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

// Hardened session
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('EDUNEXUS_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_URL === '' ? '/' : BASE_URL . '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/queries.php';

set_exception_handler(function (Throwable $e) {
    error_log((string) $e);
    if (!headers_sent()) {
        http_response_code(500);
    }
    if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) {
        echo json_encode(['error' => APP_DEBUG ? $e->getMessage() : 'Server error']);
        return;
    }
    $msg = APP_DEBUG ? e($e->getMessage()) . '<br><small>' . e($e->getFile()) . ':' . $e->getLine() . '</small>'
        : 'An unexpected error occurred. Please try again, or contact the administrator if it continues.';
    if ($e instanceof PDOException && !APP_DEBUG && str_contains($e->getMessage(), 'SQLSTATE[HY000] [')) {
        $msg = 'Cannot connect to the database. Start MySQL in the XAMPP control panel and check config/config.php.';
    }
    echo '<!doctype html><html><head><meta charset="utf-8"><title>Error</title><style>body{font-family:system-ui;background:#f3f5fa;display:grid;place-items:center;min-height:100vh;margin:0;color:#0e1a33}div{background:#fff;border:1px solid #e3e8f1;border-radius:14px;padding:32px 36px;max-width:520px}h1{font-size:20px;margin:0 0 8px}p{color:#5e6b85;line-height:1.6;margin:0}</style></head><body><div><h1>Something went wrong</h1><p>' . $msg . '</p></div></body></html>';
});

enforce_session_timeout();
