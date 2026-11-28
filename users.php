<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/users.php';

$me = require_admin();
$db = get_db();
$users = list_users_with_summary($db);
$canCreate = (bool) assignable_roles($me);

$pageTitle = 'Users';
$active = 'users';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <div>
        <h1 class="h4 mb-0">Users</h1>
        <p class="text-secondary small mb-0">
            <?php if ($me['is_owner']): ?>
                You are the owner: you can manage administrators and regular users.
            <?php else: ?>
                You can manage regular users. Only the owner can manage administrators.
            <?php endif; ?>
        </p>
    </div>
    <?php if ($canCreate): ?>
    <a href="user.php?new=1" class="btn btn-primary btn-sm">
        <i class="bi bi-person-plus me-1"></i>New user
    </a>
    <?php endif; ?>
</div>

<?php if (isset($_GET['deleted']) && is_string($_GET['deleted']) && $_GET['deleted'] !== ''): ?>
    <div class="alert alert-success small">
        <i class="bi bi-check-circle me-1"></i>User <strong><?= htmlspecialchars(substr($_GET['deleted'], 0, 64)) ?></strong> was deleted.
    </div>
<?php endif; ?>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr class="small text-secondary">
                    <th>User</th>
                    <th>Role</th>
                    <th>Last sign-in</th>
                    <th>Access</th>
                    <th>Created by</th>
                    <th class="text-end"></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $row):
                $isSelf = (int) $row['id'] === $me['id'];
                $manageable = can_manage_user($me, ['id' => (int) $row['id'], 'role' => $row['role']]);
            ?>
                <tr>
                    <td>
                        <a class="fw-semibold text-decoration-none" href="user.php?id=<?= (int) $row['id'] ?>">
                            <?= htmlspecialchars($row['username']) ?>
                        </a>
                        <?php if ($isSelf): ?><span class="badge bg-dark border ms-1">You</span><?php endif; ?>
                        <?php if (!(int) $row['is_active']): ?><span class="badge bg-danger ms-1">Disabled</span><?php endif; ?>
                        <?php if ((int) $row['must_change_password']): ?>
                            <span class="badge bg-warning text-dark ms-1" title="Must choose a new password at next sign-in">Password change pending</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge <?= role_badge_class($row['role']) ?>"><?= htmlspecialchars(ucfirst($row['role'])) ?></span></td>
                    <td class="small text-secondary"><?= htmlspecialchars(time_ago($row['last_login_ts'] !== null ? (int) $row['last_login_ts'] : null)) ?></td>
                    <td class="small">
                        <?php if ($row['role'] === 'user'): ?>
                            <?= (int) $row['perm_count'] ?> permission<?= (int) $row['perm_count'] === 1 ? '' : 's' ?>
                            &middot; <?= (int) $row['svc_count'] ?> service<?= (int) $row['svc_count'] === 1 ? '' : 's' ?>
                            &middot; <?= (int) $row['app_count'] ?> app<?= (int) $row['app_count'] === 1 ? '' : 's' ?>
                        <?php else: ?>
                            <span class="text-secondary">Full access</span>
                        <?php endif; ?>
                    </td>
                    <td class="small text-secondary"><?= $row['created_by_name'] !== null ? htmlspecialchars($row['created_by_name']) : '&mdash;' ?></td>
                    <td class="text-end">
                        <?php if ($manageable): ?>
                            <a class="btn btn-sm btn-outline-primary" href="user.php?id=<?= (int) $row['id'] ?>">Edit</a>
                        <?php else: ?>
                            <a class="btn btn-sm btn-outline-secondary" href="user.php?id=<?= (int) $row['id'] ?>">View</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
