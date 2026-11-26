<?php
/**
 * config.php
 * Core bootstrap: credentials, hardened session, database connection, and the
 * auth / access layers (includes/auth.php, includes/access.php).
 *
 * Database credentials live in config.local.php (NOT committed - see
 * config.local.php.sample), or in the DB_HOST / DB_USER / DB_PASS / DB_NAME
 * environment variables. There is deliberately no password in this file.
 *
 * Which services are manageable is stored in the `service_settings` table, and
 * who may do what is stored in the users / user_permissions tables.
 */

// ---- Basic setup -----------------------------------------------------
error_reporting(E_ALL);
ini_set('display_errors', '0'); // keep off in production; logs still capture errors
ini_set('log_errors', '1');

define('BASE_DIR', __DIR__);
define('ICON_UPLOAD_DIR', BASE_DIR . '/assets/img/apps');

// ---- Credentials -----------------------------------------------------
// config.local.php may define DB_HOST, DB_USER, DB_PASS and DB_NAME.
if (is_file(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}
defined('DB_HOST') || define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
defined('DB_USER') || define('DB_USER', getenv('DB_USER') ?: 'dashboard');
defined('DB_PASS') || define('DB_PASS', getenv('DB_PASS') ?: '');
defined('DB_NAME') || define('DB_NAME', getenv('DB_NAME') ?: 'dashboard');

// Upgrade the database automatically on the first request after an update.
// Set DASHBOARD_AUTO_MIGRATE=0 to require `php bin/migrate.php` instead.
defined('AUTO_MIGRATE') || define('AUTO_MIGRATE', getenv('DASHBOARD_AUTO_MIGRATE') !== '0');

// ---- Session ---------------------------------------------------------
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');   // refuse session IDs the server didn't issue
    ini_set('session.use_only_cookies', '1');
    session_name('pidash_session');            // own name: doesn't collide with other PHP apps on this host
    session_set_cookie_params([
        'lifetime' => 0,                       // ends when the browser closes
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,                    // not readable from JavaScript
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/includes/migrations.php';

// ---- Database ------------------------------------------------------------

// Raw connection with no schema checks. bin/migrate.php uses this directly.
function connect_db(): PDO {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

function get_db(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    try {
        $pdo = connect_db();
    } catch (PDOException $e) {
        error_log('[Pi Dashboard] Database connection failed: ' . $e->getMessage());
        if (PHP_SAPI === 'cli') {
            throw $e;
        }
        http_response_code(500);
        header('Content-Type: text/plain');
        echo "Could not connect to the database.\n"
           . "Check the credentials in config.local.php (see config.local.php.sample).\n";
        exit;
    }
    ensure_schema($pdo);
    return $pdo;
}

// Schema lives in includes/migrations.php (versioned, re-runnable, locked).
// The common case - already up to date - costs one small query per request.
// No default admin is created here: the owner account is made by first-run
// setup (setup.php), or promoted from "admin" by the migration on an existing install.
function ensure_schema(PDO $pdo): void {
    if (Migrator::isUpToDate($pdo)) {
        return;
    }
    if (!AUTO_MIGRATE) {
        http_response_code(503);
        header('Content-Type: text/plain');
        echo "The database needs upgrading. Run: php bin/migrate.php\n";
        exit;
    }
    try {
        (new Migrator($pdo))->run();
    } catch (Throwable $e) {
        error_log('[Pi Dashboard] Database upgrade failed: ' . $e->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain');
        echo "Database upgrade failed. Check the server error log, or run: php bin/migrate.php\n";
        exit;
    }
}

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/access.php';

if (PHP_SAPI !== 'cli' && !is_dir(ICON_UPLOAD_DIR)) {
    @mkdir(ICON_UPLOAD_DIR, 0770, true);
}

// ---- Systemd helpers ---------------------------------------------------
// Shared between api/services.php and api/discover_services.php.

// Real systemd unit names are letters, digits, and : - _ . \ @ (the escape
// character shows up in templated units like getty@.service). We only need
// to be permissive enough to match real unit names while still rejecting
// anything that could break out of a shell argument.
function is_valid_unit_name(string $service): bool {
    return (bool) preg_match('/^[a-zA-Z0-9:_.@-]+$/', $service) && strlen($service) <= 150;
}

function service_status(string $service): array {
    $safe = escapeshellarg($service . '.service');
    $active = trim((string) @shell_exec("systemctl is-active $safe 2>/dev/null"));
    $enabled = trim((string) @shell_exec("systemctl is-enabled $safe 2>/dev/null"));
    return [
        'active'  => $active === 'active',
        'state'   => $active ?: 'unknown',
        'enabled' => $enabled === 'enabled',
    ];
}
