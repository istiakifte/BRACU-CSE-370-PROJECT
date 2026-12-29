<?php
declare(strict_types=1);
// Lost & Found Board: browse/filter lost and found items, and allow SIC staff to add or manage them.

require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/csrf.php';

$auth = require_login();

require __DIR__ . '/config/db.php';

date_default_timezone_set('Asia/Dhaka');

$userId = (int) $auth['user_id'];
$userName = (string) ($auth['name'] ?? '');
$userBracuId = (string) ($auth['bracu_id'] ?? '');
$role = (string) $auth['role'];
$isAdmin = !empty($auth['is_admin']);
$canAdd = ($role === 'SIC_STAFF' && !$isAdmin && $userId > 0);
$canReportMissing = ($role === 'STUDENT' && !$isAdmin && $userId > 0);
$canManage = ($role === 'SIC_STAFF' || $isAdmin);

$validStatuses = ['Lost', 'Found', 'Claimed'];
$todayDate = date('Y-m-d');

$errors = [];
$successMessage = '';
$formName = '';
$formDescription = '';
$formLocation = '';
$formDate = $todayDate;
$formStatus = 'Found';

if (isset($_SESSION['lost_found_success']) && is_string($_SESSION['lost_found_success'])) {
    $successMessage = $_SESSION['lost_found_success'];
    unset($_SESSION['lost_found_success']);
}

$isValidDate = static function (string $dateValue): bool {
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateValue, $parts) !== 1) {
        return false;
    }
    return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;
    $action = (string) ($_POST['action'] ?? '');

    if (!verify_csrf_token($submittedToken)) {
        http_response_code(403);
        $errors[] = 'Invalid or expired form submission. Please refresh and try again.';
    } elseif ($action === 'add') {
        $formName = trim((string) ($_POST['item_name'] ?? ''));
        $formDescription = trim((string) ($_POST['description'] ?? ''));
        $formLocation = trim((string) ($_POST['location'] ?? ''));
        $formDate = trim((string) ($_POST['reported_date'] ?? $todayDate));
        $formStatus = trim((string) ($_POST['item_status'] ?? 'Found'));

        if (!$canAdd) {
            http_response_code(403);
            $errors[] = 'Only SIC Staff accounts can report new lost or found items.';
        } elseif ($formName === '' || $formDescription === '' || $formLocation === '') {
            $errors[] = 'Item name, description, and location are required.';
        } elseif (strlen($formName) > 100 || strlen($formLocation) > 100) {
            $errors[] = 'Item name and location must be 100 characters or fewer.';
        } elseif (strlen($formDescription) > 2000) {
            $errors[] = 'Description must be 2000 characters or fewer.';
        } elseif (!$isValidDate($formDate)) {
            $errors[] = 'Please enter a valid calendar date in YYYY-MM-DD format.';
        } elseif ($formDate > $todayDate) {
            $errors[] = 'Reported date cannot be in the future.';
        } elseif (!in_array($formStatus, $validStatuses, true)) {
            $errors[] = 'Please select a valid item status.';
        } else {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO LOST_FOUND_ITEM (item_name, description, location, reported_date, item_status, staff_id)
                    VALUES (:item_name, :description, :location, :reported_date, :item_status, :staff_id)
                ");
                $stmt->execute([
                    ':item_name' => $formName,
                    ':description' => $formDescription,
                    ':location' => $formLocation,
                    ':reported_date' => $formDate,
                    ':item_status' => $formStatus,
                    ':staff_id' => $userId,
                ]);

                rotate_csrf_token();
                $_SESSION['lost_found_success'] = 'Item "' . $formName . '" added to Lost & Found.';
                header('Location: lost_found.php');
                exit;
            } catch (PDOException $e) {
                error_log('Lost & Found add error: ' . $e->getMessage());
                $errors[] = 'Unable to add the item right now. Please try again.';
            }
        }
    } elseif ($action === 'report_missing') {
        $formName = trim((string) ($_POST['item_name'] ?? ''));
        $formDescription = trim((string) ($_POST['description'] ?? ''));
        $formLocation = trim((string) ($_POST['location'] ?? ''));
        $formDate = trim((string) ($_POST['reported_date'] ?? $todayDate));

        if (!$canReportMissing) {
            http_response_code(403);
            $errors[] = 'Only Student accounts can use Report Missing.';
        } elseif ($formName === '' || $formDescription === '' || $formLocation === '') {
            $errors[] = 'Item name, description, and last seen location are required.';
        } elseif (strlen($formName) > 100 || strlen($formLocation) > 100) {
            $errors[] = 'Item name and location must be 100 characters or fewer.';
        } elseif (strlen($formDescription) > 1800) {
            $errors[] = 'Description must be 1800 characters or fewer.';
        } elseif (!$isValidDate($formDate)) {
            $errors[] = 'Please enter a valid calendar date in YYYY-MM-DD format.';
        } elseif ($formDate > $todayDate) {
            $errors[] = 'Reported date cannot be in the future.';
        } else {
            try {
                // LOST_FOUND_ITEM.staff_id requires a valid SIC_STAFF.user_id.
                $staffStmt = $pdo->prepare("
                    SELECT SIC_STAFF.user_id
                    FROM SIC_STAFF
                    ORDER BY SIC_STAFF.user_id ASC
                    LIMIT 1
                ");
                $staffStmt->execute();
                $assignedStaffId = $staffStmt->fetchColumn();

                if ($assignedStaffId === false) {
                    $errors[] = 'No SIC staff account is available to receive this report.';
                } else {
                    $reporterTag = ' (Reported missing by ' . $userName;
                    if ($userBracuId !== '') {
                        $reporterTag .= ', ID: ' . $userBracuId;
                    }
                    $reporterTag .= ')';

                    $stmt = $pdo->prepare("
                        INSERT INTO LOST_FOUND_ITEM (item_name, description, location, reported_date, item_status, staff_id)
                        VALUES (:item_name, :description, :location, :reported_date, :item_status, :staff_id)
                    ");
                    $stmt->execute([
                        ':item_name' => $formName,
                        ':description' => $formDescription . $reporterTag,
                        ':location' => $formLocation,
                        ':reported_date' => $formDate,
                        ':item_status' => 'Lost',
                        ':staff_id' => (int) $assignedStaffId,
                    ]);

                    rotate_csrf_token();
                    $_SESSION['lost_found_success'] = 'Missing item "' . $formName . '" has been reported.';
                    header('Location: lost_found.php#items');
                    exit;
                }
            } catch (PDOException $e) {
                error_log('Lost & Found report missing error: ' . $e->getMessage());
                $errors[] = 'Unable to report the missing item right now. Please try again.';
            }
        }
    } elseif ($action === 'update_status') {
        $itemIdInput = trim((string) ($_POST['item_id'] ?? ''));
        $newStatus = trim((string) ($_POST['item_status'] ?? ''));

        if (!$canManage) {
            http_response_code(403);
            $errors[] = 'Only SIC Staff or Admin accounts can update item status.';
        } elseif ($itemIdInput === '' || !ctype_digit($itemIdInput) || (int) $itemIdInput <= 0) {
            $errors[] = 'Please select a valid item.';
        } elseif (!in_array($newStatus, $validStatuses, true)) {
            $errors[] = 'Please select a valid status.';
        } else {
            $itemId = (int) $itemIdInput;

            try {
                $pdo->beginTransaction();

                // Lock this row so simultaneous Update/Delete clicks wait in line
                // and see the latest committed status instead of stale data.
                $lockStmt = $pdo->prepare("
                    SELECT LOST_FOUND_ITEM.item_id,
                        LOST_FOUND_ITEM.item_status
                    FROM LOST_FOUND_ITEM
                    WHERE LOST_FOUND_ITEM.item_id = :item_id
                    FOR UPDATE
                ");
                $lockStmt->execute([':item_id' => $itemId]);
                $lockedItem = $lockStmt->fetch();

                if ($lockedItem === false) {
                    $pdo->rollBack();
                    $errors[] = 'Item #' . $itemId . ' no longer exists (it may have already been deleted).';
                } elseif ((string) $lockedItem['item_status'] === $newStatus) {
                    $pdo->rollBack();
                    $errors[] = 'Item #' . $itemId . ' is already marked as ' . $newStatus . '.';
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE LOST_FOUND_ITEM
                        SET LOST_FOUND_ITEM.item_status = :item_status
                        WHERE LOST_FOUND_ITEM.item_id = :item_id
                    ");
                    $stmt->execute([
                        ':item_status' => $newStatus,
                        ':item_id' => $itemId,
                    ]);

                    $pdo->commit();
                    rotate_csrf_token();
                    $_SESSION['lost_found_success'] = 'Item #' . $itemId . ' status updated to ' . $newStatus . '.';
                    header('Location: lost_found.php');
                    exit;
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $sqlState = (string) ($e->errorInfo[0] ?? '');
                $driverCode = (int) ($e->errorInfo[1] ?? 0);

                if ($sqlState === '40001' || $driverCode === 1213 || $driverCode === 1205) {
                    $errors[] = 'Another staff member is updating this item right now. Please try again.';
                } else {
                    error_log('Lost & Found update error: ' . $e->getMessage());
                    $errors[] = 'Unable to update item status right now. Please try again.';
                }
            }
        }
    } elseif ($action === 'delete') {
        $itemIdInput = trim((string) ($_POST['item_id'] ?? ''));

        if (!$canManage) {
            http_response_code(403);
            $errors[] = 'Only SIC Staff or Admin accounts can delete items.';
        } elseif ($itemIdInput === '' || !ctype_digit($itemIdInput) || (int) $itemIdInput <= 0) {
            $errors[] = 'Please select a valid item.';
        } else {
            $itemId = (int) $itemIdInput;

            try {
                $pdo->beginTransaction();

                // Lock this row so double-clicking Delete or racing with Update
                // is handled strictly one request at a time.
                $lockStmt = $pdo->prepare("
                    SELECT LOST_FOUND_ITEM.item_id
                    FROM LOST_FOUND_ITEM
                    WHERE LOST_FOUND_ITEM.item_id = :item_id
                    FOR UPDATE
                ");
                $lockStmt->execute([':item_id' => $itemId]);
                $lockedItem = $lockStmt->fetch();

                if ($lockedItem === false) {
                    $pdo->rollBack();
                    $errors[] = 'Item #' . $itemId . ' was already deleted.';
                } else {
                    $stmt = $pdo->prepare("
                        DELETE FROM LOST_FOUND_ITEM
                        WHERE LOST_FOUND_ITEM.item_id = :item_id
                    ");
                    $stmt->execute([':item_id' => $itemId]);

                    if ($stmt->rowCount() !== 1) {
                        $pdo->rollBack();
                        $errors[] = 'Item #' . $itemId . ' was already deleted.';
                    } else {
                        $pdo->commit();
                        rotate_csrf_token();
                        $_SESSION['lost_found_success'] = 'Item #' . $itemId . ' deleted.';
                        header('Location: lost_found.php');
                        exit;
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $sqlState = (string) ($e->errorInfo[0] ?? '');
                $driverCode = (int) ($e->errorInfo[1] ?? 0);

                if ($sqlState === '40001' || $driverCode === 1213 || $driverCode === 1205) {
                    $errors[] = 'Another staff member is updating this item right now. Please try again.';
                } else {
                    error_log('Lost & Found delete error: ' . $e->getMessage());
                    $errors[] = 'Unable to delete this item right now. Please try again.';
                }
            }
        }
    } else {
        $errors[] = 'Invalid action.';
    }
}

$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
if ($statusFilter !== '' && !in_array($statusFilter, $validStatuses, true)) {
    $statusFilter = '';
}
$isSearchSubmitted = isset($_GET['search']) || isset($_GET['status']);
$searchLike = '%' . $search . '%';

$stmt = $pdo->prepare("
    SELECT COUNT(*) AS total_items
    FROM LOST_FOUND_ITEM
");
$stmt->execute();
$totalItems = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("
    SELECT COUNT(*) AS lost_items
    FROM LOST_FOUND_ITEM
    WHERE LOST_FOUND_ITEM.item_status = 'Lost'
");
$stmt->execute();
$lostItems = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("
    SELECT COUNT(*) AS found_items
    FROM LOST_FOUND_ITEM
    WHERE LOST_FOUND_ITEM.item_status = 'Found'
");
$stmt->execute();
$foundItems = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("
    SELECT COUNT(*) AS claimed_items
    FROM LOST_FOUND_ITEM
    WHERE LOST_FOUND_ITEM.item_status = 'Claimed'
");
$stmt->execute();
$claimedItems = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("
    SELECT LOST_FOUND_ITEM.item_id,
        LOST_FOUND_ITEM.item_name,
        LOST_FOUND_ITEM.description,
        LOST_FOUND_ITEM.location,
        LOST_FOUND_ITEM.reported_date,
        LOST_FOUND_ITEM.item_status,
        `USER`.name AS staff_name
    FROM LOST_FOUND_ITEM
    INNER JOIN `USER` ON `USER`.user_id = LOST_FOUND_ITEM.staff_id
    WHERE (:status_filter = '' OR LOST_FOUND_ITEM.item_status = :status_val)
        AND (
            :search_empty = ''
            OR LOWER(LOST_FOUND_ITEM.item_name) LIKE LOWER(:search_name)
            OR LOWER(LOST_FOUND_ITEM.location) LIKE LOWER(:search_location)
            OR LOWER(LOST_FOUND_ITEM.description) LIKE LOWER(:search_description)
        )
    ORDER BY LOST_FOUND_ITEM.reported_date DESC, LOST_FOUND_ITEM.item_id DESC
");
$stmt->execute([
    ':status_filter' => $statusFilter,
    ':status_val' => $statusFilter,
    ':search_empty' => $search,
    ':search_name' => $searchLike,
    ':search_location' => $searchLike,
    ':search_description' => $searchLike,
]);
$items = $stmt->fetchAll();

$csrfToken = csrf_token();
$pageTitle = 'Lost & Found';
$extraCss = 'assets/css/dashboard.css';
require __DIR__ . '/includes/header.php';
?>

<h1 class="page-heading">Lost &amp; Found</h1>

<?php if ($successMessage !== ''): ?>
<div class="alert-success" role="status">
    <?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?>
</div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
<div class="alert-error" role="alert">
<?php foreach ($errors as $error): ?>
    <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<div class="stats-grid">
    <div class="card stat-card">
        <span class="stat-label">Total Items</span>
        <span class="stat-value"><?= $totalItems ?></span>
    </div>
    <div class="card stat-card stat-pending">
        <span class="stat-label">Lost</span>
        <span class="stat-value"><?= $lostItems ?></span>
    </div>
    <div class="card stat-card stat-processing">
        <span class="stat-label">Found</span>
        <span class="stat-value"><?= $foundItems ?></span>
    </div>
    <div class="card stat-card stat-solved">
        <span class="stat-label">Claimed</span>
        <span class="stat-value"><?= $claimedItems ?></span>
    </div>
</div>

<section class="card dashboard-section">
    <h2 class="section-title">Search Items</h2>
    <form method="get" action="lost_found.php#items">
        <div class="dashboard-columns">
            <div class="form-group">
                <label for="search">Item Name, Location, or Description</label>
                <input type="text" id="search" name="search" class="form-input" placeholder="e.g. Calculator or Library" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label for="status">Status</label>
                <select id="status" name="status" class="form-input">
                    <option value=""<?= $statusFilter === '' ? ' selected' : '' ?>>All Statuses</option>
<?php foreach ($validStatuses as $statusOption): ?>
                    <option value="<?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>"<?= $statusFilter === $statusOption ? ' selected' : '' ?>>
                        <?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>
                    </option>
<?php endforeach; ?>
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Filter Items</button>
        <a href="lost_found.php" class="btn">Reset</a>
<?php if ($canReportMissing || $canAdd): ?>
        <a href="#report-missing" class="btn">Report Missing</a>
<?php endif; ?>
    </form>
</section>

<section id="items" class="card dashboard-section">
    <h2 class="section-title">Lost &amp; Found Items</h2>
<?php if ($isSearchSubmitted): ?>
    <div class="alert-success" role="status">
        Found <?= count($items) ?> item(s)<?= $search !== '' ? ' matching "' . htmlspecialchars($search, ENT_QUOTES, 'UTF-8') . '"' : '' ?><?= $statusFilter !== '' ? ' with status ' . htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') : '' ?>.
    </div>
<?php endif; ?>
<?php if (empty($items)): ?>
    <p class="empty-message">No lost or found items match your filter.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Item</th>
                    <th>Description</th>
                    <th>Location</th>
                    <th>Reported Date</th>
                    <th>Status</th>
                    <th>Reported By</th>
<?php if ($canManage): ?>
                    <th>Action</th>
<?php endif; ?>
                </tr>
            </thead>
            <tbody>
<?php foreach ($items as $item): ?>
<?php
    $status = (string) $item['item_status'];
    if ($status === 'Lost') {
        $badgeClass = 'badge-pending';
    } elseif ($status === 'Claimed') {
        $badgeClass = 'badge-solved';
    } else {
        $badgeClass = 'badge-processing';
    }

    $displayDescription = (string) $item['description'];
    $reportedBy = (string) $item['staff_name'];
    if (preg_match('/\s*\(Reported missing by ([^)]+)\)$/', $displayDescription, $reporterMatch) === 1) {
        $reportedBy = trim($reporterMatch[1]);
        $displayDescription = trim((string) preg_replace('/\s*\(Reported missing by [^)]+\)$/', '', $displayDescription));
    }
?>
                <tr>
                    <td>#<?= (int) $item['item_id'] ?></td>
                    <td><?= htmlspecialchars((string) $item['item_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($displayDescription, ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars((string) $item['location'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars((string) $item['reported_date'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td>
                        <span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?></span>
                    </td>
                    <td><?= htmlspecialchars($reportedBy, ENT_QUOTES, 'UTF-8') ?></td>
<?php if ($canManage): ?>
                    <td>
                        <form method="post" action="lost_found.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="update_status">
                            <input type="hidden" name="item_id" value="<?= (int) $item['item_id'] ?>">
                            <select name="item_status" class="form-input">
<?php foreach ($validStatuses as $statusOption): ?>
                                <option value="<?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>"<?= $status === $statusOption ? ' selected' : '' ?>>
                                    <?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>
                                </option>
<?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn btn-primary">Update</button>
                        </form>
                        <form method="post" action="lost_found.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="item_id" value="<?= (int) $item['item_id'] ?>">
                            <button type="submit" class="btn">Delete</button>
                        </form>
                    </td>
<?php endif; ?>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>

<?php if ($canAdd): ?>
<section id="report-missing" class="card dashboard-section">
    <h2 class="section-title">Report Lost or Found Item</h2>
    <form method="post" action="lost_found.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="add">
        <div class="dashboard-columns">
            <div>
                <div class="form-group">
                    <label for="item_name">Item Name</label>
                    <input type="text" id="item_name" name="item_name" class="form-input" maxlength="100" required placeholder="e.g. Black Calculator" value="<?= htmlspecialchars($formName, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="location">Location</label>
                    <input type="text" id="location" name="location" class="form-input" maxlength="100" required placeholder="e.g. UB20301 or Library" value="<?= htmlspecialchars($formLocation, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="reported_date">Reported Date</label>
                    <input type="date" id="reported_date" name="reported_date" class="form-input" required max="<?= htmlspecialchars($todayDate, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($formDate, ENT_QUOTES, 'UTF-8') ?>">
                </div>
            </div>
            <div>
                <div class="form-group">
                    <label for="item_status">Status</label>
                    <select id="item_status" name="item_status" class="form-input">
<?php foreach ($validStatuses as $statusOption): ?>
                        <option value="<?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>"<?= $formStatus === $statusOption ? ' selected' : '' ?>>
                            <?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>
                        </option>
<?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" class="form-input" rows="4" maxlength="2000" required placeholder="Color, brand, identifying marks..."><?= htmlspecialchars($formDescription, ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Add Item</button>
    </form>
</section>
<?php elseif ($canReportMissing): ?>
<section id="report-missing" class="card dashboard-section">
    <h2 class="section-title">Report Missing Item</h2>
    <form method="post" action="lost_found.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="report_missing">
        <div class="dashboard-columns">
            <div>
                <div class="form-group">
                    <label for="item_name">Item Name</label>
                    <input type="text" id="item_name" name="item_name" class="form-input" maxlength="100" required placeholder="e.g. Black Calculator" value="<?= htmlspecialchars($formName, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="location">Last Seen Location</label>
                    <input type="text" id="location" name="location" class="form-input" maxlength="100" required placeholder="e.g. UB20301 or Library" value="<?= htmlspecialchars($formLocation, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="reported_date">Date Lost</label>
                    <input type="date" id="reported_date" name="reported_date" class="form-input" required max="<?= htmlspecialchars($todayDate, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($formDate, ENT_QUOTES, 'UTF-8') ?>">
                </div>
            </div>
            <div>
                <div class="form-group">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" class="form-input" rows="5" maxlength="1800" required placeholder="Color, brand, identifying marks..."><?= htmlspecialchars($formDescription, ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Report Missing</button>
    </form>
</section>
<?php elseif ($isAdmin): ?>
<section class="card dashboard-section">
    <p class="empty-message">Admin accounts can update status or delete items above. Adding a new item requires a SIC Staff account.</p>
</section>
<?php endif; ?>

<?php
require __DIR__ . '/includes/footer.php';
?>
