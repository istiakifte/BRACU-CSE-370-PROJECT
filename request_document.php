<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/csrf.php';

$session = require_login(['STUDENT']);
$studentId = (int) $session['user_id'];

require __DIR__ . '/config/db.php';

date_default_timezone_set('Asia/Dhaka');

const ALLOWED_REQUEST_TYPES = ['Transcript', 'MOI', 'ID Card'];

$flashSuccess = $_SESSION['doc_req_success'] ?? '';
$flashError = $_SESSION['doc_req_error'] ?? '';
unset($_SESSION['doc_req_success'], $_SESSION['doc_req_error']);

$error = $flashError;
$success = $flashSuccess;
$selectedType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;
    $requestType = trim((string) ($_POST['request_type'] ?? ''));

    if (!verify_csrf_token($submittedToken)) {
        http_response_code(403);
        $error = 'Invalid or expired form submission. Please try again.';
        $selectedType = $requestType;
    } elseif ($studentId <= 0) {
        http_response_code(403);
        $error = 'Unable to identify your student account from the current session.';
    } elseif (!in_array($requestType, ALLOWED_REQUEST_TYPES, true)) {
        $error = 'Please select a valid document type (Transcript, MOI, or ID Card).';
        $selectedType = $requestType;
    } else {
        try {
            // Confirm the logged-in user exists in STUDENT table before inserting.
            $studentCheckStmt = $pdo->prepare('
                SELECT user_id
                FROM `STUDENT`
                WHERE user_id = :student_id
                LIMIT 1
            ');
            $studentCheckStmt->bindValue(':student_id', $studentId, PDO::PARAM_INT);
            $studentCheckStmt->execute();

            if ($studentCheckStmt->fetch() === false) {
                http_response_code(403);
                $error = 'Your account is not registered as a student record.';
            } else {
                // student_id comes strictly from $_SESSION, never from form input.
                $insertStmt = $pdo->prepare("
                    INSERT INTO `SERVICE_REQUEST` (request_type, status, student_id)
                    VALUES (:request_type, 'Pending', :student_id)
                ");
                $insertStmt->bindValue(':request_type', $requestType, PDO::PARAM_STR);
                $insertStmt->bindValue(':student_id', $studentId, PDO::PARAM_INT);
                $insertStmt->execute();

                $newRequestId = (int) $pdo->lastInsertId();
                $_SESSION['doc_req_success'] = "Your {$requestType} request (#{$newRequestId}) has been submitted with status Pending.";
                header('Location: request_document.php');
                exit;
            }
        } catch (PDOException $e) {
            error_log('Document request insert error: ' . $e->getMessage());
            http_response_code(500);
            $error = 'Could not submit your document request right now. Please try again later.';
        }
    }
}

$summary = [
    'total' => 0,
    'pending' => 0,
    'processing' => 0,
    'completed' => 0,
    'rejected' => 0,
];
$myRequests = [];

try {
    $summaryStmt = $pdo->prepare("
        SELECT COUNT(*) AS total,
            COALESCE(SUM(status = 'Pending'), 0) AS pending,
            COALESCE(SUM(status = 'Processing'), 0) AS processing,
            COALESCE(SUM(status = 'Completed'), 0) AS completed,
            COALESCE(SUM(status = 'Rejected'), 0) AS rejected
        FROM `SERVICE_REQUEST`
        WHERE student_id = :student_id
    ");
    $summaryStmt->bindValue(':student_id', $studentId, PDO::PARAM_INT);
    $summaryStmt->execute();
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

    $listStmt = $pdo->prepare('
        SELECT sr.request_id,
               sr.request_type,
               sr.status,
               sr.requested_at,
               u_staff.name AS staff_name
        FROM `SERVICE_REQUEST` AS sr
        LEFT JOIN `USER` AS u_staff ON u_staff.user_id = sr.staff_id
        WHERE sr.student_id = :student_id
        ORDER BY sr.requested_at DESC, sr.request_id DESC
    ');
    $listStmt->bindValue(':student_id', $studentId, PDO::PARAM_INT);
    $listStmt->execute();
    $myRequests = $listStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Document request list error: ' . $e->getMessage());
    if ($error === '') {
        $error = 'Unable to load your document requests right now. Please try again later.';
    }
}

$formatDate = static function (string $dateStr): string {
    $timestamp = strtotime($dateStr);
    if ($timestamp === false) {
        return $dateStr;
    }
    return date('d M Y, g:i A', $timestamp);
};

$pageTitle = 'Document Request Portal';
$extraCss = 'assets/css/dashboard.css';
require __DIR__ . '/includes/header.php';
?>

<h1 class="page-heading">Document Request Portal</h1>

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

<div class="stats-grid">
    <div class="card stat-card">
        <span class="stat-label">Total Requests</span>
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
</div>

<section class="card dashboard-section">
    <h2 class="section-title">Submit a New Document Request</h2>
    <form method="post" action="request_document.php" class="doc-request-form">
        <?= csrf_field() ?>
        <div class="form-group doc-form-field">
            <label for="request_type">Document Type</label>
            <select id="request_type" name="request_type" class="form-input" required>
                <option value="">-- Select document type --</option>
<?php foreach (ALLOWED_REQUEST_TYPES as $typeOption): ?>
                <option value="<?= htmlspecialchars($typeOption, ENT_QUOTES, 'UTF-8') ?>"<?= $selectedType === $typeOption ? ' selected' : '' ?>>
                    <?= htmlspecialchars($typeOption, ENT_QUOTES, 'UTF-8') ?>
                </option>
<?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-primary">Submit Request</button>
    </form>
</section>

<section class="card dashboard-section">
    <h2 class="section-title">My Document Requests</h2>
<?php if (empty($myRequests)): ?>
    <p class="empty-message">You have not submitted any document requests yet.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Request ID</th>
                    <th>Document Type</th>
                    <th>Status</th>
                    <th>Requested Date</th>
                    <th>Handled By</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($myRequests as $request): ?>
                <?php
                    $statusText = (string) $request['status'];
                    $statusSlug = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', $statusText) ?? '');
                ?>
                <tr>
                    <td>#<?= (int) $request['request_id'] ?></td>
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
                            : '<span class="list-meta">Not assigned yet</span>' ?>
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
