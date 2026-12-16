<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /mcdonalds_hr_payroll/index.php', true, 303);
    exit;
}

if (!valid_csrf()) {
    http_response_code(403);
    exit('Invalid logout request. Please refresh and try again.');
}

// Clear all session data.
$_SESSION = [];

// Expire the session cookie.
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'] ?: '/',
        'domain' => $params['domain'],
        'secure' => (bool)$params['secure'],
        'httponly' => (bool)$params['httponly'],
        'samesite' => 'Lax'
    ]);
}

// Destroy the session.
session_destroy();

// Return to the login page.
header(
    'Location: /mcdonalds_hr_payroll/index.php?logged_out=1',
    true,
    303
);
exit;
