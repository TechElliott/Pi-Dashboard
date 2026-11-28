<?php
require_once __DIR__ . '/config.php';
$me = require_login();
$pageTitle = 'Apps';
$active = 'apps';
$caps = [
    'add'           => can('apps_add'),
    'edit'          => can('apps_edit'),
    'delete'        => can('apps_delete'),
    'setVisibility' => can('apps_set_visibility'),
];
include __DIR__ . '/includes/header.php';
?>
<script>window.APP_CAPS = <?= json_encode($caps) ?>;</script>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h4 mb-0">Your Apps</h1>
        <p class="text-secondary small mb-0">
            <?= $caps['setVisibility']
                ? 'Quick links to everything hosted on your Pi. The label on each tile shows who can see it.'
                : 'Quick links to the apps you can use.' ?>
        </p>
    </div>
    <?php if (can('apps_add')): ?>
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#appModal" id="addAppBtn">
        <i class="bi bi-plus-lg me-1"></i>Add App
    </button>
    <?php endif; ?>
</div>

<div id="appsGrid" class="app-grid">
    <div class="text-secondary small">Loading apps&hellip;</div>
</div>

<!-- Add / Edit App Modal -->
<div class="modal fade" id="appModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form id="appForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="appModalTitle">Add App</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="appId" value="">
                    <fieldset id="appFields" class="border-0 p-0 m-0">
                    <div class="mb-3">
                        <label class="form-label small text-secondary">Name</label>
                        <input type="text" class="form-control" id="appName" placeholder="e.g. Pi-hole" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small text-secondary">Location</label>
                        <div class="input-group">
                            <span class="input-group-text">Host</span>
                            <input type="text" class="form-control" id="appPath" placeholder="/pi-hole (leave blank for the root)">
                        </div>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="appHasPort">
                        <label class="form-check-label small" for="appHasPort">Uses a specific port</label>
                    </div>
                    <div class="mb-3 d-none" id="appPortWrapper">
                        <div class="input-group">
                            <span class="input-group-text">Port</span>
                            <input type="number" class="form-control" id="appPort" placeholder="8080" min="1" max="65535">
                        </div>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="appAdvancedToggle">
                        <label class="form-check-label small" for="appAdvancedToggle">
                            This app is on a different device (advanced: enter a full URL)
                        </label>
                    </div>
                    <div class="mb-3 d-none" id="appAdvancedWrapper">
                        <label class="form-label small text-secondary">Full URL</label>
                        <input type="text" class="form-control" id="appUrl" placeholder="http://192.168.1.1/ or https://example.com">
                        <div class="form-text">
                            Use this if the app isn't running on this Pi — a router's admin page, another
                            server, etc. <code>{host}</code> still works here too if needed.
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-8">
                            <label class="form-label small text-secondary">Icon</label>
                            <select class="form-select" id="appIcon"></select>
                        </div>
                        <div class="col-4">
                            <label class="form-label small text-secondary">Color</label>
                            <input type="color" class="form-control form-control-color w-100" id="appColor" value="#0d6efd">
                        </div>
                    </div>
                    <?php if ($caps['setVisibility']): ?>
                    <div class="mb-3" id="visibilityWrapper">
                        <label class="form-label small text-secondary" for="appVisibility">Who can see this app</label>
                        <select class="form-select" id="appVisibility">
                            <option value="hidden">Only administrators (and whoever created it)</option>
                            <option value="specific">Specific people</option>
                            <option value="signed_in">Anyone who is signed in</option>
                            <option value="public">Everyone, including people who aren't signed in</option>
                        </select>
                        <div class="form-text" id="visibilityHelp"></div>
                        <div class="mt-2 d-none" id="specificWrapper">
                            <div class="small text-secondary mb-1">Choose who</div>
                            <div class="border rounded p-2" id="specificUsers" style="max-height: 180px; overflow-y: auto;"></div>
                            <div class="form-text">Administrators and the owner always see every app.</div>
                        </div>
                    </div>
                    <?php elseif ($caps['add']): ?>
                    <div class="alert alert-secondary small py-2 d-none" id="hiddenNote">
                        <i class="bi bi-eye-slash me-1"></i>New apps start hidden: only you and administrators can see them
                        until an administrator makes them visible.
                    </div>
                    <?php endif; ?>
                    </fieldset>
                    <div class="text-center py-3 bg-body-tertiary rounded">
                        <span class="small text-secondary d-block mb-2">Preview</span>
                        <div class="app-tile mx-auto" style="pointer-events:none;">
                            <div class="app-icon" id="previewIcon"><i class="bi bi-app"></i></div>
                            <div class="app-name" id="previewName">App name</div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-danger me-auto d-none" id="deleteAppBtn">
                        <i class="bi bi-trash me-1"></i>Delete
                    </button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="saveAppBtn">Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
