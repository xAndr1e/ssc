<?php /** @var array $data categories, min_group */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Surveys</span>
            </nav>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h1 class="lp-head__title">Surveys and Feedback</h1>
                    <p class="lp-head__desc">How the Supreme Student Council asks for your feedback.</p>
                </div>
                <a class="lp-btn lp-btn--primary" href="public/login.php">Log in to answer surveys</a>
            </div>

            <h2 class="pub-subhead">How surveys work</h2>
            <ul class="pub-list">
                <li>The SSC publishes surveys with an opening and a closing date. You can answer while a survey is open.</li>
                <li>To answer, sign in to the SSC portal. Your account is used to make sure each survey is answered once, unless the survey allows repeat answers.</li>
                <li>Some surveys are anonymous. For those, your answers are saved without your name, and only the date (not the time) of submission is kept.</li>
                <li>Results of an anonymous survey stay hidden until at least <?= (int) $data['min_group'] ?> people have answered, so no one can be identified.</li>
                <li>Individual responses are never shown publicly.</li>
            </ul>

            <h2 class="pub-subhead">Topics surveys cover</h2>
            <ul class="pub-chips">
                <?php foreach ($data['categories'] as $c): ?>
                    <li class="pub-tag"><?= ssc_e($c) ?></li>
                <?php endforeach; ?>
            </ul>

            <div class="pub-note">
                <p class="pub-note__text">The list of open surveys is shown after you sign in.</p>
                <a class="lp-btn lp-btn--primary" href="public/login.php">Log in</a>
            </div>

        </div>
    </section>
</main>