<?php
/**
 * announcement-action.php  (project root, next to portal.php)
 * POST-only endpoint for Announcements & News management.
 * Lives outside the view fragment because redirects need headers that portal.php has already sent.
 */
require_once __DIR__ . '/auth/guard.php';   // starts the session and redirects guests to login
require_once __DIR__ . '/controllers/AnnouncementAdminController.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: portal.php?page=announcement-and-news');
    exit;
}

(new AnnouncementAdminController())->handlePost($_POST, $_FILES);