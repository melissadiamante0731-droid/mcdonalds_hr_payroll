<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
ini_set('log_errors', '1');
error_reporting(E_ALL);

echo "BEFORE LEAVE PAGE<br>";

require __DIR__ . '/leave.php';

echo "<br>AFTER LEAVE PAGE";