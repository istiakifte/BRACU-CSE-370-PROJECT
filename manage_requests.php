<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/csrf.php';

$session = require_login(['SIC_STAFF']);
$staffId = (int) $session['user_id'];
$isAdmin = !empty($session['is_admin']);

require __DIR__ . '/config/db.php';

date_default_timezone_set('Asia/Dhaka');

const ALLOWED_REQUEST_TYPES = ['Transcript', 'MOI', 'ID Card'];
const ALLOWED_STATUSES = ['Pending', 'Processing', 'Completed', 'Rejected'];

// Strict allowed status transitions: Pending -> Processing -> Completed | Rejected
const STATUS_TRANSITIONS = [
    'Pending' => ['Processing'],
    'Processing' => ['Completed', 'Rejected'],
    'Completed' => [],
    'Rejected' => [],
];

$flashSuccess = $_SESSION['manage_req_success'] ?? '';
$flashError = $_SESSION['manage_req_error'] ?? '';
unset($_SESSION['manage_req_success'], $_SESSION['manage_req_error']);

$error = $flashError;
$success = $flashSuccess;

$statusFilter = trim((string) ($_GET['status'] ?? ''));
$typeFilter = trim((string) ($_GET['type'] ?? ''));

$buildRedirectUrl = static function (string $status, string $type): string {
    $params = [];
    if ($status !== '' && in_array($status, ALLOWED_STATUSES, true)) {
        $params['status'] = $status;
    }
    if ($type !== '' && in_array($type, ALLOWED_REQUEST_TYPES, true)) {
        $params['type'] = $type;
    }
    return 'manage_requests.php' . ($params !== [] ? '?' . http_build_query($params) : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;
    $rawRequestId = trim((string) ($_POST['request_id'] ?? ''));
    $newStatus = trim((string) ($_POST['new_status'] ?? ''));
    $returnStatus = trim((string) ($_POST['filter_status'] ?? ''));
    $returnType = trim((string) ($_POST['filter_type'] ?? ''));

    if (!verify_csrf_token($submittedToken)) {
        http_response_code(403);
        $error = 'Invalid or expired form submission. Please try again.';
    } elseif ($isAdmin || $staffId <= 0) {
        http_response_code(403);
        $error = 'Admin accounts do not have a SIC staff ID and cannot update request statuses. Please sign in as a SIC staff member.';
    } elseif (!ctype_digit($rawRequestId) || (int) $rawRequestId <= 0) {
        $error = 'Invalid request ID provided.';
    } elseif (!in_array($newStatus, ALLOWED_STATUSES, true)) {
        $error = 'Invalid target status requested.';
    } else {
        $requestId = (int) $rawRequestId;

        try {
            // Confirm the logged-in user exists in SIC_STAFF so staff_id always satisfies the FK.
            $staffCheckStmt = $pdo->prepare('
                SELECT user_id
                FROM `SIC_STAFF`
                WHERE user_id = :staff_id
                LIMIT 1
            ');
            $staffCheckStmt->bindValue(':staff_id', $staffId, PDO::PARAM_INT);
            $staffCheckStmt->execute();

            if ($staffCheckStmt->fetch() === false) {
                http_response_code(403);
                $error = 'Your session is not linked to a valid SIC staff record.';
            } else {
                $findStmt = $pdo->prepare('
                    SELECT request_id, request_type, status
                    FROM `SERVICE_REQUEST`
                    WHERE request_id = :request_id
                    LIMIT 1
                ');
                $findStmt->bindValue(':request_id', $requestId, PDO::PARAM_INT);
                $findStmt->execute();
                $existing = $findStmt->fetch();

                if ($existing === false) {
                    http_response_code(404);
                    $error = "Document request #{$requestId} was not found.";
                } else {
                    $currentStatus = (string) $existing['status'];
                    $allowedNext = STATUS_TRANSITIONS[$currentStatus] ?? [];

                    if (!in_array($newStatus, $allowedNext, true)) {
                        $error = "Invalid status change for request #{$requestId}: cannot move from {$currentStatus} to {$newStatus}.";
                    } else {
                        // Atomic conditional update prevents race conditions and enforces transition order.
                        // staff_id comes strictly from $_SESSION, never from form input.
                        $updateStmt = $pdo->prepare('
                            UPDATE `SERVICE_REQUEST`
                            SET status = :new_status,
                                staff_id = :staff_id
                            WHERE request_id = :request_id
                              AND status = :current_status
                        ');
                        $updateStmt->bindValue(':new_status', $newStatus, PDO::PARAM_STR);
                        $updateStmt->bindValue(':staff_id', $staffId, PDO::PARAM_INT);
                        $updateStmt->bindValue(':request_id', $requestId, PDO::PARAM_INT);
                        $updateStmt->bindValue(':current_status', $currentStatus, PDO::PARAM_STR);
                        $updateStmt->execute();

                        if ($updateStmt->rowCount() === 1) {
                            $reqType = (string) $existing['request_type'];
                            $_SESSION['manage_req_success'] = "Request #{$requestId} ({$reqType}) updated from {$currentStatus} to {$newStatus}.";
                            header('Location: ' . $buildRedirectUrl($returnStatus, $returnType));
                            exit;
                        }

                        $error = "Request #{$requestId} was already updated by another action. Please refresh and try again.";
                    }
                }
            }
        } catch (PDOException $e) {
            error_log('Manage request update error: ' . $e->getMessage());
            http_response_code(500);
            $error = 'Unable to update the request status right now. Please try again later.';
        }
    }
}

// Validate GET filter values against allowed lists.
if ($statusFilter !== '' && !in_array($statusFilter, ALLOWED_STATUSES, true)) {
    $error = $error !== '' ? $error : 'Invalid status filter ignored.';
    $statusFilter = '';
}
if ($typeFilter !== '' && !in_array($typeFilter, ALLOWED_REQUEST_TYPES, true)) {
    $error = $error !== '' ? $error : 'Invalid document type filter ignored.';
    $typeFilter = '';
}

$summary = [
    'total' => 0,
    'pending' => 0,
    'processing' => 0,
    'completed' => 0,
    'rejected' => 0,
];
$requests = [];

try {
    $summaryStmt = $pdo->query("
        SELECT COUNT(*) AS total,
            COALESCE(SUM(status = 'Pending'), 0) AS pending,
            COALESCE(SUM(status = 'Processing'), 0) AS processing,
            COALESCE(SUM(status = 'Completed'), 0) AS completed,
            COALESCE(SUM(status = 'Rejected'), 0) AS rejected
        FROM `SERVICE_REQUEST`
    ");
    $summaryRow = $summaryStmt->fetch();
    if ($summaryRow !== false) {
        $summary = [
            'total' => (int) $summaryRow['total'],
            'pending' => (int) $summaryRow['pending'],
            'processing' => (int) $summaryRow['processing'],
            'completed' => (int) $summaryRow['completed'],
            'rejected' => (int) $summaryRow['rejected'],
        ];
    }

    $conditions = [];
    $params = [];

    if ($statusFilter !== '') {
        $conditions[] = 'sr.status = :status_filter';
        $params[':status_filter'] = $statusFilter;
    }
    if ($typeFilter !== '') {
        $conditions[] = 'sr.request_type = :type_filter';
        $params[':type_filter'] = $typeFilter;
    }

    $whereClause = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';

    $listSql = "
        SELECT sr.request_id,
               sr.request_type,
               sr.status,
               sr.requested_at,
               sr.student_id,
               u_student.name AS student_name,
               u_student.bracu_id AS student_bracu_id,
               sr.staff_id,
               u_staff.name AS staff_name
        FROM `SERVICE_REQUEST` AS sr
        JOIN `USER` AS u_student ON u_student.user_id = sr.student_id
        LEFT JOIN `USER` AS u_staff ON u_staff.user_id = sr.staff_id
        {$whereClause}
        ORDER BY
            FIELD(sr.status, 'Pending', 'Processing', 'Ready', 'Completed', 'Rejected'),
            sr.requested_at DESC,
            sr.request_id DESC
    ";

    $listStmt = $pdo->prepare($listSql);
    foreach ($params as $key => $val) {
        $listStmt->bindValue($key, $val, PDO::PARAM_STR);
    }
    $listStmt->execute();
    $requests = $listStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Manage request list error: ' . $e->getMessage());
    if ($error === '') {
        $error = 'Unable to load document requests right now. Please try again later.';
    }
}

$formatDate = static function (string $dateStr): string {
    $timestamp = strtotime($dateStr);
    if ($timestamp === false) {
        return $dateStr;
    }
    return date('d M Y, g:i A', $timestamp);
};

$pageTitle = 'Manage Document Requests';
$extraCss = 'assets/css/dashboard.css';
require __DIR__ . '/includes/header.php';
?>

<h1 class="page-heading">Manage Document Requests</h1>

<?php if ($isAdmin): ?>
    <div class="alert-error" role="status">
        You are signed in with an Admin account (no SIC staff ID). You can view all requests, but only a SIC staff account can update statuses.
    </div>
<?php endif; ?>

<?php if ($success !== ''): ?>
    <div class="alert-success" role="status">
        <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <div class="alert-error" role="alert">
        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<div class="stats-grid stats-grid-5">
    <div class="card stat-card">
        <span class="stat-label">Total</span>
        <span class="stat-value"><?= $summary['total'] ?></span>
    </div>
    <div class="card stat-card stat-pending">
        <span class="stat-label">Pending</span>
        <span class="stat-value"><?= $summary['pending'] ?></span>
    </div>
    <div class="card stat-card stat-processing">
        <span class="stat-label">Processing</span>
        <span class="stat-value"><?= $summary['processing'] ?></span>
    </div>
    <div class="card stat-card stat-solved">
        <span class="stat-label">Completed</span>
        <span class="stat-value"><?= $summary['completed'] ?></span>
    </div>
    <div class="card stat-card stat-rejected">
        <span class="stat-label">Rejected</span>
        <span class="stat-value"><?= $summary['rejected'] ?></span>
    </div>
</div>

<section class="card dashboard-section">
    <h2 class="section-title">Filter Requests</h2>
    <form method="get" action="manage_requests.php" class="doc-filter-form">
        <div class="form-group doc-form-field">
            <label for="status">Status</label>
            <select id="status" name="status" class="form-input">
                <option value="">All Statuses</option>
<?php foreach (ALLOWED_STATUSES as $statusOption): ?>
                <option value="<?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>"<?= $statusFilter === $statusOption ? ' selected' : '' ?>>
                    <?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>
                </option>
<?php endforeach; ?>
            </select>
        </div>
        <div class="form-group doc-form-field">
            <label for="type">Document Type</label>
            <select id="type" name="type" class="form-input">
                <option value="">All Types</option>
<?php foreach (ALLOWED_REQUEST_TYPES as $typeOption): ?>
                <option value="<?= htmlspecialchars($typeOption, ENT_QUOTES, 'UTF-8') ?>"<?= $typeFilter === $typeOption ? ' selected' : '' ?>>
                    <?= htmlspecialchars($typeOption, ENT_QUOTES, 'UTF-8') ?>
                </option>
<?php endforeach; ?>
            </select>
        </div>
        <div class="doc-filter-actions">
            <button type="submit" class="btn btn-primary">Apply Filters</button>
            <a href="manage_requests.php" class="btn">Reset</a>
        </div>
    </form>
</section>

<section class="card dashboard-section">
    <h2 class="section-title">All Document Requests (<?= count($requests) ?>)</h2>
<?php if (empty($requests)): ?>
    <p class="empty-message">No document requests match the selected filters.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Request ID</th>
                    <th>Student</th>
                    <th>Document Type</th>
                    <th>Status</th>
                    <th>Requested Date</th>
                    <th>Handled By</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($requests as $request): ?>
                <?php
                    $reqId = (int) $request['request_id'];
                    $statusText = (string) $request['status'];
                    $statusSlug = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', $statusText) ?? '');
                    $nextStatuses = STATUS_TRANSITIONS[$statusText] ?? [];
                ?>
                <tr>
                    <td>#<?= $reqId ?></td>
                    <td>
                        <strong><?= htmlspecialchars((string) $request['student_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <div class="list-meta"><?= htmlspecialchars((string) $request['student_bracu_id'], ENT_QUOTES, 'UTF-8') ?></div>
                    </td>
                    <td><?= htmlspecialchars((string) $request['request_type'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td>
                        <span class="badge badge-<?= htmlspecialchars($statusSlug, ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($statusText, ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </td>
                    <td><?= htmlspecialchars($formatDate((string) $request['requested_at']), ENT_QUOTES, 'UTF-8') ?></td>
                    <td>
                        <?= $request['staff_name'] !== null
                            ? htmlspecialchars((string) $request['staff_name'], ENT_QUOTES, 'UTF-8')
                            : '<span class="list-meta">Unassigned</span>' ?>
                    </td>
                    <td>
<?php if ($isAdmin || $staffId <= 0): ?>
                        <span class="list-meta">Read-only (Admin)</span>
<?php elseif ($nextStatuses === []): ?>
                        <span class="list-meta">No further actions</span>
<?php else: ?>
                        <div class="doc-action-group">
<?php foreach ($nextStatuses as $targetStatus): ?>
                            <?php
                                $btnClass = 'btn btn-sm ';
                                if ($targetStatus === 'Processing') {
                                    $btnClass .= 'btn-primary';
                                } elseif ($targetStatus === 'Completed') {
                                    $btnClass .= 'btn-success';
                                } else {
                                    $btnClass .= 'btn-danger';
                                }
                            ?>
                            <form method="post" action="manage_requests.php" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="request_id" value="<?= $reqId ?>">
                                <input type="hidden" name="new_status" value="<?= htmlspecialchars($targetStatus, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="filter_status" value="<?= htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="filter_type" value="<?= htmlspecialchars($typeFilter, ENT_QUOTES, 'UTF-8') ?>">
                                <button type="submit" class="<?= $btnClass ?>">
                                    Mark <?= htmlspecialchars($targetStatus, ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            </form>
<?php endforeach; ?>
                        </div>
<?php endif; ?>
                    </td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>

<?php
require __DIR__ . '/includes/footer.php';
