<?php
/**
 * setup.php - first-run only. Creates the permanent owner account.
 * Once an owner exists this page does nothing but redirect to the login.
 *
 * Note: whoever opens this page first on a fresh install becomes the owner,
 * so complete setup right after installing.
 */
require_once __DIR__ . '/config.php';

if (owner_exists()) {
    header('Location: login.php');
    exit;
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $username)) {
        $error = 'Username must be 3-64 characters: letters, numbers, dots, dashes and underscores.';
    } elseif ($password !== $confirm) {
        $error = 'Password and confirmation do not match.';
    } elseif (($policy = password_policy_error($password, $username)) !== null) {
        $error = $policy;
    } else {
        try {
            $db = get_db();
            $db->prepare("INSERT INTO users (username, password_hash, role, owner_flag) VALUES (?, ?, 'owner', 1)")
               ->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
            $id = (int) $db->lastInsertId();
            audit('setup_owner_created', $username, [], ['id' => $id, 'username' => $username]);
            $_SESSION['login_notice'] = 'Owner account created. Sign in to continue.';
            header('Location: login.php');
            exit;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                // Duplicate key: someone else finished setup (or the name is taken) a moment ago.
                $error = 'Setup has already been completed. Go to the sign-in page.';
            } else {
                error_log('[Pi Dashboard] Setup failed: ' . $e->getMessage());
                $error = 'Could not create the account. Check the server error log.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set up · Pi Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/custom.css" rel="stylesheet">
</head>
<body class="d-flex align-items-center justify-content-center vh-100">
    <div class="card login-card shadow-lg">
        <div class="card-body p-4 p-md-5">
            <div class="text-center mb-4">
                <i class="bi bi-hdd-rack-fill display-4 text-primary"></i>
                <h1 class="h4 mt-3 mb-0">Welcome to Pi Dashboard</h1>
                <p class="text-secondary small">Create the owner account. It is permanent and has full control, including over other admins.</p>
            </div>
            <?php if ($error): ?>
                <div class="alert alert-danger py-2 small"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <form method="post" novalidate>
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <div class="mb-3">
                    <label class="form-label small text-secondary" for="username">Username</label>
                    <input type="text" class="form-control" id="username" name="username" required autofocus
                           autocomplete="username" maxlength="64" value="<?= htmlspecialchars($username) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label small text-secondary" for="password">Password</label>
                    <input type="password" class="form-control" id="password" name="password" required
                           autocomplete="new-password" minlength="10">
                    <div class="form-text">At least 10 characters.</div>
                </div>
                <div class="mb-4">
                    <label class="form-label small text-secondary" for="confirm_password">Confirm password</label>
                    <input type="password" class="form-control" id="confirm_password" name="confirm_password" required
                           autocomplete="new-password">
                </div>
                <button type="submit" class="btn btn-primary w-100">Create owner account</button>
            </form>
        </div>
    </div>
</body>
</html>
