<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_check.php';

// Server-side admin-only guard: redirects logged-out users to login.php
// and returns 403 Forbidden for STUDENT and regular SIC_STAFF accounts.
require_login(['ADMIN']);

require __DIR__ . '/config/db.php';

const ALLOWED_TICKET_STATUSES = ['Pending', 'Processing', 'Solved'];

$error = '';
$statusFilter = trim((string) ($_GET['status'] ?? ''));

if ($statusFilter !== '' && !in_array($statusFilter, ALLOWED_TICKET_STATUSES, true)) {
    $error = 'Invalid ticket status filter. Showing counts for all statuses.';
    $statusFilter = '';
}

$totalTickets = 0;
$statusCounts = [
    'Pending' => 0,
    'Processing' => 0,
    'Solved' => 0,
];
$overallResolvedCount = 0;
$overallAvgHours = null;
$deptTicketRows = [];
$deptResolutionRows = [];

try {
    // 1. Ticket counts by status (read-only)
    $statusStmt = $pdo->query('
        SELECT status, COUNT(*) AS ticket_count
        FROM `TICKET`
        GROUP BY status
    ');
    foreach ($statusStmt->fetchAll() as $row) {
        $statusKey = (string) $row['status'];
        $count = (int) $row['ticket_count'];
        $totalTickets += $count;
        if (array_key_exists($statusKey, $statusCounts)) {
            $statusCounts[$statusKey] = $count;
        }
    }

    // 2. Overall average resolution time (only tickets where resolved_at IS NOT NULL)
    $overallAvgStmt = $pdo->query('
        SELECT COUNT(*) AS resolved_count,
               AVG(TIMESTAMPDIFF(SECOND, created_at, resolved_at)) / 3600 AS avg_resolution_hours
        FROM `TICKET`
        WHERE resolved_at IS NOT NULL
    ');
    $overallAvgRow = $overallAvgStmt->fetch();
    if ($overallAvgRow !== false) {
        $overallResolvedCount = (int) $overallAvgRow['resolved_count'];
        $overallAvgHours = $overallAvgRow['avg_resolution_hours'] !== null
            ? (float) $overallAvgRow['avg_resolution_hours']
            : null;
    }

    // 3. Total tickets per department (LEFT JOIN keeps departments with 0 tickets).
    // Placing the status filter in the ON clause (not WHERE) preserves 0-count departments.
    if ($statusFilter !== '') {
        $deptCountStmt = $pdo->prepare('
            SELECT d.dept_id,
                   d.dept_name,
                   COUNT(t.ticket_id) AS ticket_count
            FROM `DEPARTMENT` AS d
            LEFT JOIN `TICKET` AS t
                ON t.dept_id = d.dept_id
               AND t.status = :status_filter
            GROUP BY d.dept_id, d.dept_name
            ORDER BY ticket_count DESC, d.dept_name ASC
        ');
        $deptCountStmt->bindValue(':status_filter', $statusFilter, PDO::PARAM_STR);
        $deptCountStmt->execute();
    } else {
        $deptCountStmt = $pdo->query('
            SELECT d.dept_id,
                   d.dept_name,
                   COUNT(t.ticket_id) AS ticket_count
            FROM `DEPARTMENT` AS d
            LEFT JOIN `TICKET` AS t
                ON t.dept_id = d.dept_id
            GROUP BY d.dept_id, d.dept_name
            ORDER BY ticket_count DESC, d.dept_name ASC
        ');
    }
    $deptTicketRows = $deptCountStmt->fetchAll();

    // 4. Average resolution time per department (only resolved tickets)
    $deptResStmt = $pdo->query('
        SELECT d.dept_id,
               d.dept_name,
               COUNT(t.ticket_id) AS resolved_count,
               AVG(TIMESTAMPDIFF(SECOND, t.created_at, t.resolved_at)) / 3600 AS avg_resolution_hours
        FROM `DEPARTMENT` AS d
        LEFT JOIN `TICKET` AS t
            ON t.dept_id = d.dept_id
           AND t.resolved_at IS NOT NULL
        GROUP BY d.dept_id, d.dept_name
        ORDER BY d.dept_name ASC
    ');
    $deptResolutionRows = $deptResStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Admin analytics query error: ' . $e->getMessage());
    http_response_code(500);
    $error = 'Unable to load analytics data right now. Please try again later.';
}

$maxDeptTickets = 0;
$filteredTotal = 0;
foreach ($deptTicketRows as $row) {
    $c = (int) $row['ticket_count'];
    $filteredTotal += $c;
    if ($c > $maxDeptTickets) {
        $maxDeptTickets = $c;
    }
}

$formatHours = static function (?float $hours): string {
    if ($hours === null) {
        return 'No data';
    }
    return number_format($hours, 2) . ' hrs';
};

$pageTitle = 'Admin Analytics';
$extraCss = 'assets/css/dashboard.css';
require __DIR__ . '/includes/header.php';
?>

<h1 class="page-heading">Admin Analytics</h1>

<?php if ($error !== ''): ?>
    <div class="alert-error" role="alert">
        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<div class="stats-grid stats-grid-5">
    <div class="card stat-card">
        <span class="stat-label">Total Tickets</span>
        <span class="stat-value"><?= $totalTickets ?></span>
    </div>
    <div class="card stat-card stat-pending">
        <span class="stat-label">Pending</span>
        <span class="stat-value"><?= $statusCounts['Pending'] ?></span>
    </div>
    <div class="card stat-card stat-processing">
        <span class="stat-label">Processing</span>
        <span class="stat-value"><?= $statusCounts['Processing'] ?></span>
    </div>
    <div class="card stat-card stat-solved">
        <span class="stat-label">Solved</span>
        <span class="stat-value"><?= $statusCounts['Solved'] ?></span>
    </div>
    <div class="card stat-card stat-avg">
        <span class="stat-label">Avg Resolution Time</span>
        <span class="stat-value stat-value-sm"><?= htmlspecialchars($formatHours($overallAvgHours), ENT_QUOTES, 'UTF-8') ?></span>
    </div>
</div>

<section class="card dashboard-section">
    <h2 class="section-title">Filter Department Ticket Counts by Status</h2>
    <form method="get" action="admin_analytics.php" class="doc-filter-form">
        <div class="form-group doc-form-field">
            <label for="status">Ticket Status</label>
            <select id="status" name="status" class="form-input">
                <option value="">All Statuses</option>
<?php foreach (ALLOWED_TICKET_STATUSES as $statusOption): ?>
                <option value="<?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>"<?= $statusFilter === $statusOption ? ' selected' : '' ?>>
                    <?= htmlspecialchars($statusOption, ENT_QUOTES, 'UTF-8') ?>
                </option>
<?php endforeach; ?>
            </select>
        </div>
        <div class="doc-filter-actions">
            <button type="submit" class="btn btn-primary">Apply Filter</button>
            <a href="admin_analytics.php" class="btn">Reset</a>
        </div>
    </form>
</section>

<section class="card dashboard-section">
    <h2 class="section-title">
        Tickets per Department<?= $statusFilter !== '' ? ' (' . htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') . ')' : '' ?>
    </h2>
<?php if (empty($deptTicketRows)): ?>
    <p class="empty-message">No departments found.</p>
<?php else: ?>
    <div class="bar-chart" role="img" aria-label="Bar chart showing tickets per department">
<?php foreach ($deptTicketRows as $row): ?>
        <?php
            $deptName = (string) $row['dept_name'];
            $deptCount = (int) $row['ticket_count'];
            $barPercent = $maxDeptTickets > 0 ? round(($deptCount / $maxDeptTickets) * 100, 1) : 0;
        ?>
        <div class="bar-row">
            <div class="bar-label"><?= htmlspecialchars($deptName, ENT_QUOTES, 'UTF-8') ?></div>
            <div class="bar-track" aria-hidden="true">
                <div class="bar-fill" style="width: <?= $barPercent ?>%;"></div>
            </div>
            <div class="bar-value"><?= $deptCount ?></div>
        </div>
<?php endforeach; ?>
    </div>

    <div class="table-wrap analytics-table-gap">
        <table class="table">
            <thead>
                <tr>
                    <th>Department</th>
                    <th><?= $statusFilter !== '' ? htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') . ' Tickets' : 'Total Tickets' ?></th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($deptTicketRows as $row): ?>
                <tr>
                    <td><?= htmlspecialchars((string) $row['dept_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= (int) $row['ticket_count'] ?></td>
                </tr>
<?php endforeach; ?>
                <tr class="table-total-row">
                    <td><strong>Total</strong></td>
                    <td><strong><?= $filteredTotal ?></strong></td>
                </tr>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>

<div class="dashboard-columns">
    <section class="card dashboard-section">
        <h2 class="section-title">Average Resolution Time per Department</h2>
<?php if (empty($deptResolutionRows)): ?>
        <p class="empty-message">No departments found.</p>
<?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Department</th>
                        <th>Resolved Tickets</th>
                        <th>Avg Resolution Time</th>
                    </tr>
                </thead>
                <tbody>
<?php foreach ($deptResolutionRows as $row): ?>
                    <?php
                        $avgVal = $row['avg_resolution_hours'] !== null ? (float) $row['avg_resolution_hours'] : null;
                    ?>
                    <tr>
                        <td><?= htmlspecialchars((string) $row['dept_name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= (int) $row['resolved_count'] ?></td>
                        <td>
<?php if ($avgVal === null): ?>
                            <span class="list-meta">No data</span>
<?php else: ?>
                            <?= htmlspecialchars($formatHours($avgVal), ENT_QUOTES, 'UTF-8') ?>
<?php endif; ?>
                        </td>
                    </tr>
<?php endforeach; ?>
                    <tr class="table-total-row">
                        <td><strong>Overall</strong></td>
                        <td><strong><?= $overallResolvedCount ?></strong></td>
                        <td>
                            <strong>
                                <?= $overallAvgHours !== null
                                    ? htmlspecialchars($formatHours($overallAvgHours), ENT_QUOTES, 'UTF-8')
                                    : '<span class="list-meta">No data</span>' ?>
                            </strong>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
<?php endif; ?>
    </section>

    <section class="card dashboard-section">
        <h2 class="section-title">Ticket Counts by Status</h2>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Status</th>
                        <th>Ticket Count</th>
                    </tr>
                </thead>
                <tbody>
<?php foreach ($statusCounts as $statusLabel => $count): ?>
                    <tr>
                        <td>
                            <span class="badge badge-<?= htmlspecialchars(strtolower($statusLabel), ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </td>
                        <td><?= $count ?></td>
                    </tr>
<?php endforeach; ?>
                    <tr class="table-total-row">
                        <td><strong>Total</strong></td>
                        <td><strong><?= $totalTickets ?></strong></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php
require __DIR__ . '/includes/footer.php';
