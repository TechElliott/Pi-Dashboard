<?php
require_once __DIR__ . '/config.php';
require_login();
$pageTitle = 'Dashboard';
$active = 'dashboard';
include __DIR__ . '/includes/header.php';
?>

<!-- Device Info -->
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h1 class="h4 mb-0" id="hostnameHeading">System Overview</h1>  <!-- Device Name -->
        <p class="text-secondary small mb-0" id="uptimeLine">&nbsp;</p> <!-- Uptime -->
    </div>
    <span class="badge text-bg-secondary" id="lastUpdated">Loading&hellip;</span>
</div>

<!-- Stat cards -->
<div class="row g-3 mb-4">
    <!-- CPU Usage -->
    <div class="col-6 col-lg-3">
        <div class="card stat-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="text-secondary small">CPU Usage</div>
                        <div class="stat-value" id="cpuValue">&mdash;</div>
                    </div>
                    <i class="bi bi-cpu fs-3 text-primary"></i>
                </div>
                <div class="progress mt-2" style="height:6px;">
                    <div class="progress-bar bg-primary" id="cpuBar" style="width:0%"></div>
                </div>
                <div class="text-secondary small mt-1" id="loadAvgLine">&nbsp;</div>
            </div>
        </div>
    </div>

    <!-- Memory Usage -->
    <div class="col-6 col-lg-3">
        <div class="card stat-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="text-secondary small">Memory</div>
                        <div class="stat-value" id="memValue">&mdash;</div>
                    </div>
                    <i class="bi bi-memory fs-3 text-success"></i>
                </div>
                <div class="progress mt-2" style="height:6px;">
                    <div class="progress-bar bg-success" id="memBar" style="width:0%"></div>
                </div>
                <div class="text-secondary small mt-1" id="memDetailLine">&nbsp;</div>
            </div>
        </div>
    </div>

    <!-- Disk Usage -->
    <div class="col-6 col-lg-3">
        <div class="card stat-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="text-secondary small">Disk (/)</div>
                        <div class="stat-value" id="diskValue">&mdash;</div>
                    </div>
                    <i class="bi bi-hdd fs-3 text-warning"></i>
                </div>
                <div class="progress mt-2" style="height:6px;">
                    <div class="progress-bar bg-warning" id="diskBar" style="width:0%"></div>
                </div>
                <div class="text-secondary small mt-1" id="diskDetailLine">&nbsp;</div>
            </div>
        </div>
    </div>

    <!-- Temperature -->
    <div class="col-6 col-lg-3">
        <div class="card stat-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="text-secondary small">Temperature</div>
                        <div class="stat-value" id="tempValue">&mdash;</div>
                    </div>
                    <i class="bi bi-thermometer-half fs-3 text-danger"></i>
                </div>
                <div class="text-secondary small mt-3" id="tempStatusLine">&nbsp;</div>
            </div>
        </div>
    </div>
</div>

<!-- Main Content -->
<div class="row g-3">
    <!-- Services -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-toggles me-2"></i>Services</span>
                <a href="services.php" class="btn btn-sm btn-outline-secondary">Manage all</a>
            </div>
            <div class="card-body">
                <div id="servicesPreview" class="d-flex flex-column gap-2">
                    <div class="text-secondary small">Loading services&hellip;</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Apps -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-grid-3x3-gap-fill me-2"></i>Your Apps</span>
                <a href="apps.php" class="btn btn-sm btn-outline-secondary">Manage all</a>
            </div>
            <div class="card-body">
                <div id="appsPreview" class="app-grid">
                    <div class="text-secondary small">Loading apps&hellip;</div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
