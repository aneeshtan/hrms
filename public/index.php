<?php

use App\Demo\HrmsDemoRequest;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// The HRMS demo lives under /demo/HRMS on any address (App\Demo\HrmsDemo): the rest of the address is routed as if
// the app were installed in that folder, and the request is marked so the demo's own database and brand are used.
if (preg_match('#^/demo/hrms(?=[/?]|$)#i', (string) ($_SERVER['REQUEST_URI'] ?? ''), $hrmsDemo) === 1) {
    // The bare address has no path of its own to route: send it to the demo's front page.
    if (preg_match('#^/demo/hrms(\?.*)?$#i', (string) $_SERVER['REQUEST_URI'], $hrmsDemoBare) === 1) {
        header('Location: '.$hrmsDemo[0].'/'.($hrmsDemoBare[1] ?? ''), true, 302);

        exit;
    }

    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $hrmsDemo[0].'/index.php';
    $_SERVER['HRMS_DEMO'] = '1';
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(isset($_SERVER['HRMS_DEMO']) ? HrmsDemoRequest::capture() : Request::capture());
