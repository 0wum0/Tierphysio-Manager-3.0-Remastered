/* TheraPano SaaS-Admin — Support-Bubble: WhatsApp-artiger Chat. Anfragen lesen, antworten,
   Bilder/Dokumente senden und empfangen, Bearbeitungsstand ändern, Praxisprofil öffnen. */
(function () {
    'use strict';
    var root = document.getElementById('sb-root');
    if (!root) return;
    var csrf = root.getAttribute('data-csrf') || '';
    var $ = function (s) { return root.querySelector(s); };
    var panel = $('.sb-panel'), fab = $('.sb-fab'), badge = $('.sb-badge'), list = $('.sb-list'), msgs = $('.sb-msgs'),
        form = $('.sb-form'), ta = form.querySelector('textarea'), send = $('.sb-send'), err = $('.sb-err'),
        title = $('.sb-title'), sub = $('.sb-subtitle'), headAv = $('.sb-head-av'), backBtn = $('.sb-back'),
        fullLink = $('.sb-full'), statusSel = $('.sb-status'), fileIn = $('.sb-file'), clip = $('.sb-clip'),
        pend = $('.sb-pending'), pimg = $('.sb-pimg'), pico = $('.sb-pico'), pname = $('.sb-pname'), px = $('.sb-px'),
        lb = document.getElementById('sb-lightbox');
    var current = 0, threadTimer = null, pending = null, lastDay = '';

    function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML.replace(/"/g, '&quot;'); }
    function dt(d) { var x = new Date(String(d || '').replace(' ', 'T')); return isNaN(x) ? null : x; }
    function hm(d) { var x = dt(d); return x ? x.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) : ''; }
    function fmt(d) {
        var x = dt(d); if (!x) return '';
        return x.toDateString() === new Date().toDateString() ? hm(d)
            : x.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' }) + ' ' + hm(d);
    }
    function dayLabel(d) {
        var x = dt(d); if (!x) return '';
        if (x.toDateString() === new Date().toDateString()) return 'Heute';
        if (x.toDateString() === new Date(Date.now() - 864e5).toDateString()) return 'Gestern';
        return x.toLocaleDateString('de-DE', { day: '2-digit', month: 'long', year: 'numeric' });
    }
    function size(n) { return !n ? '' : (n > 1048576 ? (n / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'); }
    function api(url, opts) {
        opts = opts || {};
        opts.headers = Object.assign({ 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, opts.headers || {});
        return fetch(url, opts).then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }, function () { return { success: false, message: 'Unerwartete Antwort (' + r.status + ').' }; }); });
    }
    function setBadge(n) {
        if (n > 0) { badge.textContent = n > 99 ? '99+' : n; badge.style.display = ''; fab.classList.add('is-alert'); }
        else { badge.style.display = 'none'; fab.classList.remove('is-alert'); }
        fab.setAttribute('aria-label', n > 0 ? 'Support-Chat öffnen, ' + n + ' warten auf Antwort' : 'Support-Chat öffnen');
    }
    function showErr(m) { err.textContent = m; err.style.display = m ? 'block' : 'none'; err.classList.remove('is-info'); }
    /* Zustellung der Antwort (E-Mail/Push an die Praxis): bei Problemen sichtbar als Hinweis */
    function showDelivery(j) {
        if (!j.delivery) return;
        err.textContent = (j.delivery_warning ? '⚠ Antwort gespeichert, aber Benachrichtigung unvollständig – ' : '✓ Antwort gesendet – ') + j.delivery.summary;
        err.classList.add('is-info'); err.classList.toggle('is-warn', !!j.delivery_warning); err.style.display = 'block';
    }

    /* ── Liste ── */
    var STATE = { suspended: ['Gesperrt', 'sb-st-red'], cancelled: ['Gekündigt', 'sb-st-grey'], paused: ['Pausiert', 'sb-st-blue'], pending: ['Ausstehend', 'sb-st-amber'] };
    function stateTag(s) { var m = STATE[s]; return m ? '<span class="sb-state ' + m[1] + '">' + m[0] + '</span>' : ''; }
    function loadList() {
        return api('/api/admin/support/threads').then(function (j) {
            if (!j.success) return;
            setBadge(j.waiting);
            if (!j.items.length) { list.innerHTML = '<div class="sb-empty"><strong>Keine offenen Anfragen</strong><br>Alles beantwortet.</div>'; return; }
            list.innerHTML = j.items.map(function (i) {
                return '<button type="button" class="sb-item' + (i.needs_reply ? ' wait' : '') + '" data-id="' + i.id + '">' +
                    '<span class="sb-av">' + esc((i.tenant || '?').trim().charAt(0).toUpperCase()) + '</span><span class="sb-main">' +
                    '<span class="sb-row"><span class="sb-name">' + esc(i.tenant) + stateTag(i.tenant_status) + '</span><span class="sb-time">' + esc(fmt(i.last_at)) + '</span></span>' +
                    (i.subject ? '<span class="sb-sub" style="font-weight:600;color:inherit">' + esc(i.subject) + '</span>' : '') +
                    '<span class="sb-sub">' + (i.needs_reply ? '<span class="sb-tag">Wartet</span>' : '') + esc(i.preview) + '</span></span></button>';
            }).join('');
        }).catch(function () {});
    }

    /* ── Verlauf ── */
    function attHtml(a) {
        if (!a) return '';
        if (a.image) return '<a href="' + esc(a.url) + '" class="sb-imglink" data-full="' + esc(a.url) + '"><img class="sb-img" src="' + esc(a.url) + '" alt="' + esc(a.name) + '" loading="lazy"></a>';
        return '<a class="sb-doc" href="' + esc(a.url) + '" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h6"/></svg><span><b>' + esc(a.name) + '</b><small>' + esc((a.ext || '').toUpperCase()) + (a.size ? ' · ' + size(a.size) : '') + '</small></span></a>';
    }
    function msgHtml(m) {
        var me = m.from === 'admin', out = '', day = dayLabel(m.at);
        if (day && day !== lastDay) { out += '<div class="sb-day">' + esc(day) + '</div>'; lastDay = day; }
        var tick = me ? '<span class="sb-tick ' + (m.read ? 'read' : '') + '" title="' + (m.read ? 'Gelesen' : 'Zugestellt') + '">✓✓</span>' : '';
        return out + '<div class="sb-r ' + (me ? 'me' : 'them') + '"><div class="sb-msg">' +
            (me ? '' : '<span class="sb-who">' + esc(m.name) + '</span>') + attHtml(m.attachment) +
            (m.message ? '<span class="sb-txt">' + esc(m.message) + '</span>' : '') +
            '<span class="sb-meta">' + esc(hm(m.at)) + tick + '</span></div></div>';
    }
    function renderMsgs(items, keep) {
        var atBottom = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight < 80;
        lastDay = '';
        msgs.innerHTML = items.map(msgHtml).join('');
        if (!keep || atBottom) msgs.scrollTop = msgs.scrollHeight;
    }
    function setHeader(t) {
        headAv.textContent = (t.tenant || '?').trim().charAt(0).toUpperCase();
        if (t.tenant_id) { title.setAttribute('href', '/admin/tenants/' + t.tenant_id); title.setAttribute('title', 'Praxisprofil öffnen'); }
        else { title.setAttribute('href', '/admin/feedback/' + t.id); title.removeAttribute('title'); }
        title.innerHTML = esc(t.tenant) + stateTag(t.tenant_status);
        sub.textContent = t.subject || 'Support-Anfrage #' + t.id;
        fullLink.href = '/admin/feedback/' + t.id;
        statusSel.value = t.status; statusSel.setAttribute('data-s', t.status);
    }
    function loadThread(id, keep) {
        return api('/api/admin/support/threads/' + id).then(function (j) {
            if (!j.success || id !== current) return;
            setHeader(j.thread); renderMsgs(j.messages, keep);
        }).catch(function () {});
    }
    function openThread(id) {
        current = id; root.classList.add('in-thread'); showErr(''); setPending(null);
        msgs.innerHTML = '<div class="sb-empty">Lade …</div>';
        title.textContent = 'Anfrage'; sub.textContent = '';
        loadThread(id, false);
        clearInterval(threadTimer);
        threadTimer = setInterval(function () { if (!document.hidden) loadThread(id, true); }, 12000);
        if (window.innerWidth > 575) setTimeout(function () { ta.focus(); }, 50);
    }
    function backToList() {
        current = 0; root.classList.remove('in-thread'); clearInterval(threadTimer);
        title.textContent = 'Support-Chat'; title.setAttribute('href', '/admin/feedback'); title.removeAttribute('title');
        sub.textContent = 'Offene Anfragen der Praxen'; loadList();
    }
    function open() { root.classList.add('is-open'); fab.setAttribute('aria-expanded', 'true'); fit(); if (!current) loadList(); }
    function close() { root.classList.remove('is-open'); fab.setAttribute('aria-expanded', 'false'); clearInterval(threadTimer); panel.style.removeProperty('--sb-vh'); }

    /* Handy: Panel folgt der sichtbaren Fläche, damit die Tastatur nichts verdeckt */
    function fit() {
        if (!root.classList.contains('is-open') || window.innerWidth > 575) { panel.style.removeProperty('--sb-vh'); return; }
        var vv = window.visualViewport, h = vv ? vv.height : window.innerHeight;
        panel.style.setProperty('--sb-vh', h + 'px');
        panel.style.top = (vv ? vv.offsetTop : 0) + 'px';
        if (current) msgs.scrollTop = msgs.scrollHeight;
    }
    if (window.visualViewport) { window.visualViewport.addEventListener('resize', fit); window.visualViewport.addEventListener('scroll', fit); }
    window.addEventListener('resize', fit);

    /* ── Anhang ── */
    function setPending(f) {
        pending = f || null;
        if (!f) { pend.classList.remove('on'); fileIn.value = ''; return; }
        if (f.size > 10 * 1048576) { showErr('Datei zu groß (max. 10 MB).'); pending = null; fileIn.value = ''; return; }
        showErr(''); pname.textContent = f.name + ' · ' + size(f.size); pend.classList.add('on');
        if (/^image\//.test(f.type)) { pimg.src = URL.createObjectURL(f); pimg.style.display = ''; pico.style.display = 'none'; }
        else { pimg.style.display = 'none'; pico.style.display = ''; }
    }
    clip.addEventListener('click', function () { fileIn.click(); });
    fileIn.addEventListener('change', function () { setPending(fileIn.files[0]); });
    px.addEventListener('click', function () { setPending(null); });
    ta.addEventListener('paste', function (e) {
        var it = (e.clipboardData || {}).items || [];
        for (var i = 0; i < it.length; i++) if (it[i].kind === 'file') { var f = it[i].getAsFile(); if (f) { setPending(f); e.preventDefault(); break; } }
    });
    ['dragenter', 'dragover'].forEach(function (ev) { panel.addEventListener(ev, function (e) { if (current) { e.preventDefault(); root.classList.add('drag'); } }); });
    ['dragleave', 'drop'].forEach(function (ev) { panel.addEventListener(ev, function () { root.classList.remove('drag'); }); });
    panel.addEventListener('drop', function (e) { if (!current) return; e.preventDefault(); if (e.dataTransfer.files[0]) setPending(e.dataTransfer.files[0]); });

    /* Bild groß ansehen */
    msgs.addEventListener('click', function (e) {
        var a = e.target.closest('.sb-imglink'); if (!a) return;
        e.preventDefault(); lb.querySelector('img').src = a.getAttribute('data-full'); lb.hidden = false;
    });
    lb.addEventListener('click', function () { lb.hidden = true; lb.querySelector('img').removeAttribute('src'); });

    /* ── Events ── */
    fab.addEventListener('click', function () { root.classList.contains('is-open') ? close() : open(); });
    $('.sb-close').addEventListener('click', close);
    backBtn.addEventListener('click', backToList);
    list.addEventListener('click', function (e) { var b = e.target.closest('.sb-item'); if (b) openThread(parseInt(b.getAttribute('data-id'), 10)); });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (!lb.hidden) { lb.click(); return; }
        if (root.classList.contains('is-open')) close();
    });
    ta.addEventListener('input', function () { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 112) + 'px'; });
    ta.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && window.innerWidth > 575) { e.preventDefault(); form.requestSubmit(); }
    });

    statusSel.addEventListener('change', function () {
        if (!current) return;
        var v = statusSel.value, body = new URLSearchParams(); body.set('status', v); body.set('_csrf', csrf);
        statusSel.disabled = true;
        api('/api/admin/support/threads/' + current + '/status', { method: 'POST', body: body, headers: { 'X-CSRF-Token': csrf } })
            .then(function (j) {
                if (j.success) { statusSel.setAttribute('data-s', v); if (v === 'resolved' || v === 'closed') { backToList(); } else { loadList(); } }
                else { showErr(j.message || 'Status konnte nicht geändert werden.'); }
            }).catch(function () { showErr('Keine Verbindung.'); })
            .then(function () { statusSel.disabled = false; });
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = ta.value.trim();
        if ((!text && !pending) || !current || send.disabled) return;
        send.disabled = true; showErr('');
        var fd = new FormData(); fd.append('message', text); fd.append('_csrf', csrf);
        if (pending) fd.append('file', pending);
        api('/api/admin/support/threads/' + current + '/reply', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': csrf } })
            .then(function (j) {
                if (!j.success) { showErr(j.message || 'Senden fehlgeschlagen.'); return; }
                ta.value = ''; ta.style.height = 'auto'; setPending(null);
                return loadThread(current, false).then(loadList).then(function () { showDelivery(j); });
            }).catch(function () { showErr('Keine Verbindung. Bitte erneut versuchen.'); })
            .then(function () { send.disabled = false; if (window.innerWidth > 575) ta.focus(); });
    });

    /* Zähler im Hintergrund aktuell halten */
    function poll() { if (!document.hidden && !root.classList.contains('is-open')) loadList(); }
    loadList();
    setInterval(poll, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
})();
