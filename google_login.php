
<?php

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/google.php';

if (current_user()) {
    header('Location: dashboard.php');
    exit;
}

try {
    // Generate a secure OAuth state.
    $state = bin2hex(random_bytes(32));

    $_SESSION['google_oauth_state'] = $state;

    // Build Google's authorization URL.
    $params = [
        'client_id' => GOOGLE_CLIENT_ID,
        'redirect_uri' => GOOGLE_REDIRECT_URI,
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'prompt' => 'select_account'
    ];

    $googleUrl = 'https://accounts.google.com/o/oauth2/v2/auth?'
        . http_build_query($params);

    header('Location: ' . $googleUrl);
    exit;

} catch (Throwable $e) {
    error_log('Google Login Start Error: ' . $e->getMessage());

    http_response_code(500);

    echo 'Google Sign-In could not be started: ';
    echo htmlspecialchars(
        $e->getMessage(),
        ENT_QUOTES,
        'UTF-8'
    );
}
