<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/csrf.php';

init_session();

if (is_logged_in()) {
    header('Location: index.php');
    exit;
}

require __DIR__ . '/config/db.php';

$error = '';
$departments = [];
$form = [
    'name' => '',
    'bracu_id' => '',
    'email' => '',
    'role' => 'STUDENT',
    'dept_id' => '',
    'program' => 'CSE',
    'designation' => 'SIC Officer',
    'phone' => '',
];

try {
    $deptStmt = $pdo->prepare('
        SELECT d.dept_id, d.dept_name
        FROM `DEPARTMENT` AS d
        ORDER BY d.dept_name ASC
    ');
    $deptStmt->execute();
    $departments = $deptStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Department fetch error: ' . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;

    $form['name'] = trim((string) ($_POST['name'] ?? ''));
    $form['bracu_id'] = trim((string) ($_POST['bracu_id'] ?? ''));
    $form['email'] = trim((string) ($_POST['email'] ?? ''));
    $rawRole = strtoupper(trim((string) ($_POST['role'] ?? 'STUDENT')));
    $form['role'] = in_array($rawRole, ['STUDENT', 'SIC_STAFF'], true) ? $rawRole : 'STUDENT';
    $form['dept_id'] = trim((string) ($_POST['dept_id'] ?? ''));
    $form['program'] = trim((string) ($_POST['program'] ?? 'CSE'));
    $form['designation'] = trim((string) ($_POST['designation'] ?? 'SIC Officer'));
    $form['phone'] = trim((string) ($_POST['phone'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if (!verify_csrf_token($submittedToken)) {
        http_response_code(403);
        $error = 'Invalid or expired form submission. Please try again.';
    } elseif ($form['name'] === '' || $form['bracu_id'] === '' || $form['email'] === '' || $password === '' || $confirmPassword === '') {
        $error = 'Please fill in all required fields.';
    } elseif (strlen($form['bracu_id']) > 20) {
        $error = 'BRACU ID must be 20 characters or fewer.';
    } elseif (filter_var($form['email'], FILTER_VALIDATE_EMAIL) === false || strlen($form['email']) > 100) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters long.';
    } elseif ($password !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } elseif ($form['role'] === 'STUDENT' && $form['program'] === '') {
        $error = 'Please enter your academic program.';
    } elseif ($form['role'] === 'SIC_STAFF' && $form['designation'] === '') {
        $error = 'Please enter your staff designation.';
    } else {
        $deptId = null;
        if ($form['dept_id'] !== '') {
            $validDeptIds = array_map(static fn(array $d): string => (string) $d['dept_id'], $departments);
            if (!in_array($form['dept_id'], $validDeptIds, true)) {
                $error = 'Selected department is invalid.';
            } else {
                $deptId = (int) $form['dept_id'];
            }
        }

        if ($error === '') {
            try {
                $checkStmt = $pdo->prepare('
                    SELECT u.user_id
                    FROM `USER` AS u
                    WHERE u.email = :email OR u.bracu_id = :bracu_id
                    LIMIT 1
                ');
                $checkStmt->bindValue(':email', $form['email'], PDO::PARAM_STR);
                $checkStmt->bindValue(':bracu_id', $form['bracu_id'], PDO::PARAM_STR);
                $checkStmt->execute();

                if ($checkStmt->fetch() !== false) {
                    $error = 'An account with this email or BRACU ID already exists.';
                } else {
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

                    $pdo->beginTransaction();

                    $insertUserStmt = $pdo->prepare('
                        INSERT INTO `USER` (bracu_id, email, name, password_hash, role, dept_id, admin_id)
                        VALUES (:bracu_id, :email, :name, :password_hash, :role, :dept_id, :admin_id)
                    ');
                    $insertUserStmt->bindValue(':bracu_id', $form['bracu_id'], PDO::PARAM_STR);
                    $insertUserStmt->bindValue(':email', $form['email'], PDO::PARAM_STR);
                    $insertUserStmt->bindValue(':name', $form['name'], PDO::PARAM_STR);
                    $insertUserStmt->bindValue(':password_hash', $passwordHash, PDO::PARAM_STR);
                    $insertUserStmt->bindValue(':role', $form['role'], PDO::PARAM_STR);
                    if ($deptId === null) {
                        $insertUserStmt->bindValue(':dept_id', null, PDO::PARAM_NULL);
                    } else {
                        $insertUserStmt->bindValue(':dept_id', $deptId, PDO::PARAM_INT);
                    }
                    $insertUserStmt->bindValue(':admin_id', null, PDO::PARAM_NULL);
                    $insertUserStmt->execute();

                    $newUserId = (int) $pdo->lastInsertId();

                    if ($form['role'] === 'STUDENT') {
                        $insertStudentStmt = $pdo->prepare('
                            INSERT INTO `STUDENT` (user_id, program, phone)
                            VALUES (:user_id, :program, :phone)
                        ');
                        $insertStudentStmt->bindValue(':user_id', $newUserId, PDO::PARAM_INT);
                        $insertStudentStmt->bindValue(':program', $form['program'], PDO::PARAM_STR);
                        if ($form['phone'] === '') {
                            $insertStudentStmt->bindValue(':phone', null, PDO::PARAM_NULL);
                        } else {
                            $insertStudentStmt->bindValue(':phone', $form['phone'], PDO::PARAM_STR);
                        }
                        $insertStudentStmt->execute();
                    } else {
                        $insertStaffStmt = $pdo->prepare('
                            INSERT INTO `SIC_STAFF` (user_id, designation)
                            VALUES (:user_id, :designation)
                        ');
                        $insertStaffStmt->bindValue(':user_id', $newUserId, PDO::PARAM_INT);
                        $insertStaffStmt->bindValue(':designation', $form['designation'], PDO::PARAM_STR);
                        $insertStaffStmt->execute();
                    }

                    $pdo->commit();
                    rotate_csrf_token();
                    header('Location: login.php?registered=1');
                    exit;
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Registration error: ' . $e->getMessage());
                http_response_code(500);
                $error = 'Unable to create account right now. Please try again later.';
            }
        }
    }
}

$csrfToken = csrf_token();
$pageTitle = 'Register - BRACU SIC Portal';
$extraCss = 'assets/css/login.css';
require __DIR__ . '/includes/header.php';
?>
<div class="auth-layout">
    <section class="auth-card auth-card-wide" aria-labelledby="register-title">
        <header class="auth-header">
            <div class="auth-badge" aria-hidden="true">SIC</div>
            <h1 id="register-title" class="auth-title">Create Portal Account</h1>
            <p class="auth-subtitle">Register as a BRACU student or SIC staff member</p>
        </header>

        <div
            id="form-error"
            class="alert alert-error<?= $error === '' ? ' is-hidden' : '' ?>"
            role="alert"
            aria-live="polite"
        ><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>

        <form id="register-form" class="auth-form" method="post" action="register.php" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-group">
                <label for="name" class="form-label">Full Name</label>
                <input
                    type="text"
                    id="name"
                    name="name"
                    class="form-input"
                    value="<?= htmlspecialchars($form['name'], ENT_QUOTES, 'UTF-8') ?>"
                    autocomplete="name"
                    required
                    aria-describedby="name-error"
                >
                <p id="name-error" class="field-error" aria-live="polite"></p>
            </div>

            <div class="form-group">
                <label for="bracu_id" class="form-label">BRACU ID</label>
                <input
                    type="text"
                    id="bracu_id"
                    name="bracu_id"
                    class="form-input"
                    maxlength="20"
                    value="<?= htmlspecialchars($form['bracu_id'], ENT_QUOTES, 'UTF-8') ?>"
                    required
                    aria-describedby="bracu_id-error"
                >
                <p id="bracu_id-error" class="field-error" aria-live="polite"></p>
            </div>

            <div class="form-group">
                <label for="email" class="form-label">University Email</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    class="form-input"
                    maxlength="100"
                    value="<?= htmlspecialchars($form['email'], ENT_QUOTES, 'UTF-8') ?>"
                    autocomplete="email"
                    required
                    aria-describedby="email-error"
                >
                <p id="email-error" class="field-error" aria-live="polite"></p>
            </div>

            <div class="form-group">
                <label for="role" class="form-label">Account Role</label>
                <select id="role" name="role" class="form-input">
                    <option value="STUDENT"<?= $form['role'] === 'STUDENT' ? ' selected' : '' ?>>Student</option>
                    <option value="SIC_STAFF"<?= $form['role'] === 'SIC_STAFF' ? ' selected' : '' ?>>SIC Staff</option>
                </select>
            </div>

            <div class="form-group">
                <label for="dept_id" class="form-label">Department</label>
                <select id="dept_id" name="dept_id" class="form-input">
                    <option value="">-- Select Department (Optional) --</option>
                    <?php foreach ($departments as $dept): ?>
                        <?php $deptIdStr = (string) $dept['dept_id']; ?>
                        <option value="<?= htmlspecialchars($deptIdStr, ENT_QUOTES, 'UTF-8') ?>"<?= $form['dept_id'] === $deptIdStr ? ' selected' : '' ?>>
                            <?= htmlspecialchars((string) $dept['dept_name'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div id="student-fields" class="role-fields<?= $form['role'] === 'SIC_STAFF' ? ' is-hidden' : '' ?>">
                <div class="form-group">
                    <label for="program" class="form-label">Program</label>
                    <input
                        type="text"
                        id="program"
                        name="program"
                        class="form-input"
                        maxlength="60"
                        value="<?= htmlspecialchars($form['program'], ENT_QUOTES, 'UTF-8') ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="phone" class="form-label">Phone (Optional)</label>
                    <input
                        type="text"
                        id="phone"
                        name="phone"
                        class="form-input"
                        maxlength="20"
                        value="<?= htmlspecialchars($form['phone'], ENT_QUOTES, 'UTF-8') ?>"
                    >
                </div>
            </div>

            <div id="staff-fields" class="role-fields<?= $form['role'] === 'STUDENT' ? ' is-hidden' : '' ?>">
                <div class="form-group">
                    <label for="designation" class="form-label">Designation</label>
                    <input
                        type="text"
                        id="designation"
                        name="designation"
                        class="form-input"
                        maxlength="60"
                        value="<?= htmlspecialchars($form['designation'], ENT_QUOTES, 'UTF-8') ?>"
                    >
                </div>
            </div>

            <div class="form-group">
                <label for="password" class="form-label">Password (min 8 characters)</label>
                <div class="password-wrapper">
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="form-input form-input-password"
                        autocomplete="new-password"
                        required
                        aria-describedby="password-error"
                    >
                    <button
                        type="button"
                        id="toggle-password"
                        class="password-toggle"
                        aria-label="Show password"
                        aria-pressed="false"
                        aria-controls="password"
                    >
                        <span class="toggle-text">Show</span>
                    </button>
                </div>
                <p id="password-error" class="field-error" aria-live="polite"></p>
            </div>

            <div class="form-group">
                <label for="confirm_password" class="form-label">Confirm Password</label>
                <div class="password-wrapper">
                    <input
                        type="password"
                        id="confirm_password"
                        name="confirm_password"
                        class="form-input form-input-password"
                        autocomplete="new-password"
                        required
                        aria-describedby="confirm_password-error"
                    >
                    <button
                        type="button"
                        id="toggle-confirm-password"
                        class="password-toggle"
                        aria-label="Show password"
                        aria-pressed="false"
                        aria-controls="confirm_password"
                    >
                        <span class="toggle-text">Show</span>
                    </button>
                </div>
                <p id="confirm_password-error" class="field-error" aria-live="polite"></p>
            </div>

            <button type="submit" class="btn-submit">Create Account</button>
        </form>

        <p class="auth-footer-link">
            Already have an account? <a href="login.php">Sign in</a>
        </p>
    </section>
</div>
<script src="assets/js/login.js" defer></script>
<?php
require __DIR__ . '/includes/footer.php';
