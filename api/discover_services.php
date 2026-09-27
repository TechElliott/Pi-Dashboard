<?php
require_once __DIR__ . '/../config.php';
require_login();
header('Content-Type: application/json');

// Parses `systemctl list-units --type=service --all` output into
// [unit_name_without_suffix => ['active' => bool, 'state' => str, 'description' => str]]
function discover_running_units(): array {
    $out = @shell_exec('systemctl list-units --type=service --all --no-legend --no-pager --plain 2>/dev/null');
    $units = [];
    if (!$out) return $units;
    foreach (explode("\n", trim($out)) as $line) {
        if ($line === '') continue;
        // Columns: UNIT LOAD ACTIVE SUB DESCRIPTION (description may contain spaces)
        if (!preg_match('/^(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s*(.*)$/', trim($line), $m)) continue;
        [, $unit, , $active, , $description] = $m;
        if (!str_ends_with($unit, '.service')) continue;
        $name = substr($unit, 0, -8);
        $units[$name] = [
            'active' => $active === 'active',
            'state' => $active,
            'description' => trim($description),
        ];
    }
    return $units;
}

// Parses `systemctl list-unit-files --type=service` into
// [unit_name_without_suffix => enabled_bool]
function discover_unit_files(): array {
    $out = @shell_exec('systemctl list-unit-files --type=service --no-legend --no-pager --plain 2>/dev/null');
    $files = [];
    if (!$out) return $files;
    foreach (explode("\n", trim($out)) as $line) {
        if ($line === '') continue;
        if (!preg_match('/^(\S+)\s+(\S+)/', trim($line), $m)) continue;
        [, $unit, $state] = $m;
        if (!str_ends_with($unit, '.service')) continue;
        $name = substr($unit, 0, -8);
        $files[$name] = ($state === 'enabled');
    }
    return $files;
}

function prettify_label(string $service, string $description): string {
    if ($description !== '') return $description;
    $label = str_replace(['-', '_', '@'], ' ', $service);
    return ucwords($label);
}

$method = $_SERVER['REQUEST_METHOD'];
$db = get_db();

if ($method === 'GET') {
    $units = discover_running_units();
    $files = discover_unit_files();
    $allNames = array_unique(array_merge(array_keys($units), array_keys($files)));
    sort($allNames);

    $managedStmt = $db->query('SELECT service, label FROM service_settings');
    $managed = [];
    foreach ($managedStmt->fetchAll() as $row) {
        $managed[$row['service']] = $row['label'];
    }

    $result = [];
    foreach ($allNames as $name) {
        $description = $units[$name]['description'] ?? '';
        $result[] = [
            'service'     => $name,
            'description' => $description,
            'active'      => $units[$name]['active'] ?? false,
            'state'       => $units[$name]['state'] ?? 'unknown',
            'enabled'     => $files[$name] ?? false,
            'managed'     => isset($managed[$name]),
            'label'       => $managed[$name] ?? prettify_label($name, $description),
        ];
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
        http_response_code(400);
        echo json_encode(['error' => 'Invalid service name.']);
        exit;
    }

    if ($action === 'manage') {
        $label = trim($input['label'] ?? '') ?: prettify_label($service, '');
        $maxOrder = (int) $db->query('SELECT COALESCE(MAX(sort_order), -1) FROM service_settings')->fetchColumn();
        $stmt = $db->prepare('
            INSERT INTO service_settings (service, label, sort_order) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE label = VALUES(label)
        ');
        $stmt->execute([$service, $label, $maxOrder + 1]);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'unmanage') {
        $stmt = $db->prepare('DELETE FROM service_settings WHERE service = ?');
        $stmt->execute([$service]);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'rename') {
        $label = trim($input['label'] ?? '');
        if ($label === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Label cannot be empty.']);
            exit;
        }
        $stmt = $db->prepare('UPDATE service_settings SET label = ? WHERE service = ?');
        $stmt->execute([$label, $service]);
        echo json_encode(['success' => true]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Invalid action.']);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
