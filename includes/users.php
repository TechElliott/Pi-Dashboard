<?php
/**
 * includes/users.php
 *
 * Rules and data helpers for managing user accounts. Used by users.php,
 * user.php and api/users.php. The rules live here, in one place, so the pages
 * and the API can never disagree about who is allowed to do what.
 *
 *   owner  can manage every admin and user. Nobody (including the owner, from
 *          these pages) can change the owner account itself.
 *   admin  can manage regular users only.
 *   user   can manage nobody.
 *   Nobody manages themselves here; own-password changes go through account.php.
 */

// ---- Who may manage whom --------------------------------------------------

function can_manage_user(array $actor, array $target): bool {
    if (empty($actor['is_admin'])) {
        return false;
    }
    if ((int) $actor['id'] === (int) $target['id']) {
        return false;
    }
    if ($target['role'] === 'owner') {
        return false;
    }
    if ($actor['is_owner']) {
        return true; // admins and users
    }
    return $target['role'] === 'user'; // an admin: regular users only
}

/** Roles this actor is allowed to give someone. Nobody can create or assign 'owner'. */
function assignable_roles(array $actor): array {
    if (!empty($actor['is_owner'])) {
        return ['user', 'admin'];
    }
    return !empty($actor['is_admin']) ? ['user'] : [];
}

/** Plain-English reason the actor can't manage this account (for the read-only view). */
function unmanageable_reason(array $actor, array $target): string {
    if ((int) $actor['id'] === (int) $target['id']) {
        return 'This is your own account. Change your password from the Account page.';
    }
    if ($target['role'] === 'owner') {
        return 'The owner account is permanent and can\'t be changed from the dashboard. '
             . 'If its password is lost, use bin/reset-password.php on the server.';
    }
    return 'Only the owner can manage administrators.';
}

// ---- Validation and generation -------------------------------------------

function username_error(string $username): ?string {
    if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $username)) {
        return 'Username must be 3-64 characters: letters, numbers, dots, dashes and underscores.';
    }
    return null;
}

/** A random, readable temporary password like "Xk4m-Rt9p-Qw3n-Zb7c" (no look-alike characters). */
function generate_temp_password(): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $max = strlen($alphabet) - 1;
    $groups = [];
    for ($g = 0; $g < 4; $g++) {
        $chunk = '';
        for ($i = 0; $i < 4; $i++) {
            $chunk .= $alphabet[random_int(0, $max)];
        }
        $groups[] = $chunk;
    }
    return implode('-', $groups);
}

// ---- Loading --------------------------------------------------------------

function load_managed_user(PDO $db, int $id): ?array {
    $stmt = $db->prepare(
        'SELECT u.id, u.username, u.role, u.is_active, u.must_change_password, u.auth_version, u.created_by,
                UNIX_TIMESTAMP(u.created_at) AS created_ts, UNIX_TIMESTAMP(u.last_login_at) AS last_login_ts,
                u.last_login_ip, c.username AS created_by_name
           FROM users u LEFT JOIN users c ON c.id = u.created_by
          WHERE u.id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $row['id'] = (int) $row['id'];
    $row['is_active'] = (bool) (int) $row['is_active'];
    $row['must_change_password'] = (bool) (int) $row['must_change_password'];
    return $row;
}

function list_users_with_summary(PDO $db): array {
    return $db->query(
        "SELECT u.id, u.username, u.role, u.is_active, u.must_change_password,
                UNIX_TIMESTAMP(u.last_login_at) AS last_login_ts, c.username AS created_by_name,
                (SELECT COUNT(*) FROM user_permissions p WHERE p.user_id = u.id) AS perm_count,
                (SELECT COUNT(*) FROM user_service_access s JOIN service_settings ss ON ss.service = s.service
                  WHERE s.user_id = u.id AND ss.admin_only = 0) AS svc_count,
                (SELECT COUNT(*) FROM app_user_access x JOIN apps a ON a.id = x.app_id
                  WHERE x.user_id = u.id AND a.visibility = 'specific') AS app_count
           FROM users u LEFT JOIN users c ON c.id = u.created_by
          ORDER BY FIELD(u.role, 'owner', 'admin', 'user'), u.username"
    )->fetchAll();
}

/** Everything granted to one user, exactly as stored. */
function user_access_state(PDO $db, int $id): array {
    $p = $db->prepare('SELECT permission FROM user_permissions WHERE user_id = ? ORDER BY permission');
    $p->execute([$id]);

    $s = $db->prepare('SELECT service, can_control FROM user_service_access WHERE user_id = ? ORDER BY service');
    $s->execute([$id]);
    $services = [];
    foreach ($s->fetchAll() as $r) {
        $services[$r['service']] = (int) $r['can_control'] ? 'control' : 'view';
    }

    $a = $db->prepare('SELECT app_id FROM app_user_access WHERE user_id = ? ORDER BY app_id');
    $a->execute([$id]);

    return [
        'permissions' => $p->fetchAll(PDO::FETCH_COLUMN),
        'services'    => $services,
        'apps'        => array_map('intval', $a->fetchAll(PDO::FETCH_COLUMN)),
    ];
}

/**
 * A fingerprint of everything an admin can edit about a user. The editor sends the
 * fingerprint it loaded; if it has changed by the time of saving, someone else edited
 * this person in the meantime and the save is refused rather than silently overwriting.
 * (Last-sign-in time is deliberately not part of it, or signing in would cause conflicts.)
 */
function user_access_version(array $state, array $user): string {
    ksort($state['services']);
    return sha1(json_encode([
        $user['role'], (bool) $user['is_active'],
        array_values($state['permissions']), $state['services'], array_values($state['apps']),
    ]));
}

function current_access_version(PDO $db, int $id): string {
    return user_access_version(user_access_state($db, $id), load_managed_user($db, $id));
}

/** Apps whose visibility is "specific users": the only ones a per-user grant means anything for. */
function specific_apps(PDO $db): array {
    return $db->query("SELECT id, name FROM apps WHERE visibility = 'specific' ORDER BY sort_order ASC, id ASC")->fetchAll();
}

// ---- Permission helpers ---------------------------------------------------

/** Permissions that need an explicit confirmation before being granted. */
function risky_permissions(array $keys): array {
    $registry = permission_registry();
    return array_values(array_filter($keys, fn($k) => in_array($registry[$k]['risk'] ?? '', ['high', 'critical'], true)));
}

/**
 * Presets only tick boxes; nothing is stored about which preset was used.
 * None of them includes reboot, shutdown, manage services or PHP info.
 */
function permission_presets(): array {
    return [
        ['key' => 'viewer',      'label' => 'Viewer',      'desc' => 'See the system overview and all services.',
         'permissions' => ['view_overview', 'view_services']],
        ['key' => 'operator',    'label' => 'Operator',    'desc' => 'Viewer, plus Apache status, service details, and starting/stopping/restarting services.',
         'permissions' => ['view_overview', 'view_services', 'view_apache', 'view_service_details', 'services_control']],
        ['key' => 'app_manager', 'label' => 'App manager', 'desc' => 'Add, edit, delete and set visibility for apps.',
         'permissions' => ['apps_add', 'apps_edit', 'apps_delete', 'apps_set_visibility']],
    ];
}

function risk_badge_class(string $risk): string {
    return match ($risk) {
        'critical' => 'bg-danger',
        'high'     => 'bg-warning text-dark',
        'medium'   => 'bg-info text-dark',
        default    => 'bg-secondary',
    };
}

function role_badge_class(string $role): string {
    return match ($role) {
        'owner' => 'bg-primary',
        'admin' => 'bg-info text-dark',
        default => 'bg-secondary',
    };
}

// ---- Display --------------------------------------------------------------

function time_ago(?int $ts): string {
    if (!$ts) {
        return 'Never';
    }
    $d = time() - $ts;
    if ($d < 60) {
        return 'Just now';
    }
    if ($d < 3600) {
        return floor($d / 60) . ' min ago';
    }
    if ($d < 86400) {
        return floor($d / 3600) . ' h ago';
    }
    if ($d < 86400 * 30) {
        return floor($d / 86400) . ' d ago';
    }
    return date('Y-m-d', $ts);
}

// ---- API helpers ----------------------------------------------------------

/** Ask the caller to confirm before we go ahead; the client re-sends with confirmed=true. */
function confirm_required(string $message, array $items = []): never {
    json_error(409, $message, ['code' => 'confirm_required', 'items' => $items]);
}

/** Load a target the actor may manage, or stop with 404 / 403. */
function target_or_fail(PDO $db, array $actor, $id): array {
    $user = load_managed_user($db, (int) $id);
    if (!$user) {
        json_error(404, 'User not found.');
    }
    if (!can_manage_user($actor, $user)) {
        audit('user_manage_denied', $user['username'], ['role' => $user['role']]);
        forbidden();
    }
    return $user;
}

/**
 * Start a transaction, lock the user's row, re-check that the actor may still manage
 * them, and refuse if the editor's copy is out of date. On success the caller is
 * inside the transaction and must commit.
 *
 * @return array{0:array,1:array} [user, state]
 */
function lock_target(PDO $db, array $actor, int $id, string $clientVersion): array {
    if ($clientVersion === '') {
        json_error(400, 'Missing version. Reload the page and try again.');
    }
    $db->beginTransaction();
    $lock = $db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
    $lock->execute([$id]);
    if (!$lock->fetchColumn()) {
        $db->rollBack();
        json_error(404, 'User not found.');
    }
    $user = load_managed_user($db, $id);
    if (!can_manage_user($actor, $user)) {
        $db->rollBack();
        audit('user_manage_denied', $user['username'], ['role' => $user['role']]);
        forbidden();
    }
    $state = user_access_state($db, $id);
    if (!hash_equals(user_access_version($state, $user), $clientVersion)) {
        $db->rollBack();
        json_error(409, 'Someone else changed this user while you were editing. Reload the page to see their latest settings.',
            ['code' => 'conflict']);
    }
    return [$user, $state];
}
