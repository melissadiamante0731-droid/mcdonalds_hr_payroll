<?php
require_once __DIR__ . '/../includes/auth.php';

global $pdo;

date_default_timezone_set('Asia/Manila');

$user = require_login();
$role = (string)($user['role_name'] ?? '');
$actor = (int)$user['id'];

$canEvaluate = in_array($role, [
    'administrator',
    'department_manager'
], true);

$canReview = in_array($role, [
    'administrator',
    'hr_officer'
], true);

if (!in_array($role, [
    'administrator',
    'hr_officer',
    'department_manager',
    'employee'
], true)) {
    http_response_code(403);
    exit('Access denied.');
}

// =====================================
// HELPERS
// =====================================

function peDate(string $value): bool
{
    $d = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $value
    );

    return $d !== false &&
        $d->format('Y-m-d') === $value;
}

function peGo(string $type, string $message): void
{
    $_SESSION['performance_flash'] = [
        'type' => $type,
        'message' => $message
    ];

    header('Location: performance.php', true, 303);
    exit;
}

function peAudit(
    PDO $pdo,
    int $actor,
    string $action,
    int $id
): void {
    $s = $pdo->prepare(
        'INSERT INTO audit_logs
         (actor_user_id, action, details)
         VALUES (?, ?, ?)'
    );

    $s->execute([
        $actor,
        $action,
        'Performance evaluation #' . $id
    ]);
}

// =====================================
// CURRENT USER EMPLOYEE PROFILE
// =====================================

$ownEmployeeId = 0;
$managerDept = 0;

try {
    $q = $pdo->prepare(
        'SELECT id, department_id
         FROM employees
         WHERE user_id = ?
           AND deleted_at IS NULL
         LIMIT 1'
    );

    $q->execute([$actor]);
    $own = $q->fetch(PDO::FETCH_ASSOC);

    $ownEmployeeId = (int)($own['id'] ?? 0);
    $managerDept = (int)($own['department_id'] ?? 0);

} catch (Throwable $e) {
    error_log(
        'Performance profile: ' . $e->getMessage()
    );
}

// =====================================
// SAVE / REVIEW
// =====================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!valid_csrf()) {
            throw new RuntimeException(
                'Session expired. Refresh the page.'
            );
        }

        $action = (string)($_POST['action'] ?? '');

        $pdo->beginTransaction();

        // =================================
        // CREATE / UPDATE EVALUATION
        // =================================

        if ($action === 'save') {
            if (!$canEvaluate) {
                throw new RuntimeException(
                    'Not authorized to evaluate.'
                );
            }

            $id = max(
                0,
                (int)($_POST['evaluation_id'] ?? 0)
            );

            $employeeId = (int)(
                $_POST['employee_id'] ?? 0
            );

            $date = (string)(
                $_POST['evaluation_date'] ?? ''
            );

            $state = (
                ($_POST['submit_mode'] ?? '') === 'submit'
            ) ? 'Submitted' : 'Draft';

            if (!peDate($date)) {
                throw new RuntimeException(
                    'Select a valid evaluation date.'
                );
            }

            if ($date > date('Y-m-d')) {
                throw new RuntimeException(
                    'Future evaluation dates are not allowed.'
                );
            }

            $s = $pdo->prepare(
                'SELECT id, department_id
                 FROM employees
                 WHERE id = ?
                   AND deleted_at IS NULL
                 LIMIT 1'
            );

            $s->execute([$employeeId]);
            $emp = $s->fetch(PDO::FETCH_ASSOC);

            if (!$emp) {
                throw new RuntimeException(
                    'Employee not found.'
                );
            }

            if (
                $role === 'department_manager' &&
                (
                    $managerDept < 1 ||
                    (int)$emp['department_id'] !==
                    $managerDept
                )
            ) {
                throw new RuntimeException(
                    'You may evaluate employees in your department only.'
                );
            }

            if ($employeeId === $ownEmployeeId) {
                throw new RuntimeException(
                    'You cannot evaluate yourself.'
                );
            }

            $fields = [
                'attendance_rating',
                'punctuality_rating',
                'teamwork_rating',
                'productivity_rating',
                'customer_service_rating'
            ];

            $ratings = [];

            foreach ($fields as $field) {
                $v = filter_var(
                    $_POST[$field] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (
                    $v === false ||
                    $v < 1 ||
                    $v > 5
                ) {
                    throw new RuntimeException(
                        'All ratings must be from 1 to 5.'
                    );
                }

                $ratings[] = $v;
            }

            $average = number_format(
                array_sum($ratings) / 5,
                2,
                '.',
                ''
            );

            $strengths = trim(
                (string)($_POST['strengths'] ?? '')
            );

            $improvement = trim(
                (string)(
                    $_POST['areas_for_improvement'] ?? ''
                )
            );

            if (
                strlen($strengths) > 2000 ||
                strlen($improvement) > 2000
            ) {
                throw new RuntimeException(
                    'Comments are too long.'
                );
            }

            if ($id > 0) {
                $s = $pdo->prepare(
                    'SELECT
                        employee_id,
                        evaluator_user_id,
                        status
                     FROM performance_evaluations
                     WHERE id = ?
                     FOR UPDATE'
                );

                $s->execute([$id]);
                $existing = $s->fetch(PDO::FETCH_ASSOC);

                if (
                    !$existing ||
                    (int)$existing['evaluator_user_id']
                        !== $actor ||
                    !in_array(
                        $existing['status'],
                        ['Draft', 'Needs Revision'],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        'This evaluation cannot be edited.'
                    );
                }

                if (
                    (int)$existing['employee_id']
                    !== $employeeId
                ) {
                    throw new RuntimeException(
                        'Employee cannot be changed on existing evaluation.'
                    );
                }

                $s = $pdo->prepare(
                    'UPDATE performance_evaluations
                     SET evaluation_date = ?,
                         attendance_rating = ?,
                         punctuality_rating = ?,
                         teamwork_rating = ?,
                         productivity_rating = ?,
                         customer_service_rating = ?,
                         average_rating = ?,
                         strengths = ?,
                         areas_for_improvement = ?,
                         status = ?,
                         reviewed_by = NULL,
                         reviewed_at = NULL,
                         review_notes = NULL
                     WHERE id = ?'
                );

                $s->execute([
                    $date,
                    ...$ratings,
                    $average,
                    $strengths ?: null,
                    $improvement ?: null,
                    $state,
                    $id
                ]);

                $event = $state === 'Submitted'
                    ? 'PERFORMANCE_SUBMIT'
                    : 'PERFORMANCE_UPDATE';

            } else {
                $s = $pdo->prepare(
                    'INSERT INTO performance_evaluations
                     (
                        employee_id,
                        evaluator_user_id,
                        evaluation_date,
                        attendance_rating,
                        punctuality_rating,
                        teamwork_rating,
                        productivity_rating,
                        customer_service_rating,
                        average_rating,
                        strengths,
                        areas_for_improvement,
                        status
                     )
                     VALUES (
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                     )'
                );

                $s->execute([
                    $employeeId,
                    $actor,
                    $date,
                    ...$ratings,
                    $average,
                    $strengths ?: null,
                    $improvement ?: null,
                    $state
                ]);

                $id = (int)$pdo->lastInsertId();

                $event = $state === 'Submitted'
                    ? 'PERFORMANCE_SUBMIT'
                    : 'PERFORMANCE_CREATE';
            }

            peAudit($pdo, $actor, $event, $id);

            $message = $state === 'Submitted'
                ? 'Evaluation submitted for HR review.'
                : 'Evaluation draft saved.';

        // =================================
        // HR REVIEW
        // =================================

        } elseif ($action === 'review') {
            if (!$canReview) {
                throw new RuntimeException(
                    'Only HR or Administrator can review.'
                );
            }

            $id = (int)(
                $_POST['evaluation_id'] ?? 0
            );

            $decision = (string)(
                $_POST['decision'] ?? ''
            );

            $notes = trim(
                (string)($_POST['review_notes'] ?? '')
            );

            if (!in_array($decision, [
                'Reviewed',
                'Needs Revision'
            ], true)) {
                throw new RuntimeException(
                    'Invalid review decision.'
                );
            }

            if (
                $decision === 'Needs Revision' &&
                strlen($notes) < 5
            ) {
                throw new RuntimeException(
                    'Please provide a reason for revision.'
                );
            }

            if (strlen($notes) > 2000) {
                throw new RuntimeException(
                    'Review notes are too long.'
                );
            }

            $s = $pdo->prepare(
                'SELECT evaluator_user_id, status
                 FROM performance_evaluations
                 WHERE id = ?
                 FOR UPDATE'
            );

            $s->execute([$id]);
            $record = $s->fetch(PDO::FETCH_ASSOC);

            if (
                !$record ||
                $record['status'] !== 'Submitted'
            ) {
                throw new RuntimeException(
                    'Only submitted evaluations can be reviewed.'
                );
            }

            if (
                (int)$record['evaluator_user_id']
                === $actor
            ) {
                throw new RuntimeException(
                    'The evaluator cannot review their own evaluation.'
                );
            }

            $s = $pdo->prepare(
                'UPDATE performance_evaluations
                 SET status = ?,
                     review_notes = ?,
                     reviewed_by = ?,
                     reviewed_at = NOW()
                 WHERE id = ?'
            );

            $s->execute([
                $decision,
                $notes ?: null,
                $actor,
                $id
            ]);

            peAudit(
                $pdo,
                $actor,
                $decision === 'Reviewed'
                    ? 'PERFORMANCE_REVIEWED'
                    : 'PERFORMANCE_REVISION_REQUESTED',
                $id
            );

            $message = $decision === 'Reviewed'
                ? 'Evaluation reviewed. Employee can now see the result.'
                : 'Evaluation returned for revision.';

        } else {
            throw new RuntimeException(
                'Invalid action.'
            );
        }

        $pdo->commit();

        peGo('success', $message);

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if (!($e instanceof RuntimeException)) {
            error_log(
                'Performance save: ' . $e->getMessage()
            );
        }

        peGo(
            'error',
            $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Could not save. Check for duplicate evaluation date or missing database tables.'
        );
    }
}

// =====================================
// LOAD PAGE DATA
// =====================================

$flash = $_SESSION['performance_flash'] ?? null;
unset($_SESSION['performance_flash']);

$employees = [];
$rows = [];
$editing = null;
$error = '';

$status = (string)($_GET['status'] ?? 'All');

if (!in_array($status, [
    'All',
    'Draft',
    'Submitted',
    'Reviewed',
    'Needs Revision'
], true)) {
    $status = 'All';
}

$search = trim(
    (string)($_GET['search'] ?? '')
);

if (strlen($search) > 100) {
    $search = substr($search, 0, 100);
}

try {
    // Available employees for evaluation.

    if ($canEvaluate) {
        $sql = '
            SELECT id, employee_code, full_name
            FROM employees
            WHERE deleted_at IS NULL
        ';

        $p = [];

        if ($role === 'department_manager') {
            $sql .= ' AND department_id = ?';
            $p[] = $managerDept;
        }

        if ($ownEmployeeId) {
            $sql .= ' AND id <> ?';
            $p[] = $ownEmployeeId;
        }

        $sql .= ' ORDER BY full_name';

        $s = $pdo->prepare($sql);
        $s->execute($p);

        $employees = $s->fetchAll(
            PDO::FETCH_ASSOC
        );
    }

    // Role-based evaluation history.

    $sql = '
        SELECT
            pe.*,
            e.employee_code,
            e.full_name AS employee_name,
            u.full_name AS evaluator_name,
            r.full_name AS reviewer_name

        FROM performance_evaluations pe

        JOIN employees e
            ON e.id = pe.employee_id

        JOIN users u
            ON u.id = pe.evaluator_user_id

        LEFT JOIN users r
            ON r.id = pe.reviewed_by

        WHERE 1 = 1
    ';

    $p = [];

    if ($role === 'employee') {
        $sql .= "
            AND pe.employee_id = ?
            AND pe.status = 'Reviewed'
        ";

        $p[] = $ownEmployeeId;

    } elseif ($role === 'department_manager') {
        $sql .= '
            AND pe.evaluator_user_id = ?
            AND e.department_id = ?
        ';

        array_push(
            $p,
            $actor,
            $managerDept
        );
    }

    if (
        $status !== 'All' &&
        $role !== 'employee'
    ) {
        $sql .= ' AND pe.status = ?';
        $p[] = $status;
    }

    if ($search !== '') {
        $sql .= '
            AND (
                e.full_name LIKE ?
                OR e.employee_code LIKE ?
            )
        ';

        $p[] = '%' . $search . '%';
        $p[] = '%' . $search . '%';
    }

    $sql .= '
        ORDER BY
            pe.evaluation_date DESC,
            pe.id DESC

        LIMIT 200
    ';

    $s = $pdo->prepare($sql);
    $s->execute($p);

    $rows = $s->fetchAll(
        PDO::FETCH_ASSOC
    );

    // Load an editable draft.

    $editId = (int)($_GET['edit'] ?? 0);

    if ($canEvaluate && $editId > 0) {
        $s = $pdo->prepare(
            "SELECT pe.*, e.department_id
             FROM performance_evaluations pe
             JOIN employees e
                 ON e.id = pe.employee_id
             WHERE pe.id = ?
               AND pe.evaluator_user_id = ?
               AND pe.status IN (
                    'Draft',
                    'Needs Revision'
               )
             LIMIT 1"
        );

        $s->execute([$editId, $actor]);

        $potential = $s->fetch(
            PDO::FETCH_ASSOC
        );

        if (
            $potential &&
            (
                $role !== 'department_manager' ||
                (int)$potential['department_id']
                    === $managerDept
            )
        ) {
            $editing = $potential;
        }
    }

} catch (Throwable $e) {
    error_log(
        'Performance list: ' . $e->getMessage()
    );

    $error =
        'Unable to load evaluations. Run the SQL setup first.';
}

// =====================================
// SUMMARY
// =====================================

$counts = [
    'Draft' => 0,
    'Submitted' => 0,
    'Reviewed' => 0,
    'Needs Revision' => 0
];

foreach ($rows as $row) {
    $counts[$row['status']]++;
}

$labels = [
    'attendance_rating' => 'Attendance',
    'punctuality_rating' => 'Punctuality',
    'teamwork_rating' => 'Teamwork',
    'productivity_rating' => 'Productivity',
    'customer_service_rating' => 'Customer Service'
];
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
    Performance Evaluation | HR &amp; Payroll
</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.pf {
    color: #252525;
}

.pf * {
    box-sizing: border-box;
}

.pf-head,
.pf-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}

.pf-head {
    margin: 25px 0 18px;
}

.pf h1 {
    font-size: 27px;
    margin: 0 0 6px;
    color: #252525;
}

.pf h2 {
    font-size: 17px;
    margin: 0 0 13px;
    color: #252525;
}

.pf-muted {
    color: #777777;
    font-size: 13px;
    line-height: 1.55;
}

.pf-card {
    background: #FFFFFF;
    border: 1px solid #E2E2E2;
    border-radius: 13px;
    padding: 19px;
    margin-bottom: 15px;
}

.pf-stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 12px;
}

.pf-stats strong {
    display: block;
    font-size: 23px;
    color: #DA291C;
    margin-top: 6px;
}

.pf-btn {
    display: inline-block;
    border: 1px solid #DA291C;
    border-radius: 8px;
    padding: 11px 14px;
    background: #DA291C;
    color: #FFFFFF;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
    transition: background .2s ease, border-color .2s ease;
}

.pf-btn:hover {
    background: #B51F16;
    border-color: #B51F16;
    color: #FFFFFF;
}

.pf-btn.save-draft {
    background: #64748B;
    border-color: #64748B;
    color: #FFFFFF;
}

.pf-btn.save-draft:hover {
    background: #475569;
    border-color: #475569;
    color: #FFFFFF;
}

.pf-btn.clear-btn {
    background: #94A3B8;
    border-color: #94A3B8;
    color: #FFFFFF;
}

.pf-btn.clear-btn:hover {
    background: #64748B;
    border-color: #64748B;
    color: #FFFFFF;
}

.pf-btn.alt {
    background: #FFC72C;
    border-color: #FFC72C;
    color: #252525;
}

.pf-btn.alt:hover {
    background: #E5AD16;
    border-color: #E5AD16;
    color: #252525;
}

.pf-btn.warn {
    background: #252525;
    border-color: #252525;
    color: #FFFFFF;
}

.pf-btn.warn:hover {
    background: #444444;
    border-color: #444444;
    color: #FFFFFF;
}

.pf-alert {
    border: 1px solid #F0D98D;
    border-radius: 9px;
    background: #FFF8E5;
    color: #70520A;
    padding: 12px 14px;
    margin-bottom: 15px;
    font-size: 13px;
}

.pf-alert.error {
    border-color: #E9B5B0;
    background: #FCEAE8;
    color: #9B2118;
}

.pf-alert.success {
    border-color: #E9B5B0;
    background: #FCEAE8;
    color: #9B2118;
}

.pf-form {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}

.pf-field label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    color: #252525;
    margin-bottom: 5px;
}

.pf-field input,
.pf-field select,
.pf-field textarea {
    width: 100%;
    padding: 10px;
    border: 1px solid #D5D5D5;
    border-radius: 8px;
    background: #FFFFFF;
    color: #252525;
    font: inherit;
    font-size: 13px;
}

.pf-field input:focus,
.pf-field select:focus,
.pf-field textarea:focus,
.pf-filter input:focus,
.pf-filter select:focus,
.pf-dialog textarea:focus {
    outline: none;
    border-color: #DA291C;
    box-shadow: 0 0 0 3px rgba(218, 41, 28, .12);
}

.pf-span {
    grid-column: 1 / -1;
}

.pf-actions {
    display: flex;
    gap: 9px;
    flex-wrap: wrap;
}

.pf-scroll {
    overflow-x: auto;
}

.pf-table {
    width: 100%;
    min-width: 780px;
    border-collapse: collapse;
}

.pf-table th,
.pf-table td {
    font-size: 12px;
    text-align: left;
    padding: 12px 10px;
    border-bottom: 1px solid #EAEAEA;
    vertical-align: top;
}

.pf-table th {
    background: #252525;
    color: #FFFFFF;
    font-weight: 700;
}

.pf-table tbody tr:hover {
    background: #FFF9EA;
}

.pf-pill {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 20px;
    background: #FCEAE8;
    color: #B51F16;
    font-size: 11px;
    font-weight: 700;
}

.pf-pill.Draft {
    background: #FFF3CF;
    color: #765400;
}

.pf-pill.Submitted {
    background: #EEEEEE;
    color: #252525;
}

.pf-pill.Reviewed {
    background: #FCEAE8;
    color: #B51F16;
}

.pf-pill.NeedsRevision {
    background: #FFF3CF;
    color: #765400;
}

.pf-filter {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 13px;
}

.pf-filter input,
.pf-filter select {
    padding: 10px;
    border: 1px solid #D5D5D5;
    border-radius: 8px;
    background: #FFFFFF;
    color: #252525;
    font: inherit;
    font-size: 13px;
}

.pf-details {
    margin-top: 8px;
    max-width: 410px;
    line-height: 1.6;
}

.pf-details summary {
    cursor: pointer;
    color: #DA291C;
    font-weight: 700;
}

.pf-details summary:hover {
    color: #B51F16;
}

.pf-dialog {
    border: 1px solid #D5D5D5;
    border-radius: 14px;
    padding: 22px;
    width: min(490px, 94vw);
    background: #FFFFFF;
    color: #252525;
}

.pf-dialog::backdrop {
    background: rgba(20, 20, 20, .6);
}

.pf-dialog textarea {
    width: 100%;
    min-height: 100px;
    padding: 10px;
    border: 1px solid #D5D5D5;
    border-radius: 8px;
    background: #FFFFFF;
    color: #252525;
    font: inherit;
}

.pf-dialog footer {
    display: flex;
    justify-content: flex-end;
    gap: 9px;
    margin-top: 14px;
    flex-wrap: wrap;
}

.pf-dialog form {
    margin: 0;
}

.pf-dialog footer form {
    display: inline-flex;
    align-items: center;
}

@media (max-width: 750px) {
    .pf-form,
    .pf-stats {
        grid-template-columns: 1fr;
    }

    .pf-span {
        grid-column: auto;
    }

    .pf-card {
        padding: 15px;
    }

    .pf h1 {
        font-size: 23px;
    }

    .pf-filter input,
    .pf-filter select {
        width: 100%;
    }
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <?php
    require __DIR__ . '/../includes/sidebar.php';
    ?>

    <main class="dashboard-main pf">

        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="pf-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape(
                    ucwords(
                        str_replace('_', ' ', $role)
                    )
                ) ?>
            </span>

        </header>

        <!-- HEADER -->
        <div class="pf-head">

            <div>
                <h1>
                    <?= $role === 'employee'
                        ? 'My Performance Results'
                        : 'Performance Evaluation' ?>
                </h1>

                <p class="pf-muted">
                    Employee ratings, manager assessments,
                    and HR review.
                </p>
            </div>

            <?php if ($canEvaluate): ?>

                <a
                    class="pf-btn"
                    href="performance.php#evaluationForm"
                >
                    + New Evaluation
                </a>

            <?php endif; ?>

        </div>

        <?php if ($flash): ?>

            <div class="pf-alert <?= escape(
                $flash['type']
            ) ?>">
                <?= escape($flash['message']) ?>
            </div>

        <?php endif; ?>

        <?php if ($error): ?>

            <div class="pf-alert error">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <?php if (
            $role === 'department_manager' &&
            !$managerDept
        ): ?>

            <div class="pf-alert">
                Your account must be linked to an
                employee with a department before
                you can evaluate staff.
            </div>

        <?php endif; ?>

        <!-- SUMMARY -->
        <div class="pf-stats">

            <div class="pf-card">
                <span class="pf-muted">
                    Visible Evaluations
                </span>

                <strong>
                    <?= count($rows) ?>
                </strong>
            </div>

            <div class="pf-card">
                <span class="pf-muted">
                    Reviewed
                </span>

                <strong>
                    <?= $counts['Reviewed'] ?>
                </strong>
            </div>

            <div class="pf-card">
                <span class="pf-muted">
                    Pending HR Review
                </span>

                <strong>
                    <?= $counts['Submitted'] ?>
                </strong>
            </div>

        </div>

        <!-- NEW / EDIT EVALUATION -->
        <?php if ($canEvaluate): ?>

        <section
            class="pf-card"
            id="evaluationForm"
        >

            <div class="pf-toolbar">

                <h2>
                    <?= $editing
                        ? 'Edit Evaluation #' .
                          (int)$editing['id']
                        : 'New Employee Evaluation' ?>
                </h2>

                <?php if ($editing): ?>

                    <a
                        class="pf-btn alt"
                        href="performance.php#evaluationForm"
                    >
                        Cancel Edit
                    </a>

                <?php endif; ?>

            </div>

            <p class="pf-muted">
                Rate each criterion from
                1 (Needs Improvement) to
                5 (Excellent). Remarks are optional.
            </p>

            <form
                method="POST"
                class="pf-form"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= escape(csrf_token()) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="save"
                >

                <input
                    type="hidden"
                    name="evaluation_id"
                    value="<?= (int)(
                        $editing['id'] ?? 0
                    ) ?>"
                >

                <!-- EMPLOYEE -->
                <div class="pf-field">

                    <label>Employee</label>

                    <select
                        name="employee_id"
                        required
                        <?= $editing ? 'disabled' : '' ?>
                    >

                        <option value="">
                            Select employee
                        </option>

                        <?php foreach (
                            $employees as $e
                        ): ?>

                            <option
                                value="<?= (int)$e['id'] ?>"
                                <?= (int)(
                                    $editing['employee_id'] ?? 0
                                ) === (int)$e['id']
                                    ? 'selected'
                                    : '' ?>
                            >
                                <?= escape(
                                    $e['employee_code'] .
                                    ' — ' .
                                    $e['full_name']
                                ) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                    <?php if ($editing): ?>

                        <input
                            type="hidden"
                            name="employee_id"
                            value="<?= (int)(
                                $editing['employee_id']
                            ) ?>"
                        >

                    <?php endif; ?>

                </div>

                <!-- DATE -->
                <div class="pf-field">

                    <label>Evaluation Date</label>

                    <input
                        name="evaluation_date"
                        type="date"
                        max="<?= date('Y-m-d') ?>"
                        value="<?= escape(
                            $editing['evaluation_date']
                                ?? date('Y-m-d')
                        ) ?>"
                        required
                    >

                </div>

                <!-- RATINGS -->
                <?php foreach (
                    $labels as $key => $label
                ): ?>

                    <div class="pf-field">

                        <label>
                            <?= escape($label) ?>
                        </label>

                        <select
                            name="<?= escape($key) ?>"
                            required
                        >

                            <option value="">
                                Choose rating
                            </option>

                            <?php for (
                                $i = 1;
                                $i <= 5;
                                $i++
                            ): ?>

                                <option
                                    value="<?= $i ?>"
                                    <?= (int)(
                                        $editing[$key] ?? 0
                                    ) === $i
                                        ? 'selected'
                                        : '' ?>
                                >

                                    <?= $i ?> —

                                    <?= [
                                        '',
                                        'Needs Improvement',
                                        'Fair',
                                        'Satisfactory',
                                        'Very Good',
                                        'Excellent'
                                    ][$i] ?>

                                </option>

                            <?php endfor; ?>

                        </select>

                    </div>

                <?php endforeach; ?>

                <!-- OPTIONAL NOTES -->
                <div class="pf-field pf-span">

                    <label>
                        Strengths (Optional)
                    </label>

                    <textarea
                        name="strengths"
                        rows="3"
                        maxlength="2000"
                        placeholder="Employee strengths"
                    ><?= escape(
                        $editing['strengths'] ?? ''
                    ) ?></textarea>

                </div>

                <div class="pf-field pf-span">

                    <label>
                        Areas for Improvement (Optional)
                    </label>

                    <textarea
                        name="areas_for_improvement"
                        rows="3"
                        maxlength="2000"
                        placeholder="Suggestions for improvement"
                    ><?= escape(
                        $editing['areas_for_improvement']
                            ?? ''
                    ) ?></textarea>

                </div>

                <?php if (
                    $editing &&
                    $editing['status'] === 'Needs Revision'
                ): ?>

                    <div class="pf-alert pf-span">

                        <strong>HR Feedback:</strong>

                        <?= escape(
                            $editing['review_notes'] ?? ''
                        ) ?>

                    </div>

                <?php endif; ?>

                <div class="pf-actions pf-span">

                    <button
                        class="pf-btn save-draft"
                        type="submit"
                        name="submit_mode"
                        value="draft"
                    >
                        Save Draft
                    </button>

                    <button
                        class="pf-btn"
                        type="submit"
                        name="submit_mode"
                        value="submit"
                    >
                        Submit to HR
                    </button>

                </div>

            </form>

        </section>

        <?php endif; ?>

        <!-- HISTORY -->
        <section class="pf-card">

            <div class="pf-toolbar">

                <div>
                    <h2>
                        <?= $role === 'employee'
                            ? 'My Reviewed Evaluations'
                            : 'Evaluation History' ?>
                    </h2>

                    <p class="pf-muted">
                        Latest 200 matching records.
                        Employees see reviewed results only.
                    </p>
                </div>

            </div>

            <!-- FILTERS -->
            <form
                method="GET"
                class="pf-filter"
            >

                <input
                    name="search"
                    placeholder="Search employee"
                    maxlength="100"
                    value="<?= escape($search) ?>"
                >

                <?php if ($role !== 'employee'): ?>

                    <select name="status">

                        <?php foreach ([
                            'All',
                            'Draft',
                            'Submitted',
                            'Reviewed',
                            'Needs Revision'
                        ] as $s): ?>

                            <option
                                value="<?= escape($s) ?>"
                                <?= $status === $s
                                    ? 'selected'
                                    : '' ?>
                            >
                                <?= escape($s) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                <?php endif; ?>

                <button
                    class="pf-btn"
                    type="submit"
                >
                    Filter
                </button>

                <a
                    class="pf-btn clear-btn"
                    href="performance.php"
                >
                    Clear
                </a>

            </form>

            <!-- TABLE -->
            <div class="pf-scroll">

                <table class="pf-table">

                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Date</th>
                            <th>Evaluator</th>
                            <th>Average</th>
                            <th>Status</th>
                            <th>Evaluation Details</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php foreach ($rows as $r): ?>

                        <tr>

                            <td>
                                <strong>
                                    <?= escape(
                                        $r['employee_name']
                                    ) ?>
                                </strong>

                                <div class="pf-muted">
                                    <?= escape(
                                        $r['employee_code']
                                    ) ?>
                                </div>
                            </td>

                            <td>
                                <?= escape(
                                    $r['evaluation_date']
                                ) ?>
                            </td>

                            <td>
                                <?= escape(
                                    $r['evaluator_name']
                                ) ?>
                            </td>

                            <td>
                                <strong>
                                    <?= number_format(
                                        (float)$r['average_rating'],
                                        2
                                    ) ?>/5
                                </strong>
                            </td>

                            <td>
                                <span class="pf-pill <?= escape(
                                    str_replace(
                                        ' ',
                                        '',
                                        $r['status']
                                    )
                                ) ?>">
                                    <?= escape(
                                        $r['status']
                                    ) ?>
                                </span>
                            </td>

                            <td>

                                <details class="pf-details">

                                    <summary>
                                        View breakdown
                                    </summary>

                                    <?php foreach (
                                        $labels as $key => $label
                                    ): ?>

                                        <div>
                                            <?= escape($label) ?>:

                                            <strong>
                                                <?= (int)$r[$key] ?>/5
                                            </strong>
                                        </div>

                                    <?php endforeach; ?>

                                    <?php if ($r['strengths']): ?>

                                        <p>
                                            <strong>
                                                Strengths:
                                            </strong>

                                            <?= nl2br(
                                                escape($r['strengths'])
                                            ) ?>
                                        </p>

                                    <?php endif; ?>

                                    <?php if (
                                        $r['areas_for_improvement']
                                    ): ?>

                                        <p>
                                            <strong>
                                                Improvement:
                                            </strong>

                                            <?= nl2br(
                                                escape(
                                                    $r['areas_for_improvement']
                                                )
                                            ) ?>
                                        </p>

                                    <?php endif; ?>

                                    <?php if ($r['review_notes']): ?>

                                        <p>
                                            <strong>
                                                HR Notes:
                                            </strong>

                                            <?= nl2br(
                                                escape($r['review_notes'])
                                            ) ?>
                                        </p>

                                    <?php endif; ?>

                                </details>

                            </td>

                            <td>

                                <div class="pf-actions">

                                    <?php if (
                                        $canEvaluate &&
                                        (int)$r['evaluator_user_id']
                                            === $actor &&
                                        in_array(
                                            $r['status'],
                                            ['Draft', 'Needs Revision'],
                                            true
                                        )
                                    ): ?>

                                        <a
                                            class="pf-btn alt"
                                            href="performance.php?edit=<?= (int)$r['id'] ?>#evaluationForm"
                                        >
                                            Edit
                                        </a>

                                    <?php endif; ?>

                                    <?php if (
                                        $canReview &&
                                        $r['status'] === 'Submitted' &&
                                        (int)$r['evaluator_user_id']
                                            !== $actor
                                    ): ?>

                                        <button
                                            type="button"
                                            class="pf-btn"
                                            data-review="<?= (int)$r['id'] ?>"
                                            data-name="<?= escape(
                                                $r['employee_name']
                                            ) ?>"
                                        >
                                            HR Review
                                        </button>

                                    <?php endif; ?>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    <?php if (!$rows): ?>

                        <tr>
                            <td colspan="7" class="pf-muted">
                                No evaluations found.
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

    </main>

</div>

<!-- HR REVIEW DIALOG -->
<?php if ($canReview): ?>

<dialog
    class="pf-dialog"
    id="reviewDialog"
>

    <h2>HR Performance Review</h2>

    <p
        class="pf-muted"
        id="reviewPerson"
    ></p>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrf_token()) ?>"
        >

        <input
            type="hidden"
            name="action"
            value="review"
        >

        <input
            type="hidden"
            name="evaluation_id"
            id="reviewId"
        >

        <label for="reviewNotes">
            Review Notes
            (required for revision)
        </label>

        <textarea
            id="reviewNotes"
            name="review_notes"
            maxlength="2000"
            placeholder="Optional when approving"
        ></textarea>

        <footer>

            <button
                type="button"
                class="pf-btn alt"
                data-close="reviewDialog"
            >
                Cancel
            </button>

            <button
                class="pf-btn warn"
                type="submit"
                name="decision"
                value="Needs Revision"
            >
                Request Revision
            </button>

            <button
                class="pf-btn"
                type="submit"
                name="decision"
                value="Reviewed"
            >
                Mark Reviewed
            </button>

        </footer>

    </form>

</dialog>

<?php endif; ?>

<!-- LOGOUT DIALOG -->
<dialog
    class="pf-dialog"
    id="logoutDialog"
>

    <h2>Confirm Logout</h2>

    <p class="pf-muted">
        Are you sure you want to log out?
    </p>

    <footer>

        <button
            type="button"
            class="pf-btn alt"
            data-close="logoutDialog"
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
                class="pf-btn"
                type="submit"
            >
                Log Out
            </button>

        </form>

    </footer>

</dialog>

<script>
document.getElementById(
    'sidebarToggle'
)?.addEventListener('click', () => {
    document.body.classList.toggle('collapsed');
});

document.getElementById(
    'openLogout'
)?.addEventListener('click', () => {
    document.getElementById(
        'logoutDialog'
    ).showModal();
});

document.querySelectorAll(
    '[data-close]'
).forEach(button => {
    button.addEventListener('click', () => {
        document.getElementById(
            button.dataset.close
        ).close();
    });
});

document.querySelectorAll(
    '[data-review]'
).forEach(button => {

    button.addEventListener('click', () => {

        document.getElementById(
            'reviewId'
        ).value = button.dataset.review;

        document.getElementById(
            'reviewPerson'
        ).textContent =
            'Evaluation of ' +
            button.dataset.name;

        document.getElementById(
            'reviewNotes'
        ).value = '';

        document.getElementById(
            'reviewDialog'
        ).showModal();

    });

});
</script>

<?php
$widget = __DIR__ .
    '/../includes/account_widget.php';

if (is_file($widget)) {
    require $widget;
}
?>

</body>
</html>