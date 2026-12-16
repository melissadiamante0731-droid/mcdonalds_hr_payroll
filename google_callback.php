
<?php

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/google.php';

try {
    if (isset($_GET['error'])) {
        throw new RuntimeException(
            'Google returned an error: ' . (string) $_GET['error']
        );
    }

    $code = (string) ($_GET['code'] ?? '');
    $state = (string) ($_GET['state'] ?? '');
    $storedState = (string) ($_SESSION['google_oauth_state'] ?? '');

    if ($code === '' || $state === '' || $storedState === '') {
        throw new RuntimeException(
            'Missing authorization code or session state. Start again from the login page.'
        );
    }

    if (!hash_equals($storedState, $state)) {
        throw new RuntimeException(
            'Google session state does not match. Please try again.'
        );
    }

    unset($_SESSION['google_oauth_state']);

    if (!function_exists('curl_init')) {
        throw new RuntimeException(
            'PHP cURL extension is not enabled.'
        );
    }

    $ch = curl_init('https://oauth2.googleapis.com/token');

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'code' => $code,
            'client_id' => GOOGLE_CLIENT_ID,
            'client_secret' => GOOGLE_CLIENT_SECRET,
            'redirect_uri' => GOOGLE_REDIRECT_URI,
            'grant_type' => 'authorization_code'
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30
    ]);

    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($response === false) {
        throw new RuntimeException(
            'Google token connection failed: ' . $curlError
        );
    }

    $tokenData = json_decode($response, true);

    if ($httpCode !== 200) {
        $googleError = $tokenData['error_description']
            ?? $tokenData['error']
            ?? 'Unknown Google token error';

        throw new RuntimeException(
            'Google token request failed (HTTP ' .
            $httpCode . '): ' . $googleError
        );
    }

    $accessToken = (string) ($tokenData['access_token'] ?? '');

    if ($accessToken === '') {
        throw new RuntimeException(
            'Google did not return an access token.'
        );
    }

    $ch = curl_init(
        'https://openidconnect.googleapis.com/v1/userinfo'
    );

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken
        ]
    ]);

    $userResponse = curl_exec($ch);
    $userHttpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $userCurlError = curl_error($ch);

    curl_close($ch);

    if ($userResponse === false) {
        throw new RuntimeException(
            'Google user information connection failed: ' .
            $userCurlError
        );
    }

    if ($userHttpCode !== 200) {
        throw new RuntimeException(
            'Google user information request failed (HTTP ' .
            $userHttpCode . ').'
        );
    }

    $googleUser = json_decode($userResponse, true);

    if (!is_array($googleUser)) {
        throw new RuntimeException(
            'Invalid response from Google user information service.'
        );
    }

    $email = strtolower(
        trim((string) ($googleUser['email'] ?? ''))
    );

    $emailVerified = $googleUser['email_verified'] ?? false;

    if (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !in_array($emailVerified, [true, 'true', 1, '1'], true)
    ) {
        throw new RuntimeException(
            'Google email is invalid or not verified.'
        );
    }

    $stmt = $pdo->prepare(
        'SELECT
            u.id,
            u.is_active,
            r.role_name
         FROM users u
         LEFT JOIN roles r ON r.id = u.role_id
         WHERE LOWER(u.email) = ?
         LIMIT 1'
    );

    $stmt->execute([$email]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account) {
        throw new RuntimeException(
            'No existing account matches this Google email. Use the email registered in the HR system.'
        );
    }

    if ((int) $account['is_active'] !== 1) {
        throw new RuntimeException(
            'This HR system account is inactive.'
        );
    }

    $userId = (int) $account['id'];
    $role = (string) ($account['role_name'] ?? '');

    /*
     * GMAIL OTP MFA
     *
     * MFA is required for:
     * - Administrator
     * - Department Manager
     * - HR Officer
     * - Payroll Officer
     *
     * Other roles continue with the normal login flow.
     */

    $mfaRequiredRoles = [
        'administrator',
        'department_manager',
        'hr_officer',
        'payroll_officer'
    ];

    unset($_SESSION['google_login_error']);

    if (in_array($role, $mfaRequiredRoles, true)) {

        sign_in($userId);

        $_SESSION['mfa_pending_user_id'] = $userId;

        unset(
            $_SESSION['user_id'],
            $_SESSION['mfa_verified'],
            $_SESSION['mfa_verified_at']
        );

        session_regenerate_id(true);

        header('Location: mfa.php');
        exit;
    }

    mfa_complete_login($userId);

    header('Location: dashboard.php');
    exit;

} catch (Throwable $e) {
    error_log(
        'Google Login Error: ' . $e->getMessage()
    );

    http_response_code(500);

    echo '<!DOCTYPE html>';
    echo '<html lang="en">';
    echo '<head>';
    echo '<meta charset="UTF-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1.0">';
    echo '<title>Google Sign-In Error</title>';
    echo '</head>';
    echo '<body style="font-family:Arial,sans-serif;padding:40px;background:#f5f5f5;">';
    echo '<h2>Google Sign-In Error</h2>';
    echo '<p>' . htmlspecialchars(
        $e->getMessage(),
        ENT_QUOTES,
        'UTF-8'
    ) . '</p>';
    echo '<p><a href="index.php">Return to Login</a></p>';
    echo '</body>';
    echo '</html>';
}
