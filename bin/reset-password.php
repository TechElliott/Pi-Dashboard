<?php
/**
 * bin/reset-password.php  -  recovery tool. Run on the Pi itself.
 *
 *   sudo -u www-data php bin/reset-password.php USERNAME
 *
 * Sets a new password for any account (typically the owner after a lock-out).
 * It signs that account out everywhere, clears its failed-login lockouts,
 * RE-ENABLES the account if it was disabled, and forces a password change at
 * next sign-in. Needs shell access to the server,
 * which is exactly why it can't be abused over the web.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';
ini_set('display_errors', '1');

$username = $argv[1] ?? '';
if ($username === '' || $username === '--help') {
    fwrite(STDERR, "Usage: php bin/reset-password.php USERNAME\n");
    exit($username === '--help' ? 0 : 1);
}

$db = connect_db();
$stmt = $db->prepare('SELECT id, username, role FROM users WHERE username = ?');
$stmt->execute([$username]);
$user = $stmt->fetch();
if (!$user) {
    fwrite(STDERR, "No user named '$username'.\n");
    exit(1);
}

function prompt_hidden(string $label): string {
    fwrite(STDOUT, $label);
    $tty = function_exists('posix_isatty') && posix_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($tty) {
        shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    }
    return $line === false ? '' : rtrim($line, "\r\n");
}

$new = prompt_hidden("New password for {$user['username']} ({$user['role']}): ");
$confirm = prompt_hidden('Confirm new password: ');

if ($new !== $confirm) {
    fwrite(STDERR, "Passwords do not match. Nothing changed.\n");
    exit(1);
}
if (($problem = password_policy_error($new, $user['username'])) !== null) {
    fwrite(STDERR, "$problem Nothing changed.\n");
    exit(1);
}

$db->beginTransaction();
$db->prepare('UPDATE users SET password_hash = ?, must_change_password = 1, is_active = 1, auth_version = auth_version + 1 WHERE id = ?')
   ->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
$db->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$user['username']]);
$db->commit();

$db->prepare('INSERT INTO audit_log (user_id, username, action, target, ip) VALUES (?, ?, ?, ?, ?)')
   ->execute([$user['id'], $user['username'], 'password_reset_cli', $user['username'], 'cli']);

echo "Password updated for '{$user['username']}'. They were signed out everywhere and must choose a new password at next sign-in.\n";
