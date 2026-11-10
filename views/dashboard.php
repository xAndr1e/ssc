<?php
/**
 * views/dashboard.php  -  a FRAGMENT. No <html>, <head>, sidebar, header or guard.
 * Convert every other file in /views the same way: keep only the content.
 */
defined('SSC_PORTAL') or exit('Direct access not allowed.');

$name = $_SESSION['user']['full_name'] ?? 'User';
?>
<div class="ssc-grid">
    <section class="ssc-card">
        <h2>Welcome, <?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></h2>
        <p>This content is the dashboard fragment loaded inside the shell.</p>
    </section>
</div>