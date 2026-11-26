<?php
require_once __DIR__ . '/config.php';
require_permission('view_phpinfo');
$pageTitle = 'PHP Info';
$active = 'phpinfo';

// Capture phpinfo()'s raw output, then strip everything outside <body> —
// phpinfo() normally ships its own full HTML document with a hardcoded
// light-mode <style> block, which we don't want fighting with ours.
ob_start();
phpinfo();
$phpinfoRaw = ob_get_clean();

$phpinfoBody = $phpinfoRaw;
if (preg_match('/<body[^>]*>(.*)<\/body>/is', $phpinfoRaw, $m)) {
    $phpinfoBody = $m[1];
}

include __DIR__ . '/includes/header.php';
?>

<div class="mb-3">
    <h1 class="h4 mb-0">PHP Info</h1>
    <p class="text-secondary small mb-0">Full PHP configuration for this server.</p>
</div>

<div class="alert alert-warning small mb-3">
    <i class="bi bi-exclamation-triangle-fill me-1"></i>
    This page reveals detailed server information — file paths, loaded modules,
    and configuration values (potentially including environment variables). It's
    gated behind your dashboard login like everything else here, but treat it as
    more sensitive than the rest of the dashboard, and don't share screenshots of
    it publicly.
</div>

<div class="card">
    <div class="card-body phpinfo-wrapper">
        <?= $phpinfoBody ?>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
