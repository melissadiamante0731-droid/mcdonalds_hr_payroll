
<?php
// RUN THIS SCRIPT ONCE USING THE VS CODE TERMINAL.
// For security, browser access is disabled.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Terminal only.');
}

$root = __DIR__;

$sidebarFile = $root . '/includes/sidebar.php';

$timestamp = date('Ymd_His');

// ==========================================
// SHARED SIDEBAR CODE
// ==========================================

$sidebar = <<<'SIDEBAR'
<?php

// SHARED SIDEBAR FOR ALL PAGES

$navRole = (string) ($user['role_name'] ?? '');

$navPage = basename(
    (string) ($_SERVER['SCRIPT_NAME'] ?? '')
);

$navRoot = '/mcdonalds_hr_payroll/';

$navHR = in_array(
    $navRole,
    ['administrator', 'hr_officer'],
    true
);

$navStaff = $navHR ||
    $navRole === 'employee';

$navPayroll = in_array(
    $navRole,
    [
        'administrator',
        'hr_officer',
        'payroll_officer'
    ],
    true
);

$navItems = [
    [
        'dashboard.php',
        '⌂',
        'Dashboard'
    ]
];

// EMPLOYEES
if ($navHR) {
    $navItems[] = [
        'pages/employees.php',
        '♙',
        'Employees'
    ];
}

// RECRUITMENT
if ($navHR || $navRole === 'applicant') {
    $navItems[] = [
        'pages/recruitment.php',
        '▤',
        $navRole === 'applicant'
            ? 'Job Openings'
            : 'Recruitment'
    ];
}

// ATTENDANCE, LEAVE, OVERTIME
if ($navStaff) {

    $navItems[] = [
        'pages/attendance.php',
        '◷',
        $navRole === 'employee'
            ? 'My Attendance'
            : 'Attendance'
    ];

    $navItems[] = [
        'pages/leave.php',
        '▦',
        $navRole === 'employee'
            ? 'My Leave'
            : 'Leave Management'
    ];

    $navItems[] = [
        'pages/overtime.php',
        '⏱',
        $navRole === 'employee'
            ? 'My Overtime'
            : 'Overtime'
    ];
}

// SALARY SETTINGS AND PAYROLL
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
}

// USERS AND ROLES
if ($navRole === 'administrator') {

    $navItems[] = [
        'pages/users.php',
        '⚙',
        'Users & Roles'
    ];
}

// APPLICANT
if ($navRole === 'applicant') {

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

    <?php foreach ($navItems as $navItem): ?>

        <?php
        $navPath = explode(
            '#',
            $navItem[0],
            2
        )[0];

        $navActive =
            basename($navPath) === $navPage &&
            strpos($navItem[0], '#') === false;
        ?>

        <a
            href="<?= htmlspecialchars(
                $navRoot . $navItem[0],
                ENT_QUOTES,
                'UTF-8'
            ) ?>"
            class="sidebar-item<?= $navActive ? ' active' : '' ?>"
        >

            <span class="sidebar-icon">
                <?= htmlspecialchars(
                    $navItem[1],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>
            </span>

            <span class="sidebar-text">
                <?= htmlspecialchars(
                    $navItem[2],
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

        <span class="sidebar-icon">
            ⇥
        </span>

        <span class="sidebar-text">
            Log Out
        </span>

    </button>

</aside>
SIDEBAR;

// ==========================================
// CREATE SHARED SIDEBAR
// ==========================================

if (!is_dir(dirname($sidebarFile))) {
    exit(
        "ERROR: includes folder not found.\n"
    );
}

// Back up any existing shared sidebar.

if (is_file($sidebarFile)) {

    $oldSidebar = file_get_contents(
        $sidebarFile
    );

    if (
        $oldSidebar !== $sidebar &&
        !copy(
            $sidebarFile,
            $sidebarFile . '.' . $timestamp . '.bak'
        )
    ) {
        exit(
            "ERROR: Could not back up sidebar.php.\n"
        );
    }
}

// Write shared sidebar.

if (
    file_put_contents(
        $sidebarFile,
        $sidebar
    ) === false
) {
    exit(
        "ERROR: Could not write sidebar.php.\n"
    );
}

// ==========================================
// FIND ALL PROJECT PAGES
// ==========================================

$pages = glob(
    $root . '/pages/*.php'
) ?: [];

$targets = array_merge(
    [$root . '/dashboard.php'],
    $pages
);

// Match the existing sidebar section.

$pattern = <<<'REGEX'
~<aside\b[^>]*class\s*=\s*["'][^"']*\bsidebar\b[^"']*["'][^>]*>.*?</aside\s*>~is
REGEX;

$changed = 0;

// ==========================================
// AUTOMATICALLY REPLACE SIDEBARS
// ==========================================

foreach ($targets as $file) {

    if (!is_file($file)) {
        continue;
    }

    $content = file_get_contents(
        $file
    );

    if ($content === false) {

        echo "SKIPPED: " .
            basename($file) .
            " (unreadable)\n";

        continue;
    }

    // Skip pages already updated.

    if (
        strpos(
            $content,
            'includes/sidebar.php'
        ) !== false
    ) {

        echo "ALREADY UPDATED: " .
            basename($file) .
            "\n";

        continue;
    }

    // Find the old sidebar.

    $matches = preg_match_all(
        $pattern,
        $content
    );

    if ($matches !== 1) {

        if ($matches > 1) {

            echo "SKIPPED: " .
                basename($file) .
                " (multiple sidebars)\n";
        }

        continue;
    }

    // Dashboard uses a different path
    // compared with pages/*.php.

    $fromRoot = dirname($file) === $root;

    if ($fromRoot) {

        $require =
            "<?php require __DIR__ . '/includes/sidebar.php'; ?>";

    } else {

        $require =
            "<?php require __DIR__ . '/../includes/sidebar.php'; ?>";
    }

    // Replace only sidebar HTML.

    $updated = preg_replace(
        $pattern,
        $require,
        $content,
        1
    );

    if (
        $updated === null ||
        $updated === $content
    ) {

        echo "SKIPPED: " .
            basename($file) .
            " (replacement failed)\n";

        continue;
    }

    // ======================================
    // BACK UP ORIGINAL FILE
    // ======================================

    $backup = $file .
        '.' .
        $timestamp .
        '.bak';

    if (!copy($file, $backup)) {

        echo "SKIPPED: " .
            basename($file) .
            " (backup failed)\n";

        continue;
    }

    // ======================================
    // SAVE UPDATED FILE
    // ======================================

    if (
        file_put_contents(
            $file,
            $updated
        ) === false
    ) {

        copy($backup, $file);

        echo "ERROR WRITING: " .
            basename($file) .
            "\n";

        continue;
    }

    $changed++;

    echo "UPDATED: " .
        basename($file) .
        "\n";
}

// ==========================================
// FINISHED
// ==========================================

echo "\n";
echo "Done! Updated {$changed} PHP page(s).\n";
echo "Original files were backed up as .bak files.\n";
echo "Delete fix_sidebar_once.php when finished.\n";
