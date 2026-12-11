
<?php
require_once __DIR__ . '/../includes/auth.php';

date_default_timezone_set('Asia/Manila');

$user = require_login();
$role = (string)($user['role_name'] ?? '');

if (!in_array($role, [
    'administrator',
    'payroll_officer'
], true)) {
    http_response_code(403);
    exit('403 Forbidden: Access denied.');
}

$actor = (int)$user['id'];

// ==========================================
// HELPER FUNCTIONS
// ==========================================

function gcMoney($value): string
{
    return '₱' . number_format((float)$value, 2);
}

function gcAmount($value): float
{
    $value = trim((string)$value);

    if (!preg_match(
        '/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/',
        $value
    )) {
        throw new RuntimeException(
            'Enter valid non-negative monthly amounts.'
        );
    }

    return (float)$value;
}

function gcMonth($value): string
{
    $value = (string)$value;

    if (!preg_match(
        '/^20[0-9]{2}-(0[1-9]|1[0-2])$/',
        $value
    )) {
        throw new RuntimeException(
            'Invalid contribution month.'
        );
    }

    if (
        $value < '2025-01' ||
        $value > '2026-12'
    ) {
        throw new RuntimeException(
            'This calculator supports 2025–2026 only.'
        );
    }

    return $value . '-01';
}

// ==========================================
// MONTHLY WITHHOLDING TAX
// ==========================================

function gcTax(float $taxable): float
{
    if ($taxable <= 20833.00) {
        return 0.00;
    }

    if ($taxable < 33333.00) {
        return round(
            ($taxable - 20833) * 0.15,
            2
        );
    }

    if ($taxable < 66667.00) {
        return round(
            1875 + ($taxable - 33333) * 0.20,
            2
        );
    }

    if ($taxable < 166667.00) {
        return round(
            8541.80 + ($taxable - 66667) * 0.25,
            2
        );
    }

    if ($taxable < 666667.00) {
        return round(
            33541.80 + ($taxable - 166667) * 0.30,
            2
        );
    }

    return round(
        183541.80 + ($taxable - 666667) * 0.35,
        2
    );
}

// ==========================================
// CALCULATE CONTRIBUTIONS
// ==========================================

function gcCompute(array $data): array
{
    $sssIncome = $data['sss_enabled']
        ? $data['sss_monthly_income']
        : 0;

    $philIncome = $data['philhealth_enabled']
        ? $data['philhealth_monthly_basic']
        : 0;

    $pagIncome = $data['pagibig_enabled']
        ? $data['pagibig_monthly_income']
        : 0;

    if (
        ($data['sss_enabled'] && $sssIncome <= 0) ||
        ($data['philhealth_enabled'] && $philIncome <= 0) ||
        ($data['pagibig_enabled'] && $pagIncome <= 0)
    ) {
        throw new RuntimeException(
            'Provide a positive salary basis for each enabled contribution.'
        );
    }

    // SSS monthly salary credit.
    $msc = $sssIncome > 0
        ? min(
            35000,
            max(
                5000,
                floor(($sssIncome + 250) / 500) * 500
            )
        )
        : 0;

    $sssEmployee = round($msc * 0.05, 2);
    $sssEmployer = round($msc * 0.10, 2);

    $sssEC = $msc > 0
        ? ($msc <= 14500 ? 10.00 : 30.00)
        : 0.00;

    // PhilHealth.
    $philTotal = $philIncome > 0
        ? round(
            min(
                100000,
                max(10000, $philIncome)
            ) * 0.05,
            2
        )
        : 0.00;

    $philEmployee = round($philTotal / 2, 2);
    $philEmployer = round(
        $philTotal - $philEmployee,
        2
    );

    // Pag-IBIG.
    $pagBase = min(10000, $pagIncome);

    $pagEmployee = $pagIncome > 0
        ? round(
            $pagBase *
            ($pagIncome <= 1500 ? 0.01 : 0.02),
            2
        )
        : 0.00;

    $pagEmployer = $pagIncome > 0
        ? round($pagBase * 0.02, 2)
        : 0.00;

    // Withholding tax.
    $taxBase = max(
        0,
        $data['taxable_monthly_compensation']
        - $sssEmployee
        - $philEmployee
        - $pagEmployee
    );

    $tax = (
        $data['tax_enabled'] &&
        !$data['is_mwe']
    )
        ? gcTax($taxBase)
        : 0.00;

    return [
        'sss_employee' => $sssEmployee,
        'sss_employer' => $sssEmployer,
        'sss_ec_employer' => $sssEC,

        'philhealth_employee' => $philEmployee,
        'philhealth_employer' => $philEmployer,

        'pagibig_employee' => $pagEmployee,
        'pagibig_employer' => $pagEmployer,

        'withholding_tax' => $tax
    ];
}

function gcGo(
    string $type,
    string $message
): void {
    $_SESSION['gc_flash'] = [
        'kind' => $type,
        'msg' => $message
    ];

    header(
        'Location: government_contributions.php',
        true,
        303
    );
    exit;
}

function gcAudit(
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

    $stmt->execute([
        $actor,
        $action,
        $details
    ]);
}

// ==========================================
// SAVE / APPLY CONTRIBUTIONS
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {

        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh the page.'
            );
        }

        $action = (string)(
            $_POST['action'] ?? ''
        );

        $pdo->beginTransaction();

        // ==================================
        // SAVE MONTHLY CALCULATION
        // ==================================

        if ($action === 'save') {

            $employeeId = (int)(
                $_POST['employee_id'] ?? 0
            );

            $month = gcMonth(
                $_POST['month'] ?? ''
            );

            $flags = [
                'sss_enabled',
                'philhealth_enabled',
                'pagibig_enabled',
                'tax_enabled',
                'is_mwe'
            ];

            $data = [];

            foreach ($flags as $key) {
                $data[$key] = isset($_POST[$key])
                    ? 1
                    : 0;
            }

            $amountFields = [
                'sss_monthly_income',
                'philhealth_monthly_basic',
                'pagibig_monthly_income',
                'taxable_monthly_compensation'
            ];

            foreach ($amountFields as $key) {
                $data[$key] = gcAmount(
                    $_POST[$key] ?? ''
                );
            }

            // Validate employee.

            $stmt = $pdo->prepare(
                'SELECT id
                 FROM employees
                 WHERE id = ?
                   AND deleted_at IS NULL'
            );

            $stmt->execute([$employeeId]);

            if (!$stmt->fetchColumn()) {
                throw new RuntimeException(
                    'Choose an existing employee.'
                );
            }

            // Check existing monthly calculation.

            $stmt = $pdo->prepare(
                'SELECT id, status
                 FROM statutory_monthly_calculations
                 WHERE employee_id = ?
                   AND contribution_month = ?
                 FOR UPDATE'
            );

            $stmt->execute([
                $employeeId,
                $month
            ]);

            $existing = $stmt->fetch(
                PDO::FETCH_ASSOC
            );

            if (
                $existing &&
                $existing['status'] === 'Applied'
            ) {
                throw new RuntimeException(
                    'Already applied for this employee and month.'
                );
            }

            $computed = gcCompute($data);

            $columns = array_merge(
                array_keys($data),
                array_keys($computed)
            );

            // Update existing draft.

            if ($existing) {

                $updates = implode(
                    ', ',
                    array_map(
                        fn($key) => "`$key` = ?",
                        $columns
                    )
                );

                $stmt = $pdo->prepare(
                    "UPDATE statutory_monthly_calculations
                     SET $updates,
                         prepared_by = ?
                     WHERE id = ?"
                );

                $stmt->execute([
                    ...array_values($data),
                    ...array_values($computed),
                    $actor,
                    (int)$existing['id']
                ]);

            } else {

                $names = implode(
                    ', ',
                    array_map(
                        fn($key) => "`$key`",
                        $columns
                    )
                );

                $placeholders = implode(
                    ', ',
                    array_fill(
                        0,
                        count($columns) + 3,
                        '?'
                    )
                );

                $stmt = $pdo->prepare(
                    "INSERT INTO statutory_monthly_calculations
                     (
                        employee_id,
                        contribution_month,
                        $names,
                        prepared_by
                     )
                     VALUES ($placeholders)"
                );

                $stmt->execute([
                    $employeeId,
                    $month,
                    ...array_values($data),
                    ...array_values($computed),
                    $actor
                ]);
            }

            gcAudit(
                $pdo,
                $actor,
                'STATUTORY_CALCULATE',
                'Monthly contribution draft for employee #' .
                $employeeId . ', ' .
                substr($month, 0, 7)
            );

            $message =
                'Monthly contribution draft saved successfully.';

        // ==================================
        // APPLY TO PAYROLL
        // ==================================

        } elseif ($action === 'apply') {

            if (!isset($_POST['confirm_verified'])) {
                throw new RuntimeException(
                    'Please confirm that you verified the amounts.'
                );
            }

            $calculationId = (int)(
                $_POST['calculation_id'] ?? 0
            );

            $periodId = (int)(
                $_POST['payroll_period_id'] ?? 0
            );

            // Lock calculation.

            $stmt = $pdo->prepare(
                'SELECT *
                 FROM statutory_monthly_calculations
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$calculationId]);

            $calculation = $stmt->fetch(
                PDO::FETCH_ASSOC
            );

            if (
                !$calculation ||
                $calculation['status'] !== 'Draft'
            ) {
                throw new RuntimeException(
                    'Calculation not found or already applied.'
                );
            }

            // Lock payroll period.

            $stmt = $pdo->prepare(
                'SELECT
                    id,
                    status,
                    start_date,
                    end_date
                 FROM payroll_periods
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$periodId]);

            $period = $stmt->fetch(
                PDO::FETCH_ASSOC
            );

            $month = substr(
                $calculation['contribution_month'],
                0,
                7
            );

            if (
                !$period ||
                $period['status'] !== 'Draft' ||
                substr($period['start_date'], 0, 7) !== $month ||
                substr($period['end_date'], 0, 7) !== $month
            ) {
                throw new RuntimeException(
                    'Select a Draft payroll cutoff within the same month.'
                );
            }

            // Lock employee payroll record.

            $stmt = $pdo->prepare(
                'SELECT
                    id,
                    gross_pay,
                    net_pay,
                    total_deductions
                 FROM payroll_records
                 WHERE payroll_period_id = ?
                   AND employee_id = ?
                 FOR UPDATE'
            );

            $stmt->execute([
                $periodId,
                (int)$calculation['employee_id']
            ]);

            $payroll = $stmt->fetch(
                PDO::FETCH_ASSOC
            );

            if (!$payroll) {
                throw new RuntimeException(
                    'Employee has no payroll record in this cutoff.'
                );
            }

            // Prevent obvious duplicate statutory deductions.

            $stmt = $pdo->prepare(
                "SELECT pa.adjustment_name

                 FROM payroll_adjustments pa

                 JOIN payroll_records pr
                    ON pr.id = pa.payroll_record_id

                 JOIN payroll_periods pp
                    ON pp.id = pr.payroll_period_id

                 WHERE pr.employee_id = ?

                   AND pp.start_date >= ?

                   AND pp.end_date <
                       DATE_ADD(?, INTERVAL 1 MONTH)

                   AND pa.adjustment_type = 'Deduction'

                   AND (
                       LOWER(pa.adjustment_name) LIKE '%sss%'
                       OR LOWER(pa.adjustment_name) LIKE '%philhealth%'
                       OR LOWER(pa.adjustment_name) LIKE '%pag-ibig%'
                       OR LOWER(pa.adjustment_name) LIKE '%pagibig%'
                       OR LOWER(pa.adjustment_name) LIKE '%withholding%'
                   )

                 LIMIT 1"
            );

            $stmt->execute([
                (int)$calculation['employee_id'],
                $calculation['contribution_month'],
                $calculation['contribution_month']
            ]);

            if ($stmt->fetchColumn()) {
                throw new RuntimeException(
                    'A possible statutory deduction already exists for this month.'
                );
            }

            $deductions = [
                "SSS Contribution ($month)" =>
                    (float)$calculation['sss_employee'],

                "PhilHealth Contribution ($month)" =>
                    (float)$calculation['philhealth_employee'],

                "Pag-IBIG Contribution ($month)" =>
                    (float)$calculation['pagibig_employee'],

                "Withholding Tax ($month)" =>
                    (float)$calculation['withholding_tax']
            ];

            $total = array_sum($deductions);

            if ($total <= 0) {
                throw new RuntimeException(
                    'No employee deductions to apply.'
                );
            }

            $newDeductions = round(
                (float)$payroll['total_deductions'] +
                $total,
                2
            );

            $newNet = round(
                (float)$payroll['gross_pay'] -
                $newDeductions,
                2
            );

            if ($newNet < 0) {
                throw new RuntimeException(
                    'Deductions exceed gross pay.'
                );
            }

            // Insert individual adjustments.

            $stmt = $pdo->prepare(
                "INSERT INTO payroll_adjustments
                 (
                    payroll_record_id,
                    adjustment_type,
                    adjustment_name,
                    amount,
                    remarks,
                    created_by
                 )
                 VALUES (
                    ?,
                    'Deduction',
                    ?,
                    ?,
                    ?,
                    ?
                 )"
            );

            foreach ($deductions as $name => $amount) {

                if ($amount <= 0) {
                    continue;
                }

                $stmt->execute([
                    (int)$payroll['id'],
                    $name,
                    number_format(
                        $amount,
                        2,
                        '.',
                        ''
                    ),
                    'Monthly statutory calculation #' .
                    $calculationId,
                    $actor
                ]);
            }

            // Recalculate net pay.

            $stmt = $pdo->prepare(
                'UPDATE payroll_records
                 SET total_deductions = ?,
                     net_pay = ?,
                     updated_at = NOW()
                 WHERE id = ?'
            );

            $stmt->execute([
                $newDeductions,
                $newNet,
                (int)$payroll['id']
            ]);

            // Mark calculation as applied.

            $stmt = $pdo->prepare(
                "UPDATE statutory_monthly_calculations
                 SET status = 'Applied',
                     payroll_period_id = ?,
                     applied_by = ?,
                     applied_at = NOW()
                 WHERE id = ?
                   AND status = 'Draft'"
            );

            $stmt->execute([
                $periodId,
                $actor,
                $calculationId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'Unable to mark calculation as applied.'
                );
            }

            gcAudit(
                $pdo,
                $actor,
                'STATUTORY_APPLY',
                'Applied statutory deductions for employee #' .
                (int)$calculation['employee_id'] .
                ' to payroll period #' . $periodId
            );

            $message =
                'Deductions applied to Draft payroll. Review the payslip again before finalization.';

        } else {

            throw new RuntimeException(
                'Unknown action.'
            );
        }

        $pdo->commit();

        gcGo('success', $message);

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if (!($e instanceof RuntimeException)) {
            error_log(
                'Government contributions: ' .
                $e->getMessage()
            );
        }

        gcGo(
            'error',
            $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Unable to save. Check your payroll records and database setup.'
        );
    }
}

// ==========================================
// LOAD DATA
// ==========================================

$flash = $_SESSION['gc_flash'] ?? null;
unset($_SESSION['gc_flash']);

$employees = [];
$periods = [];
$rows = [];
$error = '';

try {

    $employees = $pdo->query(
        'SELECT
            id,
            employee_code,
            full_name
         FROM employees
         WHERE deleted_at IS NULL
         ORDER BY full_name'
    )->fetchAll(PDO::FETCH_ASSOC);

    $periods = $pdo->query(
        "SELECT
            id,
            period_name,
            start_date,
            end_date
         FROM payroll_periods
         WHERE status = 'Draft'
         ORDER BY start_date DESC
         LIMIT 80"
    )->fetchAll(PDO::FETCH_ASSOC);

    $rows = $pdo->query(
        'SELECT
            c.*,
            e.employee_code,
            e.full_name,
            pp.period_name

         FROM statutory_monthly_calculations c

         JOIN employees e
            ON e.id = c.employee_id

         LEFT JOIN payroll_periods pp
            ON pp.id = c.payroll_period_id

         ORDER BY
            c.contribution_month DESC,
            e.full_name

         LIMIT 200'
    )->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    error_log(
        'Government contributions load: ' .
        $e->getMessage()
    );

    $error =
        'Unable to load data. Check the Step 13 SQL setup.';
}

$csrf = csrf_token();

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

<meta name="robots" content="noindex,nofollow">

<title>
    Government Contributions | HR &amp; Payroll
</title>

<link rel="stylesheet" href="../css/style.css">

<style>
/* =====================================
   GOVERNMENT CONTRIBUTIONS DESIGN
===================================== */

.gc {
    color: #29382d;
}

.gc * {
    box-sizing: border-box;
}

.gc-head {
    margin: 24px 0;
}

.gc-head h1 {
    margin: 0 0 6px;
    font-size: 28px;
    letter-spacing: -0.5px;
}

.gc-muted {
    font-size: 13px;
    line-height: 1.6;
    color: #708074;
}

.gc-card {
    background: #ffffff;
    border: 1px solid #e1e9e2;
    border-radius: 14px;
    padding: 20px;
    margin-bottom: 15px;
}

.gc-card h2 {
    margin: 0 0 13px;
    font-size: 18px;
}

.gc-grid {
    display: grid;
    grid-template-columns:
        repeat(2, minmax(0, 1fr));
    gap: 15px;
}

.gc-grid > div {
    min-width: 0;
}

.gc-grid label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 6px;
}

.gc-grid select,
.gc-grid input:not([type="checkbox"]) {
    width: 100%;
    min-height: 43px;
    padding: 11px;
    border-radius: 9px;
    border: 1px solid #d9e5dc;
    background: white;
    font: inherit;
    font-size: 13px;
}

.gc-grid input:focus,
.gc-grid select:focus {
    outline: 2px solid #aac5af;
    outline-offset: 1px;
}

.gc-full {
    grid-column: 1 / -1;
}

/* =====================================
   FIXED CHECKBOX SIZE
===================================== */

.gc .gc-checks {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px 18px;
    margin: 4px 0;
}

.gc .gc-checks label {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
    font-weight: 500;
    margin: 0;
    cursor: pointer;
    white-space: normal;
}

/* IMPORTANT:
   Checkboxes stay 16x16px,
   instead of inheriting the full input width.
*/

.gc .gc-checks input[type="checkbox"],
.gc-dlg input[type="checkbox"] {
    appearance: auto;
    -webkit-appearance: checkbox;
    width: 16px !important;
    height: 16px !important;
    min-width: 16px !important;
    min-height: 16px !important;
    max-width: 16px !important;
    max-height: 16px !important;
    flex: 0 0 16px !important;
    padding: 0 !important;
    margin: 0 !important;
    border-radius: 3px;
    accent-color: #68876e;
    cursor: pointer;
    vertical-align: middle;
}

.gc .gc-checks input[type="checkbox"]:focus-visible,
.gc-dlg input[type="checkbox"]:focus-visible {
    outline: 2px solid #64846a;
    outline-offset: 3px;
}

/* =====================================
   BUTTONS
===================================== */

.gc-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 41px;
    background: #63856b;
    color: white;
    border: 0;
    border-radius: 9px;
    padding: 11px 16px;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition: background 0.2s;
}

.gc-btn:hover {
    background: #4d7055;
}

.gc-btn.alt {
    background: #eaf1eb;
    color: #47684e;
}

.gc-btn.alt:hover {
    background: #dce9df;
}

.gc-btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

/* =====================================
   ALERTS
===================================== */

.gc-alert {
    padding: 13px 15px;
    border-radius: 10px;
    background: #fff4df;
    color: #785b32;
    margin-bottom: 15px;
    font-size: 13px;
    line-height: 1.6;
}

.gc-alert.error {
    background: #fbe7e7;
    color: #923c3c;
}

.gc-alert.success {
    background: #e3f1e5;
    color: #326d42;
}

/* =====================================
   TABLE
===================================== */

.gc-scroll {
    overflow-x: auto;
}

.gc-table {
    width: 100%;
    min-width: 980px;
    border-collapse: collapse;
}

.gc-table th,
.gc-table td {
    padding: 12px 10px;
    border-bottom: 1px solid #ebf0eb;
    text-align: left;
    font-size: 12px;
    vertical-align: middle;
}

.gc-table th {
    background: #f7faf7;
    color: #607665;
    font-weight: 700;
}

.gc-table tbody tr:hover {
    background: #fafcf9;
}

.gc-table td small {
    display: block;
    color: #718374;
    margin-top: 5px;
}

.gc-table td strong {
    font-size: 12.5px;
}

.gc-pill {
    display: inline-block;
    border-radius: 16px;
    background: #fdf0df;
    color: #805f36;
    padding: 5px 10px;
    font-size: 11px;
    font-weight: 700;
}

.gc-pill.applied {
    background: #e4f1e5;
    color: #376945;
}

/* =====================================
   DIALOGS
===================================== */

.gc-dlg {
    width: min(510px, 94vw);
    max-height: 90vh;
    overflow-y: auto;
    border: 1px solid #dce5dc;
    border-radius: 14px;
    padding: 23px;
    color: #29382d;
    background: white;
}

.gc-dlg::backdrop {
    background: rgba(15, 30, 18, 0.55);
}

.gc-dlg h2 {
    margin: 0 0 12px;
    font-size: 20px;
}

.gc-dlg select {
    width: 100%;
    min-height: 43px;
    padding: 11px;
    border: 1px solid #d6e4d9;
    border-radius: 9px;
    background: white;
    font: inherit;
    font-size: 13px;
    margin: 7px 0 10px;
}

/* Confirmation checkbox row */

.gc-verify {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    font-size: 13px;
    line-height: 1.6;
    margin-top: 16px;
    cursor: pointer;
}

.gc-verify input[type="checkbox"] {
    margin-top: 3px !important;
}

.gc-actions {
    display: flex;
    gap: 10px;
    justify-content: flex-end;
    flex-wrap: wrap;
    margin-top: 18px;
}

/* =====================================
   MOBILE RESPONSIVE
===================================== */

@media (max-width: 650px) {

    .gc-grid {
        grid-template-columns: 1fr;
    }

    .gc-full {
        grid-column: auto;
    }

    .gc-card {
        padding: 16px;
    }

    .gc-head h1 {
        font-size: 24px;
    }

    .gc-checks {
        flex-direction: column;
        align-items: flex-start !important;
    }

    .gc .gc-checks label {
        width: 100%;
    }

    .gc-dlg {
        padding: 18px;
    }

    .gc-btn {
        width: auto;
    }
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <!-- SHARED SIDEBAR -->

    <?php
    require __DIR__ . '/../includes/sidebar.php';
    ?>

    <main class="dashboard-main gc">

        <!-- TOPBAR -->

        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="gc-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>

        </header>

        <!-- PAGE HEADING -->

        <div class="gc-head">

            <h1>
                Government Contributions &amp; Tax
            </h1>

            <p class="gc-muted">
                Monthly statutory calculations,
                draft records and payroll deductions
            </p>

        </div>

        <!-- INFORMATION NOTICE -->

        <div class="gc-alert">

            <strong>Important:</strong>

            Enter verified monthly salary bases,
            not a single payroll cutoff salary.

            Employer contributions are displayed
            separately and are never deducted
            from employee pay.

            Verify contribution eligibility,
            minimum-wage-earner status,
            and applicable tax exemptions
            before posting.

        </div>

        <!-- SUCCESS / ERROR MESSAGES -->

        <?php if ($flash): ?>

            <div class="gc-alert <?= escape(
                $flash['kind']
            ) ?>">

                <?= escape(
                    $flash['msg']
                ) ?>

            </div>

        <?php endif; ?>

        <?php if ($error): ?>

            <div class="gc-alert error">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <!-- ==================================
             CALCULATOR FORM
        ================================== -->

        <section class="gc-card">

            <h2>
                Calculate Monthly Contributions
            </h2>

            <form
                method="POST"
                class="gc-grid"
                id="saveForm"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= escape($csrf) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="save"
                >

                <!-- EMPLOYEE -->

                <div>

                    <label for="employee_id">
                        Employee
                    </label>

                    <select
                        id="employee_id"
                        name="employee_id"
                        required
                    >

                        <option value="">
                            Select Employee
                        </option>

                        <?php foreach (
                            $employees as $employee
                        ): ?>

                            <option
                                value="<?= (int)$employee['id'] ?>"
                            >

                                <?= escape(
                                    $employee['employee_code'] .
                                    ' — ' .
                                    $employee['full_name']
                                ) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <!-- MONTH -->

                <div>

                    <label for="month">
                        Contribution Month
                    </label>

                    <input
                        id="month"
                        name="month"
                        type="month"
                        min="2025-01"
                        max="2026-12"
                        value="<?= date('Y-m') ?>"
                        required
                    >

                </div>

                <!-- SSS -->

                <div>

                    <label for="sss_monthly_income">
                        SSS Monthly Compensation (₱)
                    </label>

                    <input
                        id="sss_monthly_income"
                        name="sss_monthly_income"
                        type="number"
                        min="0"
                        step="0.01"
                        placeholder="e.g. 18000"
                        required
                    >

                </div>

                <!-- PHILHEALTH -->

                <div>

                    <label for="philhealth_monthly_basic">
                        PhilHealth Monthly Basic (₱)
                    </label>

                    <input
                        id="philhealth_monthly_basic"
                        name="philhealth_monthly_basic"
                        type="number"
                        min="0"
                        step="0.01"
                        placeholder="e.g. 18000"
                        required
                    >

                </div>

                <!-- PAG-IBIG -->

                <div>

                    <label for="pagibig_monthly_income">
                        Pag-IBIG Monthly Income (₱)
                    </label>

                    <input
                        id="pagibig_monthly_income"
                        name="pagibig_monthly_income"
                        type="number"
                        min="0"
                        step="0.01"
                        placeholder="e.g. 18000"
                        required
                    >

                </div>

                <!-- TAXABLE SALARY -->

                <div>

                    <label for="taxable_monthly_compensation">
                        Monthly Taxable Compensation (₱)
                    </label>

                    <input
                        id="taxable_monthly_compensation"
                        name="taxable_monthly_compensation"
                        type="number"
                        min="0"
                        step="0.01"
                        placeholder="Before mandatory contributions"
                        required
                    >

                </div>

                <!-- ==================================
                     FIXED SIZE CHECKBOXES
                ================================== -->

                <div class="gc-full">

                    <p
                        class="gc-muted"
                        style="margin:0 0 10px"
                    >
                        <strong>
                            Applicable Contributions
                        </strong>
                    </p>

                    <div class="gc-checks">

                        <label>

                            <input
                                type="checkbox"
                                name="sss_enabled"
                                value="1"
                                checked
                            >

                            <span>SSS</span>

                        </label>

                        <label>

                            <input
                                type="checkbox"
                                name="philhealth_enabled"
                                value="1"
                                checked
                            >

                            <span>PhilHealth</span>

                        </label>

                        <label>

                            <input
                                type="checkbox"
                                name="pagibig_enabled"
                                value="1"
                                checked
                            >

                            <span>Pag-IBIG</span>

                        </label>

                        <label>

                            <input
                                type="checkbox"
                                name="tax_enabled"
                                value="1"
                                checked
                            >

                            <span>Withholding Tax</span>

                        </label>

                        <label>

                            <input
                                type="checkbox"
                                name="is_mwe"
                                value="1"
                            >

                            <span>
                                Verified Minimum-Wage Earner
                            </span>

                        </label>

                    </div>

                </div>

                <!-- SAVE BUTTON -->

                <div class="gc-full">

                    <button
                        class="gc-btn"
                        type="submit"
                    >
                        Save / Recalculate Draft
                    </button>

                </div>

            </form>

        </section>

        <!-- ==================================
             SAVED CONTRIBUTIONS
        ================================== -->

        <section class="gc-card">

            <h2>
                Monthly Calculations
            </h2>

            <p class="gc-muted">
                Review employee and employer shares.
                Applied records are locked to protect
                the existing payroll.
            </p>

            <div class="gc-scroll">

                <table class="gc-table">

                    <thead>

                        <tr>
                            <th>Employee / Month</th>
                            <th>SSS EE / ER + EC</th>
                            <th>PhilHealth EE / ER</th>
                            <th>Pag-IBIG EE / ER</th>
                            <th>Tax</th>
                            <th>Total Employee Deduction</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php foreach ($rows as $row): ?>

                            <?php

                            $totalEmployeeDeduction =
                                (float)$row['sss_employee'] +
                                (float)$row['philhealth_employee'] +
                                (float)$row['pagibig_employee'] +
                                (float)$row['withholding_tax'];

                            ?>

                            <tr>

                                <!-- EMPLOYEE -->

                                <td>

                                    <strong>
                                        <?= escape(
                                            $row['full_name']
                                        ) ?>
                                    </strong>

                                    <small>

                                        <?= escape(
                                            $row['employee_code']
                                        ) ?>

                                        ·

                                        <?= escape(
                                            substr(
                                                $row['contribution_month'],
                                                0,
                                                7
                                            )
                                        ) ?>

                                    </small>

                                </td>

                                <!-- SSS -->

                                <td>

                                    <?= gcMoney(
                                        $row['sss_employee']
                                    ) ?>

                                    <small>

                                        ER:
                                        <?= gcMoney(
                                            $row['sss_employer']
                                        ) ?>

                                        <br>

                                        EC:
                                        <?= gcMoney(
                                            $row['sss_ec_employer']
                                        ) ?>

                                    </small>

                                </td>

                                <!-- PHILHEALTH -->

                                <td>

                                    <?= gcMoney(
                                        $row['philhealth_employee']
                                    ) ?>

                                    <small>

                                        ER:
                                        <?= gcMoney(
                                            $row['philhealth_employer']
                                        ) ?>

                                    </small>

                                </td>

                                <!-- PAG-IBIG -->

                                <td>

                                    <?= gcMoney(
                                        $row['pagibig_employee']
                                    ) ?>

                                    <small>

                                        ER:
                                        <?= gcMoney(
                                            $row['pagibig_employer']
                                        ) ?>

                                    </small>

                                </td>

                                <!-- WITHHOLDING TAX -->

                                <td>

                                    <?= gcMoney(
                                        $row['withholding_tax']
                                    ) ?>

                                </td>

                                <!-- TOTAL -->

                                <td>

                                    <strong>
                                        <?= gcMoney(
                                            $totalEmployeeDeduction
                                        ) ?>
                                    </strong>

                                </td>

                                <!-- STATUS -->

                                <td>

                                    <span
                                        class="gc-pill <?= $row['status'] === 'Applied'
                                            ? 'applied'
                                            : '' ?>"
                                    >

                                        <?= escape(
                                            $row['status']
                                        ) ?>

                                    </span>

                                    <?php if (
                                        $row['period_name']
                                    ): ?>

                                        <small>

                                            <?= escape(
                                                $row['period_name']
                                            ) ?>

                                        </small>

                                    <?php endif; ?>

                                </td>

                                <!-- ACTION -->

                                <td>

                                    <?php if (
                                        $row['status'] === 'Draft'
                                    ): ?>

                                        <button
                                            class="gc-btn alt"
                                            type="button"
                                            data-apply="<?= (int)$row['id'] ?>"
                                            data-emp="<?= escape(
                                                $row['full_name']
                                            ) ?>"
                                            data-month="<?= escape(
                                                substr(
                                                    $row['contribution_month'],
                                                    0,
                                                    7
                                                )
                                            ) ?>"
                                            data-amount="<?= gcMoney(
                                                $totalEmployeeDeduction
                                            ) ?>"
                                        >

                                            Apply to Payroll

                                        </button>

                                    <?php else: ?>

                                        <span class="gc-muted">
                                            Posted
                                        </span>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        <?php if (!$rows): ?>

                            <tr>

                                <td
                                    colspan="8"
                                    class="gc-muted"
                                >

                                    No saved calculations yet.

                                    Select an employee and
                                    save a monthly calculation.

                                </td>

                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

    </main>

</div>

<!-- =====================================
     APPLY CONFIRMATION MODAL
===================================== -->

<dialog
    class="gc-dlg"
    id="applyDialog"
>

    <h2>
        Apply Statutory Deductions
    </h2>

    <p
        class="gc-muted"
        id="applySummary"
    ></p>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape($csrf) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="apply"
        >

        <input
            type="hidden"
            name="calculation_id"
            id="applyId"
        >

        <label for="applyPeriod">
            <strong>
                Select Payroll Draft Cutoff
            </strong>
        </label>

        <select
            id="applyPeriod"
            name="payroll_period_id"
            required
        >

            <option value="">
                Select a cutoff
            </option>

            <?php foreach ($periods as $period): ?>

                <option
                    value="<?= (int)$period['id'] ?>"
                    data-start="<?= escape(
                        $period['start_date']
                    ) ?>"
                    data-end="<?= escape(
                        $period['end_date']
                    ) ?>"
                >

                    <?= escape(
                        $period['period_name'] .
                        ' (' .
                        $period['start_date'] .
                        ' – ' .
                        $period['end_date'] .
                        ')'
                    ) ?>

                </option>

            <?php endforeach; ?>

        </select>

        <p class="gc-muted">

            Only Draft payroll periods
            within the contribution month
            can be selected.

        </p>

        <!-- FIXED CONFIRMATION CHECKBOX -->

        <label class="gc-verify">

            <input
                type="checkbox"
                name="confirm_verified"
                value="1"
                required
            >

            <span>

                I have verified the monthly salary
                bases, employee eligibility, and
                computed deductions.

            </span>

        </label>

        <div class="gc-actions">

            <button
                type="button"
                class="gc-btn alt"
                id="cancelApply"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="gc-btn"
            >
                Confirm Posting
            </button>

        </div>

    </form>

</dialog>

<!-- =====================================
     LOGOUT MODAL
===================================== -->

<dialog
    class="gc-dlg"
    id="logoutDialog"
>

    <h2>
        Confirm Logout
    </h2>

    <p class="gc-muted">
        Are you sure you want to log out?
    </p>

    <div class="gc-actions">

        <button
            class="gc-btn alt"
            type="button"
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
                value="<?= escape($csrf) ?>"
            >

            <button
                class="gc-btn"
                type="submit"
            >
                Log Out
            </button>

        </form>

    </div>

</dialog>

<script>
// =====================================
// SIDEBAR
// =====================================

document.getElementById(
    'sidebarToggle'
)?.addEventListener('click', () => {

    document.body.classList.toggle(
        'collapsed'
    );

});

// =====================================
// LOGOUT
// =====================================

const logoutDialog = document.getElementById(
    'logoutDialog'
);

document.getElementById(
    'openLogout'
)?.addEventListener('click', () => {

    logoutDialog.showModal();

});

document.getElementById(
    'cancelLogout'
)?.addEventListener('click', () => {

    logoutDialog.close();

});

// =====================================
// APPLY STATUTORY DEDUCTIONS
// =====================================

document.querySelectorAll(
    '[data-apply]'
).forEach(button => {

    button.addEventListener('click', () => {

        const month = button.dataset.month;

        document.getElementById(
            'applyId'
        ).value = button.dataset.apply;

        document.getElementById(
            'applySummary'
        ).textContent =
            button.dataset.emp +
            ' · ' +
            month +
            ' · Employee deduction: ' +
            button.dataset.amount;

        const select = document.getElementById(
            'applyPeriod'
        );

        select.value = '';

        [...select.options].forEach(option => {

            if (!option.value) {
                return;
            }

            const valid =
                option.dataset.start?.slice(0, 7)
                    === month &&
                option.dataset.end?.slice(0, 7)
                    === month;

            option.hidden = !valid;
            option.disabled = !valid;

        });

        document.getElementById(
            'applyDialog'
        ).showModal();

    });

});

// =====================================
// CANCEL APPLY
// =====================================

document.getElementById(
    'cancelApply'
)?.addEventListener('click', () => {

    document.getElementById(
        'applyDialog'
    ).close();

});
</script>

<?php
$widget =
    __DIR__ . '/../includes/account_widget.php';

if (is_file($widget)) {
    require $widget;
}
?>

</body>
</html>
