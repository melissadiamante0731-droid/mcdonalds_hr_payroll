
<?php
// Role-based navigation.
// Every module must also enforce its own access rules.

$navRole = (string)($user['role_name'] ?? '');
$navPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));

$navBase = '/mcdonalds_hr_payroll/';

// ROLE ACCESS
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

$navAdmin = $navRole === 'administrator';

// THEME
$navTheme = 'management';

if ($navEmployee) {
    $navTheme = 'employee';
} elseif ($navApplicant) {
    $navTheme = 'applicant';
}

// NAVIGATION ITEMS
$navItems = [];

// Dashboard
$navItems[] = [
    'dashboard.php',
    'Dashboard',
    '⌂'
];

// HR MODULES
if ($navHR) {
    $navItems[] = ['pages/employees.php', 'Employees', '♟'];
    $navItems[] = ['pages/recruitment.php', 'Recruitment', '▤'];
    $navItems[] = ['pages/attendance.php', 'Attendance', '◷'];
    $navItems[] = ['pages/leave.php', 'Leave', '▦'];
    $navItems[] = ['pages/overtime.php', 'Overtime', '◴'];
}

// PAYROLL MODULES
if ($navRole === 'administrator' || $navRole === 'payroll_officer') {
    $navItems[] = ['pages/pay_settings.php', 'Salary Settings', '⚙'];
}

if ($navPayroll) {
    $navItems[] = ['pages/payroll.php', 'Payroll', '₱'];
}

if ($navContributions) {
    $navItems[] = [
        'pages/government_contributions.php',
        'Government Contributions',
        '₱'
    ];
}

if ($navPayroll) {
    $navItems[] = [
        'pages/thirteenth_month.php',
        '13th Month Pay',
        '₱'
    ];
}

if ($navBenefits) {
    $navItems[] = ['pages/benefits.php', 'Benefits', '✦'];
}

if ($navPerformance) {
    $navItems[] = ['pages/performance.php', 'Performance', '★'];
}

// PAYSLIPS
if ($navRole !== 'applicant') {
    $navItems[] = [
        'pages/payslips.php',
        $navPayroll ? 'Payslips' : 'My Payslips',
        '₱'
    ];
}

// PAYROLL APPROVAL
if ($navPayroll) {
    $navItems[] = [
        'pages/payroll_approval.php',
        'Payroll Approval',
        '✓'
    ];
}

// PAYROLL PAYMENTS
if ($navPayments) {
    $navItems[] = [
        'pages/payroll_payments.php',
        'Payroll Payments',
        '₱'
    ];
}

// REPORTS
if ($navPayroll) {
    $navItems[] = ['pages/reports.php', 'Reports', '▥'];
}

// ADMINISTRATION
if ($navAdmin) {
    $navItems[] = ['pages/users.php', 'Users & Roles', '♙'];
    $navItems[] = ['pages/audit_logs.php', 'Audit Logs', '☷'];
    $navItems[] = ['pages/system_check.php', 'System Check', '✓'];
    $navItems[] = [
        'pages/end_to_end_test.php',
        'End-to-End Testing',
        '✓'
    ];
}

// APPLICANT
if ($navApplicant) {
    $navItems[] = [
        'pages/recruitment.php',
        'My Application',
        '▤'
    ];
}

// ACTIVE PAGE CHECK
$navIsActive = static function (
    string $path,
    string $currentPage
): bool {
    $targetPage = basename($path);

    return $targetPage === $currentPage;
};
?>

<aside class="sidebar theme-<?= escape($navTheme) ?>" id="mainSidebar">

    <!-- SIDEBAR BRAND -->
    <div class="sidebar-brand">

        <div class="sidebar-logo">
            M
        </div>

        <div class="sidebar-brand-text">
            <strong>McDonald's</strong>
            <span>HR &amp; Payroll</span>
        </div>

    </div>

    <!-- SIDEBAR TOGGLE -->
    <button
        type="button"
        class="toggle-btn"
        id="sidebarToggle"
        aria-label="Toggle sidebar"
        title="Toggle sidebar"
    >
        <span>☰</span>
    </button>

    <!-- NAVIGATION -->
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

    <!-- SIDEBAR BOTTOM -->
    <div class="sidebar-bottom">

        <div class="sidebar-divider"></div>

        <!-- SAME LOGOUT BUTTON FOR ALL ROLES -->
        <button
            class="sidebar-item logout-sidebar"
            id="openLogout"
            type="button"
            title="Log Out"
        >

            <span class="sidebar-icon" aria-hidden="true">
                ⇥
            </span>

            <span class="sidebar-text">
                Log Out
            </span>

        </button>

    </div>

</aside>
