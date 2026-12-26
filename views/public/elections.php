<?php /** @var array $data elections, page, total_pages, total */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Elections</span>
            </nav>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h1 class="lp-head__title">Elections</h1>
                    <p class="lp-head__desc">Schedules, candidates and official results of Supreme Student Council elections.</p>
                </div>
                <a class="lp-link" href="public/login.php">Log in to vote</a>
            </div>

            <?php if ($data['elections']): ?>
                <div class="lp-grid lp-grid--posts">
                    <?php foreach ($data['elections'] as $e): ?>
                        <?php $href = 'site.php?page=election&amp;id=' . (int) $e['election_id']; ?>
                        <a class="lp-card pub-org" href="<?= $href ?>">
                            <span class="pub-tag"><?= ssc_e($e['status_label']) ?></span>
                            <h2 class="pub-org__name"><?= ssc_e($e['title']) ?></h2>
                            <ul class="lp-meta">
                                <li class="lp-meta__item">
                                    <i class="lp-icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                                    <span><?= ssc_e(ssc_date($e['start'])) ?> – <?= ssc_e(ssc_date($e['end'])) ?></span>
                                </li>
                                <li class="lp-meta__item">
                                    <i class="lp-icon fa-solid fa-users" aria-hidden="true"></i>
                                    <span><?= (int) $e['candidate_count'] ?> candidate<?= $e['candidate_count'] === 1 ? '' : 's' ?> for <?= (int) $e['position_count'] ?> position<?= $e['position_count'] === 1 ? '' : 's' ?></span>
                                </li>
                            </ul>
                            <p class="pub-org__text"><?= ssc_e($e['phase']) ?></p>
                            <span class="pub-org__more">View election</span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <?= ssc_pager($data['page'], $data['total_pages'], ['page' => 'elections']) ?>
            <?php else: ?>
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-check-to-slot" aria-hidden="true"></i>
                    <p class="lp-empty__text">There are no elections to display.</p>
                </div>
            <?php endif; ?>

        </div>
    </section>
</main>