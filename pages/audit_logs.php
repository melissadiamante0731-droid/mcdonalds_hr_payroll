
<?php
require_once __DIR__ . '/../includes/auth.php';

$user = require_login();
$role = (string) ($user['role_name'] ?? '');

if ($role !== 'administrator') {
    http_response_code(403);
    exit('403 Forbidden: Administrator access only.');
}

// =====================================
// HELPERS
// =====================================

function logDate(string $s): bool
{
    $d = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $s
    );

    return $d !== false &&
        $d->format('Y-m-d') === $s;
}

function logCsvSafe($value): string
{
    $s = (string) ($value ?? '');

    return preg_match(
        '/^[\s\x00-\x1F]*[=+\-@]/u',
        $s
    ) ? "'" . $s : $s;
}

// =====================================
// FILTERS
// =====================================

$search = trim((string) ($_GET['search'] ?? ''));
$action = trim((string) ($_GET['action'] ?? ''));
$from = trim((string) ($_GET['from'] ?? ''));
$to = trim((string) ($_GET['to'] ?? ''));

$page = filter_var(
    $_GET['page'] ?? 1,
    FILTER_VALIDATE_INT
);

$page = ($page === false || $page < 1)
    ? 1
    : min($page, 100000);

$export = ($_GET['export'] ?? '') === 'csv';

$error = '';
$rows = [];
$actions = [];

$stats = [
    'total' => 0,
    'actors' => 0,
    'today_count' => 0
];

$perPage = 20;
$totalPages = 1;

// =====================================
// LOAD AUDIT LOGS
// =====================================

try {
    if (
        strlen($search) > 100 ||
        strlen($action) > 100
    ) {
        throw new RuntimeException(
            'Search and action filters are too long.'
        );
    }

    if (
        ($from !== '' && !logDate($from)) ||
        ($to !== '' && !logDate($to)) ||
        ($from !== '' && $to !== '' && $from > $to)
    ) {
        throw new RuntimeException(
            'Select a valid date range.'
        );
    }

    $actions = $pdo->query(
        'SELECT DISTINCT action
         FROM audit_logs
         ORDER BY action
         LIMIT 100'
    )->fetchAll(PDO::FETCH_COLUMN);

    $where = [];
    $params = [];

    if ($from !== '') {
        $where[] = 'al.created_at >= ?';
        $params[] = $from . ' 00:00:00';
    }

    if ($to !== '') {
        $where[] =
            'al.created_at < DATE_ADD(?, INTERVAL 1 DAY)';

        $params[] = $to;
    }

    if ($action !== '') {
        $where[] = 'al.action = ?';
        $params[] = $action;
    }

    if ($search !== '') {
        $where[] = '(
            al.action LIKE ?
            OR al.details LIKE ?
            OR u.full_name LIKE ?
            OR u.email LIKE ?
        )';

        for ($i = 0; $i < 4; $i++) {
            $params[] = '%' . $search . '%';
        }
    }

    $condition = $where
        ? ' WHERE ' . implode(' AND ', $where)
        : '';

    $joined = '
        FROM audit_logs al
        LEFT JOIN users u
            ON u.id = al.actor_user_id
    ';

    // Summary counts.

    $stmt = $pdo->prepare(
        'SELECT
            COUNT(*) AS total,

            COUNT(DISTINCT al.actor_user_id)
                AS actors,

            COALESCE(
                SUM(
                    CASE
                        WHEN DATE(al.created_at) = CURDATE()
                        THEN 1
                        ELSE 0
                    END
                ),
                0
            ) AS today_count

         ' . $joined . $condition
    );

    $stmt->execute($params);

    $stats = $stmt->fetch(PDO::FETCH_ASSOC);

    $totalPages = max(
        1,
        (int) ceil(
            (int) $stats['total'] / $perPage
        )
    );

    $page = min($page, $totalPages);

    // Activity history.

    $sql = '
        SELECT
            al.id,
            al.actor_user_id,
            al.action,
            al.details,
            al.created_at,
            u.full_name AS actor_name,
            u.email AS actor_email

        ' . $joined . $condition . '

        ORDER BY
            al.created_at DESC,
            al.id DESC

        LIMIT ? OFFSET ?
    ';

    $stmt = $pdo->prepare($sql);

    $i = 1;

    foreach ($params as $p) {
        $stmt->bindValue(
            $i++,
            $p,
            PDO::PARAM_STR
        );
    }

    $stmt->bindValue(
        $i++,
        $export ? 5000 : $perPage,
        PDO::PARAM_INT
    );

    $stmt->bindValue(
        $i,
        $export
            ? 0
            : ($page - 1) * $perPage,
        PDO::PARAM_INT
    );

    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // =================================
    // CSV EXPORT
    // =================================

    if ($export) {
        header(
            'Content-Type: text/csv; charset=UTF-8'
        );

        header(
            'Content-Disposition: attachment; filename="audit_logs_' .
            date('Ymd') .
            '.csv"'
        );

        header(
            'Cache-Control: private, no-store, max-age=0'
        );

        header('X-Content-Type-Options: nosniff');

        echo "\xEF\xBB\xBF";

        $out = fopen('php://output', 'w');

        fputcsv($out, [
            'Log ID',
            'Date and Time',
            'Actor',
            'Email',
            'Action',
            'Details'
        ]);

        foreach ($rows as $row) {
            fputcsv($out, [
                $row['id'],
                $row['created_at'],
                logCsvSafe(
                    $row['actor_name'] ??
                    'System / Unknown'
                ),
                logCsvSafe(
                    $row['actor_email'] ?? ''
                ),
                logCsvSafe($row['action']),
                logCsvSafe($row['details'])
            ]);
        }

        fclose($out);
        exit;
    }

} catch (Throwable $e) {
    error_log(
        'Audit Log page: ' . $e->getMessage()
    );

    $error = $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Could not load activity logs. Check the audit_logs and users tables.';
}

$query = http_build_query([
    'search' => $search,
    'action' => $action,
    'from' => $from,
    'to' => $to
]);

$roleLabel = 'Administrator';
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

<title>Audit Logs | HR &amp; Payroll</title>

<link rel="stylesheet" href="../css/style.css">

<style>
.log-page {
    color: #28372c;
}

.log-page * {
    box-sizing: border-box;
}

.log-title {
    margin: 26px 0 18px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}

.log-title h1 {
    font-size: 28px;
    margin: 0 0 4px;
}

.log-muted {
    color: #738176;
    font-size: 13px;
    line-height: 1.5;
}

.log-card {
    background: #fff;
    border: 1px solid #e2eae3;
    border-radius: 13px;
    padding: 19px;
    margin-bottom: 16px;
}

.log-stats {
    display: grid;
    grid-template-columns:
        repeat(3, minmax(0, 1fr));
    gap: 12px;
}

.log-stat strong {
    display: block;
    font-size: 25px;
    color: #52715a;
    margin-top: 6px;
}

.log-form {
    display: grid;
    grid-template-columns: 1.4fr 1.1fr 1fr 1fr auto;
    align-items: end;
    gap: 10px;
}

.log-form label {
    display: block;
    font-size: 12px;
    font-weight: 650;
    color: #516b56;
    margin-bottom: 5px;
}

.log-form input,
.log-form select {
    width: 100%;
    min-height: 41px;
    border: 1px solid #d9e4db;
    border-radius: 8px;
    padding: 9px;
    background: #fff;
    font: inherit;
    font-size: 13px;
}

.log-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 41px;
    padding: 9px 14px;
    border: 0;
    border-radius: 8px;
    background: #68876e;
    color: white;
    font: inherit;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
}

.log-btn.alt {
    background: #ecf2ec;
    color: #46684c;
}

.log-actions {
    display: flex;
    gap: 9px;
    flex-wrap: wrap;
    align-items: center;
}

.log-scroll {
    overflow-x: auto;
}

.log-table {
    width: 100%;
    min-width: 850px;
    border-collapse: collapse;
}

.log-table th,
.log-table td {
    padding: 12px 10px;
    border-bottom: 1px solid #edf1ed;
    text-align: left;
    font-size: 12.5px;
    vertical-align: top;
}

.log-table th {
    background: #f7faf7;
    color: #657769;
    font-size: 12px;
}

.log-table tr:last-child td {
    border-bottom: 0;
}

.log-table td:nth-child(4) {
    max-width: 360px;
    white-space: normal;
    overflow-wrap: anywhere;
}

.log-label {
    display: inline-block;
    background: #eaf2eb;
    color: #41694b;
    padding: 5px 8px;
    border-radius: 7px;
    font-size: 11px;
    font-weight: 700;
}

.log-alert {
    padding: 12px 14px;
    margin: 0 0 14px;
    border-radius: 9px;
    background: #fff1ed;
    color: #914539;
}

.log-pages {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 9px;
    flex-wrap: wrap;
    margin-top: 15px;
}

.log-dialog {
    width: min(420px, 94vw);
    padding: 22px;
    border: 1px solid #dfe9e0;
    border-radius: 14px;
}

.log-dialog::backdrop {
    background: rgba(18, 32, 20, .55);
}

@media (max-width: 1050px) {
    .log-form {
        grid-template-columns:
            repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 650px) {
    .log-stats,
    .log-form {
        grid-template-columns: 1fr;
    }

    .log-title h1 {
        font-size: 24px;
    }

    .log-card {
        padding: 15px;
    }
}
</style>

</head>

<body>

<div class="dashboard-layout">

    <?php
    require __DIR__ . '/../includes/sidebar.php';
    ?>

    <main class="dashboard-main log-page">

        <header class="topbar">

            <div>
                <strong>
                    McDonald's San Pedro Bayan
                </strong>

                <div class="log-muted">
                    HR &amp; Payroll Management System
                </div>
            </div>

            <span class="role-tag">
                <?= escape($roleLabel) ?>
            </span>

        </header>

        <!-- HEADING -->
        <div class="log-title">

            <div>
                <h1>Audit Logs &amp; Activity</h1>

                <p class="log-muted">
                    Administrator-only record of
                    saved system events.
                </p>
            </div>

            <a
                class="log-btn alt"
                href="reports.php"
            >
                Payroll Reports
            </a>

        </div>

        <p
            class="log-muted"
            style="margin-bottom:15px"
        >
            This page shows actions already recorded
            in the audit_logs table. Events not logged
            by other modules will not appear here.
        </p>

        <?php if ($error): ?>

            <div class="log-alert">
                <?= escape($error) ?>
            </div>

        <?php endif; ?>

        <!-- SUMMARY -->
        <div class="log-stats">

            <div class="log-card log-stat">
                <span class="log-muted">
                    Matching Events
                </span>

                <strong>
                    <?= (int) $stats['total'] ?>
                </strong>
            </div>

            <div class="log-card log-stat">
                <span class="log-muted">
                    Active Actors
                </span>

                <strong>
                    <?= (int) $stats['actors'] ?>
                </strong>
            </div>

            <div class="log-card log-stat">
                <span class="log-muted">
                    Matching Events Today
                </span>

                <strong>
                    <?= (int) $stats['today_count'] ?>
                </strong>
            </div>

        </div>

        <!-- FILTERS -->
        <section class="log-card">

            <h2 style="font-size:17px;margin:0 0 14px">
                Filter Activity
            </h2>

            <form method="GET" class="log-form">

                <div>
                    <label for="search">
                        Search
                    </label>

                    <input
                        id="search"
                        name="search"
                        maxlength="100"
                        placeholder="Name, action or details"
                        value="<?= escape($search) ?>"
                    >
                </div>

                <div>
                    <label for="action">
                        Action
                    </label>

                    <select
                        id="action"
                        name="action"
                    >
                        <option value="">
                            All actions
                        </option>

                        <?php foreach ($actions as $a): ?>

                            <option
                                value="<?= escape($a) ?>"
                                <?= $action === $a
                                    ? 'selected'
                                    : '' ?>
                            >
                                <?= escape($a) ?>
                            </option>

                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="from">
                        From
                    </label>

                    <input
                        type="date"
                        id="from"
                        name="from"
                        value="<?= escape($from) ?>"
                    >
                </div>

                <div>
                    <label for="to">
                        To
                    </label>

                    <input
                        type="date"
                        id="to"
                        name="to"
                        value="<?= escape($to) ?>"
                    >
                </div>

                <button
                    class="log-btn"
                    type="submit"
                >
                    Apply
                </button>

            </form>

        </section>

        <!-- HISTORY -->
        <section class="log-card">

            <div
                class="log-title"
                style="margin:0 0 10px"
            >

                <div>
                    <h2 style="font-size:17px;margin:0 0 4px">
                        Activity History
                    </h2>

                    <p class="log-muted">
                        Newest events first ·
                        <?= (int) $stats['total'] ?>
                        matched
                    </p>
                </div>

                <div class="log-actions">

                    <a
                        href="audit_logs.php"
                        class="log-btn alt"
                    >
                        Clear Filters
                    </a>

                    <a
                        href="audit_logs.php?<?= escape($query) ?>&amp;export=csv"
                        class="log-btn"
                    >
                        Export CSV
                    </a>

                </div>

            </div>

            <div class="log-scroll">

                <table class="log-table">

                    <thead>
                        <tr>
                            <th>Date / Time</th>
                            <th>Actor</th>
                            <th>Action</th>
                            <th>Details</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$rows): ?>

                        <tr>
                            <td
                                colspan="4"
                                class="log-muted"
                            >
                                No activity found for these filters.
                            </td>
                        </tr>

                    <?php endif; ?>

                    <?php foreach ($rows as $row): ?>

                        <tr>

                            <td>
                                <?= escape(
                                    $row['created_at']
                                ) ?>

                                <div class="log-muted">
                                    #<?= (int) $row['id'] ?>
                                </div>
                            </td>

                            <td>
                                <strong>
                                    <?= escape(
                                        $row['actor_name'] ??
                                        'System / Unknown'
                                    ) ?>
                                </strong>

                                <div class="log-muted">
                                    <?= escape(
                                        $row['actor_email'] ?? ''
                                    ) ?>
                                </div>
                            </td>

                            <td>
                                <span class="log-label">
                                    <?= escape(
                                        $row['action']
                                    ) ?>
                                </span>
                            </td>

                            <td>
                                <?= nl2br(
                                    escape(
                                        $row['details'] ?? ''
                                    )
                                ) ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

            <!-- PAGINATION -->
            <div class="log-pages">

                <span class="log-muted">
                    Page <?= (int) $page ?>
                    of <?= (int) $totalPages ?>

                    · CSV export limited to the
                    first 5,000 matching events
                </span>

                <div class="log-actions">

                    <?php if ($page > 1): ?>

                        <a
                            class="log-btn alt"
                            href="audit_logs.php?<?= escape($query) ?>&amp;page=<?= $page - 1 ?>"
                        >
                            Previous
                        </a>

                    <?php endif; ?>

                    <?php if ($page < $totalPages): ?>

                        <a
                            class="log-btn alt"
                            href="audit_logs.php?<?= escape($query) ?>&amp;page=<?= $page + 1 ?>"
                        >
                            Next
                        </a>

                    <?php endif; ?>

                </div>

            </div>

        </section>

    </main>

</div>

<!-- LOGOUT DIALOG -->
<dialog
    id="logoutDialog"
    class="log-dialog"
>

    <h3>Confirm Logout</h3>

    <p>Are you sure you want to log out?</p>

    <div
        class="log-actions"
        style="justify-content:flex-end"
    >

        <button
            type="button"
            class="log-btn alt"
            id="cancelLogout"
        >
            Cancel
        </button>

        <form
            action="../logout.php"
            method="POST"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button
                type="submit"
                class="log-btn"
            >
                Log Out
            </button>

        </form>

    </div>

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

document.getElementById(
    'cancelLogout'
)?.addEventListener('click', () => {
    document.getElementById(
        'logoutDialog'
    ).close();
});
</script>

<?php
$widget =
    __DIR__ . '/../includes/account_widget.php';

if (is_file($widget)) {
    require $widget;
}
?>

</body>
</html>
