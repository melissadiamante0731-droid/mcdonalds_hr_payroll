
<?php
require_once __DIR__ . '/includes/auth.php';

date_default_timezone_set('Asia/Manila');
header('Cache-Control: private, no-store, max-age=0');

$user = require_login();
$role = (string)($user['role_name'] ?? '');
$userId = (int)($user['id'] ?? 0);
$name = (string)($user['full_name'] ?? 'User');
$roleLabel = ucwords(str_replace('_', ' ', $role));

// Dashboard shortcuts.
// Each destination must enforce its own permissions.

$modules = [
    'administrator' => [
        'Human Resources' => [
            ['Employees', 'pages/employees.php', 'Employee records'],
            ['Recruitment', 'pages/recruitment.php', 'Job applications'],
            ['Attendance', 'pages/attendance.php', 'Time records'],
            ['Leave', 'pages/leave.php', 'Leave requests'],
            ['Overtime', 'pages/overtime.php', 'OT requests'],
            ['Benefits', 'pages/benefits.php', 'Benefit enrollments'],
            ['Performance', 'pages/performance.php', 'Staff evaluations']
        ],

        'Payroll & Finance' => [
            ['Salary Settings', 'pages/pay_settings.php', 'Employee salaries'],
            ['Payroll', 'pages/payroll.php', 'Generate cutoffs'],
            ['Payslips', 'pages/payslips.php', 'Payroll breakdown'],
            ['Payroll Approval', 'pages/payroll_approval.php', 'Approve payroll'],
            ['Government Contributions', 'pages/government_contributions.php', 'Statutory drafts'],
            ['13th Month Pay', 'pages/thirteenth_month.php', 'Annual estimates'],
            ['Payroll Payments', 'pages/payroll_payments.php', 'Payment history'],
            ['Reports', 'pages/reports.php', 'Export reports']
        ],

        'Administration' => [
            ['Users & Roles', 'pages/users.php', 'Access management'],
            ['Audit Logs', 'pages/audit_logs.php', 'Activity history'],
            ['System Check', 'pages/system_check.php', 'Diagnostics']
        ]
    ],

    'hr_officer' => [
        'Human Resources' => [
            ['Employees', 'pages/employees.php', 'Employee records'],
            ['Recruitment', 'pages/recruitment.php', 'Job applications'],
            ['Attendance', 'pages/attendance.php', 'Time records'],
            ['Leave', 'pages/leave.php', 'Leave requests'],
            ['Overtime', 'pages/overtime.php', 'OT requests'],
            ['Benefits', 'pages/benefits.php', 'Benefit enrollments'],
            ['Performance', 'pages/performance.php', 'HR review']
        ],

        'Payroll Reports' => [
            ['Payroll', 'pages/payroll.php', 'Cutoff overview'],
            ['Payslips', 'pages/payslips.php', 'Payroll review'],
            ['Payroll Approval', 'pages/payroll_approval.php', 'Review cutoffs'],
            ['13th Month Pay', 'pages/thirteenth_month.php', 'Annual estimates'],
            ['Payroll Payments', 'pages/payroll_payments.php', 'Read-only history'],
            ['Reports', 'pages/reports.php', 'HR reports']
        ]
    ],

    'payroll_officer' => [
        'Payroll Operations' => [
            ['Salary Settings', 'pages/pay_settings.php', 'Salary basis'],
            ['Payroll', 'pages/payroll.php', 'Generate payroll'],
            ['Payslips', 'pages/payslips.php', 'Review payslips'],
            ['Payroll Approval', 'pages/payroll_approval.php', 'Approval status'],
            ['Government Contributions', 'pages/government_contributions.php', 'SSS, PhilHealth, Pag-IBIG'],
            ['13th Month Pay', 'pages/thirteenth_month.php', 'Annual estimates'],
            ['Payroll Payments', 'pages/payroll_payments.php', 'Verify payments'],
            ['Reports', 'pages/reports.php', 'Payroll reports'],
            ['Benefits', 'pages/benefits.php', 'Benefit records']
        ]
    ],

    'finance_officer' => [
        'Finance' => [
            ['Payroll Payments', 'pages/payroll_payments.php', 'Payment verification history'],
            ['Benefits', 'pages/benefits.php', 'Employee benefits'],
            ['Payslips', 'pages/payslips.php', 'Authorized payslip view']
        ]
    ],

    'department_manager' => [
        'Team Overview' => [
            ['Performance Evaluation', 'pages/performance.php', 'Evaluate your team'],
            ['Benefits', 'pages/benefits.php', 'My benefit records'],
            ['Payslips', 'pages/payslips.php', 'My payslips']
        ]
    ],

    'employee' => [
        'My Employee Portal' => [
            ['My Attendance', 'pages/attendance.php', 'Time in / time out'],
            ['My Leave', 'pages/leave.php', 'Leave requests'],
            ['My Overtime', 'pages/overtime.php', 'Overtime requests'],
            ['My Benefits', 'pages/benefits.php', 'Enrolled benefits'],
            ['My Performance', 'pages/performance.php', 'Reviewed results'],
            ['My Payslips', 'pages/payslips.php', 'Salary history']
        ]
    ],

    'applicant' => [
        'Job Application' => [
            ['Job Openings', 'pages/recruitment.php', 'Available positions'],
            ['My Application', 'dashboard.php#application', 'Track application status']
        ]
    ]
];

if (!isset($modules[$role])) {
    http_response_code(403);
    exit('Dashboard role is not supported.');
}

// =====================================
// DATABASE SCHEMA CHECK
// =====================================

$schema = [];

try {
    $stmt = $pdo->query(
        'SELECT TABLE_NAME, COLUMN_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()'
    );

    foreach (
        $stmt->fetchAll(PDO::FETCH_ASSOC) as $col
    ) {
        $schema[$col['TABLE_NAME']]
               [$col['COLUMN_NAME']] = true;
    }

} catch (Throwable $e) {
    error_log(
        'Dashboard schema: ' . $e->getMessage()
    );
}

function dhHas(
    array $schema,
    string $table,
    array $columns = []
): bool {
    if (!isset($schema[$table])) {
        return false;
    }

    foreach ($columns as $column) {
        if (!isset($schema[$table][$column])) {
            return false;
        }
    }

    return true;
}

function dhCount(
    PDO $pdo,
    array $schema,
    string $table,
    string $where = '1 = 1',
    array $params = [],
    array $required = []
): ?int {

    if (!dhHas(
        $schema,
        $table,
        $required
    )) {
        return null;
    }

    // All table names and conditions below
    // are defined in the PHP code.

    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM `$table`
             WHERE $where"
        );

        $stmt->execute($params);

        return (int)$stmt->fetchColumn();

    } catch (Throwable $e) {

        error_log(
            'Dashboard count: ' . $e->getMessage()
        );

        return null;
    }
}

// =====================================
// CURRENT EMPLOYEE PROFILE
// =====================================

$employeeId = 0;

if (dhHas(
    $schema,
    'employees',
    ['id', 'user_id']
)) {
    try {
        $stmt = $pdo->prepare(
            'SELECT id
             FROM employees
             WHERE user_id = ?
             LIMIT 1'
        );

        $stmt->execute([$userId]);

        $employeeId =
            (int)$stmt->fetchColumn();

    } catch (Throwable $e) {

        error_log(
            'Dashboard employee: ' .
            $e->getMessage()
        );
    }
}

// =====================================
// ROLE-BASED STATISTICS
// =====================================

$metrics = [];

$metric = function (
    string $title,
    string $table,
    string $where = '1 = 1',
    array $params = [],
    array $required = []
) use (&$metrics, $pdo, $schema): void {

    $metrics[] = [
        'title' => $title,
        'value' => dhCount(
            $pdo,
            $schema,
            $table,
            $where,
            $params,
            $required
        )
    ];
};

switch ($role) {

    case 'administrator':

        $metric(
            'Active Employees',
            'employees',
            'deleted_at IS NULL',
            [],
            ['deleted_at']
        );

        $metric(
            'Draft Cutoffs',
            'payroll_periods',
            "status = 'Draft'",
            [],
            ['status']
        );

        $metric(
            'For HR Review',
            'performance_evaluations',
            "status = 'Submitted'",
            [],
            ['status']
        );

        $metric(
            'Finalized Cutoffs',
            'payroll_periods',
            "status = 'Finalized'",
            [],
            ['status']
        );

        break;

    case 'hr_officer':

        $metric(
            'Active Employees',
            'employees',
            'deleted_at IS NULL',
            [],
            ['deleted_at']
        );

        $metric(
            'Leave Records',
            'leave_requests'
        );

        $metric(
            'Overtime Records',
            'overtime_requests'
        );

        $metric(
            'For HR Review',
            'performance_evaluations',
            "status = 'Submitted'",
            [],
            ['status']
        );

        break;

    case 'payroll_officer':

        $metric(
            'Draft Cutoffs',
            'payroll_periods',
            "status = 'Draft'",
            [],
            ['status']
        );

        $metric(
            'Finalized Cutoffs',
            'payroll_periods',
            "status = 'Finalized'",
            [],
            ['status']
        );

        $metric(
            'Payroll Records',
            'payroll_records'
        );

        $metric(
            'Contribution Drafts',
            'statutory_monthly_calculations',
            "status = 'Draft'",
            [],
            ['status']
        );

        break;

    case 'finance_officer':

        $metric(
            'Finalized Cutoffs',
            'payroll_periods',
            "status = 'Finalized'",
            [],
            ['status']
        );

        $metric(
            'Paid Cutoffs',
            'payroll_periods',
            "status = 'Paid'",
            [],
            ['status']
        );

        $metric(
            'Payment Verifications',
            'payroll_payment_verifications'
        );

        break;

    case 'department_manager':

        $metric(
            'My Draft Evaluations',
            'performance_evaluations',
            "evaluator_user_id = ?
             AND status = 'Draft'",
            [$userId],
            ['evaluator_user_id', 'status']
        );

        $metric(
            'Submitted Evaluations',
            'performance_evaluations',
            "evaluator_user_id = ?
             AND status = 'Submitted'",
            [$userId],
            ['evaluator_user_id', 'status']
        );

        $metric(
            'Needs Revision',
            'performance_evaluations',
            "evaluator_user_id = ?
             AND status = 'Needs Revision'",
            [$userId],
            ['evaluator_user_id', 'status']
        );

        break;

    case 'employee':

        if ($employeeId > 0) {

            $metric(
                'My Attendance Records',
                'attendance_records',
                'employee_id = ?',
                [$employeeId],
                ['employee_id']
            );

            $metric(
                'My Leave Requests',
                'leave_requests',
                'employee_id = ?',
                [$employeeId],
                ['employee_id']
            );

            $metric(
                'My Overtime Requests',
                'overtime_requests',
                'employee_id = ?',
                [$employeeId],
                ['employee_id']
            );

            $metric(
                'Reviewed Evaluations',
                'performance_evaluations',
                "employee_id = ?
                 AND status = 'Reviewed'",
                [$employeeId],
                ['employee_id', 'status']
            );
        }

        break;
}

// =====================================
// APPLICANT STATUS
// =====================================

$application = null;

if (
    $role === 'applicant' &&
    dhHas(
        $schema,
        'job_applications',
        [
            'user_id',
            'position_applied',
            'application_status',
            'applied_at'
        ]
    )
) {
    try {

        $where = dhHas(
            $schema,
            'job_applications',
            ['deleted_at']
        )
            ? 'AND deleted_at IS NULL'
            : '';

        $stmt = $pdo->prepare(
            "SELECT
                position_applied,
                application_status,
                applied_at
             FROM job_applications
             WHERE user_id = ?
             $where
             ORDER BY applied_at DESC
             LIMIT 1"
        );

        $stmt->execute([$userId]);

        $application =
            $stmt->fetch(PDO::FETCH_ASSOC)
            ?: null;

    } catch (Throwable $e) {

        error_log(
            'Dashboard application: ' .
            $e->getMessage()
        );
    }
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

<meta name="robots" content="noindex,nofollow">

<title>
    Dashboard | McDonald's San Pedro Bayan
</title>

<link rel="stylesheet" href="css/style.css">

<style>
/* =====================================
   ROLE-BASED DASHBOARD
===================================== */

.dh {
    color: #293b2f;
}

.dh * {
    box-sizing: border-box;
}

.dh-heading {
    margin: 24px 0 17px;
}

.dh-heading h1 {
    margin: 0 0 5px;
    font-size: 27px;
}

.dh-muted {
    color: #718176;
    font-size: 13px;
    line-height: 1.6;
}

/* STATISTICS */

.dh-stats {
    display: grid;
    grid-template-columns:
        repeat(4, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 21px;
}

.dh-stat,
.dh-panel {
    background: #fff;
    border: 1px solid #e0e9e2;
    border-radius: 13px;
    padding: 19px;
}

.dh-stat strong {
    display: block;
    font-size: 26px;
    margin-top: 8px;
    color: #55745d;
}

/* MODULE PANELS */

.dh-panel {
    margin-bottom: 16px;
}

.dh-panel h2 {
    margin: 0 0 14px;
    font-size: 17px;
}

.dh-grid {
    display: grid;
    grid-template-columns:
        repeat(3, minmax(0, 1fr));
    gap: 11px;
}

.dh-link {
    display: block;
    text-decoration: none;
    color: inherit;
    border: 1px solid #e0e9e2;
    border-radius: 10px;
    padding: 14px;
    background: #fafcf9;
    transition:
        background .15s,
        border-color .15s;
}

.dh-link:hover,
.dh-link:focus-visible {
    background: #eef5ef;
    border-color: #a7c3ae;
}

.dh-link strong {
    display: block;
    font-size: 13px;
    color: #355840;
    margin-bottom: 4px;
}

.dh-link span {
    display: block;
    font-size: 12px;
    color: #748175;
    line-height: 1.5;
}

/* APPLICATION STATUS */

.dh-chip {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 25px;
    background: #e9f1ea;
    color: #486e51;
    font-size: 12px;
    font-weight: 700;
}

.dh-note {
    padding: 14px;
    background: #f7faf7;
    border: 1px solid #e0e9e2;
    border-radius: 10px;
    line-height: 1.65;
    font-size: 13px;
}

/* LOGOUT MODAL */

.dh-dlg {
    width: min(440px, 94vw);
    padding: 22px;
    border: 1px solid #dce7de;
    border-radius: 14px;
}

.dh-dlg::backdrop {
    background: rgba(19, 34, 22, .55);
}

.dh-actions {
    display: flex;
    justify-content: flex-end;
    gap: 9px;
    flex-wrap: wrap;
    margin-top: 17px;
}

.dh-btn {
    border: 0;
    border-radius: 9px;
    padding: 10px 15px;
    background: #62846a;
    color: #fff;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
}

.dh-btn.alt {
    background: #ecf3ed;
    color: #426a4b;
}

/* RESPONSIVE */

@media (max-width: 950px) {

    .dh-stats {
        grid-template-columns:
            repeat(2, minmax(0, 1fr));
    }

    .dh-grid {
        grid-template-columns:
            repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 600px) {

    .dh-stats,
    .dh-grid {
        grid-template-columns: 1fr;
    }

    .dh-panel,
    .dh-stat {
        padding: 15px;
    }

    .dh-heading h1 {
        font-size: 23px;
    }
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <!-- SHARED SIDEBAR -->

    <?php
    require __DIR__ . '/includes/sidebar.php';
    ?>

    <main class="dashboard-main dh">

        <!-- TOPBAR -->

        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="dh-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>

        </header>

        <!-- WELCOME -->

        <div class="dh-heading">

            <h1>
                Welcome, <?= escape($name) ?>!
            </h1>

            <p class="dh-muted">
                Your <?= escape($roleLabel) ?> dashboard
                · <?= escape(date('F j, Y')) ?>
            </p>

        </div>

        <!-- QUICK STATISTICS -->

        <?php if ($metrics): ?>

            <section
                class="dh-stats"
                aria-label="Dashboard statistics"
            >

                <?php foreach ($metrics as $item): ?>

                    <div class="dh-stat">

                        <span class="dh-muted">
                            <?= escape($item['title']) ?>
                        </span>

                        <strong>
                            <?= $item['value'] === null
                                ? '—'
                                : number_format(
                                    $item['value']
                                ) ?>
                        </strong>

                    </div>

                <?php endforeach; ?>

            </section>

        <?php endif; ?>

        <!-- EMPLOYEE PROFILE NOTICE -->

        <?php if (
            $role === 'employee' &&
            $employeeId === 0
        ): ?>

            <p class="dh-note">

                Your login account is not linked
                to an employee profile yet.

                Contact HR to link your record.

            </p>

        <?php endif; ?>

        <!-- APPLICANT TRACKER -->

        <?php if ($role === 'applicant'): ?>

            <section
                class="dh-panel"
                id="application"
            >

                <h2>My Application</h2>

                <?php if ($application): ?>

                    <p>
                        <strong>Position:</strong>

                        <?= escape(
                            $application['position_applied']
                        ) ?>
                    </p>

                    <p>
                        <strong>Status:</strong>

                        <span class="dh-chip">

                            <?= escape(
                                ucwords(
                                    str_replace(
                                        '_',
                                        ' ',
                                        $application['application_status']
                                    )
                                )
                            ) ?>

                        </span>
                    </p>

                    <p>
                        <strong>Applied On:</strong>

                        <?= escape(
                            $application['applied_at']
                        ) ?>
                    </p>

                <?php else: ?>

                    <p class="dh-muted">
                        No application found for your account.
                    </p>

                <?php endif; ?>

            </section>

        <?php endif; ?>

        <!-- ROLE-BASED MODULES -->

        <?php foreach (
            $modules[$role] as $group => $links
        ): ?>

            <section class="dh-panel">

                <h2>
                    <?= escape($group) ?>
                </h2>

                <div class="dh-grid">

                    <?php foreach ($links as $link): ?>

                        <a
                            class="dh-link"
                            href="<?= escape(
                                '/mcdonalds_hr_payroll/' .
                                $link[1]
                            ) ?>"
                        >

                            <strong>
                                <?= escape($link[0]) ?> ↗
                            </strong>

                            <span>
                                <?= escape($link[2]) ?>
                            </span>

                        </a>

                    <?php endforeach; ?>

                </div>

            </section>

        <?php endforeach; ?>

        <p class="dh-muted">

            Statistics reflect current database records.

            A dash (—) means a table or query is unavailable,
            not zero.

            Each module enforces its own permissions.

        </p>

    </main>

</div>

<!-- LOGOUT MODAL -->

<dialog
    id="logoutDialog"
    class="dh-dlg"
>

    <h2>Confirm Logout</h2>

    <p class="dh-muted">
        Are you sure you want to log out?
    </p>

    <div class="dh-actions">

        <button
            type="button"
            class="dh-btn alt"
            id="cancelLogout"
        >
            Cancel
        </button>

        <form
            method="POST"
            action="logout.php"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button
                type="submit"
                class="dh-btn"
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
    )?.showModal();

});

document.getElementById(
    'cancelLogout'
)?.addEventListener('click', () => {

    document.getElementById(
        'logoutDialog'
    )?.close();

});
</script>

<?php
$widget =
    __DIR__ . '/includes/account_widget.php';

if (is_file($widget)) {
    require $widget;
}
?>

</body>
</html>
