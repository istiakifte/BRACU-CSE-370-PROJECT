<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/csrf.php';

init_session();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'STUDENT') {
    http_response_code(403);
    $pageTitle = 'New Ticket';
    require __DIR__ . '/includes/header.php';
    ?>
    <div class="card">
        <div class="alert-error" role="alert">Only students can submit tickets</div>
    </div>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

require __DIR__ . '/config/db.php';

$error = '';
$success = false;
$subject = '';
$description = '';
$deptIdInput = '';
$departments = [];

try {
    $deptStmt = $pdo->prepare('
        SELECT DEPARTMENT.dept_id, DEPARTMENT.dept_name
        FROM DEPARTMENT
        ORDER BY DEPARTMENT.dept_name
    ');
    $deptStmt->execute();
    $departments = $deptStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Department fetch error: ' . $e->getMessage());
    $error = 'Unable to load departments right now.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;

    $subject = trim((string) ($_POST['subject'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $deptIdInput = trim((string) ($_POST['dept_id'] ?? ''));

    $validDeptIds = array_map(static fn(array $d): string => (string) $d['dept_id'], $departments);
    $subjectLength = function_exists('mb_strlen') ? mb_strlen($subject, 'UTF-8') : strlen($subject);

    if (!verify_csrf_token($submittedToken)) {
        http_response_code(403);
        $error = 'Invalid or expired form submission. Please try again.';
    } elseif ($subject === '' || $description === '' || $deptIdInput === '') {
        $error = 'Please fill in all required fields.';
    } elseif ($subjectLength > 150) {
        $error = 'Subject must be 150 characters or fewer.';
    } elseif (!in_array($deptIdInput, $validDeptIds, true)) {
        $error = 'Selected department is invalid.';
    } else {
        try {
            $insertStmt = $pdo->prepare('
                INSERT INTO TICKET (subject, description, student_id, dept_id)
                VALUES (:subject, :description, :uid, :dept_id)
            ');
            $insertStmt->execute([
                ':subject' => $subject,
                ':description' => $description,
                ':uid' => (int) $_SESSION['user_id'],
                ':dept_id' => (int) $deptIdInput,
            ]);

            rotate_csrf_token();
            $success = true;
            $subject = '';
            $description = '';
            $deptIdInput = '';
        } catch (PDOException $e) {
            error_log('Ticket insert error: ' . $e->getMessage());
            http_response_code(500);
            $error = 'Unable to submit ticket right now. Please try again later.';
        }
    }
}

$csrfToken = csrf_token();
$pageTitle = 'New Ticket';
require __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h1>New Ticket</h1>

<?php if ($error !== ''): ?>
    <div class="alert-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<?php if ($success): ?>
    <div class="alert-success" role="status">
        Ticket submitted. <a href="index.php">Go to Dashboard</a>
    </div>
<?php endif; ?>

    <form method="post" action="new_ticket.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

        <div class="form-group">
            <label for="subject">Subject</label>
            <input
                type="text"
                id="subject"
                name="subject"
                class="form-input"
                maxlength="150"
                value="<?= htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') ?>"
                required
            >
        </div>

        <div class="form-group">
            <label for="dept_id">Department</label>
            <select id="dept_id" name="dept_id" class="form-input" required>
                <option value="">-- Select Department --</option>
<?php foreach ($departments as $dept): ?>
                <?php $deptIdStr = (string) $dept['dept_id']; ?>
                <option value="<?= htmlspecialchars($deptIdStr, ENT_QUOTES, 'UTF-8') ?>"<?= $deptIdInput === $deptIdStr ? ' selected' : '' ?>>
                    <?= htmlspecialchars((string) $dept['dept_name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
<?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="description">Description</label>
            <textarea
                id="description"
                name="description"
                class="form-input"
                rows="5"
                required
            ><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>

        <button type="submit" class="btn btn-primary">Submit Ticket</button>
    </form>
</div>

<?php
require __DIR__ . '/includes/footer.php';
?>
