
<?php
require_once __DIR__ . '/includes/auth.php';

date_default_timezone_set('Asia/Manila');
header('Cache-Control: private, no-store, max-age=0');

$user = require_login();

$role = (string)($user['role_name'] ?? '');
$userId = (int)($user['id'] ?? 0);
$name = (string)($user['full_name'] ?? 'User');
$roleLabel = ucwords(str_replace('_', ' ', $role));

if ($role === 'department_manager') {
    header('Location: pages/manager_dashboard.php', true, 302);
    exit;
}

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
            ['System Check', 'pages/system_check.php', 'Diagnostics'],
            ['End-to-End Testing', 'pages/end_to_end_test.php', 'Payroll testing']
        ]
    ],

    'hr_officer' => [
        'Human Resources' => [
            ['Employees', 'pages/employees.php', 'Employee records'],
            ['Recruitment', 'pages/recruitment.php', 'Job applications'],
            ['Attendance', 'pages/attendance.php', 'Time records'],
            ['Leave', 'pages/leave.php', 'Leave requests'],
            ['Overtime', 'pages/overtime.php', 'Overtime requests'],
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
            ['Government Contributions', 'pages/government_contributions.php', 'Statutory contributions'],
            ['13th Month Pay', 'pages/thirteenth_month.php', 'Annual estimates'],
            ['Payroll Payments', 'pages/payroll_payments.php', 'Verify payments'],
            ['Reports', 'pages/reports.php', 'Payroll reports'],
            ['Benefits', 'pages/benefits.php', 'Benefit records']
        ]
    ],

    'finance_officer' => [
        'Finance' => [
            ['Payroll Payments', 'pages/payroll_payments.php', 'Payment history'],
            ['Benefits', 'pages/benefits.php', 'Employee benefits'],
            ['Payslips', 'pages/payslips.php', 'Authorized payslip view']
        ]
    ],

    'employee' => [
        'My Employee Portal' => [
            ['My Profile', 'dashboard.php#my-profile', 'Personal and employment information'],
            ['My Attendance', 'pages/attendance.php', 'View my time records'],
            ['My Leave', 'pages/leave.php', 'Submit and track leave requests'],
            ['My Overtime', 'pages/overtime.php', 'View overtime requests'],
            ['My Benefits', 'pages/benefits.php', 'View enrolled benefits'],
            ['My Performance', 'pages/performance.php', 'View reviewed evaluations'],
            ['My Payslips', 'pages/payslips.php', 'View salary history']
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

$schema = [];

try {
    $stmt = $pdo->query(
        'SELECT TABLE_NAME, COLUMN_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()'
    );

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $schema[$column['TABLE_NAME']][$column['COLUMN_NAME']] = true;
    }
} catch (Throwable $e) {
    error_log('Dashboard schema: ' . $e->getMessage());
}

function dhHas(array $schema, string $table, array $columns = []): bool {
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
    if (!dhHas($schema, $table, $required)) {
        return null;
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM `$table` WHERE $where"
        );

        $stmt->execute($params);

        return (int)$stmt->fetchColumn();

    } catch (Throwable $e) {
        error_log('Dashboard count: ' . $e->getMessage());
        return null;
    }
}

$employeeId = 0;
$employeeProfile = null;

if (
    $role === 'employee' &&
    dhHas($schema, 'employees', [
        'id',
        'user_id',
        'employee_code',
        'full_name',
        'email',
        'department_id',
        'position_id',
        'hire_date',
        'employment_type',
        'employment_status'
    ])
) {
    try {
        $hasDepartments = dhHas(
            $schema,
            'departments',
            ['id', 'department_name']
        );

        $hasPositions = dhHas(
            $schema,
            'positions',
            ['id', 'position_name']
        );

        $departmentJoin = $hasDepartments
            ? 'LEFT JOIN departments d ON d.id = e.department_id'
            : '';

        $positionJoin = $hasPositions
            ? 'LEFT JOIN positions p ON p.id = e.position_id'
            : '';

        $departmentColumn = $hasDepartments
            ? 'd.department_name'
            : 'NULL';

        $positionColumn = $hasPositions
            ? 'p.position_name'
            : 'NULL';

        $phoneColumn = dhHas($schema, 'employees', ['phone'])
            ? 'e.phone'
            : 'NULL';

        $stmt = $pdo->prepare(
            "SELECT
                e.id,
                e.employee_code,
                e.full_name,
                e.email,
                $phoneColumn AS phone,
                e.hire_date,
                e.employment_type,
                e.employment_status,
                $departmentColumn AS department_name,
                $positionColumn AS position_name
             FROM employees e
             $departmentJoin
             $positionJoin
             WHERE e.user_id = ?
             LIMIT 1"
        );

        $stmt->execute([$userId]);

        $employeeProfile = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($employeeProfile) {
            $employeeId = (int)$employeeProfile['id'];
        }

    } catch (Throwable $e) {
        error_log('Dashboard employee profile: ' . $e->getMessage());
    }
}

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

        if (dhHas($schema, 'employees', ['employment_status'])) {
            $metric(
                'Active Employees',
                'employees',
                "employment_status = 'Active'",
                [],
                ['employment_status']
            );
        }

        $metric('Draft Cutoffs', 'payroll_periods', "status = 'Draft'", [], ['status']);
        $metric('For HR Review', 'performance_evaluations', "status = 'Submitted'", [], ['status']);
        $metric('Finalized Cutoffs', 'payroll_periods', "status = 'Finalized'", [], ['status']);

        break;

    case 'hr_officer':

        if (dhHas($schema, 'employees', ['employment_status'])) {
            $metric(
                'Active Employees',
                'employees',
                "employment_status = 'Active'",
                [],
                ['employment_status']
            );
        }

        $metric('Leave Records', 'leave_requests');
        $metric('Overtime Records', 'overtime_requests');

        $metric(
            'For HR Review',
            'performance_evaluations',
            "status = 'Submitted'",
            [],
            ['status']
        );

        break;

    case 'payroll_officer':

        $metric('Draft Cutoffs', 'payroll_periods', "status = 'Draft'", [], ['status']);
        $metric('Finalized Cutoffs', 'payroll_periods', "status = 'Finalized'", [], ['status']);
        $metric('Payroll Records', 'payroll_records');

        $metric(
            'Contribution Drafts',
            'statutory_monthly_calculations',
            "status = 'Draft'",
            [],
            ['status']
        );

        break;

    case 'finance_officer':

        $metric('Finalized Cutoffs', 'payroll_periods', "status = 'Finalized'", [], ['status']);
        $metric('Paid Cutoffs', 'payroll_periods', "status = 'Paid'", [], ['status']);
        $metric('Payment Verifications', 'payroll_payment_verifications');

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
                "employee_id = ? AND status = 'Reviewed'",
                [$employeeId],
                ['employee_id', 'status']
            );
        }

        break;
}

$application = null;

if (
    $role === 'applicant' &&
    dhHas($schema, 'job_applications', [
        'user_id',
        'position_applied',
        'application_status',
        'applied_at'
    ])
) {
    try {

        $deletedCondition = dhHas($schema, 'job_applications', ['deleted_at'])
            ? 'AND deleted_at IS NULL'
            : '';

        $stmt = $pdo->prepare(
            "SELECT
                position_applied,
                application_status,
                applied_at
             FROM job_applications
             WHERE user_id = ?
             $deletedCondition
             ORDER BY applied_at DESC
             LIMIT 1"
        );

        $stmt->execute([$userId]);

        $application = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    } catch (Throwable $e) {
        error_log('Dashboard application: ' . $e->getMessage());
    }
}

$profileDepartment = $employeeProfile['department_name'] ?? 'Not assigned';
$profilePosition = $employeeProfile['position_name'] ?? 'Not assigned';
$profilePhone = $employeeProfile['phone'] ?? '';

$themeClass = 'dh-theme-management';

if ($role === 'employee') {
    $themeClass = 'dh-theme-employee';
} elseif ($role === 'applicant') {
    $themeClass = 'dh-theme-applicant';
}

$metricIcons = [
    'Active Employees' => '♟',
    'Draft Cutoffs' => '▣',
    'For HR Review' => '☷',
    'Finalized Cutoffs' => '✓',
    'Leave Records' => '▦',
    'Overtime Records' => '◷',
    'Payroll Records' => '₱',
    'Contribution Drafts' => '₱',
    'Paid Cutoffs' => '₱',
    'Payment Verifications' => '✓',
    'My Attendance Records' => '◷',
    'My Leave Requests' => '▦',
    'My Overtime Requests' => '◷',
    'Reviewed Evaluations' => '★'
];

$moduleIcons = [
    'Employees' => '♟',
    'Recruitment' => '▤',
    'Job Openings' => '▤',
    'My Application' => '▤',
    'Attendance' => '◷',
    'My Attendance' => '◷',
    'Leave' => '▦',
    'My Leave' => '▦',
    'Overtime' => '◴',
    'My Overtime' => '◴',
    'Benefits' => '✦',
    'My Benefits' => '✦',
    'Performance' => '★',
    'My Performance' => '★',
    'Payroll' => '₱',
    'Payslips' => '₱',
    'My Payslips' => '₱',
    'Salary Settings' => '⚙',
    'Reports' => '▥',
    'Users & Roles' => '♙',
    'Audit Logs' => '☷',
    'System Check' => '✓',
    'End-to-End Testing' => '✓',
    'Payroll Approval' => '✓',
    'Government Contributions' => '₱',
    '13th Month Pay' => '₱',
    'Payroll Payments' => '₱'
];
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">

    <title>Dashboard | McDonald's San Pedro Bayan</title>

    <link rel="stylesheet" href="css/style.css">

    <style>
        /* MCDONALD'S BRAND FONT */

        @font-face {
            font-family: 'McLawsuit';
            src: url('assets/fonts/mclawsui.ttf') format('truetype');
            font-weight: normal;
            font-style: normal;
            font-display: swap;
        }

        /* TOPBAR BRAND */

        .dh-topbar .dh-brand-info strong {
            font-family: 'McLawsuit', Arial, sans-serif !important;
            font-size: 21px;
            letter-spacing: 0.3px;
            font-weight: normal;
        }

        /* HERO BRAND LABEL */

        .dh-hero .dh-eyebrow {
            font-family: 'McLawsuit', Arial, sans-serif !important;
            letter-spacing: 1.2px;
        }

        /* GOLDEN ARCHES */

        .dh-arches {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 180px;
            height: 150px;
            flex-shrink: 0;
            font-size: 0;
        }

        .dh-arches svg {
            display: block;
            width: 100%;
            height: 100%;
            overflow: visible;
        }

        .dh-arches svg path {
            fill: none;
            stroke: #FFC72C;
            stroke-width: 9;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        /* FOOTER BRAND */

        .dh-footer strong {
            font-family: 'McLawsuit', Arial, sans-serif !important;
            font-weight: normal;
        }

        @media (max-width: 900px) {
            .dh-arches {
                width: 125px;
                height: 110px;
            }

            .dh-topbar .dh-brand-info strong {
                font-size: 19px;
            }
        }

        @media (max-width: 600px) {
            .dh-arches {
                width: 75px;
                height: 70px;
            }

            .dh-topbar .dh-brand-info strong {
                font-size: 17px;
            }
        }
    </style>
</head>

<body class="dashboard-page role-<?= escape($role) ?>">

<div class="dashboard-layout">

    <?php require __DIR__ . '/includes/sidebar.php'; ?>

    <main class="dashboard-main dh <?= escape($themeClass) ?>">

        <header class="topbar dh-topbar">

            <div class="dh-brand-info">
                <strong>McDonald's San Pedro Bayan</strong>
                <span>HR &amp; Payroll Management System</span>
            </div>

            <div class="dh-user-area">
                <span class="dh-user-avatar">●</span>
                <span><?= escape($roleLabel) ?></span>
            </div>

        </header>

        <section class="dh-hero">

            <div class="dh-hero-content">

                <span class="dh-eyebrow">
                    McDonald's HR &amp; Payroll System
                </span>

                <h1>Welcome, <?= escape($name) ?>!</h1>

                <p>
                    <?php if ($role === 'applicant'): ?>

                        Track your application and stay updated on your journey.

                    <?php elseif ($role === 'employee'): ?>

                        Together, we make McDonald's great!

                    <?php else: ?>

                        Manage your workforce and keep operations running smoothly.

                    <?php endif; ?>
                </p>

            </div>

            <div class="dh-arches" aria-hidden="true">
                <svg viewBox="0 0 100 80" xmlns="http://www.w3.org/2000/svg">
                    <path d="M8 72 C8 30 20 8 34 8 C45 8 49 38 50 72 C51 38 55 8 66 8 C80 8 92 30 92 72"/>
                </svg>
            </div>

        </section>

        <div class="dh-heading">

            <div>
                <h2>Dashboard Overview</h2>

                <p>
                    <?= escape($roleLabel) ?> · <?= escape(date('F j, Y')) ?>
                </p>
            </div>

            <span class="dh-date">● System Overview</span>

        </div>

        <?php if ($role === 'employee'): ?>

            <?php if ($employeeProfile): ?>

                <section class="dh-panel dh-profile" id="my-profile">

                    <div class="dh-section-heading">

                        <div>
                            <span class="dh-section-kicker">
                                PERSONAL INFORMATION
                            </span>

                            <h2>My Employee Profile</h2>
                        </div>

                        <span class="dh-employee-code">
                            <?= escape($employeeProfile['employee_code']) ?>
                        </span>

                    </div>

                    <div class="dh-profile-grid">

                        <?php

                        $profileFields = [
                            'Full Name' => $employeeProfile['full_name'],
                            'Email Address' => $employeeProfile['email'],
                            'Phone Number' => $profilePhone ?: 'Not provided',
                            'Department' => $profileDepartment ?: 'Not assigned',
                            'Position' => $profilePosition ?: 'Not assigned',
                            'Hire Date' => $employeeProfile['hire_date'],
                            'Employment Type' => $employeeProfile['employment_type'],
                            'Employment Status' => $employeeProfile['employment_status']
                        ];

                        foreach ($profileFields as $label => $value):

                        ?>

                            <div class="dh-profile-item">

                                <span><?= escape($label) ?></span>

                                <strong>
                                    <?= escape((string)$value) ?>
                                </strong>

                            </div>

                        <?php endforeach; ?>

                    </div>

                </section>

            <?php else: ?>

                <div class="dh-note">

                    <strong>Employee profile not linked.</strong>

                    <p>
                        Please contact HR or the Administrator to link your account to an employee record.
                    </p>

                </div>

            <?php endif; ?>

        <?php endif; ?>

        <?php if ($metrics): ?>

            <section class="dh-stats" aria-label="Dashboard statistics">

                <?php foreach ($metrics as $index => $item): ?>

                    <article class="dh-stat dh-stat-<?= $index % 4 ?>">

                        <div class="dh-stat-icon">
                            <?= escape($metricIcons[$item['title']] ?? '●') ?>
                        </div>

                        <div class="dh-stat-content">

                            <span><?= escape($item['title']) ?></span>

                            <strong>
                                <?= $item['value'] === null
                                    ? '—'
                                    : number_format($item['value']) ?>
                            </strong>

                            <small>Current records</small>

                        </div>

                    </article>

                <?php endforeach; ?>

            </section>

        <?php endif; ?>

        <?php if ($role === 'employee' && $employeeId === 0): ?>

            <div class="dh-note">

                Your employee account is not yet linked to an employee profile.
                Some personal records may not be available until HR completes the linking process.

            </div>

        <?php endif; ?>

        <?php if ($role === 'applicant'): ?>

            <section class="dh-panel dh-application" id="application">

                <div class="dh-section-heading">

                    <div>
                        <span class="dh-section-kicker">RECRUITMENT</span>
                        <h2>My Application</h2>
                    </div>

                    <span class="dh-status-label">
                        <?= $application ? 'APPLICATION FOUND' : 'NO APPLICATION' ?>
                    </span>

                </div>

                <?php if ($application): ?>

                    <div class="dh-application-details">

                        <div>
                            <span>Position Applied</span>

                            <strong>
                                <?= escape($application['position_applied']) ?>
                            </strong>
                        </div>

                        <div>
                            <span>Application Status</span>

                            <strong class="dh-application-status">
                                <?= escape(
                                    ucwords(
                                        str_replace(
                                            '_',
                                            ' ',
                                            $application['application_status']
                                        )
                                    )
                                ) ?>
                            </strong>
                        </div>

                        <div>
                            <span>Date Submitted</span>

                            <strong>
                                <?= escape($application['applied_at']) ?>
                            </strong>
                        </div>

                    </div>

                    <a class="dh-primary-link" href="pages/recruitment.php">
                        View Recruitment ↗
                    </a>

                <?php else: ?>

                    <p class="dh-muted">
                        No application found for your account.
                    </p>

                    <a class="dh-primary-link" href="pages/recruitment.php">
                        Explore Job Openings ↗
                    </a>

                <?php endif; ?>

            </section>

        <?php endif; ?>

        <?php foreach ($modules[$role] as $group => $links): ?>

            <section class="dh-panel dh-module-section">

                <div class="dh-section-heading">

                    <div>
                        <span class="dh-section-kicker">
                            MANAGEMENT MODULES
                        </span>

                        <h2><?= escape($group) ?></h2>
                    </div>

                    <span class="dh-module-count">
                        <?= count($links) ?> Modules
                    </span>

                </div>

                <div class="dh-grid">

                    <?php foreach ($links as $index => $link): ?>

                        <a class="dh-link" href="<?= escape($link[1]) ?>">

                            <div class="dh-link-icon">
                                <?= escape($moduleIcons[$link[0]] ?? '●') ?>
                            </div>

                            <div class="dh-link-content">

                                <strong>
                                    <?= escape($link[0]) ?>
                                </strong>

                                <span>
                                    <?= escape($link[2]) ?>
                                </span>

                            </div>

                            <span class="dh-link-arrow">↗</span>

                        </a>

                    <?php endforeach; ?>

                </div>

            </section>

        <?php endforeach; ?>

        <footer class="dh-footer">

            <strong>
                McDonald's HR &amp; Payroll Management System
            </strong>

            <span>
                Dashboard statistics reflect available database records.
                A dash (—) indicates unavailable data.
            </span>

        </footer>

    </main>

</div>

<dialog id="logoutDialog" class="dh-dlg">

    <h2>Confirm Logout</h2>

    <p>Are you sure you want to log out?</p>

    <div class="dh-actions">

        <button
            type="button"
            class="dh-btn alt"
            id="cancelLogout"
        >
            Cancel
        </button>

        <form method="POST" action="logout.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button class="dh-btn" type="submit">
                Log Out
            </button>

        </form>

    </div>

</dialog>

<script>
document.getElementById('sidebarToggle')?.addEventListener('click', function () {
    document.body.classList.toggle('collapsed');
});

document.getElementById('openLogout')?.addEventListener('click', function () {
    document.getElementById('logoutDialog')?.showModal();
});

document.getElementById('cancelLogout')?.addEventListener('click', function () {
    document.getElementById('logoutDialog')?.close();
});

document.getElementById('logoutDialog')?.addEventListener('click', function (event) {
    if (event.target === this) {
        this.close();
    }
});
</script>

<?php
$widget = __DIR__ . '/includes/account_widget.php';

if (is_file($widget)) {
    require $widget;
}
?>

</body>
</html>
