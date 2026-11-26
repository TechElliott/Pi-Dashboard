<?php
require_once __DIR__ . '/config.php';

if (current_user()) {
    audit('logout');
}
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'],
        'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite']]);
}
session_destroy();
header('Location: login.php');
exit;
