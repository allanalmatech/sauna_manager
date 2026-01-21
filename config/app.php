<?php
// config/app.php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| APP CONFIG
|--------------------------------------------------------------------------
| IMPORTANT:
| - On localhost (XAMPP) if your project URL is:
|     http://localhost/sauna_manager
|   then base_url MUST be:
|     /sauna_manager
|
| - On a live domain if project is at root:
|     https://example.com
|   then base_url should be:
|     ""  (empty string)
|--------------------------------------------------------------------------
*/

$APP = [
    'sauna_name' => 'Sauna Manager',
    'currency'   => 'UGX',
    'timezone'   => 'Africa/Kampala',

    // Change this to match your folder name on localhost.
    // Example: /sauna_manager
    'base_url'   => '/sauna_manager',
];

/*
|--------------------------------------------------------------------------
| ERROR DISPLAY (DEV vs PROD)
|--------------------------------------------------------------------------
| During development you can set display_errors=1 to see errors.
| On production, set display_errors=0 for security.
|--------------------------------------------------------------------------
*/
ini_set('display_errors', '1');   // set to '0' in production
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

// Timezone safety
date_default_timezone_set($APP['timezone']);
// project root = /sauna_manager
$projectRoot = realpath(__DIR__ . '/../'); 

$exePath = $projectRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'open_drawer.exe';

$APP['cash_drawer_exe_path'] = 'C:\\sauna_manager\\bin\\open_drawer.exe';
$APP['cash_drawer_printer_name'] = 'XP-80C';
$APP['cash_drawer_pin'] = 0; // since 0 works for you
