
<?php
require_once __DIR__ . '/../includes/auth.php';

$user = require_login();
$role = (string)($user['role_name'] ?? '');

if (!in_array($role, [
    'administrator',
    'hr_officer',
    'payroll_officer'
], true)) {
    http_response_code(403);
    exit('403 Forbidden: Reports access denied.');
}

// ==========================================
// HELPER FUNCTIONS
// ==========================================

function reportDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $value
    );

    return $date !== false &&
        $date->format('Y-m-d') === $value;
}

function reportPeso($value): string
{
    return '₱' . number_format((float)$value, 2);
}

function reportCsvText($value): string
{
    $text = (string)($value ?? '');

    // Prevent spreadsheet formula injection.
    if (preg_match(
        '/^[\s\x00-\x1f]*[=+\-@]/u',
        $text
    )) {
        return "'" . $text;
    }

    return $text;
}

function reportCsvNumber($value): string
{
    return number_format(
        (float)$value,
        2,
        '.',
        ''
    );
}

function reportCsvStart(string $name): void
{
    header('Content-Type: text/csv; charset=UTF-8');

    header(
        'Content-Disposition: attachment; filename="' .
        $name . '"'
    );

    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');

    echo "\xEF\xBB\xBF";
}

// ==========================================
// GET FILTERS
// ==========================================

$statuses = [
    'All',
    'Draft',
    'Finalized',
    'Paid'
];

$status = (string)($_GET['status'] ?? 'All');

if (!in_array($status, $statuses, true)) {
    $status = 'All';
}

$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));

$periodId = filter_var(
    $_GET['period_id'] ?? 0,
    FILTER_VALIDATE_INT
);

$periodId = $periodId !== false && $periodId > 0
    ? (int)$periodId
    : 0;

$year = filter_var(
    $_GET['year'] ?? date('Y'),
    FILTER_VALIDATE_INT
);

$year = $year !== false &&
    $year >= 2020 &&
    $year <= (int)date('Y') + 1
        ? (int)$year
        : (int)date('Y');

$export = (string)($_GET['export'] ?? '');

$invalid =
    ($from !== '' && !reportDate($from)) ||
    ($to !== '' && !reportDate($to)) ||
    ($from !== '' && $to !== '' && $from > $to);

// ==========================================
// LOAD REPORT DATA
// ==========================================

$error = '';
$periods = [];
$detail = [];
$selected = null;
$thirteenth = [];
$thirteenthAvailable = false;

try {
    if ($invalid) {
        throw new RuntimeException(
            'Choose a valid From and To date.'
        );
    }

    $where = [];
    $params = [];

    // Status filter.

    if ($status !== 'All') {
        $where[] = 'pp.status = ?';
        $params[] = $status;
    }

    // Periods overlapping selected date range.

    if ($from !== '') {
        $where[] = 'pp.end_date >= ?';
        $params[] = $from;
    }

    if ($to !== '') {
        $where[] = 'pp.start_date <= ?';
        $params[] = $to;
    }

    // ======================================
    // PAYROLL PERIOD SUMMARY
    // ======================================

    $sql = '
        SELECT
            pp.id,
            pp.period_name,
            pp.start_date,
            pp.end_date,
            pp.status,

            COUNT(pr.id) AS employee_count,

            COALESCE(
                SUM(pr.basic_pay),
                0
            ) AS basic_total,

            COALESCE(
                SUM(pr.paid_leave_pay),
                0
            ) AS leave_total,

            COALESCE(
                SUM(pr.overtime_pay),
                0
            ) AS ot_total,

            COALESCE(
                SUM(pr.total_allowances),
                0
            ) AS allowance_total,

            COALESCE(
                SUM(pr.total_deductions),
                0
            ) AS deduction_total,

            COALESCE(
                SUM(pr.gross_pay),
                0
            ) AS gross_total,

            COALESCE(
                SUM(pr.net_pay),
                0
            ) AS net_total

        FROM payroll_periods pp

        LEFT JOIN payroll_records pr
            ON pr.payroll_period_id = pp.id
    ';

    if ($where) {
        $sql .= ' WHERE ' . implode(
            ' AND ',
            $where
        );
    }

    $sql .= '
        GROUP BY
            pp.id,
            pp.period_name,
            pp.start_date,
            pp.end_date,
            pp.status

        ORDER BY
            pp.start_date DESC,
            pp.id DESC
    ';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $periods = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

    // ======================================
    // FIND SELECTED PERIOD
    // ======================================

    if ($periodId > 0) {
        foreach ($periods as $period) {
            if ((int)$period['id'] === $periodId) {
                $selected = $period;
                break;
            }
        }
    }

    // ======================================
    // EMPLOYEE BREAKDOWN
    // ======================================

    if ($selected) {
        $stmt = $pdo->prepare(
            'SELECT
                e.employee_code,
                e.full_name,
                d.department_name,

                pr.regular_minutes,
                pr.paid_leave_minutes,
                pr.unpaid_leave_minutes,
                pr.absent_minutes,
                pr.overtime_minutes,

                pr.basic_pay,
                pr.paid_leave_pay,
                pr.overtime_pay,

                pr.total_allowances,
                pr.total_deductions,

                pr.gross_pay,
                pr.net_pay

             FROM payroll_records pr

             JOIN employees e
                ON e.id = pr.employee_id

             LEFT JOIN departments d
                ON d.id = e.department_id

             WHERE pr.payroll_period_id = ?

             ORDER BY e.full_name, e.id'
        );

        $stmt->execute([$periodId]);

        $detail = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );
    }

    // ======================================
    // CHECK 13TH MONTH MODULE
    // ======================================

    $check = $pdo->query(
        "SHOW TABLES LIKE 'thirteenth_month_drafts'"
    );

    $thirteenthAvailable = (bool)$check->fetchColumn();

    if ($thirteenthAvailable) {
        $stmt = $pdo->prepare(
            'SELECT
                e.employee_code,
                e.full_name,

                tm.confirmed_basic,
                tm.pending_basic,
                tm.estimated_pay,
                tm.source_periods,
                tm.generated_at

             FROM thirteenth_month_drafts tm

             JOIN employees e
                ON e.id = tm.employee_id

             WHERE tm.calendar_year = ?

             ORDER BY e.full_name, e.id'
        );

        $stmt->execute([$year]);

        $thirteenth = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );
    }

    // ======================================
    // CSV EXPORT
    // ======================================

    if (in_array(
        $export,
        ['summary', 'employees', 'thirteenth'],
        true
    )) {
        if (
            $export === 'employees' &&
            !$selected
        ) {
            throw new RuntimeException(
                'Select a payroll period before exporting employee details.'
            );
        }

        if (
            $export === 'thirteenth' &&
            !$thirteenthAvailable
        ) {
            throw new RuntimeException(
                '13th Month Pay module is not installed.'
            );
        }

        if ($export === 'summary') {
            reportCsvStart('payroll_summary.csv');
        }

        if ($export === 'employees') {
            reportCsvStart(
                'payroll_employees_period_' .
                $periodId .
                '.csv'
            );
        }

        if ($export === 'thirteenth') {
            reportCsvStart(
                '13th_month_draft_' .
                $year .
                '.csv'
            );
        }

        $out = fopen('php://output', 'w');

        if ($out === false) {
            throw new RuntimeException(
                'Unable to create CSV output.'
            );
        }

        // PAYROLL SUMMARY EXPORT

        if ($export === 'summary') {
            fputcsv($out, [
                'Period',
                'Start Date',
                'End Date',
                'Status',
                'Employees',
                'Basic',
                'Paid Leave',
                'Overtime',
                'Allowances',
                'Deductions',
                'Gross',
                'Net'
            ]);

            foreach ($periods as $p) {
                fputcsv($out, [
                    reportCsvText($p['period_name']),
                    $p['start_date'],
                    $p['end_date'],
                    $p['status'],
                    (int)$p['employee_count'],
                    reportCsvNumber($p['basic_total']),
                    reportCsvNumber($p['leave_total']),
                    reportCsvNumber($p['ot_total']),
                    reportCsvNumber($p['allowance_total']),
                    reportCsvNumber($p['deduction_total']),
                    reportCsvNumber($p['gross_total']),
                    reportCsvNumber($p['net_total'])
                ]);
            }
        }

        // EMPLOYEE PAYROLL EXPORT

        elseif ($export === 'employees') {
            fputcsv($out, [
                'Employee Code',
                'Employee',
                'Department',
                'Regular Minutes',
                'Paid Leave Minutes',
                'Unpaid Leave Minutes',
                'Absent Minutes',
                'Overtime Minutes',
                'Basic Pay',
                'Paid Leave Pay',
                'Overtime Pay',
                'Allowances',
                'Deductions',
                'Gross Pay',
                'Net Pay'
            ]);

            foreach ($detail as $r) {
                fputcsv($out, [
                    reportCsvText($r['employee_code']),
                    reportCsvText($r['full_name']),
                    reportCsvText($r['department_name']),
                    $r['regular_minutes'],
                    $r['paid_leave_minutes'],
                    $r['unpaid_leave_minutes'],
                    $r['absent_minutes'],
                    $r['overtime_minutes'],
                    reportCsvNumber($r['basic_pay']),
                    reportCsvNumber($r['paid_leave_pay']),
                    reportCsvNumber($r['overtime_pay']),
                    reportCsvNumber($r['total_allowances']),
                    reportCsvNumber($r['total_deductions']),
                    reportCsvNumber($r['gross_pay']),
                    reportCsvNumber($r['net_pay'])
                ]);
            }
        }

        // 13TH MONTH DRAFT EXPORT

        else {
            fputcsv($out, [
                'Year',
                'Employee Code',
                'Employee',
                'Confirmed Basic',
                'Pending Basic',
                'Estimated 13th Month',
                'Source Cutoffs',
                'Generated At',
                'Note'
            ]);

            foreach ($thirteenth as $r) {
                fputcsv($out, [
                    $year,
                    reportCsvText($r['employee_code']),
                    reportCsvText($r['full_name']),
                    reportCsvNumber($r['confirmed_basic']),
                    reportCsvNumber($r['pending_basic']),
                    reportCsvNumber($r['estimated_pay']),
                    (int)$r['source_periods'],
                    $r['generated_at'],
                    'Draft estimate, not payment'
                ]);
            }
        }

        fclose($out);
        exit;
    }

} catch (Throwable $e) {
    error_log(
        'Payroll reports: ' . $e->getMessage()
    );

    $error = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Unable to load reports. Check the existing payroll database tables.';
}

// ==========================================
// SUMMARY TOTALS
// ==========================================

$totals = [
    'employees' => 0,
    'gross' => 0.0,
    'net' => 0.0,
    'deductions' => 0.0
];

foreach ($periods as $p) {
    $totals['employees'] +=
        (int)$p['employee_count'];

    $totals['gross'] +=
        (float)$p['gross_total'];

    $totals['net'] +=
        (float)$p['net_total'];

    $totals['deductions'] +=
        (float)$p['deduction_total'];
}

$tmTotal = array_sum(
    array_map(
        fn($r) => (float)$r['estimated_pay'],
        $thirteenth
    )
);

$roleLabel = ucwords(
    str_replace('_', ' ', $role)
);

$params = [
    'status' => $status,
    'from' => $from,
    'to' => $to,
    'year' => (string)$year
];

$baseQuery = http_build_query($params);
?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1"
>

<meta
    name="robots"
    content="noindex,nofollow"
>

<title>
    Payroll Reports | McDonald's San Pedro Bayan
</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.rp {
    color: #27372c;
}

.rp * {
    box-sizing: border-box;
}

.rp-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 14px;
    margin: 25px 0 18px;
}

.rp h1 {
    margin: 0 0 6px;
    font-size: 28px;
}

.rp h2 {
    margin: 0 0 13px;
    font-size: 17px;
}

.rp-muted {
    color: #708074;
    font-size: 13px;
    line-height: 1.55;
    margin: 3px 0;
}

.rp-panel {
    border: 1px solid #e1e9e2;
    border-radius: 13px;
    background: #fff;
    padding: 19px;
    margin-bottom: 16px;
}

.rp-filters {
    display: grid;
    grid-template-columns: 1.2fr 1fr 1fr auto;
    gap: 11px;
    align-items: end;
}

.rp label {
    font-size: 12px;
    font-weight: 650;
    color: #48604e;
    display: block;
    margin-bottom: 5px;
}

.rp select,
.rp input[type="date"] {
    width: 100%;
    min-height: 42px;
    border: 1px solid #d8e3da;
    border-radius: 8px;
    background: #fff;
    padding: 9px 10px;
    font: inherit;
    font-size: 13px;
}

.rp-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 41px;
    background: #64846a;
    color: #fff;
    border: 0;
    border-radius: 8px;
    font: inherit;
    font-size: 13px;
    font-weight: 650;
    padding: 10px 14px;
    cursor: pointer;
    text-decoration: none;
    white-space: nowrap;
}

.rp-btn:hover {
    background: #4f6d56;
}

.rp-btn.secondary {
    background: #e9f0ea;
    color: #426348;
}

.rp-actions {
    display: flex;
    gap: 9px;
    align-items: center;
    flex-wrap: wrap;
}

.rp-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 16px;
}

.rp-stat {
    border: 1px solid #e1e9e2;
    background: #fff;
    padding: 17px;
    border-radius: 12px;
}

.rp-stat strong {
    display: block;
    font-size: 23px;
    color: #44684d;
    margin-top: 5px;
    overflow-wrap: anywhere;
}

.rp-scroll {
    overflow-x: auto;
}

.rp-table {
    width: 100%;
    min-width: 810px;
    border-collapse: collapse;
}

.rp-table th,
.rp-table td {
    padding: 11px 9px;
    text-align: left;
    border-bottom: 1px solid #ebf0eb;
    font-size: 12px;
}

.rp-table th {
    background: #f7faf7;
    color: #657869;
    font-weight: 750;
}

.rp-table td:last-child,
.rp-table th:last-child {
    text-align: right;
}

.rp-table tr:last-child td {
    border: 0;
}

.rp-link {
    color: #426f4d;
    font-weight: 700;
    text-decoration: none;
}

.rp-link:hover {
    text-decoration: underline;
}

.rp-pill {
    display: inline-block;
    border-radius: 30px;
    padding: 4px 9px;
    background: #edf3ee;
    color: #486c50;
    font-size: 11px;
    font-weight: 700;
}

.rp-pill.draft {
    background: #fff2df;
    color: #84643b;
}

.rp-alert {
    background: #fff5e6;
    border: 1px solid #eee2cd;
    color: #795d35;
    padding: 11px 13px;
    border-radius: 9px;
    font-size: 13px;
    line-height: 1.6;
    margin-bottom: 15px;
}

.rp-alert.error {
    background: #fbe9e9;
    border-color: #f3d7d7;
    color: #923b3b;
}

.rp-line {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 12px;
}

.rp-dialog {
    border: 1px solid #e2e9e3;
    border-radius: 15px;
    padding: 23px;
    width: min(420px, 94vw);
    background: white;
    color: #27372c;
}

.rp-dialog::backdrop {
    background: rgba(18, 30, 21, .6);
}

@media (max-width: 900px) {
    .rp-filters {
        grid-template-columns: repeat(2, 1fr);
    }
}

@media (max-width: 650px) {
    .rp-stats,
    .rp-filters {
        grid-template-columns: 1fr;
    }

    .rp h1 {
        font-size: 24px;
    }

    .rp-panel {
        padding: 15px;
    }
}

@media print {
    .sidebar,
    .topbar,
    .rp-filters,
    .rp-actions,
    .rp-noprint {
        display: none !important;
    }

    .dashboard-main {
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
    }

    .rp-panel {
        border: 0;
        padding: 8px 0;
    }
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <?php
    require __DIR__ . '/../includes/sidebar.php';
    ?>

    <main class="dashboard-main rp">

        <!-- TOP BAR -->
        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="rp-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>

        </header>

        <!-- PAGE HEADER -->
        <div class="rp-head">

            <div>
                <h1>Payroll Reports &amp; History</h1>

                <p class="rp-muted">
                    View payroll periods and export
                    authorized reports.
                </p>
            </div>

            <div class="rp-actions rp-noprint">

                <a
                    href="payroll.php"
                    class="rp-btn secondary"
                >
                    Payroll
                </a>

                <button
                    type="button"
                    class="rp-btn secondary"
                    onclick="window.print()"
                >
                    Print Summary
                </button>

            </div>

        </div>

        <div class="rp-alert">
            Reports reflect saved payroll records.

            <strong>Draft</strong> amounts are provisional.

            13th month figures below are separate
            estimates and are not included in regular
            payroll totals.

            Downloaded reports contain confidential
            employee salary information.
        </div>

        <?php if ($error): ?>

            <div class="rp-alert error">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <!-- REPORT FILTERS -->
        <section class="rp-panel rp-noprint">

            <h2>Report Filters</h2>

            <form
                method="GET"
                action="reports.php"
                class="rp-filters"
            >

                <div>
                    <label for="status">
                        Payroll Status
                    </label>

                    <select
                        name="status"
                        id="status"
                    >

                        <?php foreach ($statuses as $s): ?>

                            <option
                                value="<?= escape($s) ?>"
                                <?= $status === $s
                                    ? 'selected'
                                    : '' ?>
                            >
                                <?= escape($s) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>
                </div>

                <div>
                    <label for="from">
                        From Date
                    </label>

                    <input
                        type="date"
                        id="from"
                        name="from"
                        value="<?= escape($from) ?>"
                    >
                </div>

                <div>
                    <label for="to">
                        To Date
                    </label>

                    <input
                        type="date"
                        id="to"
                        name="to"
                        value="<?= escape($to) ?>"
                    >
                </div>

                <button
                    class="rp-btn"
                    type="submit"
                >
                    Apply Filters
                </button>

            </form>
        </section>

        <!-- SUMMARY CARDS -->
        <div class="rp-stats">

            <div class="rp-stat">
                <span class="rp-muted">
                    Payroll Periods
                </span>

                <strong>
                    <?= count($periods) ?>
                </strong>
            </div>

            <div class="rp-stat">
                <span class="rp-muted">
                    Total Gross Pay
                </span>

                <strong>
                    <?= reportPeso($totals['gross']) ?>
                </strong>
            </div>

            <div class="rp-stat">
                <span class="rp-muted">
                    Total Net Pay
                </span>

                <strong>
                    <?= reportPeso($totals['net']) ?>
                </strong>
            </div>

        </div>

        <!-- PAYROLL PERIOD REPORT -->
        <section class="rp-panel">

            <div class="rp-line">

                <div>
                    <h2 style="margin:0">
                        Payroll Period Summary
                    </h2>

                    <p class="rp-muted">
                        Includes
                        <?= (int)$totals['employees'] ?>
                        employee-payroll entries across
                        the selected periods.
                    </p>
                </div>

                <div class="rp-actions rp-noprint">

                    <a
                        class="rp-btn secondary"
                        href="reports.php?<?= escape($baseQuery) ?>&amp;export=summary"
                    >
                        Export Summary CSV
                    </a>

                </div>

            </div>

            <div class="rp-scroll">

                <table class="rp-table">

                    <thead>
                        <tr>
                            <th>Payroll Period</th>
                            <th>Dates</th>
                            <th>Status</th>
                            <th>Employees</th>
                            <th>Gross Pay</th>
                            <th>Deductions</th>
                            <th>Net Pay</th>
                            <th>Details</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($periods as $p): ?>

                        <tr>
                            <td>
                                <strong>
                                    <?= escape($p['period_name']) ?>
                                </strong>
                            </td>

                            <td>
                                <?= escape($p['start_date']) ?>
                                –
                                <?= escape($p['end_date']) ?>
                            </td>

                            <td>
                                <span class="rp-pill <?= $p['status'] === 'Draft'
                                    ? 'draft'
                                    : '' ?>">
                                    <?= escape($p['status']) ?>
                                </span>
                            </td>

                            <td>
                                <?= (int)$p['employee_count'] ?>
                            </td>

                            <td>
                                <?= reportPeso($p['gross_total']) ?>
                            </td>

                            <td>
                                <?= reportPeso($p['deduction_total']) ?>
                            </td>

                            <td>
                                <strong>
                                    <?= reportPeso($p['net_total']) ?>
                                </strong>
                            </td>

                            <td>
                                <a
                                    class="rp-link"
                                    href="reports.php?<?= escape($baseQuery) ?>&amp;period_id=<?= (int)$p['id'] ?>"
                                >
                                    View
                                </a>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                    <?php if (!$periods): ?>

                        <tr>
                            <td colspan="8">
                                No payroll periods match
                                these filters.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

        <!-- EMPLOYEE DETAILS -->
        <?php if ($selected): ?>

            <section class="rp-panel">

                <div class="rp-line">

                    <div>
                        <h2 style="margin:0">
                            Employee Breakdown —
                            <?= escape(
                                $selected['period_name']
                            ) ?>
                        </h2>

                        <p class="rp-muted">
                            <?= escape($selected['start_date']) ?>
                            to
                            <?= escape($selected['end_date']) ?>
                            ·
                            <?= escape($selected['status']) ?>
                        </p>
                    </div>

                    <div class="rp-actions rp-noprint">

                        <a
                            href="reports.php?<?= escape($baseQuery) ?>&amp;period_id=<?= $periodId ?>&amp;export=employees"
                            class="rp-btn secondary"
                        >
                            Export Employee CSV
                        </a>

                    </div>

                </div>

                <div class="rp-scroll">

                    <table class="rp-table">

                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Department</th>
                                <th>Basic Pay</th>
                                <th>Paid Leave</th>
                                <th>OT Pay</th>
                                <th>Allowances</th>
                                <th>Deductions</th>
                                <th>Net Pay</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($detail as $r): ?>

                            <tr>
                                <td>
                                    <strong>
                                        <?= escape($r['full_name']) ?>
                                    </strong>

                                    <div class="rp-muted">
                                        <?= escape($r['employee_code']) ?>
                                    </div>
                                </td>

                                <td>
                                    <?= escape(
                                        $r['department_name'] ?? '—'
                                    ) ?>
                                </td>

                                <td>
                                    <?= reportPeso($r['basic_pay']) ?>
                                </td>

                                <td>
                                    <?= reportPeso($r['paid_leave_pay']) ?>
                                </td>

                                <td>
                                    <?= reportPeso($r['overtime_pay']) ?>
                                </td>

                                <td>
                                    <?= reportPeso($r['total_allowances']) ?>
                                </td>

                                <td>
                                    <?= reportPeso($r['total_deductions']) ?>
                                </td>

                                <td>
                                    <strong>
                                        <?= reportPeso($r['net_pay']) ?>
                                    </strong>
                                </td>
                            </tr>

                        <?php endforeach; ?>

                        <?php if (!$detail): ?>

                            <tr>
                                <td colspan="8">
                                    No employee payroll rows
                                    for this period.
                                </td>
                            </tr>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>

            </section>

        <?php endif; ?>

        <!-- 13TH MONTH REPORT -->
        <section class="rp-panel">

            <div class="rp-line">

                <div>
                    <h2 style="margin:0">
                        13th Month Pay — Draft Summary
                    </h2>

                    <p class="rp-muted">
                        Annual estimate only;
                        not a payment confirmation.
                    </p>
                </div>

                <form
                    action="reports.php"
                    method="GET"
                    class="rp-actions rp-noprint"
                >

                    <input
                        type="hidden"
                        name="status"
                        value="<?= escape($status) ?>"
                    >

                    <input
                        type="hidden"
                        name="from"
                        value="<?= escape($from) ?>"
                    >

                    <input
                        type="hidden"
                        name="to"
                        value="<?= escape($to) ?>"
                    >

                    <label for="year">
                        Year
                    </label>

                    <select
                        id="year"
                        name="year"
                        style="width:auto"
                    >

                        <?php
                        for (
                            $y = (int)date('Y');
                            $y >= max(
                                2020,
                                (int)date('Y') - 6
                            );
                            $y--
                        ):
                        ?>

                            <option
                                value="<?= $y ?>"
                                <?= $y === $year
                                    ? 'selected'
                                    : '' ?>
                            >
                                <?= $y ?>
                            </option>

                        <?php endfor; ?>

                    </select>

                    <button
                        type="submit"
                        class="rp-btn"
                    >
                        View
                    </button>

                    <?php if ($thirteenth): ?>

                        <a
                            class="rp-btn secondary"
                            href="reports.php?<?= escape($baseQuery) ?>&amp;export=thirteenth"
                        >
                            Export CSV
                        </a>

                    <?php endif; ?>

                </form>

            </div>

            <?php if (!$thirteenthAvailable): ?>

                <p class="rp-muted">
                    13th Month Pay module
                    has not been installed.
                </p>

            <?php elseif (!$thirteenth): ?>

                <p class="rp-muted">
                    No saved <?= $year ?> draft estimates.
                    Generate them from the
                    13th Month Pay module.
                </p>

            <?php else: ?>

                <div
                    class="rp-stats"
                    style="margin-top:12px"
                >

                    <div class="rp-stat">
                        <span class="rp-muted">
                            Employees
                        </span>

                        <strong>
                            <?= count($thirteenth) ?>
                        </strong>
                    </div>

                    <div class="rp-stat">
                        <span class="rp-muted">
                            Total Estimated 13th Pay
                        </span>

                        <strong>
                            <?= reportPeso($tmTotal) ?>
                        </strong>
                    </div>

                    <div class="rp-stat">
                        <span class="rp-muted">
                            Calendar Year
                        </span>

                        <strong>
                            <?= $year ?>
                        </strong>
                    </div>

                </div>

                <div class="rp-scroll">

                    <table class="rp-table">

                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Confirmed Basic</th>
                                <th>Pending Basic</th>
                                <th>Source Cutoffs</th>
                                <th>Estimated 13th Pay</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($thirteenth as $r): ?>

                            <tr>
                                <td>
                                    <?= escape($r['full_name']) ?>

                                    <span class="rp-muted">
                                        (<?= escape($r['employee_code']) ?>)
                                    </span>
                                </td>

                                <td>
                                    <?= reportPeso($r['confirmed_basic']) ?>
                                </td>

                                <td>
                                    <?= reportPeso($r['pending_basic']) ?>
                                </td>

                                <td>
                                    <?= (int)$r['source_periods'] ?>
                                </td>

                                <td>
                                    <strong>
                                        <?= reportPeso($r['estimated_pay']) ?>
                                    </strong>
                                </td>
                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </section>

    </main>

</div>

<!-- LOGOUT CONFIRMATION -->
<dialog
    class="rp-dialog"
    id="logoutDialog"
>

    <h2>Confirm Logout</h2>

    <p class="rp-muted">
        Are you sure you want to log out?
    </p>

    <div
        class="rp-actions"
        style="justify-content:flex-end;margin-top:18px"
    >

        <button
            type="button"
            class="rp-btn secondary"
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
                class="rp-btn"
            >
                Log Out
            </button>

        </form>

    </div>

</dialog>

<script>
document.getElementById(
    'sidebarToggle'
)?.addEventListener('click', () => {
    document.body.classList.toggle('collapsed');
});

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
