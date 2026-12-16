<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

global $pdo;

date_default_timezone_set('Asia/Manila');

$user = require_login();
$role = (string)($user['role_name'] ?? '');

if ($role !== 'department_manager') {
    http_response_code(403);
    exit('Access denied.');
}

$departmentId = (int)($user['department_id'] ?? 0);

$departmentName = 'Not Assigned';
$requests = [];

$pending = 0;
$approved = 0;
$rejected = 0;
$cancelled = 0;
$archived = 0;

if ($departmentId > 0) {
    $stmt = $pdo->prepare(
        'SELECT department_name
         FROM departments
         WHERE id = ?
         LIMIT 1'
    );
    $stmt->execute([$departmentId]);
    $departmentName = (string)($stmt->fetchColumn() ?: 'Unknown Department');

    $stmt = $pdo->prepare(
        'SELECT
            ot.id,
            ot.shift_id,
            ot.employee_id,
            ot.requested_date,
            ot.requested_minutes,
            ot.reason,
            ot.status,
            ot.reviewed_by,
            ot.reviewed_at,
            ot.review_note,
            ot.deleted_at,
            ot.created_at,
            e.full_name,
            e.employee_code,
            p.position_name
         FROM overtime_requests ot
         INNER JOIN employees e
            ON e.id = ot.employee_id
         LEFT JOIN positions p
            ON p.id = e.position_id
         WHERE e.department_id = ?
         ORDER BY
            CASE
                WHEN ot.deleted_at IS NULL
                     AND ot.status = "Pending" THEN 0
                WHEN ot.deleted_at IS NULL
                     AND ot.status = "Approved" THEN 1
                ELSE 2
            END,
            ot.requested_date DESC,
            ot.created_at DESC,
            ot.id DESC
         LIMIT 300'
    );

    $stmt->execute([$departmentId]);
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($requests as $request) {
        if ($request['deleted_at'] !== null) {
            $archived++;
            continue;
        }

        switch ($request['status']) {
            case 'Pending':
                $pending++;
                break;

            case 'Approved':
                $approved++;
                break;

            case 'Rejected':
                $rejected++;
                break;

            case 'Cancelled':
                $cancelled++;
                break;
        }
    }
}

function managerOvertimeEscape(mixed $value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Overtime Requests | McDonald's San Pedro Bayan</title>

    <link rel="stylesheet" href="../css/style.css">

    <style>
        .manager-ot-content {
            width: 100%;
            max-width: 1400px;
            margin: 0 auto;
            box-sizing: border-box;
        }

        .manager-ot-heading {
            margin: 28px 0 20px;
        }

        .manager-ot-heading h1 {
            margin: 0 0 7px;
            font-size: 30px;
        }

        .manager-ot-heading p {
            margin: 0;
            color: var(--muted);
        }

        .manager-ot-department {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 12px;
            padding: 9px 13px;
            border-radius: 9px;
            background: #fff4d6;
            color: #795b20;
            font-size: 14px;
            font-weight: 700;
        }

        .manager-ot-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
            margin: 22px 0;
        }

        .manager-ot-stat {
            padding: 20px;
            border: 1px solid var(--border);
            border-radius: 13px;
            background: white;
        }

        .manager-ot-stat span {
            display: block;
            color: var(--muted);
            font-size: 14px;
        }

        .manager-ot-stat strong {
            display: block;
            margin-top: 9px;
            color: #252525;
            font-size: 30px;
        }

        .manager-ot-panel {
            margin: 20px 0;
            padding: 22px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: white;
        }

        .manager-ot-panel h2 {
            margin: 0 0 17px;
            font-size: 21px;
        }

        .manager-ot-tools {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 17px;
        }

        .manager-ot-search,
        .manager-ot-filter {
            min-width: 170px;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: white;
            color: var(--text);
            font: inherit;
            box-sizing: border-box;
        }

        .manager-ot-search {
            flex: 2;
        }

        .manager-ot-filter {
            flex: 1;
        }

        .manager-ot-scroll {
            width: 100%;
            overflow-x: auto;
        }

        .manager-ot-table {
            width: 100%;
            min-width: 1050px;
            border-collapse: collapse;
        }

        .manager-ot-table th,
        .manager-ot-table td {
            padding: 14px 11px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            vertical-align: top;
            font-size: 14px;
        }

        .manager-ot-table th {
            background: #f8f8f8;
            color: #555;
            font-weight: 700;
            white-space: nowrap;
        }

        .manager-ot-table td strong {
            color: #252525;
        }

        .manager-ot-table small {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            line-height: 1.5;
        }

        .manager-ot-status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            background: #f0f0f0;
            color: #444;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }

        .manager-ot-status.Pending {
            background: #fff1ce;
            color: #805c13;
        }

        .manager-ot-status.Approved {
            background: #e8f3e9;
            color: #28633a;
        }

        .manager-ot-status.Rejected,
        .manager-ot-status.Cancelled,
        .manager-ot-status.Archived {
            background: #f9e7e7;
            color: #963737;
        }

        .manager-ot-notice {
            margin: 18px 0;
            padding: 15px;
            border-radius: 10px;
            background: #fff4d6;
            color: #795b20;
            line-height: 1.6;
        }

        .manager-ot-empty {
            padding: 35px 15px;
            color: var(--muted);
            text-align: center;
        }

        .manager-ot-note {
            margin-top: 16px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.6;
        }

        @media (max-width: 1000px) {
            .manager-ot-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .manager-ot-stats {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .manager-ot-stat {
                padding: 15px;
            }

            .manager-ot-stat strong {
                font-size: 25px;
            }

            .manager-ot-panel {
                padding: 15px;
            }

            .manager-ot-heading h1 {
                font-size: 25px;
            }

            .manager-ot-tools {
                flex-direction: column;
            }

            .manager-ot-search,
            .manager-ot-filter {
                width: 100%;
                min-width: 0;
            }
        }
    </style>
</head>

<body>

<div class="dashboard-layout">

    <?php require __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="dashboard-main">

        <header class="topbar">
            <div>
                <strong>McDonald's San Pedro Bayan</strong>
                <div class="muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                Department Manager
            </span>
        </header>

        <div class="manager-ot-content">

            <div class="manager-ot-heading">
                <h1>Overtime Requests</h1>

                <p>
                    Monitor overtime applications submitted by
                    employees in your assigned department.
                </p>

                <div class="manager-ot-department">
                    <span>Department:</span>
                    <?= managerOvertimeEscape($departmentName) ?>
                </div>
            </div>

            <?php if ($departmentId <= 0): ?>

                <div class="manager-ot-notice">
                    Your account has no assigned department.
                    Please contact the Administrator to update
                    your department assignment.
                </div>

            <?php else: ?>

                <div class="manager-ot-stats">

                    <div class="manager-ot-stat">
                        <span>Pending Requests</span>
                        <strong><?= $pending ?></strong>
                    </div>

                    <div class="manager-ot-stat">
                        <span>Approved</span>
                        <strong><?= $approved ?></strong>
                    </div>

                    <div class="manager-ot-stat">
                        <span>Rejected</span>
                        <strong><?= $rejected ?></strong>
                    </div>

                    <div class="manager-ot-stat">
                        <span>Archived</span>
                        <strong><?= $archived ?></strong>
                    </div>

                </div>

                <section class="manager-ot-panel">

                    <h2>Department Overtime History</h2>

                    <div class="manager-ot-tools">

                        <input
                            type="search"
                            id="managerOtSearch"
                            class="manager-ot-search"
                            placeholder="Search employee or reason..."
                        >

                        <select
                            id="managerOtFilter"
                            class="manager-ot-filter"
                        >
                            <option value="">All Statuses</option>
                            <option value="Pending">Pending</option>
                            <option value="Approved">Approved</option>
                            <option value="Rejected">Rejected</option>
                            <option value="Cancelled">Cancelled</option>
                            <option value="Archived">Archived</option>
                        </select>

                    </div>

                    <div class="manager-ot-scroll">

                        <table
                            class="manager-ot-table"
                            id="managerOtTable"
                        >

                            <thead>
                                <tr>
                                    <th>Employee</th>
                                    <th>Overtime Date</th>
                                    <th>Requested OT</th>
                                    <th>Reason</th>
                                    <th>Status</th>
                                    <th>HR Review</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (!$requests): ?>

                                    <tr>
                                        <td colspan="6">
                                            <div class="manager-ot-empty">
                                                No overtime requests found
                                                for this department.
                                            </div>
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($requests as $request): ?>

                                        <?php
                                        $isArchived =
                                            $request['deleted_at'] !== null;

                                        $displayStatus = $isArchived
                                            ? 'Archived'
                                            : (string)$request['status'];

                                        $minutes = (int)$request['requested_minutes'];
                                        $hours = intdiv($minutes, 60);
                                        $remainingMinutes = $minutes % 60;
                                        ?>

                                        <tr
                                            data-status="<?= managerOvertimeEscape($request['status']) ?>"
                                            data-archived="<?= $isArchived ? '1' : '0' ?>"
                                        >

                                            <td>
                                                <strong>
                                                    <?= managerOvertimeEscape($request['full_name']) ?>
                                                </strong>

                                                <small>
                                                    <?= managerOvertimeEscape($request['employee_code']) ?>
                                                </small>

                                                <small>
                                                    <?= managerOvertimeEscape($request['position_name'] ?: 'No Position') ?>
                                                </small>
                                            </td>

                                            <td>
                                                <?= managerOvertimeEscape(
                                                    date(
                                                        'M d, Y',
                                                        strtotime($request['requested_date'])
                                                    )
                                                ) ?>
                                            </td>

                                            <td>
                                                <strong>
                                                    <?= $hours > 0
                                                        ? $hours . ' hr' . ($hours !== 1 ? 's' : '')
                                                        : '' ?>

                                                    <?= $remainingMinutes > 0
                                                        ? $remainingMinutes . ' min'
                                                        : '' ?>

                                                    <?= $minutes === 0 ? '0 min' : '' ?>
                                                </strong>

                                                <small>
                                                    <?= $minutes ?> total minutes
                                                </small>
                                            </td>

                                            <td>
                                                <?= $request['reason'] !== ''
                                                    ? nl2br(managerOvertimeEscape($request['reason']))
                                                    : 'No reason provided' ?>
                                            </td>

                                            <td>
                                                <span class="manager-ot-status <?= managerOvertimeEscape($displayStatus) ?>">
                                                    <?= managerOvertimeEscape($displayStatus) ?>
                                                </span>
                                            </td>

                                            <td>
                                                <?php if ($request['review_note']): ?>
                                                    <?= nl2br(managerOvertimeEscape($request['review_note'])) ?>
                                                <?php elseif ($request['status'] === 'Pending'): ?>
                                                    <small>
                                                        Awaiting HR/Admin review
                                                    </small>
                                                <?php else: ?>
                                                    <small>
                                                        No review note
                                                    </small>
                                                <?php endif; ?>

                                                <?php if ($request['reviewed_at']): ?>
                                                    <small>
                                                        Reviewed:
                                                        <?= managerOvertimeEscape(
                                                            date(
                                                                'M d, Y',
                                                                strtotime($request['reviewed_at'])
                                                            )
                                                        ) ?>
                                                    </small>
                                                <?php endif; ?>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                    <p class="manager-ot-note">
                        This page is for department monitoring only.
                        Overtime approval, rejection, and record
                        archiving remain under the existing HR/Admin
                        Overtime Management module.
                    </p>

                </section>

            <?php endif; ?>

        </div>

    </main>

</div>

<!-- LOGOUT POPUP -->
<dialog class="confirm-dialog" id="logoutDialog">

    <h3>Confirm Logout</h3>

    <p>Are you sure you want to log out?</p>

    <div class="dialog-actions">

        <form method="dialog">
            <button class="dialog-btn">Cancel</button>
        </form>

        <form action="../logout.php" method="POST">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= managerOvertimeEscape(csrf_token()) ?>"
            >

            <button class="dialog-btn confirm" type="submit">
                Log Out
            </button>
        </form>

    </div>

</dialog>

<script>
const sidebarToggle = document.getElementById('sidebarToggle');

if (sidebarToggle) {
    sidebarToggle.addEventListener('click', () => {
        document.body.classList.toggle('collapsed');
    });
}

const openLogout = document.getElementById('openLogout');
const logoutDialog = document.getElementById('logoutDialog');

if (openLogout && logoutDialog) {
    openLogout.addEventListener('click', () => {
        logoutDialog.showModal();
    });
}

// SEARCH AND FILTER
const otSearch = document.getElementById('managerOtSearch');
const otFilter = document.getElementById('managerOtFilter');

function filterManagerOvertime() {
    const search = otSearch.value.toLowerCase().trim();
    const selectedStatus = otFilter.value;

    document.querySelectorAll(
        '#managerOtTable tbody tr[data-status]'
    ).forEach(row => {
        const archived = row.dataset.archived === '1';

        const matchesStatus = selectedStatus === 'Archived'
            ? archived
            : !archived && (
                !selectedStatus ||
                row.dataset.status === selectedStatus
            );

        const matchesSearch = row.textContent
            .toLowerCase()
            .includes(search);

        row.hidden = !(matchesStatus && matchesSearch);
    });
}

if (otSearch && otFilter) {
    otSearch.addEventListener('input', filterManagerOvertime);
    otFilter.addEventListener('change', filterManagerOvertime);
}
</script>

<?php require __DIR__ . '/../includes/account_widget.php'; ?>

</body>
</html>