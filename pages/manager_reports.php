<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Department Manager Reports
|--------------------------------------------------------------------------
| Access: Department Manager only
| Scope: Assigned department only
| No salary or payroll information is exposed.
|--------------------------------------------------------------------------
*/

ini_set('log_errors', '1');
ini_set('display_errors', '0');
ini_set('error_log', __DIR__ . '/manager_reports_debug.log');

function mrEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function mrCount(PDO $pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return (int)$stmt->fetchColumn();
}

function mrDate(string $value, string $fallback): string
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);

    return $date && $date->format('Y-m-d') === $value
        ? $value
        : $fallback;
}

try {

    require_once __DIR__ . '/../includes/auth.php';

    $user = require_login();

    $role = (string)($user['role_name'] ?? '');

    if ($role !== 'department_manager') {
        http_response_code(403);
        exit('Access denied. Department Manager access only.');
    }

    require_once __DIR__ . '/../config/db.php';

    if (!isset($pdo) || !$pdo instanceof PDO) {
        throw new RuntimeException('Database connection is unavailable.');
    }

    /*
    |--------------------------------------------------------------------------
    | Date filters
    |--------------------------------------------------------------------------
    */

    $today = date('Y-m-d');
    $firstDay = date('Y-m-01');

    $startDate = mrDate(
        (string)($_GET['start_date'] ?? $firstDay),
        $firstDay
    );

    $endDate = mrDate(
        (string)($_GET['end_date'] ?? $today),
        $today
    );

    if ($startDate > $endDate) {
        [$startDate, $endDate] = [$endDate, $startDate];
    }

    /*
    |--------------------------------------------------------------------------
    | Department access
    |--------------------------------------------------------------------------
    */

    $departmentId = (int)($user['department_id'] ?? 0);

    if ($departmentId <= 0) {
        $stmt = $pdo->prepare(
            "SELECT department_id
             FROM employees
             WHERE user_id = ?
               AND deleted_at IS NULL
             LIMIT 1"
        );

        $stmt->execute([(int)$user['id']]);

        $departmentId = (int)$stmt->fetchColumn();
    }

    if ($departmentId <= 0) {
        http_response_code(403);
        exit(
            'Your account has no assigned department. ' .
            'Please contact the Administrator.'
        );
    }

    $stmt = $pdo->prepare(
        "SELECT department_name
         FROM departments
         WHERE id = ?
         LIMIT 1"
    );

    $stmt->execute([$departmentId]);

    $departmentName = (string)(
        $stmt->fetchColumn() ?: 'Assigned Department'
    );

    $employeeFilter = "
        e.department_id = ?
        AND e.deleted_at IS NULL
    ";

    $employeeParams = [$departmentId];
    $dateParams = [$startDate, $endDate];

    /*
    |--------------------------------------------------------------------------
    | Summary figures
    |--------------------------------------------------------------------------
    */

    $activeEmployees = mrCount(
        $pdo,
        "SELECT COUNT(*)
         FROM employees e
         WHERE $employeeFilter
           AND e.employment_status = 'Active'",
        $employeeParams
    );

    $totalShifts = mrCount(
        $pdo,
        "SELECT COUNT(*)
         FROM employee_shifts s
         INNER JOIN employees e
            ON e.id = s.employee_id
         WHERE $employeeFilter
           AND s.shift_date BETWEEN ? AND ?",
        array_merge($employeeParams, $dateParams)
    );

    $recordedAttendance = mrCount(
        $pdo,
        "SELECT COUNT(*)
         FROM attendance_records ar
         INNER JOIN employee_shifts s
            ON s.id = ar.shift_id
         INNER JOIN employees e
            ON e.id = s.employee_id
         WHERE $employeeFilter
           AND s.shift_date BETWEEN ? AND ?
           AND ar.time_in IS NOT NULL",
        array_merge($employeeParams, $dateParams)
    );

    $pendingLeave = mrCount(
        $pdo,
        "SELECT COUNT(*)
         FROM leave_requests lr
         INNER JOIN employees e
            ON e.id = lr.employee_id
         WHERE $employeeFilter
           AND lr.status = 'Pending'
           AND lr.deleted_at IS NULL
           AND lr.start_date <= ?
           AND lr.end_date >= ?",
        array_merge($employeeParams, [$endDate, $startDate])
    );

    $approvedLeave = mrCount(
        $pdo,
        "SELECT COUNT(*)
         FROM leave_requests lr
         INNER JOIN employees e
            ON e.id = lr.employee_id
         WHERE $employeeFilter
           AND lr.status = 'Approved'
           AND lr.deleted_at IS NULL
           AND lr.start_date <= ?
           AND lr.end_date >= ?",
        array_merge($employeeParams, [$endDate, $startDate])
    );

    $pendingOvertime = mrCount(
        $pdo,
        "SELECT COUNT(*)
         FROM overtime_requests ot
         INNER JOIN employees e
            ON e.id = ot.employee_id
         WHERE $employeeFilter
           AND ot.status = 'Pending'
           AND ot.deleted_at IS NULL
           AND ot.requested_date BETWEEN ? AND ?",
        array_merge($employeeParams, $dateParams)
    );

    $approvedOvertime = mrCount(
        $pdo,
        "SELECT COUNT(*)
         FROM overtime_requests ot
         INNER JOIN employees e
            ON e.id = ot.employee_id
         WHERE $employeeFilter
           AND ot.status = 'Approved'
           AND ot.deleted_at IS NULL
           AND ot.requested_date BETWEEN ? AND ?",
        array_merge($employeeParams, $dateParams)
    );

    $evaluationCount = mrCount(
        $pdo,
        "SELECT COUNT(*)
         FROM performance_evaluations pe
         INNER JOIN employees e
            ON e.id = pe.employee_id
         WHERE $employeeFilter
           AND pe.evaluation_date BETWEEN ? AND ?",
        array_merge($employeeParams, $dateParams)
    );

    $stmt = $pdo->prepare(
        "SELECT AVG(pe.average_rating)
         FROM performance_evaluations pe
         INNER JOIN employees e
            ON e.id = pe.employee_id
         WHERE $employeeFilter
           AND pe.evaluation_date BETWEEN ? AND ?"
    );

    $stmt->execute(
        array_merge($employeeParams, $dateParams)
    );

    $averageRating = (float)($stmt->fetchColumn() ?: 0);

    /*
    |--------------------------------------------------------------------------
    | Employee report
    |--------------------------------------------------------------------------
    */

    $employeeSql = "
        SELECT
            e.id,
            e.employee_code,
            e.full_name,
            p.position_name,

            (
                SELECT COUNT(*)
                FROM employee_shifts s
                WHERE s.employee_id = e.id
                  AND s.shift_date BETWEEN ? AND ?
            ) AS total_shifts,

            (
                SELECT COUNT(*)
                FROM attendance_records ar
                INNER JOIN employee_shifts s
                    ON s.id = ar.shift_id
                WHERE s.employee_id = e.id
                  AND s.shift_date BETWEEN ? AND ?
                  AND ar.time_in IS NOT NULL
            ) AS recorded_attendance,

            (
                SELECT COUNT(*)
                FROM leave_requests lr
                WHERE lr.employee_id = e.id
                  AND lr.deleted_at IS NULL
                  AND lr.start_date <= ?
                  AND lr.end_date >= ?
            ) AS leave_requests,

            (
                SELECT COUNT(*)
                FROM overtime_requests ot
                WHERE ot.employee_id = e.id
                  AND ot.deleted_at IS NULL
                  AND ot.requested_date BETWEEN ? AND ?
            ) AS overtime_requests,

            (
                SELECT AVG(pe.average_rating)
                FROM performance_evaluations pe
                WHERE pe.employee_id = e.id
                  AND pe.evaluation_date BETWEEN ? AND ?
            ) AS average_rating

        FROM employees e

        LEFT JOIN positions p
            ON p.id = e.position_id

        WHERE e.department_id = ?
          AND e.deleted_at IS NULL
          AND e.employment_status = 'Active'

        ORDER BY e.full_name ASC
    ";

    $employeeQueryParams = [
        $startDate,
        $endDate,

        $startDate,
        $endDate,

        $endDate,
        $startDate,

        $startDate,
        $endDate,

        $startDate,
        $endDate,

        $departmentId
    ];

    $stmt = $pdo->prepare($employeeSql);
    $stmt->execute($employeeQueryParams);

    $employeeRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
    |--------------------------------------------------------------------------
    | CSV export
    |--------------------------------------------------------------------------
    */

    if (($_GET['export'] ?? '') === 'csv') {

        $filename = 'department-report-' .
            date('Ymd-His') . '.csv';

        header('Content-Type: text/csv; charset=UTF-8');

        header(
            'Content-Disposition: attachment; filename="' .
            $filename . '"'
        );

        $output = fopen('php://output', 'w');

        if ($output === false) {
            throw new RuntimeException(
                'Unable to create CSV output.'
            );
        }

        fwrite($output, "\xEF\xBB\xBF");

        fputcsv($output, ['Department Report']);
        fputcsv($output, ['Department', $departmentName]);

        fputcsv(
            $output,
            ['Date Range', $startDate . ' to ' . $endDate]
        );

        fputcsv($output, []);

        fputcsv($output, [
            'Employee Code',
            'Employee Name',
            'Position',
            'Total Shifts',
            'Recorded Attendance',
            'Leave Requests',
            'Overtime Requests',
            'Average Performance Rating'
        ]);

        foreach ($employeeRows as $employee) {
            fputcsv($output, [
                $employee['employee_code'],
                $employee['full_name'],
                $employee['position_name'] ?? 'Not assigned',
                $employee['total_shifts'],
                $employee['recorded_attendance'],
                $employee['leave_requests'],
                $employee['overtime_requests'],
                $employee['average_rating'] !== null
                    ? number_format(
                        (float)$employee['average_rating'],
                        2
                    )
                    : 'No evaluation'
            ]);
        }

        fclose($output);
        exit;
    }

    $exportUrl = '?' . http_build_query([
        'start_date' => $startDate,
        'end_date' => $endDate,
        'export' => 'csv'
    ]);

    ?>

    <!DOCTYPE html>
    <html lang="en">

    <head>
        <meta charset="UTF-8">

        <meta
            name="viewport"
            content="width=device-width, initial-scale=1"
        >

        <title>
            Department Reports | McDonald's San Pedro Bayan
        </title>

        <link rel="stylesheet" href="../css/style.css">

        <style>
            .mr-content {
                padding: 26px;
                color: #252525;
            }

            .mr-header {
                display: flex;
                justify-content: space-between;
                align-items: center;
                flex-wrap: wrap;
                gap: 15px;
                margin-bottom: 22px;
            }

            .mr-header h1 {
                margin: 0 0 6px;
                font-size: 27px;
            }

            .mr-header p {
                margin: 0;
                color: #777;
            }

            .mr-department {
                display: inline-block;
                margin-top: 9px;
                padding: 6px 11px;
                border-radius: 20px;
                background: #fff1ef;
                color: #B51F16;
                font-size: 12px;
                font-weight: 700;
            }

            .mr-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                padding: 11px 16px;
                border: 0;
                border-radius: 8px;
                background: #DA291C;
                color: white;
                text-decoration: none;
                font-weight: 700;
                cursor: pointer;
            }

            .mr-btn:hover {
                background: #B51F16;
                color: white;
            }

            .mr-btn-yellow {
                background: #FFC72C;
                color: #252525;
            }

            .mr-btn-yellow:hover {
                background: #e9b51f;
                color: #252525;
            }

            .mr-filter,
            .mr-panel {
                background: #fff;
                border: 1px solid #e8e8e8;
                border-radius: 12px;
                padding: 20px;
                margin-bottom: 20px;
                box-shadow: 0 3px 12px rgba(0,0,0,.035);
            }

            .mr-filter-grid {
                display: flex;
                align-items: end;
                flex-wrap: wrap;
                gap: 14px;
            }

            .mr-field {
                display: flex;
                flex-direction: column;
                gap: 7px;
            }

            .mr-field label {
                font-size: 12px;
                font-weight: 700;
                color: #555;
            }

            .mr-field input {
                min-width: 180px;
                padding: 10px 12px;
                border: 1px solid #d8d8d8;
                border-radius: 7px;
                font: inherit;
            }

            .mr-stats {
                display: grid;
                grid-template-columns: repeat(4, minmax(0, 1fr));
                gap: 15px;
                margin-bottom: 22px;
            }

            .mr-stat {
                padding: 19px;
                border: 1px solid #e8e8e8;
                border-left: 4px solid #DA291C;
                border-radius: 10px;
                background: #fff;
            }

            .mr-stat:nth-child(2),
            .mr-stat:nth-child(6) {
                border-left-color: #FFC72C;
            }

            .mr-stat:nth-child(3),
            .mr-stat:nth-child(7) {
                border-left-color: #555;
            }

            .mr-stat span {
                display: block;
                color: #777;
                font-size: 12px;
                margin-bottom: 8px;
            }

            .mr-stat strong {
                display: block;
                font-size: 27px;
                color: #252525;
            }

            .mr-panel-heading {
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 10px;
                margin-bottom: 17px;
            }

            .mr-panel-heading h2 {
                margin: 0;
                font-size: 18px;
            }

            .mr-panel-heading p {
                margin: 5px 0 0;
                color: #777;
                font-size: 12px;
            }

            .mr-table-wrap {
                width: 100%;
                overflow-x: auto;
            }

            .mr-table {
                width: 100%;
                border-collapse: collapse;
                min-width: 780px;
            }

            .mr-table th {
                padding: 13px 12px;
                background: #252525;
                color: #fff;
                text-align: left;
                font-size: 12px;
                white-space: nowrap;
            }

            .mr-table td {
                padding: 13px 12px;
                border-bottom: 1px solid #eee;
                font-size: 13px;
            }

            .mr-table tbody tr:hover {
                background: #fff9e9;
            }

            .mr-muted {
                color: #888;
            }

            .mr-rating {
                font-weight: 700;
                color: #B51F16;
            }

            .mr-empty {
                padding: 28px;
                text-align: center;
                color: #777;
            }

            .mr-note {
                color: #777;
                font-size: 12px;
                margin-top: 13px;
            }

            @media (max-width: 1050px) {
                .mr-stats {
                    grid-template-columns: repeat(2, minmax(0, 1fr));
                }
            }

            @media (max-width: 600px) {
                .mr-content {
                    padding: 15px;
                }

                .mr-stats {
                    grid-template-columns: 1fr 1fr;
                    gap: 9px;
                }

                .mr-stat {
                    padding: 13px;
                }

                .mr-stat strong {
                    font-size: 22px;
                }

                .mr-field,
                .mr-field input {
                    width: 100%;
                }

                .mr-filter-grid .mr-btn {
                    width: 100%;
                }
            }

            @media print {
                .mr-filter,
                .mr-actions,
                .sidebar,
                .topbar {
                    display: none !important;
                }

                .mr-content {
                    padding: 0;
                }

                .mr-panel,
                .mr-stat {
                    box-shadow: none;
                    break-inside: avoid;
                }
            }
        </style>
    </head>

    <body>

    <div class="dashboard-layout">

        <?php require __DIR__ . '/../includes/sidebar.php'; ?>

        <main class="dashboard-main">

            <div class="mr-content">

                <header class="mr-header">

                    <div>
                        <h1>Department Reports</h1>

                        <p>
                            Workforce and department performance overview
                        </p>

                        <span class="mr-department">
                            <?= mrEscape($departmentName) ?>
                        </span>
                    </div>

                    <div
                        class="mr-actions"
                        style="display:flex;gap:10px;flex-wrap:wrap;"
                    >
                        <a
                            class="mr-btn mr-btn-yellow"
                            href="<?= mrEscape($exportUrl) ?>"
                        >
                            Export CSV
                        </a>

                        <button
                            class="mr-btn"
                            type="button"
                            onclick="window.print()"
                        >
                            Print Report
                        </button>
                    </div>

                </header>

                <section class="mr-filter">

                    <form method="GET" class="mr-filter-grid">

                        <div class="mr-field">
                            <label for="start_date">Start Date</label>

                            <input
                                type="date"
                                id="start_date"
                                name="start_date"
                                value="<?= mrEscape($startDate) ?>"
                                required
                            >
                        </div>

                        <div class="mr-field">
                            <label for="end_date">End Date</label>

                            <input
                                type="date"
                                id="end_date"
                                name="end_date"
                                value="<?= mrEscape($endDate) ?>"
                                required
                            >
                        </div>

                        <button type="submit" class="mr-btn">
                            Generate Report
                        </button>

                    </form>

                </section>

                <section class="mr-stats">

                    <article class="mr-stat">
                        <span>Active Employees</span>
                        <strong>
                            <?= number_format($activeEmployees) ?>
                        </strong>
                    </article>

                    <article class="mr-stat">
                        <span>Total Scheduled Shifts</span>
                        <strong>
                            <?= number_format($totalShifts) ?>
                        </strong>
                    </article>

                    <article class="mr-stat">
                        <span>Recorded Attendance</span>
                        <strong>
                            <?= number_format($recordedAttendance) ?>
                        </strong>
                    </article>

                    <article class="mr-stat">
                        <span>Pending Leave Requests</span>
                        <strong>
                            <?= number_format($pendingLeave) ?>
                        </strong>
                    </article>

                    <article class="mr-stat">
                        <span>Approved Leave Requests</span>
                        <strong>
                            <?= number_format($approvedLeave) ?>
                        </strong>
                    </article>

                    <article class="mr-stat">
                        <span>Pending Overtime Requests</span>
                        <strong>
                            <?= number_format($pendingOvertime) ?>
                        </strong>
                    </article>

                    <article class="mr-stat">
                        <span>Approved Overtime Requests</span>
                        <strong>
                            <?= number_format($approvedOvertime) ?>
                        </strong>
                    </article>

                    <article class="mr-stat">
                        <span>Performance Evaluations</span>
                        <strong>
                            <?= number_format($evaluationCount) ?>
                        </strong>
                    </article>

                </section>

                <section class="mr-panel">

                    <div class="mr-panel-heading">
                        <div>
                            <h2>Department Performance</h2>

                            <p>
                                Average rating from evaluations
                                within the selected period
                            </p>
                        </div>
                    </div>

                    <div
                        style="font-size:30px;font-weight:800;color:#B51F16;"
                    >
                        <?= $evaluationCount > 0
                            ? number_format($averageRating, 2) . ' / 5.00'
                            : 'No evaluations' ?>
                    </div>

                </section>

                <section class="mr-panel">

                    <div class="mr-panel-heading">
                        <div>
                            <h2>Employee Report</h2>

                            <p>
                                <?= mrEscape($departmentName) ?> ·

                                <?= mrEscape(
                                    date('M d, Y', strtotime($startDate))
                                ) ?>

                                to

                                <?= mrEscape(
                                    date('M d, Y', strtotime($endDate))
                                ) ?>
                            </p>
                        </div>
                    </div>

                    <div class="mr-table-wrap">

                        <table class="mr-table">

                            <thead>
                                <tr>
                                    <th>Employee Code</th>
                                    <th>Employee Name</th>
                                    <th>Position</th>
                                    <th>Shifts</th>
                                    <th>Attendance</th>
                                    <th>Leave Requests</th>
                                    <th>Overtime Requests</th>
                                    <th>Average Rating</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php if (!$employeeRows): ?>

                                <tr>
                                    <td colspan="8" class="mr-empty">
                                        No active employees found
                                        in this department.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($employeeRows as $employee): ?>

                                    <tr>

                                        <td>
                                            <?= mrEscape(
                                                $employee['employee_code']
                                            ) ?>
                                        </td>

                                        <td>
                                            <strong>
                                                <?= mrEscape(
                                                    $employee['full_name']
                                                ) ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <?= mrEscape(
                                                $employee['position_name']
                                                ?? 'Not assigned'
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= number_format(
                                                (int)$employee['total_shifts']
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= number_format(
                                                (int)$employee['recorded_attendance']
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= number_format(
                                                (int)$employee['leave_requests']
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= number_format(
                                                (int)$employee['overtime_requests']
                                            ) ?>
                                        </td>

                                        <td class="mr-rating">
                                            <?= $employee['average_rating'] !== null
                                                ? number_format(
                                                    (float)$employee['average_rating'],
                                                    2
                                                ) . ' / 5'
                                                : '<span class="mr-muted">No evaluation</span>' ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                    <p class="mr-note">
                        Attendance counts shifts with a recorded time-in.
                        Leave and overtime figures include all request
                        statuses. Salary and payroll amounts are not
                        displayed to Department Managers.
                    </p>

                </section>

            </div>

        </main>

    </div>

    <script>
    document.getElementById('sidebarToggle')?.addEventListener(
        'click',
        function () {
            document.body.classList.toggle('collapsed');
        }
    );
    </script>

    <?php
    $widget = __DIR__ . '/../includes/account_widget.php';

    if (is_file($widget)) {
        require $widget;
    }
    ?>

    </body>
    </html>

    <?php

} catch (Throwable $e) {

    $errorDetails =
        '[' . date('Y-m-d H:i:s') . '] ' .
        $e->getMessage() .
        ' in ' . $e->getFile() .
        ' on line ' . $e->getLine() .
        PHP_EOL .
        $e->getTraceAsString() .
        PHP_EOL .
        str_repeat('-', 80) .
        PHP_EOL;

    error_log($errorDetails);

    http_response_code(500);

    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Department Reports Error</title>

        <style>
            body {
                margin: 0;
                padding: 30px;
                background: #f5f5f5;
                color: #252525;
                font-family: Arial, sans-serif;
            }

            .error-card {
                max-width: 650px;
                margin: 60px auto;
                padding: 28px;
                background: white;
                border-radius: 12px;
                border-left: 5px solid #DA291C;
                box-shadow: 0 4px 15px rgba(0,0,0,.08);
            }

            h1 {
                color: #B51F16;
                margin-top: 0;
            }

            p {
                line-height: 1.6;
            }

            a {
                display: inline-block;
                margin-top: 12px;
                padding: 11px 16px;
                background: #DA291C;
                color: white;
                text-decoration: none;
                border-radius: 7px;
                font-weight: bold;
            }
        </style>
    </head>

    <body>

        <div class="error-card">
            <h1>Department Reports Error</h1>

            <p>
                The report could not be loaded because a server-side
                error occurred.
            </p>

            <p>
                The technical details have been saved to:
            </p>

            <strong>
                pages/manager_reports_debug.log
            </strong>

            <br>

            <a href="manager_dashboard.php">
                Back to Dashboard
            </a>
        </div>

    </body>
    </html>
    <?php
    exit;
}
