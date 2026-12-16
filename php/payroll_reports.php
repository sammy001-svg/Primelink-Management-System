<?php
/**
 * Payroll reports as Excel — Primelink Management System
 *
 *   ?report=department|variance|journal&period_id=…&format=xlsx
 *   ?report=annual&year=2026&metric=gross_pay&format=xlsx
 *
 * On screen they live in Payroll → Reports.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/payroll_reports.php';
require_once __DIR__ . '/includes/payslip_doc.php';
ensurePayrollExtras($pdo);

$report = (string)($_GET['report'] ?? 'department');
if (!isset(PAYROLL_REPORTS[$report])) $report = 'department';

if (($_GET['format'] ?? '') !== 'xlsx') {
    header('Location: payroll.php?' . http_build_query(['tab' => 'reports', 'report' => $report] + array_intersect_key($_GET, array_flip(['period_id', 'year', 'metric']))));
    exit();
}

$rep = payrollReportBuild($pdo, $report, $_GET);
if (!$rep) { header('Location: payroll.php?tab=reports&error=' . urlencode('Choose a payroll for the report.')); exit(); }
payrollReportXlsx($rep, payslipCompany($pdo));
