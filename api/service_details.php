<?php
require_once __DIR__ . '/../config.php';
$user = require_permission('view_service_details');
header('Content-Type: application/json');

function is_managed(PDO $db, string $service): bool {
    $stmt = $db->prepare('SELECT 1 FROM service_settings WHERE service = ?');
    $stmt->execute([$service]);
    return (bool) $stmt->fetchColumn();
}

// Parses `systemctl show <unit> --property=A,B,C` output (one "Key=Value"
// line per property) into an associative array.
function parse_systemctl_show(string $out): array {
    $data = [];
    foreach (explode("\n", trim($out)) as $line) {
        $pos = strpos($line, '=');
        if ($pos === false) continue;
        $data[substr($line, 0, $pos)] = substr($line, $pos + 1);
    }
    return $data;
}

function format_duration(int $seconds): string {
    if ($seconds < 60) return $seconds . 's';
    $d = intdiv($seconds, 86400);
    $h = intdiv($seconds % 86400, 3600);
    $m = intdiv($seconds % 3600, 60);
    $parts = [];
    if ($d) $parts[] = "{$d}d";
    if ($h) $parts[] = "{$h}h";
    if ($m) $parts[] = "{$m}m";
    return $parts ? implode(' ', $parts) : '<1m';
}

$service = trim($_GET['service'] ?? '');
$db = get_db();

if (!is_valid_unit_name($service)) {
    json_error(400, 'Invalid service name.');
}
// Same rule as the services list: if you can't see it, you can't read its details or logs.
$access = service_access($db, $user, $service);
if (!$access) {
    if ($user['is_admin']) {
        json_error(400, 'That service is not in your managed list.');
    }
    forbidden();
}

$safe = escapeshellarg($service . '.service');
$properties = implode(',', [
    'ActiveState', 'SubState', 'LoadState', 'MainPID', 'ActiveEnterTimestamp',
    'MemoryCurrent', 'NRestarts', 'Description', 'UnitFileState',
]);
$showOut = @shell_exec("systemctl show $safe --no-page --property=$properties 2>/dev/null");
$props = parse_systemctl_show((string) $showOut);

$activeSince = null;
$uptimeHuman = null;
$ts = $props['ActiveEnterTimestamp'] ?? '';
if ($ts !== '' && $ts !== 'n/a') {
    $unix = strtotime($ts);
    if ($unix !== false) {
        $activeSince = $unix;
        $uptimeHuman = format_duration(max(0, time() - $unix));
    }
}

$memoryMb = null;
if (isset($props['MemoryCurrent']) && ctype_digit($props['MemoryCurrent'])) {
    $memoryMb = round(((int) $props['MemoryCurrent']) / 1048576, 1);
}

$mainPid = (isset($props['MainPID']) && $props['MainPID'] !== '0') ? (int) $props['MainPID'] : null;

// Recent log lines — requires the web server user to be able to read the
// systemd journal (see README.md: usermod -aG systemd-journal). Degrades
// gracefully to an empty list rather than erroring the whole page if not.
$logsOut = @shell_exec("journalctl -u $safe -n 30 --no-pager -o short-iso 2>/dev/null");
$logs = [];
$logsAccessible = true;
if ($logsOut === null || trim((string) $logsOut) === '') {
    // Distinguish "no permission" from "genuinely no logs yet" by checking
    // whether journalctl itself is even runnable for this user.
    $probe = @shell_exec('journalctl -n 1 --no-pager 2>&1');
    if ($probe === null || stripos((string) $probe, 'permission') !== false || stripos((string) $probe, 'denied') !== false) {
        $logsAccessible = false;
    }
} else {
    $logs = array_slice(explode("\n", rtrim((string) $logsOut)), -30);
}

echo json_encode([
    'service'         => $service,
    'active'          => ($props['ActiveState'] ?? '') === 'active',
    'active_state'    => $props['ActiveState'] ?? 'unknown',
    'sub_state'       => $props['SubState'] ?? 'unknown',
    'description'     => $props['Description'] ?? '',
    'enabled'         => ($props['UnitFileState'] ?? '') === 'enabled',
    'main_pid'        => $mainPid,
    'memory_mb'       => $memoryMb,
    'restarts'        => isset($props['NRestarts']) ? (int) $props['NRestarts'] : null,
    'active_since'    => $activeSince,
    'uptime_human'    => $uptimeHuman,
    'logs'            => $logs,
    'logs_accessible' => $logsAccessible,
    'can_control'     => (bool) $access['can_control'],
    // Admins only (nobody else is ever shown an admin-only service).
    'admin_only'      => $user['is_admin'] && (bool) (int) $access['admin_only'],
]);
