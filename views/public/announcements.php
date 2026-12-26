<?php /** @var array $data posts, categories, category, q, page, total_pages, total */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Announcements</span>
            </nav>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h1 class="lp-head__title">Announcements and News</h1>
                    <p class="lp-head__desc">Official updates and notices from the Supreme Student Council.</p>
                </div>
                <a class="lp-link" href="site.php?page=events">View events</a>
            </div>

            <form class="pub-filters" method="get" action="site.php">
                <input type="hidden" name="page" value="announcements">

                <div class="pub-field">
                    <label for="ann-q">Search</label>
                    <input id="ann-q" type="search" name="q" value="<?= ssc_e($data['q']) ?>" maxlength="100" placeholder="Title or keyword">
                </div>

                <div class="pub-field">
                    <label for="ann-category">Category</label>
                    <select id="ann-category" name="category">
                        <option value="">All categories</option>
                        <?php foreach ($data['categories'] as $c): ?>
                            <option value="<?= (int) $c['category_id'] ?>"<?= (int) $c['category_id'] === $data['category'] ? ' selected' : '' ?>><?= ssc_e($c['category_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="pub-filters__actions">
                    <button class="lp-btn lp-btn--primary" type="submit">Filter</button>
                    <a class="lp-link" href="site.php?page=announcements">Clear</a>
                </div>
            </form>

            <?php if ($data['posts']): ?>
                <p class="pub-count"><?= (int) $data['total'] ?> post<?= $data['total'] === 1 ? '' : 's' ?></p>

                <div class="lp-grid lp-grid--posts">
                    <?php foreach ($data['posts'] as $a): ?>
                        <?php $cover = ssc_public_image($a['cover_image']); ?>
                        <?php $href  = 'site.php?page=announcement&amp;slug=' . rawurlencode($a['slug']); ?>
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
                                <span class="lp-post__date"><?= ssc_e(ssc_date($a['display_date'])) ?> &middot; <?= ssc_e($a['category_name']) ?></span>
                                <h2 class="lp-post__title"><a class="pub-title-link" href="<?= $href ?>"><?= ssc_e($a['title']) ?></a></h2>
                                <p class="lp-post__text"><?= ssc_e(ssc_excerpt($a['summary'], 160)) ?></p>
                                <a class="lp-link lp-post__more" href="<?= $href ?>">Read more</a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?= ssc_pager($data['page'], $data['total_pages'], ['page' => 'announcements', 'q' => $data['q'], 'category' => $data['category']]) ?>
            <?php else: ?>
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-newspaper" aria-hidden="true"></i>
                    <p class="lp-empty__text">
                        <?= ($data['q'] !== '' || $data['category'] > 0) ? 'No announcements match your search.' : 'There are no announcements to display.' ?>
                    </p>
                </div>
            <?php endif; ?>

        </div>
    </section>
</main>