<?php
require_once __DIR__ . '/../config.php';
$user = require_login();
header('Content-Type: application/json');

$db = get_db();
$method = $_SERVER['REQUEST_METHOD'];

function is_managed(PDO $db, string $service): bool {
    $stmt = $db->prepare('SELECT 1 FROM service_settings WHERE service = ?');
    $stmt->execute([$service]);
    return (bool) $stmt->fetchColumn();
}

if ($method === 'GET') {
    if (!can_view_any_service($db, $user)) {
        forbidden();
    }
    $result = [];
    foreach (visible_services($db, $user) as $row) {
        $status = service_status($row['service']);
        $item = [
            'service'     => $row['service'],
            'label'       => $row['label'],
            'can_control' => $row['can_control'],
        ] + $status;
        if ($user['is_admin']) {
            // Only admins are ever shown admin-only services, so only they get the flag.
            $item['admin_only'] = (bool) (int) $row['admin_only'];
        }
        $result[] = $item;
    }
    echo json_encode(['services' => $result]);
    exit;
}

if ($method === 'POST') {
    verify_csrf();
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $service = trim($input['service'] ?? '');
    $action = $input['action'] ?? '';

    if (!is_valid_unit_name($service)) {
        json_error(400, 'Invalid service name.');
    }
    // Must be allowed to see AND control this particular service. Non-admins get the same 403
    // whether the service is unmanaged, admin-only, or just not theirs, so this can't be used
    // to find out which services exist.
    $access = service_access($db, $user, $service);
    if (!$access) {
        if ($user['is_admin']) {
            json_error(400, 'That service is not in your managed list. Add it from the "Discover Services" panel first.');
        }
        audit('service_denied', $service);
        forbidden();
    }
    if (!$access['can_control']) {
        audit('service_denied', $service);
        forbidden();
    }
    if (!in_array($action, ['start', 'stop', 'restart'], true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action.']);
        exit;
    }

    audit('service_' . $action, $service);

    $safeAction = escapeshellarg($action);
    $safeService = escapeshellarg($service . '.service');

    // Goes through a restricted wrapper script (see README.md) rather than
    // sudoers rules per service, so newly-managed services work immediately
    // without touching sudoers again. The wrapper independently validates
    // both the action and unit name before calling systemctl.
    $cmd = "sudo /usr/local/bin/dashboard-service-ctl.sh $safeAction $safeService 2>&1";
    exec($cmd, $output, $returnCode);

    if ($returnCode !== 0) {
        http_response_code(500);
        echo json_encode([
            'error' => 'Command failed. Check that the sudoers rule and wrapper script are set up (see README.md).',
            'details' => implode("\n", $output),
        ]);
        exit;
    }

    // Give systemd a brief moment then report fresh status
    usleep(300000);
    echo json_encode(['success' => true, 'status' => service_status($service)]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
