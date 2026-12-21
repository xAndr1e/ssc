<?php /** @var array $data officers, published, positions, terms, term_id, term_name, q, position */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Officers</span>
            </nav>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h1 class="lp-head__title">Officer Directory</h1>
                    <p class="lp-head__desc">
                        The Supreme Student Council officers
                        <?= $data['term_name'] !== '' ? 'for ' . ssc_e($data['term_name']) : 'for this school year' ?>.
                    </p>
                </div>
                <a class="lp-link" href="site.php?page=organizations">Browse organizations</a>
            </div>

            <form class="pub-filters" method="get" action="site.php">
                <input type="hidden" name="page" value="officers">

                <div class="pub-field">
                    <label for="officer-q">Search</label>
                    <input id="officer-q" type="search" name="q" value="<?= ssc_e($data['q']) ?>" maxlength="100" placeholder="Name or position">
                </div>

                <div class="pub-field">
                    <label for="officer-position">Position</label>
                    <select id="officer-position" name="position">
                        <option value="">All positions</option>
                        <?php foreach ($data['positions'] as $name): ?>
                            <option value="<?= ssc_e($name) ?>"<?= $name === $data['position'] ? ' selected' : '' ?>><?= ssc_e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if (count($data['terms']) > 1): ?>
                    <div class="pub-field">
                        <label for="officer-term">School year</label>
                        <select id="officer-term" name="term">
                            <?php foreach ($data['terms'] as $t): ?>
                                <option value="<?= (int) $t['term_id'] ?>"<?= (int) $t['term_id'] === $data['term_id'] ? ' selected' : '' ?>><?= ssc_e($t['term_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>

                <div class="pub-filters__actions">
                    <button class="lp-btn lp-btn--primary" type="submit">Filter</button>
                    <a class="lp-link" href="site.php?page=officers">Clear</a>
                </div>
            </form>

            <?php if ($data['officers']): ?>
                <p class="pub-count"><?= count($data['officers']) ?> officer<?= count($data['officers']) === 1 ? '' : 's' ?></p>

                <div class="lp-grid lp-grid--officers">
                    <?php foreach ($data['officers'] as $o): ?>
                        <?php $photo = ssc_public_image($o['photo_path']); ?>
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
                                <h2 class="lp-officer__name"><?= ssc_e($o['full_name']) ?></h2>
                                <p class="lp-officer__role"><?= ssc_e($o['position_name']) ?></p>
                                <?php if ($o['public_bio'] !== ''): ?>
                                    <p class="pub-officer__bio"><?= ssc_e(ssc_excerpt($o['public_bio'], 160)) ?></p>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-users" aria-hidden="true"></i>
                    <p class="lp-empty__text">
                        <?= $data['published'] > 0 ? 'No officers match your search.' : 'There are no officers to display.' ?>
                    </p>
                </div>
            <?php endif; ?>

        </div>
    </section>
</main>