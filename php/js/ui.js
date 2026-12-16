/* ============================================================================
   Primelink UI — the behaviour behind the design system
   ----------------------------------------------------------------------------
   Pop-ups      openModal(id) / closeModal(id), with enter and leave animation,
                focus moved into the form and kept there, Escape closing only
                the top-most one, and the page scroll locked underneath.
                Every .modal-card is given a consistent structure the first
                time it opens: a header (icon, title, subtitle, close), a body,
                and a footer that keeps Cancel and the main action in reach.
                ?modal=<id> in a link opens that pop-up when the page loads.
   Confirming   plConfirm({...}) returns a promise. Forms and links that used
                the browser's confirm() box get the styled dialog instead.
   Submitting   A submitted form's button shows a spinner and the form cannot
                be sent twice.
   Toasts       showToast(message, type, duration, title)
   Shell        theme, sidebar collapse, mobile drawer, menus.
   ========================================================================== */
(function () {
  'use strict';

  var doc = document;

  /* ── Icons ─────────────────────────────────────────────────────────── */
  function svg(paths, size) {
    size = size || 20;
    return '<svg width="' + size + '" height="' + size + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + paths + '</svg>';
  }
  var ICON = {
    plus:     svg('<path d="M12 5v14M5 12h14"/>'),
    edit:     svg('<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>'),
    alert:    svg('<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>'),
    upload:   svg('<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/>'),
    money:    svg('<rect width="20" height="12" x="2" y="6" rx="2"/><circle cx="12" cy="12" r="2"/><path d="M6 12h.01M18 12h.01"/>'),
    user:     svg('<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>'),
    home:     svg('<path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/>'),
    doc:      svg('<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" x2="8" y1="13" y2="13"/><line x1="16" x2="8" y1="17" y2="17"/>'),
    calendar: svg('<rect width="18" height="18" x="3" y="4" rx="2"/><line x1="16" x2="16" y1="2" y2="6"/><line x1="8" x2="8" y1="2" y2="6"/><line x1="3" x2="21" y1="10" y2="10"/>'),
    key:      svg('<rect width="18" height="11" x="3" y="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>'),
    wrench:   svg('<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>'),
    mail:     svg('<rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>'),
    bolt:     svg('<path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"/>'),
    check:    svg('<path d="M20 6 9 17l-5-5"/>'),
    info:     svg('<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>'),
    x:        svg('<path d="M18 6 6 18"/><path d="m6 6 12 12"/>', 18),
    spark:    svg('<path d="M12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M5.6 18.4l2.1-2.1M16.3 7.7l2.1-2.1"/>')
  };

  /** Pick an icon and a tone from what the pop-up is for. */
  function iconFor(title) {
    var t = (title || '').toLowerCase();
    if (/delete|remove|terminate|reject|deactivat|revers|void|evict|discard|end lease|write.?off/.test(t)) return ['alert', 'is-danger'];
    if (/password|permission|access|security|reset/.test(t))                                        return ['key', 'is-warning'];
    if (/upload|import|attach|scan/.test(t))                                                         return ['upload', 'is-info'];
    if (/announce|message|sms|e-?mail|compose|send|notif|remind/.test(t))                            return ['mail', 'is-info'];
    if (/token|electric|kplc/.test(t))                                                               return ['bolt', ''];
    if (/maintenance|repair|request|cost|vendor/.test(t))                                            return ['wrench', ''];
    if (/pay|receipt|invoice|deposit|refund|payout|expense|charge|transaction|bill|loan|advance|commission|salar|fee|penalt|m-?pesa|cheque|bank|money|cash|remit/.test(t)) return ['money', ''];
    if (/lease|document|contract|agreement|journal|statement|report|note|kpi|appraisal/.test(t))     return ['doc', ''];
    if (/leave|date|schedule|renew|period/.test(t))                                                  return ['calendar', ''];
    if (/tenant|user|employee|landlord|staff|profile|contact|kin|spouse|member|guarantor/.test(t))   return ['user', ''];
    if (/property|unit|house|building|assign|vacan/.test(t))                                         return ['home', ''];
    if (/approve|confirm|complete|finali/.test(t))                                                   return ['check', ''];
    if (/edit|update|change|modify|adjust/.test(t))                                                  return ['edit', ''];
    if (/new|add|create|register|record|log|issue|generate/.test(t))                                 return ['plus', ''];
    return ['spark', ''];
  }

  /* ── Pop-up structure ──────────────────────────────────────────────── */
  function isCloseButton(el) {
    if (!el || el.tagName !== 'BUTTON') return false;
    var oc = (el.getAttribute('onclick') || '') + ' ' + (el.getAttribute('aria-label') || '');
    return /close|cancel/i.test(oc) || !!el.querySelector('path[d^="M18 6"]');
  }
  function isHeading(el) { return el && /^H[1-4]$/.test(el.tagName); }

  /** A row holding only the form's buttons: the pop-up footer. */
  function isActionRow(el) {
    if (!el) return false;
    if (el.tagName === 'BUTTON') return true;
    if (el.tagName !== 'DIV' || el.querySelector('input:not([type=hidden]),select,textarea')) return false;
    var kids = Array.prototype.slice.call(el.children);
    if (!kids.length || kids.length > 4) return false;
    var buttons = 0;
    for (var i = 0; i < kids.length; i++) {
      var k = kids[i];
      if (k.tagName === 'BUTTON' || (k.tagName === 'A' && /btn/.test(k.className))) { buttons++; continue; }
      if (k.tagName === 'INPUT' && k.type === 'hidden') continue;
      return false;
    }
    return buttons > 0;
  }

  function lastElement(container) {
    var el = container.lastElementChild;
    while (el && (el.tagName === 'SCRIPT' || (el.tagName === 'INPUT' && el.type === 'hidden') || el.tagName === 'STYLE')) el = el.previousElementSibling;
    return el;
  }

  function enhance(card) {
    if (!card || card.classList.contains('is-enhanced') || card.hasAttribute('data-plain')) return;
    var kids = Array.prototype.slice.call(card.children);
    var x = null, title = null, titleWrap = null;

    for (var i = 0; i < kids.length; i++) {
      var k = kids[i];
      if (!x && isCloseButton(k)) { x = k; continue; }
      if (k.tagName === 'INPUT' && k.type === 'hidden') continue;
      if (isHeading(k)) { title = k; break; }
      // A header row: the heading (maybe a line under it, an icon, the close button) and nothing to fill in
      if (k.tagName === 'DIV' && !k.querySelector('input:not([type=hidden]),select,textarea,form') && k.textContent.length < 400) {
        var h = k.querySelector('h1,h2,h3,h4');
        if (h) {
          var btns = k.querySelectorAll('button'), inner = null;
          for (var j = 0; j < btns.length; j++) if (isCloseButton(btns[j])) inner = btns[j];
          if (btns.length - (inner ? 1 : 0) === 0) {
            if (inner) { if (!x) x = inner; inner.parentNode.removeChild(inner); }
            titleWrap = k; title = h; break;
          }
        }
      }
      if (i >= 2) break;   // the heading is not near the top: a custom layout
    }

    if (x) {
      x.classList.add('modal-x');
      x.setAttribute('type', 'button');
      if (!x.getAttribute('aria-label')) x.setAttribute('aria-label', 'Close');
      x.innerHTML = ICON.x;
    }
    if (!title) return;

    var tone = iconFor(title.textContent);
    var head = doc.createElement('div');
    head.className = 'modal-head';
    var icon = doc.createElement('div');
    icon.className = 'modal-icon ' + tone[1];
    icon.innerHTML = ICON[tone[0]];
    var titles = doc.createElement('div');
    titles.className = 'modal-titles';

    var anchor = titleWrap || title;
    var after  = anchor.nextElementSibling;
    // A header that already draws its own icon keeps its own layout
    var ownIcon = titleWrap && titleWrap.querySelector('svg,img') && !isHeading(titleWrap.firstElementChild);
    card.insertBefore(head, anchor);
    if (ownIcon) {
      titles.appendChild(titleWrap);
    } else if (titleWrap) {
      // Bring the heading and the lines under it up to the header's own column
      var src = title.parentNode === titleWrap ? titleWrap : title.parentNode;
      while (src.firstChild) titles.appendChild(src.firstChild);
      titleWrap.parentNode.removeChild(titleWrap);
    } else {
      titles.appendChild(title);
      if (after && after.tagName === 'P' && after.textContent.trim().length < 280 && !after.querySelector('input,select,button,a')) {
        titles.appendChild(after);
      }
    }
    if (!ownIcon) head.appendChild(icon);
    head.appendChild(titles);
    if (!title.id) title.id = (card.closest('.modal-overlay') || {}).id ? card.closest('.modal-overlay').id + '-title' : '';

    var body = doc.createElement('div');
    body.className = 'modal-body';
    var node = head.nextSibling;
    while (node) {
      var next = node.nextSibling;
      if (node !== x) body.appendChild(node);
      node = next;
    }
    card.appendChild(body);
    if (x) card.appendChild(x);
    card.classList.add('is-enhanced');

    var overlay = card.closest('.modal-overlay');
    if (overlay && title.id) overlay.setAttribute('aria-labelledby', title.id);

    // ── Footer: the row of buttons that ends the form ──
    var container = card.tagName === 'FORM' ? body : body.querySelector('form');
    var row = container ? lastElement(container) : null;
    if (!isActionRow(row)) {
      // No form inside (the form may wrap the whole pop-up): look at the end of the body
      var tail = lastElement(body);
      row = isActionRow(tail) ? tail : (tail && tail.tagName === 'DIV' ? lastElement(tail) : null);
      if (!isActionRow(row)) row = null;
    }
    if (!row) return;

    var foot = row;
    if (row.tagName === 'BUTTON') {
      foot = doc.createElement('div');
      row.parentNode.insertBefore(foot, row);
      foot.appendChild(row);
    }
    foot.classList.add('modal-foot');
    foot.classList.remove('grid', 'grid-cols-2', 'grid-cols-3', 'flex-col');

    var hasCancel = Array.prototype.some.call(foot.querySelectorAll('button,a'), function (b) {
      return b.type === 'button' || /cancel|close|back/i.test(b.textContent);
    });
    if (!hasCancel) {
      var cancel = doc.createElement('button');
      cancel.type = 'button';
      cancel.className = 'btn-ghost modal-cancel';
      cancel.textContent = 'Cancel';
      cancel.addEventListener('click', function () {
        if (x) x.click(); else closeModal(overlay);
      });
      foot.insertBefore(cancel, foot.firstChild);
    }
    card.classList.add('has-foot');
  }
  window.plEnhanceModal = enhance;

  /* ── Opening and closing ───────────────────────────────────────────── */
  var stack = [];
  var locks = 0;
  function lockScroll(on) {
    locks = Math.max(0, locks + (on ? 1 : -1));
    doc.body.style.overflow = locks > 0 ? 'hidden' : '';
  }
  function resolve(m) { return typeof m === 'string' ? doc.getElementById(m) : m; }

  var FOCUSABLE = 'input:not([type=hidden]):not([disabled]):not([readonly]),select:not([disabled]),textarea:not([disabled]):not([readonly])';
  function focusFirst(m) {
    var scope = m.querySelector('.modal-body') || m;
    var el = scope.querySelector(FOCUSABLE);
    if (el && el.offsetParent !== null && !('ontouchstart' in window)) {
      try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); }
    } else {
      var card = m.querySelector('.modal-card');
      if (card) { card.setAttribute('tabindex', '-1'); card.focus({ preventScroll: true }); }
    }
  }

  window.openModal = function (id) {
    var m = resolve(id);
    if (!m) return;
    var card = m.querySelector('.modal-card');
    if (card) enhance(card);
    if (m.style.display === 'flex' && !m.classList.contains('is-leaving')) return;
    clearTimeout(m._plCloseTimer);   // reopened while closing: keep it open

    m._returnFocus = doc.activeElement;
    m.classList.remove('is-leaving');
    m.classList.add('is-entering');
    m.style.display = 'flex';
    m.setAttribute('role', 'dialog');
    m.setAttribute('aria-modal', 'true');
    if (stack.indexOf(m) === -1) { stack.push(m); lockScroll(true); }
    requestAnimationFrame(function () { requestAnimationFrame(function () { m.classList.remove('is-entering'); }); });
    setTimeout(function () { focusFirst(m); }, 70);
  };

  window.closeModal = function (id) {
    var m = resolve(id);
    if (!m || m.style.display === 'none' || m.classList.contains('is-leaving')) return;
    var at = stack.indexOf(m);
    if (at !== -1) { stack.splice(at, 1); lockScroll(false); }
    m.classList.add('is-leaving');
    m._plCloseTimer = setTimeout(function () {
      m.style.display = 'none';
      m.classList.remove('is-leaving');
      var back = m._returnFocus;
      if (back && back.focus && doc.body.contains(back)) { try { back.focus({ preventScroll: true }); } catch (e) {} }
    }, 180);
  };

  /** Close the pop-up an element sits in. */
  window.closeParentModal = function (el) {
    var m = el && el.closest ? el.closest('.modal-overlay') : null;
    if (m) closeModal(m);
  };

  // Click on the dimmed backdrop closes; [data-modal-open] / [data-modal-close] work anywhere
  doc.addEventListener('click', function (e) {
    var t = e.target;
    if (t.classList && t.classList.contains('modal-overlay') && !t.hasAttribute('data-static')) { closeModal(t); return; }
    var opener = t.closest && t.closest('[data-modal-open]');
    if (opener) { e.preventDefault(); openModal(opener.getAttribute('data-modal-open')); return; }
    var closer = t.closest && t.closest('[data-modal-close]');
    if (closer) { e.preventDefault(); closeParentModal(closer); }
  });

  doc.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      if (confirmOpen()) { finishConfirm(false); return; }
      var top = stack[stack.length - 1];
      if (!top) {
        // A pop-up the page showed by itself
        top = Array.prototype.filter.call(doc.querySelectorAll('.modal-overlay'), function (m) {
          return m.style.display === 'flex' || m.style.display === 'block';
        }).pop();
      }
      if (top) {
        var x = top.querySelector('.modal-x');
        if (x) x.click(); else closeModal(top);
        return;
      }
      var drawer = doc.getElementById('mobileDrawer');
      if (drawer && drawer.classList.contains('open')) { drawer.classList.remove('open'); doc.body.style.overflow = ''; }
      closeMenus();
    }
    // Keep Tab inside the top-most pop-up
    if (e.key === 'Tab' && stack.length) {
      var scope = stack[stack.length - 1];
      var items = Array.prototype.filter.call(
        scope.querySelectorAll('a[href],button:not([disabled]),input:not([type=hidden]):not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])'),
        function (el) { return el.offsetParent !== null; });
      if (!items.length) return;
      var first = items[0], last = items[items.length - 1];
      if (e.shiftKey && doc.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && doc.activeElement === last) { e.preventDefault(); first.focus(); }
    }
  });

  /* ── Confirmations ─────────────────────────────────────────────────── */
  var pending = null;
  function confirmOpen() { var o = doc.getElementById('confirm-overlay'); return o && o.classList.contains('open'); }
  function finishConfirm(ok) {
    var o = doc.getElementById('confirm-overlay');
    if (o) o.classList.remove('open');
    lockScroll(false);
    var p = pending; pending = null;
    if (p) p(ok);
  }

  var DANGER = /delete|remove|terminate|reject|cancel|revers|deactivat|void|discard|clear|reset|evict|end (this )?lease|write.?off|unassign|archive|reopen/i;

  /** Title, message, button label and tone, read from a confirm() message. */
  function fromMessage(msg) {
    msg = String(msg || '').trim();
    var title = 'Please confirm', body = msg;
    var q = msg.indexOf('?');
    if (q > 0 && q < 140) { title = msg.slice(0, q + 1).trim(); body = msg.slice(q + 1).trim(); }
    else if (msg.length <= 90) { title = msg; body = ''; }
    var danger = DANGER.test(title) || DANGER.test(msg);
    var verbs = [['delete', 'Delete'], ['remove', 'Remove'], ['terminate', 'Terminate'], ['reject', 'Reject'], ['revers', 'Reverse'],
                 ['reopen', 'Reopen'], ['archive', 'Archive'], ['deactivat', 'Deactivate'], ['approve', 'Approve'], ['finalis', 'Finalise'],
                 ['finaliz', 'Finalise'], ['resend', 'Send'], ['send', 'Send'], ['apply', 'Apply'], ['assign', 'Assign'], ['complete', 'Complete'],
                 ['generate', 'Generate'], ['post', 'Post'], ['cancel', 'Yes, cancel'], ['reset', 'Reset'], ['end', 'End'], ['mark', 'Confirm']];
    var ok = 'Confirm', low = title.toLowerCase();
    for (var i = 0; i < verbs.length; i++) { if (low.indexOf(verbs[i][0]) !== -1) { ok = verbs[i][1]; break; } }
    return { title: title, message: body, ok: ok, tone: danger ? 'danger' : 'primary' };
  }

  /**
   * plConfirm({title, message, ok, cancel, tone: 'danger'|'primary'}) → Promise<boolean>
   * A plain string is read like a confirm() message.
   */
  window.plConfirm = function (opts) {
    if (typeof opts === 'string') opts = fromMessage(opts);
    opts = opts || {};
    return new Promise(function (res) {
      var o = doc.getElementById('confirm-overlay');
      if (!o) { res(window.confirm(opts.title + (opts.message ? '\n\n' + opts.message : ''))); return; }
      if (pending) finishConfirm(false);
      var danger = (opts.tone || 'danger') === 'danger';
      doc.getElementById('confirm-title').textContent = opts.title || 'Are you sure?';
      doc.getElementById('confirm-msg').textContent   = opts.message || '';
      doc.getElementById('confirm-msg').style.display = opts.message ? '' : 'none';
      var icon = doc.getElementById('confirm-icon');
      icon.className = 'confirm-icon' + (danger ? '' : ' is-primary');
      icon.innerHTML = danger ? ICON.alert : ICON.check;
      var okBtn = doc.getElementById('confirm-ok');
      okBtn.textContent = opts.ok || (danger ? 'Delete' : 'Confirm');
      okBtn.className = danger ? 'btn-danger' : 'btn-primary';
      doc.getElementById('confirm-cancel').textContent = opts.cancel || 'Cancel';
      pending = res;
      o.classList.add('open');
      lockScroll(true);
      setTimeout(function () { okBtn.focus(); }, 30);
    });
  };

  /** Older pages: confirmAction(url, message, title, label) — go to url once confirmed. */
  window.confirmAction = function (url, message, title, btnLabel) {
    plConfirm({ title: title || 'Are you sure?', message: message || 'This action cannot be undone.', ok: btnLabel || 'Delete', tone: 'danger' })
      .then(function (ok) { if (ok) window.location.href = url; });
  };
  window.closeConfirm = function () { if (confirmOpen()) finishConfirm(false); };

  function wireConfirmDialog() {
    var o = doc.getElementById('confirm-overlay');
    if (!o) return;
    doc.getElementById('confirm-ok').addEventListener('click', function () { finishConfirm(true); });
    doc.getElementById('confirm-cancel').addEventListener('click', function () { finishConfirm(false); });
    o.addEventListener('click', function (e) { if (e.target === o) finishConfirm(false); });
  }

  // onsubmit="return confirm('…')" and onclick="return confirm('…')" become the styled dialog
  var CONFIRM_RX = /^\s*return\s+confirm\(\s*(['"])([\s\S]*)\1\s*\)\s*;?\s*$/;
  function unescapeJs(s) { return s.replace(/\\n/g, '\n').replace(/\\(['"\\])/g, '$1'); }
  function upgradeConfirms(root) {
    Array.prototype.forEach.call((root || doc).querySelectorAll('form[onsubmit],[onclick]'), function (el) {
      var attr = el.tagName === 'FORM' ? 'onsubmit' : 'onclick';
      var m = CONFIRM_RX.exec(el.getAttribute(attr) || '');
      if (!m) return;
      el.setAttribute('data-confirm', unescapeJs(m[2]));
      el.removeAttribute(attr);
    });
  }

  /**
   * The dialog for an element with data-confirm. Optional data-confirm-title,
   * data-confirm-ok and data-confirm-tone (danger | primary) override what is
   * read from the message.
   */
  function confirmOptions(el) {
    var o = fromMessage(el.getAttribute('data-confirm'));
    var t = el.getAttribute('data-confirm-title'), k = el.getAttribute('data-confirm-ok'), tone = el.getAttribute('data-confirm-tone');
    if (t) { o.title = t; o.message = String(el.getAttribute('data-confirm') || '').trim(); }
    if (k) o.ok = k;
    if (tone === 'danger' || tone === 'primary') o.tone = tone;
    return o;
  }

  doc.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f.hasAttribute || !f.hasAttribute('data-confirm') || f._plConfirmed) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    var submitter = e.submitter || null;
    plConfirm(confirmOptions(f)).then(function (ok) {
      if (!ok) return;
      f._plConfirmed = true;
      try {
        if (f.requestSubmit) f.requestSubmit(submitter && submitter.form === f ? submitter : undefined);
        else { carrySubmitter(f, submitter); f.submit(); }
      } catch (err) { carrySubmitter(f, submitter); f.submit(); }
      setTimeout(function () { f._plConfirmed = false; }, 0);
    });
  }, true);

  function carrySubmitter(f, s) {
    if (!s || !s.name) return;
    var h = doc.createElement('input');
    h.type = 'hidden'; h.name = s.name; h.value = s.value;
    f.appendChild(h);
  }

  doc.addEventListener('click', function (e) {
    var el = e.target.closest && e.target.closest('[data-confirm]');
    if (!el || el.tagName === 'FORM' || el._plConfirmed) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    plConfirm(confirmOptions(el)).then(function (ok) {
      if (!ok) return;
      el._plConfirmed = true;
      el.click();
      setTimeout(function () { el._plConfirmed = false; }, 0);
    });
  }, true);

  /* ── Busy buttons: no double submission ────────────────────────────── */
  function setBusy(btn, on) {
    if (!btn || btn.tagName !== 'BUTTON') return;
    if (on) {
      if (btn.classList.contains('is-busy')) return;
      btn.classList.add('is-busy');
      btn._plWasDisabled = btn.disabled;
      var sp = doc.createElement('span');
      sp.className = 'btn-spinner';
      btn.insertBefore(sp, btn.firstChild);
      btn.disabled = true;
    } else {
      btn.classList.remove('is-busy');
      var s = btn.querySelector('.btn-spinner');
      if (s) s.parentNode.removeChild(s);
      btn.disabled = !!btn._plWasDisabled;
    }
  }
  doc.addEventListener('submit', function (e) {
    var f = e.target;
    if ((f.method || '').toLowerCase() !== 'post' || f.target === '_blank' || f.hasAttribute('data-no-busy')) return;
    var submitter = e.submitter;
    setTimeout(function () {
      if (e.defaultPrevented) return;
      var buttons = Array.prototype.slice.call(f.querySelectorAll('button[type=submit],button:not([type])'));
      if (f.id) buttons = buttons.concat(Array.prototype.slice.call(doc.querySelectorAll('button[form="' + f.id + '"]')));
      buttons.forEach(function (b) { if (b === submitter) setBusy(b, true); else { b._plWasDisabled = b.disabled; b.disabled = true; } });
      // A download does not leave the page: give the buttons back
      setTimeout(function () { buttons.forEach(function (b) { if (b === submitter) setBusy(b, false); else b.disabled = !!b._plWasDisabled; }); }, 8000);
    }, 0);
  });
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) Array.prototype.forEach.call(doc.querySelectorAll('.is-busy'), function (b) { setBusy(b, false); });
  });

  /* ── Toasts ────────────────────────────────────────────────────────── */
  var TOAST_ICON = { success: ICON.check, error: ICON.alert, warning: ICON.alert, info: ICON.info };
  var TOAST_TITLE = { success: 'Done', error: 'Something went wrong', warning: 'Please note', info: 'For your information' };

  window.showToast = function (message, type, duration, title) {
    if (type === true) type = 'success';
    if (type === false) type = 'error';
    type = TOAST_ICON[type] ? type : 'info';
    duration = duration || (type === 'error' ? 6500 : 4500);
    var box = doc.getElementById('toast-container');
    if (!box) return;

    var t = doc.createElement('div');
    t.className = 'toast toast-' + type;
    t.setAttribute('role', type === 'error' ? 'alert' : 'status');
    t.innerHTML = '<span class="toast-icon">' + TOAST_ICON[type].replace(/width="20" height="20"/, 'width="16" height="16"') + '</span>'
                + '<div style="flex:1;min-width:0"><div class="toast-title"></div><div class="toast-msg"></div></div>'
                + '<button type="button" class="toast-close" aria-label="Dismiss">' + ICON.x + '</button>'
                + '<span class="toast-bar"></span>';
    t.querySelector('.toast-title').textContent = title || TOAST_TITLE[type];
    t.querySelector('.toast-msg').textContent = message;   // text, never markup
    box.appendChild(t);

    var bar = t.querySelector('.toast-bar');
    bar.style.width = '100%';
    bar.style.transition = 'width ' + duration + 'ms linear';
    requestAnimationFrame(function () { requestAnimationFrame(function () { t.classList.add('show'); bar.style.width = '0%'; }); });

    function remove() { t.classList.add('hide'); setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 260); }
    var timer = setTimeout(remove, duration);
    t.querySelector('.toast-close').addEventListener('click', function () { clearTimeout(timer); remove(); });
  };

  // Messages handed over in the address: ?toast_msg=…, and the older ?success= / ?error=
  function urlToasts() {
    var params = new URLSearchParams(window.location.search);
    var url = new URL(window.location.href);
    var changed = false;
    var msg = params.get('toast_msg');
    if (msg) {
      setTimeout(function () { showToast(msg, params.get('toast_type') || 'success'); }, 200);
      url.searchParams.delete('toast_msg'); url.searchParams.delete('toast_type'); changed = true;
    }
    var known = {
      created: 'Created successfully.', updated: 'Updated successfully.', deleted: 'Deleted successfully.',
      saved: 'Changes saved.', sent: 'Sent successfully.',
      email_exists: 'A user with that email already exists.', not_found: 'Record not found.',
      permission: 'You do not have permission to do that.', validation: 'Please check your input and try again.'
    };
    // Pages that print their own banner for these say so with data-flash on <body>
    if (!msg && !doc.body.hasAttribute('data-own-flash')) {
      var s = params.get('success'), er = params.get('error');
      if (s)  setTimeout(function () { showToast(known[s] || (s.length > 3 && /\s/.test(s) ? s : 'Saved successfully.'), 'success'); }, 200);
      if (er) setTimeout(function () { showToast(known[er] || er, 'error'); }, 200);
    }
    // A pop-up asked for in the link
    var modal = params.get('modal');
    if (modal) {
      var m = doc.getElementById(modal);
      if (m && m.classList.contains('modal-overlay')) setTimeout(function () { openModal(m); }, 120);
      url.searchParams.delete('modal'); changed = true;
    }
    if (changed) window.history.replaceState({}, '', url);
  }

  /* ── Shell ─────────────────────────────────────────────────────────── */
  window.toggleDarkMode = function () {
    var dark = doc.documentElement.classList.toggle('dark');
    try { localStorage.setItem('theme', dark ? 'dark' : 'light'); } catch (e) {}
    Array.prototype.forEach.call(doc.querySelectorAll('[data-theme-label]'), function (el) {
      el.textContent = dark ? 'Light mode' : 'Dark mode';
    });
  };

  window.toggleSidebar = function () {
    var s = doc.getElementById('mainSidebar');
    if (!s) return;
    var collapsed = s.classList.toggle('collapsed');
    try { localStorage.setItem('sidebarCollapsed', collapsed ? '1' : '0'); } catch (e) {}
  };

  window.openMobileDrawer = function () {
    var d = doc.getElementById('mobileDrawer');
    if (d) { d.classList.add('open'); doc.body.style.overflow = 'hidden'; }
  };
  window.closeMobileDrawer = function (e) {
    if (!e || e.target === e.currentTarget || (e.target.closest && e.target.closest('.drawer-overlay'))) {
      var d = doc.getElementById('mobileDrawer');
      if (d) d.classList.remove('open');
      doc.body.style.overflow = '';
    }
  };

  window.toggleSubMenu = function (btn) {
    // A collapsed sidebar has no room for the list: go to the group's first page
    var side = btn.closest('.main-sidebar');
    if (side && side.classList.contains('collapsed') && btn.getAttribute('data-href')) {
      window.location.href = btn.getAttribute('data-href');
      return;
    }
    var el = btn.nextElementSibling;
    if (!el) return;
    var caret = btn.querySelector('.sidebar-submenu-caret');
    var open = el.classList.toggle('hidden') === false;
    if (caret) caret.classList.toggle('open', open);
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  };

  // Menus in the top bar: one open at a time, closed by a click elsewhere
  function closeMenus(except) {
    Array.prototype.forEach.call(doc.querySelectorAll('.dropdown-menu.open,.quick-create-menu.open'), function (m) {
      if (m !== except) m.classList.remove('open');
    });
  }
  window.toggleMenu = function (id) {
    var m = doc.getElementById(id);
    if (!m) return;
    closeMenus(m);
    m.classList.toggle('open');
  };
  window.toggleQuickCreate = function () { toggleMenu('quickCreateMenu'); };
  window.closeQuickCreate  = function () { closeMenus(); };
  doc.addEventListener('click', function (e) {
    if (!e.target.closest || e.target.closest('[data-menu-toggle]') || e.target.closest('.dropdown-menu') || e.target.closest('.quick-create-menu')) return;
    closeMenus();
  });

  /* ── Start ─────────────────────────────────────────────────────────── */
  function start() {
    // Tailwind's space-y-* gives the first field a top margin when hidden inputs
    // precede it; marking them [hidden] takes them out of that sum (they still submit)
    Array.prototype.forEach.call(doc.querySelectorAll('form > input[type=hidden]'), function (i) { i.hidden = true; });
    wireConfirmDialog();
    upgradeConfirms();
    Array.prototype.forEach.call(doc.querySelectorAll('.modal-card'), enhance);
    // Pop-ups already shown by the page's own script count as open
    Array.prototype.forEach.call(doc.querySelectorAll('.modal-overlay'), function (m) {
      if (m.style.display === 'flex' || m.style.display === 'block') { m.style.display = 'flex'; if (stack.indexOf(m) === -1) { stack.push(m); lockScroll(true); } }
    });
    urlToasts();
    var dark = doc.documentElement.classList.contains('dark');
    Array.prototype.forEach.call(doc.querySelectorAll('[data-theme-label]'), function (el) {
      el.textContent = dark ? 'Light mode' : 'Dark mode';
    });
  }
  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', start); else start();
})();
