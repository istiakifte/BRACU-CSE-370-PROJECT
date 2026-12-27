<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require __DIR__ . '/config/db.php';

$userId = $_SESSION['user_id'];
$role = $_SESSION['role'];

$stmt = $pdo->prepare("
    SELECT TICKET.status, COUNT(TICKET.ticket_id) AS total_tickets
    FROM TICKET
    WHERE (:role = 'SIC_STAFF' OR TICKET.student_id = :uid)
    GROUP BY TICKET.status
");
$stmt->execute([':role' => $role, ':uid' => $userId]);

$ticketCounts = ['total_tickets' => 0, 'pending_tickets' => 0, 'processing_tickets' => 0, 'solved_tickets' => 0];
foreach ($stmt->fetchAll() as $row) {
    $ticketCounts[strtolower($row['status']) . '_tickets'] = $row['total_tickets'];
    $ticketCounts['total_tickets'] += $row['total_tickets'];
}

$stmt = $pdo->prepare("
    SELECT TICKET.ticket_id, TICKET.subject, TICKET.status, TICKET.created_at, DEPARTMENT.dept_name
    FROM TICKET
    JOIN DEPARTMENT ON DEPARTMENT.dept_id = TICKET.dept_id
    WHERE (:role = 'SIC_STAFF' OR TICKET.student_id = :uid)
    ORDER BY TICKET.created_at DESC
    LIMIT 5
");
$stmt->execute([':role' => $role, ':uid' => $userId]);
$recentTickets = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT NOTICE.notice_id, NOTICE.title, NOTICE.content, NOTICE.posted_at, `USER`.name AS staff_name
    FROM NOTICE
    JOIN `USER` ON `USER`.user_id = NOTICE.staff_id
    ORDER BY NOTICE.posted_at DESC
    LIMIT 5
");
$stmt->execute();
$notices = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT NOTIFICATION.notif_id, NOTIFICATION.message, NOTIFICATION.created_at, NOTIFICATION.is_read
    FROM NOTIFICATION
    WHERE NOTIFICATION.user_id = :uid
    ORDER BY NOTIFICATION.created_at DESC
    LIMIT 5
");
$stmt->execute([':uid' => $userId]);
$notifications = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT SERVICE_REQUEST.request_id, SERVICE_REQUEST.request_type, SERVICE_REQUEST.status, SERVICE_REQUEST.requested_at
    FROM SERVICE_REQUEST
    WHERE (:role = 'SIC_STAFF' OR SERVICE_REQUEST.student_id = :uid)
        AND SERVICE_REQUEST.status IN ('Pending', 'Processing', 'Ready')
    ORDER BY SERVICE_REQUEST.requested_at DESC
");
$stmt->execute([':role' => $role, ':uid' => $userId]);
$documentRequests = $stmt->fetchAll();

$pageTitle = 'Dashboard';
$extraCss = 'assets/css/dashboard.css';
require __DIR__ . '/includes/header.php';
?>

<h1 class="page-heading">Dashboard</h1>

<div class="stats-grid">
    <div class="card stat-card">
        <span class="stat-label">Total Tickets</span>
        <span class="stat-value"><?= (int) $ticketCounts['total_tickets'] ?></span>
    </div>
    <div class="card stat-card stat-pending">
        <span class="stat-label">Pending Tickets</span>
        <span class="stat-value"><?= (int) $ticketCounts['pending_tickets'] ?></span>
    </div>
    <div class="card stat-card stat-processing">
        <span class="stat-label">Processing Tickets</span>
        <span class="stat-value"><?= (int) $ticketCounts['processing_tickets'] ?></span>
    </div>
    <div class="card stat-card stat-solved">
        <span class="stat-label">Solved Tickets</span>
        <span class="stat-value"><?= (int) $ticketCounts['solved_tickets'] ?></span>
    </div>
</div>

<section class="card dashboard-section">
    <h2 class="section-title">Recent Tickets</h2>
<?php if (empty($recentTickets)): ?>
    <p class="empty-message">No recent tickets found.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Ticket ID</th>
                    <th>Subject</th>
                    <th>Department</th>
                    <th>Status</th>
                    <th>Created At</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($recentTickets as $ticket): ?>
                <tr>
                    <td><?= htmlspecialchars((string) $ticket['ticket_id'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars((string) $ticket['subject'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars((string) $ticket['dept_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td>
                        <span class="badge badge-<?= htmlspecialchars(strtolower((string) $ticket['status']), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars((string) $ticket['status'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </td>
                    <td><?= htmlspecialchars((string) $ticket['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>

<div class="dashboard-columns">
    <section class="card dashboard-section">
        <h2 class="section-title">Notices</h2>
<?php if (empty($notices)): ?>
        <p class="empty-message">No notices available.</p>
<?php else: ?>
        <ul class="dashboard-list">
<?php foreach ($notices as $notice): ?>
            <li class="list-item">
                <div class="list-item-header">
                    <strong><?= htmlspecialchars((string) $notice['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                    <span class="list-meta"><?= htmlspecialchars((string) $notice['posted_at'], ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <p class="list-body"><?= nl2br(htmlspecialchars((string) $notice['content'], ENT_QUOTES, 'UTF-8')) ?></p>
                <span class="list-meta">Posted by <?= htmlspecialchars((string) $notice['staff_name'], ENT_QUOTES, 'UTF-8') ?></span>
            </li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
    </section>

    <section class="card dashboard-section">
        <h2 class="section-title">Notifications</h2>
<?php if (empty($notifications)): ?>
        <p class="empty-message">No notifications yet.</p>
<?php else: ?>
        <ul class="dashboard-list">
<?php foreach ($notifications as $notification): ?>
            <li class="list-item<?= (int) $notification['is_read'] === 0 ? ' unread' : '' ?>">
                <div class="list-item-header">
                    <span class="notification-message"><?= htmlspecialchars((string) $notification['message'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="list-meta"><?= htmlspecialchars((string) $notification['created_at'], ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <span class="badge <?= (int) $notification['is_read'] === 0 ? 'badge-pending' : 'badge-solved' ?>">
                    <?= (int) $notification['is_read'] === 0 ? 'Unread' : 'Read' ?>
                </span>
            </li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
    </section>
</div>

<section class="card dashboard-section">
    <h2 class="section-title">Open Document Requests</h2>
<?php if (empty($documentRequests)): ?>
    <p class="empty-message">No open document requests.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Request ID</th>
                    <th>Request Type</th>
                    <th>Status</th>
                    <th>Requested At</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($documentRequests as $request): ?>
                <tr>
                    <td><?= htmlspecialchars((string) $request['request_id'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars((string) $request['request_type'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td>
                        <span class="badge badge-<?= htmlspecialchars(strtolower((string) $request['status']), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars((string) $request['status'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </td>
                    <td><?= htmlspecialchars((string) $request['requested_at'], ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>

<?php
require __DIR__ . '/includes/footer.php';
?>
