<?php
require_once __DIR__ . '/../config.php';
require_login();
header('Content-Type: application/json');

$db = get_db();
$method = $_SERVER['REQUEST_METHOD'];

function is_managed(PDO $db, string $service): bool {
    $stmt = $db->prepare('SELECT 1 FROM service_settings WHERE service = ?');
    $stmt->execute([$service]);
    return (bool) $stmt->fetchColumn();
}

if ($method === 'GET') {
    $stmt = $db->query('SELECT service, label FROM service_settings ORDER BY sort_order ASC, service ASC');
    $result = [];
    foreach ($stmt->fetchAll() as $row) {
        $status = service_status($row['service']);
        $result[] = array_merge($row, $status);
    }
    echo json_encode(['services' => $result]);
    exit;
}

if ($method === 'POST') {
    verify_csrf();
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $service = trim($input['service'] ?? '');
    $action = $input['action'] ?? '';

    if (!is_valid_unit_name($service) || !is_managed($db, $service)) {
        http_response_code(400);
        echo json_encode(['error' => 'That service is not in your managed list. Add it from the "Discover Services" panel first.']);
        exit;
    }
    if (!in_array($action, ['start', 'stop', 'restart'], true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid action.']);
        exit;
    }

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
