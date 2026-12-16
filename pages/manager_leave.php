<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';

date_default_timezone_set('Asia/Manila');

$user = require_login();
$role = (string)($user['role_name'] ?? '');

if ($role !== 'department_manager') {
    http_response_code(403);
    exit('Access denied.');
}

$actorId = (int)($user['id'] ?? 0);

$stmt = $pdo->prepare(
    'SELECT department_id FROM users
     WHERE id = ? AND is_active = 1 AND deleted_at IS NULL LIMIT 1'
);
$stmt->execute([$actorId]);
$departmentId = (int)($stmt->fetchColumn() ?: 0);

$leaveLink = '/mcdonalds_hr_payroll/pages/leave.php';

function managerLeaveAudit(PDO $pdo, int $actorId, ?int $targetUserId, string $action, int $requestId): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (actor_user_id, target_user_id, action, details)
         VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$actorId, $targetUserId, $action, 'Leave request #' . $requestId]);
}

function managerLeaveNotifyRole(PDO $pdo, string $roleName, string $title, string $message, string $link, int $requestId): void
{
    $stmt = $pdo->prepare(
        'SELECT u.id FROM users u
         INNER JOIN roles r ON r.id = u.role_id
         WHERE r.role_name = ? AND u.is_active = 1 AND u.deleted_at IS NULL'
    );
    $stmt->execute([$roleName]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
        notification_create($pdo, (int)$recipientId, $title, $message, 'leave', $link, 'leave', $requestId);
    }
}

function managerLeaveNotifyEmployee(PDO $pdo, ?int $employeeUserId, int $requestId, string $leaveType, string $note, string $link): void
{
    if (!$employeeUserId || $employeeUserId <= 0) return;
    $message = 'Your leave request #' . $requestId . ' (' . $leaveType . ') has been rejected.';
    if ($note !== '') $message .= ' Review note: ' . $note;
    notification_create($pdo, $employeeUserId, 'Leave Request Rejected', $message, 'leave', $link, 'leave', $requestId);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flashKind = 'error';
    $flashMessage = 'Unable to process leave review.';
    try {
        if (!valid_csrf()) throw new RuntimeException('Invalid security token. Refresh the page.');
        if ((int)($_POST['request_id'] ?? 0) <= 0) throw new RuntimeException('Invalid leave request.');
        $requestId = (int)$_POST['request_id'];
        $decision = (string)($_POST['decision'] ?? '');
        $note = trim((string)($_POST['review_note'] ?? ''));
        if (!in_array($decision, ['Approved', 'Rejected'], true)) throw new RuntimeException('Invalid decision.');
        if (strlen($note) > 255) throw new RuntimeException('Review note must not exceed 255 characters.');
        if ($decision === 'Rejected' && strlen($note) < 5) throw new RuntimeException('Please provide a reason with at least 5 characters for rejection.');

        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'SELECT lr.*, e.user_id, e.department_id, e.full_name
             FROM leave_requests lr
             INNER JOIN employees e ON e.id = lr.employee_id
             WHERE lr.id = ? FOR UPDATE'
        );
        $stmt->execute([$requestId]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$request || $request['deleted_at'] !== null || $request['status'] !== 'Pending') {
            throw new RuntimeException('This leave request is no longer pending or has been archived.');
        }
        if ((int)$request['department_id'] !== $departmentId) {
            throw new RuntimeException('You can only review leave requests from your assigned department.');
        }
        if (($request['approval_stage'] ?? '') !== 'manager') {
            throw new RuntimeException('This request is not waiting for Department Manager review.');
        }
        $employeeUserId = $request['user_id'] === null ? null : (int)$request['user_id'];

        if ($decision === 'Rejected') {
            $stmt = $pdo->prepare(
                "UPDATE leave_requests
                 SET status = 'Rejected', approval_stage = 'completed',
                     manager_reviewed_by = ?, manager_reviewed_at = NOW(),
                     manager_review_note = ?, review_note = ?, reviewed_by = ?, reviewed_at = NOW()
                 WHERE id = ?"
            );
            $stmt->execute([$actorId, $note, $note, $actorId, $requestId]);
            managerLeaveAudit($pdo, $actorId, $employeeUserId, 'MANAGER_LEAVE_REJECT', $requestId);
            managerLeaveNotifyEmployee($pdo, $employeeUserId, $requestId, (string)$request['leave_type'], $note, $leaveLink);
            $flashMessage = 'Leave request rejected. The employee has been notified.';
        } else {
            $stmt = $pdo->prepare(
                "UPDATE leave_requests
                 SET status = 'Pending', approval_stage = 'hr',
                     manager_reviewed_by = ?, manager_reviewed_at = NOW(), manager_review_note = ?
                 WHERE id = ?"
            );
            $stmt->execute([$actorId, $note !== '' ? $note : null, $requestId]);
            managerLeaveAudit($pdo, $actorId, $employeeUserId, 'MANAGER_LEAVE_APPROVE_FORWARD_HR', $requestId);
            $notificationMessage = 'Department Manager approved leave request #' . $requestId . ' for ' . $request['full_name'] . '. Please review and forward this request.';
            managerLeaveNotifyRole($pdo, 'hr_officer', 'Leave Request Awaiting HR Review', $notificationMessage, $leaveLink, $requestId);
            $flashKind = 'success';
            $flashMessage = 'Leave request approved and forwarded to HR Officer.';
        }
        $pdo->commit();
        if ($decision === 'Rejected') $flashKind = 'success';
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $flashMessage = $e->getMessage();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($e->getMessage());
        $flashMessage = 'Database error while processing the leave request. Check the PHP error log.';
    }
    $_SESSION['manager_leave_flash'] = [$flashKind, $flashMessage];
    header('Location: manager_leave.php', true, 303);
    exit;
}

$flash = $_SESSION['manager_leave_flash'] ?? null;
unset($_SESSION['manager_leave_flash']);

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
            lr.id,
            lr.employee_id,
            lr.leave_type,
            lr.start_date,
            lr.end_date,
            lr.reason,
            lr.status,
            lr.is_paid,
            lr.review_note,
            lr.reviewed_at,
            lr.approval_stage,
            lr.manager_review_note,
            lr.manager_reviewed_at,
            lr.hr_review_note,
            lr.hr_reviewed_at,
            lr.deleted_at,
            lr.created_at,
            e.full_name,
            e.employee_code,
            p.position_name
         FROM leave_requests lr
         INNER JOIN employees e
            ON e.id = lr.employee_id
         LEFT JOIN positions p
            ON p.id = e.position_id
         WHERE e.department_id = ?
         ORDER BY
            CASE
                WHEN lr.deleted_at IS NULL
                     AND lr.status = "Pending" THEN 0
                WHEN lr.deleted_at IS NULL
                     AND lr.status = "Approved" THEN 1
                ELSE 2
            END,
            lr.created_at DESC,
            lr.id DESC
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

function managerLeaveEscape($value): string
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

    <title>Leave Requests | McDonald's San Pedro Bayan</title>

    <link rel="stylesheet" href="../css/style.css">

    <style>
        .manager-leave-content {
            width: 100%;
            max-width: 1400px;
            margin: 0 auto;
            box-sizing: border-box;
        }

        .manager-leave-heading {
            margin: 28px 0 20px;
        }

        .manager-leave-heading h1 {
            margin: 0 0 7px;
            font-size: 30px;
        }

        .manager-leave-heading p {
            margin: 0;
            color: var(--muted);
        }

        .manager-leave-department {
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

        .manager-leave-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
            margin: 22px 0;
        }

        .manager-leave-stat {
            padding: 20px;
            border: 1px solid var(--border);
            border-radius: 13px;
            background: white;
        }

        .manager-leave-stat span {
            display: block;
            color: var(--muted);
            font-size: 14px;
        }

        .manager-leave-stat strong {
            display: block;
            margin-top: 9px;
            color: #252525;
            font-size: 30px;
        }

        .manager-leave-panel {
            margin: 20px 0;
            padding: 22px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: white;
        }

        .manager-leave-panel h2 {
            margin: 0 0 17px;
            font-size: 21px;
        }

        .manager-leave-tools {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 17px;
        }

        .manager-leave-search,
        .manager-leave-filter {
            min-width: 170px;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: white;
            color: var(--text);
            font: inherit;
            box-sizing: border-box;
        }

        .manager-leave-search {
            flex: 2;
        }

        .manager-leave-filter {
            flex: 1;
        }

        .manager-leave-scroll {
            width: 100%;
            overflow-x: auto;
        }

        .manager-leave-table {
            width: 100%;
            min-width: 1050px;
            border-collapse: collapse;
        }

        .manager-leave-table th,
        .manager-leave-table td {
            padding: 14px 11px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            vertical-align: top;
            font-size: 14px;
        }

        .manager-leave-table th {
            background: #f8f8f8;
            color: #555;
            font-weight: 700;
            white-space: nowrap;
        }

        .manager-leave-table td strong {
            color: #252525;
        }

        .manager-leave-table small {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            line-height: 1.5;
        }

        .manager-leave-status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            background: #f0f0f0;
            color: #444;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
        }

        .manager-leave-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
            min-width: 190px;
        }

        .manager-leave-btn {
            border: 0;
            border-radius: 8px;
            padding: 9px 12px;
            font: inherit;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            background: #ffc72c;
            color: #292929;
        }

        .manager-leave-btn.danger {
            background: #da291c;
            color: #fff;
        }

        .manager-leave-btn:disabled {
            opacity: .6;
            cursor: not-allowed;
        }

        .manager-leave-flash {
            margin: 16px 0;
            padding: 13px 16px;
            border-radius: 9px;
            font-weight: 600;
        }

        .manager-leave-flash.success {
            background: #e8f3e9;
            color: #28633a;
            border: 1px solid #b9d9bf;
        }

        .manager-leave-flash.error {
            background: #f9e7e7;
            color: #963737;
            border: 1px solid #e9bcbc;
        }

        .manager-leave-status.Pending {
            background: #fff1ce;
            color: #805c13;
        }

        .manager-leave-status.Approved {
            background: #e8f3e9;
            color: #28633a;
        }

        .manager-leave-status.Rejected,
        .manager-leave-status.Cancelled,
        .manager-leave-status.Archived {
            background: #f9e7e7;
            color: #963737;
        }

        .manager-leave-notice {
            margin: 18px 0;
            padding: 15px;
            border-radius: 10px;
            background: #fff4d6;
            color: #795b20;
            line-height: 1.6;
        }

        .manager-leave-empty {
            padding: 35px 15px;
            color: var(--muted);
            text-align: center;
        }

        .manager-leave-note {
            margin-top: 16px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.6;
        }

        /* =========================================
           MCDONALD'S THEME - MANAGER REVIEW DIALOG
           ========================================= */

        #managerReviewDialog {
            width: min(520px, calc(100% - 32px));
            max-width: 520px;
            max-height: 90vh;
            padding: 0;
            border: 2px solid #FFC72C;
            border-radius: 16px;
            background: #ffffff;
            color: #292929;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.25);
            overflow: auto;
        }

        #managerReviewDialog::backdrop {
            background: rgba(0, 0, 0, 0.58);
        }

        #managerReviewDialog form {
            padding: 26px;
            box-sizing: border-box;
        }

        #managerReviewDialog h3 {
            margin: 0 0 16px;
            padding-bottom: 14px;
            border-bottom: 4px solid #FFC72C;
            color: #DA291C;
            font-size: 23px;
            font-weight: 800;
            line-height: 1.3;
        }

        #managerReviewDialog #managerReviewEmployee {
            margin: 0 0 18px;
            color: #444444;
            font-size: 14px;
            font-weight: 700;
        }

        #managerReviewDialog label {
            color: #292929;
            font-size: 14px;
        }

        #managerReviewDialog #managerReviewRequired {
            color: #DA291C;
            font-weight: 700;
        }

        #managerReviewDialog textarea {
            display: block;
            width: 100%;
            min-height: 105px;
            box-sizing: border-box;
            padding: 12px;
            border: 1px solid #d5d5d5 !important;
            border-radius: 9px !important;
            background: #ffffff;
            color: #292929;
            font: inherit;
            resize: vertical;
            outline: none;
        }

        #managerReviewDialog textarea:focus {
            border-color: #DA291C !important;
            box-shadow: 0 0 0 3px rgba(218, 41, 28, 0.12);
        }

        #managerReviewDialog #managerReviewHint {
            display: block;
            margin-top: 7px;
            color: #777777;
            font-size: 12px;
            line-height: 1.5;
        }

        #managerReviewDialog .dialog-actions {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 22px;
        }

        #managerReviewDialog .dialog-btn {
            min-height: 43px;
            border: 0;
            border-radius: 9px;
            padding: 11px 17px;
            font: inherit;
            font-size: 14px;
            font-weight: 800;
            cursor: pointer;
            transition: background .2s ease, transform .2s ease;
        }

        /* Cancel - McDonald's Golden Yellow */
        #managerReviewDialog .dialog-btn:first-child {
            background: #FFC72C;
            color: #292929;
        }

        #managerReviewDialog .dialog-btn:first-child:hover {
            background: #e6ae00;
            transform: translateY(-1px);
        }

        /* Approve & Forward / Reject - McDonald's Red */
        #managerReviewDialog .dialog-btn.confirm {
            background: #DA291C;
            color: #ffffff;
        }

        #managerReviewDialog .dialog-btn.confirm:hover {
            background: #b82016;
            transform: translateY(-1px);
        }

        #managerReviewDialog .dialog-btn:focus-visible {
            outline: 3px solid rgba(255, 199, 44, 0.65);
            outline-offset: 3px;
        }

        @media (max-width: 1000px) {
            .manager-leave-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .manager-leave-stats {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .manager-leave-stat {
                padding: 15px;
            }

            .manager-leave-stat strong {
                font-size: 25px;
            }

            .manager-leave-panel {
                padding: 15px;
            }

            .manager-leave-heading h1 {
                font-size: 25px;
            }

            .manager-leave-tools {
                flex-direction: column;
            }

            .manager-leave-search,
            .manager-leave-filter {
                width: 100%;
                min-width: 0;
            }

            #managerReviewDialog form {
                padding: 20px;
            }

            #managerReviewDialog h3 {
                font-size: 20px;
            }

            #managerReviewDialog .dialog-actions {
                flex-direction: column-reverse;
                align-items: stretch;
            }

            #managerReviewDialog .dialog-btn {
                width: 100%;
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

        <div class="manager-leave-content">

            <?php if ($flash): ?>
                <div class="manager-leave-flash <?= managerLeaveEscape($flash[0]) ?>">
                    <?= managerLeaveEscape($flash[1]) ?>
                </div>
            <?php endif; ?>

            <div class="manager-leave-heading">
                <h1>Leave Requests</h1>

                <p>
                    Monitor leave applications submitted by employees
                    in your assigned department.
                </p>

                <div class="manager-leave-department">
                    <span>Department:</span>
                    <?= managerLeaveEscape($departmentName) ?>
                </div>
            </div>

            <?php if ($departmentId <= 0): ?>

                <div class="manager-leave-notice">
                    Your account has no assigned department.
                    Please contact the Administrator to update your
                    department assignment.
                </div>

            <?php else: ?>

                <div class="manager-leave-stats">

                    <div class="manager-leave-stat">
                        <span>Pending Requests</span>
                        <strong><?= $pending ?></strong>
                    </div>

                    <div class="manager-leave-stat">
                        <span>Approved</span>
                        <strong><?= $approved ?></strong>
                    </div>

                    <div class="manager-leave-stat">
                        <span>Rejected</span>
                        <strong><?= $rejected ?></strong>
                    </div>

                    <div class="manager-leave-stat">
                        <span>Archived</span>
                        <strong><?= $archived ?></strong>
                    </div>

                </div>

                <section class="manager-leave-panel">

                    <h2>Department Leave History</h2>

                    <div class="manager-leave-tools">

                        <input
                            type="search"
                            id="managerLeaveSearch"
                            class="manager-leave-search"
                            placeholder="Search employee, leave type, or reason..."
                        >

                        <select
                            id="managerLeaveFilter"
                            class="manager-leave-filter"
                        >
                            <option value="">All Statuses</option>
                            <option value="Pending">Pending</option>
                            <option value="Approved">Approved</option>
                            <option value="Rejected">Rejected</option>
                            <option value="Cancelled">Cancelled</option>
                            <option value="Archived">Archived</option>
                        </select>

                    </div>

                    <div class="manager-leave-scroll">

                        <table
                            class="manager-leave-table"
                            id="managerLeaveTable"
                        >

                            <thead>
                                <tr>
                                    <th>Employee</th>
                                    <th>Leave Type</th>
                                    <th>Leave Dates</th>
                                    <th>Days</th>
                                    <th>Reason</th>
                                    <th>Status</th>
                                    <th>Review Details</th>
                                    <th>Action</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (!$requests): ?>

                                    <tr>
                                        <td colspan="8">
                                            <div class="manager-leave-empty">
                                                No leave requests found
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

                                        $start = new DateTimeImmutable(
                                            $request['start_date']
                                        );

                                        $end = new DateTimeImmutable(
                                            $request['end_date']
                                        );

                                        $days = $start->diff($end)->days + 1;
                                        $stage = (string)($request['approval_stage'] ?? '');
                                        $canManagerReview = !$isArchived && $request['status'] === 'Pending' && $stage === 'manager';
                                        ?>

                                        <tr
                                            data-status="<?= managerLeaveEscape($request['status']) ?>"
                                            data-archived="<?= $isArchived ? '1' : '0' ?>"
                                        >

                                            <td>
                                                <strong>
                                                    <?= managerLeaveEscape($request['full_name']) ?>
                                                </strong>

                                                <small>
                                                    <?= managerLeaveEscape($request['employee_code']) ?>
                                                </small>

                                                <small>
                                                    <?= managerLeaveEscape($request['position_name'] ?: 'No Position') ?>
                                                </small>
                                            </td>

                                            <td>
                                                <?= managerLeaveEscape($request['leave_type']) ?>
                                            </td>

                                            <td>
                                                <?= managerLeaveEscape(
                                                    date('M d, Y', strtotime($request['start_date']))
                                                ) ?>

                                                <small>
                                                    to
                                                    <?= managerLeaveEscape(
                                                        date('M d, Y', strtotime($request['end_date']))
                                                    ) ?>
                                                </small>
                                            </td>

                                            <td>
                                                <?= $days ?>
                                                <?= $days === 1 ? 'day' : 'days' ?>
                                            </td>

                                            <td>
                                                <?= nl2br(managerLeaveEscape($request['reason'])) ?>
                                            </td>

                                            <td>
                                                <span class="manager-leave-status <?= managerLeaveEscape($displayStatus) ?>">
                                                    <?= managerLeaveEscape($displayStatus) ?>
                                                </span>

                                                <?php if (
                                                    !$isArchived &&
                                                    $request['status'] === 'Approved'
                                                ): ?>
                                                    <small>
                                                        <?= (int)$request['is_paid'] === 1
                                                            ? 'Paid Leave'
                                                            : 'Unpaid Leave' ?>
                                                    </small>
                                                <?php endif; ?>
                                            </td>

                                            <td>
                                                <?php if ($request['manager_review_note']): ?>
                                                    <small><strong>Manager:</strong> <?= nl2br(managerLeaveEscape($request['manager_review_note'])) ?></small>
                                                <?php endif; ?>
                                                <?php if ($request['hr_review_note']): ?>
                                                    <small><strong>HR:</strong> <?= nl2br(managerLeaveEscape($request['hr_review_note'])) ?></small>
                                                <?php endif; ?>
                                                <?php if ($request['review_note']): ?>
                                                    <?= nl2br(managerLeaveEscape($request['review_note'])) ?>
                                                <?php elseif ($request['status'] === 'Pending'): ?>
                                                    <small>
                                                        <?= $stage === 'manager' ? 'Awaiting Department Manager review' : ($stage === 'hr' ? 'Forwarded to HR Officer' : ($stage === 'admin' ? 'Forwarded to Administrator' : 'Pending review')) ?>
                                                    </small>
                                                <?php else: ?>
                                                    <small>
                                                        No review note
                                                    </small>
                                                <?php endif; ?>

                                                <?php if ($request['reviewed_at']): ?>
                                                    <small>
                                                        Reviewed:
                                                        <?= managerLeaveEscape(
                                                            date(
                                                                'M d, Y',
                                                                strtotime($request['reviewed_at'])
                                                            )
                                                        ) ?>
                                                    </small>
                                                <?php endif; ?>
                                            </td>

                                            <td>
                                                <?php if ($canManagerReview): ?>
                                                    <div class="manager-leave-actions">
                                                        <button type="button" class="manager-leave-btn" onclick="openManagerReview(<?= (int)$request['id'] ?>, 'Approved', '<?= managerLeaveEscape($request['full_name']) ?>')">Approve &amp; Forward</button>
                                                        <button type="button" class="manager-leave-btn danger" onclick="openManagerReview(<?= (int)$request['id'] ?>, 'Rejected', '<?= managerLeaveEscape($request['full_name']) ?>')">Reject</button>
                                                    </div>
                                                <?php elseif (!$isArchived && $request['status'] === 'Pending' && $stage === 'hr'): ?>
                                                    <small>Forwarded to HR Officer</small>
                                                <?php elseif (!$isArchived && $request['status'] === 'Pending' && $stage === 'admin'): ?>
                                                    <small>Awaiting Administrator</small>
                                                <?php else: ?>
                                                    <small>—</small>
                                                <?php endif; ?>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                    <p class="manager-leave-note">
                        Review pending requests from your department. Approved requests are forwarded to HR Officer for review, while rejected requests are returned to the employee. Final approval and Paid/Unpaid classification remain with the Administrator.
                    </p>

                </section>

            <?php endif; ?>

        </div>

    </main>

</div>

<!-- DEPARTMENT MANAGER REVIEW DIALOG -->
<dialog class="confirm-dialog" id="managerReviewDialog">
    <form method="POST" action="manager_leave.php" id="managerReviewForm">
        <h3 id="managerReviewTitle">Review Leave Request</h3>
        <p id="managerReviewEmployee"></p>

        <input type="hidden" name="csrf_token" value="<?= managerLeaveEscape(csrf_token()) ?>">
        <input type="hidden" name="request_id" id="managerReviewRequestId">
        <input type="hidden" name="decision" id="managerReviewDecision">

        <div style="margin:14px 0;">
            <label for="managerReviewNote" style="display:block;font-weight:700;margin-bottom:7px;">
                Review Note
                <span id="managerReviewRequired"></span>
            </label>

            <textarea
                id="managerReviewNote"
                name="review_note"
                maxlength="255"
                rows="4"
                style="width:100%;box-sizing:border-box;padding:11px;border:1px solid var(--border);border-radius:8px;font:inherit;"
                placeholder="Add a note for the employee or HR Officer..."
            ></textarea>

            <small id="managerReviewHint" style="display:block;margin-top:6px;color:var(--muted);">
                Optional for approval. Required for rejection (at least 5 characters).
            </small>
        </div>

        <div class="dialog-actions">
            <button
                type="button"
                class="dialog-btn"
                onclick="document.getElementById('managerReviewDialog').close()"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="dialog-btn confirm"
                id="managerReviewSubmit"
            >
                Continue
            </button>
        </div>
    </form>
</dialog>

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
                value="<?= managerLeaveEscape(csrf_token()) ?>"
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

function openManagerReview(id, decision, employeeName) {
    const dialog = document.getElementById('managerReviewDialog');
    const rejecting = decision === 'Rejected';

    dialog.dataset.decision = decision;

    document.getElementById('managerReviewRequestId').value = id;
    document.getElementById('managerReviewDecision').value = decision;

    document.getElementById('managerReviewTitle').textContent =
        rejecting
            ? 'Reject Leave Request'
            : 'Approve & Forward Leave Request';

    document.getElementById('managerReviewEmployee').textContent =
        'Employee: ' + employeeName;

    document.getElementById('managerReviewRequired').textContent =
        rejecting ? '(Required)' : '(Optional)';

    document.getElementById('managerReviewHint').textContent =
        rejecting
            ? 'Please provide a reason with at least 5 characters.'
            : 'This request will be forwarded to the HR Officer.';

    document.getElementById('managerReviewSubmit').textContent =
        rejecting ? 'Confirm Reject' : 'Approve & Forward';

    document.getElementById('managerReviewNote').value = '';

    dialog.showModal();
}

// SEARCH AND FILTER
const leaveSearch = document.getElementById('managerLeaveSearch');
const leaveFilter = document.getElementById('managerLeaveFilter');

function filterManagerLeaves() {
    const search = leaveSearch.value.toLowerCase().trim();
    const selectedStatus = leaveFilter.value;

    document.querySelectorAll(
        '#managerLeaveTable tbody tr[data-status]'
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

if (leaveSearch && leaveFilter) {
    leaveSearch.addEventListener('input', filterManagerLeaves);
    leaveFilter.addEventListener('change', filterManagerLeaves);
}
</script>

<?php require __DIR__ . '/../includes/account_widget.php'; ?>

</body>
</html>