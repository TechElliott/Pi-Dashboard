<?php
/**
 * api/users.php  -  every user-management action. POST only: {"action": "...", ...}
 *
 *   create           make an account (temporary password, forced change at first sign-in)
 *   save_access      replace a regular user's permissions, service access and app access
 *   set_role         owner only: promote a user to admin / demote an admin to user
 *   set_active       disable or re-enable an account
 *   reset_password   new temporary password, signs the account out everywhere
 *   revoke_sessions  sign the account out everywhere
 *   delete           delete an account (typed-username confirmation)
 *
 * Admins and the owner only. Who may manage whom is decided by can_manage_user()
 * in includes/users.php, checked again here for every action.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/users.php';

$actor = require_admin();
header('Content-Type: application/json');
header('Cache-Control: no-store'); // responses can carry a one-time temporary password

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_error(405, 'Method not allowed');
}
verify_csrf();

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    json_error(400, 'Invalid request.');
}
$action = (string) ($input['action'] ?? '');
$confirmed = !empty($input['confirmed']);
$db = get_db();
$registry = permission_registry();

switch ($action) {

    // ---------------------------------------------------------------- create
    case 'create':
        $username = trim((string) ($input['username'] ?? ''));
        $role = (string) ($input['role'] ?? 'user');

        if (($problem = username_error($username)) !== null) {
            json_error(400, $problem);
        }
        if (!in_array($role, ['user', 'admin'], true)) {
            json_error(400, 'Invalid role.');
        }
        if (!in_array($role, assignable_roles($actor), true)) {
            audit('user_manage_denied', $username, ['attempted_role' => $role]);
            forbidden();
        }
        if ($role === 'admin' && !$confirmed) {
            confirm_required(
                'Administrators have full access to everything except managing other administrators, and can create and manage regular users.',
                ['Create ' . $username . ' as an administrator']
            );
        }

        $generate = !empty($input['generate']);
        $password = $generate ? generate_temp_password() : (string) ($input['password'] ?? '');
        if (!$generate && ($problem = password_policy_error($password, $username)) !== null) {
            json_error(400, $problem);
        }

        try {
            $db->prepare('INSERT INTO users (username, password_hash, role, must_change_password, created_by) VALUES (?, ?, ?, 1, ?)')
               ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role, $actor['id']]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                json_error(409, 'That username is already taken.', ['code' => 'username_taken']);
            }
            throw $e;
        }
        $newId = (int) $db->lastInsertId();
        audit('user_created', $username, ['id' => $newId, 'role' => $role]);

        $out = ['success' => true, 'id' => $newId];
        if ($generate) {
            $out['temp_password'] = $password; // shown once, never stored or logged
        }
        echo json_encode($out);
        break;

    // ----------------------------------------------------------- save_access
    case 'save_access':
        $id = (int) ($input['id'] ?? 0);
        $target = target_or_fail($db, $actor, $id);
        if ($target['role'] !== 'user') {
            json_error(400, 'Administrators already have full access; there is nothing to set.');
        }

        // ---- validate the request before touching anything
        $perms = $input['permissions'] ?? null;
        if (!is_array($perms)) {
            json_error(400, 'Missing permissions.');
        }
        $perms = array_values(array_unique(array_map('strval', $perms)));
        foreach ($perms as $p) {
            if (!isset($registry[$p])) {
                json_error(400, 'Unknown permission: ' . $p);
            }
        }
        sort($perms);

        $services = $input['services'] ?? [];
        if (!is_array($services)) {
            json_error(400, 'Invalid services.');
        }
        $managed = [];
        foreach ($db->query('SELECT service, admin_only FROM service_settings')->fetchAll() as $r) {
            $managed[$r['service']] = (bool) (int) $r['admin_only'];
        }
        $wantServices = [];
        foreach ($services as $svc => $level) {
            $svc = (string) $svc;
            if (!in_array($level, ['none', 'view', 'control'], true)) {
                json_error(400, 'Invalid access level for ' . $svc . '.');
            }
            if ($level === 'none') {
                continue;
            }
            if (!array_key_exists($svc, $managed)) {
                json_error(400, $svc . ' is not a managed service.');
            }
            if ($managed[$svc]) {
                json_error(400, $svc . ' is admin-only and can\'t be granted to a regular user.');
            }
            $wantServices[$svc] = $level;
        }
        ksort($wantServices);

        $specific = array_map('intval', array_column(specific_apps($db), 'id'));
        $apps = $input['apps'] ?? [];
        if (!is_array($apps)) {
            json_error(400, 'Invalid apps.');
        }
        $wantApps = array_values(array_unique(array_map('intval', $apps)));
        foreach ($wantApps as $appId) {
            if (!in_array($appId, $specific, true)) {
                json_error(400, 'App ' . $appId . ' isn\'t shared with "specific users", so it can\'t be granted individually.');
            }
        }
        sort($wantApps);

        // ---- lock, check nobody else edited meanwhile, then compare with what's stored
        [$user, $state] = lock_target($db, $actor, $id, (string) ($input['version'] ?? ''));

        $havePerms = array_values(array_filter($state['permissions'], fn($k) => isset($registry[$k])));
        $added = array_values(array_diff($perms, $havePerms));
        $removed = array_values(array_diff($havePerms, $perms));
        $haveSvc = $state['services'];
        ksort($haveSvc);
        $haveApps = array_values(array_intersect($state['apps'], $specific));
        sort($haveApps);

        $svcChanges = [];
        foreach (array_unique(array_merge(array_keys($haveSvc), array_keys($wantServices))) as $svc) {
            $from = $haveSvc[$svc] ?? 'none';
            $to = $wantServices[$svc] ?? 'none';
            if ($from !== $to) {
                $svcChanges[$svc] = "$from -> $to";
            }
        }
        $appsAdded = array_values(array_diff($wantApps, $haveApps));
        $appsRemoved = array_values(array_diff($haveApps, $wantApps));

        if (!$added && !$removed && !$svcChanges && !$appsAdded && !$appsRemoved) {
            $db->rollBack();
            echo json_encode(['success' => true, 'changed' => false, 'version' => current_access_version($db, $id)]);
            break;
        }

        $risky = risky_permissions($added);
        if ($risky && !$confirmed) {
            $db->rollBack();
            confirm_required(
                'You are granting access that can change or take down the server.',
                array_map(fn($k) => $registry[$k]['label'] . ': ' . $registry[$k]['desc'], $risky)
            );
        }

        // ---- apply
        $db->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$id]);
        $ins = $db->prepare('INSERT INTO user_permissions (user_id, permission, granted_by) VALUES (?, ?, ?)');
        foreach ($perms as $p) {
            $ins->execute([$id, $p, $actor['id']]);
        }

        $db->prepare('DELETE FROM user_service_access WHERE user_id = ?')->execute([$id]);
        $ins = $db->prepare('INSERT INTO user_service_access (user_id, service, can_control) VALUES (?, ?, ?)');
        foreach ($wantServices as $svc => $level) {
            $ins->execute([$id, $svc, $level === 'control' ? 1 : 0]);
        }

        // Only rows for apps that are currently "specific" are replaced. Rows for apps that were
        // switched to another visibility stay put, so toggling visibility doesn't lose the list.
        $db->prepare("DELETE x FROM app_user_access x JOIN apps a ON a.id = x.app_id
                       WHERE x.user_id = ? AND a.visibility = 'specific'")->execute([$id]);
        $ins = $db->prepare('INSERT INTO app_user_access (app_id, user_id) VALUES (?, ?)');
        foreach ($wantApps as $appId) {
            $ins->execute([$appId, $id]);
        }

        $db->commit();

        $details = ['id' => $id];
        if ($added)       $details['permissions_added'] = $added;
        if ($removed)     $details['permissions_removed'] = $removed;
        if ($svcChanges)  $details['services'] = $svcChanges;
        if ($appsAdded)   $details['apps_added'] = $appsAdded;
        if ($appsRemoved) $details['apps_removed'] = $appsRemoved;
        audit('user_access_changed', $target['username'], $details);

        echo json_encode(['success' => true, 'changed' => true, 'version' => current_access_version($db, $id)]);
        break;

    // -------------------------------------------------------------- set_role
    case 'set_role':
        if (!$actor['is_owner']) {
            audit('user_manage_denied', null, ['action' => 'set_role']);
            forbidden(); // only the owner manages administrators
        }
        $id = (int) ($input['id'] ?? 0);
        $newRole = (string) ($input['role'] ?? '');
        if (!in_array($newRole, ['user', 'admin'], true)) {
            json_error(400, 'Invalid role.');
        }
        $target = target_or_fail($db, $actor, $id);
        if ($target['role'] === $newRole) {
            json_error(400, 'They already have that role.');
        }
        if ($newRole === 'admin' && !$confirmed) {
            confirm_required(
                'Administrators have full access to everything except managing other administrators, and can create and manage regular users. Their current permissions will be cleared because admins don\'t need them.',
                ['Make ' . $target['username'] . ' an administrator']
            );
        }

        [$user, $state] = lock_target($db, $actor, $id, (string) ($input['version'] ?? ''));
        $db->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$newRole, $id]);
        // Old grants are cleared on any role change so they can't quietly come back later.
        $db->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM user_service_access WHERE user_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM app_user_access WHERE user_id = ?')->execute([$id]);
        $db->commit();

        audit('user_role_changed', $target['username'], ['id' => $id, 'from' => $user['role'], 'to' => $newRole]);
        echo json_encode(['success' => true, 'version' => current_access_version($db, $id)]);
        break;

    // ------------------------------------------------------------ set_active
    case 'set_active':
        $id = (int) ($input['id'] ?? 0);
        if (!array_key_exists('active', $input)) {
            json_error(400, 'Missing "active".');
        }
        $active = (bool) $input['active'];
        target_or_fail($db, $actor, $id);

        [$user, $state] = lock_target($db, $actor, $id, (string) ($input['version'] ?? ''));
        if ($user['is_active'] === $active) {
            $db->rollBack();
            json_error(400, $active ? 'That account is already enabled.' : 'That account is already disabled.');
        }
        $db->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$active ? 1 : 0, $id]);
        $db->commit();

        // A disabled account's live sessions end on its next request (users are re-read every request).
        audit($active ? 'user_enabled' : 'user_disabled', $user['username'], ['id' => $id]);
        echo json_encode(['success' => true, 'version' => current_access_version($db, $id)]);
        break;

    // -------------------------------------------------------- reset_password
    case 'reset_password':
        $target = target_or_fail($db, $actor, $input['id'] ?? 0);
        $temp = generate_temp_password();
        $db->beginTransaction();
        $db->prepare('UPDATE users SET password_hash = ?, must_change_password = 1, auth_version = auth_version + 1 WHERE id = ?')
           ->execute([password_hash($temp, PASSWORD_DEFAULT), $target['id']]);
        $db->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$target['username']]); // clears any lockout
        $db->commit();
        audit('user_password_reset', $target['username'], ['id' => $target['id']]);
        echo json_encode(['success' => true, 'temp_password' => $temp]);
        break;

    // ------------------------------------------------------ revoke_sessions
    case 'revoke_sessions':
        $target = target_or_fail($db, $actor, $input['id'] ?? 0);
        $db->prepare('UPDATE users SET auth_version = auth_version + 1 WHERE id = ?')->execute([$target['id']]);
        audit('user_sessions_revoked', $target['username'], ['id' => $target['id']]);
        echo json_encode(['success' => true]);
        break;

    // ---------------------------------------------------------------- delete
    case 'delete':
        $target = target_or_fail($db, $actor, $input['id'] ?? 0);
        if (!hash_equals($target['username'], (string) ($input['confirm_username'] ?? ''))) {
            json_error(400, 'Type the username exactly to confirm.');
        }
        $made = $db->prepare('SELECT COUNT(*) FROM apps WHERE created_by = ?');
        $made->execute([$target['id']]);
        $createdApps = (int) $made->fetchColumn();

        // Permissions and grants go with the account (cascade). Audit history keeps their name.
        $db->prepare('DELETE FROM users WHERE id = ?')->execute([$target['id']]);
        audit('user_deleted', $target['username'], ['id' => $target['id'], 'role' => $target['role'], 'apps_created' => $createdApps]);
        echo json_encode(['success' => true]);
        break;

    default:
        json_error(400, 'Unknown action.');
}
