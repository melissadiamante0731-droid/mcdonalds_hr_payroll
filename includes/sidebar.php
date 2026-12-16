<?php
// Role-based navigation.
// Every module must also enforce its own access rules.

$navRole = (string)($user['role_name'] ?? '');
$navPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));

$navBase = '/mcdonalds_hr_payroll/';

$navHR = in_array($navRole, [
    'administrator',
    'hr_officer'
], true);

$navEmployee = $navRole === 'employee';
$navApplicant = $navRole === 'applicant';
$navManager = $navRole === 'department_manager';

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

$navAdmin = $navRole === 'administrator';

$navPayrollFinance = in_array($navRole, [
    'administrator',
    'payroll_officer',
    'finance_officer'
], true);

$navTheme = 'management';

if ($navEmployee) {
    $navTheme = 'employee';
} elseif ($navApplicant) {
    $navTheme = 'applicant';
}

$navItems = [];

// DASHBOARD
if ($navManager) {
    $navItems[] = [
        'pages/manager_dashboard.php',
        'Dashboard',
        '⌂'
    ];
} else {
    $navItems[] = [
        'dashboard.php',
        'Dashboard',
        '⌂'
    ];
}

// DEPARTMENT MANAGER MODULES
if ($navManager) {
    $navItems[] = [
        'pages/manager_employees.php',
        'My Department Employees',
        '♟'
    ];

    $navItems[] = [
        'pages/manager_attendance.php',
        'Attendance Monitoring',
        '◷'
    ];

    $navItems[] = [
        'pages/manager_leave.php',
        'Leave Requests',
        '▦'
    ];

    $navItems[] = [
        'pages/manager_overtime.php',
        'Overtime Requests',
        '◴'
    ];

    $navItems[] = [
        'pages/performance.php',
        'Performance Evaluation',
        '★'
    ];

    $navItems[] = [
        'pages/manager_reports.php',
        'Department Reports',
        '▥'
    ];
}

// EMPLOYEE PERSONAL MODULES
if ($navEmployee) {
    $navItems[] = [
        'pages/attendance.php',
        'My Attendance',
        '◷'
    ];

    $navItems[] = [
        'pages/leave.php',
        'My Leave',
        '▦'
    ];

    $navItems[] = [
        'pages/overtime.php',
        'My Overtime',
        '◴'
    ];
}

// HR MANAGEMENT MODULES
if ($navHR) {
    $navItems[] = [
        'pages/employees.php',
        'Employees',
        '♟'
    ];

    $navItems[] = [
        'pages/departments.php',
        'Departments',
        '▦'
    ];

    $navItems[] = [
        'pages/recruitment.php',
        'Recruitment',
        '▤'
    ];

    $navItems[] = [
        'pages/attendance.php',
        'Attendance',
        '◷'
    ];

    $navItems[] = [
        'pages/leave.php',
        'Leave',
        '▦'
    ];

    $navItems[] = [
        'pages/overtime.php',
        'Overtime',
        '◴'
    ];
}

// CONSOLIDATED PAYROLL
if ($navPayrollFinance) {
    $navItems[] = [
        'pages/payroll.php',
        'Payroll',
        '₱'
    ];
}

// BENEFITS
if ($navBenefits) {
    $navItems[] = [
        'pages/benefits.php',
        'Benefits',
        '✦'
    ];
}

// PERFORMANCE
if ($navPerformance && !$navManager) {
    $navItems[] = [
        'pages/performance.php',
        'Performance',
        '★'
    ];
}

// EMPLOYEE PAYSLIPS
if ($navEmployee) {
    $navItems[] = [
        'pages/payslips.php',
        'My Payslips',
        '₱'
    ];
}

// ADMINISTRATOR MODULES
if ($navAdmin) {
    $navItems[] = [
        'pages/users.php',
        'Users & Roles',
        '♙'
    ];

    $navItems[] = [
        'pages/audit_logs.php',
        'Audit Logs',
        '☷'
    ];

    $navItems[] = [
        'pages/system_check.php',
        'System Check',
        '✓'
    ];

    $navItems[] = [
        'pages/end_to_end_test.php',
        'End-to-End Testing',
        '✓'
    ];
}

// APPLICANT MODULES
if ($navApplicant) {
    $navItems[] = [
        'pages/recruitment.php',
        'My Application',
        '▤'
    ];
}

// PAYROLL PAGES
$navPayrollPages = [
    'pay_settings.php',
    'payroll.php',
    'payslips.php',
    'payroll_approval.php',
    'government_contributions.php',
    'thirteenth_month.php',
    'payroll_payments.php',
    'reports.php'
];

$navIsActive = static function (
    string $path,
    string $currentPage
) use ($navPayrollPages): bool {

    if (
        $path === 'pages/payroll.php' &&
        in_array($currentPage, $navPayrollPages, true)
    ) {
        return true;
    }

    return basename($path) === $currentPage;
};
?>

<style>
/* McDonald's themed logout button */
#mainSidebar .logout-sidebar {
    background: #DA291C !important;
    color: #FFFFFF !important;
    border: 1px solid #DA291C !important;
    border-radius: 10px !important;
    margin: 8px 10px !important;
    width: calc(100% - 20px) !important;
    transition: background 0.2s ease, border-color 0.2s ease,
                transform 0.2s ease !important;
}

#mainSidebar .logout-sidebar .sidebar-icon,
#mainSidebar .logout-sidebar .sidebar-text {
    color: #FFFFFF !important;
}

#mainSidebar .logout-sidebar:hover {
    background: #B82016 !important;
    border-color: #B82016 !important;
    color: #FFFFFF !important;
    transform: translateY(-1px);
}

#mainSidebar .logout-sidebar:focus-visible {
    outline: 3px solid #FFC72C !important;
    outline-offset: 3px;
}
</style>

<aside class="sidebar theme-<?= escape($navTheme) ?>" id="mainSidebar">

    <div class="sidebar-brand">

        <div class="sidebar-logo" aria-label="McDonald's Golden Arches">
            <svg viewBox="0 0 100 80" xmlns="http://www.w3.org/2000/svg">
                <path
                    d="M8 72 C8 30 20 8 34 8 C45 8 49 38 50 72 C51 38 55 8 66 8 C80 8 92 30 92 72"
                    fill="none"
                    stroke="#FFC72C"
                    stroke-width="9"
                    stroke-linecap="round"
                />
            </svg>
        </div>

        <div class="sidebar-brand-text">
            <strong style="font-family: Arial, Helvetica, sans-serif !important;">
                McDonald's
            </strong>
            <span style="font-family: Arial, Helvetica, sans-serif !important;">
                HR &amp; Payroll
            </span>
        </div>

    </div>

    <button
        type="button"
        class="toggle-btn"
        id="sidebarToggle"
        aria-label="Toggle sidebar"
        title="Toggle sidebar"
    >
        <span>☰</span>
    </button>

    <nav class="sidebar-nav" aria-label="Main navigation">

        <?php foreach ($navItems as $item): ?>

            <?php
            $path = (string)$item[0];
            $label = (string)$item[1];
            $icon = (string)$item[2];
            $active = $navIsActive($path, $navPage);
            ?>

            <a
                href="<?= escape($navBase . $path) ?>"
                class="sidebar-item<?= $active ? ' active' : '' ?>"
                <?= $active ? 'aria-current="page"' : '' ?>
                title="<?= escape($label) ?>"
            >
                <span class="sidebar-icon" aria-hidden="true">
                    <?= escape($icon) ?>
                </span>

                <span class="sidebar-text">
                    <?= escape($label) ?>
                </span>
            </a>

        <?php endforeach; ?>

    </nav>

    <div class="sidebar-bottom">

        <div class="sidebar-divider"></div>

        <button
            class="sidebar-item logout-sidebar"
            id="openLogout"
            type="button"
            title="Log Out"
        >
            <span class="sidebar-icon" aria-hidden="true">⇥</span>
            <span class="sidebar-text">Log Out</span>
        </button>

    </div>

</aside>
