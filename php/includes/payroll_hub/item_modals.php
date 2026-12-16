<?php
/**
 * Pay item pop-ups, shared by the payroll hub, a payroll run and an
 * employee's pay record:
 *   variationModal     a one-off item for one month (overtime, bonus, arrears, absence…)
 *   employeeItemModal  an item paid or deducted every month
 *   payItemModal       an item in the catalogue
 *
 * Expects $pdo, $e (escaper), $employees (id, full_name, staff_no, salary)
 * and optionally $imBack (where to come back to), $imMonth ('YYYY-MM').
 */

$imItems  = payItems($pdo, true);
$imBack   = $imBack  ?? ('payroll.php?tab=' . ($tab ?? 'items'));
$imMonth  = $imMonth ?? date('Y-m');
$imRates  = payrollRateBases($pdo);
$imGroups = [];
foreach ($imItems as $it) $imGroups[PAY_ITEM_KINDS[$it['kind']] ?? $it['kind']][] = $it;

$imItemOptions = '';
foreach ($imGroups as $group => $list) {
    $imItemOptions .= '<optgroup label="' . $e($group) . 's">';
    foreach ($list as $it) {
        $imItemOptions .= '<option value="' . $e($it['id']) . '" data-calc="' . $e($it['calc']) . '" data-kind="' . $e($it['kind'])
            . '" data-rate="' . $e($it['default_rate'] ?? '') . '" data-amount="' . $e($it['default_amount'] ?? '')
            . '" data-tax="' . $e(payItemTaxLabel($it)) . '">' . $e($it['name']) . '</option>';
    }
    $imItemOptions .= '</optgroup>';
}
$imEmpOptions = '';
foreach ($employees as $emp) {
    $imEmpOptions .= '<option value="' . $e($emp['id']) . '" data-salary="' . (float)$emp['salary'] . '">'
                   . $e($emp['full_name'] . (!empty($emp['staff_no']) ? ' · ' . $emp['staff_no'] : '')) . '</option>';
}
$imMonths = '';
for ($i = -2; $i <= 6; $i++) {
    $t = strtotime(date('Y-m-01') . " {$i} months");
    $imMonths .= '<option value="' . date('Y-m', $t) . '"' . (date('Y-m', $t) === $imMonth ? ' selected' : '') . '>' . date('F Y', $t) . '</option>';
}
?>

<!-- One-off item for a month -->
<div id="variationModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:560px">
        <h3>Add to a month's pay</h3>
        <p>Overtime, a bonus, arrears, per diem or a one-off deduction. It is included when the month's payroll is generated.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4" oninput="imCalc('vr')" onchange="imCalc('vr')">
            <input type="hidden" name="action" value="save_variation">
            <input type="hidden" name="_redirect" value="<?php echo $e($imBack); ?>">
            <div class="ph-grid2">
                <div>
                    <label class="ph-label">Employee</label>
                    <select name="employee_id" id="vr_emp" class="field-input" required>
                        <option value="">Choose…</option>
                        <option value="__all__">Everyone on the payroll</option>
                        <?php echo $imEmpOptions; ?>
                    </select>
                </div>
                <div><label class="ph-label">Payroll month</label><select name="period" id="vr_period" class="field-input"><?php echo $imMonths; ?></select></div>
            </div>
            <div>
                <label class="ph-label">Item</label>
                <select name="item_id" id="vr_item" class="field-input" required><option value="">Choose…</option><?php echo $imItemOptions; ?></select>
                <div id="vr_tax" class="text-[11.5px] mt-1" style="color:var(--text-subtle)"></div>
            </div>
            <div class="grid grid-cols-3 gap-3">
                <div class="vr-qty"><label class="ph-label" id="vr_qty_l">Hours</label><input type="number" step="0.01" min="0" name="quantity" id="vr_qty" class="field-input"></div>
                <div class="vr-rate"><label class="ph-label" id="vr_rate_l">Multiplier</label><input type="number" step="0.0001" min="0" name="rate" id="vr_rate" class="field-input"></div>
                <div class="vr-amt"><label class="ph-label">Amount (KSh)</label><input type="number" step="0.01" min="0" name="amount" id="vr_amt" class="field-input"></div>
            </div>
            <div><label class="ph-label">Note (shown on the payslip record)</label><input name="note" class="field-input" maxlength="255" placeholder="e.g. Weekend inspections, 12–13 Dec"></div>
            <div id="vr_est" class="rounded-lg p-3 text-[12.5px]" style="background:var(--surface-sunk);color:var(--text-muted)">Choose an employee and an item.</div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('variationModal')">Cancel</button>
                <button class="btn-primary">Add to payroll</button>
            </div>
        </form>
    </div>
</div>

<!-- Item every month -->
<div id="employeeItemModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:560px">
        <h3 id="ei_title">Set up a recurring item</h3>
        <p>Paid or deducted every month from the start month — pension, SACCO, an acting allowance, a car benefit.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4" oninput="imCalc('ei')" onchange="imCalc('ei')">
            <input type="hidden" name="action" value="save_employee_item">
            <input type="hidden" name="ei_id" id="ei_id">
            <input type="hidden" name="_redirect" value="<?php echo $e($imBack); ?>">
            <div class="ph-grid2">
                <div><label class="ph-label">Employee</label><select name="employee_id" id="ei_emp" class="field-input" required><option value="">Choose…</option><?php echo $imEmpOptions; ?></select></div>
                <div>
                    <label class="ph-label">Item</label>
                    <select name="item_id" id="ei_item" class="field-input" required><option value="">Choose…</option><?php echo $imItemOptions; ?></select>
                </div>
            </div>
            <div id="ei_tax" class="text-[11.5px] -mt-2" style="color:var(--text-subtle)"></div>
            <div class="grid grid-cols-3 gap-3">
                <div class="ei-qty"><label class="ph-label" id="ei_qty_l">Hours</label><input type="number" step="0.01" min="0" name="quantity" id="ei_qty" class="field-input"></div>
                <div class="ei-rate"><label class="ph-label" id="ei_rate_l">Rate</label><input type="number" step="0.0001" min="0" name="rate" id="ei_rate" class="field-input"></div>
                <div class="ei-amt"><label class="ph-label">Monthly amount (KSh)</label><input type="number" step="0.01" min="0" name="amount" id="ei_amt" class="field-input"></div>
            </div>
            <div class="ph-grid2">
                <div><label class="ph-label">From</label><input type="month" name="start_month" id="ei_start" class="field-input" value="<?php echo $e($imMonth); ?>" required></div>
                <div><label class="ph-label">Until (optional)</label><input type="month" name="end_month" id="ei_end" class="field-input"></div>
            </div>
            <div><label class="ph-label">Note</label><input name="note" id="ei_note" class="field-input" maxlength="255" placeholder="e.g. Acting Property Manager while J. Otieno is on leave"></div>
            <div id="ei_est" class="rounded-lg p-3 text-[12.5px]" style="background:var(--surface-sunk);color:var(--text-muted)">Choose an employee and an item.</div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('employeeItemModal')">Cancel</button>
                <button class="btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Catalogue item -->
<div id="payItemModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:560px">
        <h3 id="pi_title">New pay item</h3>
        <p>How it is worked out and taxed. Statutory deductions follow automatically from whether it is taxable.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4" onchange="piToggle()">
            <input type="hidden" name="action" value="save_pay_item">
            <input type="hidden" name="item_id" id="pi_id">
            <input type="hidden" name="_redirect" value="<?php echo $e($imBack); ?>">
            <div class="grid grid-cols-3 gap-3">
                <div><label class="ph-label">Code</label><input name="code" id="pi_code" class="field-input" maxlength="20" required placeholder="e.g. NIGHT" style="text-transform:uppercase"></div>
                <div class="col-span-2"><label class="ph-label">Name</label><input name="name" id="pi_name" class="field-input" maxlength="100" required placeholder="e.g. Night shift allowance"></div>
            </div>
            <div class="ph-grid2">
                <div>
                    <label class="ph-label">Type</label>
                    <select name="kind" id="pi_kind" class="field-input"><?php foreach (PAY_ITEM_KINDS as $k => $l): ?><option value="<?php echo $k; ?>"><?php echo $e($l); ?></option><?php endforeach; ?></select>
                </div>
                <div>
                    <label class="ph-label">Worked out as</label>
                    <select name="calc" id="pi_calc" class="field-input"><?php foreach (PAY_ITEM_CALCS as $k => $l): ?><option value="<?php echo $k; ?>"><?php echo $e($l); ?></option><?php endforeach; ?></select>
                </div>
            </div>
            <div class="ph-grid2">
                <div class="pi-earn">
                    <label class="ph-label">Tax</label>
                    <select name="taxable" id="pi_taxable" class="field-input"><option value="1">Taxable pay</option><option value="0">Not taxable (reimbursement)</option></select>
                </div>
                <div class="pi-ded">
                    <label class="ph-label">Tax treatment</label>
                    <select name="tax_treatment" id="pi_treat" class="field-input"><?php foreach (PAY_ITEM_TAX as $k => $l): ?><option value="<?php echo $k; ?>"><?php echo $e($l); ?></option><?php endforeach; ?></select>
                </div>
                <div>
                    <label class="ph-label" id="pi_rate_l">Default rate</label>
                    <input type="number" step="0.0001" min="0" name="default_rate" id="pi_rate" class="field-input">
                </div>
            </div>
            <div><label class="ph-label">Description</label><input name="description" id="pi_desc" class="field-input" maxlength="255"></div>
            <div class="flex flex-wrap gap-x-6 gap-y-2 text-[12.5px]" style="color:var(--text)">
                <label class="flex items-center gap-2"><input type="checkbox" name="prorate" id="pi_prorate" value="1"> Scale for part months</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="active" id="pi_active" value="1" checked> In use</label>
            </div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('payItemModal')">Cancel</button>
                <button class="btn-primary">Save item</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var HOURS = <?php echo json_encode($imRates['hours']); ?>, DAYS = <?php echo json_encode($imRates['days']); ?>;
    function $(id) { return document.getElementById(id); }
    function money(v) { return 'KSh ' + (Math.round(v * 100) / 100).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function show(sel, on) { document.querySelectorAll(sel).forEach(function (el) { el.style.display = on ? '' : 'none'; }); }

    /** Show the fields an item needs and what it comes to. p = 'vr' | 'ei'. */
    window.imCalc = function (p) {
        var item = $(p + '_item'), opt = item.options[item.selectedIndex];
        var emp = $(p + '_emp'), eo = emp.options[emp.selectedIndex];
        var calc = opt ? opt.getAttribute('data-calc') : '', est = $(p + '_est');
        var salary = eo ? parseFloat(eo.getAttribute('data-salary')) || 0 : 0;
        show('.' + p + '-qty', calc === 'hours' || calc === 'days');
        show('.' + p + '-rate', calc && calc !== 'fixed');
        show('.' + p + '-amt', !calc || calc === 'fixed');
        $(p + '_qty_l').textContent = calc === 'days' ? 'Days' : 'Hours';
        $(p + '_rate_l').textContent = calc === 'percent' ? '% of basic' : (calc === 'hours' ? 'Multiplier' : 'Rate per day (KSh)');
        var rate = $(p + '_rate');
        rate.placeholder = opt && opt.getAttribute('data-rate') ? opt.getAttribute('data-rate') : (calc === 'days' ? 'daily rate' : '');
        $(p + '_tax').textContent = opt && opt.value ? opt.getAttribute('data-tax') : '';
        if (!opt || !opt.value) { est.textContent = 'Choose an employee and an item.'; return; }

        var q = parseFloat($(p + '_qty').value) || 0, r = parseFloat(rate.value);
        if (isNaN(r)) r = parseFloat(opt.getAttribute('data-rate'));
        var a = parseFloat($(p + '_amt').value) || 0, v = null, how = '';
        if (calc === 'fixed') { v = a; }
        else if (calc === 'percent') { if (salary) { v = salary * (r || 0) / 100; how = (r || 0) + '% of ' + money(salary); } }
        else if (calc === 'hours') { if (salary) { var hr = salary / HOURS; v = q * hr * (r || 1); how = q + ' h × ' + money(hr) + ' an hour × ' + (r || 1); } }
        else if (calc === 'days') { var d = (r > 0) ? r : (salary ? salary / DAYS : 0); if (d) { v = q * d; how = q + ' days × ' + money(d); } }
        if (v === null) { est.textContent = emp.value === '__all__' ? 'Worked out for each person from their own basic pay.' : 'Choose the employee to see the amount.'; return; }
        est.innerHTML = '<b style="color:var(--text)">' + money(v) + '</b>' + (how ? ' — ' + how : '')
            + (p === 'ei' && calc === 'percent' ? ' a month, on basic actually paid' : '');
    };

    window.openVariation = function (empId, month, itemId) {
        if (empId) $('vr_emp').value = empId;
        if (month && $('vr_period').querySelector('option[value="' + month + '"]')) $('vr_period').value = month;
        if (itemId) $('vr_item').value = itemId;
        imCalc('vr');
        openModal('variationModal');
    };
    window.openEmployeeItem = function (row) {
        row = row || {};
        $('ei_title').textContent = row.id ? 'Change recurring item' : 'Set up a recurring item';
        $('ei_id').value = row.id || '';
        $('ei_emp').value = row.employee_id || '';
        $('ei_item').value = row.item_id || '';
        $('ei_qty').value = row.quantity || '';
        $('ei_rate').value = row.rate || '';
        $('ei_amt').value = row.amount || '';
        $('ei_start').value = row.start || '<?php echo $e($imMonth); ?>';
        $('ei_end').value = row.end || '';
        $('ei_note').value = row.note || '';
        imCalc('ei');
        openModal('employeeItemModal');
    };
    window.openPayItem = function (it) {
        it = it || {};
        $('pi_title').textContent = it.id ? 'Edit ' + it.name : 'New pay item';
        $('pi_id').value = it.id || '';
        $('pi_code').value = it.code || '';
        $('pi_name').value = it.name || '';
        $('pi_kind').value = it.kind || 'earning';
        $('pi_calc').value = it.calc || 'fixed';
        $('pi_taxable').value = String(it.taxable === undefined ? 1 : it.taxable);
        $('pi_treat').value = it.tax_treatment || 'none';
        $('pi_rate').value = it.default_rate || '';
        $('pi_desc').value = it.description || '';
        $('pi_prorate').checked = String(it.prorate) === '1';
        $('pi_active').checked = it.active === undefined || String(it.active) === '1';
        piToggle();
        openModal('payItemModal');
    };
    window.piToggle = function () {
        var kind = $('pi_kind').value, calc = $('pi_calc').value;
        show('.pi-earn', kind === 'earning');
        show('.pi-ded', kind === 'deduction');
        $('pi_rate_l').textContent = calc === 'percent' ? 'Default % of basic' : (calc === 'hours' ? 'Multiplier (e.g. 1.5)' : (calc === 'days' ? 'Rate per day (blank = daily rate)' : 'Default rate (not used)'));
        $('pi_rate').disabled = calc === 'fixed';
    };
})();
</script>
