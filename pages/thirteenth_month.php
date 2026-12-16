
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
    exit('403 Forbidden');
}

// =====================================
// HELPER FUNCTIONS
// =====================================

function tmMoney($amount): string
{
    return '₱' . number_format((float) $amount, 2);
}

function tmYear($value): int
{
    $v = filter_var($value, FILTER_VALIDATE_INT);
    $now = (int) date('Y');

    return (
        $v !== false &&
        $v >= 2020 &&
        $v <= $now + 1
    ) ? (int) $v : $now;
}

function tmAmount(int $cents): string
{
    return number_format($cents / 100, 2, '.', '');
}

function tmRedirect(
    int $year,
    string $type,
    string $message
): void {
    $_SESSION['tm_flash'] = [
        'type' => $type,
        'message' => $message
    ];

    header(
        'Location: thirteenth_month.php?year=' . $year,
        true,
        303
    );
    exit;
}

$year = tmYear(
    $_POST['year'] ?? $_GET['year'] ?? date('Y')
);

$start = $year . '-01-01';
$end = $year . '-12-31';

// =====================================
// GET PAYROLL SALARY RECORDS
// =====================================

function tmSources(
    PDO $pdo,
    string $start,
    string $end
): array {
    $stmt = $pdo->prepare(
        "SELECT
            e.id AS employee_id,
            e.employee_code,
            e.full_name,

            COUNT(DISTINCT pp.id)
                AS period_count,

            COALESCE(
                SUM(
                    CASE
                        WHEN pp.status IN ('Finalized','Paid')
                        THEN pr.basic_pay + pr.paid_leave_pay
                        ELSE 0
                    END
                ), 0
            ) AS confirmed_basic,

            COALESCE(
                SUM(
                    CASE
                        WHEN pp.status = 'Draft'
                        THEN pr.basic_pay + pr.paid_leave_pay
                        ELSE 0
                    END
                ), 0
            ) AS pending_basic

         FROM payroll_records pr

         JOIN payroll_periods pp
            ON pp.id = pr.payroll_period_id

         JOIN employees e
            ON e.id = pr.employee_id

         WHERE pp.start_date >= ?
           AND pp.end_date <= ?
           AND pp.end_date < CURDATE()
           AND pp.status IN (
                'Draft',
                'Finalized',
                'Paid'
           )

         GROUP BY
            e.id,
            e.employee_code,
            e.full_name

         ORDER BY e.full_name, e.id"
    );

    $stmt->execute([$start, $end]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// =====================================
// CHECK CROSS-YEAR PAYROLL PERIODS
// =====================================

function tmCrossYearCount(
    PDO $pdo,
    string $start,
    string $end
): int {
    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM payroll_periods

         WHERE start_date <= ?
           AND end_date >= ?

           AND (
                start_date < ?
                OR end_date > ?
           )'
    );

    $stmt->execute([
        $end,
        $start,
        $start,
        $end
    ]);

    return (int) $stmt->fetchColumn();
}

// =====================================
// GENERATE 13TH MONTH PAY DRAFT
// =====================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    try {
        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh and try again.'
            );
        }

        if (
            ($_POST['action'] ?? '') !== 'generate'
        ) {
            throw new RuntimeException(
                'Unknown action.'
            );
        }

        $pdo->beginTransaction();

        if (
            tmCrossYearCount(
                $pdo,
                $start,
                $end
            ) > 0
        ) {
            throw new RuntimeException(
                'A payroll cutoff crosses calendar years. Allocate its earnings to the correct year before generating.'
            );
        }

        $source = tmSources(
            $pdo,
            $start,
            $end
        );

        if (!$source) {
            throw new RuntimeException(
                'No completed payroll periods with salary records found for ' .
                $year . '.'
            );
        }

        $stmt = $pdo->prepare(
            'DELETE FROM thirteenth_month_drafts
             WHERE calendar_year = ?'
        );

        $stmt->execute([$year]);

        $insert = $pdo->prepare(
            'INSERT INTO thirteenth_month_drafts
             (
                calendar_year,
                employee_id,
                confirmed_basic,
                pending_basic,
                estimated_pay,
                source_periods,
                generated_by
             )
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($source as $r) {

            $confirmed = (int) round(
                (float) $r['confirmed_basic'] * 100
            );

            $pending = (int) round(
                (float) $r['pending_basic'] * 100
            );

            $estimate = intdiv(
                $confirmed + $pending + 6,
                12
            );

            $insert->execute([
                $year,
                (int) $r['employee_id'],
                tmAmount($confirmed),
                tmAmount($pending),
                tmAmount($estimate),
                (int) $r['period_count'],
                (int) $user['id']
            ]);
        }

        $audit = $pdo->prepare(
            'INSERT INTO audit_logs
             (
                actor_user_id,
                action,
                details
             )
             VALUES (?, ?, ?)'
        );

        $audit->execute([
            (int) $user['id'],
            'THIRTEENTH_MONTH_DRAFT_GENERATE',
            'Generated ' . $year .
            ' 13th month estimates for ' .
            count($source) .
            ' employees'
        ]);

        $pdo->commit();

        tmRedirect(
            $year,
            'success',
            '13th month draft saved. This is an estimate, not a payment.'
        );

    } catch (RuntimeException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        tmRedirect(
            $year,
            'error',
            $e->getMessage()
        );

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            '13th month: ' . $e->getMessage()
        );

        tmRedirect(
            $year,
            'error',
            'Unable to generate. Check the database migration and payroll records.'
        );
    }
}

// =====================================
// LOAD PAGE DATA
// =====================================

$flash = $_SESSION['tm_flash'] ?? null;
unset($_SESSION['tm_flash']);

$rows = [];
$crossYear = 0;
$sourceCount = 0;
$error = '';

try {

    $crossYear = tmCrossYearCount(
        $pdo,
        $start,
        $end
    );

    $sourceCount = count(
        tmSources($pdo, $start, $end)
    );

    $stmt = $pdo->prepare(
        'SELECT
            tm.*,
            e.employee_code,
            e.full_name,
            e.hire_date,
            e.employment_status,
            u.full_name AS generated_by_name

         FROM thirteenth_month_drafts tm

         JOIN employees e
            ON e.id = tm.employee_id

         JOIN users u
            ON u.id = tm.generated_by

         WHERE tm.calendar_year = ?

         ORDER BY
            e.full_name,
            tm.id'
    );

    $stmt->execute([$year]);

    $rows = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

} catch (Throwable $e) {

    error_log(
        '13th month load: ' .
        $e->getMessage()
    );

    $error =
        'Unable to load the module. Run Step 11.7 SQL first.';
}

// =====================================
// SUMMARY TOTALS
// =====================================

$confirmedTotal = 0.0;
$pendingTotal = 0.0;
$estimatedTotal = 0.0;

foreach ($rows as $r) {
    $confirmedTotal +=
        (float) $r['confirmed_basic'];

    $pendingTotal +=
        (float) $r['pending_basic'];

    $estimatedTotal +=
        (float) $r['estimated_pay'];
}

// =====================================
// CSV EXPORT
// =====================================

if (
    ($_GET['export'] ?? '') === 'csv' &&
    !$error
) {

    header(
        'Content-Type: text/csv; charset=UTF-8'
    );

    header(
        'Content-Disposition: attachment; filename=13th_month_draft_' .
        $year . '.csv'
    );

    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');

    fputcsv($out, [
        'Year',
        'Employee Code',
        'Employee',
        'Hire Date',
        'Source Periods',
        'Confirmed Basic',
        'Draft Basic',
        'Estimated 13th Pay',
        'Status'
    ]);

    foreach ($rows as $r) {

        $name = (string) $r['full_name'];
        $code = (string) $r['employee_code'];

        if (preg_match('/^[\s]*[=+\-@]/', $name)) {
            $name = "'" . $name;
        }

        if (preg_match('/^[\s]*[=+\-@]/', $code)) {
            $code = "'" . $code;
        }

        fputcsv($out, [
            $year,
            $code,
            $name,
            $r['hire_date'],
            $r['source_periods'],
            $r['confirmed_basic'],
            $r['pending_basic'],
            $r['estimated_pay'],
            'Draft - Not Paid'
        ]);
    }

    fclose($out);
    exit;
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

<title>
    13th Month Pay | McDonald's San Pedro Bayan
</title>

<link rel="stylesheet" href="../css/style.css">

<style>
/* ==========================================
   McDONALD'S 13TH MONTH PAY THEME
   RED • YELLOW • CHARCOAL • WHITE
========================================== */

.tm-page {
    color: #252525;
}

/* HEADER */

.tm-head {
    margin: 25px 0 18px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.tm-head h1 {
    font-size: 28px;
    margin: 0 0 6px;
    color: #252525;
    font-weight: 800;
}

.tm-muted {
    color: #737373;
    font-size: 13px;
    line-height: 1.6;
}

/* CONTENT BOXES */

.tm-box {
    padding: 20px;
    background: #fff;
    border: 1px solid #e7e7e7;
    border-radius: 13px;
    margin-bottom: 15px;
    box-shadow: 0 2px 8px rgba(0, 0, 0, .035);
}

.tm-box h2 {
    color: #252525;
}

/* SUMMARY CARDS */

.tm-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 13px;
}

.tm-stats .tm-box {
    border-top: 4px solid #FFC72C;
}

.tm-stats .tm-box:first-child {
    border-top-color: #DA291C;
}

.tm-stats strong {
    font-size: 23px;
    color: #DA291C;
    display: block;
    margin-top: 6px;
    overflow-wrap: anywhere;
}

/* FORMS */

.tm-form {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    align-items: center;
}

.tm-select {
    padding: 11px 12px;
    border: 1px solid #d5d5d5;
    border-radius: 9px;
    background: #fff;
    color: #252525;
    font: inherit;
    min-height: 42px;
}

.tm-select:focus {
    outline: none;
    border-color: #DA291C;
    box-shadow: 0 0 0 3px rgba(218, 41, 28, .12);
}

/* BUTTONS */

.tm-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: 0;
    border-radius: 9px;
    padding: 11px 16px;
    min-height: 42px;
    background: #DA291C;
    color: #fff;
    font: inherit;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
    transition: background .2s ease, transform .2s ease;
}

.tm-btn:hover {
    background: #B51F16;
    color: #fff;
}

.tm-btn:active {
    transform: scale(.98);
}

.tm-btn.secondary {
    background: #252525;
    color: #fff;
}

.tm-btn.secondary:hover {
    background: #444;
}

.tm-btn:disabled {
    opacity: .5;
    cursor: not-allowed;
    transform: none;
}

/* ALERTS */

.tm-alert {
    padding: 13px 15px;
    border-radius: 10px;
    background: #fff5d9;
    border: 1px solid #f1d27c;
    color: #594719;
    font-size: 13px;
    line-height: 1.7;
    margin-bottom: 15px;
}

.tm-alert strong {
    color: #252525;
}

.tm-alert.error {
    background: #fcebea;
    border: 1px solid #e9b8b5;
    color: #9b2820;
}

.tm-alert.success {
    background: #fff5d9;
    border: 1px solid #f1d27c;
    color: #594719;
}

/* TABLE */

.tm-scroll {
    overflow: auto;
    width: 100%;
}

.tm-table {
    border-collapse: collapse;
    width: 100%;
    min-width: 860px;
}

.tm-table th,
.tm-table td {
    padding: 13px 11px;
    border-bottom: 1px solid #ededed;
    text-align: left;
    font-size: 13px;
    color: #333;
    vertical-align: middle;
}

.tm-table th {
    font-size: 12px;
    color: #252525;
    background: #fff3cf;
    font-weight: 800;
    white-space: nowrap;
}

.tm-table tbody tr {
    transition: background .15s ease;
}

.tm-table tbody tr:hover {
    background: #fffaf0;
}

.tm-table td strong {
    color: #252525;
}

.tm-table small {
    display: block;
    color: #777;
    margin-top: 4px;
    font-size: 11px;
}

.tm-table th:last-child,
.tm-table td:last-child {
    text-align: right;
}

/* STATUS TAG */

.tm-tag {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 20px;
    background: #fff0c2;
    color: #694f0c;
    border: 1px solid #f0d47e;
    font-size: 11px;
    font-weight: 800;
}

/* GENERATE DIALOG */

.tm-dialog {
    border: 1px solid #e5e5e5;
    border-top: 5px solid #DA291C;
    border-radius: 15px;
    padding: 25px;
    width: min(440px, 94vw);
    color: #252525;
    background: #fff;
    box-shadow: 0 15px 45px rgba(0, 0, 0, .2);
}

.tm-dialog::backdrop {
    background: rgba(20, 20, 20, .65);
}

.tm-dialog h2 {
    color: #252525;
}

.tm-dialog-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 20px;
    flex-wrap: wrap;
}

/* LOGOUT DIALOG */

#logoutDialog.confirm-dialog {
    border: 1px solid #e5e5e5;
    border-top: 5px solid #DA291C;
    border-radius: 15px;
    background: #fff;
    color: #252525;
    padding: 25px;
    width: min(420px, 92vw);
    box-shadow: 0 15px 45px rgba(0, 0, 0, .2);
}

#logoutDialog::backdrop {
    background: rgba(20, 20, 20, .65);
}

#logoutDialog h3 {
    color: #252525;
    margin-top: 0;
}

#logoutDialog p {
    color: #737373;
}

#logoutDialog .dialog-actions {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 10px;
    margin-top: 20px;
}

#logoutDialog .dialog-actions form {
    margin: 0;
}

#logoutDialog .dialog-btn {
    border: 0;
    border-radius: 8px;
    padding: 10px 16px;
    background: #252525;
    color: #fff;
    font: inherit;
    font-weight: 700;
    cursor: pointer;
}

#logoutDialog .dialog-btn.confirm {
    background: var(--confirm);
    color: #fff;
}

#logoutDialog .dialog-btn.confirm:hover {
    background: var(--confirm-dark);
}

#logoutDialog .dialog-btn:not(.confirm):hover {
    background: #444;
}

/* MOBILE */

@media (max-width: 700px) {
    .tm-stats {
        grid-template-columns: 1fr;
    }

    .tm-box {
        padding: 16px;
    }

    .tm-head h1 {
        font-size: 24px;
    }

    .tm-dialog-actions {
        flex-direction: column-reverse;
    }

    .tm-dialog-actions .tm-btn {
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

    <main class="dashboard-main tm-page">

        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="tm-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>

        </header>

        <div class="tm-head">

            <div>
                <h1>13th Month Pay Management</h1>

                <p class="tm-muted">
                    Annual basic salary computation
                    and draft estimates.
                </p>
            </div>

            <span class="tm-tag">
                Draft estimates only
            </span>

        </div>

        <div class="tm-alert">

            <strong>Philippine 13th Month Pay:</strong>

            Minimum amount is total basic salary earned
            in the calendar year divided by 12.

            This calculation uses recorded regular basic
            pay and paid-leave pay.

            Ordinary allowances, overtime and premium
            pay are excluded.

            Confirm employee coverage, agreements,
            and missing earnings before actual payment.

            The 2026 payment deadline is December 24.

        </div>

        <?php if ($flash): ?>

            <div class="tm-alert <?= escape(
                $flash['type']
            ) ?>">

                <?= escape(
                    $flash['message']
                ) ?>

            </div>

        <?php endif; ?>

        <?php if ($error): ?>

            <div class="tm-alert error">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <?php if ($crossYear): ?>

            <div class="tm-alert error">

                <?= (int) $crossYear ?>

                payroll cutoff(s) overlap two calendar
                years. Review allocation before generating.

            </div>

        <?php endif; ?>

        <!-- YEAR SELECTION -->
        <section class="tm-box">

            <div
                class="tm-form"
                style="justify-content:space-between"
            >

                <div>
                    <h2 style="margin:0 0 5px;font-size:17px">
                        Calendar Year
                    </h2>

                    <span class="tm-muted">
                        Select the payroll year to calculate.
                    </span>
                </div>

                <form
                    method="GET"
                    class="tm-form"
                >

                    <select
                        class="tm-select"
                        name="year"
                        aria-label="Calendar year"
                    >

                        <?php
                        for (
                            $y = (int) date('Y');
                            $y >= max(
                                2020,
                                (int) date('Y') - 5
                            );
                            $y--
                        ):
                        ?>

                            <option
                                value="<?= $y ?>"
                                <?= $year === $y
                                    ? 'selected'
                                    : '' ?>
                            >
                                <?= $y ?>
                            </option>

                        <?php endfor; ?>

                    </select>

                    <button
                        class="tm-btn"
                        type="submit"
                    >
                        View Year
                    </button>

                </form>

            </div>

        </section>

        <!-- SUMMARY -->
        <div class="tm-stats">

            <div class="tm-box">

                <div class="tm-muted">
                    Employees in Saved Draft
                </div>

                <strong>
                    <?= count($rows) ?>
                </strong>

            </div>

            <div class="tm-box">

                <div class="tm-muted">
                    Confirmed Basic Salary
                </div>

                <strong>
                    <?= tmMoney(
                        $confirmedTotal
                    ) ?>
                </strong>

            </div>

            <div class="tm-box">

                <div class="tm-muted">
                    Estimated 13th Month Total
                </div>

                <strong>
                    <?= tmMoney(
                        $estimatedTotal
                    ) ?>
                </strong>

            </div>

        </div>

        <!-- EMPLOYEE TABLE -->
        <section class="tm-box">

            <div
                class="tm-form"
                style="justify-content:space-between;margin-bottom:14px"
            >

                <div>
                    <h2 style="font-size:17px;margin:0 0 5px">
                        Employee Computation
                    </h2>

                    <div class="tm-muted">
                        Recorded salary basis,
                        not an official payout record.
                    </div>
                </div>

                <div class="tm-form">

                    <?php if ($rows): ?>

                        <a
                            class="tm-btn secondary"
                            href="thirteenth_month.php?year=<?= $year ?>&amp;export=csv"
                        >
                            Export CSV
                        </a>

                    <?php endif; ?>

                    <button
                        class="tm-btn"
                        type="button"
                        id="openGenerate"
                        <?= $sourceCount === 0 || $crossYear
                            ? 'disabled'
                            : '' ?>
                    >
                        Generate / Refresh Draft
                    </button>

                </div>

            </div>

            <?php if (!$rows): ?>

                <p class="tm-muted">

                    No saved 13th month draft for
                    <?= $year ?>.

                    Make sure completed payroll cutoffs
                    have employee salary records,
                    then generate the draft.

                </p>

            <?php else: ?>

                <div class="tm-scroll">

                    <table class="tm-table">

                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Hire Date</th>
                                <th>Source Cutoffs</th>
                                <th>Confirmed Basic</th>
                                <th>Draft Basic</th>
                                <th>Estimated 13th Pay</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($rows as $r): ?>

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

                                        ·

                                        <?= escape(
                                            $r['employment_status'] ?? '—'
                                        ) ?>
                                    </small>

                                </td>

                                <td>
                                    <?= escape(
                                        $r['hire_date']
                                    ) ?>
                                </td>

                                <td>
                                    <?= (int) $r['source_periods'] ?>
                                </td>

                                <td>
                                    <?= tmMoney(
                                        $r['confirmed_basic']
                                    ) ?>
                                </td>

                                <td>
                                    <?= tmMoney(
                                        $r['pending_basic']
                                    ) ?>
                                </td>

                                <td>

                                    <strong>
                                        <?= tmMoney(
                                            $r['estimated_pay']
                                        ) ?>
                                    </strong>

                                    <small>
                                        Provisional
                                    </small>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

                <p
                    class="tm-muted"
                    style="margin-top:12px"
                >

                    Saved figures are a snapshot.
                    Use Refresh Draft when source
                    payroll changes.

                    Confirmed = Finalized/Paid periods.
                    Draft = unfinished approval.

                    Periods ending today or later
                    are excluded.

                </p>

                <p class="tm-muted">

                    <strong>
                        Pending basic salary in saved draft:
                    </strong>

                    <?= tmMoney($pendingTotal) ?>.

                    Other missing earnings or company-specific
                    basic salary items are not added automatically.

                </p>

            <?php endif; ?>

        </section>

    </main>

</div>

<!-- GENERATE DRAFT CONFIRMATION -->
<dialog
    class="tm-dialog"
    id="generateDialog"
>

    <h2 style="margin:0 0 8px">
        Generate 13th Month Draft?
    </h2>

    <p class="tm-muted">

        This replaces the saved <?= $year ?>
        estimate using currently recorded payroll.

        It does not approve, finalize,
        release or pay employee benefits.

    </p>

    <form
        method="POST"
        action="thirteenth_month.php"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="generate"
        >

        <input
            type="hidden"
            name="year"
            value="<?= $year ?>"
        >

        <div class="tm-dialog-actions">

            <button
                class="tm-btn secondary"
                type="button"
                id="cancelGenerate"
            >
                Cancel
            </button>

            <button
                class="tm-btn"
                type="submit"
            >
                Generate Draft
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
            class="dialog-btn"
            type="button"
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
                class="dialog-btn confirm"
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

document.getElementById(
    'cancelLogout'
)?.addEventListener('click', () => {

    document.getElementById(
        'logoutDialog'
    ).close();

});

// 13TH MONTH GENERATION
document.getElementById(
    'openGenerate'
)?.addEventListener('click', () => {

    document.getElementById(
        'generateDialog'
    ).showModal();

});

document.getElementById(
    'cancelGenerate'
)?.addEventListener('click', () => {

    document.getElementById(
        'generateDialog'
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
