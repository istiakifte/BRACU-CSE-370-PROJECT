<?php
declare(strict_types=1);
// Canteen Menu & Ordering: view menu availability, place orders safely under concurrency, and cancel orders.

require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/includes/csrf.php';

$auth = require_login();

require __DIR__ . '/config/db.php';

date_default_timezone_set('Asia/Dhaka');

$userId = (int) $auth['user_id'];
$role = (string) $auth['role'];
$isAdmin = !empty($auth['is_admin']);
$canOrder = ($role === 'STUDENT' && !$isAdmin);

$errors = [];
$successMessage = '';

if (isset($_SESSION['canteen_flash_success']) && is_string($_SESSION['canteen_flash_success'])) {
    $successMessage = $_SESSION['canteen_flash_success'];
    unset($_SESSION['canteen_flash_success']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;
    $action = (string) ($_POST['action'] ?? 'order');
    $itemIdInput = trim((string) ($_POST['item_id'] ?? ''));
    $quantityInput = trim((string) ($_POST['quantity'] ?? ''));
    $orderIdInput = trim((string) ($_POST['order_id'] ?? ''));

    if (!verify_csrf_token($submittedToken)) {
        http_response_code(403);
        $errors[] = 'Invalid or expired form submission. Please refresh the page and try again.';
    } elseif (!$canOrder) {
        http_response_code(403);
        $errors[] = 'Only student accounts can manage canteen orders.';
    } elseif ($action === 'cancel') {
        if ($orderIdInput === '' || !ctype_digit($orderIdInput) || (int) $orderIdInput <= 0) {
            $errors[] = 'Please select a valid order to cancel.';
        } else {
            $orderId = (int) $orderIdInput;

            try {
                $lookupStmt = $pdo->prepare("
                    SELECT ORDERS.order_id,
                        ORDERS.item_id
                    FROM ORDERS
                    WHERE ORDERS.order_id = :order_id
                        AND ORDERS.student_id = :student_id
                ");
                $lookupStmt->execute([
                    ':order_id' => $orderId,
                    ':student_id' => $userId,
                ]);
                $orderLookup = $lookupStmt->fetch();

                if ($orderLookup === false) {
                    $errors[] = 'Order not found or already cancelled.';
                } else {
                    $itemId = (int) $orderLookup['item_id'];

                    $pdo->beginTransaction();

                    // Lock MENU_ITEM first (same lock order as placing an order)
                    // so concurrent order and cancel requests cannot deadlock.
                    $lockItemStmt = $pdo->prepare("
                        SELECT MENU_ITEM.item_id,
                            MENU_ITEM.item_name,
                            MENU_ITEM.quantity_available
                        FROM MENU_ITEM
                        WHERE MENU_ITEM.item_id = :item_id
                        FOR UPDATE
                    ");
                    $lockItemStmt->execute([':item_id' => $itemId]);
                    $lockedItem = $lockItemStmt->fetch();

                    // Re-read and lock the ORDERS row inside the transaction so
                    // double-clicking Cancel cannot restore stock twice.
                    $lockOrderStmt = $pdo->prepare("
                        SELECT ORDERS.order_id,
                            ORDERS.student_id,
                            ORDERS.item_id,
                            ORDERS.quantity
                        FROM ORDERS
                        WHERE ORDERS.order_id = :order_id
                            AND ORDERS.student_id = :student_id
                        FOR UPDATE
                    ");
                    $lockOrderStmt->execute([
                        ':order_id' => $orderId,
                        ':student_id' => $userId,
                    ]);
                    $lockedOrder = $lockOrderStmt->fetch();

                    if ($lockedItem === false || $lockedOrder === false) {
                        $pdo->rollBack();
                        $errors[] = 'Order not found or already cancelled.';
                    } else {
                        $cancelQuantity = (int) $lockedOrder['quantity'];
                        $itemName = (string) $lockedItem['item_name'];
                        $newStock = (int) $lockedItem['quantity_available'] + $cancelQuantity;

                        $deleteStmt = $pdo->prepare("
                            DELETE FROM ORDERS
                            WHERE ORDERS.order_id = :order_id
                                AND ORDERS.student_id = :student_id
                        ");
                        $deleteStmt->execute([
                            ':order_id' => $orderId,
                            ':student_id' => $userId,
                        ]);

                        if ($deleteStmt->rowCount() !== 1) {
                            $pdo->rollBack();
                            $errors[] = 'Order not found or already cancelled.';
                        } else {
                            // No DELETE trigger exists on ORDERS, so restore stock
                            // explicitly inside this same transaction.
                            $restoreStmt = $pdo->prepare("
                                UPDATE MENU_ITEM
                                SET MENU_ITEM.quantity_available = MENU_ITEM.quantity_available + :quantity
                                WHERE MENU_ITEM.item_id = :item_id
                            ");
                            $restoreStmt->execute([
                                ':quantity' => $cancelQuantity,
                                ':item_id' => $itemId,
                            ]);

                            $pdo->commit();
                            rotate_csrf_token();

                            $_SESSION['canteen_flash_success'] = sprintf(
                                'Order #%d cancelled! %d x %s returned to stock (%d available now).',
                                $orderId,
                                $cancelQuantity,
                                $itemName,
                                $newStock
                            );
                            header('Location: canteen.php');
                            exit;
                        }
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $sqlState = (string) ($e->errorInfo[0] ?? '');
                $driverCode = (int) ($e->errorInfo[1] ?? 0);

                if ($sqlState === '40001' || $driverCode === 1213 || $driverCode === 1205) {
                    $errors[] = 'This order is being processed right now. Please try again.';
                } else {
                    error_log('Canteen cancel order error: ' . $e->getMessage());
                    $errors[] = 'Unable to cancel your order right now. Please try again later.';
                }
            }
        }
    } elseif ($itemIdInput === '' || !ctype_digit($itemIdInput) || (int) $itemIdInput <= 0) {
        $errors[] = 'Please select a valid menu item.';
    } elseif ($quantityInput === '' || !ctype_digit($quantityInput) || (int) $quantityInput <= 0) {
        $errors[] = 'Quantity must be a whole number of at least 1.';
    } else {
        $itemId = (int) $itemIdInput;
        $quantity = (int) $quantityInput;

        try {
            $pdo->beginTransaction();

            // Pessimistic row-level lock on the target MENU_ITEM row.
            // Under InnoDB, SELECT ... FOR UPDATE performs a locking current read
            // (never a stale MVCC snapshot). If two or more students click "Order"
            // at the same time, the database processes them strictly one by one:
            // the first request acquires the lock, validates stock, inserts the order
            // (trigger decrements quantity_available), and COMMITs. Only then does
            // the next waiting request wake up and read the updated remaining stock.
            $lockStmt = $pdo->prepare("
                SELECT MENU_ITEM.item_id,
                    MENU_ITEM.item_name,
                    MENU_ITEM.price,
                    MENU_ITEM.quantity_available
                FROM MENU_ITEM
                WHERE MENU_ITEM.item_id = :item_id
                FOR UPDATE
            ");
            $lockStmt->execute([':item_id' => $itemId]);
            $lockedItem = $lockStmt->fetch();

            if ($lockedItem === false) {
                $pdo->rollBack();
                $errors[] = 'The selected menu item no longer exists.';
            } else {
                $availableStock = (int) $lockedItem['quantity_available'];
                $itemName = (string) $lockedItem['item_name'];
                $unitPrice = (float) $lockedItem['price'];

                if ($availableStock <= 0) {
                    $pdo->rollBack();
                    $errors[] = "Sorry, {$itemName} is out of stock. Another student ordered the last available item.";
                } elseif ($quantity > $availableStock) {
                    $pdo->rollBack();
                    $errors[] = "Sorry, only {$availableStock} of {$itemName} left in stock. Please lower your quantity.";
                } else {
                    // Do NOT manually UPDATE MENU_ITEM here: the database triggers
                    // trg_orders_before_insert and trg_orders_after_insert validate
                    // stock and decrement MENU_ITEM.quantity_available automatically
                    // inside this same transaction.
                    $insertStmt = $pdo->prepare("
                        INSERT INTO ORDERS (student_id, item_id, quantity)
                        VALUES (:student_id, :item_id, :quantity)
                    ");
                    $insertStmt->execute([
                        ':student_id' => $userId,
                        ':item_id' => $itemId,
                        ':quantity' => $quantity,
                    ]);

                    $orderId = (int) $pdo->lastInsertId();
                    $totalPrice = $unitPrice * $quantity;
                    $remainingStock = $availableStock - $quantity;

                    $pdo->commit();
                    rotate_csrf_token();

                    $_SESSION['canteen_flash_success'] = sprintf(
                        'Order #%d placed! %d x %s (Total: BDT %.2f). %d remaining in stock.',
                        $orderId,
                        $quantity,
                        $itemName,
                        $totalPrice,
                        $remainingStock
                    );
                    header('Location: canteen.php');
                    exit;
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $sqlState = (string) ($e->errorInfo[0] ?? '');
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            $driverMessage = (string) ($e->errorInfo[2] ?? '');

            if ($sqlState === '45000') {
                $errors[] = $driverMessage !== ''
                    ? $driverMessage
                    : 'Not enough stock is available for your order.';
            } elseif ($sqlState === '40001' || $driverCode === 1213 || $driverCode === 1205) {
                $errors[] = 'Another order for this item is being processed right now. Please try again.';
            } else {
                error_log('Canteen order error: ' . $e->getMessage());
                $errors[] = 'Unable to place your order right now. Please try again later.';
            }
        }
    }
}

$itemSearch = trim((string) ($_GET['search'] ?? ''));
$availabilityFilter = (string) ($_GET['availability'] ?? 'all');
if (!in_array($availabilityFilter, ['all', 'available'], true)) {
    $availabilityFilter = 'all';
}

$onlyAvailable = ($availabilityFilter === 'available') ? 1 : 0;
$itemSearchLike = '%' . $itemSearch . '%';

$stmt = $pdo->prepare("
    SELECT COUNT(*) AS total_items
    FROM MENU_ITEM
");
$stmt->execute();
$totalItems = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("
    SELECT COUNT(*) AS available_items
    FROM MENU_ITEM
    WHERE MENU_ITEM.quantity_available > 0
");
$stmt->execute();
$availableItems = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("
    SELECT COUNT(*) AS out_of_stock_items
    FROM MENU_ITEM
    WHERE MENU_ITEM.quantity_available = 0
");
$stmt->execute();
$outOfStockItems = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("
    SELECT COUNT(*) AS total_orders
    FROM ORDERS
    WHERE (:role_orders = 'SIC_STAFF' OR ORDERS.student_id = :uid_orders)
");
$stmt->execute([
    ':role_orders' => $role,
    ':uid_orders' => $userId,
]);
$totalOrders = (int) $stmt->fetchColumn();

$summaryStats = [
    'total_items' => $totalItems,
    'available_items' => $availableItems,
    'out_of_stock_items' => $outOfStockItems,
    'total_orders' => $totalOrders,
];

$stmt = $pdo->prepare("
    SELECT MENU_ITEM.item_id,
        MENU_ITEM.item_name,
        MENU_ITEM.price,
        MENU_ITEM.quantity_available,
        `USER`.name AS staff_name
    FROM MENU_ITEM
    LEFT JOIN `USER` ON `USER`.user_id = MENU_ITEM.staff_id
    WHERE (:item_search = '' OR LOWER(MENU_ITEM.item_name) LIKE LOWER(:item_search_like))
        AND (:only_available = 0 OR MENU_ITEM.quantity_available > 0)
    ORDER BY MENU_ITEM.quantity_available DESC, MENU_ITEM.item_name ASC
");
$stmt->execute([
    ':item_search' => $itemSearch,
    ':item_search_like' => $itemSearchLike,
    ':only_available' => $onlyAvailable,
]);
$menuItems = $stmt->fetchAll();

if ($role === 'SIC_STAFF' || $isAdmin) {
    $stmt = $pdo->prepare("
        SELECT ORDERS.order_id,
            ORDERS.quantity,
            ORDERS.order_time,
            MENU_ITEM.item_name,
            MENU_ITEM.price AS unit_price,
            ROUND(MENU_ITEM.price * ORDERS.quantity, 2) AS line_total,
            `USER`.name AS student_name,
            `USER`.bracu_id AS student_bracu_id
        FROM ORDERS
        INNER JOIN MENU_ITEM ON MENU_ITEM.item_id = ORDERS.item_id
        INNER JOIN `USER` ON `USER`.user_id = ORDERS.student_id
        ORDER BY ORDERS.order_time DESC, ORDERS.order_id DESC
        LIMIT 50
    ");
    $stmt->execute();
} else {
    $stmt = $pdo->prepare("
        SELECT ORDERS.order_id,
            ORDERS.quantity,
            ORDERS.order_time,
            MENU_ITEM.item_name,
            MENU_ITEM.price AS unit_price,
            ROUND(MENU_ITEM.price * ORDERS.quantity, 2) AS line_total
        FROM ORDERS
        INNER JOIN MENU_ITEM ON MENU_ITEM.item_id = ORDERS.item_id
        WHERE ORDERS.student_id = :uid
        ORDER BY ORDERS.order_time DESC, ORDERS.order_id DESC
        LIMIT 50
    ");
    $stmt->execute([':uid' => $userId]);
}
$recentOrders = $stmt->fetchAll();

$csrfToken = csrf_token();
$pageTitle = 'Canteen Menu';
$extraCss = 'assets/css/dashboard.css';
require __DIR__ . '/includes/header.php';
?>

<h1 class="page-heading">Canteen Menu</h1>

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
        <span class="stat-label">Total Menu Items</span>
        <span class="stat-value"><?= (int) $summaryStats['total_items'] ?></span>
    </div>
    <div class="card stat-card stat-solved">
        <span class="stat-label">Available Now</span>
        <span class="stat-value"><?= (int) $summaryStats['available_items'] ?></span>
    </div>
    <div class="card stat-card stat-pending">
        <span class="stat-label">Out of Stock</span>
        <span class="stat-value"><?= (int) $summaryStats['out_of_stock_items'] ?></span>
    </div>
    <div class="card stat-card stat-processing">
        <span class="stat-label"><?= ($role === 'SIC_STAFF' || $isAdmin) ? 'Total Orders' : 'Your Orders' ?></span>
        <span class="stat-value"><?= (int) $summaryStats['total_orders'] ?></span>
    </div>
</div>

<section class="card dashboard-section">
    <h2 class="section-title">Filter Menu</h2>
    <form method="get" action="canteen.php">
        <div class="dashboard-columns">
            <div class="form-group">
                <label for="search">Item Name</label>
                <input type="text" id="search" name="search" class="form-input" placeholder="e.g. Singara or Tea" value="<?= htmlspecialchars($itemSearch, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label for="availability">Availability</label>
                <select id="availability" name="availability" class="form-input">
                    <option value="all"<?= $availabilityFilter === 'all' ? ' selected' : '' ?>>All Items</option>
                    <option value="available"<?= $availabilityFilter === 'available' ? ' selected' : '' ?>>Available Only</option>
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Filter Menu</button>
        <a href="canteen.php" class="btn">Reset</a>
    </form>
</section>

<section class="card dashboard-section">
    <h2 class="section-title">Menu &amp; Ordering</h2>
<?php if (!$canOrder): ?>
    <p class="empty-message">You are signed in as <?= $isAdmin ? 'an Admin' : 'SIC Staff' ?>. Ordering is restricted to student accounts.</p>
<?php endif; ?>
<?php if (empty($menuItems)): ?>
    <p class="empty-message">No menu items match your filter.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Item</th>
                    <th>Price</th>
                    <th>Available Stock</th>
                    <th>Status</th>
<?php if ($canOrder): ?>
                    <th>Order</th>
<?php endif; ?>
                </tr>
            </thead>
            <tbody>
<?php foreach ($menuItems as $item): ?>
<?php $stock = (int) $item['quantity_available']; ?>
                <tr>
                    <td><?= htmlspecialchars((string) $item['item_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td>BDT <?= number_format((float) $item['price'], 2) ?></td>
                    <td><?= $stock ?></td>
                    <td>
<?php if ($stock === 0): ?>
                        <span class="badge badge-pending">Out of Stock</span>
<?php elseif ($stock <= 5): ?>
                        <span class="badge badge-processing">Low Stock</span>
<?php else: ?>
                        <span class="badge badge-solved">Available</span>
<?php endif; ?>
                    </td>
<?php if ($canOrder): ?>
                    <td>
<?php if ($stock > 0): ?>
                        <form method="post" action="canteen.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="order">
                            <input type="hidden" name="item_id" value="<?= (int) $item['item_id'] ?>">
                            <input type="number" name="quantity" class="form-input" min="1" max="<?= $stock ?>" step="1" value="1" required aria-label="Quantity for <?= htmlspecialchars((string) $item['item_name'], ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" class="btn btn-primary">Order</button>
                        </form>
<?php else: ?>
                        <span class="list-meta">Unavailable</span>
<?php endif; ?>
                    </td>
<?php endif; ?>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>

<section class="card dashboard-section">
    <h2 class="section-title"><?= ($role === 'SIC_STAFF' || $isAdmin) ? 'Recent Canteen Orders' : 'Your Order History' ?></h2>
<?php if (empty($recentOrders)): ?>
    <p class="empty-message">No orders found yet.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Order ID</th>
<?php if ($role === 'SIC_STAFF' || $isAdmin): ?>
                    <th>Student</th>
<?php endif; ?>
                    <th>Item</th>
                    <th>Quantity</th>
                    <th>Unit Price</th>
                    <th>Total</th>
                    <th>Order Time</th>
<?php if ($canOrder): ?>
                    <th>Action</th>
<?php endif; ?>
                </tr>
            </thead>
            <tbody>
<?php foreach ($recentOrders as $order): ?>
                <tr>
                    <td>#<?= (int) $order['order_id'] ?></td>
<?php if ($role === 'SIC_STAFF' || $isAdmin): ?>
                    <td><?= htmlspecialchars((string) $order['student_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars((string) $order['student_bracu_id'], ENT_QUOTES, 'UTF-8') ?>)</td>
<?php endif; ?>
                    <td><?= htmlspecialchars((string) $order['item_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= (int) $order['quantity'] ?></td>
                    <td>BDT <?= number_format((float) $order['unit_price'], 2) ?></td>
                    <td>BDT <?= number_format((float) $order['line_total'], 2) ?></td>
                    <td><?= htmlspecialchars((string) $order['order_time'], ENT_QUOTES, 'UTF-8') ?></td>
<?php if ($canOrder): ?>
                    <td>
                        <form method="post" action="canteen.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="cancel">
                            <input type="hidden" name="order_id" value="<?= (int) $order['order_id'] ?>">
                            <button type="submit" class="btn">Cancel</button>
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

<?php
require __DIR__ . '/includes/footer.php';
?>
