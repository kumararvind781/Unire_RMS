<?php
$layoutTitle = $layoutTitle ?? 'UNIRE RMS';
$layoutUser = $layoutUser ?? current_user();
$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($layoutTitle) ?> | UNIRE RMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/style.css" rel="stylesheet">
</head>
<body>
<nav class="navbar navbar-expand-lg bg-white border-bottom px-3 app-topbar">
    <a class="navbar-brand fw-bold" href="index.php">UNIRE <span class="text-primary">RMS</span></a>
    <div class="ms-auto d-flex align-items-center gap-2">
        <?php if ($layoutUser): ?>
            <span><?= e($layoutUser['name'] ?? '') ?></span>
            <span class="badge bg-light text-dark">
                <?= e(str_replace('_', ' ', $layoutUser['role'] ?? '')) ?>
            </span>
            <a class="btn btn-sm btn-outline-secondary" href="logout.php">Logout</a>
        <?php endif; ?>
    </div>
</nav>

<div class="container-fluid">
    <div class="row app-layout-row">
        <?php require __DIR__ . '/sidebar.php'; ?>
        <main class="col-lg-10 p-4 app-main">
            <h4 class="mb-4"><?= e($layoutTitle) ?></h4>
