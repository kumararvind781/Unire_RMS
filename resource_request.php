<?php
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

roles(['manager', 'training_manager', 'super_admin', 'admin', 'hr', 'approver']);

$user = current_user();
$role = (string)$user['role'];
$isManager = user_has_role('manager');
$isTrainingManager = user_has_role('training_manager');

$shiftPresets = [
    '09:30|18:30' => '09:30 AM - 06:30 PM',
    '10:00|19:00' => '10:00 AM - 07:00 PM',
    '10:30|19:30' => '10:30 AM - 07:30 PM',
    '11:00|20:00' => '11:00 AM - 08:00 PM',
];

if ($isTrainingManager) {
    // Training Manager can request resources only for their own Training team.
    $managers = [[
        'id' => (int)$user['id'],
        'name' => (string)$user['name'] . ' (Training Manager)'
    ]];
} else {
    $managers = $pdo->query("SELECT id, name FROM users WHERE role='manager' AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
}

// A manager's processes are derived from their TLs and TL-to-process mappings.
$managerProcesses = [];
$mappingSql = $pdo->query("
    SELECT scoped.manager_id, pm.id AS process_id, pm.process_name, pm.process_code
    FROM (
        SELECT DISTINCT tm.manager_id, tpm.process_id
        FROM tl_master tm
        INNER JOIN tl_process_mapping tpm ON tpm.tl_id = tm.id
        WHERE tm.is_active = 1 AND tm.manager_id IS NOT NULL
        UNION
        SELECT DISTINCT e.manager_id, pm2.id AS process_id
        FROM employees e
        INNER JOIN process_master pm2
          ON ((COALESCE(e.process_code,'')<>'' AND TRIM(e.process_code)=TRIM(pm2.process_code))
              OR (COALESCE(e.process_code,'')='' AND LOWER(TRIM(COALESCE(e.process_name,'')))=LOWER(TRIM(pm2.process_name))))
        WHERE e.manager_id IS NOT NULL
          AND e.status NOT IN ('Left','Resigned','Absconding')
          AND COALESCE(e.exit_case,'Active')='Active'
    ) scoped
    INNER JOIN process_master pm ON pm.id=scoped.process_id AND pm.is_active=1
    ORDER BY pm.process_name
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($mappingSql as $mp) {
    $mappedManagerId = (int)$mp['manager_id'];

    // Never expose operational processes to a Training Manager.
    if ($isTrainingManager) {
        if ($mappedManagerId !== (int)$user['id']) {
            continue;
        }
        if (strcasecmp(trim((string)$mp['process_name']), 'Training') !== 0) {
            continue;
        }
    }

    $managerProcesses[$mappedManagerId][] = [
        'id' => (int)$mp['process_id'],
        'name' => $mp['process_name'],
        'code' => $mp['process_code']
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $managerId = ($isManager || $isTrainingManager) ? (int)$user['id'] : (int)($_POST['manager_id'] ?? 0);
    $validManagerIds = array_map(static fn($m) => (int)$m['id'], $managers);
    if (!$managerId || !in_array($managerId, $validManagerIds, true)) {
        http_response_code(422);
        exit('Please select a valid manager.');
    }

    $processId = (int)($_POST['process_id'] ?? 0);
    $allowedProcesses = $managerProcesses[$managerId] ?? [];
    $selectedProcess = null;
    foreach ($allowedProcesses as $process) {
        if ($process['id'] === $processId) { $selectedProcess = $process; break; }
    }
    if (!$selectedProcess) {
        http_response_code(422);
        exit('Please select a process assigned under the selected manager.');
    }


    // New Employee Required only. Every request goes directly to HR.
    $quantity = (int)($_POST['quantity'] ?? 1);
    if ($quantity < 1) {
        http_response_code(422);
        exit('Number of resources must be at least 1.');
    }

    $reason = trim((string)($_POST['reason'] ?? ''));
    if ($reason === '') {
        http_response_code(422);
        exit('Business Reason is mandatory.');
    }

    $shiftChoice = trim((string)($_POST['shift_preset'] ?? ''));
    if ($shiftChoice === 'custom') {
        $customStart = trim((string)($_POST['custom_shift_start'] ?? ''));
        $customEnd = trim((string)($_POST['custom_shift_end'] ?? ''));
        if ($customStart === '' || $customEnd === '' || strtotime($customEnd) <= strtotime($customStart)) {
            http_response_code(422);
            exit('Please enter a valid custom shift. End time must be later than start time.');
        }
        $shiftTime = date('h:i A', strtotime($customStart)) . ' - ' . date('h:i A', strtotime($customEnd));
    } elseif (isset($shiftPresets[$shiftChoice])) {
        [$presetStart, $presetEnd] = explode('|', $shiftChoice);
        $shiftTime = date('h:i A', strtotime($presetStart)) . ' - ' . date('h:i A', strtotime($presetEnd));
    } else {
        $shiftTime = null;
    }

    $code = 'RR-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

    $sql = "INSERT INTO resource_requests (
        request_code, request_type, requested_by, current_manager_id,
        department, process_name, process_code, resource_role, designation,
        quantity, required_from, shift_time, working_days, week_offs,
        destination, system_expertise, reason, status
    ) VALUES (
        ?, 'new_hire', ?, ?, NULL, ?, ?, ?, NULL,
        ?, ?, ?, ?, ?, ?, NULL, ?, 'pending_hr'
    )";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        $code,
        (int)$user['id'],
        $managerId,
        $selectedProcess['name'],
        $selectedProcess['code'],
        trim((string)($_POST['resource_role'] ?? '')) ?: null,
        $quantity,
        ($_POST['required_from'] ?? '') ?: null,
        $shiftTime,
        trim((string)($_POST['working_days'] ?? '')) ?: null,
        trim((string)($_POST['week_offs'] ?? '')) ?: null,
        trim((string)($_POST['destination'] ?? '')) ?: null,
        $reason
    ]);

    $id = (int)$pdo->lastInsertId();

    audit(
        $pdo,
        (int)$user['id'],
        'resource_request_created',
        null,
        null,
        ['request_code' => $code, 'type' => 'new_hire']
    );

    app_mail(
        $pdo,
        $config,
        'new_hire_request',
        "New Employee Resource Request $code",
        "A new employee resource request has been submitted and is awaiting HR action.\n\n" .
        "Request Code: $code\n" .
        "Requested By: " . (string)$user['name'] . "\n" .
        "Manager: " . (string)($pdo->query("SELECT name FROM users WHERE id=" . $managerId)->fetchColumn() ?: '') . "\n" .
        "Process: " . $selectedProcess['name'] . "\n" .
        "Quantity: $quantity\nStatus: Pending HR",
        app_role_emails($pdo, ['hr'])
    );

    redirect('requests.php');
}

$selectedManagerForForm = ($isManager || $isTrainingManager)
    ? (int)$user['id']
    : (int)($_POST['manager_id'] ?? 0);
$managerProcessesJson = json_encode($managerProcesses, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

layout_header('New Team Member Request');
?>

<div class="content-card resource-request">
    <div class="mb-3">
        <h5 class="mb-1">New Employee Resource Request</h5>
        <small class="text-muted">Submit a new hiring requirement. All requests are sent directly to HR.</small>
    </div>

    <form method="post" class="row g-3" id="resourceRequestForm">
        <?= csrf_field() ?>
        <input type="hidden" name="request_type" value="new_hire">

        <div class="col-12">
            <hr>
            <h6 class="section-heading">Resource Requirement</h6>
        </div>

        <div class="col-md-4">
            <label class="form-label required">Resource Required</label>
            <select class="form-select" name="resource_role" required>
                <option value="">Select</option>
                <option value="Maker">Maker</option>
                <option value="Checker">Checker</option>
                <option value="New">New</option>
            </select>
        </div>

        <div class="col-md-4">
            <label class="form-label required">Manager</label>
            <select class="form-select" name="manager_id" id="requestManager" required <?= ($isManager || $isTrainingManager) ? 'disabled' : '' ?>>
                <option value="">Select Manager</option>
                <?php foreach ($managers as $m): ?>
                    <option value="<?= (int)$m['id'] ?>" <?= $selectedManagerForForm === (int)$m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($isManager || $isTrainingManager): ?><input type="hidden" name="manager_id" value="<?= (int)$user['id'] ?>"><?php endif; ?>
        </div>

        <div class="col-md-6">
            <label class="form-label required">Process Name (Under Selected Manager)</label>
            <select class="form-select" name="process_id" id="requestProcess" required><option value="">Select Process</option></select>
        </div>

        <div class="col-md-6">
            <label class="form-label">Process Code</label>
            <input class="form-control" name="process_code" id="requestProcessCode" readonly>
        </div>

        <div class="col-md-4">
            <label class="form-label required">Number of Resources</label>
            <input class="form-control" type="number" name="quantity" min="1" value="1" required>
        </div>

        <div class="col-md-4">
            <label class="form-label">Required From</label>
            <input class="form-control" type="date" name="required_from">
        </div>

        <div class="col-md-4">
            <label class="form-label">Shift Time</label>
            <select class="form-select" name="shift_preset" id="requestShiftPreset">
                <option value="">Select Shift</option>
                <?php foreach ($shiftPresets as $key => $label): ?>
                    <option value="<?= e($key) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
                <option value="custom">Custom Shift</option>
            </select>
        </div>
        <div class="col-md-4" id="requestCustomStartWrap" style="display:none;">
            <label class="form-label">Custom Shift Start</label>
            <input class="form-control" type="time" name="custom_shift_start" id="requestCustomStart">
        </div>
        <div class="col-md-4" id="requestCustomEndWrap" style="display:none;">
            <label class="form-label">Custom Shift End</label>
            <input class="form-control" type="time" name="custom_shift_end" id="requestCustomEnd">
        </div>

        <div class="col-md-4">
            <label class="form-label">Working Days</label>
            <select class="form-select" name="working_days">
                <option value="">Select Working Days</option>
                <option value="5 Days (Monday-Friday)">5 Days (Monday-Friday)</option>
                <option value="6 Days (Monday-Saturday)">6 Days (Monday-Saturday)</option>
            </select>
        </div>

        <div class="col-md-4">
            <label class="form-label">Week Offs</label>
            <select class="form-select" name="week_offs">
                <option value="">Select Week Offs</option>
                <option value="Saturday, Sunday">Saturday, Sunday</option>
                <option value="Sunday">Sunday</option>
                <option value="Rotational">Rotational</option>
            </select>
        </div>

        <div class="col-md-4">
            <label class="form-label">Destinations</label>
            <input class="form-control" name="destination" placeholder="Enter destinations">
        </div>

        <div class="col-md-12">
            <label class="form-label required">Business Reason</label>
            <textarea class="form-control" name="reason" rows="3"
                      placeholder="Explain the business requirement..." required></textarea>
        </div>

        <div class="col-12">
            <button type="submit" class="btn btn-primary px-4">Submit Request to HR</button>
        </div>
    </form>
</div>

<script>
const managerProcesses = <?= $managerProcessesJson ?: '{}' ?>;
const managerSelect = document.getElementById('requestManager');
const processSelect = document.getElementById('requestProcess');
const processCode = document.getElementById('requestProcessCode');
function loadManagerProcesses() {
    const managerId = managerSelect.value;
    processSelect.innerHTML = '<option value="">Select Process</option>';
    processCode.value = '';
    (managerProcesses[managerId] || []).forEach(p => {
        const option = document.createElement('option');
        option.value = p.id;
        option.textContent = p.name;
        option.dataset.code = p.code || '';
        processSelect.appendChild(option);
    });
}
managerSelect.addEventListener('change', loadManagerProcesses);
processSelect.addEventListener('change', function () {
    processCode.value = this.selectedOptions[0]?.dataset.code || '';
});
loadManagerProcesses();

const requestShiftPreset = document.getElementById('requestShiftPreset');
const requestCustomStartWrap = document.getElementById('requestCustomStartWrap');
const requestCustomEndWrap = document.getElementById('requestCustomEndWrap');
const requestCustomStart = document.getElementById('requestCustomStart');
const requestCustomEnd = document.getElementById('requestCustomEnd');
function toggleRequestCustomShift() {
    const custom = requestShiftPreset.value === 'custom';
    requestCustomStartWrap.style.display = custom ? '' : 'none';
    requestCustomEndWrap.style.display = custom ? '' : 'none';
    requestCustomStart.required = custom;
    requestCustomEnd.required = custom;
}
requestShiftPreset.addEventListener('change', toggleRequestCustomShift);
toggleRequestCustomShift();
</script>

<?php layout_footer(); ?>
