<?php

ini_set('display_errors', '1');
ini_set('log_errors', '1');
ini_set('error_log', 'C:/xampp85/php/logs/php_error_log');

error_reporting(E_ALL);

echo '<h2>PHP ERROR LOG TEST</h2>';

echo '<p>PHP Version: ' . PHP_VERSION . '</p>';

echo '<p>Configured Error Log: ';
var_dump(ini_get('error_log'));
echo '</p>';

$message = 'MCDONALDS PHP LOGGING TEST - DECEMBER 13';

error_log($message);

echo '<h3>Logging test executed.</h3>';

?>