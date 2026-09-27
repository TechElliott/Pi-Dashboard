<?php
require_once __DIR__ . '/../config.php';
require_login();
header('Content-Type: application/json');

$db = get_db();
$method = $_SERVER['REQUEST_METHOD'];

function validate_url(string $url): bool {
    // Allow a {host} placeholder (resolved client-side to whatever hostname/IP
    // the dashboard itself was loaded from) — swap in a dummy valid hostname
    // just to check the rest of the URL's shape is sane.
    $test = str_replace('{host}', 'placeholder-host.example', $url);
    return (bool) filter_var($test, FILTER_VALIDATE_URL);
}

function validate_color(string $color): bool {
    return (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $color);
}

function validate_icon(string $icon): bool {
    // Expect a Bootstrap Icons class name, e.g. "bi-house-door-fill"
    return (bool) preg_match('/^bi-[a-z0-9-]+$/', $icon);
}

switch ($method) {
    case 'GET':
        $stmt = $db->query('SELECT * FROM apps ORDER BY sort_order ASC, id ASC');
        echo json_encode(['apps' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        break;

    case 'POST':
        verify_csrf();
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $name = trim($input['name'] ?? '');
        $url = trim($input['url'] ?? '');
        $icon = trim($input['icon'] ?? 'bi-app');
        $color = trim($input['color'] ?? '#0d6efd');

        if ($name === '' || $url === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Name and URL are required.']);
            exit;
        }
        if (!validate_url($url)) {
            http_response_code(400);
            echo json_encode(['error' => 'That URL doesn\'t look valid. Include http:// or https://']);
            exit;
        }
        if (!validate_icon($icon)) {
            $icon = 'bi-app';
        }
        if (!validate_color($color)) {
            $color = '#0d6efd';
        }

        $maxOrder = (int) $db->query('SELECT COALESCE(MAX(sort_order), -1) FROM apps')->fetchColumn();

        $stmt = $db->prepare('INSERT INTO apps (name, url, icon, color, sort_order) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$name, $url, $icon, $color, $maxOrder + 1]);

        echo json_encode(['success' => true, 'id' => $db->lastInsertId()]);
        break;

    case 'PUT':
        verify_csrf();
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $id = (int) ($input['id'] ?? 0);

        if (isset($input['reorder']) && is_array($input['reorder'])) {
            // Bulk reorder: array of app IDs in the new display order
            $db->beginTransaction();
            $stmt = $db->prepare('UPDATE apps SET sort_order = ? WHERE id = ?');
            foreach ($input['reorder'] as $index => $appId) {
                $stmt->execute([$index, (int) $appId]);
            }
            $db->commit();
            echo json_encode(['success' => true]);
            exit;
        }

        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing app id.']);
            exit;
        }

        $name = trim($input['name'] ?? '');
        $url = trim($input['url'] ?? '');
        $icon = trim($input['icon'] ?? 'bi-app');
        $color = trim($input['color'] ?? '#0d6efd');

        if ($name === '' || $url === '' || !validate_url($url)) {
            http_response_code(400);
            echo json_encode(['error' => 'Valid name and URL are required.']);
            exit;
        }
        if (!validate_icon($icon)) $icon = 'bi-app';
        if (!validate_color($color)) $color = '#0d6efd';

        $stmt = $db->prepare('UPDATE apps SET name = ?, url = ?, icon = ?, color = ? WHERE id = ?');
        $stmt->execute([$name, $url, $icon, $color, $id]);
        echo json_encode(['success' => true]);
        break;

    case 'DELETE':
        verify_csrf();
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing app id.']);
            exit;
        }
        $stmt = $db->prepare('DELETE FROM apps WHERE id = ?');
        $stmt->execute([$id]);
        echo json_encode(['success' => true]);
        break;

    default:
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
}
