<?php
/**
 * SSC Public Landing Page
 * Bestlink College of the Philippines – Bulacan Campus
 *
 * Plain markup: school info is written directly in the HTML; icons are Font Awesome (fa-).
 * Styles: css/style.css (classes prefixed "lp-", page wrapped in .lp).
 * Officers, announcements and events come from the database (published, public records only)
 * and fall back to an empty message when there is nothing to show.
 * No login is needed: this page never loads auth/guard.php.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/models/Officer.php';
require_once __DIR__ . '/models/Announcement.php';
require_once __DIR__ . '/models/Event.php';
require_once __DIR__ . '/models/Organization.php';
require_once __DIR__ . '/includes/public-helpers.php';

$landingOfficers      = [];
$landingAnnouncements = [];
$landingEvents        = [];

try {
    $pdo    = (new Database())->getConnection();
    $termId = (new Organization($pdo))->currentTermId();   // active academic term

    $landingOfficers      = array_slice((new Officer($pdo))->published($termId), 0, 8);
    $landingAnnouncements = (new Announcement($pdo))->getLatestPublic(3);

    $upcoming       = (new EventModel($pdo))->listEvents(
        ['public_only' => 1, 'date_filter' => 'current', 'sort' => 'asc'], 1, 3, false   // soonest first
    );
    $landingEvents  = $upcoming['events'];
} catch (Throwable $e) {
    error_log('SSC landing: ' . $e->getMessage());   // visitors just see the empty messages
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Supreme Student Council | Bestlink College of the Philippines – Bulacan Campus</title>
    <meta name="description" content="Official website of the Supreme Student Council of Bestlink College of the Philippines – Bulacan Campus.">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,600;9..144,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="css/style.css">
    <link rel="icon" href="assets/img/bcp-logo.png" type="image/png">
</head>
<body>
<div class="lp" id="top">

    <!-- ============================ Navigation ============================ -->
    <header class="lp-header" id="lp-header">
        <div class="lp-container lp-nav">
            <a class="lp-brand lp-brand--nav" href="#home">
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
                <a class="lp-nav__item" href="#home">Home</a>
                <a class="lp-nav__item" href="#about">About</a>
                <a class="lp-nav__item" href="#officers">Officers</a>
                <a class="lp-nav__item" href="#announcements">Announcements</a>
                <a class="lp-nav__item" href="#events">Events</a>
                <a class="lp-nav__item" href="#contact">Contact</a>
                <a class="lp-btn lp-btn--primary lp-nav__login" href="public/login.php">Login</a>
            </nav>
        </div>
    </header>

    <main>

        <!-- ============================== Hero ============================== -->
        <section class="lp-hero" id="home">
            <img class="lp-hero__bg" src="assets/img/campus.jpg" alt="" onerror="this.remove()">
            <div class="lp-hero__overlay"></div>
            <div class="lp-container">
                <div class="lp-hero__content">
                    <p class="lp-hero__campus">Bestlink College of the Philippines – Bulacan Campus</p>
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
                        Bestlink College of the Philippines – Bulacan Campus. Elected by the students, it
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

                <div class="lp-media lp-media--about">
                    <span class="lp-media__ph">
                        <i class="lp-icon fa-regular fa-image" aria-hidden="true"></i>
                    </span>
                    <img class="lp-media__img" src="assets/img/ssc-about.jpg" alt="Supreme Student Council members" loading="lazy" onerror="this.remove()">
                </div>
            </div>
        </section>

        <!-- Elected Officers -->
        <section class="lp-section" id="officers">
            <div class="lp-container">
                <div class="lp-head">
                    <div class="lp-head__body">
                        <h2 class="lp-head__title">Elected Officers</h2>
                        <p class="lp-head__desc">Meet the students you elected to represent you this school year.</p>
                    </div>
                    <a class="lp-link" href="site.php?page=officers">View all officers</a>
                </div>

                <?php if ($landingOfficers): ?>
                    <div class="lp-grid lp-grid--officers">
                        <?php foreach ($landingOfficers as $o): ?>
                            <?php $photo = ssc_public_image($o['photo_path'] ?? null); ?>
                            <article class="lp-card lp-officer">
                                <div class="lp-media lp-media--portrait">
                                    <span class="lp-media__ph">
                                        <span class="lp-media__ph-text"><?= ssc_e(ssc_initials($o['full_name'])) ?></span>
                                    </span>
                                    <?php if ($photo): ?>
                                        <img class="lp-media__img" src="<?= ssc_e($photo) ?>" alt="Photo of <?= ssc_e($o['full_name']) ?>" loading="lazy" onerror="this.remove()">
                                    <?php endif; ?>
                                </div>
                                <div class="lp-officer__body">
                                    <h3 class="lp-officer__name"><?= ssc_e($o['full_name']) ?></h3>
                                    <p class="lp-officer__role"><?= ssc_e($o['position_name']) ?></p>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="lp-empty">
                        <i class="lp-icon lp-empty__icon fa-solid fa-users" aria-hidden="true"></i>
                        <p class="lp-empty__text">There are no officers to display.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- Latest Announcements -->
        <section class="lp-section lp-section--alt" id="announcements">
            <div class="lp-container">
                <div class="lp-head">
                    <div class="lp-head__body">
                        <h2 class="lp-head__title">Latest Announcements</h2>
                        <p class="lp-head__desc">Official updates and notices from the Supreme Student Council.</p>
                    </div>
                    <a class="lp-link" href="site.php?page=announcements">View all announcements</a>
                </div>

                <?php if ($landingAnnouncements): ?>
                    <div class="lp-grid lp-grid--posts">
                        <?php foreach ($landingAnnouncements as $a): ?>
                            <?php $cover = ssc_public_image($a['cover_image'] ?? null); ?>
                            <article class="lp-card lp-post">
                                <div class="lp-media lp-media--wide">
                                    <span class="lp-media__ph">
                                        <i class="lp-icon fa-regular fa-image" aria-hidden="true"></i>
                                    </span>
                                    <?php if ($cover): ?>
                                        <img class="lp-media__img" src="<?= ssc_e($cover) ?>" alt="" loading="lazy" onerror="this.remove()">
                                    <?php endif; ?>
                                </div>
                                <div class="lp-post__body">
                                    <span class="lp-post__date">
                                        <?= ssc_e(ssc_date($a['display_date'])) ?> &middot; <?= ssc_e($a['category_name']) ?>
                                    </span>
                                    <h3 class="lp-post__title"><?= ssc_e($a['title']) ?></h3>
                                    <p class="lp-post__text"><?= ssc_e(ssc_excerpt($a['summary'], 160)) ?></p>
                                    <a class="lp-link lp-post__more" href="site.php?page=announcement&amp;slug=<?= rawurlencode($a['slug']) ?>">Read more</a>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="lp-empty">
                        <i class="lp-icon lp-empty__icon fa-solid fa-newspaper" aria-hidden="true"></i>
                        <p class="lp-empty__text">There are no announcements to display.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- Upcoming Events and Activities -->
        <section class="lp-section" id="events">
            <div class="lp-container">
                <div class="lp-head">
                    <div class="lp-head__body">
                        <h2 class="lp-head__title">Upcoming Events and Activities</h2>
                        <p class="lp-head__desc">Activities organized or supported by the SSC. Mark your calendar and join in.</p>
                    </div>
                    <a class="lp-link" href="site.php?page=events">View all events</a>
                </div>

                <?php if ($landingEvents): ?>
                    <div class="lp-grid lp-grid--posts">
                        <?php foreach ($landingEvents as $ev): ?>
                            <?php $poster = ssc_public_image($ev['poster_path'] ?? null); ?>
                            <article class="lp-card lp-post">
                                <div class="lp-media lp-media--wide">
                                    <span class="lp-media__ph">
                                        <i class="lp-icon fa-regular fa-image" aria-hidden="true"></i>
                                    </span>
                                    <?php if ($poster): ?>
                                        <img class="lp-media__img" src="<?= ssc_e($poster) ?>" alt="" loading="lazy" onerror="this.remove()">
                                    <?php endif; ?>
                                </div>
                                <div class="lp-post__body">
                                    <span class="lp-post__date"><?= ssc_e($ev['category_name'] ?? 'Event') ?></span>
                                    <h3 class="lp-post__title"><?= ssc_e($ev['event_title']) ?></h3>
                                    <ul class="lp-meta">
                                        <li class="lp-meta__item">
                                            <i class="lp-icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                                            <span><?= ssc_e(ssc_event_when($ev)) ?></span>
                                        </li>
                                        <li class="lp-meta__item">
                                            <i class="lp-icon fa-solid fa-location-dot" aria-hidden="true"></i>
                                            <span><?= ssc_e($ev['venue']) ?></span>
                                        </li>
                                    </ul>
                                    <p class="lp-post__text"><?= ssc_e(ssc_excerpt($ev['event_description'], 140)) ?></p>
                                    <a class="lp-link lp-post__more" href="site.php?page=event&amp;id=<?= (int) $ev['event_id'] ?>">View details</a>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="lp-empty">
                        <i class="lp-icon lp-empty__icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                        <p class="lp-empty__text">There are no events to display.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- ============================ Quick Access ======================== -->
        <section class="lp-section lp-section--alt" id="quick-access">
            <div class="lp-container">
                <div class="lp-head">
                    <div class="lp-head__body">
                        <h2 class="lp-head__title">Quick Access</h2>
                        <p class="lp-head__desc">Find the SSC services you use most, all in one place.</p>
                    </div>
                </div>

                <div class="lp-grid lp-grid--quick">

                    <a class="lp-card lp-quick" href="site.php?page=officers">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-users" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Officer Directory</span>
                    </a>

                    <a class="lp-card lp-quick" href="site.php?page=announcements">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-newspaper" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Announcements and News</span>
                    </a>

                    <a class="lp-card lp-quick" href="site.php?page=events">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Events and Activities</span>
                    </a>

                    <a class="lp-card lp-quick" href="site.php?page=documents">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-file-lines" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Official SSC Documents</span>
                    </a>

                    <a class="lp-card lp-quick" href="site.php?page=elections">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-check-to-slot" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Online Voting</span>
                    </a>

                    <a class="lp-card lp-quick" href="site.php?page=permits">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-clipboard-check" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Activity Permit Requests</span>
                    </a>

                    <a class="lp-card lp-quick" href="site.php?page=concerns">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-comments" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Student Concerns and Grievances</span>
                    </a>

                    <a class="lp-card lp-quick" href="site.php?page=surveys">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-chart-line" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Surveys and Feedback</span>
                    </a>

                </div>
            </div>
        </section>

    </main>

    <!-- ============================== Footer ============================== -->
    <footer class="lp-footer" id="contact">
        <div class="lp-container lp-footer__grid">
            <div>
                <a class="lp-brand lp-brand--footer" href="#home">
                    <span class="lp-brand__logo">
                        <span class="lp-brand__fallback">SSC</span>
                        <img src="assets/img/bcp-logo.png" alt="Bestlink College of the Philippines logo" onerror="this.remove()">
                    </span>
                    <span class="lp-brand__text">
                        <span class="lp-brand__name">Bestlink College of the Philippines – Bulacan Campus</span>
                        <span class="lp-brand__org">Supreme Student Council (SSC)</span>
                    </span>
                </a>
                <p class="lp-footer__about">
                    The official student government of Bestlink College of the Philippines – Bulacan Campus,
                    serving and representing the entire student community.
                </p>
                <div class="lp-footer__socials">
                    <a class="lp-social" href="#" aria-label="Facebook" target="_blank" rel="noopener">
                        <i class="lp-icon fa-brands fa-facebook-f" aria-hidden="true"></i>
                    </a>
                    <a class="lp-social" href="#" aria-label="Instagram" target="_blank" rel="noopener">
                        <i class="lp-icon fa-brands fa-instagram" aria-hidden="true"></i>
                    </a>
                    <a class="lp-social" href="#" aria-label="YouTube" target="_blank" rel="noopener">
                        <i class="lp-icon fa-brands fa-youtube" aria-hidden="true"></i>
                    </a>
                </div>
            </div>

            <div>
                <h3 class="lp-footer__title">Navigation</h3>
                <ul class="lp-footer__links">
                    <li><a class="lp-footer__link" href="#home">Home</a></li>
                    <li><a class="lp-footer__link" href="#about">About</a></li>
                    <li><a class="lp-footer__link" href="#officers">Elected Officers</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=organizations">Organizations</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=documents">Documents</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=elections">Elections</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=permits">Activity Permits</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=concerns">Student Concerns</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=surveys">Surveys</a></li>
                    <li><a class="lp-footer__link" href="#announcements">Announcements</a></li>
                    <li><a class="lp-footer__link" href="#events">Events</a></li>
                    <li><a class="lp-footer__link" href="#quick-access">Quick Access</a></li>
                    <li><a class="lp-footer__link" href="public/login.php">Login</a></li>
                </ul>
            </div>

            <div>
                <h3 class="lp-footer__title">Contact us</h3>
                <ul class="lp-footer__contact">
                    <li class="lp-footer__contact-item">
                        <i class="lp-icon fa-solid fa-location-dot" aria-hidden="true"></i>
                        <span>Bulacan Campus, Bulacan, Philippines</span>
                    </li>
                    <li class="lp-footer__contact-item">
                        <i class="lp-icon fa-solid fa-envelope" aria-hidden="true"></i>
                        <a class="lp-footer__mail" href="mailto:ssc@bestlink.edu.ph">ssc@bestlink.edu.ph</a>
                    </li>
                    <li class="lp-footer__contact-item">
                        <i class="lp-icon fa-solid fa-phone" aria-hidden="true"></i>
                        <span>(044) 000-0000</span>
                    </li>
                </ul>
            </div>
        </div>

        <div class="lp-footer__bottom">
            <div class="lp-container lp-footer__bottom-inner">
                <span>&copy; <?= date('Y') ?> Supreme Student Council, Bestlink College of the Philippines – Bulacan Campus. All rights reserved.</span>
                <a class="lp-footer__top" href="#top">Back to top</a>
            </div>
        </div>
    </footer>

    <script src="js/landing.js" defer></script>
</div>
</body>
</html>