<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

date_default_timezone_set('Asia/Manila');

$user = require_login();
$role = (string)($user['role_name'] ?? '');
$userId = (int)($user['id'] ?? 0);
$departmentId = (int)($user['department_id'] ?? 0);

$isHR = in_array($role, ['administrator', 'hr_officer'], true);
$isManager = $role === 'department_manager';
$isEmployee = $role === 'employee';
$canManageShifts = $isHR || $isManager;
$showEmployeeColumns = $isHR || $isManager;

if (!$canManageShifts && !$isEmployee) {
    http_response_code(403);
    exit('403 Forbidden: Attendance access denied.');
}

function attendanceLog(PDO $pdo, int $actor, ?int $target, string $action, string $details): void {
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (actor_user_id, target_user_id, action, details)
         VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$actor, $target, $action, $details]);
}

function attendanceTime(?string $value): string {
    return $value ? date('h:i A', strtotime($value)) : '—';
}

function attendanceDate(?string $value): string {
    return $value ? date('Y-m-d', strtotime($value)) : '—';
}

function attendanceStatus(array $shift): string {
    if (!empty($shift['time_in']) && !empty($shift['time_out'])) {
        return 'Present';
    }

    if (!empty($shift['time_in'])) {
        return 'Clocked In';
    }

    if (!empty($shift['approved_leave_id'])) {
        return (int)($shift['leave_paid'] ?? 0) === 1
            ? 'Approved Paid Leave'
            : 'Approved Unpaid Leave';
    }

    if (time() > strtotime($shift['ends_at'])) {
        return 'Possible Absence';
    }

    return 'Scheduled';
}

function attendanceDateTime(string $date, string $time): ?DateTimeImmutable {
    if ($time === '') {
        return null;
    }

    $value = $date . 'T' . $time;

    $result = DateTimeImmutable::createFromFormat(
        '!Y-m-d\TH:i',
        $value,
        new DateTimeZone('Asia/Manila')
    );

    if (!$result || $result->format('Y-m-d\TH:i') !== $value) {
        throw new RuntimeException('Invalid attendance date or time.');
    }

    return $result;
}

function attendanceShiftSchedule(string $dateText, string $startText, string $endText): array {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateText);

    if (!$date || $date->format('Y-m-d') !== $dateText) {
        throw new RuntimeException('Select a valid shift date.');
    }

    if (
        !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $startText) ||
        !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $endText)
    ) {
        throw new RuntimeException('Enter valid shift start and end times.');
    }

    $start = new DateTimeImmutable($dateText . ' ' . $startText);
    $end = new DateTimeImmutable($dateText . ' ' . $endText);

    if ($end <= $start) {
        $end = $end->modify('+1 day');
    }

    $hours = ($end->getTimestamp() - $start->getTimestamp()) / 3600;

    if ($hours < 1 || $hours > 16) {
        throw new RuntimeException('Shift must be between 1 and 16 hours.');
    }

    return [$dateText, $start, $end];
}

/*
|--------------------------------------------------------------------------
| POST ACTIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $kind = 'error';
    $message = 'Action failed.';

    try {
        if (!valid_csrf()) {
            throw new RuntimeException('Invalid request. Please refresh the page.');
        }

        $action = (string)($_POST['action'] ?? '');
        $actor = $userId;

        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));

        if ($action === 'schedule') {
            if (!$canManageShifts) {
                throw new RuntimeException('You are not allowed to assign shifts.');
            }

            if ($isManager && $departmentId <= 0) {
                throw new RuntimeException('Your account has no assigned department.');
            }

            $employeeId = filter_var(
                $_POST['employee_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            $dateText = trim((string)($_POST['shift_date'] ?? ''));
            $startText = trim((string)($_POST['start_time'] ?? ''));
            $endText = trim((string)($_POST['end_time'] ?? ''));

            [$dateText, $start, $end] = attendanceShiftSchedule($dateText, $startText, $endText);

            if (!$employeeId) {
                throw new RuntimeException('Select an employee.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                "SELECT id, user_id, department_id
                 FROM employees
                 WHERE id = ? AND employment_status = 'Active'
                 LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([$employeeId]);
            $employee = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$employee) {
                throw new RuntimeException('Select an active employee.');
            }

            if ($isManager && (int)$employee['department_id'] !== $departmentId) {
                throw new RuntimeException('You can only assign shifts to employees in your department.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO employee_shifts
                 (employee_id, shift_date, starts_at, ends_at, created_by)
                 VALUES (?, ?, ?, ?, ?)'
            );

            $stmt->execute([
                $employeeId,
                $dateText,
                $start->format('Y-m-d H:i:s'),
                $end->format('Y-m-d H:i:s'),
                $actor
            ]);

            attendanceLog(
                $pdo,
                $actor,
                $employee['user_id'] !== null ? (int)$employee['user_id'] : null,
                'SHIFT_ASSIGN',
                'Assigned shift for employee #' . $employeeId . ' on ' . $dateText
            );

            $pdo->commit();

            $kind = 'success';
            $message = 'Shift assigned successfully.';

        } elseif ($action === 'edit_shift') {
            if (!$canManageShifts) {
                throw new RuntimeException('You are not allowed to edit shifts.');
            }

            if ($isManager && $departmentId <= 0) {
                throw new RuntimeException('Your account has no assigned department.');
            }

            $shiftId = filter_var($_POST['shift_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $employeeId = filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if (!$shiftId || !$employeeId) {
                throw new RuntimeException('Select a valid shift and employee.');
            }

            $dateText = trim((string)($_POST['shift_date'] ?? ''));
            $startText = trim((string)($_POST['start_time'] ?? ''));
            $endText = trim((string)($_POST['end_time'] ?? ''));

            [$dateText, $start, $end] = attendanceShiftSchedule($dateText, $startText, $endText);

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT s.id, s.employee_id, s.shift_date, s.starts_at, s.ends_at,
                        e.user_id, e.department_id, a.id AS attendance_id
                 FROM employee_shifts s
                 JOIN employees e ON e.id = s.employee_id
                 LEFT JOIN attendance_records a ON a.shift_id = s.id
                 WHERE s.id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$shiftId]);
            $existingShift = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$existingShift) {
                throw new RuntimeException('Assigned shift not found.');
            }

            if ($isManager && (int)$existingShift['department_id'] !== $departmentId) {
                throw new RuntimeException('You can only edit shifts in your department.');
            }

            $stmt = $pdo->prepare(
                "SELECT id, user_id, department_id
                 FROM employees
                 WHERE id = ?
                   AND (employment_status = 'Active' OR id = ?)
                 LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([$employeeId, (int)$existingShift['employee_id']]);
            $employee = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$employee) {
                throw new RuntimeException('Select an active employee.');
            }

            if ($isManager && (int)$employee['department_id'] !== $departmentId) {
                throw new RuntimeException('You can only assign shifts to employees in your department.');
            }

            if (
                $existingShift['attendance_id'] !== null &&
                (
                    (int)$existingShift['employee_id'] !== $employeeId ||
                    $existingShift['shift_date'] !== $dateText
                )
            ) {
                throw new RuntimeException('A shift with attendance cannot be reassigned or moved to another date.');
            }

            $stmt = $pdo->prepare(
                'UPDATE employee_shifts
                 SET employee_id = ?, shift_date = ?, starts_at = ?, ends_at = ?
                 WHERE id = ?'
            );
            $stmt->execute([
                $employeeId,
                $dateText,
                $start->format('Y-m-d H:i:s'),
                $end->format('Y-m-d H:i:s'),
                $shiftId
            ]);

            attendanceLog(
                $pdo,
                $actor,
                $employee['user_id'] !== null ? (int)$employee['user_id'] : null,
                'SHIFT_EDIT',
                'Updated shift #' . $shiftId . ' for employee #' . $employeeId . ' on ' . $dateText
            );

            $pdo->commit();

            $kind = 'success';
            $message = 'Assigned shift updated successfully.';

        } elseif ($action === 'manual_save') {
            if (!$isHR) {
                throw new RuntimeException('Only HR/Admin can enter attendance manually.');
            }

            $shiftId = filter_var($_POST['shift_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $dateText = trim((string)($_POST['attendance_date'] ?? ''));
            $timeInText = trim((string)($_POST['manual_time_in'] ?? ''));
            $timeOutText = trim((string)($_POST['manual_time_out'] ?? ''));

            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateText);

            if (!$shiftId || !$date || $date->format('Y-m-d') !== $dateText) {
                throw new RuntimeException('Select a valid employee shift and date.');
            }

            $postedIn = attendanceDateTime($dateText, $timeInText);
            $postedOut = attendanceDateTime($dateText, $timeOutText);

            if (!$postedIn && !$postedOut) {
                throw new RuntimeException('Enter Time In or Time Out.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT s.id, s.employee_id, s.shift_date, s.starts_at, s.ends_at,
                        e.user_id, a.id AS attendance_id, a.time_in, a.time_out
                 FROM employee_shifts s
                 JOIN employees e ON e.id = s.employee_id
                 LEFT JOIN attendance_records a ON a.shift_id = s.id
                 WHERE s.id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$shiftId]);
            $shift = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$shift) {
                throw new RuntimeException('Assigned shift not found.');
            }

            if ($shift['shift_date'] !== $dateText) {
                throw new RuntimeException('The selected date does not match the assigned shift.');
            }

            $in = $postedIn ?? ($shift['time_in'] ? new DateTimeImmutable($shift['time_in']) : null);
            $out = $postedOut ?? ($shift['time_out'] ? new DateTimeImmutable($shift['time_out']) : null);

            if (!$in) {
                throw new RuntimeException('A Time In is required before Time Out.');
            }

            if ($out && $out <= $in) {
                throw new RuntimeException('Time Out must be later than Time In.');
            }

            if ($in > $now || ($out && $out > $now)) {
                throw new RuntimeException('Attendance entries cannot be in the future.');
            }

            $lower = (new DateTimeImmutable($shift['starts_at']))->modify('-4 hours');
            $upper = (new DateTimeImmutable($shift['ends_at']))->modify('+24 hours');

            if ($in < $lower || $in > $upper || ($out && $out > $upper)) {
                throw new RuntimeException('Attendance entry is outside the allowed shift recording window.');
            }

            if ($shift['attendance_id'] !== null) {
                $stmt = $pdo->prepare(
                    'UPDATE attendance_records SET time_in = ?, time_out = ? WHERE id = ?'
                );
                $stmt->execute([
                    $in->format('Y-m-d H:i:s'),
                    $out ? $out->format('Y-m-d H:i:s') : null,
                    $shift['attendance_id']
                ]);
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO attendance_records (shift_id, time_in, time_out) VALUES (?, ?, ?)'
                );
                $stmt->execute([
                    $shiftId,
                    $in->format('Y-m-d H:i:s'),
                    $out ? $out->format('Y-m-d H:i:s') : null
                ]);
            }

            attendanceLog(
                $pdo,
                $actor,
                $shift['user_id'] !== null ? (int)$shift['user_id'] : null,
                'ATTENDANCE_MANUAL',
                'HR/Admin recorded or corrected attendance for shift #' . $shiftId
            );

            $pdo->commit();

            $kind = 'success';
            $message = 'Attendance record saved successfully.';

        } elseif ($action === 'delete_shift') {
            if (!$canManageShifts) {
                throw new RuntimeException('You are not allowed to delete shifts.');
            }

            if ($isManager && $departmentId <= 0) {
                throw new RuntimeException('Your account has no assigned department.');
            }

            $shiftId = filter_var($_POST['shift_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if (!$shiftId) {
                throw new RuntimeException('Invalid assigned shift.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'SELECT s.id, s.employee_id, s.shift_date, e.user_id, e.department_id,
                        a.id AS attendance_id
                 FROM employee_shifts s
                 JOIN employees e ON e.id = s.employee_id
                 LEFT JOIN attendance_records a ON a.shift_id = s.id
                 WHERE s.id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$shiftId]);
            $shift = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$shift) {
                throw new RuntimeException('Shift assignment not found.');
            }

            if ($isManager && (int)$shift['department_id'] !== $departmentId) {
                throw new RuntimeException('You can only delete shifts in your department.');
            }

            if ($shift['attendance_id'] !== null) {
                throw new RuntimeException('Cannot delete a shift with recorded attendance.');
            }

            $stmt = $pdo->prepare('DELETE FROM employee_shifts WHERE id = ?');
            $stmt->execute([$shiftId]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Shift could not be deleted.');
            }

            attendanceLog(
                $pdo,
                $actor,
                $shift['user_id'] !== null ? (int)$shift['user_id'] : null,
                'SHIFT_DELETE',
                'Deleted unrecorded shift #' . $shiftId
            );

            $pdo->commit();

            $kind = 'success';
            $message = 'Assigned shift deleted successfully.';

        } elseif ($action === 'clock_in' || $action === 'clock_out') {
            if (!$isEmployee) {
                throw new RuntimeException('Only employees can clock in/out for themselves.');
            }

            $shiftId = filter_var($_POST['shift_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if (!$shiftId) {
                throw new RuntimeException('Invalid shift.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                "SELECT s.starts_at, s.ends_at, a.id AS attendance_id, a.time_in, a.time_out
                 FROM employee_shifts s
                 JOIN employees e ON e.id = s.employee_id
                 LEFT JOIN attendance_records a ON a.shift_id = s.id
                 WHERE s.id = ?
                   AND e.user_id = ?
                   AND e.employment_status = 'Active'
                 FOR UPDATE"
            );
            $stmt->execute([$shiftId, $actor]);
            $shift = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$shift) {
                throw new RuntimeException('This shift does not belong to your active employee account.');
            }

            $nowTs = $now->getTimestamp();
            $startTs = strtotime($shift['starts_at']);
            $endTs = strtotime($shift['ends_at']);

            if ($action === 'clock_in') {
                if ($shift['time_in']) {
                    throw new RuntimeException('Already timed in.');
                }

                if ($nowTs < $startTs - 3600 || $nowTs > $endTs) {
                    throw new RuntimeException('Time In opens 60 minutes before the shift and closes at shift end.');
                }

                $stmt = $pdo->prepare('INSERT INTO attendance_records (shift_id, time_in) VALUES (?, ?)');
                $stmt->execute([$shiftId, $now->format('Y-m-d H:i:s')]);

                $auditAction = 'TIME_IN';
                $message = 'Time In recorded!';
            } else {
                if (!$shift['time_in'] || $shift['time_out']) {
                    throw new RuntimeException('Time In is required; Time Out can be recorded once.');
                }

                if ($nowTs < strtotime($shift['time_in']) || $nowTs > $endTs + 86400) {
                    throw new RuntimeException('Time Out is outside the allowed window.');
                }

                $stmt = $pdo->prepare(
                    'UPDATE attendance_records
                     SET time_out = ?
                     WHERE shift_id = ? AND time_out IS NULL'
                );
                $stmt->execute([$now->format('Y-m-d H:i:s'), $shiftId]);

                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException('Time Out could not be recorded.');
                }

                $auditAction = 'TIME_OUT';
                $message = 'Time Out recorded!';
            }

            attendanceLog($pdo, $actor, $actor, $auditAction, 'Employee attendance for shift #' . $shiftId);

            $pdo->commit();
            $kind = 'success';

        } else {
            throw new RuntimeException('Unknown action.');
        }

    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = $e->getMessage();

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($e->getMessage());
        $message = $e->getCode() === '23000'
            ? 'This employee already has a shift or attendance record.'
            : 'Database error. Please check your Attendance tables.';

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($e->getMessage());
        $message = 'Something went wrong. Please try again.';
    }

    $_SESSION['attendance_flash'] = ['kind' => $kind, 'message' => $message];

    header('Location: attendance.php', true, 303);
    exit;
}

/*
|--------------------------------------------------------------------------
| LOAD DATA
|--------------------------------------------------------------------------
*/

$flash = $_SESSION['attendance_flash'] ?? null;
unset($_SESSION['attendance_flash']);

$employees = [];
$shifts = [];
$manualShifts = [];

if ($canManageShifts) {
    if ($isManager) {
        $stmt = $pdo->prepare(
            "SELECT id, employee_code, full_name
             FROM employees
             WHERE employment_status = 'Active' AND department_id = ?
             ORDER BY full_name"
        );
        $stmt->execute([$departmentId]);
        $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $employees = $pdo->query(
            "SELECT id, employee_code, full_name
             FROM employees
             WHERE employment_status = 'Active'
             ORDER BY full_name"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    $shiftScope = $isManager ? 'WHERE e.department_id = ?' : '';

    if ($isHR) {
        $stmt = $pdo->query(
            "SELECT s.id, s.employee_id, s.shift_date, s.starts_at, s.ends_at,
                    a.id AS attendance_id
             FROM employee_shifts s
             JOIN employees e ON e.id = s.employee_id
             LEFT JOIN attendance_records a ON a.shift_id = s.id
             WHERE s.ends_at >= NOW()
               AND e.employment_status = 'Active'
             ORDER BY s.shift_date ASC, s.starts_at ASC"
        );
        $manualShifts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $stmt = $pdo->prepare(
        "SELECT s.*, e.full_name, e.employee_code, e.user_id, e.department_id,
                d.department_name, a.id AS attendance_id, a.time_in, a.time_out,
                lr.id AS approved_leave_id, lr.is_paid AS leave_paid
         FROM employee_shifts s
         JOIN employees e ON e.id = s.employee_id
         JOIN departments d ON d.id = e.department_id
         LEFT JOIN attendance_records a ON a.shift_id = s.id
         LEFT JOIN leave_requests lr
           ON lr.employee_id = s.employee_id
          AND lr.status = 'Approved'
          AND s.shift_date BETWEEN lr.start_date AND lr.end_date
         $shiftScope
         ORDER BY s.shift_date DESC, s.id DESC
         LIMIT 200"
    );
    $stmt->execute($isManager ? [$departmentId] : []);
    $shifts = $stmt->fetchAll(PDO::FETCH_ASSOC);

} else {
    $stmt = $pdo->prepare(
        "SELECT s.*, e.full_name, e.employee_code, e.user_id, d.department_name,
                a.time_in, a.time_out,
                lr.id AS approved_leave_id, lr.is_paid AS leave_paid
         FROM employee_shifts s
         JOIN employees e ON e.id = s.employee_id
         JOIN departments d ON d.id = e.department_id
         LEFT JOIN attendance_records a ON a.shift_id = s.id
         LEFT JOIN leave_requests lr
           ON lr.employee_id = s.employee_id
          AND lr.status = 'Approved'
          AND s.shift_date BETWEEN lr.start_date AND lr.end_date
         WHERE e.user_id = ?
           AND e.employment_status = 'Active'
         ORDER BY s.shift_date DESC, s.id DESC
         LIMIT 200"
    );
    $stmt->execute([$userId]);
    $shifts = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$nowTs = time();
$complete = 0;
$possibleAbsence = 0;
$nextShift = null;

foreach ($shifts as $shift) {
    $state = attendanceStatus($shift);

    if ($state === 'Present' && !empty($shift['time_out'])) {
        $complete++;
    }

    if ($state === 'Possible Absence') {
        $possibleAbsence++;
    }

    if (
        $isEmployee &&
        !$nextShift &&
        $nowTs >= strtotime($shift['starts_at']) - 3600 &&
        $nowTs <= strtotime($shift['ends_at']) + 86400
    ) {
        $nextShift = $shift;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Attendance | McDonald's San Pedro Bayan</title>
<link rel="stylesheet" href="../css/style.css">

<style>
.shift-delete-dialog {
    width: min(420px, calc(100% - 32px));
    padding: 0;
    border: 1px solid #e7e7e7;
    border-radius: 14px;
    background: #fff;
    color: #242424;
    box-shadow: 0 15px 45px rgba(0, 0, 0, .20);
}

.shift-delete-dialog::backdrop {
    background: rgba(0, 0, 0, .55);
}

.shift-delete-content {
    padding: 25px;
}

.shift-delete-content h3 {
    margin: 0 0 10px;
    font-size: 19px;
    color: #242424;
}

.shift-delete-content p {
    margin: 0;
    color: #777;
    font-size: 14px;
    line-height: 1.6;
}

.shift-delete-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 25px;
}

.shift-delete-btn {
    min-width: 90px;
    height: 39px;
    padding: 0 17px;
    border: 0;
    border-radius: 7px;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
}

.shift-delete-btn.cancel {
    background: #eeeeee;
    color: #555;
}

.shift-delete-btn.cancel:hover {
    background: #dedede;
}

.shift-delete-btn.confirm {
    background: #bd001f;
    color: #fff;
}

.shift-delete-btn.confirm:hover {
    background: #990019;
}

.attendance-page {
    width: 100%;
    max-width: 1500px;
    margin: 0 auto;
}

.att-title {
    margin: 18px 0 22px;
}

.att-title h1 {
    margin: 0 0 5px;
    font-size: 27px;
    color: #242424;
}

.att-title p {
    margin: 0;
    font-size: 14px;
    color: #777;
}

.att-notice {
    padding: 13px 16px;
    border-radius: 9px;
    margin-bottom: 18px;
    font-size: 14px;
    font-weight: 600;
}

.att-notice.success {
    background: #e7f0e8;
    color: #526d57;
}

.att-notice.error {
    background: #f9e7e7;
    color: #9b3434;
}

.att-panel {
    background: #fff;
    border: 1px solid #e7e7e7;
    border-radius: 12px;
    box-shadow: 0 2px 8px rgba(0,0,0,.035);
    padding: 17px;
    margin-bottom: 18px;
}

.att-panel h2 {
    font-size: 18px;
    margin: 0 0 14px;
    color: #242424;
}

.att-form {
    display: grid;
    grid-template-columns: 1.25fr 1.25fr 1fr .8fr .8fr auto;
    gap: 10px;
    align-items: end;
}

.att-field label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    color: #555;
    margin-bottom: 7px;
}

.att-field input,
.att-field select {
    width: 100%;
    height: 43px;
    border: 1px solid #dedede;
    border-radius: 8px;
    padding: 9px 11px;
    background: #fff;
    color: #333;
    font-size: 13px;
    outline: none;
}

.att-field input:focus,
.att-field select:focus {
    border-color: #bd001f;
    box-shadow: 0 0 0 2px rgba(189,0,31,.08);
}

.att-field-note {
    display: block;
    margin-top: 6px;
    color: #777;
    font-size: 11px;
    line-height: 1.4;
}

.att-btn {
    height: 43px;
    padding: 0 20px;
    border: 0;
    border-radius: 8px;
    background: #bd001f;
    color: #fff;
    font-weight: 700;
    font-size: 13px;
    cursor: pointer;
    white-space: nowrap;
}

.att-btn:hover {
    background: #990019;
}

.att-btn:disabled {
    opacity: .5;
    cursor: not-allowed;
}

.att-table-wrap {
    overflow-x: auto;
}

.att-table {
    width: 100%;
    min-width: 850px;
    border-collapse: collapse;
}

.att-table th {
    background: #fafafa;
    color: #666;
    font-size: 12px;
    font-weight: 700;
    text-align: left;
    padding: 12px 10px;
    border-bottom: 1px solid #e9e9e9;
    white-space: nowrap;
}

.att-table td {
    color: #333;
    font-size: 12px;
    padding: 12px 10px;
    border-bottom: 1px solid #eeeeee;
    vertical-align: middle;
}

.att-table tbody tr:hover {
    background: #fafafa;
}

.att-table small {
    display: block;
    color: #888;
    margin-top: 4px;
    font-size: 11px;
}

.att-tag {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 20px;
    background: #e7f0e8;
    color: #526d57;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
}

.att-tag.warn {
    background: #fff3d8;
    color: #88631e;
}

.att-tag.danger {
    background: #f9e7e7;
    color: #a33333;
}

.att-tag.leave {
    background: #e8edf9;
    color: #435a8b;
}

.att-tag.neutral {
    background: #eeeeee;
    color: #666;
}

.att-stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 13px;
    margin-bottom: 18px;
}

.att-stat {
    background: #fff;
    border: 1px solid #e8e8e8;
    border-radius: 10px;
    padding: 15px 17px;
}

.att-stat span {
    display: block;
    color: #777;
    font-size: 12px;
}

.att-stat strong {
    display: block;
    color: #333;
    font-size: 25px;
    margin-top: 5px;
}

.att-note {
    color: #888;
    font-size: 12px;
    line-height: 1.6;
    margin: 12px 0 0;
}

.att-actions {
    display: flex;
    gap: 7px;
    align-items: center;
}

.att-small-btn {
    border: 0;
    border-radius: 7px;
    padding: 7px 10px;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
}

.att-shift-actions {
    display: grid;
    gap: 7px;
    min-width: 220px;
}

.att-edit-shift summary {
    display: inline-block;
    list-style: none;
    background: #e9eef5;
    color: #334155;
    cursor: pointer;
}

.att-edit-shift summary::-webkit-details-marker {
    display: none;
}

.att-edit-form {
    display: grid;
    gap: 8px;
    margin-top: 8px;
    padding: 10px;
    border: 1px solid #e3e5e8;
    border-radius: 8px;
    background: #fff;
}

.att-edit-form label {
    display: grid;
    gap: 4px;
    color: #555;
    font-size: 11px;
    font-weight: 700;
}

.att-edit-form input,
.att-edit-form select {
    width: 100%;
    min-height: 34px;
    padding: 6px 8px;
    border: 1px solid #dedede;
    border-radius: 6px;
    font: inherit;
}

.att-small-btn.delete {
    background: #f9e7e7;
    color: #9b3434;
}

.att-small-btn.delete:disabled {
    opacity: .4;
    cursor: not-allowed;
}

.clock-box {
    padding: 18px;
    border-radius: 10px;
    background: #f7f8f6;
    border: 1px solid #e5e9e4;
}

.clock-box strong {
    font-size: 16px;
}

.clock-box form {
    margin-top: 13px;
}

.clock-box .att-note {
    margin-bottom: 0;
}

@media(max-width: 1100px) {
    .att-form {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media(max-width: 700px) {
    .att-stats {
        grid-template-columns: 1fr;
    }

    .att-form {
        grid-template-columns: 1fr;
    }

    .att-title h1 {
        font-size: 23px;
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

        <div class="attendance-page">

            <div class="att-title">
                <h1><?= $isHR
                    ? 'Attendance & Shift Logs'
                    : ($isManager ? 'Department Attendance & Shift Management' : 'My Attendance') ?></h1>
                <p>
                    <?= $isHR
                        ? 'Web punch & HR manual entry active (no biometric hardware device configured).'
                        : ($isManager
                            ? 'Manage assigned shifts and review attendance for your department.'
                            : 'View your assigned shifts and record your attendance.') ?>
                </p>
            </div>

            <?php if ($flash): ?>
                <div class="att-notice <?= escape($flash['kind']) ?>">
                    <?= escape($flash['message']) ?>
                </div>
            <?php endif; ?>

            <div class="att-stats">
                <div class="att-stat">
                    <span>Displayed Shifts</span>
                    <strong><?= count($shifts) ?></strong>
                </div>

                <div class="att-stat">
                    <span>Completed</span>
                    <strong><?= $complete ?></strong>
                </div>

                <div class="att-stat">
                    <span>Possible Absences</span>
                    <strong><?= $possibleAbsence ?></strong>
                </div>
            </div>

            <?php if ($isHR): ?>
                <section class="att-panel">
                    <h2>Manual / Admin Attendance Entry</h2>

                    <form class="att-form" method="POST" action="attendance.php" id="manualAttendanceForm">
                        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                        <input type="hidden" name="action" value="manual_save">

                        <div class="att-field">
                            <label for="manualEmployee">Employee</label>
                            <select id="manualEmployee" required>
                                <option value="">Select Employee</option>
                                <?php foreach ($employees as $employee): ?>
                                    <option value="<?= (int)$employee['id'] ?>">
                                        <?= escape($employee['employee_code'] . ' - ' . $employee['full_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="att-field">
                            <label for="manualShift">Shift</label>
                            <select id="manualShift" name="shift_id" required disabled>
                                <option value="">Select Employee First</option>
                                <?php foreach ($manualShifts as $shift): ?>
                                    <option
                                        value="<?= (int)$shift['id'] ?>"
                                        data-employee="<?= (int)$shift['employee_id'] ?>"
                                        data-date="<?= escape($shift['shift_date']) ?>"
                                    >
                                        <?= escape(
                                            date('M j, Y', strtotime($shift['shift_date'])) .
                                            ' · ' .
                                            date('h:i A', strtotime($shift['starts_at'])) .
                                            ' - ' .
                                            date('h:i A', strtotime($shift['ends_at'])) .
                                            (!empty($shift['attendance_id']) ? ' · Has attendance — correction' : '')
                                        ) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="att-field">
                            <label for="attendanceDate">Date</label>
                            <input type="date" id="attendanceDate" name="attendance_date" required>
                        </div>

                        <div class="att-field">
                            <label for="manualTimeIn">Time In</label>
                            <input type="time" id="manualTimeIn" name="manual_time_in">
                        </div>

                        <div class="att-field">
                            <label for="manualTimeOut">Time Out</label>
                            <input type="time" id="manualTimeOut" name="manual_time_out">
                        </div>

                        <div class="att-field">
                            <label>&nbsp;</label>
                            <button class="att-btn" type="submit">Save Record</button>
                        </div>
                    </form>

                    <p class="att-note">
                        Select an employee and one of their assigned upcoming shifts before saving.
                        Existing attendance entries for an available shift will be updated when corrected.
                    </p>
                </section>
            <?php endif; ?>

            <?php if ($canManageShifts): ?>
                <section class="att-panel">
                    <h2>Assign Employee Shift</h2>

                    <?php if ($isManager && $departmentId <= 0): ?>
                        <p class="att-note">Your account has no assigned department. Contact an Administrator.</p>
                    <?php endif; ?>

                    <form class="att-form" method="POST" action="attendance.php">
                        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                        <input type="hidden" name="action" value="schedule">

                        <div class="att-field">
                            <label for="scheduleEmployee">Employee</label>
                            <select id="scheduleEmployee" name="employee_id" required>
                                <option value="">Select Employee</option>
                                <?php foreach ($employees as $employee): ?>
                                    <option value="<?= (int)$employee['id'] ?>">
                                        <?= escape($employee['employee_code'] . ' - ' . $employee['full_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="att-field">
                            <label for="shiftDate">Shift Date</label>
                            <input type="date" id="shiftDate" name="shift_date" value="<?= date('Y-m-d') ?>" required>
                        </div>

                        <div class="att-field">
                            <label for="startTime">Start Time</label>
                            <input type="time" id="startTime" name="start_time" required>
                        </div>

                        <div class="att-field">
                            <label for="endTime">End Time</label>
                            <input type="time" id="endTime" name="end_time" required>
                        </div>

                        <div class="att-field">
                            <label>&nbsp;</label>
                            <button class="att-btn" type="submit">Assign Shift</button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <?php if ($isEmployee): ?>
                <section class="att-panel">
                    <h2>Time In / Time Out</h2>

                    <?php if ($nextShift): ?>
                        <div class="clock-box">
                            <strong>
                                <?= escape(attendanceDate($nextShift['shift_date'])) ?>
                                ·
                                <?= escape(attendanceTime($nextShift['starts_at'])) ?>
                                -
                                <?= escape(attendanceTime($nextShift['ends_at'])) ?>
                            </strong>

                            <p class="att-note">
                                Time In: <?= escape(attendanceTime($nextShift['time_in'])) ?>
                                ·
                                Time Out: <?= escape(attendanceTime($nextShift['time_out'])) ?>
                            </p>

                            <?php
                            $canIn = !$nextShift['time_in'] &&
                                $nowTs >= strtotime($nextShift['starts_at']) - 3600 &&
                                $nowTs <= strtotime($nextShift['ends_at']);

                            $canOut = $nextShift['time_in'] &&
                                !$nextShift['time_out'] &&
                                $nowTs >= strtotime($nextShift['time_in']) &&
                                $nowTs <= strtotime($nextShift['ends_at']) + 86400;
                            ?>

                            <?php if ($canIn || $canOut): ?>
                                <form method="POST" action="attendance.php">
                                    <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                    <input type="hidden" name="shift_id" value="<?= (int)$nextShift['id'] ?>">
                                    <input type="hidden" name="action" value="<?= $canIn ? 'clock_in' : 'clock_out' ?>">
                                    <button class="att-btn" type="submit">
                                        <?= $canIn ? 'Time In Now' : 'Time Out Now' ?>
                                    </button>
                                </form>
                            <?php else: ?>
                                <p class="att-note">Time In/Out is not available for this shift right now.</p>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <p class="att-note">
                            No assigned shift is currently available for clocking. Please contact HR.
                        </p>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="att-panel">
                <h2><?= $isHR ? 'Attendance Records' : ($isManager ? 'Department Attendance Records' : 'My Shift History') ?></h2>

                <div class="att-table-wrap">
                    <table class="att-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <?php if ($showEmployeeColumns): ?>
                                    <th>Employee</th>
                                <?php endif; ?>
                                <th>Shift</th>
                                <th>Time In / Out</th>
                                <th>Worked Hrs</th>
                                <th>Late (m)</th>
                                <th>Undertime (m)</th>
                                <th>Status</th>
                                <th>Source</th>
                                <?php if ($canManageShifts): ?>
                                    <th>Actions</th>
                                <?php endif; ?>
                            </tr>
                        </thead>

                        <tbody>
                        <?php foreach ($shifts as $shift): ?>
                            <?php
                            $state = attendanceStatus($shift);

                            $inTimestamp = $shift['time_in'] ? strtotime($shift['time_in']) : null;
                            $outTimestamp = $shift['time_out'] ? strtotime($shift['time_out']) : null;

                            $lateMinutes = $inTimestamp
                                ? max(0, (int)floor(($inTimestamp - strtotime($shift['starts_at'])) / 60))
                                : null;

                            $workedHours = ($inTimestamp && $outTimestamp)
                                ? max(0, ($outTimestamp - $inTimestamp) / 3600)
                                : null;

                            $undertimeMinutes = $outTimestamp
                                ? max(0, (int)floor((strtotime($shift['ends_at']) - $outTimestamp) / 60))
                                : null;

                            $tag = 'neutral';

                            if ($state === 'Present' || str_starts_with($state, 'Approved ')) {
                                $tag = 'leave';
                            } elseif ($state === 'Clocked In' || $state === 'Scheduled') {
                                $tag = 'warn';
                            } elseif ($state === 'Possible Absence') {
                                $tag = 'danger';
                            }

                            $source = $shift['time_in'] || $shift['time_out']
                                ? 'HR Manual Entry / Web Punch'
                                : 'Scheduled';
                            ?>

                            <tr>
                                <td><?= escape(attendanceDate($shift['shift_date'])) ?></td>

                                <?php if ($showEmployeeColumns): ?>
                                    <td>
                                        <strong><?= escape($shift['full_name']) ?></strong>
                                        <small>
                                            <?= escape($shift['employee_code']) ?>
                                            ·
                                            <?= escape($shift['department_name']) ?>
                                        </small>
                                    </td>
                                <?php endif; ?>

                                <td>
                                    <?= escape(attendanceTime($shift['starts_at']) . ' - ' . attendanceTime($shift['ends_at'])) ?>
                                </td>

                                <td>
                                    <?= escape(attendanceTime($shift['time_in'])) ?>
                                    -
                                    <?= escape(attendanceTime($shift['time_out'])) ?>
                                </td>

                                <td><?= $workedHours !== null ? number_format($workedHours, 2) : '—' ?></td>
                                <td><?= $lateMinutes !== null ? (string)$lateMinutes : '—' ?></td>
                                <td><?= $undertimeMinutes !== null ? (string)$undertimeMinutes : '—' ?></td>

                                <td>
                                    <span class="att-tag <?= $tag ?>"><?= escape($state) ?></span>
                                </td>

                                <td><?= escape($source) ?></td>

                                <?php if ($canManageShifts): ?>
                                    <td>
                                        <div class="att-shift-actions">
                                            <details class="att-edit-shift">
                                                <summary class="att-small-btn">Edit</summary>

                                                <form method="POST" action="attendance.php" class="att-edit-form">
                                                    <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                                    <input type="hidden" name="action" value="edit_shift">
                                                    <input type="hidden" name="shift_id" value="<?= (int)$shift['id'] ?>">

                                                    <label>
                                                        Employee
                                                        <select name="employee_id" <?= $shift['attendance_id'] !== null ? 'disabled' : '' ?> required>
                                                            <option value="<?= (int)$shift['employee_id'] ?>" selected>
                                                                <?= escape($shift['employee_code'] . ' - ' . $shift['full_name']) ?>
                                                            </option>

                                                            <?php foreach ($employees as $editEmployee): ?>
                                                                <?php if ((int)$editEmployee['id'] === (int)$shift['employee_id']) { continue; } ?>
                                                                <option value="<?= (int)$editEmployee['id'] ?>">
                                                                    <?= escape($editEmployee['employee_code'] . ' - ' . $editEmployee['full_name']) ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                        </select>

                                                        <?php if ($shift['attendance_id'] !== null): ?>
                                                            <input type="hidden" name="employee_id" value="<?= (int)$shift['employee_id'] ?>">
                                                        <?php endif; ?>
                                                    </label>

                                                    <label>
                                                        Shift Date
                                                        <input type="date" name="shift_date" value="<?= escape($shift['shift_date']) ?>" <?= $shift['attendance_id'] !== null ? 'readonly' : '' ?> required>
                                                    </label>

                                                    <label>
                                                        Start Time
                                                        <input type="time" name="start_time" value="<?= escape(date('H:i', strtotime($shift['starts_at']))) ?>" required>
                                                    </label>

                                                    <label>
                                                        End Time
                                                        <input type="time" name="end_time" value="<?= escape(date('H:i', strtotime($shift['ends_at']))) ?>" required>
                                                    </label>

                                                    <?php if ($shift['attendance_id'] !== null): ?>
                                                        <small>Existing attendance keeps this shift tied to its employee and date.</small>
                                                    <?php endif; ?>

                                                    <button class="att-btn" type="submit">Save Changes</button>
                                                </form>
                                            </details>

                                            <form method="POST" action="attendance.php" class="delete-shift-form">
                                                <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                                <input type="hidden" name="action" value="delete_shift">
                                                <input type="hidden" name="shift_id" value="<?= (int)$shift['id'] ?>">

                                                <button
                                                    type="submit"
                                                    class="att-small-btn delete"
                                                    <?= $shift['attendance_id'] !== null ? 'disabled' : '' ?>
                                                >
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$shifts): ?>
                            <tr>
                                <td colspan="<?= $showEmployeeColumns ? 10 : 8 ?>" style="text-align:center;padding:28px;color:#888;">
                                    No attendance records found.
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <p class="att-note">
                    Philippine time. Worked hours are based on recorded Time In and Time Out.
                    Meal breaks and approved overtime are not yet deducted or calculated.
                    Latest 200 shifts are displayed.
                </p>
            </section>

        </div>
    </main>
</div>

<!-- DELETE SHIFT CONFIRMATION -->

<dialog class="shift-delete-dialog" id="deleteShiftDialog">
    <div class="shift-delete-content">
        <h3>Confirm Delete</h3>

        <p>
            Are you sure you want to delete this assigned shift?
            This action cannot be undone.
        </p>

        <div class="shift-delete-actions">
            <button type="button" class="shift-delete-btn cancel" id="cancelDeleteShift">
                Cancel
            </button>

            <button type="button" class="shift-delete-btn confirm" id="confirmDeleteShift">
                Confirm Delete
            </button>
        </div>
    </div>
</dialog>

<!-- LOGOUT CONFIRMATION -->

<dialog class="confirm-dialog" id="logoutDialog">
    <h3>Confirm Logout</h3>
    <p>Are you sure you want to log out?</p>

    <div class="dialog-actions">
        <form method="dialog">
            <button class="dialog-btn" type="submit">Cancel</button>
        </form>

        <form action="../logout.php" method="POST">
            <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
            <button type="submit" class="dialog-btn confirm">Log Out</button>
        </form>
    </div>
</dialog>

<script>
/*
|--------------------------------------------------------------------------
| SIDEBAR
|--------------------------------------------------------------------------
*/

const sidebarToggle = document.getElementById('sidebarToggle');

if (sidebarToggle) {
    sidebarToggle.addEventListener('click', function () {
        document.body.classList.toggle('collapsed');
    });
}

/*
|--------------------------------------------------------------------------
| LOGOUT
|--------------------------------------------------------------------------
*/

const openLogout = document.getElementById('openLogout');
const logoutDialog = document.getElementById('logoutDialog');

if (openLogout && logoutDialog) {
    openLogout.addEventListener('click', function () {
        logoutDialog.showModal();
    });
}

/*
|--------------------------------------------------------------------------
| DELETE SHIFT CONFIRMATION
|--------------------------------------------------------------------------
*/

const deleteShiftDialog = document.getElementById('deleteShiftDialog');
const cancelDeleteShift = document.getElementById('cancelDeleteShift');
const confirmDeleteShift = document.getElementById('confirmDeleteShift');

let pendingDeleteForm = null;

document.querySelectorAll('.delete-shift-form').forEach(function (form) {
    form.addEventListener('submit', function (event) {
        event.preventDefault();

        if (!deleteShiftDialog) {
            return;
        }

        pendingDeleteForm = form;
        deleteShiftDialog.showModal();
    });
});

if (cancelDeleteShift) {
    cancelDeleteShift.addEventListener('click', function () {
        pendingDeleteForm = null;
        deleteShiftDialog.close();
    });
}

if (confirmDeleteShift) {
    confirmDeleteShift.addEventListener('click', function () {
        if (!pendingDeleteForm) {
            return;
        }

        const formToDelete = pendingDeleteForm;
        pendingDeleteForm = null;

        deleteShiftDialog.close();
        formToDelete.submit();
    });
}

if (deleteShiftDialog) {
    deleteShiftDialog.addEventListener('click', function (event) {
        if (event.target === deleteShiftDialog) {
            pendingDeleteForm = null;
            deleteShiftDialog.close();
        }
    });

    deleteShiftDialog.addEventListener('close', function () {
        pendingDeleteForm = null;
    });
}

/*
|--------------------------------------------------------------------------
| MANUAL ATTENDANCE EMPLOYEE / SHIFT FILTER
|--------------------------------------------------------------------------
*/

const manualEmployee = document.getElementById('manualEmployee');
const manualShift = document.getElementById('manualShift');
const attendanceDate = document.getElementById('attendanceDate');

function filterAttendanceShifts() {
    if (!manualEmployee || !manualShift || !attendanceDate) {
        return;
    }

    const employeeId = manualEmployee.value;
    const selectedShiftId = manualShift.value;
    const options = manualShift.querySelectorAll('option');

    let available = false;

    options.forEach(function (option) {
        if (!option.value) {
            option.hidden = false;
            option.disabled = false;
            option.textContent = employeeId ? 'Select Assigned Shift' : 'Select Employee First';
            return;
        }

        const matchesEmployee = employeeId !== '' && option.dataset.employee === employeeId;

        option.hidden = !matchesEmployee;
        option.disabled = !matchesEmployee;

        if (matchesEmployee) {
            available = true;
        }
    });

    if (selectedShiftId) {
        const selectedOption = Array.from(options).find(function (option) {
            return option.value === selectedShiftId;
        });

        if (!selectedOption || selectedOption.disabled) {
            manualShift.value = '';
            attendanceDate.value = '';
        }
    }

    manualShift.disabled = !employeeId || !available;

    if (employeeId && !available) {
        manualShift.options[0].textContent = 'No Upcoming Assigned Shifts';
    }
}

if (manualShift) {
    manualShift.addEventListener('change', function () {
        const selectedOption = manualShift.selectedOptions[0];

        if (selectedOption && selectedOption.value && attendanceDate) {
            attendanceDate.value = selectedOption.dataset.date;
        }
    });
}

if (manualEmployee) {
    manualEmployee.addEventListener('change', function () {
        manualShift.value = '';
        attendanceDate.value = '';
        filterAttendanceShifts();
    });
}

if (attendanceDate) {
    attendanceDate.addEventListener('change', function () {
        const selectedOption = manualShift && manualShift.selectedOptions[0];

        if (
            selectedOption &&
            selectedOption.value &&
            selectedOption.dataset.date !== attendanceDate.value
        ) {
            manualShift.value = '';
        }
    });
}

filterAttendanceShifts();

/*
|--------------------------------------------------------------------------
| PREVENT EMPTY MANUAL ATTENDANCE
|--------------------------------------------------------------------------
*/

const manualForm = document.getElementById('manualAttendanceForm');

if (manualForm) {
    manualForm.addEventListener('submit', function (event) {
        const timeIn = document.getElementById('manualTimeIn').value;
        const timeOut = document.getElementById('manualTimeOut').value;

        if (!manualShift || !manualShift.value) {
            event.preventDefault();
            alert('Select an assigned shift first.');
            return;
        }

        if (!timeIn && !timeOut) {
            event.preventDefault();
            alert('Enter Time In or Time Out.');
        }
    });
}
</script>

<?php require __DIR__ . '/../includes/account_widget.php'; ?>

</body>
</html>