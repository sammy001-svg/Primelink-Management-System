<?php /** Payroll pages — shared styles. Included once per page. */ if (defined('PL_PAYROLL_CSS')) return; define('PL_PAYROLL_CSS', 1); ?>
<style>
/* ── Payroll hub ─────────────────────────────────────────────────────── */
.ph-band { position:relative; overflow:hidden; border-radius:16px; padding:22px 24px 18px;
           background:radial-gradient(1200px 300px at 100% -40%, rgba(34,197,94,.28), transparent 60%),
                      linear-gradient(135deg, #0f172a 0%, #13233a 55%, #0d3b2a 100%);
           color:#e2e8f0; box-shadow:0 10px 30px -12px rgba(2,6,23,.45); }
.ph-band::after { content:""; position:absolute; right:-60px; bottom:-80px; width:260px; height:260px; border-radius:50%;
                  border:38px solid rgba(255,255,255,.035); pointer-events:none; }
.ph-kicker { font-size:10.5px; font-weight:700; letter-spacing:.16em; text-transform:uppercase; color:#86efac; }
.ph-title  { font-size:26px; font-weight:800; color:#fff; letter-spacing:-.01em; margin-top:2px; }
.ph-sub    { font-size:12.5px; color:#94a3b8; margin-top:2px; }
.ph-actions { display:flex; flex-wrap:wrap; gap:8px; }
.ph-act { display:inline-flex; align-items:center; gap:6px; padding:7px 12px; border-radius:9px; font-size:12px; font-weight:600;
          background:rgba(255,255,255,.08); color:#e2e8f0; border:1px solid rgba(255,255,255,.12); cursor:pointer; transition:all .15s; }
.ph-act:hover { background:rgba(255,255,255,.14); color:#fff; }
.ph-act.primary { background:#22c55e; border-color:#22c55e; color:#052e16; }
.ph-act.primary:hover { background:#4ade80; }
.ph-stats { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:10px; margin-top:18px; position:relative; z-index:1; }
@media (min-width: 1024px) { .ph-stats { grid-template-columns:repeat(5, minmax(0,1fr)); } }
.ph-stat { background:rgba(255,255,255,.055); border:1px solid rgba(255,255,255,.09); border-radius:12px; padding:11px 13px; }
.ph-stat-l { font-size:10.5px; color:#94a3b8; font-weight:600; letter-spacing:.04em; text-transform:uppercase; }
.ph-stat-v { font-size:18px; font-weight:800; color:#fff; margin-top:2px; font-variant-numeric:tabular-nums; }
.ph-stat-s { font-size:11px; color:#64748b; margin-top:1px; }

.ph-tabs { display:flex; gap:4px; overflow-x:auto; padding:4px; border-radius:12px; background:var(--surface-hover); border:1px solid var(--border); }
.ph-tab { display:inline-flex; align-items:center; gap:7px; padding:8px 13px; border-radius:9px; font-size:12.5px; font-weight:600;
          color:var(--text-muted); white-space:nowrap; transition:all .15s; }
.ph-tab:hover { color:var(--text); }
.ph-tab.on { background:var(--surface); color:var(--text); box-shadow:var(--shadow-raised); }
.ph-tab .dot { min-width:18px; height:18px; padding:0 5px; border-radius:9px; background:#f59e0b; color:#fff; font-size:10px;
               font-weight:800; display:inline-flex; align-items:center; justify-content:center; }

.ph-card { background:var(--surface); border:1px solid var(--border); border-radius:14px; }
.ph-card-h { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:14px 18px; border-bottom:1px solid var(--border); }
.ph-card-t { font-size:13.5px; font-weight:700; color:var(--text); }
.ph-card-s { font-size:11.5px; color:var(--text-subtle); }
.ph-tiles { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px; }
@media (min-width: 1024px) { .ph-tiles { grid-template-columns:repeat(4, minmax(0,1fr)); } }
.ph-tile { background:var(--surface); border:1px solid var(--border); border-radius:14px; padding:14px 16px; position:relative; overflow:hidden; }
.ph-tile::before { content:""; position:absolute; left:0; top:0; bottom:0; width:3px; background:var(--tone, #16a34a); }
.ph-tile-l { font-size:11px; color:var(--text-muted); font-weight:600; }
.ph-tile-v { font-size:20px; font-weight:800; color:var(--text); margin-top:3px; font-variant-numeric:tabular-nums; }
.ph-tile-s { font-size:11px; color:var(--text-subtle); margin-top:1px; }

.ph-table { width:100%; border-collapse:collapse; font-size:12.5px; }
.ph-table th { text-align:left; font-size:10.5px; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:var(--text-subtle);
               padding:10px 14px; border-bottom:1px solid var(--border); background:var(--surface-sunk); white-space:nowrap; }
.ph-table td { padding:11px 14px; border-bottom:1px solid var(--border); color:var(--text); vertical-align:middle; }
.ph-table tr:last-child td { border-bottom:0; }
.ph-table tr:hover td { background:var(--surface-hover); }
.ph-table .num { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
.ph-who b { display:block; font-weight:600; color:var(--text); }
.ph-who span { font-size:11px; color:var(--text-subtle); }

.ph-chip { display:inline-flex; align-items:center; gap:5px; padding:2px 9px; border-radius:999px; font-size:11px; font-weight:600; border:1px solid; white-space:nowrap; }
.ph-chip::before { content:""; width:6px; height:6px; border-radius:50%; background:currentColor; }
.chip-green  { color:#15803d; background:rgba(22,163,74,.09);  border-color:rgba(22,163,74,.22); }
.chip-orange { color:#b45309; background:rgba(217,119,6,.09);  border-color:rgba(217,119,6,.24); }
.chip-red    { color:#b91c1c; background:rgba(220,38,38,.08);  border-color:rgba(220,38,38,.22); }
.chip-blue   { color:#1d4ed8; background:rgba(37,99,235,.08);  border-color:rgba(37,99,235,.2); }
.chip-slate  { color:var(--text-muted); background:var(--surface-hover); border-color:var(--border); }
.chip-purple { color:#7e22ce; background:rgba(147,51,234,.08); border-color:rgba(147,51,234,.2); }
html.dark .chip-green { color:#4ade80; } html.dark .chip-orange { color:#fbbf24; } html.dark .chip-red { color:#f87171; }
html.dark .chip-blue { color:#93c5fd; } html.dark .chip-purple { color:#d8b4fe; }

.ph-bar { height:6px; border-radius:6px; background:var(--surface-hover); overflow:hidden; min-width:70px; }
.ph-bar i { display:block; height:100%; border-radius:6px; background:linear-gradient(90deg, #16a34a, #4ade80); }
.ph-mini { display:inline-flex; align-items:center; gap:4px; font-size:11.5px; font-weight:600; padding:4px 9px; border-radius:7px;
           border:1px solid var(--border); background:var(--surface); color:var(--text-muted); cursor:pointer; transition:all .15s; }
.ph-mini:hover { color:var(--text); border-color:var(--border-strong); }
.ph-mini.ok { color:#15803d; border-color:rgba(22,163,74,.3); }
.ph-mini.no { color:#b91c1c; border-color:rgba(220,38,38,.3); }
.ph-empty { padding:44px 20px; text-align:center; color:var(--text-muted); font-size:13px; }
.ph-empty b { display:block; color:var(--text); font-size:14px; margin-bottom:4px; }
.ph-flash { padding:11px 15px; border-radius:11px; font-size:13px; font-weight:600; }
.ph-flash.ok  { background:rgba(22,163,74,.09); color:var(--positive); border:1px solid rgba(22,163,74,.22); }
.ph-flash.bad { background:rgba(220,38,38,.08); color:var(--danger);   border:1px solid rgba(220,38,38,.22); }
.ph-label { display:block; font-size:11.5px; font-weight:600; color:var(--text-muted); margin-bottom:4px; }
.ph-grid2 { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px; }

/* ── Shared by the payroll run, employee pay and final dues pages ───── */
.ph-head { border-radius:16px; padding:20px 22px; color:#e2e8f0; position:relative; overflow:hidden;
           background:radial-gradient(900px 260px at 100% -40%, rgba(34,197,94,.24), transparent 60%),
                      linear-gradient(135deg, #0f172a 0%, #13233a 60%, #0d3b2a 100%); box-shadow:0 10px 30px -12px rgba(2,6,23,.45); }
.ph-head a.back { font-size:11.5px; font-weight:600; color:#86efac; }
.ph-head h1 { font-size:24px; font-weight:800; color:#fff; letter-spacing:-.01em; margin-top:3px; }
.ph-head .meta { font-size:12.5px; color:#94a3b8; margin-top:2px; }
.ph-head .meta b { color:#e2e8f0; font-weight:600; }
.ph-steps { display:flex; gap:6px; flex-wrap:wrap; margin-top:14px; }
.ph-step { display:inline-flex; align-items:center; gap:7px; padding:5px 11px 5px 6px; border-radius:999px; font-size:11.5px; font-weight:600;
           background:rgba(255,255,255,.06); border:1px solid rgba(255,255,255,.1); color:#94a3b8; }
.ph-step i { width:18px; height:18px; border-radius:50%; display:inline-flex; align-items:center; justify-content:center; font-style:normal;
             font-size:10px; background:rgba(255,255,255,.1); color:#cbd5e1; }
.ph-step.done { color:#bbf7d0; border-color:rgba(74,222,128,.3); }
.ph-step.done i { background:#22c55e; color:#052e16; }
.ph-step.now { color:#fde68a; border-color:rgba(251,191,36,.4); }
.ph-step.now i { background:#f59e0b; color:#1c1917; }
.ph-act.warn { color:#fecaca; border-color:rgba(248,113,113,.35); }
.ph-kpis { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px; }
@media (min-width: 1024px) { .ph-kpis { grid-template-columns:repeat(6, minmax(0,1fr)); } }
.ph-kpi { background:var(--surface); border:1px solid var(--border); border-radius:13px; padding:12px 14px; }
.ph-kpi-l { font-size:11px; font-weight:600; color:var(--text-muted); }
.ph-kpi-v { font-size:17px; font-weight:800; color:var(--text); margin-top:2px; font-variant-numeric:tabular-nums; }
.ph-kpi-s { font-size:10.5px; color:var(--text-subtle); margin-top:1px; }
.ph-reg { width:100%; border-collapse:collapse; font-size:12px; }
.ph-reg th { position:sticky; top:0; z-index:1; background:var(--surface-sunk); text-align:right; font-size:10px; font-weight:700; letter-spacing:.05em;
             text-transform:uppercase; color:var(--text-subtle); padding:9px 10px; border-bottom:1px solid var(--border); white-space:nowrap; }
.ph-reg th:first-child, .ph-reg td:first-child { text-align:left; }
.ph-reg td { padding:9px 10px; border-bottom:1px solid var(--border); text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; color:var(--text); }
.ph-reg tbody tr:hover td { background:var(--surface-hover); }
.ph-reg tfoot td { font-weight:800; background:var(--surface-sunk); border-top:2px solid var(--border-strong); }
.ph-reg .ded { color:#b45309; } .ph-reg .tax { color:#b91c1c; } .ph-reg .net { color:var(--positive); font-weight:800; }
html.dark .ph-reg .ded { color:#fbbf24; } html.dark .ph-reg .tax { color:#f87171; }
.ph-flag { display:inline-block; font-size:9.5px; font-weight:700; padding:1px 6px; border-radius:5px; margin-left:4px; vertical-align:1px; }
.ph-dl { display:flex; align-items:center; gap:10px; padding:10px 12px; border:1px solid var(--border); border-radius:11px; transition:all .15s; }
.ph-dl:hover { border-color:var(--border-strong); background:var(--surface-hover); }
.ph-dl span.f { width:38px; height:38px; border-radius:9px; display:inline-flex; align-items:center; justify-content:center; font-size:10px;
                font-weight:800; background:var(--surface-hover); color:var(--text); flex-shrink:0; }
.ph-check { display:flex; gap:10px; align-items:flex-start; padding:9px 14px; border-bottom:1px solid var(--border); font-size:12.5px; }
.ph-check:last-child { border-bottom:0; }
.ph-check .lv { flex-shrink:0; width:8px; height:8px; border-radius:50%; margin-top:6px; }
.ph-check .lv.error { background:#dc2626; } .ph-check .lv.warning { background:#d97706; } .ph-check .lv.info { background:#2563eb; }
.ph-check b { font-weight:600; color:var(--text); }
.ph-check span { color:var(--text-muted); }
.ph-dlist { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); }
@media (min-width: 1024px) { .ph-dlist.four { grid-template-columns:repeat(4, minmax(0,1fr)); } }
.ph-dlist > div { padding:11px 18px; border-bottom:1px solid var(--border); }
.ph-dlist dt { font-size:11px; color:var(--text-subtle); }
.ph-dlist dd { font-size:13px; font-weight:600; color:var(--text); margin-top:1px; }
.ph-pay { display:flex; align-items:center; gap:6px; font-size:11px; font-weight:600; }
.ph-pay i { width:7px; height:7px; border-radius:50%; background:currentColor; }
.ph-progress { height:8px; border-radius:8px; background:var(--surface-hover); overflow:hidden; }
.ph-progress i { display:block; height:100%; background:linear-gradient(90deg, #16a34a, #4ade80); border-radius:8px; }
.ph-navgroup { display:flex; align-items:center; gap:4px; flex-shrink:0; }
.ph-navgroup + .ph-navgroup { margin-left:10px; }
@media (min-width: 1024px) { .ph-tabs { flex-wrap:wrap; row-gap:4px; overflow-x:visible; } }
.ph-navlabel { font-size:9.5px; font-weight:800; letter-spacing:.12em; text-transform:uppercase; color:var(--text-subtle); padding:0 6px 0 8px; white-space:nowrap; }
.ph-navsep { width:1px; align-self:stretch; background:var(--border); margin:4px 6px; flex-shrink:0; }
@media (max-width: 640px) { .ph-card-h { flex-wrap:wrap; } .ph-card-h > * { min-width:0; } }
.ph-picklist { max-height:46vh; overflow:auto; border:1px solid var(--border); border-radius:11px; }
.ph-picklist label { display:flex; align-items:center; gap:10px; padding:8px 12px; border-bottom:1px solid var(--border); font-size:12.5px; cursor:pointer; }
.ph-picklist label:last-child { border-bottom:0; }
.ph-picklist label:hover { background:var(--surface-hover); }
.ph-picklist .amt { margin-left:auto; font-weight:700; font-variant-numeric:tabular-nums; color:var(--text); }
.ph-picklist small { display:block; font-size:11px; color:var(--text-subtle); }
</style>
