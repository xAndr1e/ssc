<?php /** @var array $data event, schedules, organizers */ ?>
<?php $ev = $data['event']; $poster = ssc_public_image($ev['poster_path']); ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <a href="site.php?page=events">Events</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page"><?= ssc_e(ssc_excerpt($ev['title'], 60)) ?></span>
            </nav>

            <article class="pub-article">
                <header class="pub-article__head">
                    <span class="pub-tag">
                        <?= ssc_e($ev['category']) ?><?= ssc_event_status_label($ev['status']) !== '' ? ' · ' . ssc_e(ssc_event_status_label($ev['status'])) : '' ?>
                    </span>
                    <h1 class="lp-head__title"><?= ssc_e($ev['title']) ?></h1>
                </header>

                <?php if ($poster): ?>
                    <img class="pub-article__cover" src="<?= ssc_e($poster) ?>" alt="Poster for <?= ssc_e($ev['title']) ?>" onerror="this.remove()">
                <?php endif; ?>

                <ul class="lp-meta pub-article__meta">
                    <li class="lp-meta__item">
                        <i class="lp-icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                        <span><?= ssc_e(ssc_event_when($ev)) ?></span>
                    </li>
                    <li class="lp-meta__item">
                        <i class="lp-icon fa-solid fa-location-dot" aria-hidden="true"></i>
                        <span><?= ssc_e($ev['venue']) ?></span>
                    </li>
                </ul>

                <div class="pub-article__body"><?= ssc_e($ev['description']) ?></div>

                <?php if ($data['schedules']): ?>
                    <h2 class="pub-subhead">Program</h2>
                    <ol class="pub-program">
                        <?php foreach ($data['schedules'] as $s): ?>
                            <li class="pub-program__item">
                                <span class="pub-program__time"><?= ssc_e(ssc_time($s['start_time'])) ?> – <?= ssc_e(ssc_time($s['end_time'])) ?></span>
                                <span class="pub-program__title"><?= ssc_e($s['title']) ?></span>
                                <?php if ($s['description'] !== ''): ?>
                                    <span class="pub-program__text"><?= ssc_e($s['description']) ?></span>
                                <?php endif; ?>
                                <?php if ($s['person'] !== ''): ?>
                                    <span class="pub-program__text">In charge: <?= ssc_e($s['person']) ?></span>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>

                <?php if ($data['organizers']): ?>
                    <h2 class="pub-subhead">Organized by</h2>
                    <div class="lp-grid lp-grid--posts">
                        <?php foreach ($data['organizers'] as $o): ?>
                            <div class="lp-card pub-person">
                                <h3 class="lp-officer__name"><?= ssc_e($o['full_name']) ?></h3>
                                <p class="lp-officer__role"><?= ssc_e($o['role'] !== '' ? $o['role'] : $o['position_name']) ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </article>

            <p class="pub-back"><a class="lp-link" href="site.php?page=events">Back to all events</a></p>

        </div>
    </section>
</main>