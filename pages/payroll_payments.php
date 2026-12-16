<?php
require_once __DIR__ . '/../includes/auth.php';
date_default_timezone_set('Asia/Manila');

$user = require_login();
$role = (string)($user['role_name'] ?? '');
$actorId = (int)($user['id'] ?? 0);

$canVerify = in_array($role, [
    'administrator',
    'payroll_officer'
], true);

$canMarkPaid = $role === 'administrator';

if (!in_array($role, [
    'administrator',
    'payroll_officer',
    'hr_officer',
    'finance_officer'
], true)) {
    http_response_code(403);
    exit('403 Forbidden: Payment management access denied.');
}

header('Cache-Control: private, no-store, max-age=0');

// =====================================
// HELPERS
// =====================================

function pmId($value): int
{
    $v = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    return $v === false || $v === null ? 0 : (int)$v;
}

function pmDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $value
    );

    return $date !== false &&
        $date->format('Y-m-d') === $value;
}

function pmMoney($value): string
{
    return '₱' . number_format((float)$value, 2);
}

function pmCents($value): int
{
    return (int)round((float)$value * 100);
}

function pmRedirect(
    int $periodId,
    string $type,
    string $message
): void {
    $_SESSION['payment_flash'] = [
        'type' => $type,
        'message' => $message
    ];

    header(
        'Location: payroll_payments.php' .
        ($periodId > 0
            ? '?period_id=' . $periodId
            : ''),
        true,
        303
    );
    exit;
}

function pmAudit(
    PDO $pdo,
    int $actorId,
    string $event,
    string $details
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs
         (actor_user_id, action, details)
         VALUES (?, ?, ?)'
    );

    $stmt->execute([
        $actorId,
        $event,
        $details
    ]);
}

function pmCsvText($value): string
{
    $s = (string)($value ?? '');

    return preg_match(
        '/^[\s\x00-\x1f]*[=+\-@]/u',
        $s
    ) ? "'" . $s : $s;
}

// =====================================
// SAVE PAYMENT / MARK PAID
// =====================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $periodId = pmId(
        $_POST['period_id'] ?? null
    );

    try {
        if (!valid_csrf()) {
            throw new RuntimeException(
                'Session expired. Refresh the page and try again.'
            );
        }

        if ($periodId === 0) {
            throw new RuntimeException(
                'Select a valid payroll period.'
            );
        }

        $action = (string)(
            $_POST['action'] ?? ''
        );

        $pdo->beginTransaction();

        // Lock the payroll period.

        $stmt = $pdo->prepare(
            'SELECT
                id,
                period_name,
                status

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
            $period['status'] !== 'Finalized'
        ) {
            throw new RuntimeException(
                'Only Finalized payroll can be processed. Paid payroll is locked.'
            );
        }

        // =================================
        // RECORD VERIFIED PAYMENT
        // =================================

        if ($action === 'verify') {

            if (!$canVerify) {
                throw new RuntimeException(
                    'Only Payroll Officer and Administrator may record verified payments.'
                );
            }

            $recordId = pmId(
                $_POST['payroll_record_id'] ?? null
            );

            $method = (string)(
                $_POST['payment_method'] ?? ''
            );

            $paidDate = trim((string)(
                $_POST['payment_date'] ?? ''
            ));

            $reference = trim((string)(
                $_POST['reference_number'] ?? ''
            ));

            $today = date('Y-m-d');

            if (!in_array($method, [
                'Cash',
                'Bank Transfer'
            ], true)) {
                throw new RuntimeException(
                    'Choose Cash or Bank Transfer.'
                );
            }

            if (
                !pmDate($paidDate) ||
                $paidDate > $today
            ) {
                throw new RuntimeException(
                    'Choose a valid payment date that is not in the future.'
                );
            }

            if (strlen($reference) > 120) {
                throw new RuntimeException(
                    'Reference number must be 120 characters or fewer.'
                );
            }

            if (
                $method === 'Bank Transfer' &&
                $reference === ''
            ) {
                throw new RuntimeException(
                    'Bank transfers require a transaction reference number.'
                );
            }

            // Check employee payroll record.

            $stmt = $pdo->prepare(
                'SELECT
                    id,
                    net_pay

                 FROM payroll_records

                 WHERE id = ?
                   AND payroll_period_id = ?

                 FOR UPDATE'
            );

            $stmt->execute([
                $recordId,
                $periodId
            ]);

            $record = $stmt->fetch(
                PDO::FETCH_ASSOC
            );

            if (!$record) {
                throw new RuntimeException(
                    'Employee payroll record was not found in this cutoff.'
                );
            }

            if (pmCents($record['net_pay']) < 0) {
                throw new RuntimeException(
                    'Invalid net pay. Review the payroll record first.'
                );
            }

            // Store the net pay snapshot.
            // This helps detect changes before
            // marking the entire cutoff Paid.

            $stmt = $pdo->prepare(
                'INSERT INTO payroll_payment_verifications
                 (
                    payroll_record_id,
                    payment_date,
                    payment_method,
                    reference_number,
                    verified_net_pay,
                    verified_by
                 )
                 VALUES (?, ?, ?, ?, ?, ?)

                 ON DUPLICATE KEY UPDATE
                    payment_date = VALUES(payment_date),
                    payment_method = VALUES(payment_method),
                    reference_number = VALUES(reference_number),
                    verified_net_pay = VALUES(verified_net_pay),
                    verified_by = VALUES(verified_by),
                    verified_at = CURRENT_TIMESTAMP'
            );

            $stmt->execute([
                $recordId,
                $paidDate,
                $method,
                $reference !== '' ? $reference : null,
                $record['net_pay'],
                $actorId
            ]);

            pmAudit(
                $pdo,
                $actorId,
                'PAYMENT_VERIFIED',
                'Payment verification saved for payroll record #' .
                $recordId .
                ', period #' .
                $periodId
            );

            $message =
                'Payment verification saved. The payroll period is not marked Paid yet.';

        // =================================
        // ADMINISTRATOR MARK AS PAID
        // =================================

        } elseif ($action === 'mark_paid') {

            if (!$canMarkPaid) {
                throw new RuntimeException(
                    'Only the Administrator can mark a payroll period Paid.'
                );
            }

            if (
                !isset($_POST['confirm_paid']) ||
                $_POST['confirm_paid'] !== '1'
            ) {
                throw new RuntimeException(
                    'Confirm that every employee payment has actually been completed.'
                );
            }

            $stmt = $pdo->prepare(
                'SELECT
                    pr.id,
                    pr.net_pay,
                    pv.id AS verification_id,
                    pv.verified_net_pay

                 FROM payroll_records pr

                 LEFT JOIN payroll_payment_verifications pv
                    ON pv.payroll_record_id = pr.id

                 WHERE pr.payroll_period_id = ?

                 ORDER BY pr.id

                 FOR UPDATE'
            );

            $stmt->execute([$periodId]);

            $records = $stmt->fetchAll(
                PDO::FETCH_ASSOC
            );

            if (!$records) {
                throw new RuntimeException(
                    'No employee payroll records were found.'
                );
            }

            foreach ($records as $r) {

                if (!$r['verification_id']) {
                    throw new RuntimeException(
                        'All employee payments must be verified before marking Paid.'
                    );
                }

                if (
                    pmCents($r['net_pay']) !==
                    pmCents($r['verified_net_pay'])
                ) {
                    throw new RuntimeException(
                        'A net-pay amount changed after verification. Reverify the affected employee.'
                    );
                }
            }

            // Mark the entire period Paid.

            $stmt = $pdo->prepare(
                "UPDATE payroll_periods

                 SET status = 'Paid',
                     updated_at = NOW()

                 WHERE id = ?
                   AND status = 'Finalized'"
            );

            $stmt->execute([$periodId]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'Payroll period status could not be updated.'
                );
            }

            pmAudit(
                $pdo,
                $actorId,
                'PAYROLL_MARKED_PAID',
                'Marked payroll period #' .
                $periodId .
                ' Paid after ' .
                count($records) .
                ' verified employee payments'
            );

            $message =
                'Payroll period marked Paid. Payment history is now locked.';

        } else {

            throw new RuntimeException(
                'Unknown action.'
            );
        }

        $pdo->commit();

        pmRedirect(
            $periodId,
            'success',
            $message
        );

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if (!($e instanceof RuntimeException)) {
            error_log(
                'Payroll Payment: ' .
                $e->getMessage()
            );
        }

        pmRedirect(
            $periodId,
            'error',
            $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Unable to save. Check the Step 14 database setup.'
        );
    }
}

// =====================================
// LOAD PAYMENT DATA
// =====================================

$flash = $_SESSION['payment_flash'] ?? null;
unset($_SESSION['payment_flash']);

$periods = [];
$selected = null;
$rows = [];
$error = '';

$requestedId = pmId(
    $_GET['period_id'] ?? null
);

try {

    $stmt = $pdo->query(
        "SELECT
            pp.id,
            pp.period_name,
            pp.start_date,
            pp.end_date,
            pp.status,

            COUNT(pr.id) AS employee_count,
            COUNT(pv.id) AS verified_count

         FROM payroll_periods pp

         LEFT JOIN payroll_records pr
            ON pr.payroll_period_id = pp.id

         LEFT JOIN payroll_payment_verifications pv
            ON pv.payroll_record_id = pr.id

         WHERE pp.status IN ('Finalized', 'Paid')

         GROUP BY
            pp.id,
            pp.period_name,
            pp.start_date,
            pp.end_date,
            pp.status

         ORDER BY
            CASE
                WHEN pp.status = 'Finalized'
                THEN 0
                ELSE 1
            END,
            pp.end_date DESC,
            pp.id DESC

         LIMIT 150"
    );

    $periods = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

    if (!$requestedId && $periods) {
        $requestedId = (int)$periods[0]['id'];
    }

    foreach ($periods as $p) {
        if ((int)$p['id'] === $requestedId) {
            $selected = $p;
            break;
        }
    }

    if ($selected) {

        $stmt = $pdo->prepare(
            'SELECT
                pr.id AS payroll_record_id,
                pr.net_pay,

                e.employee_code,
                e.full_name AS employee_name,

                pv.id AS verification_id,
                pv.payment_date,
                pv.payment_method,
                pv.reference_number,
                pv.verified_net_pay,
                pv.verified_at,

                u.full_name AS verifier_name

             FROM payroll_records pr

             JOIN employees e
                ON e.id = pr.employee_id

             LEFT JOIN payroll_payment_verifications pv
                ON pv.payroll_record_id = pr.id

             LEFT JOIN users u
                ON u.id = pv.verified_by

             WHERE pr.payroll_period_id = ?

             ORDER BY e.full_name, e.id'
        );

        $stmt->execute([
            (int)$selected['id']
        ]);

        $rows = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );
    }

    // =================================
    // CSV EXPORT
    // =================================

    if (
        ($_GET['export'] ?? '') === 'csv' &&
        $selected
    ) {

        header(
            'Content-Type: text/csv; charset=UTF-8'
        );

        header(
            'Content-Disposition: attachment; filename="payroll_payment_history_' .
            (int)$selected['id'] .
            '.csv"'
        );

        header(
            'X-Content-Type-Options: nosniff'
        );

        echo "\xEF\xBB\xBF";

        $out = fopen('php://output', 'w');

        fputcsv($out, [
            'Cutoff',
            'Cutoff Status',
            'Employee Code',
            'Employee',
            'Net Pay',
            'Verification Status',
            'Payment Method',
            'Payment Date',
            'Reference',
            'Verified By',
            'Verified At'
        ]);

        foreach ($rows as $r) {

            $verificationStatus =
                $r['verification_id']
                ? (
                    $selected['status'] === 'Paid'
                    ? 'Paid'
                    : 'Verified'
                )
                : 'Pending';

            fputcsv($out, [
                pmCsvText($selected['period_name']),
                $selected['status'],
                pmCsvText($r['employee_code']),
                pmCsvText($r['employee_name']),

                number_format(
                    (float)$r['net_pay'],
                    2,
                    '.',
                    ''
                ),

                $verificationStatus,

                $r['payment_method'] ?? '',
                $r['payment_date'] ?? '',

                pmCsvText($r['reference_number']),
                pmCsvText($r['verifier_name']),

                $r['verified_at'] ?? ''
            ]);
        }

        fclose($out);
        exit;
    }

} catch (Throwable $e) {

    error_log(
        'Payroll Payment load: ' .
        $e->getMessage()
    );

    $error =
        'Unable to load payment records. Run the Step 14 SQL migration first.';
}

// =====================================
// SUMMARY
// =====================================

$totalNet = 0.0;
$verifiedCount = 0;
$changedCount = 0;

foreach ($rows as $r) {

    $totalNet += (float)$r['net_pay'];

    if ($r['verification_id']) {

        $verifiedCount++;

        if (
            pmCents($r['net_pay']) !==
            pmCents($r['verified_net_pay'])
        ) {
            $changedCount++;
        }
    }
}

$pendingCount = count($rows) - $verifiedCount;

$ready =
    $selected &&
    $selected['status'] === 'Finalized' &&
    count($rows) > 0 &&
    $pendingCount === 0 &&
    $changedCount === 0;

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
    Payroll Payments | McDonald's San Pedro Bayan
</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.pm {
    color: #283b2e;
}

.pm * {
    box-sizing: border-box;
}

.pm-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin: 24px 0 18px;
}

.pm h1 {
    font-size: 27px;
    margin: 0 0 5px;
}

.pm h2 {
    font-size: 17px;
    margin: 0 0 12px;
}

.pm-muted {
    color: #718075;
    font-size: 13px;
    line-height: 1.55;
}

.pm-card {
    border: 1px solid #e0e9e2;
    border-radius: 13px;
    background: #fff;
    padding: 19px;
    margin-bottom: 15px;
}

.pm-grid {
    display: grid;
    grid-template-columns:
        repeat(3, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 15px;
}

.pm-stat strong {
    display: block;
    margin-top: 7px;
    font-size: 23px;
    color: #53745b;
    overflow-wrap: anywhere;
}

.pm-alert {
    padding: 12px 14px;
    border-radius: 9px;
    background: #fff4e5;
    color: #795e36;
    font-size: 13px;
    line-height: 1.55;
    margin-bottom: 15px;
}

.pm-alert.success {
    background: #e8f3e8;
    color: #346b42;
}

.pm-alert.error {
    background: #fce9e9;
    color: #913c3c;
}

.pm-btn {
    display: inline-flex;
    justify-content: center;
    align-items: center;
    gap: 7px;
    background: #62846a;
    border: 0;
    border-radius: 9px;
    color: white;
    padding: 10px 14px;
    min-height: 40px;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
}

.pm-btn.pm-cutoff-btn {
    background: #62846a;
}

.pm-btn.pm-cutoff-btn:hover {
    background: #53745b;
}

.pm-btn.alt {
    background: #ecf3ed;
    color: #43684b;
}

.pm-btn:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}

.pm-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.pm-form {
    display: flex;
    gap: 9px;
    align-items: end;
    flex-wrap: wrap;
}

.pm-select,
.pm-input {
    min-height: 41px;
    padding: 9px 10px;
    border: 1px solid #dbe5dd;
    border-radius: 8px;
    background: #fff;
    font: inherit;
    font-size: 13px;
}

.pm-scroll {
    overflow-x: auto;
}

.pm-table {
    width: 100%;
    min-width: 800px;
    border-collapse: collapse;
}

.pm-table th,
.pm-table td {
    padding: 12px 10px;
    text-align: left;
    vertical-align: middle;
    border-bottom: 1px solid #ecf0ec;
    font-size: 12px;
}

.pm-table th {
    background: #f7faf7;
    color: #607466;
}

.pm-table tr:last-child td {
    border-bottom: 0;
}

.pm-table small {
    display: block;
    margin-top: 4px;
    color: #738174;
}

.pm-pill {
    display: inline-block;
    font-size: 11px;
    font-weight: 700;
    border-radius: 30px;
    padding: 5px 9px;
    background: #fff0dc;
    color: #806337;
}

.pm-pill.ok {
    background: #e7f2e9;
    color: #396b47;
}

.pm-dialog {
    width: min(470px, 94vw);
    max-height: 90vh;
    overflow-y: auto;
    border: 1px solid #dce6dd;
    background: #fff;
    color: #283b2e;
    border-radius: 15px;
    padding: 23px;
}

.pm-dialog::backdrop {
    background: rgba(15, 29, 19, 0.56);
}

.pm-field {
    display: block;
    margin: 13px 0;
}

.pm-field > span {
    display: block;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 6px;
}

.pm-field input,
.pm-field select {
    width: 100%;
    min-height: 42px;
    padding: 10px;
    border: 1px solid #d9e4db;
    border-radius: 9px;
    background: white;
    font: inherit;
    font-size: 13px;
}

.pm-actions {
    display: flex;
    gap: 9px;
    justify-content: flex-end;
    flex-wrap: wrap;
    margin-top: 17px;
}

.pm-check {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    font-size: 13px;
    line-height: 1.6;
}

/* Normal checkbox size */

.pm-check input[type="checkbox"] {
    appearance: auto;
    -webkit-appearance: checkbox;
    width: 16px !important;
    height: 16px !important;
    min-width: 16px !important;
    min-height: 16px !important;
    max-width: 16px !important;
    max-height: 16px !important;
    margin: 3px 0 0 !important;
    padding: 0 !important;
    flex: 0 0 16px !important;
    accent-color: #68876e;
}

.pm-locked {
    font-size: 12px;
    color: #66816b;
}

.pm-label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 6px;
}

@media (max-width: 750px) {
    .pm-grid {
        grid-template-columns: 1fr;
    }

    .pm-card {
        padding: 15px;
    }

    .pm h1 {
        font-size: 23px;
    }

    .pm-form,
    .pm-select {
        width: 100%;
    }

    .pm-form .pm-btn {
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

    <main class="dashboard-main pm">

        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="pm-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>

        </header>

        <!-- PAGE HEADER -->

        <div class="pm-header">

            <div>
                <h1>Payroll Payment &amp; Release</h1>

                <p class="pm-muted">
                    Verify completed employee payments,
                    then close the finalized cutoff.
                </p>
            </div>

            <span class="pm-pill <?= $selected && $selected['status'] === 'Paid'
                ? 'ok'
                : '' ?>">

                <?= $selected
                    ? escape($selected['status'])
                    : 'No cutoff selected' ?>

            </span>

        </div>

        <div class="pm-alert">

            <strong>Important:</strong>

            This page records payments that have
            <strong>already happened outside the system</strong>.

            It does not send money or initiate a
            bank transfer.

            Record a verification only after
            checking actual payment proof.

            Administrator marks the entire cutoff
            <strong>Paid</strong> after all employee
            payments have been verified.

        </div>

        <?php if ($flash): ?>

            <div class="pm-alert <?= escape(
                $flash['type']
            ) ?>">
                <?= escape($flash['message']) ?>
            </div>

        <?php endif; ?>

        <?php if ($error): ?>

            <div class="pm-alert error">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <!-- PAYROLL PERIOD SELECTOR -->

        <section class="pm-card">

            <h2>Select Payroll Cutoff</h2>

            <form
                method="GET"
                class="pm-form"
            >

                <div style="flex:1;min-width:230px">

                    <label
                        class="pm-label"
                        for="period_id"
                    >
                        Finalized / Paid Payroll Periods
                    </label>

                    <select
                        class="pm-select"
                        id="period_id"
                        name="period_id"
                        style="width:100%"
                    >

                        <option value="">
                            Select a cutoff
                        </option>

                        <?php foreach ($periods as $p): ?>

                            <option
                                value="<?= (int)$p['id'] ?>"
                                <?= $selected &&
                                    (int)$selected['id'] ===
                                    (int)$p['id']
                                    ? 'selected'
                                    : '' ?>
                            >

                                <?= escape(
                                    $p['period_name']
                                ) ?>

                                (<?= escape($p['start_date']) ?>
                                –
                                <?= escape($p['end_date']) ?>)

                                · <?= escape($p['status']) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <button
                    class="pm-btn pm-cutoff-btn"
                    type="submit"
                >
                    View Cutoff
                </button>

            </form>

        </section>

        <?php if ($selected): ?>

            <!-- SUMMARY CARDS -->

            <div class="pm-grid">

                <div class="pm-card pm-stat">
                    <div class="pm-muted">
                        Employee Records
                    </div>

                    <strong>
                        <?= count($rows) ?>
                    </strong>
                </div>

                <div class="pm-card pm-stat">
                    <div class="pm-muted">
                        Payments Verified
                    </div>

                    <strong>
                        <?= $verifiedCount ?>
                        /
                        <?= count($rows) ?>
                    </strong>
                </div>

                <div class="pm-card pm-stat">
                    <div class="pm-muted">
                        Total Net Pay
                    </div>

                    <strong>
                        <?= pmMoney($totalNet) ?>
                    </strong>
                </div>

            </div>

            <!-- PAYMENT HISTORY -->

            <section class="pm-card">

                <div
                    class="pm-row"
                    style="margin-bottom:14px"
                >

                    <div>
                        <h2 style="margin-bottom:5px">
                            Employee Payment History
                        </h2>

                        <p class="pm-muted">
                            Verification is separate
                            from final Paid status.
                            Records are retained after closure.
                        </p>
                    </div>

                    <a
                        class="pm-btn alt"
                        href="payroll_payments.php?period_id=<?= (int)$selected['id'] ?>&amp;export=csv"
                    >
                        Export CSV
                    </a>

                </div>

                <div class="pm-scroll">

                    <table class="pm-table">

                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Net Pay</th>
                                <th>Method</th>
                                <th>Payment Date</th>
                                <th>Reference</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($rows as $r): ?>

                                <?php
                                $verified = !empty(
                                    $r['verification_id']
                                );

                                $mismatch = $verified &&
                                    pmCents(
                                        $r['verified_net_pay']
                                    ) !==
                                    pmCents($r['net_pay']);
                                ?>

                                <tr>

                                    <td>
                                        <strong>
                                            <?= escape(
                                                $r['employee_name']
                                            ) ?>
                                        </strong>

                                        <small>
                                            <?= escape(
                                                $r['employee_code']
                                            ) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= pmMoney(
                                                $r['net_pay']
                                            ) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?= $verified
                                            ? escape(
                                                $r['payment_method']
                                            )
                                            : '—' ?>
                                    </td>

                                    <td>
                                        <?= $verified
                                            ? escape(
                                                $r['payment_date']
                                            )
                                            : '—' ?>
                                    </td>

                                    <td>
                                        <?= $verified
                                            ? escape(
                                                $r['reference_number']
                                                ?: '—'
                                            )
                                            : '—' ?>
                                    </td>

                                    <td>

                                        <?php if ($mismatch): ?>

                                            <span class="pm-pill">
                                                Needs Reverification
                                            </span>

                                        <?php elseif ($verified): ?>

                                            <span class="pm-pill ok">
                                                <?= $selected['status'] === 'Paid'
                                                    ? 'Paid'
                                                    : 'Verified' ?>
                                            </span>

                                        <?php else: ?>

                                            <span class="pm-pill">
                                                Pending
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                    <td>

                                        <?php if (
                                            $canVerify &&
                                            $selected['status'] === 'Finalized'
                                        ): ?>

                                            <button
                                                type="button"
                                                class="pm-btn alt"
                                                data-verify
                                                data-record="<?= (int)$r['payroll_record_id'] ?>"
                                                data-name="<?= escape($r['employee_name']) ?>"
                                                data-net="<?= pmMoney($r['net_pay']) ?>"
                                                data-method="<?= escape($r['payment_method'] ?? 'Cash') ?>"
                                                data-date="<?= escape($r['payment_date'] ?? '') ?>"
                                                data-reference="<?= escape($r['reference_number'] ?? '') ?>"
                                            >
                                                <?= $verified
                                                    ? 'Edit Verification'
                                                    : 'Record Payment' ?>
                                            </button>

                                        <?php else: ?>

                                            <span class="pm-locked">
                                                <?= $selected['status'] === 'Paid'
                                                    ? 'Locked'
                                                    : 'View only' ?>
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            <?php if (!$rows): ?>

                                <tr>
                                    <td
                                        colspan="7"
                                        class="pm-muted"
                                    >
                                        No payroll records
                                        found for this cutoff.
                                    </td>
                                </tr>

                            <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

            <!-- ADMIN PAYMENT APPROVAL -->

            <section class="pm-card pm-row">

                <div>

                    <h2>
                        Administrator Payment Confirmation
                    </h2>

                    <p class="pm-muted">

                        <?php if (
                            $selected['status'] === 'Paid'
                        ): ?>

                            This payroll period is already
                            marked Paid.

                            Employee payment records
                            are locked.

                        <?php elseif ($pendingCount > 0): ?>

                            Verify the remaining
                            <?= $pendingCount ?>
                            employee payment(s) first.

                        <?php elseif ($changedCount > 0): ?>

                            There are
                            <?= $changedCount ?>
                            amount mismatches.

                            Reverify affected records.

                        <?php else: ?>

                            All
                            <?= count($rows) ?>
                            employee payment records
                            are verified.

                            Ready for Administrator confirmation.

                        <?php endif; ?>

                    </p>

                </div>

                <?php if (
                    $canMarkPaid &&
                    $selected['status'] === 'Finalized'
                ): ?>

                    <button
                        id="openPaid"
                        class="pm-btn"
                        type="button"
                        <?= $ready ? '' : 'disabled' ?>
                    >
                        Mark Payroll as Paid
                    </button>

                <?php endif; ?>

            </section>

        <?php else: ?>

            <div class="pm-card">
                <p class="pm-muted">
                    No Finalized or Paid cutoffs found.
                    Finalize a payroll period first
                    in Payroll Approval.
                </p>
            </div>

        <?php endif; ?>

    </main>

</div>

<!-- =====================================
     PAYMENT VERIFICATION MODAL
===================================== -->

<?php if ($canVerify): ?>

<dialog
    id="verifyDialog"
    class="pm-dialog"
>

    <h2>Record Verified Payment</h2>

    <p
        id="verifySummary"
        class="pm-muted"
    ></p>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="verify"
        >

        <input
            type="hidden"
            name="period_id"
            value="<?= (int)($selected['id'] ?? 0) ?>"
        >

        <input
            type="hidden"
            name="payroll_record_id"
            id="verifyRecord"
        >

        <label class="pm-field">

            <span>Payment Method</span>

            <select
                name="payment_method"
                id="verifyMethod"
                required
            >
                <option value="Cash">
                    Cash
                </option>

                <option value="Bank Transfer">
                    Bank Transfer
                </option>
            </select>

        </label>

        <label class="pm-field">

            <span>Actual Payment Date</span>

            <input
                type="date"
                name="payment_date"
                id="verifyDate"
                max="<?= date('Y-m-d') ?>"
                required
            >

        </label>

        <label class="pm-field">

            <span>Transaction / Receipt Reference</span>

            <input
                type="text"
                name="reference_number"
                id="verifyReference"
                maxlength="120"
                placeholder="Required for bank transfer, optional for cash"
            >

        </label>

        <p class="pm-muted">
            Record this only after confirming
            that the employee was actually paid
            and the amount matches the payroll record.
        </p>

        <div class="pm-actions">

            <button
                class="pm-btn alt"
                type="button"
                data-close="verifyDialog"
            >
                Cancel
            </button>

            <button
                class="pm-btn"
                type="submit"
            >
                Save Verification
            </button>

        </div>

    </form>

</dialog>

<?php endif; ?>

<!-- =====================================
     ADMIN MARK PAID MODAL
===================================== -->

<?php if ($canMarkPaid): ?>

<dialog
    id="paidDialog"
    class="pm-dialog"
>

    <h2>Mark Entire Cutoff Paid?</h2>

    <p class="pm-muted">

        This changes the payroll period
        to Paid and locks payment verification
        records.

        It will not transfer funds.

        Confirm only after all employee payments
        have actually been completed.

    </p>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="mark_paid"
        >

        <input
            type="hidden"
            name="period_id"
            value="<?= (int)($selected['id'] ?? 0) ?>"
        >

        <label class="pm-check">

            <input
                type="checkbox"
                name="confirm_paid"
                value="1"
                required
            >

            <span>
                I confirm all employee payments
                are completed and supporting
                proof has been checked.
            </span>

        </label>

        <div class="pm-actions">

            <button
                class="pm-btn alt"
                type="button"
                data-close="paidDialog"
            >
                Cancel
            </button>

            <button
                class="pm-btn"
                type="submit"
            >
                Confirm Mark as Paid
            </button>

        </div>

    </form>

</dialog>

<?php endif; ?>

<!-- LOGOUT MODAL -->

<dialog
    id="logoutDialog"
    class="pm-dialog"
>

    <h2>Confirm Logout</h2>

    <p class="pm-muted">
        Are you sure you want to log out?
    </p>

    <div class="pm-actions">

        <button
            class="pm-btn alt"
            type="button"
            data-close="logoutDialog"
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
                class="pm-btn"
                type="submit"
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

document.getElementById(
    'openLogout'
)?.addEventListener('click', () => {
    document.getElementById(
        'logoutDialog'
    ).showModal();
});

// CLOSE CUSTOM DIALOGS

document.querySelectorAll(
    '[data-close]'
).forEach(button => {

    button.addEventListener('click', () => {

        document.getElementById(
            button.dataset.close
        ).close();

    });

});

// PAYMENT VERIFICATION

document.querySelectorAll(
    '[data-verify]'
).forEach(button => {

    button.addEventListener('click', () => {

        document.getElementById(
            'verifyRecord'
        ).value = button.dataset.record;

        document.getElementById(
            'verifySummary'
        ).textContent =
            button.dataset.name +
            ' · Net Pay ' +
            button.dataset.net;

        document.getElementById(
            'verifyMethod'
        ).value =
            button.dataset.method || 'Cash';

        document.getElementById(
            'verifyDate'
        ).value =
            button.dataset.date || '';

        document.getElementById(
            'verifyReference'
        ).value =
            button.dataset.reference || '';

        document.getElementById(
            'verifyReference'
        ).required =
            document.getElementById(
                'verifyMethod'
            ).value === 'Bank Transfer';

        document.getElementById(
            'verifyDialog'
        ).showModal();

    });

});

document.getElementById(
    'verifyMethod'
)?.addEventListener('change', event => {

    document.getElementById(
        'verifyReference'
    ).required =
        event.target.value === 'Bank Transfer';

});

// ADMIN MARK AS PAID

document.getElementById(
    'openPaid'
)?.addEventListener('click', () => {

    document.getElementById(
        'paidDialog'
    ).showModal();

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
