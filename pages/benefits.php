
<?php
require_once __DIR__ . '/../includes/auth.php';

$user = require_login();
$role = (string)($user['role_name'] ?? '');

$canManage = in_array($role, [
    'administrator',
    'hr_officer'
], true);

$canViewAll = $canManage || in_array($role, [
    'payroll_officer',
    'finance_officer'
], true);

$allowedRoles = [
    'administrator',
    'hr_officer',
    'payroll_officer',
    'finance_officer',
    'department_manager',
    'employee'
];

if (!in_array($role, $allowedRoles, true)) {
    http_response_code(403);
    exit('403 Forbidden');
}

// =====================================
// HELPERS
// =====================================

function benDate(string $date): bool
{
    $d = DateTimeImmutable::createFromFormat(
        '!Y-m-d', $date
    );

    return $d !== false &&
        $d->format('Y-m-d') === $date;
}

function benAmount($value): string
{
    $value = trim((string)$value);

    if (!preg_match(
        '/^(?:0|[1-9]\d{0,8})(?:\.\d{1,2})?$/',
        $value
    )) {
        throw new RuntimeException(
            'Enter a valid amount with up to two decimal places.'
        );
    }

    return number_format((float)$value, 2, '.', '');
}

function benPeso($amount): string
{
    return '₱' . number_format((float)$amount, 2);
}

function benGo(string $type, string $message): void
{
    $_SESSION['benefits_flash'] = [
        'type' => $type,
        'message' => $message
    ];

    header('Location: benefits.php', true, 303);
    exit;
}

function benAudit(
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
// SAVE BENEFITS
// =====================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$canManage) {
            throw new RuntimeException(
                'Only Administrator and HR Officer can manage benefits.'
            );
        }

        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh the page.'
            );
        }

        $action = (string)($_POST['action'] ?? '');
        $actor = (int)$user['id'];

        $pdo->beginTransaction();

        // =================================
        // CREATE OR UPDATE BENEFIT TYPE
        // =================================

        if ($action === 'save_type') {
            $id = max(0, (int)($_POST['type_id'] ?? 0));
            $name = trim((string)($_POST['benefit_name'] ?? ''));
            $category = (string)($_POST['category'] ?? '');
            $description = trim(
                (string)($_POST['description'] ?? '')
            );
            $active = (string)($_POST['is_active'] ?? '');

            if (strlen($name) < 2 || strlen($name) > 120) {
                throw new RuntimeException(
                    'Benefit name must contain 2–120 characters.'
                );
            }

            if (!in_array($category, [
                'Government', 'Company', 'Other'
            ], true)) {
                throw new RuntimeException(
                    'Invalid benefit category.'
                );
            }

            if (strlen($description) > 500) {
                throw new RuntimeException(
                    'Description is too long.'
                );
            }

            if (!in_array($active, ['0', '1'], true)) {
                throw new RuntimeException(
                    'Invalid benefit status.'
                );
            }

            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE benefit_types
                     SET benefit_name = ?,
                         category = ?,
                         description = ?,
                         is_active = ?
                     WHERE id = ?'
                );

                $stmt->execute([
                    $name,
                    $category,
                    $description ?: null,
                    (int)$active,
                    $id
                ]);

                $event = 'BENEFIT_TYPE_UPDATE';
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO benefit_types
                     (benefit_name, category, description,
                      is_active, created_by)
                     VALUES (?, ?, ?, ?, ?)'
                );

                $stmt->execute([
                    $name,
                    $category,
                    $description ?: null,
                    (int)$active,
                    $actor
                ]);

                $id = (int)$pdo->lastInsertId();
                $event = 'BENEFIT_TYPE_CREATE';
            }

            benAudit(
                $pdo, $actor, $event,
                "Benefit type #$id: $name"
            );

            $message = 'Benefit type saved successfully.';
        }

        // =================================
        // CREATE OR UPDATE ENROLLMENT
        // =================================

        elseif ($action === 'save_enrollment') {
            $id = max(0, (int)($_POST['enrollment_id'] ?? 0));
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $typeId = (int)($_POST['benefit_type_id'] ?? 0);

            $start = (string)($_POST['start_date'] ?? '');
            $end = trim((string)($_POST['end_date'] ?? ''));
            $end = $end !== '' ? $end : null;

            $employeeAmount = benAmount(
                $_POST['employee_amount'] ?? '0'
            );

            $employerAmount = benAmount(
                $_POST['employer_amount'] ?? '0'
            );

            $status = (string)($_POST['status'] ?? '');
            $remarks = trim(
                (string)($_POST['remarks'] ?? '')
            );

            if ($employeeId < 1 || $typeId < 1) {
                throw new RuntimeException(
                    'Choose an employee and benefit.'
                );
            }

            if (
                !benDate($start) ||
                ($end !== null && !benDate($end)) ||
                ($end !== null && $end < $start)
            ) {
                throw new RuntimeException(
                    'Enter valid enrollment dates.'
                );
            }

            if (!in_array($status, [
                'Active', 'Inactive'
            ], true)) {
                throw new RuntimeException(
                    'Invalid enrollment status.'
                );
            }

            if (strlen($remarks) > 255) {
                throw new RuntimeException(
                    'Remarks cannot exceed 255 characters.'
                );
            }

            // Validate employee.

            $stmt = $pdo->prepare(
                'SELECT id FROM employees
                 WHERE id = ? AND deleted_at IS NULL'
            );

            $stmt->execute([$employeeId]);

            if (!$stmt->fetchColumn()) {
                throw new RuntimeException(
                    'Employee not found.'
                );
            }

            // Validate benefit type.

            $stmt = $pdo->prepare(
                'SELECT is_active
                 FROM benefit_types
                 WHERE id = ?'
            );

            $stmt->execute([$typeId]);
            $typeActive = $stmt->fetchColumn();

            if ($typeActive === false) {
                throw new RuntimeException(
                    'Benefit type not found.'
                );
            }

            if (
                (int)$typeActive !== 1 &&
                $status === 'Active'
            ) {
                throw new RuntimeException(
                    'Cannot activate an enrollment under an inactive benefit type.'
                );
            }

            // Prevent overlapping active
            // enrollments for same benefit.

            if ($status === 'Active') {
                $stmt = $pdo->prepare(
                    "SELECT id
                     FROM employee_benefit_enrollments
                     WHERE employee_id = ?
                       AND benefit_type_id = ?
                       AND status = 'Active'
                       AND id <> ?
                       AND start_date <=
                           COALESCE(?, '9999-12-31')
                       AND (
                           end_date IS NULL
                           OR end_date >= ?
                       )
                     LIMIT 1
                     FOR UPDATE"
                );

                $stmt->execute([
                    $employeeId,
                    $typeId,
                    $id,
                    $end,
                    $start
                ]);

                if ($stmt->fetchColumn()) {
                    throw new RuntimeException(
                        'Employee already has an overlapping active enrollment for this benefit.'
                    );
                }
            }

            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE employee_benefit_enrollments
                     SET employee_id = ?,
                         benefit_type_id = ?,
                         start_date = ?,
                         end_date = ?,
                         employee_amount = ?,
                         employer_amount = ?,
                         status = ?,
                         remarks = ?
                     WHERE id = ?'
                );

                $stmt->execute([
                    $employeeId,
                    $typeId,
                    $start,
                    $end,
                    $employeeAmount,
                    $employerAmount,
                    $status,
                    $remarks ?: null,
                    $id
                ]);

                $event = 'EMPLOYEE_BENEFIT_UPDATE';
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO employee_benefit_enrollments
                     (
                        employee_id,
                        benefit_type_id,
                        start_date,
                        end_date,
                        employee_amount,
                        employer_amount,
                        status,
                        remarks,
                        created_by
                     )
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );

                $stmt->execute([
                    $employeeId,
                    $typeId,
                    $start,
                    $end,
                    $employeeAmount,
                    $employerAmount,
                    $status,
                    $remarks ?: null,
                    $actor
                ]);

                $id = (int)$pdo->lastInsertId();
                $event = 'EMPLOYEE_BENEFIT_CREATE';
            }

            benAudit(
                $pdo,
                $actor,
                $event,
                "Enrollment #$id for employee #$employeeId"
            );

            $message = 'Employee benefit saved successfully.';
        }

        // =================================
        // DEACTIVATE ENROLLMENT
        // =================================

        elseif ($action === 'deactivate') {
            $id = (int)($_POST['enrollment_id'] ?? 0);

            if ($id < 1) {
                throw new RuntimeException(
                    'Invalid enrollment.'
                );
            }

            $stmt = $pdo->prepare(
                "UPDATE employee_benefit_enrollments
                 SET status = 'Inactive'
                 WHERE id = ?"
            );

            $stmt->execute([$id]);

            benAudit(
                $pdo,
                $actor,
                'EMPLOYEE_BENEFIT_DEACTIVATE',
                "Deactivated benefit enrollment #$id"
            );

            $message = 'Enrollment deactivated.';
        }

        else {
            throw new RuntimeException(
                'Unknown action.'
            );
        }

        $pdo->commit();
        benGo('success', $message);

    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        benGo('error', $e->getMessage());

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Benefits: ' . $e->getMessage());

        benGo(
            'error',
            'Unable to save. Check duplicate entries and database setup.'
        );
    }
}

// =====================================
// LOAD DATA
// =====================================

$flash = $_SESSION['benefits_flash'] ?? null;
unset($_SESSION['benefits_flash']);

$types = [];
$employees = [];
$enrollments = [];
$error = '';

$search = trim((string)($_GET['search'] ?? ''));
$filterStatus = (string)($_GET['status'] ?? 'All');

if (!in_array(
    $filterStatus,
    ['All', 'Active', 'Inactive'],
    true
)) {
    $filterStatus = 'All';
}

try {
    $types = $pdo->query(
        'SELECT *
         FROM benefit_types
         ORDER BY benefit_name'
    )->fetchAll(PDO::FETCH_ASSOC);

    if ($canManage) {
        $employees = $pdo->query(
            'SELECT id, employee_code, full_name
             FROM employees
             WHERE deleted_at IS NULL
             ORDER BY full_name'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    $sql = '
        SELECT
            eb.*,
            e.employee_code,
            e.full_name AS employee_name,
            bt.benefit_name,
            bt.category

        FROM employee_benefit_enrollments eb

        JOIN employees e
            ON e.id = eb.employee_id

        JOIN benefit_types bt
            ON bt.id = eb.benefit_type_id

        WHERE e.deleted_at IS NULL
    ';

    $params = [];

    // Employees and Department Managers
    // can see their own benefits only.

    if (!$canViewAll) {
        $sql .= ' AND e.user_id = ?';
        $params[] = (int)$user['id'];
    }

    if ($filterStatus !== 'All') {
        $sql .= ' AND eb.status = ?';
        $params[] = $filterStatus;
    }

    if ($search !== '') {
        if (strlen($search) > 100) {
            throw new RuntimeException(
                'Search is too long.'
            );
        }

        $sql .= '
            AND (
                e.full_name LIKE ?
                OR e.employee_code LIKE ?
                OR bt.benefit_name LIKE ?
            )
        ';

        $like = '%' . $search . '%';

        array_push(
            $params,
            $like,
            $like,
            $like
        );
    }

    $sql .= '
        ORDER BY
            e.full_name,
            bt.benefit_name,
            eb.start_date DESC
        LIMIT 300
    ';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $enrollments = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

} catch (Throwable $e) {
    error_log(
        'Benefits load: ' . $e->getMessage()
    );

    $error = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Unable to load Benefits. Run the SQL setup first.';
}

$activeCount = count(array_filter(
    $enrollments,
    fn($r) => $r['status'] === 'Active'
));

$roleLabel = ucwords(
    str_replace('_', ' ', $role)
);
?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<title>Employee Benefits | HR &amp; Payroll</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.bn-page {
    color: #293a2e;
}

.bn-page * {
    box-sizing: border-box;
}

.bn-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin: 25px 0 18px;
}

.bn-head h1 {
    font-size: 27px;
    margin: 0 0 5px;
}

.bn-muted {
    color: #708075;
    font-size: 13px;
    line-height: 1.5;
}

.bn-panel {
    background: #fff;
    border: 1px solid #e2eae3;
    border-radius: 13px;
    padding: 19px;
    margin-bottom: 15px;
}

.bn-panel h2 {
    font-size: 17px;
    margin: 0 0 12px;
}

.bn-actions {
    display: flex;
    align-items: center;
    gap: 9px;
    flex-wrap: wrap;
}

.bn-btn {
    border: 0;
    border-radius: 9px;
    background: #68876e;
    color: #fff;
    padding: 10px 15px;
    min-height: 40px;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none;
}

.bn-btn:hover {
    background: #4d6d55;
}

.bn-btn.secondary {
    background: #edf3ed;
    color: #466b4d;
}

.bn-btn.danger {
    background: #f9eded;
    color: #a34444;
}

.bn-stats {
    display: grid;
    grid-template-columns:
        repeat(3, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 15px;
}

.bn-stat {
    background: white;
    border: 1px solid #e2eae3;
    border-radius: 12px;
    padding: 17px;
}

.bn-stat strong {
    display: block;
    margin-top: 7px;
    font-size: 24px;
    color: #4e7156;
}

.bn-alert {
    border-radius: 9px;
    padding: 12px 14px;
    margin-bottom: 15px;
    background: #f8f4e9;
    color: #765d37;
    font-size: 13px;
    line-height: 1.55;
}

.bn-alert.success {
    background: #e4f1e6;
    color: #336b41;
}

.bn-alert.error {
    background: #fbe9e9;
    color: #963d3d;
}

.bn-flex {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 13px;
}

.bn-filter {
    display: flex;
    gap: 9px;
    flex-wrap: wrap;
    align-items: center;
    margin: 12px 0;
}

.bn-filter input,
.bn-filter select {
    padding: 10px 12px;
    border: 1px solid #dce5dd;
    border-radius: 8px;
    background: #fff;
    font: inherit;
    font-size: 13px;
}

.bn-scroll {
    overflow-x: auto;
}

.bn-table {
    width: 100%;
    min-width: 800px;
    border-collapse: collapse;
}

.bn-table th,
.bn-table td {
    padding: 11px 9px;
    border-bottom: 1px solid #edf1ed;
    text-align: left;
    font-size: 12px;
    vertical-align: middle;
}

.bn-table th {
    background: #f7faf7;
    color: #68796c;
    font-weight: 700;
}

.bn-table small {
    display: block;
    color: #788579;
    margin-top: 3px;
}

.bn-tag {
    display: inline-block;
    border-radius: 20px;
    padding: 5px 9px;
    background: #e6f2e8;
    color: #356944;
    font-size: 11px;
    font-weight: 700;
}

.bn-tag.inactive {
    background: #f0f1f0;
    color: #758076;
}

.bn-dialog {
    border: 1px solid #dce6de;
    border-radius: 15px;
    padding: 24px;
    width: min(520px, 94vw);
    max-height: 90vh;
    overflow-y: auto;
    color: #293a2e;
}

.bn-dialog::backdrop {
    background: rgba(15, 28, 18, .55);
}

.bn-dialog h2 {
    margin: 0 0 10px;
    font-size: 19px;
}

.bn-form {
    display: grid;
    grid-template-columns:
        repeat(2, minmax(0, 1fr));
    gap: 13px;
    margin-top: 15px;
}

.bn-form .full {
    grid-column: 1 / -1;
}

.bn-form label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 5px;
}

.bn-form input,
.bn-form select,
.bn-form textarea {
    width: 100%;
    min-width: 0;
    padding: 11px;
    border: 1px solid #dce6dd;
    border-radius: 8px;
    background: white;
    font: inherit;
    font-size: 13px;
}

.bn-dialog-actions {
    display: flex;
    justify-content: flex-end;
    gap: 9px;
    margin-top: 20px;
}

@media (max-width: 700px) {
    .bn-stats,
    .bn-form {
        grid-template-columns: 1fr;
    }

    .bn-form .full {
        grid-column: auto;
    }

    .bn-head h1 {
        font-size: 24px;
    }

    .bn-panel {
        padding: 15px;
    }

    .bn-filter input,
    .bn-filter select {
        width: 100%;
    }
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <?php
    require __DIR__ . '/../includes/sidebar.php';
    ?>

    <main class="dashboard-main bn-page">

        <header class="topbar">
            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="bn-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>
        </header>

        <div class="bn-head">
            <div>
                <h1>
                    <?= $canViewAll
                        ? 'Employee Benefits Management'
                        : 'My Benefits' ?>
                </h1>

                <p class="bn-muted">
                    Track benefit enrollments and
                    reference contribution amounts.
                </p>
            </div>

            <?php if ($canManage): ?>
                <div class="bn-actions">
                    <button
                        class="bn-btn secondary"
                        type="button"
                        id="newType"
                    >
                        + Benefit Type
                    </button>

                    <button
                        class="bn-btn"
                        type="button"
                        id="newEnrollment"
                    >
                        + Assign Benefit
                    </button>
                </div>
            <?php endif; ?>
        </div>

        <div class="bn-alert">
            Benefit amounts here are reference values only.
            They are <strong>not automatically added to or
            deducted from payroll</strong>. Verify actual
            contribution rates and eligibility separately.
        </div>

        <?php if ($flash): ?>
            <div class="bn-alert <?= escape($flash['type']) ?>">
                <?= escape($flash['message']) ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="bn-alert error">
                <?= escape($error) ?>
            </div>
        <?php endif; ?>

        <div class="bn-stats">
            <div class="bn-stat">
                <span class="bn-muted">
                    Visible Enrollments
                </span>
                <strong>
                    <?= count($enrollments) ?>
                </strong>
            </div>

            <div class="bn-stat">
                <span class="bn-muted">
                    Active Enrollments
                </span>
                <strong>
                    <?= $activeCount ?>
                </strong>
            </div>

            <div class="bn-stat">
                <span class="bn-muted">
                    Benefit Types
                </span>
                <strong>
                    <?= count($types) ?>
                </strong>
            </div>
        </div>

        <!-- BENEFIT TYPES -->
        <?php if ($canManage): ?>

            <section class="bn-panel">

                <div class="bn-flex">
                    <div>
                        <h2>Benefit Types</h2>
                        <p class="bn-muted">
                            Manage available benefit categories.
                        </p>
                    </div>
                </div>

                <div class="bn-scroll">
                    <table class="bn-table">
                        <thead>
                            <tr>
                                <th>Benefit Name</th>
                                <th>Category</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php foreach ($types as $t): ?>
                            <tr>
                                <td>
                                    <strong>
                                        <?= escape($t['benefit_name']) ?>
                                    </strong>
                                    <small>
                                        <?= escape(
                                            $t['description'] ?? ''
                                        ) ?>
                                    </small>
                                </td>

                                <td>
                                    <?= escape($t['category']) ?>
                                </td>

                                <td>
                                    <span class="bn-tag <?= $t['is_active']
                                        ? ''
                                        : 'inactive' ?>">
                                        <?= $t['is_active']
                                            ? 'Active'
                                            : 'Inactive' ?>
                                    </span>
                                </td>

                                <td>
                                    <button
                                        type="button"
                                        class="bn-btn secondary"
                                        data-edit-type
                                        data-id="<?= (int)$t['id'] ?>"
                                        data-name="<?= escape($t['benefit_name']) ?>"
                                        data-category="<?= escape($t['category']) ?>"
                                        data-description="<?= escape($t['description'] ?? '') ?>"
                                        data-active="<?= (int)$t['is_active'] ?>"
                                    >
                                        Edit
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$types): ?>
                            <tr>
                                <td colspan="4">
                                    No benefit types yet.
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            </section>

        <?php endif; ?>

        <!-- EMPLOYEE ENROLLMENTS -->
        <section class="bn-panel">

            <div class="bn-flex">
                <div>
                    <h2>
                        <?= $canViewAll
                            ? 'Employee Benefit Enrollments'
                            : 'My Enrollments' ?>
                    </h2>
                    <p class="bn-muted">
                        Benefit records and enrollment dates.
                    </p>
                </div>
            </div>

            <form
                method="GET"
                class="bn-filter"
            >
                <input
                    name="search"
                    maxlength="100"
                    placeholder="Search employee or benefit"
                    value="<?= escape($search) ?>"
                >

                <select name="status">
                    <option value="All" <?= $filterStatus === 'All'
                        ? 'selected' : '' ?>>
                        All Statuses
                    </option>
                    <option value="Active" <?= $filterStatus === 'Active'
                        ? 'selected' : '' ?>>
                        Active
                    </option>
                    <option value="Inactive" <?= $filterStatus === 'Inactive'
                        ? 'selected' : '' ?>>
                        Inactive
                    </option>
                </select>

                <button class="bn-btn" type="submit">
                    Search
                </button>

                <a
                    href="benefits.php"
                    class="bn-btn secondary"
                >
                    Clear
                </a>
            </form>

            <div class="bn-scroll">
                <table class="bn-table">

                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Benefit</th>
                            <th>Coverage Dates</th>
                            <th>Employee Reference</th>
                            <th>Employer Reference</th>
                            <th>Status</th>
                            <?php if ($canManage): ?>
                                <th>Action</th>
                            <?php endif; ?>
                        </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($enrollments as $r): ?>
                        <tr>
                            <td>
                                <strong>
                                    <?= escape($r['employee_name']) ?>
                                </strong>
                                <small>
                                    <?= escape($r['employee_code']) ?>
                                </small>
                            </td>

                            <td>
                                <?= escape($r['benefit_name']) ?>
                                <small>
                                    <?= escape($r['category']) ?>
                                </small>
                            </td>

                            <td>
                                <?= escape($r['start_date']) ?>
                                <small>
                                    To:
                                    <?= escape(
                                        $r['end_date'] ?? 'Ongoing'
                                    ) ?>
                                </small>
                            </td>

                            <td>
                                <?= benPeso($r['employee_amount']) ?>
                            </td>

                            <td>
                                <?= benPeso($r['employer_amount']) ?>
                            </td>

                            <td>
                                <span class="bn-tag <?= $r['status'] === 'Active'
                                    ? ''
                                    : 'inactive' ?>">
                                    <?= escape($r['status']) ?>
                                </span>
                            </td>

                            <?php if ($canManage): ?>
                                <td>
                                    <div class="bn-actions">

                                        <button
                                            class="bn-btn secondary"
                                            type="button"
                                            data-edit-enrollment
                                            data-id="<?= (int)$r['id'] ?>"
                                            data-employee="<?= (int)$r['employee_id'] ?>"
                                            data-type="<?= (int)$r['benefit_type_id'] ?>"
                                            data-start="<?= escape($r['start_date']) ?>"
                                            data-end="<?= escape($r['end_date'] ?? '') ?>"
                                            data-employee-amount="<?= escape($r['employee_amount']) ?>"
                                            data-employer-amount="<?= escape($r['employer_amount']) ?>"
                                            data-status="<?= escape($r['status']) ?>"
                                            data-remarks="<?= escape($r['remarks'] ?? '') ?>"
                                        >
                                            Edit
                                        </button>

                                        <?php if ($r['status'] === 'Active'): ?>
                                            <button
                                                class="bn-btn danger"
                                                type="button"
                                                data-deactivate
                                                data-id="<?= (int)$r['id'] ?>"
                                                data-name="<?= escape($r['employee_name']) ?>"
                                                data-benefit="<?= escape($r['benefit_name']) ?>"
                                            >
                                                Deactivate
                                            </button>
                                        <?php endif; ?>

                                    </div>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$enrollments): ?>
                        <tr>
                            <td colspan="<?= $canManage ? 7 : 6 ?>">
                                No benefit enrollments found.
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <p class="bn-muted">
                Showing up to 300 matching records.
                Active is the saved enrollment status;
                always check the coverage dates as well.
            </p>
        </section>

    </main>
</div>

<!-- =================================
     BENEFIT TYPE DIALOG
================================= -->
<?php if ($canManage): ?>

<dialog class="bn-dialog" id="typeDialog">
    <h2 id="typeTitle">New Benefit Type</h2>

    <form method="POST">
        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >
        <input type="hidden" name="action" value="save_type">
        <input type="hidden" name="type_id" id="typeId">

        <div class="bn-form">
            <div class="full">
                <label for="typeName">Benefit Name</label>
                <input
                    id="typeName"
                    name="benefit_name"
                    maxlength="120"
                    required
                    placeholder="e.g. Health Insurance"
                >
            </div>

            <div>
                <label for="typeCategory">Category</label>
                <select
                    id="typeCategory"
                    name="category"
                    required
                >
                    <option value="Government">Government</option>
                    <option value="Company">Company</option>
                    <option value="Other">Other</option>
                </select>
            </div>

            <div>
                <label for="typeActive">Status</label>
                <select id="typeActive" name="is_active">
                    <option value="1">Active</option>
                    <option value="0">Inactive</option>
                </select>
            </div>

            <div class="full">
                <label for="typeDescription">Description</label>
                <textarea
                    id="typeDescription"
                    name="description"
                    maxlength="500"
                    rows="3"
                ></textarea>
            </div>
        </div>

        <div class="bn-dialog-actions">
            <button
                class="bn-btn secondary"
                type="button"
                data-close="typeDialog"
            >
                Cancel
            </button>
            <button class="bn-btn" type="submit">
                Save Benefit
            </button>
        </div>
    </form>
</dialog>

<!-- =================================
     EMPLOYEE ENROLLMENT DIALOG
================================= -->

<dialog class="bn-dialog" id="enrollmentDialog">
    <h2 id="enrollmentTitle">Assign Employee Benefit</h2>

    <form method="POST">
        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="save_enrollment"
        >

        <input
            type="hidden"
            name="enrollment_id"
            id="enrollmentId"
        >

        <div class="bn-form">
            <div class="full">
                <label for="employeeId">Employee</label>
                <select
                    id="employeeId"
                    name="employee_id"
                    required
                >
                    <option value="">Select employee</option>

                    <?php foreach ($employees as $e): ?>
                        <option value="<?= (int)$e['id'] ?>">
                            <?= escape(
                                $e['employee_code'] .
                                ' — ' .
                                $e['full_name']
                            ) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="full">
                <label for="benefitTypeId">Benefit</label>
                <select
                    id="benefitTypeId"
                    name="benefit_type_id"
                    required
                >
                    <option value="">Select benefit</option>

                    <?php foreach ($types as $t): ?>
                        <option value="<?= (int)$t['id'] ?>">
                            <?= escape($t['benefit_name']) ?>
                            <?= $t['is_active']
                                ? ''
                                : ' (Inactive)' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="benefitStart">Start Date</label>
                <input
                    type="date"
                    id="benefitStart"
                    name="start_date"
                    required
                >
            </div>

            <div>
                <label for="benefitEnd">
                    End Date (Optional)
                </label>
                <input
                    type="date"
                    id="benefitEnd"
                    name="end_date"
                >
            </div>

            <div>
                <label for="employeeAmount">
                    Employee Reference Amount (₱)
                </label>
                <input
                    type="number"
                    step="0.01"
                    min="0"
                    id="employeeAmount"
                    name="employee_amount"
                    value="0"
                    required
                >
            </div>

            <div>
                <label for="employerAmount">
                    Employer Reference Amount (₱)
                </label>
                <input
                    type="number"
                    step="0.01"
                    min="0"
                    id="employerAmount"
                    name="employer_amount"
                    value="0"
                    required
                >
            </div>

            <div class="full">
                <label for="enrollmentStatus">
                    Enrollment Status
                </label>
                <select
                    id="enrollmentStatus"
                    name="status"
                >
                    <option value="Active">Active</option>
                    <option value="Inactive">Inactive</option>
                </select>
            </div>

            <div class="full">
                <label for="benefitRemarks">Remarks</label>
                <textarea
                    id="benefitRemarks"
                    name="remarks"
                    maxlength="255"
                    rows="3"
                ></textarea>
            </div>
        </div>

        <p class="bn-muted">
            Amounts are reference values only.
            No automatic payroll deduction is created.
        </p>

        <div class="bn-dialog-actions">
            <button
                class="bn-btn secondary"
                type="button"
                data-close="enrollmentDialog"
            >
                Cancel
            </button>
            <button class="bn-btn" type="submit">
                Save Enrollment
            </button>
        </div>
    </form>
</dialog>

<!-- =================================
     CUSTOM DEACTIVATION CONFIRMATION
================================= -->

<dialog class="bn-dialog" id="deactivateDialog">
    <h2>Deactivate Benefit?</h2>
    <p class="bn-muted" id="deactivateText"></p>

    <form method="POST">
        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >
        <input
            type="hidden"
            name="action"
            value="deactivate"
        >
        <input
            type="hidden"
            name="enrollment_id"
            id="deactivateId"
        >

        <div class="bn-dialog-actions">
            <button
                class="bn-btn secondary"
                type="button"
                data-close="deactivateDialog"
            >
                Cancel
            </button>
            <button
                class="bn-btn danger"
                type="submit"
            >
                Confirm Deactivation
            </button>
        </div>
    </form>
</dialog>

<?php endif; ?>

<!-- LOGOUT -->
<dialog class="bn-dialog" id="logoutDialog">
    <h2>Confirm Logout</h2>
    <p class="bn-muted">
        Are you sure you want to log out?
    </p>

    <div class="bn-dialog-actions">
        <button
            type="button"
            class="bn-btn secondary"
            data-close="logoutDialog"
        >
            Cancel
        </button>

        <form action="../logout.php" method="POST">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >
            <button class="bn-btn" type="submit">
                Log Out
            </button>
        </form>
    </div>
</dialog>

<script>
const el = id => document.getElementById(id);

// =====================================
// SIDEBAR / LOGOUT
// =====================================

el('sidebarToggle')?.addEventListener('click', () => {
    document.body.classList.toggle('collapsed');
});

el('openLogout')?.addEventListener('click', () => {
    el('logoutDialog').showModal();
});

document.querySelectorAll('[data-close]').forEach(btn => {
    btn.addEventListener('click', () => {
        el(btn.dataset.close).close();
    });
});

// =====================================
// BENEFIT TYPES
// =====================================

el('newType')?.addEventListener('click', () => {
    el('typeId').value = '';
    el('typeName').value = '';
    el('typeCategory').value = 'Company';
    el('typeActive').value = '1';
    el('typeDescription').value = '';
    el('typeTitle').textContent = 'New Benefit Type';
    el('typeDialog').showModal();
});

document.querySelectorAll('[data-edit-type]').forEach(btn => {
    btn.addEventListener('click', () => {
        el('typeId').value = btn.dataset.id;
        el('typeName').value = btn.dataset.name;
        el('typeCategory').value = btn.dataset.category;
        el('typeActive').value = btn.dataset.active;
        el('typeDescription').value =
            btn.dataset.description;

        el('typeTitle').textContent = 'Edit Benefit Type';
        el('typeDialog').showModal();
    });
});

// =====================================
// EMPLOYEE ENROLLMENTS
// =====================================

el('newEnrollment')?.addEventListener('click', () => {
    el('enrollmentId').value = '';
    el('employeeId').value = '';
    el('benefitTypeId').value = '';
    el('benefitStart').value = '';
    el('benefitEnd').value = '';
    el('employeeAmount').value = '0';
    el('employerAmount').value = '0';
    el('enrollmentStatus').value = 'Active';
    el('benefitRemarks').value = '';

    el('enrollmentTitle').textContent =
        'Assign Employee Benefit';

    el('enrollmentDialog').showModal();
});

document.querySelectorAll(
    '[data-edit-enrollment]'
).forEach(btn => {
    btn.addEventListener('click', () => {
        el('enrollmentId').value = btn.dataset.id;
        el('employeeId').value = btn.dataset.employee;
        el('benefitTypeId').value = btn.dataset.type;
        el('benefitStart').value = btn.dataset.start;
        el('benefitEnd').value = btn.dataset.end;
        el('employeeAmount').value =
            btn.dataset.employeeAmount;
        el('employerAmount').value =
            btn.dataset.employerAmount;
        el('enrollmentStatus').value =
            btn.dataset.status;
        el('benefitRemarks').value =
            btn.dataset.remarks;

        el('enrollmentTitle').textContent =
            'Edit Employee Benefit';

        el('enrollmentDialog').showModal();
    });
});

// =====================================
// CUSTOM DEACTIVATION
// =====================================

document.querySelectorAll(
    '[data-deactivate]'
).forEach(btn => {
    btn.addEventListener('click', () => {
        el('deactivateId').value = btn.dataset.id;

        el('deactivateText').textContent =
            'Deactivate ' +
            btn.dataset.benefit +
            ' for ' +
            btn.dataset.name +
            '? The record will be retained.';

        el('deactivateDialog').showModal();
    });
});
</script>

<?php
$widget = __DIR__ .
    '/../includes/account_widget.php';

if (is_file($widget)) {
    require $widget;
}
?>

</body>
</html>
