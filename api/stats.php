<?php
require_once __DIR__ . '/../config.php';
require_permission('view_overview');
header('Content-Type: application/json');

function read_cpu_snapshot(): array {
    $lines = @file('/proc/stat');
    if (!$lines) return [];
    foreach ($lines as $line) {
        if (str_starts_with($line, 'cpu ')) {
            $parts = preg_split('/\s+/', trim($line));
            array_shift($parts); // drop "cpu"
            $parts = array_map('intval', $parts);
            // user, nice, system, idle, iowait, irq, softirq, steal
            $idle = $parts[3] + ($parts[4] ?? 0);
            $total = array_sum($parts);
            return ['idle' => $idle, 'total' => $total];
        }
    }
    return [];
}

function get_cpu_percent(): ?float {
    $a = read_cpu_snapshot();
    if (!$a) return null;
    usleep(150000); // 150ms sample window
    $b = read_cpu_snapshot();
    if (!$b) return null;
    $totalDelta = $b['total'] - $a['total'];
    $idleDelta = $b['idle'] - $a['idle'];
    if ($totalDelta <= 0) return null;
    $usage = (1 - ($idleDelta / $totalDelta)) * 100;
    return round(max(0, min(100, $usage)), 1);
}

function get_memory(): array {
    $lines = @file('/proc/meminfo');
    $mem = [];
    if ($lines) {
        foreach ($lines as $line) {
            if (preg_match('/^(\w+):\s+(\d+)\s*kB/', $line, $m)) {
                $mem[$m[1]] = (int) $m[2]; // in kB
            }
        }
    }
    $total = $mem['MemTotal'] ?? 0;
    $available = $mem['MemAvailable'] ?? ($mem['MemFree'] ?? 0);
    $used = max(0, $total - $available);
    return [
        'total_mb' => round($total / 1024, 1),
        'used_mb' => round($used / 1024, 1),
        'percent' => $total > 0 ? round(($used / $total) * 100, 1) : null,
    ];
}

function get_disk(): array {
    $path = '/';
    $total = @disk_total_space($path);
    $free = @disk_free_space($path);
    if ($total === false || $free === false) {
        return ['total_gb' => null, 'used_gb' => null, 'percent' => null];
    }
    $used = $total - $free;
    return [
        'total_gb' => round($total / 1073741824, 1),
        'used_gb' => round($used / 1073741824, 1),
        'percent' => $total > 0 ? round(($used / $total) * 100, 1) : null,
    ];
}

function get_temperature(): ?float {
    $paths = [
        '/sys/class/thermal/thermal_zone0/temp',
        '/sys/class/hwmon/hwmon0/temp1_input',
    ];
    foreach ($paths as $p) {
        if (is_readable($p)) {
            $raw = trim((string) @file_get_contents($p));
            if (is_numeric($raw)) {
                return round(((int) $raw) / 1000, 1);
            }
        }
    }
    // Fallback: vcgencmd (common on Raspberry Pi OS)
    if (function_exists('shell_exec')) {
        $out = @shell_exec('vcgencmd measure_temp 2>/dev/null');
        if ($out && preg_match('/temp=([\d.]+)/', $out, $m)) {
            return (float) $m[1];
        }
    }
    return null;
}

function get_uptime(): array {
    $raw = @file_get_contents('/proc/uptime');
    $seconds = $raw ? (int) floatval(explode(' ', $raw)[0]) : null;
    $human = null;
    if ($seconds !== null) {
        $d = intdiv($seconds, 86400);
        $h = intdiv($seconds % 86400, 3600);
        $m = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($d) $parts[] = "{$d}d";
        if ($h) $parts[] = "{$h}h";
        $parts[] = "{$m}m";
        $human = implode(' ', $parts);
    }
    return ['seconds' => $seconds, 'human' => $human];
}

function get_load_avg(): ?array {
    $la = @sys_getloadavg();
    return $la ?: null;
}

function get_hostname(): string {
    return function_exists('gethostname') ? (gethostname() ?: 'raspberrypi') : 'raspberrypi';
}

echo json_encode([
    'timestamp'   => time(),
    'hostname'    => get_hostname(),
    'cpu_percent' => get_cpu_percent(),
    'load_avg'    => get_load_avg(),
    'memory'      => get_memory(),
    'disk'        => get_disk(),
    'temperature' => get_temperature(),
    'uptime'      => get_uptime(),
]);
