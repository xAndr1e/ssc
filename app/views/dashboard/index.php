<main class="ssc-login-main ssc-login-main--single">
  <section class="ssc-login-panel">
    <div class="ssc-login-card">
      <h2>Dashboard</h2>
      <p class="ssc-login-sub">Signed in as <?= e($user['name'] ?: 'SSC user') ?>. Dashboard coming soon.</p>
      <form method="post" action="<?= url('/logout') ?>">
        <input type="hidden" name="_csrf" value="<?= e(Csrf::token()) ?>">
        <button type="submit" class="ssc-login-submit"><span class="ssc-login-submit-label">Log Out</span></button>
      </form>
    </div>
  </section>
</main>
