<?php

declare(strict_types=1);

$db_host = 'localhost';
$db_user = 'root';
$db_pass = '';
$db_name = 'sauna_manager';

// Create connection
$mysqli = new mysqli($db_host, $db_user, $db_pass, $db_name);

// Check connection
if ($mysqli->connect_errno) {
    http_response_code(500);
    die('Database connection failed: ' . $mysqli->connect_error);
}

// Set charset for security and emojis
$mysqli->set_charset('utf8mb4');

/*
|--------------------------------------------------------------------------
| OPTIONAL: STRICT MODE (recommended)
|--------------------------------------------------------------------------
*/
$mysqli->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");

// Return $mysqli for use in other files
