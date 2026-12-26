<?php /** @var array $data events, categories, category, q, when, page, total_pages, total */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Events</span>
            </nav>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h1 class="lp-head__title">Events and Activities</h1>
                    <p class="lp-head__desc">Public events organized by the Supreme Student Council.</p>
                </div>
                <a class="lp-link" href="site.php?page=announcements">View announcements</a>
            </div>

            <div class="pub-tabs" role="tablist" aria-label="Event period">
                <a class="pub-tabs__tab<?= $data['when'] === 'upcoming' ? ' is-active' : '' ?>" href="site.php?page=events&amp;when=upcoming"<?= $data['when'] === 'upcoming' ? ' aria-current="page"' : '' ?>>Upcoming</a>
                <a class="pub-tabs__tab<?= $data['when'] === 'past' ? ' is-active' : '' ?>" href="site.php?page=events&amp;when=past"<?= $data['when'] === 'past' ? ' aria-current="page"' : '' ?>>Past events</a>
            </div>

            <form class="pub-filters" method="get" action="site.php">
                <input type="hidden" name="page" value="events">
                <input type="hidden" name="when" value="<?= ssc_e($data['when']) ?>">

                <div class="pub-field">
                    <label for="ev-q">Search</label>
                    <input id="ev-q" type="search" name="q" value="<?= ssc_e($data['q']) ?>" maxlength="100" placeholder="Event title or organizer">
                </div>

                <div class="pub-field">
                    <label for="ev-category">Category</label>
                    <select id="ev-category" name="category">
                        <option value="">All categories</option>
                        <?php foreach ($data['categories'] as $c): ?>
                            <option value="<?= (int) $c['category_id'] ?>"<?= (int) $c['category_id'] === $data['category'] ? ' selected' : '' ?>><?= ssc_e($c['category_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="pub-filters__actions">
                    <button class="lp-btn lp-btn--primary" type="submit">Filter</button>
                    <a class="lp-link" href="site.php?page=events&amp;when=<?= ssc_e($data['when']) ?>">Clear</a>
                </div>
            </form>

            <?php if ($data['events']): ?>
                <p class="pub-count"><?= (int) $data['total'] ?> event<?= $data['total'] === 1 ? '' : 's' ?></p>

                <div class="lp-grid lp-grid--posts">
                    <?php foreach ($data['events'] as $ev): ?>
                        <?php $poster = ssc_public_image($ev['poster_path']); ?>
                        <?php $href   = 'site.php?page=event&amp;id=' . (int) $ev['event_id']; ?>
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
                                <span class="lp-post__date">
                                    <?= ssc_e($ev['category_name']) ?>
                                    <?php if (ssc_event_status_label($ev['status']) !== ''): ?>
                                        &middot; <?= ssc_e(ssc_event_status_label($ev['status'])) ?>
                                    <?php endif; ?>
                                </span>
                                <h2 class="lp-post__title"><a class="pub-title-link" href="<?= $href ?>"><?= ssc_e($ev['title']) ?></a></h2>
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
                                <p class="lp-post__text"><?= ssc_e(ssc_excerpt($ev['description'], 140)) ?></p>
                                <a class="lp-link lp-post__more" href="<?= $href ?>">View details</a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?= ssc_pager($data['page'], $data['total_pages'], ['page' => 'events', 'when' => $data['when'], 'q' => $data['q'], 'category' => $data['category']]) ?>
            <?php else: ?>
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                    <p class="lp-empty__text">
                        <?php if ($data['q'] !== '' || $data['category'] > 0): ?>
                            No events match your search.
                        <?php else: ?>
                            There are no <?= $data['when'] === 'past' ? 'past' : 'upcoming' ?> events to display.
                        <?php endif; ?>
                    </p>
                </div>
            <?php endif; ?>

        </div>
    </section>
</main>