<?php /** @var array $data heading, text */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">
            <div class="lp-empty">
                <i class="lp-icon lp-empty__icon fa-solid fa-circle-info" aria-hidden="true"></i>
                <h1 class="pub-notice__title"><?= ssc_e($data['heading']) ?></h1>
                <p class="lp-empty__text"><?= ssc_e($data['text']) ?></p>
                <a class="lp-btn lp-btn--primary" href="index.php">Back to home</a>
            </div>
        </div>
    </section>
</main>