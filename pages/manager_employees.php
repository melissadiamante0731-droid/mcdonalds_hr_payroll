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

$departmentName = trim(
    (string)($user['department_name'] ?? '')
);

$employees = [];
$notice = '';
$error = '';

$totalEmployees = 0;
$activeEmployees = 0;
$inactiveEmployees = 0;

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

        // GET EMPLOYEES FROM ASSIGNED DEPARTMENT ONLY
        $sql = "
            SELECT
                e.id,
                e.employee_code,
                e.full_name,
                e.position_id,
                e.hire_date,
                e.employment_type,
                e.employment_status,
                p.position_name

            FROM employees e

            LEFT JOIN positions p
                ON p.id = e.position_id

            WHERE e.department_id = ?
              AND e.deleted_at IS NULL
        ";

        $params = [$departmentId];

        // Do not include the manager's own employee profile.
        if ($ownEmployeeId !== null) {
            $sql .= ' AND e.id <> ? ';
            $params[] = $ownEmployeeId;
        }

        $sql .= ' ORDER BY e.full_name ASC LIMIT 500';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // EMPLOYEE STATISTICS
        foreach ($employees as $employee) {

            $totalEmployees++;

            if ($employee['employment_status'] === 'Active') {
                $activeEmployees++;
            } else {
                $inactiveEmployees++;
            }
        }

    } catch (Throwable $e) {

        error_log(
            'Department Manager Employees: ' .
            $e->getMessage()
        );

        $error = 'Unable to load department employees. Please check the database configuration.';

        $employees = [];
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<meta name="robots" content="noindex,nofollow">

<title>
    My Department Employees | McDonald's HR &amp; Payroll
</title>

<link rel="stylesheet" href="../css/style.css">

<style>

/* =====================================
   DEPARTMENT EMPLOYEES
   MCDONALD'S RED + CHARCOAL
===================================== */

.manager-employees {
    --me-red: #DA291C;
    --me-dark-red: #B51F16;
    --me-yellow: #FFC72C;
    --me-charcoal: #252525;
    --me-muted: #777777;
    --me-border: #E8E8E8;
    --me-background: #F7F7F7;

    color: #333333;
}

.manager-employees * {
    box-sizing: border-box;
}

/* PAGE HEADER */

.me-heading {
    margin: 25px 0 20px;
}

.me-heading h1 {
    color: var(--me-charcoal);
    font-size: 28px;
    font-weight: 800;
    margin: 0 0 7px;
}

.me-muted {
    color: var(--me-muted);
    font-size: 13px;
    line-height: 1.6;
}

.me-department {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    margin-top: 12px;
    padding: 8px 14px;
    border-radius: 30px;
    background: #FCEAE8;
    color: var(--me-dark-red);
    border: 1px solid #F3D0CC;
    font-size: 12px;
    font-weight: 700;
}

/* STATISTICS */

.me-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 20px;
}

.me-card {
    background: #FFFFFF;
    border: 1px solid var(--me-border);
    border-radius: 12px;
    padding: 19px;
    box-shadow: 0 2px 8px rgba(0,0,0,.025);
}

.me-stat {
    border-top: 3px solid var(--me-red);
}

.me-stat span {
    display: block;
    font-size: 13px;
    color: var(--me-muted);
}

.me-stat strong {
    display: block;
    font-size: 29px;
    font-weight: 800;
    color: var(--me-red);
    margin-top: 7px;
}

/* TOOLBAR */

.me-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin: 20px 0;
}

.me-toolbar input,
.me-toolbar select {
    min-height: 43px;
    padding: 10px 13px;
    border: 1px solid #DDDDDD;
    border-radius: 9px;
    background: #FFFFFF;
    color: #333333;
    font: inherit;
    font-size: 13px;
}

.me-toolbar input {
    flex: 2;
    min-width: 220px;
}

.me-toolbar select {
    flex: 1;
    min-width: 150px;
}

/* TABLE */

.me-table-wrapper {
    width: 100%;
    overflow-x: auto;
}

.me-table {
    width: 100%;
    min-width: 850px;
    border-collapse: collapse;
}

.me-table th,
.me-table td {
    padding: 14px 11px;
    text-align: left;
    border-bottom: 1px solid #EEEEEE;
    font-size: 12.5px;
    vertical-align: middle;
}

.me-table th {
    background: #F6F6F6;
    color: var(--me-charcoal);
    font-weight: 800;
    white-space: nowrap;
}

.me-table tbody tr:hover {
    background: #FFF9F8;
}

.me-table td strong {
    color: var(--me-charcoal);
    font-weight: 700;
}

/* STATUS */

.me-status {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 30px;
    font-size: 11px;
    font-weight: 700;
}

.me-status.active {
    background: #E9F5EC;
    color: #27633A;
}

.me-status.inactive {
    background: #FCEAE8;
    color: #B51F16;
}

/* ALERTS */

.me-alert {
    padding: 14px 16px;
    margin-bottom: 16px;
    border-radius: 9px;
    font-size: 13px;
    line-height: 1.6;
}

.me-alert.warning {
    background: #FFF4E6;
    border: 1px solid #EFDEC3;
    color: #795D35;
}

.me-alert.error {
    background: #FCEAE8;
    border: 1px solid #F3D0CC;
    color: #B51F16;
}

/* EMPTY STATE */

.me-empty {
    padding: 35px 15px;
    text-align: center;
    color: var(--me-muted);
}

.me-empty strong {
    display: block;
    color: var(--me-charcoal);
    font-size: 15px;
    margin-bottom: 7px;
}

/* RESULTS */

.me-results {
    color: var(--me-muted);
    font-size: 12px;
    margin: 12px 0;
}

@media (max-width: 800px) {

    .me-stats {
        grid-template-columns: 1fr;
    }

}

@media (max-width: 570px) {

    .me-heading h1 {
        font-size: 23px;
    }

    .me-toolbar {
        flex-direction: column;
    }

    .me-toolbar input,
    .me-toolbar select {
        width: 100%;
    }

    .me-card {
        padding: 15px;
    }

}

</style>

</head>

<body>

<div class="dashboard-layout">

    <?php require __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="dashboard-main manager-employees">

        <!-- TOPBAR -->

        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="me-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                Department Manager
            </span>

        </header>

        <!-- PAGE HEADING -->

        <section class="me-heading">

            <h1>My Department Employees</h1>

            <p class="me-muted">
                View and monitor employees assigned
                to your department.
            </p>

            <span class="me-department">
                My Department:
                <?= escape($departmentName) ?>
            </span>

        </section>

        <!-- NOTIFICATIONS -->

        <?php if ($notice !== ''): ?>

            <div class="me-alert warning">
                <?= escape($notice) ?>
            </div>

        <?php endif; ?>

        <?php if ($error !== ''): ?>

            <div class="me-alert error">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <?php if ($departmentId > 0 && $error === ''): ?>

            <!-- STATISTICS -->

            <section class="me-stats">

                <div class="me-card me-stat">

                    <span>Total Team Members</span>

                    <strong>
                        <?= number_format($totalEmployees) ?>
                    </strong>

                </div>

                <div class="me-card me-stat">

                    <span>Active Employees</span>

                    <strong>
                        <?= number_format($activeEmployees) ?>
                    </strong>

                </div>

                <div class="me-card me-stat">

                    <span>Inactive Employees</span>

                    <strong>
                        <?= number_format($inactiveEmployees) ?>
                    </strong>

                </div>

            </section>

            <!-- EMPLOYEE DIRECTORY -->

            <section class="me-card">

                <h2>
                    Department Employee Directory
                </h2>

                <p class="me-muted">
                    Only employees belonging to your assigned
                    department are displayed. Employee salary,
                    personal contact information and other
                    sensitive records are restricted.
                </p>

                <!-- SEARCH AND FILTER -->

                <div class="me-toolbar">

                    <input
                        type="search"
                        id="employeeSearch"
                        placeholder="Search employee ID, name or position..."
                        aria-label="Search department employees"
                    >

                    <select
                        id="statusFilter"
                        aria-label="Filter employment status"
                    >
                        <option value="">
                            All Status
                        </option>

                        <option value="Active">
                            Active
                        </option>

                        <option value="Inactive">
                            Inactive
                        </option>

                    </select>

                </div>

                <p
                    class="me-results"
                    id="employeeResults"
                    aria-live="polite"
                >
                    Showing <?= count($employees) ?> employees
                </p>

                <div class="me-table-wrapper">

                    <table class="me-table">

                        <thead>

                            <tr>
                                <th>Employee ID</th>
                                <th>Full Name</th>
                                <th>Position</th>
                                <th>Employment Type</th>
                                <th>Hire Date</th>
                                <th>Status</th>
                            </tr>

                        </thead>

                        <tbody id="employeeTableBody">

                            <?php foreach ($employees as $employee): ?>

                                <?php
                                $status = (string)(
                                    $employee['employment_status'] ?? ''
                                );

                                $statusClass = strtolower($status) === 'active'
                                    ? 'active'
                                    : 'inactive';

                                $searchText = implode(' ', [
                                    $employee['employee_code'] ?? '',
                                    $employee['full_name'] ?? '',
                                    $employee['position_name'] ?? '',
                                    $employee['employment_type'] ?? '',
                                    $status
                                ]);
                                ?>

                                <tr
                                    class="employee-row"
                                    data-search="<?= escape(strtolower($searchText)) ?>"
                                    data-status="<?= escape($status) ?>"
                                >

                                    <td>
                                        <strong>
                                            <?= escape($employee['employee_code']) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= escape($employee['full_name']) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?= escape(
                                            $employee['position_name'] ?? 'Not Assigned'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= escape(
                                            $employee['employment_type'] ?? '—'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?php
                                        $hireDate = $employee['hire_date'] ?? '';

                                        echo $hireDate
                                            ? escape(date(
                                                'M d, Y',
                                                strtotime($hireDate)
                                            ))
                                            : '—';
                                        ?>
                                    </td>

                                    <td>
                                        <span class="me-status <?= $statusClass ?>">
                                            <?= escape($status) ?>
                                        </span>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            <?php if (!$employees): ?>

                                <tr id="emptyEmployeeRow">
                                    <td colspan="6">
                                        <div class="me-empty">

                                            <strong>
                                                No Department Employees Found
                                            </strong>

                                            No employee records are currently
                                            assigned to your department.

                                        </div>
                                    </td>
                                </tr>

                            <?php endif; ?>

                            <tr id="noSearchResults" hidden>
                                <td colspan="6">
                                    <div class="me-empty">

                                        <strong>
                                            No Matching Employees
                                        </strong>

                                        Try another employee name,
                                        ID or employment status.

                                    </div>
                                </td>
                            </tr>

                        </tbody>

                    </table>

                </div>

            </section>

        <?php endif; ?>

        <p class="me-muted">
            Employee record creation, editing, and employment
            status management remain under HR authorization.
        </p>

    </main>

</div>

<script>

// =====================================
// EMPLOYEE SEARCH AND STATUS FILTER
// =====================================

document.addEventListener('DOMContentLoaded', function () {

    const searchInput = document.getElementById('employeeSearch');
    const statusFilter = document.getElementById('statusFilter');

    const rows = Array.from(
        document.querySelectorAll('.employee-row')
    );

    const results = document.getElementById('employeeResults');
    const noResults = document.getElementById('noSearchResults');

    if (!searchInput || !statusFilter) {
        return;
    }

    function filterEmployees() {

        const search = searchInput.value
            .trim()
            .toLowerCase();

        const selectedStatus = statusFilter.value;

        let visibleCount = 0;

        rows.forEach(function (row) {

            const rowSearch = row.dataset.search || '';
            const rowStatus = row.dataset.status || '';

            const matchesSearch = rowSearch.includes(search);

            const matchesStatus =
                selectedStatus === '' ||
                rowStatus === selectedStatus;

            const visible = matchesSearch && matchesStatus;

            row.hidden = !visible;

            if (visible) {
                visibleCount++;
            }

        });

        if (results) {
            results.textContent =
                'Showing ' + visibleCount +
                ' of ' + rows.length + ' employees';
        }

        if (noResults) {
            noResults.hidden =
                visibleCount !== 0 || rows.length === 0;
        }
    }

    searchInput.addEventListener('input', filterEmployees);

    statusFilter.addEventListener('change', filterEmployees);

});

</script>

</body>
</html>