<?php
/** Payroll hub — the forms behind the quick actions. Expects payroll.php's variables. */

$empOptions = '';
foreach ($employees as $emp) {
    $empOptions .= '<option value="' . $e($emp['id']) . '" data-salary="' . (float)$emp['salary'] . '">'
                 . $e($emp['full_name'] . ($emp['staff_no'] ? ' · ' . $emp['staff_no'] : '')) . '</option>';
}
$monthChoices = '';
for ($i = -1; $i <= 12; $i++) {
    $t = strtotime(sprintf('%04d-%02d-01', $curYear, $curMonth) . " -{$i} months");
    $monthChoices .= '<option value="' . date('Y-m', $t) . '"' . ($i === 0 ? ' selected' : '') . '>' . date('F Y', $t) . '</option>';
}
$startChoices = '';
for ($i = 0; $i <= 12; $i++) {
    $t = strtotime(sprintf('%04d-%02d-01', $curYear, $curMonth) . " +{$i} months");
    $startChoices .= '<option value="' . date('Y-m', $t) . '">' . date('F Y', $t) . '</option>';
}
$back = 'payroll.php?tab=' . $tab;
?>

<!-- New payroll period -->
<div id="createPeriodModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:440px">
        <h3 class="text-lg font-bold mb-1" style="color:var(--text)">New payroll</h3>
        <p class="text-xs mb-4" style="color:var(--text-muted)">Create the month, then generate it once commissions, advances and leave for the month are in.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="create_period">
            <input type="hidden" name="_redirect" value="payroll.php">
            <div class="ph-grid2">
                <div>
                    <label class="ph-label">Month</label>
                    <select name="period_month" class="field-input">
                        <?php for ($m = 1; $m <= 12; $m++): ?><option value="<?php echo $m; ?>" <?php echo $m === $curMonth ? 'selected' : ''; ?>><?php echo monthName($m); ?></option><?php endfor; ?>
                    </select>
                </div>
                <div>
                    <label class="ph-label">Year</label>
                    <select name="period_year" class="field-input">
                        <?php for ($y = $curYear + 1; $y >= $curYear - 3; $y--): ?><option value="<?php echo $y; ?>" <?php echo $y === $curYear ? 'selected' : ''; ?>><?php echo $y; ?></option><?php endfor; ?>
                    </select>
                </div>
            </div>
            <div>
                <label class="ph-label">Notes (optional)</label>
                <textarea name="notes" rows="2" class="field-input" placeholder="e.g. Includes December bonus"></textarea>
            </div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('createPeriodModal')">Cancel</button>
                <button class="btn-primary">Create payroll</button>
            </div>
        </form>
    </div>
</div>

<!-- Commission -->
<div id="commissionModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:520px">
        <h3 class="text-lg font-bold mb-1" style="color:var(--text)">Record commission</h3>
        <p class="text-xs mb-4" style="color:var(--text-muted)">Paid with the chosen month's payroll once approved. Enter an amount, or a basis and a rate.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="save_commission">
            <input type="hidden" name="_redirect" value="payroll.php?tab=commissions">
            <div class="ph-grid2">
                <div><label class="ph-label">Employee</label><select name="employee_id" class="field-input" required><option value="">Choose…</option><?php echo $empOptions; ?></select></div>
                <div><label class="ph-label">Payroll month</label><select name="period" id="cm_period" class="field-input"><?php echo $monthChoices; ?></select></div>
            </div>
            <div class="ph-grid2">
                <div>
                    <label class="ph-label">Type</label>
                    <select name="commission_type" class="field-input">
                        <?php foreach (COMMISSION_TYPES as $t): ?><option><?php echo $e($t); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div><label class="ph-label">Reference (optional)</label><input name="reference" class="field-input" placeholder="Unit, deal or receipt no."></div>
            </div>
            <div><label class="ph-label">Description</label><input name="description" class="field-input" placeholder="e.g. Letting of B4, Salem Residence"></div>
            <div class="grid grid-cols-3 gap-3">
                <div><label class="ph-label">Basis (KSh)</label><input type="number" step="0.01" min="0" name="basis_amount" id="cm_basis" class="field-input" oninput="cmCalc()"></div>
                <div><label class="ph-label">Rate (%)</label><input type="number" step="0.01" min="0" name="rate" id="cm_rate" class="field-input" oninput="cmCalc()"></div>
                <div><label class="ph-label">Amount (KSh)</label><input type="number" step="0.01" min="0" name="amount" id="cm_amount" class="field-input" placeholder="auto"></div>
            </div>
            <?php if ($canEdit): ?>
            <label class="flex items-center gap-2 text-[12.5px]" style="color:var(--text)"><input type="checkbox" name="approve_now" value="1"> Approve now</label>
            <?php endif; ?>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('commissionModal')">Cancel</button>
                <button class="btn-primary">Save commission</button>
            </div>
        </form>
    </div>
</div>

<!-- Loan / advance -->
<div id="loanModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:540px">
        <h3 class="text-lg font-bold mb-1" style="color:var(--text)" id="ln_title">New staff loan</h3>
        <p class="text-xs mb-4" style="color:var(--text-muted)" id="ln_sub">Instalments come off pay each month from the start month until repaid.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="save_loan">
            <input type="hidden" name="kind" id="ln_kind" value="loan">
            <input type="hidden" name="_redirect" id="ln_back" value="payroll.php?tab=loans">
            <div><label class="ph-label">Employee</label><select name="employee_id" id="ln_emp" class="field-input" required onchange="lnCalc()"><option value="">Choose…</option><?php echo $empOptions; ?></select></div>
            <div class="ph-grid2">
                <div><label class="ph-label">Amount (KSh)</label><input type="number" step="0.01" min="1" name="principal" id="ln_principal" class="field-input" required oninput="lnCalc()"></div>
                <div class="ln-loan-only">
                    <label class="ph-label">Loan type</label>
                    <select name="loan_type" class="field-input"><?php foreach (LOAN_TYPES as $t): ?><option><?php echo $e($t); ?></option><?php endforeach; ?></select>
                </div>
            </div>
            <div class="grid grid-cols-3 gap-3">
                <div class="ln-loan-only"><label class="ph-label">Interest (flat %)</label><input type="number" step="0.01" min="0" max="100" name="interest_rate" id="ln_rate" value="0" class="field-input" oninput="lnCalc()"></div>
                <div><label class="ph-label">Instalments</label><input type="number" min="1" max="120" name="installments" id="ln_n" value="1" class="field-input" oninput="lnCalc()"></div>
                <div><label class="ph-label">Recover from</label><select name="start_month" class="field-input"><?php echo $startChoices; ?></select></div>
            </div>
            <div><label class="ph-label">Purpose</label><input name="purpose" class="field-input" placeholder="e.g. School fees, emergency"></div>
            <div id="ln_preview" class="rounded-lg p-3 text-[12.5px]" style="background:var(--surface-sunk);color:var(--text-muted)">Enter an amount to see the repayment.</div>
            <?php if ($canEdit): ?>
            <label class="flex items-center gap-2 text-[12.5px] ln-adv-only" style="color:var(--text)"><input type="checkbox" name="approve_now" value="1" checked> Approve now</label>
            <label class="flex items-center gap-2 text-[12.5px]" style="color:var(--text)"><input type="checkbox" name="disburse_now" value="1" id="ln_disb" onchange="document.getElementById('ln_disb_box').style.display = this.checked ? '' : 'none'"> Paid out to the employee now</label>
            <div id="ln_disb_box" class="space-y-3 rounded-lg p-3" style="display:none;background:var(--surface-sunk)">
                <div class="grid grid-cols-3 gap-3">
                    <div><label class="ph-label">Paid by</label><select name="disburse_method" class="field-input"><?php foreach (SALARY_PAY_METHODS as $m): ?><option><?php echo $e($m); ?></option><?php endforeach; ?></select></div>
                    <div><label class="ph-label">Date</label><input type="date" name="disbursed_on" value="<?php echo date('Y-m-d'); ?>" class="field-input"></div>
                    <div><label class="ph-label">Reference</label><input name="disburse_ref" class="field-input" maxlength="100"></div>
                </div>
                <?php echo renderBankAccountSelect($pdo, ['name' => 'disburse_account_id', 'id' => 'ln_disb_acct', 'label' => 'Paid from', 'label_class' => 'ph-label', 'class' => 'field-input', 'required' => false]); ?>
            </div>
            <?php endif; ?>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('loanModal')">Cancel</button>
                <button class="btn-primary" id="ln_submit">Save loan</button>
            </div>
        </form>
    </div>
</div>

<!-- Repayment -->
<div id="repayModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:440px">
        <h3 class="text-lg font-bold mb-1" style="color:var(--text)">Record repayment</h3>
        <p class="text-xs mb-4" style="color:var(--text-muted)" id="rp_sub"></p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="record_loan_payment">
            <input type="hidden" name="loan_id" id="rp_id">
            <input type="hidden" name="_redirect" value="<?php echo $e($back); ?>">
            <div class="ph-grid2">
                <div><label class="ph-label">Amount (KSh)</label><input type="number" step="0.01" min="1" name="amount" id="rp_amount" class="field-input" required></div>
                <div><label class="ph-label">Date</label><input type="date" name="paid_on" value="<?php echo date('Y-m-d'); ?>" class="field-input"></div>
            </div>
            <div class="ph-grid2">
                <div><label class="ph-label">Paid by</label><select name="method" class="field-input"><option>Cash</option><option>M-Pesa</option><option>Bank</option></select></div>
                <div><label class="ph-label">Note</label><input name="note" class="field-input" placeholder="Receipt / reference"></div>
            </div>
            <?php echo renderBankAccountSelect($pdo, ['id' => 'rp_account', 'label' => 'Received into', 'label_class' => 'ph-label', 'class' => 'field-input', 'required' => false]); ?>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('repayModal')">Cancel</button>
                <button class="btn-primary">Record repayment</button>
            </div>
        </form>
    </div>
</div>

<!-- Remittance paid -->
<div id="remitModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:440px">
        <h3 class="text-lg font-bold mb-1" style="color:var(--text)" id="rm_title">Mark as paid</h3>
        <p class="text-xs mb-4" style="color:var(--text-muted)">Keep the payment reference — the PRN, receipt or slip number — for your records and audits.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="record_remittance">
            <input type="hidden" name="period_id" id="rm_period">
            <input type="hidden" name="authority" id="rm_key">
            <input type="hidden" name="_redirect" id="rm_back" value="payroll.php?tab=statutory">
            <div class="ph-grid2">
                <div><label class="ph-label">Amount paid (KSh)</label><input type="number" step="0.01" min="0" name="amount" id="rm_amount" class="field-input" required></div>
                <div><label class="ph-label">Date paid</label><input type="date" name="paid_on" value="<?php echo date('Y-m-d'); ?>" class="field-input" required></div>
            </div>
            <div><label class="ph-label">Payment reference</label><input name="reference" class="field-input" placeholder="e.g. PRN 2026120912345" required></div>
            <div class="ph-grid2">
                <div><?php echo renderBankAccountSelect($pdo, ['id' => 'rm_account', 'label' => 'Paid from', 'label_class' => 'ph-label', 'class' => 'field-input', 'required' => false]); ?></div>
                <div><label class="ph-label">Paid by</label><select name="method" class="field-input"><?php foreach (SALARY_PAY_METHODS as $m): ?><option><?php echo $e($m); ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('remitModal')">Cancel</button>
                <button class="btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Start a review -->
<div id="appraisalModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:480px">
        <h3 class="text-lg font-bold mb-1" style="color:var(--text)">Start a performance review</h3>
        <p class="text-xs mb-4" style="color:var(--text-muted)">Opens with a starting set of KPIs you can change before scoring.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="create_appraisal">
            <input type="hidden" name="_redirect" value="payroll.php?tab=performance">
            <div><label class="ph-label">Employee</label><select name="employee_id" id="ap_emp" class="field-input" required><option value="">Choose…</option><?php echo $empOptions; ?></select></div>
            <div><label class="ph-label">Review</label><input name="title" class="field-input" required value="<?php echo $e('Q' . (int)ceil($curMonth / 3) . ' ' . $curYear . ' review'); ?>"></div>
            <div class="ph-grid2">
                <div><label class="ph-label">From</label><input type="date" name="period_start" class="field-input" value="<?php echo date('Y-m-d', mktime(0, 0, 0, (int)(floor(($curMonth - 1) / 3) * 3 + 1), 1, $curYear)); ?>"></div>
                <div><label class="ph-label">To</label><input type="date" name="period_end" class="field-input" value="<?php echo date('Y-m-t', mktime(0, 0, 0, (int)(floor(($curMonth - 1) / 3) * 3 + 3), 1, $curYear)); ?>"></div>
            </div>
            <div><label class="ph-label">Reviewer</label><input name="reviewer" class="field-input" placeholder="Line manager"></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('appraisalModal')">Cancel</button>
                <button class="btn-primary">Open review</button>
            </div>
        </form>
    </div>
</div>


<!-- Pay out a loan or advance -->
<div id="disburseModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:460px">
        <h3>Record the payout</h3>
        <p id="ds_sub">When and how the money was paid to the employee. It is posted to staff loans and leaves the account chosen.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="disburse_loan">
            <input type="hidden" name="loan_id" id="ds_id">
            <input type="hidden" name="_redirect" value="<?php echo $e($back); ?>">
            <div class="ph-grid2">
                <div><label class="ph-label">Paid by</label><select name="disburse_method" class="field-input"><?php foreach (SALARY_PAY_METHODS as $m): ?><option><?php echo $e($m); ?></option><?php endforeach; ?></select></div>
                <div><label class="ph-label">Date</label><input type="date" name="disbursed_on" value="<?php echo date('Y-m-d'); ?>" class="field-input" required></div>
            </div>
            <?php echo renderBankAccountSelect($pdo, ['name' => 'disburse_account_id', 'id' => 'ds_account', 'label' => 'Paid from', 'label_class' => 'ph-label', 'class' => 'field-input', 'required' => false]); ?>
            <div><label class="ph-label">Reference</label><input name="disburse_ref" class="field-input" maxlength="100" placeholder="Cheque, M-Pesa or transfer reference"></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('disburseModal')">Cancel</button>
                <button class="btn-primary">Record payout</button>
            </div>
        </form>
    </div>
</div>

<?php
$fdLeave = [];
foreach ($employees as $emp) $fdLeave[$emp['id']] = finalDuesLeaveDays($pdo, (string)$emp['id'], $curYear);
$fdMonths = '';
for ($i = -1; $i <= 3; $i++) {
    $t = strtotime(date('Y-m-01') . " {$i} months");
    $fdMonths .= '<option value="' . date('Y-m', $t) . '"' . ($i === 0 ? ' selected' : '') . '>' . date('F Y', $t) . '</option>';
}
?>
<!-- Final dues -->
<div id="finalDuesModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:620px">
        <h3>Start final dues</h3>
        <p>Saved as a draft to check before approving. Salary to the last day is worked out by the payroll; these are the extras.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="save_final_dues">
            <input type="hidden" name="_redirect" value="payroll.php?tab=exits">
            <div class="ph-grid2">
                <div>
                    <label class="ph-label">Employee</label>
                    <select name="employee_id" id="fd_emp" class="field-input" required onchange="fdPrefill()">
                        <option value="">Choose…</option>
                        <?php foreach ($employees as $emp): ?>
                        <option value="<?php echo $e($emp['id']); ?>" data-leave="<?php echo $e($fdLeave[$emp['id']] ?? 0); ?>" data-salary="<?php echo (float)$emp['salary']; ?>"><?php echo $e($emp['full_name'] . ($emp['staff_no'] ? ' · ' . $emp['staff_no'] : '')); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ph-label">Reason for leaving</label>
                    <select name="exit_reason" id="fd_reason" class="field-input" onchange="fdPrefill()"><?php foreach (FINAL_EXIT_REASONS as $r): ?><option><?php echo $e($r); ?></option><?php endforeach; ?></select>
                </div>
            </div>
            <div class="ph-grid2">
                <div><label class="ph-label">Last day of work</label><input type="date" name="exit_date" class="field-input" value="<?php echo date('Y-m-d'); ?>" required></div>
                <div><label class="ph-label">Pay with payroll for</label><select name="pay_month" class="field-input"><?php echo $fdMonths; ?></select></div>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div><label class="ph-label">Leave days due</label><input type="number" step="0.5" min="0" name="leave_days" id="fd_leave" class="field-input" value="0"></div>
                <div><label class="ph-label">Notice in lieu (days)</label><input type="number" step="0.5" min="0" name="notice_days" class="field-input" value="0"></div>
                <div><label class="ph-label">Severance days / year</label><input type="number" step="0.5" min="0" name="severance_days" id="fd_sev" class="field-input" value="0"></div>
                <div><label class="ph-label">Gratuity days / year</label><input type="number" step="0.5" min="0" name="gratuity_days" class="field-input" value="0"></div>
            </div>
            <div class="ph-grid2">
                <div><label class="ph-label">Other dues (KSh)</label><input type="number" step="0.01" min="0" name="other_earnings" class="field-input" value="0"><input name="other_earnings_note" class="field-input mt-2" maxlength="255" placeholder="What for, e.g. December bonus"></div>
                <div><label class="ph-label">Other recoveries (KSh)</label><input type="number" step="0.01" min="0" name="other_deductions" class="field-input" value="0"><input name="other_deductions_note" class="field-input mt-2" maxlength="255" placeholder="e.g. Laptop not returned"></div>
            </div>
            <label class="flex items-center gap-2 text-[12.5px]" style="color:var(--text)"><input type="checkbox" name="recover_loans" value="1" checked> Recover loans and advances still owing from the dues</label>
            <div><label class="ph-label">Notes</label><textarea name="notes" rows="2" class="field-input" placeholder="Anything the approver should know"></textarea></div>
            <div id="fd_hint" class="rounded-lg p-3 text-[12px]" style="background:var(--surface-sunk);color:var(--text-muted)">Leave days come from the employee's annual leave balance; redundancy fills in the legal minimum of 15 days' pay per completed year.</div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('finalDuesModal')">Cancel</button>
                <button class="btn-primary">Save draft</button>
            </div>
        </form>
    </div>
</div>

<script>
function money(v) { return 'KSh ' + (Math.round(v * 100) / 100).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

function openCommission(month) {
    if (month) document.getElementById('cm_period').value = month;
    openModal('commissionModal');
}
function cmCalc() {
    var b = parseFloat(document.getElementById('cm_basis').value), r = parseFloat(document.getElementById('cm_rate').value);
    var a = document.getElementById('cm_amount');
    a.placeholder = (b > 0 && r > 0) ? (Math.round(b * r) / 100).toFixed(2) : 'auto';
}

function openLoanModal(kind) {
    var adv = kind === 'advance';
    document.getElementById('ln_kind').value = kind;
    document.getElementById('ln_back').value = 'payroll.php?tab=' + (adv ? 'advances' : 'loans');
    document.getElementById('ln_title').textContent = adv ? 'New salary advance' : 'New staff loan';
    document.getElementById('ln_sub').textContent = adv
        ? 'Paid out now and recovered from pay — in one month, or spread over a few.'
        : 'Instalments come off pay each month from the start month until repaid.';
    document.getElementById('ln_submit').textContent = adv ? 'Save advance' : 'Save loan';
    document.querySelectorAll('.ln-loan-only').forEach(function (el) { el.style.display = adv ? 'none' : ''; });
    document.querySelectorAll('.ln-adv-only').forEach(function (el) { el.style.display = adv ? '' : 'none'; });
    if (adv) document.getElementById('ln_rate').value = 0;
    lnCalc();
    openModal('loanModal');
}
function lnCalc() {
    var p = parseFloat(document.getElementById('ln_principal').value) || 0;
    var r = parseFloat(document.getElementById('ln_rate').value) || 0;
    var n = Math.max(1, parseInt(document.getElementById('ln_n').value, 10) || 1);
    var box = document.getElementById('ln_preview');
    if (p <= 0) { box.textContent = 'Enter an amount to see the repayment.'; return; }
    var total = p * (1 + r / 100), inst = Math.ceil(total / n * 100) / 100;
    var sel = document.getElementById('ln_emp'), opt = sel.options[sel.selectedIndex];
    var salary = opt ? parseFloat(opt.getAttribute('data-salary')) || 0 : 0;
    var share = salary > 0 ? ' — ' + Math.round(inst / salary * 100) + '% of basic pay' : '';
    box.innerHTML = '<b style="color:var(--text)">' + money(inst) + '</b> a month for ' + n + ' month' + (n > 1 ? 's' : '') +
        share + '. Total repayable ' + money(total) + (r > 0 ? ' (interest ' + money(total - p) + ')' : '') + '.' +
        (salary > 0 && inst > salary / 2 ? '<br><span style="color:#dc2626">Payroll keeps take-home pay at a third of gross, so recovery may take longer.</span>' : '');
}

function openRepayment(l) {
    document.getElementById('rp_id').value = l.id;
    document.getElementById('rp_amount').value = l.balance;
    document.getElementById('rp_amount').max = l.balance;
    document.getElementById('rp_sub').textContent = (l.ref || '') + ' · ' + l.name + ' · ' + money(l.balance) + ' outstanding';
    openModal('repayModal');
}

function openRemit(r) {
    document.getElementById('rm_period').value = r.period;
    document.getElementById('rm_key').value = r.key;
    document.getElementById('rm_amount').value = r.amount;
    document.getElementById('rm_title').textContent = r.label + ' — mark as paid';
    document.getElementById('rm_back').value = 'payroll.php?tab=statutory&period_id=' + encodeURIComponent(r.period);
    openModal('remitModal');
}

function openDisburse(l) {
    document.getElementById('ds_id').value = l.id;
    document.getElementById('ds_sub').textContent = (l.ref || '') + ' · ' + l.name + ' · ' + money(l.principal) + ' — when and how it was paid. It is posted to staff loans and leaves the account chosen.';
    openModal('disburseModal');
}

function openFinalDues(empId) {
    if (empId) document.getElementById('fd_emp').value = empId;
    fdPrefill();
    openModal('finalDuesModal');
}
function fdPrefill() {
    var sel = document.getElementById('fd_emp'), opt = sel.options[sel.selectedIndex];
    if (opt && opt.value) document.getElementById('fd_leave').value = opt.getAttribute('data-leave') || 0;
    var sev = document.getElementById('fd_sev');
    if (document.getElementById('fd_reason').value === 'Redundancy') { if (!(parseFloat(sev.value) > 0)) sev.value = 15; }
    else if (parseFloat(sev.value) === 15) sev.value = 0;
    var salary = opt ? parseFloat(opt.getAttribute('data-salary')) || 0 : 0;
    if (salary) document.getElementById('fd_hint').innerHTML = 'Daily rate <b style="color:var(--text)">' + money(salary / <?php echo json_encode(payrollRateBases($pdo)['days']); ?>) + '</b> (basic ÷ <?php echo json_encode(payrollRateBases($pdo)['days']); ?>). Leave days come from the annual leave balance; redundancy fills in 15 days per completed year.';
}

function openAppraisal(empId) {
    if (empId) document.getElementById('ap_emp').value = empId;
    openModal('appraisalModal');
}
</script>
