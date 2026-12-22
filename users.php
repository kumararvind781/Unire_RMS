<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin', 'admin']);

$user = current_user();
$currentRole = $user['role'] ?? '';
$isSuperAdmin = $currentRole === 'super_admin';
$msg = '';
$msgType = 'info';

function users_redirect_with_message(string $message, string $type = 'success'): never
{
    $_SESSION['users_flash'] = ['message' => $message, 'type' => $type];
    redirect('users.php');
}

if (!empty($_SESSION['users_flash'])) {
    $msg = (string)($_SESSION['users_flash']['message'] ?? '');
    $msgType = (string)($_SESSION['users_flash']['type'] ?? 'info');
    unset($_SESSION['users_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action = (string)($_POST['action'] ?? 'create');

    try {
        if ($action === 'create') {
            $name = trim((string)($_POST['name'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $role = (string)($_POST['role'] ?? '');
            $pass = (string)($_POST['password'] ?? '');
            $managerId = (int)($_POST['manager_id'] ?? 0);
            $canFinalApprove = !empty($_POST['can_final_approve']) ? 1 : 0;
            $allowedRoles = ['admin', 'hr', 'approver', 'manager', 'training_manager', 'viewer'];

            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter a valid name and email address.');
            }
            if (!in_array($role, $allowedRoles, true)) {
                throw new RuntimeException('Invalid user role selected.');
            }
            if (strlen($pass) < 12) {
                throw new RuntimeException('Password must be at least 12 characters.');
            }
            if ($role === 'approver') $managerId = 0;
            if ($role === 'manager' && $managerId < 1 && !$canFinalApprove) throw new RuntimeException('Select the Manager/Approver this Manager reports to.');
            if ($managerId > 0) {
                $parentSql = $role === 'manager'
                    ? "SELECT id FROM users WHERE id=? AND is_active=1 AND (role='approver' OR can_final_approve=1)"
                    : "SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1";
                $check = $pdo->prepare($parentSql);
                $check->execute([$managerId]);
                if (!$check->fetchColumn()) {
                    throw new RuntimeException($role === 'manager' ? 'A Manager must report to an active Approver or Manager + Approver.' : 'Selected reporting Manager is invalid.');
                }
            }

            $pdo->prepare("
                INSERT INTO users (name,email,password_hash,role,manager_id,can_final_approve)
                VALUES (?,?,?,?,?,?)
            ")->execute([
                $name,
                $email,
                password_hash($pass, PASSWORD_DEFAULT),
                $role,
                $managerId ?: null,
                $canFinalApprove
            ]);

            users_redirect_with_message('User created successfully.');

        } elseif ($action === 'update') {
            if (!$isSuperAdmin) {
                http_response_code(403);
                exit('Only Super Admin can edit users.');
            }

            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $role = (string)($_POST['role'] ?? '');
            $password = (string)($_POST['password'] ?? '');
            $managerId = (int)($_POST['manager_id'] ?? 0);
            $canFinalApprove = !empty($_POST['can_final_approve']) ? 1 : 0;
            $allowedRoles = ['super_admin', 'admin', 'hr', 'approver', 'manager', 'training_manager', 'viewer'];

            if ($id < 1 || $name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter valid user details.');
            }
            if (!in_array($role, $allowedRoles, true)) {
                throw new RuntimeException('Invalid user role selected.');
            }
            if ($managerId === $id) {
                throw new RuntimeException('A user cannot be their own reporting manager.');
            }
            if ($role === 'approver') $managerId = 0;
            if ($role === 'manager' && $managerId < 1 && !$canFinalApprove) throw new RuntimeException('Select the Manager/Approver this Manager reports to.');
            if ($managerId > 0) {
                $parentSql = $role === 'manager'
                    ? "SELECT id FROM users WHERE id=? AND is_active=1 AND (role='approver' OR can_final_approve=1)"
                    : "SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1";
                $check = $pdo->prepare($parentSql);
                $check->execute([$managerId]);
                if (!$check->fetchColumn()) {
                    throw new RuntimeException($role === 'manager' ? 'A Manager must report to an active Approver or Manager + Approver.' : 'Selected reporting Manager is invalid.');
                }
            }
            if ($password !== '' && strlen($password) < 12) {
                throw new RuntimeException('New password must be at least 12 characters.');
            }

            $check = $pdo->prepare("SELECT id,role,can_final_approve FROM users WHERE id=?");
            $check->execute([$id]);
            $existing = $check->fetch();
            if (!$existing) {
                throw new RuntimeException('User not found.');
            }

            // Do not allow changing the only active Super Admin into another role.
            if ($existing['role'] === 'super_admin' && $role !== 'super_admin') {
                $q = $pdo->query("SELECT COUNT(*) FROM users WHERE role='super_admin' AND is_active=1");
                if ((int)$q->fetchColumn() <= 1) {
                    throw new RuntimeException('You cannot remove the role from the only active Super Admin.');
                }
            }

            if ($password !== '') {
                $pdo->prepare("
                    UPDATE users
                    SET name=?, email=?, role=?, manager_id=?, can_final_approve=?, password_hash=?
                    WHERE id=?
                ")->execute([
                    $name, $email, $role, $managerId ?: null, $canFinalApprove,
                    password_hash($password, PASSWORD_DEFAULT), $id
                ]);
            } else {
                $pdo->prepare("
                    UPDATE users
                    SET name=?, email=?, role=?, manager_id=?, can_final_approve=?
                    WHERE id=?
                ")->execute([$name, $email, $role, $managerId ?: null, $canFinalApprove, $id]);
            }

            users_redirect_with_message('User details updated successfully.');

        } elseif ($action === 'toggle') {
            if (!$isSuperAdmin) {
                http_response_code(403);
                exit('Only Super Admin can activate or deactivate users.');
            }

            $id = (int)($_POST['id'] ?? 0);
            if ($id === (int)$user['id']) {
                throw new RuntimeException('You cannot deactivate your own account.');
            }

            $q = $pdo->prepare("SELECT id,role,is_active FROM users WHERE id=?");
            $q->execute([$id]);
            $target = $q->fetch();
            if (!$target) {
                throw new RuntimeException('User not found.');
            }

            $newActive = (int)$target['is_active'] ? 0 : 1;
            if ($newActive === 0 && $target['role'] === 'super_admin') {
                $q = $pdo->query("SELECT COUNT(*) FROM users WHERE role='super_admin' AND is_active=1");
                if ((int)$q->fetchColumn() <= 1) {
                    throw new RuntimeException('At least one active Super Admin account must remain.');
                }
            }

            $pdo->prepare("UPDATE users SET is_active=? WHERE id=?")->execute([$newActive, $id]);
            users_redirect_with_message($newActive ? 'User activated.' : 'User deactivated.');

        } elseif ($action === 'delete') {
            if (!$isSuperAdmin) {
                http_response_code(403);
                exit('Only Super Admin can delete users.');
            }

            $id = (int)($_POST['id'] ?? 0);
            if ($id === (int)$user['id']) {
                throw new RuntimeException('You cannot delete your own account.');
            }

            $q = $pdo->prepare("SELECT id,role,is_active FROM users WHERE id=?");
            $q->execute([$id]);
            $target = $q->fetch();
            if (!$target) {
                throw new RuntimeException('User not found.');
            }

            if ($target['role'] === 'super_admin' && (int)$target['is_active'] === 1) {
                $q = $pdo->query("SELECT COUNT(*) FROM users WHERE role='super_admin' AND is_active=1");
                if ((int)$q->fetchColumn() <= 1) {
                    throw new RuntimeException('You cannot delete the only active Super Admin account.');
                }
            }

            $pdo->prepare("DELETE FROM users WHERE id=?")->execute([$id]);
            users_redirect_with_message('User deleted successfully.');

        } else {
            throw new RuntimeException('Invalid action.');
        }

    } catch (PDOException $e) {
        // Avoid exposing database details; common causes are duplicate email or linked records.
        users_redirect_with_message(
            'Unable to complete the operation. Email may already exist, or this user may be linked to existing records.',
            'danger'
        );
    } catch (RuntimeException $e) {
        users_redirect_with_message($e->getMessage(), 'danger');
    }
}

$reportingUsers = $pdo->query("SELECT id,name,role,can_final_approve FROM users WHERE (role IN ('approver','manager')) AND is_active=1 ORDER BY name")->fetchAll();

$users = $pdo->query("
    SELECT u.id,u.name,u.email,u.role,u.manager_id,u.can_final_approve,u.is_active,u.created_at,
           m.name AS manager_name
    FROM users u
    LEFT JOIN users m ON m.id=u.manager_id
    ORDER BY u.created_at DESC,u.id DESC
")->fetchAll();

layout_header('User Management');
?>
<div class="content-card">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h5 class="mb-1">Create User</h5>
            <small class="text-muted">
                <?php if ($isSuperAdmin): ?>
                    Super Admin can create, edit, activate, deactivate and delete user accounts.
                <?php else: ?>
                    Admin can create user accounts. User editing and account controls are reserved for Super Admin.
                <?php endif; ?>
            </small>
        </div>
        <div class="mt-2">
            <a class="btn btn-sm btn-outline-primary" href="change_password.php">Change My Password</a>
        </div>
    </div>

    <?php if ($msg !== ''): ?>
        <div class="alert alert-<?= e($msgType) ?>"><?= e($msg) ?></div>
    <?php endif; ?>

    <form method="post" class="row g-2 mb-4">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">

        <div class="col-md-3">
            <label class="form-label">Full Name</label>
            <input class="form-control" name="name" placeholder="Full name" required>
        </div>
        <div class="col-md-3">
            <label class="form-label">Email</label>
            <input class="form-control" type="email" name="email" placeholder="Email" required>
        </div>
        <div class="col-md-2">
            <label class="form-label">Role</label>
            <select class="form-select" name="role" required>
                <?php foreach (['admin', 'hr', 'approver', 'manager', 'training_manager', 'viewer'] as $r): ?>
                    <option value="<?= e($r) ?>"><?= e(ucwords(str_replace('_', ' ', $r))) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label">Reports To</label>
            <select class="form-select js-reporting-parent" name="manager_id">
                <option value="">No reporting parent</option>
                <?php foreach ($reportingUsers as $m): ?>
                    <option value="<?= (int)$m['id'] ?>" data-parent-role="<?= e($m['role']) ?>" data-can-approve="<?= (int)$m['can_final_approve'] ?>"><?= e($m['name']) ?> (<?= !empty($m['can_final_approve']) ? 'Manager + Approver' : e(ucwords(str_replace('_',' ',$m['role']))) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label d-block">Approval Permission</label>
            <div class="form-check mt-2">
                <input class="form-check-input" type="checkbox" name="can_final_approve" value="1" id="createCanApprove">
                <label class="form-check-label" for="createCanApprove">Final Approver</label>
            </div>
        </div>
        <div class="col-md-2">
            <label class="form-label">Temporary Password</label>
            <input class="form-control" type="password" name="password"
                   placeholder="Min. 12 characters" minlength="12" required>
        </div>
        <div class="col-12">
            <button class="btn btn-primary">Create User</button>
        </div>
    </form>
</div>

<div class="content-card mt-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="mb-0">User Accounts</h5>
        <span class="badge bg-primary"><?= count($users) ?> Users</span>
    </div>

    <div class="table-responsive">
        <table class="table table-bordered table-hover align-middle">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Reports To</th>
                    <th>Status</th>
                    <?php if ($isSuperAdmin): ?><th style="min-width:360px">Actions</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td><?= e($u['name']) ?></td>
                    <td><?= e($u['email']) ?></td>
                    <td><?= e(ucwords(str_replace('_', ' ', $u['role']))) ?><?= !empty($u['can_final_approve']) ? ' + Approver' : '' ?></td>
                    <td><?= e($u['manager_name'] ?? '—') ?></td>
                    <td>
                        <?php if ((int)$u['is_active'] === 1): ?>
                            <span class="badge bg-success">Active</span>
                        <?php else: ?>
                            <span class="badge bg-secondary">Inactive</span>
                        <?php endif; ?>
                    </td>

                    <?php if ($isSuperAdmin): ?>
                    <td>
                        <div class="d-flex flex-wrap gap-1">
                            <button type="button" class="btn btn-sm btn-outline-primary"
                                data-bs-toggle="collapse" data-bs-target="#editUser<?= (int)$u['id'] ?>">
                                Edit
                            </button>

                            <form method="post" class="d-inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="action" value="toggle">
                                <button class="btn btn-sm <?= (int)$u['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>"
                                    <?= (int)$u['id'] === (int)$user['id'] ? 'disabled title="You cannot deactivate your own account"' : '' ?>>
                                    <?= (int)$u['is_active'] ? 'Deactivate' : 'Activate' ?>
                                </button>
                            </form>

                            <form method="post" class="d-inline"
                                  onsubmit="return confirm('Permanently delete this user account? This may be blocked if other records reference this user.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="action" value="delete">
                                <button class="btn btn-sm btn-outline-danger"
                                    <?= (int)$u['id'] === (int)$user['id'] ? 'disabled title="You cannot delete your own account"' : '' ?>>
                                    Delete
                                </button>
                            </form>
                        </div>

                        <div class="collapse mt-2" id="editUser<?= (int)$u['id'] ?>">
                            <form method="post" class="border rounded p-3 bg-light">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="update">
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">

                                <div class="row g-2">
                                    <div class="col-md-6">
                                        <label class="form-label">Name</label>
                                        <input class="form-control form-control-sm" name="name"
                                               value="<?= e($u['name']) ?>" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Email</label>
                                        <input class="form-control form-control-sm" type="email" name="email"
                                               value="<?= e($u['email']) ?>" required>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Role</label>
                                        <select class="form-select form-select-sm" name="role" required>
                                            <?php foreach (['super_admin', 'admin', 'hr', 'approver', 'manager', 'training_manager', 'viewer'] as $r): ?>
                                                <option value="<?= e($r) ?>" <?= $u['role'] === $r ? 'selected' : '' ?>>
                                                    <?= e(ucwords(str_replace('_', ' ', $r))) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Reports To</label>
                                        <select class="form-select form-select-sm js-reporting-parent" name="manager_id">
                                            <option value="">No reporting parent</option>
                                            <?php foreach ($reportingUsers as $m): ?>
                                                <option value="<?= (int)$m['id'] ?>" data-parent-role="<?= e($m['role']) ?>" data-can-approve="<?= (int)$m['can_final_approve'] ?>" <?= (int)$u['manager_id'] === (int)$m['id'] ? 'selected' : '' ?>>
                                                    <?= e($m['name']) ?> (<?= !empty($m['can_final_approve']) ? 'Manager + Approver' : e(ucwords(str_replace('_',' ',$m['role']))) ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label d-block">Approval Permission</label>
                                        <div class="form-check mt-2">
                                            <input class="form-check-input" type="checkbox" name="can_final_approve" value="1" id="approveUser<?= (int)$u['id'] ?>" <?= !empty($u['can_final_approve']) ? 'checked' : '' ?>>
                                            <label class="form-check-label" for="approveUser<?= (int)$u['id'] ?>">Can approve all Managers' final requests</label>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">New Password (optional)</label>
                                        <input class="form-control form-control-sm" type="password" name="password"
                                               minlength="12" placeholder="Leave blank to keep current">
                                    </div>
                                    <div class="col-12">
                                        <button class="btn btn-sm btn-primary">Save Changes</button>
                                        <button type="button" class="btn btn-sm btn-secondary"
                                            data-bs-toggle="collapse" data-bs-target="#editUser<?= (int)$u['id'] ?>">
                                            Cancel
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$users): ?>
                <tr><td colspan="<?= $isSuperAdmin ? 6 : 5 ?>" class="text-center text-muted">No users found.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<script>
function syncReportingOptions(form){
 const role=form.querySelector('select[name="role"]'); const parent=form.querySelector('.js-reporting-parent'); if(!role||!parent)return;
 const wanted=role.value==='manager'?'approver':(role.value==='approver'?'none':'manager');
 Array.from(parent.options).forEach(o=>{
   if(!o.value)return;
   const show=wanted==='approver'
     ? (o.dataset.parentRole==='approver' || o.dataset.canApprove==='1')
     : (wanted==='manager' && o.dataset.parentRole==='manager');
   o.hidden=!show;
   if(!show&&o.selected)parent.value='';
 });
 if(wanted==='none')parent.value='';
}
document.querySelectorAll('form').forEach(f=>{if(f.querySelector('.js-reporting-parent')){syncReportingOptions(f);f.querySelector('select[name="role"]')?.addEventListener('change',()=>syncReportingOptions(f));}});
</script>
<?php layout_footer(); ?>
