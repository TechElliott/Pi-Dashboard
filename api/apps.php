<?php
require_once __DIR__ . '/../config.php';
header('Content-Type: application/json');

$db = get_db();
$method = $_SERVER['REQUEST_METHOD'];
$user = current_user(); // null = guest. Only GET is allowed for guests.

function validate_url(string $url): bool {
    // Allow a {host} placeholder (resolved client-side to whatever hostname/IP
    // the dashboard itself was loaded from) — swap in a dummy valid hostname
    // just to check the rest of the URL's shape is sane.
    $test = str_replace('{host}', 'placeholder-host.example', $url);
    if (!filter_var($test, FILTER_VALIDATE_URL)) {
        return false;
    }
    // Only web links. PHP's URL check also accepts things like javascript: addresses, which would
    // run script when someone clicks the tile. Now that other people can create apps and make them
    // visible to everyone, the link has to be a plain http(s) one.
    return in_array(strtolower((string) parse_url($test, PHP_URL_SCHEME)), ['http', 'https'], true);
}

function validate_color(string $color): bool {
    return (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $color);
}

function validate_icon(string $icon): bool {
    // Expect a Bootstrap Icons class name, e.g. "bi-house-door-fill"
    return (bool) preg_match('/^bi-[a-z0-9-]+$/', $icon);
}

function bad_request(string $message): never {
    json_error(400, $message);
}

/** Keep only ids that belong to real, regular users (admins and the owner already see every app). */
function existing_user_ids(PDO $db, $ids): array {
    if (!is_array($ids)) {
        return [];
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!$ids) {
        return [];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT id FROM users WHERE id IN ($in) AND role = 'user'");
    $stmt->execute($ids);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function replace_app_access(PDO $db, int $appId, array $userIds): void {
    $db->prepare('DELETE FROM app_user_access WHERE app_id = ?')->execute([$appId]);
    $ins = $db->prepare('INSERT INTO app_user_access (app_id, user_id) VALUES (?, ?)');
    foreach ($userIds as $uid) {
        $ins->execute([$appId, $uid]);
    }
}

switch ($method) {
    case 'GET':
        // Guests and signed-in users alike: what comes back is filtered in SQL by visibility.
        $out = ['apps' => list_visible_apps($db, $user)];
        if (user_can($user, 'apps_set_visibility')) {
            // For the "specific people" picker. Regular users only: admins and the owner already see
            // every app, so there is nobody to pick for them.
            $out['users'] = array_map(
                fn($r) => ['id' => (int) $r['id'], 'username' => $r['username'], 'active' => (bool) (int) $r['is_active']],
                $db->query("SELECT id, username, is_active FROM users WHERE role = 'user' ORDER BY username ASC")->fetchAll()
            );
        }
        echo json_encode($out);
        break;

    case 'POST':
        $user = require_permission('apps_add');
        verify_csrf();
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $name = trim($input['name'] ?? '');
        $url = trim($input['url'] ?? '');
        $icon = trim($input['icon'] ?? 'bi-app');
        $color = trim($input['color'] ?? '#0d6efd');

        if ($name === '' || $url === '') {
            bad_request('Name and URL are required.');
        }
        if (!validate_url($url)) {
            bad_request('That URL doesn\'t look valid. Include http:// or https://');
        }
        if (!validate_icon($icon)) {
            $icon = 'bi-app';
        }
        if (!validate_color($color)) {
            $color = '#0d6efd';
        }

        // New apps are Hidden unless the person is allowed to choose, and actually chose.
        $visibility = 'hidden';
        $allowed = [];
        if (user_can($user, 'apps_set_visibility') && isset($input['visibility'])) {
            if (!in_array($input['visibility'], APP_VISIBILITIES, true)) {
                bad_request('Invalid visibility.');
            }
            $visibility = $input['visibility'];
            $allowed = existing_user_ids($db, $input['allowed_users'] ?? []);
        }

        $maxOrder = (int) $db->query('SELECT COALESCE(MAX(sort_order), -1) FROM apps')->fetchColumn();

        $db->beginTransaction();
        $stmt = $db->prepare('INSERT INTO apps (name, url, icon, color, visibility, sort_order, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$name, $url, $icon, $color, $visibility, $maxOrder + 1, $user['id']]);
        $id = (int) $db->lastInsertId();
        if ($allowed) {
            replace_app_access($db, $id, $allowed);
        }
        $db->commit();

        audit('app_created', $name, ['id' => $id, 'visibility' => $visibility]);
        echo json_encode(['success' => true, 'id' => $id]);
        break;

    case 'PUT':
        $user = require_permission('apps_edit');
        verify_csrf();
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $id = (int) ($input['id'] ?? 0);

        if (isset($input['reorder']) && is_array($input['reorder'])) {
            // Only apps this person can see take part. They swap among the sort positions those
            // apps already occupy, so apps they can't see keep their place in the order.
            $ids = [];
            foreach ($input['reorder'] as $appId) {
                $appId = (int) $appId;
                if ($appId > 0 && !in_array($appId, $ids, true) && get_visible_app($db, $user, $appId)) {
                    $ids[] = $appId;
                }
            }
            if ($ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $pos = $db->prepare("SELECT sort_order FROM apps WHERE id IN ($in) ORDER BY sort_order ASC, id ASC");
                $pos->execute($ids);
                $positions = array_map('intval', $pos->fetchAll(PDO::FETCH_COLUMN));

                $db->beginTransaction();
                $upd = $db->prepare('UPDATE apps SET sort_order = ? WHERE id = ?');
                foreach ($ids as $i => $appId) {
                    $upd->execute([$positions[$i], $appId]);
                }
                $db->commit();
                audit('apps_reordered');
            }
            echo json_encode(['success' => true]);
            exit;
        }

        if ($id <= 0) {
            bad_request('Missing app id.');
        }
        $existing = get_visible_app($db, $user, $id);
        if (!$existing) {
            json_error(404, 'App not found.'); // same answer whether it doesn't exist or is hidden from them
        }

        $name = trim($input['name'] ?? '');
        $url = trim($input['url'] ?? '');
        $icon = trim($input['icon'] ?? 'bi-app');
        $color = trim($input['color'] ?? '#0d6efd');

        if ($name === '' || $url === '' || !validate_url($url)) {
            bad_request('Valid name and URL are required.');
        }
        if (!validate_icon($icon)) $icon = 'bi-app';
        if (!validate_color($color)) $color = '#0d6efd';

        $visibility = $existing['visibility'];
        $replaceAccess = null;
        $wantsVisibilityChange = (isset($input['visibility']) && $input['visibility'] !== $existing['visibility'])
            || isset($input['allowed_users']);
        if ($wantsVisibilityChange) {
            if (!user_can($user, 'apps_set_visibility')) {
                forbidden();
            }
            if (isset($input['visibility'])) {
                if (!in_array($input['visibility'], APP_VISIBILITIES, true)) {
                    bad_request('Invalid visibility.');
                }
                $visibility = $input['visibility'];
            }
            if (isset($input['allowed_users'])) {
                $replaceAccess = existing_user_ids($db, $input['allowed_users']);
            }
        }

        $db->beginTransaction();
        $stmt = $db->prepare('UPDATE apps SET name = ?, url = ?, icon = ?, color = ?, visibility = ? WHERE id = ?');
        $stmt->execute([$name, $url, $icon, $color, $visibility, $id]);
        if ($replaceAccess !== null) {
            replace_app_access($db, $id, $replaceAccess);
        }
        $db->commit();

        $details = ['id' => $id];
        if ($visibility !== $existing['visibility']) {
            $details['visibility'] = ['from' => $existing['visibility'], 'to' => $visibility];
        }
        audit('app_updated', $name, $details);
        echo json_encode(['success' => true]);
        break;

    case 'DELETE':
        $user = require_permission('apps_delete');
        verify_csrf();
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            bad_request('Missing app id.');
        }
        $existing = get_visible_app($db, $user, $id);
        if (!$existing) {
            json_error(404, 'App not found.');
        }
        $db->prepare('DELETE FROM apps WHERE id = ?')->execute([$id]);
        audit('app_deleted', $existing['name'], ['id' => $id]);
        echo json_encode(['success' => true]);
        break;

    default:
        json_error(405, 'Method not allowed');
}
