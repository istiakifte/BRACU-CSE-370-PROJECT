<?php
require_once __DIR__ . '/auth_check.php';
init_session();

$pageTitle = $pageTitle ?? 'BRACU SIC Portal';
$extraCss = $extraCss ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <link rel="stylesheet" href="assets/css/style.css">
<?php if ($extraCss): ?>
    <link rel="stylesheet" href="<?= htmlspecialchars($extraCss) ?>">
<?php endif; ?>
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <a class="brand" href="index.php">BRACU SIC Portal</a>
            <nav class="nav">
                <a href="index.php">Dashboard</a>
                <a href="rooms.php">Empty Rooms</a>
<?php if (is_logged_in()): ?>
<?php if (!empty($_SESSION['is_admin'])): ?>
                <a href="index.php#admin-panel">Admin Panel</a>
<?php endif; ?>
<?php
    $navRoleLabel = !empty($_SESSION['is_admin'])
        ? 'Admin'
        : (($_SESSION['role'] ?? '') === 'SIC_STAFF' ? 'SIC Staff' : 'Student');
?>
                <span class="nav-user"><?= htmlspecialchars((string) ($_SESSION['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($navRoleLabel, ENT_QUOTES, 'UTF-8') ?>)</span>
                <a href="logout.php">Logout</a>
<?php else: ?>
                <a href="login.php">Login</a>
                <a href="register.php">Register</a>
<?php endif; ?>
            </nav>
        </div>
    </header>
    <main class="container">
