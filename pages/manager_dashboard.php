<?php
require_once __DIR__ . '/../includes/auth.php';

date_default_timezone_set('Asia/Manila');

header('Cache-Control: private, no-store, max-age=0');

$user = require_login();

if (($user['role_name'] ?? '') !== 'department_manager') {
    http_response_code(403);
    exit('Access denied. Department Manager only.');
}

$userId = (int)$user['id'];

$manager = null;
$team = [];
$notice = '';
$today = date('Y-m-d');

$stats = [
    'team' => null,
    'shifts' => null,
    'draft' => null,
    'submitted' => null,
    'reviewed' => null,
    'revision' => null
];

// =====================================
// LOAD MANAGER'S DEPARTMENT
// =====================================

try {

    $stmt = $pdo->prepare(
        'SELECT
            e.id,
            e.department_id,
            d.department_name

         FROM employees e

         LEFT JOIN departments d
            ON d.id = e.department_id

         WHERE e.user_id = ?
           AND e.deleted_at IS NULL

         LIMIT 1'
    );

    $stmt->execute([$userId]);

    $manager = $stmt->fetch(
        PDO::FETCH_ASSOC
    ) ?: null;

    if (
        !$manager ||
        (int)$manager['department_id'] < 1
    ) {

        $notice =
            'Your login is not linked to an employee profile with a department. Ask HR to link your login under Employees > Edit Employee.';

    } else {

        $departmentId =
            (int)$manager['department_id'];

        $ownEmployeeId =
            (int)$manager['id'];

        // =================================
        // ACTIVE TEAM MEMBERS
        // =================================

        $stmt = $pdo->prepare(
            "SELECT COUNT(*)

             FROM employees

             WHERE department_id = ?
               AND id <> ?
               AND deleted_at IS NULL
               AND employment_status = 'Active'"
        );

        $stmt->execute([
            $departmentId,
            $ownEmployeeId
        ]);

        $stats['team'] =
            (int)$stmt->fetchColumn();

        // =================================
        // TODAY'S SHIFTS
        // =================================

        $stmt = $pdo->prepare(
            "SELECT COUNT(*)

             FROM employee_shifts s

             INNER JOIN employees e
                ON e.id = s.employee_id

             WHERE e.department_id = ?
               AND e.id <> ?
               AND e.deleted_at IS NULL
               AND e.employment_status = 'Active'
               AND s.shift_date = ?"
        );

        $stmt->execute([
            $departmentId,
            $ownEmployeeId,
            $today
        ]);

        $stats['shifts'] =
            (int)$stmt->fetchColumn();

        // =================================
        // PERFORMANCE STATUS
        // =================================

        $stmt = $pdo->prepare(
            "SELECT
                pe.status,
                COUNT(*) AS total

             FROM performance_evaluations pe

             INNER JOIN employees e
                ON e.id = pe.employee_id

             WHERE pe.evaluator_user_id = ?
               AND e.department_id = ?
               AND e.id <> ?
               AND e.deleted_at IS NULL
               AND e.employment_status = 'Active'

             GROUP BY pe.status"
        );

        $stmt->execute([
            $userId,
            $departmentId,
            $ownEmployeeId
        ]);

        $stats['draft'] = 0;
        $stats['submitted'] = 0;
        $stats['reviewed'] = 0;
        $stats['revision'] = 0;

        foreach (
            $stmt->fetchAll(PDO::FETCH_ASSOC)
            as $item
        ) {

            $count = (int)$item['total'];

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

        // =================================
        // TEAM DIRECTORY
        // =================================

        // Only employees assigned to the
        // current manager's department.
        // Only show evaluations created
        // by this manager.

        $stmt = $pdo->prepare(
            "SELECT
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
               AND e.id <> ?
               AND e.deleted_at IS NULL
               AND e.employment_status = 'Active'

             ORDER BY e.full_name

             LIMIT 100"
        );

        $stmt->execute([
            $userId,
            $departmentId,
            $ownEmployeeId
        ]);

        $team = $stmt->fetchAll(
            PDO::FETCH_ASSOC
        );
    }

} catch (Throwable $e) {

    error_log(
        'Department Manager Dashboard: ' .
        $e->getMessage()
    );

    $notice =
        'Unable to load department information. Check the employee login link and required database tables.';

    $team = [];
}

$departmentName = $manager
    ? (string)(
        $manager['department_name']
        ?: 'Unassigned Department'
    )
    : 'Not Assigned';

function mgrValue(?int $number): string
{
    return $number === null
        ? '—'
        : number_format($number);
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
    Department Manager Dashboard | HR &amp; Payroll
</title>

<link rel="stylesheet" href="../css/style.css">

<style>

/* =====================================
   DEPARTMENT MANAGER THEME
   MCDONALD'S RED + CHARCOAL
===================================== */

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
}

.mgr * {
    box-sizing: border-box;
}

/* =====================================
   TOP HEADER
===================================== */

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

/* =====================================
   STATISTICS
===================================== */

.mgr-grid {
    display: grid;

    grid-template-columns:
        repeat(3, minmax(0, 1fr));

    gap: 12px;
    margin-bottom: 17px;
}

.mgr-card {
    background: var(--mgr-white);

    border: 1px solid var(--mgr-border);
    border-radius: 13px;

    padding: 18px;
    margin-bottom: 15px;

    box-shadow:
        0 2px 8px rgba(0, 0, 0, 0.025);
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

/* =====================================
   NOTICE
===================================== */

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

/* =====================================
   QUICK ACTIONS
===================================== */

.mgr-actions {
    display: grid;

    grid-template-columns:
        repeat(3, minmax(0, 1fr));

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

    transition:
        background .2s ease,
        border-color .2s ease,
        transform .2s ease;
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

/* =====================================
   TEAM DIRECTORY
===================================== */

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

/* =====================================
   LOGOUT MODAL
===================================== */

.mgr-dialog {
    width: min(440px, 94vw);

    padding: 23px;

    border-radius: 14px;

    border: 1px solid var(--mgr-border);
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

    gap: 9px;
    margin-top: 17px;
}

.mgr-btn {
    background: var(--mgr-primary);
    color: #FFFFFF;

    border: 0;

    padding: 10px 15px;

    border-radius: 9px;

    font: inherit;
    font-size: 13px;

    cursor: pointer;
    font-weight: 700;

    transition: background .2s ease;
}

.mgr-btn:hover {
    background: var(--mgr-primary-dark);
}

.mgr-btn.alt {
    background: #EEEEEE;
    color: var(--mgr-charcoal);
}

.mgr-btn.alt:hover {
    background: #DDDDDD;
}

/* =====================================
   RESPONSIVE DESIGN
===================================== */

@media (max-width: 800px) {

    .mgr-grid,
    .mgr-actions {
        grid-template-columns:
            repeat(2, minmax(0, 1fr));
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
}

</style>

</head>

<body>

<div class="dashboard-layout">

    <?php
    require __DIR__ . '/../includes/sidebar.php';
    ?>

    <main class="dashboard-main mgr">

        <!-- TOPBAR -->

        <header class="topbar">

            <div>

                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="mgr-muted">
                    HR &amp; Payroll Management System
                </div>

            </div>

            <span class="role-tag">
                Department Manager
            </span>

        </header>

        <!-- WELCOME -->

        <div class="mgr-header">

            <h1>
                Welcome,
                <?= escape($user['full_name']) ?>!
            </h1>

            <p class="mgr-muted">
                Department Management Dashboard
                · <?= escape(date('F j, Y')) ?>
            </p>

            <span class="mgr-chip">

                My Department:
                <?= escape($departmentName) ?>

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

                <a
                    class="mgr-link"
                    href="performance.php#evaluationForm"
                >

                    <strong>
                        + Evaluate Team
                    </strong>

                    <small>
                        Evaluate employees in your
                        department and submit to HR.
                    </small>

                </a>

                <a
                    class="mgr-link"
                    href="benefits.php"
                >

                    <strong>
                        My Benefits
                    </strong>

                    <small>
                        View your assigned
                        employee benefits.
                    </small>

                </a>

                <a
                    class="mgr-link"
                    href="payslips.php"
                >

                    <strong>
                        My Payslips
                    </strong>

                    <small>
                        View your own
                        released salary records.
                    </small>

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

            <?php if (
                !$manager ||
                $notice !== ''
            ): ?>

                <p class="mgr-muted">

                    Link your Manager login to an employee
                    record with an assigned department
                    to view team members.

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
                                        <?= escape(
                                            $member['employee_code']
                                        ) ?>
                                    </td>

                                    <td>

                                        <strong>
                                            <?= escape(
                                                $member['full_name']
                                            ) ?>
                                        </strong>

                                    </td>

                                    <td>
                                        <?= escape(
                                            $member['position_name']
                                            ?? '—'
                                        ) ?>
                                    </td>

                                    <td>

                                        <span class="mgr-tag">

                                            <?= escape(
                                                $member['latest_status']
                                                ?? 'Not evaluated'
                                            ) ?>

                                        </span>

                                    </td>

                                    <td>

                                        <?= $member['average_rating'] === null
                                            ? '—'
                                            : number_format(
                                                (float)$member['average_rating'],
                                                2
                                            ) . ' / 5' ?>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                            <?php if (!$team): ?>

                                <tr>

                                    <td
                                        colspan="5"
                                        class="mgr-muted"
                                    >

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

<dialog
    id="logoutDialog"
    class="mgr-dialog"
>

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

        <form
            method="POST"
            action="../logout.php"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button
                class="mgr-btn"
                type="submit"
            >
                Log Out
            </button>

        </form>

    </div>

</dialog>

<script>

// Highlight Dashboard in the sidebar.

document.querySelector(
    '.sidebar a[href$="/dashboard.php"]'
)?.classList.add('active');

// Sidebar toggle.

document.getElementById(
    'sidebarToggle'
)?.addEventListener('click', () => {

    document.body.classList.toggle('collapsed');

});

// Logout confirmation.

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

$widget = __DIR__ . '/../includes/account_widget.php';

if (is_file($widget)) {
    require $widget;
}

?>

</body>
</html>