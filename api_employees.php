<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['manager', 'super_admin', 'admin', 'hr', 'approver']);
header('Content-Type: application/json; charset=utf-8');

$user = current_user();
$requestedManagerId = (int)($_GET['manager_id'] ?? 0);
if (($user['role'] ?? '') === 'manager') {
    $managerId = (int)$user['id'];
} else {
    $managerId = $requestedManagerId;
}

if ($managerId < 1) {
    http_response_code(422);
    echo json_encode(['error' => 'A valid Manager is required.']);
    exit;
}

$stmt = $pdo->prepare("
    SELECT id,emp_code,name
    FROM employees
    WHERE manager_id=?
      AND status NOT IN ('Left','Resigned','Absconding')
      AND COALESCE(exit_case,'Active')='Active'
    ORDER BY name
");
$stmt->execute([$managerId]);
echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
