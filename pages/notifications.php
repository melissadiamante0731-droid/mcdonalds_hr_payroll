<?php
declare(strict_types=1);

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notifications.php';

global $pdo;

$user = require_login();

$userId = (int) ($user['id'] ?? 0);

if ($userId <= 0) {
    http_response_code(403);
    exit('Unauthorized access.');
}

$notifications = notification_recent($pdo, $userId, 30);
$unreadCount = notification_unread_count($pdo, $userId);

$actionUrl = '/mcdonalds_hr_payroll/includes/notification_action.php';
$returnUrl = '/mcdonalds_hr_payroll/pages/notifications.php';

function notificationPageEscape(mixed $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications | McDonald's HR & Payroll</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 30px;
            background: #F5F5F5;
            color: #252525;
            font-family: Arial, Helvetica, sans-serif;
        }

        .notifications-container {
            width: 100%;
            max-width: 1100px;
            margin: 0 auto;
        }

        .top-section {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }

        .top-section h1 {
            margin: 0 0 7px;
            font-size: 28px;
            font-weight: 800;
        }

        .top-section p {
            margin: 0;
            color: #777;
            font-size: 14px;
        }

        .back-button {
            display: inline-block;
            padding: 11px 18px;
            border-radius: 8px;
            background: #252525;
            color: white;
            text-decoration: none;
            font-size: 13px;
            font-weight: 700;
        }

        .back-button:hover {
            background: #444;
        }

        .summary-card {
            display: flex;
            align-items: center;
            gap: 15px;
            padding: 22px;
            margin-bottom: 22px;
            background: white;
            border: 1px solid #eee;
            border-radius: 12px;
        }

        .summary-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 50px;
            height: 50px;
            border-radius: 12px;
            background: #FCEAE8;
            color: #DA291C;
            font-size: 23px;
        }

        .summary-card span {
            display: block;
            color: #777;
            font-size: 12px;
            margin-bottom: 5px;
        }

        .summary-card strong {
            font-size: 25px;
        }

        .mark-all-button {
            padding: 11px 17px;
            border: none;
            border-radius: 8px;
            background: #DA291C;
            color: white;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
        }

        .mark-all-button:hover {
            background: #B51F16;
        }

        .notification-list {
            display: flex;
            flex-direction: column;
            gap: 11px;
        }

        .notification-form {
            margin: 0;
        }

        .notification-item {
            display: flex;
            align-items: center;
            gap: 15px;
            width: 100%;
            padding: 18px;
            border: 1px solid #eee;
            border-radius: 11px;
            background: white;
            text-align: left;
            cursor: pointer;
            transition: .2s ease;
        }

        .notification-item:hover {
            border-color: #DA291C;
            box-shadow: 0 4px 12px rgba(0,0,0,.05);
            transform: translateY(-1px);
        }

        .notification-item.unread {
            background: #FFFAF0;
            border-left: 4px solid #DA291C;
        }

        .notification-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            flex: 0 0 45px;
            width: 45px;
            height: 45px;
            border-radius: 50%;
            background: #FCEAE8;
            color: #DA291C;
            font-size: 19px;
        }

        .notification-content {
            display: flex;
            flex: 1;
            flex-direction: column;
            gap: 6px;
            min-width: 0;
        }

        .notification-title {
            color: #252525;
            font-size: 14px;
            font-weight: 800;
        }

        .notification-message {
            color: #666;
            font-size: 13px;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .notification-date {
            color: #999;
            font-size: 11px;
        }

        .notification-status {
            flex-shrink: 0;
            color: #DA291C;
            font-size: 11px;
            font-weight: 700;
        }

        .read-status {
            color: #888;
        }

        .empty-state {
            padding: 65px 20px;
            background: white;
            border: 1px solid #eee;
            border-radius: 12px;
            text-align: center;
        }

        .empty-state .icon {
            margin-bottom: 15px;
            color: #ccc;
            font-size: 45px;
        }

        .empty-state h2 {
            margin: 0 0 8px;
            font-size: 19px;
        }

        .empty-state p {
            margin: 0;
            color: #888;
            font-size: 13px;
        }

        @media (max-width: 600px) {
            body {
                padding: 15px;
            }

            .top-section {
                align-items: flex-start;
                flex-direction: column;
            }

            .notification-item {
                gap: 10px;
                padding: 13px;
            }

            .notification-icon {
                flex-basis: 38px;
                width: 38px;
                height: 38px;
            }
        }
    </style>
</head>

<body>

<div class="notifications-container">

    <div class="top-section">
        <div>
            <h1>Notifications</h1>
            <p>View and manage your notifications.</p>
        </div>

        <a href="/mcdonalds_hr_payroll/dashboard.php"
           class="back-button">
            ← Back to Dashboard
        </a>
    </div>

    <div class="summary-card">
        <div class="summary-icon">🔔</div>

        <div>
            <span>Unread Notifications</span>
            <strong><?= number_format($unreadCount) ?></strong>
        </div>

        <?php if ($unreadCount > 0): ?>
            <div style="margin-left:auto;">
                <form method="POST" action="<?= notificationPageEscape($actionUrl) ?>">
                    <input type="hidden"
                           name="csrf_token"
                           value="<?= notificationPageEscape(csrf_token()) ?>">

                    <input type="hidden" name="action" value="mark_all">

                    <input type="hidden"
                           name="return_to"
                           value="<?= notificationPageEscape($returnUrl) ?>">

                    <button type="submit" class="mark-all-button">
                        ✓ Mark All as Read
                    </button>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <div class="notification-list">

        <?php if (empty($notifications)): ?>

            <div class="empty-state">
                <div class="icon">🔕</div>
                <h2>No Notifications Yet</h2>
                <p>New notifications will appear here.</p>
            </div>

        <?php else: ?>

            <?php foreach ($notifications as $notification): ?>

                <?php
                $notificationId = (int) ($notification['id'] ?? 0);
                $isRead = (int) ($notification['is_read'] ?? 0) === 1;

                $type = strtolower(
                    trim((string) ($notification['type'] ?? 'general'))
                );

                $icons = [
                    'leave' => '📅',
                    'attendance' => '🕒',
                    'overtime' => '⏰',
                    'payroll' => '💰',
                    'performance' => '📊',
                    'recruitment' => '👤',
                    'employee' => '👥',
                    'system' => '⚙️',
                    'general' => '🔔'
                ];

                $icon = $icons[$type] ?? '🔔';

                $createdAt = (string) ($notification['created_at'] ?? '');

                $formattedDate = $createdAt !== ''
                    ? date('M d, Y • h:i A', strtotime($createdAt))
                    : '';
                ?>

                <form method="POST"
                      action="<?= notificationPageEscape($actionUrl) ?>"
                      class="notification-form">

                    <input type="hidden"
                           name="csrf_token"
                           value="<?= notificationPageEscape(csrf_token()) ?>">

                    <input type="hidden" name="action" value="open">

                    <input type="hidden"
                           name="notification_id"
                           value="<?= $notificationId ?>">

                    <input type="hidden"
                           name="return_to"
                           value="<?= notificationPageEscape($returnUrl) ?>">

                    <button type="submit"
                            class="notification-item <?= $isRead ? '' : 'unread' ?>">

                        <span class="notification-icon">
                            <?= notificationPageEscape($icon) ?>
                        </span>

                        <span class="notification-content">
                            <span class="notification-title">
                                <?= notificationPageEscape($notification['title'] ?? 'Notification') ?>
                            </span>

                            <span class="notification-message">
                                <?= notificationPageEscape($notification['message'] ?? '') ?>
                            </span>

                            <span class="notification-date">
                                <?= notificationPageEscape($formattedDate) ?>
                            </span>
                        </span>

                        <span class="notification-status <?= $isRead ? 'read-status' : '' ?>">
                            <?= $isRead ? '✓ Read' : '● New' ?>
                        </span>

                    </button>
                </form>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>

</div>

</body>
</html>