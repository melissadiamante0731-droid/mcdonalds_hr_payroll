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
html body #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar {
    display: flex !important;
    align-items: center !important;
    justify-content: flex-start !important;
    gap: 14px !important;
    width: 100% !important;
    min-height: 47px !important;
    margin: 0 !important;
    padding: 11px 12px !important;
    background: #DA291C !important;
    background-color: #DA291C !important;
    border: 1px solid #DA291C !important;
    border-radius: 9px !important;
    color: #FFFFFF !important;
    font-family: Arial, Helvetica, sans-serif !important;
    font-size: 15px !important;
    font-weight: bold !important;
    text-align: left !important;
    text-decoration: none !important;
    box-shadow: 0 3px 8px rgba(218, 41, 28, .20) !important;
    cursor: pointer !important;
    transition:
        background .2s ease,
        background-color .2s ease,
        border-color .2s ease,
        box-shadow .2s ease,
        transform .2s ease !important;
}

html body #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar .sidebar-icon {
    display: inline-block !important;
    width: 26px !important;
    flex-shrink: 0 !important;
    color: #FFFFFF !important;
    font-size: 21px !important;
    text-align: center !important;
}

html body #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar .sidebar-text {
    display: inline-block !important;
    color: #FFFFFF !important;
    font-weight: bold !important;
}

html body #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar:hover {
    background: #B82016 !important;
    background-color: #B82016 !important;
    border-color: #FFC72C !important;
    color: #FFFFFF !important;
    box-shadow: 0 4px 11px rgba(181, 31, 22, .25) !important;
    transform: translateY(-1px) !important;
}

html body #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar:hover .sidebar-icon,
html body #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar:hover .sidebar-text {
    color: #FFFFFF !important;
}

html body #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar:active {
    background: #B82016 !important;
    background-color: #B82016 !important;
    border-color: #B82016 !important;
    color: #FFFFFF !important;
    transform: translateY(0) !important;
}

html body #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar:focus-visible {
    outline: 3px solid #FFC72C !important;
    outline-offset: 3px !important;
}

html body .collapsed #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar {
    justify-content: center !important;
    padding: 11px 5px !important;
}

html body .collapsed #mainSidebar .sidebar-bottom button#openLogout.logout-sidebar .sidebar-text {
    display: none !important;
}

/* LOGOUT CONFIRMATION DIALOG */
.logout-confirm-overlay {
    display: none;
    position: fixed;
    inset: 0;
    z-index: 99999;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(0, 0, 0, .60);
}

.logout-confirm-overlay.show {
    display: flex;
}

.logout-confirm-dialog {
    width: 100%;
    max-width: 400px;
    padding: 28px;
    border-radius: 14px;
    background: #FFFFFF;
    box-shadow: 0 15px 45px rgba(0, 0, 0, .25);
    text-align: center;
    font-family: Arial, Helvetica, sans-serif;
}

.logout-confirm-icon {
    width: 58px;
    height: 58px;
    margin: 0 auto 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: #FCEAE8;
    color: #DA291C;
    font-size: 30px;
}

.logout-confirm-dialog h2 {
    margin: 0 0 10px;
    color: #252525;
    font-size: 21px;
}

.logout-confirm-dialog p {
    margin: 0 0 24px;
    color: #64748B;
    font-size: 14px;
    line-height: 1.6;
}

.logout-confirm-actions {
    display: flex;
    gap: 10px;
}

.logout-confirm-actions button {
    flex: 1;
    min-height: 42px;
    border: 0;
    border-radius: 8px;
    font-size: 14px;
    font-weight: bold;
    cursor: pointer;
}

.logout-cancel-btn {
    background: #94A3B8;
    color: #FFFFFF;
}

.logout-confirm-btn {
    background: #DA291C;
    color: #FFFFFF;
}

.logout-cancel-btn:hover {
    background: #64748B;
}

.logout-confirm-btn:hover {
    background: #B51F16;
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

<!-- LOGOUT CONFIRMATION -->
<div
    class="logout-confirm-overlay"
    id="logoutConfirmOverlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="logoutConfirmTitle"
    aria-describedby="logoutConfirmMessage"
>
    <div class="logout-confirm-dialog">

        <div class="logout-confirm-icon" aria-hidden="true">⇥</div>

        <h2 id="logoutConfirmTitle">Confirm Logout</h2>

        <p id="logoutConfirmMessage">
            Are you sure you want to log out of your account?
        </p>

        <!-- FIXED LOGOUT DESTINATION -->
        <form action="/mcdonalds_hr_payroll/logout.php" method="POST">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <div class="logout-confirm-actions">
                <button
                    type="button"
                    class="logout-cancel-btn"
                    id="cancelLogout"
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="logout-confirm-btn"
                >
                    Yes, Log Out
                </button>
            </div>
        </form>

    </div>
</div>

<script>
(function () {
    const openButton = document.getElementById('openLogout');
    const overlay = document.getElementById('logoutConfirmOverlay');
    const cancelButton = document.getElementById('cancelLogout');

    if (!openButton || !overlay || !cancelButton) {
        return;
    }

    function openLogoutDialog() {
        overlay.classList.add('show');
        cancelButton.focus();
    }

    function closeLogoutDialog() {
        overlay.classList.remove('show');
        openButton.focus();
    }

    openButton.addEventListener('click', openLogoutDialog);
    cancelButton.addEventListener('click', closeLogoutDialog);

    overlay.addEventListener('click', function (event) {
        if (event.target === overlay) {
            closeLogoutDialog();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && overlay.classList.contains('show')) {
            closeLogoutDialog();
        }
    });
})();
</script>