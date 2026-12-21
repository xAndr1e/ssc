<?php /** @var array $data organization (name, type, description), officers, term_name */ ?>
<?php $org = $data['organization']; ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <a href="site.php?page=organizations">Organizations</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page"><?= ssc_e($org['name']) ?></span>
            </nav>

            <div class="pub-detail">
                <span class="pub-tag"><?= ssc_e($org['type']) ?></span>
                <h1 class="lp-head__title"><?= ssc_e($org['name']) ?></h1>
                <p class="pub-detail__text">
                    <?= $org['description'] !== '' ? ssc_e($org['description']) : 'No description yet.' ?>
                </p>
            </div>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h2 class="pub-subhead">Officers</h2>
                    <?php if ($data['term_name'] !== ''): ?>
                        <p class="lp-head__desc"><?= ssc_e($data['term_name']) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($data['officers']): ?>
                <div class="lp-grid lp-grid--posts">
                    <?php foreach ($data['officers'] as $o): ?>
                        <article class="lp-card pub-person">
                            <h3 class="lp-officer__name"><?= ssc_e($o['full_name']) ?></h3>
                            <p class="lp-officer__role"><?= ssc_e($o['position_name']) ?></p>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-users" aria-hidden="true"></i>
                    <p class="lp-empty__text">No officers are listed for this organization yet.</p>
                </div>
            <?php endif; ?>

            <p class="pub-back"><a class="lp-link" href="site.php?page=organizations">Back to all organizations</a></p>

        </div>
    </section>
</main>