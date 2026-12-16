<?php
if (defined('MCD_ACCOUNT_WIDGET_RENDERED')) {
    return;
}
define('MCD_ACCOUNT_WIDGET_RENDERED', true);

require_once __DIR__ . '/notifications.php';

$accountWidgetUser = (
    isset($user) && is_array($user)
)
    ? $user
    : current_user();

if (!$accountWidgetUser) {
    return;
}

$accountWidgetUserId = (int) ($accountWidgetUser['id'] ?? 0);
$accountWidgetName = (string) ($accountWidgetUser['full_name'] ?? 'User');
$accountWidgetEmail = (string) ($accountWidgetUser['email'] ?? '');

$accountWidgetRoleKey = strtolower(trim(
    (string) ($accountWidgetUser['role_name'] ?? '')
));

$accountWidgetRole = ucwords(str_replace(
    '_',
    ' ',
    $accountWidgetRoleKey
));

$accountWidgetInitial = strtoupper(
    substr(trim($accountWidgetName), 0, 1)
);

$accountWidgetStmt = $pdo->prepare(
    "SELECT
        e.employee_code,
        e.employment_status,
        e.employment_type,
        e.hire_date,
        d.department_name,
        p.position_name
    FROM employees e
    LEFT JOIN departments d
        ON d.id = e.department_id
    LEFT JOIN positions p
        ON p.id = e.position_id
    WHERE e.user_id = ?
    LIMIT 1"
);

$accountWidgetStmt->execute([$accountWidgetUserId]);

$accountWidgetEmployee = $accountWidgetStmt->fetch(
    PDO::FETCH_ASSOC
) ?: [];

$accountWidgetUnread = notification_unread_count(
    $pdo,
    $accountWidgetUserId
);

$accountWidgetNotifications = notification_recent(
    $pdo,
    $accountWidgetUserId,
    10
);

$accountWidgetCurrentPage = (string) (
    $_SERVER['REQUEST_URI'] ?? '/mcdonalds_hr_payroll/'
);

if (strpos($accountWidgetCurrentPage, '/mcdonalds_hr_payroll/') !== 0) {
    $accountWidgetCurrentPage = '/mcdonalds_hr_payroll/';
}

/*
 * NEW HIRE NOTIFICATIONS ARE DISPLAY-ONLY.
 * They must not be clickable or automatically marked as read.
 */
function accountWidgetIsDisplayOnlyNotification(array $notification): bool
{
    $type = strtolower(trim((string) ($notification['type'] ?? '')));

    $type = str_replace(['-', ' '], '_', $type);

    return in_array($type, [
        'new_hire',
        'new_employee',
        'employee_hired',
        'new_hire_notification'
    ], true);
}
?>

<style>
.account-topbar-area {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: flex-end;
    min-width: max-content;
    margin-left: auto;
    position: relative;
    z-index: 1000;
}

.account-inline-controls {
    display: inline-flex;
    flex-direction: row;
    align-items: center;
    justify-content: flex-end;
    gap: 10px;
    position: relative;
    flex: 0 0 auto;
    width: auto;
    height: auto;
    margin: 0;
    padding: 0;
    z-index: 1000;
}

.account-top-trigger {
    width: 40px;
    height: 40px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    padding: 0;
    border: 1px solid rgba(255,255,255,.25);
    border-radius: 50%;
    background: #252525;
    color: #fff;
    cursor: pointer;
    transition: background .2s ease;
}

.account-top-trigger:hover {
    background: #B51F16;
}

.account-top-trigger svg {
    width: 21px;
    height: 21px;
}

.notification-wrapper {
    position: relative;
    display: inline-flex;
    align-items: center;
    flex-shrink: 0;
}

.notification-bell-trigger {
    width: 40px;
    height: 40px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    position: relative;
    padding: 0;
    border: 1px solid rgba(255,255,255,.25);
    border-radius: 50%;
    background: #252525;
    color: #fff;
    cursor: pointer;
    font-size: 19px;
}

.notification-bell-trigger:hover {
    background: #B51F16;
}

.notification-count {
    position: absolute;
    top: -5px;
    right: -5px;
    min-width: 18px;
    height: 18px;
    padding: 0 4px;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 2px solid #252525;
    border-radius: 20px;
    background: #FFC72C;
    color: #252525;
    font-size: 10px;
    font-weight: 800;
}

.notification-dropdown {
    display: none;
    flex-direction: column;
    position: fixed;
    top: 65px;
    right: 20px;
    width: 360px;
    max-width: calc(100vw - 30px);
    max-height: 480px;
    overflow: hidden;
    border: 1px solid #ddd;
    border-radius: 12px;
    background: #fff;
    color: #252525;
    box-shadow: 0 8px 30px rgba(0,0,0,.2);
    z-index: 99999;
    font-family: "Segoe UI", Arial, sans-serif;
}

.notification-dropdown.open {
    display: flex;
}

.notification-dropdown-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 15px;
    border-bottom: 1px solid #eee;
}

.notification-dropdown-header strong {
    font-size: 15px;
    font-weight: 700;
}

.notification-mark-all {
    padding: 5px 8px;
    border: 0;
    background: transparent;
    color: #B51F16;
    cursor: pointer;
    font-family: "Segoe UI", Arial, sans-serif;
    font-size: 11px;
    font-weight: 700;
}

.notification-list {
    overflow-y: auto;
    flex: 1;
}

.notification-item {
    display: block;
    padding: 13px 15px;
    border-bottom: 1px solid #eee;
    text-decoration: none;
    color: #252525;
}

.notification-item:hover {
    background: #FFF8E5;
}

.notification-item.unread {
    background: #FFF9E9;
}

/* DISPLAY-ONLY NEW HIRE NOTIFICATION */
.notification-item.display-only {
    cursor: default;
    pointer-events: none;
}

.notification-item.display-only:hover {
    background: inherit;
}

.notification-item-title {
    margin-bottom: 5px;
    color: #252525;
    font-family: "Segoe UI", Arial, sans-serif;
    font-size: 13px;
    font-weight: 700;
}

.notification-item-message {
    color: #555;
    font-family: "Segoe UI", Arial, sans-serif;
    font-size: 12px;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.notification-item-date {
    margin-top: 7px;
    color: #888;
    font-family: "Segoe UI", Arial, sans-serif;
    font-size: 10px;
}

.notification-new {
    display: inline-block;
    margin-left: 5px;
    padding: 2px 6px;
    border-radius: 10px;
    background: #FFC72C;
    color: #252525;
    font-size: 9px;
    font-weight: 800;
}

.notification-empty {
    padding: 25px 15px;
    color: #777;
    text-align: center;
    font-family: "Segoe UI", Arial, sans-serif;
    font-size: 12px;
}

.notification-dropdown-footer {
    padding: 12px;
    border-top: 1px solid #eee;
    text-align: center;
}

.notification-dropdown-footer a {
    color: #B51F16;
    font-family: "Segoe UI", Arial, sans-serif;
    font-size: 12px;
    font-weight: 700;
    text-decoration: none;
}

.account-info-dialog {
    display: none;
    position: fixed;
    inset: 0;
    align-items: center;
    justify-content: center;
    padding: 15px;
    background: rgba(0,0,0,.55);
    z-index: 100000;
}

.account-info-dialog.open {
    display: flex;
}

.account-info-card {
    width: 440px;
    max-width: 100%;
    max-height: 85vh;
    overflow-y: auto;
    border-radius: 14px;
    background: #fff;
    box-shadow: 0 10px 35px rgba(0,0,0,.25);
    font-family: "Segoe UI", Arial, sans-serif;
}

.account-info-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 17px 20px;
    background: #DA291C;
    color: #fff;
}

.account-info-header h3 {
    margin: 0;
    font-size: 17px;
}

.account-info-close {
    border: 0;
    background: transparent;
    color: #fff;
    cursor: pointer;
    font-size: 23px;
}

.account-info-body {
    padding: 20px;
}

.account-info-profile {
    display: flex;
    align-items: center;
    gap: 13px;
    margin-bottom: 20px;
    padding-bottom: 17px;
    border-bottom: 1px solid #eee;
}

.account-info-avatar {
    width: 52px;
    height: 52px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    border-radius: 50%;
    background: #FFC72C;
    color: #252525;
    font-size: 22px;
    font-weight: 800;
}

.account-info-profile-name {
    color: #252525;
    font-size: 16px;
    font-weight: 700;
}

.account-info-profile-role {
    margin-top: 4px;
    color: #777;
    font-size: 12px;
}

.account-info-row {
    display: flex;
    justify-content: space-between;
    gap: 15px;
    padding: 10px 0;
    border-bottom: 1px solid #eee;
    font-size: 12px;
}

.account-info-label {
    color: #777;
}

.account-info-value {
    color: #252525;
    font-weight: 600;
    text-align: right;
    overflow-wrap: anywhere;
}

.account-password-link {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    min-height: 43px;
    box-sizing: border-box;
    margin-top: 18px;
    padding: 11px 16px;
    border: 1px solid #DA291C;
    border-radius: 8px;
    background: #DA291C;
    color: #FFFFFF;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    transition: background .2s ease;
}

.account-password-link:hover {
    background: #B51F16;
    color: #FFFFFF;
}

@media (max-width: 600px) {
    .account-inline-controls {
        gap: 6px;
    }

    .account-top-trigger,
    .notification-bell-trigger {
        width: 36px;
        height: 36px;
    }

    .notification-dropdown {
        top: 58px;
        right: 10px;
        width: calc(100vw - 20px);
    }
}
</style>

<div class="account-inline-controls">

    <div class="notification-wrapper">

        <button
            type="button"
            class="notification-bell-trigger"
            id="notificationBell"
            aria-label="Notifications"
            aria-expanded="false"
        >
            &#128276;

            <?php if ($accountWidgetUnread > 0): ?>
                <span class="notification-count">
                    <?= $accountWidgetUnread > 99
                        ? '99+'
                        : $accountWidgetUnread ?>
                </span>
            <?php endif; ?>
        </button>

        <div
            class="notification-dropdown"
            id="notificationDropdown"
        >
            <div class="notification-dropdown-header">

                <strong>Notifications</strong>

                <?php if ($accountWidgetUnread > 0): ?>
                    <form
                        method="POST"
                        action="/mcdonalds_hr_payroll/includes/notification_action.php"
                    >
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="mark_all"
                        >

                        <input
                            type="hidden"
                            name="return_to"
                            value="<?= htmlspecialchars($accountWidgetCurrentPage, ENT_QUOTES, 'UTF-8') ?>"
                        >

                        <button
                            type="submit"
                            class="notification-mark-all"
                        >
                            Mark all as read
                        </button>
                    </form>
                <?php endif; ?>

            </div>

            <div class="notification-list">

                <?php if (empty($accountWidgetNotifications)): ?>

                    <div class="notification-empty">
                        No notifications yet.
                    </div>

                <?php else: ?>

                    <?php foreach ($accountWidgetNotifications as $notification): ?>

                        <?php
                        $isDisplayOnly = accountWidgetIsDisplayOnlyNotification($notification);
                        $notificationClass = 'notification-item';

                        if (empty($notification['is_read'])) {
                            $notificationClass .= ' unread';
                        }

                        if ($isDisplayOnly) {
                            $notificationClass .= ' display-only';
                        }
                        ?>

                        <?php if ($isDisplayOnly): ?>

                            <!-- NEW HIRE: DISPLAY ONLY, NOT CLICKABLE -->
                            <div class="<?= htmlspecialchars($notificationClass, ENT_QUOTES, 'UTF-8') ?>">

                                <div class="notification-item-title">
                                    <?= htmlspecialchars(
                                        (string) ($notification['title'] ?? ''),
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>

                                    <?php if (empty($notification['is_read'])): ?>
                                        <span class="notification-new">NEW</span>
                                    <?php endif; ?>
                                </div>

                                <div class="notification-item-message">
                                    <?= htmlspecialchars(
                                        (string) ($notification['message'] ?? ''),
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>
                                </div>

                                <div class="notification-item-date">
                                    <?= htmlspecialchars(
                                        (string) ($notification['created_at'] ?? ''),
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>
                                </div>

                            </div>

                        <?php else: ?>

                            <!-- OTHER NOTIFICATIONS: ORIGINAL CLICK BEHAVIOR -->
                            <form
                                method="POST"
                                action="/mcdonalds_hr_payroll/includes/notification_action.php"
                            >
                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="open"
                                >

                                <input
                                    type="hidden"
                                    name="notification_id"
                                    value="<?= (int) ($notification['id'] ?? 0) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="return_to"
                                    value="<?= htmlspecialchars($accountWidgetCurrentPage, ENT_QUOTES, 'UTF-8') ?>"
                                >

                                <button
                                    type="submit"
                                    class="<?= htmlspecialchars($notificationClass, ENT_QUOTES, 'UTF-8') ?>"
                                    style="width:100%;border:0;text-align:left;cursor:pointer;"
                                >
                                    <div class="notification-item-title">
                                        <?= htmlspecialchars(
                                            (string) ($notification['title'] ?? ''),
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>

                                        <?php if (empty($notification['is_read'])): ?>
                                            <span class="notification-new">NEW</span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="notification-item-message">
                                        <?= htmlspecialchars(
                                            (string) ($notification['message'] ?? ''),
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>
                                    </div>

                                    <div class="notification-item-date">
                                        <?= htmlspecialchars(
                                            (string) ($notification['created_at'] ?? ''),
                                            ENT_QUOTES,
                                            'UTF-8'
                                        ) ?>
                                    </div>
                                </button>
                            </form>

                        <?php endif; ?>

                    <?php endforeach; ?>

                <?php endif; ?>

            </div>

            <div class="notification-dropdown-footer">
                <a href="/mcdonalds_hr_payroll/pages/notifications.php">
                    View All Notifications
                </a>
            </div>
        </div>
    </div>

    <button
        type="button"
        class="account-top-trigger"
        id="accountInfoTrigger"
        aria-label="Account Information"
        title="Account Information"
    >
        <svg
            xmlns="http://www.w3.org/2000/svg"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
        >
            <circle cx="12" cy="8" r="4"></circle>
            <path d="M5 21v-2a7 7 0 0 1 14 0v2"></path>
        </svg>
    </button>

</div>

<div
    class="account-info-dialog"
    id="accountInfoDialog"
>
    <div class="account-info-card">

        <div class="account-info-header">
            <h3>Account Information</h3>

            <button
                type="button"
                class="account-info-close"
                id="accountInfoClose"
                aria-label="Close"
            >
                &times;
            </button>
        </div>

        <div class="account-info-body">

            <div class="account-info-profile">

                <div class="account-info-avatar">
                    <?= htmlspecialchars($accountWidgetInitial, ENT_QUOTES, 'UTF-8') ?>
                </div>

                <div>
                    <div class="account-info-profile-name">
                        <?= htmlspecialchars($accountWidgetName, ENT_QUOTES, 'UTF-8') ?>
                    </div>

                    <div class="account-info-profile-role">
                        <?= htmlspecialchars($accountWidgetRole, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                </div>

            </div>

            <div class="account-info-row">
                <span class="account-info-label">Full Name</span>
                <span class="account-info-value">
                    <?= htmlspecialchars($accountWidgetName, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>

            <div class="account-info-row">
                <span class="account-info-label">Email</span>
                <span class="account-info-value">
                    <?= htmlspecialchars($accountWidgetEmail, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>

            <div class="account-info-row">
                <span class="account-info-label">Role</span>
                <span class="account-info-value">
                    <?= htmlspecialchars($accountWidgetRole, ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>

            <div class="account-info-row">
                <span class="account-info-label">Employee Code</span>
                <span class="account-info-value">
                    <?= htmlspecialchars(
                        (string) ($accountWidgetEmployee['employee_code'] ?? 'N/A'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </span>
            </div>

            <div class="account-info-row">
                <span class="account-info-label">Department</span>
                <span class="account-info-value">
                    <?= htmlspecialchars(
                        (string) ($accountWidgetEmployee['department_name'] ?? 'N/A'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </span>
            </div>

            <div class="account-info-row">
                <span class="account-info-label">Position</span>
                <span class="account-info-value">
                    <?= htmlspecialchars(
                        (string) ($accountWidgetEmployee['position_name'] ?? 'N/A'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </span>
            </div>

            <div class="account-info-row">
                <span class="account-info-label">Employment Status</span>
                <span class="account-info-value">
                    <?= htmlspecialchars(
                        (string) ($accountWidgetEmployee['employment_status'] ?? 'N/A'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </span>
            </div>

            <div class="account-info-row">
                <span class="account-info-label">Employment Type</span>
                <span class="account-info-value">
                    <?= htmlspecialchars(
                        (string) ($accountWidgetEmployee['employment_type'] ?? 'N/A'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </span>
            </div>

            <div class="account-info-row">
                <span class="account-info-label">Hire Date</span>
                <span class="account-info-value">
                    <?= htmlspecialchars(
                        (string) ($accountWidgetEmployee['hire_date'] ?? 'N/A'),
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </span>
            </div>

            <a
                href="/mcdonalds_hr_payroll/pages/change_password.php"
                class="account-password-link"
            >
                Change Password
            </a>

        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    const accountControls = document.querySelector('.account-inline-controls');
    const accountTopbar = document.querySelector(
        'header.topbar, header.dh-topbar, .recruitment-header, .mr-header'
    );

    if (accountControls && accountTopbar && !accountTopbar.contains(accountControls)) {
        const accountTopbarArea = document.createElement('div');
        accountTopbarArea.className = 'account-topbar-area';
        accountTopbarArea.appendChild(accountControls);
        accountTopbar.appendChild(accountTopbarArea);
    }

    const notificationBell = document.getElementById('notificationBell');
    const notificationDropdown = document.getElementById('notificationDropdown');

    if (notificationBell && notificationDropdown) {
        notificationBell.addEventListener('click', function (event) {
            event.stopPropagation();

            const isOpen = notificationDropdown.classList.toggle('open');

            notificationBell.setAttribute(
                'aria-expanded',
                isOpen ? 'true' : 'false'
            );
        });

        notificationDropdown.addEventListener('click', function (event) {
            event.stopPropagation();
        });

        document.addEventListener('click', function (event) {
            if (
                !notificationDropdown.contains(event.target) &&
                !notificationBell.contains(event.target)
            ) {
                notificationDropdown.classList.remove('open');

                notificationBell.setAttribute(
                    'aria-expanded',
                    'false'
                );
            }
        });
    }

    const accountInfoTrigger = document.getElementById('accountInfoTrigger');
    const accountInfoDialog = document.getElementById('accountInfoDialog');
    const accountInfoClose = document.getElementById('accountInfoClose');

    if (accountInfoTrigger && accountInfoDialog) {
        accountInfoTrigger.addEventListener('click', function () {
            accountInfoDialog.classList.add('open');
        });
    }

    if (accountInfoClose && accountInfoDialog) {
        accountInfoClose.addEventListener('click', function () {
            accountInfoDialog.classList.remove('open');
        });
    }

    if (accountInfoDialog) {
        accountInfoDialog.addEventListener('click', function (event) {
            if (event.target === accountInfoDialog) {
                accountInfoDialog.classList.remove('open');
            }
        });
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            if (notificationDropdown) {
                notificationDropdown.classList.remove('open');
            }

            if (notificationBell) {
                notificationBell.setAttribute('aria-expanded', 'false');
            }

            if (accountInfoDialog) {
                accountInfoDialog.classList.remove('open');
            }
        }
    });
});
</script>
