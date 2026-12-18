<?php
require_once __DIR__ . '/../includes/auth.php';

$user = current_user();

if (!$user) {
    header('Location: ../index.php');
    exit;
}

if (!in_array($user['role_name'], ['administrator', 'hr_officer'], true)) {
    http_response_code(403);
    exit('403 Forbidden: HR access only.');
}

$types = ['Full-time', 'Part-time', 'Probationary', 'Contractual'];

// Roles allowed to link to an employee record.
$linkableRoles = [
    'employee',
    'hr_officer',
    'department_manager',
    'payroll_officer',
    'finance_officer',
    'administrator'
];

function employee_audit(
    PDO $pdo,
    int $actor,
    string $action,
    string $details
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs
         (actor_user_id, action, details)
         VALUES (?, ?, ?)'
    );

    $stmt->execute([$actor, $action, $details]);
}

// =====================================
// HANDLE FORM ACTIONS
// =====================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $message = '';
    $kind = 'error';

    try {
        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid request. Refresh the page and retry.'
            );
        }

        $action = (string) ($_POST['action'] ?? '');
        $actor = (int) $user['id'];

        // =====================================
        // SAVE EMPLOYEE
        // =====================================

        if ($action === 'save') {
            $employeeId = filter_var(
                $_POST['employee_id'] ?? '0',
                FILTER_VALIDATE_INT
            );

            if ($employeeId === false || $employeeId < 0) {
                throw new RuntimeException('Invalid employee ID.');
            }

            $code = strtoupper(trim(
                (string) ($_POST['employee_code'] ?? '')
            ));

            $name = trim(
                (string) ($_POST['full_name'] ?? '')
            );

            $email = strtolower(trim(
                (string) ($_POST['email'] ?? '')
            ));

            $phone = trim(
                (string) ($_POST['phone'] ?? '')
            );

            $departmentId = filter_var(
                $_POST['department_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $positionId = filter_var(
                $_POST['position_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $hireDate = (string) ($_POST['hire_date'] ?? '');
            $type = (string) ($_POST['employment_type'] ?? '');

            $accountRaw = (string) ($_POST['user_id'] ?? '');

            $accountId = $accountRaw === ''
                ? null
                : filter_var($accountRaw, FILTER_VALIDATE_INT);

            // VALIDATION

            if (!preg_match('/^[A-Z0-9-]{3,20}$/', $code)) {
                throw new RuntimeException(
                    'Employee ID must be 3–20 letters, numbers or hyphens.'
                );
            }

            if (strlen($name) < 2 || strlen($name) > 150) {
                throw new RuntimeException(
                    'Enter a valid employee name.'
                );
            }

            if (
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                strlen($email) > 150
            ) {
                throw new RuntimeException(
                    'Enter a valid employee email.'
                );
            }

            if (
                $phone !== '' &&
                !preg_match('/^[0-9+(). -]{7,25}$/', $phone)
            ) {
                throw new RuntimeException(
                    'Enter a valid phone number or leave it blank.'
                );
            }

            if (!$departmentId || !$positionId) {
                throw new RuntimeException(
                    'Select a department and position.'
                );
            }

            $date = DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $hireDate
            );

            if (!$date || $date->format('Y-m-d') !== $hireDate) {
                throw new RuntimeException(
                    'Enter a valid hire date.'
                );
            }

            if (!in_array($type, $types, true)) {
                throw new RuntimeException(
                    'Select a valid employment type.'
                );
            }

            if (
                $accountId === false ||
                ($accountId !== null && $accountId < 1)
            ) {
                throw new RuntimeException(
                    'Invalid linked account.'
                );
            }

            $pdo->beginTransaction();

            // VERIFY DEPARTMENT AND POSITION

            $stmt = $pdo->prepare(
                'SELECT p.id
                 FROM positions p
                 JOIN departments d
                    ON d.id = p.department_id
                 WHERE p.id = ?
                   AND p.department_id = ?
                   AND d.is_active = 1'
            );

            $stmt->execute([
                $positionId,
                $departmentId
            ]);

            if (!$stmt->fetchColumn()) {
                throw new RuntimeException(
                    'Position does not belong to the selected active department.'
                );
            }

            // CHECK EXISTING EMPLOYEE

            $existingEmployee = null;

            if ($employeeId > 0) {
                $stmt = $pdo->prepare(
                    'SELECT id, user_id, employment_status
                     FROM employees
                     WHERE id = ?
                     FOR UPDATE'
                );

                $stmt->execute([$employeeId]);
                $existingEmployee = $stmt->fetch();

                if (!$existingEmployee) {
                    throw new RuntimeException(
                        'Employee record not found.'
                    );
                }

                if (
                    $existingEmployee['employment_status'] === 'Inactive' &&
                    $accountId !== null
                ) {
                    throw new RuntimeException(
                        'Reactivate the employee record before linking a login account.'
                    );
                }
            }

            // =====================================
            // VALIDATE LINKED STAFF LOGIN
            // =====================================

            if ($accountId !== null) {
                $stmt = $pdo->prepare(
                    'SELECT
                        u.email,
                        u.is_active,
                        u.deleted_at,
                        r.role_name
                     FROM users u
                     JOIN roles r ON r.id = u.role_id
                     WHERE u.id = ?
                     FOR UPDATE'
                );

                $stmt->execute([$accountId]);
                $account = $stmt->fetch();

                if (
                    !$account ||
                    $account['deleted_at'] !== null ||
                    !in_array(
                        $account['role_name'],
                        $linkableRoles,
                        true
                    )
                ) {
                    throw new RuntimeException(
                        'Select an existing staff login account. Applicant accounts cannot be linked yet.'
                    );
                }

                // EMAIL MUST MATCH

                if (
                    strcasecmp(
                        (string) $account['email'],
                        $email
                    ) !== 0
                ) {
                    throw new RuntimeException(
                        'The linked login account and employee record must have the same email address.'
                    );
                }

                $keepingCurrentLink =
                    $employeeId > 0 &&
                    (int) ($existingEmployee['user_id'] ?? 0)
                        === $accountId;

                if (
                    (int) $account['is_active'] !== 1 &&
                    !$keepingCurrentLink
                ) {
                    throw new RuntimeException(
                        'This login account is inactive. Ask Administrator to activate it first.'
                    );
                }

                // PREVENT LINKING TO TWO EMPLOYEES

                $stmt = $pdo->prepare(
                    'SELECT id
                     FROM employees
                     WHERE user_id = ?
                       AND id <> ?'
                );

                $stmt->execute([
                    $accountId,
                    $employeeId
                ]);

                if ($stmt->fetchColumn()) {
                    throw new RuntimeException(
                        'That login account is already linked to another employee.'
                    );
                }
            }

            // =====================================
            // INSERT NEW EMPLOYEE
            // =====================================

            if ($employeeId === 0) {
                $stmt = $pdo->prepare(
                    'INSERT INTO employees
                     (
                        employee_code,
                        user_id,
                        full_name,
                        email,
                        phone,
                        department_id,
                        position_id,
                        hire_date,
                        employment_type,
                        created_by
                     )
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );

                $stmt->execute([
                    $code,
                    $accountId,
                    $name,
                    $email,
                    $phone !== '' ? $phone : null,
                    $departmentId,
                    $positionId,
                    $hireDate,
                    $type,
                    $actor
                ]);

                $employeeId = (int) $pdo->lastInsertId();

                employee_audit(
                    $pdo,
                    $actor,
                    'EMPLOYEE_CREATE',
                    'Created employee ' . $code
                );

                $message = 'Employee added successfully.';

            // =====================================
            // UPDATE EXISTING EMPLOYEE
            // =====================================

            } else {
                $stmt = $pdo->prepare(
                    'UPDATE employees
                     SET
                        employee_code = ?,
                        user_id = ?,
                        full_name = ?,
                        email = ?,
                        phone = ?,
                        department_id = ?,
                        position_id = ?,
                        hire_date = ?,
                        employment_type = ?
                     WHERE id = ?'
                );

                $stmt->execute([
                    $code,
                    $accountId,
                    $name,
                    $email,
                    $phone !== '' ? $phone : null,
                    $departmentId,
                    $positionId,
                    $hireDate,
                    $type,
                    $employeeId
                ]);

                employee_audit(
                    $pdo,
                    $actor,
                    'EMPLOYEE_UPDATE',
                    'Updated employee ' . $code
                );

                $message = 'Employee details updated.';
            }

            $pdo->commit();
            $kind = 'success';

        // =====================================
        // DEACTIVATE / REACTIVATE
        // =====================================

        } elseif ($action === 'toggle_status') {
            $employeeId = filter_var(
                $_POST['employee_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$employeeId || $employeeId < 1) {
                throw new RuntimeException(
                    'Invalid employee selected.'
                );
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT
                    employee_code,
                    employment_status,
                    user_id
                 FROM employees
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$employeeId]);
            $employee = $stmt->fetch();

            if (!$employee) {
                throw new RuntimeException(
                    'Employee not found.'
                );
            }

            $newStatus =
                $employee['employment_status'] === 'Active'
                    ? 'Inactive'
                    : 'Active';

            $stmt = $pdo->prepare(
                'UPDATE employees
                 SET employment_status = ?
                 WHERE id = ?'
            );

            $stmt->execute([
                $newStatus,
                $employeeId
            ]);

            // DISABLE LINKED LOGIN WHEN OFFBOARDING
            // Applies to all staff roles.

            if (
                $newStatus === 'Inactive' &&
                $employee['user_id'] !== null
            ) {
                $stmt = $pdo->prepare(
                    'SELECT r.role_name
                     FROM users u
                     JOIN roles r ON r.id = u.role_id
                     WHERE u.id = ?
                     FOR UPDATE'
                );

                $stmt->execute([
                    (int) $employee['user_id']
                ]);

                $linkedRole = $stmt->fetchColumn();

                if (
                    $linkedRole === 'administrator' &&
                    $user['role_name'] !== 'administrator'
                ) {
                    throw new RuntimeException(
                        'Only an Administrator can deactivate an employee linked to an Administrator account.'
                    );
                }

                if (
                    $linkedRole === 'administrator' &&
                    (int) $employee['user_id']
                        === (int) $user['id']
                ) {
                    throw new RuntimeException(
                        'You cannot deactivate your own Administrator login through Employees.'
                    );
                }

                $stmt = $pdo->prepare(
                    'UPDATE users
                     SET is_active = 0
                     WHERE id = ?'
                );

                $stmt->execute([
                    (int) $employee['user_id']
                ]);
            }

            employee_audit(
                $pdo,
                $actor,
                'EMPLOYEE_STATUS',
                $employee['employee_code'] .
                ' changed to ' . $newStatus
            );

            $pdo->commit();

            $message = 'Employee marked as ' . $newStatus . '.';
            $kind = 'success';

        } else {
            throw new RuntimeException('Unknown action.');
        }

    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $e->getMessage();

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log($e->getMessage());

        $message = $e->getCode() === '23000'
            ? 'Employee ID, email, or linked account already exists.'
            : 'Unable to save employee. Check the database setup.';

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log($e->getMessage());
        $message = 'An unexpected error occurred.';
    }

    $_SESSION['employee_flash'] = [
        'kind' => $kind,
        'message' => $message
    ];

    header('Location: employees.php', true, 303);
    exit;
}

// =====================================
// GET FLASH
// =====================================

$flash = $_SESSION['employee_flash'] ?? null;
unset($_SESSION['employee_flash']);

// =====================================
// GET DEPARTMENTS AND POSITIONS
// =====================================

$departments = $pdo->query(
    'SELECT id, department_name
     FROM departments
     WHERE is_active = 1
     ORDER BY department_name'
)->fetchAll();

$positions = $pdo->query(
    'SELECT id, department_id, position_name
     FROM positions
     ORDER BY position_name'
)->fetchAll();

// =====================================
// GET ALL ELIGIBLE STAFF ACCOUNTS
// =====================================

$accounts = $pdo->query(
    "SELECT
        u.id,
        u.email,
        u.full_name,
        u.is_active,
        r.role_name,
        e.id AS linked_employee_id
     FROM users u
     JOIN roles r ON r.id = u.role_id
     LEFT JOIN employees e ON e.user_id = u.id
     WHERE r.role_name IN (
        'employee',
        'hr_officer',
        'department_manager',
        'payroll_officer',
        'finance_officer',
        'administrator'
     )
     AND u.deleted_at IS NULL
     ORDER BY u.full_name"
)->fetchAll();

// =====================================
// GET EMPLOYEE DIRECTORY
// =====================================

$employees = $pdo->query(
    'SELECT
        e.*,
        d.department_name,
        p.position_name
     FROM employees e
     JOIN departments d ON d.id = e.department_id
     JOIN positions p ON p.id = e.position_id
     ORDER BY e.id DESC'
)->fetchAll();

$total = count($employees);

// Count active employees directly from the database so the statistic
// uses the same employment_status values displayed in the directory.
$active = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM employees
     WHERE LOWER(TRIM(employment_status)) = 'active'"
)->fetchColumn();

$linked = 0;
foreach ($employees as $employee) {
    if ($employee['user_id'] !== null && (int) $employee['user_id'] > 0) {
        $linked++;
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

<title>Employees | McDonald's San Pedro Bayan</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.heading-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    flex-wrap: wrap;
    margin: 26px 0;
}

.heading-row h1 {
    font-size: 32px;
    margin: 0 0 6px;
}

/* Shared card appearance for the statistic cards and directory panel. */
.dashboard-card {
    background: #FFFFFF;
    border: 1px solid #E7E7E7;
    border-top: 4px solid #FFC72C;
    border-radius: 12px;
    box-shadow: 0 2px 9px rgba(37, 37, 37, .045);
}

.stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
    margin: 20px 0;
    align-items: stretch;
}

.stats > .dashboard-card {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: flex-start;
    min-height: 112px;
    padding: 20px;
}

.stats > .dashboard-card > span {
    display: block;
    width: 100%;
    min-height: 20px;
    margin: 0;
    line-height: 1.35;
}

.stats strong {
    display: block;
    color: var(--green-dark);
    font-size: 30px;
    margin-top: 6px;
}

.employees-directory-panel {
    padding: 22px;
}

.action-btn {
    background: var(--green);
    color: #fff;
    border: 0;
    border-radius: 10px;
    padding: 12px 18px;
    cursor: pointer;
    font-weight: bold;
}

.action-btn:hover {
    background: var(--green-dark);
}

.small-btn {
    background: var(--light-green);
    color: var(--green-dark);
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 8px 11px;
    cursor: pointer;
    font-weight: bold;
}

.small-btn.warning {
    background: #92400E;
    color: #FFFFFF;
    border-color: #92400E;
}

.small-btn.warning:hover {
    background: #78350F;
    border-color: #78350F;
}

.small-btn.edit-btn {
    background: #2563EB;
    color: #FFFFFF;
    border-color: #2563EB;
}

.small-btn.edit-btn:hover {
    background: #1D4ED8;
}

.small-btn.reactivate-btn {
    background: #059669;
    color: #FFFFFF;
    border-color: #059669;
}

.small-btn.reactivate-btn:hover {
    background: #047857;
}

.toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin: 20px 0;
}

.toolbar input,
.toolbar select {
    border: 1px solid var(--border);
    background: #fff;
    border-radius: 9px;
    padding: 11px;
    font-size: 15px;
    min-height: 45px;
}

.toolbar input {
    flex: 2;
    min-width: 190px;
}

.toolbar select {
    flex: 1;
    min-width: 140px;
}

.table-scroll {
    overflow: auto;
}

.employees-table {
    width: 100%;
    border-collapse: collapse;
    min-width: 860px;
}

.employees-table th,
.employees-table td {
    text-align: left;
    border-bottom: 1px solid var(--border);
    padding: 14px 10px;
    vertical-align: middle;
    font-size: 15px;
}

.employees-table th {
    color: var(--muted);
}

.employees-table small {
    display: block;
    color: var(--muted);
    margin-top: 5px;
}

.actions {
    display: flex;
    gap: 7px;
    flex-wrap: wrap;
}

.pill {
    display: inline-block;
    border-radius: 20px;
    padding: 6px 12px;
    font-weight: bold;
    font-size: 13px;
}

.pill.active {
    background: #DCFCE7;
    color: #15803D;
}

.pill.inactive {
    background: #6B7280;
    color: #FFFFFF;
}

.notice {
    padding: 13px 16px;
    border-radius: 10px;
    margin: 15px 0;
}

.notice.success {
    background: var(--light-green);
    color: var(--green-dark);
}

.notice.error {
    background: #f9e7e7;
    color: #a23f3f;
}

.employee-dialog {
    border: 1px solid var(--border);
    border-radius: 18px;
    padding: 24px;
    width: min(700px, 94vw);
    max-height: 90vh;
    overflow: auto;
    color: var(--text);
}

.employee-dialog::backdrop {
    background: rgba(15, 25, 18, 0.5);
}

.employee-dialog h2 {
    margin: 0 0 8px;
    font-size: 25px;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 2px 16px;
    margin-top: 14px;
}

.form-grid label {
    display: block;
    font-size: 15px;
    font-weight: 600;
    margin: 12px 0 6px;
}

.form-grid input,
.form-grid select {
    width: 100%;
    border: 1px solid var(--border);
    border-radius: 9px;
    min-height: 45px;
    padding: 10px;
    background: white;
}

.form-grid .wide {
    grid-column: 1 / -1;
}

.dialog-actions {
    display: flex;
    justify-content: flex-end;
    gap: 12px;
    margin-top: 20px;
}

.dialog-actions button {
    min-height: 43px;
}

.field-note {
    color: var(--muted);
    font-size: 13px;
    line-height: 1.5;
    margin: 5px 0 0;
}

tr[hidden] {
    display: none;
}

@media (max-width: 850px) {
    .stats {
        grid-template-columns: 1fr;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .form-grid .wide {
        grid-column: auto;
    }
}
</style>
</head>

<body>

<div class="dashboard-layout">

    <!-- SIDEBAR -->
    <?php require __DIR__ . '/../includes/sidebar.php'; ?>

    <!-- MAIN -->
    <main class="dashboard-main">

        <header class="topbar">
            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>
                <div class="muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape(
                    ucwords(
                        str_replace(
                            '_',
                            ' ',
                            $user['role_name']
                        )
                    )
                ) ?>
            </span>
        </header>

        <div class="heading-row">
            <div>
                <h1>Employee Management</h1>
                <p class="muted">
                    Maintain staff records, positions
                    and employment status.
                </p>
            </div>

            <button
                class="action-btn"
                type="button"
                id="addEmployee"
            >
                + Add Employee
            </button>
        </div>

        <?php if ($flash): ?>
            <div class="notice <?= escape($flash['kind']) ?>">
                <?= escape($flash['message']) ?>
            </div>
        <?php endif; ?>

        <!-- STATS -->
        <div class="stats">

            <div class="dashboard-card">
                <span class="muted">Total Employees</span>
                <strong><?= $total ?></strong>
            </div>

            <div class="dashboard-card">
                <span class="muted">Active Employees</span>
                <strong><?= $active ?></strong>
            </div>

            <div class="dashboard-card">
                <span class="muted">
                    Linked Login Accounts
                </span>
                <strong><?= $linked ?></strong>
            </div>

        </div>

        <!-- EMPLOYEE DIRECTORY -->
        <section class="dashboard-card employees-directory-panel">

            <h2>Employee Directory</h2>

            <div class="toolbar">

                <input
                    type="search"
                    id="search"
                    placeholder="Search name, employee ID, email or position..."
                    aria-label="Search employees"
                >

                <select
                    id="departmentFilter"
                    aria-label="Filter by department"
                >
                    <option value="">
                        All departments
                    </option>

                    <?php foreach ($departments as $d): ?>
                        <option value="<?= (int) $d['id'] ?>">
                            <?= escape($d['department_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select
                    id="statusFilter"
                    aria-label="Filter by status"
                >
                    <option value="">All statuses</option>
                    <option value="Active">Active</option>
                    <option value="Inactive">Inactive</option>
                </select>

            </div>

            <div class="table-scroll">

                <table
                    class="employees-table"
                    id="employeesTable"
                >

                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Department</th>
                            <th>Position</th>
                            <th>Hire Date</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($employees as $e): ?>

                        <?php
                        $data = json_encode([
                            'id' => (int) $e['id'],
                            'employee_code' => $e['employee_code'],
                            'full_name' => $e['full_name'],
                            'email' => $e['email'],
                            'phone' => $e['phone'] ?? '',
                            'department_id' => (int) $e['department_id'],
                            'position_id' => (int) $e['position_id'],
                            'hire_date' => $e['hire_date'],
                            'employment_type' => $e['employment_type'],
                            'user_id' => $e['user_id'] === null
                                ? ''
                                : (string) $e['user_id']
                        ], JSON_HEX_TAG | JSON_HEX_AMP |
                           JSON_HEX_APOS | JSON_HEX_QUOT);
                        ?>

                        <tr
                            data-dept="<?= (int) $e['department_id'] ?>"
                            data-status="<?= escape($e['employment_status']) ?>"
                        >

                            <td>
                                <strong>
                                    <?= escape($e['full_name']) ?>
                                </strong>

                                <small>
                                    <?= escape($e['employee_code']) ?>
                                    ·
                                    <?= escape($e['email']) ?>
                                </small>
                            </td>

                            <td>
                                <?= escape($e['department_name']) ?>
                            </td>

                            <td>
                                <?= escape($e['position_name']) ?>
                            </td>

                            <td>
                                <?= escape($e['hire_date']) ?>
                            </td>

                            <td>
                                <span
                                    class="pill <?= strtolower(
                                        escape($e['employment_status'])
                                    ) ?>"
                                >
                                    <?= escape($e['employment_status']) ?>
                                </span>
                            </td>

                            <td>
                                <div class="actions">

                                    <button
                                        class="small-btn edit-btn"
                                        type="button"
                                        data-record="<?= escape($data) ?>"
                                        onclick="editEmployee(this)"
                                    >
                                        Edit
                                    </button>

                                    <button
                                        class="small-btn <?= $e['employment_status'] === 'Active'
                                            ? 'warning'
                                            : 'reactivate-btn' ?>"
                                        type="button"
                                        data-id="<?= (int) $e['id'] ?>"
                                        data-name="<?= escape($e['full_name']) ?>"
                                        data-status="<?= escape($e['employment_status']) ?>"
                                        onclick="confirmStatus(this)"
                                    >
                                        <?= $e['employment_status'] === 'Active'
                                            ? 'Deactivate'
                                            : 'Reactivate' ?>
                                    </button>

                                </div>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

                <p
                    class="muted"
                    id="noResults"
                    hidden
                >
                    No matching employees found.
                </p>

            </div>

        </section>

    </main>

</div>

<!-- =====================================
     ADD / EDIT EMPLOYEE DIALOG
===================================== -->

<dialog
    class="employee-dialog"
    id="employeeDialog"
    aria-labelledby="employeeDialogTitle"
>

    <h2 id="employeeDialogTitle">
        Add Employee
    </h2>

    <p class="muted">
        Basic employee details only.
        Salary belongs in the restricted Payroll module.
    </p>

    <form
        action="employees.php"
        method="POST"
        id="employeeForm"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="save"
        >

        <input
            type="hidden"
            name="employee_id"
            id="employeeId"
            value="0"
        >

        <div class="form-grid">

            <!-- EMPLOYEE CODE -->
            <div>
                <label for="employeeCode">
                    Employee ID
                </label>

                <input
                    id="employeeCode"
                    name="employee_code"
                    placeholder="e.g. SPB-001"
                    maxlength="20"
                    required
                >
            </div>

            <!-- FULL NAME -->
            <div>
                <label for="employeeName">
                    Full Name
                </label>

                <input
                    id="employeeName"
                    name="full_name"
                    maxlength="150"
                    required
                >
            </div>

            <!-- EMAIL -->
            <div>
                <label for="employeeEmail">
                    Email
                </label>

                <input
                    id="employeeEmail"
                    name="email"
                    type="email"
                    maxlength="150"
                    required
                >
            </div>

            <!-- PHONE -->
            <div>
                <label for="employeePhone">
                    Phone (optional)
                </label>

                <input
                    id="employeePhone"
                    name="phone"
                    maxlength="25"
                >
            </div>

            <!-- DEPARTMENT -->
            <div>
                <label for="employeeDepartment">
                    Department
                </label>

                <select
                    id="employeeDepartment"
                    name="department_id"
                    required
                >

                    <option value="">
                        Select department
                    </option>

                    <?php foreach ($departments as $d): ?>
                        <option value="<?= (int) $d['id'] ?>">
                            <?= escape($d['department_name']) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

            <!-- POSITION -->
            <div>
                <label for="employeePosition">
                    Position
                </label>

                <select
                    id="employeePosition"
                    name="position_id"
                    required
                >

                    <option value="">
                        Select position
                    </option>

                    <?php foreach ($positions as $p): ?>
                        <option
                            value="<?= (int) $p['id'] ?>"
                            data-dept="<?= (int) $p['department_id'] ?>"
                        >
                            <?= escape($p['position_name']) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

            <!-- HIRE DATE -->
            <div>
                <label for="employeeHireDate">
                    Hire Date
                </label>

                <input
                    type="date"
                    id="employeeHireDate"
                    name="hire_date"
                    required
                >
            </div>

            <!-- EMPLOYMENT TYPE -->
            <div>
                <label for="employeeType">
                    Employment Type
                </label>

                <select
                    id="employeeType"
                    name="employment_type"
                    required
                >

                    <?php foreach ($types as $type): ?>
                        <option value="<?= escape($type) ?>">
                            <?= escape($type) ?>
                        </option>
                    <?php endforeach; ?>

                </select>
            </div>

            <!-- LINKED STAFF ACCOUNT -->
            <div class="wide">

                <label for="employeeAccount">
                    Linked Employee Login (optional)
                </label>

                <select
                    id="employeeAccount"
                    name="user_id"
                >

                    <option value="">
                        No Account Linked
                    </option>

                    <?php foreach ($accounts as $account): ?>

                        <option
                            value="<?= (int) $account['id'] ?>"
                            data-email="<?= escape(
                                strtolower($account['email'])
                            ) ?>"
                            data-linked="<?= (int) (
                                $account['linked_employee_id'] ?? 0
                            ) ?>"
                            data-active="<?= (int) $account['is_active'] ?>"
                        >
                            <?= escape(
                                $account['full_name'] .
                                ' — ' .
                                $account['email'] .
                                ' (' .
                                ucwords(
                                    str_replace(
                                        '_',
                                        ' ',
                                        $account['role_name']
                                    )
                                ) .
                                ')'
                            ) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <p
                    class="field-note"
                    id="accountHelp"
                >
                    Enter the employee email to find
                    matching staff login accounts.
                </p>

            </div>

        </div>

        <div class="dialog-actions">

            <button
                type="button"
                class="dialog-btn"
                onclick="document.getElementById('employeeDialog').close()"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="action-btn"
            >
                Save Employee
            </button>

        </div>

    </form>

</dialog>

<!-- =====================================
     EMPLOYEE STATUS CONFIRMATION
===================================== -->

<dialog
    class="confirm-dialog"
    id="statusDialog"
>

    <h3>Confirm Employment Status</h3>

    <p id="statusMessage"></p>
    <p
        class="muted"
        id="statusNote"
    ></p>

    <div class="dialog-actions">

        <button
            class="dialog-btn"
            type="button"
            onclick="document.getElementById('statusDialog').close()"
        >
            Cancel
        </button>

        <form
            action="employees.php"
            method="POST"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="toggle_status"
            >

            <input
                type="hidden"
                name="employee_id"
                id="statusEmployeeId"
            >

            <button
                class="dialog-btn confirm"
                type="submit"
            >
                Confirm
            </button>

        </form>

    </div>

</dialog>

<!-- =====================================
     LOGOUT CONFIRMATION
===================================== -->

<dialog
    class="confirm-dialog"
    id="logoutDialog"
>

    <h3>Confirm Logout</h3>

    <p>Are you sure you want to log out?</p>

    <div class="dialog-actions">

        <button
            class="dialog-btn"
            type="button"
            onclick="document.getElementById('logoutDialog').close()"
        >
            Cancel
        </button>

        <form
            action="../logout.php"
            method="POST"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button
                class="dialog-btn confirm"
                type="submit"
            >
                Log Out
            </button>

        </form>

    </div>

</dialog>

<script>
const employeeDialog = document.getElementById(
    'employeeDialog'
);

const employeeForm = document.getElementById(
    'employeeForm'
);

const departmentSelect = document.getElementById(
    'employeeDepartment'
);

const positionSelect = document.getElementById(
    'employeePosition'
);

const accountSelect = document.getElementById(
    'employeeAccount'
);

const employeeEmailInput = document.getElementById(
    'employeeEmail'
);

const accountHelp = document.getElementById(
    'accountHelp'
);

// =====================================
// FILTER POSITIONS BY DEPARTMENT
// =====================================

function updatePositions() {
    const dept = departmentSelect.value;

    for (const option of positionSelect.options) {
        if (!option.value) continue;

        option.disabled = !dept ||
            option.dataset.dept !== dept;
    }

    if (positionSelect.selectedOptions[0]?.disabled) {
        positionSelect.value = '';
    }
}

// =====================================
// FILTER STAFF ACCOUNTS BY EMAIL
// =====================================

function updateAccounts(currentEmployeeId) {
    const current = Number(currentEmployeeId || 0);

    const email = employeeEmailInput.value
        .trim()
        .toLowerCase();

    let matches = 0;
    let available = 0;

    for (const option of accountSelect.options) {
        if (!option.value) continue;

        const linked = Number(
            option.dataset.linked || 0
        );

        const sameEmail =
            email !== '' &&
            option.dataset.email === email;

        const taken =
            linked !== 0 &&
            linked !== current;

        const inactive =
            option.dataset.active !== '1' &&
            linked !== current;

        // Hide accounts with different emails.
        option.hidden = !sameEmail;

        // Prevent linking the wrong or unavailable account.
        option.disabled =
            !sameEmail ||
            taken ||
            inactive;

        if (sameEmail) {
            matches++;

            if (!option.disabled) {
                available++;
            }
        }
    }

    // Clear selection if email no longer matches.
    if (
        accountSelect.selectedOptions[0]?.disabled ||
        accountSelect.selectedOptions[0]?.hidden
    ) {
        accountSelect.value = '';
    }

    if (!email) {
        accountHelp.textContent =
            'Enter the employee email first to find matching staff login accounts.';

    } else if (matches === 0) {
        accountHelp.textContent =
            'No staff login matches this email. Check Admin → Users & Roles. If this is a hired applicant, change their role to the correct staff role first.';

    } else if (available === 0) {
        accountHelp.textContent =
            'A matching staff login exists but is inactive or already linked to another employee.';

    } else {
        accountHelp.textContent =
            'Select the matching staff login. The account will keep its current role and permissions.';
    }
}

// =====================================
// EMAIL CHANGE
// =====================================

employeeEmailInput.addEventListener(
    'input',
    function () {
        updateAccounts(
            document.getElementById('employeeId').value
        );
    }
);

// =====================================
// DEPARTMENT CHANGE
// =====================================

departmentSelect.addEventListener(
    'change',
    function () {
        positionSelect.value = '';
        updatePositions();
    }
);

// =====================================
// ADD EMPLOYEE
// =====================================

document.getElementById(
    'addEmployee'
).addEventListener('click', function () {
    employeeForm.reset();

    document.getElementById(
        'employeeId'
    ).value = '0';

    document.getElementById(
        'employeeDialogTitle'
    ).textContent = 'Add Employee';

    updatePositions();
    updateAccounts(0);

    employeeDialog.showModal();
});

// =====================================
// EDIT EMPLOYEE
// =====================================

function editEmployee(button) {
    const e = JSON.parse(
        button.dataset.record
    );

    employeeForm.reset();

    document.getElementById(
        'employeeDialogTitle'
    ).textContent = 'Edit Employee';

    document.getElementById(
        'employeeId'
    ).value = e.id;

    document.getElementById(
        'employeeCode'
    ).value = e.employee_code;

    document.getElementById(
        'employeeName'
    ).value = e.full_name;

    document.getElementById(
        'employeeEmail'
    ).value = e.email;

    document.getElementById(
        'employeePhone'
    ).value = e.phone;

    departmentSelect.value = String(
        e.department_id
    );

    updatePositions();

    positionSelect.value = String(
        e.position_id
    );

    document.getElementById(
        'employeeHireDate'
    ).value = e.hire_date;

    document.getElementById(
        'employeeType'
    ).value = e.employment_type;

    updateAccounts(e.id);

    accountSelect.value = e.user_id === ''
        ? ''
        : String(e.user_id);

    employeeDialog.showModal();
}

// =====================================
// CONFIRM EMPLOYMENT STATUS
// =====================================

function confirmStatus(button) {
    const deactivate =
        button.dataset.status === 'Active';

    document.getElementById(
        'statusEmployeeId'
    ).value = button.dataset.id;

    document.getElementById(
        'statusMessage'
    ).textContent =
        'Are you sure you want to ' +
        (deactivate ? 'deactivate ' : 'reactivate ') +
        button.dataset.name +
        '?';

    document.getElementById(
        'statusNote'
    ).textContent = deactivate
        ? 'Any linked staff login will also be disabled. Re-enable it separately in Users & Roles if needed.'
        : 'A previously disabled login must be reactivated separately by an Administrator.';

    document.getElementById(
        'statusDialog'
    ).showModal();
}

// =====================================
// EMPLOYEE FILTERS
// =====================================

function filterEmployees() {
    const search = document.getElementById(
        'search'
    ).value.toLowerCase().trim();

    const dept = document.getElementById(
        'departmentFilter'
    ).value;

    const status = document.getElementById(
        'statusFilter'
    ).value;

    let visible = 0;

    for (const row of document.querySelectorAll(
        '#employeesTable tbody tr'
    )) {
        const show =
            row.textContent.toLowerCase().includes(search) &&
            (!dept || row.dataset.dept === dept) &&
            (!status || row.dataset.status === status);

        row.hidden = !show;

        if (show) {
            visible++;
        }
    }

    document.getElementById(
        'noResults'
    ).hidden = visible !== 0;
}

for (const id of [
    'search',
    'departmentFilter',
    'statusFilter'
]) {
    document.getElementById(id).addEventListener(
        id === 'search' ? 'input' : 'change',
        filterEmployees
    );
}

filterEmployees();

// =====================================
// SIDEBAR
// =====================================

document.getElementById(
    'sidebarToggle'
).addEventListener('click', function () {
    document.body.classList.toggle(
        'collapsed'
    );
});

// =====================================
// LOGOUT
// =====================================

document.getElementById(
    'openLogout'
).addEventListener('click', function () {
    document.getElementById(
        'logoutDialog'
    ).showModal();
});
</script>

</body>
</html>