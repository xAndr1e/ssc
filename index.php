<?php
/**
 * SSC Public Landing Page
 * Bestlink College of the Philippines – Bulacan Campus
 *
 * Plain markup: school info is written directly in the HTML; icons are Font Awesome (fa-).
 * Styles: css/style.css (classes prefixed "lp-", page wrapped in .lp).
 * Officers, announcements and events show an empty message until they are connected to their tables.
 */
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
                </div>

                <!-- When connected to the officers table, show the officer cards here and remove the empty message when there are rows -->
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-users" aria-hidden="true"></i>
                    <p class="lp-empty__text">There are no officers to display.</p>
                </div>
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
                </div>

                <!-- When connected to the announcements table, show the announcement cards here and remove the empty message when there are rows -->
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-newspaper" aria-hidden="true"></i>
                    <p class="lp-empty__text">There are no announcements to display.</p>
                </div>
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
                </div>

                <!-- When connected to the events table, show the event cards here and remove the empty message when there are rows -->
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                    <p class="lp-empty__text">There are no events to display.</p>
                </div>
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

                    <a class="lp-card lp-quick" href="#officers">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-users" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Officer Directory</span>
                    </a>

                    <a class="lp-card lp-quick" href="#announcements">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-newspaper" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Announcements and News</span>
                    </a>

                    <a class="lp-card lp-quick" href="#events">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Events and Activities</span>
                    </a>

                    <a class="lp-card lp-quick" href="#">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-file-lines" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Official SSC Documents</span>
                    </a>

                    <a class="lp-card lp-quick" href="#">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-check-to-slot" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Online Voting</span>
                    </a>

                    <a class="lp-card lp-quick" href="#">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-clipboard-check" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Activity Permit Requests</span>
                    </a>

                    <a class="lp-card lp-quick" href="#">
                        <span class="lp-quick__icon">
                            <i class="lp-icon fa-solid fa-comments" aria-hidden="true"></i>
                        </span>
                        <span class="lp-quick__label">Student Concerns and Grievances</span>
                    </a>

                    <a class="lp-card lp-quick" href="#">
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