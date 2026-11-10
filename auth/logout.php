<?php
require_once __DIR__ . '../auth/session.php';
require_once __DIR__ . '../config/database.php';
require_once __DIR__ . '../models/User.php';
require_once __DIR__ . '../controllers/LoginController.php';
    
Session::start();

$controller = new LoginController(new User((new Database())->getConnection()));
$controller->logout();