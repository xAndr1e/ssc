<?php /** @var array $data title, summary, content, cover_image, category, date, location, event_date, attachments, slug */ ?>
<?php $cover = ssc_public_image($data['cover_image']); ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <a href="site.php?page=announcements">Announcements</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page"><?= ssc_e(ssc_excerpt($data['title'], 60)) ?></span>
            </nav>

            <article class="pub-article">
                <header class="pub-article__head">
                    <span class="pub-tag"><?= ssc_e($data['category']) ?></span>
                    <h1 class="lp-head__title"><?= ssc_e($data['title']) ?></h1>
                    <p class="pub-article__date">Posted <?= ssc_e(ssc_date($data['date'])) ?></p>
                </header>

                <?php if ($cover): ?>
                    <img class="pub-article__cover" src="<?= ssc_e($cover) ?>" alt="" onerror="this.remove()">
                <?php endif; ?>

                <?php if ($data['location'] !== '' || $data['event_date']): ?>
                    <ul class="lp-meta pub-article__meta">
                        <?php if ($data['event_date']): ?>
                            <li class="lp-meta__item">
                                <i class="lp-icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                                <span><?= ssc_e(date('M j, Y g:i A', strtotime($data['event_date']))) ?></span>
                            </li>
                        <?php endif; ?>
                        <?php if ($data['location'] !== ''): ?>
                            <li class="lp-meta__item">
                                <i class="lp-icon fa-solid fa-location-dot" aria-hidden="true"></i>
                                <span><?= ssc_e($data['location']) ?></span>
                            </li>
                        <?php endif; ?>
                    </ul>
                <?php endif; ?>

                <p class="pub-article__lead"><?= ssc_e($data['summary']) ?></p>
                <div class="pub-article__body"><?= ssc_e($data['content']) ?></div>

                <?php if ($data['attachments']): ?>
                    <h2 class="pub-subhead">Attachments</h2>
                    <ul class="pub-files">
                        <?php foreach ($data['attachments'] as $f): ?>
                            <li class="pub-files__item">
                                <i class="lp-icon fa-solid <?= ssc_e(ssc_file_icon($f['extension'])) ?>" aria-hidden="true"></i>
                                <span class="pub-files__name"><?= ssc_e($f['file_name']) ?></span>
                                <span class="pub-files__size"><?= ssc_e(ssc_file_size($f['file_size'])) ?></span>
                                <a class="lp-link" href="public-file.php?type=attachment&amp;slug=<?= rawurlencode($data['slug']) ?>&amp;id=<?= (int) $f['attachment_id'] ?>&amp;download=1">Download</a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </article>

            <p class="pub-back"><a class="lp-link" href="site.php?page=announcements">Back to all announcements</a></p>

        </div>
    </section>
</main>