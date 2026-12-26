<?php /** @var array $data election, positions, results */ ?>
<?php $el = $data['election']; $res = $data['results']; ?>
<main>
    <section class="lp-section pub-page">
        <div class="lp-container">

            <nav class="pub-crumbs" aria-label="Breadcrumb">
                <a href="index.php">Home</a>
                <span aria-hidden="true">/</span>
                <a href="site.php?page=elections">Elections</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page"><?= ssc_e(ssc_excerpt($el['title'], 60)) ?></span>
            </nav>

            <div class="pub-detail">
                <span class="pub-tag"><?= ssc_e($el['type']) ?> &middot; <?= ssc_e($el['status_label']) ?></span>
                <h1 class="lp-head__title"><?= ssc_e($el['title']) ?></h1>
                <?php if ($el['description'] !== ''): ?>
                    <p class="pub-detail__text"><?= ssc_e($el['description']) ?></p>
                <?php endif; ?>
                <ul class="lp-meta">
                    <li class="lp-meta__item">
                        <i class="lp-icon fa-solid fa-calendar-days" aria-hidden="true"></i>
                        <span><?= ssc_e(date('M j, Y g:i A', strtotime($el['start']))) ?> to <?= ssc_e(date('M j, Y g:i A', strtotime($el['end']))) ?></span>
                    </li>
                    <?php if ($el['term_name'] !== ''): ?>
                        <li class="lp-meta__item">
                            <i class="lp-icon fa-solid fa-graduation-cap" aria-hidden="true"></i>
                            <span><?= ssc_e($el['term_name']) ?></span>
                        </li>
                    <?php endif; ?>
                </ul>
            </div>

            <div class="pub-note" role="status">
                <p class="pub-note__text"><?= ssc_e($el['phase']) ?></p>
                <?php if ($el['voting_open']): ?>
                    <a class="lp-btn lp-btn--primary" href="public/login.php">Log in to vote</a>
                <?php endif; ?>
            </div>

            <h2 class="pub-subhead">How voting works</h2>
            <ul class="pub-list">
                <li>Only voters registered as eligible for this election can vote. They sign in to the SSC portal to open their ballot.</li>
                <li>Each eligible voter gets one ballot. Once it is submitted it cannot be changed.</li>
                <li>Ballots are anonymous: the system records that a person voted, not who they voted for.</li>
                <li>Visitors can view candidates and, after the SSC publishes them, the official results.</li>
            </ul>

            <h2 class="pub-subhead">Candidates</h2>
            <?php if ($data['positions']): ?>
                <?php foreach ($data['positions'] as $p): ?>
                    <section class="pub-position">
                        <h3 class="pub-position__title"><?= ssc_e($p['title']) ?></h3>
                        <?php if ($p['description'] !== ''): ?>
                            <p class="pub-position__text"><?= ssc_e($p['description']) ?></p>
                        <?php endif; ?>

                        <?php if ($p['candidates']): ?>
                            <div class="lp-grid lp-grid--posts">
                                <?php foreach ($p['candidates'] as $c): ?>
                                    <article class="lp-card pub-candidate">
                                        <div class="pub-candidate__head">
                                            <span class="pub-candidate__photo">
                                                <span class="pub-candidate__initials"><?= ssc_e(ssc_initials($c['name'])) ?></span>
                                                <?php if ($c['has_photo']): ?>
                                                    <img src="public-file.php?type=candidate&amp;id=<?= (int) $c['candidate_id'] ?>" alt="Photo of <?= ssc_e($c['name']) ?>" loading="lazy" onerror="this.remove()">
                                                <?php endif; ?>
                                            </span>
                                            <div>
                                                <h4 class="lp-officer__name"><?= ssc_e($c['name']) ?></h4>
                                                <?php if ($c['officer_position'] !== ''): ?>
                                                    <p class="lp-officer__role"><?= ssc_e($c['officer_position']) ?></p>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php if ($c['platform_statement'] !== ''): ?>
                                            <p class="pub-candidate__label">Platform</p>
                                            <p class="pub-candidate__text"><?= ssc_e($c['platform_statement']) ?></p>
                                        <?php endif; ?>
                                        <?php if ($c['biography'] !== ''): ?>
                                            <p class="pub-candidate__label">Background</p>
                                            <p class="pub-candidate__text"><?= ssc_e($c['biography']) ?></p>
                                        <?php endif; ?>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="pub-position__text">No approved candidates yet.</p>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="lp-empty">
                    <i class="lp-icon lp-empty__icon fa-solid fa-users" aria-hidden="true"></i>
                    <p class="lp-empty__text">The positions for this election have not been announced yet.</p>
                </div>
            <?php endif; ?>

            <?php if ($res): ?>
                <h2 class="pub-subhead">Official results</h2>
                <p class="pub-position__text">
                    <?= (int) $res['ballots'] ?> ballot<?= $res['ballots'] === 1 ? '' : 's' ?> cast by <?= (int) $res['eligible'] ?> eligible voter<?= $res['eligible'] === 1 ? '' : 's' ?>
                    (<?= ssc_e(rtrim(rtrim(number_format($res['turnout'], 1), '0'), '.')) ?>% turnout).
                </p>

                <?php foreach ($res['positions'] as $p): ?>
                    <section class="pub-position">
                        <h3 class="pub-position__title"><?= ssc_e($p['title']) ?></h3>
                        <div class="pub-table-wrap">
                            <table class="pub-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Candidate</th>
                                        <th scope="col">Votes</th>
                                        <th scope="col">Share</th>
                                        <th scope="col">Result</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($p['candidates'] as $c): ?>
                                        <tr>
                                            <td><?= ssc_e($c['name']) ?></td>
                                            <td><?= (int) $c['votes'] ?></td>
                                            <td><?= ssc_e(rtrim(rtrim(number_format($c['percent'], 1), '0'), '.')) ?>%</td>
                                            <td>
                                                <?php if ($c['result'] === 'winner'): ?>
                                                    <span class="pub-badge pub-badge--win">Winner</span>
                                                <?php elseif ($c['result'] === 'tied'): ?>
                                                    <span class="pub-badge">Tied</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="pub-position__text">
                            <?= (int) $p['abstained'] ?> abstained.
                            <?= $p['tie'] ? 'A tie needs a decision from the SSC.' : '' ?>
                        </p>
                    </section>
                <?php endforeach; ?>
            <?php endif; ?>

            <p class="pub-back"><a class="lp-link" href="site.php?page=elections">Back to all elections</a></p>

        </div>
    </section>
</main>