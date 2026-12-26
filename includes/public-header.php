<?php
/**
 * includes/public-header.php
 * Opening of every public inner page: <head>, the landing page header and the page wrapper.
 * Expects $pageTitle (string) and $activePage (string) from site.php.
 */
require_once __DIR__ . '/public-helpers.php';
$pageTitle  = $pageTitle ?? 'Supreme Student Council';
$activePage = $activePage ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= ssc_e($pageTitle) ?> | Supreme Student Council | Bestlink College of the Philippines – Bulacan Campus</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/public.css">
    <link rel="icon" href="assets/img/bcp-logo.png" type="image/png">
</head>
<body>
<div class="lp" id="top">

    <header class="lp-header" id="lp-header">
        <div class="lp-container lp-nav">
            <a class="lp-brand lp-brand--nav" href="index.php#home">
                <span class="lp-brand__logo">
                    <span class="lp-brand__fallback">SSC</span>
                    <img src="assets/img/bcp-logo.png" alt="Bestlink College of the Philippines logo" onerror="this.remove()">
                </span>
                <span class="lp-brand__text">
                    <span class="lp-brand__name">Bestlink College of the Philippines – Bulacan Campus</span>
                    <span class="lp-brand__org">Supreme Student Council (SSC)</span>
                </span>
            </a>

            <button class="lp-nav__toggle" id="lp-nav-toggle" type="button" aria-label="Toggle navigation" aria-expanded="false" aria-controls="lp-nav-links">
                <span class="lp-nav__icon-menu">
                    <i class="lp-icon fa-solid fa-bars" aria-hidden="true"></i>
                </span>
                <span class="lp-nav__icon-close">
                    <i class="lp-icon fa-solid fa-xmark" aria-hidden="true"></i>
                </span>
            </button>

            <nav class="lp-nav__links" id="lp-nav-links" aria-label="Main navigation">
                <a class="lp-nav__item" href="index.php#home">Home</a>
                <a class="lp-nav__item" href="index.php#about">About</a>
                <a class="lp-nav__item" href="site.php?page=officers"<?= $activePage === 'officers' ? ' aria-current="page"' : '' ?>>Officers</a>
                <a class="lp-nav__item" href="site.php?page=announcements"<?= in_array($activePage, ['announcements', 'announcement'], true) ? ' aria-current="page"' : '' ?>>Announcements</a>
                <a class="lp-nav__item" href="site.php?page=events"<?= in_array($activePage, ['events', 'event'], true) ? ' aria-current="page"' : '' ?>>Events</a>
                <a class="lp-nav__item" href="index.php#contact">Contact</a>
                <a class="lp-btn lp-btn--primary lp-nav__login" href="public/login.php">Login</a>
            </nav>
        </div>
    </header>