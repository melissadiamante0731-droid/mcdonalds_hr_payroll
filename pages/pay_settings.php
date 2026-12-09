
<?php
require_once __DIR__ . '/../includes/auth.php';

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

// =====================================
// VALIDATION HELPERS
// =====================================

function paySettingPositiveId($value): int
{
    $id = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false || $id === null) {
        throw new RuntimeException(
            'Invalid employee selected.'
        );
    }

    return (int) $id;
}

function paySettingMoney($value): string
{
    $value = trim((string) $value);

    if (
        !preg_match(
            '/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/',
            $value
        ) ||
        (float) $value <= 0
    ) {
        throw new RuntimeException(
            'Enter a valid basic rate greater than zero.'
        );
    }

    return number_format(
        (float) $value,
        2,
        '.',
        ''
    );
}

function paySettingHours($value): string
{
    $value = trim((string) $value);

    if (
        !preg_match(
            '/^(?:0|[1-9][0-9]?)(?:\.[0-9]{1,2})?$/',
            $value
        ) ||
        (float) $value <= 0 ||
        (float) $value > 24
    ) {
        throw new RuntimeException(
            'Standard hours must be between 0 and 24.'
        );
    }

    return number_format(
        (float) $value,
        2,
        '.',
        ''
    );
}

function paySettingMultiplier($value): ?string
{
    $value = trim((string) $value);

    if ($value === '') {
        return null;
    }

    if (
        !preg_match(
            '/^(?:0|[1-9][0-9]?)(?:\.[0-9]{1,3})?$/',
            $value
        ) ||
        (float) $value < 1 ||
        (float) $value > 10
    ) {
        throw new RuntimeException(
            'Overtime multiplier must be between 1 and 10.'
        );
    }

    return number_format(
        (float) $value,
        3,
        '.',
        ''
    );
}

// =====================================
// SAVE SALARY SETTINGS
// =====================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $kind = 'error';
    $message = '';

    try {
        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh and retry.'
            );
        }

        if (
            ($_POST['action'] ?? '') !==
            'save_pay_settings'
        ) {
            throw new RuntimeException('Unknown action.');
        }

        $employeeId = paySettingPositiveId(
            $_POST['employee_id'] ?? null
        );

        $payType = (string) (
            $_POST['pay_type'] ?? ''
        );

        if (!in_array(
            $payType,
            ['Hourly', 'Daily'],
            true
        )) {
            throw new RuntimeException(
                'Select Hourly or Daily pay.'
            );
        }

        $rate = paySettingMoney(
            $_POST['basic_rate'] ?? ''
        );

        $hours = paySettingHours(
            $_POST['standard_hours_per_day'] ?? ''
        );

        $multiplier = paySettingMultiplier(
            $_POST['overtime_multiplier'] ?? ''
        );

        $actorId = (int) $user['id'];

        $pdo->beginTransaction();

        // VERIFY EMPLOYEE
        $stmt = $pdo->prepare(
            'SELECT
                id,
                employee_code,
                employment_status
             FROM employees
             WHERE id = ?
               AND deleted_at IS NULL
             FOR UPDATE'
        );

        $stmt->execute([$employeeId]);

        $employee = $stmt->fetch(
            PDO::FETCH_ASSOC
        );

        if (!$employee) {
            throw new RuntimeException(
                'Employee not found.'
            );
        }

        if (
            $employee['employment_status'] !==
            'Active'
        ) {
            throw new RuntimeException(
                'Only active employees can have salary settings updated.'
            );
        }

        // INSERT OR UPDATE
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
                standard_hours_per_day =
                    VALUES(standard_hours_per_day),
                overtime_multiplier =
                    VALUES(overtime_multiplier),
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

        // AUDIT LOG
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs
                (
                    actor_user_id,
                    action,
                    details
                )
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

        error_log(
            'Salary settings: ' . $e->getMessage()
        );

        $message =
            'Unable to save salary settings. Check the payroll database tables.';
    }

    $_SESSION['pay_settings_flash'] = [
        'kind' => $kind,
        'message' => $message
    ];

    header(
        'Location: pay_settings.php',
        true,
        303
    );

    exit;
}

// =====================================
// FLASH MESSAGE
// =====================================

$flash = $_SESSION['pay_settings_flash'] ?? null;
unset($_SESSION['pay_settings_flash']);

// =====================================
// EMPLOYEE RECORDS
// =====================================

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

    error_log(
        'Salary settings query: ' . $e->getMessage()
    );

    http_response_code(500);

    exit(
        'Unable to open Salary Settings. Run Step 11.1 SQL first.'
    );
}

// =====================================
// COUNTS
// =====================================

$total = count($employees);
$configured = 0;

foreach ($employees as $e) {
    if ($e['pay_type'] !== null) {
        $configured++;
    }
}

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

<title>Salary Settings | McDonald's San Pedro Bayan</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.ps-head {
    margin: 27px 0 18px;
}

.ps-head h1 {
    font-size: 30px;
    margin: 0 0 7px;
}

.ps-muted {
    color: #747f76;
    font-size: 14px;
    line-height: 1.5;
}

.ps-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 18px;
}

.ps-stats strong {
    display: block;
    font-size: 30px;
    color: #526d57;
    margin-top: 7px;
}

.ps-panel {
    margin-bottom: 18px;
}

.ps-panel h2 {
    margin: 0 0 13px;
    font-size: 21px;
}

.ps-scroll {
    overflow-x: auto;
}

.ps-table {
    width: 100%;
    border-collapse: collapse;
    min-width: 820px;
}

.ps-table th,
.ps-table td {
    text-align: left;
    padding: 13px 10px;
    border-bottom: 1px solid #e3e9e1;
    font-size: 14px;
    vertical-align: middle;
}

.ps-table th {
    color: #748077;
}

.ps-table small {
    display: block;
    color: #748077;
    margin-top: 4px;
}

.ps-chip {
    display: inline-block;
    border-radius: 20px;
    padding: 5px 10px;
    background: #e7f1e8;
    color: #365f3d;
    font-size: 12px;
    font-weight: 700;
}

.ps-chip.unset {
    background: #f4ede0;
    color: #7d663a;
}

.ps-chip.inactive {
    background: #f8e9e9;
    color: #a14b4b;
}

.ps-search {
    border: 1px solid #e3e9e1;
    border-radius: 9px;
    background: white;
    padding: 11px 13px;
    font-size: 14px;
    width: min(380px, 100%);
    margin: 0 0 14px;
}

.ps-btn {
    border: 0;
    border-radius: 9px;
    background: #718b75;
    color: white;
    padding: 10px 15px;
    font: inherit;
    font-weight: 700;
    cursor: pointer;
}

.ps-btn:hover {
    background: #526d57;
}

.ps-btn.secondary {
    background: #e9f0e9;
    color: #526d57;
}

.ps-flash {
    padding: 12px 14px;
    border-radius: 9px;
    margin-bottom: 16px;
}

.ps-flash.success {
    background: #e4f0e5;
    color: #305d38;
}

.ps-flash.error {
    background: #f9e6e6;
    color: #923c3c;
}

.ps-dialog {
    border: 1px solid #e3e9e1;
    border-radius: 17px;
    background: white;
    width: min(580px, 94vw);
    max-height: 90vh;
    overflow: auto;
    padding: 24px;
    color: #26332a;
}

.ps-dialog::backdrop {
    background: rgba(12, 25, 15, .55);
}

.ps-dialog h2 {
    margin: 0 0 7px;
}

.ps-fields {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 15px;
    margin-top: 17px;
}

.ps-fields label {
    display: block;
    font-weight: 650;
    font-size: 13px;
    margin-bottom: 6px;
}

.ps-fields input,
.ps-fields select {
    width: 100%;
    min-height: 44px;
    border: 1px solid #e3e9e1;
    border-radius: 9px;
    padding: 9px 11px;
    background: white;
    font: inherit;
}

.ps-full {
    grid-column: 1 / -1;
}

.ps-actions {
    display: flex;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 21px;
}

.ps-note {
    background: #f4f7f4;
    border: 1px solid #e3e9e1;
    padding: 12px 15px;
    border-radius: 10px;
    margin-bottom: 15px;
    color: #5a675d;
    font-size: 14px;
    line-height: 1.55;
}

/* CUSTOM CONFIRMATION */

.ps-confirm-dialog {
    width: min(460px, 94vw);
}

.ps-confirm-symbol {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    background: #e8efe8;
    color: #526d57;
    display: grid;
    place-items: center;
    font-weight: 700;
    font-size: 22px;
    margin-bottom: 12px;
}

.ps-review {
    border: 1px solid #e3e9e1;
    background: #f7f9f7;
    border-radius: 12px;
    margin: 15px 0;
    padding: 5px 14px;
}

.ps-review-row {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 11px 0;
    border-bottom: 1px solid #e3e9e1;
    font-size: 14px;
}

.ps-review-row:last-child {
    border-bottom: 0;
}

.ps-review-row span {
    color: #6a776d;
}

.ps-review-row strong {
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
                <strong>McDonald's San Pedro Bayan</strong>
                <div class="muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>
        </header>

        <div class="ps-head">
            <h1>Salary Settings</h1>
            <p class="ps-muted">
                Configure employee pay rates for payroll computation.
            </p>
        </div>

        <?php if ($flash): ?>

            <div
                class="ps-flash <?= escape($flash['kind']) ?>"
            >
                <?= escape($flash['message']) ?>
            </div>

        <?php endif; ?>

        <!-- STATS -->
        <div class="ps-stats">

            <div class="dashboard-card">
                <span class="ps-muted">
                    Employee Records
                </span>
                <strong><?= $total ?></strong>
            </div>

            <div class="dashboard-card">
                <span class="ps-muted">
                    With Pay Settings
                </span>
                <strong><?= $configured ?></strong>
            </div>

            <div class="dashboard-card">
                <span class="ps-muted">
                    Not Configured
                </span>
                <strong>
                    <?= $total - $configured ?>
                </strong>
            </div>

        </div>

        <!-- SALARY TABLE -->
        <section class="dashboard-card ps-panel">

            <h2>Employee Pay Rates</h2>

            <p class="ps-note">
                Enter only verified salary rates.
                This page saves salary settings only;
                it does not generate or pay payroll.
                The overtime multiplier may be left blank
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

                <table
                    class="ps-table"
                    id="payTable"
                >

                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Department / Position</th>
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
                                <strong>
                                    <?= escape($e['full_name']) ?>
                                </strong>

                                <small>
                                    <?= escape(
                                        $e['employee_code']
                                    ) ?>
                                    ·
                                    <?= escape($e['email']) ?>
                                </small>
                            </td>

                            <td>
                                <?= escape(
                                    $e['department_name'] ?? '—'
                                ) ?>

                                <small>
                                    <?= escape(
                                        $e['position_name'] ?? '—'
                                    ) ?>
                                </small>
                            </td>

                            <td>

                                <?php if (
                                    $e['pay_type'] === null
                                ): ?>

                                    <span class="ps-chip unset">
                                        Not set
                                    </span>

                                <?php else: ?>

                                    <span class="ps-chip">
                                        <?= escape(
                                            $e['pay_type']
                                        ) ?>
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>

                                <?= $e['basic_rate'] === null
                                    ? '—'
                                    : '₱' . number_format(
                                        (float) $e['basic_rate'],
                                        2
                                    ) ?>

                                <small>
                                    <?= $e['standard_hours_per_day'] === null
                                        ? ''
                                        : escape(
                                            $e['standard_hours_per_day']
                                        ) . ' hrs/day' ?>
                                </small>

                            </td>

                            <td>
                                <?= $e['overtime_multiplier'] === null
                                    ? 'Not set'
                                    : escape(
                                        $e['overtime_multiplier']
                                    ) . '×' ?>
                            </td>

                            <td>

                                <?php if (
                                    $e['employment_status'] === 'Active'
                                ): ?>

                                    <button
                                        type="button"
                                        class="ps-btn"
                                        data-edit-pay

                                        data-id="<?= (int) $e['id'] ?>"

                                        data-name="<?= escape(
                                            $e['full_name']
                                        ) ?>"

                                        data-type="<?= escape(
                                            $e['pay_type'] ?? ''
                                        ) ?>"

                                        data-rate="<?= escape(
                                            $e['basic_rate'] ?? ''
                                        ) ?>"

                                        data-hours="<?= escape(
                                            $e['standard_hours_per_day']
                                            ?? '8'
                                        ) ?>"

                                        data-multiplier="<?= escape(
                                            $e['overtime_multiplier']
                                            ?? ''
                                        ) ?>"
                                    >
                                        <?= $e['pay_type'] === null
                                            ? 'Set Rate'
                                            : 'Edit Rate' ?>
                                    </button>

                                <?php else: ?>

                                    <span class="ps-chip inactive">
                                        Inactive
                                    </span>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

                <p
                    class="ps-muted"
                    id="noMatch"
                    hidden
                >
                    No matching employees found.
                </p>

            </div>

        </section>

    </main>

</div>

<!-- SALARY EDIT FORM -->
<dialog
    class="ps-dialog"
    id="payDialog"
    aria-labelledby="payDialogTitle"
>

    <h2 id="payDialogTitle">
        Salary Settings
    </h2>

    <p
        class="ps-muted"
        id="payEmployeeName"
    ></p>

    <form
        action="pay_settings.php"
        method="POST"
        id="payForm"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="save_pay_settings"
        >

        <input
            type="hidden"
            name="employee_id"
            id="payEmployeeId"
        >

        <div class="ps-fields">

            <div>

                <label for="payType">
                    Pay Type
                </label>

                <select
                    id="payType"
                    name="pay_type"
                    required
                >
                    <option value="Hourly">
                        Hourly
                    </option>

                    <option value="Daily">
                        Daily
                    </option>
                </select>

            </div>

            <div>

                <label for="basicRate">
                    Basic Rate (₱)
                </label>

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

                <label for="standardHours">
                    Standard Hours Per Day
                </label>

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
                    Hourly means rate per hour.
                    Daily means rate per standard workday.
                    Enter a verified overtime multiplier.
                </p>
            </div>

        </div>

        <div class="ps-actions">

            <button
                type="button"
                class="ps-btn secondary"
                id="cancelPay"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="ps-btn"
            >
                Save Salary Settings
            </button>

        </div>

    </form>

</dialog>

<!-- CUSTOM SAVE CONFIRMATION -->
<dialog
    class="ps-dialog ps-confirm-dialog"
    id="saveConfirmDialog"
    aria-labelledby="saveConfirmTitle"
>

    <div class="ps-confirm-symbol">
        ₱
    </div>

    <h2 id="saveConfirmTitle">
        Confirm Salary Settings
    </h2>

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

        <button
            type="button"
            class="ps-btn secondary"
            id="backToEdit"
        >
            Back to Edit
        </button>

        <button
            type="button"
            class="ps-btn"
            id="confirmSavePay"
        >
            Confirm &amp; Save
        </button>

    </div>

</dialog>

<!-- LOGOUT DIALOG -->
<dialog
    class="confirm-dialog"
    id="logoutDialog"
>

    <h3>Confirm Logout</h3>

    <p>
        Are you sure you want to log out?
    </p>

    <div class="dialog-actions">

        <button
            type="button"
            class="dialog-btn"
            id="cancelLogout"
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
                type="submit"
                class="dialog-btn confirm"
            >
                Log Out
            </button>

        </form>

    </div>

</dialog>

<script>
// =====================================
// SALARY FORM
// =====================================

const payDialog = document.getElementById(
    'payDialog'
);

const payForm = document.getElementById(
    'payForm'
);

const saveConfirmDialog = document.getElementById(
    'saveConfirmDialog'
);

let confirmedSave = false;

// OPEN RATE FORM

document.querySelectorAll(
    '[data-edit-pay]'
).forEach(button => {

    button.addEventListener('click', () => {

        confirmedSave = false;

        document.getElementById(
            'payEmployeeId'
        ).value = button.dataset.id;

        document.getElementById(
            'payEmployeeName'
        ).textContent = button.dataset.name;

        document.getElementById(
            'payType'
        ).value = button.dataset.type || 'Hourly';

        document.getElementById(
            'basicRate'
        ).value = button.dataset.rate;

        document.getElementById(
            'standardHours'
        ).value = button.dataset.hours || '8';

        document.getElementById(
            'overtimeMultiplier'
        ).value = button.dataset.multiplier;

        payDialog.showModal();

    });

});

// CANCEL RATE EDIT

document.getElementById(
    'cancelPay'
).addEventListener('click', () => {

    payDialog.close();

});

// =====================================
// CUSTOM CONFIRMATION
// =====================================

payForm.addEventListener('submit', event => {

    // Allow submission after user confirms.
    if (confirmedSave) {
        return;
    }

    // Stop immediate save.
    event.preventDefault();

    const name = document.getElementById(
        'payEmployeeName'
    ).textContent;

    const type = document.getElementById(
        'payType'
    ).value;

    const rate = Number(
        document.getElementById(
            'basicRate'
        ).value
    );

    const hours = document.getElementById(
        'standardHours'
    ).value;

    const ot = document.getElementById(
        'overtimeMultiplier'
    ).value;

    // FILL CONFIRMATION DETAILS

    document.getElementById(
        'reviewEmployee'
    ).textContent = name;

    document.getElementById(
        'reviewType'
    ).textContent = type;

    document.getElementById(
        'reviewRate'
    ).textContent =
        '₱' +
        rate.toLocaleString('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }) +
        (
            type === 'Hourly'
                ? ' / hour'
                : ' / day'
        );

    document.getElementById(
        'reviewHours'
    ).textContent = hours + ' hrs/day';

    document.getElementById(
        'reviewOT'
    ).textContent = ot
        ? ot + '×'
        : 'Not set';

    saveConfirmDialog.showModal();

});

// RETURN TO EDIT

document.getElementById(
    'backToEdit'
).addEventListener('click', () => {

    saveConfirmDialog.close();

});

// CONFIRM AND SAVE

document.getElementById(
    'confirmSavePay'
).addEventListener('click', () => {

    confirmedSave = true;

    saveConfirmDialog.close();

    // Submit the same validated form
    // without showing the confirmation again.
    payForm.requestSubmit();

    confirmedSave = false;

});

// =====================================
// SEARCH EMPLOYEES
// =====================================

document.getElementById(
    'searchEmployees'
).addEventListener('input', event => {

    const q = event.target.value
        .trim()
        .toLowerCase();

    let shown = 0;

    document.querySelectorAll(
        '#payTable tbody tr.pay-row'
    ).forEach(row => {

        row.hidden = !row.textContent
            .toLowerCase()
            .includes(q);

        if (!row.hidden) {
            shown++;
        }

    });

    document.getElementById(
        'noMatch'
    ).hidden = shown > 0;

});

// =====================================
// SIDEBAR
// =====================================

document.getElementById(
    'sidebarToggle'
).addEventListener('click', () => {

    document.body.classList.toggle(
        'collapsed'
    );

});

// =====================================
// LOGOUT
// =====================================

document.getElementById(
    'openLogout'
).addEventListener('click', () => {

    document.getElementById(
        'logoutDialog'
    ).showModal();

});

document.getElementById(
    'cancelLogout'
).addEventListener('click', () => {

    document.getElementById(
        'logoutDialog'
    ).close();

});
</script>

<!-- ACCOUNT INFORMATION -->
<?php
$accountWidget =
    __DIR__ . '/../includes/account_widget.php';

if (is_file($accountWidget)) {
    require $accountWidget;
}
?>

</body>
</html>
