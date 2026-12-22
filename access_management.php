<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();

// Create the small delegation table on first use. This is safe to run repeatedly.
$pdo->exec("
    CREATE TABLE IF NOT EXISTS rms_access_managers (
        user_id INT NOT NULL PRIMARY KEY,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        granted_by INT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_rms_access_managers_active (is_active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

if (!user_can_manage_access()) {
    http_response_code(403);
    exit('Access denied. Ask a Super Admin to grant Access Management permission.');
}

$actor = current_user();
$isSuperAdmin = user_is_super_admin();
$allowedRoles = ['admin', 'hr', 'approver', 'manager', 'training_manager', 'viewer'];
$editableRoles = $isSuperAdmin ? $allowedRoles : ['hr', 'approver', 'manager', 'training_manager', 'viewer'];
$flash = $_SESSION['access_management_flash'] ?? null;
unset($_SESSION['access_management_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save_user_access') {
            $targetId = (int)($_POST['user_id'] ?? 0);
            $role = (string)($_POST['role'] ?? '');
            $canApprove = !empty($_POST['can_final_approve']) ? 1 : 0;
            if ($targetId < 1 || !in_array($role, $allowedRoles, true)) {
                throw new RuntimeException('Invalid user or role.');
            }

            $q = $pdo->prepare('SELECT id, role FROM users WHERE id=? LIMIT 1');
            $q->execute([$targetId]);
            $target = $q->fetch();
            if (!$target) throw new RuntimeException('User not found.');
            if ($target['role'] === 'super_admin') {
                throw new RuntimeException('Super Admin role cannot be changed from this page.');
            }
            if (!$isSuperAdmin && (int)$targetId === (int)$actor['id']) {
                throw new RuntimeException('Delegated Access Managers cannot change their own role.');
            }

            // Preserve existing reporting manager assignment; only role capability changes here.
            $pdo->prepare('UPDATE users SET role=?, can_final_approve=? WHERE id=?')
                ->execute([$role, $canApprove, $targetId]);
            $_SESSION['access_management_flash'] = ['type'=>'success','message'=>'User access updated successfully.'];
        } elseif ($action === 'delegate_access_manager') {
            if (!$isSuperAdmin) throw new RuntimeException('Only Super Admin can delegate Access Management.');
            $targetId = (int)($_POST['user_id'] ?? 0);
            $enabled = !empty($_POST['enabled']) ? 1 : 0;
            if ($targetId < 1 || $targetId === (int)$actor['id']) {
                throw new RuntimeException('Select another user to delegate access management.');
            }
            $q = $pdo->prepare("SELECT id, role FROM users WHERE id=? AND is_active=1 LIMIT 1");
            $q->execute([$targetId]);
            $target = $q->fetch();
            if (!$target || $target['role'] === 'super_admin') {
                throw new RuntimeException('Select an active non-Super Admin user.');
            }
            if ($enabled) {
                $pdo->prepare("
                    INSERT INTO rms_access_managers(user_id,is_active,granted_by)
                    VALUES(?,1,?)
                    ON DUPLICATE KEY UPDATE is_active=1, granted_by=VALUES(granted_by)
                ")->execute([$targetId, (int)$actor['id']]);
            } else {
                $pdo->prepare('UPDATE rms_access_managers SET is_active=0 WHERE user_id=?')->execute([$targetId]);
            }
            $_SESSION['access_management_flash'] = ['type'=>'success','message'=>$enabled ? 'Access Management delegated.' : 'Access Management delegation removed.'];
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $e) {
        $_SESSION['access_management_flash'] = ['type'=>'danger','message'=>$e->getMessage()];
    }
    redirect('access_management.php');
}

$users = $pdo->query("
    SELECT u.id,u.name,u.email,u.role,u.can_final_approve,u.is_active,
           CASE WHEN am.is_active=1 THEN 1 ELSE 0 END AS can_manage_access
    FROM users u
    LEFT JOIN rms_access_managers am ON am.user_id=u.id
    ORDER BY (u.role='super_admin') DESC, u.name
")->fetchAll();

layout_header('Access Management');
?>
<div class="container-fluid px-0">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h2 class="h4 mb-1">Central Access Management</h2>
            <p class="text-muted mb-0">Manage user roles and delegate access administration from the portal.</p>
        </div>
        <span class="badge text-bg-primary">Central Controller</span>
    </div>

    <?php if ($flash): ?>
        <div class="alert alert-<?= e($flash['type'] ?? 'info') ?>"><?= e($flash['message'] ?? '') ?></div>
    <?php endif; ?>

    <div class="alert alert-info">
        <strong>How this works:</strong> Manager + Approver is represented by Role = Manager and
        Final Approval = Enabled. Super Admin always retains full access. Only Super Admin can
        appoint or remove delegated Access Managers.
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3"><strong>User Access</strong></div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>User</th><th>Current role</th><th>Base role</th><th>Final approval</th>
                        <?php if ($isSuperAdmin): ?><th>Access Management control</th><?php endif; ?>
                        <th>Status</th><th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td><strong><?= e($u['name']) ?></strong><br><small class="text-muted"><?= e($u['email']) ?></small></td>
                        <td>
                            <?= e(ucwords(str_replace('_',' ',$u['role']))) ?>
                            <?php if (!empty($u['can_final_approve'])): ?><span class="badge text-bg-success">+ Approver</span><?php endif; ?>
                            <?php if (!empty($u['can_manage_access'])): ?><span class="badge text-bg-primary">Access Manager</span><?php endif; ?>
                        </td>
                        <td colspan="2">
                            <?php if ($u['role'] === 'super_admin'): ?>
                                <span class="text-muted">Protected Super Admin account</span>
                            <?php else: ?>
                                <form method="post" class="d-flex flex-wrap align-items-center gap-2">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="save_user_access">
                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                    <select class="form-select form-select-sm" name="role" style="max-width:190px" <?= (!$isSuperAdmin && (int)$u['id']===(int)$actor['id'])?'disabled':'' ?>>
                                        <?php foreach ($editableRoles as $role): ?>
                                            <option value="<?= e($role) ?>" <?= $u['role']===$role?'selected':'' ?>><?= e(ucwords(str_replace('_',' ',$role))) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <label class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" name="can_final_approve" value="1" <?= !empty($u['can_final_approve'])?'checked':'' ?> <?= (!$isSuperAdmin && (int)$u['id']===(int)$actor['id'])?'disabled':'' ?>>
                                        <span class="form-check-label small">Approver access</span>
                                    </label>
                                    <?php if ($isSuperAdmin): ?>
                                        <label class="form-check mb-0">
                                            <input class="form-check-input" type="checkbox" disabled <?= !empty($u['can_manage_access'])?'checked':'' ?>>
                                            <span class="form-check-label small">Can manage access</span>
                                        </label>
                                    <?php endif; ?>
                                    <button class="btn btn-sm btn-primary" type="submit" <?= (!$isSuperAdmin && (int)$u['id']===(int)$actor['id'])?'disabled':'' ?>>Save</button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <?php if ($isSuperAdmin): ?>
                            <td>
                                <?php if ($u['role'] !== 'super_admin'): ?>
                                    <form method="post" class="d-flex align-items-center gap-2">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delegate_access_manager">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <input type="hidden" name="enabled" value="<?= empty($u['can_manage_access'])?'1':'0' ?>">
                                        <button class="btn btn-sm <?= empty($u['can_manage_access'])?'btn-outline-primary':'btn-outline-danger' ?>" type="submit">
                                            <?= empty($u['can_manage_access'])?'Grant control':'Remove control' ?>
                                        </button>
                                    </form>
                                <?php else: ?>Always enabled<?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td><?= (int)$u['is_active'] ? '<span class="badge text-bg-success">Active</span>' : '<span class="badge text-bg-secondary">Inactive</span>' ?></td>
                        <td><span class="small text-muted">Saved per user</span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <p class="small text-muted mt-3 mb-0">Delegated Access Managers can update ordinary user roles and Approver access. They cannot grant Access Management to others, change Super Admin accounts, or change their own role.</p>
</div>
<?php layout_footer(); ?>
