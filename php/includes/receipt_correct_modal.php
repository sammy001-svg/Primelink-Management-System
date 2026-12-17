<?php
/**
 * The "Correct receipt" pop-up. Include once on a page; open it with
 * openReceiptCorrect(receiptId). A page address with ?correct=<id> opens it
 * straight away.
 *
 * Expects $rcBack: where to come back to after saving (a page of this app,
 * relative to php/, e.g. "tenant_details.php?id=…&tab=receipts").
 */
require_once __DIR__ . '/receipt_corrections.php';
$rcBack = $rcBack ?? 'corrections_register.php';
?>
<style>
#receiptCorrectModal [hidden] { display:none !important; }
.rc-lines { border:1px solid var(--border); border-radius:12px; overflow:hidden; }
.rc-lines div { display:flex; justify-content:space-between; gap:12px; padding:8px 12px; font-size:12.5px; border-bottom:1px solid var(--border); color:var(--text-muted); }
.rc-lines div:last-child { border-bottom:0; }
.rc-lines b { color:var(--text); font-variant-numeric:tabular-nums; }
.rc-lines .tot { background:var(--surface-sunk); font-weight:700; color:var(--text); }
.rc-choices { display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:8px; }
.rc-choice { display:flex; gap:10px; align-items:flex-start; padding:11px 12px; border:1px solid var(--border); border-radius:12px; cursor:pointer; transition:all .15s; }
.rc-choice:hover { border-color:var(--border-strong); }
.rc-choice input { margin-top:3px; accent-color:#059669; }
.rc-choice b { display:block; font-size:13px; color:var(--text); }
.rc-choice small { display:block; font-size:11.5px; color:var(--text-subtle); margin-top:2px; line-height:1.4; }
.rc-choice.on { border-color:#059669; box-shadow:0 0 0 3px rgba(5,150,105,.12); background:rgba(5,150,105,.04); }
.rc-choice.danger.on { border-color:#dc2626; box-shadow:0 0 0 3px rgba(220,38,38,.1); background:rgba(220,38,38,.03); }
.rc-warn { padding:10px 12px; border-radius:10px; font-size:12.5px; background:rgba(217,119,6,.08); color:#b45309; border:1px solid rgba(217,119,6,.22); }
.rc-bad  { padding:10px 12px; border-radius:10px; font-size:12.5px; background:rgba(220,38,38,.07); color:#b91c1c; border:1px solid rgba(220,38,38,.2); }
.rc-grid { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px; }
.rc-alloc { width:100%; border-collapse:collapse; font-size:12.5px; }
.rc-alloc th { text-align:left; font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--text-subtle); padding:0 6px 6px 0; }
.rc-alloc td { padding:4px 6px 4px 0; vertical-align:top; }
.rc-total { display:flex; justify-content:space-between; align-items:center; padding:9px 12px; border-radius:10px; background:var(--surface-sunk); font-size:12.5px; color:var(--text-muted); margin-top:8px; }
.rc-total b { font-variant-numeric:tabular-nums; }
@media (max-width: 640px) { .rc-grid { grid-template-columns:1fr; } }
</style>

<div id="receiptCorrectModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:720px">
        <h3 id="rc_title">Correct receipt</h3>
        <p id="rc_sub">Loading the receipt…</p>
        <form method="POST" action="actions/receipt_actions.php" id="rc_form" class="space-y-4">
            <input type="hidden" name="action" id="rc_action" value="correct_details">
            <input type="hidden" name="id" id="rc_id">
            <input type="hidden" name="_redirect" value="<?php echo htmlspecialchars($rcBack, ENT_QUOTES, 'UTF-8'); ?>">

            <div id="rc_load" class="text-[13px]" style="color:var(--text-muted)">Loading…</div>
            <div id="rc_body" class="space-y-4" hidden>
                <div class="rc-lines" id="rc_lines"></div>
                <div id="rc_cleared" class="rc-warn" hidden></div>
                <div id="rc_reversed" class="rc-bad" hidden></div>

                <div>
                    <div class="form-label">What needs correcting?</div>
                    <div class="rc-choices">
                        <label class="rc-choice" data-for="details"><input type="radio" name="rc_mode" value="details"><span><b>The details are wrong</b><small>Date, amount, method, reference, the account it went into, or the notes</small></span></label>
                        <label class="rc-choice" data-for="reallocate"><input type="radio" name="rc_mode" value="reallocate"><span><b>Wrong charge or tenant</b><small>Put the money against the right charges, or move it to the tenant who paid</small></span></label>
                        <label class="rc-choice danger" data-for="cancel"><input type="radio" name="rc_mode" value="cancel"><span><b>It should not be there</b><small>Entered twice, or the money never came in — cancel the receipt</small></span></label>
                        <label class="rc-choice" data-for="restore" hidden><input type="radio" name="rc_mode" value="restore"><span><b>Restore this receipt</b><small>It was cancelled by mistake — count it as received again</small></span></label>
                    </div>
                </div>

                <!-- The details are wrong -->
                <section data-mode="details" class="space-y-3" hidden>
                    <div class="rc-grid">
                        <div><label class="form-label" for="rc_date">Date received</label><input type="date" name="transaction_date" id="rc_date" class="field-input" max="<?php echo date('Y-m-d'); ?>" required></div>
                        <div><label class="form-label" for="rc_amount">Amount received</label><input type="number" step="0.01" min="0.01" name="amount" id="rc_amount" class="field-input" required>
                            <div class="text-[11px] mt-1" id="rc_amount_note" style="color:var(--text-subtle)" hidden>This payment covers several charges — change the amounts with “Wrong charge or tenant”.</div></div>
                        <div><label class="form-label" for="rc_method">Paid by</label><select name="payment_method" id="rc_method" class="field-input"></select></div>
                        <div><label class="form-label" for="rc_account">Paid into</label><select name="bank_account_id" id="rc_account" class="field-input"><option value="">—</option></select></div>
                        <div><label class="form-label" for="rc_ref">Reference (M-Pesa code, cheque no.)</label><input name="reference_number" id="rc_ref" class="field-input" maxlength="255"></div>
                        <div><label class="form-label" for="rc_notes">Notes</label><input name="description" id="rc_notes" class="field-input"></div>
                    </div>
                </section>

                <!-- Wrong charge or tenant -->
                <section data-mode="reallocate" class="space-y-3" hidden>
                    <div>
                        <label class="form-label" for="rc_tenant">The money belongs to</label>
                        <select name="tenant_id" id="rc_tenant" class="field-input"></select>
                        <div class="text-[11px] mt-1" style="color:var(--text-subtle)">Choose another tenant if it was posted to the wrong account. Their charges are listed below.</div>
                    </div>
                    <div>
                        <div class="form-label">What it pays for</div>
                        <table class="rc-alloc">
                            <thead><tr><th style="width:52%">Charge</th><th style="width:22%">Type</th><th style="width:22%">Amount</th><th></th></tr></thead>
                            <tbody id="rc_rows"></tbody>
                        </table>
                        <button type="button" class="ph-mini mt-2" style="font-size:12px;padding:5px 10px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text-muted)" onclick="rcAddRow()">+ Add a line</button>
                        <div class="rc-total"><span>Allocated <b id="rc_alloc_sum">0.00</b> of <b id="rc_alloc_total">0.00</b></span><span id="rc_alloc_left"></span></div>
                    </div>
                </section>

                <!-- It should not be there -->
                <section data-mode="cancel" class="space-y-3" hidden>
                    <div class="rc-bad">Cancelling takes this money out of everything received: the tenant's statement and balance, the landlord statement, the cash book and the ledger. The charges it settled become unpaid again. The receipt stays on record, marked cancelled.</div>
                    <div>
                        <div class="form-label">Why should it not be there?</div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-[13px]" style="color:var(--text)">
                            <?php foreach (RECEIPT_CANCEL_KINDS as $k => $l): ?>
                            <label class="flex items-center gap-2"><input type="radio" name="cancel_kind" value="<?php echo $k; ?>" <?php echo $k === 'duplicate' ? 'checked' : ''; ?>> <?php echo htmlspecialchars($l); ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </section>

                <section data-mode="restore" hidden>
                    <div class="rc-warn">The receipt counts as received again, the charges it paid are settled again and it is posted to the ledger.</div>
                </section>

                <div data-needs-mode hidden>
                    <label class="form-label" for="rc_reason">Reason for the correction</label>
                    <textarea name="reason" id="rc_reason" rows="2" class="field-input" required minlength="5" placeholder="e.g. Keyed as 15,000 — the M-Pesa message shows 1,500"></textarea>
                    <div class="text-[11px] mt-1" style="color:var(--text-subtle)">Kept on the receipt's audit trail and in the Corrections Register.</div>
                </div>
                <div data-needs-mode hidden class="flex flex-wrap gap-x-6 gap-y-2 text-[12.5px]" style="color:var(--text)">
                    <label class="flex items-center gap-2"><input type="checkbox" name="notify_email" id="rc_mail" value="1"> Email the tenant a corrected copy</label>
                    <label class="flex items-center gap-2"><input type="checkbox" name="notify_sms" id="rc_sms" value="1"> Send an SMS</label>
                </div>
            </div>

            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('receiptCorrectModal')">Close</button>
                <button class="btn-primary" id="rc_submit" disabled>Save correction</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var R = null, TENANTS = null, ITEMS = [];
    function $(id) { return document.getElementById(id); }
    function money(v) { return Number(v || 0).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function opt(value, text, selected) { var o = document.createElement('option'); o.value = value; o.textContent = text; if (selected) o.selected = true; return o; }
    function api(q) { return fetch('actions/receipt_actions.php?' + q, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }); }

    /** Show the fields for one kind of correction; the others are switched off so they neither submit nor block it. */
    function setMode(mode) {
        document.querySelectorAll('#rc_form .rc-choice').forEach(function (c) { c.classList.toggle('on', c.getAttribute('data-for') === mode); });
        document.querySelectorAll('#rc_form section[data-mode]').forEach(function (s) {
            var on = s.getAttribute('data-mode') === mode;
            s.hidden = !on;
            s.querySelectorAll('input, select, textarea').forEach(function (el) { el.disabled = !on || el.hasAttribute('data-locked'); });
        });
        document.querySelectorAll('#rc_form [data-needs-mode]').forEach(function (el) { el.hidden = !mode; });
        $('rc_action').value = { details: 'correct_details', reallocate: 'reallocate', cancel: 'cancel', restore: 'restore' }[mode] || 'correct_details';
        var btn = $('rc_submit');
        btn.textContent = { details: 'Save correction', reallocate: 'Re-allocate receipt', cancel: 'Cancel receipt', restore: 'Restore receipt' }[mode] || 'Save correction';
        btn.className = mode === 'cancel' ? 'btn-danger' : 'btn-primary';
        btn.disabled = !mode;
        if (mode === 'reallocate') rcEnsureTenants().then(rcCheck);
    }

    window.openReceiptCorrect = function (id) {
        R = null;
        $('rc_title').textContent = 'Correct receipt';
        $('rc_sub').textContent = 'Loading the receipt…';
        $('rc_load').hidden = false; $('rc_load').textContent = 'Loading…';
        $('rc_body').hidden = true;
        $('rc_form').reset();
        setMode(null);
        openModal('receiptCorrectModal');
        api('action=receipt&id=' + encodeURIComponent(id)).then(function (r) {
            if (r.error) { $('rc_load').textContent = r.error; return; }
            R = r; ITEMS = r.items || [];
            $('rc_id').value = r.id;
            $('rc_title').textContent = 'Correct receipt ' + r.doc_no;
            $('rc_sub').textContent = r.tenant + ' · ' + new Date(r.date + 'T00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })
                + ' · ' + r.currency + ' ' + money(r.total) + (r.method ? ' · ' + r.method : '') + (r.reference ? ' · ' + r.reference : '');

            var box = $('rc_lines'); box.innerHTML = '';
            r.lines.forEach(function (l) {
                var d = document.createElement('div');
                var s = document.createElement('span'); s.textContent = l.type + (l.invoice ? ' · ' + l.invoice : ' · no invoice');
                var b = document.createElement('b'); b.textContent = money(l.amount);
                d.appendChild(s); d.appendChild(b); box.appendChild(d);
            });
            var t = document.createElement('div'); t.className = 'tot';
            var ts = document.createElement('span'); ts.textContent = r.status === 'Reversed' ? 'Amount — cancelled, not counted' : (r.lines.length > 1 ? 'Total received' : 'Received');
            var tb = document.createElement('b'); tb.textContent = r.currency + ' ' + money(r.total);
            t.appendChild(ts); t.appendChild(tb); box.appendChild(t);

            var reversed = r.status === 'Reversed';
            $('rc_reversed').hidden = !reversed;
            $('rc_reversed').textContent = reversed ? 'This receipt is cancelled' + (r.reversed.reason ? ': ' + r.reversed.reason : '') + '. It does not count as money received.' : '';
            $('rc_cleared').hidden = !r.cleared;
            $('rc_cleared').textContent = r.cleared ? 'Ticked off on the bank reconciliation of ' + r.cleared + ': its amount, date and account are fixed, and it cannot be cancelled. The reference, notes and allocation can still be corrected.' : '';
            document.querySelectorAll('#rc_form .rc-choice').forEach(function (c) {
                var f = c.getAttribute('data-for');
                c.hidden = reversed ? f !== 'restore' : f === 'restore' || (f === 'cancel' && !!r.cleared);
            });

            // Details
            $('rc_date').value = r.date;
            $('rc_amount').value = r.total;
            if (r.lines.length > 1 || r.cleared) $('rc_amount').setAttribute('data-locked', '1'); else $('rc_amount').removeAttribute('data-locked');
            $('rc_amount_note').hidden = r.lines.length < 2;
            if (r.cleared) { $('rc_date').setAttribute('data-locked', '1'); $('rc_account').setAttribute('data-locked', '1'); }
            else { $('rc_date').removeAttribute('data-locked'); $('rc_account').removeAttribute('data-locked'); }
            var m = $('rc_method'); m.innerHTML = '';
            var methods = r.methods.slice(); if (r.method && methods.indexOf(r.method) < 0) methods.unshift(r.method);
            methods.forEach(function (x) { m.appendChild(opt(x, x, x === r.method)); });
            var a = $('rc_account'); a.innerHTML = ''; a.appendChild(opt('', r.accounts.length ? 'Choose the account…' : 'No accounts set up'));
            r.accounts.forEach(function (x) { a.appendChild(opt(x.id, x.label, x.id === r.account)); });
            $('rc_ref').value = r.reference; $('rc_notes').value = r.notes;

            // Notices only where the tenant can be reached
            $('rc_mail').disabled = !r.has_email; $('rc_mail').parentNode.style.opacity = r.has_email ? '' : '.5';
            $('rc_sms').disabled = !r.has_phone;  $('rc_sms').parentNode.style.opacity = r.has_phone ? '' : '.5';

            // Allocation starts as it is now
            $('rc_alloc_total').textContent = money(r.total);
            rcBuildRows(r.lines.map(function (l) { return { invoice: l.invoice_id || '', type: l.type, amount: l.amount }; }));

            $('rc_load').hidden = true; $('rc_body').hidden = false;
            setMode(null);
        }).catch(function () { $('rc_load').textContent = 'The receipt could not be loaded. Check your connection and try again.'; });
    };

    document.addEventListener('change', function (e) {
        if (e.target && e.target.name === 'rc_mode') setMode(e.target.value);
    });

    // ── Re-allocation ─────────────────────────────────────────────────
    function rcEnsureTenants() {
        var sel = $('rc_tenant');
        if (TENANTS) return Promise.resolve();
        sel.innerHTML = ''; sel.appendChild(opt(R.tenant_id, R.tenant + ' (as now)', true));
        return api('action=tenants').then(function (r) {
            TENANTS = r.tenants || [];
            sel.innerHTML = '';
            TENANTS.forEach(function (t) { sel.appendChild(opt(t.id, t.name + (t.place ? ' — ' + t.place : ''), t.id === R.tenant_id)); });
        });
    }
    $('rc_tenant').addEventListener('change', function () {
        var tid = this.value;
        api('action=open_items&id=' + encodeURIComponent(R.id) + '&tenant_id=' + encodeURIComponent(tid)).then(function (r) {
            ITEMS = r.items || [];
            var keep = tid === R.tenant_id;
            rcBuildRows(keep ? R.lines.map(function (l) { return { invoice: l.invoice_id || '', type: l.type, amount: l.amount }; })
                             : [{ invoice: ITEMS[0] ? ITEMS[0].id : '', type: ITEMS[0] ? ITEMS[0].type : 'Rent', amount: R.total }]);
        });
    });

    function rcBuildRows(rows) {
        var body = $('rc_rows'); body.innerHTML = '';
        rows.forEach(function (r) { rcAddRow(r); });
        rcCheck();
    }
    window.rcAddRow = function (r) {
        r = r || { invoice: '', type: 'Rent', amount: '' };
        var tr = document.createElement('tr');
        var inv = document.createElement('select'); inv.name = 'alloc_invoice[]'; inv.className = 'field-input';
        inv.appendChild(opt('', 'No invoice — advance or other payment'));
        ITEMS.forEach(function (i) {
            inv.appendChild(opt(i.id, i.doc_no + ' · ' + i.label + ' · due ' + new Date(i.due + 'T00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })
                + ' · owing ' + money(i.balance), i.id === r.invoice));
        });
        var type = document.createElement('select'); type.name = 'alloc_type[]'; type.className = 'field-input';
        (R ? R.types : []).forEach(function (t) { type.appendChild(opt(t, t, t === r.type)); });
        var amt = document.createElement('input'); amt.type = 'number'; amt.step = '0.01'; amt.min = '0'; amt.name = 'alloc_amount[]'; amt.className = 'field-input'; amt.value = r.amount;
        var del = document.createElement('button'); del.type = 'button'; del.textContent = '×'; del.title = 'Remove line';
        del.style.cssText = 'border:0;background:none;color:var(--text-subtle);font-size:18px;cursor:pointer;padding:6px';
        del.onclick = function () { tr.remove(); rcCheck(); };
        inv.onchange = function () {
            var it = ITEMS.filter(function (i) { return i.id === inv.value; })[0];
            if (it) { type.value = it.type; if (!amt.value) amt.value = it.balance; }
            rcCheck();
        };
        amt.oninput = rcCheck;
        [inv, type, amt, del].forEach(function (el) { var td = document.createElement('td'); td.appendChild(el); tr.appendChild(td); });
        $('rc_rows').appendChild(tr);
        rcCheck();
    };
    function rcCheck() {
        if (!R) return;
        var sum = 0;
        document.querySelectorAll('#rc_rows input[name="alloc_amount[]"]').forEach(function (i) { sum += parseFloat(i.value) || 0; });
        sum = Math.round(sum * 100) / 100;
        $('rc_alloc_sum').textContent = money(sum);
        var left = Math.round((R.total - sum) * 100) / 100, el = $('rc_alloc_left');
        el.textContent = left === 0 ? 'Fully allocated' : (left > 0 ? money(left) + ' still to allocate' : money(-left) + ' too much');
        el.style.color = left === 0 ? '#15803d' : '#b91c1c';
        if ($('rc_action').value === 'reallocate') $('rc_submit').disabled = left !== 0;
    }

    // Opened from a link: ?correct=<receipt id>
    document.addEventListener('DOMContentLoaded', function () {
        var id = new URLSearchParams(location.search).get('correct');
        if (id) openReceiptCorrect(id);
    });
})();
</script>
