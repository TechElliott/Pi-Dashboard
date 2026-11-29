<?php
require_once __DIR__ . '/config.php';
$me = require_login();
if (!can_view_any_service(get_db(), $me)) {
    forbidden();
}
$canManage = can('services_manage');
$pageTitle = 'Services';
$active = 'services';
// What this person may do, for the script. The server enforces every one of these regardless;
// this only decides which buttons get drawn.
$caps = ['manage' => $canManage, 'details' => can('view_service_details'), 'admin' => $me['is_admin']];
include __DIR__ . '/includes/header.php';
?>
<script>window.SERVICE_CAPS = <?= json_encode($caps) ?>;</script>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h1 class="h4 mb-0">Services</h1>
        <p class="text-secondary small mb-0">
            <?= $me['is_admin'] ? 'Start, stop, and manage system services.' : 'The services you have access to.' ?>
        </p>
        <?php if ($me['is_admin']): ?>
        <p class="text-secondary small mb-0 mt-1">
            <i class="bi bi-lock-fill text-warning"></i> <strong>Admin-only</strong> services can't be seen or controlled by regular
            users, whatever they've been granted. Use the lock on a row to change it, and
            <i class="bi bi-people"></i> to see who has access.
        </p>
        <?php endif; ?>
    </div>
    <button class="btn btn-sm btn-outline-secondary" id="refreshServices">
        <i class="bi bi-arrow-clockwise me-1"></i>Refresh
    </button>
</div>

<div id="servicesList" class="row g-3 mb-4">
    <div class="col-12 text-secondary small">Loading services&hellip;</div>
</div>

<?php if ($canManage): ?>
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-search me-2"></i>Discover Services</span>
        <input type="text" class="form-control form-control-sm" id="serviceSearch"
               placeholder="Search all system services&hellip;" style="max-width:260px;">
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Every systemd service on this machine, pulled live from <code>systemctl</code>.
            Toggle one on to add it to your managed list above — no file editing or sudoers
            changes needed for each new service.
        </p>
        <div id="discoverList" class="d-flex flex-column gap-2">
            <div class="text-secondary small">Scanning system services&hellip;</div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="alert alert-secondary small mt-4">
    <i class="bi bi-info-circle me-1"></i>
    Starting/stopping a service requires the sudoers rule and wrapper script described in
    <code>README.md</code> to be installed on the Pi.
</div>

<?php if ($me['is_admin']): ?>
<!-- Who has access to one service (read-only; people are edited from their own page) -->
<div class="modal fade" id="serviceAccessModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="serviceAccessTitle">Who has access</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="serviceAccessBody" class="small"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
