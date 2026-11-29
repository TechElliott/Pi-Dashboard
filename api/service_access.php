<?php
/**
 * api/service_access.php  -  GET ?service=NAME
 *
 * Who can see and control one managed service. Read-only, and for admins and the
 * owner only (it names other people's accounts). Editing stays in one place: each
 * person's page (user.php), so there's no second editor to disagree with it.
 *
 * Admins and the owner always have full access, so they aren't listed. Only regular
 * users are.
 */
require_once __DIR__ . '/../config.php';
$user = require_admin();
header('Content-Type: application/json');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    json_error(405, 'Method not allowed');
}

$service = trim($_GET['service'] ?? '');
if (!is_valid_unit_name($service)) {
    json_error(400, 'Invalid service name.');
}

$db = get_db();
$stmt = $db->prepare('SELECT service, label, admin_only FROM service_settings WHERE service = ?');
$stmt->execute([$service]);
$svc = $stmt->fetch();
if (!$svc) {
    json_error(404, 'That service is not in your managed list.');
}

$out = [
    'service'     => $svc['service'],
    'label'       => $svc['label'],
    'admin_only'  => (bool) (int) $svc['admin_only'],
    'control_all' => [],   // can see AND start/stop/restart every service that isn't admin-only
    'view_all'    => [],   // can see every service that isn't admin-only, but not control them
    'specific'    => [],   // given this service on its own
];

// Regular users can never see or control an admin-only service, whatever they've been granted.
if ($out['admin_only']) {
    echo json_encode($out);
    exit;
}

$person = fn(array $r) => ['id' => (int) $r['id'], 'username' => $r['username'], 'active' => (bool) (int) $r['is_active']];

$holders = function (string $permission) use ($db, $person): array {
    $q = $db->prepare("SELECT u.id, u.username, u.is_active FROM users u
                         JOIN user_permissions p ON p.user_id = u.id AND p.permission = ?
                        WHERE u.role = 'user' ORDER BY u.username ASC");
    $q->execute([$permission]);
    return array_map($person, $q->fetchAll());
};
$out['control_all'] = $holders('services_control');
$controlIds = array_column($out['control_all'], 'id');
// Holding "control all" already includes seeing, so don't list the same person twice.
$out['view_all'] = array_values(array_filter($holders('view_services'), fn($p) => !in_array($p['id'], $controlIds, true)));
$viewIds = array_column($out['view_all'], 'id');

$q = $db->prepare("SELECT u.id, u.username, u.is_active, a.can_control
                     FROM user_service_access a JOIN users u ON u.id = a.user_id
                    WHERE a.service = ? AND u.role = 'user' ORDER BY u.username ASC");
$q->execute([$service]);
foreach ($q->fetchAll() as $r) {
    $p = $person($r) + ['level' => (int) $r['can_control'] ? 'control' : 'view'];
    // Only list a one-off grant if it adds something to what their permissions already give them.
    if (in_array($p['id'], $controlIds, true)) {
        continue;
    }
    if ($p['level'] === 'view' && in_array($p['id'], $viewIds, true)) {
        continue;
    }
    $out['specific'][] = $p;
}

echo json_encode($out);
