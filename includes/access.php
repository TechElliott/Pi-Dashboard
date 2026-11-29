<?php
/**
 * includes/access.php
 *
 * Row-level access rules: which apps and which services a given person may
 * see or act on. These run in SQL / on the server so that hiding something is
 * real, not just a tile the browser chose not to draw.
 */

const APP_VISIBILITIES = ['public', 'signed_in', 'specific', 'hidden'];

// ---- Apps -----------------------------------------------------------------

/**
 * WHERE fragment (alias `a` = apps) limiting rows to what $user may see.
 * $user = null means a guest.
 *
 *   admin / owner  everything
 *   guest          public only
 *   user           public + signed_in, apps they created, and 'specific'
 *                  apps they have been named on
 *
 * @return array{0:string,1:array}
 */
function app_visibility_where(?array $user): array {
    if ($user && $user['is_admin']) {
        return ['1 = 1', []];
    }
    if (!$user) {
        return ["a.visibility = 'public'", []];
    }
    return [
        "(a.visibility IN ('public', 'signed_in')
          OR a.created_by = ?
          OR (a.visibility = 'specific'
              AND EXISTS (SELECT 1 FROM app_user_access x WHERE x.app_id = a.id AND x.user_id = ?)))",
        [$user['id'], $user['id']],
    ];
}

function list_visible_apps(PDO $db, ?array $user): array {
    [$where, $params] = app_visibility_where($user);
    $stmt = $db->prepare("SELECT a.id, a.name, a.url, a.icon, a.color, a.sort_order, a.visibility
                            FROM apps a WHERE $where ORDER BY a.sort_order ASC, a.id ASC");
    $stmt->execute($params);
    $apps = $stmt->fetchAll();

    // Only people who can change visibility need to see who a 'specific' app is shared with.
    if ($apps && user_can($user, 'apps_set_visibility')) {
        $ids = array_column($apps, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $acc = $db->prepare("SELECT app_id, user_id FROM app_user_access WHERE app_id IN ($in)");
        $acc->execute($ids);
        $byApp = [];
        foreach ($acc->fetchAll() as $r) {
            $byApp[(int) $r['app_id']][] = (int) $r['user_id'];
        }
        foreach ($apps as &$app) {
            $app['allowed_users'] = $byApp[(int) $app['id']] ?? [];
        }
        unset($app);
    }
    return $apps;
}

/** One app, but only if $user is allowed to see it. Otherwise null (same as "doesn't exist"). */
function get_visible_app(PDO $db, ?array $user, int $id): ?array {
    [$where, $params] = app_visibility_where($user);
    $stmt = $db->prepare("SELECT a.* FROM apps a WHERE a.id = ? AND $where");
    $stmt->execute(array_merge([$id], $params));
    return $stmt->fetch() ?: null;
}

// ---- Services -------------------------------------------------------------

/**
 * Every managed service $user may see, each with a can_control flag.
 *
 *   admin / owner  all, including admin-only
 *   user           never admin-only ones. Otherwise: everything if they hold
 *                  view_services or services_control, or just the ones they were given a row for.
 *                  Controlling needs services_control (all) or can_control on
 *                  their row, and they must be able to see it first.
 */
function visible_services(PDO $db, array $user): array {
    if ($user['is_admin']) {
        $rows = $db->query('SELECT service, label, admin_only FROM service_settings ORDER BY sort_order ASC, service ASC')->fetchAll();
        foreach ($rows as &$r) {
            $r['can_control'] = true;
        }
        unset($r);
        return $rows;
    }

    $stmt = $db->prepare(
        'SELECT s.service, s.label, s.admin_only, (a.user_id IS NOT NULL) AS has_row, COALESCE(a.can_control, 0) AS row_control
           FROM service_settings s
           LEFT JOIN user_service_access a ON a.service = s.service AND a.user_id = ?
          WHERE s.admin_only = 0
          ORDER BY s.sort_order ASC, s.service ASC'
    );
    $stmt->execute([$user['id']]);

    $controlAll = user_can($user, 'services_control');
    // Control includes sight: a permission to restart every service that left them unable to see any would do nothing.
    $seeAll = user_can($user, 'view_services') || $controlAll;
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        if (!$seeAll && !(int) $r['has_row']) {
            continue;
        }
        $out[] = [
            'service'     => $r['service'],
            'label'       => $r['label'],
            'admin_only'  => 0,
            'can_control' => $controlAll || (bool) (int) $r['row_control'],
        ];
    }
    return $out;
}

/** @return array{service:string,label:string,admin_only:int,can_control:bool}|null */
function service_access(PDO $db, array $user, string $service): ?array {
    foreach (visible_services($db, $user) as $row) {
        if ($row['service'] === $service) {
            return $row;
        }
    }
    return null;
}

/** Is there any reason to show this person a services section at all? */
function can_view_any_service(PDO $db, array $user): bool {
    if ($user['is_admin'] || user_can($user, 'view_services') || user_can($user, 'services_control')) {
        return true;
    }
    $stmt = $db->prepare(
        'SELECT 1 FROM user_service_access a JOIN service_settings s ON s.service = a.service
          WHERE a.user_id = ? AND s.admin_only = 0 LIMIT 1'
    );
    $stmt->execute([$user['id']]);
    return (bool) $stmt->fetchColumn();
}
