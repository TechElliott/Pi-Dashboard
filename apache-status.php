<?php
require_once __DIR__ . '/config.php';
require_permission('view_apache');
$pageTitle = 'Apache Status';
$active = 'apache';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
    <div>
        <h1 class="h4 mb-0">Apache Status</h1>
        <p class="text-secondary small mb-0" id="apacheUptimeLine">&nbsp;</p>
    </div>
    <span class="badge text-bg-secondary" id="apacheLastUpdated">Loading&hellip;</span>
</div>

<div id="apacheError" class="alert alert-warning small d-none"></div>

<div id="apacheStatsRow" class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card stat-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="text-secondary small">Requests / sec</div>
                        <div class="stat-value" id="apacheReqPerSec">&mdash;</div>
                    </div>
                    <i class="bi bi-lightning-charge-fill fs-3 text-primary"></i>
                </div>
                <div class="text-secondary small mt-1" id="apacheTotalReqLine">&nbsp;</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card stat-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="text-secondary small">Throughput</div>
                        <div class="stat-value" id="apacheThroughput">&mdash;</div>
                    </div>
                    <i class="bi bi-arrow-down-up fs-3 text-success"></i>
                </div>
                <div class="text-secondary small mt-1" id="apacheBytesPerReqLine">&nbsp;</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card stat-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="text-secondary small">CPU Load</div>
                        <div class="stat-value" id="apacheCpuLoad">&mdash;</div>
                    </div>
                    <i class="bi bi-cpu fs-3 text-warning"></i>
                </div>
                <div class="text-secondary small mt-1">Apache's own share, not the whole Pi</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card stat-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="text-secondary small">Workers</div>
                        <div class="stat-value" id="apacheWorkers">&mdash;</div>
                    </div>
                    <i class="bi bi-people-fill fs-3 text-danger"></i>
                </div>
                <div class="text-secondary small mt-1" id="apacheWorkersDetail">&nbsp;</div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header">
        <i class="bi bi-grid-3x3-gap me-2"></i>Worker Scoreboard
    </div>
    <div class="card-body">
        <p class="text-secondary small">
            Each square is one worker slot. Hover a square to see what it's doing right now.
        </p>
        <div id="scoreboardGrid" class="scoreboard-grid mb-3"></div>
        <div class="d-flex flex-wrap gap-3 small text-secondary" id="scoreboardLegend"></div>
    </div>
</div>

<div class="alert alert-secondary small">
    <i class="bi bi-info-circle me-1"></i>
    Pulled live from Apache's <code>mod_status</code> module. If nothing above is loading, it probably isn't
    enabled yet — see <code>README.md</code> for setup.
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
