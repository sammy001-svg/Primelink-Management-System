<?php
/**
 * App shell — sidebar and top bar. Opens the main column that footer.php closes.
 */
require_once __DIR__ . '/permissions.php';
$current_page = basename($_SERVER['PHP_SELF']);
$role = $_SESSION['role'] ?? 'tenant';
$user = getCurrentUser($pdo);
$userName  = $user['full_name'] ?? ($_SESSION['email'] ?? 'User');
$userEmail = $user['email'] ?? '';
$_initials = '';
foreach (array_slice(preg_split('/\s+/', trim($userName)) ?: [], 0, 2) as $_w) $_initials .= mb_strtoupper(mb_substr($_w, 0, 1));
$userInitial = $_initials !== '' ? $_initials : 'U';
$_roleLabel  = ['admin' => 'Administrator', 'staff' => 'Staff', 'landlord' => 'Landlord', 'tenant' => 'Tenant'][$role] ?? ucfirst($role);

require_once __DIR__ . '/notify.php';
$_unreadCount = getUnreadCount($pdo, $_SESSION['user_id'] ?? '');

// Quick create: each item opens the page's own pop-up (?modal=…)
$_qc = [];
if (in_array($role, ['admin', 'staff'], true)) {
    $_qcAll = [
        ['properties',  'properties.php?modal=addPropertyModal',     'New property',    'Add a building and its units',       '#2563eb', '<path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/>'],
        ['tenants',     'tenants.php?modal=newTenantModal',          'Register tenant', 'Create a tenant account',            '#059669', '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>'],
        ['leases',      'leases.php?modal=newLeaseModal',            'Create lease',    'Let a unit to a tenant',             '#7c3aed', '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>'],
        ['payments',    'tenant_payments.php?modal=recordPaymentModal', 'Record payment', 'Receipt money from a tenant',     '#059669', '<rect width="20" height="12" x="2" y="6" rx="2"/><circle cx="12" cy="12" r="2"/>'],
        ['invoices',    'tenant_payments.php?modal=newInvoiceModal', 'New invoice',     'Bill a tenant',                      '#0891b2', '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M16 8H8M16 12H8M13 16H8"/>'],
        ['expenses',    'expenses.php?modal=newExpenseModal',        'Record expense',  'A bill paid by the business',        '#c2410c', '<path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>'],
        ['maintenance', 'maintenance.php?modal=newRequestModal',     'Log maintenance', 'Report a repair',                    '#dc2626', '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>'],
        ['tokens',      'tokens.php?modal=generateTokenModal',       'Issue token',     'Electricity or water token',         '#ca8a04', '<path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"/>'],
        ['landlords',   'landlords.php?modal=newLandlordModal',      'Add landlord',    'Register a property owner',          '#475569', '<path d="M3 21h18"/><path d="M5 21V7"/><path d="M19 21V7"/><path d="M3 7V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2"/>'],
    ];
    foreach ($_qcAll as $_q) if (canDo($pdo, $_q[0], 'create')) $_qc[] = $_q;
}

// Where this page sits, for the trail in the top bar
$_pageLabel = $_crumb[0] ?? ($pageTitle ?? 'Dashboard');
?>
<!-- ===== DESKTOP SIDEBAR ===== -->
<aside id="mainSidebar" class="main-sidebar hidden lg:flex lg:flex-col" aria-label="Main navigation">
    <script>try { if (localStorage.getItem('sidebarCollapsed') === '1') document.getElementById('mainSidebar').classList.add('collapsed'); } catch (e) {}</script>

    <a href="dashboard.php" class="sidebar-brand">
        <div class="brand-mark">
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
        </div>
        <div class="sidebar-logo-text leading-tight min-w-0">
            <p class="brand-name truncate">Primelink</p>
            <p class="brand-sub truncate">Property Management</p>
        </div>
    </a>

    <nav class="sidebar-scroll">
        <?php include __DIR__ . '/sidebar_nav.php'; ?>
    </nav>

    <div class="sidebar-user">
        <div class="sidebar-user-card">
            <a href="profile.php" class="flex items-center gap-2.5 min-w-0 flex-1" title="My profile">
                <span class="avatar"><?php echo htmlspecialchars($userInitial); ?></span>
                <span class="sidebar-profile-info min-w-0 leading-tight">
                    <span class="sidebar-user-name block truncate"><?php echo htmlspecialchars($userName); ?></span>
                    <span class="sidebar-user-role block truncate"><?php echo htmlspecialchars($_roleLabel); ?></span>
                </span>
            </a>
            <a href="logout.php" class="sidebar-signout" title="Sign out" aria-label="Sign out">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
            </a>
        </div>
    </div>
</aside>

<!-- ===== MAIN COLUMN ===== -->
<div class="flex-1 flex flex-col min-w-0" style="overflow-x:clip">

    <header class="topbar">
        <div class="topbar-left">
            <button onclick="toggleSidebar()" class="topbar-btn hidden lg:flex" aria-label="Collapse or expand the sidebar" title="Collapse sidebar">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/></svg>
            </button>
            <button onclick="openMobileDrawer()" class="topbar-btn lg:hidden" aria-label="Open menu">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="18" y2="18"/></svg>
            </button>

            <div class="topbar-title">
                <?php if ($_curPage !== 'dashboard.php'): ?>
                <div class="tt-crumbs hidden sm:flex">
                    <a href="dashboard.php">Home</a>
                    <?php if (!empty($_crumb[1]) && !empty($_crumb[2]) && $_crumb[2] !== 'dashboard.php'): ?>
                    <span class="breadcrumb-separator">/</span>
                    <a href="<?php echo htmlspecialchars($_crumb[2]); ?>"><?php echo htmlspecialchars($_crumb[1]); ?></a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <div class="tt-page"><?php echo htmlspecialchars($_pageLabel); ?></div>
            </div>

            <span class="topbar-divider hidden lg:block"></span>

            <!-- ── Global search ─────────────────────────────────── -->
            <div class="gsearch hidden lg:block" id="gsearch">
              <div class="gsearch-head">
                <div class="gsearch-field" onclick="gsFocus()">
                    <span class="gsearch-icon" aria-hidden="true">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    </span>
                    <input type="text" id="gsearchInput" class="gsearch-input"
                           placeholder="Search tenants, properties, leases…"
                           autocomplete="off" spellcheck="false"
                           role="combobox" aria-expanded="false" aria-controls="gsearchPanel"
                           aria-autocomplete="list" aria-label="Search everything">
                    <span class="gsearch-spinner" aria-hidden="true">
                        <svg class="animate-spin" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 12a9 9 0 1 1-6.219-8.56"/></svg>
                    </span>
                    <button type="button" class="gsearch-clear" onclick="gsClear()" aria-label="Clear search">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                    </button>
                    <span class="gsearch-kbd" aria-hidden="true">
                        <kbd id="gsearchMod">Ctrl</kbd><kbd>K</kbd>
                    </span>
                </div>
                <button type="button" class="gsearch-sheet-close" onclick="gsCloseSheet()" aria-label="Close search">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                </button>
              </div>

                <div class="gsearch-panel" id="gsearchPanel" role="listbox" aria-label="Search results">
                    <div class="gsearch-scroll" id="gsearchScroll"></div>
                    <div class="gsearch-foot">
                        <span><kbd>&#8593;</kbd><kbd>&#8595;</kbd> navigate</span>
                        <span><kbd>&#8629;</kbd> open</span>
                        <span><kbd>esc</kbd> close</span>
                    </div>
                </div>
            </div>

            <!-- Opens the same search as a sheet on small screens -->
            <button type="button" class="topbar-btn gsearch-trigger ml-auto" onclick="gsOpenSheet()" aria-label="Search">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            </button>

            <script>
            (function () {
                var wrap   = document.getElementById('gsearch');
                var input  = document.getElementById('gsearchInput');
                var panel  = document.getElementById('gsearchPanel');
                var scroll = document.getElementById('gsearchScroll');
                if (!wrap || !input) return;

                var isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
                if (isMac) document.getElementById('gsearchMod').textContent = '⌘';

                var ICONS = {
                    user:     '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
                    building: '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/></svg>',
                    file:     '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>',
                    dollar:   '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" x2="12" y1="2" y2="22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>',
                    tool:     '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>'
                };
                // Results arrive flat; this is the order the groups read best in
                var ORDER = ['Tenant', 'Property', 'Lease', 'Payment', 'Maintenance'];
                var PLURAL = {
                    Tenant: 'Tenants', Property: 'Properties', Lease: 'Leases',
                    Payment: 'Payments', Maintenance: 'Maintenance'
                };

                var items = [];        // flat list of <a> nodes, in render order
                var active = -1;
                var timer = null;
                var lastQuery = '';

                function esc(str) {
                    return String(str == null ? '' : str)
                        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
                }

                // Show the user why each row matched
                function highlight(text, query) {
                    var safe = esc(text);
                    var q = query.trim();
                    if (!q) return safe;
                    var at = safe.toLowerCase().indexOf(q.toLowerCase());
                    if (at < 0) return safe;
                    return safe.slice(0, at) + '<mark>' + safe.slice(at, at + q.length) +
                           '</mark>' + safe.slice(at + q.length);
                }

                function open()  { wrap.classList.add('is-open');    input.setAttribute('aria-expanded', 'true'); }
                function close() { wrap.classList.remove('is-open'); input.setAttribute('aria-expanded', 'false'); active = -1; }

                function state(html) { scroll.innerHTML = '<div class="gsearch-state">' + html + '</div>'; items = []; active = -1; }

                function render(results, query) {
                    if (!results.length) {
                        state('No matches for <strong>' + esc(query) + '</strong>');
                        open();
                        return;
                    }

                    var groups = {};
                    results.forEach(function (r) { (groups[r.type] = groups[r.type] || []).push(r); });

                    var types = ORDER.filter(function (t) { return groups[t]; })
                        .concat(Object.keys(groups).filter(function (t) { return ORDER.indexOf(t) < 0; }));

                    var html = '';
                    types.forEach(function (type) {
                        html += '<div class="gsearch-group-label">' + esc(PLURAL[type] || type) + '</div>';
                        groups[type].forEach(function (r) {
                            html += '<a class="gsearch-item" role="option" aria-selected="false" href="' + esc(r.url) + '">' +
                                        '<span class="gsearch-item-icon">' + (ICONS[r.icon] || ICONS.file) + '</span>' +
                                        '<span class="gsearch-item-body">' +
                                            '<span class="gsearch-item-label">' + highlight(r.label, query) + '</span>' +
                                            '<span class="gsearch-item-sub">' + esc(r.sub) + '</span>' +
                                        '</span>' +
                                        '<span class="gsearch-enter" aria-hidden="true">&#8629;</span>' +
                                    '</a>';
                        });
                    });

                    scroll.innerHTML = html;
                    items = Array.prototype.slice.call(scroll.querySelectorAll('.gsearch-item'));
                    active = -1;
                    open();
                }

                function setActive(next) {
                    if (!items.length) return;
                    if (active >= 0) {
                        items[active].classList.remove('is-active');
                        items[active].setAttribute('aria-selected', 'false');
                    }
                    active = (next + items.length) % items.length;
                    items[active].classList.add('is-active');
                    items[active].setAttribute('aria-selected', 'true');
                    items[active].scrollIntoView({ block: 'nearest' });
                }

                function run(q) {
                    wrap.classList.add('is-loading');
                    fetch('search.php?q=' + encodeURIComponent(q))
                        .then(function (r) { return r.json(); })
                        .then(function (data) {
                            if (q !== lastQuery) return;          // a newer keystroke won
                            render(data.results || [], q);
                        })
                        .catch(function () {
                            state('Could not reach the server. Check your connection and try again.');
                            open();
                        })
                        .finally(function () { wrap.classList.remove('is-loading'); });
                }

                input.addEventListener('input', function () {
                    var q = input.value.trim();
                    lastQuery = q;
                    wrap.classList.toggle('has-query', q.length > 0);
                    clearTimeout(timer);

                    if (q.length === 0) { close(); return; }
                    if (q.length < 2) {
                        state('Keep typing &mdash; at least 2 characters');
                        open();
                        return;
                    }
                    timer = setTimeout(function () { run(q); }, 220);
                });

                input.addEventListener('focus', function () {
                    if (input.value.trim().length >= 2 && items.length) open();
                });

                input.addEventListener('keydown', function (e) {
                    if (e.key === 'ArrowDown')      { e.preventDefault(); setActive(active + 1); }
                    else if (e.key === 'ArrowUp')   { e.preventDefault(); setActive(active - 1); }
                    else if (e.key === 'Home' && items.length) { e.preventDefault(); setActive(0); }
                    else if (e.key === 'End'  && items.length) { e.preventDefault(); setActive(items.length - 1); }
                    else if (e.key === 'Enter') {
                        if (active >= 0 && items[active]) { e.preventDefault(); items[active].click(); }
                    } else if (e.key === 'Escape') {
                        e.preventDefault();
                        if (wrap.classList.contains('is-open')) close();
                        else { gsClear(); input.blur(); }
                        if (wrap.classList.contains('is-sheet')) gsCloseSheet();
                    }
                });

                document.addEventListener('click', function (e) {
                    if (!wrap.contains(e.target)) close();
                });

                document.addEventListener('keydown', function (e) {
                    if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) {
                        e.preventDefault();
                        if (window.matchMedia('(min-width: 1024px)').matches) gsFocus();
                        else gsOpenSheet();
                    }
                });

                window.gsFocus = function () { input.focus(); input.select(); };
                window.gsClear = function () {
                    input.value = '';
                    lastQuery = '';
                    wrap.classList.remove('has-query');
                    close();
                    input.focus();
                };
                window.gsOpenSheet = function () {
                    wrap.classList.add('is-sheet', 'is-open');
                    wrap.classList.remove('hidden');
                    setTimeout(function () { input.focus(); }, 30);
                };
                window.gsCloseSheet = function () {
                    wrap.classList.remove('is-sheet', 'is-open');
                    if (!window.matchMedia('(min-width: 1024px)').matches) wrap.classList.add('hidden');
                };
            })();
            </script>

        </div><!-- /topbar-left -->

        <div class="topbar-right">
            <button onclick="toggleDarkMode()" class="topbar-btn" aria-label="Switch between light and dark" title="Light / dark">
                <svg class="dark:hidden" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
                <svg class="hidden dark:block" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/></svg>
            </button>

            <a href="notifications.php" class="topbar-btn relative" aria-label="Notifications<?php echo $_unreadCount ? ' (' . (int)$_unreadCount . ' unread)' : ''; ?>" title="Notifications">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                <?php if ($_unreadCount > 0): ?>
                <span class="notif-count"><?php echo $_unreadCount > 99 ? '99+' : (int)$_unreadCount; ?></span>
                <?php endif; ?>
            </a>

            <?php if ($_qc): ?>
            <div class="quick-create-wrap">
                <button type="button" onclick="toggleMenu('quickCreateMenu')" data-menu-toggle id="qcBtn"
                        class="btn-primary hidden sm:inline-flex" style="height:36px" aria-haspopup="true" aria-controls="quickCreateMenu">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>
                    New
                </button>
                <button type="button" onclick="toggleMenu('quickCreateMenu')" data-menu-toggle class="topbar-btn is-primary sm:hidden" aria-label="Create">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>
                </button>
                <div id="quickCreateMenu" class="quick-create-menu" role="menu">
                    <p class="section-label px-2.5 pt-2 pb-1.5">Create</p>
                    <?php foreach ($_qc as [$_m, $_href, $_label, $_sub, $_tone, $_icon]): ?>
                    <a href="<?php echo htmlspecialchars($_href); ?>" role="menuitem">
                        <span class="qc-icon" style="background:<?php echo $_tone; ?>14;color:<?php echo $_tone; ?>">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?php echo $_icon; ?></svg>
                        </span>
                        <span class="min-w-0">
                            <span class="block"><?php echo htmlspecialchars($_label); ?></span>
                            <span class="qc-sub"><?php echo htmlspecialchars($_sub); ?></span>
                        </span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <span class="topbar-divider hidden md:block mx-1"></span>

            <div class="user-menu-wrap">
                <button type="button" class="user-menu-btn" onclick="toggleMenu('userMenu')" data-menu-toggle aria-haspopup="true" aria-controls="userMenu">
                    <span class="avatar avatar-sm"><?php echo htmlspecialchars($userInitial); ?></span>
                    <span class="hidden md:block leading-tight">
                        <span class="user-menu-name block max-w-[150px] truncate"><?php echo htmlspecialchars($userName); ?></span>
                        <span class="user-menu-role block"><?php echo htmlspecialchars($_roleLabel); ?></span>
                    </span>
                    <svg class="hidden md:block" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color:var(--text-subtle)"><path d="m6 9 6 6 6-6"/></svg>
                </button>
                <div id="userMenu" class="dropdown-menu" role="menu">
                    <div class="dropdown-head">
                        <p class="text-[13px] font-semibold truncate" style="color:var(--text)"><?php echo htmlspecialchars($userName); ?></p>
                        <?php if ($userEmail !== ''): ?><p class="text-[12px] truncate" style="color:var(--text-subtle)"><?php echo htmlspecialchars($userEmail); ?></p><?php endif; ?>
                    </div>
                    <a href="profile.php" class="dropdown-item" role="menuitem">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 3.6-8 8-8s8 4 8 8"/></svg>
                        My profile
                    </a>
                    <a href="notifications.php" class="dropdown-item" role="menuitem">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                        Notifications
                        <?php if ($_unreadCount > 0): ?><span class="badge badge-red ml-auto"><?php echo (int)$_unreadCount; ?></span><?php endif; ?>
                    </a>
                    <?php if ($role === 'admin'): ?>
                    <a href="settings.php" class="dropdown-item" role="menuitem">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                        Settings
                    </a>
                    <?php endif; ?>
                    <button type="button" class="dropdown-item" onclick="toggleDarkMode()" role="menuitem">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
                        <span data-theme-label>Dark mode</span>
                    </button>
                    <div class="dropdown-sep"></div>
                    <a href="logout.php" class="dropdown-item is-danger" role="menuitem">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
                        Sign out
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- Page content -->
    <main class="app-main">
