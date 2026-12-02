<?php
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin','admin','hr','approver']);
$actors=$pdo->query("SELECT id,name FROM users WHERE is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$managers=$pdo->query("SELECT id,name FROM users WHERE role IN ('manager','training_manager') AND is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$where=[];$params=[];
if(!empty($_GET['date_from'])){$where[]='DATE(a.created_at)>=?';$params[]=$_GET['date_from'];}
if(!empty($_GET['date_to'])){$where[]='DATE(a.created_at)<=?';$params[]=$_GET['date_to'];}
if(!empty($_GET['actor_id'])){$where[]='a.actor_id=?';$params[]=(int)$_GET['actor_id'];}
if(!empty($_GET['manager_id'])){$where[]='e.manager_id=?';$params[]=(int)$_GET['manager_id'];}
if(!empty($_GET['action'])){$where[]='a.action LIKE ?';$params[]='%'.trim($_GET['action']).'%';}
$sql="SELECT a.*,u.name actor,e.emp_code,e.name employee_name,m.name manager_name FROM employee_audit_logs a LEFT JOIN users u ON u.id=a.actor_id LEFT JOIN employees e ON e.id=a.employee_id LEFT JOIN users m ON m.id=e.manager_id";
if($where)$sql.=' WHERE '.implode(' AND ',$where);
$sql.=' ORDER BY a.created_at DESC LIMIT 2000';
$st=$pdo->prepare($sql);$st->execute($params);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
layout_header('Audit Logs');
?>
<div class="content-card">
<form method="get" class="row g-2 mb-3">
<div class="col-md-2"><label class="form-label">From</label><input type="date" class="form-control" name="date_from" value="<?=e($_GET['date_from']??'')?>"></div>
<div class="col-md-2"><label class="form-label">To</label><input type="date" class="form-control" name="date_to" value="<?=e($_GET['date_to']??'')?>"></div>
<div class="col-md-2"><label class="form-label">User / Actor</label><select class="form-select" name="actor_id"><option value="">All Users</option><?php foreach($actors as $a):?><option value="<?=$a['id']?>" <?=($_GET['actor_id']??'')==(string)$a['id']?'selected':''?>><?=e($a['name'])?></option><?php endforeach;?></select></div>
<div class="col-md-2"><label class="form-label">Manager</label><select class="form-select" name="manager_id"><option value="">All Managers</option><?php foreach($managers as $m):?><option value="<?=$m['id']?>" <?=($_GET['manager_id']??'')==(string)$m['id']?'selected':''?>><?=e($m['name'])?></option><?php endforeach;?></select></div>
<div class="col-md-2"><label class="form-label">Action</label><input class="form-control" name="action" placeholder="Action contains..." value="<?=e($_GET['action']??'')?>"></div>
<div class="col-md-2 d-flex align-items-end gap-2"><button class="btn btn-primary">Filter</button><a class="btn btn-outline-secondary" href="audit.php">Clear</a></div>
</form>
<div class="table-responsive"><table class="table table-sm table-hover table-sortable"><thead><tr><th>Date</th><th>Actor</th><th>Action</th><th>Employee</th><th>Manager</th><th>IP</th><th>Details</th></tr></thead><tbody>
<?php foreach($rows as $r):?><tr><td><?=e($r['created_at'])?></td><td><?=e($r['actor']??'—')?></td><td><?=e($r['action'])?></td><td><?=e(($r['emp_code']??'').' '.($r['employee_name']??''))?></td><td><?=e($r['manager_name']??'—')?></td><td><?=e($r['ip_address']??'')?></td><td><details><summary>View</summary><pre class="small text-wrap"><?=e(($r['old_data']??'').' -> '.($r['new_data']??''))?></pre></details></td></tr><?php endforeach;?>
<?php if(!$rows):?><tr><td colspan="7" class="text-center text-muted">No audit records found for selected filters.</td></tr><?php endif;?></tbody></table></div><small class="text-muted"><?=count($rows)?> log records (maximum 2,000)</small>
</div>
<?php layout_footer(); ?>
