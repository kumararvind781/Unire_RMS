<?php
/**
 * UNIRE RMS — Central Role & Access Controller.
 * Role resolution, authorization, data-scope helpers and sidebar access live here.
 */
if (!function_exists('access_normalize_role')) {
    function access_normalize_role(string $role): string {
        $role = strtolower(trim(str_replace(['-', ' '], '_', $role)));
        return preg_replace('/_+/', '_', $role) ?? '';
    }
}
if (!function_exists('user_roles')) {
    function user_roles(): array {
        static $resolvedUserId = null;
        static $resolved = null;
        $user = current_user();
        if (!$user) { $resolvedUserId = null; $resolved = []; return []; }
        $userId = (int)($user['id'] ?? 0);
        if ($resolved !== null && $resolvedUserId === $userId) return $resolved;

        $roles = [];
        foreach (preg_split('/[,+|;]+/', strtolower((string)($user['role'] ?? ''))) ?: [] as $part) {
            $role = access_normalize_role($part);
            if ($role !== '' && preg_match('/^[a-z0-9_]+$/', $role)) $roles[] = $role;
        }

        // Current RMS represents Manager + Approver with can_final_approve=1.
        $canFinalApprove = !empty($user['can_final_approve']);
        if (!$canFinalApprove && $userId > 0) {
            global $pdo;
            if (isset($pdo) && $pdo instanceof PDO) {
                try {
                    $q = $pdo->prepare('SELECT can_final_approve FROM users WHERE id=? LIMIT 1');
                    $q->execute([$userId]);
                    $canFinalApprove = (int)$q->fetchColumn() === 1;
                } catch (Throwable $e) { $canFinalApprove = false; }
            }
        }
        if ($canFinalApprove) $roles[] = 'approver';

        $resolvedUserId = $userId;
        $resolved = array_values(array_unique($roles));
        return $resolved;
    }
}
if (!function_exists('user_has_role')) {
    function user_has_role(string $role): bool {
        return in_array(access_normalize_role($role), user_roles(), true);
    }
}
if (!function_exists('user_has_any_role')) {
    function user_has_any_role(array $roles): bool {
        $roles = array_map(static fn($r) => access_normalize_role((string)$r), $roles);
        return (bool)array_intersect(user_roles(), $roles);
    }
}
if (!function_exists('user_is_viewer')) {
    function user_is_viewer(): bool { return user_has_role('viewer'); }
}
if (!function_exists('user_is_super_admin')) {
    function user_is_super_admin(): bool { return user_has_role('super_admin'); }
}

if (!function_exists('user_can_manage_access')) {
    /**
     * Access Management is reserved for Super Admins and users explicitly
     * delegated by a Super Admin in rms_access_managers.
     */
    function user_can_manage_access(): bool {
        if (user_is_super_admin()) return true;
        $user = current_user();
        $id = (int)($user['id'] ?? 0);
        if ($id < 1) return false;
        global $pdo;
        if (!isset($pdo) || !$pdo instanceof PDO) return false;
        try {
            $q = $pdo->prepare('SELECT 1 FROM rms_access_managers WHERE user_id=? AND is_active=1 LIMIT 1');
            $q->execute([$id]);
            return (bool)$q->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('user_is_manager_only')) {
    function user_is_manager_only(): bool {
        return user_has_role('manager') && !user_has_any_role(['approver','admin','super_admin','hr']);
    }
}
if (!function_exists('user_is_training_manager_only')) {
    function user_is_training_manager_only(): bool {
        return user_has_role('training_manager') && !user_has_any_role(['approver','admin','super_admin','hr']);
    }
}
if (!function_exists('user_is_manager_scoped')) {
    function user_is_manager_scoped(): bool { return user_is_manager_only() || user_is_training_manager_only(); }
}
if (!function_exists('roles')) {
    function roles(array $allowed): void {
        require_login();
        if (user_is_super_admin()) return;
        $allowed = array_map(static fn($r) => access_normalize_role((string)$r), $allowed);
        // Viewer inherits Admin page visibility only; all POST mutations are blocked centrally.
        if (user_is_viewer() && in_array('admin', $allowed, true)) return;
        if (!array_intersect(user_roles(), $allowed)) {
            http_response_code(403);
            exit('Access denied.');
        }
    }
}
if (!function_exists('is_privileged')) {
    function is_privileged(): bool {
        return user_has_any_role(['super_admin','admin','hr','approver','viewer']);
    }
}
if (!function_exists('manager_scope_sql')) {
    function manager_scope_sql(): string {
        return user_is_manager_only() ? ' AND e.manager_id = ' . (int)(current_user()['id'] ?? 0) : '';
    }
}
if (!function_exists('access_sidebar_items')) {
    function access_sidebar_items(): array {
        $r = user_roles();
        if (in_array('super_admin', $r, true)) return range(1, 18);
        $items = [];
        if (in_array('admin', $r, true) || in_array('viewer', $r, true)) $items = array_merge($items, range(1, 13));
        if (in_array('hr', $r, true)) $items = array_merge($items, [1,2,4,6,7,8,9,10,11,12]);
        if (in_array('approver', $r, true)) $items = array_merge($items, [1,2,4,9,10]);
        if (in_array('manager', $r, true)) $items = array_merge($items, [1,2,3,4,9]);
        if (in_array('training_manager', $r, true)) $items = array_merge($items, [1,2,3,4,5,9]);
        if (user_can_manage_access()) $items[] = 19;
        return array_values(array_unique(array_map('intval', $items)));
    }
}
