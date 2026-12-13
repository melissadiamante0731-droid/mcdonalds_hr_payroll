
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

$navTheme = 'management';

if ($navEmployee) {
    $navTheme = 'employee';
} elseif ($navApplicant) {
    $navTheme = 'applicant';
}

$navItems = [];

$navItems[] = ['dashboard.php', 'Dashboard', '⌂'];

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
}

// HR MANAGEMENT MODULES
if ($navHR) {
    $navItems[] = ['pages/employees.php', 'Employees', '♟'];
    $navItems[] = ['pages/departments.php', 'Departments', '▦'];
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
    $navItems[] = ['pages/thirteenth_month.php', '13th Month Pay', '₱'];
}

if ($navContributions) {
    $navItems[] = [
        'pages/government_contributions.php',
        'Government Contributions',
        '₱'
    ];
}

if ($navBenefits) {
    $navItems[] = ['pages/benefits.php', 'Benefits', '✦'];
}

if ($navPerformance) {
    $navItems[] = ['pages/performance.php', 'Performance', '★'];
}

if ($navRole !== 'applicant') {
    $navItems[] = [
        'pages/payslips.php',
        $navPayroll ? 'Payslips' : 'My Payslips',
        '₱'
    ];
}

if ($navPayroll) {
    $navItems[] = ['pages/payroll_approval.php', 'Payroll Approval', '✓'];
}

if ($navPayments) {
    $navItems[] = ['pages/payroll_payments.php', 'Payroll Payments', '₱'];
}

if ($navPayroll) {
    $navItems[] = ['pages/reports.php', 'Reports', '▥'];
}

// ADMINISTRATOR MODULES
if ($navAdmin) {
    $navItems[] = ['pages/users.php', 'Users & Roles', '♙'];
    $navItems[] = ['pages/audit_logs.php', 'Audit Logs', '☷'];
    $navItems[] = ['pages/system_check.php', 'System Check', '✓'];
    $navItems[] = ['pages/end_to_end_test.php', 'End-to-End Testing', '✓'];
}

// APPLICANT MODULES
if ($navApplicant) {
    $navItems[] = ['pages/recruitment.php', 'My Application', '▤'];
}

$navIsActive = static function (
    string $path,
    string $currentPage
): bool {
    return basename($path) === $currentPage;
};
?>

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
