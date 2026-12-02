<?php
require __DIR__.'/includes/bootstrap.php';
$count=(int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$msg='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 verify_csrf();
 if($count>0){$msg='Installation already completed. Delete install.php.';}
 else{
  $name=trim($_POST['name']??'');$email=trim($_POST['email']??'');$pass=$_POST['password']??'';
  if(!$name||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($pass)<12)$msg='Enter name, valid email and password (minimum 12 characters).';
  else{$s=$pdo->prepare("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,'super_admin')");$s->execute([$name,$email,password_hash($pass,PASSWORD_DEFAULT)]);$msg='Super Admin created. Delete install.php and sign in.';}
 }
}
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Install Unire RMS</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light"><div class="container py-5" style="max-width:560px"><div class="card p-4"><h3>Unire RMS – Initial Setup</h3><p class="text-muted">Create the first Super Admin account.</p><?php if($msg):?><div class="alert alert-info"><?=e($msg)?></div><?php endif;?><?php if($count===0):?><form method="post"><?=csrf_field()?><label class="form-label">Full name</label><input class="form-control mb-3" name="name" required><label class="form-label">Email</label><input class="form-control mb-3" type="email" name="email" required><label class="form-label">Password (minimum 12 characters)</label><input class="form-control mb-3" type="password" name="password" minlength="12" required><button class="btn btn-primary">Create Super Admin</button></form><?php else:?><p>Installer is locked because a user already exists. Delete this file.</p><?php endif;?></div></div></body></html>