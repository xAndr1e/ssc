<?php /** @var array $data documents, categories, category, sort, q, page, total_pages, total */ ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Documents</span>
            </nav>

            <div class="lp-head">
                <div class="lp-head__body">
                    <h1 class="lp-head__title">Document Library</h1>
                    <p class="lp-head__desc">Official SSC documents, forms and reports that are open to everyone.</p>
                </div>
            </div>

            <form class="pub-filters" method="get" action="site.php">
                <input type="hidden" name="page" value="documents">

                <div class="pub-field">
                    <label for="doc-q">Search</label>
                    <input id="doc-q" type="search" name="q" value="<?= ssc_e($data['q']) ?>" maxlength="100" placeholder="Title or description">
                </div>

                <div class="pub-field">
                    <label for="doc-category">Category</label>
                    <select id="doc-category" name="category">
                        <option value="">All categories</option>
                        <?php foreach ($data['categories'] as $c): ?>
                            <option value="<?= (int) $c['category_id'] ?>"<?= (int) $c['category_id'] === $data['category'] ? ' selected' : '' ?>><?= ssc_e($c['category_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="pub-field">
                    <label for="doc-sort">Sort by</label>
                    <select id="doc-sort" name="sort">
                        <?php foreach (['newest' => 'Newest first', 'oldest' => 'Oldest first', 'az' => 'Title A to Z', 'za' => 'Title Z to A'] as $key => $label): ?>
                            <option value="<?= $key ?>"<?= $key === $data['sort'] ? ' selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="pub-filters__actions">
                    <button class="lp-btn lp-btn--primary" type="submit">Filter</button>
                    <a class="lp-link" href="site.php?page=documents">Clear</a>
                </div>
            </form>

            <?php if ($data['documents']): ?>
                <p class="pub-count"><?= (int) $data['total'] ?> document<?= $data['total'] === 1 ? '' : 's' ?></p>

                <ul class="pub-docs">
                    <?php foreach ($data['documents'] as $d): ?>
                        <li class="lp-card pub-doc">
                            <span class="pub-doc__icon"><i class="lp-icon fa-solid <?= ssc_e(ssc_file_icon($d['extension'])) ?>" aria-hidden="true"></i></span>
                            <div class="pub-doc__body">
                                <h2 class="pub-doc__title"><?= ssc_e($d['title']) ?></h2>
                                <?php if ($d['description'] !== ''): ?>
                                    <p class="pub-doc__text"><?= ssc_e(ssc_excerpt($d['description'], 180)) ?></p>
                                <?php endif; ?>
                                <p class="pub-doc__meta">
                                    <span class="pub-tag"><?= ssc_e($d['category_name'] !== '' ? $d['category_name'] : 'Uncategorized') ?></span>
                                    <span><?= ssc_e(ssc_date($d['created_at'])) ?></span>
                                    <span><?= ssc_e(strtoupper($d['extension'])) ?>, <?= ssc_e(ssc_file_size($d['file_size'])) ?></span>
                                </p>
                            </div>
                            <div class="pub-doc__actions">
                                <?php if (ssc_is_previewable($d['extension'])): ?>
                                    <a class="lp-btn lp-btn--soft" href="public-file.php?type=document&amp;id=<?= (int) $d['document_id'] ?>" target="_blank" rel="noopener">Preview</a>
                                <?php endif; ?>
                                <a class="lp-btn lp-btn--primary" href="public-file.php?type=document&amp;id=<?= (int) $d['document_id'] ?>&amp;download=1">Download</a>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?= ssc_pager($data['page'], $data['total_pages'], ['page' => 'documents', 'q' => $data['q'], 'category' => $data['category'], 'sort' => $data['sort'] === 'newest' ? '' : $data['sort']]) ?>
            <?php else: ?>
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-folder-open" aria-hidden="true"></i>
                    <p class="lp-empty__text">
                        <?= ($data['q'] !== '' || $data['category'] > 0) ? 'No documents match your search.' : 'There are no documents to display.' ?>
                    </p>
                </div>
            <?php endif; ?>

        </div>
    </section>
</main>