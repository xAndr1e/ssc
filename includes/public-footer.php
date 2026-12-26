<?php /** includes/public-footer.php: footer of every public inner page, closes the wrapper opened in public-header.php. */ ?>
    <footer class="lp-footer" id="contact">
        <div class="lp-container lp-footer__grid">
            <div>
                <a class="lp-brand lp-brand--footer" href="index.php#home">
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
                    <li><a class="lp-footer__link" href="index.php#home">Home</a></li>
                    <li><a class="lp-footer__link" href="index.php#about">About</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=officers">Elected Officers</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=organizations">Organizations</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=announcements">Announcements</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=events">Events</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=documents">Documents</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=elections">Elections</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=permits">Activity Permits</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=concerns">Student Concerns</a></li>
                    <li><a class="lp-footer__link" href="site.php?page=surveys">Surveys</a></li>
                    <li><a class="lp-footer__link" href="index.php#quick-access">Quick Access</a></li>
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