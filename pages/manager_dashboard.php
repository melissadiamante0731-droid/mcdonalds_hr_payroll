<?php
require_once __DIR__ . '/../includes/auth.php';

global $pdo;

date_default_timezone_set('Asia/Manila');
header('Cache-Control: private, no-store, max-age=0');

$user = require_login();

if (($user['role_name'] ?? '') !== 'department_manager') {
    http_response_code(403);
    exit('Access denied. Department Manager only.');
}

$userId = (int) $user['id'];
$today = date('Y-m-d');

$team = [];
$notice = '';

$stats = [
    'team' => null,
    'shifts' => null,
    'draft' => null,
    'submitted' => null,
    'reviewed' => null,
    'revision' => null
];

$departmentId = (int) ($user['department_id'] ?? 0);
$departmentName = trim((string) ($user['department_name'] ?? ''));
$ownEmployeeId = null;

if ($departmentId <= 0) {
    $departmentName = 'Not Assigned';
    $notice = 'No department has been assigned to your account. Please ask the Administrator to assign your department under Users & Roles.';
} else {
    if ($departmentName === '') {
        $departmentName = 'Assigned Department';
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT id
             FROM employees
             WHERE user_id = ?
               AND deleted_at IS NULL
             LIMIT 1'
        );

        $stmt->execute([$userId]);
        $ownEmployeeId = $stmt->fetchColumn();

        if ($ownEmployeeId !== false) {
            $ownEmployeeId = (int) $ownEmployeeId;
        } else {
            $ownEmployeeId = null;
        }

        $excludeOwn = $ownEmployeeId !== null
            ? ' AND e.id <> ? '
            : '';

        // ACTIVE TEAM MEMBERS
        $sql = "
            SELECT COUNT(*)
            FROM employees e
            WHERE e.department_id = ?
              AND e.deleted_at IS NULL
              AND e.employment_status = 'Active'
              $excludeOwn
        ";

        $params = [$departmentId];

        if ($ownEmployeeId !== null) {
            $params[] = $ownEmployeeId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $stats['team'] = (int) $stmt->fetchColumn();

        // TODAY'S SHIFTS
        $sql = "
            SELECT COUNT(*)
            FROM employee_shifts s
            INNER JOIN employees e
                ON e.id = s.employee_id
            WHERE e.department_id = ?
              AND e.deleted_at IS NULL
              AND e.employment_status = 'Active'
              AND s.shift_date = ?
              $excludeOwn
        ";

        $params = [$departmentId, $today];

        if ($ownEmployeeId !== null) {
            $params[] = $ownEmployeeId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $stats['shifts'] = (int) $stmt->fetchColumn();

        // PERFORMANCE STATUS
        $sql = "
            SELECT
                pe.status,
                COUNT(*) AS total
            FROM performance_evaluations pe
            INNER JOIN employees e
                ON e.id = pe.employee_id
            WHERE pe.evaluator_user_id = ?
              AND e.department_id = ?
              AND e.deleted_at IS NULL
              AND e.employment_status = 'Active'
              $excludeOwn
            GROUP BY pe.status
        ";

        $params = [$userId, $departmentId];

        if ($ownEmployeeId !== null) {
            $params[] = $ownEmployeeId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $stats['draft'] = 0;
        $stats['submitted'] = 0;
        $stats['reviewed'] = 0;
        $stats['revision'] = 0;

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $count = (int) $item['total'];

            switch ($item['status']) {
                case 'Draft':
                    $stats['draft'] = $count;
                    break;

                case 'Submitted':
                    $stats['submitted'] = $count;
                    break;

                case 'Reviewed':
                    $stats['reviewed'] = $count;
                    break;

                case 'Needs Revision':
                    $stats['revision'] = $count;
                    break;
            }
        }

        // TEAM DIRECTORY
        $sql = "
            SELECT
                e.employee_code,
                e.full_name,
                p.position_name,
                pe.status AS latest_status,
                pe.evaluation_date,
                pe.average_rating
            FROM employees e
            LEFT JOIN positions p
                ON p.id = e.position_id
            LEFT JOIN performance_evaluations pe
                ON pe.id = (
                    SELECT x.id
                    FROM performance_evaluations x
                    WHERE x.employee_id = e.id
                      AND x.evaluator_user_id = ?
                    ORDER BY
                        x.evaluation_date DESC,
                        x.id DESC
                    LIMIT 1
                )
            WHERE e.department_id = ?
              AND e.deleted_at IS NULL
              AND e.employment_status = 'Active'
              $excludeOwn
            ORDER BY e.full_name
            LIMIT 100
        ";

        $params = [$userId, $departmentId];

        if ($ownEmployeeId !== null) {
            $params[] = $ownEmployeeId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $team = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (Throwable $e) {
        error_log('Department Manager Dashboard: ' . $e->getMessage());

        $notice = 'Unable to load department information. Please check the department assignment and required database tables.';
        $team = [];

        $stats = [
            'team' => null,
            'shifts' => null,
            'draft' => null,
            'submitted' => null,
            'reviewed' => null,
            'revision' => null
        ];
    }
}

function mgrValue(?int $number): string
{
    return $number === null ? '—' : number_format($number);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">

    <title>Department Manager Dashboard | HR &amp; Payroll</title>

    <link rel="stylesheet" href="../css/style.css">

    <style>
        .mgr {
            --mgr-primary: #DA291C;
            --mgr-primary-dark: #B51F16;
            --mgr-primary-light: #FCEAE8;
            --mgr-charcoal: #292929;
            --mgr-text: #333333;
            --mgr-muted: #777777;
            --mgr-border: #E8E8E8;
            --mgr-background: #F7F7F7;
            --mgr-white: #FFFFFF;

            color: var(--mgr-text);
            min-width: 0;
        }

        .mgr * {
            box-sizing: border-box;
        }

        /* TOPBAR CONTAINER */
        .mgr .topbar {
            width: 100%;
            min-width: 0;
            display: flex !important;
            flex-direction: row !important;
            align-items: center !important;
            justify-content: space-between !important;
            gap: 20px;
            position: relative;
        }

        .mgr-topbar-brand {
            min-width: 0;
            flex: 1 1 auto;
        }

        .mgr-topbar-brand strong {
            display: block;
            font-family: Arial, Helvetica, sans-serif !important;
            font-size: 21px;
            font-weight: 700;
            letter-spacing: 0.3px;
            color: inherit;
        }

        .mgr-topbar-brand .mgr-muted {
            margin-top: 4px;
        }

        /* ROLE AND ACCOUNT CONTROLS ON THE RIGHT */
        .mgr-user-area {
            display: flex !important;
            flex: 0 0 auto;
            flex-direction: row !important;
            align-items: center !important;
            justify-content: flex-end !important;
            gap: 18px;
            margin-left: auto;
            min-width: max-content;
        }

        .mgr-user-role {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #FFFFFF;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
            margin-right: 4px;
        }

        .mgr .topbar .account-inline-controls {
            position: relative !important;
            inset: auto !important;
            display: inline-flex !important;
            flex: 0 0 auto;
            flex-direction: row !important;
            align-items: center !important;
            justify-content: flex-end !important;
            gap: 10px;
            width: auto !important;
            height: auto !important;
            margin: 0 !important;
            padding: 0 !important;
            transform: none !important;
            z-index: 1000;
        }

        .mgr .topbar .notification-wrapper,
        .mgr .topbar .notification-bell-trigger,
        .mgr .topbar .account-top-trigger {
            flex-shrink: 0;
        }

        /* DASHBOARD CONTENT */
        .mgr-header {
            margin: 24px 0 18px;
        }

        .mgr-header h1 {
            font-size: 27px;
            font-weight: 800;
            color: var(--mgr-charcoal);
            margin: 0 0 7px;
        }

        .mgr-muted {
            font-size: 13px;
            color: var(--mgr-muted);
            line-height: 1.6;
        }

        .mgr-chip {
            display: inline-block;
            padding: 8px 13px;
            border-radius: 99px;
            background: var(--mgr-primary-light);
            color: var(--mgr-primary-dark);
            border: 1px solid #F3D0CC;
            font-weight: 700;
            font-size: 12px;
            margin-top: 12px;
        }

        .mgr-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 17px;
        }

        .mgr-card {
            background: var(--mgr-white);
            border: 1px solid var(--mgr-border);
            border-radius: 13px;
            padding: 18px;
            margin-bottom: 15px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.025);
        }

        .mgr-grid .mgr-card {
            margin-bottom: 0;
            border-top: 3px solid var(--mgr-primary);
        }

        .mgr-number {
            display: block;
            font-size: 27px;
            font-weight: 800;
            color: var(--mgr-primary);
            margin-top: 7px;
        }

        .mgr-card h2 {
            font-size: 17px;
            font-weight: 800;
            color: var(--mgr-charcoal);
            margin: 0 0 12px;
        }

        .mgr-alert {
            background: #FFF4E6;
            color: #795D35;
            border: 1px solid #EFDEC3;
            padding: 13px 15px;
            border-radius: 9px;
            font-size: 13px;
            margin-bottom: 15px;
            line-height: 1.6;
        }

        .mgr-actions {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
        }

        .mgr-link {
            display: block;
            padding: 16px;
            border-radius: 10px;
            border: 1px solid var(--mgr-border);
            background: #FAFAFA;
            color: var(--mgr-charcoal);
            text-decoration: none;
            transition: background .2s ease, border-color .2s ease, transform .2s ease;
        }

        .mgr-link:hover,
        .mgr-link:focus-visible {
            background: var(--mgr-primary-light);
            border-color: var(--mgr-primary);
            transform: translateY(-2px);
            outline: none;
        }

        .mgr-link strong {
            display: block;
            margin-bottom: 5px;
            font-size: 13px;
            font-weight: 800;
            color: var(--mgr-primary-dark);
        }

        .mgr-link small {
            font-size: 12px;
            color: var(--mgr-muted);
            line-height: 1.5;
        }

        .mgr-scroll {
            overflow-x: auto;
        }

        .mgr-table {
            width: 100%;
            min-width: 650px;
            border-collapse: collapse;
        }

        .mgr-table th,
        .mgr-table td {
            padding: 12px 10px;
            text-align: left;
            border-bottom: 1px solid #EEEEEE;
            font-size: 12.5px;
            vertical-align: middle;
        }

        .mgr-table th {
            background: #F7F7F7;
            color: var(--mgr-charcoal);
            font-weight: 800;
        }

        .mgr-table tbody tr:hover {
            background: #FFF9F8;
        }

        .mgr-table td strong {
            color: var(--mgr-charcoal);
        }

        .mgr-tag {
            display: inline-block;
            background: var(--mgr-primary-light);
            color: var(--mgr-primary-dark);
            border: 1px solid #F3D0CC;
            border-radius: 30px;
            font-size: 11px;
            font-weight: 700;
            padding: 5px 9px;
        }

        /* LOGOUT DIALOG */
        .mgr-dialog {
            width: min(440px, 94vw);
            padding: 23px;
            border-radius: 14px;
            border: 1px solid var(--mgr-border);
            color: #333333;
            background: #FFFFFF;
        }

        .mgr-dialog h2 {
            color: var(--mgr-charcoal);
        }

        .mgr-dialog::backdrop {
            background: rgba(0, 0, 0, .56);
        }

        .mgr-buttons {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 9px;
            margin-top: 17px;
        }

        .mgr-buttons form {
            display: inline-flex !important;
            align-items: center;
            justify-content: center;
            margin: 0 !important;
            padding: 0 !important;
        }

        .mgr-btn {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            min-width: 100px;
            min-height: 40px;
            padding: 10px 18px !important;
            background: var(--mgr-primary) !important;
            color: #FFFFFF !important;
            border: 1px solid var(--mgr-primary) !important;
            border-radius: 9px;
            font-family: inherit !important;
            font-size: 13px !important;
            font-weight: 700 !important;
            line-height: 1.4 !important;
            text-align: center !important;
            text-indent: 0 !important;
            text-transform: none !important;
            letter-spacing: normal !important;
            white-space: nowrap !important;
            visibility: visible !important;
            opacity: 1 !important;
            cursor: pointer;
            appearance: none;
            -webkit-appearance: none;
            transition: background .2s ease;
        }

        .mgr-btn:hover {
            background: var(--mgr-primary-dark) !important;
            border-color: var(--mgr-primary-dark) !important;
            color: #FFFFFF !important;
        }

        .mgr-btn.alt {
            background: #EEEEEE !important;
            color: var(--mgr-charcoal) !important;
            border-color: #DDDDDD !important;
        }

        .mgr-btn.alt:hover {
            background: #DDDDDD !important;
            color: var(--mgr-charcoal) !important;
        }

        .mgr-btn[type="submit"] {
            min-width: 110px !important;
            color: #FFFFFF !important;
            background: #DA291C !important;
            border-color: #DA291C !important;
        }

        .mgr-btn[type="submit"]:hover {
            background: #B51F16 !important;
            border-color: #B51F16 !important;
            color: #FFFFFF !important;
        }

        .mgr-btn[type="submit"]::before,
        .mgr-btn[type="submit"]::after {
            content: none !important;
            display: none !important;
        }

        /* RESPONSIVE */
        @media (max-width: 800px) {
            .mgr-grid,
            .mgr-actions {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 650px) {
            .mgr .topbar {
                flex-wrap: wrap !important;
            }

            .mgr-topbar-brand {
                flex: 1 1 100%;
            }

            .mgr-user-area {
                width: 100%;
                justify-content: flex-end !important;
                gap: 12px;
            }
        }

        @media (max-width: 570px) {
            .mgr-grid,
            .mgr-actions {
                grid-template-columns: 1fr;
            }

            .mgr-header h1 {
                font-size: 23px;
            }

            .mgr-card {
                padding: 15px;
            }

            .mgr-number {
                font-size: 25px;
            }

            .mgr-buttons {
                flex-wrap: wrap;
            }

            .mgr-topbar-brand strong {
                font-size: 18px;
            }
        }
    </style>
</head>

<body class="dashboard-page role-department_manager">

<div class="dashboard-layout">

    <?php require __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="dashboard-main mgr">

        <header class="topbar">

            <div class="mgr-topbar-brand">
                <strong>McDonald's San Pedro Bayan</strong>
                <div class="mgr-muted">HR &amp; Payroll Management System</div>
            </div>

            <div class="mgr-user-area">
                <span class="mgr-user-role">Department Manager</span>
                <?php require __DIR__ . '/../includes/account_widget.php'; ?>
            </div>

        </header>

        <div class="mgr-header">
            <h1>Welcome, <?= escape($user['full_name']) ?>!</h1>

            <p class="mgr-muted">
                Department Management Dashboard
                · <?= escape(date('F j, Y')) ?>
            </p>

            <span class="mgr-chip">
                My Department: <?= escape($departmentName) ?>
            </span>
        </div>

        <?php if ($notice !== ''): ?>
            <div class="mgr-alert">
                <?= escape($notice) ?>
            </div>
        <?php endif; ?>

        <!-- STATISTICS -->
        <div class="mgr-grid">

            <?php foreach ([
                ['Team Members', $stats['team']],
                ["Today's Team Shifts", $stats['shifts']],
                ['Evaluation Drafts', $stats['draft']],
                ['Submitted to HR', $stats['submitted']],
                ['HR Reviewed', $stats['reviewed']],
                ['Needs Revision', $stats['revision']]
            ] as $metric): ?>

                <div class="mgr-card">
                    <span class="mgr-muted">
                        <?= escape($metric[0]) ?>
                    </span>

                    <strong class="mgr-number">
                        <?= mgrValue($metric[1]) ?>
                    </strong>
                </div>

            <?php endforeach; ?>

        </div>

        <!-- QUICK ACTIONS -->
        <section class="mgr-card">
            <h2>Quick Actions</h2>

            <div class="mgr-actions">

                <a class="mgr-link" href="performance.php#evaluationForm">
                    <strong>+ Evaluate Team</strong>
                    <small>
                        Evaluate employees in your department
                        and submit to HR.
                    </small>
                </a>

                <a class="mgr-link" href="benefits.php">
                    <strong>My Benefits</strong>
                    <small>View your assigned employee benefits.</small>
                </a>

                <a class="mgr-link" href="payslips.php">
                    <strong>My Payslips</strong>
                    <small>View your own released salary records.</small>
                </a>

            </div>
        </section>

        <!-- TEAM DIRECTORY -->
        <section class="mgr-card">

            <h2>My Team Directory</h2>

            <p class="mgr-muted">
                Only active employees assigned to your department
                are displayed. Evaluation details are limited to
                evaluations you created. No salaries or sensitive
                contact details are shown.
            </p>

            <?php if ($departmentId <= 0 || $notice !== ''): ?>

                <p class="mgr-muted">
                    Ask the Administrator to assign a department
                    to your account under Users &amp; Roles.
                </p>

            <?php else: ?>

                <div class="mgr-scroll">
                    <table class="mgr-table">
                        <thead>
                            <tr>
                                <th>Employee ID</th>
                                <th>Full Name</th>
                                <th>Position</th>
                                <th>Last Evaluation</th>
                                <th>Average Rating</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($team as $member): ?>
                                <tr>
                                    <td>
                                        <?= escape($member['employee_code']) ?>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= escape($member['full_name']) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?= escape($member['position_name'] ?? '—') ?>
                                    </td>

                                    <td>
                                        <span class="mgr-tag">
                                            <?= escape($member['latest_status'] ?? 'Not evaluated') ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= $member['average_rating'] === null
                                            ? '—'
                                            : number_format(
                                                (float) $member['average_rating'],
                                                2
                                            ) . ' / 5' ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$team): ?>
                                <tr>
                                    <td colspan="5" class="mgr-muted">
                                        No active employees assigned
                                        to your department yet.
                                    </td>
                                </tr>
                            <?php endif; ?>

                        </tbody>
                    </table>
                </div>

            <?php endif; ?>

        </section>

        <p class="mgr-muted">
            HR handles final performance reviews.
            Payroll processing, salary settings and
            payment management are restricted.
        </p>

    </main>
</div>

<!-- LOGOUT MODAL -->
<dialog id="logoutDialog" class="mgr-dialog">

    <h2>Confirm Logout</h2>

    <p class="mgr-muted">
        Are you sure you want to log out?
    </p>

    <div class="mgr-buttons">

        <button
            type="button"
            class="mgr-btn alt"
            id="cancelLogout"
        >
            Cancel
        </button>

        <form method="POST" action="../logout.php">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button class="mgr-btn" type="submit">Log Out</button>
        </form>

    </div>
</dialog>

<script>
document.querySelector('.sidebar a[href$="/dashboard.php"]')
    ?.classList.add('active');

document.getElementById('sidebarToggle')
    ?.addEventListener('click', () => {
        document.body.classList.toggle('collapsed');
    });

document.getElementById('openLogout')
    ?.addEventListener('click', () => {
        document.getElementById('logoutDialog')?.showModal();
    });

document.getElementById('cancelLogout')
    ?.addEventListener('click', () => {
        document.getElementById('logoutDialog')?.close();
    });

document.getElementById('logoutDialog')
    ?.addEventListener('click', function (event) {
        if (event.target === this) {
            this.close();
        }
    });
</script>

</body>
</html>