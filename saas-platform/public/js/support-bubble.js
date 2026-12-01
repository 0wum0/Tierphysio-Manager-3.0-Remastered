/* TheraPano SaaS-Admin — Support-Bubble: Anfragen sehen und direkt beantworten, auf jeder Seite. */
(function () {
    'use strict';
    var root = document.getElementById('sb-root');
    if (!root) return;
    var csrf = root.getAttribute('data-csrf') || '';
    var $ = function (s) { return root.querySelector(s); };
    var fab = $('.sb-fab'), badge = $('.sb-badge'), list = $('.sb-list'), msgs = $('.sb-msgs'),
        form = $('.sb-form'), ta = form.querySelector('textarea'), send = $('.sb-send'),
        err = $('.sb-err'), title = $('.sb-title'), sub = $('.sb-subtitle'), backBtn = $('.sb-back'),
        fullLink = $('.sb-full');
    var current = 0, pollTimer = null, threadTimer = null, lastWaiting = -1;

    function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
    function fmt(d) {
        if (!d) return '';
        var dt = new Date(String(d).replace(' ', 'T'));
        if (isNaN(dt)) return '';
        var today = new Date();
        var same = dt.toDateString() === today.toDateString();
        return same ? dt.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' })
                    : dt.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' }) + ' ' + dt.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
    }
    function api(url, opts) {
        opts = opts || {};
        opts.headers = Object.assign({ 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, opts.headers || {});
        return fetch(url, opts).then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }); });
    }
    function setBadge(n) {
        if (n > 0) { badge.textContent = n > 99 ? '99+' : n; badge.style.display = ''; fab.classList.add('is-alert'); }
        else { badge.style.display = 'none'; fab.classList.remove('is-alert'); }
        fab.setAttribute('aria-label', n > 0 ? 'Support-Chat öffnen, ' + n + ' warten auf Antwort' : 'Support-Chat öffnen');
    }

    function loadList(silent) {
        return api('/api/admin/support/threads').then(function (j) {
            if (!j.success) return;
            setBadge(j.waiting);
            lastWaiting = j.waiting;
            if (!j.items.length) {
                list.innerHTML = '<div class="sb-empty"><strong>Keine offenen Anfragen</strong><br>Alles beantwortet.</div>';
                return;
            }
            list.innerHTML = j.items.map(function (i) {
                var ini = (i.tenant || '?').trim().charAt(0).toUpperCase();
                return '<button type="button" class="sb-item' + (i.needs_reply ? ' wait' : '') + '" data-id="' + i.id + '">' +
                    '<span class="sb-av">' + esc(ini) + '</span><span class="sb-main">' +
                    '<span class="sb-row"><span class="sb-name">' + esc(i.tenant) + '</span><span class="sb-time">' + esc(fmt(i.last_at)) + '</span></span>' +
                    (i.subject ? '<span class="sb-sub" style="font-weight:600;color:inherit">' + esc(i.subject) + '</span>' : '') +
                    '<span class="sb-sub">' + (i.needs_reply ? '<span class="sb-tag">Wartet</span>' : '') + esc(i.preview) + '</span>' +
                    '</span></button>';
            }).join('');
        }).catch(function () {});
    }

    function renderMsgs(items, keepScroll) {
        var atBottom = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight < 60;
        msgs.innerHTML = items.map(function (m) {
            return '<div class="sb-msg' + (m.from === 'admin' ? ' me' : '') + '">' + esc(m.message) +
                '<span class="sb-meta">' + esc(m.name) + ' · ' + esc(fmt(m.at)) + '</span></div>';
        }).join('');
        if (!keepScroll || atBottom) msgs.scrollTop = msgs.scrollHeight;
    }
    function loadThread(id, keep) {
        return api('/api/admin/support/threads/' + id).then(function (j) {
            if (!j.success || id !== current) return;
            title.textContent = j.thread.tenant;
            sub.textContent = j.thread.subject || 'Support-Anfrage #' + id;
            fullLink.href = '/admin/feedback/' + id;
            renderMsgs(j.messages, keep);
        }).catch(function () {});
    }

    function openThread(id) {
        current = id; root.classList.add('in-thread'); err.style.display = 'none';
        msgs.innerHTML = '<div class="sb-empty">Lade …</div>';
        title.textContent = 'Anfrage'; sub.textContent = '';
        loadThread(id, false);
        clearInterval(threadTimer);
        threadTimer = setInterval(function () { if (!document.hidden) loadThread(id, true); }, 15000);
        setTimeout(function () { ta.focus(); }, 50);
    }
    function backToList() {
        current = 0; root.classList.remove('in-thread'); clearInterval(threadTimer); loadList();
    }
    function open() {
        root.classList.add('is-open'); fab.setAttribute('aria-expanded', 'true');
        if (!current) loadList();
    }
    function close() {
        root.classList.remove('is-open'); fab.setAttribute('aria-expanded', 'false'); clearInterval(threadTimer);
    }

    fab.addEventListener('click', function () { root.classList.contains('is-open') ? close() : open(); });
    $('.sb-close').addEventListener('click', close);
    backBtn.addEventListener('click', backToList);
    list.addEventListener('click', function (e) {
        var b = e.target.closest('.sb-item'); if (b) openThread(parseInt(b.getAttribute('data-id'), 10));
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && root.classList.contains('is-open')) close(); });

    ta.addEventListener('input', function () { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 112) + 'px'; });
    ta.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); form.requestSubmit(); }
    });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = ta.value.trim();
        if (!text || !current || send.disabled) return;
        send.disabled = true; err.style.display = 'none';
        var body = new URLSearchParams(); body.set('message', text); body.set('_csrf', csrf);
        api('/api/admin/support/threads/' + current + '/reply', {
            method: 'POST', body: body, headers: { 'X-CSRF-Token': csrf }
        }).then(function (j) {
            if (!j.success) { err.textContent = j.message || 'Senden fehlgeschlagen.'; err.style.display = 'block'; return; }
            ta.value = ''; ta.style.height = 'auto';
            loadThread(current, false);
            loadList();
        }).catch(function () {
            err.textContent = 'Keine Verbindung. Bitte erneut versuchen.'; err.style.display = 'block';
        }).then(function () { send.disabled = false; ta.focus(); });
    });

    /* Zähler im Hintergrund aktuell halten */
    function poll() { if (!document.hidden && !root.classList.contains('is-open')) loadList(true); }
    loadList(true);
    pollTimer = setInterval(poll, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
})();
