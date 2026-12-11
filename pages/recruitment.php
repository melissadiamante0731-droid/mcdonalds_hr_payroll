
<?php
require_once __DIR__ . '/../includes/auth.php';

$user = require_login();
$role = (string) $user['role_name'];

$isHR = in_array(
    $role,
    ['administrator', 'hr_officer'],
    true
);

$isApplicant = $role === 'applicant';

if (!$isHR && !$isApplicant) {
    http_response_code(403);
    exit('403 Forbidden: Recruitment access denied.');
}

// =====================================
// HELPERS
// =====================================

function recId($value): int
{
    $id = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false || $id === null) {
        throw new RuntimeException('Invalid record ID.');
    }

    return (int) $id;
}

function recLabel(string $value): string
{
    return ucwords(str_replace('_', ' ', $value));
}

function recAudit(
    PDO $pdo,
    int $actor,
    ?int $target,
    string $action,
    string $details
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
        $details
    ]);
}

// =====================================
// AUTOMATIC APPLICANT TO EMPLOYEE
// =====================================

function recCreateEmployee(
    PDO $pdo,
    int $applicationId,
    int $createdBy
): string {

    /*
     * Get application, applicant account,
     * job opening, position and department.
     */

    $stmt = $pdo->prepare(
        'SELECT
            a.id AS application_id,
            a.user_id,
            a.job_opening_id,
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

         INNER JOIN users u
            ON u.id = a.user_id

         INNER JOIN job_openings jo
            ON jo.id = a.job_opening_id

         INNER JOIN positions p
            ON p.id = jo.position_id

         WHERE a.id = ?

         FOR UPDATE'
    );

    $stmt->execute([$applicationId]);

    $record = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$record) {
        throw new RuntimeException(
            'Application or applicant information not found.'
        );
    }

    if ($record['application_deleted_at'] !== null) {
        throw new RuntimeException(
            'Archived applications cannot be hired.'
        );
    }

    if ($record['user_deleted_at'] !== null) {
        throw new RuntimeException(
            'This applicant account has been deleted.'
        );
    }

    $userId = (int) $record['user_id'];
    $positionId = (int) $record['position_id'];
    $departmentId = (int) $record['department_id'];

    $fullName = trim((string) $record['full_name']);
    $email = trim((string) $record['email']);

    if ($fullName === '' || $email === '') {
        throw new RuntimeException(
            'Applicant name and email are required.'
        );
    }

    if (
        !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {
        throw new RuntimeException(
            'Applicant email address is invalid.'
        );
    }

    if ($departmentId <= 0 || $positionId <= 0) {
        throw new RuntimeException(
            'The selected position must have a valid department.'
        );
    }

    /*
     * Role IDs:
     * 6 = Employee
     * 7 = Applicant
     */

    $currentRole = (int) $record['role_id'];

    if (!in_array($currentRole, [6, 7], true)) {
        throw new RuntimeException(
            'This account is not an eligible applicant account.'
        );
    }

    // =====================================
    // CHECK EXISTING EMPLOYEE RECORD
    // =====================================

    $stmt = $pdo->prepare(
        'SELECT
            id,
            user_id,
            employee_code
         FROM employees
         WHERE user_id = ?
            OR email = ?
         FOR UPDATE'
    );

    $stmt->execute([
        $userId,
        $email
    ]);

    $existingEmployees = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );

    if (count($existingEmployees) > 1) {
        throw new RuntimeException(
            'Multiple employee records match this applicant. Please check the Employees table.'
        );
    }

    $employeeCode = '';

    if (!empty($existingEmployees)) {

        $existing = $existingEmployees[0];

        if (
            $existing['user_id'] !== null &&
            (int) $existing['user_id'] !== $userId
        ) {
            throw new RuntimeException(
                'This email is already assigned to another employee account.'
            );
        }

        // Link an existing employee record if user_id is NULL.
        if ($existing['user_id'] === null) {

            $stmt = $pdo->prepare(
                'UPDATE employees
                 SET user_id = ?
                 WHERE id = ?
                   AND user_id IS NULL'
            );

            $stmt->execute([
                $userId,
                (int) $existing['id']
            ]);
        }

        $employeeCode = (string) $existing['employee_code'];

    } else {

        // =====================================
        // GENERATE UNIQUE EMPLOYEE CODE
        // =====================================

        $lockName = 'mcdonalds_hr_employee_code';

        $lockStmt = $pdo->prepare(
            'SELECT GET_LOCK(?, 10)'
        );

        $lockStmt->execute([$lockName]);

        $lockAcquired = (int) $lockStmt->fetchColumn() === 1;

        if (!$lockAcquired) {
            throw new RuntimeException(
                'Unable to generate employee code. Please try again.'
            );
        }

        try {

            $stmt = $pdo->query(
                "SELECT employee_code
                 FROM employees
                 WHERE employee_code REGEXP '^SPB-[0-9]+$'
                 ORDER BY CAST(
                    SUBSTRING(employee_code, 5)
                    AS UNSIGNED
                 ) DESC
                 LIMIT 1"
            );

            $lastCode = $stmt->fetchColumn();

            $nextNumber = 1;

            if ($lastCode) {

                $lastNumber = (int) substr(
                    (string) $lastCode,
                    4
                );

                $nextNumber = $lastNumber + 1;
            }

            $employeeCode = 'SPB-' .
                str_pad(
                    (string) $nextNumber,
                    3,
                    '0',
                    STR_PAD_LEFT
                );

            // =====================================
            // CREATE EMPLOYEE RECORD
            // =====================================

            $stmt = $pdo->prepare(
                'INSERT INTO employees
                (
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
                )
                VALUES
                (
                    ?, ?, ?, ?, NULL, ?, ?,
                    CURDATE(), ?, ?, ?
                )'
            );

            $stmt->execute([
                $employeeCode,
                $userId,
                $fullName,
                $email,
                $departmentId,
                $positionId,
                'Full-time',
                'Active',
                $createdBy
            ]);

        } finally {

            $releaseStmt = $pdo->prepare(
                'SELECT RELEASE_LOCK(?)'
            );

            $releaseStmt->execute([$lockName]);
        }
    }

    // =====================================
    // CONVERT APPLICANT ACCOUNT TO EMPLOYEE
    // =====================================

    $stmt = $pdo->prepare(
        'UPDATE users
         SET role_id = 6,
             is_active = 1
         WHERE id = ?'
    );

    $stmt->execute([$userId]);

    return $employeeCode;
}

$statuses = [
    'submitted',
    'under_review',
    'for_interview',
    'hired',
    'rejected'
];

// =====================================
// HANDLE POST ACTIONS
// =====================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $flashType = 'error';
    $flashMessage = 'Unable to process your request.';

    try {

        if (!valid_csrf()) {
            throw new RuntimeException(
                'Invalid security token. Refresh the page.'
            );
        }

        $action = (string) ($_POST['action'] ?? '');
        $actor = (int) $user['id'];

        $pdo->beginTransaction();

        // =====================================
        // UPDATE APPLICATION STATUS / HIRE
        // =====================================

        if ($action === 'update_status' && $isHR) {

            $id = recId(
                $_POST['application_id'] ?? null
            );

            $next = strtolower(trim(
                (string) (
                    $_POST['application_status'] ?? ''
                )
            ));

            if (!in_array($next, $statuses, true)) {
                throw new RuntimeException(
                    'Invalid application status.'
                );
            }

            $stmt = $pdo->prepare(
                'SELECT
                    id,
                    user_id,
                    application_status,
                    deleted_at
                 FROM job_applications
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$id]);

            $app = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$app) {
                throw new RuntimeException(
                    'Application not found.'
                );
            }

            if ($app['deleted_at'] !== null) {
                throw new RuntimeException(
                    'Restore the application first.'
                );
            }

            if (
                strtolower(
                    (string) $app['application_status']
                ) === 'hired'
            ) {
                throw new RuntimeException(
                    'This applicant has already been hired.'
                );
            }

            // =====================================
            // HIRE APPLICANT
            // =====================================

            if ($next === 'hired') {

                /*
                 * Create employee record and convert
                 * the applicant account in the same
                 * database transaction.
                 */

                $employeeCode = recCreateEmployee(
                    $pdo,
                    $id,
                    $actor
                );

                $stmt = $pdo->prepare(
                    "UPDATE job_applications
                     SET application_status = 'hired'
                     WHERE id = ?
                       AND application_status <> 'hired'
                       AND deleted_at IS NULL"
                );

                $stmt->execute([$id]);

                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Unable to update application status.'
                    );
                }

                recAudit(
                    $pdo,
                    $actor,
                    (int) $app['user_id'],
                    'RECRUITMENT_HIRED',
                    'Application #' . $id .
                    ' hired. Employee Code: ' .
                    $employeeCode
                );

                $flashMessage =
                    'Applicant successfully hired! Employee record created. Employee Code: ' .
                    $employeeCode;

            } else {

                // =====================================
                // NORMAL STATUS UPDATE
                // =====================================

                $stmt = $pdo->prepare(
                    "UPDATE job_applications
                     SET application_status = ?
                     WHERE id = ?
                       AND application_status <> 'hired'
                       AND deleted_at IS NULL"
                );

                $stmt->execute([
                    $next,
                    $id
                ]);

                recAudit(
                    $pdo,
                    $actor,
                    (int) $app['user_id'],
                    'RECRUITMENT_STATUS',
                    'Application #' . $id .
                    ': ' . $app['application_status'] .
                    ' to ' . $next
                );

                $flashMessage = 'Application status updated.';
            }

        // =====================================
        // ARCHIVE / RESTORE APPLICATION
        // =====================================

        } elseif (
            in_array(
                $action,
                [
                    'archive_application',
                    'restore_application'
                ],
                true
            ) && $isHR
        ) {

            $id = recId(
                $_POST['application_id'] ?? null
            );

            $stmt = $pdo->prepare(
                'SELECT
                    user_id,
                    application_status,
                    deleted_at
                 FROM job_applications
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$id]);

            $app = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$app) {
                throw new RuntimeException(
                    'Application not found.'
                );
            }

            if ($action === 'archive_application') {

                if (
                    strtolower(
                        (string) $app['application_status']
                    ) === 'hired'
                ) {
                    throw new RuntimeException(
                        'Hired applications cannot be archived.'
                    );
                }

                if ($app['deleted_at'] !== null) {
                    throw new RuntimeException(
                        'Already archived.'
                    );
                }

                $pdo->prepare(
                    'UPDATE job_applications
                     SET deleted_at = NOW()
                     WHERE id = ?'
                )->execute([$id]);

                $flashMessage = 'Application archived.';

            } else {

                if ($app['deleted_at'] === null) {
                    throw new RuntimeException(
                        'Application is not archived.'
                    );
                }

                $pdo->prepare(
                    'UPDATE job_applications
                     SET deleted_at = NULL
                     WHERE id = ?'
                )->execute([$id]);

                $flashMessage = 'Application restored.';
            }

            recAudit(
                $pdo,
                $actor,
                (int) $app['user_id'],
                strtoupper($action),
                'Application #' . $id
            );

        // =====================================
        // CREATE JOB OPENING
        // =====================================

        } elseif (
            $action === 'add_opening' &&
            $isHR
        ) {

            $positionId = recId(
                $_POST['position_id'] ?? null
            );

            $stmt = $pdo->prepare(
                'SELECT id
                 FROM positions
                 WHERE id = ?
                 LIMIT 1'
            );

            $stmt->execute([$positionId]);

            if (!$stmt->fetchColumn()) {
                throw new RuntimeException(
                    'Position not found.'
                );
            }

            $stmt = $pdo->prepare(
                'INSERT INTO job_openings
                 (
                    position_id,
                    is_open,
                    created_by,
                    opened_at
                 )
                 VALUES (?, 1, ?, NOW())'
            );

            $stmt->execute([
                $positionId,
                $actor
            ]);

            recAudit(
                $pdo,
                $actor,
                null,
                'JOB_OPENING_CREATE',
                'Opening #' . $pdo->lastInsertId()
            );

            $flashMessage = 'Job opening created.';

        // =====================================
        // OPEN / CLOSE JOB OPENING
        // =====================================

        } elseif (
            $action === 'toggle_opening' &&
            $isHR
        ) {

            $id = recId(
                $_POST['opening_id'] ?? null
            );

            $stmt = $pdo->prepare(
                'SELECT
                    is_open,
                    deleted_at
                 FROM job_openings
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$id]);

            $opening = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$opening ||
                $opening['deleted_at'] !== null
            ) {
                throw new RuntimeException(
                    'Opening not found.'
                );
            }

            $next = (int) $opening['is_open'] === 1
                ? 0
                : 1;

            $pdo->prepare(
                'UPDATE job_openings
                 SET is_open = ?,
                     closed_at = ?
                 WHERE id = ?'
            )->execute([
                $next,
                $next ? null : date('Y-m-d H:i:s'),
                $id
            ]);

            recAudit(
                $pdo,
                $actor,
                null,
                'JOB_OPENING_STATUS',
                'Opening #' . $id .
                ': ' . ($next ? 'Open' : 'Closed')
            );

            $flashMessage = 'Job opening ' .
                ($next ? 'opened.' : 'closed.');

        // =====================================
        // ARCHIVE / RESTORE JOB OPENING
        // =====================================

        } elseif (
            in_array(
                $action,
                [
                    'archive_opening',
                    'restore_opening'
                ],
                true
            ) && $isHR
        ) {

            $id = recId(
                $_POST['opening_id'] ?? null
            );

            $stmt = $pdo->prepare(
                'SELECT deleted_at
                 FROM job_openings
                 WHERE id = ?
                 FOR UPDATE'
            );

            $stmt->execute([$id]);

            $opening = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$opening) {
                throw new RuntimeException(
                    'Opening not found.'
                );
            }

            if ($action === 'archive_opening') {

                if ($opening['deleted_at'] !== null) {
                    throw new RuntimeException(
                        'Already archived.'
                    );
                }

                $pdo->prepare(
                    'UPDATE job_openings
                     SET deleted_at = NOW(),
                         is_open = 0,
                         closed_at = NOW()
                     WHERE id = ?'
                )->execute([$id]);

                $flashMessage = 'Opening archived.';

            } else {

                if ($opening['deleted_at'] === null) {
                    throw new RuntimeException(
                        'Opening is not archived.'
                    );
                }

                $pdo->prepare(
                    'UPDATE job_openings
                     SET deleted_at = NULL
                     WHERE id = ?'
                )->execute([$id]);

                $flashMessage =
                    'Opening restored. Reopen it when ready.';
            }

            recAudit(
                $pdo,
                $actor,
                null,
                strtoupper($action),
                'Opening #' . $id
            );

        // =====================================
        // APPLICANT: APPLY FOR JOB
        // =====================================

        } elseif (
            $action === 'apply' &&
            $isApplicant
        ) {

            $openingId = recId(
                $_POST['opening_id'] ?? null
            );

            $stmt = $pdo->prepare(
                'SELECT
                    jo.id,
                    p.position_name
                 FROM job_openings jo
                 JOIN positions p
                    ON p.id = jo.position_id
                 WHERE jo.id = ?
                   AND jo.is_open = 1
                   AND jo.deleted_at IS NULL
                 FOR UPDATE'
            );

            $stmt->execute([$openingId]);

            $opening = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$opening) {
                throw new RuntimeException(
                    'This position is not accepting applications.'
                );
            }

            $stmt = $pdo->prepare(
                'SELECT id
                 FROM job_applications
                 WHERE user_id = ?
                   AND job_opening_id = ?
                   AND deleted_at IS NULL
                 LIMIT 1'
            );

            $stmt->execute([
                $actor,
                $openingId
            ]);

            if ($stmt->fetchColumn()) {
                throw new RuntimeException(
                    'You have already applied for this opening.'
                );
            }

            $stmt = $pdo->prepare(
                'INSERT INTO job_applications
                 (
                    user_id,
                    job_opening_id,
                    position_applied,
                    application_status,
                    applied_at
                 )
                 VALUES (?, ?, ?, ?, NOW())'
            );

            $stmt->execute([
                $actor,
                $openingId,
                $opening['position_name'],
                'submitted'
            ]);

            recAudit(
                $pdo,
                $actor,
                $actor,
                'JOB_APPLICATION_SUBMIT',
                'Application #' . $pdo->lastInsertId()
            );

            $flashMessage = 'Application submitted.';

        } else {

            throw new RuntimeException(
                'You are not authorized for this action.'
            );
        }

        $pdo->commit();
        $flashType = 'success';

    } catch (RuntimeException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $flashMessage = $e->getMessage();

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'Recruitment: ' . $e->getMessage()
        );

        $flashMessage =
            'Database error. Check the recruitment tables and server logs.';
    }

    $_SESSION['recruitment_flash'] = [
        $flashType,
        $flashMessage
    ];

    header(
        'Location: recruitment.php',
        true,
        303
    );

    exit;
}

// =====================================
// FLASH MESSAGE
// =====================================

$flash = $_SESSION['recruitment_flash'] ?? null;
unset($_SESSION['recruitment_flash']);

// =====================================
// GET JOB OPENINGS
// =====================================

$openings = $pdo->query(
    'SELECT
        jo.id,
        jo.is_open,
        jo.deleted_at,
        p.position_name,
        d.department_name
     FROM job_openings jo
     JOIN positions p
        ON p.id = jo.position_id
     LEFT JOIN departments d
        ON d.id = p.department_id
     ORDER BY jo.id DESC
     LIMIT 250'
)->fetchAll(PDO::FETCH_ASSOC);

// =====================================
// GET POSITIONS
// =====================================

$positions = $isHR
    ? $pdo->query(
        'SELECT
            p.id,
            p.position_name,
            d.department_name
         FROM positions p
         LEFT JOIN departments d
            ON d.id = p.department_id
         ORDER BY
            d.department_name,
            p.position_name'
    )->fetchAll(PDO::FETCH_ASSOC)
    : [];

// =====================================
// GET APPLICATIONS
// =====================================

if ($isHR) {

    $applications = $pdo->query(
        'SELECT
            a.id,
            a.user_id,
            a.position_applied,
            a.application_status,
            a.applied_at,
            a.deleted_at,
            u.full_name,
            u.email
         FROM job_applications a
         JOIN users u
            ON u.id = a.user_id
         ORDER BY
            a.applied_at DESC,
            a.id DESC
         LIMIT 500'
    )->fetchAll(PDO::FETCH_ASSOC);

} else {

    $stmt = $pdo->prepare(
        'SELECT
            id,
            position_applied,
            application_status,
            applied_at
         FROM job_applications
         WHERE user_id = ?
           AND deleted_at IS NULL
         ORDER BY
            applied_at DESC,
            id DESC
         LIMIT 100'
    );

    $stmt->execute([(int) $user['id']]);

    $applications = $stmt->fetchAll(
        PDO::FETCH_ASSOC
    );
}

// =====================================
// STATISTICS
// =====================================

$total = 0;
$inProgress = 0;
$hiredCount = 0;

foreach ($applications as $app) {

    if (
        array_key_exists('deleted_at', $app) &&
        $app['deleted_at'] !== null
    ) {
        continue;
    }

    $total++;

    if ($app['application_status'] === 'hired') {
        $hiredCount++;
    } elseif ($app['application_status'] !== 'rejected') {
        $inProgress++;
    }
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

<title>
    Recruitment | McDonald's San Pedro Bayan
</title>

<link rel="stylesheet" href="../css/style.css">

<style>
:root {
    --re-green: #718b75;
    --re-dark: #526d57;
    --re-border: #e3e9e1;
    --re-red: #a04343;
}

.re-head {
    margin: 26px 0 20px;
}

.re-head h1 {
    font-size: 30px;
    margin: 0 0 8px;
}

.re-muted {
    font-size: 14px;
    color: #788078;
    line-height: 1.6;
}

.re-stats {
    display: grid;
    grid-template-columns:
        repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 20px;
}

.re-stats strong {
    display: block;
    font-size: 30px;
    margin-top: 8px;
    color: var(--re-dark);
}

.re-panel {
    margin-bottom: 20px;
}

.re-panel h2 {
    margin: 0 0 13px;
    font-size: 22px;
}

.re-form {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: flex-end;
    margin-top: 15px;
}

.re-form label {
    display: block;
    font-size: 13px;
    font-weight: 700;
    margin-bottom: 7px;
}

.re-form select,
.re-filter,
.re-status-select {
    min-height: 42px;
    padding: 10px;
    font: inherit;
    border: 1px solid var(--re-border);
    border-radius: 9px;
    color: #26332a;
    background: white;
}

.re-form select {
    min-width: 220px;
    max-width: 100%;
}

.re-filter {
    width: 100%;
    max-width: 370px;
    margin: 5px 0 15px;
}

.re-btn {
    border: 0;
    border-radius: 9px;
    padding: 10px 13px;
    background: var(--re-green);
    color: white;
    font: inherit;
    font-weight: 700;
    cursor: pointer;
}

.re-btn:hover {
    background: var(--re-dark);
}

.re-btn.small {
    padding: 8px 10px;
    font-size: 13px;
}

.re-btn.soft {
    background: #e8efe8;
    color: var(--re-dark);
}

.re-btn.danger {
    background: #f9e7e7;
    color: var(--re-red);
}

.re-scroll {
    overflow-x: auto;
}

.re-table {
    width: 100%;
    min-width: 650px;
    border-collapse: collapse;
}

.re-table th,
.re-table td {
    text-align: left;
    vertical-align: top;
    padding: 12px 9px;
    border-bottom: 1px solid var(--re-border);
    font-size: 14px;
}

.re-table th,
.re-table small {
    color: #788078;
}

.re-table small {
    display: block;
    margin-top: 5px;
}

.re-chip {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 30px;
    background: #eef2ee;
    color: var(--re-dark);
    font-size: 12px;
    font-weight: 700;
}

.re-chip.hired {
    background: #e3f0e4;
    color: #2e6940;
}

.re-chip.rejected,
.re-chip.archived {
    background: #f9e7e7;
    color: var(--re-red);
}

.re-chip.under_review,
.re-chip.for_interview {
    background: #fff1d0;
    color: #806329;
}

.re-status-cell {
    min-width: 220px;
}

.re-status-form {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 7px;
    margin: 8px 0;
}

.re-status-select {
    min-width: 155px;
    max-width: 100%;
}

.re-actions {
    display: flex;
    align-items: center;
    gap: 7px;
    flex-wrap: wrap;
}

.re-flash {
    padding: 14px;
    border-radius: 9px;
    margin-bottom: 16px;
}

.re-flash.success {
    background: #e8efe8;
    color: var(--re-dark);
}

.re-flash.error {
    background: #f9e7e7;
    color: var(--re-red);
}

/* GENERAL ACTION DIALOG */

.re-dialog {
    width: min(450px, 94vw);
    border: 1px solid var(--re-border);
    border-radius: 16px;
    padding: 24px;
    color: #26332a;
}

.re-dialog::backdrop {
    background: rgba(20, 32, 24, 0.55);
}

.re-dialog-actions {
    display: flex;
    gap: 10px;
    justify-content: flex-end;
    flex-wrap: wrap;
    margin-top: 18px;
}

.re-table tr[hidden] {
    display: none;
}

/* HIRE CONFIRMATION MODAL */

.re-hire-dialog {
    width: min(440px, 92vw);
    padding: 30px;
    border: 1px solid var(--re-border);
    border-radius: 18px;
    text-align: center;
    color: #26332a;
    box-shadow: 0 20px 60px rgba(0, 0, 0, .18);
}

.re-hire-dialog::backdrop {
    background: rgba(20, 32, 24, .58);
    backdrop-filter: blur(3px);
}

.hire-icon {
    width: 65px;
    height: 65px;
    margin: 0 auto 18px;
    border-radius: 50%;
    background: #e5f1e6;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #39764a;
    font-size: 32px;
    font-weight: bold;
}

.re-hire-dialog h3 {
    font-size: 23px;
    margin: 0 0 12px;
    color: #344b38;
}

.re-hire-dialog p {
    color: #748075;
    font-size: 14px;
    line-height: 1.7;
    margin-bottom: 22px;
}

.re-hire-dialog .re-dialog-actions {
    justify-content: center;
}

.hire-confirm-btn {
    background: #39764a;
    min-width: 125px;
}

.hire-confirm-btn:hover {
    background: #285c37;
}

@media (max-width: 700px) {

    .re-stats {
        grid-template-columns: 1fr;
    }

    .re-head h1 {
        font-size: 26px;
    }
}

@media (max-width: 480px) {

    .re-hire-dialog {
        padding: 23px 18px;
    }

    .re-hire-dialog .re-dialog-actions {
        flex-direction: column-reverse;
    }

    .re-hire-dialog .re-btn {
        width: 100%;
    }
}
/* ALL RECRUITMENT BUTTONS - BLACK THEME */

.re-btn,
.re-btn.soft,
.re-btn.danger,
.re-btn.hire-confirm-btn,
.hire-confirm-btn {
    background: #000000 !important;
    color: #ffffff !important;
    border: 1px solid #000000 !important;
}

.re-btn:hover,
.re-btn.soft:hover,
.re-btn.danger:hover,
.re-btn.hire-confirm-btn:hover,
.hire-confirm-btn:hover {
    background: #222222 !important;
    color: #ffffff !important;
    border-color: #222222 !important;
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <!-- SIDEBAR -->
    <?php require __DIR__ . '/../includes/sidebar.php'; ?>

    <!-- MAIN CONTENT -->
    <main class="dashboard-main">

        <header class="topbar">

            <div>
                <strong>McDonald's San Pedro Bayan</strong>
                <div class="muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape(recLabel($role)) ?>
            </span>

        </header>

        <div class="re-head">

            <h1>
                <?= $isHR
                    ? 'Recruitment Management'
                    : 'Job Openings &amp; My Applications' ?>
            </h1>

            <p class="re-muted">
                <?= $isHR
                    ? 'Manage job openings and review applications.'
                    : 'View available positions and track your application status.' ?>
            </p>

        </div>

        <?php if ($flash): ?>

            <div class="re-flash <?= escape($flash[0]) ?>">
                <?= escape($flash[1]) ?>
            </div>

        <?php endif; ?>

        <!-- STATISTICS -->
        <div class="re-stats">

            <div class="dashboard-card">
                <span class="re-muted">Applications</span>
                <strong><?= $total ?></strong>
            </div>

            <div class="dashboard-card">
                <span class="re-muted">In Progress</span>
                <strong><?= $inProgress ?></strong>
            </div>

            <div class="dashboard-card">
                <span class="re-muted">Hired</span>
                <strong><?= $hiredCount ?></strong>
            </div>

        </div>

        <!-- CREATE JOB OPENING -->
        <?php if ($isHR): ?>

            <section class="dashboard-card re-panel">

                <h2>Create Job Opening</h2>

                <form
                    class="re-form"
                    method="POST"
                    action="recruitment.php"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= escape(csrf_token()) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="add_opening"
                    >

                    <div>
                        <label for="positionId">Position</label>

                        <select
                            id="positionId"
                            name="position_id"
                            required
                        >

                            <option value="">
                                Select position
                            </option>

                            <?php foreach ($positions as $position): ?>

                                <option value="<?= (int) $position['id'] ?>">
                                    <?= escape(
                                        (
                                            $position['department_name']
                                            ?? 'No department'
                                        ) . ' — ' .
                                        $position['position_name']
                                    ) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>
                    </div>

                    <button class="re-btn" type="submit">
                        Add Opening
                    </button>

                </form>

            </section>

        <?php endif; ?>

        <!-- JOB OPENINGS -->
        <section class="dashboard-card re-panel">

            <h2>
                <?= $isHR
                    ? 'Job Openings'
                    : 'Available Job Openings' ?>
            </h2>

            <div class="re-scroll">

                <table class="re-table">

                    <thead>
                        <tr>
                            <th>Position</th>
                            <th>Department</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($openings as $opening): ?>

                            <?php
                            if (
                                !$isHR &&
                                (
                                    $opening['deleted_at'] !== null ||
                                    (int) $opening['is_open'] !== 1
                                )
                            ) {
                                continue;
                            }
                            ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?= escape($opening['position_name']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= escape(
                                        $opening['department_name']
                                        ?? 'Not assigned'
                                    ) ?>
                                </td>

                                <td>
                                    <span class="re-chip">
                                        <?= $opening['deleted_at'] !== null
                                            ? 'Archived'
                                            : (
                                                (int) $opening['is_open'] === 1
                                                ? 'Open'
                                                : 'Closed'
                                            ) ?>
                                    </span>
                                </td>

                                <td>

                                    <div class="re-actions">

                                        <?php if ($isHR): ?>

                                            <?php if (
                                                $opening['deleted_at'] !== null
                                            ): ?>

                                                <button
                                                    class="re-btn small soft"
                                                    type="button"
                                                    data-action="restore_opening"
                                                    data-id="<?= (int) $opening['id'] ?>"
                                                    data-message="Restore this job opening?"
                                                >
                                                    Restore
                                                </button>

                                            <?php else: ?>

                                                <button
                                                    class="re-btn small soft"
                                                    type="button"
                                                    data-action="toggle_opening"
                                                    data-id="<?= (int) $opening['id'] ?>"
                                                    data-message="Change this opening's availability?"
                                                >
                                                    <?= (int) $opening['is_open']
                                                        ? 'Close'
                                                        : 'Reopen' ?>
                                                </button>

                                                <button
                                                    class="re-btn small danger"
                                                    type="button"
                                                    data-action="archive_opening"
                                                    data-id="<?= (int) $opening['id'] ?>"
                                                    data-message="Archive this job opening?"
                                                >
                                                    Delete
                                                </button>

                                            <?php endif; ?>

                                        <?php else: ?>

                                            <form
                                                method="POST"
                                                action="recruitment.php"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= escape(csrf_token()) ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="apply"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="opening_id"
                                                    value="<?= (int) $opening['id'] ?>"
                                                >

                                                <button
                                                    class="re-btn small"
                                                    type="submit"
                                                >
                                                    Apply
                                                </button>

                                            </form>

                                        <?php endif; ?>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        </section>

        <!-- APPLICANT RECORDS -->
        <section
            class="dashboard-card re-panel"
            id="applications"
        >

            <h2>
                <?= $isHR
                    ? 'Applicant Records'
                    : 'My Applications' ?>
            </h2>

            <input
                type="search"
                id="applicationSearch"
                class="re-filter"
                placeholder="Search name, position or status..."
                aria-label="Search applications"
            >

            <div class="re-scroll">

                <table
                    class="re-table"
                    id="applicationsTable"
                >

                    <thead>
                        <tr>

                            <?php if ($isHR): ?>
                                <th>Applicant</th>
                            <?php endif; ?>

                            <th>Position</th>
                            <th>Applied</th>
                            <th>Status</th>

                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($applications as $app): ?>

                            <?php
                            $hired = strtolower(
                                (string) $app['application_status']
                            ) === 'hired';

                            $archived = $isHR &&
                                $app['deleted_at'] !== null;
                            ?>

                            <tr class="application-row">

                                <?php if ($isHR): ?>

                                    <td>
                                        <strong>
                                            <?= escape($app['full_name']) ?>
                                        </strong>

                                        <small>
                                            <?= escape($app['email']) ?>
                                        </small>
                                    </td>

                                <?php endif; ?>

                                <td>
                                    <?= escape($app['position_applied']) ?>
                                </td>

                                <td>
                                    <?= escape(
                                        date(
                                            'M d, Y',
                                            strtotime($app['applied_at'])
                                        )
                                    ) ?>
                                </td>

                                <!-- STATUS COLUMN -->
                                <td class="re-status-cell">

                                    <span class="re-chip <?= escape(
                                        $app['application_status']
                                    ) ?>">
                                        <?= escape(
                                            recLabel(
                                                $app['application_status']
                                            )
                                        ) ?>
                                    </span>

                                    <?php if ($archived && !$hired): ?>

                                        <small>Archived</small>

                                        <div style="margin-top:8px">

                                            <button
                                                class="re-btn small soft"
                                                type="button"
                                                data-action="restore_application"
                                                data-id="<?= (int) $app['id'] ?>"
                                                data-message="Restore this application?"
                                            >
                                                Restore
                                            </button>

                                        </div>

                                    <?php elseif ($isHR && !$hired): ?>

                                        <!-- STATUS DROPDOWN AND SAVE -->
                                        <form
                                            method="POST"
                                            action="recruitment.php"
                                            class="re-status-form"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= escape(csrf_token()) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="update_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="application_id"
                                                value="<?= (int) $app['id'] ?>"
                                            >

                                            <select
                                                class="re-status-select"
                                                name="application_status"
                                                aria-label="Change application status"
                                                required
                                            >

                                                <?php foreach ($statuses as $status): ?>

                                                    <option
                                                        value="<?= escape($status) ?>"
                                                        <?= $status === $app['application_status']
                                                            ? 'selected'
                                                            : '' ?>
                                                    >
                                                        <?= escape(recLabel($status)) ?>
                                                    </option>

                                                <?php endforeach; ?>

                                            </select>

                                            <button
                                                type="submit"
                                                class="re-btn small"
                                            >
                                                Save
                                            </button>

                                        </form>

                                        <button
                                            class="re-btn small danger"
                                            type="button"
                                            data-action="archive_application"
                                            data-id="<?= (int) $app['id'] ?>"
                                            data-message="Archive this application?"
                                        >
                                            Delete
                                        </button>

                                    <?php endif; ?>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                        <?php if (!$applications): ?>

                            <tr>
                                <td
                                    colspan="<?= $isHR ? 4 : 3 ?>"
                                    class="re-muted"
                                >
                                    No applications yet.
                                </td>
                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

    </main>

</div>

<!-- GENERAL ACTION CONFIRMATION DIALOG -->

<?php if ($isHR): ?>

<dialog class="re-dialog" id="actionDialog">

    <h3>Confirm Action</h3>

    <p id="actionDescription"></p>

    <form method="POST" action="recruitment.php">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            id="dialogAction"
        >

        <input
            type="hidden"
            name="application_id"
            id="dialogApplicationId"
        >

        <input
            type="hidden"
            name="opening_id"
            id="dialogOpeningId"
        >

        <div class="re-dialog-actions">

            <button
                class="re-btn soft"
                type="button"
                onclick="document.getElementById('actionDialog').close()"
            >
                Cancel
            </button>

            <button class="re-btn" type="submit">
                Confirm
            </button>

        </div>

    </form>

</dialog>

<!-- HIRE CONFIRMATION MODAL -->

<dialog
    class="re-hire-dialog"
    id="hireConfirmDialog"
>

    <div class="hire-icon">
        ✓
    </div>

    <h3>Confirm Hiring</h3>

    <p>
        Are you sure you want to hire this applicant?
        Once confirmed, the application will be marked
        as Hired, the applicant account will become an
        Employee account, and an employee record will
        automatically be created.
    </p>

    <form
        method="POST"
        action="recruitment.php"
        id="hireConfirmForm"
    >

        <input
            type="hidden"
            name="csrf_token"
            id="hireConfirmCsrf"
        >

        <input
            type="hidden"
            name="action"
            value="update_status"
        >

        <input
            type="hidden"
            name="application_id"
            id="hireConfirmApplicationId"
        >

        <input
            type="hidden"
            name="application_status"
            value="hired"
        >

        <div class="re-dialog-actions">

            <button
                type="button"
                class="re-btn soft"
                onclick="document.getElementById('hireConfirmDialog').close()"
            >
                Cancel
            </button>

            <button
                type="submit"
                class="re-btn hire-confirm-btn"
            >
                Confirm Hire
            </button>

        </div>

    </form>

</dialog>

<?php endif; ?>

<!-- LOGOUT DIALOG -->

<dialog
    class="confirm-dialog"
    id="logoutDialog"
>

    <h3>Confirm Logout</h3>

    <p>Are you sure you want to log out?</p>

    <div class="dialog-actions">

        <button
            class="dialog-btn"
            type="button"
            onclick="document.getElementById('logoutDialog').close()"
        >
            Cancel
        </button>

        <form action="../logout.php" method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button
                class="dialog-btn confirm"
                type="submit"
            >
                Log Out
            </button>

        </form>

    </div>

</dialog>

<script>
// =====================================
// SIDEBAR
// =====================================

document.getElementById(
    'sidebarToggle'
)?.addEventListener('click', () => {

    document.body.classList.toggle('collapsed');

});

// =====================================
// LOGOUT
// =====================================

document.getElementById(
    'openLogout'
)?.addEventListener('click', () => {

    document.getElementById(
        'logoutDialog'
    ).showModal();

});

// =====================================
// SEARCH APPLICANTS
// =====================================

document.getElementById(
    'applicationSearch'
)?.addEventListener('input', e => {

    const q = e.currentTarget.value
        .toLowerCase()
        .trim();

    document.querySelectorAll(
        '#applicationsTable .application-row'
    ).forEach(row => {

        row.hidden = !row.textContent
            .toLowerCase()
            .includes(q);

    });

});

// =====================================
// HR ACTION CONFIRMATION
// =====================================

<?php if ($isHR): ?>

document.querySelectorAll(
    '[data-action]'
).forEach(button => {

    button.addEventListener('click', () => {

        const action = button.dataset.action;

        document.getElementById(
            'dialogAction'
        ).value = action;

        document.getElementById(
            'dialogApplicationId'
        ).value = action.includes('application')
            ? button.dataset.id
            : '';

        document.getElementById(
            'dialogOpeningId'
        ).value = action.includes('opening')
            ? button.dataset.id
            : '';

        document.getElementById(
            'actionDescription'
        ).textContent = button.dataset.message;

        document.getElementById(
            'actionDialog'
        ).showModal();

    });

});

// =====================================
// CONFIRM HIRED STATUS - CUSTOM MODAL
// =====================================

document.querySelectorAll(
    'form.re-status-form'
).forEach(form => {

    form.addEventListener('submit', e => {

        const status = form.querySelector(
            'select[name="application_status"]'
        )?.value;

        if (status === 'hired') {

            e.preventDefault();

            const dialog = document.getElementById(
                'hireConfirmDialog'
            );

            document.getElementById(
                'hireConfirmApplicationId'
            ).value = form.querySelector(
                'input[name="application_id"]'
            ).value;

            document.getElementById(
                'hireConfirmCsrf'
            ).value = form.querySelector(
                'input[name="csrf_token"]'
            ).value;

            dialog.showModal();

        }

    });

});

<?php endif; ?>

</script>

<!-- ACCOUNT INFO -->

<?php
$widgetPath =
    __DIR__ . '/../includes/account_widget.php';

if (is_file($widgetPath)) {
    require $widgetPath;
}
?>

</body>
</html>
