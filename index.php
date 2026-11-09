<?php
/**
 * SSC Public Landing Page
 * Bestlink College of the Philippines – Bulacan Campus
 *
 * Single file: data, components (as functions), CSS, and JS all live here.
 * Replace the sample arrays below with database queries when ready.
 */

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */
function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function fmt_date($date, $format = 'F j, Y')
{
    return date($format, strtotime($date));
}

function initials($name)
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
    'school'     => 'Bestlink College of the Philippines',
    'campus'     => 'Bulacan Campus',
    'org'        => 'Supreme Student Council',
    'org_short'  => 'SSC',
    'logo'       => 'assets/img/bcp-logo.png',
    'hero_image' => 'assets/img/campus.jpg',
    'about_image'=> 'assets/img/ssc-about.jpg',
    'login_url'  => 'public/login.php',
    'email'      => 'ssc@bestlink.edu.ph',
    'phone'      => '(044) 000-0000',
    'address'    => 'Bulacan Campus, Bulacan, Philippines',
];

$nav = [
    ['label' => 'Home',             'href' => '#home'],
    ['label' => 'About',            'href' => '#about'],
    ['label' => 'Elected Officers', 'href' => '#officers'],
    ['label' => 'Announcements',    'href' => '#announcements'],
];

$officers = [
    ['name' => 'Juan Dela Cruz',      'position' => 'President',                'photo' => 'assets/img/officers/president.jpg'],
    ['name' => 'Maria Santos',        'position' => 'Vice President',           'photo' => 'assets/img/officers/vice-president.jpg'],
    ['name' => 'Angela Reyes',        'position' => 'Secretary',                'photo' => 'assets/img/officers/secretary.jpg'],
    ['name' => 'Mark Villanueva',     'position' => 'Treasurer',                'photo' => 'assets/img/officers/treasurer.jpg'],
    ['name' => 'Katrina Mendoza',     'position' => 'Auditor',                  'photo' => 'assets/img/officers/auditor.jpg'],
    ['name' => 'Paolo Bautista',      'position' => 'Public Relations Officer', 'photo' => 'assets/img/officers/pro.jpg'],
    ['name' => 'Camille Navarro',     'position' => 'Representative, 1st Year', 'photo' => 'assets/img/officers/rep-1.jpg'],
    ['name' => 'Gabriel Ramos',       'position' => 'Representative, 2nd Year', 'photo' => 'assets/img/officers/rep-2.jpg'],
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
function icon($name, $size = 24)
{
    $paths = [
        'users'    => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'news'     => '<path d="M4 4h12a2 2 0 0 1 2 2v14H6a2 2 0 0 1-2-2z"/><path d="M18 8h2a0 0 0 0 1 0 0v10a2 2 0 0 1-2 2"/><path d="M8 8h6M8 12h6M8 16h4"/>',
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
    $d = $paths[$name] ?? '';
    return '<svg class="icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

/** Image with a graceful placeholder behind it (removed img => placeholder shows). */
function media($src, $alt, $class = '', $placeholder = '')
{
    $ph = $placeholder !== '' ? '<span class="ph-text">' . e($placeholder) . '</span>' : icon('image', 32);
    return '<div class="media ' . e($class) . '"><span class="ph">' . $ph . '</span>'
         . '<img src="' . e($src) . '" alt="' . e($alt) . '" loading="lazy" onerror="this.remove()"></div>';
}

function section_header($title, $subtitle, $link_label = '', $link_href = '#')
{
    ob_start(); ?>
    <div class="section-head">
        <div class="section-head__text">
            <h2><?= e($title) ?></h2>
            <p><?= e($subtitle) ?></p>
        </div>
        <?php if ($link_label): ?>
            <a class="text-link" href="<?= e($link_href) ?>"><?= e($link_label) ?></a>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

function officer_card($o)
{
    ob_start(); ?>
    <article class="card officer-card">
        <?= media($o['photo'], $o['name'], 'media--portrait', initials($o['name'])) ?>
        <div class="officer-card__body">
            <h3><?= e($o['name']) ?></h3>
            <p><?= e($o['position']) ?></p>
        </div>
    </article>
    <?php
    return ob_get_clean();
}

function announcement_card($a)
{
    ob_start(); ?>
    <article class="card post-card">
        <?= media($a['image'], $a['title'], 'media--wide') ?>
        <div class="post-card__body">
            <time datetime="<?= e($a['date']) ?>"><?= e(fmt_date($a['date'])) ?></time>
            <h3><?= e($a['title']) ?></h3>
            <p><?= e($a['text']) ?></p>
            <a class="text-link" href="<?= e($a['href']) ?>">Read more</a>
        </div>
    </article>
    <?php
    return ob_get_clean();
}

function event_card($ev)
{
    ob_start(); ?>
    <article class="card post-card">
        <?= media($ev['image'], $ev['title'], 'media--wide') ?>
        <div class="post-card__body">
            <h3><?= e($ev['title']) ?></h3>
            <ul class="meta">
                <li><?= icon('calendar', 18) ?><time datetime="<?= e($ev['date']) ?>"><?= e(fmt_date($ev['date'], 'l, F j, Y')) ?></time></li>
                <li><?= icon('pin', 18) ?><span><?= e($ev['location']) ?></span></li>
            </ul>
            <p><?= e($ev['text']) ?></p>
            <a class="text-link" href="<?= e($ev['href']) ?>">View details</a>
        </div>
    </article>
    <?php
    return ob_get_clean();
}

function quick_card($q)
{
    ob_start(); ?>
    <a class="card quick-card" href="<?= e($q['href']) ?>">
        <span class="quick-card__icon"><?= icon($q['icon'], 26) ?></span>
        <span class="quick-card__label"><?= e($q['label']) ?></span>
    </a>
    <?php
    return ob_get_clean();
}

function brand($site, $variant = 'nav')
{
    ob_start(); ?>
    <a class="brand brand--<?= e($variant) ?>" href="#home">
        <span class="brand__logo">
            <span class="brand__fallback"><?= e($site['org_short']) ?></span>
            <img src="<?= e($site['logo']) ?>" alt="<?= e($site['school']) ?> logo" onerror="this.remove()">
        </span>
        <span class="brand__text">
            <strong><?= e($site['school']) ?> – <?= e($site['campus']) ?></strong>
            <span><?= e($site['org']) ?> (<?= e($site['org_short']) ?>)</span>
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
    <title><?= e($site['org']) ?> | <?= e($site['school']) ?> – <?= e($site['campus']) ?></title>
    <meta name="description" content="Official website of the <?= e($site['org']) ?> of <?= e($site['school']) ?> – <?= e($site['campus']) ?>.">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/style.css">
    <link rel="icon" href="assets/bcp-logo.png" type="image/png">
    <!-- Styles: loaded from the stylesheet already linked in your header -->
</head>
<body>

<!-- ============================ Navigation ============================ -->
<header class="site-header" id="top">
    <div class="container nav">
        <?= brand($site, 'nav') ?>

        <button class="nav__toggle" type="button" aria-label="Toggle navigation" aria-expanded="false" aria-controls="nav-links">
            <span class="icon-menu"><?= icon('menu', 26) ?></span>
            <span class="icon-close"><?= icon('close', 26) ?></span>
        </button>

        <nav class="nav__links" id="nav-links" aria-label="Main navigation">
            <?php foreach ($nav as $item): ?>
                <a href="<?= e($item['href']) ?>"><?= e($item['label']) ?></a>
            <?php endforeach; ?>
            <a class="btn btn--primary" href="<?= e($site['login_url']) ?>">Login</a>
        </nav>
    </div>
</header>

<main>

    <!-- ============================== Hero ============================== -->
    <section class="hero" id="home">
        <img class="hero__bg" src="<?= e($site['hero_image']) ?>" alt="" onerror="this.remove()">
        <div class="hero__overlay"></div>
        <div class="container">
            <div class="hero__content">
                <p class="hero__campus"><?= e($site['school']) ?> – <?= e($site['campus']) ?></p>
                <h1>Supreme Student Council System</h1>
                <p class="hero__tagline">“United for a stronger, more engaged, and empowered student community.”</p>
                <div class="hero__actions">
                    <a class="btn btn--light" href="#officers">View Elected Officers</a>
                    <a class="btn btn--soft" href="#announcements">Latest Announcements</a>
                </div>
            </div>
        </div>
    </section>

    <!-- ============================== About ============================= -->
    <section class="section section--surface" id="about">
        <div class="container about">
            <div>
                <h2>About the Supreme Student Council</h2>
                <p class="about__lead">
                    The Supreme Student Council is the highest governing body of the student community at
                    <?= e($site['school']) ?> – <?= e($site['campus']) ?>. Elected by the students, it
                    represents their voice, supports their welfare, and organizes activities that build a
                    stronger campus community.
                </p>
                <div class="about__points">
                    <div class="point">
                        <h3>Our Mission</h3>
                        <p>To serve and represent every student through transparent leadership, responsive programs, and open communication with the school community.</p>
                    </div>
                    <div class="point">
                        <h3>Our Vision</h3>
                        <p>A united, engaged, and empowered student body that grows into responsible leaders and active citizens.</p>
                    </div>
                </div>
                <a class="text-link" href="#">Learn more</a>
            </div>
            <?= media($site['about_image'], 'Supreme Student Council members', 'media--about') ?>
        </div>
    </section>

    <!-- ============================ Officers ============================ -->
    <section class="section" id="officers">
        <div class="container">
            <?= section_header(
                'Elected Officers',
                'Meet the students you elected to represent you this school year.',
                'View full directory',
                '#'
            ) ?>
            <div class="grid grid--officers">
                <?php foreach ($officers as $o) { echo officer_card($o); } ?>
            </div>
        </div>
    </section>

    <!-- ========================== Announcements ========================= -->
    <section class="section section--surface" id="announcements">
        <div class="container">
            <?= section_header(
                'Latest Announcements',
                'Official updates and notices from the Supreme Student Council.',
                'View all announcements',
                '#'
            ) ?>
            <div class="grid grid--posts">
                <?php foreach ($announcements as $a) { echo announcement_card($a); } ?>
            </div>
        </div>
    </section>

    <!-- ============================== Events ============================ -->
    <section class="section" id="events">
        <div class="container">
            <?= section_header(
                'Upcoming Events and Activities',
                'Activities organized or supported by the SSC. Mark your calendar and join in.',
                'View all events',
                '#'
            ) ?>
            <div class="grid grid--posts">
                <?php foreach ($events as $ev) { echo event_card($ev); } ?>
            </div>
        </div>
    </section>

    <!-- ============================ Quick Access ======================== -->
    <section class="section section--surface" id="quick-access">
        <div class="container">
            <?= section_header(
                'Quick Access',
                'Find the SSC services you use most, all in one place.'
            ) ?>
            <div class="grid grid--quick">
                <?php foreach ($quick_access as $q) { echo quick_card($q); } ?>
            </div>
        </div>
    </section>

</main>

<!-- ============================== Footer ============================== -->
<footer class="site-footer" id="contact">
    <div class="container footer__grid">
        <div>
            <?= brand($site, 'footer') ?>
            <p class="footer__about">
                The official student government of <?= e($site['school']) ?> – <?= e($site['campus']) ?>,
                serving and representing the entire student community.
            </p>
            <div class="socials">
                <?php foreach ($socials as $s): ?>
                    <a href="<?= e($s['href']) ?>" aria-label="<?= e($s['label']) ?>" target="_blank" rel="noopener"><?= icon($s['icon'], 20) ?></a>
                <?php endforeach; ?>
            </div>
        </div>

        <div>
            <h3>Navigation</h3>
            <ul class="footer__links">
                <?php foreach ($nav as $item): ?>
                    <li><a href="<?= e($item['href']) ?>"><?= e($item['label']) ?></a></li>
                <?php endforeach; ?>
                <li><a href="#events">Events</a></li>
                <li><a href="<?= e($site['login_url']) ?>">Login</a></li>
            </ul>
        </div>

        <div>
            <h3>Contact us</h3>
            <ul class="footer__contact">
                <li><?= icon('pin', 20) ?><span><?= e($site['address']) ?></span></li>
                <li><?= icon('mail', 20) ?><a href="mailto:<?= e($site['email']) ?>"><?= e($site['email']) ?></a></li>
                <li><?= icon('phone', 20) ?><span><?= e($site['phone']) ?></span></li>
            </ul>
        </div>
    </div>

    <div class="footer__bottom">
        <div class="container">
            <span>&copy; <?= date('Y') ?> <?= e($site['org']) ?>, <?= e($site['school']) ?> – <?= e($site['campus']) ?>. All rights reserved.</span>
            <a href="#top">Back to top</a>
        </div>
    </div>
</footer>

<script>
    (function () {
        var header = document.querySelector('.site-header');
        var toggle = document.querySelector('.nav__toggle');
        var links  = document.getElementById('nav-links');

        function setOpen(open) {
            header.classList.toggle('nav-open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }

        toggle.addEventListener('click', function () {
            setOpen(!header.classList.contains('nav-open'));
        });

        links.addEventListener('click', function (ev) {
            if (ev.target.closest('a')) setOpen(false);
        });

        window.addEventListener('resize', function () {
            if (window.innerWidth > 960) setOpen(false);
        });
    })();
</script>
</body>
</html>