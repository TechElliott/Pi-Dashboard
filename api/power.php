<?php
require_once __DIR__ . '/../config.php';
require_login();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

verify_csrf();
$input = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $input['action'] ?? '';
$confirm = trim($input['confirm'] ?? '');

$actionMap = [
    'reboot'   => ['systemctl_action' => 'reboot',   'phrase' => 'RESTART'],
    'shutdown' => ['systemctl_action' => 'poweroff', 'phrase' => 'SHUTDOWN'],
];

if (!isset($actionMap[$action])) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid action.']);
    exit;
}

$expected = $actionMap[$action]['phrase'];
if ($confirm !== $expected) {
    http_response_code(400);
    echo json_encode(['error' => "Type $expected exactly to confirm."]);
    exit;
}

$safeAction = escapeshellarg($actionMap[$action]['systemctl_action']);
$cmd = "sudo /usr/local/bin/dashboard-power-ctl.sh $safeAction 2>&1";
exec($cmd, $output, $returnCode);

if ($returnCode !== 0) {
    http_response_code(500);
    echo json_encode([
        'error' => 'Command failed. Check that the sudoers rule and wrapper script are set up (see README.md).',
        'details' => implode("\n", $output),
    ]);
    exit;
}

echo json_encode(['success' => true]);
