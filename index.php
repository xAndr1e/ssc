<?php
// Front controller
define('APP_PATH', dirname(__DIR__) . '/app');
define('PUBLIC_PATH', __DIR__);
define('BASE_URL', rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/'));

require APP_PATH . '/core/helpers.php';
require APP_PATH . '/core/View.php';
require APP_PATH . '/core/Router.php';

// Load any controller / model / core class on demand
spl_autoload_register(function (string $class): void {
    foreach (['controllers', 'models', 'core'] as $dir) {
        $file = APP_PATH . "/$dir/$class.php";
        if (is_file($file)) { require_once $file; return; }
    }
});

Session::start();

$router = new Router(require APP_PATH . '/config/routes.php');
$router->dispatch($_SERVER['REQUEST_URI']);
