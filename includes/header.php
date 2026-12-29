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
<?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'STUDENT'): ?>
                <a href="request_document.php">Document Requests</a>
<?php elseif (isset($_SESSION['role']) && $_SESSION['role'] === 'SIC_STAFF'): ?>
                <a href="manage_requests.php">Document Requests</a>
<?php endif; ?>
<?php if (!empty($_SESSION['is_admin'])): ?>
                <a href="admin_analytics.php">Admin Analytics</a>
<?php endif; ?>
                <a href="new_ticket.php">New Ticket</a>
                <a href="tickets.php">Tickets</a>
                <a href="canteen.php">Canteen</a>
                <a href="lost_found.php">Lost &amp; Found</a>
<?php if (isset($_SESSION['name'])): ?>
                <span class="nav-user"><?= htmlspecialchars($_SESSION['name']) ?></span>
                <a href="logout.php">Logout</a>
<?php else: ?>
                <a href="login.php">Login</a>
                <a href="register.php">Register</a>
<?php endif; ?>
            </nav>
        </div>
    </header>
    <main class="container">
