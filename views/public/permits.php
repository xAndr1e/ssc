<?php /** @var array $data levels */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Activity Permits</span>
            </nav>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h1 class="lp-head__title">Activity Permit Requests</h1>
                    <p class="lp-head__desc">What you need to request approval for a student activity.</p>
                </div>
                <a class="lp-btn lp-btn--primary" href="public/login.php">Log in to request a permit</a>
            </div>

            <h2 class="pub-subhead">Requirements</h2>
            <p class="pub-position__text">Every request needs these details before it can be submitted:</p>
            <ul class="pub-list">
                <li>Activity title and a description of the activity</li>
                <li>Name of the organization and the type of activity</li>
                <li>Venue, date, start time and end time</li>
                <li>Expected number of participants</li>
                <li>Purpose of the activity</li>
            </ul>
            <p class="pub-position__text">Optional: the related SSC event, special requirements, and supporting documents.</p>

            <h2 class="pub-subhead">Application guidelines</h2>
            <ul class="pub-list">
                <li>Sign in to the SSC portal to start a request. You can save it as a draft and finish it later.</li>
                <li>The activity date must not be in the past, and the end time must be later than the start time.</li>
                <li>Once you submit, the request is locked for review. You can cancel it while it is still a draft or waiting for review.</li>
                <li>Nobody can review their own request.</li>
            </ul>

            <h2 class="pub-subhead">Approval process</h2>
            <ol class="pub-steps">
                <?php foreach ($data['levels'] as $label): ?>
                    <li class="pub-steps__item">
                        <span class="pub-steps__title"><?= ssc_e($label) ?></span>
                        <span class="pub-steps__text">A reviewer takes the request, then approves it, returns it for correction, or rejects it. Levels are handled in order.</span>
                    </li>
                <?php endforeach; ?>
                <li class="pub-steps__item">
                    <span class="pub-steps__title">Decision</span>
                    <span class="pub-steps__text">The request is approved once every level has approved it. A rejection ends the request.</span>
                </li>
            </ol>
            <p class="pub-position__text">If a reviewer returns your request, it goes back to you as a draft. Fix the points raised and submit it again for a new review.</p>

            <h2 class="pub-subhead">Request statuses</h2>
            <ul class="pub-chips">
                <?php foreach (['Draft', 'Pending', 'Under review', 'Approved', 'Rejected', 'Cancelled'] as $label): ?>
                    <li class="pub-tag"><?= ssc_e($label) ?></li>
                <?php endforeach; ?>
            </ul>

            <div class="pub-note">
                <p class="pub-note__text">Your requests and their approval remarks are private. You see only your own requests after signing in.</p>
                <a class="lp-btn lp-btn--primary" href="public/login.php">Log in</a>
            </div>

        </div>
    </section>
</main>