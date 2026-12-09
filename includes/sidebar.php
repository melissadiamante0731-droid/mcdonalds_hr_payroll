
<?php
// Role-based navigation.
// Every module must also enforce its own access rules.

$navRole = (string)($user['role_name'] ?? '');
$navPage = basename(
    (string)($_SERVER['SCRIPT_NAME'] ?? '')
);

$navBase = '/mcdonalds_hr_payroll/';

$navHR = in_array($navRole, [
    'administrator',
    'hr_officer'
], true);

$navPayroll = in_array($navRole, [
    'administrator',
    'hr_officer',
    'payroll_officer'
], true);

$navContributions = in_array($navRole, [
    'administrator',
    'payroll_officer'
], true);

$navPayments = in_array($navRole, [
    'administrator',
    'payroll_officer',
    'hr_officer',
    'finance_officer'
], true);

$navEmployee = $navRole === 'employee';
$navApplicant = $navRole === 'applicant';

$navBenefits = in_array($navRole, [
    'administrator',
    'hr_officer',
    'payroll_officer',
    'finance_officer',
    'department_manager',
    'employee'
], true);

$navPerformance = in_array($navRole, [
    'administrator',
    'hr_officer',
    'department_manager',
    'employee'
], true);

$navItems = [
    ['dashboard.php', '⌂', 'Dashboard']
];

// HR MANAGEMENT

if ($navHR) {
    $navItems[] = [
        'pages/employees.php',
        '♙',
        'Employees'
    ];
}

// RECRUITMENT

if ($navHR || $navApplicant) {
    $navItems[] = [
        'pages/recruitment.php',
        '▤',
        $navApplicant
            ? 'Job Openings'
            : 'Recruitment'
    ];
}

// ATTENDANCE, LEAVE, OVERTIME

if ($navHR || $navEmployee) {
    $navItems[] = [
        'pages/attendance.php',
        '◷',
        $navEmployee
            ? 'My Attendance'
            : 'Attendance'
    ];

    $navItems[] = [
        'pages/leave.php',
        '▦',
        $navEmployee
            ? 'My Leave'
            : 'Leave Management'
    ];

    $navItems[] = [
        'pages/overtime.php',
        '⏱',
        $navEmployee
            ? 'My Overtime'
            : 'Overtime'
    ];
}

// PAYROLL

if ($navPayroll) {
    $navItems[] = [
        'pages/pay_settings.php',
        '₱',
        'Salary Settings'
    ];

    $navItems[] = [
        'pages/payroll.php',
        '▤',
        'Payroll'
    ];

    $navItems[] = [
        'pages/thirteenth_month.php',
        '₱',
        '13th Month Pay'
    ];
}

// GOVERNMENT CONTRIBUTIONS

if ($navContributions) {
    $navItems[] = [
        'pages/government_contributions.php',
        '₱',
        'Government Contributions'
    ];
}

// BENEFITS

if ($navBenefits) {
    $navItems[] = [
        'pages/benefits.php',
        '✚',
        ($navEmployee ||
         $navRole === 'department_manager')
            ? 'My Benefits'
            : 'Employee Benefits'
    ];
}

// PERFORMANCE

if ($navPerformance) {
    $navItems[] = [
        'pages/performance.php',
        '★',
        $navEmployee
            ? 'My Performance'
            : 'Performance Evaluation'
    ];
}

// PAYSLIPS

if (!$navApplicant) {
    $navItems[] = [
        'pages/payslips.php',
        '▣',
        $navPayroll
            ? 'Payslip & Review'
            : 'My Payslips'
    ];
}

// APPROVAL

if ($navPayroll) {
    $navItems[] = [
        'pages/payroll_approval.php',
        '✓',
        'Payroll Approval'
    ];
}

// PAYMENT MANAGEMENT

if ($navPayments) {
    $navItems[] = [
        'pages/payroll_payments.php',
        '₱',
        'Payroll Payments'
    ];
}

// REPORTS

if ($navPayroll) {
    $navItems[] = [
        'pages/reports.php',
        '▥',
        'Reports & History'
    ];
}

// ADMINISTRATOR

if ($navRole === 'administrator') {
    $navItems[] = [
        'pages/users.php',
        '⚙',
        'Users & Roles'
    ];

    $navItems[] = [
        'pages/audit_logs.php',
        '◷',
        'Audit Logs'
    ];

    $navItems[] = [
        'pages/system_check.php',
        '✓',
        'System Check'
    ];

    // STEP 17 — NEW

    $navItems[] = [
        'pages/end_to_end_test.php',
        '▣',
        'End-to-End Testing'
    ];
}

// APPLICANT

if ($navApplicant) {
    $navItems[] = [
        'dashboard.php#application',
        '▣',
        'My Application'
    ];
}
?>

<aside class="sidebar">

    <button
        class="toggle-btn"
        id="sidebarToggle"
        type="button"
        aria-label="Toggle sidebar"
    >
        ☰
    </button>

    <div class="sidebar-brand">
        HR &amp; Payroll
    </div>

    <?php foreach ($navItems as $item): ?>

        <?php
        $path = explode(
            '#',
            $item[0],
            2
        )[0];

        $active =
            basename($path) === $navPage &&
            strpos($item[0], '#') === false;
        ?>

        <a
            href="<?= htmlspecialchars(
                $navBase . $item[0],
                ENT_QUOTES,
                'UTF-8'
            ) ?>"
            class="sidebar-item<?= $active
                ? ' active'
                : '' ?>"
        >

            <span class="sidebar-icon">
                <?= htmlspecialchars(
                    $item[1],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>
            </span>

            <span class="sidebar-text">
                <?= htmlspecialchars(
                    $item[2],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>
            </span>

        </a>

    <?php endforeach; ?>

    <button
        class="sidebar-item"
        id="openLogout"
        type="button"
    >

        <span class="sidebar-icon">⇥</span>

        <span class="sidebar-text">
            Log Out
        </span>

    </button>

</aside>
