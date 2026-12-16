<?php
require_once __DIR__ . '/../includes/auth.php';

global $pdo;

date_default_timezone_set('Asia/Manila');

$user = require_login();

if (($user['role_name'] ?? '') !== 'administrator') {
    http_response_code(403);
    exit('403 Forbidden: Administrator only.');
}

header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

// READ-ONLY SYSTEM DIAGNOSTICS

$checks = [];

function scAdd(
    string $group,
    string $label,
    string $status,
    string $details
): void {
    global $checks;

    $checks[] = compact(
        'group',
        'label',
        'status',
        'details'
    );
}

function scHas(
    array $columns,
    string $table,
    array $required
): bool {
    foreach ($required as $name) {
        if (!isset($columns[$table][$name])) {
            return false;
        }
    }

    return true;
}

function scCount(PDO $pdo, string $query): int
{
    return (int)$pdo->query($query)->fetchColumn();
}

function scCsvSafe(string $value): string
{
    return preg_match(
        '/^[\s\x00-\x1f]*[=+\-@]/u',
        $value
    ) ? "'" . $value : $value;
}

// =============================================
// 1. ENVIRONMENT AND SECURITY SETTINGS
// =============================================

scAdd(
    'Environment',
    'PHP version',
    version_compare(PHP_VERSION, '8.2', '>=')
        ? 'PASS' : 'WARN',
    'Detected PHP ' . PHP_VERSION .
    '. Use a currently supported PHP release for deployment.'
);

scAdd(
    'Environment',
    'PDO MySQL extension',
    extension_loaded('pdo_mysql')
        ? 'PASS' : 'FAIL',
    extension_loaded('pdo_mysql')
        ? 'Available.'
        : 'Enable pdo_mysql in PHP.'
);

scAdd(
    'Security',
    'Authenticated administrator session',
    session_status() === PHP_SESSION_ACTIVE
        ? 'PASS' : 'FAIL',
    'This page requires an authenticated Administrator account.'
);

scAdd(
    'Security',
    'CSRF helpers available',
    function_exists('csrf_token') &&
    function_exists('valid_csrf')
        ? 'PASS' : 'FAIL',
    'CSRF functions detected. Verify enforcement on each write endpoint.'
);

$cookie = session_get_cookie_params();

scAdd(
    'Security',
    'HttpOnly session cookie',
    !empty($cookie['httponly'])
        ? 'PASS' : 'WARN',
    'HttpOnly should be enabled for session cookies.'
);

$sameSite = strtolower(
    (string)($cookie['samesite'] ?? '')
);

scAdd(
    'Security',
    'SameSite session cookie',
    in_array(
        $sameSite,
        ['lax', 'strict'],
        true
    ) ? 'PASS' : 'WARN',
    'Expected Lax or Strict. Current: ' .
    ($sameSite ?: 'not set') . '.'
);

$https =
    !empty($_SERVER['HTTPS']) &&
    $_SERVER['HTTPS'] !== 'off';

scAdd(
    'Security',
    'HTTPS / Secure cookie',
    $https && !empty($cookie['secure'])
        ? 'PASS' : 'INFO',
    $https
        ? 'HTTPS is active. Ensure cookie Secure is enabled.'
        : 'Local HTTP is expected on XAMPP. Require HTTPS and Secure cookies before deployment.'
);

scAdd(
    'Security',
    'Strict session ID handling',
    ini_get('session.use_strict_mode') === '1'
        ? 'PASS' : 'WARN',
    'Recommended setting: session.use_strict_mode=1.'
);

scAdd(
    'Security',
    'PHP error display',
    filter_var(
        ini_get('display_errors'),
        FILTER_VALIDATE_BOOLEAN
    ) ? 'WARN' : 'PASS',
    'Disable display_errors before deployment. Keep error logs.'
);

// =============================================
// 2. CHECK SYSTEM FILES
// =============================================

$root = dirname(__DIR__);

$files = [
    'Dashboard' => 'dashboard.php',
    'Authentication' => 'includes/auth.php',
    'Shared Navigation' => 'includes/sidebar.php',
    'Main CSS' => 'css/style.css',

    'Employees' => 'pages/employees.php',
    'Recruitment' => 'pages/recruitment.php',
    'Attendance' => 'pages/attendance.php',
    'Leave Management' => 'pages/leave.php',
    'Overtime' => 'pages/overtime.php',

    'Salary Settings' => 'pages/pay_settings.php',
    'Payroll' => 'pages/payroll.php',
    'Payslip Review' => 'pages/payslips.php',
    'Payroll Approval' => 'pages/payroll_approval.php',

    '13th Month Pay' => 'pages/thirteenth_month.php',
    'Government Contributions' =>
        'pages/government_contributions.php',

    'Employee Benefits' => 'pages/benefits.php',
    'Performance Evaluation' => 'pages/performance.php',
    'Payroll Payments' => 'pages/payroll_payments.php',

    'Payroll Reports' => 'pages/reports.php',
    'Audit Logs' => 'pages/audit_logs.php',
    'Users & Roles' => 'pages/users.php'
];

foreach ($files as $label => $relative) {

    $exists = is_file(
        $root . '/' . $relative
    );

    scAdd(
        'Modules',
        $label,
        $exists ? 'PASS' : 'FAIL',
        $exists
            ? $relative
            : 'Missing file: ' . $relative
    );
}

// =============================================
// 3. DATABASE TABLES AND COLUMNS
// =============================================

$requiredTables = [
    'users',
    'employees',
    'departments',
    'positions',
    'job_applications',

    'employee_shifts',
    'attendance_records',
    'leave_requests',
    'overtime_requests',

    'employee_pay_settings',
    'payroll_periods',
    'payroll_records',
    'payroll_adjustments',
    'payroll_draft_reviews',
    'payroll_absence_reviews',

    'thirteenth_month_drafts',
    'statutory_monthly_calculations',

    'benefit_types',
    'employee_benefit_enrollments',
    'performance_evaluations',
    'payroll_payment_verifications',

    'audit_logs'
];

$columns = [];
$tables = [];
$dbReady = false;

try {

    if (
        !isset($pdo) ||
        !($pdo instanceof PDO)
    ) {
        throw new RuntimeException(
            'PDO connection unavailable.'
        );
    }

    $pdo->query('SELECT 1');

    $dbReady = true;

    scAdd(
        'Database',
        'Database connection',
        'PASS',
        'Connected using the configured PDO connection.'
    );

    // Existing tables.

    $stmt = $pdo->query(
        'SELECT TABLE_NAME
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()'
    );

    foreach (
        $stmt->fetchAll(PDO::FETCH_COLUMN)
        as $tableName
    ) {
        $tables[(string)$tableName] = true;
    }

    // Existing columns.

    $stmt = $pdo->query(
        'SELECT TABLE_NAME, COLUMN_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()'
    );

    foreach (
        $stmt->fetchAll(PDO::FETCH_ASSOC)
        as $col
    ) {
        $columns[$col['TABLE_NAME']]
                [$col['COLUMN_NAME']] = true;
    }

    // Verify table existence.

    foreach ($requiredTables as $table) {

        $exists = isset($tables[$table]);

        scAdd(
            'Database',
            'Table: ' . $table,
            $exists ? 'PASS' : 'FAIL',
            $exists
                ? 'Table exists.'
                : 'Missing table. Run the SQL for its module.'
        );
    }

    // Verify important table columns.

    $keyColumns = [

        'users' => [
            'id', 'email', 'password_hash'
        ],

        'employees' => [
            'id',
            'user_id',
            'employee_code',
            'full_name',
            'deleted_at'
        ],

        'payroll_periods' => [
            'id',
            'status',
            'start_date',
            'end_date'
        ],

        'payroll_records' => [
            'id',
            'employee_id',
            'payroll_period_id',
            'basic_pay',
            'paid_leave_pay',
            'overtime_pay',
            'total_allowances',
            'total_deductions',
            'gross_pay',
            'net_pay'
        ],

        'payroll_adjustments' => [
            'id',
            'payroll_record_id',
            'adjustment_type',
            'amount'
        ],

        'payroll_payment_verifications' => [
            'id',
            'payroll_record_id',
            'verified_net_pay',
            'payment_date'
        ],

        'audit_logs' => [
            'id',
            'actor_user_id',
            'action',
            'details',
            'created_at'
        ]
    ];

    foreach ($keyColumns as $table => $names) {

        if (!isset($tables[$table])) {
            continue;
        }

        $missing = array_values(
            array_filter(
                $names,
                fn($name) =>
                    !isset($columns[$table][$name])
            )
        );

        scAdd(
            'Schema',
            'Columns: ' . $table,
            $missing ? 'FAIL' : 'PASS',
            $missing
                ? 'Missing: ' . implode(', ', $missing)
                : 'Required columns present.'
        );
    }

} catch (Throwable $e) {

    error_log(
        'System check database: ' .
        $e->getMessage()
    );

    scAdd(
        'Database',
        'Database connection',
        'FAIL',
        'Could not read database metadata. Check MySQL, db.php and database permissions.'
    );
}

// =============================================
// 4. PAYROLL DATA CONSISTENCY
// =============================================

if ($dbReady) {

    $tests = [

        [
            'Missing employee salary settings',

            [
                'employees' => [
                    'id', 'deleted_at'
                ],

                'employee_pay_settings' => [
                    'employee_id'
                ]
            ],

            "SELECT COUNT(*)
             FROM employees e

             LEFT JOIN employee_pay_settings s
                ON s.employee_id = e.id

             WHERE e.deleted_at IS NULL
               AND s.employee_id IS NULL",

            'active employee(s) have no salary settings.'
        ],

        [
            'Gross / net salary mismatches',

            [
                'payroll_records' => [
                    'gross_pay',
                    'net_pay',
                    'basic_pay',
                    'paid_leave_pay',
                    'overtime_pay',
                    'total_allowances',
                    'total_deductions'
                ]
            ],

            "SELECT COUNT(*)
             FROM payroll_records

             WHERE ABS(
                gross_pay -
                (
                    basic_pay +
                    paid_leave_pay +
                    overtime_pay +
                    total_allowances
                )
             ) > 0.02

             OR ABS(
                net_pay -
                (gross_pay - total_deductions)
             ) > 0.02",

            'payroll record(s) have inconsistent salary arithmetic.'
        ],

        [
            'Finalized / Paid cutoffs without records',

            [
                'payroll_periods' => [
                    'id', 'status'
                ],

                'payroll_records' => [
                    'payroll_period_id'
                ]
            ],

            "SELECT COUNT(*)
             FROM payroll_periods pp

             WHERE pp.status IN ('Finalized', 'Paid')

             AND NOT EXISTS (
                SELECT 1
                FROM payroll_records pr
                WHERE pr.payroll_period_id = pp.id
             )",

            'closed payroll cutoff(s) have no employee records.'
        ],

        [
            'Paid payroll lacking verifications',

            [
                'payroll_periods' => [
                    'id', 'status'
                ],

                'payroll_records' => [
                    'id', 'payroll_period_id'
                ],

                'payroll_payment_verifications' => [
                    'id', 'payroll_record_id'
                ]
            ],

            "SELECT COUNT(*)

             FROM payroll_periods pp

             JOIN payroll_records pr
                ON pr.payroll_period_id = pp.id

             LEFT JOIN payroll_payment_verifications pv
                ON pv.payroll_record_id = pr.id

             WHERE pp.status = 'Paid'
               AND pv.id IS NULL",

            'employee payroll record(s) marked Paid without verification.'
        ],

        [
            'Paid payroll amount mismatches',

            [
                'payroll_periods' => [
                    'id', 'status'
                ],

                'payroll_records' => [
                    'id',
                    'payroll_period_id',
                    'net_pay'
                ],

                'payroll_payment_verifications' => [
                    'payroll_record_id',
                    'verified_net_pay'
                ]
            ],

            "SELECT COUNT(*)

             FROM payroll_periods pp

             JOIN payroll_records pr
                ON pr.payroll_period_id = pp.id

             JOIN payroll_payment_verifications pv
                ON pv.payroll_record_id = pr.id

             WHERE pp.status = 'Paid'

               AND ABS(
                    pr.net_pay -
                    pv.verified_net_pay
               ) > 0.02",

            'Paid payroll record(s) have different verified amounts.'
        ],

        [
            'Cross-year payroll cutoffs',

            [
                'payroll_periods' => [
                    'start_date',
                    'end_date'
                ]
            ],

            "SELECT COUNT(*)
             FROM payroll_periods

             WHERE YEAR(start_date) <>
                   YEAR(end_date)",

            'cutoff(s) cross calendar years. Check 13th month pay allocation.'
        ]
    ];

    foreach (
        $tests as [
            $name,
            $needed,
            $query,
            $suffix
        ]
    ) {

        $ready = true;

        foreach ($needed as $table => $names) {

            if (!scHas(
                $columns,
                $table,
                $names
            )) {
                $ready = false;
                break;
            }
        }

        if (!$ready) {

            scAdd(
                'Payroll Data',
                $name,
                'WARN',
                'Skipped because a required table or column is missing.'
            );

            continue;
        }

        try {

            $count = scCount(
                $pdo,
                $query
            );

            scAdd(
                'Payroll Data',
                $name,
                $count === 0 ? 'PASS' : 'WARN',
                $count === 0
                    ? 'No issues detected in this check.'
                    : $count . ' ' . $suffix
            );

        } catch (Throwable $e) {

            error_log(
                'System data test: ' .
                $e->getMessage()
            );

            scAdd(
                'Payroll Data',
                $name,
                'WARN',
                'Unable to complete this query. Review the table structure.'
            );
        }
    }
}

// =============================================
// 5. EXPORT TEST RESULTS
// =============================================

if (
    ($_GET['export'] ?? '') === 'csv'
) {

    header(
        'Content-Type: text/csv; charset=UTF-8'
    );

    header(
        'Content-Disposition: attachment; filename="system_check_' .
        date('Ymd_His') . '.csv"'
    );

    echo "\xEF\xBB\xBF";

    $out = fopen('php://output', 'w');

    fputcsv($out, [
        'Group',
        'Check',
        'Status',
        'Details'
    ]);

    foreach ($checks as $check) {

        fputcsv(
            $out,
            array_map(
                'scCsvSafe',
                array_values($check)
            )
        );
    }

    fclose($out);
    exit;
}

// =============================================
// 6. SUMMARY
// =============================================

$summary = [
    'PASS' => 0,
    'WARN' => 0,
    'FAIL' => 0,
    'INFO' => 0
];

foreach ($checks as $check) {
    $summary[$check['status']]++;
}

$groups = [];

foreach ($checks as $check) {
    $groups[$check['group']][] = $check;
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

<title>System Check | HR &amp; Payroll</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.sc-page {
    color: #252525;
}

.sc-page * {
    box-sizing: border-box;
}

.sc-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin: 24px 0;
}

.sc-head h1 {
    font-size: 27px;
    margin: 0 0 5px;
    color: #252525;
}

.sc-muted {
    font-size: 13px;
    color: #777777;
    line-height: 1.55;
}

.sc-grid {
    display: grid;
    grid-template-columns:
        repeat(4, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 17px;
}

.sc-box {
    background: #FFFFFF;
    border: 1px solid #E5E5E5;
    border-radius: 13px;
    padding: 18px;
    margin-bottom: 16px;
}

.sc-box h2 {
    font-size: 17px;
    margin: 0 0 12px;
    color: #252525;
}

.sc-stat strong {
    display: block;
    font-size: 26px;
    margin-top: 5px;
    color: #DA291C;
}

.sc-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: #DA291C;
    color: #FFFFFF;
    border: 1px solid #DA291C;
    border-radius: 9px;
    padding: 10px 15px;
    text-decoration: none;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition: background 0.2s ease, border-color 0.2s ease;
}

.sc-btn:hover {
    background: #B51F16;
    border-color: #B51F16;
    color: #FFFFFF;
}

.sc-btn.alt {
    background: #FFC72C;
    color: #252525;
    border-color: #FFC72C;
}

.sc-btn.alt:hover {
    background: #E5AE13;
    border-color: #E5AE13;
    color: #252525;
}

.sc-note {
    background: #FFF8E6;
    border: 1px solid #F0D98F;
    color: #70551A;
    border-radius: 10px;
    padding: 13px 15px;
    font-size: 13px;
    line-height: 1.65;
    margin-bottom: 17px;
}

.sc-scroll {
    overflow-x: auto;
}

.sc-table {
    width: 100%;
    min-width: 680px;
    border-collapse: collapse;
}

.sc-table th,
.sc-table td {
    padding: 11px 10px;
    border-bottom: 1px solid #EEEEEE;
    text-align: left;
    vertical-align: top;
    font-size: 12.5px;
}

.sc-table th {
    background: #FFF4D6;
    color: #252525;
    font-size: 12px;
}

.sc-table td:last-child {
    color: #666666;
}

.sc-pill {
    display: inline-block;
    border-radius: 30px;
    font-size: 11px;
    font-weight: 750;
    padding: 4px 9px;
    background: #FFF0ED;
    color: #B51F16;
}

.sc-pill.WARN {
    background: #FFF4D6;
    color: #805A00;
}

.sc-pill.FAIL {
    background: #FAE7E7;
    color: #A32626;
}

.sc-pill.INFO {
    background: #EEEEEE;
    color: #555555;
}

.sc-manual {
    margin: 0;
    padding-left: 22px;
    font-size: 13px;
    line-height: 1.9;
    color: #333333;
}

.sc-manual li {
    margin-bottom: 6px;
}

.sc-dlg {
    width: min(420px, 94vw);
    padding: 23px;
    border: 1px solid #FFC72C;
    border-radius: 15px;
    color: #252525;
    background: #FFFFFF;
}

.sc-dlg h3 {
    color: #252525;
}

.sc-dlg::backdrop {
    background: rgba(37, 37, 37, 0.60);
}

@media (max-width: 750px) {

    .sc-grid {
        grid-template-columns:
            repeat(2, minmax(0, 1fr));
    }

    .sc-box {
        padding: 15px;
    }

    .sc-head h1 {
        font-size: 23px;
    }
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <?php
    require __DIR__ . '/../includes/sidebar.php';
    ?>

    <main class="dashboard-main sc-page">

        <!-- TOPBAR -->

        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="sc-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                Administrator
            </span>

        </header>

        <!-- PAGE HEADER -->

        <div class="sc-head">

            <div>

                <h1>
                    System Health &amp; Testing
                </h1>

                <p class="sc-muted">
                    Read-only diagnostics ·

                    <?= escape(
                        date('F j, Y g:i A')
                    ) ?>

                    (Manila)
                </p>

            </div>

            <div
                style="display:flex;gap:8px;flex-wrap:wrap"
            >

                <a
                    class="sc-btn alt"
                    href="system_check.php"
                >
                    Run Checks Again
                </a>

                <a
                    class="sc-btn"
                    href="system_check.php?export=csv"
                >
                    Export CSV
                </a>

            </div>

        </div>

        <div class="sc-note">

            <strong>Important:</strong>

            A PASS means only that the specific
            technical check passed.

            It does not guarantee that the whole
            system is secure or payroll-compliant.

            Test every user role manually and
            verify payroll computations before
            paying actual employees.

            This page does not change data.

        </div>

        <!-- SUMMARY CARDS -->

        <div class="sc-grid">

            <?php foreach ([
                'PASS' => 'Passed',
                'WARN' => 'Warnings',
                'FAIL' => 'Failures',
                'INFO' => 'Information'
            ] as $key => $label): ?>

                <div class="sc-box sc-stat">

                    <span class="sc-muted">
                        <?= escape($label) ?>
                    </span>

                    <strong>
                        <?= (int)$summary[$key] ?>
                    </strong>

                </div>

            <?php endforeach; ?>

        </div>

        <!-- SYSTEM CHECK RESULTS -->

        <?php foreach ($groups as $group => $items): ?>

            <section class="sc-box">

                <h2>
                    <?= escape($group) ?>
                </h2>

                <div class="sc-scroll">

                    <table class="sc-table">

                        <thead>
                            <tr>
                                <th>Test</th>
                                <th>Status</th>
                                <th>Findings / Suggested Action</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php foreach ($items as $check): ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?= escape(
                                            $check['label']
                                        ) ?>
                                    </strong>
                                </td>

                                <td>
                                    <span class="sc-pill <?= escape(
                                        $check['status']
                                    ) ?>">

                                        <?= escape(
                                            $check['status']
                                        ) ?>

                                    </span>
                                </td>

                                <td>
                                    <?= escape(
                                        $check['details']
                                    ) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            </section>

        <?php endforeach; ?>

        <!-- MANUAL INTEGRATION TESTS -->

        <section class="sc-box">

            <h2>
                Manual End-to-End Test Checklist
            </h2>

            <ol class="sc-manual">

                <li>
                    <strong>Administrator:</strong>
                    Log in, create a test account,
                    and check Users &amp; Roles and Audit Logs.
                </li>

                <li>
                    <strong>HR Officer:</strong>
                    Add a test employee, assign department
                    and position, then manage attendance,
                    leave and overtime.
                </li>

                <li>
                    <strong>Department Manager:</strong>
                    Submit an evaluation for an employee
                    in the same department. Verify that
                    other departments are restricted.
                </li>

                <li>
                    <strong>Payroll Officer:</strong>
                    Calculate payroll, apply test deductions,
                    review payslips and generate a
                    13th Month Pay draft.
                </li>

                <li>
                    <strong>Administrator:</strong>
                    Finalize a reviewed cutoff only
                    after its End Date and review
                    by another authorized account.
                </li>

                <li>
                    <strong>Payment Workflow:</strong>
                    Verify payment records, mark the
                    cutoff Paid using Admin, and
                    confirm payment history is locked.
                </li>

                <li>
                    <strong>Employee:</strong>
                    Verify that only their own attendance,
                    leave, benefits, performance and
                    released payslips are accessible.
                </li>

                <li>
                    <strong>Applicant:</strong>
                    Confirm that direct links to
                    payroll, employees, audit logs,
                    and restricted pages are denied.
                </li>

                <li>
                    <strong>Security:</strong>
                    Test missing login, wrong role,
                    invalid CSRF token, incorrect input,
                    logout, session expiry and browser back.
                </li>

                <li>
                    <strong>Reports:</strong>
                    Compare CSV and payroll totals
                    against manually computed test data.
                    Verify that database backup and
                    restore work correctly.
                </li>

            </ol>

        </section>

    </main>

</div>

<!-- LOGOUT CONFIRMATION -->

<dialog
    id="logoutDialog"
    class="sc-dlg"
>

    <h3>Confirm Logout</h3>

    <p class="sc-muted">
        Are you sure you want to log out?
    </p>

    <div
        style="display:flex;justify-content:flex-end;gap:9px"
    >

        <button
            id="cancelLogout"
            class="sc-btn alt"
            type="button"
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
                class="sc-btn"
                type="submit"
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

    document.body.classList.toggle(
        'collapsed'
    );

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
$widget =
    __DIR__ . '/../includes/account_widget.php';

if (is_file($widget)) {
    require $widget;
}
?>

</body>
</html>