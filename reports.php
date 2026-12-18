<?php
require __DIR__ . '/includes/bootstrap.php';
require_login();
$user=current_user();
$role=(string)$user['role'];
$managers=$pdo->query("SELECT id,name FROM users WHERE role IN ('manager','training_manager') AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$optionWhere = " WHERE process_name IS NOT NULL AND TRIM(process_name)<>''";
$optionParams = [];
if(in_array($role,['manager','training_manager'],true)){ $optionWhere .= ' AND manager_id=?'; $optionParams[]=(int)$user['id']; }
$processStmt=$pdo->prepare("SELECT DISTINCT process_name FROM employees".$optionWhere." ORDER BY process_name");
$processStmt->execute($optionParams); $processes=$processStmt->fetchAll(PDO::FETCH_COLUMN);
$tlWhere = " WHERE tl_name IS NOT NULL AND TRIM(tl_name)<>''";
if(in_array($role,['manager','training_manager'],true)){ $tlWhere .= ' AND manager_id=?'; }
$tlStmt=$pdo->prepare("SELECT DISTINCT tl_name FROM employees".$tlWhere." ORDER BY tl_name");
$tlStmt->execute($optionParams); $tls=$tlStmt->fetchAll(PDO::FETCH_COLUMN);
$where=[];$params=[];
if($role==='manager'||$role==='training_manager'){ $where[]='e.manager_id=?';$params[]=(int)$user['id']; }
$effectiveBillingSql = app_effective_billing_type_sql('e', 'u');
foreach(['manager_id'=>'e.manager_id','tl_name'=>'e.tl_name','process_name'=>'e.process_name','status'=>'e.status'] as $key=>$col){ if(isset($_GET[$key]) && $_GET[$key]!==''){ $where[]="$col=?";$params[]=$_GET[$key]; } }
if(isset($_GET['billing_type']) && $_GET['billing_type']!==''){ $where[]="$effectiveBillingSql=?";$params[]=$_GET['billing_type']; }
if(!empty($_GET['q'])){
    // Search across employee, manager, TL and process fields without changing database values.
    $where[]='(e.name LIKE ? OR e.emp_code LIKE ? OR e.process_code LIKE ? OR e.process_name LIKE ? OR e.tl_name LIKE ? OR u.name LIKE ?)';
    $v='%'.trim($_GET['q']).'%';
    array_push($params,$v,$v,$v,$v,$v,$v);
}

// Display-only role normalization. The stored employee_role/designation values are never updated.
// TL classification has priority so Handler/Team Lead records cannot be counted as Maker/Checker.
$normalizedRoleSql = "CASE
    WHEN LOWER(TRIM(COALESCE(e.employee_role,''))) IN ('tl','team lead','team leader','handler')
      OR LOWER(TRIM(COALESCE(e.designation,''))) IN ('tl','team lead','team leader','handler')
        THEN 'TL'
    WHEN LOWER(TRIM(COALESCE(e.employee_role,''))) IN ('checker','executive')
        THEN 'Checker / Executive'
    WHEN TRIM(COALESCE(e.employee_role,'')) = ''
      AND LOWER(TRIM(COALESCE(e.designation,''))) IN ('checker','executive')
        THEN 'Checker / Executive'
    WHEN LOWER(TRIM(COALESCE(e.employee_role,''))) = 'maker'
        THEN 'Maker'
    ELSE COALESCE(NULLIF(TRIM(e.employee_role),''), e.designation, '')
END";

$sql="SELECT e.emp_code,e.name,e.doj,u.name AS manager,e.tl_name,e.designation,e.department,{$normalizedRoleSql} AS employee_role,e.process_name,e.process_code,e.status,{$effectiveBillingSql} AS billing_type,e.seat_number,e.shift_time,e.working_days,e.week_offs,e.exit_case,e.last_movement_date FROM employees e LEFT JOIN users u ON u.id=e.manager_id";
if($where)$sql.=' WHERE '.implode(' AND ',$where);
$sql.=' ORDER BY u.name,e.tl_name,e.process_name,e.name';
$st=$pdo->prepare($sql);$st->execute($params);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
if(isset($_GET['export'])){ $name='unire_employee_report_'.date('Ymd_His').'.csv';header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="'.$name.'"');$out=fopen('php://output','w');fputcsv($out,array_keys($rows[0]??['No records']));foreach($rows as $r)fputcsv($out,$r);exit; }
layout_header('Reports');
?>
<div class="content-card">
<form class="row g-2 mb-3" method="get">
<div class="col-lg-2"><input class="form-control" name="q" placeholder="Employee / Manager / TL / Process / Code" value="<?=e($_GET['q']??'')?>"></div>
<?php if(!in_array($role,['manager','training_manager'],true)): ?><div class="col-lg-2"><select class="form-select" name="manager_id"><option value="">All Managers</option><?php foreach($managers as $m):?><option value="<?= (int)$m['id']?>" <?=($_GET['manager_id']??'')==(string)$m['id']?'selected':''?>><?=e($m['name'])?></option><?php endforeach;?></select></div><?php endif;?>
<div class="col-lg-2"><select class="form-select" name="tl_name"><option value="">All TLs</option><?php foreach($tls as $t):?><option value="<?=e($t)?>" <?=($_GET['tl_name']??'')===$t?'selected':''?>><?=e($t)?></option><?php endforeach;?></select></div>
<div class="col-lg-2"><select class="form-select" name="process_name"><option value="">All Processes</option><?php foreach($processes as $p):?><option value="<?=e($p)?>" <?=($_GET['process_name']??'')===$p?'selected':''?>><?=e($p)?></option><?php endforeach;?></select></div>
<div class="col-lg-2"><select class="form-select" name="status"><option value="">All Employee Statuses</option><?php foreach(['Working','Bench','Training','New Joining','Rejoin','Resigned','About to Leave','Absconding','Long Leave','Left'] as $v):?><option value="<?=e($v)?>" <?=($_GET['status']??'')===$v?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></div>
<div class="col-lg-2"><select class="form-select" name="billing_type"><option value="">All Billing Types</option><?php foreach(['Billable','Non-Billable','Management Resource'] as $v):?><option value="<?=e($v)?>" <?=($_GET['billing_type']??'')===$v?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></div>
<div class="col-12 d-flex gap-2"><button class="btn btn-primary">Generate</button><a class="btn btn-outline-secondary" href="reports.php">Reset</a><button class="btn btn-outline-success" name="export" value="csv">Export CSV</button><button type="button" class="btn btn-outline-secondary" onclick="window.print()">Print/PDF</button></div>
</form>
<p><b><?=count($rows)?></b> employees in report <span class="text-muted small ms-2">Role display: Handler / Team Lead = TL; Checker / Executive = Checker / Executive. Database values are unchanged.</span></p>
<div class="table-responsive"><table class="table table-sm table-hover table-sortable"><thead><tr><?php foreach(array_keys($rows[0]??['No records']) as $h):?><th><?=e($h)?></th><?php endforeach;?></tr></thead><tbody><?php foreach($rows as $r):?><tr><?php foreach($r as $v):?><td><?=e((string)$v)?></td><?php endforeach;?></tr><?php endforeach;?><?php if(!$rows):?><tr><td colspan="20" class="text-muted">No employees match these filters.</td></tr><?php endif;?></tbody></table></div>
</div>
<?php layout_footer(); ?>
