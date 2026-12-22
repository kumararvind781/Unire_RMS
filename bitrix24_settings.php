<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
roles(['super_admin']);
$pdo->exec("CREATE TABLE IF NOT EXISTS bitrix24_settings (setting_key VARCHAR(100) PRIMARY KEY, setting_value TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS bitrix24_user_map (rms_user_id INT NOT NULL PRIMARY KEY, bitrix_user_id INT NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS bitrix24_notification_logs (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,event_key VARCHAR(100) NOT NULL,recipients TEXT NULL,message TEXT NOT NULL,status VARCHAR(30) NOT NULL,error_message TEXT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$events=['new_movement'=>'New movement request','final_decision'=>'Final approval / rejection'];
$msg=''; $kind='success';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verify_csrf();
    try {
        $action=(string)($_POST['action']??'save');
        if ($action==='save') {
            $hook=trim((string)($_POST['webhook_url']??''));
            if ($hook==='') $hook=app_bitrix_setting($pdo,'webhook_url');
            if ($hook!=='' && !preg_match('~^https://[^/]+/rest/\d+/[^/]+/~i',$hook)) throw new RuntimeException('Enter the complete HTTPS Bitrix inbound webhook URL.');
            $values=['enabled'=>isset($_POST['enabled'])?'1':'0','webhook_url'=>$hook,'extra_user_ids'=>trim((string)($_POST['extra_user_ids']??'')),'group_chat_id'=>(string)max(0,(int)($_POST['group_chat_id']??0)),'test_user_id'=>(string)max(0,(int)($_POST['test_user_id']??0))];
            foreach($events as $key=>$label) $values['event_'.$key]=isset($_POST['event_'.$key])?'1':'0';
            $q=$pdo->prepare('INSERT INTO bitrix24_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
            foreach($values as $k=>$v) $q->execute([$k,$v]);
            $pdo->exec('UPDATE bitrix24_user_map SET is_active=0');
            $map=$pdo->prepare('INSERT INTO bitrix24_user_map(rms_user_id,bitrix_user_id,is_active) VALUES(?,?,1) ON DUPLICATE KEY UPDATE bitrix_user_id=VALUES(bitrix_user_id),is_active=1');
            foreach((array)($_POST['mapping']??[]) as $rms=>$bitrix) if((int)$rms>0 && (int)$bitrix>0) $map->execute([(int)$rms,(int)$bitrix]);
            $msg='Bitrix24 settings saved.';
        } elseif ($action==='test') {
            $testId=(int)app_bitrix_setting($pdo,'test_user_id');
            if($testId<1) throw new RuntimeException('Enter the RMS user ID of a mapped test recipient and save settings first.');
            $mapCheck=$pdo->prepare("SELECT u.name, m.bitrix_user_id FROM users u LEFT JOIN bitrix24_user_map m ON m.rms_user_id=u.id AND m.is_active=1 WHERE u.id=? AND u.is_active=1 LIMIT 1");
            $mapCheck->execute([$testId]);
            $testUser=$mapCheck->fetch(PDO::FETCH_ASSOC);
            if(!$testUser) throw new RuntimeException('Selected Test RMS User ID '.$testId.' does not match an active RMS account. Select the correct account from the Test RMS User dropdown and save.');
            if((int)($testUser['bitrix_user_id']??0)<1) throw new RuntimeException('RMS user "'.(string)$testUser['name'].'" (RMS ID '.$testId.') has no active Bitrix mapping. Enter Bitrix ID 1 in this exact user row, save, then test again.');
            app_bitrix_notify($pdo,'test','UNIRE RMS Bitrix24 connection test','Your Bitrix24 webhook is responding to an IM message.',[$testId]);
            $msg='Test request submitted. Check Bitrix24 and Delivery Logs below.';
        }
    } catch(Throwable $e) {$msg=$e->getMessage();$kind='danger';}
}
$settings=[]; foreach($pdo->query('SELECT setting_key,setting_value FROM bitrix24_settings')->fetchAll() as $r)$settings[$r['setting_key']]=$r['setting_value'];
$users=$pdo->query("SELECT id,name,role FROM users WHERE is_active=1 ORDER BY name")->fetchAll();
$maps=[]; foreach($pdo->query('SELECT rms_user_id,bitrix_user_id FROM bitrix24_user_map WHERE is_active=1')->fetchAll() as $r)$maps[(int)$r['rms_user_id']]=$r['bitrix_user_id'];
$logs=$pdo->query('SELECT * FROM bitrix24_notification_logs ORDER BY id DESC LIMIT 30')->fetchAll();
$webhookConfigured = trim((string)($settings['webhook_url'] ?? '')) !== '';
layout_header('Bitrix24 Integration Settings');
?>
<div class="content-card">
<?php if($msg!==''): ?><div class="alert alert-<?=e($kind)?>"><?=e($msg)?></div><?php endif; ?>
<div class="alert alert-info">Create one Inbound Webhook in Bitrix24 with <b>Chat and Notifications (im)</b> permission. Keep the webhook URL private; do not share screenshots containing its secret.</div>
<form method="post"><?=csrf_field()?> <input type="hidden" name="action" value="save">
<div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" name="enabled" id="enabled" value="1" <?=($settings['enabled']??'0')==='1'?'checked':''?>><label class="form-check-label" for="enabled"><b>Enable Bitrix24 notifications</b></label></div>
<div class="mb-3"><label class="form-label">Inbound Webhook URL</label>
<?php if($webhookConfigured): ?>
<div class="alert alert-success py-2 mb-2"><b>Webhook saved in RMS.</b> The secret is hidden for security. Leave the field blank to keep the saved URL.</div>
<?php else: ?>
<div class="alert alert-warning py-2 mb-2"><b>Webhook not configured.</b> Paste the complete Bitrix24 inbound webhook URL below and save.</div>
<?php endif; ?>
<input class="form-control" type="password" name="webhook_url" autocomplete="new-password" placeholder="<?= $webhookConfigured ? 'Saved securely — leave blank to keep current webhook' : 'Paste complete https://.../rest/USER_ID/SECRET/ URL' ?>" value=""><small class="text-muted">For security, the saved URL is never displayed. Enter a new URL only when replacing the webhook.</small></div>
<div class="row g-3"><div class="col-md-4"><label class="form-label">Additional Bitrix User IDs</label><input class="form-control" name="extra_user_ids" value="<?=e($settings['extra_user_ids']??'')?>" placeholder="15, 28"><small class="text-muted">Comma-separated optional recipients.</small></div><div class="col-md-4"><label class="form-label">Group Chat ID</label><input class="form-control" type="number" min="0" name="group_chat_id" value="<?=e($settings['group_chat_id']??'')?>"></div><div class="col-md-4"><label class="form-label">Test RMS User</label><select class="form-select" name="test_user_id" required><option value="">Select your RMS account</option><?php foreach($users as $u): $uid=(int)$u['id']; $mapped=(int)($maps[$uid]??0); ?><option value="<?=$uid?>" <?=((int)($settings['test_user_id']??0)===$uid)?'selected':''?>><?=e($u['name'])?> (RMS ID: <?=$uid?>) — Bitrix ID: <?=$mapped>0?$mapped:'Not mapped'?></option><?php endforeach; ?></select><small class="text-muted">Select the RMS account whose Bitrix mapping you entered below.</small></div></div>
<hr><h5>Manager / User Mapping</h5><p class="text-muted">Enter the numeric Bitrix24 User ID for each RMS account. Leave blank if that person should not receive individual messages.</p>
<div class="table-responsive"><table class="table table-bordered align-middle"><thead><tr><th>RMS User</th><th>RMS User ID</th><th>Role</th><th>Bitrix24 User ID</th></tr></thead><tbody><?php foreach($users as $u): ?><tr><td><?=e($u['name'])?></td><td><b><?= (int)$u['id'] ?></b></td><td><?=e(str_replace('_',' ',$u['role']))?></td><td><input class="form-control" type="number" min="0" name="mapping[<?= (int)$u['id']?>]" value="<?=e((string)($maps[(int)$u['id']]??''))?>" placeholder="Bitrix User ID"></td></tr><?php endforeach; ?></tbody></table></div>
<hr><h5>Notification Events</h5><?php foreach($events as $key=>$label): ?><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="event_<?=e($key)?>" id="event_<?=e($key)?>" <?=($settings['event_'.$key]??'1')==='1'?'checked':''?>><label class="form-check-label" for="event_<?=e($key)?>"><?=e($label)?></label></div><?php endforeach; ?>
<button class="btn btn-primary mt-3">Save Bitrix24 Settings</button>
</form>
<form method="post" class="mt-2"><?=csrf_field()?> <input type="hidden" name="action" value="test"><button class="btn btn-outline-primary">Send Test Message</button></form>
<hr><h5>Recent Bitrix24 Delivery Logs</h5><div class="table-responsive"><table class="table table-sm table-bordered"><thead><tr><th>Date</th><th>Event</th><th>Recipients</th><th>Status</th><th>Error</th></tr></thead><tbody><?php foreach($logs as $l): ?><tr><td><?=e($l['created_at'])?></td><td><?=e($l['event_key'])?></td><td><?=e($l['recipients']??'—')?></td><td><?=e($l['status'])?></td><td><?=e($l['error_message']??'—')?></td></tr><?php endforeach; ?><?php if(!$logs): ?><tr><td colspan="5" class="text-muted">No Bitrix24 logs yet.</td></tr><?php endif; ?></tbody></table></div>
</div>
<?php layout_footer(); ?>
