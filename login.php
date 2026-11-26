<?php
require_once __DIR__ . '/config.php';

// Fresh install with no owner yet: go create one.
if (!owner_exists()) {
    header('Location: setup.php');
    exit;
}

$next = safe_next($_GET['next'] ?? $_POST['next'] ?? '');

if (current_user()) {
    header('Location: ' . $next);
    exit;
}

$error = '';
$notice = $_SESSION['login_notice'] ?? '';
unset($_SESSION['login_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = substr(trim((string) ($_POST['username'] ?? '')), 0, 64);
    $password = (string) ($_POST['password'] ?? '');
    $ip = client_ip();

    $wait = login_throttle_remaining($username, $ip);
    if ($wait > 0) {
        $minutes = (int) ceil($wait / 60);
        $error = "Too many failed attempts. Try again in $minutes minute" . ($minutes === 1 ? '' : 's') . '.';
    } else {
        $stmt = get_db()->prepare('SELECT id, username, password_hash, is_active, auth_version FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        // Always run one bcrypt verification, even for unknown usernames, so response
        // time doesn't reveal which usernames exist.
        $passwordOk = password_verify($password, $user['password_hash'] ?? DUMMY_PASSWORD_HASH);

        if ($user && $passwordOk && (int) $user['is_active']) {
            login_record_attempt($username, $ip, true);

            session_regenerate_id(true);           // new session ID: defeats session fixation
            unset($_SESSION['csrf_token']);        // and a fresh CSRF token
            $_SESSION['uid'] = (int) $user['id'];
            $_SESSION['auth_version'] = (int) $user['auth_version'];
            $_SESSION['last_seen'] = time();

            $upd = get_db()->prepare('UPDATE users SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?');
            $upd->execute([substr($ip, 0, 45), $user['id']]);
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                get_db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }

            audit('login_success', $user['username'], [], ['id' => (int) $user['id'], 'username' => $user['username']]);
            header('Location: ' . $next);
            exit;
        }

        login_record_attempt($username, $ip, false);
        $reason = !$user ? 'unknown_user' : (!(int) $user['is_active'] ? 'account_disabled' : 'bad_password');
        audit('login_failed', $username, ['reason' => $reason], ['id' => $user ? (int) $user['id'] : null, 'username' => $username]);
        // Same message for every failure so it doesn't reveal which usernames exist or are disabled.
        $error = 'Incorrect username or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · Pi Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/custom.css" rel="stylesheet">
</head>
<body class="d-flex align-items-center justify-content-center vh-100">
    <div class="card login-card shadow-lg">
        <div class="card-body p-4 p-md-5">
            <div class="text-center mb-4">
                <i class="bi bi-hdd-rack-fill display-4 text-primary"></i>
                <h1 class="h4 mt-3 mb-0">Pi Dashboard</h1>
                <p class="text-secondary small">Sign in to continue</p>
            </div>
            <?php if ($notice): ?>
                <div class="alert alert-info py-2 small"><?= htmlspecialchars($notice) ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-danger py-2 small"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <form method="post" novalidate>
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="next" value="<?= htmlspecialchars($next) ?>">
                <div class="mb-3">
                    <label class="form-label small text-secondary" for="username">Username</label>
                    <input type="text" class="form-control" id="username" name="username" required autofocus
                           autocomplete="username" maxlength="64">
                </div>
                <div class="mb-4">
                    <label class="form-label small text-secondary" for="password">Password</label>
                    <input type="password" class="form-control" id="password" name="password" required
                           autocomplete="current-password">
                </div>
                <button type="submit" class="btn btn-primary w-100">Sign in</button>
            </form>
        </div>
    </div>
</body>
</html>
