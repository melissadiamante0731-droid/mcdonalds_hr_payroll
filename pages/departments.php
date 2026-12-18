<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

global $pdo;

date_default_timezone_set('Asia/Manila');
header('Cache-Control: private, no-store, max-age=0');

$user = require_login();
$role = (string)($user['role_name'] ?? '');
$userId = (int)($user['id'] ?? 0);
$name = (string)($user['full_name'] ?? 'User');

if (!in_array($role, ['administrator', 'hr_officer'], true)) {
    header('Location: ../dashboard.php');
    exit;
}

$message = '';
$messageType = 'success';

function departmentRedirect(): void
{
    header('Location: departments.php');
    exit;
}

function departmentMessage(string $message, string $type = 'success'): void
{
    $_SESSION['department_message'] = $message;
    $_SESSION['department_message_type'] = $type;
}

if (!empty($_SESSION['department_message'])) {
    $message = (string)$_SESSION['department_message'];
    $messageType = (string)($_SESSION['department_message_type'] ?? 'success');

    unset(
        $_SESSION['department_message'],
        $_SESSION['department_message_type']
    );
}

/*
|--------------------------------------------------------------------------
| FORM ACTIONS
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!valid_csrf()) {
        departmentMessage(
            'Your session token is invalid. Please try again.',
            'error'
        );
        departmentRedirect();
    }

    $action = (string)($_POST['action'] ?? '');

    try {

        /*
        |--------------------------------------------------------------------------
        | ADD DEPARTMENT
        |--------------------------------------------------------------------------
        */

        if ($action === 'add_department') {

            $departmentName = trim(
                (string)($_POST['department_name'] ?? '')
            );

            if ($departmentName === '') {
                throw new RuntimeException(
                    'Department name is required.'
                );
            }

            if (strlen($departmentName) > 100) {
                throw new RuntimeException(
                    'Department name must not exceed 100 characters.'
                );
            }

            $check = $pdo->prepare(
                'SELECT id
                 FROM departments
                 WHERE LOWER(department_name) = LOWER(?)
                 LIMIT 1'
            );

            $check->execute([$departmentName]);

            if ($check->fetch()) {
                throw new RuntimeException(
                    'That department already exists.'
                );
            }

            $stmt = $pdo->prepare(
                'INSERT INTO departments
                    (department_name, is_active)
                 VALUES (?, 1)'
            );

            $stmt->execute([$departmentName]);

            departmentMessage(
                'Department added successfully.'
            );

            departmentRedirect();
        }

        /*
        |--------------------------------------------------------------------------
        | EDIT DEPARTMENT
        |--------------------------------------------------------------------------
        */

        if ($action === 'edit_department') {

            $departmentId = (int)(
                $_POST['department_id'] ?? 0
            );

            $departmentName = trim(
                (string)($_POST['department_name'] ?? '')
            );

            if ($departmentId <= 0 || $departmentName === '') {
                throw new RuntimeException(
                    'Please provide a valid department name.'
                );
            }

            if (strlen($departmentName) > 100) {
                throw new RuntimeException(
                    'Department name must not exceed 100 characters.'
                );
            }

            $check = $pdo->prepare(
                'SELECT id
                 FROM departments
                 WHERE LOWER(department_name) = LOWER(?)
                   AND id <> ?
                 LIMIT 1'
            );

            $check->execute([
                $departmentName,
                $departmentId
            ]);

            if ($check->fetch()) {
                throw new RuntimeException(
                    'Another department already uses that name.'
                );
            }

            $stmt = $pdo->prepare(
                'UPDATE departments
                 SET department_name = ?
                 WHERE id = ?'
            );

            $stmt->execute([
                $departmentName,
                $departmentId
            ]);

            departmentMessage(
                'Department updated successfully.'
            );

            departmentRedirect();
        }

        /*
        |--------------------------------------------------------------------------
        | ACTIVATE / DEACTIVATE DEPARTMENT
        |--------------------------------------------------------------------------
        */

        if ($action === 'toggle_department') {

            $departmentId = (int)(
                $_POST['department_id'] ?? 0
            );

            $newStatus = (int)(
                $_POST['new_status'] ?? 0
            );

            if (
                $departmentId <= 0 ||
                !in_array($newStatus, [0, 1], true)
            ) {
                throw new RuntimeException(
                    'Invalid department status request.'
                );
            }

            $stmt = $pdo->prepare(
                'UPDATE departments
                 SET is_active = ?
                 WHERE id = ?'
            );

            $stmt->execute([
                $newStatus,
                $departmentId
            ]);

            departmentMessage(
                $newStatus === 1
                    ? 'Department activated successfully.'
                    : 'Department deactivated successfully.'
            );

            departmentRedirect();
        }

        /*
        |--------------------------------------------------------------------------
        | ADD POSITION
        |--------------------------------------------------------------------------
        */

        if ($action === 'add_position') {

            $departmentId = (int)(
                $_POST['department_id'] ?? 0
            );

            $positionName = trim(
                (string)($_POST['position_name'] ?? '')
            );

            if (
                $departmentId <= 0 ||
                $positionName === ''
            ) {
                throw new RuntimeException(
                    'Please select a department and enter a position name.'
                );
            }

            if (strlen($positionName) > 100) {
                throw new RuntimeException(
                    'Position name must not exceed 100 characters.'
                );
            }

            $departmentCheck = $pdo->prepare(
                'SELECT id
                 FROM departments
                 WHERE id = ?
                   AND is_active = 1
                 LIMIT 1'
            );

            $departmentCheck->execute([
                $departmentId
            ]);

            if (!$departmentCheck->fetch()) {
                throw new RuntimeException(
                    'The selected department is unavailable or inactive.'
                );
            }

            $positionCheck = $pdo->prepare(
                'SELECT id
                 FROM positions
                 WHERE department_id = ?
                   AND LOWER(position_name) = LOWER(?)
                 LIMIT 1'
            );

            $positionCheck->execute([
                $departmentId,
                $positionName
            ]);

            if ($positionCheck->fetch()) {
                throw new RuntimeException(
                    'That position already exists in the selected department.'
                );
            }

            $stmt = $pdo->prepare(
                'INSERT INTO positions
                    (department_id, position_name)
                 VALUES (?, ?)'
            );

            $stmt->execute([
                $departmentId,
                $positionName
            ]);

            departmentMessage(
                'Position added successfully.'
            );

            departmentRedirect();
        }

    } catch (RuntimeException $e) {

        departmentMessage(
            $e->getMessage(),
            'error'
        );

        departmentRedirect();

    } catch (PDOException $e) {

        error_log(
            'Department Management Database Error: ' .
            $e->getMessage()
        );

        departmentMessage(
            'Unable to complete the request. Please check the information and try again.',
            'error'
        );

        departmentRedirect();
    }
}

/*
|--------------------------------------------------------------------------
| SEARCH AND DEPARTMENT DATA
|--------------------------------------------------------------------------
*/

$search = trim(
    (string)($_GET['search'] ?? '')
);

$sql = "
    SELECT
        d.id,
        d.department_name,
        d.is_active,

        COUNT(
            DISTINCT CASE
                WHEN LOWER(e.employment_status) = 'active'
                THEN e.id
            END
        ) AS active_staff,

        COUNT(DISTINCT p.id) AS position_count

    FROM departments d

    LEFT JOIN employees e
        ON e.department_id = d.id

    LEFT JOIN positions p
        ON p.department_id = d.id

    WHERE (
        :search = ''
        OR d.department_name LIKE :search_like

        OR EXISTS (
            SELECT 1
            FROM positions ps
            WHERE ps.department_id = d.id
              AND ps.position_name LIKE :position_search
        )
    )

    GROUP BY
        d.id,
        d.department_name,
        d.is_active

    ORDER BY
        d.department_name ASC
";

$stmt = $pdo->prepare($sql);

$stmt->execute([
    ':search' => $search,
    ':search_like' => '%' . $search . '%',
    ':position_search' => '%' . $search . '%'
]);

$departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| GET ALL POSITIONS
|--------------------------------------------------------------------------
*/

$positionStmt = $pdo->query("
    SELECT
        p.id,
        p.department_id,
        p.position_name
    FROM positions p
    ORDER BY p.position_name ASC
");

$allPositions = $positionStmt->fetchAll(
    PDO::FETCH_ASSOC
);

$positionsByDepartment = [];

foreach ($allPositions as $position) {

    $departmentId = (int)$position['department_id'];

    $positionsByDepartment[$departmentId][] = $position;
}

/*
|--------------------------------------------------------------------------
| DASHBOARD COUNTS
|--------------------------------------------------------------------------
*/

$activeDepartments = 0;
$totalStaff = 0;
$totalPositions = 0;

foreach ($departments as $department) {

    if ((int)$department['is_active'] === 1) {
        $activeDepartments++;
    }

    $totalStaff += (int)$department['active_staff'];

    $totalPositions += (int)$department['position_count'];
}

/*
|--------------------------------------------------------------------------
| ACTIVE DEPARTMENTS FOR POSITION DROPDOWN
|--------------------------------------------------------------------------
*/

$activeDepartmentOptions = $pdo->query("
    SELECT
        id,
        department_name
    FROM departments
    WHERE is_active = 1
    ORDER BY department_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$roleLabel = ucwords(
    str_replace('_', ' ', $role)
);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>
        Departments | McDonald's HR &amp; Payroll
    </title>

    <link rel="stylesheet" href="../css/style.css">

    <link rel="stylesheet" href="../css/departments.css">

    <style>
        /* Match the Edit button used in Employees and Benefits. */
        .department-edit-btn {
            background: #2563EB !important;
            color: #FFFFFF !important;
            border-color: #2563EB !important;
        }

        .department-edit-btn:hover {
            background: #1D4ED8 !important;
            border-color: #1D4ED8 !important;
        }

        /* Match the brown Deactivate button used elsewhere. */
        .department-deactivate-btn {
            background: #92400E !important;
            color: #FFFFFF !important;
            border-color: #92400E !important;
        }

        .department-deactivate-btn:hover {
            background: #78350F !important;
            border-color: #78350F !important;
        }
    </style>

</head>

<body class="theme-management">

<div class="dashboard-layout">

    <?php require __DIR__ . '/../includes/sidebar.php'; ?>

    <main class="dashboard-main">

        <!-- TOPBAR -->

        <header class="topbar">

            <div class="department-topbar-left">

                <button
                    type="button"
                    class="department-menu-toggle"
                    id="sidebarToggle"
                    aria-label="Toggle sidebar"
                >
                    ☰
                </button>

                <div>

                    <span class="department-topbar-label">
                        HUMAN RESOURCES
                    </span>

                    <strong>
                        Department Management
                    </strong>

                </div>

            </div>

            <div class="department-user">

                <div class="department-user-avatar">

                    <?= escape(
                        strtoupper(substr($name, 0, 1))
                    ) ?>

                </div>

                <div class="department-user-info">

                    <strong>
                        <?= escape($name) ?>
                    </strong>

                    <span>
                        <?= escape($roleLabel) ?>
                    </span>

                </div>

            </div>

        </header>

        <section class="department-content">

            <!-- PAGE HEADING -->

            <div class="department-heading">

                <div>

                    <span class="department-eyebrow">
                        ORGANIZATION STRUCTURE
                    </span>

                    <h1>
                        Departments
                    </h1>

                    <p>
                        Manage departments, positions, and assigned staff.
                    </p>

                </div>

                <button
                    type="button"
                    class="department-primary-btn"
                    onclick="openDepartmentModal()"
                >
                    <span>＋</span>
                    Add Department
                </button>

            </div>

            <!-- NOTIFICATION -->

            <?php if ($message !== ''): ?>

                <div class="department-alert <?= $messageType === 'error' ? 'alert-error' : 'alert-success' ?>">

                    <span>
                        <?= $messageType === 'error' ? '!' : '✓' ?>
                    </span>

                    <?= escape($message) ?>

                </div>

            <?php endif; ?>

            <!-- STATISTICS -->

            <div class="department-stats">

                <article class="department-stat-card">

                    <div class="department-stat-icon red-icon">
                        ▦
                    </div>

                    <div>

                        <span>
                            Total Departments
                        </span>

                        <strong>
                            <?= count($departments) ?>
                        </strong>

                        <small>
                            Departments shown
                        </small>

                    </div>

                </article>

                <article class="department-stat-card">

                    <div class="department-stat-icon green-icon">
                        ✓
                    </div>

                    <div>

                        <span>
                            Active Departments
                        </span>

                        <strong>
                            <?= $activeDepartments ?>
                        </strong>

                        <small>
                            Currently active
                        </small>

                    </div>

                </article>

                <article class="department-stat-card">

                    <div class="department-stat-icon yellow-icon">
                        ♟
                    </div>

                    <div>

                        <span>
                            Active Staff
                        </span>

                        <strong>
                            <?= $totalStaff ?>
                        </strong>

                        <small>
                            Across departments shown
                        </small>

                    </div>

                </article>

                <article class="department-stat-card">

                    <div class="department-stat-icon dark-icon">
                        ▤
                    </div>

                    <div>

                        <span>
                            Total Positions
                        </span>

                        <strong>
                            <?= $totalPositions ?>
                        </strong>

                        <small>
                            Defined positions
                        </small>

                    </div>

                </article>

            </div>

            <!-- DEPARTMENT TOOLBAR -->

            <div class="department-toolbar">

                <div>

                    <h2>
                        All Departments
                    </h2>

                    <p>
                        View and maintain your organization's departments.
                    </p>

                </div>

                <form method="GET" class="department-search">

                    <span>⌕</span>

                    <input
                        type="search"
                        name="search"
                        placeholder="Search departments or positions..."
                        value="<?= escape($search) ?>"
                    >

                    <?php if ($search !== ''): ?>

                        <a
                            href="departments.php"
                            class="clear-search"
                        >
                            Clear
                        </a>

                    <?php endif; ?>

                </form>

            </div>

            <!-- DEPARTMENT LIST -->

            <?php if (!$departments): ?>

                <div class="department-empty">

                    <div class="department-empty-icon">
                        ▦
                    </div>

                    <h3>
                        No departments found
                    </h3>

                    <p>

                        <?= $search !== ''
                            ? 'Try another search term.'
                            : 'Add your first department to get started.' ?>

                    </p>

                    <?php if ($search === ''): ?>

                        <button
                            type="button"
                            class="department-primary-btn"
                            onclick="openDepartmentModal()"
                        >
                            ＋ Add Department
                        </button>

                    <?php endif; ?>

                </div>

            <?php else: ?>

                <div class="department-grid">

                    <?php foreach ($departments as $department): ?>

                        <?php

                        $departmentId = (int)$department['id'];

                        $isActive = (int)$department['is_active'] === 1;

                        $departmentPositions =
                            $positionsByDepartment[$departmentId] ?? [];

                        ?>

                        <article class="department-card">

                            <!-- CARD HEADER -->

                            <div class="department-card-top">

                                <div class="department-card-symbol">
                                    ▦
                                </div>

                                <span class="department-status <?= $isActive ? 'status-active' : 'status-inactive' ?>">

                                    <?= $isActive ? 'Active' : 'Inactive' ?>

                                </span>

                            </div>

                            <!-- DEPARTMENT NAME -->

                            <div class="department-card-title">

                                <h3>
                                    <?= escape($department['department_name']) ?>
                                </h3>

                                <span>
                                    Department ID: <?= $departmentId ?>
                                </span>

                            </div>

                            <!-- DEPARTMENT COUNTS -->

                            <div class="department-card-metrics">

                                <div>

                                    <strong>
                                        <?= (int)$department['active_staff'] ?>
                                    </strong>

                                    <span>
                                        Active Staff
                                    </span>

                                </div>

                                <div>

                                    <strong>
                                        <?= count($departmentPositions) ?>
                                    </strong>

                                    <span>
                                        Positions
                                    </span>

                                </div>

                            </div>

                            <!-- POSITIONS -->

                            <div class="department-position-section">

                                <div class="department-position-heading">

                                    <strong>
                                        Positions
                                    </strong>

                                    <span>
                                        <?= count($departmentPositions) ?> total
                                    </span>

                                </div>

                                <?php if ($departmentPositions): ?>

                                    <div class="department-position-list">

                                        <?php foreach ($departmentPositions as $position): ?>

                                            <span class="department-position-chip">

                                                <?= escape($position['position_name']) ?>

                                            </span>

                                        <?php endforeach; ?>

                                    </div>

                                <?php else: ?>

                                    <p class="department-no-positions">
                                        No positions added yet.
                                    </p>

                                <?php endif; ?>

                            </div>

                            <!-- CARD ACTIONS -->

                            <div class="department-card-actions">

                                <?php if ($isActive): ?>

                                    <button
                                        type="button"
                                        class="department-add-position-btn"
                                        onclick="openPositionModal(<?= $departmentId ?>)"
                                    >
                                        ＋ Add Position
                                    </button>

                                <?php else: ?>

                                    <span class="department-disabled-note">
                                        Activate to add positions
                                    </span>

                                <?php endif; ?>

                                <div class="department-action-row">

                                    <button
                                        type="button"
                                        class="department-edit-btn"
                                        onclick="openEditDepartmentModal(
                                            <?= $departmentId ?>,
                                            <?= htmlspecialchars(
                                                json_encode($department['department_name']),
                                                ENT_QUOTES,
                                                'UTF-8'
                                            ) ?>
                                        )"
                                    >
                                        Edit
                                    </button>

                                    <form
                                        method="POST"
                                        class="department-toggle-form"
                                        onsubmit="return confirm('<?= $isActive ? 'Deactivate' : 'Activate' ?> this department?')"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= escape(csrf_token()) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="toggle_department"
                                        >

                                        <input
                                            type="hidden"
                                            name="department_id"
                                            value="<?= $departmentId ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="new_status"
                                            value="<?= $isActive ? 0 : 1 ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="<?= $isActive ? 'department-deactivate-btn' : 'department-activate-btn' ?>"
                                        >

                                            <?= $isActive ? 'Deactivate' : 'Activate' ?>

                                        </button>

                                    </form>

                                </div>

                            </div>

                        </article>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

        </section>

    </main>

</div>

<!-- ADD / EDIT DEPARTMENT MODAL -->

<div
    class="department-modal-backdrop"
    id="departmentModal"
>

    <div class="department-modal">

        <div class="department-modal-header">

            <div>

                <span class="department-eyebrow">
                    ORGANIZATION STRUCTURE
                </span>

                <h2 id="departmentModalTitle">
                    Add Department
                </h2>

            </div>

            <button
                type="button"
                class="department-modal-close"
                onclick="closeDepartmentModal()"
            >
                ×
            </button>

        </div>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <input
                type="hidden"
                name="action"
                id="departmentAction"
                value="add_department"
            >

            <input
                type="hidden"
                name="department_id"
                id="editDepartmentId"
                value=""
            >

            <label for="departmentNameInput">
                Department Name
            </label>

            <input
                type="text"
                name="department_name"
                id="departmentNameInput"
                maxlength="100"
                placeholder="Enter department name"
                required
            >

            <div class="department-modal-actions">

                <button
                    type="button"
                    class="department-cancel-btn"
                    onclick="closeDepartmentModal()"
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="department-primary-btn"
                >
                    Save Department
                </button>

            </div>

        </form>

    </div>

</div>

<!-- ADD POSITION MODAL -->

<div
    class="department-modal-backdrop"
    id="positionModal"
>

    <div class="department-modal">

        <div class="department-modal-header">

            <div>

                <span class="department-eyebrow">
                    POSITION MANAGEMENT
                </span>

                <h2>
                    Add Position
                </h2>

            </div>

            <button
                type="button"
                class="department-modal-close"
                onclick="closePositionModal()"
            >
                ×
            </button>

        </div>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="add_position"
            >

            <label for="positionDepartment">
                Department
            </label>

            <select
                name="department_id"
                id="positionDepartment"
                required
            >

                <option value="">
                    Select department
                </option>

                <?php foreach ($activeDepartmentOptions as $option): ?>

                    <option value="<?= (int)$option['id'] ?>">

                        <?= escape($option['department_name']) ?>

                    </option>

                <?php endforeach; ?>

            </select>

            <label for="positionNameInput">
                Position Name
            </label>

            <input
                type="text"
                name="position_name"
                id="positionNameInput"
                maxlength="100"
                placeholder="e.g. Service Crew"
                required
            >

            <div class="department-modal-actions">

                <button
                    type="button"
                    class="department-cancel-btn"
                    onclick="closePositionModal()"
                >
                    Cancel
                </button>

                <button
                    type="submit"
                    class="department-primary-btn"
                >
                    Add Position
                </button>

            </div>

        </form>

    </div>

</div>

<script>

function openDepartmentModal() {

    document.getElementById('departmentModalTitle').textContent =
        'Add Department';

    document.getElementById('departmentAction').value =
        'add_department';

    document.getElementById('editDepartmentId').value = '';

    document.getElementById('departmentNameInput').value = '';

    document.getElementById('departmentModal').classList.add('show');

    document.getElementById('departmentNameInput').focus();

}

function openEditDepartmentModal(id, name) {

    document.getElementById('departmentModalTitle').textContent =
        'Edit Department';

    document.getElementById('departmentAction').value =
        'edit_department';

    document.getElementById('editDepartmentId').value = id;

    document.getElementById('departmentNameInput').value = name;

    document.getElementById('departmentModal').classList.add('show');

    document.getElementById('departmentNameInput').focus();

}

function closeDepartmentModal() {

    document.getElementById('departmentModal').classList.remove('show');

}

function openPositionModal(id) {

    const select = document.getElementById('positionDepartment');

    select.value = id;

    document.getElementById('positionNameInput').value = '';

    document.getElementById('positionModal').classList.add('show');

    document.getElementById('positionNameInput').focus();

}

function closePositionModal() {

    document.getElementById('positionModal').classList.remove('show');

}

document.querySelectorAll('.department-modal-backdrop').forEach(
    function (modal) {

        modal.addEventListener('click', function (event) {

            if (event.target === modal) {

                modal.classList.remove('show');

            }

        });

    }
);

document.addEventListener('keydown', function (event) {

    if (event.key === 'Escape') {

        closeDepartmentModal();

        closePositionModal();

    }

});

</script>

</body>
</html>