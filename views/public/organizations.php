<?php /** @var array $data organizations, types, q, type */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Organizations</span>
            </nav>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h1 class="lp-head__title">Student Organizations</h1>
                    <p class="lp-head__desc">Active organizations on campus. Open one to see its officers.</p>
                </div>
                <a class="lp-link" href="site.php?page=officers">View SSC officers</a>
            </div>

            <form class="pub-filters" method="get" action="site.php">
                <input type="hidden" name="page" value="organizations">

                <div class="pub-field">
                    <label for="org-q">Search</label>
                    <input id="org-q" type="search" name="q" value="<?= ssc_e($data['q']) ?>" maxlength="100" placeholder="Organization name">
                </div>

                <div class="pub-field">
                    <label for="org-type">Type</label>
                    <select id="org-type" name="type">
                        <option value="">All types</option>
                        <?php foreach ($data['types'] as $t): ?>
                            <option value="<?= ssc_e($t) ?>"<?= $t === $data['type'] ? ' selected' : '' ?>><?= ssc_e($t) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="pub-filters__actions">
                    <button class="lp-btn lp-btn--primary" type="submit">Filter</button>
                    <a class="lp-link" href="site.php?page=organizations">Clear</a>
                </div>
            </form>

            <?php if ($data['organizations']): ?>
                <p class="pub-count"><?= count($data['organizations']) ?> organization<?= count($data['organizations']) === 1 ? '' : 's' ?></p>

                <div class="lp-grid lp-grid--posts">
                    <?php foreach ($data['organizations'] as $o): ?>
                        <a class="lp-card pub-org" href="site.php?page=organization&amp;id=<?= (int) $o['organization_id'] ?>">
                            <span class="pub-tag"><?= ssc_e($o['type']) ?></span>
                            <h2 class="pub-org__name"><?= ssc_e($o['name']) ?></h2>
                            <p class="pub-org__text">
                                <?= $o['description'] !== '' ? ssc_e(ssc_excerpt($o['description'], 150)) : 'No description yet.' ?>
                            </p>
                            <span class="pub-org__more">View details</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-people-group" aria-hidden="true"></i>
                    <p class="lp-empty__text">
                        <?= ($data['q'] !== '' || $data['type'] !== '') ? 'No organizations match your search.' : 'There are no organizations to display.' ?>
                    </p>
                </div>
            <?php endif; ?>

        </div>
    </section>
</main>