<?php
require_once __DIR__ . '/config.php';
$me = require_login(true); // allowed even when a password change is being forced
$forced = $me['must_change_password'];
$pageTitle = 'Account';

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $current = (string) ($_POST['current_password'] ?? '');
    $new = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    $db = get_db();
    $stmt = $db->prepare('SELECT id, password_hash, auth_version FROM users WHERE id = ?');
    $stmt->execute([$me['id']]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($current, $user['password_hash'])) {
        $error = 'Current password is incorrect.';
        audit('password_change_failed');
    } elseif ($new === $current) {
        $error = 'New password must be different from the current one.';
    } elseif (($policy = password_policy_error($new, $me['username'])) !== null) {
        $error = $policy;
    } elseif ($new !== $confirm) {
        $error = 'New password and confirmation do not match.';
    } else {
        // Bumping auth_version signs this account out everywhere else; we keep this session alive.
        $newVersion = (int) $user['auth_version'] + 1;
        $db->prepare('UPDATE users SET password_hash = ?, must_change_password = 0, auth_version = ? WHERE id = ?')
           ->execute([password_hash($new, PASSWORD_DEFAULT), $newVersion, $user['id']]);
        $_SESSION['auth_version'] = $newVersion;
        session_regenerate_id(true);
        audit('password_changed');
        if ($forced) {
            header('Location: index.php');
            exit;
        }
        $message = 'Password updated. Any other sessions for this account were signed out.';
    }
}

include __DIR__ . '/includes/header.php';
?>

<div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
        <h1 class="h4 mb-4">Account</h1>

        <?php if ($forced): ?>
            <div class="alert alert-warning small">
                <i class="bi bi-exclamation-triangle me-1"></i>
                You need to choose a new password before you can use the dashboard.
            </div>
        <?php endif; ?>
        <?php if ($message): ?>
            <div class="alert alert-success small"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger small"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="card">
            <div class="card-body">
                <p class="text-secondary small mb-3">
                    Signed in as <strong><?= htmlspecialchars($me['username']) ?></strong>
                    (<?= htmlspecialchars(ucfirst($me['role'])) ?>)
                </p>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                    <div class="mb-3">
                        <label class="form-label small text-secondary">Current password</label>
                        <input type="password" name="current_password" class="form-control" required autocomplete="current-password">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small text-secondary">New password</label>
                        <input type="password" name="new_password" class="form-control" required minlength="10" autocomplete="new-password">
                        <div class="form-text">At least 10 characters.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small text-secondary">Confirm new password</label>
                        <input type="password" name="confirm_password" class="form-control" required minlength="10" autocomplete="new-password">
                    </div>
                    <button type="submit" class="btn btn-primary">Update password</button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
