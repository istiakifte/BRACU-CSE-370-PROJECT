<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/csrf.php';

init_session();

if (is_logged_in()) {
    header('Location: index.php');
    exit;
}

$error = '';
$notice = '';
$identifier = '';

if (isset($_GET['logged_out']) && $_GET['logged_out'] === '1') {
    $notice = 'You have been signed out successfully.';
} elseif (isset($_GET['registered']) && $_GET['registered'] === '1') {
    $notice = 'Account created successfully. Please sign in.';
}

/**
 * Store flat session keys, regenerate session ID, and redirect to index.php.
 */
function complete_login(
    int $userId,
    string $bracuId,
    string $name,
    string $role,
    bool $isAdmin,
    ?int $adminId
): void {
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    $_SESSION['bracu_id'] = $bracuId;
    $_SESSION['name'] = $name;
    $_SESSION['role'] = $role;
    $_SESSION['is_admin'] = $isAdmin;
    $_SESSION['admin_id'] = $adminId;
    rotate_csrf_token();
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;
    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!verify_csrf_token($submittedToken)) {
        http_response_code(403);
        $error = 'Invalid or expired form submission. Please try again.';
    } elseif ($identifier === '' || $password === '') {
        $error = 'Please enter both your login identifier and password.';
    } else {
        require __DIR__ . '/config/db.php';

        try {
            $userSql = '
                SELECT u.user_id, u.bracu_id, u.email, u.name, u.role, u.password_hash, u.admin_id
                FROM `USER` AS u
                WHERE u.email = :email OR u.bracu_id = :bracu_id
                LIMIT 1
            ';
            $userStmt = $pdo->prepare($userSql);
            $userStmt->bindValue(':email', $identifier, PDO::PARAM_STR);
            $userStmt->bindValue(':bracu_id', $identifier, PDO::PARAM_STR);
            $userStmt->execute();
            $userRow = $userStmt->fetch();

            if ($userRow !== false) {
                if (password_verify($password, (string) $userRow['password_hash'])) {
                    $normalizedRole = strtoupper((string) $userRow['role']) === 'SIC_STAFF' ? 'SIC_STAFF' : 'STUDENT';
                    complete_login(
                        (int) $userRow['user_id'],
                        (string) $userRow['bracu_id'],
                        (string) $userRow['name'],
                        $normalizedRole,
                        false,
                        $userRow['admin_id'] !== null ? (int) $userRow['admin_id'] : null
                    );
                }

                $error = 'Invalid login details.';
            } else {
                $adminSql = '
                    SELECT a.admin_id, a.name, a.username, a.access_level, a.password_hash
                    FROM `ADMIN` AS a
                    WHERE a.username = :username
                    LIMIT 1
                ';
                $adminStmt = $pdo->prepare($adminSql);
                $adminStmt->bindValue(':username', $identifier, PDO::PARAM_STR);
                $adminStmt->execute();
                $adminRow = $adminStmt->fetch();

                if ($adminRow !== false && password_verify($password, (string) $adminRow['password_hash'])) {
                    complete_login(
                        0,
                        (string) $adminRow['username'],
                        (string) $adminRow['name'],
                        'SIC_STAFF',
                        true,
                        (int) $adminRow['admin_id']
                    );
                }

                $error = 'Invalid login details.';
            }
        } catch (PDOException $e) {
            error_log('Login query error: ' . $e->getMessage());
            http_response_code(500);
            $error = 'Unable to sign in right now. Please try again later.';
        }
    }
}

$csrfToken = csrf_token();
$pageTitle = 'Sign In - BRACU SIC Portal';
$extraCss = 'assets/css/login.css';
require __DIR__ . '/includes/header.php';
?>
<div class="auth-layout">
    <section class="auth-card" aria-labelledby="portal-title">
        <header class="auth-header">
            <div class="auth-badge" aria-hidden="true">SIC</div>
            <h1 id="portal-title" class="auth-title">University Service Portal</h1>
            <p class="auth-subtitle">Sign in with your university account to continue</p>
        </header>

        <?php if ($notice !== ''): ?>
            <div class="alert alert-info" role="status">
                <?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <div
            id="form-error"
            class="alert alert-error<?= $error === '' ? ' is-hidden' : '' ?>"
            role="alert"
            aria-live="polite"
        ><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>

        <form id="login-form" class="auth-form" method="post" action="login.php" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-group">
                <label for="identifier" class="form-label">Email, BRACU ID or admin username</label>
                <input
                    type="text"
                    id="identifier"
                    name="identifier"
                    class="form-input"
                    value="<?= htmlspecialchars($identifier, ENT_QUOTES, 'UTF-8') ?>"
                    autocomplete="username"
                    autocapitalize="none"
                    spellcheck="false"
                    required
                    aria-describedby="identifier-error"
                >
                <p id="identifier-error" class="field-error" aria-live="polite"></p>
            </div>

            <div class="form-group">
                <label for="password" class="form-label">Password</label>
                <div class="password-wrapper">
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="form-input form-input-password"
                        autocomplete="current-password"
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

            <button type="submit" class="btn-submit">Sign In</button>
        </form>

        <p class="auth-footer-link">
            New to the portal? <a href="register.php">Create an account</a>
        </p>
    </section>
</div>
<script src="assets/js/login.js" defer></script>
<?php
require __DIR__ . '/includes/footer.php';
