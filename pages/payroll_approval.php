<?php
require_once __DIR__ . '/../includes/auth.php';

$user = require_login();
$role = (string) ($user['role_name'] ?? '');

if (!in_array($role, [
    'administrator',
    'hr_officer',
    'payroll_officer'
], true)) {
    http_response_code(403);
    exit('403 Forbidden: Access denied.');
}

$canFinalize = $role === 'administrator';

// ==========================================
// HELPER FUNCTIONS
// ==========================================

function paId($value): int
{
    $id = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    return $id === false || $id === null
        ? 0
        : (int) $id;
}

function paMoney($value): string
{
    return '₱' . number_format(
        (float) $value,
        2
    );
}

function paRedirect(
    int $periodId,
    string $type,
    string $message
): void {
    $_SESSION['approval_flash'] = [
        'type' => $type,
        'message' => $message
    ];

    $url = 'payroll_approval.php';

    if ($periodId > 0) {
        $url .= '?period_id=' . $periodId;
    }

    header('Location: ' . $url, true, 303);
    exit;
}

// ==========================================
// PAYROLL FINGERPRINT
// Must match Payslip Review fingerprint
// ==========================================

function paFingerprint(
    PDO $pdo,
    int $periodId,
    bool $lock = false
): string {

    $sql = '
        SELECT
            id,
            employee_id,
            pay_type,
            basic_rate,
            standard_hours_per_day,
            overtime_multiplier,
            regular_minutes,
            paid_leave_minutes,
            absent_minutes,
            unpaid_leave_minutes,
            overtime_minutes,
            basic_pay,
            paid_leave_pay,
            overtime_pay,
            total_allowances,
            total_deductions,
            gross_pay,
            net_pay,
            calculated_at,
            updated_at

        FROM payroll_records

        WHERE payroll_period_id = ?

        ORDER BY id
    ';

    if ($lock) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$periodId]);

    $records = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

    if (!$records) {
        throw new RuntimeException(
            'Generate a payroll draft first.'
        );
    }

    $sql = '
        SELECT
            pa.id,
            pa.payroll_record_id,
            pa.adjustment_type,
            pa.adjustment_name,
            pa.amount,
            pa.remarks

        FROM payroll_adjustments pa

        JOIN payroll_records pr
            ON pr.id = pa.payroll_record_id

        WHERE pr.payroll_period_id = ?

        ORDER BY pa.id
    ';

    if ($lock) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$periodId]);

    $adjustments = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

    return hash(
        'sha256',
        json_encode(
            [$records, $adjustments],
            JSON_THROW_ON_ERROR
        )
    );
}

// ==========================================
// AUTOMATED PAYROLL VALIDATION
// ==========================================

function paValidate(
    PDO $pdo,
    array $period
): void {

    $periodId = (int) $period['id'];

    $today = (
        new DateTimeImmutable(
            'today',
            new DateTimeZone('Asia/Manila')
        )
    )->format('Y-m-d');

    // Payroll cutoff must be completed.

    if ($period['end_date'] >= $today) {
        throw new RuntimeException(
            'The payroll cutoff must be completed before finalization.'
        );
    }

    // Verify payroll records.

    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM payroll_records
         WHERE payroll_period_id = ?'
    );

    $stmt->execute([$periodId]);

    if ((int) $stmt->fetchColumn() === 0) {
        throw new RuntimeException(
            'No payroll records found. Generate a draft first.'
        );
    }

    // Validate payroll financial totals.

    $stmt = $pdo->prepare(
        'SELECT COUNT(*)

         FROM payroll_records

         WHERE payroll_period_id = ?

         AND (
             regular_minutes < 0
             OR paid_leave_minutes < 0
             OR unpaid_leave_minutes < 0
             OR absent_minutes < 0
             OR overtime_minutes < 0

             OR basic_pay < 0
             OR paid_leave_pay < 0
             OR overtime_pay < 0

             OR total_allowances < 0
             OR total_deductions < 0
             OR gross_pay < 0
             OR net_pay < 0

             OR ABS(
                 gross_pay -
                 (
                     basic_pay +
                     paid_leave_pay +
                     overtime_pay +
                     total_allowances
                 )
             ) > 0.009

             OR ABS(
                 net_pay -
                 (gross_pay - total_deductions)
             ) > 0.009
         )'
    );

    $stmt->execute([$periodId]);

    if ((int) $stmt->fetchColumn() > 0) {
        throw new RuntimeException(
            'Payroll totals are inconsistent. Review the draft first.'
        );
    }

    // Make sure scheduled employees
    // have payroll records.

    $stmt = $pdo->prepare(
        'SELECT COUNT(DISTINCT sh.id)

         FROM employee_shifts sh

         JOIN employees e
            ON e.id = sh.employee_id

         LEFT JOIN payroll_records pr
            ON pr.employee_id = sh.employee_id
           AND pr.payroll_period_id = ?

         WHERE sh.shift_date BETWEEN ? AND ?
           AND e.deleted_at IS NULL
           AND pr.id IS NULL'
    );

    $stmt->execute([
        $periodId,
        $period['start_date'],
        $period['end_date']
    ]);

    if ((int) $stmt->fetchColumn() > 0) {
        throw new RuntimeException(
            'Some scheduled employees are missing from payroll.'
        );
    }

    // Check unresolved attendance
    // and absence/leave conflicts.

    $stmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT sh.id)

         FROM employee_shifts sh

         JOIN employees e
            ON e.id = sh.employee_id

         LEFT JOIN attendance_records ar
            ON ar.shift_id = sh.id

         LEFT JOIN payroll_absence_reviews ab
            ON ab.shift_id = sh.id

         LEFT JOIN leave_requests l
            ON l.employee_id = sh.employee_id
           AND l.status = 'Approved'
           AND l.deleted_at IS NULL
           AND l.start_date <= sh.shift_date
           AND l.end_date >= sh.shift_date

         WHERE sh.shift_date BETWEEN ? AND ?
           AND e.deleted_at IS NULL

           AND (
               (
                   ar.time_in IS NULL
                   AND ar.time_out IS NOT NULL
               )

               OR (
                   ar.time_in IS NOT NULL
                   AND ar.time_out IS NULL
               )

               OR (
                   ar.time_in IS NULL
                   AND ar.time_out IS NULL
                   AND ab.id IS NULL
                   AND l.id IS NULL
               )

               OR (
                   ab.id IS NOT NULL
                   AND (
                       ar.time_in IS NOT NULL
                       OR ar.time_out IS NOT NULL
                       OR l.id IS NOT NULL
                   )
               )

               OR (
                   l.id IS NOT NULL
                   AND (
                       ar.time_in IS NOT NULL
                       OR ar.time_out IS NOT NULL
                   )
               )
           )"
    );

    $stmt->execute([
        $period['start_date'],
        $period['end_date']
    ]);

    if ((int) $stmt->fetchColumn() > 0) {
        throw new RuntimeException(
            'Unresolved attendance or leave records exist. Review them before finalizing.'
        );
    }
}

// ==========================================
// HANDLE FINALIZATION
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $periodId = paId(
        $_POST['period_id'] ?? null
    );

    try {

        if (!$canFinalize) {
            throw new RuntimeException(
                'Only Administrator can finalize payroll.'
            );
        }

        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh and retry.'
            );
        }

        if (
            ($_POST['action'] ?? '') !== 'finalize'
        ) {
            throw new RuntimeException(
                'Invalid payroll action.'
            );
        }

        if (!$periodId) {
            throw new RuntimeException(
                'Invalid payroll period.'
            );
        }

        $pdo->beginTransaction();

        // Lock selected payroll period.

        $stmt = $pdo->prepare(
            'SELECT *
             FROM payroll_periods
             WHERE id = ?
             FOR UPDATE'
        );

        $stmt->execute([$periodId]);

        $period = $stmt->fetch(
            PDO::FETCH_ASSOC
        );

        if (
            !$period ||
            $period['status'] !== 'Draft'
        ) {
            throw new RuntimeException(
                'Only Draft payroll can be finalized.'
            );
        }

        // Validate records.

        paValidate($pdo, $period);

        $fingerprint = paFingerprint(
            $pdo,
            $periodId,
            true
        );

        // Check existing Payslip Review.

        $stmt = $pdo->prepare(
            'SELECT
                review_status,
                reviewed_by,
                snapshot_hash

             FROM payroll_draft_reviews

             WHERE payroll_period_id = ?

             FOR UPDATE'
        );

        $stmt->execute([$periodId]);

        $review = $stmt->fetch(
            PDO::FETCH_ASSOC
        );

        if (
            !$review ||
            $review['review_status'] !== 'Reviewed'
        ) {
            throw new RuntimeException(
                'Payroll must be reviewed first in Payslip & Review.'
            );
        }

        // Block outdated review.

        if (!hash_equals(
            (string) $review['snapshot_hash'],
            $fingerprint
        )) {
            throw new RuntimeException(
                'Payroll changed after the last review. Review the updated draft first.'
            );
        }

        // Different account must review.

        if (
            (int) $review['reviewed_by'] ===
            (int) $user['id']
        ) {
            throw new RuntimeException(
                'The reviewer and final approver must be different accounts.'
            );
        }

        // Finalize period.

        $stmt = $pdo->prepare(
            "UPDATE payroll_periods
             SET status = 'Finalized'
             WHERE id = ?
               AND status = 'Draft'"
        );

        $stmt->execute([$periodId]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Payroll status changed. Refresh the page.'
            );
        }

        // Audit log.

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
            (int) $user['id'],
            'PAYROLL_FINALIZE',
            'Finalized payroll period #' .
            $periodId .
            ' after independent review by user #' .
            (int) $review['reviewed_by']
        ]);

        $pdo->commit();

        paRedirect(
            $periodId,
            'success',
            'Payroll finalized successfully. Payment has not been recorded.'
        );

    } catch (RuntimeException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        paRedirect(
            $periodId,
            'error',
            $e->getMessage()
        );

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Payroll Approval: ' .
            $e->getMessage()
        );

        paRedirect(
            $periodId,
            'error',
            'Unable to finalize payroll. Check your database and payroll records.'
        );
    }
}

// ==========================================
// LOAD PAYROLL DATA
// ==========================================

$flash = $_SESSION['approval_flash'] ?? null;
unset($_SESSION['approval_flash']);

$periods = [];
$selected = null;
$records = [];
$review = null;
$reviewCurrent = false;
$error = '';

try {

    $periods = $pdo->query(
        'SELECT
            pp.id,
            pp.period_name,
            pp.start_date,
            pp.end_date,
            pp.status,

            COUNT(pr.id) AS employee_count,

            COALESCE(
                SUM(pr.gross_pay),
                0
            ) AS total_gross,

            COALESCE(
                SUM(pr.net_pay),
                0
            ) AS total_net

         FROM payroll_periods pp

         LEFT JOIN payroll_records pr
            ON pr.payroll_period_id = pp.id

         GROUP BY
            pp.id,
            pp.period_name,
            pp.start_date,
            pp.end_date,
            pp.status

         ORDER BY
            pp.start_date DESC,
            pp.id DESC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $selectedId = paId(
        $_GET['period_id'] ?? null
    );

    if (!$selectedId && $periods) {
        $selectedId = (int) $periods[0]['id'];
    }

    foreach ($periods as $p) {

        if (
            (int) $p['id'] === $selectedId
        ) {
            $selected = $p;
            break;
        }
    }

    if ($selected) {

        $periodId = (int) $selected['id'];

        // Employee payroll breakdown.

        $stmt = $pdo->prepare(
            'SELECT
                pr.*,
                e.employee_code,
                e.full_name

             FROM payroll_records pr

             JOIN employees e
                ON e.id = pr.employee_id

             WHERE pr.payroll_period_id = ?

             ORDER BY e.full_name'
        );

        $stmt->execute([$periodId]);

        $records = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );

        // Review information.

        $stmt = $pdo->prepare(
            'SELECT
                dr.review_status,
                dr.review_notes,
                dr.reviewed_by,
                dr.reviewed_at,
                dr.snapshot_hash,
                u.full_name AS reviewer_name

             FROM payroll_draft_reviews dr

             JOIN users u
                ON u.id = dr.reviewed_by

             WHERE dr.payroll_period_id = ?'
        );

        $stmt->execute([$periodId]);

        $review = $stmt->fetch(
            PDO::FETCH_ASSOC
        ) ?: null;

        if ($records && $review) {

            $currentHash = paFingerprint(
                $pdo,
                $periodId
            );

            $reviewCurrent =
                $review['review_status'] === 'Reviewed' &&
                hash_equals(
                    (string) $review['snapshot_hash'],
                    $currentHash
                );
        }
    }

} catch (Throwable $e) {

    error_log(
        'Payroll Approval Load: ' .
        $e->getMessage()
    );

    $error =
        'Unable to load payroll approval data. Check the payroll database.';
}

$isDraft = $selected &&
    $selected['status'] === 'Draft';

$independentReviewer =
    $review &&
    (int) $review['reviewed_by'] !==
    (int) $user['id'];

$today = (
    new DateTimeImmutable(
        'today',
        new DateTimeZone('Asia/Manila')
    )
)->format('Y-m-d');

$cutoffComplete =
    $selected &&
    $selected['end_date'] < $today;

$canOpenFinalize =
    $canFinalize &&
    $isDraft &&
    $reviewCurrent &&
    $independentReviewer &&
    $cutoffComplete;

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

<title>
    Payroll Approval | McDonald's San Pedro Bayan
</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.pa-page {
    --pa-primary: #DA291C;
    --pa-dark: #252525;
    --pa-muted: #777777;
    --pa-border: #E5E5E5;
    --pa-soft: #FFF9E8;

    color: var(--pa-dark);
}

.pa-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 14px;
    margin: 26px 0 20px;
}

.pa-header h1 {
    font-size: 29px;
    margin: 0 0 6px;
    letter-spacing: -.5px;
    color: #252525;
}

.pa-muted {
    font-size: 13px;
    color: var(--pa-muted);
    line-height: 1.6;
    margin: 0;
}

.pa-panel {
    background: #FFFFFF;
    border: 1px solid var(--pa-border);
    border-radius: 13px;
    padding: 20px;
    margin-bottom: 16px;
}

.pa-panel h2 {
    font-size: 17px;
    margin: 0 0 10px;
    color: var(--pa-dark);
}

.pa-flex {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 14px;
}

.pa-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}

.pa-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 42px;
    border: none;
    border-radius: 9px;
    padding: 10px 16px;
    background: #DA291C;
    color: #FFFFFF;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none;
    transition: background .2s ease, transform .2s ease;
}

.pa-btn:hover:not(:disabled) {
    background: #B51F16;
    color: #FFFFFF;
}

.pa-btn:active:not(:disabled) {
    transform: translateY(1px);
}

.pa-btn.secondary {
    background: #FFC72C;
    color: #252525;
}

.pa-btn.secondary:hover:not(:disabled) {
    background: #E5AE13;
    color: #252525;
}

.pa-btn:disabled {
    opacity: .48;
    cursor: not-allowed;
}

.pa-select {
    min-height: 42px;
    padding: 10px 12px;
    border: 1px solid var(--pa-border);
    border-radius: 9px;
    background: #FFFFFF;
    color: #252525;
    font: inherit;
    font-size: 13px;
    width: min(340px, 100%);
}

.pa-select:focus {
    outline: 2px solid #FFC72C;
    outline-offset: 2px;
    border-color: #DA291C;
}

.pa-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 16px;
}

.pa-stat {
    padding: 19px;
    background: #FFFFFF;
    border: 1px solid var(--pa-border);
    border-radius: 12px;
}

.pa-stat strong {
    display: block;
    margin-top: 7px;
    font-size: 25px;
    color: #DA291C;
    overflow-wrap: anywhere;
}

.pa-badge {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 25px;
    background: #FFF3D0;
    color: #755000;
    font-size: 12px;
    font-weight: 700;
}

.pa-badge.success {
    background: #FCE8E6;
    color: #B51F16;
}

.pa-badge.error {
    background: #FCE8E6;
    color: #B51F16;
}

.pa-review {
    display: flex;
    align-items: center;
    gap: 15px;
    padding: 15px;
    border: 1px solid var(--pa-border);
    border-radius: 10px;
    background: var(--pa-soft);
}

.pa-review-icon {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    flex-shrink: 0;
    border-radius: 12px;
    background: #FFF0C2;
    color: #B51F16;
    font-size: 22px;
    font-weight: 700;
}

.pa-review-content {
    min-width: 0;
    flex: 1;
}

.pa-review-content strong {
    display: block;
    font-size: 14px;
    margin-bottom: 4px;
    color: #252525;
}

.pa-review-content small {
    font-size: 12px;
    color: var(--pa-muted);
    line-height: 1.5;
}

.pa-notice {
    padding: 13px 15px;
    margin-bottom: 16px;
    border: 1px solid #F0D98F;
    background: #FFF9E8;
    border-radius: 10px;
    font-size: 13px;
    color: #70551A;
    line-height: 1.6;
}

.pa-notice strong {
    color: #252525;
}

.pa-flash {
    padding: 12px 15px;
    border-radius: 9px;
    margin-bottom: 15px;
    font-size: 13px;
}

.pa-flash.success {
    background: #FCE8E6;
    border: 1px solid #F3C2BD;
    color: #A51D14;
}

.pa-flash.error {
    background: #FCE8E6;
    border: 1px solid #F3C2BD;
    color: #A51D14;
}

.pa-table-wrap {
    overflow-x: auto;
}

.pa-table {
    width: 100%;
    min-width: 770px;
    border-collapse: collapse;
}

.pa-table th,
.pa-table td {
    padding: 12px 10px;
    text-align: left;
    border-bottom: 1px solid #EEEEEE;
    font-size: 13px;
}

.pa-table th {
    background: #FFF4D6;
    color: #252525;
    font-size: 12px;
    font-weight: 700;
}

.pa-table tbody tr:hover {
    background: #FFFBF0;
}

.pa-table td {
    color: #333333;
}

.pa-table td:last-child,
.pa-table th:last-child {
    text-align: right;
}

.pa-table small {
    display: block;
    color: var(--pa-muted);
    margin-top: 4px;
}

.pa-link {
    color: #DA291C;
    text-decoration: none;
    font-weight: 650;
}

.pa-link:hover {
    color: #B51F16;
    text-decoration: underline;
}

.pa-dialog {
    width: min(460px, 94vw);
    max-height: 90vh;
    overflow: auto;
    border: 1px solid #F0D98F;
    border-radius: 16px;
    padding: 25px;
    background: #FFFFFF;
    color: #252525;
}

.pa-dialog::backdrop {
    background: rgba(37, 37, 37, .60);
}

.pa-dialog h2 {
    margin: 0 0 9px;
    font-size: 19px;
    color: #252525;
}

.pa-dialog-actions {
    display: flex;
    gap: 10px;
    justify-content: flex-end;
    margin-top: 22px;
    flex-wrap: wrap;
}

@media (max-width: 720px) {
    .pa-stats {
        grid-template-columns: 1fr;
    }

    .pa-header h1 {
        font-size: 25px;
    }

    .pa-panel {
        padding: 16px;
    }

    .pa-select {
        width: 100%;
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

    <main class="dashboard-main pa-page">

        <!-- TOPBAR -->
        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="pa-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>

        </header>

        <!-- HEADER -->
        <div class="pa-header">

            <div>
                <h1>Payroll Approval</h1>

                <p class="pa-muted">
                    Review payroll records and finalize
                    approved salary computations.
                </p>
            </div>

            <div class="pa-actions">

                <a
                    class="pa-btn secondary"
                    href="payroll.php"
                >
                    Payroll
                </a>

                <a
                    class="pa-btn secondary"
                    href="payslips.php"
                >
                    Payslips &amp; Review
                </a>

            </div>

        </div>

        <!-- NOTICE -->
        <div class="pa-notice">
            <strong>Important:</strong>
            Finalization should only be used after
            verifying all applicable payroll computations,
            including employee deductions and wage premiums.

            This action does not record payment.
        </div>

        <?php if ($flash): ?>

            <div class="pa-flash <?= escape($flash['type']) ?>">
                <?= escape($flash['message']) ?>
            </div>

        <?php endif; ?>

        <?php if ($error): ?>

            <div class="pa-flash error">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <!-- PERIOD SELECTION -->
        <section class="pa-panel">

            <div class="pa-flex">

                <div>
                    <h2>Payroll Period</h2>
                    <p class="pa-muted">
                        Select a payroll cutoff to review.
                    </p>
                </div>

                <form method="GET" class="pa-actions">

                    <select
                        name="period_id"
                        class="pa-select"
                        aria-label="Payroll period"
                    >

                        <?php foreach ($periods as $p): ?>

                            <option
                                value="<?= (int) $p['id'] ?>"

                                <?= $selected &&
                                    (int) $selected['id'] ===
                                    (int) $p['id']
                                        ? 'selected'
                                        : '' ?>
                            >
                                <?= escape(
                                    $p['period_name'] .
                                    ' — ' .
                                    $p['status']
                                ) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <button
                        type="submit"
                        class="pa-btn"
                    >
                        View
                    </button>

                </form>

            </div>

        </section>

        <?php if ($selected): ?>

            <!-- SUMMARY -->
            <div class="pa-stats">

                <div class="pa-stat">
                    <span class="pa-muted">
                        Payroll Status
                    </span>

                    <strong>
                        <?= escape($selected['status']) ?>
                    </strong>
                </div>

                <div class="pa-stat">
                    <span class="pa-muted">
                        Total Employees
                    </span>

                    <strong>
                        <?= (int) $selected['employee_count'] ?>
                    </strong>
                </div>

                <div class="pa-stat">
                    <span class="pa-muted">
                        Net Payroll Amount
                    </span>

                    <strong>
                        <?= paMoney($selected['total_net']) ?>
                    </strong>
                </div>

            </div>

            <!-- REVIEW STATUS -->
            <section class="pa-panel">

                <div class="pa-flex">

                    <div>
                        <h2>
                            <?= escape(
                                $selected['period_name']
                            ) ?>
                        </h2>

                        <p class="pa-muted">
                            <?= escape($selected['start_date']) ?>
                            to
                            <?= escape($selected['end_date']) ?>
                        </p>
                    </div>

                    <span class="pa-badge <?= $selected['status'] === 'Finalized'
                        ? 'success'
                        : '' ?>">
                        <?= escape($selected['status']) ?>
                    </span>

                </div>

                <div
                    class="pa-review"
                    style="margin-top:16px"
                >

                    <div class="pa-review-icon">
                        ✓
                    </div>

                    <div class="pa-review-content">

                        <strong>
                            Payroll Review
                        </strong>

                        <?php if ($reviewCurrent): ?>

                            <small>
                                Reviewed by
                                <?= escape(
                                    $review['reviewer_name']
                                ) ?>

                                on
                                <?= escape(
                                    $review['reviewed_at']
                                ) ?>
                            </small>

                        <?php elseif ($review): ?>

                            <small>
                                Review status:
                                <?= escape(
                                    $review['review_status']
                                ) ?>.

                                Re-review may be required
                                if payroll data changed.
                            </small>

                        <?php else: ?>

                            <small>
                                Pending review.
                                The payroll draft must
                                be reviewed before finalization.
                            </small>

                        <?php endif; ?>

                    </div>

                    <span class="pa-badge <?= $reviewCurrent
                        ? 'success'
                        : 'error' ?>">

                        <?= $reviewCurrent
                            ? 'Reviewed'
                            : 'Pending' ?>

                    </span>

                </div>

                <div style="margin-top:12px">

                    <a
                        class="pa-link"
                        href="payslips.php?period_id=<?= (int) $selected['id'] ?>"
                    >
                        Open Payslip &amp; Review
                    </a>

                </div>

            </section>

            <!-- PAYROLL TABLE -->
            <section class="pa-panel">

                <div class="pa-flex">

                    <h2>
                        Employee Payroll Summary
                    </h2>

                    <span class="pa-muted">
                        <?= count($records) ?> employee(s)
                    </span>

                </div>

                <?php if (!$records): ?>

                    <p class="pa-muted">
                        No payroll records generated yet.
                    </p>

                <?php else: ?>

                    <div class="pa-table-wrap">

                        <table class="pa-table">

                            <thead>
                                <tr>
                                    <th>Employee</th>
                                    <th>Basic Pay</th>
                                    <th>Paid Leave</th>
                                    <th>Overtime Pay</th>
                                    <th>Allowances</th>
                                    <th>Deductions</th>
                                    <th>Net Pay</th>
                                </tr>
                            </thead>

                            <tbody>

                            <?php foreach ($records as $r): ?>

                                <tr>

                                    <td>
                                        <strong>
                                            <?= escape(
                                                $r['full_name']
                                            ) ?>
                                        </strong>

                                        <small>
                                            <?= escape(
                                                $r['employee_code']
                                            ) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <?= paMoney(
                                            $r['basic_pay']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= paMoney(
                                            $r['paid_leave_pay']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= paMoney(
                                            $r['overtime_pay']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= paMoney(
                                            $r['total_allowances']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= paMoney(
                                            $r['total_deductions']
                                        ) ?>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= paMoney(
                                                $r['net_pay']
                                            ) ?>
                                        </strong>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            </tbody>
                        </table>

                    </div>

                <?php endif; ?>

            </section>

            <!-- FINALIZATION -->
            <section class="pa-panel">

                <div class="pa-flex">

                    <div>

                        <h2>
                            Payroll Finalization
                        </h2>

                        <?php if (
                            $selected['status'] === 'Finalized'
                        ): ?>

                            <p class="pa-muted">
                                This payroll period has
                                been finalized.
                                No payment has been recorded.
                            </p>

                        <?php elseif (!$reviewCurrent): ?>

                            <p class="pa-muted">
                                Payroll review is required
                                before finalization.
                            </p>

                        <?php elseif (!$independentReviewer): ?>

                            <p class="pa-muted">
                                Another authorized account
                                must review this draft
                                before Administrator finalization.
                            </p>

                        <?php else: ?>

                            <p class="pa-muted">
                                The draft has been reviewed.
                                Administrator may finalize
                                after verifying the applicable
                                payroll computations.
                            </p>

                        <?php endif; ?>

                    </div>

                    <?php if (
                        $isDraft &&
                        $canFinalize
                    ): ?>

                        <button
                            class="pa-btn"
                            type="button"
                            id="openFinalize"

                            <?= $canOpenFinalize
                                ? ''
                                : 'disabled' ?>
                        >
                            Finalize Payroll
                        </button>

                    <?php elseif (
                        $selected['status'] === 'Finalized'
                    ): ?>

                        <span class="pa-badge success">
                            Finalized
                        </span>

                    <?php endif; ?>

                </div>

            </section>

        <?php else: ?>

            <section class="pa-panel">
                <h2>No Payroll Period</h2>

                <p class="pa-muted">
                    Create a payroll period first
                    in Payroll Management.
                </p>
            </section>

        <?php endif; ?>

    </main>

</div>

<!-- CUSTOM FINALIZATION CONFIRMATION -->
<dialog
    class="pa-dialog"
    id="finalizeDialog"
>

    <h2>Confirm Payroll Finalization</h2>

    <p class="pa-muted">
        You are about to finalize the
        selected payroll period.

        Finalized payroll can no longer
        be recalculated or edited
        through the Draft Payroll module.
    </p>

    <p
        class="pa-muted"
        style="margin-top:12px"
    >
        Confirm that all applicable earnings,
        deductions, and employee records
        have been verified.

        This action does not transfer
        money or mark salaries as Paid.
    </p>

    <form
        action="payroll_approval.php"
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
            value="finalize"
        >

        <input
            type="hidden"
            name="period_id"
            value="<?= $selected
                ? (int) $selected['id']
                : 0 ?>"
        >

        <div class="pa-dialog-actions">

            <button
                type="button"
                class="pa-btn secondary"
                id="cancelFinalize"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="pa-btn"
            >
                Confirm Finalization
            </button>

        </div>

    </form>

</dialog>

<!-- LOGOUT CONFIRMATION -->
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
            method="POST"
            action="../logout.php"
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
// SIDEBAR

document.getElementById(
    'sidebarToggle'
)?.addEventListener('click', () => {

    document.body.classList.toggle(
        'collapsed'
    );

});

// LOGOUT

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

// PAYROLL FINALIZATION

const finalizeDialog = document.getElementById(
    'finalizeDialog'
);

document.getElementById(
    'openFinalize'
)?.addEventListener('click', () => {

    finalizeDialog.showModal();

});

document.getElementById(
    'cancelFinalize'
)?.addEventListener('click', () => {

    finalizeDialog.close();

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