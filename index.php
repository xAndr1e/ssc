<?php
// Front controller (project root)
define('ROOT_PATH', __DIR__);
define('APP_PATH', ROOT_PATH . '/app');
define('PUBLIC_PATH', ROOT_PATH . '/public'); // filesystem path, used for file_exists checks
define('BASE_URL', rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/'));
define('ASSET_URL', BASE_URL . '/public/assets'); // browser URL to the assets folder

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