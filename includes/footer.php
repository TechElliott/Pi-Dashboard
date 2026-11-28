</main>

<?php if (current_user() && (can('power_reboot') || can('power_shutdown'))): ?>
<!-- Power confirmation modal (triggered from the nav bar on every page) -->
<div class="modal fade" id="powerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="powerModalTitle">Confirm</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p id="powerModalBody" class="mb-3"></p>
                <label class="form-label small text-secondary" id="powerModalLabel"></label>
                <input type="text" class="form-control" id="powerConfirmInput" autocomplete="off">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="powerConfirmBtn" disabled>Confirm</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (current_user() && can('view_service_details')): ?>
<!-- Service details modal (triggered from any service's Details button, on any page) -->
<div class="modal fade" id="serviceDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title d-flex align-items-center gap-2" id="detailsModalTitle">
                    <span class="status-dot" id="detailsStatusDot"></span>
                    <span id="detailsModalLabel">Service</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="detailsLoading" class="text-secondary small">Loading details&hellip;</div>
                <div id="detailsContent" class="d-none">
                    <div class="row g-3 mb-3">
                        <div class="col-6 col-md-3">
                            <div class="text-secondary small">Status</div>
                            <div class="fw-semibold" id="detailsStatus">&mdash;</div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="text-secondary small">Uptime</div>
                            <div class="fw-semibold" id="detailsUptime">&mdash;</div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="text-secondary small">Memory</div>
                            <div class="fw-semibold" id="detailsMemory">&mdash;</div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="text-secondary small">PID</div>
                            <div class="fw-semibold" id="detailsPid">&mdash;</div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <button class="btn btn-sm btn-outline-success" id="detailsStartBtn" data-action="start">
                            <i class="bi bi-play-fill me-1"></i>Start
                        </button>
                        <button class="btn btn-sm btn-outline-danger" id="detailsStopBtn" data-action="stop">
                            <i class="bi bi-stop-fill me-1"></i>Stop
                        </button>
                        <button class="btn btn-sm btn-outline-warning" id="detailsRestartBtn" data-action="restart">
                            <i class="bi bi-arrow-clockwise me-1"></i>Restart
                        </button>
                    </div>
                    <div class="text-secondary small mb-2">Recent log lines</div>
                    <pre id="detailsLogs" class="log-viewer">&mdash;</pre>
                </div>
                <div id="detailsError" class="alert alert-warning small d-none"></div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<footer class="text-center text-secondary small py-4">
    Pi Dashboard &middot; <span id="footerClock"></span>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.7/Sortable.min.js"></script>
<script>
    const CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;
    function updateFooterClock() {
        const el = document.getElementById('footerClock');
        if (el) el.textContent = new Date().toLocaleString();
    }
    updateFooterClock();
    setInterval(updateFooterClock, 1000);
</script>
<script src="assets/js/dashboard.js?v=<?= @filemtime(__DIR__ . '/../assets/js/dashboard.js') ?: time() ?>"></script>
<?php foreach (($extraScripts ?? []) as $extraScript): // page-specific scripts, e.g. user.php sets ['assets/js/users.js'] ?>
<script src="<?= htmlspecialchars($extraScript) ?>?v=<?= @filemtime(__DIR__ . '/../' . $extraScript) ?: time() ?>"></script>
<?php endforeach; ?>
</body>
</html>
