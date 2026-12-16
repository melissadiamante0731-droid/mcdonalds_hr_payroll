<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

date_default_timezone_set('Asia/Manila');

$user = require_login();
$role = (string) ($user['role_name'] ?? '');

$allowedRoles = [
    'administrator',
    'hr_officer',
    'payroll_officer'
];

if (!in_array($role, $allowedRoles, true)) {
    http_response_code(403);
    exit('403 Forbidden: Salary settings access denied.');
}

/* =========================================
   VALIDATION HELPERS
========================================= */

function paySettingPositiveId($value): int
{
    $id = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false || $id === null) {
        throw new RuntimeException('Invalid employee selected.');
    }

    return (int) $id;
}

function paySettingMoney($value): string
{
    $value = trim((string) $value);

    if (
        !preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/', $value) ||
        (float) $value <= 0
    ) {
        throw new RuntimeException(
            'Enter a valid basic rate greater than zero.'
        );
    }

    return number_format((float) $value, 2, '.', '');
}

function paySettingHours($value): string
{
    $value = trim((string) $value);

    if (
        !preg_match('/^(?:0|[1-9][0-9]?)(?:\.[0-9]{1,2})?$/', $value) ||
        (float) $value <= 0 ||
        (float) $value > 24
    ) {
        throw new RuntimeException(
            'Standard hours must be between 0 and 24.'
        );
    }

    return number_format((float) $value, 2, '.', '');
}

function paySettingMultiplier($value): ?string
{
    $value = trim((string) $value);

    if ($value === '') {
        return null;
    }

    if (
        !preg_match('/^(?:0|[1-9][0-9]?)(?:\.[0-9]{1,3})?$/', $value) ||
        (float) $value < 1 ||
        (float) $value > 10
    ) {
        throw new RuntimeException(
            'Overtime multiplier must be between 1 and 10.'
        );
    }

    return number_format((float) $value, 3, '.', '');
}

/* =========================================
   SAVE SALARY SETTINGS
========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $kind = 'error';
    $message = '';

    try {
        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh and retry.'
            );
        }

        if (($_POST['action'] ?? '') !== 'save_pay_settings') {
            throw new RuntimeException('Unknown action.');
        }

        $employeeId = paySettingPositiveId(
            $_POST['employee_id'] ?? null
        );

        $payType = (string) ($_POST['pay_type'] ?? '');

        if (!in_array($payType, ['Hourly', 'Daily'], true)) {
            throw new RuntimeException('Select Hourly or Daily pay.');
        }

        $rate = paySettingMoney($_POST['basic_rate'] ?? '');
        $hours = paySettingHours($_POST['standard_hours_per_day'] ?? '');
        $multiplier = paySettingMultiplier(
            $_POST['overtime_multiplier'] ?? ''
        );

        $actorId = (int) ($user['id'] ?? 0);

        if ($actorId <= 0) {
            throw new RuntimeException('Invalid logged-in user.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT id, employee_code, employment_status
             FROM employees
             WHERE id = ?
               AND deleted_at IS NULL
             FOR UPDATE'
        );

        $stmt->execute([$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$employee) {
            throw new RuntimeException('Employee not found.');
        }

        if ($employee['employment_status'] !== 'Active') {
            throw new RuntimeException(
                'Only active employees can have salary settings updated.'
            );
        }

        $stmt = $pdo->prepare(
            'INSERT INTO employee_pay_settings
                (
                    employee_id,
                    pay_type,
                    basic_rate,
                    standard_hours_per_day,
                    overtime_multiplier,
                    updated_by
                )
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                pay_type = VALUES(pay_type),
                basic_rate = VALUES(basic_rate),
                standard_hours_per_day = VALUES(standard_hours_per_day),
                overtime_multiplier = VALUES(overtime_multiplier),
                updated_by = VALUES(updated_by)'
        );

        $stmt->execute([
            $employeeId,
            $payType,
            $rate,
            $hours,
            $multiplier,
            $actorId
        ]);

        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs
                (actor_user_id, action, details)
             VALUES (?, ?, ?)'
        );

        $stmt->execute([
            $actorId,
            'PAY_RATE_SAVE',
            'Salary settings saved for employee ' .
                $employee['employee_code']
        ]);

        $pdo->commit();

        $kind = 'success';
        $message = 'Salary settings saved successfully.';

    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $e->getMessage();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Salary settings: ' . $e->getMessage());

        $message = 'Unable to save salary settings. Check the payroll database tables.';
    }

    $_SESSION['pay_settings_flash'] = [
        'kind' => $kind,
        'message' => $message
    ];

    header('Location: pay_settings.php', true, 303);
    exit;
}

/* =========================================
   FLASH MESSAGE
========================================= */

$flash = $_SESSION['pay_settings_flash'] ?? null;
unset($_SESSION['pay_settings_flash']);

/* =========================================
   EMPLOYEE RECORDS
========================================= */

try {
    $employees = $pdo->query(
        'SELECT
            e.id,
            e.employee_code,
            e.full_name,
            e.email,
            e.employment_status,
            d.department_name,
            p.position_name,
            s.pay_type,
            s.basic_rate,
            s.standard_hours_per_day,
            s.overtime_multiplier,
            s.updated_at
         FROM employees e
         LEFT JOIN departments d
            ON d.id = e.department_id
         LEFT JOIN positions p
            ON p.id = e.position_id
         LEFT JOIN employee_pay_settings s
            ON s.employee_id = e.id
         WHERE e.deleted_at IS NULL
         ORDER BY e.full_name ASC, e.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('Salary settings query: ' . $e->getMessage());

    http_response_code(500);
    exit('Unable to open Salary Settings. Check the employee and payroll database tables.');
}

$total = count($employees);
$configured = 0;

foreach ($employees as $employee) {
    if ($employee['pay_type'] !== null) {
        $configured++;
    }
}

$roleLabel = ucwords(str_replace('_', ' ', $role));

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Salary Settings | McDonald's San Pedro Bayan</title>

    <link rel="stylesheet" href="../css/style.css">

    <style>
        .ps-head {
            margin: 27px 0 20px;
        }

        .ps-head h1 {
            font-size: 30px;
            margin: 0 0 7px;
            color: #252525;
        }

        .ps-muted {
            color: #737373;
            font-size: 14px;
            line-height: 1.5;
        }

        .payroll-module-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 9px;
            margin: 0 0 22px;
            padding: 12px;
            background: #fff;
            border: 1px solid #e7e7e7;
            border-radius: 12px;
        }

        .payroll-module-nav a {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 10px 13px;
            border: 1px solid #e7e7e7;
            border-radius: 8px;
            color: #333;
            background: #fff;
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
        }

        .payroll-module-nav a:hover,
        .payroll-module-nav a.active {
            color: #252525;
            border-color: #ffc72c;
            background: #fff4d6;
        }

        .payroll-module-nav .nav-icon {
            color: #b51f18;
        }

        .ps-stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 20px;
        }

        .ps-stats .dashboard-card {
            border: 1px solid #e7e7e7;
            border-top: 4px solid #ffc72c;
            border-radius: 12px;
            padding: 20px;
        }

        .ps-stats strong {
            display: block;
            font-size: 30px;
            color: #DA291C;
            margin-top: 8px;
        }

        .ps-panel {
            margin-bottom: 20px;
            padding: 22px;
            border: 1px solid #e7e7e7;
            border-radius: 12px;
            background: #fff;
        }

        .ps-panel h2 {
            margin: 0 0 14px;
            font-size: 21px;
            color: #252525;
        }

        .ps-note {
            background: #fff9e6;
            border: 1px solid #f1d77e;
            border-left: 4px solid #ffc72c;
            padding: 13px 15px;
            border-radius: 8px;
            margin-bottom: 17px;
            color: #514525;
            font-size: 14px;
            line-height: 1.6;
        }

        .ps-search {
            border: 1px solid #d9d9d9;
            border-radius: 9px;
            background: #fff;
            padding: 12px 14px;
            font-size: 14px;
            width: min(380px, 100%);
            margin: 0 0 16px;
            color: #252525;
            outline: none;
        }

        .ps-search:focus {
            border-color: #DA291C;
            box-shadow: 0 0 0 3px rgba(218, 41, 28, .10);
        }

        .ps-scroll {
            width: 100%;
            overflow-x: auto;
            border: 1px solid #e5e5e5;
            border-radius: 11px;
        }

        .ps-table {
            width: 100%;
            min-width: 1120px;
            border-collapse: separate;
            border-spacing: 0;
            table-layout: fixed;
            background: #fff;
        }

        .ps-table th,
        .ps-table td {
            text-align: left;
            padding: 15px 13px;
            border-bottom: 1px solid #ededed;
            font-size: 13px;
            vertical-align: middle;
            overflow-wrap: anywhere;
        }

        .ps-table th {
            background: #252525;
            color: #fff;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: .3px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .ps-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ps-table tbody tr:hover {
            background: #fffaf0;
        }

        .ps-table td strong {
            display: block;
            color: #252525;
            font-size: 13px;
            line-height: 1.45;
        }

        .ps-table small {
            display: block;
            color: #777;
            margin-top: 5px;
            font-size: 11px;
            line-height: 1.45;
        }

        .ps-table th:nth-child(1),
        .ps-table td:nth-child(1) { width: 22%; }

        .ps-table th:nth-child(2),
        .ps-table td:nth-child(2) { width: 16%; }

        .ps-table th:nth-child(3),
        .ps-table td:nth-child(3) { width: 15%; }

        .ps-table th:nth-child(4),
        .ps-table td:nth-child(4) { width: 11%; }

        .ps-table th:nth-child(5),
        .ps-table td:nth-child(5) { width: 12%; }

        .ps-table th:nth-child(6),
        .ps-table td:nth-child(6) { width: 11%; }

        .ps-table th:nth-child(7),
        .ps-table td:nth-child(7) { width: 13%; }

        .ps-chip {
            display: inline-block;
            border-radius: 20px;
            padding: 6px 10px;
            background: #fff3c4;
            color: #725500;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .ps-chip.unset {
            background: #eee;
            color: #555;
        }

        .ps-chip.inactive {
            background: #fce8e6;
            color: #a3261c;
        }

        .ps-btn {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            border: 0;
            border-radius: 8px;
            background: #DA291C;
            color: #fff;
            padding: 10px 14px;
            min-height: 39px;
            font: inherit;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }

        .ps-btn:hover {
            background: #B51F16;
            color: #fff;
        }

        .ps-btn.secondary {
            background: #252525;
            color: #fff;
        }

        .ps-btn.secondary:hover {
            background: #444;
        }

        .ps-flash {
            padding: 13px 15px;
            border-radius: 9px;
            margin-bottom: 17px;
            font-size: 14px;
            font-weight: 600;
        }

        .ps-flash.success {
            background: #fff3c4;
            border: 1px solid #f1d77e;
            color: #624b00;
        }

        .ps-flash.error {
            background: #fce8e6;
            border: 1px solid #efc2bd;
            color: #9d241a;
        }

        .ps-dialog {
            border: 1px solid #e5e5e5;
            border-top: 5px solid #DA291C;
            border-radius: 15px;
            background: #fff;
            width: min(580px, 94vw);
            max-height: 90vh;
            overflow: auto;
            padding: 25px;
            color: #252525;
            box-shadow: 0 18px 60px rgba(0, 0, 0, .18);
        }

        .ps-dialog::backdrop {
            background: rgba(0, 0, 0, .58);
        }

        .ps-dialog h2 {
            margin: 0 0 8px;
            color: #252525;
            font-size: 22px;
        }

        .ps-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
            margin-top: 19px;
        }

        .ps-fields label {
            display: block;
            font-weight: 700;
            font-size: 13px;
            margin-bottom: 7px;
            color: #333;
        }

        .ps-fields input,
        .ps-fields select {
            width: 100%;
            min-height: 44px;
            border: 1px solid #d9d9d9;
            border-radius: 8px;
            padding: 10px 11px;
            background: #fff;
            color: #252525;
            font: inherit;
            font-size: 14px;
            outline: none;
        }

        .ps-fields input:focus,
        .ps-fields select:focus {
            border-color: #DA291C;
            box-shadow: 0 0 0 3px rgba(218, 41, 28, .10);
        }

        .ps-full {
            grid-column: 1 / -1;
        }

        .ps-actions {
            display: flex;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 22px;
        }

        .ps-confirm-dialog {
            width: min(460px, 94vw);
        }

        .ps-confirm-symbol {
            width: 46px;
            height: 46px;
            border-radius: 12px;
            background: #ffc72c;
            color: #252525;
            display: grid;
            place-items: center;
            font-weight: 800;
            font-size: 23px;
            margin-bottom: 14px;
        }

        .ps-review {
            border: 1px solid #e5e5e5;
            background: #fafafa;
            border-radius: 10px;
            margin: 16px 0;
            padding: 5px 14px;
        }

        .ps-review-row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 12px 0;
            border-bottom: 1px solid #e8e8e8;
            font-size: 13px;
        }

        .ps-review-row:last-child {
            border-bottom: 0;
        }

        .ps-review-row span {
            color: #737373;
        }

        .ps-review-row strong {
            color: #252525;
            text-align: right;
            overflow-wrap: anywhere;
        }

        .ps-table tr[hidden] {
            display: none;
        }

        @media (max-width: 720px) {
            .ps-stats {
                grid-template-columns: 1fr;
            }

            .ps-fields {
                grid-template-columns: 1fr;
            }

            .ps-full {
                grid-column: auto;
            }

            .ps-panel {
                padding: 16px;
            }

            .ps-head h1 {
                font-size: 25px;
            }

            .ps-actions {
                flex-direction: column-reverse;
            }

            .ps-actions .ps-btn {
                width: 100%;
            }

            .payroll-module-nav {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .payroll-module-nav a {
                justify-content: flex-start;
                padding: 10px;
            }
        }
    </style>
</head>

<body>

<div class="dashboard-layout">

    <?php require __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="dashboard-main">

        <header class="topbar">
            <div>
                <strong>McDonald's San Pedro Bayan</strong>
                <div class="muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>
        </header>

        <?php
        $payrollNavItems = [
            ['payroll.php', 'Payroll', '₱', true],
            ['pay_settings.php', 'Salary Settings', '⚙', true],
            ['payslips.php', 'Payslips', '▤', true],
            ['payroll_approval.php', 'Payroll Approval', '✓', true],
            [
                'government_contributions.php',
                'Government Contributions',
                '▦',
                in_array($role, ['administrator', 'payroll_officer'], true)
            ],
            ['thirteenth_month.php', '13th Month Pay', '₱', true],
            ['payroll_payments.php', 'Payroll Payments', '⇄', true],
            ['reports.php', 'Reports', '▥', true],
        ];
        ?>

        <nav class="payroll-module-nav" aria-label="Payroll modules">
            <?php foreach ($payrollNavItems as $item): ?>
                <?php if ($item[3]): ?>
                    <a
                        href="<?= escape($item[0]) ?>"
                        class="<?= $item[0] === 'pay_settings.php' ? 'active' : '' ?>"
                        <?= $item[0] === 'pay_settings.php' ? 'aria-current="page"' : '' ?>
                    >
                        <span class="nav-icon" aria-hidden="true">
                            <?= escape($item[2]) ?>
                        </span>
                        <span><?= escape($item[1]) ?></span>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>

        <div class="ps-head">
            <h1>Salary Settings</h1>
            <p class="ps-muted">
                Configure employee pay rates for payroll computation.
            </p>
        </div>

        <?php if ($flash): ?>
            <div class="ps-flash <?= escape($flash['kind'] ?? 'error') ?>">
                <?= escape($flash['message'] ?? '') ?>
            </div>
        <?php endif; ?>

        <div class="ps-stats">

            <div class="dashboard-card">
                <span class="ps-muted">Employee Records</span>
                <strong><?= $total ?></strong>
            </div>

            <div class="dashboard-card">
                <span class="ps-muted">With Pay Settings</span>
                <strong><?= $configured ?></strong>
            </div>

            <div class="dashboard-card">
                <span class="ps-muted">Not Configured</span>
                <strong><?= $total - $configured ?></strong>
            </div>

        </div>

        <section class="dashboard-card ps-panel">

            <h2>Employee Pay Rates</h2>

            <p class="ps-note">
                Enter only verified salary rates.
                This page saves salary settings only; it does not generate
                or pay payroll. The overtime multiplier may be left blank
                until the payroll policy is confirmed.
            </p>

            <input
                type="search"
                class="ps-search"
                id="searchEmployees"
                placeholder="Search employee, ID or department..."
                aria-label="Search employees"
            >

            <div class="ps-scroll">

                <table class="ps-table" id="payTable">
                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Department</th>
                            <th>Position</th>
                            <th>Pay Type</th>
                            <th>Basic Rate</th>
                            <th>OT Multiplier</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($employees as $e): ?>
                        <tr class="pay-row">

                            <td>
                                <strong><?= escape($e['full_name']) ?></strong>
                                <small><?= escape($e['employee_code']) ?></small>
                                <small><?= escape($e['email'] ?? '') ?></small>
                            </td>

                            <td>
                                <?= escape($e['department_name'] ?? '—') ?>
                            </td>

                            <td>
                                <?= escape($e['position_name'] ?? '—') ?>
                            </td>

                            <td>
                                <?php if ($e['pay_type'] === null): ?>
                                    <span class="ps-chip unset">Not set</span>
                                <?php else: ?>
                                    <span class="ps-chip">
                                        <?= escape($e['pay_type']) ?>
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?php if ($e['basic_rate'] === null): ?>
                                    —
                                <?php else: ?>
                                    <strong>
                                        ₱<?= number_format((float) $e['basic_rate'], 2) ?>
                                    </strong>
                                <?php endif; ?>

                                <?php if ($e['standard_hours_per_day'] !== null): ?>
                                    <small>
                                        <?= escape($e['standard_hours_per_day']) ?> hrs/day
                                    </small>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= $e['overtime_multiplier'] === null
                                    ? 'Not set'
                                    : escape($e['overtime_multiplier']) . '×' ?>
                            </td>

                            <td>
                                <?php if ($e['employment_status'] === 'Active'): ?>
                                    <button
                                        type="button"
                                        class="ps-btn"
                                        data-edit-pay
                                        data-id="<?= (int) $e['id'] ?>"
                                        data-name="<?= escape($e['full_name']) ?>"
                                        data-type="<?= escape($e['pay_type'] ?? '') ?>"
                                        data-rate="<?= escape($e['basic_rate'] ?? '') ?>"
                                        data-hours="<?= escape($e['standard_hours_per_day'] ?? '8') ?>"
                                        data-multiplier="<?= escape($e['overtime_multiplier'] ?? '') ?>"
                                    >
                                        <?= $e['pay_type'] === null ? 'Set Rate' : 'Edit Rate' ?>
                                    </button>
                                <?php else: ?>
                                    <span class="ps-chip inactive">Inactive</span>
                                <?php endif; ?>
                            </td>

                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <p class="ps-muted" id="noMatch" hidden>
                    No matching employees found.
                </p>

            </div>
        </section>

    </main>
</div>

<!-- SALARY EDIT FORM -->

<dialog class="ps-dialog" id="payDialog" aria-labelledby="payDialogTitle">

    <h2 id="payDialogTitle">Salary Settings</h2>

    <p class="ps-muted" id="payEmployeeName"></p>

    <form action="pay_settings.php" method="POST" id="payForm">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input type="hidden" name="action" value="save_pay_settings">

        <input type="hidden" name="employee_id" id="payEmployeeId">

        <div class="ps-fields">

            <div>
                <label for="payType">Pay Type</label>
                <select id="payType" name="pay_type" required>
                    <option value="Hourly">Hourly</option>
                    <option value="Daily">Daily</option>
                </select>
            </div>

            <div>
                <label for="basicRate">Basic Rate (₱)</label>
                <input
                    id="basicRate"
                    name="basic_rate"
                    type="number"
                    step="0.01"
                    min="0.01"
                    max="99999999.99"
                    required
                >
            </div>

            <div>
                <label for="standardHours">Standard Hours Per Day</label>
                <input
                    id="standardHours"
                    name="standard_hours_per_day"
                    type="number"
                    step="0.01"
                    min="0.01"
                    max="24"
                    required
                >
            </div>

            <div>
                <label for="overtimeMultiplier">
                    Overtime Multiplier (optional)
                </label>
                <input
                    id="overtimeMultiplier"
                    name="overtime_multiplier"
                    type="number"
                    step="0.001"
                    min="1"
                    max="10"
                    placeholder="Enter approved multiplier"
                >
            </div>

            <div class="ps-full">
                <p class="ps-muted">
                    Hourly means rate per hour. Daily means rate per
                    standard workday. Enter a verified overtime multiplier.
                </p>
            </div>

        </div>

        <div class="ps-actions">
            <button type="button" class="ps-btn secondary" id="cancelPay">
                Cancel
            </button>

            <button type="submit" class="ps-btn">
                Save Salary Settings
            </button>
        </div>

    </form>
</dialog>

<!-- SAVE CONFIRMATION -->

<dialog class="ps-dialog ps-confirm-dialog" id="saveConfirmDialog">

    <div class="ps-confirm-symbol">₱</div>

    <h2>Confirm Salary Settings</h2>

    <p class="ps-muted">
        Review the details before saving.
    </p>

    <div class="ps-review">

        <div class="ps-review-row">
            <span>Employee</span>
            <strong id="reviewEmployee"></strong>
        </div>

        <div class="ps-review-row">
            <span>Pay Type</span>
            <strong id="reviewType"></strong>
        </div>

        <div class="ps-review-row">
            <span>Basic Rate</span>
            <strong id="reviewRate"></strong>
        </div>

        <div class="ps-review-row">
            <span>Standard Hours</span>
            <strong id="reviewHours"></strong>
        </div>

        <div class="ps-review-row">
            <span>Overtime Multiplier</span>
            <strong id="reviewOT"></strong>
        </div>

    </div>

    <div class="ps-actions">
        <button type="button" class="ps-btn secondary" id="backToEdit">
            Back to Edit
        </button>

        <button type="button" class="ps-btn" id="confirmSavePay">
            Confirm &amp; Save
        </button>
    </div>

</dialog>

<script>
/* =========================================
   SALARY FORM
========================================= */

const payDialog = document.getElementById('payDialog');
const payForm = document.getElementById('payForm');
const saveConfirmDialog = document.getElementById('saveConfirmDialog');

let confirmedSave = false;

document.querySelectorAll('[data-edit-pay]').forEach(button => {
    button.addEventListener('click', () => {
        confirmedSave = false;

        document.getElementById('payEmployeeId').value =
            button.dataset.id;

        document.getElementById('payEmployeeName').textContent =
            button.dataset.name;

        document.getElementById('payType').value =
            button.dataset.type || 'Hourly';

        document.getElementById('basicRate').value =
            button.dataset.rate;

        document.getElementById('standardHours').value =
            button.dataset.hours || '8';

        document.getElementById('overtimeMultiplier').value =
            button.dataset.multiplier;

        payDialog.showModal();
    });
});

document.getElementById('cancelPay').addEventListener('click', () => {
    payDialog.close();
});

/* =========================================
   SAVE CONFIRMATION
========================================= */

payForm.addEventListener('submit', event => {
    if (confirmedSave) {
        return;
    }

    event.preventDefault();

    const name = document.getElementById('payEmployeeName').textContent;
    const type = document.getElementById('payType').value;
    const rate = Number(document.getElementById('basicRate').value);
    const hours = document.getElementById('standardHours').value;
    const ot = document.getElementById('overtimeMultiplier').value;

    document.getElementById('reviewEmployee').textContent = name;
    document.getElementById('reviewType').textContent = type;

    document.getElementById('reviewRate').textContent =
        '₱' + rate.toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }) + (type === 'Hourly' ? ' / hour' : ' / day');

    document.getElementById('reviewHours').textContent =
        hours + ' hrs/day';

    document.getElementById('reviewOT').textContent =
        ot ? ot + '×' : 'Not set';

    saveConfirmDialog.showModal();
});

document.getElementById('backToEdit').addEventListener('click', () => {
    saveConfirmDialog.close();
});

document.getElementById('confirmSavePay').addEventListener('click', () => {
    confirmedSave = true;

    saveConfirmDialog.close();
    payForm.requestSubmit();
});

/* =========================================
   SEARCH EMPLOYEES
========================================= */

document.getElementById('searchEmployees').addEventListener(
    'input',
    event => {
        const query = event.target.value.trim().toLowerCase();
        let shown = 0;

        document.querySelectorAll('#payTable tbody tr.pay-row').forEach(row => {
            row.hidden = !row.textContent.toLowerCase().includes(query);

            if (!row.hidden) {
                shown++;
            }
        });

        document.getElementById('noMatch').hidden = shown > 0;
    }
);

/* =========================================
   SIDEBAR TOGGLE
========================================= */

const sidebarToggle = document.getElementById('sidebarToggle');

if (sidebarToggle) {
    sidebarToggle.addEventListener('click', () => {
        document.body.classList.toggle('collapsed');
    });
}
</script>

<?php
$accountWidget = __DIR__ . '/../includes/account_widget.php';

if (is_file($accountWidget)) {
    require $accountWidget;
}
?>

</body>
</html>
