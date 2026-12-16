<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notifications.php';

$user = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

if (!valid_csrf()) {
    http_response_code(403);
    exit('Invalid security token. Please refresh the page and try again.');
}

$userId = (int) ($user['id'] ?? 0);

if ($userId <= 0) {
    http_response_code(401);
    exit('Invalid user session.');
}

$basePath = '/mcdonalds_hr_payroll/';
$notificationPage = $basePath . 'pages/notifications.php';

$isSafeInternalPath = static function (?string $path) use ($basePath): bool {
    if ($path === null || trim($path) === '') {
        return false;
    }

    $path = trim($path);

    if (
        !str_starts_with($path, $basePath)
        || str_starts_with($path, '//')
        || preg_match('/[\r\n]/', $path)
    ) {
        return false;
    }

    $parts = parse_url($path);

    if ($parts === false) {
        return false;
    }

    if (
        isset($parts['scheme'])
        || isset($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
    ) {
        return false;
    }

    return true;
};

$action = trim((string) ($_POST['action'] ?? ''));

if ($action === 'mark_all') {
    notification_mark_all_read($pdo, $userId);

    header('Location: ' . $notificationPage);
    exit;
}

if ($action === 'open') {
    $notificationId = (int) ($_POST['notification_id'] ?? 0);

    if ($notificationId <= 0) {
        http_response_code(400);
        exit('Invalid notification.');
    }

    $stmt = $pdo->prepare(
        'SELECT id, link
         FROM notifications
         WHERE id = :id
           AND user_id = :user_id
         LIMIT 1'
    );

    $stmt->execute([
        'id' => $notificationId,
        'user_id' => $userId
    ]);

    $notification = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$notification) {
        http_response_code(404);
        exit('Notification not found.');
    }

    notification_mark_read(
        $pdo,
        $notificationId,
        $userId
    );

    $destination = (string) ($notification['link'] ?? '');

    if (!$isSafeInternalPath($destination)) {
        $destination = $notificationPage;
    }

    header('Location: ' . $destination);
    exit;
}

http_response_code(400);
exit('Invalid notification action.');
