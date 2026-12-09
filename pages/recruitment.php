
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
        // UPDATE APPLICATION STATUS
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

            // HIRED STATUS CANNOT BE CHANGED
            if (
                strtolower(
                    (string) $app['application_status']
                ) === 'hired'
            ) {
                throw new RuntimeException(
                    'Hired application status cannot be changed.'
                );
            }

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

            $flashMessage = $next === 'hired'
                ? 'Applicant marked as Hired.'
                : 'Application status updated.';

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

@media (max-width: 700px) {

    .re-stats {
        grid-template-columns: 1fr;
    }

    .re-head h1 {
        font-size: 26px;
    }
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

            <div
                class="re-flash <?= escape($flash[0]) ?>"
            >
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

                            <?php foreach (
                                $positions as $position
                            ): ?>

                                <option
                                    value="<?= (int) $position['id'] ?>"
                                >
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

                    <button
                        class="re-btn"
                        type="submit"
                    >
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

                        <?php foreach (
                            $openings as $opening
                        ): ?>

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
                                        <?= escape(
                                            $opening['position_name']
                                        ) ?>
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

                        <?php foreach (
                            $applications as $app
                        ): ?>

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
                                            <?= escape(
                                                $app['full_name']
                                            ) ?>
                                        </strong>

                                        <small>
                                            <?= escape(
                                                $app['email']
                                            ) ?>
                                        </small>
                                    </td>

                                <?php endif; ?>

                                <td>
                                    <?= escape(
                                        $app['position_applied']
                                    ) ?>
                                </td>

                                <td>
                                    <?= escape(
                                        date(
                                            'M d, Y',
                                            strtotime(
                                                $app['applied_at']
                                            )
                                        )
                                    ) ?>
                                </td>

                                <!-- STATUS COLUMN -->
                                <td class="re-status-cell">

                                    <span
                                        class="re-chip <?= escape(
                                            $app['application_status']
                                        ) ?>"
                                    >
                                        <?= escape(
                                            recLabel(
                                                $app['application_status']
                                            )
                                        ) ?>
                                    </span>

                                    <?php if (
                                        $archived &&
                                        !$hired
                                    ): ?>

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

                                    <?php elseif (
                                        $isHR &&
                                        !$hired
                                    ): ?>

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

                                                <?php foreach (
                                                    $statuses as $status
                                                ): ?>

                                                    <option
                                                        value="<?= escape($status) ?>"
                                                        <?= $status === $app['application_status']
                                                            ? 'selected'
                                                            : '' ?>
                                                    >
                                                        <?= escape(
                                                            recLabel($status)
                                                        ) ?>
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

                                    <!-- HIRED: BADGE ONLY -->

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

<!-- CONFIRMATION DIALOG -->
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

            <button
                class="re-btn"
                type="submit"
            >
                Confirm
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
// CONFIRM HIRED STATUS
// =====================================

document.querySelectorAll(
    'form.re-status-form'
).forEach(form => {

    form.addEventListener('submit', e => {

        const status = form.querySelector(
            'select[name="application_status"]'
        )?.value;

        if (
            status === 'hired' &&
            !confirm(
                'Save this applicant as Hired? The status cannot be changed afterward.'
            )
        ) {
            e.preventDefault();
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
