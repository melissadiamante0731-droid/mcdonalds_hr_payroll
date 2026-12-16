<?php
require_once __DIR__ . '/../includes/auth.php';

$user = require_login();
$role = (string) ($user['role_name'] ?? '');

$canManage = in_array(
    $role,
    ['administrator', 'hr_officer', 'payroll_officer'],
    true
);

$canReview = in_array(
    $role,
    ['administrator', 'payroll_officer'],
    true
);

if ($role === 'applicant') {
    http_response_code(403);
    exit('403 Forbidden: Payslips are for staff accounts.');
}

// =====================================
// HELPERS
// =====================================

function slipMoney($n): string
{
    return '₱' . number_format((float) $n, 2);
}

function slipHours($n): string
{
    return number_format((int) $n / 60, 2) . ' hrs';
}

function slipId($n): int
{
    $v = filter_var(
        $n,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    return $v === false || $v === null
        ? 0
        : (int) $v;
}

// Fingerprint ensures an old review does not
// appear current after payroll amounts change.

function slipFingerprint(
    PDO $pdo,
    int $periodId,
    bool $lock = false
): string {
    $sql = 'SELECT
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
            ORDER BY id';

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
            'Generate the payroll draft first.'
        );
    }

    $sql = 'SELECT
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
            ORDER BY pa.id';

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

function slipRedirect(
    int $periodId,
    string $kind,
    string $message
): void {
    $_SESSION['slip_flash'] = compact(
        'kind',
        'message'
    );

    $url = 'payslips.php';

    if ($periodId > 0) {
        $url .= '?period_id=' . $periodId;
    }

    header('Location: ' . $url, true, 303);
    exit;
}

// =====================================
// HANDLE DRAFT REVIEW
// =====================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $periodId = slipId(
        $_POST['period_id'] ?? null
    );

    try {
        if (!$canReview) {
            throw new RuntimeException(
                'Only Administrator or Payroll Officer may review drafts.'
            );
        }

        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh and try again.'
            );
        }

        if (
            ($_POST['action'] ?? '') !==
            'review_draft'
        ) {
            throw new RuntimeException(
                'Invalid action.'
            );
        }

        $decision = (string) (
            $_POST['decision'] ?? ''
        );

        $notes = trim(
            (string) ($_POST['notes'] ?? '')
        );

        if (!in_array(
            $decision,
            ['Reviewed', 'Needs Revision'],
            true
        )) {
            throw new RuntimeException(
                'Choose a valid review decision.'
            );
        }

        if (
            strlen($notes) < 5 ||
            strlen($notes) > 500
        ) {
            throw new RuntimeException(
                'Review notes must be 5–500 characters.'
            );
        }

        if (!$periodId) {
            throw new RuntimeException(
                'Select a payroll period.'
            );
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT
                id,
                status,
                end_date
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
                'Only Draft payroll periods can be reviewed.'
            );
        }

        $today = (
            new DateTimeImmutable(
                'today',
                new DateTimeZone('Asia/Manila')
            )
        )->format('Y-m-d');

        if (
            $decision === 'Reviewed' &&
            $period['end_date'] >= $today
        ) {
            throw new RuntimeException(
                'The payroll period must finish before marking its draft Reviewed.'
            );
        }

        $fingerprint = slipFingerprint(
            $pdo,
            $periodId,
            true
        );

        $stmt = $pdo->prepare(
            'INSERT INTO payroll_draft_reviews
                (
                    payroll_period_id,
                    review_status,
                    review_notes,
                    reviewed_by,
                    reviewed_at,
                    snapshot_hash
                )
             VALUES (?, ?, ?, ?, NOW(), ?)

             ON DUPLICATE KEY UPDATE
                review_status = VALUES(review_status),
                review_notes = VALUES(review_notes),
                reviewed_by = VALUES(reviewed_by),
                reviewed_at = NOW(),
                snapshot_hash = VALUES(snapshot_hash)'
        );

        $stmt->execute([
            $periodId,
            $decision,
            $notes,
            (int) $user['id'],
            $fingerprint
        ]);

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
            'PAYROLL_DRAFT_REVIEW',
            'Period #' . $periodId .
            ' review: ' . $decision .
            ' (not final approval)'
        ]);

        $pdo->commit();

        slipRedirect(
            $periodId,
            'success',
            'Draft review saved. This is NOT a payroll finalization or payment approval.'
        );

    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        slipRedirect(
            $periodId,
            'error',
            $e->getMessage()
        );

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Payslip review: ' .
            $e->getMessage()
        );

        slipRedirect(
            $periodId,
            'error',
            'Unable to save review. Check the payroll_draft_reviews table.'
        );
    }
}

// =====================================
// LOAD PAYSLIP DATA
// =====================================

$flash = $_SESSION['slip_flash'] ?? null;
unset($_SESSION['slip_flash']);

$periodId = slipId(
    $_GET['period_id'] ?? null
);

$employeeId = slipId(
    $_GET['employee_id'] ?? null
);

$periods = [];
$records = [];
$record = null;
$adjustments = [];
$selected = null;
$review = null;
$reviewStale = false;
$error = '';

try {
    if ($canManage) {

        // HR, Administrator, Payroll Officer
        // may preview any payroll record.

        $periods = $pdo->query(
            'SELECT
                id,
                period_name,
                start_date,
                end_date,
                status
             FROM payroll_periods
             ORDER BY start_date DESC, id DESC'
        )->fetchAll(PDO::FETCH_ASSOC);

        if (!$periodId && $periods) {
            $periodId = (int) $periods[0]['id'];
        }

        foreach ($periods as $p) {
            if ((int) $p['id'] === $periodId) {
                $selected = $p;
                break;
            }
        }

        if ($selected) {

            $stmt = $pdo->prepare(
                'SELECT
                    pr.*,
                    e.full_name,
                    e.employee_code,
                    d.department_name,
                    p.position_name
                 FROM payroll_records pr

                 JOIN employees e
                    ON e.id = pr.employee_id

                 LEFT JOIN departments d
                    ON d.id = e.department_id

                 LEFT JOIN positions p
                    ON p.id = e.position_id

                 WHERE pr.payroll_period_id = ?

                 ORDER BY e.full_name, pr.id'
            );

            $stmt->execute([$periodId]);

            $records = $stmt->fetchAll(
                PDO::FETCH_ASSOC
            );

            if (!$employeeId && $records) {
                $employeeId = (int) (
                    $records[0]['employee_id']
                );
            }

            foreach ($records as $r) {
                if (
                    (int) $r['employee_id'] ===
                    $employeeId
                ) {
                    $record = $r;
                    break;
                }
            }

            $stmt = $pdo->prepare(
                'SELECT
                    dr.*,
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

            if ($review) {
                try {
                    $reviewStale = !hash_equals(
                        (string) $review['snapshot_hash'],
                        slipFingerprint(
                            $pdo,
                            $periodId
                        )
                    );

                } catch (RuntimeException $e) {
                    $reviewStale = true;
                }
            }
        }

    } else {

        // Other staff may access their own
        // Finalized/Paid payslips ONLY.

        // Never trust an employee_id from
        // a URL for regular staff users.

        $stmt = $pdo->prepare(
            "SELECT
                pp.id,
                pp.period_name,
                pp.start_date,
                pp.end_date,
                pp.status

             FROM payroll_periods pp

             JOIN payroll_records pr
                ON pr.payroll_period_id = pp.id

             JOIN employees e
                ON e.id = pr.employee_id

             WHERE e.user_id = ?
               AND e.deleted_at IS NULL
               AND pp.status IN ('Finalized', 'Paid')

             ORDER BY pp.start_date DESC, pp.id DESC"
        );

        $stmt->execute([
            (int) $user['id']
        ]);

        $periods = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );

        if (!$periodId && $periods) {
            $periodId = (int) $periods[0]['id'];
        }

        foreach ($periods as $p) {
            if ((int) $p['id'] === $periodId) {
                $selected = $p;
                break;
            }
        }

        if ($selected) {

            $stmt = $pdo->prepare(
                'SELECT
                    pr.*,
                    e.full_name,
                    e.employee_code,
                    d.department_name,
                    p.position_name

                 FROM payroll_records pr

                 JOIN employees e
                    ON e.id = pr.employee_id

                 LEFT JOIN departments d
                    ON d.id = e.department_id

                 LEFT JOIN positions p
                    ON p.id = e.position_id

                 WHERE pr.payroll_period_id = ?
                   AND e.user_id = ?
                   AND e.deleted_at IS NULL

                 LIMIT 1'
            );

            $stmt->execute([
                $periodId,
                (int) $user['id']
            ]);

            $record = $stmt->fetch(
                PDO::FETCH_ASSOC
            ) ?: null;
        }
    }

    // Adjustments for the selected employee only.

    if ($record) {

        $stmt = $pdo->prepare(
            'SELECT
                adjustment_type,
                adjustment_name,
                amount,
                remarks

             FROM payroll_adjustments

             WHERE payroll_record_id = ?

             ORDER BY id'
        );

        $stmt->execute([
            (int) $record['id']
        ]);

        $adjustments = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );
    }

} catch (Throwable $e) {
    error_log(
        'Payslip page: ' .
        $e->getMessage()
    );

    $error =
        'Unable to load payslips. Run the Step 11.5 SQL first and check the payroll tables.';
}

$roleLabel = ucwords(
    str_replace('_', ' ', $role)
);

$isDraft = $selected &&
    $selected['status'] === 'Draft';
?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<title>Payslip Preview | McDonald's San Pedro Bayan</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.slip-top-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
    min-width: 0;
}

.slip-back-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 40px;
    padding: 8px 13px;
    border: 1px solid #D8D8D8;
    border-radius: 9px;
    background: #FFFFFF;
    color: #252525;
    text-decoration: none;
    font-size: 14px;
    font-weight: 700;
    white-space: nowrap;
}

.slip-back-link:hover {
    background: #FFF5D6;
    border-color: #FFC72C;
    color: #252525;
}

.slip-back-link svg {
    width: 18px;
    height: 18px;
    flex-shrink: 0;
}

.slip-title {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
    margin: 25px 0 16px;
}

.topbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
}

.topbar .account-inline-controls {
    display: inline-flex;
    flex-direction: row;
    align-items: center;
    justify-content: flex-end;
    gap: 10px;
    position: relative;
    flex: 0 0 auto;
    width: auto;
    height: auto;
    margin: 0;
    padding: 0;
    z-index: 1000;
}

.topbar .notification-bell-trigger,
.topbar .account-top-trigger {
    border-color: rgba(255,255,255,.35);
}

.slip-title h1 {
    margin: 0 0 5px;
    font-size: 30px;
    color: #252525;
}

.slip-muted {
    color: #666666;
    line-height: 1.5;
    font-size: 14px;
}

/* ==========================================
   PAYSLIPS - MATCH PAYROLL CARD CONTAINERS
   McDonald's RED / YELLOW / WHITE DESIGN
========================================== */
:root {
    --slip-red: #DA291C;
    --slip-red-dark: #B51F16;
    --slip-yellow: #FFC72C;
    --slip-yellow-light: #FFF4D6;
    --slip-charcoal: #252525;
    --slip-text: #303030;
    --slip-muted: #777777;
    --slip-border: #E7E7E7;
    --slip-background: #F7F7F7;
    --slip-white: #FFFFFF;
}

.dashboard-main {
    color: var(--slip-text);
    font-size: 15px;
    line-height: 1.5;
}

.slip-title {
    margin: 25px 0 18px;
}

.slip-title h1 {
    color: var(--slip-charcoal);
    font-size: 30px;
    line-height: 1.3;
    font-weight: 700;
}

.slip-muted {
    color: var(--slip-muted);
    line-height: 1.6;
}

/* Main payslip and review containers */
.slip-card {
    display: block;
    box-sizing: border-box;
    width: 100%;
    border: 1px solid var(--slip-border) !important;
    border-radius: 14px !important;
    background: var(--slip-white) !important;
    padding: 24px !important;
    margin: 16px 0 20px !important;
    color: var(--slip-text);
    box-shadow: 0 3px 12px rgba(0, 0, 0, .055);
}

.slip-card h2,
.slip-card h3 {
    color: var(--slip-charcoal);
    font-weight: 700;
}

/* Payroll period and employee filters */
.slip-toolbar {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    align-items: center;
    box-sizing: border-box;
    border: 1px solid var(--slip-border);
    border-radius: 14px;
    background: var(--slip-white);
    padding: 18px 22px;
    margin: 16px 0 20px;
    box-shadow: 0 3px 12px rgba(0, 0, 0, .045);
}

.slip-toolbar label {
    color: var(--slip-charcoal);
    font-weight: 700;
}

.slip-toolbar select {
    padding: 10px 12px;
    border: 1px solid #D8D8D8;
    border-radius: 9px;
    background: #FFFFFF;
    color: #252525;
    font: inherit;
    max-width: 100%;
}

.slip-btn {
    border: 0;
    border-radius: 9px;
    padding: 10px 15px;
    background: var(--slip-red);
    color: var(--slip-white);
    cursor: pointer;
    font: inherit;
    font-weight: 600;
    transition: background 0.2s ease, transform 0.2s ease;
}

.slip-btn:hover {
    background: var(--slip-red-dark);
    transform: translateY(-1px);
}

.slip-btn.secondary {
    background: #FFC72C;
    color: #252525;
}

.slip-btn.secondary:hover {
    background: #E6AE13;
}

.slip-summary {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px 20px;
}

.slip-line {
    display: flex;
    justify-content: space-between;
    gap: 14px;
    border-bottom: 1px solid #EAEAEA;
    padding: 10px 0;
}

.slip-line span {
    color: #555555;
}

.slip-line strong {
    text-align: right;
    color: #252525;
}

.slip-net {
    font-size: 19px;
    color: #252525;
    font-weight: 700;
    background: #FFF5D6;
    border: 1px solid #FFC72C;
    padding: 12px;
    border-radius: 9px;
}

.slip-net span,
.slip-net strong {
    color: #252525;
}

.slip-status {
    display: inline-block;
    background: #FFF0C2;
    color: #765300;
    padding: 5px 10px;
    border-radius: 25px;
    font-size: 12px;
    font-weight: bold;
}

.slip-alert {
    padding: 13px 15px;
    border-radius: 10px;
    background: #FFF5D6;
    border: 1px solid #FFC72C;
    color: #664B00;
    margin: 12px 0;
    line-height: 1.55;
}

.slip-alert.error {
    background: #FCE9E7;
    border-color: #DA291C;
    color: #9D2018;
}

.slip-alert.success {
    background: #FCE9E7;
    border-color: #DA291C;
    color: #9D2018;
}

.slip-review textarea {
    width: 100%;
    box-sizing: border-box;
    min-height: 92px;
    resize: vertical;
    padding: 11px;
    border: 1px solid #D8D8D8;
    border-radius: 10px;
    font: inherit;
    color: #252525;
    background: #FFFFFF;
}

.slip-review textarea:focus,
.slip-review select:focus,
.slip-toolbar select:focus {
    outline: 2px solid #FFC72C;
    border-color: #DA291C;
}

.slip-review select {
    padding: 10px;
    border: 1px solid #D8D8D8;
    border-radius: 9px;
    background: #FFFFFF;
    color: #252525;
}

.slip-table {
    width: 100%;
    border-collapse: collapse;
}

.slip-table th,
.slip-table td {
    padding: 10px;
    border-bottom: 1px solid #EAEAEA;
    text-align: left;
    font-size: 14px;
    color: #252525;
}

.slip-table th {
    background: #FFF5D6;
    color: #252525;
    font-weight: 700;
}

.slip-table th:last-child,
.slip-table td:last-child {
    text-align: right;
}

.slip-dialog {
    border: 1px solid #FFC72C;
    border-radius: 16px;
    padding: 24px;
    width: min(450px, 94vw);
    background: #FFFFFF;
    color: #252525;
}

.slip-dialog::backdrop {
    background: rgba(0, 0, 0, .55);
}

.slip-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 16px;
}

.slip-watermark {
    font-size: 14px;
    letter-spacing: 1px;
    color: #DA291C;
    font-weight: 800;
}

@media (max-width: 700px) {
    .slip-summary {
        grid-template-columns: 1fr;
    }

    .topbar {
        align-items: flex-start;
        flex-wrap: wrap;
    }

    .topbar .account-inline-controls {
        margin-left: auto;
    }

    .slip-title {
        align-items: flex-start;
    }
}

@media print {
    body {
        background: #FFFFFF !important;
    }

    .sidebar,
    .topbar,
    .slip-title,
    .slip-toolbar,
    .slip-review,
    .slip-noprint,
    .slip-actions {
        display: none !important;
    }

    .dashboard-main {
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
    }

    .dashboard-layout {
        display: block !important;
    }

    .slip-card {
        border: 0;
        margin: 0;
        padding: 0;
        box-shadow: none;
    }

    .slip-alert {
        border: 1px solid #DA291C;
        print-color-adjust: exact;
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

    <main class="dashboard-main">

        <header class="topbar dh-topbar">
            <div class="dh-brand-info">
                <strong>McDonald's San Pedro Bayan</strong>
                <span>HR &amp; Payroll Management System</span>
            </div>

            <div class="dh-user-area">
                <span class="dh-user-role">
                    <?= escape($roleLabel) ?>
                </span>

                <?php require __DIR__ . '/../includes/account_widget.php'; ?>
            </div>
        </header>

        <div class="slip-title">
            <div>
                <h1>
                    <?= $canManage
                        ? 'Payslip Preview &amp; Draft Review'
                        : 'My Payslips' ?>
                </h1>

                <p class="slip-muted">
                    Salary details are private and available
                    only to authorized accounts.
                </p>
            </div>
        </div>

        <div class="slip-top-actions">
            <a
                class="slip-back-link"
                href="<?= $canManage ? 'payroll.php' : '../dashboard.php' ?>"
                aria-label="Back to <?= $canManage ? 'Payroll' : 'Dashboard' ?>"
            >
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M19 12H5"></path>
                    <path d="m12 19-7-7 7-7"></path>
                </svg>
                Back to <?= $canManage ? 'Payroll' : 'Dashboard' ?>
            </a>
        </div>

        <?php if ($flash): ?>

            <p class="slip-alert <?= escape($flash['kind']) ?>">
                <?= escape($flash['message']) ?>
            </p>

        <?php endif; ?>

        <?php if ($error): ?>

            <p class="slip-alert error">
                <?= escape($error) ?>
            </p>

        <?php else: ?>

            <?php if (!$canManage): ?>

                <p class="slip-alert">
                    Only Finalized or Paid payslips will
                    appear here. Payroll Drafts are not
                    visible to employees.
                </p>

            <?php endif; ?>

            <!-- SELECT PAYROLL PERIOD -->
            <?php if ($periods): ?>

                <form method="GET" class="slip-toolbar">

                    <label for="period">
                        Payroll Period
                    </label>

                    <select
                        id="period"
                        name="period_id"
                        onchange="this.form.submit()"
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

                    <noscript>
                        <button class="slip-btn" type="submit">
                            View
                        </button>
                    </noscript>

                </form>

            <?php endif; ?>

            <!-- ADMIN / HR: SELECT EMPLOYEE -->
            <?php if (
                $selected &&
                $canManage &&
                $records
            ): ?>

                <form method="GET" class="slip-toolbar">

                    <input
                        type="hidden"
                        name="period_id"
                        value="<?= (int) $selected['id'] ?>"
                    >

                    <label for="employee">
                        Employee
                    </label>

                    <select
                        id="employee"
                        name="employee_id"
                        onchange="this.form.submit()"
                    >

                        <?php foreach ($records as $r): ?>

                            <option
                                value="<?= (int) $r['employee_id'] ?>"
                                <?= $record &&
                                    (int) $r['employee_id'] ===
                                    (int) $record['employee_id']
                                        ? 'selected'
                                        : '' ?>
                            >
                                <?= escape(
                                    $r['employee_code'] .
                                    ' — ' .
                                    $r['full_name']
                                ) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <noscript>
                        <button class="slip-btn" type="submit">
                            View
                        </button>
                    </noscript>

                </form>

            <?php endif; ?>

            <!-- DRAFT REVIEW -->
            <?php if ($selected && $canManage): ?>

                <section class="slip-card slip-review">

                    <h3>
                        Draft Review

                        <span class="slip-status">
                            <?= escape(
                                $review['review_status'] ??
                                'Not Reviewed'
                            ) ?>
                        </span>
                    </h3>

                    <?php if ($review): ?>

                        <p class="slip-muted">
                            Reviewer:
                            <?= escape(
                                $review['reviewer_name']
                            ) ?>

                            ·
                            <?= escape(
                                $review['reviewed_at']
                            ) ?>
                        </p>

                        <p class="slip-muted">
                            Notes:
                            <?= escape(
                                $review['review_notes']
                            ) ?>
                        </p>

                    <?php endif; ?>

                    <?php if ($reviewStale): ?>

                        <p class="slip-alert error">
                            Payroll amounts or adjustments
                            changed after the last review.
                            Review again.
                        </p>

                    <?php endif; ?>

                    <?php if (
                        !$reviewStale &&
                        $review &&
                        $review['review_status'] === 'Reviewed'
                    ): ?>

                        <p class="slip-alert">
                            Reviewed draft only — not
                            approved for release or payout.
                        </p>

                    <?php endif; ?>

                    <?php if (
                        $isDraft &&
                        $canReview &&
                        $records
                    ): ?>

                        <form
                            action="payslips.php"
                            method="POST"
                            id="reviewForm"
                        >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= escape(csrf_token()) ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="review_draft"
                            >

                            <input
                                type="hidden"
                                name="period_id"
                                value="<?= (int) $selected['id'] ?>"
                            >

                            <p>
                                <label for="decision">
                                    Decision
                                </label>
                            </p>

                            <select
                                id="decision"
                                name="decision"
                                required
                            >
                                <option value="Needs Revision">
                                    Needs Revision
                                </option>

                                <option value="Reviewed">
                                    Reviewed (preliminary only)
                                </option>
                            </select>

                            <p>
                                <label for="reviewNotes">
                                    Review Notes
                                </label>
                            </p>

                            <textarea
                                id="reviewNotes"
                                name="notes"
                                maxlength="500"
                                minlength="5"
                                required
                                placeholder="Explain the check or corrections needed..."
                            ></textarea>

                            <p class="slip-muted">
                                This review does not change
                                the payroll period status
                                or authorize payment.
                            </p>

                            <button
                                class="slip-btn"
                                type="submit"
                            >
                                Review Draft
                            </button>

                        </form>

                    <?php elseif (!$canReview): ?>

                        <p class="slip-muted">
                            Only Administrator and Payroll Officer
                            can record draft reviews.
                        </p>

                    <?php endif; ?>

                </section>

            <?php endif; ?>

            <!-- PAYSLIP -->
            <?php if ($record && $selected): ?>

                <section
                    class="slip-card"
                    id="printPayslip"
                >

                    <div class="slip-summary">

                        <div>

                            <h2>
                                <?= $isDraft
                                    ? 'DRAFT PAYSLIP PREVIEW'
                                    : 'PAYSLIP' ?>
                            </h2>

                            <?php if ($isDraft): ?>

                                <p class="slip-watermark">
                                    DRAFT — NOT FOR PAYMENT
                                </p>

                            <?php endif; ?>

                            <p>
                                <strong>
                                    <?= escape(
                                        $record['full_name']
                                    ) ?>
                                </strong>
                            </p>

                            <p class="slip-muted">
                                Employee ID:
                                <?= escape(
                                    $record['employee_code']
                                ) ?>
                            </p>

                            <p class="slip-muted">
                                <?= escape(
                                    $record['department_name'] ??
                                    '—'
                                ) ?>

                                ·

                                <?= escape(
                                    $record['position_name'] ??
                                    '—'
                                ) ?>
                            </p>

                        </div>

                        <div>

                            <p>
                                <strong>
                                    <?= escape(
                                        $selected['period_name']
                                    ) ?>
                                </strong>
                            </p>

                            <p class="slip-muted">
                                Period:
                                <?= escape(
                                    $selected['start_date']
                                ) ?>
                                to
                                <?= escape(
                                    $selected['end_date']
                                ) ?>
                            </p>

                            <p class="slip-muted">
                                Status:
                                <?= escape(
                                    $selected['status']
                                ) ?>
                            </p>

                            <p class="slip-muted">
                                Rate:
                                <?= slipMoney(
                                    $record['basic_rate']
                                ) ?>

                                /

                                <?= escape(
                                    strtolower(
                                        $record['pay_type']
                                    )
                                ) ?>
                            </p>

                        </div>

                    </div>

                    <hr>

                    <h3>Attendance &amp; Earnings</h3>

                    <div class="slip-line">
                        <span>
                            Regular
                            (<?= slipHours(
                                $record['regular_minutes']
                            ) ?>)
                        </span>

                        <strong>
                            <?= slipMoney(
                                $record['basic_pay']
                            ) ?>
                        </strong>
                    </div>

                    <div class="slip-line">
                        <span>
                            Paid Leave
                            (<?= slipHours(
                                $record['paid_leave_minutes']
                            ) ?>)
                        </span>

                        <strong>
                            <?= slipMoney(
                                $record['paid_leave_pay']
                            ) ?>
                        </strong>
                    </div>

                    <div class="slip-line">
                        <span>
                            Unpaid Leave
                            (<?= slipHours(
                                $record['unpaid_leave_minutes']
                            ) ?>)
                        </span>

                        <strong>₱0.00</strong>
                    </div>

                    <div class="slip-line">
                        <span>
                            Confirmed Absent
                            (<?= slipHours(
                                $record['absent_minutes']
                            ) ?>)
                        </span>

                        <strong>₱0.00</strong>
                    </div>

                    <div class="slip-line">
                        <span>
                            Approved Verified OT
                            (<?= slipHours(
                                $record['overtime_minutes']
                            ) ?>)
                        </span>

                        <strong>
                            <?= slipMoney(
                                $record['overtime_pay']
                            ) ?>
                        </strong>
                    </div>

                    <!-- ADJUSTMENTS -->
                    <?php if ($adjustments): ?>

                        <h3>Adjustments</h3>

                        <table class="slip-table">
                            <thead>
                                <tr>
                                    <th>Description</th>
                                    <th>Amount</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php foreach ($adjustments as $a): ?>

                                    <tr>
                                        <td>
                                            <?= escape(
                                                $a['adjustment_type'] .
                                                ': ' .
                                                $a['adjustment_name']
                                            ) ?>
                                        </td>

                                        <td>
                                            <?= $a['adjustment_type'] ===
                                                'Deduction'
                                                    ? '−'
                                                    : '+' ?>

                                            <?= slipMoney(
                                                $a['amount']
                                            ) ?>
                                        </td>
                                    </tr>

                                <?php endforeach; ?>

                            </tbody>
                        </table>

                    <?php endif; ?>

                    <hr>

                    <div class="slip-line">
                        <span>Allowances</span>

                        <strong>
                            <?= slipMoney(
                                $record['total_allowances']
                            ) ?>
                        </strong>
                    </div>

                    <div class="slip-line">
                        <span>Gross Pay</span>

                        <strong>
                            <?= slipMoney(
                                $record['gross_pay']
                            ) ?>
                        </strong>
                    </div>

                    <div class="slip-line">
                        <span>Deductions</span>

                        <strong>
                            −<?= slipMoney(
                                $record['total_deductions']
                            ) ?>
                        </strong>
                    </div>

                    <div class="slip-line slip-net">
                        <span>Net Pay</span>

                        <strong>
                            <?= slipMoney(
                                $record['net_pay']
                            ) ?>
                        </strong>
                    </div>

                    <?php if ($isDraft): ?>

                        <p class="slip-alert">
                            Preliminary only. Unpaid breaks,
                            holiday/rest-day premiums, night
                            differential and statutory
                            contributions are not fully
                            calculated. This is not an
                            official payslip.
                        </p>

                    <?php endif; ?>

                </section>

                <div class="slip-noprint">
                    <button
                        type="button"
                        class="slip-btn"
                        onclick="window.print()"
                    >
                        Print
                        <?= $isDraft
                            ? 'Draft Preview'
                            : 'Payslip' ?>
                    </button>
                </div>

            <?php elseif ($selected): ?>

                <p class="slip-card slip-muted">
                    No payslip record found in the
                    selected period.
                </p>

            <?php else: ?>

                <p class="slip-card slip-muted">
                    <?= $canManage
                        ? 'No payroll period exists yet. Create one in Payroll.'
                        : 'No released payslips available.' ?>
                </p>

            <?php endif; ?>

        <?php endif; ?>

    </main>

</div>

<!-- CUSTOM REVIEW CONFIRMATION -->
<dialog
    id="reviewConfirm"
    class="slip-dialog"
>

    <h3>Confirm Draft Review</h3>

    <p
        class="slip-muted"
        id="reviewSummary"
    ></p>

    <p class="slip-alert">
        This records a preliminary review only.
        It does not finalize payroll or authorize payment.
    </p>

    <div class="slip-actions">

        <button
            type="button"
            class="slip-btn secondary"
            id="cancelReview"
        >
            Back to Edit
        </button>

        <button
            type="button"
            class="slip-btn"
            id="saveReview"
        >
            Save Review
        </button>

    </div>

</dialog>

<!-- LOGOUT -->
<dialog
    id="logoutDialog"
    class="confirm-dialog"
>

    <h3>Confirm Logout</h3>

    <p>Are you sure you want to log out?</p>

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
// SIDEBAR
document.getElementById(
    'sidebarToggle'
)?.addEventListener('click', () => {
    document.body.classList.toggle('collapsed');
});

// LOGOUT
document.getElementById(
    'openLogout'
)?.addEventListener('click', () => {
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

// CUSTOM DRAFT REVIEW CONFIRMATION
const reviewForm = document.getElementById(
    'reviewForm'
);

if (reviewForm) {
    let confirmed = false;

    reviewForm.addEventListener(
        'submit',
        event => {
            if (confirmed) {
                return;
            }

            event.preventDefault();

            const decision =
                document.getElementById(
                    'decision'
                ).value;

            const notes =
                document.getElementById(
                    'reviewNotes'
                ).value;

            document.getElementById(
                'reviewSummary'
            ).textContent =
                'Decision: ' +
                decision +
                '. Notes: ' +
                notes;

            document.getElementById(
                'reviewConfirm'
            ).showModal();
        }
    );

    document.getElementById(
        'cancelReview'
    ).addEventListener('click', () => {
        document.getElementById(
            'reviewConfirm'
        ).close();
    });

    document.getElementById(
        'saveReview'
    ).addEventListener('click', () => {
        confirmed = true;

        document.getElementById(
            'reviewConfirm'
        ).close();

        reviewForm.requestSubmit();

        confirmed = false;
    });
}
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
