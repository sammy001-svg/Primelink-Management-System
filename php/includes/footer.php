<?php
$current_page = basename($_SERVER['PHP_SELF']);
$role = $_SESSION['role'] ?? 'tenant';

// The bottom bar on phones: the four places each role goes most, then everything else
$_mobile = match ($role) {
    'tenant'   => [['dashboard.php', 'Home', 'home'], ['my_invoices.php', 'Invoices', 'bill'], ['my_payments.php', 'Payments', 'money'], ['maintenance.php', 'Repairs', 'wrench']],
    'landlord' => [['dashboard.php', 'Home', 'home'], ['properties.php', 'Properties', 'building'], ['financials.php', 'Income', 'money'], ['landlord_statement.php', 'Statement', 'bill']],
    default    => [['dashboard.php', 'Home', 'home'], ['tenants.php', 'Tenants', 'users'], ['properties.php', 'Properties', 'building'], ['tenant_payments.php', 'Payments', 'money']],
};
$_mIcon = [
    'home'     => '<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>',
    'bill'     => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" x2="8" y1="13" y2="13"/>',
    'money'    => '<rect width="20" height="12" x="2" y="6" rx="2"/><circle cx="12" cy="12" r="2"/>',
    'wrench'   => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
    'building' => '<path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/>',
    'users'    => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
];
?>
    </main>
</div><!-- /main column -->
</div><!-- /app -->

<!-- ===== TOASTS ===== -->
<div id="toast-container" aria-live="polite"></div>

<!-- ===== CONFIRMATION ===== -->
<div id="confirm-overlay" role="alertdialog" aria-modal="true" aria-labelledby="confirm-title" aria-describedby="confirm-msg">
    <div id="confirm-box">
        <div id="confirm-icon" class="confirm-icon"></div>
        <h3 id="confirm-title">Are you sure?</h3>
        <p id="confirm-msg">This action cannot be undone.</p>
        <div class="confirm-actions">
            <button type="button" id="confirm-cancel" class="btn-ghost">Cancel</button>
            <button type="button" id="confirm-ok" class="btn-danger">Delete</button>
        </div>
    </div>
</div>

<!-- ===== PHONE NAVIGATION ===== -->
<nav class="mobile-nav" aria-label="Mobile navigation">
    <?php foreach ($_mobile as [$_href, $_label, $_icon]): ?>
    <a href="<?php echo $_href; ?>" class="mobile-nav-link <?php echo $current_page === $_href ? 'active' : ''; ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?php echo $_mIcon[$_icon]; ?></svg>
        <?php echo $_label; ?>
    </a>
    <?php endforeach; ?>
    <button type="button" class="mobile-nav-link" onclick="openMobileDrawer()" style="background:none;border:none">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="5" cy="12" r="1.5"/><circle cx="12" cy="12" r="1.5"/><circle cx="19" cy="12" r="1.5"/></svg>
        More
    </button>
</nav>

<script src="js/ui.js?v=4.1"></script>
</body>
</html>
