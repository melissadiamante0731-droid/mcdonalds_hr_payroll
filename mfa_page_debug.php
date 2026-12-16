<?php
declare(strict_types=1);

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
ini_set('log_errors', '1');
error_reporting(E_ALL);

echo '<h2>MFA PAGE DIAGNOSTIC</h2>';
echo '<p>Starting MFA page...</p>';

try {
    require __DIR__ . '/mfa.php';

    echo '<p style="color:green;">MFA PAGE LOADED SUCCESSFULLY</p>';
} catch (Throwable $e) {
    echo '<h3 style="color:red;">ERROR FOUND</h3>';

    echo '<pre>';
    echo htmlspecialchars(
        get_class($e) . ': ' . $e->getMessage() .
        "\nFile: " . $e->getFile() .
        "\nLine: " . $e->getLine(),
        ENT_QUOTES,
        'UTF-8'
    );
    echo '</pre>';
}