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

$rawId = $_GET['id'] ?? '';
$ticketId = null;
if (is_string($rawId) && preg_match('/^[1-9][0-9]*$/', $rawId) === 1) {
    $ticketId = (int) $rawId;
}

$ticket = false;
$loadError = '';

if ($ticketId !== null) {
    try {
        $ticketStmt = $pdo->prepare('
            SELECT TICKET.ticket_id, TICKET.subject, TICKET.description, TICKET.status,
                   TICKET.created_at, TICKET.last_updated_at, TICKET.resolved_at,
                   TICKET.student_id, DEPARTMENT.dept_name, `USER`.name AS student_name
            FROM TICKET
            JOIN DEPARTMENT ON TICKET.dept_id = DEPARTMENT.dept_id
            JOIN `USER` ON TICKET.student_id = `USER`.user_id
            WHERE TICKET.ticket_id = :id
        ');
        $ticketStmt->execute([':id' => $ticketId]);
        $ticket = $ticketStmt->fetch();
    } catch (PDOException $e) {
        error_log('Ticket fetch error: ' . $e->getMessage());
        $loadError = 'Unable to load ticket right now.';
    }
}

$isOwnerStudent = ($ticket !== false && $role === 'STUDENT' && (int) $ticket['student_id'] === $userId);

if ($loadError !== '') {
    http_response_code(500);
    $pageTitle = 'Ticket';
    require __DIR__ . '/includes/header.php';
    ?>
    <div class="card">
        <div class="alert-error" role="alert"><?= htmlspecialchars($loadError, ENT_QUOTES, 'UTF-8') ?></div>
        <p><a href="tickets.php">Back to Tickets</a></p>
    </div>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

if ($ticketId === null || $ticket === false || (!$isStaff && !$isOwnerStudent)) {
    http_response_code(404);
    $pageTitle = 'Ticket Not Found';
    require __DIR__ . '/includes/header.php';
    ?>
    <div class="card">
        <div class="alert-error" role="alert">Ticket not found.</div>
        <p><a href="tickets.php">Back to Tickets</a></p>
    </div>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

$commentError = '';
$statusError = '';
$commentInput = '';
$allowedStatuses = ['Pending', 'Processing', 'Solved'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;
    $action = (string) ($_POST['action'] ?? '');

    if (!verify_csrf_token($submittedToken)) {
        http_response_code(403);
        if ($action === 'status') {
            $statusError = 'Invalid or expired form submission. Please try again.';
        } else {
            $commentError = 'Invalid or expired form submission. Please try again.';
        }
    } elseif ($action === 'status') {
        if (!$isStaff) {
            http_response_code(403);
            $statusError = 'Only SIC staff can update ticket status.';
        } else {
            $newStatus = trim((string) ($_POST['status'] ?? ''));
            if (!in_array($newStatus, $allowedStatuses, true)) {
                $statusError = 'Invalid status selected.';
            } else {
                try {
                    $updateStmt = $pdo->prepare('
                        UPDATE TICKET
                        SET status = :status, managed_by = :uid
                        WHERE ticket_id = :id
                    ');
                    $updateStmt->execute([
                        ':status' => $newStatus,
                        ':uid' => $userId,
                        ':id' => $ticketId,
                    ]);

                    rotate_csrf_token();
                    header('Location: ticket.php?id=' . $ticketId);
                    exit;
                } catch (PDOException $e) {
                    error_log('Ticket status update error: ' . $e->getMessage());
                    http_response_code(500);
                    $statusError = 'Unable to update ticket status right now.';
                }
            }
        }
    } else {
        $commentInput = trim((string) ($_POST['comment'] ?? ''));
        if ($commentInput === '') {
            $commentError = 'Please enter a comment.';
        } else {
            try {
                $pdo->beginTransaction();

                $maxStmt = $pdo->prepare('
                    SELECT MAX(log_id) AS max_log
                    FROM TICKET_LOG
                    WHERE ticket_id = :id
                ');
                $maxStmt->execute([':id' => $ticketId]);
                $maxRow = $maxStmt->fetch();
                $nextLogId = ($maxRow !== false && $maxRow['max_log'] !== null)
                    ? ((int) $maxRow['max_log']) + 1
                    : 1;

                $insertStmt = $pdo->prepare('
                    INSERT INTO TICKET_LOG (ticket_id, log_id, comment, commented_by)
                    VALUES (:id, :log_id, :comment, :uid)
                ');
                $insertStmt->execute([
                    ':id' => $ticketId,
                    ':log_id' => $nextLogId,
                    ':comment' => $commentInput,
                    ':uid' => $userId,
                ]);

                $pdo->commit();
                rotate_csrf_token();
                header('Location: ticket.php?id=' . $ticketId);
                exit;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Ticket comment insert error: ' . $e->getMessage());
                http_response_code(500);
                $commentError = 'Unable to post comment right now.';
            }
        }
    }
}

$logs = [];
$logsError = '';
try {
    $logsStmt = $pdo->prepare('
        SELECT TICKET_LOG.log_id, TICKET_LOG.timestamp, TICKET_LOG.comment,
               `USER`.name AS author_name
        FROM TICKET_LOG
        JOIN `USER` ON TICKET_LOG.commented_by = `USER`.user_id
        WHERE TICKET_LOG.ticket_id = :id
        ORDER BY TICKET_LOG.log_id ASC
    ');
    $logsStmt->execute([':id' => $ticketId]);
    $logs = $logsStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Ticket log fetch error: ' . $e->getMessage());
    $logsError = 'Unable to load comments right now.';
}

$csrfToken = csrf_token();
$ticketIdStr = (string) (int) $ticket['ticket_id'];
$pageTitle = 'Ticket #' . $ticketIdStr;
require __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h1>Ticket #<?= htmlspecialchars($ticketIdStr, ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) $ticket['subject'], ENT_QUOTES, 'UTF-8') ?></h1>
    <p><a href="tickets.php">Back to Tickets</a></p>

    <table class="table">
        <tbody>
            <tr>
                <th>Ticket ID</th>
                <td><?= htmlspecialchars($ticketIdStr, ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Subject</th>
                <td><?= htmlspecialchars((string) $ticket['subject'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Student</th>
                <td><?= htmlspecialchars((string) $ticket['student_name'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Department</th>
                <td><?= htmlspecialchars((string) $ticket['dept_name'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Status</th>
                <td><?= htmlspecialchars((string) $ticket['status'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Created At</th>
                <td><?= htmlspecialchars((string) $ticket['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Last Updated At</th>
                <td><?= htmlspecialchars((string) $ticket['last_updated_at'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Resolved At</th>
                <td><?= $ticket['resolved_at'] !== null ? htmlspecialchars((string) $ticket['resolved_at'], ENT_QUOTES, 'UTF-8') : 'Not resolved yet' ?></td>
            </tr>
            <tr>
                <th>Description</th>
                <td><?= nl2br(htmlspecialchars((string) $ticket['description'], ENT_QUOTES, 'UTF-8')) ?></td>
            </tr>
        </tbody>
    </table>
</div>

<?php if ($isStaff): ?>
<div class="card">
    <h2>Update Status</h2>
<?php if ($statusError !== ''): ?>
    <div class="alert-error" role="alert"><?= htmlspecialchars($statusError, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
    <form method="post" action="ticket.php?id=<?= htmlspecialchars($ticketIdStr, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="status">

        <div class="form-group">
            <label for="status">Status</label>
            <select id="status" name="status" class="form-input" required>
<?php foreach ($allowedStatuses as $statusOption): ?>
                <option value="<?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>"<?= (string) $ticket['status'] === $statusOption ? ' selected' : '' ?>>
                    <?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>
                </option>
<?php endforeach; ?>
            </select>
        </div>

        <button type="submit" class="btn btn-primary">Update Status</button>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <h2>Comments</h2>
<?php if ($logsError !== ''): ?>
    <div class="alert-error" role="alert"><?= htmlspecialchars($logsError, ENT_QUOTES, 'UTF-8') ?></div>
<?php elseif (empty($logs)): ?>
    <p>No comments yet.</p>
<?php else: ?>
    <table class="table">
        <thead>
            <tr>
                <th>#</th>
                <th>Author</th>
                <th>Comment</th>
                <th>Timestamp</th>
            </tr>
        </thead>
        <tbody>
<?php foreach ($logs as $log): ?>
            <tr>
                <td><?= htmlspecialchars((string) (int) $log['log_id'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars((string) $log['author_name'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= nl2br(htmlspecialchars((string) $log['comment'], ENT_QUOTES, 'UTF-8')) ?></td>
                <td><?= htmlspecialchars((string) $log['timestamp'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
</div>

<div class="card">
    <h2>Add Comment</h2>
<?php if ($commentError !== ''): ?>
    <div class="alert-error" role="alert"><?= htmlspecialchars($commentError, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
    <form method="post" action="ticket.php?id=<?= htmlspecialchars($ticketIdStr, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="comment">

        <div class="form-group">
            <label for="comment">Comment</label>
            <textarea
                id="comment"
                name="comment"
                class="form-input"
                rows="4"
                required
            ><?= htmlspecialchars($commentInput, ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>

        <button type="submit" class="btn btn-primary">Add Comment</button>
    </form>
</div>

<?php
require __DIR__ . '/includes/footer.php';
?>
