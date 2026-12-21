<?php
declare(strict_types=1);

/**
 * SSC public website pages: site.php?page=officers | organizations | organization&id=N
 * Open to everyone. This file never loads auth/guard.php, and the data it shows
 * comes from controllers/PublicController.php (published / active records only).
 */
require_once __DIR__ . '/controllers/PublicController.php';

$page = isset($_GET['page']) && is_string($_GET['page']) ? $_GET['page'] : '';
if ($page === '') {
    header('Location: index.php');
    exit;
}

$result = (new PublicController())->handle($page);

http_response_code($result['status']);
$pageTitle  = $result['title'];
$activePage = strtolower($page);
$data       = $result['data'];

include __DIR__ . '/includes/public-header.php';
include __DIR__ . '/views/public/' . $result['view'] . '.php';   // view name comes from the controller whitelist
include __DIR__ . '/includes/public-footer.php';