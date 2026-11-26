<?php
require_once __DIR__ . '/../config.php';
require_permission('view_apache');
header('Content-Type: application/json');

function parse_scoreboard(string $board): array {
    $counts = [
        '_' => 0, 'S' => 0, 'R' => 0, 'W' => 0, 'K' => 0,
        'D' => 0, 'C' => 0, 'L' => 0, 'G' => 0, 'I' => 0, '.' => 0,
    ];
    foreach (str_split($board) as $ch) {
        if (isset($counts[$ch])) {
            $counts[$ch]++;
        }
    }
    return $counts;
}

function format_uptime(int $seconds): string {
    $d = intdiv($seconds, 86400);
    $h = intdiv($seconds % 86400, 3600);
    $m = intdiv($seconds % 3600, 60);
    $parts = [];
    if ($d) $parts[] = "{$d}d";
    if ($h) $parts[] = "{$h}h";
    $parts[] = "{$m}m";
    return implode(' ', $parts);
}

// mod_status's machine-readable endpoint — plain "Key: Value" lines.
// Fetched from localhost specifically; this never proxies a
// user-supplied address, so there's no SSRF surface here.
$ctx = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
$raw = @file_get_contents('http://127.0.0.1/server-status?auto', false, $ctx);

if ($raw === false || stripos($raw, 'Total Accesses') === false) {
    http_response_code(503);
    echo json_encode([
        'error' => "Could not read Apache's server-status. mod_status probably isn't enabled yet — see README.md.",
    ]);
    exit;
}

$data = [];
foreach (explode("\n", trim($raw)) as $line) {
    if (!str_contains($line, ':')) continue;
    [$key, $value] = array_map('trim', explode(':', $line, 2));
    $data[$key] = $value;
}

$scoreboard = $data['Scoreboard'] ?? '';
$uptimeSeconds = isset($data['ServerUptimeSeconds']) ? (int) $data['ServerUptimeSeconds'] : null;

echo json_encode([
    'uptime_seconds'   => $uptimeSeconds,
    'uptime_human'     => $uptimeSeconds !== null ? format_uptime($uptimeSeconds) : null,
    'total_accesses'   => isset($data['Total Accesses']) ? (int) $data['Total Accesses'] : null,
    'total_kbytes'     => isset($data['Total kBytes']) ? (float) $data['Total kBytes'] : null,
    'cpu_load'         => isset($data['CPULoad']) ? (float) $data['CPULoad'] : null,
    'req_per_sec'      => isset($data['ReqPerSec']) ? (float) $data['ReqPerSec'] : null,
    'bytes_per_sec'    => isset($data['BytesPerSec']) ? (float) $data['BytesPerSec'] : null,
    'bytes_per_req'    => isset($data['BytesPerReq']) ? (float) $data['BytesPerReq'] : null,
    'busy_workers'     => isset($data['BusyWorkers']) ? (int) $data['BusyWorkers'] : null,
    'idle_workers'     => isset($data['IdleWorkers']) ? (int) $data['IdleWorkers'] : null,
    'scoreboard'       => $scoreboard,
    'scoreboard_counts'=> parse_scoreboard($scoreboard),
]);
