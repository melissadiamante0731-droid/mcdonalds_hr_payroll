<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';

date_default_timezone_set('Asia/Manila');

$user = require_login();

$role = (string)($user['role_name'] ?? '');
$userId = (int)($user['id'] ?? 0);

$isHR = in_array($role, ['administrator', 'hr_officer'], true);
$isApplicant = ($role === 'applicant');

if (!$isHR && !$isApplicant) {
    http_response_code(403);
    exit('Access denied.');
}

$statuses = [
    'submitted',
    'under_review',
    'for_interview',
    'hired',
    'rejected'
];

function recRedirect(): never
{
    header('Location: recruitment.php');
    exit;
}

function recFlash(string $message, string $type = 'success'): void
{
    $_SESSION['recruitment_flash'] = [
        'message' => $message,
        'type' => $type
    ];
}

function recAudit(
    PDO $pdo,
    int $actorId,
    ?int $targetId,
    string $action,
    string $details
): void {
    $stmt = $pdo->prepare("
        INSERT INTO audit_logs
            (actor_user_id, target_user_id, action, details)
        VALUES (?, ?, ?, ?)
    ");

    $stmt->execute([
        $actorId,
        $targetId,
        $action,
        mb_substr($details, 0, 255)
    ]);
}

function recCreateEmployee(
    PDO $pdo,
    int $applicationId,
    int $createdBy
): string {
    $stmt = $pdo->prepare("
        SELECT
            a.id AS application_id,
            a.user_id,
            a.position_applied,
            a.application_status,
            a.deleted_at AS application_deleted_at,
            u.full_name,
            u.email,
            u.role_id,
            u.is_active,
            u.deleted_at AS user_deleted_at,
            jo.position_id,
            p.position_name,
            p.department_id
        FROM job_applications a
        INNER JOIN users u ON u.id = a.user_id
        LEFT JOIN job_openings jo ON jo.id = a.job_opening_id
        LEFT JOIN positions p ON p.id = jo.position_id
        WHERE a.id = ?
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->execute([$applicationId]);
    $application = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$application) {
        throw new RuntimeException('Application not found.');
    }

    if ($application['application_deleted_at'] !== null) {
        throw new RuntimeException('This application has been archived.');
    }

    if ($application['user_deleted_at'] !== null) {
        throw new RuntimeException('The applicant account has been deleted.');
    }

    $applicantUserId = (int)$application['user_id'];
    $applicantRoleId = (int)$application['role_id'];

    if ($applicantRoleId !== 7 && $applicantRoleId !== 6) {
        throw new RuntimeException(
            'This account does not have a valid Applicant or Employee role.'
        );
    }

    $positionId = (int)($application['position_id'] ?? 0);
    $departmentId = (int)($application['department_id'] ?? 0);

    if ($positionId <= 0) {
        $positionStmt = $pdo->prepare("
            SELECT id, department_id, position_name
            FROM positions
            WHERE LOWER(position_name) = LOWER(?)
            LIMIT 1
        ");

        $positionStmt->execute([
            $application['position_applied']
        ]);

        $position = $positionStmt->fetch(PDO::FETCH_ASSOC);

        if (!$position) {
            throw new RuntimeException(
                'The applied position could not be matched to a system position.'
            );
        }

        $positionId = (int)$position['id'];
        $departmentId = (int)$position['department_id'];
    }

    if ($positionId <= 0 || $departmentId <= 0) {
        throw new RuntimeException(
            'The position or department assigned to this application is invalid.'
        );
    }

    $employeeStmt = $pdo->prepare("
        SELECT id, employee_code, user_id, email, deleted_at
        FROM employees
        WHERE user_id = ?
           OR email = ?
        LIMIT 1
        FOR UPDATE
    ");

    $employeeStmt->execute([
        $applicantUserId,
        $application['email']
    ]);

    $existingEmployee = $employeeStmt->fetch(PDO::FETCH_ASSOC);

    if ($existingEmployee) {
        if (
            $existingEmployee['user_id'] !== null
            && (int)$existingEmployee['user_id'] !== $applicantUserId
        ) {
            throw new RuntimeException(
                'The applicant email is already linked to another employee account.'
            );
        }

        /*
         * EXISTING EMPLOYEE:
         * Update employee information only.
         * DO NOT CHANGE employment_status.
         */
        $updateEmployee = $pdo->prepare("
            UPDATE employees
            SET
                user_id = ?,
                full_name = ?,
                email = ?,
                department_id = ?,
                position_id = ?,
                deleted_at = NULL
            WHERE id = ?
        ");

        $updateEmployee->execute([
            $applicantUserId,
            $application['full_name'],
            $application['email'],
            $departmentId,
            $positionId,
            (int)$existingEmployee['id']
        ]);

        $pdo->prepare("
            UPDATE users
            SET role_id = 6, is_active = 1
            WHERE id = ?
        ")->execute([$applicantUserId]);

        return (string)$existingEmployee['employee_code'];
    }

    $lockName = 'mcd_hr_employee_code';
    $lockStmt = $pdo->prepare("SELECT GET_LOCK(?, 10)");
    $lockStmt->execute([$lockName]);

    if ((int)$lockStmt->fetchColumn() !== 1) {
        throw new RuntimeException(
            'Unable to generate an employee code. Please try again.'
        );
    }

    try {
        $lastCodeStmt = $pdo->query("
            SELECT MAX(CAST(SUBSTRING(employee_code, 5) AS UNSIGNED))
            FROM employees
            WHERE employee_code REGEXP '^SPB-[0-9]+$'
        ");

        $lastNumber = (int)$lastCodeStmt->fetchColumn();

        $employeeCode = 'SPB-' . str_pad(
            (string)($lastNumber + 1),
            3,
            '0',
            STR_PAD_LEFT
        );

        /*
         * NEW EMPLOYEE ONLY:
         * Automatically assign Probationary status.
         */
        $insertEmployee = $pdo->prepare("
            INSERT INTO employees (
                employee_code,
                user_id,
                full_name,
                email,
                phone,
                department_id,
                position_id,
                hire_date,
                employment_type,
                employment_status,
                created_by
            ) VALUES (
                ?, ?, ?, ?, NULL, ?, ?, CURDATE(),
                'Full-time', 'Probationary', ?
            )
        ");

        $insertEmployee->execute([
            $employeeCode,
            $applicantUserId,
            $application['full_name'],
            $application['email'],
            $departmentId,
            $positionId,
            $createdBy
        ]);

        $updateUser = $pdo->prepare("
            UPDATE users
            SET role_id = 6, is_active = 1
            WHERE id = ?
        ");

        $updateUser->execute([$applicantUserId]);

        return $employeeCode;

    } finally {
        $releaseStmt = $pdo->prepare("SELECT RELEASE_LOCK(?)");
        $releaseStmt->execute([$lockName]);
    }
}

/* =========================================================
   HANDLE POST REQUESTS
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf()) {
        recFlash('Invalid request token. Please try again.', 'error');
        recRedirect();
    }

    $action = trim((string)($_POST['action'] ?? ''));

    try {
        if ($isHR && $action === 'update_status') {
            $applicationId = (int)($_POST['application_id'] ?? 0);
            $newStatus = trim((string)($_POST['application_status'] ?? ''));

            if ($applicationId <= 0 || !in_array($newStatus, $statuses, true)) {
                throw new RuntimeException('Invalid application details.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT
                    a.id,
                    a.user_id,
                    a.application_status,
                    a.deleted_at
                FROM job_applications a
                WHERE a.id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([$applicationId]);
            $application = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$application || $application['deleted_at'] !== null) {
                throw new RuntimeException('Application not found.');
            }

            $oldStatus = (string)$application['application_status'];

            if (
                $oldStatus === 'hired'
                && $newStatus !== 'hired'
            ) {
                throw new RuntimeException(
                    'A hired application cannot be changed to another status.'
                );
            }

            $employeeCode = null;

            if ($newStatus === 'hired') {
                $employeeCode = recCreateEmployee(
                    $pdo,
                    $applicationId,
                    $userId
                );
            }

            $update = $pdo->prepare("
                UPDATE job_applications
                SET application_status = ?
                WHERE id = ?
            ");

            $update->execute([
                $newStatus,
                $applicationId
            ]);

            $details = 'Application #' . $applicationId
                . ' status changed to ' . $newStatus;

            if ($employeeCode !== null) {
                $details .= '. Employee code: ' . $employeeCode;
            }

            recAudit(
                $pdo,
                $userId,
                (int)$application['user_id'],
                'recruitment_status_updated',
                $details
            );

            if ($oldStatus !== $newStatus) {
                $statusLabels = [
                    'submitted' => 'Submitted',
                    'under_review' => 'Under Review',
                    'for_interview' => 'For Interview',
                    'hired' => 'Hired',
                    'rejected' => 'Rejected'
                ];

                $statusLabel = $statusLabels[$newStatus] ?? ucwords(
                    str_replace('_', ' ', $newStatus)
                );

                $notificationTitle = 'Application Status Updated';

                $notificationMessage = 'Your application status has been updated to '
                    . $statusLabel . '.';

                if ($newStatus === 'hired') {
                    $notificationTitle = 'Congratulations! You Have Been Hired';

                    $notificationMessage = 'Congratulations! Your application has been approved. '
                        . 'You are now hired as an employee. Your employee code is '
                        . $employeeCode . '. Your initial employment status is Probationary.';
                } elseif ($newStatus === 'for_interview') {
                    $notificationTitle = 'Interview Update';

                    $notificationMessage = 'Your application is now marked For Interview. '
                        . 'Please wait for further instructions from HR.';
                } elseif ($newStatus === 'under_review') {
                    $notificationTitle = 'Application Under Review';

                    $notificationMessage = 'Your application is currently being reviewed by HR.';
                } elseif ($newStatus === 'rejected') {
                    $notificationTitle = 'Application Update';

                    $notificationMessage = 'Thank you for your interest. Unfortunately, '
                        . 'your application was not selected.';
                }

                notification_create(
                    $pdo,
                    (int)$application['user_id'],
                    $notificationTitle,
                    $notificationMessage,
                    'recruitment',
                    '/mcdonalds_hr_payroll/pages/recruitment.php',
                    'job_application',
                    $applicationId
                );
            }

            $pdo->commit();

            recFlash(
                $newStatus === 'hired'
                    ? 'Applicant successfully hired. Employee code: ' . $employeeCode
                        . '. Employment status: Probationary.'
                    : 'Application status successfully updated.'
            );

            recRedirect();
        }

        if (
            $isHR
            && in_array($action, ['archive_application', 'restore_application'], true)
        ) {
            $applicationId = (int)($_POST['application_id'] ?? 0);

            if ($applicationId <= 0) {
                throw new RuntimeException('Invalid application.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, user_id, deleted_at
                FROM job_applications
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([$applicationId]);
            $application = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$application) {
                throw new RuntimeException('Application not found.');
            }

            if ($action === 'archive_application') {
                if ($application['deleted_at'] === null) {
                    $pdo->prepare("
                        UPDATE job_applications
                        SET deleted_at = NOW()
                        WHERE id = ?
                    ")->execute([$applicationId]);

                    recAudit(
                        $pdo,
                        $userId,
                        (int)$application['user_id'],
                        'application_archived',
                        'Archived application #' . $applicationId
                    );
                }

                $message = 'Application archived successfully.';
            } else {
                if ($application['deleted_at'] !== null) {
                    $pdo->prepare("
                        UPDATE job_applications
                        SET deleted_at = NULL
                        WHERE id = ?
                    ")->execute([$applicationId]);

                    recAudit(
                        $pdo,
                        $userId,
                        (int)$application['user_id'],
                        'application_restored',
                        'Restored application #' . $applicationId
                    );
                }

                $message = 'Application restored successfully.';
            }

            $pdo->commit();

            recFlash($message);
            recRedirect();
        }

        if ($isHR && $action === 'add_opening') {
            $positionId = (int)($_POST['position_id'] ?? 0);

            if ($positionId <= 0) {
                throw new RuntimeException('Please select a position.');
            }

            $positionStmt = $pdo->prepare("
                SELECT p.id
                FROM positions p
                INNER JOIN departments d ON d.id = p.department_id
                WHERE p.id = ?
                  AND d.is_active = 1
                LIMIT 1
            ");

            $positionStmt->execute([$positionId]);

            if (!$positionStmt->fetchColumn()) {
                throw new RuntimeException(
                    'The selected position is invalid or belongs to an inactive department.'
                );
            }

            $pdo->beginTransaction();

            $insert = $pdo->prepare("
                INSERT INTO job_openings (
                    position_id,
                    is_open,
                    created_by,
                    opened_at
                ) VALUES (?, 1, ?, NOW())
            ");

            $insert->execute([
                $positionId,
                $userId
            ]);

            $openingId = (int)$pdo->lastInsertId();

            recAudit(
                $pdo,
                $userId,
                null,
                'job_opening_created',
                'Created job opening #' . $openingId
            );

            $pdo->commit();

            recFlash('Job opening created successfully.');
            recRedirect();
        }

        if ($isHR && $action === 'toggle_opening') {
            $openingId = (int)($_POST['opening_id'] ?? 0);

            if ($openingId <= 0) {
                throw new RuntimeException('Invalid job opening.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, is_open, deleted_at
                FROM job_openings
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([$openingId]);
            $opening = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$opening || $opening['deleted_at'] !== null) {
                throw new RuntimeException('Job opening not found.');
            }

            $newValue = (int)$opening['is_open'] === 1 ? 0 : 1;

            $update = $pdo->prepare("
                UPDATE job_openings
                SET
                    is_open = ?,
                    closed_at = CASE
                        WHEN ? = 0 THEN NOW()
                        ELSE NULL
                    END
                WHERE id = ?
            ");

            $update->execute([
                $newValue,
                $newValue,
                $openingId
            ]);

            recAudit(
                $pdo,
                $userId,
                null,
                'job_opening_status_updated',
                'Job opening #' . $openingId
                    . ($newValue === 1 ? ' opened.' : ' closed.')
            );

            $pdo->commit();

            recFlash(
                $newValue === 1
                    ? 'Job opening is now open.'
                    : 'Job opening has been closed.'
            );

            recRedirect();
        }

        if (
            $isHR
            && in_array($action, ['archive_opening', 'restore_opening'], true)
        ) {
            $openingId = (int)($_POST['opening_id'] ?? 0);

            if ($openingId <= 0) {
                throw new RuntimeException('Invalid job opening.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, deleted_at
                FROM job_openings
                WHERE id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([$openingId]);
            $opening = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$opening) {
                throw new RuntimeException('Job opening not found.');
            }

            if ($action === 'archive_opening') {
                if ($opening['deleted_at'] === null) {
                    $pdo->prepare("
                        UPDATE job_openings
                        SET deleted_at = NOW(), is_open = 0, closed_at = NOW()
                        WHERE id = ?
                    ")->execute([$openingId]);

                    recAudit(
                        $pdo,
                        $userId,
                        null,
                        'job_opening_archived',
                        'Archived job opening #' . $openingId
                    );
                }

                $message = 'Job opening archived successfully.';
            } else {
                if ($opening['deleted_at'] !== null) {
                    $pdo->prepare("
                        UPDATE job_openings
                        SET deleted_at = NULL
                        WHERE id = ?
                    ")->execute([$openingId]);

                    recAudit(
                        $pdo,
                        $userId,
                        null,
                        'job_opening_restored',
                        'Restored job opening #' . $openingId
                    );
                }

                $message = 'Job opening restored successfully.';
            }

            $pdo->commit();

            recFlash($message);
            recRedirect();
        }

        if ($isApplicant && $action === 'apply') {
            $openingId = (int)($_POST['opening_id'] ?? 0);

            if ($openingId <= 0) {
                throw new RuntimeException('Please select a valid job opening.');
            }

            $pdo->beginTransaction();

            $openingStmt = $pdo->prepare("
                SELECT
                    jo.id,
                    jo.position_id,
                    p.position_name
                FROM job_openings jo
                INNER JOIN positions p ON p.id = jo.position_id
                INNER JOIN departments d ON d.id = p.department_id
                WHERE jo.id = ?
                  AND jo.is_open = 1
                  AND jo.deleted_at IS NULL
                  AND d.is_active = 1
                LIMIT 1
                FOR UPDATE
            ");

            $openingStmt->execute([$openingId]);
            $opening = $openingStmt->fetch(PDO::FETCH_ASSOC);

            if (!$opening) {
                throw new RuntimeException(
                    'This job opening is no longer available.'
                );
            }

            $duplicateStmt = $pdo->prepare("
                SELECT id
                FROM job_applications
                WHERE user_id = ?
                  AND job_opening_id = ?
                  AND deleted_at IS NULL
                LIMIT 1
            ");

            $duplicateStmt->execute([
                $userId,
                $openingId
            ]);

            if ($duplicateStmt->fetchColumn()) {
                throw new RuntimeException(
                    'You have already submitted an application for this position.'
                );
            }

            $insert = $pdo->prepare("
                INSERT INTO job_applications (
                    user_id,
                    job_opening_id,
                    position_applied,
                    application_status,
                    applied_at
                ) VALUES (?, ?, ?, 'submitted', NOW())
            ");

            $insert->execute([
                $userId,
                $openingId,
                $opening['position_name']
            ]);

            $applicationId = (int)$pdo->lastInsertId();

            recAudit(
                $pdo,
                $userId,
                $userId,
                'job_application_submitted',
                'Submitted application #' . $applicationId
                    . ' for ' . $opening['position_name']
            );

            $pdo->commit();

            recFlash('Your application has been submitted successfully.');
            recRedirect();
        }

        throw new RuntimeException('Invalid action.');

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        recFlash($e->getMessage(), 'error');
        recRedirect();
    }
}

/* =========================================================
   FLASH MESSAGE
========================================================= */

$flash = $_SESSION['recruitment_flash'] ?? null;
unset($_SESSION['recruitment_flash']);

/* =========================================================
   FETCH JOB OPENINGS
========================================================= */

if ($isHR) {
    $openingStmt = $pdo->query("
        SELECT
            jo.id,
            jo.position_id,
            jo.is_open,
            jo.opened_at,
            jo.closed_at,
            jo.deleted_at,
            p.position_name,
            d.department_name,
            COUNT(
                DISTINCT CASE
                    WHEN a.deleted_at IS NULL THEN a.id
                    ELSE NULL
                END
            ) AS applicant_count
        FROM job_openings jo
        INNER JOIN positions p ON p.id = jo.position_id
        INNER JOIN departments d ON d.id = p.department_id
        LEFT JOIN job_applications a ON a.job_opening_id = jo.id
        GROUP BY
            jo.id,
            jo.position_id,
            jo.is_open,
            jo.opened_at,
            jo.closed_at,
            jo.deleted_at,
            p.position_name,
            d.department_name
        ORDER BY jo.opened_at DESC, jo.id DESC
    ");
} else {
    $openingStmt = $pdo->prepare("
        SELECT
            jo.id,
            jo.position_id,
            jo.opened_at,
            p.position_name,
            d.department_name
        FROM job_openings jo
        INNER JOIN positions p ON p.id = jo.position_id
        INNER JOIN departments d ON d.id = p.department_id
        WHERE jo.is_open = 1
          AND jo.deleted_at IS NULL
          AND d.is_active = 1
        ORDER BY jo.opened_at DESC
    ");

    $openingStmt->execute();
}

$openings = $openingStmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================================================
   FETCH POSITIONS FOR HR
========================================================= */

$positions = [];

if ($isHR) {
    $positionStmt = $pdo->query("
        SELECT
            p.id,
            p.position_name,
            p.department_id,
            d.department_name
        FROM positions p
        INNER JOIN departments d ON d.id = p.department_id
        WHERE d.is_active = 1
        ORDER BY d.department_name, p.position_name
    ");

    $positions = $positionStmt->fetchAll(PDO::FETCH_ASSOC);
}

/* =========================================================
   FETCH APPLICATIONS
========================================================= */

if ($isHR) {
    $applicationStmt = $pdo->query("
        SELECT
            a.id,
            a.user_id,
            a.job_opening_id,
            a.position_applied,
            a.application_status,
            a.applied_at,
            a.deleted_at,
            u.full_name,
            u.email,
            jo.is_open,
            p.position_name,
            d.department_name
        FROM job_applications a
        INNER JOIN users u ON u.id = a.user_id
        LEFT JOIN job_openings jo ON jo.id = a.job_opening_id
        LEFT JOIN positions p ON p.id = jo.position_id
        LEFT JOIN departments d ON d.id = p.department_id
        ORDER BY
            CASE WHEN a.deleted_at IS NULL THEN 0 ELSE 1 END,
            a.applied_at DESC
    ");
} else {
    $applicationStmt = $pdo->prepare("
        SELECT
            a.id,
            a.user_id,
            a.job_opening_id,
            a.position_applied,
            a.application_status,
            a.applied_at,
            a.deleted_at
        FROM job_applications a
        WHERE a.user_id = ?
          AND a.deleted_at IS NULL
        ORDER BY a.applied_at DESC
    ");

    $applicationStmt->execute([$userId]);
}

$applications = $applicationStmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================================================
   STATISTICS
========================================================= */

$totalApplications = 0;
$pendingApplications = 0;
$interviewApplications = 0;
$hiredApplications = 0;
$activeOpenings = 0;

if ($isHR) {
    foreach ($applications as $application) {
        if ($application['deleted_at'] !== null) {
            continue;
        }

        $totalApplications++;

        switch ($application['application_status']) {
            case 'submitted':
            case 'under_review':
                $pendingApplications++;
                break;

            case 'for_interview':
                $interviewApplications++;
                break;

            case 'hired':
                $hiredApplications++;
                break;
        }
    }

    foreach ($openings as $opening) {
        if (
            $opening['deleted_at'] === null
            && (int)$opening['is_open'] === 1
        ) {
            $activeOpenings++;
        }
    }
}

$pageTitle = 'Recruitment Management';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= escape($pageTitle) ?> | McDonald's HR & Payroll</title>

    <link rel="stylesheet" href="../css/style.css">

    <style>
        .recruitment-page {
            padding: 24px;
            color: #27302a;
            width: 100%;
            min-width: 0;
        }

        .recruitment-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
            margin-bottom: 24px;
        }

        .recruitment-header h1 {
            margin: 0 0 6px;
            font-size: 27px;
            font-weight: 800;
        }

        .recruitment-header p {
            margin: 0;
            color: #7b847d;
            font-size: 14px;
        }

        .recruitment-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 24px;
        }

        .re-stat-card {
            background: #fff;
            border: 1px solid #e5e9e4;
            border-radius: 14px;
            padding: 20px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, .035);
        }

        .re-stat-card span {
            display: block;
            color: #7b847d;
            font-size: 13px;
            margin-bottom: 10px;
        }

        .re-stat-card strong {
            display: block;
            font-size: 28px;
            font-weight: 800;
            color: #27302a;
        }

        .recruitment-panel {
            background: #fff;
            border: 1px solid #e5e9e4;
            border-radius: 14px;
            padding: 22px;
            margin-bottom: 22px;
            box-shadow: 0 3px 12px rgba(0, 0, 0, .035);
        }

        .re-panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        .re-panel-header h2 {
            font-size: 18px;
            font-weight: 800;
            margin: 0;
        }

        .re-panel-header p {
            color: #7b847d;
            font-size: 13px;
            margin: 5px 0 0;
        }

        .re-btn {
            border: 0;
            border-radius: 8px;
            padding: 10px 15px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            text-decoration: none;
            transition: .2s ease;
        }

        .re-btn-primary {
            background: #da291c;
            color: #fff;
        }

        .re-btn-primary:hover {
            background: #b91f15;
        }

        .re-btn-secondary {
            background: #f0f2ef;
            color: #344037;
        }

        .re-btn-secondary:hover {
            background: #e2e7e1;
        }

        .re-btn-success,
        .re-btn-open {
            background: #166534;
            color: #FFFFFF;
        }

        .re-btn-close {
            background: #F97316;
            color: #FFFFFF;
        }

        .re-btn-danger {
            background: #64748B;
            color: #FFFFFF;
        }

        .re-btn-dark {
            background: #303630;
            color: #fff;
        }

        .re-btn:disabled {
            opacity: .5;
            cursor: not-allowed;
        }

        .re-table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .re-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 760px;
        }

        .re-table th {
            text-align: left;
            padding: 13px 12px;
            background: #f6f8f5;
            color: #667168;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .5px;
            white-space: nowrap;
        }

        .re-table td {
            padding: 14px 12px;
            border-bottom: 1px solid #edf0ec;
            font-size: 13px;
            vertical-align: middle;
        }

        .re-table tbody tr:hover {
            background: #fafbf9;
        }

        .re-table strong {
            font-weight: 700;
        }

        .re-muted {
            color: #818b83;
            font-size: 12px;
        }

        .re-status {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 6px 10px;
            border-radius: 30px;
            font-size: 11px;
            font-weight: 800;
            text-transform: capitalize;
            white-space: nowrap;
        }

        .status-submitted {
            background: #edf2ff;
            color: #3857a6;
        }

        .status-under_review {
            background: #fff6df;
            color: #956500;
        }

        .status-for_interview {
            background: #f0eaff;
            color: #6841a5;
        }

        .status-hired {
            background: #e5f5e9;
            color: #28733c;
        }

        .status-rejected {
            background: #ffebeb;
            color: #b42318;
        }

        .status-open {
            background: #e5f5e9;
            color: #28733c;
        }

        .status-closed {
            background: #f0f2ef;
            color: #68736a;
        }

        .status-archived {
            background: #fce8e6;
            color: #a12a20;
        }

        .re-actions {
            display: flex;
            align-items: center;
            gap: 7px;
            flex-wrap: wrap;
        }

        .re-actions form {
            display: inline-flex;
            margin: 0;
        }

        .re-actions .re-btn {
            padding: 7px 10px;
            font-size: 11px;
        }

        .re-select,
        .re-input {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid #dce2dc;
            border-radius: 8px;
            outline: none;
            background: #fff;
            color: #27302a;
            font-size: 13px;
        }

        .re-select:focus,
        .re-input:focus {
            border-color: #718b75;
            box-shadow: 0 0 0 3px rgba(113, 139, 117, .12);
        }

        .re-search {
            width: min(300px, 100%);
        }

        .re-empty {
            padding: 35px 15px !important;
            text-align: center;
            color: #818b83;
        }

        .re-alert {
            padding: 13px 16px;
            border-radius: 9px;
            margin-bottom: 20px;
            font-size: 13px;
            font-weight: 600;
        }

        .re-alert-success {
            background: #e9f6ec;
            color: #28643a;
            border: 1px solid #cce8d2;
        }

        .re-alert-error {
            background: #fff0ee;
            color: #a52b20;
            border: 1px solid #f5d0cb;
        }

        .re-modal {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 18px;
            background: rgba(0, 0, 0, .48);
        }

        .re-modal.show {
            display: flex;
        }

        .re-modal-content {
            background: #fff;
            width: 100%;
            max-width: 460px;
            border-radius: 15px;
            padding: 24px;
            box-shadow: 0 15px 50px rgba(0, 0, 0, .2);
            animation: reModalIn .2s ease;
        }

        @keyframes reModalIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .re-modal-content h3 {
            margin: 0 0 8px;
            font-size: 19px;
        }

        .re-modal-content p {
            color: #7b847d;
            font-size: 13px;
            margin: 0 0 20px;
        }

        .re-form-group {
            margin-bottom: 17px;
        }

        .re-form-group label {
            display: block;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 7px;
        }

        .re-modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 9px;
            margin-top: 22px;
        }

        .re-archived-row {
            opacity: .65;
        }

        .re-applicant-opening {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 17px;
            border: 1px solid #e5e9e4;
            border-radius: 11px;
            margin-bottom: 12px;
        }

        .re-applicant-opening h3 {
            margin: 0 0 5px;
            font-size: 15px;
        }

        .re-applicant-opening p {
            margin: 0;
            color: #7b847d;
            font-size: 12px;
        }

        .re-applicant-opening form {
            margin: 0;
        }

        .re-status-modal {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 10010;
            align-items: center;
            justify-content: center;
            padding: 18px;
            background: rgba(20, 25, 21, .62);
            backdrop-filter: blur(3px);
        }

        .re-status-modal.show {
            display: flex;
        }

        .re-status-box {
            width: 100%;
            max-width: 490px;
            background: #fff;
            border: 1px solid #e1e7e0;
            border-radius: 16px;
            padding: 25px;
            box-shadow: 0 20px 65px rgba(0, 0, 0, .25);
            animation: reModalIn .2s ease;
        }

        .re-status-heading {
            display: flex;
            align-items: flex-start;
            gap: 13px;
            margin-bottom: 20px;
        }

        .re-status-icon {
            width: 43px;
            height: 43px;
            flex: 0 0 43px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
            background: #fff0ee;
            color: #da291c;
            font-size: 21px;
            font-weight: 900;
        }

        .re-status-heading h3 {
            margin: 0 0 5px;
            font-size: 19px;
            font-weight: 800;
            color: #27302a;
        }

        .re-status-heading p {
            margin: 0;
            font-size: 13px;
            color: #7b847d;
            line-height: 1.5;
        }

        .re-status-preview {
            padding: 15px;
            background: #f7f9f6;
            border: 1px solid #e4e9e2;
            border-radius: 10px;
            margin-bottom: 18px;
        }

        .re-status-preview small {
            display: block;
            color: #7b847d;
            font-size: 11px;
            margin-bottom: 5px;
        }

        .re-status-preview strong {
            display: block;
            color: #27302a;
            font-size: 15px;
            overflow-wrap: anywhere;
        }

        .re-status-warning {
            display: none;
            padding: 13px 14px;
            margin-top: 14px;
            border: 1px solid #f0d59b;
            border-radius: 9px;
            background: #fff8e8;
            color: #805b12;
            font-size: 12px;
            line-height: 1.6;
        }

        .re-status-warning.show {
            display: block;
        }

        .re-status-warning strong {
            display: block;
            margin-bottom: 4px;
        }

        .re-status-actions {
            display: flex;
            justify-content: flex-end;
            gap: 9px;
            margin-top: 22px;
        }

        .re-status-actions button {
            min-width: 115px;
        }

        @media (max-width: 1000px) {
            .recruitment-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .recruitment-page {
                padding: 15px;
            }

            .recruitment-stats {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .re-stat-card {
                padding: 15px;
            }

            .re-stat-card strong {
                font-size: 23px;
            }

            .recruitment-panel {
                padding: 15px;
            }

            .re-applicant-opening {
                align-items: flex-start;
                flex-direction: column;
            }

            .re-applicant-opening .re-btn {
                width: 100%;
            }

            .re-status-box {
                padding: 20px;
            }

            .re-status-actions {
                flex-direction: column-reverse;
            }

            .re-status-actions button {
                width: 100%;
            }
        }

        body.dashboard-page {
            margin: 0;
            padding: 0;
            min-height: 100vh;
        }

        body.dashboard-page .dashboard-layout {
            display: flex;
            align-items: stretch;
            width: 100%;
            min-height: 100vh;
            margin: 0;
            padding: 0;
        }

        body.dashboard-page .dashboard-main {
            flex: 1;
            min-width: 0;
            width: auto;
            margin: 0;
            padding: 0;
            overflow-x: hidden;
        }

        body.dashboard-page .recruitment-page {
            margin: 0;
            padding: 24px;
            width: 100%;
            min-height: 100vh;
        }

        @media (max-width: 600px) {
            body.dashboard-page .recruitment-page {
                padding: 15px;
            }
        }
    </style>
</head>

<body class="dashboard-page">

<div class="dashboard-layout">

    <?php
    $sidebarPath = __DIR__ . '/../includes/sidebar.php';

    if (file_exists($sidebarPath)) {
        require_once $sidebarPath;
    }
    ?>

    <div class="dashboard-main">

        <main class="recruitment-page">

            <div class="recruitment-header">
                <div>
                    <h1><?= $isHR ? 'Recruitment Management' : 'Available Job Openings' ?></h1>
                    <p>
                        <?= $isHR
                            ? 'Manage job openings, review applicants, and process hiring.'
                            : 'Explore available positions and track your applications.' ?>
                    </p>
                </div>

                <?php if ($isHR): ?>
                    <button
                        type="button"
                        class="re-btn re-btn-primary"
                        onclick="openRecruitmentModal('openingModal')"
                    >
                        + Create Job Opening
                    </button>
                <?php endif; ?>
            </div>

            <?php if ($flash): ?>
                <div class="re-alert <?= ($flash['type'] ?? '') === 'error' ? 're-alert-error' : 're-alert-success' ?>">
                    <?= escape($flash['message'] ?? '') ?>
                </div>
            <?php endif; ?>

            <?php if ($isHR): ?>

                <section class="recruitment-stats">

                    <div class="re-stat-card">
                        <span>Total Applications</span>
                        <strong><?= number_format($totalApplications) ?></strong>
                    </div>

                    <div class="re-stat-card">
                        <span>Pending Review</span>
                        <strong><?= number_format($pendingApplications) ?></strong>
                    </div>

                    <div class="re-stat-card">
                        <span>For Interview</span>
                        <strong><?= number_format($interviewApplications) ?></strong>
                    </div>

                    <div class="re-stat-card">
                        <span>Hired Applicants</span>
                        <strong><?= number_format($hiredApplications) ?></strong>
                    </div>

                </section>

                <section class="recruitment-panel">

                    <div class="re-panel-header">
                        <div>
                            <h2>Job Openings</h2>
                            <p><?= number_format($activeOpenings) ?> currently open</p>
                        </div>

                        <input
                            type="search"
                            class="re-input re-search"
                            placeholder="Search job openings..."
                            oninput="filterRecruitmentTable(this, 'openingTable')"
                        >
                    </div>

                    <div class="re-table-wrap">
                        <table class="re-table" id="openingTable">
                            <thead>
                                <tr>
                                    <th>Position</th>
                                    <th>Department</th>
                                    <th>Applicants</th>
                                    <th>Date Opened</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>

                            <tbody>
                            <?php if (!$openings): ?>
                                <tr>
                                    <td colspan="6" class="re-empty">
                                        No job openings found.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($openings as $opening): ?>
                                    <?php
                                    $archived = $opening['deleted_at'] !== null;
                                    $isOpen = (int)$opening['is_open'] === 1;
                                    ?>
                                    <tr class="<?= $archived ? 're-archived-row' : '' ?>">
                                        <td>
                                            <strong><?= escape($opening['position_name']) ?></strong>
                                            <?php if ($archived): ?>
                                                <div class="re-muted">Archived</div>
                                            <?php endif; ?>
                                        </td>

                                        <td><?= escape($opening['department_name']) ?></td>

                                        <td><?= number_format((int)$opening['applicant_count']) ?></td>

                                        <td>
                                            <?= escape(date('M d, Y', strtotime($opening['opened_at']))) ?>
                                        </td>

                                        <td>
                                            <?php if ($archived): ?>
                                                <span class="re-status status-archived">Archived</span>
                                            <?php elseif ($isOpen): ?>
                                                <span class="re-status status-open">Open</span>
                                            <?php else: ?>
                                                <span class="re-status status-closed">Closed</span>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <div class="re-actions">

                                                <?php if ($archived): ?>
                                                    <form method="POST">
                                                        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                                        <input type="hidden" name="action" value="restore_opening">
                                                        <input type="hidden" name="opening_id" value="<?= (int)$opening['id'] ?>">

                                                        <button
                                                            type="submit"
                                                            class="re-btn re-btn-success"
                                                            onclick="return confirm('Restore this job opening?')"
                                                        >
                                                            Restore
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <form method="POST">
                                                        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                                        <input type="hidden" name="action" value="toggle_opening">
                                                        <input type="hidden" name="opening_id" value="<?= (int)$opening['id'] ?>">

                                                        <button type="submit" class="re-btn <?= $isOpen ? 're-btn-close' : 're-btn-open' ?>">
                                                            <?= $isOpen ? 'Close' : 'Reopen' ?>
                                                        </button>
                                                    </form>

                                                    <form method="POST">
                                                        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                                        <input type="hidden" name="action" value="archive_opening">
                                                        <input type="hidden" name="opening_id" value="<?= (int)$opening['id'] ?>">

                                                        <button
                                                            type="submit"
                                                            class="re-btn re-btn-danger"
                                                            onclick="return confirm('Archive this job opening?')"
                                                        >
                                                            Archive
                                                        </button>
                                                    </form>
                                                <?php endif; ?>

                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                </section>

                <section class="recruitment-panel">

                    <div class="re-panel-header">
                        <div>
                            <h2>Applicant Records</h2>
                            <p>Review applications and manage applicant status.</p>
                        </div>

                        <input
                            type="search"
                            class="re-input re-search"
                            placeholder="Search applicants..."
                            oninput="filterRecruitmentTable(this, 'applicationTable')"
                        >
                    </div>

                    <div class="re-table-wrap">
                        <table class="re-table" id="applicationTable">

                            <thead>
                                <tr>
                                    <th>Applicant</th>
                                    <th>Position Applied</th>
                                    <th>Department</th>
                                    <th>Date Applied</th>
                                    <th>Status</th>
                                    <th>Update Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>

                            <tbody>
                            <?php if (!$applications): ?>
                                <tr>
                                    <td colspan="7" class="re-empty">
                                        No applicant records found.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($applications as $application): ?>
                                    <?php
                                    $archived = $application['deleted_at'] !== null;
                                    $status = (string)$application['application_status'];
                                    ?>
                                    <tr class="<?= $archived ? 're-archived-row' : '' ?>">

                                        <td>
                                            <strong><?= escape($application['full_name']) ?></strong>
                                            <div class="re-muted">
                                                <?= escape($application['email']) ?>
                                            </div>
                                        </td>

                                        <td><?= escape($application['position_applied']) ?></td>

                                        <td><?= escape($application['department_name'] ?? '—') ?></td>

                                        <td>
                                            <?= escape(date('M d, Y', strtotime($application['applied_at']))) ?>
                                        </td>

                                        <td>
                                            <span class="re-status status-<?= escape($status) ?>">
                                                <?= escape(str_replace('_', ' ', $status)) ?>
                                            </span>

                                            <?php if ($archived): ?>
                                                <div class="re-muted">Archived</div>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <?php if (!$archived && $status !== 'hired'): ?>
                                                <form
                                                    method="POST"
                                                    class="re-actions"
                                                    onsubmit="return openStatusModal(event, this)"
                                                >
                                                    <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                                    <input type="hidden" name="action" value="update_status">
                                                    <input type="hidden" name="application_id" value="<?= (int)$application['id'] ?>">

                                                    <input
                                                        type="hidden"
                                                        name="application_status"
                                                        value="<?= escape($status) ?>"
                                                        class="re-status-hidden-value"
                                                    >

                                                    <select
                                                        class="re-select re-status-select"
                                                        style="min-width:145px"
                                                        required
                                                    >
                                                        <?php foreach ($statuses as $option): ?>
                                                            <option
                                                                value="<?= escape($option) ?>"
                                                                <?= $status === $option ? 'selected' : '' ?>
                                                            >
                                                                <?= escape(ucwords(str_replace('_', ' ', $option))) ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>

                                                    <button
                                                        type="submit"
                                                        class="re-btn re-btn-dark"
                                                    >
                                                        Save
                                                    </button>
                                                </form>
                                            <?php elseif ($status === 'hired'): ?>
                                                <span class="re-muted">Hiring completed</span>
                                            <?php else: ?>
                                                <span class="re-muted">Archived record</span>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <div class="re-actions">

                                                <?php if ($archived): ?>
                                                    <form method="POST">
                                                        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                                        <input type="hidden" name="action" value="restore_application">
                                                        <input type="hidden" name="application_id" value="<?= (int)$application['id'] ?>">

                                                        <button
                                                            type="submit"
                                                            class="re-btn re-btn-success"
                                                            onclick="return confirm('Restore this application?')"
                                                        >
                                                            Restore
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <form method="POST">
                                                        <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                                        <input type="hidden" name="action" value="archive_application">
                                                        <input type="hidden" name="application_id" value="<?= (int)$application['id'] ?>">

                                                        <button
                                                            type="submit"
                                                            class="re-btn re-btn-danger"
                                                            onclick="return confirm('Archive this application?')"
                                                        >
                                                            Archive
                                                        </button>
                                                    </form>
                                                <?php endif; ?>

                                            </div>
                                        </td>

                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>

                        </table>
                    </div>

                </section>

            <?php else: ?>

                <section class="recruitment-panel">
                    <div class="re-panel-header">
                        <div>
                            <h2>Available Positions</h2>
                            <p>Submit an application for an available position.</p>
                        </div>
                    </div>

                    <?php if (!$openings): ?>
                        <div class="re-empty">
                            There are currently no available job openings.
                        </div>
                    <?php else: ?>
                        <?php foreach ($openings as $opening): ?>
                            <div class="re-applicant-opening">
                                <div>
                                    <h3><?= escape($opening['position_name']) ?></h3>
                                    <p><?= escape($opening['department_name']) ?></p>
                                    <p>
                                        Opened:
                                        <?= escape(date('M d, Y', strtotime($opening['opened_at']))) ?>
                                    </p>
                                </div>

                                <form method="POST">
                                    <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="apply">
                                    <input type="hidden" name="opening_id" value="<?= (int)$opening['id'] ?>">

                                    <button
                                        type="submit"
                                        class="re-btn re-btn-primary"
                                        onclick="return confirm('Submit your application for this position?')"
                                    >
                                        Apply Now
                                    </button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </section>

                <section class="recruitment-panel">

                    <div class="re-panel-header">
                        <div>
                            <h2>My Applications</h2>
                            <p>Track the status of your submitted applications.</p>
                        </div>
                    </div>

                    <div class="re-table-wrap">
                        <table class="re-table">
                            <thead>
                                <tr>
                                    <th>Position Applied</th>
                                    <th>Date Applied</th>
                                    <th>Application Status</th>
                                </tr>
                            </thead>

                            <tbody>
                            <?php if (!$applications): ?>
                                <tr>
                                    <td colspan="3" class="re-empty">
                                        You have not submitted any applications yet.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($applications as $application): ?>
                                    <?php $status = (string)$application['application_status']; ?>
                                    <tr>
                                        <td>
                                            <strong><?= escape($application['position_applied']) ?></strong>
                                        </td>

                                        <td>
                                            <?= escape(date('M d, Y', strtotime($application['applied_at']))) ?>
                                        </td>

                                        <td>
                                            <span class="re-status status-<?= escape($status) ?>">
                                                <?= escape(str_replace('_', ' ', $status)) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                </section>

            <?php endif; ?>

        </main>
    </div>

</div>

<?php if ($isHR): ?>
    <div class="re-modal" id="openingModal">
        <div class="re-modal-content">

            <h3>Create Job Opening</h3>
            <p>Select the position you want to make available for applicants.</p>

            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= escape(csrf_token()) ?>">
                <input type="hidden" name="action" value="add_opening">

                <div class="re-form-group">
                    <label for="position_id">Position</label>

                    <select
                        name="position_id"
                        id="position_id"
                        class="re-select"
                        required
                    >
                        <option value="">Select a position</option>

                        <?php foreach ($positions as $position): ?>
                            <option value="<?= (int)$position['id'] ?>">
                                <?= escape($position['position_name']) ?>
                                — <?= escape($position['department_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="re-modal-actions">
                    <button
                        type="button"
                        class="re-btn re-btn-secondary"
                        onclick="closeRecruitmentModal('openingModal')"
                    >
                        Cancel
                    </button>

                    <button type="submit" class="re-btn re-btn-primary">
                        Create Opening
                    </button>
                </div>
            </form>

        </div>
    </div>

    <div
        class="re-status-modal"
        id="applicantStatusModal"
        aria-hidden="true"
    >
        <div class="re-status-box" role="dialog" aria-modal="true" aria-labelledby="statusModalTitle">

            <div class="re-status-heading">
                <div class="re-status-icon">!</div>

                <div>
                    <h3 id="statusModalTitle">Confirm Status Update</h3>
                    <p>Please review the applicant and the new status before continuing.</p>
                </div>
            </div>

            <div class="re-status-preview">
                <small>Applicant</small>
                <strong id="statusApplicantName">Applicant Name</strong>

                <div style="height:12px"></div>

                <small>New Application Status</small>
                <strong id="statusNewValue">Submitted</strong>
            </div>

            <div class="re-status-warning" id="statusHiringWarning">
                <strong>Important: Hiring Confirmation</strong>
                You are about to hire this applicant. The system will create or update
                an Employee record, assign an Employee Code, and change the account
                role from Applicant to Employee. The initial employment status will be
                Probationary.
            </div>

            <div class="re-status-actions">
                <button
                    type="button"
                    class="re-btn re-btn-secondary"
                    onclick="closeStatusModal()"
                >
                    Cancel
                </button>

                <button
                    type="button"
                    class="re-btn re-btn-primary"
                    id="confirmStatusButton"
                    onclick="confirmStatusUpdate()"
                >
                    Confirm Update
                </button>
            </div>

        </div>
    </div>
<?php endif; ?>

<script>
let pendingStatusForm = null;

function openRecruitmentModal(id) {
    const modal = document.getElementById(id);

    if (modal) {
        modal.classList.add('show');
    }
}

function closeRecruitmentModal(id) {
    const modal = document.getElementById(id);

    if (modal) {
        modal.classList.remove('show');
    }
}

document.querySelectorAll('.re-modal').forEach(function(modal) {
    modal.addEventListener('click', function(event) {
        if (event.target === modal) {
            modal.classList.remove('show');
        }
    });
});

function filterRecruitmentTable(input, tableId) {
    const searchValue = input.value.toLowerCase();
    const table = document.getElementById(tableId);

    if (!table) {
        return;
    }

    const rows = table.querySelectorAll('tbody tr');

    rows.forEach(function(row) {
        const text = row.textContent.toLowerCase();
        row.style.display = text.includes(searchValue) ? '' : 'none';
    });
}

function openStatusModal(event, form) {
    event.preventDefault();

    const select = form.querySelector('.re-status-select');
    const hiddenStatus = form.querySelector('.re-status-hidden-value');

    if (!select || !hiddenStatus) {
        return false;
    }

    const selectedStatus = select.value;
    const currentStatus = hiddenStatus.value;

    if (selectedStatus === currentStatus) {
        return false;
    }

    pendingStatusForm = form;

    const row = form.closest('tr');
    const applicantNameElement = row
        ? row.querySelector('td:first-child strong')
        : null;

    const applicantName = applicantNameElement
        ? applicantNameElement.textContent.trim()
        : 'Applicant';

    const statusLabel = selectedStatus
        .replaceAll('_', ' ')
        .replace(/\b\w/g, function(letter) {
            return letter.toUpperCase();
        });

    document.getElementById('statusApplicantName').textContent = applicantName;
    document.getElementById('statusNewValue').textContent = statusLabel;

    const warning = document.getElementById('statusHiringWarning');
    const confirmButton = document.getElementById('confirmStatusButton');

    if (selectedStatus === 'hired') {
        warning.classList.add('show');
        confirmButton.textContent = 'Confirm Hiring';
    } else {
        warning.classList.remove('show');
        confirmButton.textContent = 'Confirm Update';
    }

    const modal = document.getElementById('applicantStatusModal');

    modal.classList.add('show');
    modal.setAttribute('aria-hidden', 'false');

    return false;
}

function closeStatusModal() {
    const modal = document.getElementById('applicantStatusModal');

    if (modal) {
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
    }

    pendingStatusForm = null;
}

function confirmStatusUpdate() {
    if (!pendingStatusForm) {
        closeStatusModal();
        return;
    }

    const form = pendingStatusForm;
    const select = form.querySelector('.re-status-select');
    const hiddenStatus = form.querySelector('.re-status-hidden-value');

    if (!select || !hiddenStatus) {
        closeStatusModal();
        return;
    }

    hiddenStatus.value = select.value;

    const confirmButton = document.getElementById('confirmStatusButton');
    confirmButton.disabled = true;
    confirmButton.textContent = 'Processing...';

    pendingStatusForm = null;

    form.submit();
}

document.addEventListener('DOMContentLoaded', function() {
    const sidebarToggle = document.getElementById('sidebarToggle');
    const sidebar = document.querySelector('.sidebar');

    if (sidebarToggle && sidebar) {
        sidebarToggle.addEventListener('click', function() {
            sidebar.classList.toggle('active');
        });
    }

    const statusModal = document.getElementById('applicantStatusModal');

    if (statusModal) {
        statusModal.addEventListener('click', function(event) {
            if (event.target === statusModal) {
                closeStatusModal();
            }
        });
    }

    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape') {
            closeStatusModal();
            closeRecruitmentModal('openingModal');
        }
    });
});
</script>

<?php
$accountWidgetPath = __DIR__ . '/../includes/account_widget.php';

if (file_exists($accountWidgetPath)) {
    require_once $accountWidgetPath;
}
?>

</body>
</html>