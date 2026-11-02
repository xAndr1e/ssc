<?php $campus = asset_file('campus'); ?>
<main class="ssc-login-main">
  <section class="ssc-login-brand" aria-labelledby="ssc-login-welcome"<?= $campus ? ' style="--ssc-login-bg:url(\'' . e($campus) . '\')"' : '' ?>>
    <span class="ssc-login-shape ssc-login-shape--gold" aria-hidden="true"></span>
    <span class="ssc-login-shape ssc-login-shape--purple" aria-hidden="true"></span>

    <div class="ssc-login-brandbar">
      <?= img('logo', 'SSC logo', 'ssc-login-logo', 'LOGO') ?>
      <span class="ssc-login-divider" aria-hidden="true"></span>
      <div class="ssc-login-org">
        <strong><?= e(strtoupper(site('name'))) ?></strong>
        <span><?= e(site('school')) ?></span>
        <span><?= e(site('campus')) ?></span>
      </div>
    </div>

    <div class="ssc-login-welcome">
      <h1 id="ssc-login-welcome">Welcome <span>Back!</span></h1>
      <p class="ssc-login-slogan"><?= e(site('slogan')) ?></p>
    </div>

    <ul class="ssc-login-values">
      <li><?= icon('star') ?> Student<br>Leadership</li>
      <li><?= icon('users') ?> Stronger<br>Community</li>
      <li><?= icon('sun') ?> A Brighter<br>Future</li>
    </ul>
  </section>

  <section class="ssc-login-panel" aria-label="Login">
    <div class="ssc-login-card">
      <span class="ssc-login-card-icon"><?= icon('users') ?></span>
      <h2>Account Login</h2>
      <p class="ssc-login-sub">Access the SSC Management Portal</p>

      <div class="ssc-login-alert" id="ssc-login-alert" role="alert"<?= $error ? '' : ' hidden' ?>>
        <?= icon('alert') ?><span><?= e($error) ?></span>
      </div>

      <form class="ssc-login-form" id="ssc-login-form" method="post" action="<?= url('/login') ?>" novalidate>
        <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">

        <div class="ssc-login-field">
          <label for="ssc-email">Email Address</label>
          <div class="ssc-login-control">
            <?= icon('mail') ?>
            <input type="email" id="ssc-email" name="email" value="<?= e($email ?? '') ?>" placeholder="Enter your email address" autocomplete="username" required aria-describedby="ssc-email-err">
          </div>
          <span class="ssc-login-err" id="ssc-email-err" aria-live="polite"></span>
        </div>

        <div class="ssc-login-field">
          <label for="ssc-password">Password</label>
          <div class="ssc-login-control">
            <?= icon('lock') ?>
            <input type="password" id="ssc-password" name="password" placeholder="Enter your password" autocomplete="current-password" required aria-describedby="ssc-password-err">
            <button type="button" class="ssc-login-toggle" aria-label="Show password" aria-pressed="false">
              <span class="ssc-login-eye"><?= icon('eye') ?></span><span class="ssc-login-eye-off"><?= icon('eyeoff') ?></span>
            </button>
          </div>
          <span class="ssc-login-err" id="ssc-password-err" aria-live="polite"></span>
        </div>

        <div class="ssc-login-row">
          <!-- Disabled until a secure persistent-login mechanism exists -->
          <label class="ssc-login-check" title="Persistent login is not enabled yet">
            <input type="checkbox" name="remember" value="1" disabled> Remember Me
          </label>
          <a href="<?= url('/forgot-password') ?>">Forgot Password?</a>
        </div>

        <button type="submit" class="ssc-login-submit">
          <span class="ssc-login-submit-label">Log In</span><?= icon('arrow') ?>
        </button>
      </form>

      <div class="ssc-login-or"><span>or</span></div>
      <a class="ssc-login-back" href="<?= url('/') ?>"><?= icon('home') ?> Back to Website</a>
    </div>
  </section>
</main>

<footer class="ssc-login-footer">
  <p>&copy; 2026 <?= e(site('name')) ?>. <?= e(site('school')) ?> &ndash; <?= e(site('campus')) ?>. All rights reserved.</p>
  <div class="ssc-login-social">
    <?php foreach (['Facebook', 'YouTube', 'Other official platforms'] as $s): ?>
      <a href="#" aria-label="<?= e($s) ?> (placeholder)"><?= icon('share') ?></a>
    <?php endforeach; ?>
  </div>
</footer>
