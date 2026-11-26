<?php
/**
 * includes/auth.php
 *
 * Authentication, roles, permissions, request guards, CSRF, audit logging and
 * login throttling. Everything is default-deny: a permission that is not
 * explicitly granted (or an unknown permission name) is refused.
 *
 * Roles
 *   owner  exactly one, permanent, can do everything incl. managing admins
 *   admin  can do everything except manage other admins
 *   user   can only do what the admin has ticked in user_permissions
 *
 * The user is re-read from the database on EVERY request (never trusted from
 * the session alone), so disabling an account, changing its permissions or
 * bumping auth_version takes effect immediately.
 */

// A real bcrypt hash of a random string. Verified against when the username
// doesn't exist so "unknown user" and "wrong password" take the same time.
const DUMMY_PASSWORD_HASH = '$2y$10$Scwp/h3D3jSmzzigMzrdrOi98P5k6QutAIGMZias6aFdCmpMih/5.';

// ---- Small utilities ------------------------------------------------------

function client_ip(): string {
    // REMOTE_ADDR only. X-Forwarded-For is attacker-controlled unless a trusted
    // proxy sets it, and this app is meant to be reached directly on the LAN.
    return $_SERVER['REMOTE_ADDR'] ?? 'cli';
}

function is_https(): bool {
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

// Based on the script's own path, so it still works if the dashboard is
// installed in a subfolder (the old check assumed the URL started with /api/).
function is_api_request(): bool {
    return str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
}

function json_error(int $status, string $message, array $extra = []): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message] + $extra);
    exit;
}

function get_setting(string $key, string $default = ''): string {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach (get_db()->query('SELECT `key`, `value` FROM settings') as $row) {
                $cache[$row['key']] = $row['value'];
            }
        } catch (Throwable $e) {
            error_log('[Pi Dashboard] Could not read settings: ' . $e->getMessage());
        }
    }
    return $cache[$key] ?? $default;
}

// ---- Permission registry --------------------------------------------------
// The single source of truth for what can be granted. The admin UI is built
// from this list, and can() refuses anything not in it.

function permission_registry(): array {
    return [
        'view_overview'        => ['group' => 'Monitoring', 'risk' => 'low',      'label' => 'View system overview',   'desc' => 'CPU, memory, disk and temperature.'],
        'view_services'        => ['group' => 'Monitoring', 'risk' => 'low',      'label' => 'View all services',      'desc' => 'See every managed service and its status (except admin-only ones).'],
        'view_service_details' => ['group' => 'Monitoring', 'risk' => 'medium',   'label' => 'View service details',   'desc' => 'PID, memory, uptime and recent log lines for services they can see.'],
        'view_apache'          => ['group' => 'Monitoring', 'risk' => 'low',      'label' => 'View Apache status',     'desc' => 'The Apache status page.'],
        'view_phpinfo'         => ['group' => 'Monitoring', 'risk' => 'medium',   'label' => 'View PHP info',          'desc' => 'Full PHP configuration: file paths, modules and settings.'],
        'services_control'     => ['group' => 'Services',   'risk' => 'high',     'label' => 'Control all services',   'desc' => 'Start, stop and restart any non-admin-only service. Per-service access can be granted instead.'],
        'services_manage'      => ['group' => 'Services',   'risk' => 'high',     'label' => 'Manage service list',    'desc' => 'Choose which system services appear in the dashboard, and rename them.'],
        'apps_add'             => ['group' => 'Apps',       'risk' => 'low',      'label' => 'Add apps',               'desc' => 'Create app tiles. They start Hidden and only the creator and admins can see them.'],
        'apps_edit'            => ['group' => 'Apps',       'risk' => 'medium',   'label' => 'Edit apps',              'desc' => 'Change and reorder app tiles they can see.'],
        'apps_delete'          => ['group' => 'Apps',       'risk' => 'medium',   'label' => 'Delete apps',            'desc' => 'Delete app tiles they can see.'],
        'apps_set_visibility'  => ['group' => 'Apps',       'risk' => 'medium',   'label' => 'Set app visibility',     'desc' => 'Decide who can see an app: everyone, signed-in users, specific users or admins only.'],
        'power_reboot'         => ['group' => 'Power',      'risk' => 'high',     'label' => 'Restart the server',     'desc' => 'Reboot the Pi.'],
        'power_shutdown'       => ['group' => 'Power',      'risk' => 'high',     'label' => 'Shut down the server',   'desc' => 'Power the Pi off. It cannot be turned back on remotely.'],
        'view_audit'           => ['group' => 'Admin',      'risk' => 'low',      'label' => 'View audit log',         'desc' => 'See who did what and when.'],
    ];
}

// ---- Current user ---------------------------------------------------------

/** Forget the login without destroying the session (CSRF etc. keep working). */
function forget_login(): void {
    unset($_SESSION['uid'], $_SESSION['auth_version'], $_SESSION['last_seen']);
}

/**
 * @return array{id:int,username:string,role:string,is_owner:bool,is_admin:bool,
 *               must_change_password:bool,permissions:string[]}|null
 */
function current_user(bool $refresh = false): ?array {
    static $loaded = false, $user = null;
    if ($refresh) {
        $loaded = false;
        $user = null;
    }
    if ($loaded) {
        return $user;
    }
    $loaded = true;

    $uid = (int) ($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        return null;
    }

    $db = get_db();
    $stmt = $db->prepare('SELECT id, username, role, is_active, auth_version, must_change_password FROM users WHERE id = ?');
    $stmt->execute([$uid]);
    $row = $stmt->fetch();

    if (!$row || !(int) $row['is_active'] || (int) $row['auth_version'] !== (int) ($_SESSION['auth_version'] ?? 0)) {
        forget_login();
        return null;
    }

    $idleSeconds = max(5, (int) get_setting('session_idle_minutes', '120')) * 60;
    $last = (int) ($_SESSION['last_seen'] ?? 0);
    if ($last > 0 && time() - $last > $idleSeconds) {
        forget_login();
        $_SESSION['login_notice'] = 'Your session expired. Please sign in again.';
        return null;
    }
    // Background polling (GETs to /api/) must not count as activity, otherwise an
    // open tab would keep the session alive forever and the idle timeout would be pointless.
    $passive = is_api_request() && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
    if (!$passive) {
        $_SESSION['last_seen'] = time();
    }

    $permissions = [];
    if ($row['role'] === 'user') {
        $p = $db->prepare('SELECT permission FROM user_permissions WHERE user_id = ?');
        $p->execute([$uid]);
        $permissions = $p->fetchAll(PDO::FETCH_COLUMN);
    }

    $user = [
        'id'                   => (int) $row['id'],
        'username'             => $row['username'],
        'role'                 => $row['role'],
        'is_owner'             => $row['role'] === 'owner',
        'is_admin'             => in_array($row['role'], ['owner', 'admin'], true),
        'must_change_password' => (bool) (int) $row['must_change_password'],
        'permissions'          => $permissions,
    ];
    return $user;
}

function user_can(?array $user, string $permission): bool {
    if (!$user) {
        return false;
    }
    if (!isset(permission_registry()[$permission])) {
        error_log("[Pi Dashboard] Unknown permission '$permission' was checked and refused.");
        return false;
    }
    return $user['is_admin'] || in_array($permission, $user['permissions'], true);
}

function can(string $permission): bool {
    return user_can(current_user(), $permission);
}

function is_admin(): bool {
    $u = current_user();
    return $u !== null && $u['is_admin'];
}

function is_owner(): bool {
    $u = current_user();
    return $u !== null && $u['is_owner'];
}

function owner_exists(): bool {
    static $exists = null;
    if ($exists === null) {
        $exists = (bool) get_db()->query("SELECT 1 FROM users WHERE role = 'owner' LIMIT 1")->fetchColumn();
    }
    return $exists;
}

// ---- Request guards -------------------------------------------------------

/** Only same-site relative page names are accepted as a post-login destination. */
function safe_next(?string $next): string {
    $next = (string) $next;
    if ($next !== '' && strlen($next) <= 200
        && preg_match('#^[A-Za-z0-9_\-]+(\.php)?(\?[A-Za-z0-9_=&\-]*)?$#', $next)) {
        return $next;
    }
    return 'index.php';
}

function require_login(bool $allowPasswordChange = false): array {
    $u = current_user();
    if (!$u) {
        if (is_api_request()) {
            json_error(401, 'Not authenticated');
        }
        $next = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $page = basename($_SERVER['SCRIPT_NAME'] ?? '');
            $qs = $_SERVER['QUERY_STRING'] ?? '';
            $candidate = $page . ($qs !== '' ? '?' . $qs : '');
            if ($page !== 'index.php' && safe_next($candidate) === $candidate) {
                $next = '?next=' . urlencode($candidate);
            }
        }
        header('Location: login.php' . $next);
        exit;
    }
    if ($u['must_change_password'] && !$allowPasswordChange) {
        if (is_api_request()) {
            json_error(403, 'You must change your password before continuing.', ['code' => 'password_change_required']);
        }
        header('Location: account.php?force=1');
        exit;
    }
    return $u;
}

function render_forbidden(): never {
    http_response_code(403);
    $pageTitle = 'Access denied';
    $active = '';
    include __DIR__ . '/header.php';
    echo '<div class="row justify-content-center"><div class="col-md-8 col-lg-6">'
        . '<div class="card"><div class="card-body text-center py-5">'
        . '<i class="bi bi-shield-lock display-4 text-secondary"></i>'
        . '<h1 class="h4 mt-3">Access denied</h1>'
        . '<p class="text-secondary mb-4">Your account doesn\'t have permission to view this page. '
        . 'If you think it should, ask an administrator.</p>'
        . '<a class="btn btn-outline-secondary" href="index.php">Back to dashboard</a>'
        . '</div></div></div></div>';
    include __DIR__ . '/footer.php';
    exit;
}

function forbidden(): never {
    if (is_api_request()) {
        json_error(403, 'You don\'t have permission to do that.');
    }
    render_forbidden();
}

function require_permission(string $permission): array {
    $u = require_login();
    if (!user_can($u, $permission)) {
        forbidden();
    }
    return $u;
}

/** Any of the listed permissions is enough. */
function require_any_permission(array $permissions): array {
    $u = require_login();
    foreach ($permissions as $p) {
        if (user_can($u, $p)) {
            return $u;
        }
    }
    forbidden();
}

function require_admin(): array {
    $u = require_login();
    if (!$u['is_admin']) {
        forbidden();
    }
    return $u;
}

function require_owner(): array {
    $u = require_login();
    if (!$u['is_owner']) {
        forbidden();
    }
    return $u;
}

// ---- CSRF -----------------------------------------------------------------

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(): void {
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    // Both sides must be non-empty: a session that never issued a token and a request that
    // sends none would otherwise compare equal ('' === '') and sail through.
    if ($expected === '' || !is_string($token) || $token === '' || !hash_equals($expected, $token)) {
        if (is_api_request()) {
            json_error(403, 'Invalid CSRF token');
        }
        http_response_code(403);
        header('Content-Type: text/plain');
        echo "Your security token has expired. Go back, reload the page and try again.\n";
        exit;
    }
}

// ---- Audit log ------------------------------------------------------------

/**
 * Record something worth knowing later. Never throws: a logging problem must
 * not break the action being logged.
 *
 * @param array|null $actor ['id'=>?int,'username'=>?string]; defaults to the signed-in user
 */
function audit(string $action, ?string $target = null, array $details = [], ?array $actor = null): void {
    try {
        $actor ??= current_user() ?? ['id' => null, 'username' => null];
        get_db()->prepare(
            'INSERT INTO audit_log (user_id, username, action, target, details, ip) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $actor['id'] ?? null,
            isset($actor['username']) ? substr((string) $actor['username'], 0, 64) : null,
            substr($action, 0, 64),
            $target !== null ? substr($target, 0, 255) : null,
            $details ? json_encode($details, JSON_UNESCAPED_SLASHES) : null,
            substr(client_ip(), 0, 45),
        ]);
    } catch (Throwable $e) {
        error_log('[Pi Dashboard] Audit log write failed: ' . $e->getMessage());
    }
}

// ---- Passwords ------------------------------------------------------------

function password_policy_error(string $password, string $username = ''): ?string {
    if (strlen($password) < 10) {
        return 'Password must be at least 10 characters.';
    }
    if (strlen($password) > 72) {
        // bcrypt silently ignores everything after 72 bytes; better to say so than pretend.
        return 'Password must be 72 characters or fewer.';
    }
    $lower = strtolower($password);
    if ($username !== '' && $lower === strtolower($username)) {
        return 'Password can\'t be the same as the username.';
    }
    $common = ['password123', 'changeme123', 'raspberrypi', 'administrator', '1234567890', '0123456789',
               'qwertyuiop', 'password1234', 'letmein1234', 'welcome1234'];
    if (in_array($lower, $common, true)) {
        return 'That password is too common. Choose something less guessable.';
    }
    return null;
}

// ---- Login throttling -----------------------------------------------------
// Three independent limits, so one person can't lock the owner out of their own
// server from one machine, but guessing from many places still gets stopped:
//   same username from the same IP : max_failed_logins          (default 5)
//   any username from one IP       : max_failed_logins x 4
//   one username from anywhere     : max_failed_logins x 4

/** @return int seconds the caller must wait, or 0 if allowed */
function login_throttle_remaining(string $username, string $ip): int {
    $db = get_db();
    $max = max(3, (int) get_setting('max_failed_logins', '5'));
    $window = max(1, (int) get_setting('lockout_minutes', '15')) * 60;

    $checks = [
        [$max,     'username = ? AND ip = ?', [$username, $ip]],
        [$max * 4, 'ip = ?',                  [$ip]],
        [$max * 4, 'username = ?',            [$username]],
    ];
    $wait = 0;
    foreach ($checks as [$limit, $where, $params]) {
        $stmt = $db->prepare(
            "SELECT UNIX_TIMESTAMP(attempted_at) AS ts, UNIX_TIMESTAMP() AS now
               FROM login_attempts
              WHERE success = 0 AND $where AND attempted_at > (NOW() - INTERVAL $window SECOND)
              ORDER BY attempted_at ASC"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        if (count($rows) >= $limit) {
            // The lock lifts when enough old failures age out of the window.
            $pivot = $rows[count($rows) - $limit];
            $wait = max($wait, (int) $pivot['ts'] + $window - (int) $pivot['now']);
        }
    }
    return max(0, $wait);
}

function login_record_attempt(string $username, string $ip, bool $success): void {
    $db = get_db();
    $username = substr($username, 0, 64);
    $db->prepare('INSERT INTO login_attempts (username, ip, success) VALUES (?, ?, ?)')
       ->execute([$username, $ip, $success ? 1 : 0]);
    if ($success) {
        // A good login clears that user's failure streak from that address.
        $db->prepare('DELETE FROM login_attempts WHERE success = 0 AND username = ? AND ip = ?')
           ->execute([$username, $ip]);
        $db->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 7 DAY)');
    }
}
