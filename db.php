<?php
// Database credentials are NOT stored in source control.
// They live in db_config.php (same folder), which is listed in .gitignore.
// Copy db_config.example.php to db_config.php and fill in your course-assigned values.
// If someone opens db_config.php in a browser, PHP runs it and prints nothing.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$cfgFile = __DIR__ . '/db_config.php';
if (!is_file($cfgFile)) {
    throw new RuntimeException('Missing db_config.php. Copy db_config.example.php and fill it in.');
}
$cfg = require $cfgFile;

$conn = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
$conn->set_charset('utf8mb4');
