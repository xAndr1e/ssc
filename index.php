<?php
require_once __DIR__ . '/config/database.php';

$database = new Database();
$database->getConnection()->query('SELECT 1');

echo 'Database connected successfully.';
