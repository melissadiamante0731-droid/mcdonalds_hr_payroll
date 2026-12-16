<?php
declare(strict_types=1);

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
ini_set('log_errors', '1');
error_reporting(E_ALL);

echo '<h2>MFA Diagnostic</h2>';
echo '<p>PHP is running.</p>';

try {
    require_once __DIR__ . '/includes/auth.php';
    echo '<p style="color:green;">AUTH.PHP LOADED SUCCESSFULLY</p>';

    if (function_exists('mfa_ensure_table')) {
        mfa_ensure_table();
        echo '<p style="color:green;">MFA TABLE CHECK SUCCESSFUL</p>';
    } else {
        echo '<p style="color:red;">mfa_ensure_table() NOT FOUND</p>';
    }

} catch (Throwable $e) {
    echo '<pre style="color:red;">';
    echo htmlspecialchars(
        get_class($e) . ': ' . $e->getMessage() . "\n" .
        $e->getFile() . ':' . $e->getLine(),
        ENT_QUOTES,
        'UTF-8'
    );
    echo '</pre>';
}