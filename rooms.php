<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth_check.php';

$auth = require_login();

require __DIR__ . '/config/db.php';

date_default_timezone_set('Asia/Dhaka');

$userId = (int) $auth['user_id'];
$role = (string) $auth['role'];
$isAdmin = !empty($auth['is_admin']);

$validDays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

$currentDay = date('l');
if (!in_array($currentDay, $validDays, true)) {
    $currentDay = 'Sunday';
}

$nowTimestamp = time();
$defaultStartTime = date('H:i', $nowTimestamp);
$oneHourLater = strtotime('+1 hour', $nowTimestamp);
if (date('Y-m-d', $oneHourLater) !== date('Y-m-d', $nowTimestamp)) {
    $defaultEndTime = '23:59';
    if ($defaultStartTime === '23:59') {
        $defaultStartTime = '23:00';
    }
} else {
    $defaultEndTime = date('H:i', $oneHourLater);
}

$selectedDay = $_GET['day'] ?? $currentDay;
$startTimeInput = trim((string) ($_GET['start_time'] ?? $defaultStartTime));
$endTimeInput = trim((string) ($_GET['end_time'] ?? $defaultEndTime));
$minCapacityInput = trim((string) ($_GET['min_capacity'] ?? ''));
$roomSearch = trim((string) ($_GET['search'] ?? ''));
$defaultScope = 'all';
$scope = $_GET['scope'] ?? $defaultScope;
$isSearchSubmitted = isset($_GET['day']) || isset($_GET['start_time']) || isset($_GET['end_time']) || isset($_GET['min_capacity']) || isset($_GET['search']) || isset($_GET['scope']);

$errors = [];

if (!in_array($selectedDay, $validDays, true)) {
    $errors[] = 'Please select a valid day of the week.';
    $selectedDay = $currentDay;
}

$normalizeTime = static function (string $timeValue): ?string {
    if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $timeValue) === 1) {
        return $timeValue . ':00';
    }
    if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/', $timeValue) === 1) {
        return $timeValue;
    }
    return null;
};

$startTimeSql = $normalizeTime($startTimeInput);
$endTimeSql = $normalizeTime($endTimeInput);

if ($startTimeSql === null || $endTimeSql === null) {
    $errors[] = 'Please enter valid start and end times in HH:MM format.';
} elseif ($endTimeSql <= $startTimeSql) {
    $errors[] = 'End time must be later than start time.';
}

$minCapacity = 0;
if ($minCapacityInput !== '') {
    if (ctype_digit($minCapacityInput)) {
        $minCapacity = (int) $minCapacityInput;
    } else {
        $errors[] = 'Minimum capacity must be a non-negative whole number.';
    }
}

if (!in_array($scope, ['accessible', 'all'], true)) {
    $scope = $defaultScope;
}

$includeAll = ($scope === 'all' || $role === 'SIC_STAFF') ? 1 : 0;
$roomSearchLike = '%' . $roomSearch . '%';

$summaryStats = [
    'total_rooms' => 0,
    'empty_rooms' => 0,
    'accessible_empty_rooms' => 0,
    'occupied_rooms' => 0,
];
$emptyRooms = [];
$scheduleRows = [];

if (empty($errors)) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS total_rooms,
            COALESCE(SUM(
                CASE
                    WHEN NOT EXISTS (
                        SELECT 1
                        FROM CLASS_SCHEDULE
                        WHERE CLASS_SCHEDULE.room_id = ROOM.room_id
                            AND CLASS_SCHEDULE.day_of_week = :day_empty
                            AND CLASS_SCHEDULE.start_time < :end_empty
                            AND CLASS_SCHEDULE.end_time > :start_empty
                    ) THEN 1
                    ELSE 0
                END
            ), 0) AS empty_rooms,
            COALESCE(SUM(
                CASE
                    WHEN (
                        EXISTS (
                            SELECT 1
                            FROM CAN_ACCESS
                            WHERE CAN_ACCESS.room_id = ROOM.room_id
                                AND (:role_access = 'SIC_STAFF' OR CAN_ACCESS.student_id = :uid_access)
                        )
                    ) AND NOT EXISTS (
                        SELECT 1
                        FROM CLASS_SCHEDULE
                        WHERE CLASS_SCHEDULE.room_id = ROOM.room_id
                            AND CLASS_SCHEDULE.day_of_week = :day_accessible
                            AND CLASS_SCHEDULE.start_time < :end_accessible
                            AND CLASS_SCHEDULE.end_time > :start_accessible
                    ) THEN 1
                    ELSE 0
                END
            ), 0) AS accessible_empty_rooms,
            COALESCE(SUM(
                CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM CLASS_SCHEDULE
                        WHERE CLASS_SCHEDULE.room_id = ROOM.room_id
                            AND CLASS_SCHEDULE.day_of_week = :day_occupied
                            AND CLASS_SCHEDULE.start_time < :end_occupied
                            AND CLASS_SCHEDULE.end_time > :start_occupied
                    ) THEN 1
                    ELSE 0
                END
            ), 0) AS occupied_rooms
        FROM ROOM
    ");
    $stmt->execute([
        ':day_empty' => $selectedDay,
        ':end_empty' => $endTimeSql,
        ':start_empty' => $startTimeSql,
        ':role_access' => $role,
        ':uid_access' => $userId,
        ':day_accessible' => $selectedDay,
        ':end_accessible' => $endTimeSql,
        ':start_accessible' => $startTimeSql,
        ':day_occupied' => $selectedDay,
        ':end_occupied' => $endTimeSql,
        ':start_occupied' => $startTimeSql,
    ]);
    $summaryStats = $stmt->fetch() ?: $summaryStats;

    $stmt = $pdo->prepare("
        SELECT ROOM.room_id,
            ROOM.capacity,
            CASE WHEN user_access.student_id IS NOT NULL THEN 1 ELSE 0 END AS has_access,
            (
                SELECT MIN(next_schedule.start_time)
                FROM CLASS_SCHEDULE AS next_schedule
                WHERE next_schedule.room_id = ROOM.room_id
                    AND next_schedule.day_of_week = :day_next
                    AND next_schedule.start_time >= :end_next
            ) AS next_class_start,
            (
                SELECT COUNT(*)
                FROM CLASS_SCHEDULE AS day_schedule
                WHERE day_schedule.room_id = ROOM.room_id
                    AND day_schedule.day_of_week = :day_count
            ) AS classes_today
        FROM ROOM
        LEFT JOIN CAN_ACCESS AS user_access
            ON user_access.room_id = ROOM.room_id
            AND user_access.student_id = :uid
        WHERE (:include_all = 1 OR user_access.student_id IS NOT NULL)
            AND (:min_capacity = 0 OR ROOM.capacity >= :min_capacity_val)
            AND (:room_search = '' OR ROOM.room_id LIKE :room_search_like)
            AND NOT EXISTS (
                SELECT 1
                FROM CLASS_SCHEDULE
                WHERE CLASS_SCHEDULE.room_id = ROOM.room_id
                    AND CLASS_SCHEDULE.day_of_week = :day_of_week
                    AND CLASS_SCHEDULE.start_time < :end_time
                    AND CLASS_SCHEDULE.end_time > :start_time
            )
        ORDER BY has_access DESC, ROOM.room_id ASC
    ");
    $stmt->execute([
        ':day_next' => $selectedDay,
        ':end_next' => $endTimeSql,
        ':day_count' => $selectedDay,
        ':uid' => $userId,
        ':include_all' => $includeAll,
        ':min_capacity' => $minCapacity,
        ':min_capacity_val' => $minCapacity,
        ':room_search' => $roomSearch,
        ':room_search_like' => $roomSearchLike,
        ':day_of_week' => $selectedDay,
        ':end_time' => $endTimeSql,
        ':start_time' => $startTimeSql,
    ]);
    $emptyRooms = $stmt->fetchAll();

    if ($role === 'SIC_STAFF') {
        $stmt = $pdo->prepare("
            SELECT ROOM.room_id,
                ROOM.capacity,
                CLASS_SCHEDULE.day_of_week,
                CLASS_SCHEDULE.start_time,
                CLASS_SCHEDULE.end_time,
                CLASS_SCHEDULE.source,
                CASE
                    WHEN CLASS_SCHEDULE.start_time < :end_overlap
                        AND CLASS_SCHEDULE.end_time > :start_overlap THEN 1
                    ELSE 0
                END AS overlaps_slot
            FROM CLASS_SCHEDULE
            JOIN ROOM ON ROOM.room_id = CLASS_SCHEDULE.room_id
            WHERE CLASS_SCHEDULE.day_of_week = :day_of_week
                AND (:min_capacity = 0 OR ROOM.capacity >= :min_capacity_val)
                AND (:room_search = '' OR ROOM.room_id LIKE :room_search_like)
            ORDER BY ROOM.room_id ASC, CLASS_SCHEDULE.start_time ASC
            LIMIT 50
        ");
        $stmt->execute([
            ':end_overlap' => $endTimeSql,
            ':start_overlap' => $startTimeSql,
            ':day_of_week' => $selectedDay,
            ':min_capacity' => $minCapacity,
            ':min_capacity_val' => $minCapacity,
            ':room_search' => $roomSearch,
            ':room_search_like' => $roomSearchLike,
        ]);
    } else {
        $stmt = $pdo->prepare("
            SELECT ROOM.room_id,
                ROOM.capacity,
                CLASS_SCHEDULE.day_of_week,
                CLASS_SCHEDULE.start_time,
                CLASS_SCHEDULE.end_time,
                CLASS_SCHEDULE.source,
                CASE
                    WHEN CLASS_SCHEDULE.start_time < :end_overlap
                        AND CLASS_SCHEDULE.end_time > :start_overlap THEN 1
                    ELSE 0
                END AS overlaps_slot
            FROM CLASS_SCHEDULE
            JOIN ROOM ON ROOM.room_id = CLASS_SCHEDULE.room_id
            JOIN CAN_ACCESS ON CAN_ACCESS.room_id = ROOM.room_id
            WHERE CAN_ACCESS.student_id = :uid
                AND CLASS_SCHEDULE.day_of_week = :day_of_week
                AND (:min_capacity = 0 OR ROOM.capacity >= :min_capacity_val)
                AND (:room_search = '' OR ROOM.room_id LIKE :room_search_like)
            ORDER BY ROOM.room_id ASC, CLASS_SCHEDULE.start_time ASC
        ");
        $stmt->execute([
            ':end_overlap' => $endTimeSql,
            ':start_overlap' => $startTimeSql,
            ':uid' => $userId,
            ':day_of_week' => $selectedDay,
            ':min_capacity' => $minCapacity,
            ':min_capacity_val' => $minCapacity,
            ':room_search' => $roomSearch,
            ':room_search_like' => $roomSearchLike,
        ]);
    }
    $scheduleRows = $stmt->fetchAll();
}

$formatTime = static function (string $timeStr): string {
    return date('g:i A', strtotime($timeStr));
};

$pageTitle = 'Empty Classrooms';
$extraCss = 'assets/css/dashboard.css';
require __DIR__ . '/includes/header.php';
?>

<h1 class="page-heading">Empty Classrooms</h1>

<div class="stats-grid">
    <div class="card stat-card">
        <span class="stat-label">Total Rooms</span>
        <span class="stat-value"><?= (int) $summaryStats['total_rooms'] ?></span>
    </div>
    <div class="card stat-card stat-solved">
        <span class="stat-label">Empty in Selected Slot</span>
        <span class="stat-value"><?= (int) $summaryStats['empty_rooms'] ?></span>
    </div>
    <div class="card stat-card stat-processing">
        <span class="stat-label"><?= $role === 'SIC_STAFF' ? 'Student-Accessible Empty' : 'Your Accessible Empty' ?></span>
        <span class="stat-value"><?= (int) $summaryStats['accessible_empty_rooms'] ?></span>
    </div>
    <div class="card stat-card stat-pending">
        <span class="stat-label">Occupied in Selected Slot</span>
        <span class="stat-value"><?= (int) $summaryStats['occupied_rooms'] ?></span>
    </div>
</div>

<section class="card dashboard-section">
    <h2 class="section-title">Find Empty Classrooms</h2>
<?php if (!empty($errors)): ?>
    <div class="alert-error">
<?php foreach ($errors as $error): ?>
        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
<?php endforeach; ?>
    </div>
<?php endif; ?>
    <form method="get" action="rooms.php#results">
        <div class="dashboard-columns">
            <div>
                <div class="form-group">
                    <label for="day">Day of Week</label>
                    <select id="day" name="day" class="form-input">
<?php foreach ($validDays as $dayOption): ?>
                        <option value="<?= htmlspecialchars($dayOption, ENT_QUOTES, 'UTF-8') ?>"<?= $dayOption === $selectedDay ? ' selected' : '' ?>>
                            <?= htmlspecialchars($dayOption, ENT_QUOTES, 'UTF-8') ?>
                        </option>
<?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label for="start_time">Start Time</label>
                    <input type="time" id="start_time" name="start_time" class="form-input" value="<?= htmlspecialchars(substr($startTimeInput, 0, 5), ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
                <div class="form-group">
                    <label for="end_time">End Time</label>
                    <input type="time" id="end_time" name="end_time" class="form-input" value="<?= htmlspecialchars(substr($endTimeInput, 0, 5), ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
            </div>
            <div>
                <div class="form-group">
                    <label for="min_capacity">Minimum Capacity</label>
                    <input type="number" id="min_capacity" name="min_capacity" class="form-input" min="0" step="1" placeholder="Any capacity" value="<?= htmlspecialchars($minCapacityInput, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="search">Room ID Filter</label>
                    <input type="text" id="search" name="search" class="form-input" placeholder="e.g. UB203 or 09B" value="<?= htmlspecialchars($roomSearch, ENT_QUOTES, 'UTF-8') ?>">
                </div>
<?php if ($role !== 'SIC_STAFF'): ?>
                <div class="form-group">
                    <label for="scope">Room Access Scope</label>
                    <select id="scope" name="scope" class="form-input">
                        <option value="all"<?= $scope === 'all' ? ' selected' : '' ?>>All Empty Rooms (Accessible First)</option>
                        <option value="accessible"<?= $scope === 'accessible' ? ' selected' : '' ?>>Only Rooms I Can Access</option>
                    </select>
                </div>
<?php endif; ?>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Search Empty Rooms</button>
        <a href="rooms.php" class="btn">Reset</a>
    </form>
</section>

<section id="results" class="card dashboard-section">
    <h2 class="section-title">
        Available Classrooms
<?php if ($startTimeSql !== null && $endTimeSql !== null && empty($errors)): ?>
        (<?= htmlspecialchars($selectedDay, ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($formatTime($startTimeSql), ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars($formatTime($endTimeSql), ENT_QUOTES, 'UTF-8') ?>)
<?php endif; ?>
    </h2>
<?php if ($isSearchSubmitted && empty($errors)): ?>
    <div class="alert-success">
        Found <?= count($emptyRooms) ?> empty classroom(s) for <?= htmlspecialchars($selectedDay, ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars($formatTime($startTimeSql), ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars($formatTime($endTimeSql), ENT_QUOTES, 'UTF-8') ?>.
    </div>
<?php endif; ?>
<?php if (!empty($errors)): ?>
    <p class="empty-message">Fix the filter errors above to view available classrooms.</p>
<?php elseif (empty($emptyRooms)): ?>
    <p class="empty-message">No empty classrooms match your selected day, time slot, and access filter.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Room ID</th>
                    <th>Capacity</th>
                    <th>Access</th>
                    <th>Availability Window</th>
                    <th>Classes on <?= htmlspecialchars($selectedDay, ENT_QUOTES, 'UTF-8') ?></th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($emptyRooms as $room): ?>
                <tr>
                    <td><?= htmlspecialchars((string) $room['room_id'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= (int) $room['capacity'] ?> seats</td>
                    <td>
<?php if ($isAdmin): ?>
                        <span class="badge badge-processing">Admin Access</span>
<?php elseif ($role === 'SIC_STAFF'): ?>
                        <span class="badge badge-processing">Staff Access</span>
<?php elseif ((int) $room['has_access'] === 1): ?>
                        <span class="badge badge-solved">Accessible</span>
<?php else: ?>
                        <span class="badge badge-pending">No Access</span>
<?php endif; ?>
                    </td>
                    <td>
<?php if ($room['next_class_start'] !== null): ?>
                        <span class="badge badge-ready">Free until <?= htmlspecialchars($formatTime((string) $room['next_class_start']), ENT_QUOTES, 'UTF-8') ?></span>
<?php else: ?>
                        <span class="badge badge-solved">Free rest of day</span>
<?php endif; ?>
                    </td>
                    <td><?= (int) $room['classes_today'] ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>

<section class="card dashboard-section">
    <h2 class="section-title">
        <?= $role === 'SIC_STAFF' ? 'Room Class Schedule' : 'Your Accessible Rooms Schedule' ?> (<?= htmlspecialchars($selectedDay, ENT_QUOTES, 'UTF-8') ?>)
    </h2>
<?php if (!empty($errors)): ?>
    <p class="empty-message">Fix the filter errors above to view class schedules.</p>
<?php elseif (empty($scheduleRows)): ?>
    <p class="empty-message">No scheduled classes found for the selected criteria on <?= htmlspecialchars($selectedDay, ENT_QUOTES, 'UTF-8') ?>.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Room ID</th>
                    <th>Capacity</th>
                    <th>Start Time</th>
                    <th>End Time</th>
                    <th>Source</th>
                    <th>Selected Slot Status</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($scheduleRows as $schedule): ?>
                <tr>
                    <td><?= htmlspecialchars((string) $schedule['room_id'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= (int) $schedule['capacity'] ?> seats</td>
                    <td><?= htmlspecialchars($formatTime((string) $schedule['start_time']), ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($formatTime((string) $schedule['end_time']), ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars((string) $schedule['source'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td>
<?php if ((int) $schedule['overlaps_slot'] === 1): ?>
                        <span class="badge badge-pending">Occupied in Slot</span>
<?php else: ?>
                        <span class="badge badge-solved">Other Time</span>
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
?>
