<?php
/**
 * config.php
 * Core configuration: session bootstrap, MySQL connection, and auth helpers.
 *
 * Which services are manageable from the dashboard is no longer hardcoded
 * here — it lives in the `service_settings` table and is edited from the
 * Services page in the UI. The dashboard discovers every systemd service
 * on the machine; toggling one "on" adds a row to that table, which is the
 * only thing api/services.php will let you start/stop.
 */

// ---- Basic setup -----------------------------------------------------
error_reporting(E_ALL);
ini_set('display_errors', '0'); // keep off in production; logs still capture errors
ini_set('log_errors', '1');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

define('BASE_DIR', __DIR__);
define('ICON_UPLOAD_DIR', BASE_DIR . '/assets/img/apps');

// ---- Database connection -------------------------------------------------
// Uses environment variables if set (recommended), falling back to these
// defaults. Consider creating a dedicated MySQL user for this app instead
// of using root — see README.md for the SQL to do that.
define("DB_HOST", getenv("DB_HOST") ?: "localhost");
define("DB_USER", getenv("DB_USER") ?: "root");
define("DB_PASS", getenv("DB_PASS") ?: "10162008");
define("DB_NAME", getenv("DB_NAME") ?: "dashboard");

// ---- Database ------------------------------------------------------------
function get_db(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    ensure_schema($pdo);
    return $pdo;
}

// Idempotent: creates the dashboard's tables in the target database if they
// don't already exist, and seeds a default admin user. Safe to run on every
// request — CREATE TABLE IF NOT EXISTS / INSERT IGNORE are both no-ops once
// the schema is in place.
function ensure_schema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            username      VARCHAR(64) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS apps (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            name        VARCHAR(100) NOT NULL,
            url         VARCHAR(500) NOT NULL,
            icon        VARCHAR(64) NOT NULL DEFAULT 'bi-app',
            color       VARCHAR(7) NOT NULL DEFAULT '#0d6efd',
            sort_order  INT NOT NULL DEFAULT 0,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // The set of systemd services the dashboard is allowed to show/control.
    // `service` is the real unit name (without .service); presence of a row
    // here is what makes a service "managed" — api/services.php only ever
    // acts on services that have a row in this table.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS service_settings (
            service     VARCHAR(150) NOT NULL PRIMARY KEY,
            label       VARCHAR(150) NOT NULL,
            sort_order  INT NOT NULL DEFAULT 0,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Default admin user: username "admin", password "changeme".
    // Change this password from the account page immediately after first login.
    $stmt = $pdo->prepare("INSERT IGNORE INTO users (username, password_hash) VALUES (?, ?)");
    $stmt->execute(['admin', '$2b$12$J2IOQo/T9zYmFyHjhM7yv.kAI3zW4IPkoS5b8q.FPj6WD76IrJuru']);
}

// ---- Auth helpers ----------------------------------------------------
function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

function require_login(): void {
    if (!current_user()) {
        // If this is an API/AJAX call, respond with JSON 401 instead of redirecting.
        if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Not authenticated']);
            exit;
        }
        header('Location: login.php');
        exit;
    }
}

function verify_csrf(): void {
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Invalid CSRF token']);
        exit;
    }
}

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

if (!is_dir(ICON_UPLOAD_DIR)) {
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
