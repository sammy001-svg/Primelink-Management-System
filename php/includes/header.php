<?php
require_once __DIR__ . '/auth.php';
$user        = getCurrentUser($pdo);
$userName    = $user['full_name'] ?? ($_SESSION['email'] ?? 'User');
$userInitial = strtoupper(substr($userName, 0, 1));
$userRole    = $_SESSION['role'] ?? 'tenant';

// Breadcrumb map: page => [label, parent-label, parent-href]
$_breadcrumbMap = [
    'dashboard.php'          => ['Dashboard',           null,              null],
    'properties.php'         => ['Properties',          'Dashboard',       'dashboard.php'],
    'property_details.php'   => ['Property Details',    'Properties',      'properties.php'],
    'tenants.php'            => ['Tenants',             'Dashboard',       'dashboard.php'],
    'tenant_details.php'     => ['Tenant Details',      'Tenants',         'tenants.php'],
    'leases.php'             => ['Leases',              'Dashboard',       'dashboard.php'],
    'view_lease.php'         => ['Lease Details',       'Leases',          'leases.php'],
    'inspections.php'        => ['Unit Inspections',    'Leases',          'leases.php'],
    'inspection.php'         => ['Inspection Report',   'Inspections',     'inspections.php'],
    'maintenance.php'        => ['Maintenance',         'Dashboard',       'dashboard.php'],
    'financials.php'         => ['Financials',          'Dashboard',       'dashboard.php'],
    'tenant_payments.php'    => ['Tenant Payments',     'Financials',      'financials.php'],
    'landlord_payouts.php'   => ['Landlord Payouts',    'Financials',      'financials.php'],
    'expenses.php'           => ['Expenses',            'Financials',      'financials.php'],
    'journals.php'           => ['Journal Entries',     'Financials',      'financials.php'],
    'accounts.php'           => ['Chart of Accounts',   'Financials',      'financials.php'],
    'journal_entry.php'      => ['Journal Entry',       'Journal Entries', 'journals.php'],
    'reports.php'            => ['Reports & Analytics', 'Financials',      'financials.php'],
    'landlords.php'          => ['Landlords Registry',  'Dashboard',       'dashboard.php'],
    'tokens.php'             => ['Utility Tokens',      'Dashboard',       'dashboard.php'],
    'documents.php'          => ['Documents',           'Dashboard',       'dashboard.php'],
    'users.php'              => ['User Management',     'Dashboard',       'dashboard.php'],
    'permissions.php'        => ['Staff Permissions',   'User Management', 'users.php'],
    'audit_log.php'          => ['Audit Log',           'Dashboard',       'dashboard.php'],
    'settings.php'           => ['Settings',            'Dashboard',       'dashboard.php'],
    'hr.php'                 => ['HR & Personnel',      'Dashboard',       'dashboard.php'],
    'hr_employee.php'        => ['Employee Profile',    'HR & Personnel',  'hr.php'],
    'payroll.php'            => ['Payroll',             'Dashboard',       'dashboard.php'],
    'payroll_period.php'     => ['Payroll Run',         'Payroll',         'payroll.php'],
    'payroll_employee.php'   => ['Employee Pay',        'Payroll',         'payroll.php?tab=employees'],
    'payroll_final_dues.php' => ['Final Dues',          'Payroll',         'payroll.php?tab=exits'],
    'payroll_reports.php'    => ['Payroll Reports',     'Payroll',         'payroll.php?tab=reports'],
    'payslip.php'            => ['Payslip',             'Payroll',         'payroll.php'],
    'p9.php'                 => ['P9 Tax Form',         'Payroll',         'payroll.php'],
    'leave.php'              => ['Leave Management',    'Dashboard',       'dashboard.php'],
    'profile.php'            => ['My Profile',          'Dashboard',       'dashboard.php'],
    'notifications.php'      => ['Notifications',       'Dashboard',       'dashboard.php'],
    'vacancies.php'          => ['Vacancy Forecasting',  'Leases',          'leases.php'],
    'command_center.php'     => ['Command Center',       'Dashboard',       'dashboard.php'],
    'announcements.php'      => ['Announcements',         'Dashboard',       'dashboard.php'],
    'late_penalties.php'     => ['Late Penalties',        'Tenant Payments', 'tenant_payments.php'],
    'bulk_invoices.php'      => ['Bulk Invoice Generator','Tenant Payments', 'tenant_payments.php'],
    'view_statement.php'     => ['Tenant Statement',    'Financials',      'financials.php'],
    'landlord_statement.php' => ['My Statement',        'Dashboard',       'dashboard.php'],
    'landlord_tenants.php'   => ['My Tenants',          'Dashboard',       'dashboard.php'],
    'landlord_profile.php'   => ['Landlord Profile',    'Landlords',       'landlords.php'],
    'invoices.php'           => ['Invoices',            'Tenant Payments', 'tenant_payments.php'],
    'payouts.php'            => ['Payout Calculator',   'Financials',      'financials.php'],
    'bank_accounts.php'      => ['Collection Accounts', 'Financials',      'financials.php'],
    'reconciliations.php'    => ['Reconciliations',     'Financials',      'financials.php'],
    'bank_reconciliation.php'     => ['Bank Reconciliation',     'Reconciliations', 'reconciliations.php'],
    'creditor_reconciliation.php' => ['Creditor Reconciliation', 'Reconciliations', 'reconciliations.php'],
    'corrections_register.php' => ['Corrections Register', 'Financials',  'financials.php'],
    'sms_log.php'            => ['SMS Log',             'Dashboard',       'dashboard.php'],
    'payroll_exports.php'    => ['Payroll Exports',     'Payroll',         'payroll.php'],
    'appraisal.php'          => ['Appraisal',           'Payroll',         'payroll.php'],
    'my_invoices.php'        => ['My Invoices',         'Dashboard',       'dashboard.php'],
    'my_payments.php'        => ['My Payments',         'Dashboard',       'dashboard.php'],
    'view_invoice.php'       => ['Invoice',             'Tenant Payments', 'tenant_payments.php'],
    'view_receipt.php'       => ['Receipt',             'Tenant Payments', 'tenant_payments.php'],
];
$_curPage   = basename($_SERVER['PHP_SELF']);
$_crumb     = $_breadcrumbMap[$_curPage] ?? [isset($pageTitle) ? $pageTitle : ucfirst(str_replace(['.php','_'], ['',' '], $_curPage)), null, null];
?>
<!DOCTYPE html>
<html lang="en" id="html-root">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0b1222">
    <title><?php echo isset($pageTitle) ? htmlspecialchars($pageTitle) . " | Primelink" : "Primelink Management System"; ?></title>
    <script>
        // Light by default; dark when the user chose it. Set before anything paints.
        (function () {
            try { if (localStorage.getItem('theme') === 'dark') document.documentElement.classList.add('dark'); } catch (e) {}
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <script src="https://cdn.tailwindcss.com?plugins=forms"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>
    <link rel="stylesheet" href="css/style.css?v=4.0">
    <script>
        // Page markup expresses intent ("this is emphasised"); the design system
        // decides what emphasis looks like. Retuning the scale here restyles the
        // thousands of utility classes in the pages at once.
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    colors: {
                        'accent-green':  '#059669',
                        'accent-orange': '#c2410c',
                    },
                    fontFamily: {
                        sans:    ['Inter', 'system-ui', 'sans-serif'],
                        heading: ['Inter', 'system-ui', 'sans-serif'],
                    },
                    fontWeight: {
                        normal:    '400',
                        medium:    '500',
                        semibold:  '600',
                        bold:      '600',
                        extrabold: '650',
                        black:     '650',
                    },
                    letterSpacing: {
                        tighter: '-0.03em',
                        tight:   '-0.02em',
                        normal:  '0',
                        wide:    '0.01em',
                        wider:   '0.03em',
                        widest:  '0.05em',
                    },
                    fontSize: {
                        '2xs':  ['10.5px', '1.4'],
                        xs:     ['12px',   '1.45'],
                        sm:     ['13px',   '1.5'],
                        base:   ['13.5px', '1.55'],
                        lg:     ['15px',   '1.45'],
                        xl:     ['16.5px', '1.35'],
                        '2xl':  ['19px',   '1.3'],
                        '3xl':  ['23px',   '1.25'],
                        '4xl':  ['28px',   '1.2'],
                        '5xl':  ['34px',   '1.15'],
                    },
                    borderRadius: {
                        md:    '7px',
                        lg:    '9px',
                        xl:    '11px',
                        '2xl': '14px',
                        '3xl': '18px',
                    },
                    boxShadow: {
                        sm:      '0 1px 2px rgba(15,23,42,0.05)',
                        DEFAULT: '0 1px 2px rgba(15,23,42,0.04), 0 1px 3px rgba(15,23,42,0.04)',
                        md:      '0 1px 2px rgba(15,23,42,0.05), 0 2px 6px rgba(15,23,42,0.05)',
                        lg:      '0 4px 12px -2px rgba(15,23,42,0.08)',
                        xl:      '0 10px 24px -6px rgba(15,23,42,0.14)',
                        '2xl':   '0 20px 44px -12px rgba(15,23,42,0.22)',
                    },
                }
            }
        };
    </script>
</head>
<body class="min-h-screen font-sans antialiased">

<!-- ===== MOBILE DRAWER ===== -->
<div class="mobile-drawer" id="mobileDrawer" onclick="closeMobileDrawer(event)">
    <div class="drawer-overlay"></div>
    <div class="drawer-panel" id="drawerPanel">
        <div class="sidebar-brand">
            <div class="brand-mark">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
            </div>
            <div class="leading-tight min-w-0">
                <p class="brand-name">Primelink</p>
                <p class="brand-sub">Property Management</p>
            </div>
        </div>
        <?php include __DIR__ . '/sidebar_nav.php'; ?>
    </div>
</div>

<div class="flex min-h-screen">
