<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= isset($pageTitle) ? htmlspecialchars($pageTitle) . ' · ' : '' ?>Pi Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/custom.css?v=<?= @filemtime(__DIR__ . '/../assets/css/custom.css') ?: time() ?>" rel="stylesheet">
    <link rel="icon" href="assets/img/favicon.ico">
</head>
<body>
<?php
$u = current_user();
$navServices = $u && can_view_any_service(get_db(), $u);
$navApache = $u && user_can($u, 'view_apache');
$navPhpinfo = $u && user_can($u, 'view_phpinfo');
$navReboot = $u && user_can($u, 'power_reboot');
$navShutdown = $u && user_can($u, 'power_shutdown');
$navUsers = $u && $u['is_admin'];
?>
    <nav class="navbar navbar-expand-lg border-bottom sticky-top navbar-dark">
        <div class="container-fluid px-3 px-md-4">
            <a class="navbar-brand d-flex align-items-center gap-2" href="index.php">
                <img src="assets/img/favicon.ico" height="40" width="40">
                <span class="fw-semibold">Pi Dashboard</span>
            </a>
            <?php if (!$u): ?>
                <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                    <li class="nav-item">
                        <a class="nav-link <?= ($active ?? '') === 'dashboard' ? 'active' : '' ?>" href="index.php">
                            <i class="bi bi-speedometer2 me-1"></i>Dashboard
                        </a>
                    </li>
                </ul>
                <?php if (($active ?? '') !== 'login'): ?>
                <a class="btn btn-sm btn-primary" href="login.php">
                    <i class="bi bi-box-arrow-in-right me-1"></i>Sign in
                </a>
                <?php endif; ?>
            <?php else: ?>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navMain">
                <span class="navbar-toggler-icon"></span>
            </button>

            <div class="collapse navbar-collapse" id="navMain">
                <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                    <li class="nav-item">
                        <a class="nav-link <?= ($active ?? '') === 'dashboard' ? 'active' : '' ?>" href="index.php">
                            <i class="bi bi-speedometer2 me-1"></i>Dashboard
                        </a>
                    </li>
                    <?php if ($navServices): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= ($active ?? '') === 'services' ? 'active' : '' ?>" href="services.php">
                            <i class="bi bi-toggles me-1"></i>Services
                        </a>
                    </li>
                    <?php endif; ?>
                    <li class="nav-item">
                        <a class="nav-link <?= ($active ?? '') === 'apps' ? 'active' : '' ?>" href="apps.php">
                            <i class="bi bi-grid-3x3-gap-fill me-1"></i>Apps
                        </a>
                    </li>
                    <?php if ($navUsers): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= ($active ?? '') === 'users' ? 'active' : '' ?>" href="users.php">
                            <i class="bi bi-people-fill me-1"></i>Users
                        </a>
                    </li>
                    <?php endif; ?>
                </ul>

                <div class="d-flex align-items-center gap-3">
                    <span class="d-flex align-items-center gap-2 small text-secondary" id="connectionStatus">
                        <span class="live-dot" id="connectionDot"></span> <span id="connectionText">Connecting&hellip;</span>
                    </span>
                    <?php if ($u): ?>
                        <?php if ($navReboot || $navShutdown): ?>
                        <div class="btn-group btn-group-sm" role="group">
                            <?php if ($navReboot): ?>
                            <button class="btn btn-outline-warning power-btn" data-action="reboot" title="Restart server">
                                <i class="bi bi-arrow-clockwise"></i>
                            </button>
                            <?php endif; ?>
                            <?php if ($navShutdown): ?>
                            <button class="btn btn-outline-danger power-btn" data-action="shutdown" title="Shut down server">
                                <i class="bi bi-power"></i>
                            </button>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle d-flex align-items-center gap-1" type="button" data-bs-toggle="dropdown">
                                <i class="bi bi-person-circle"></i> <?= htmlspecialchars($u['username']) ?>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end">
                                <li>
                                    <h6 class="dropdown-header">
                                        <?= htmlspecialchars(ucfirst($u['role'])) ?>
                                    </h6>
                                </li>
                                <li>
                                    <hr class="dropdown-divider">
                                </li>
                                <?php if ($navApache): ?>
                                <li>
                                    <a class="dropdown-item" href="apache-status.php">
                                        <i class="bi bi-hdd-network-fill me-2"></i>Apache
                                    </a>
                                </li>
                                <?php endif; ?>
                                <?php if ($navPhpinfo): ?>
                                <li>
                                    <a class="dropdown-item" href="phpinfo.php">
                                        <i class="bi bi-info-circle me-2"></i>PHP Info
                                    </a>
                                </li>
                                <?php endif; ?>
                                <li>
                                    <hr class="dropdown-divider">
                                </li>
                                <li>
                                    <a class="dropdown-item" href="account.php">
                                        <i class="bi bi-key me-2"></i>Change password
                                    </a>
                                </li>
                                <li>
                                    <a class="dropdown-item" href="logout.php">
                                        <i class="bi bi-box-arrow-right me-2"></i>Sign out
                                    </a>
                                </li>
                            </ul>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </nav>
    <main class="container-fluid px-3 px-md-4 py-4">
