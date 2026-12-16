<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';

global $pdo;

date_default_timezone_set('Asia/Manila');

$user = current_user();

if (!$user) {
    header('Location: ../index.php');
    exit;
}

$role = (string) ($user['role_name'] ?? '');
$actorId = (int) ($user['id'] ?? 0);

$isAdmin = $role === 'administrator';
$isHR = $role === 'hr_officer';
$isHRManagement = $isAdmin || $isHR;
$isEmployee = $role === 'employee';
$isDepartmentManager = $role === 'department_manager';

$canReview = $isAdmin || $isHR || $isDepartmentManager;

$managerDepartmentId = null;

if ($isDepartmentManager) {
    $stmt = $pdo->prepare(
        'SELECT department_id
         FROM users
         WHERE id = ?
           AND is_active = 1
           AND deleted_at IS NULL
         LIMIT 1'
    );

    $stmt->execute([$actorId]);
    $managerDepartmentId = $stmt->fetchColumn();

    if (!$managerDepartmentId) {
        http_response_code(403);
        exit('Your account has no assigned department. Please contact HR/Admin.');
    }

    $managerDepartmentId = (int) $managerDepartmentId;
}

if (!$isHRManagement && !$isEmployee && !$isDepartmentManager) {
    http_response_code(403);
    exit('Access denied.');
}

$leaveTypes = ['Vacation', 'Sick', 'Emergency', 'Personal', 'Other'];
$today = date('Y-m-d');
$leaveLink = '/mcdonalds_hr_payroll/pages/leave.php';

function leaveAudit(
    PDO $pdo,
    int $actor,
    ?int $target,
    string $action,
    int $id
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs
         (actor_user_id, target_user_id, action, details)
         VALUES (?, ?, ?, ?)'
    );

    $stmt->execute([
        $actor,
        $target,
        $action,
        'Leave request #' . $id
    ]);
}

function checkedDate(string $text): DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

    if (!$d || $d->format('Y-m-d') !== $text) {
        throw new RuntimeException('Invalid leave date.');
    }

    return $d;
}

function positiveId(mixed $value): int
{
    $id = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if (!$id) {
        throw new RuntimeException('Invalid record ID.');
    }

    return (int) $id;
}

function notifyLeaveRole(
    PDO $pdo,
    string $roleName,
    ?int $departmentId,
    string $title,
    string $message,
    string $link,
    int $requestId
): void {
    $sql = "
        SELECT u.id
        FROM users u
        INNER JOIN roles r ON r.id = u.role_id
        WHERE r.role_name = ?
          AND u.is_active = 1
          AND u.deleted_at IS NULL
    ";

    $params = [$roleName];

    if ($departmentId !== null) {
        $sql .= ' AND u.department_id = ?';
        $params[] = $departmentId;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
        notification_create(
            $pdo,
            (int) $recipientId,
            $title,
            $message,
            'leave',
            $link,
            'leave',
            $requestId
        );
    }
}

function notifyLeaveEmployee(
    PDO $pdo,
    ?int $employeeUserId,
    int $requestId,
    string $leaveType,
    string $decision,
    string $note,
    string $link
): void {
    if (!$employeeUserId || $employeeUserId <= 0) {
        return;
    }

    $message = 'Your leave request #' . $requestId .
        ' (' . $leaveType . ') has been ' .
        strtolower($decision) . '.';

    if ($note !== '') {
        $message .= ' Review note: ' . $note;
    }

    notification_create(
        $pdo,
        $employeeUserId,
        'Leave Request ' . $decision,
        $message,
        'leave',
        $link,
        'leave',
        $requestId
    );
}

/*
|--------------------------------------------------------------------------
| PROCESS REQUESTS
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $message = 'Unable to process request.';
    $kind = 'error';

    try {
        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh the page.'
            );
        }

        $action = (string) ($_POST['action'] ?? '');

        $pdo->beginTransaction();

        /*
        |--------------------------------------------------------------------------
        | EMPLOYEE SUBMITS LEAVE
        |--------------------------------------------------------------------------
        */
        if ($action === 'request' && $isEmployee) {
            $type = (string) ($_POST['leave_type'] ?? '');

            $start = checkedDate(
                (string) ($_POST['start_date'] ?? '')
            );

            $end = checkedDate(
                (string) ($_POST['end_date'] ?? '')
            );

            $reason = trim(
                (string) ($_POST['reason'] ?? '')
            );

            if (!in_array($type, $leaveTypes, true)) {
                throw new RuntimeException('Choose a leave type.');
            }

            if ($start > $end) {
                throw new RuntimeException(
                    'End date cannot be before start date.'
                );
            }

            if ($start->format('Y-m-d') < $today) {
                throw new RuntimeException(
                    'Choose today or a future date.'
                );
            }

            if ($start->diff($end)->days + 1 > 60) {
                throw new RuntimeException(
                    'Maximum is 60 calendar days per request in this prototype.'
                );
            }

            if (strlen($reason) < 10 || strlen($reason) > 1000) {
                throw new RuntimeException(
                    'Reason must be 10–1000 characters.'
                );
            }

            $stmt = $pdo->prepare(
                "SELECT id, department_id
                 FROM employees
                 WHERE user_id = ?
                   AND employment_status = 'Active'
                   AND deleted_at IS NULL
                 LIMIT 1
                 FOR UPDATE"
            );

            $stmt->execute([$actorId]);
            $employee = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$employee) {
                throw new RuntimeException(
                    'Your Employee login must be linked to an active employee record.'
                );
            }

            $employeeId = (int) $employee['id'];
            $employeeDepartmentId = (int) $employee['department_id'];

            $stmt = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM leave_requests
                 WHERE employee_id = ?
                   AND deleted_at IS NULL
                   AND status IN ('Pending', 'Pending Manager Review', 'Pending HR Review', 'Pending Admin Review', 'Approved')
                   AND start_date <= ?
                   AND end_date >= ?"
            );

            $stmt->execute([
                $employeeId,
                $end->format('Y-m-d'),
                $start->format('Y-m-d')
            ]);

            if ((int) $stmt->fetchColumn() > 0) {
                throw new RuntimeException(
                    'You already have an overlapping pending/approved request.'
                );
            }

            $stmt = $pdo->prepare(
                "INSERT INTO leave_requests
                 (
                    employee_id,
                    leave_type,
                    start_date,
                    end_date,
                    reason,
                    status,
                    approval_stage
                 )
                 VALUES (?, ?, ?, ?, ?, 'Pending', 'manager')"
            );

            $stmt->execute([
                $employeeId,
                $type,
                $start->format('Y-m-d'),
                $end->format('Y-m-d'),
                $reason
            ]);

            $requestId = (int) $pdo->lastInsertId();

            leaveAudit(
                $pdo,
                $actorId,
                $actorId,
                'LEAVE_REQUEST',
                $requestId
            );

            $employeeName = (string) $user['full_name'];

            $notificationMessage =
                $employeeName .
                ' submitted a ' . $type .
                ' leave request from ' .
                $start->format('M d, Y') .
                ' to ' .
                $end->format('M d, Y') .
                '. Please review this request.';

            notifyLeaveRole(
                $pdo,
                'department_manager',
                $employeeDepartmentId,
                'New Department Leave Request',
                $notificationMessage,
                $leaveLink,
                $requestId
            );

            $message = 'Leave request submitted! It is now waiting for your Department Manager review.';

        /*
        |--------------------------------------------------------------------------
        | EMPLOYEE CANCELS REQUEST
        |--------------------------------------------------------------------------
        */
        } elseif ($action === 'cancel' && $isEmployee) {
            $id = positiveId($_POST['request_id'] ?? null);

            $stmt = $pdo->prepare(
                'SELECT lr.status, lr.approval_stage
                 FROM leave_requests lr
                 INNER JOIN employees e ON e.id = lr.employee_id
                 WHERE lr.id = ?
                   AND e.user_id = ?
                   AND lr.deleted_at IS NULL
                 FOR UPDATE'
            );

            $stmt->execute([$id, $actorId]);
            $request = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$request ||
                $request['status'] !== 'Pending' ||
                $request['approval_stage'] !== 'manager'
            ) {
                throw new RuntimeException(
                    'You can only cancel a request that is still waiting for Department Manager review.'
                );
            }

            $stmt = $pdo->prepare(
                "UPDATE leave_requests
                 SET status = 'Cancelled',
                     approval_stage = 'completed'
                 WHERE id = ?"
            );

            $stmt->execute([$id]);

            leaveAudit(
                $pdo,
                $actorId,
                $actorId,
                'LEAVE_CANCEL',
                $id
            );

            $message = 'Leave request cancelled.';

        /*
        |--------------------------------------------------------------------------
        | MANAGER / HR / ADMIN REVIEW
        |--------------------------------------------------------------------------
        */
        } elseif ($action === 'review' && $canReview) {
            $id = positiveId($_POST['request_id'] ?? null);

            $decision = (string) ($_POST['decision'] ?? '');
            $paid = (string) ($_POST['is_paid'] ?? '');
            $note = trim((string) ($_POST['review_note'] ?? ''));

            if (!in_array($decision, ['Approved', 'Rejected'], true)) {
                throw new RuntimeException('Invalid decision.');
            }

            if (strlen($note) > 255) {
                throw new RuntimeException('Review note is too long.');
            }

            if ($decision === 'Rejected' && strlen($note) < 5) {
                throw new RuntimeException(
                    'Please give a reason for rejection.'
                );
            }

            $stmt = $pdo->prepare(
                'SELECT
                    lr.*,
                    e.user_id,
                    e.department_id,
                    e.full_name
                 FROM leave_requests lr
                 INNER JOIN employees e ON e.id = lr.employee_id
                 WHERE lr.id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$id]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$r ||
                $r['deleted_at'] !== null ||
                $r['status'] !== 'Pending'
            ) {
                throw new RuntimeException(
                    'This leave request is no longer pending or has been archived.'
                );
            }

            $stage = (string) ($r['approval_stage'] ?? '');

            if ($stage === 'manager') {
                if (!$isDepartmentManager) {
                    throw new RuntimeException(
                        'This request is waiting for Department Manager review.'
                    );
                }

                if ((int) $r['department_id'] !== $managerDepartmentId) {
                    throw new RuntimeException(
                        'You can only review leave requests from your assigned department.'
                    );
                }
            } elseif ($stage === 'hr') {
                if (!$isHR) {
                    throw new RuntimeException(
                        'This request is waiting for HR Officer review.'
                    );
                }
            } elseif ($stage === 'admin') {
                if (!$isAdmin) {
                    throw new RuntimeException(
                        'This request is waiting for Administrator final approval.'
                    );
                }
            } else {
                throw new RuntimeException(
                    'Invalid approval stage for this leave request.'
                );
            }

            if ($stage === 'admin' && $decision === 'Approved') {
                if (!in_array($paid, ['0', '1'], true)) {
                    throw new RuntimeException(
                        'Administrator must choose Paid or Unpaid.'
                    );
                }
            }

            if ($decision === 'Approved' && $stage === 'admin') {
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM leave_requests
                     WHERE employee_id = ?
                       AND id <> ?
                       AND deleted_at IS NULL
                       AND status = 'Approved'
                       AND start_date <= ?
                       AND end_date >= ?"
                );

                $stmt->execute([
                    $r['employee_id'],
                    $id,
                    $r['end_date'],
                    $r['start_date']
                ]);

                if ((int) $stmt->fetchColumn() > 0) {
                    throw new RuntimeException(
                        'An approved leave already covers these dates.'
                    );
                }
            }

            $employeeUserId = $r['user_id'] === null
                ? null
                : (int) $r['user_id'];

            if ($decision === 'Rejected') {
                if ($stage === 'manager') {
                    $stmt = $pdo->prepare(
                        "UPDATE leave_requests
                         SET status = 'Rejected',
                             approval_stage = 'completed',
                             manager_reviewed_by = ?,
                             manager_reviewed_at = NOW(),
                             manager_review_note = ?,
                             review_note = ?,
                             reviewed_by = ?,
                             reviewed_at = NOW()
                         WHERE id = ?"
                    );
                } elseif ($stage === 'hr') {
                    $stmt = $pdo->prepare(
                        "UPDATE leave_requests
                         SET status = 'Rejected',
                             approval_stage = 'completed',
                             hr_reviewed_by = ?,
                             hr_reviewed_at = NOW(),
                             hr_review_note = ?,
                             review_note = ?,
                             reviewed_by = ?,
                             reviewed_at = NOW()
                         WHERE id = ?"
                    );
                } else {
                    $stmt = $pdo->prepare(
                        "UPDATE leave_requests
                         SET status = 'Rejected',
                             approval_stage = 'completed',
                             review_note = ?,
                             reviewed_by = ?,
                             reviewed_at = NOW()
                         WHERE id = ?"
                    );
                }

                if ($stage === 'manager' || $stage === 'hr') {
                    $stmt->execute([
                        $actorId,
                        $note,
                        $note,
                        $actorId,
                        $id
                    ]);
                } else {
                    $stmt->execute([
                        $note,
                        $actorId,
                        $id
                    ]);
                }

                leaveAudit(
                    $pdo,
                    $actorId,
                    $employeeUserId,
                    strtoupper($stage) . '_LEAVE_REJECT',
                    $id
                );

                notifyLeaveEmployee(
                    $pdo,
                    $employeeUserId,
                    $id,
                    (string) $r['leave_type'],
                    'Rejected',
                    $note,
                    $leaveLink
                );

                $message = 'Leave request rejected. The employee has been notified.';

            } elseif ($stage === 'manager') {
                $stmt = $pdo->prepare(
                    "UPDATE leave_requests
                     SET status = 'Pending',
                         approval_stage = 'hr',
                         manager_reviewed_by = ?,
                         manager_reviewed_at = NOW(),
                         manager_review_note = ?
                     WHERE id = ?"
                );

                $stmt->execute([
                    $actorId,
                    $note !== '' ? $note : null,
                    $id
                ]);

                leaveAudit(
                    $pdo,
                    $actorId,
                    $employeeUserId,
                    'MANAGER_LEAVE_APPROVE_FORWARD_HR',
                    $id
                );

                $notificationMessage =
                    'Department Manager approved leave request #' .
                    $id . ' for ' . $r['full_name'] .
                    '. Please review and forward this request.';

                notifyLeaveRole(
                    $pdo,
                    'hr_officer',
                    null,
                    'Leave Request Awaiting HR Review',
                    $notificationMessage,
                    $leaveLink,
                    $id
                );

                $message = 'Leave request approved and forwarded to HR Officer.';

            } elseif ($stage === 'hr') {
                $stmt = $pdo->prepare(
                    "UPDATE leave_requests
                     SET status = 'Pending',
                         approval_stage = 'admin',
                         hr_reviewed_by = ?,
                         hr_reviewed_at = NOW(),
                         hr_review_note = ?
                     WHERE id = ?"
                );

                $stmt->execute([
                    $actorId,
                    $note !== '' ? $note : null,
                    $id
                ]);

                leaveAudit(
                    $pdo,
                    $actorId,
                    $employeeUserId,
                    'HR_LEAVE_APPROVE_FORWARD_ADMIN',
                    $id
                );

                $notificationMessage =
                    'HR Officer approved leave request #' .
                    $id . ' for ' . $r['full_name'] .
                    '. Administrator final review is required.';

                notifyLeaveRole(
                    $pdo,
                    'administrator',
                    null,
                    'Leave Request Awaiting Final Approval',
                    $notificationMessage,
                    $leaveLink,
                    $id
                );

                $message = 'Leave request approved and forwarded to Administrator.';

            } elseif ($stage === 'admin') {
                $stmt = $pdo->prepare(
                    "UPDATE leave_requests
                     SET status = 'Approved',
                         approval_stage = 'completed',
                         is_paid = ?,
                         review_note = ?,
                         reviewed_by = ?,
                         reviewed_at = NOW()
                     WHERE id = ?"
                );

                $stmt->execute([
                    (int) $paid,
                    $note !== '' ? $note : null,
                    $actorId,
                    $id
                ]);

                leaveAudit(
                    $pdo,
                    $actorId,
                    $employeeUserId,
                    'ADMIN_LEAVE_FINAL_APPROVAL',
                    $id
                );

                notifyLeaveEmployee(
                    $pdo,
                    $employeeUserId,
                    $id,
                    (string) $r['leave_type'],
                    'Approved',
                    $note,
                    $leaveLink
                );

                $message = 'Leave request finally approved. The employee has been notified.';
            }

        /*
        |--------------------------------------------------------------------------
        | ARCHIVE / RESTORE
        |--------------------------------------------------------------------------
        */
        } elseif (
            in_array($action, ['archive', 'restore'], true) &&
            $isHRManagement
        ) {
            $id = positiveId($_POST['request_id'] ?? null);

            $stmt = $pdo->prepare(
                'SELECT lr.*, e.user_id
                 FROM leave_requests lr
                 INNER JOIN employees e ON e.id = lr.employee_id
                 WHERE lr.id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$id]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$r) {
                throw new RuntimeException('Leave record not found.');
            }

            if ($action === 'archive') {
                if ($r['deleted_at'] !== null) {
                    throw new RuntimeException('Already archived.');
                }

                $stmt = $pdo->prepare(
                    'UPDATE leave_requests
                     SET deleted_at = NOW()
                     WHERE id = ?'
                );

                $log = 'LEAVE_ARCHIVE';
                $message = 'Leave request archived. Find it under Archived.';

            } else {
                if ($r['deleted_at'] === null) {
                    throw new RuntimeException('Record is not archived.');
                }

                if (
                    in_array(
                        $r['status'],
                        ['Pending', 'Pending Manager Review', 'Pending HR Review', 'Pending Admin Review', 'Approved'],
                        true
                    )
                ) {
                    $check = $pdo->prepare(
                        "SELECT COUNT(*)
                         FROM leave_requests
                         WHERE employee_id = ?
                           AND id <> ?
                           AND deleted_at IS NULL
                           AND status IN ('Pending', 'Pending Manager Review', 'Pending HR Review', 'Pending Admin Review', 'Approved')
                           AND start_date <= ?
                           AND end_date >= ?"
                    );

                    $check->execute([
                        $r['employee_id'],
                        $id,
                        $r['end_date'],
                        $r['start_date']
                    ]);

                    if ((int) $check->fetchColumn() > 0) {
                        throw new RuntimeException(
                            'Cannot restore: dates overlap another active leave request.'
                        );
                    }
                }

                $stmt = $pdo->prepare(
                    'UPDATE leave_requests
                     SET deleted_at = NULL
                     WHERE id = ?'
                );

                $log = 'LEAVE_RESTORE';
                $message = 'Leave request restored.';
            }

            $stmt->execute([$id]);

            if ($action === 'archive') {
                notification_delete_related(
                    $pdo,
                    'leave',
                    $id
                );
            }

            leaveAudit(
                $pdo,
                $actorId,
                $r['user_id'] === null ? null : (int) $r['user_id'],
                $log,
                $id
            );

        } else {
            throw new RuntimeException(
                'Not authorized for this action.'
            );
        }

        $pdo->commit();
        $kind = 'success';

    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $e->getMessage();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log($e->getMessage());
        $message = 'Database error. Check the leave_requests table and PHP error log.';
    }

    $_SESSION['leave_flash'] = [$kind, $message];

    header('Location: leave.php', true, 303);
    exit;
}

/*
|--------------------------------------------------------------------------
| LOAD REQUESTS
|--------------------------------------------------------------------------
*/
$flash = $_SESSION['leave_flash'] ?? null;
unset($_SESSION['leave_flash']);

$sql = '
    SELECT
        lr.*,
        e.full_name,
        e.employee_code,
        e.department_id,
        d.department_name
    FROM leave_requests lr
    INNER JOIN employees e ON e.id = lr.employee_id
    INNER JOIN departments d ON d.id = e.department_id
';

if ($isHRManagement) {
    $requests = $pdo->query(
        $sql .
        ' ORDER BY lr.created_at DESC, lr.id DESC
          LIMIT 300'
    )->fetchAll(PDO::FETCH_ASSOC);

} elseif ($isDepartmentManager) {
    $stmt = $pdo->prepare(
        $sql .
        ' WHERE e.department_id = ?
          ORDER BY lr.created_at DESC, lr.id DESC
          LIMIT 300'
    );

    $stmt->execute([$managerDepartmentId]);
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

} else {
    $stmt = $pdo->prepare(
        $sql .
        ' WHERE e.user_id = ?
          ORDER BY lr.created_at DESC, lr.id DESC
          LIMIT 300'
    );

    $stmt->execute([$actorId]);
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$pending = 0;
$approved = 0;
$activeCount = 0;

foreach ($requests as $r) {
    if ($r['deleted_at'] !== null) {
        continue;
    }

    $activeCount++;

    if ($r['status'] === 'Pending') {
        $pending++;
    }

    if ($r['status'] === 'Approved') {
        $approved++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Leave Management | McDonald's San Pedro Bayan</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.dashboard-layout {
    min-height: 100vh;
}

.dashboard-main {
    min-width: 0;
    width: 100%;
    box-sizing: border-box;
}

.leave-content {
    width: 100%;
    max-width: 1400px;
    margin: 0 auto;
    box-sizing: border-box;
}

.leave-heading {
    margin: 28px 0 20px;
}

.leave-heading h1 {
    font-size: 32px;
    margin: 0 0 7px;
}

/* =========================================================
   LEAVE STATISTICS CONTAINERS
========================================================= */

.leave-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
    margin: 20px 0;
}

.leave-stats > .dashboard-card {
    display: block !important;
    width: 100%;
    min-width: 0;
    min-height: 110px;
    padding: 22px 24px !important;
    background: #FFFFFF !important;
    border: 1px solid #E5E7EB !important;
    border-radius: 16px !important;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05) !important;
    box-sizing: border-box;
}

.leave-stats > .dashboard-card strong {
    display: block;
    color: #DA291C;
    font-size: 31px;
    margin-top: 8px;
}

/* =========================================================
   LEAVE PANELS - MATCH ATTENDANCE CONTAINER DESIGN
========================================================= */

.leave-panel {
    display: block !important;
    width: 100%;
    max-width: 100%;
    margin: 20px 0;
    padding: 24px !important;
    background: #FFFFFF !important;
    border: 1px solid #E5E7EB !important;
    border-radius: 16px !important;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05) !important;
    box-sizing: border-box;
}

.leave-panel h2 {
    font-size: 23px;
    margin: 0 0 18px;
}

/* =========================================================
   LEAVE FORM
========================================================= */

.leave-form {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px 16px;
    width: 100%;
}

.leave-field {
    min-width: 0;
}

.leave-field label {
    display: block;
    font-weight: 600;
    margin: 0 0 8px;
}

.leave-field input,
.leave-field select,
.leave-field textarea,
.leave-search,
.leave-filter {
    width: 100%;
    max-width: 100%;
    padding: 12px;
    border: 1px solid var(--border);
    border-radius: 9px;
    background: white;
    color: var(--text);
    font: inherit;
    box-sizing: border-box;
}

.leave-field textarea {
    resize: vertical;
    min-height: 90px;
}

.leave-wide {
    grid-column: 1 / -1;
}

/* =========================================================
   BUTTONS
========================================================= */

.leave-btn {
    background: #DA291C;
    color: white;
    border: 0;
    border-radius: 9px;
    padding: 11px 16px;
    font-weight: 700;
    cursor: pointer;
}

.leave-btn:hover {
    background: #B51F16;
}

.leave-btn.secondary {
    background: #FFC72C;
    color: #252525;
}

.leave-btn.danger {
    background: #f9e7e7;
    color: #9b3434;
}

.leave-tools {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
    margin: 14px 0;
}

.leave-search {
    flex: 2;
    min-width: 200px;
}

.leave-filter {
    flex: 1;
    min-width: 155px;
}

/* =========================================================
   LEAVE TABLE
========================================================= */

.leave-scroll {
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
}

.leave-table {
    width: 100%;
    min-width: 870px;
    border-collapse: collapse;
}

.leave-table th,
.leave-table td {
    padding: 14px 10px;
    text-align: left;
    vertical-align: top;
    border-bottom: 1px solid var(--border);
    font-size: 15px;
}

.leave-table small {
    display: block;
    color: var(--muted);
    margin-top: 5px;
}

.leave-status {
    display: inline-block;
    border-radius: 20px;
    padding: 7px 11px;
    background: #fff3cd;
    color: #795b20;
    font-weight: bold;
    font-size: 13px;
}

.leave-status.Rejected,
.leave-status.Cancelled,
.leave-status.Archived {
    background: #f9e7e7;
    color: #9b3434;
}

.leave-status.Approved {
    background: #e7f3e8;
    color: #245b2b;
}

/* =========================================================
   NOTIFICATIONS AND NOTES
========================================================= */

.leave-notice {
    padding: 14px;
    border-radius: 10px;
    margin: 16px 0;
}

.leave-notice.success {
    background: #e7f3e8;
    color: #245b2b;
}

.leave-notice.error {
    background: #f9e7e7;
    color: #9b3434;
}

.leave-note {
    color: var(--muted);
    font-size: 14px;
    line-height: 1.6;
}

/* =========================================================
   LEAVE DIALOGS
========================================================= */

.leave-dialog {
    width: min(460px, 95vw);
    border: 1px solid #E5E7EB;
    border-radius: 16px;
    padding: 24px;
    color: var(--text);
    background: #FFFFFF;
    box-shadow: 0 15px 45px rgba(0, 0, 0, 0.18);
    box-sizing: border-box;
}

.leave-dialog::backdrop {
    background: rgba(15, 25, 18, .5);
}

.leave-dialog h3 {
    margin: 0 0 14px;
}

.leave-dialog p {
    line-height: 1.6;
}

.leave-dialog label {
    display: block;
    font-weight: 600;
    margin: 12px 0 8px;
}

.leave-dialog select,
.leave-dialog textarea {
    width: 100%;
    padding: 11px;
    border: 1px solid var(--border);
    border-radius: 9px;
    background: white;
    box-sizing: border-box;
}

.leave-dialog textarea {
    min-height: 80px;
}

.leave-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 20px;
}

.leave-dots {
    width: 38px;
    height: 38px;
    border-radius: 9px;
    border: 1px solid var(--border);
    background: #FFC72C;
    font-size: 24px;
    cursor: pointer;
}

.leave-table tr[hidden] {
    display: none;
}

.dialog-btn {
    padding: 10px 15px;
    border: 1px solid var(--border);
    border-radius: 9px;
    background: white;
    cursor: pointer;
}

/* =========================================================
   LOGOUT DIALOG
========================================================= */

#logoutDialog {
    width: min(420px, calc(100vw - 32px));
    max-width: 420px;
    box-sizing: border-box;
    padding: 26px;
    border: 1px solid var(--border);
    border-radius: 18px;
    background: #ffffff;
    color: #252525;
    box-shadow: 0 18px 55px rgba(0, 0, 0, .22);
}

#logoutDialog::backdrop {
    background: rgba(0, 0, 0, .55);
    backdrop-filter: blur(2px);
}

#logoutDialog h3 {
    margin: 0 0 10px;
    color: #252525;
    font-size: 21px;
    font-weight: 800;
}

#logoutDialog p {
    margin: 0;
    color: #555555;
    line-height: 1.6;
}

#logoutDialog .dialog-actions {
    display: flex !important;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
    width: 100%;
    margin-top: 24px;
}

#logoutDialog .dialog-actions form {
    display: flex !important;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: auto !important;
    min-width: 0;
    margin: 0 !important;
    padding: 0 !important;
}

#logoutDialog .dialog-actions button {
    display: inline-flex !important;
    align-items: center;
    justify-content: center;
    visibility: visible !important;
    opacity: 1 !important;
    position: static !important;
    width: auto !important;
    min-width: 105px;
    min-height: 42px;
    height: auto !important;
    padding: 11px 18px !important;
    border: 1px solid #d7d7d7 !important;
    border-radius: 9px !important;
    font-family: inherit;
    font-size: 14px !important;
    font-weight: 700 !important;
    line-height: 1.3 !important;
    letter-spacing: normal !important;
    text-align: center;
    text-indent: 0 !important;
    text-transform: none !important;
    white-space: nowrap !important;
    overflow: visible !important;
    clip: auto !important;
    cursor: pointer;
    box-sizing: border-box;
}

#logoutDialog .dialog-actions .dialog-btn {
    background: #ffffff !important;
    color: #252525 !important;
}

#logoutDialog .dialog-actions .dialog-btn.confirm {
    background: var(--confirm) !important;
    color: #ffffff !important;
    border-color: var(--confirm) !important;
}

#logoutDialog .dialog-actions .dialog-btn.confirm:hover {
    background: var(--confirm-dark) !important;
    border-color: var(--confirm-dark) !important;
}

#logoutDialog .dialog-actions .dialog-btn:focus-visible {
    outline: 3px solid rgba(255, 199, 44, .8);
    outline-offset: 3px;
}

/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 850px) {
    .dashboard-main {
        padding: 18px !important;
    }

    .leave-panel {
        padding: 18px !important;
    }
}

@media (max-width: 760px) {
    .leave-stats,
    .leave-form {
        grid-template-columns: 1fr;
    }

    .leave-wide {
        grid-column: auto;
    }
}

@media (max-width: 600px) {
    .dashboard-main {
        padding: 12px !important;
    }

    .leave-panel {
        padding: 15px !important;
    }

    .leave-heading h1 {
        font-size: 26px;
    }

    .leave-tools {
        flex-direction: column;
    }

    .leave-search,
    .leave-filter {
        width: 100%;
        min-width: 0;
    }

    #logoutDialog .dialog-actions {
        gap: 8px;
    }

    #logoutDialog .dialog-actions button {
        min-width: 95px;
        padding: 11px 13px !important;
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
        <div class="muted">HR &amp; Payroll Management System</div>
    </div>

    <span class="role-tag">
        <?= escape(ucwords(str_replace('_', ' ', $role))) ?>
    </span>
</header>

<div class="leave-content">

    <div class="leave-heading">
        <h1>
            <?php
            if ($isHRManagement) {
                echo 'Leave Management';
            } elseif ($isDepartmentManager) {
                echo 'Department Leave Requests';
            } else {
                echo 'My Leave Requests';
            }
            ?>
        </h1>

        <p class="muted">
            <?php
            if ($isHRManagement) {
                echo 'Review and manage employee leave requests.';
            } elseif ($isDepartmentManager) {
                echo 'Review leave requests submitted by employees in your assigned department.';
            } else {
                echo 'Submit leave requests and track their status.';
            }
            ?>
        </p>
    </div>

    <?php if ($flash): ?>
        <div class="leave-notice <?= escape($flash[0]) ?>">
            <?= escape($flash[1]) ?>
        </div>
    <?php endif; ?>

    <div class="leave-stats">
        <div class="dashboard-card">
            <span class="muted">Requests</span>
            <strong><?= $activeCount ?></strong>
        </div>

        <div class="dashboard-card">
            <span class="muted">Pending</span>
            <strong><?= $pending ?></strong>
        </div>

        <div class="dashboard-card">
            <span class="muted">Approved</span>
            <strong><?= $approved ?></strong>
        </div>
    </div>

    <?php if ($isEmployee): ?>
    <section class="dashboard-card leave-panel">
        <h2>Request Leave</h2>

        <form method="POST" action="leave.php" class="leave-form">
            <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
            <input type="hidden" name="action" value="request">

            <div class="leave-field">
                <label for="leaveType">Leave Type</label>
                <select id="leaveType" name="leave_type" required>
                    <option value="">Select Leave Type</option>
                    <?php foreach ($leaveTypes as $type): ?>
                        <option value="<?= escape($type) ?>"><?= escape($type) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="leave-field">
                <label for="leaveStart">Start Date</label>
                <input id="leaveStart" name="start_date" type="date" min="<?= escape($today) ?>" required>
            </div>

            <div class="leave-field">
                <label for="leaveEnd">End Date</label>
                <input id="leaveEnd" name="end_date" type="date" min="<?= escape($today) ?>" required>
            </div>

            <div class="leave-field leave-wide">
                <label for="leaveReason">Reason</label>
                <textarea id="leaveReason" name="reason" minlength="10" maxlength="1000" required></textarea>
            </div>

            <div class="leave-wide">
                <button class="leave-btn" type="submit">Submit Leave Request</button>
            </div>
        </form>

        <p class="leave-note">
            Requests for today or later, up to 60 calendar days.
            Paid or Unpaid is decided by the Administrator during final approval.
        </p>
    </section>
    <?php endif; ?>

    <section class="dashboard-card leave-panel">
        <h2>
            <?php
            if ($isHRManagement) {
                echo 'All Leave Requests';
            } elseif ($isDepartmentManager) {
                echo 'My Department Leave Requests';
            } else {
                echo 'My Leave History';
            }
            ?>
        </h2>

        <div class="leave-tools">
            <input class="leave-search" type="search" id="leaveSearch" placeholder="Search employee or leave type...">

            <select class="leave-filter" id="leaveFilter">
                <option value="">All Statuses</option>
                <option value="Pending">Pending</option>
                <option value="Approved">Approved</option>
                <option value="Rejected">Rejected</option>
                <option value="Cancelled">Cancelled</option>
                <option value="Archived">Archived</option>
            </select>
        </div>

        <div class="leave-scroll">
            <table class="leave-table" id="leaveTable">
                <thead>
                    <tr>
                        <?php if ($canReview): ?>
                            <th>Employee</th>
                        <?php endif; ?>
                        <th>Type</th>
                        <th>Dates</th>
                        <th>Reason</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>
                <?php if (!$requests): ?>
                    <tr>
                        <td colspan="<?= $canReview ? 6 : 5 ?>">
                            <span class="muted">No leave requests found.</span>
                        </td>
                    </tr>
                <?php endif; ?>

                <?php foreach ($requests as $r): ?>
                    <?php
                    $archived = $r['deleted_at'] !== null;
                    $stage = (string) ($r['approval_stage'] ?? '');
                    $isPending = $r['status'] === 'Pending';

                    $canActOnRequest = !$archived && $isPending && (
                        ($isDepartmentManager && $stage === 'manager'
                            && (int) $r['department_id'] === $managerDepartmentId)
                        || ($isHR && $stage === 'hr')
                        || ($isAdmin && $stage === 'admin')
                    );

                    $stageLabel = [
                        'manager' => 'Waiting for Department Manager',
                        'hr' => 'Waiting for HR Officer',
                        'admin' => 'Waiting for Administrator',
                        'completed' => 'Completed'
                    ][$stage] ?? 'Unknown Stage';
                    ?>

                    <tr
                        data-status="<?= escape($r['status']) ?>"
                        data-archived="<?= $archived ? '1' : '0' ?>"
                    >
                        <?php if ($canReview): ?>
                            <td>
                                <strong><?= escape($r['full_name']) ?></strong>
                                <small>
                                    <?= escape($r['employee_code'] . ' · ' . $r['department_name']) ?>
                                </small>
                            </td>
                        <?php endif; ?>

                        <td>
                            <?= escape($r['leave_type']) ?>
                            <small>
                                Filed <?= escape(date('M d, Y', strtotime($r['created_at']))) ?>
                            </small>
                        </td>

                        <td>
                            <?= escape($r['start_date']) ?>
                            <small>to <?= escape($r['end_date']) ?></small>
                        </td>

                        <td><?= nl2br(escape($r['reason'])) ?></td>

                        <td>
                            <span class="leave-status <?= $archived ? 'Archived' : escape($r['status']) ?>">
                                <?= $archived ? 'Archived' : escape($r['status']) ?>
                            </span>

                            <?php if (!$archived && $isPending): ?>
                                <small><?= escape($stageLabel) ?></small>
                            <?php endif; ?>

                            <?php if ($r['status'] === 'Approved'): ?>
                                <small>
                                    <?= (int) $r['is_paid'] === 1 ? 'Paid' : 'Unpaid' ?> Leave
                                </small>
                            <?php endif; ?>

                            <?php if (!empty($r['manager_review_note'])): ?>
                                <small>Manager: <?= escape($r['manager_review_note']) ?></small>
                            <?php endif; ?>

                            <?php if (!empty($r['hr_review_note'])): ?>
                                <small>HR: <?= escape($r['hr_review_note']) ?></small>
                            <?php endif; ?>

                            <?php if (!empty($r['review_note'])): ?>
                                <small>Final review: <?= escape($r['review_note']) ?></small>
                            <?php endif; ?>
                        </td>

                        <td>
                            <?php if ($canActOnRequest): ?>
                                <button
                                    type="button"
                                    class="leave-btn"
                                    data-id="<?= (int) $r['id'] ?>"
                                    data-name="<?= escape($r['full_name']) ?>"
                                    data-decision="Approved"
                                    data-stage="<?= escape($stage) ?>"
                                    onclick="openReview(this)"
                                ><?= $stage === 'admin' ? 'Final Approve' : 'Approve & Forward' ?></button>

                                <button
                                    type="button"
                                    class="leave-btn danger"
                                    data-id="<?= (int) $r['id'] ?>"
                                    data-name="<?= escape($r['full_name']) ?>"
                                    data-decision="Rejected"
                                    data-stage="<?= escape($stage) ?>"
                                    onclick="openReview(this)"
                                >Reject</button>

                            <?php elseif (
                                $isEmployee &&
                                !$archived &&
                                $isPending &&
                                $stage === 'manager'
                            ): ?>
                                <button
                                    type="button"
                                    class="leave-btn secondary"
                                    data-id="<?= (int) $r['id'] ?>"
                                    onclick="openCancel(this)"
                                >Cancel</button>
                            <?php endif; ?>

                            <?php if ($isHRManagement): ?>
                                <button
                                    type="button"
                                    class="leave-dots"
                                    aria-label="Leave actions"
                                    data-id="<?= (int) $r['id'] ?>"
                                    data-archived="<?= $archived ? '1' : '0' ?>"
                                    onclick="openArchive(this)"
                                >⋮</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <p class="leave-note">
            Approval follows this sequence: Department Manager → HR Officer → Administrator.
            Only the assigned reviewer for the current stage can approve or reject the request.
        </p>
    </section>
</div>
</main>
</div>

<?php if ($canReview): ?>
<dialog class="leave-dialog" id="reviewDialog">
    <h3>Review Leave Request</h3>
    <p id="reviewTitle"></p>

    <form method="POST" action="leave.php">
        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
        <input type="hidden" name="action" value="review">
        <input type="hidden" name="request_id" id="reviewId">
        <input type="hidden" name="decision" id="reviewDecision">

        <div id="paidGroup" hidden>
            <label for="paidOption">Paid or Unpaid</label>
            <select id="paidOption" name="is_paid">
                <option value="">Select classification</option>
                <option value="1">Paid</option>
                <option value="0">Unpaid</option>
            </select>
        </div>

        <label for="reviewNote">Review Note</label>
        <textarea id="reviewNote" name="review_note" maxlength="255"></textarea>

        <div class="leave-actions">
            <button type="button" class="dialog-btn" onclick="reviewDialog.close()">Cancel</button>
            <button type="submit" class="leave-btn" id="reviewSubmit">Confirm</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php if ($isHRManagement): ?>
<dialog class="leave-dialog" id="archiveDialog">
    <h3>Leave Record Actions</h3>
    <p id="archiveMessage"></p>

    <div class="leave-actions">
        <button class="dialog-btn" type="button" onclick="archiveDialog.close()">Cancel</button>
        <button class="leave-btn danger" id="openArchiveConfirm" type="button">Delete</button>
    </div>
</dialog>

<dialog class="leave-dialog" id="archiveConfirmDialog">
    <h3 id="archiveTitle">Confirm Delete</h3>
    <p id="archiveConfirmMessage"></p>

    <form method="POST" action="leave.php">
        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
        <input type="hidden" name="request_id" id="archiveId">
        <input type="hidden" name="action" id="archiveAction">

        <div class="leave-actions">
            <button class="dialog-btn" type="button" onclick="archiveConfirmDialog.close()">Cancel</button>
            <button class="leave-btn danger" type="submit" id="archiveSubmit">Yes, Delete</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php if ($isEmployee): ?>
<dialog class="leave-dialog" id="cancelDialog">
    <h3>Cancel Leave Request?</h3>
    <p>This will cancel your request while it is still waiting for Department Manager review.</p>

    <form method="POST" action="leave.php">
        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
        <input type="hidden" name="action" value="cancel">
        <input type="hidden" name="request_id" id="cancelId">

        <div class="leave-actions">
            <button class="dialog-btn" type="button" onclick="cancelDialog.close()">Back</button>
            <button class="leave-btn danger" type="submit">Yes, Cancel</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<dialog class="confirm-dialog" id="logoutDialog">
    <h3>Confirm Logout</h3>
    <p>Are you sure you want to log out?</p>

    <div class="dialog-actions">
        <form method="dialog">
            <button class="dialog-btn" type="submit">Cancel</button>
        </form>

        <form action="../logout.php" method="POST">
            <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
            <button class="dialog-btn confirm" type="submit">Log Out</button>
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
    openLogout.addEventListener('click', (event) => {
        event.preventDefault();

        if (!logoutDialog.open) {
            logoutDialog.showModal();
        }
    });
}

function filterLeaves() {
    const searchInput = document.getElementById('leaveSearch');
    const filterInput = document.getElementById('leaveFilter');

    const q = searchInput.value.toLowerCase().trim();
    const status = filterInput.value;

    document.querySelectorAll('#leaveTable tbody tr[data-status]').forEach(row => {
        const archived = row.dataset.archived === '1';

        const matchesStatus = status === 'Archived'
            ? archived
            : !archived && (!status || row.dataset.status === status);

        const matchesSearch = row.textContent.toLowerCase().includes(q);

        row.hidden = !matchesStatus || !matchesSearch;
    });
}

document.getElementById('leaveSearch').addEventListener('input', filterLeaves);
document.getElementById('leaveFilter').addEventListener('change', filterLeaves);
filterLeaves();

<?php if ($canReview): ?>
const reviewDialog = document.getElementById('reviewDialog');

function openReview(button) {
    const approve = button.dataset.decision === 'Approved';
    const stage = button.dataset.stage;
    const isFinalAdmin = stage === 'admin';

    document.getElementById('reviewId').value = button.dataset.id;
    document.getElementById('reviewDecision').value = button.dataset.decision;

    document.getElementById('reviewTitle').textContent =
        (approve ? 'Approve' : 'Reject') +
        ' request for ' + button.dataset.name + '?';

    const paidGroup = document.getElementById('paidGroup');
    const paidOption = document.getElementById('paidOption');

    paidGroup.hidden = !(approve && isFinalAdmin);
    paidOption.required = approve && isFinalAdmin;
    paidOption.value = '';

    const note = document.getElementById('reviewNote');
    note.required = !approve;
    note.value = '';

    document.getElementById('reviewSubmit').textContent =
        approve
            ? (isFinalAdmin ? 'Final Approve' : 'Approve & Forward')
            : 'Reject';

    reviewDialog.showModal();
}
<?php endif; ?>

<?php if ($isHRManagement): ?>
const archiveDialog = document.getElementById('archiveDialog');
const archiveConfirmDialog = document.getElementById('archiveConfirmDialog');

let selectedArchive = null;

function openArchive(button) {
    selectedArchive = {
        id: button.dataset.id,
        archived: button.dataset.archived === '1'
    };

    document.getElementById('archiveMessage').textContent =
        'Leave request #' + selectedArchive.id;

    document.getElementById('openArchiveConfirm').textContent =
        selectedArchive.archived ? 'Restore' : 'Delete';

    archiveDialog.showModal();
}

document.getElementById('openArchiveConfirm').addEventListener('click', () => {
    if (!selectedArchive) {
        return;
    }

    document.getElementById('archiveId').value = selectedArchive.id;

    document.getElementById('archiveAction').value =
        selectedArchive.archived ? 'restore' : 'archive';

    document.getElementById('archiveTitle').textContent =
        selectedArchive.archived ? 'Restore Record?' : 'Delete Record?';

    document.getElementById('archiveConfirmMessage').textContent =
        (selectedArchive.archived ? 'Restore' : 'Archive') +
        ' leave request #' + selectedArchive.id + '?';

    document.getElementById('archiveSubmit').textContent =
        selectedArchive.archived ? 'Yes, Restore' : 'Yes, Delete';

    archiveDialog.close();
    archiveConfirmDialog.showModal();
});
<?php endif; ?>

<?php if ($isEmployee): ?>
const cancelDialog = document.getElementById('cancelDialog');

function openCancel(button) {
    document.getElementById('cancelId').value = button.dataset.id;
    cancelDialog.showModal();
}

const startDate = document.getElementById('leaveStart');
const endDate = document.getElementById('leaveEnd');

if (startDate && endDate) {
    startDate.addEventListener('change', () => {
        endDate.min = startDate.value || '<?= escape($today) ?>';

        if (endDate.value && endDate.value < startDate.value) {
            endDate.value = '';
        }
    });
}
<?php endif; ?>
</script>

<?php require __DIR__ . '/../includes/account_widget.php'; ?>

</body>
</html>
