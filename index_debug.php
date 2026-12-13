
<?php

error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('log_errors', '1');
ini_set('error_log', 'C:/xampp85/php/logs/php_error_log');

$logFile = 'C:/xampp85/php/logs/index_debug_log.txt';

file_put_contents(
    $logFile,
    "\n\n========== INDEX DEBUG START: " . date('Y-m-d H:i:s') . " ==========\n",
    FILE_APPEND
);

register_shutdown_function(function () use ($logFile) {
    $error = error_get_last();

    file_put_contents(
        $logFile,
        "SHUTDOWN REACHED\n" .
        "LAST ERROR: " . print_r($error, true) . "\n",
        FILE_APPEND
    );
});

echo "<h2>INDEX DEBUG STARTED</h2>";
echo "<p>Attempting to load the original index.php...</p>";

file_put_contents(
    $logFile,
    "BEFORE INCLUDING INDEX.PHP\n",
    FILE_APPEND
);

require __DIR__ . '/index.php';

file_put_contents(
    $logFile,
    "AFTER INCLUDING INDEX.PHP\n",
    FILE_APPEND
);

echo "<h2>INDEX DEBUG FINISHED</h2>";

?>
