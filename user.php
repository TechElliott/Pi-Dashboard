<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/users.php';

$me = require_admin();
$db = get_db();
$registry = permission_registry();
$isNew = isset($_GET['new']);

$pageTitle = $isNew ? 'New user' : 'User';
$active = 'users';
$extraScripts = ['assets/js/users.js'];

// ---------------------------------------------------------------- not found
if (!$isNew) {
    $target = load_managed_user($db, (int) ($_GET['id'] ?? 0));
    if (!$target) {
        http_response_code(404);
        include __DIR__ . '/includes/header.php';
        echo '<div class="alert alert-warning">That user doesn\'t exist. <a href="users.php">Back to all users</a></div>';
        include __DIR__ . '/includes/footer.php';
        exit;
    }
    $pageTitle = $target['username'];
}

include __DIR__ . '/includes/header.php';

// ====================================================================== CREATE
if ($isNew):
    $roles = assignable_roles($me);
    $pageData = ['mode' => 'create'];
?>
<script>window.USER_PAGE = <?= json_encode($pageData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

<a href="users.php" class="small text-secondary text-decoration-none"><i class="bi bi-arrow-left"></i> All users</a>
<h1 class="h4 mb-4 mt-1">New user</h1>
<div id="pageAlerts"></div>

<div class="row">
    <div class="col-md-8 col-lg-6">
        <div class="card">
            <div class="card-body">
                <form id="createForm" autocomplete="off" novalidate>
                    <div class="mb-3">
                        <label class="form-label small text-secondary" for="newUsername">Username</label>
                        <input type="text" class="form-control" id="newUsername" maxlength="64" required autofocus>
                        <div class="form-text">3-64 characters: letters, numbers, dots, dashes and underscores. It can't be changed later.</div>
                        <div class="invalid-feedback" id="usernameError"></div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small text-secondary" for="newRole">Role</label>
                        <select class="form-select" id="newRole" <?= count($roles) === 1 ? 'disabled' : '' ?>>
                            <?php foreach ($roles as $r): ?>
                                <option value="<?= htmlspecialchars($r) ?>"><?= htmlspecialchars(ucfirst($r)) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">
                            A <strong>user</strong> starts with no access at all; you choose what they can do on the next screen.
                            <?php if (in_array('admin', $roles, true)): ?>
                                An <strong>admin</strong> has full access to everything and can manage regular users.
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small text-secondary d-block">Temporary password</label>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="pwMode" id="pwGenerate" value="generate" checked>
                            <label class="form-check-label" for="pwGenerate">Generate one for me <span class="text-secondary">(recommended)</span></label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="pwMode" id="pwOwn" value="own">
                            <label class="form-check-label" for="pwOwn">I'll type one</label>
                        </div>
                        <input type="text" class="form-control mt-2 d-none" id="ownPassword" autocomplete="off" placeholder="At least 10 characters">
                        <div class="form-text">They'll be made to choose their own password the first time they sign in.</div>
                    </div>

                    <button type="submit" class="btn btn-primary" id="createBtn">Create user</button>
                    <a href="users.php" class="btn btn-link text-secondary">Cancel</a>
                </form>
            </div>
        </div>
    </div>
</div>

<?php
// ======================================================================= EDIT
else:
    $manageable = can_manage_user($me, $target);
    $isUserRole = $target['role'] === 'user';
    $editable = $manageable && $isUserRole;

    $createdAppsStmt = $db->prepare('SELECT COUNT(*) FROM apps WHERE created_by = ?');
    $createdAppsStmt->execute([$target['id']]);
    $createdApps = (int) $createdAppsStmt->fetchColumn();

    $state = user_access_state($db, $target['id']);
    $version = user_access_version($state, $target);
    $serviceRows = $db->query('SELECT service, label, admin_only FROM service_settings ORDER BY sort_order ASC, service ASC')->fetchAll();
    $specificApps = specific_apps($db);
    $specificIds = array_map('intval', array_column($specificApps, 'id'));
    $totalApps = (int) $db->query('SELECT COUNT(*) FROM apps')->fetchColumn();

    $groups = [];
    foreach ($registry as $key => $def) {
        $groups[$def['group']][$key] = $def;
    }

    $permList = [];
    foreach ($registry as $key => $def) {
        $permList[] = ['key' => $key, 'label' => $def['label'], 'desc' => $def['desc'], 'risk' => $def['risk'], 'group' => $def['group']];
    }
    $pageData = [
        'mode'         => 'edit',
        'id'           => $target['id'],
        'username'     => $target['username'],
        'role'         => $target['role'],
        'isActive'     => $target['is_active'],
        'version'      => $version,
        'editable'     => $editable,
        'createdApps'  => $createdApps,
        'permissions'  => $permList,
        'presets'      => permission_presets(),
        'services'     => array_map(fn($r) => ['service' => $r['service'], 'label' => $r['label'], 'adminOnly' => (bool) (int) $r['admin_only']], $serviceRows),
        'apps'         => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name']], $specificApps),
        'state'        => [
            'permissions' => array_values(array_filter($state['permissions'], fn($k) => isset($registry[$k]))),
            'services'    => $state['services'],
            'apps'        => array_values(array_intersect($state['apps'], $specificIds)),
        ],
    ];
?>
<script>window.USER_PAGE = <?= json_encode($pageData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>

<div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
    <div>
        <a href="users.php" class="small text-secondary text-decoration-none"><i class="bi bi-arrow-left"></i> All users</a>
        <h1 class="h4 mb-0 mt-1 d-flex align-items-center gap-2 flex-wrap">
            <?= htmlspecialchars($target['username']) ?>
            <span class="badge <?= role_badge_class($target['role']) ?> fs-6"><?= htmlspecialchars(ucfirst($target['role'])) ?></span>
            <?php if (!$target['is_active']): ?><span class="badge bg-danger fs-6">Disabled</span><?php endif; ?>
        </h1>
    </div>
    <?php if ($editable): ?>
    <button type="button" class="btn btn-primary save-access-btn"><i class="bi bi-check-lg me-1"></i>Save changes</button>
    <?php endif; ?>
</div>

<div id="pageAlerts"></div>
<?php if (!$manageable): ?>
    <div class="alert alert-secondary small">
        <i class="bi bi-lock me-1"></i><?= htmlspecialchars(unmanageable_reason($me, $target)) ?>
    </div>
<?php endif; ?>

<div class="row g-4">
    <!-- ============================ left: access ============================ -->
    <div class="col-lg-8">
    <?php if ($editable): ?>

        <div class="card mb-4">
            <div class="card-header">What <?= htmlspecialchars($target['username']) ?> can do</div>
            <div class="card-body">
                <p class="text-secondary small">Updates as you change the boxes below. Nothing is saved until you press <em>Save changes</em>.</p>
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="small text-secondary mb-2">Can</div>
                        <ul class="list-unstyled small mb-0" id="effCan"></ul>
                    </div>
                    <div class="col-md-6">
                        <div class="small text-secondary mb-2">Cannot</div>
                        <ul class="list-unstyled small mb-0" id="effCannot"></ul>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span>Permissions</span>
                <span class="d-flex gap-2 flex-wrap align-items-center">
                    <span class="small text-secondary">Presets:</span>
                    <?php foreach (permission_presets() as $preset): ?>
                        <button type="button" class="btn btn-sm btn-outline-secondary preset-btn"
                                data-preset="<?= htmlspecialchars($preset['key']) ?>"
                                title="<?= htmlspecialchars($preset['desc']) ?>"><?= htmlspecialchars($preset['label']) ?></button>
                    <?php endforeach; ?>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="clearPerms">Clear all</button>
                </span>
            </div>
            <div class="card-body">
                <?php foreach ($groups as $groupName => $defs): ?>
                    <div class="small text-secondary text-uppercase mb-2 mt-2"><?= htmlspecialchars($groupName) ?></div>
                    <?php foreach ($defs as $key => $def): ?>
                        <div class="form-check mb-2">
                            <input class="form-check-input perm-check" type="checkbox" id="perm_<?= htmlspecialchars($key) ?>"
                                   data-perm="<?= htmlspecialchars($key) ?>"
                                   <?= in_array($key, $state['permissions'], true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="perm_<?= htmlspecialchars($key) ?>">
                                <span class="fw-semibold"><?= htmlspecialchars($def['label']) ?></span>
                                <span class="badge <?= risk_badge_class($def['risk']) ?> ms-1"><?= htmlspecialchars(ucfirst($def['risk'])) ?> risk</span>
                                <span class="d-block small text-secondary"><?= htmlspecialchars($def['desc']) ?></span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header">Services</div>
            <div class="card-body">
                <p class="small text-secondary">
                    Give access to individual services instead of all of them. <strong>View</strong> shows the service and its status;
                    <strong>Control</strong> adds start, stop and restart. These add to the permissions above.
                </p>
                <?php if (!$serviceRows): ?>
                    <div class="text-secondary small">No services are being managed yet.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <tbody>
                        <?php foreach ($serviceRows as $i => $svc):
                            $locked = (bool) (int) $svc['admin_only'];
                            $level = $state['services'][$svc['service']] ?? 'none';
                        ?>
                            <tr class="svc-row" data-service="<?= htmlspecialchars($svc['service']) ?>" data-locked="<?= $locked ? '1' : '0' ?>">
                                <td>
                                    <?= htmlspecialchars($svc['label']) ?>
                                    <span class="text-secondary small d-block"><?= htmlspecialchars($svc['service']) ?></span>
                                </td>
                                <td class="text-end">
                                <?php if ($locked): ?>
                                    <span class="badge bg-dark border"><i class="bi bi-lock-fill me-1"></i>Admin-only</span>
                                <?php else: foreach (['none' => 'None', 'view' => 'View', 'control' => 'Control'] as $val => $text): ?>
                                    <div class="form-check form-check-inline me-2">
                                        <input class="form-check-input" type="radio" name="svc_<?= $i ?>" id="svc_<?= $i ?>_<?= $val ?>"
                                               value="<?= $val ?>" <?= $level === $val ? 'checked' : '' ?>>
                                        <label class="form-check-label small" for="svc_<?= $i ?>_<?= $val ?>"><?= $text ?></label>
                                    </div>
                                <?php endforeach; endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header">Apps</div>
            <div class="card-body">
                <p class="small text-secondary">
                    Everyone signed in sees apps set to <em>Public</em> or <em>Signed-in</em>, and apps they create themselves.
                    Tick the apps below to also share them with <?= htmlspecialchars($target['username']) ?>.
                </p>
                <?php if (!$specificApps): ?>
                    <div class="alert alert-secondary small mb-0">
                        <?php if ($totalApps === 0): ?>
                            There are no apps yet.
                        <?php else: ?>
                            None of your <?= $totalApps ?> app<?= $totalApps === 1 ? ' is' : 's are' ?> set to <em>Specific people</em>, so there is nothing to pick here.
                            To share an app with chosen people, open it on the <a href="apps.php">Apps page</a>, press its pencil
                            and set <em>Who can see this app</em> to <em>Specific people</em>.
                        <?php endif; ?>
                    </div>
                <?php else: foreach ($specificApps as $app): ?>
                    <div class="form-check mb-1">
                        <input class="form-check-input app-check" type="checkbox" id="app_<?= (int) $app['id'] ?>"
                               data-app="<?= (int) $app['id'] ?>" <?= in_array((int) $app['id'], $state['apps'], true) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="app_<?= (int) $app['id'] ?>"><?= htmlspecialchars($app['name']) ?></label>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </div>

        <div class="text-end mb-4">
            <button type="button" class="btn btn-primary save-access-btn"><i class="bi bi-check-lg me-1"></i>Save changes</button>
        </div>

    <?php elseif ($target['role'] !== 'user'): ?>
        <div class="card">
            <div class="card-body">
                <h2 class="h6">Full access</h2>
                <p class="small text-secondary mb-0">
                    <?php if ($target['role'] === 'owner'): ?>
                        The owner can do everything, including managing administrators.
                    <?php else: ?>
                        Administrators can do everything except manage other administrators. They can create and manage regular users.
                        There are no individual permissions to set.
                    <?php endif; ?>
                </p>
            </div>
        </div>
    <?php else: ?>
        <div class="card">
            <div class="card-body small text-secondary">
                This is a regular user with <?= count($state['permissions']) ?> permission<?= count($state['permissions']) === 1 ? '' : 's' ?>,
                <?= count($state['services']) ?> service grant<?= count($state['services']) === 1 ? '' : 's' ?> and
                <?= count(array_intersect($state['apps'], $specificIds)) ?> shared app<?= count(array_intersect($state['apps'], $specificIds)) === 1 ? '' : 's' ?>.
                You can't change them.
            </div>
        </div>
    <?php endif; ?>
    </div>

    <!-- =========================== right: account =========================== -->
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header">Account</div>
            <div class="card-body">
                <dl class="row small mb-3">
                    <dt class="col-5 text-secondary fw-normal">Status</dt>
                    <dd class="col-7"><?= $target['is_active'] ? '<span class="text-success">Active</span>' : '<span class="text-danger">Disabled</span>' ?></dd>
                    <dt class="col-5 text-secondary fw-normal">Created</dt>
                    <dd class="col-7">
                        <?= htmlspecialchars(date('Y-m-d', (int) $target['created_ts'])) ?>
                        <?php if ($target['created_by_name'] !== null): ?>
                            <span class="text-secondary d-block">by <?= htmlspecialchars($target['created_by_name']) ?></span>
                        <?php endif; ?>
                    </dd>
                    <dt class="col-5 text-secondary fw-normal">Last sign-in</dt>
                    <dd class="col-7">
                        <?= htmlspecialchars(time_ago($target['last_login_ts'] !== null ? (int) $target['last_login_ts'] : null)) ?>
                        <?php if ($target['last_login_ip']): ?>
                            <span class="text-secondary d-block"><?= htmlspecialchars($target['last_login_ip']) ?></span>
                        <?php endif; ?>
                    </dd>
                    <dt class="col-5 text-secondary fw-normal">Password</dt>
                    <dd class="col-7"><?= $target['must_change_password'] ? '<span class="text-warning">Must change at next sign-in</span>' : 'Set by the user' ?></dd>
                </dl>

                <?php if ($manageable): ?>
                    <?php if ($me['is_owner']): ?>
                    <div class="mb-3">
                        <label class="form-label small text-secondary" for="roleSelect">Role</label>
                        <div class="input-group input-group-sm">
                            <select class="form-select" id="roleSelect">
                                <option value="user" <?= $target['role'] === 'user' ? 'selected' : '' ?>>User</option>
                                <option value="admin" <?= $target['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                            </select>
                            <button type="button" class="btn btn-outline-primary" id="roleBtn" disabled>Change role</button>
                        </div>
                        <div class="form-text">Changing the role clears their permissions, service and app access.</div>
                    </div>
                    <?php endif; ?>

                    <div class="d-grid gap-2">
                        <button type="button" class="btn btn-sm <?= $target['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>" id="toggleActiveBtn">
                            <i class="bi bi-<?= $target['is_active'] ? 'slash-circle' : 'check-circle' ?> me-1"></i><?= $target['is_active'] ? 'Disable account' : 'Enable account' ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="resetPwBtn">
                            <i class="bi bi-key me-1"></i>Reset password
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="revokeBtn">
                            <i class="bi bi-box-arrow-right me-1"></i>Sign out everywhere
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="deleteBtn">
                            <i class="bi bi-trash me-1"></i>Delete user
                        </button>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ======================= shared modals (used by users.js) ======================= -->
<div class="modal fade" id="confirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="confirmTitle">Confirm</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p id="confirmBody" class="mb-2"></p>
                <ul id="confirmItems" class="small mb-0"></ul>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="confirmOk">Confirm</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="tempPwModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Temporary password</h5>
            </div>
            <div class="modal-body">
                <p class="small mb-2">Give this to <strong id="tempPwUser"></strong>. <span class="text-warning">It is shown only once</span>; it can't be looked up later.
                   They'll be asked to choose their own at first sign-in.</p>
                <div class="input-group">
                    <input type="text" class="form-control font-monospace" id="tempPwValue" readonly>
                    <button type="button" class="btn btn-outline-secondary" id="tempPwCopy"><i class="bi bi-clipboard me-1"></i>Copy</button>
                </div>
                <div class="form-text" id="tempPwCopyNote"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" id="tempPwDone">I've saved it</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-danger">Delete user</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small">This permanently deletes the account and all of its permissions and access. It can't be undone.
                   Audit history keeps their name.</p>
                <div class="alert alert-warning small d-none" id="deleteAppsNote"></div>
                <label class="form-label small text-secondary" for="deleteConfirmInput">Type <strong id="deleteName"></strong> to confirm</label>
                <input type="text" class="form-control" id="deleteConfirmInput" autocomplete="off">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="deleteOk" disabled>Delete user</button>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
