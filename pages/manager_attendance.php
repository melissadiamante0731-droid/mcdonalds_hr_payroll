<?php
require_once __DIR__ . '/../includes/auth.php';

global $pdo;

date_default_timezone_set('Asia/Manila');

header('Cache-Control: private, no-store, max-age=0');

$user = require_login();

if (($user['role_name'] ?? '') !== 'department_manager') {
    http_response_code(403);
    exit('Access denied. Department Manager only.');
}

$departmentId = (int)($user['department_id'] ?? 0);
$userId = (int)$user['id'];

$departmentName = trim((string)($user['department_name'] ?? ''));
$today = date('Y-m-d');

$dateFrom = (string)($_GET['date_from'] ?? $today);
$dateTo = (string)($_GET['date_to'] ?? $today);

$search = trim((string)($_GET['search'] ?? ''));

function managerAttendanceValidDate(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

if (!managerAttendanceValidDate($dateFrom)) {
    $dateFrom = $today;
}

if (!managerAttendanceValidDate($dateTo)) {
    $dateTo = $today;
}

if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$records = [];
$error = '';
$notice = '';

$stats = [
    'total' => 0,
    'completed' => 0,
    'late' => 0,
    'clocked_in' => 0,
    'absent' => 0
];

$timezone = new DateTimeZone('Asia/Manila');
$now = new DateTimeImmutable('now', $timezone);

if ($departmentId <= 0) {

    $departmentName = 'Not Assigned';

    $notice = 'No department has been assigned to your account. Please contact the Administrator.';

} else {

    try {

        // GET DEPARTMENT NAME
        if ($departmentName === '') {

            $stmt = $pdo->prepare(
                'SELECT department_name
                 FROM departments
                 WHERE id = ?
                 LIMIT 1'
            );

            $stmt->execute([$departmentId]);

            $departmentName = (string)(
                $stmt->fetchColumn() ?: 'Assigned Department'
            );
        }

        // FIND MANAGER'S OWN EMPLOYEE RECORD
        $stmt = $pdo->prepare(
            'SELECT id
             FROM employees
             WHERE user_id = ?
               AND deleted_at IS NULL
             LIMIT 1'
        );

        $stmt->execute([$userId]);

        $ownEmployeeId = $stmt->fetchColumn();

        $ownEmployeeId = $ownEmployeeId !== false
            ? (int)$ownEmployeeId
            : null;

        // DEPARTMENT ATTENDANCE RECORDS
        $sql = "
            SELECT
                e.id AS employee_id,
                e.employee_code,
                e.full_name,
                p.position_name,

                s.id AS shift_id,
                s.shift_date,
                s.starts_at,
                s.ends_at,

                ar.time_in,
                ar.time_out

            FROM employee_shifts s

            INNER JOIN employees e
                ON e.id = s.employee_id

            LEFT JOIN positions p
                ON p.id = e.position_id

            LEFT JOIN attendance_records ar
                ON ar.shift_id = s.id

            WHERE e.department_id = ?
              AND e.deleted_at IS NULL
              AND e.employment_status = 'Active'
              AND s.shift_date BETWEEN ? AND ?
        ";

        $params = [
            $departmentId,
            $dateFrom,
            $dateTo
        ];

        // EXCLUDE MANAGER'S OWN EMPLOYEE PROFILE
        if ($ownEmployeeId !== null) {
            $sql .= ' AND e.id <> ? ';
            $params[] = $ownEmployeeId;
        }

        // OPTIONAL EMPLOYEE SEARCH
        if ($search !== '') {

            $sql .= "
                AND (
                    e.employee_code LIKE ?
                    OR e.full_name LIKE ?
                    OR p.position_name LIKE ?
                )
            ";

            $keyword = '%' . $search . '%';

            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
        }

        $sql .= "
            ORDER BY
                s.shift_date DESC,
                s.starts_at ASC,
                e.full_name ASC
            LIMIT 1000
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rawRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // PROCESS ATTENDANCE STATUS
        foreach ($rawRecords as $record) {

            $shiftDate = (string)$record['shift_date'];
            $startTime = (string)$record['starts_at'];
            $endTime = (string)$record['ends_at'];
            $shiftStartValue = preg_match('/^\d{2}:\d{2}(?::\d{2})?$/', $startTime)
                ? $shiftDate . ' ' . $startTime
                : $startTime;
            $shiftEndValue = preg_match('/^\d{2}:\d{2}(?::\d{2})?$/', $endTime)
                ? $shiftDate . ' ' . $endTime
                : $endTime;

            $shiftStart = new DateTimeImmutable(
                $shiftStartValue,
                $timezone
            );

            $shiftEnd = new DateTimeImmutable(
                $shiftEndValue,
                $timezone
            );

            // SUPPORT SHIFTS ENDING AFTER MIDNIGHT
            if ($shiftEnd <= $shiftStart) {
                $shiftEnd = $shiftEnd->modify('+1 day');
            }

            $timeIn = null;
            $timeOut = null;

            if (!empty($record['time_in'])) {
                $timeIn = new DateTimeImmutable(
                    (string)$record['time_in'],
                    $timezone
                );
            }

            if (!empty($record['time_out'])) {
                $timeOut = new DateTimeImmutable(
                    (string)$record['time_out'],
                    $timezone
                );
            }

            // DETERMINE ATTENDANCE STATUS
            if ($timeIn !== null && $timeOut !== null) {

                $status = 'Completed';

            } elseif ($timeIn !== null) {

                $status = $now > $shiftEnd
                    ? 'Missing Time Out'
                    : 'Clocked In';

            } elseif ($now > $shiftEnd) {

                $status = 'Possible Absence';

            } elseif ($now >= $shiftStart) {

                $status = 'Awaiting Time In';

            } else {

                $status = 'Scheduled';
            }

            // CALCULATE LATE MINUTES
            $lateMinutes = 0;

            if ($timeIn !== null && $timeIn > $shiftStart) {

                $lateMinutes = (int)floor(
                    ($timeIn->getTimestamp() -
                     $shiftStart->getTimestamp()) / 60
                );
            }

            // CALCULATE HOURS WORKED
            $hoursWorked = null;

            if (
                $timeIn !== null &&
                $timeOut !== null &&
                $timeOut > $timeIn
            ) {

                $hoursWorked = (
                    $timeOut->getTimestamp() -
                    $timeIn->getTimestamp()
                ) / 3600;
            }

            $undertimeMinutes = $timeOut !== null
                ? max(
                    0,
                    (int)floor(
                        ($shiftEnd->getTimestamp() -
                         $timeOut->getTimestamp()) / 60
                    )
                )
                : null;

            $record['status'] = $status;
            $record['late_minutes'] = $lateMinutes;
            $record['hours_worked'] = $hoursWorked;
            $record['undertime_minutes'] = $undertimeMinutes;

            $record['shift_start_display'] = $shiftStart;
            $record['shift_end_display'] = $shiftEnd;

            $records[] = $record;

            // STATISTICS
            $stats['total']++;

            if ($status === 'Completed') {
                $stats['completed']++;
            }

            if ($lateMinutes > 0) {
                $stats['late']++;
            }

            if (in_array($status, [
                'Clocked In',
                'Missing Time Out'
            ], true)) {
                $stats['clocked_in']++;
            }

            if ($status === 'Possible Absence') {
                $stats['absent']++;
            }
        }

    } catch (Throwable $e) {

        error_log(
            'Manager Attendance Monitoring: ' .
            $e->getMessage()
        );

        $error = 'Unable to load attendance records. Please check the database configuration.';
        $records = [];
    }
}

function managerAttendanceFormatTime(?DateTimeImmutable $time): string
{
    return $time
        ? $time->format('h:i A')
        : '—';
}

function managerAttendanceStatusClass(string $status): string
{
    switch ($status) {

        case 'Completed':
            return 'completed';

        case 'Clocked In':
            return 'clocked';

        case 'Missing Time Out':
            return 'missing';

        case 'Possible Absence':
            return 'absent';

        case 'Awaiting Time In':
            return 'awaiting';

        default:
            return 'scheduled';
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1">

<meta name="robots" content="noindex,nofollow">

<title>
    Attendance Monitoring | McDonald's HR &amp; Payroll
</title>

<link rel="stylesheet" href="../css/style.css">

<style>

.manager-attendance {

    --ma-red: #DA291C;
    --ma-dark-red: #B51F16;
    --ma-yellow: #FFC72C;
    --ma-charcoal: #252525;
    --ma-muted: #777777;
    --ma-border: #E8E8E8;

    color: #333333;
}

.manager-attendance * {
    box-sizing: border-box;
}

/* HEADER */

.ma-heading {
    margin: 25px 0 20px;
}

.ma-heading h1 {
    font-size: 28px;
    font-weight: 800;
    color: var(--ma-charcoal);
    margin: 0 0 7px;
}

.ma-muted {
    color: var(--ma-muted);
    font-size: 13px;
    line-height: 1.6;
}

.ma-department {
    display: inline-block;
    margin-top: 12px;
    padding: 8px 14px;
    border-radius: 30px;
    background: #FCEAE8;
    border: 1px solid #F3D0CC;
    color: var(--ma-dark-red);
    font-size: 12px;
    font-weight: 700;
}

/* STATISTICS */

.ma-stats {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 20px;
}

.ma-stat {
    background: #FFFFFF;
    border: 1px solid var(--ma-border);
    border-top: 3px solid var(--ma-red);
    border-radius: 11px;
    padding: 17px;
}

.ma-stat span {
    display: block;
    font-size: 12px;
    color: var(--ma-muted);
}

.ma-stat strong {
    display: block;
    color: var(--ma-red);
    font-size: 27px;
    font-weight: 800;
    margin-top: 7px;
}

/* PANELS */

.ma-panel {
    background: #FFFFFF;
    border: 1px solid var(--ma-border);
    border-radius: 12px;
    padding: 20px;
    margin-bottom: 18px;
    box-shadow: 0 2px 8px rgba(0,0,0,.025);
}

.ma-panel h2 {
    color: var(--ma-charcoal);
    font-size: 17px;
    font-weight: 800;
    margin: 0 0 7px;
}

/* FILTERS */

.ma-filters {
    display: flex;
    align-items: end;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 18px;
}

.ma-field {
    flex: 1;
    min-width: 150px;
}

.ma-field label {
    display: block;
    color: #555555;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 7px;
}

.ma-field input {
    width: 100%;
    min-height: 42px;
    padding: 10px 12px;
    border: 1px solid #DDDDDD;
    border-radius: 8px;
    font: inherit;
    font-size: 13px;
    background: #FFFFFF;
}

.ma-button {
    min-height: 42px;
    border: none;
    border-radius: 8px;
    padding: 10px 18px;
    background: var(--ma-red);
    color: #FFFFFF;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

.ma-button:hover {
    background: var(--ma-dark-red);
}

.ma-reset {
    background: #EEEEEE;
    color: #333333;
}

/* TABLE */

.ma-table-wrapper {
    width: 100%;
    overflow-x: auto;
    margin-top: 16px;
}

.ma-table {
    width: 100%;
    min-width: 1100px;
    border-collapse: collapse;
}

.ma-table th,
.ma-table td {
    padding: 13px 11px;
    border-bottom: 1px solid #EEEEEE;
    text-align: left;
    font-size: 12px;
    vertical-align: middle;
}

.ma-table th {
    background: #F6F6F6;
    color: var(--ma-charcoal);
    font-weight: 800;
    white-space: nowrap;
}

.ma-table tbody tr:hover {
    background: #FFF9F8;
}

.ma-table td strong {
    color: var(--ma-charcoal);
}

/* STATUS BADGES */

.ma-status {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 30px;
    font-size: 10px;
    font-weight: 800;
    white-space: nowrap;
}

.ma-status.completed {
    background: #E9F5EC;
    color: #27633A;
}

.ma-status.clocked {
    background: #E7F0FC;
    color: #285B91;
}

.ma-status.missing {
    background: #FFF0DF;
    color: #925817;
}

.ma-status.absent {
    background: #FCEAE8;
    color: #B51F16;
}

.ma-status.awaiting {
    background: #F1EDFC;
    color: #634A91;
}

.ma-status.scheduled {
    background: #EEEEEE;
    color: #666666;
}

/* LATE */

.ma-late {
    color: var(--ma-dark-red);
    font-weight: 800;
}

.ma-on-time {
    color: #39804C;
    font-weight: 700;
}

/* ALERTS */

.ma-alert {
    padding: 14px 16px;
    border-radius: 9px;
    margin-bottom: 16px;
    font-size: 13px;
    line-height: 1.6;
}

.ma-alert.warning {
    background: #FFF4E6;
    border: 1px solid #EFDEC3;
    color: #795D35;
}

.ma-alert.error {
    background: #FCEAE8;
    border: 1px solid #F3D0CC;
    color: #B51F16;
}

/* EMPTY */

.ma-empty {
    text-align: center;
    padding: 35px 15px;
    color: var(--ma-muted);
    font-size: 13px;
}

.ma-empty strong {
    display: block;
    color: var(--ma-charcoal);
    font-size: 15px;
    margin-bottom: 7px;
}

/* FOOTNOTE */

.ma-footnote {
    font-size: 11px;
    color: var(--ma-muted);
    margin-top: 15px;
    line-height: 1.6;
}

/* RESPONSIVE */

@media (max-width: 1050px) {

    .ma-stats {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

}

@media (max-width: 650px) {

    .ma-stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .ma-heading h1 {
        font-size: 23px;
    }

    .ma-filters {
        flex-direction: column;
        align-items: stretch;
    }

    .ma-field {
        width: 100%;
    }

    .ma-button {
        width: 100%;
    }

    .ma-panel {
        padding: 14px;
    }

}

</style>

</head>

<body>

<div class="dashboard-layout">

    <?php require __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="dashboard-main manager-attendance">

        <!-- TOPBAR -->

        <header class="topbar">

            <div>
                <strong>McDonald's San Pedro Bayan</strong>

                <div class="ma-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                Department Manager
            </span>

        </header>

        <!-- PAGE HEADING -->

        <section class="ma-heading">

            <h1>Attendance Monitoring</h1>

            <p class="ma-muted">
                Monitor the attendance and working hours
                of employees in your assigned department.
            </p>

            <span class="ma-department">
                My Department: <?= escape($departmentName) ?>
            </span>

        </section>

        <?php if ($notice !== ''): ?>

            <div class="ma-alert warning">
                <?= escape($notice) ?>
            </div>

        <?php endif; ?>

        <?php if ($error !== ''): ?>

            <div class="ma-alert error">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <?php if ($departmentId > 0 && $error === ''): ?>

            <!-- ATTENDANCE STATISTICS -->

            <section class="ma-stats">

                <div class="ma-stat">
                    <span>Total Scheduled</span>
                    <strong><?= number_format($stats['total']) ?></strong>
                </div>

                <div class="ma-stat">
                    <span>Completed</span>
                    <strong><?= number_format($stats['completed']) ?></strong>
                </div>

                <div class="ma-stat">
                    <span>Late</span>
                    <strong><?= number_format($stats['late']) ?></strong>
                </div>

                <div class="ma-stat">
                    <span>Currently Clocked In</span>
                    <strong><?= number_format($stats['clocked_in']) ?></strong>
                </div>

                <div class="ma-stat">
                    <span>Possible Absence</span>
                    <strong><?= number_format($stats['absent']) ?></strong>
                </div>

            </section>

            <!-- FILTERS -->

            <section class="ma-panel">

                <h2>Attendance Records</h2>

                <p class="ma-muted">
                    Search and filter department attendance
                    by employee and shift date.
                </p>

                <form method="GET" class="ma-filters">

                    <div class="ma-field">

                        <label for="date_from">
                            From Date
                        </label>

                        <input
                            type="date"
                            name="date_from"
                            id="date_from"
                            value="<?= escape($dateFrom) ?>"
                            required
                        >

                    </div>

                    <div class="ma-field">

                        <label for="date_to">
                            To Date
                        </label>

                        <input
                            type="date"
                            name="date_to"
                            id="date_to"
                            value="<?= escape($dateTo) ?>"
                            required
                        >

                    </div>

                    <div class="ma-field">

                        <label for="search">
                            Employee Search
                        </label>

                        <input
                            type="search"
                            name="search"
                            id="search"
                            placeholder="Employee ID or name"
                            value="<?= escape($search) ?>"
                        >

                    </div>

                    <button type="submit" class="ma-button">
                        Apply Filters
                    </button>

                    <a
                        href="manager_attendance.php"
                        class="ma-button ma-reset"
                    >
                        Reset
                    </a>

                </form>

                <!-- ATTENDANCE TABLE -->

                <div class="ma-table-wrapper">

                    <table class="ma-table">

                        <thead>

                            <tr>
                                <th>Date</th>
                                <th>Employee ID</th>
                                <th>Employee Name</th>
                                <th>Position</th>
                                <th>Scheduled Shift</th>
                                <th>Time In</th>
                                <th>Time Out</th>
                                <th>Late</th>
                                <th>Hours Worked</th>
                                <th>Undertime</th>
                                <th>Status</th>
                            </tr>

                        </thead>

                        <tbody>

                            <?php foreach ($records as $record): ?>

                                <?php
                                $status = (string)$record['status'];

                                $statusClass =
                                    managerAttendanceStatusClass($status);

                                $worked = $record['hours_worked'];
                                ?>

                                <tr>

                                    <td>
                                        <?= escape(date(
                                            'M d, Y',
                                            strtotime($record['shift_date'])
                                        )) ?>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= escape($record['employee_code']) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?= escape($record['full_name']) ?>
                                    </td>

                                    <td>
                                        <?= escape(
                                            $record['position_name'] ?? 'Not Assigned'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= escape(
                                            $record['shift_start_display']->format('h:i A')
                                        ) ?>
                                        –
                                        <?= escape(
                                            $record['shift_end_display']->format('h:i A')
                                        ) ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo $record['time_in']
                                            ? escape(date(
                                                'h:i A',
                                                strtotime($record['time_in'])
                                            ))
                                            : '—';
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo $record['time_out']
                                            ? escape(date(
                                                'h:i A',
                                                strtotime($record['time_out'])
                                            ))
                                            : '—';
                                        ?>
                                    </td>

                                    <td>
                                        <?php if ($record['late_minutes'] > 0): ?>

                                            <span class="ma-late">
                                                <?= number_format(
                                                    $record['late_minutes']
                                                ) ?> min
                                            </span>

                                        <?php elseif ($record['time_in']): ?>

                                            <span class="ma-on-time">
                                                On Time
                                            </span>

                                        <?php else: ?>

                                            —

                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?= $worked !== null
                                            ? number_format($worked, 2) . ' hrs'
                                            : '—'
                                        ?>
                                    </td>

                                    <td>
                                        <?= $record['undertime_minutes'] !== null
                                            ? number_format($record['undertime_minutes']) . ' min'
                                            : '—'
                                        ?>
                                    </td>

                                    <td>
                                        <span class="ma-status <?= escape($statusClass) ?>">
                                            <?= escape($status) ?>
                                        </span>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            <?php if (!$records): ?>

                                <tr>
                                    <td colspan="11">

                                        <div class="ma-empty">

                                            <strong>
                                                No Attendance Records Found
                                            </strong>

                                            No scheduled employee shifts
                                            were found for the selected
                                            dates and department.

                                        </div>

                                    </td>
                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

                <p class="ma-footnote">
                    Attendance records are displayed for monitoring
                    purposes only. Official attendance corrections
                    and record management remain under HR authorization.
                    Possible Absence is an automatically determined
                    monitoring status, not a finalized disciplinary finding.
                </p>

            </section>

        <?php endif; ?>

    </main>

</div>

</body>

</html>