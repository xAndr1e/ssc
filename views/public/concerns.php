<?php /** @var array $data categories, statuses */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Student Concerns</span>
            </nav>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h1 class="lp-head__title">Student Concerns and Grievances</h1>
                    <p class="lp-head__desc">Raise a concern with the Supreme Student Council and follow it until it is resolved.</p>
                </div>
                <a class="lp-btn lp-btn--primary" href="public/login.php">Log in to submit a concern</a>
            </div>

            <h2 class="pub-subhead">How it works</h2>
            <ol class="pub-steps">
                <li class="pub-steps__item">
                    <span class="pub-steps__title">Sign in</span>
                    <span class="pub-steps__text">Concerns are filed from the SSC portal, so each ticket belongs to a signed-in account. You only ever see your own tickets.</span>
                </li>
                <li class="pub-steps__item">
                    <span class="pub-steps__title">Submit your concern</span>
                    <span class="pub-steps__text">Choose a category, write a clear subject and description, and attach supporting files if you have them. You can mark a concern as confidential.</span>
                </li>
                <li class="pub-steps__item">
                    <span class="pub-steps__title">Get a reference number</span>
                    <span class="pub-steps__text">Every ticket receives a reference such as SSC-<?= date('Y') ?>-000001. Keep it when you follow up.</span>
                </li>
                <li class="pub-steps__item">
                    <span class="pub-steps__title">Follow the progress</span>
                    <span class="pub-steps__text">The ticket moves through the statuses below. SSC staff can reply to you, and you can answer in the same ticket.</span>
                </li>
                <li class="pub-steps__item">
                    <span class="pub-steps__title">Resolution</span>
                    <span class="pub-steps__text">When a ticket is marked resolved you can ask for it to be reopened if the problem is not solved.</span>
                </li>
            </ol>

            <h2 class="pub-subhead">Ticket statuses</h2>
            <ul class="pub-chips">
                <?php foreach ($data['statuses'] as $label): ?>
                    <li class="pub-tag"><?= ssc_e($label) ?></li>
                <?php endforeach; ?>
            </ul>

            <h2 class="pub-subhead">What you can submit</h2>
            <ul class="pub-chips">
                <?php foreach ($data['categories'] as $c): ?>
                    <li class="pub-tag"><?= ssc_e($c) ?></li>
                <?php endforeach; ?>
            </ul>

            <h2 class="pub-subhead">Submission guidelines</h2>
            <ul class="pub-list">
                <li>Describe what happened, when and where, and who was involved, as clearly as you can.</li>
                <li>Attach photos or documents that help to understand the concern.</li>
                <li>Use the confidential option for sensitive matters. A confidential ticket is visible only to you, the person it is assigned to and the SSC super administrators.</li>
                <li>Internal notes written by SSC staff are never shown to you or to anyone outside the SSC team.</li>
                <li>Do not include passwords or other private account details in a ticket.</li>
            </ul>

            <div class="pub-note">
                <p class="pub-note__text">Not able to sign in? Contact the SSC office using the details at the bottom of the home page.</p>
                <a class="lp-link" href="index.php#contact">Contact details</a>
            </div>

        </div>
    </section>
</main>