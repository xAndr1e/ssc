<?php
/**
 * SSC Public Landing Page
 * Bestlink College of the Philippines – Bulacan Campus
 *
 * Single file: data and components (as functions) live here.
 * Styles: assets/css/landing.css (all classes prefixed "lp-", page wrapped in .lp).
 * Replace the sample arrays below with database queries when ready.
 */

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */
function lp_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function lp_fmt_date($date, $format = 'F j, Y')
{
    return date($format, strtotime($date));
}

function lp_initials($name)
{
    $parts = preg_split('/\s+/', trim($name));
    $first = mb_substr($parts[0] ?? '', 0, 1);
    $last  = mb_substr(end($parts) ?: '', 0, 1);
    return mb_strtoupper($first . $last);
}

/* ------------------------------------------------------------------ */
/* Site data (sample content – swap with DB queries)                   */
/* ------------------------------------------------------------------ */
$site = [
    'school'      => 'Bestlink College of the Philippines',
    'campus'      => 'Bulacan Campus',
    'org'         => 'Supreme Student Council',
    'org_short'   => 'SSC',
    'logo'        => 'assets/img/bcp-logo.png',
    'hero_image'  => 'assets/img/campus.jpg',
    'about_image' => 'assets/img/ssc-about.jpg',
    'login_url'   => 'public/login.php',
    'email'       => 'ssc@bestlink.edu.ph',
    'phone'       => '(044) 000-0000',
    'address'     => 'Bulacan Campus, Bulacan, Philippines',
];

$nav = [
    ['label' => 'Home',             'href' => '#home'],
    ['label' => 'About',            'href' => '#about'],
    ['label' => 'Elected Officers', 'href' => '#officers'],
    ['label' => 'Announcements',    'href' => '#announcements'],
];

$officers = [
    ['name' => 'Juan Dela Cruz',  'position' => 'President',                'photo' => 'assets/img/officers/president.jpg'],
    ['name' => 'Maria Santos',    'position' => 'Vice President',           'photo' => 'assets/img/officers/vice-president.jpg'],
    ['name' => 'Angela Reyes',    'position' => 'Secretary',                'photo' => 'assets/img/officers/secretary.jpg'],
    ['name' => 'Mark Villanueva', 'position' => 'Treasurer',                'photo' => 'assets/img/officers/treasurer.jpg'],
    ['name' => 'Katrina Mendoza', 'position' => 'Auditor',                  'photo' => 'assets/img/officers/auditor.jpg'],
    ['name' => 'Paolo Bautista',  'position' => 'Public Relations Officer', 'photo' => 'assets/img/officers/pro.jpg'],
    ['name' => 'Camille Navarro', 'position' => 'Representative, 1st Year', 'photo' => 'assets/img/officers/rep-1.jpg'],
    ['name' => 'Gabriel Ramos',   'position' => 'Representative, 2nd Year', 'photo' => 'assets/img/officers/rep-2.jpg'],
];

$announcements = [
    [
        'title' => 'Second Semester Student Council Assembly',
        'text'  => 'All students are invited to the general assembly where the SSC will present the term plan and open the floor for questions.',
        'date'  => '2026-11-05',
        'image' => 'assets/img/announcements/assembly.jpg',
        'href'  => '#',
    ],
    [
        'title' => 'Student ID Validation Schedule',
        'text'  => 'ID validation runs at the SSC office. Bring your registration form and your current ID.',
        'date'  => '2026-11-03',
        'image' => 'assets/img/announcements/id-validation.jpg',
        'href'  => '#',
    ],
    [
        'title' => 'Call for Volunteers: Campus Clean-Up Drive',
        'text'  => 'Sign up with your section representative to join the campus clean-up and earn community service hours.',
        'date'  => '2026-10-29',
        'image' => 'assets/img/announcements/cleanup.jpg',
        'href'  => '#',
    ],
];

$events = [
    [
        'title'    => 'Intramurals Opening Ceremony',
        'date'     => '2026-11-24',
        'location' => 'Campus Quadrangle',
        'text'     => 'Departments parade and compete in the opening program of this year’s intramurals.',
        'image'    => 'assets/img/events/intramurals.jpg',
        'href'     => '#',
    ],
    [
        'title'    => 'Leadership Training Workshop',
        'date'     => '2026-12-02',
        'location' => 'Function Hall, Main Building',
        'text'     => 'A half-day workshop for student leaders on planning, budgeting, and running organization events.',
        'image'    => 'assets/img/events/workshop.jpg',
        'href'     => '#',
    ],
    [
        'title'    => 'Christmas Celebration and Gift Giving',
        'date'     => '2026-12-18',
        'location' => 'Covered Court',
        'text'     => 'Join the student body for the year-end program, games, and outreach gift giving.',
        'image'    => 'assets/img/events/christmas.jpg',
        'href'     => '#',
    ],
];

$quick_access = [
    ['icon' => 'users',    'label' => 'Officer Directory',               'href' => '#officers'],
    ['icon' => 'news',     'label' => 'Announcements and News',          'href' => '#announcements'],
    ['icon' => 'calendar', 'label' => 'Events and Activities',           'href' => '#events'],
    ['icon' => 'file',     'label' => 'Official SSC Documents',          'href' => '#'],
    ['icon' => 'vote',     'label' => 'Online Voting',                   'href' => '#'],
    ['icon' => 'permit',   'label' => 'Activity Permit Requests',        'href' => '#'],
    ['icon' => 'chat',     'label' => 'Student Concerns and Grievances', 'href' => '#'],
    ['icon' => 'survey',   'label' => 'Surveys and Feedback',            'href' => '#'],
];

$socials = [
    ['label' => 'Facebook',  'href' => '#', 'icon' => 'facebook'],
    ['label' => 'Instagram', 'href' => '#', 'icon' => 'instagram'],
    ['label' => 'YouTube',   'href' => '#', 'icon' => 'youtube'],
];

/* ------------------------------------------------------------------ */
/* Components (all in this file)                                       */
/* ------------------------------------------------------------------ */
function lp_icon($name, $size = 24)
{
    $paths = [
        'users'    => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'news'     => '<path d="M4 4h12a2 2 0 0 1 2 2v14H6a2 2 0 0 1-2-2z"/><path d="M18 8h2v10a2 2 0 0 1-2 2"/><path d="M8 8h6M8 12h6M8 16h4"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'file'     => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/>',
        'vote'     => '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h8"/>',
        'permit'   => '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 14l2 2 4-4"/>',
        'chat'     => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'survey'   => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
        'pin'      => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>',
        'mail'     => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 6L2 7"/>',
        'phone'    => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>',
        'image'    => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/>',
        'menu'     => '<path d="M3 6h18M3 12h18M3 18h18"/>',
        'close'    => '<path d="M18 6L6 18M6 6l12 12"/>',
        'facebook' => '<path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/>',
        'instagram'=> '<rect x="2" y="2" width="20" height="20" rx="5"/><circle cx="12" cy="12" r="4"/><path d="M17.5 6.5h.01"/>',
        'youtube'  => '<path d="M22.5 6.4a2.8 2.8 0 0 0-2-2C18.8 4 12 4 12 4s-6.8 0-8.5.4a2.8 2.8 0 0 0-2 2C1 8.1 1 12 1 12s0 3.9.5 5.6a2.8 2.8 0 0 0 2 2C5.2 20 12 20 12 20s6.8 0 8.5-.4a2.8 2.8 0 0 0 2-2c.5-1.7.5-5.6.5-5.6s0-3.9-.5-5.6z"/><path d="M10 15l5-3-5-3z"/>',
    ];
    return '<svg class="lp-icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

/** Image with a placeholder behind it (if the image fails to load, the placeholder stays visible). */
function lp_media($src, $alt, $modifier = '', $placeholder = '')
{
    $ph = $placeholder !== '' ? '<span class="lp-media__ph-text">' . lp_e($placeholder) . '</span>' : lp_icon('image', 32);
    return '<div class="lp-media ' . lp_e($modifier) . '"><span class="lp-media__ph">' . $ph . '</span>'
         . '<img class="lp-media__img" src="' . lp_e($src) . '" alt="' . lp_e($alt) . '" loading="lazy" onerror="this.remove()"></div>';
}

function lp_section_head($title, $subtitle, $link_label = '', $link_href = '#')
{
    ob_start(); ?>
    <div class="lp-head">
        <div class="lp-head__body">
            <h2 class="lp-head__title"><?= lp_e($title) ?></h2>
            <p class="lp-head__desc"><?= lp_e($subtitle) ?></p>
        </div>
        <?php if ($link_label): ?>
            <a class="lp-link" href="<?= lp_e($link_href) ?>"><?= lp_e($link_label) ?></a>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

function lp_officer_card($o)
{
    ob_start(); ?>
    <article class="lp-card lp-officer">
        <?= lp_media($o['photo'], $o['name'], 'lp-media--portrait', lp_initials($o['name'])) ?>
        <div class="lp-officer__body">
            <h3 class="lp-officer__name"><?= lp_e($o['name']) ?></h3>
            <p class="lp-officer__role"><?= lp_e($o['position']) ?></p>
        </div>
    </article>
    <?php
    return ob_get_clean();
}

function lp_announcement_card($a)
{
    ob_start(); ?>
    <article class="lp-card lp-post">
        <?= lp_media($a['image'], $a['title'], 'lp-media--wide') ?>
        <div class="lp-post__body">
            <time class="lp-post__date" datetime="<?= lp_e($a['date']) ?>"><?= lp_e(lp_fmt_date($a['date'])) ?></time>
            <h3 class="lp-post__title"><?= lp_e($a['title']) ?></h3>
            <p class="lp-post__text"><?= lp_e($a['text']) ?></p>
            <a class="lp-link lp-post__more" href="<?= lp_e($a['href']) ?>">Read more</a>
        </div>
    </article>
    <?php
    return ob_get_clean();
}

function lp_event_card($ev)
{
    ob_start(); ?>
    <article class="lp-card lp-post">
        <?= lp_media($ev['image'], $ev['title'], 'lp-media--wide') ?>
        <div class="lp-post__body">
            <h3 class="lp-post__title"><?= lp_e($ev['title']) ?></h3>
            <ul class="lp-meta">
                <li class="lp-meta__item"><?= lp_icon('calendar', 18) ?><time datetime="<?= lp_e($ev['date']) ?>"><?= lp_e(lp_fmt_date($ev['date'], 'l, F j, Y')) ?></time></li>
                <li class="lp-meta__item"><?= lp_icon('pin', 18) ?><span><?= lp_e($ev['location']) ?></span></li>
            </ul>
            <p class="lp-post__text"><?= lp_e($ev['text']) ?></p>
            <a class="lp-link lp-post__more" href="<?= lp_e($ev['href']) ?>">View details</a>
        </div>
    </article>
    <?php
    return ob_get_clean();
}

function lp_quick_card($q)
{
    ob_start(); ?>
    <a class="lp-card lp-quick" href="<?= lp_e($q['href']) ?>">
        <span class="lp-quick__icon"><?= lp_icon($q['icon'], 26) ?></span>
        <span class="lp-quick__label"><?= lp_e($q['label']) ?></span>
    </a>
    <?php
    return ob_get_clean();
}

function lp_brand($site, $variant = 'nav')
{
    ob_start(); ?>
    <a class="lp-brand lp-brand--<?= lp_e($variant) ?>" href="#home">
        <span class="lp-brand__logo">
            <span class="lp-brand__fallback"><?= lp_e($site['org_short']) ?></span>
            <img src="<?= lp_e($site['logo']) ?>" alt="<?= lp_e($site['school']) ?> logo" onerror="this.remove()">
        </span>
        <span class="lp-brand__text">
            <span class="lp-brand__name"><?= lp_e($site['school']) ?> – <?= lp_e($site['campus']) ?></span>
            <span class="lp-brand__org"><?= lp_e($site['org']) ?> (<?= lp_e($site['org_short']) ?>)</span>
        </span>
    </a>
    <?php
    return ob_get_clean();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= lp_e($site['org']) ?> | <?= lp_e($site['school']) ?> – <?= lp_e($site['campus']) ?></title>
    <meta name="description" content="Official website of the <?= lp_e($site['org']) ?> of <?= lp_e($site['school']) ?> – <?= lp_e($site['campus']) ?>.">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/style.css">
    <link rel="icon" href="../assets/bcp-logo.png" type="image/png">
    <!-- Styles: assets/css/landing.css (loaded from the stylesheet already linked in your header) -->
</head>
<body>
<div class="lp" id="top">

    <!-- ============================ Navigation ============================ -->
    <header class="lp-header" id="lp-header">
        <div class="lp-container lp-nav">
            <?= lp_brand($site, 'nav') ?>

            <button class="lp-nav__toggle" id="lp-nav-toggle" type="button" aria-label="Toggle navigation" aria-expanded="false" aria-controls="lp-nav-links">
                <span class="lp-nav__icon-menu"><?= lp_icon('menu', 26) ?></span>
                <span class="lp-nav__icon-close"><?= lp_icon('close', 26) ?></span>
            </button>

            <nav class="lp-nav__links" id="lp-nav-links" aria-label="Main navigation">
                <?php foreach ($nav as $item): ?>
                    <a class="lp-nav__item" href="<?= lp_e($item['href']) ?>"><?= lp_e($item['label']) ?></a>
                <?php endforeach; ?>
                <a class="lp-btn lp-btn--primary lp-nav__login" href="<?= lp_e($site['login_url']) ?>">Login</a>
            </nav>
        </div>
    </header>

    <main>

        <!-- ============================== Hero ============================== -->
        <section class="lp-hero" id="home">
            <img class="lp-hero__bg" src="<?= lp_e($site['hero_image']) ?>" alt="" onerror="this.remove()">
            <div class="lp-hero__overlay"></div>
            <div class="lp-container">
                <div class="lp-hero__content">
                    <p class="lp-hero__campus"><?= lp_e($site['school']) ?> – <?= lp_e($site['campus']) ?></p>
                    <h1 class="lp-hero__title">Supreme Student Council System</h1>
                    <p class="lp-hero__tagline">“United for a stronger, more engaged, and empowered student community.”</p>
                    <div class="lp-hero__actions">
                        <a class="lp-btn lp-btn--light" href="#officers">View Elected Officers</a>
                        <a class="lp-btn lp-btn--soft" href="#announcements">Latest Announcements</a>
                    </div>
                </div>
            </div>
        </section>

        <!-- ============================== About ============================= -->
        <section class="lp-section lp-section--alt" id="about">
            <div class="lp-container lp-about">
                <div>
                    <h2 class="lp-about__title">About the Supreme Student Council</h2>
                    <p class="lp-about__lead">
                        The Supreme Student Council is the highest governing body of the student community at
                        <?= lp_e($site['school']) ?> – <?= lp_e($site['campus']) ?>. Elected by the students, it
                        represents their voice, supports their welfare, and organizes activities that build a
                        stronger campus community.
                    </p>
                    <div class="lp-about__points">
                        <div class="lp-point">
                            <h3 class="lp-point__title">Our Mission</h3>
                            <p class="lp-point__text">To serve and represent every student through transparent leadership, responsive programs, and open communication with the school community.</p>
                        </div>
                        <div class="lp-point">
                            <h3 class="lp-point__title">Our Vision</h3>
                            <p class="lp-point__text">A united, engaged, and empowered student body that grows into responsible leaders and active citizens.</p>
                        </div>
                    </div>
                    <a class="lp-link" href="#">Learn more</a>
                </div>
                <?= lp_media($site['about_image'], 'Supreme Student Council members', 'lp-media--about') ?>
            </div>
        </section>

        <!-- ============================ Officers ============================ -->
        <section class="lp-section" id="officers">
            <div class="lp-container">
                <?= lp_section_head(
                    'Elected Officers',
                    'Meet the students you elected to represent you this school year.',
                    'View full directory',
                    '#'
                ) ?>
                <div class="lp-grid lp-grid--officers">
                    <?php foreach ($officers as $o) { echo lp_officer_card($o); } ?>
                </div>
            </div>
        </section>

        <!-- ========================== Announcements ========================= -->
        <section class="lp-section lp-section--alt" id="announcements">
            <div class="lp-container">
                <?= lp_section_head(
                    'Latest Announcements',
                    'Official updates and notices from the Supreme Student Council.',
                    'View all announcements',
                    '#'
                ) ?>
                <div class="lp-grid lp-grid--posts">
                    <?php foreach ($announcements as $a) { echo lp_announcement_card($a); } ?>
                </div>
            </div>
        </section>

        <!-- ============================== Events ============================ -->
        <section class="lp-section" id="events">
            <div class="lp-container">
                <?= lp_section_head(
                    'Upcoming Events and Activities',
                    'Activities organized or supported by the SSC. Mark your calendar and join in.',
                    'View all events',
                    '#'
                ) ?>
                <div class="lp-grid lp-grid--posts">
                    <?php foreach ($events as $ev) { echo lp_event_card($ev); } ?>
                </div>
            </div>
        </section>

        <!-- ============================ Quick Access ======================== -->
        <section class="lp-section lp-section--alt" id="quick-access">
            <div class="lp-container">
                <?= lp_section_head(
                    'Quick Access',
                    'Find the SSC services you use most, all in one place.'
                ) ?>
                <div class="lp-grid lp-grid--quick">
                    <?php foreach ($quick_access as $q) { echo lp_quick_card($q); } ?>
                </div>
            </div>
        </section>

    </main>

    <!-- ============================== Footer ============================== -->
    <footer class="lp-footer" id="contact">
        <div class="lp-container lp-footer__grid">
            <div>
                <?= lp_brand($site, 'footer') ?>
                <p class="lp-footer__about">
                    The official student government of <?= lp_e($site['school']) ?> – <?= lp_e($site['campus']) ?>,
                    serving and representing the entire student community.
                </p>
                <div class="lp-footer__socials">
                    <?php foreach ($socials as $s): ?>
                        <a class="lp-social" href="<?= lp_e($s['href']) ?>" aria-label="<?= lp_e($s['label']) ?>" target="_blank" rel="noopener"><?= lp_icon($s['icon'], 20) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>

            <div>
                <h3 class="lp-footer__title">Navigation</h3>
                <ul class="lp-footer__links">
                    <?php foreach ($nav as $item): ?>
                        <li><a class="lp-footer__link" href="<?= lp_e($item['href']) ?>"><?= lp_e($item['label']) ?></a></li>
                    <?php endforeach; ?>
                    <li><a class="lp-footer__link" href="#events">Events</a></li>
                    <li><a class="lp-footer__link" href="<?= lp_e($site['login_url']) ?>">Login</a></li>
                </ul>
            </div>

            <div>
                <h3 class="lp-footer__title">Contact us</h3>
                <ul class="lp-footer__contact">
                    <li class="lp-footer__contact-item"><?= lp_icon('pin', 20) ?><span><?= lp_e($site['address']) ?></span></li>
                    <li class="lp-footer__contact-item"><?= lp_icon('mail', 20) ?><a class="lp-footer__mail" href="mailto:<?= lp_e($site['email']) ?>"><?= lp_e($site['email']) ?></a></li>
                    <li class="lp-footer__contact-item"><?= lp_icon('phone', 20) ?><span><?= lp_e($site['phone']) ?></span></li>
                </ul>
            </div>
        </div>

        <div class="lp-footer__bottom">
            <div class="lp-container lp-footer__bottom-inner">
                <span>&copy; <?= date('Y') ?> <?= lp_e($site['org']) ?>, <?= lp_e($site['school']) ?> – <?= lp_e($site['campus']) ?>. All rights reserved.</span>
                <a class="lp-footer__top" href="#top">Back to top</a>
            </div>
        </div>
    </footer>

</div>

<script>
    (function () {
        var root   = document.querySelector('.lp');
        var header = document.getElementById('lp-header');
        var toggle = document.getElementById('lp-nav-toggle');
        var links  = document.getElementById('lp-nav-links');
        var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        function setOpen(open) {
            header.classList.toggle('lp-header--open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        toggle.addEventListener('click', function () {
            setOpen(!header.classList.contains('lp-header--open'));
        });

        links.addEventListener('click', function (ev) {
            if (ev.target.closest('a')) setOpen(false);
        });

        window.addEventListener('resize', function () {
            if (window.innerWidth > 960) setOpen(false);
        });

        /* Smooth in-page scrolling, scoped to this page only */
        root.addEventListener('click', function (ev) {
            var a = ev.target.closest('a[href^="#"]');
            if (!a || a.getAttribute('href') === '#') return;
            var target = document.querySelector(a.getAttribute('href'));
            if (!target) return;
            ev.preventDefault();
            target.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
        });
    })();
</script>
</body>
</html>