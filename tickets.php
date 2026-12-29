<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/csrf.php';

init_session();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require __DIR__ . '/config/db.php';

$userId = (int) $_SESSION['user_id'];
$role = (string) ($_SESSION['role'] ?? '');
$isStaff = ($role === 'SIC_STAFF');
$tickets = [];
$error = '';

try {
    if ($isStaff) {
        $stmt = $pdo->prepare('
            SELECT TICKET.ticket_id, TICKET.subject, TICKET.status, TICKET.created_at,
                   DEPARTMENT.dept_name, `USER`.name AS student_name
            FROM TICKET
            JOIN DEPARTMENT ON TICKET.dept_id = DEPARTMENT.dept_id
            JOIN `USER` ON TICKET.student_id = `USER`.user_id
            ORDER BY TICKET.created_at DESC
        ');
        $stmt->execute();
        $tickets = $stmt->fetchAll();
    } elseif ($role === 'STUDENT') {
        $stmt = $pdo->prepare('
            SELECT TICKET.ticket_id, TICKET.subject, TICKET.status, TICKET.created_at,
                   DEPARTMENT.dept_name
            FROM TICKET
            JOIN DEPARTMENT ON TICKET.dept_id = DEPARTMENT.dept_id
            WHERE TICKET.student_id = :uid
            ORDER BY TICKET.created_at DESC
        ');
        $stmt->execute([':uid' => $userId]);
        $tickets = $stmt->fetchAll();
    } else {
        http_response_code(403);
        $error = 'Only students and SIC staff can view tickets.';
    }
} catch (PDOException $e) {
    error_log('Ticket list fetch error: ' . $e->getMessage());
    http_response_code(500);
    $error = 'Unable to load tickets right now.';
}

$pageTitle = 'Tickets';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h1>Tickets</h1>

<?php if ($error !== ''): ?>
    <div class="alert-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
<?php elseif (empty($tickets)): ?>
    <p>No tickets found.</p>
<?php else: ?>
    <table class="table">
        <thead>
            <tr>
                <th>Ticket ID</th>
                <th>Subject</th>
                <th>Department</th>
                <th>Status</th>
                <th>Created At</th>
<?php if ($isStaff): ?>
                <th>Student Name</th>
<?php endif; ?>
            </tr>
        </thead>
        <tbody>
<?php foreach ($tickets as $ticket): ?>
            <?php $ticketIdStr = (string) (int) $ticket['ticket_id']; ?>
            <tr>
                <td><a href="ticket.php?id=<?= htmlspecialchars($ticketIdStr, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($ticketIdStr, ENT_QUOTES, 'UTF-8') ?></a></td>
                <td><?= htmlspecialchars((string) $ticket['subject'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars((string) $ticket['dept_name'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars((string) $ticket['status'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars((string) $ticket['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
<?php if ($isStaff): ?>
                <td><?= htmlspecialchars((string) $ticket['student_name'], ENT_QUOTES, 'UTF-8') ?></td>
<?php endif; ?>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
</div>

<?php
require __DIR__ . '/includes/footer.php';
?>
