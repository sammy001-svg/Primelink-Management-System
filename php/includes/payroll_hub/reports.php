<?php
/**
 * Payroll hub — Reports. Expects payroll.php's variables.
 */

require_once __DIR__ . '/../payroll_reports.php';

$rpType   = isset(PAYROLL_REPORTS[$_GET['report'] ?? '']) ? (string)$_GET['report'] : 'department';
$rpPeriod = (string)($_GET['period_id'] ?? '');
$rpRuns   = array_values(array_filter($periods, fn($p) => (int)$p['entry_count'] > 0));
if ($rpPeriod === '' && $rpRuns) $rpPeriod = (string)$rpRuns[0]['id'];
$rpYear   = (int)($_GET['year'] ?? $curYear) ?: $curYear;
$rpMetric = (string)($_GET['metric'] ?? 'gross_pay');
$rpQuery  = ['period_id' => $rpPeriod, 'year' => $rpYear, 'metric' => $rpMetric];
$rep      = ($rpType === 'annual' || $rpPeriod !== '') ? payrollReportBuild($pdo, $rpType, $rpQuery) : null;
$fmt      = function ($v, string $kind) {
    if ($kind === 'money') return abs((float)$v) < 0.005 ? '—' : ((float)$v < 0 ? '(' . number_format(-(float)$v, 2) . ')' : number_format((float)$v, 2));
    if ($kind === 'int')   return number_format((float)$v);
    if ($kind === 'pct')   return number_format((float)$v, 1) . '%';
    return (string)$v;
};
?>

<div class="space-y-5">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <?php foreach (PAYROLL_REPORTS as $key => [$title, $about]): ?>
        <a href="payroll.php?tab=reports&report=<?php echo $key; ?>" class="ph-card p-4 transition-colors" style="<?php echo $rpType === $key ? 'border-color:var(--accent);box-shadow:0 0 0 3px rgba(5,150,105,.12)' : ''; ?>">
            <div class="text-[13px] font-bold" style="color:var(--text)"><?php echo $e($title); ?></div>
            <div class="text-[11.5px] mt-0.5" style="color:var(--text-subtle)"><?php echo $e($about); ?></div>
        </a>
        <?php endforeach; ?>
    </div>

    <div class="ph-card overflow-hidden">
        <div class="ph-card-h flex-wrap">
            <div>
                <div class="ph-card-t"><?php echo $e($rep['title'] ?? PAYROLL_REPORTS[$rpType][0]); ?></div>
                <div class="ph-card-s"><?php echo $e($rep['subtitle'] ?? PAYROLL_REPORTS[$rpType][1]); ?></div>
            </div>
            <form method="GET" class="flex flex-wrap items-center gap-2">
                <input type="hidden" name="tab" value="reports">
                <input type="hidden" name="report" value="<?php echo $e($rpType); ?>">
                <?php if ($rpType === 'annual'): ?>
                <select name="year" class="field-input" style="width:110px" onchange="this.form.submit()">
                    <?php for ($y = $curYear + 1; $y >= $curYear - 5; $y--): ?><option <?php echo $y === $rpYear ? 'selected' : ''; ?>><?php echo $y; ?></option><?php endfor; ?>
                </select>
                <select name="metric" class="field-input" style="width:170px" onchange="this.form.submit()">
                    <?php foreach (($rep['metrics'] ?? []) as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo ($rep['metric'] ?? '') === $k ? 'selected' : ''; ?>><?php echo $e($l); ?></option><?php endforeach; ?>
                </select>
                <?php else: ?>
                <select name="period_id" class="field-input" style="width:190px" onchange="this.form.submit()">
                    <?php if (!$rpRuns): ?><option value="">No payroll generated yet</option><?php endif; ?>
                    <?php foreach ($rpRuns as $p): ?>
                    <option value="<?php echo $e($p['id']); ?>" <?php echo $p['id'] === $rpPeriod ? 'selected' : ''; ?>><?php echo $e(periodLabel((int)$p['period_year'], (int)$p['period_month']) . ($p['status'] === 'Finalised' ? '' : ' (' . strtolower($p['status']) . ')')); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
                <?php if ($rep): ?>
                <a class="btn-ghost" href="payroll_reports.php?<?php echo $e(http_build_query(['report' => $rpType] + $rpQuery + ['format' => 'xlsx'])); ?>">Download Excel</a>
                <?php endif; ?>
            </form>
        </div>
        <?php if (!$rep || !$rep['rows']): ?>
        <div class="ph-empty"><b>Nothing to show</b><?php echo $rpType === 'annual' ? 'Approved payrolls for the year appear here.' : 'Choose a payroll that has been generated.'; ?></div>
        <?php else: ?>
        <div class="overflow-x-auto" style="max-height:70vh">
            <table class="ph-reg">
                <thead><tr><?php foreach ($rep['columns'] as [$l, $k]): ?><th style="<?php echo $k === 'text' ? 'text-align:left' : ''; ?>"><?php echo $e($l); ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($rep['rows'] as $row): ?>
                <tr>
                    <?php foreach ($rep['columns'] as $i => [, $k]): $v = $row[$i] ?? ''; ?>
                    <td style="<?php echo $k === 'text' ? 'text-align:left;white-space:normal' : ''; ?><?php echo $k === 'money' && (float)$v < 0 ? ';color:#b91c1c' : ''; ?>"><?php echo $e($fmt($v, $k)); ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><?php foreach ($rep['columns'] as $i => [, $k]): $v = $rep['totals'][$i] ?? ''; ?><td style="<?php echo $k === 'text' ? 'text-align:left' : ''; ?>"><?php echo $e($v === '' ? '' : $fmt($v, $k)); ?></td><?php endforeach; ?></tr></tfoot>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
