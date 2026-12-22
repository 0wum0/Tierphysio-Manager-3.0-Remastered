/* TheraPano SaaS-Admin — Support-Bubble v4: Messenger auf jeder Admin-Seite.
   Liste: Suche, Filter (Wartet / Alle offen / Dringend), Praxis-Status, Priorität.
   Verlauf: Galerien (mehrere Bilder = eine Blase), Bildvorschau mit Blättern, Links klickbar, Infozeile (Nutzer, Seite, Plattform).
   Antworten: Textbausteine, mehrere Dateien (Auswahl, Drag & Drop, Strg+V), "Senden & erledigt", Bearbeitungsstand ändern. */
(function () {
    'use strict';
    var root = document.getElementById('sb-root');
    if (!root) return;
    var csrf = root.getAttribute('data-csrf') || '';
    var $ = function (s) { return root.querySelector(s); };
    var panel = $('.sb-panel'), fab = $('.sb-fab'), badge = $('.sb-badge'), list = $('.sb-list'), msgs = $('.sb-msgs'),
        form = $('.sb-form'), ta = form.querySelector('textarea'), send = $('.sb-send'), doneBtn = $('.sb-done'), err = $('.sb-err'),
        title = $('.sb-title'), sub = $('.sb-subtitle'), headAv = $('.sb-head-av'), backBtn = $('.sb-back'), info = $('.sb-info'),
        fullLink = $('.sb-full'), statusSel = $('.sb-status'), fileIn = $('.sb-file'), chips = $('.sb-chips'),
        search = $('.sb-search input'), filters = $('.sb-filters'), lb = document.getElementById('sb-lightbox');
    var current = 0, threadTimer = null, pending = [], items = [], filter = 'wait', lastWaiting = -1, thread = null;

    /* ── Helfer ── */
    function thumbUrl(u) { u = String(u || ''); return /^(blob:|data:)/.test(u) ? u : u + (u.indexOf('?') < 0 ? '?' : '&') + 'thumb=1'; }
    function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML.replace(/"/g, '&quot;'); }
    function linkify(t) { return esc(t).replace(/(https?:\/\/[^\s<]+[^\s<.,;:!?)\]'"])/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>'); }
    function dt(d) { var x = new Date(String(d || '').replace(' ', 'T')); return isNaN(x) ? null : x; }
    function hm(d) { var x = dt(d); return x ? x.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) : ''; }
    function rel(d) {
        var x = dt(d); if (!x) return '';
        var s = (Date.now() - x.getTime()) / 1000, now = new Date();
        if (s < 60) return 'gerade';
        if (s < 3600) return 'vor ' + Math.floor(s / 60) + ' Min.';
        if (x.toDateString() === now.toDateString()) return hm(d);
        if (x.toDateString() === new Date(Date.now() - 864e5).toDateString()) return 'Gestern';
        if (s < 6 * 864e5) return x.toLocaleDateString('de-DE', { weekday: 'short' });
        return x.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit' });
    }
    function dayLabel(d) {
        var x = dt(d); if (!x) return '';
        if (x.toDateString() === new Date().toDateString()) return 'Heute';
        if (x.toDateString() === new Date(Date.now() - 864e5).toDateString()) return 'Gestern';
        return x.toLocaleDateString('de-DE', { day: '2-digit', month: 'long', year: 'numeric' });
    }
    function size(n) { return !n ? '' : (n > 1048576 ? (n / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'); }
    function hue(s) { var h = 0; s = String(s || ''); for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) % 360; return h; }
    function initials(n) { var p = String(n || '?').trim().split(/\s+/); return ((p[0] || '?')[0] + ((p[1] || '')[0] || '')).toUpperCase(); }
    function api(url, opts) {
        opts = opts || {};
        opts.headers = Object.assign({ 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, opts.headers || {});
        return fetch(url, opts).then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }, function () { return { success: false, message: 'Unerwartete Antwort (' + r.status + ').' }; }); });
    }
    var TYPE = { bug: '🐛 Fehler', support: '🆘 Support', feature: '💡 Idee', question: '❓ Frage', praise: '⭐ Lob', other: '💬 Sonstiges', broadcast: '📢 Ankündigung', direct: '✉️ Nachricht vom Support' };
    var PRIO = { high: 'Hoch', critical: 'Kritisch' };
    var STATE = { suspended: ['Gesperrt', 'sb-st-red'], cancelled: ['Gekündigt', 'sb-st-grey'], paused: ['Pausiert', 'sb-st-blue'], pending: ['Ausstehend', 'sb-st-amber'] };
    function stateTag(s) { var m = STATE[s]; return m ? '<span class="sb-state ' + m[1] + '">' + m[0] + '</span>' : ''; }

    function setBadge(n) {
        badge.textContent = n > 99 ? '99+' : n; badge.style.display = n > 0 ? '' : 'none';
        fab.classList.toggle('is-alert', n > 0);
        fab.setAttribute('aria-label', n > 0 ? 'Support-Chat öffnen, ' + n + ' warten auf Antwort' : 'Support-Chat öffnen');
        fab.querySelector('.sb-fab-label').textContent = n > 0 ? n + (n === 1 ? ' Anfrage wartet' : ' Anfragen warten') : 'Support-Chat';
        if (!current) sub.textContent = n > 0 ? n + ' warten auf Antwort' : 'Alles beantwortet ✓';
    }
    function showErr(m) { err.textContent = m; err.style.display = m ? 'block' : 'none'; err.classList.remove('is-info', 'is-warn'); }
    /* Zustellung der Antwort (E-Mail/Push an die Praxis): bei Problemen sichtbar als Hinweis */
    function showDelivery(j) {
        if (!j || !j.delivery || !j.delivery.summary) return;
        err.textContent = (j.delivery_warning ? '⚠ Antwort gespeichert, aber Benachrichtigung unvollständig – ' : '✓ Antwort gesendet – ') + j.delivery.summary;
        err.classList.add('is-info'); err.classList.toggle('is-warn', !!j.delivery_warning); err.style.display = 'block';
    }

    /* ═══ Liste ═══ */
    function isPrio(i) { return i.priority === 'high' || i.priority === 'critical'; }
    function loadList() {
        return api('/api/admin/support/threads').then(function (j) {
            if (!j.success) return;
            items = j.items || [];
            if (lastWaiting >= 0 && j.waiting > lastWaiting && !root.classList.contains('is-open')) {
                fab.animate && fab.animate([{ transform: 'scale(1)' }, { transform: 'scale(1.12)' }, { transform: 'scale(1)' }], { duration: 450 });
            }
            lastWaiting = j.waiting;
            setBadge(j.waiting);
            renderList();
        }).catch(function () {});
    }
    function renderList() {
        var cnt = { wait: 0, all: items.length, prio: 0 };
        items.forEach(function (i) { if (i.needs_reply) cnt.wait++; if (isPrio(i)) cnt.prio++; });
        filters.querySelectorAll('i[data-c]').forEach(function (el) { var c = cnt[el.getAttribute('data-c')]; el.textContent = c ? c : ''; });
        var q = (search.value || '').trim().toLowerCase();
        var shown = items.filter(function (i) {
            if (filter === 'wait' && !i.needs_reply) return false;
            if (filter === 'prio' && !isPrio(i)) return false;
            if (q && ((i.tenant || '') + ' ' + (i.subject || '') + ' ' + (i.preview || '') + ' ' + (i.user_name || '') + ' #' + i.id).toLowerCase().indexOf(q) < 0) return false;
            return true;
        });
        if (!items.length) { list.innerHTML = '<div class="sb-empty"><b>🎉</b><strong>Keine offenen Anfragen</strong>Alles beantwortet.</div>'; return; }
        if (!shown.length) {
            list.innerHTML = filter === 'wait' && !q
                ? '<div class="sb-empty"><b>✅</b><strong>Niemand wartet auf eine Antwort</strong>Unter „Alle offen“ siehst du laufende Anfragen.</div>'
                : '<div class="sb-empty"><b>🔍</b><strong>Nichts gefunden</strong>Suche oder Filter anpassen.</div>';
            return;
        }
        list.innerHTML = shown.map(function (i) {
            var name = i.tenant || '?';
            return '<button type="button" class="sb-item' + (i.needs_reply ? ' wait' : '') + '" data-id="' + i.id + '">' +
                '<span class="sb-av" style="--h:' + hue(name) + '">' + esc(initials(name)) + (i.needs_reply ? '<span class="sb-wdot"></span>' : '') + '</span>' +
                '<span class="sb-main"><span class="sb-row"><span class="sb-name">' + esc(name) + stateTag(i.tenant_status) + '</span><span class="sb-time">' + esc(rel(i.last_at)) + '</span></span>' +
                (i.subject ? '<span class="sb-subj">' + esc(i.subject) + '</span>' : '') +
                '<span class="sb-sub">' + (i.needs_reply ? '' : 'Du: ') + esc(i.preview) + '</span>' +
                '<span class="sb-tags">' + (i.needs_reply ? '<span class="sb-pill wait">Wartet</span>' : '') +
                    (PRIO[i.priority] ? '<span class="sb-pill p-' + esc(i.priority) + '">' + PRIO[i.priority] + '</span>' : '') +
                    (TYPE[i.type] ? '<span class="sb-pill">' + TYPE[i.type] + '</span>' : '') +
                    '<span class="sb-pill st-' + esc(i.status) + '">' + (i.status === 'open' ? 'Offen' : 'In Bearbeitung') + '</span>' +
                    '<span class="sb-pill">#' + i.id + '</span></span></span></button>';
        }).join('');
    }
    function skeleton() {
        var h = ''; for (var k = 0; k < 4; k++) h += '<div class="sb-skel"><i style="width:2.5rem;height:2.5rem;border-radius:50%"></i><div style="flex:1"><i style="height:.75rem;width:55%;margin:.2rem 0 .5rem"></i><i style="height:.65rem;width:85%"></i></div></div>';
        return h;
    }
    search.addEventListener('input', renderList);
    filters.addEventListener('click', function (e) {
        var b = e.target.closest('button[data-f]'); if (!b) return;
        filter = b.getAttribute('data-f');
        filters.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); });
        renderList();
    });

    /* ═══ Verlauf ═══ */
    function attHtml(a) {
        if (!a) return '';
        if (a.image) return '<img class="sb-img" src="' + esc(thumbUrl(a.url)) + '" data-full="' + esc(a.url) + '" alt="' + esc(a.name) + '" loading="lazy">';
        return '<a class="sb-doc" href="' + esc(a.url) + '" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h6"/></svg><span><b>' + esc(a.name) + '</b><small>' + esc((a.ext || '').toUpperCase()) + (a.size ? ' · ' + size(a.size) : '') + ' · öffnen</small></span></a>';
    }
    function isSys(m) { return m.from === 'tenant' && /^(✅ Als erledigt markiert|🔄 Anfrage wieder geöffnet)/.test(m.message || ''); }
    /* Dateien ohne Text, die innerhalb von 5 Min. auf eine Nachricht derselben Seite folgen → eine Blase mit Galerie */
    function group(list) {
        var out = [];
        list.forEach(function (m) {
            var g = Object.assign({}, m, { atts: m.attachment ? [m.attachment] : [] }), p = out[out.length - 1];
            if (p && !isSys(p) && p.from === g.from && !String(g.message || '').trim() && g.atts.length &&
                Math.abs((dt(g.at) || 0) - (dt(p.at) || 0)) <= 5 * 60000) {
                p.atts = p.atts.concat(g.atts); p.at = g.at; if (g.read !== undefined && g.read !== null) p.read = g.read;
                return;
            }
            out.push(g);
        });
        return out;
    }
    function bubble(m, cont, tenantName) {
        var me = m.from === 'admin';
        var imgs = m.atts.filter(function (a) { return a && a.image; }), docs = m.atts.filter(function (a) { return a && !a.image; }), media = '';
        if (imgs.length === 1) media = attHtml(imgs[0]);
        else if (imgs.length > 1) media = '<div class="sb-gal n' + Math.min(imgs.length, 4) + '">' + imgs.map(function (a, i) {
            return '<span class="sb-gal-i' + (i > 3 ? ' more' : '') + '">' + attHtml(a) + (i === 3 && imgs.length > 4 ? '<b>+' + (imgs.length - 4) + '</b>' : '') + '</span>';
        }).join('') + '</div>';
        media += docs.map(attHtml).join('');
        var tick = me ? '<span class="sb-tick ' + (m.read ? 'read' : '') + '" title="' + (m.read ? 'Gelesen' : 'Zugestellt') + '">✓✓</span>' : '';
        var who = (!me && !cont) ? '<span class="sb-who">' + esc(m.name || tenantName) + '</span>' : '';
        var av = me ? '' : '<span class="sb-mav" style="--h:' + hue(tenantName) + '" aria-hidden="true">' + esc(initials(m.name || tenantName)) + '</span>';
        var cnt = m.atts.length > 1 ? m.atts.length + ' Dateien · ' : '';
        return '<div class="sb-r ' + (me ? 'me' : 'them') + (cont ? ' cont' : '') + '">' + av + '<div class="sb-msg' + (imgs.length > 1 ? ' gal' : '') + '">' + who + media +
            (m.message ? '<span class="sb-txt">' + linkify(m.message) + '</span>' : '') +
            '<span class="sb-meta">' + cnt + esc(hm(m.at)) + ' ' + tick + '</span></div></div>';
    }
    function renderMsgs(list, keep, tenantName) {
        var atBottom = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight < 80, out = '', lastDay = '', prev = null;
        group(list).forEach(function (m) {
            var day = dayLabel(m.at);
            if (day && day !== lastDay) { out += '<div class="sb-day">' + esc(day) + '</div>'; lastDay = day; prev = null; }
            if (isSys(m)) { out += '<div class="sb-sys' + (/^🔄/.test(m.message) ? ' reopen' : '') + '">Praxis: ' + esc(m.message) + '</div>'; prev = null; return; }
            var cont = prev && prev.from === m.from && Math.abs((dt(m.at) || 0) - (dt(prev.at) || 0)) < 5 * 60000;
            out += bubble(m, cont, tenantName); prev = m;
        });
        msgs.innerHTML = out;
        if (!keep || atBottom) msgs.scrollTop = msgs.scrollHeight;
    }
    function setHeader(t) {
        var name = t.tenant || '?';
        headAv.textContent = initials(name); headAv.style.setProperty('--h', hue(name));
        if (t.tenant_id) { title.setAttribute('href', '/admin/tenants/' + t.tenant_id); title.setAttribute('title', 'Praxisprofil öffnen'); }
        else { title.setAttribute('href', '/admin/feedback/' + t.id); title.removeAttribute('title'); }
        title.innerHTML = esc(name) + stateTag(t.tenant_status);
        sub.textContent = (t.subject || 'Support-Anfrage') + ' · #' + t.id;
        fullLink.href = '/admin/feedback/' + t.id;
        statusSel.value = t.status; statusSel.setAttribute('data-s', t.status);
        var bits = [];
        if (TYPE[t.type]) bits.push('<span class="sb-pill">' + TYPE[t.type] + '</span>');
        if (PRIO[t.priority]) bits.push('<span class="sb-pill p-' + esc(t.priority) + '">' + PRIO[t.priority] + '</span>');
        if (t.user_name) bits.push('👤 ' + esc(t.user_name));
        if (t.current_url) bits.push('📍 <a href="https://app.therapano.de' + esc(t.current_url) + '" target="_blank" rel="noopener" title="Seite, auf der die Anfrage gestellt wurde">' + esc(t.current_url.length > 32 ? t.current_url.slice(0, 31) + '…' : t.current_url) + '</a>');
        if (t.platform) bits.push(t.platform === 'web' ? '💻 Web' : '📱 ' + esc(t.platform));
        bits.push('<a href="/admin/feedback/' + t.id + '" title="Vollansicht mit Notiz und „Für Claude kopieren“">Details →</a>');
        info.innerHTML = bits.join(' <span style="opacity:.4">·</span> ');
    }
    function loadThread(id, keep) {
        return api('/api/admin/support/threads/' + id).then(function (j) {
            if (!j.success || id !== current) return;
            thread = j;
            setHeader(j.thread); renderMsgs(j.messages, keep, j.thread.tenant || 'Praxis');
        }).catch(function () {});
    }
    function openThread(id) {
        current = id; thread = null; root.classList.add('in-thread'); showErr(''); pending = []; renderChips();
        msgs.innerHTML = '<div class="sb-empty">Lade …</div>';
        title.textContent = 'Anfrage'; sub.textContent = ''; info.innerHTML = '';
        loadThread(id, false);
        clearInterval(threadTimer);
        threadTimer = setInterval(function () { if (!document.hidden) loadThread(id, true); }, 10000);
        if (window.innerWidth > 575) setTimeout(function () { ta.focus(); }, 50);
    }
    function backToList() {
        current = 0; thread = null; root.classList.remove('in-thread', 'show-quick'); clearInterval(threadTimer);
        title.textContent = 'Support-Chat'; title.setAttribute('href', '/admin/feedback'); title.removeAttribute('title');
        headAv.style.removeProperty('--h');
        setBadge(Math.max(0, lastWaiting)); loadList();
    }
    function open() {
        root.classList.add('is-open'); fab.setAttribute('aria-expanded', 'true'); fit();
        try { root.classList.toggle('is-wide', localStorage.getItem('sb_wide') === '1' && window.innerWidth > 900); } catch (e) {}
        if (!current) { if (!items.length) list.innerHTML = skeleton(); loadList(); if (window.innerWidth > 575) setTimeout(function () { search.focus(); }, 60); }
        else {
            var id = current; loadThread(id, true); clearInterval(threadTimer);
            threadTimer = setInterval(function () { if (!document.hidden) loadThread(id, true); }, 10000);
        }
    }
    function close() { root.classList.remove('is-open'); fab.setAttribute('aria-expanded', 'false'); clearInterval(threadTimer); panel.style.removeProperty('--sb-vh'); }

    /* Handy: Panel folgt der sichtbaren Fläche, damit die Tastatur nichts verdeckt */
    function fit() {
        if (!root.classList.contains('is-open') || window.innerWidth > 575) { panel.style.removeProperty('--sb-vh'); panel.style.removeProperty('top'); return; }
        var vv = window.visualViewport, h = vv ? vv.height : window.innerHeight;
        panel.style.setProperty('--sb-vh', h + 'px');
        panel.style.top = (vv ? vv.offsetTop : 0) + 'px';
        if (current) msgs.scrollTop = msgs.scrollHeight;
    }
    if (window.visualViewport) { window.visualViewport.addEventListener('resize', fit); window.visualViewport.addEventListener('scroll', fit); }
    window.addEventListener('resize', fit);

    /* ═══ Anhänge (mehrere) ═══ */
    function renderChips() {
        chips.innerHTML = pending.map(function (f, i) {
            var img = /^image\//.test(f.type);
            return '<div class="sb-chip">' + (img ? '<img src="' + URL.createObjectURL(f) + '" alt="">' : '<span class="sb-chip-ico">📄</span>') +
                '<span>' + esc(f.name || 'Datei') + '<small>' + size(f.size) + '</small></span><button type="button" data-i="' + i + '" aria-label="Entfernen">&times;</button></div>';
        }).join('');
    }
    function addFiles(files) {
        Array.prototype.slice.call(files || []).forEach(function (f) {
            if (f.size > 10 * 1048576) { showErr('„' + f.name + '“ ist zu groß (max. 10 MB).'); return; }
            if (!pending.some(function (x) { return x.name === f.name && x.size === f.size && x.lastModified === f.lastModified; })) pending.push(f);
        });
        if (pending.length > 10) { pending.length = 10; showErr('Maximal 10 Dateien auf einmal.'); }
        renderChips();
    }
    chips.addEventListener('click', function (e) { var b = e.target.closest('button[data-i]'); if (b) { pending.splice(+b.getAttribute('data-i'), 1); renderChips(); } });
    $('.sb-clip').addEventListener('click', function () { fileIn.click(); });
    fileIn.addEventListener('change', function () { addFiles(fileIn.files); fileIn.value = ''; });
    ta.addEventListener('paste', function (e) {
        var it = (e.clipboardData || {}).items || [], got = [];
        for (var i = 0; i < it.length; i++) if (it[i].kind === 'file') { var f = it[i].getAsFile(); if (f) got.push(f); }
        if (got.length) { e.preventDefault(); addFiles(got); }
    });
    var depth = 0;
    panel.addEventListener('dragenter', function (e) { if (!current || !e.dataTransfer || Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') < 0) return; e.preventDefault(); depth++; root.classList.add('drag'); });
    panel.addEventListener('dragover', function (e) { if (root.classList.contains('drag')) e.preventDefault(); });
    panel.addEventListener('dragleave', function () { if (--depth <= 0) { depth = 0; root.classList.remove('drag'); } });
    panel.addEventListener('drop', function (e) { if (!root.classList.contains('drag')) return; e.preventDefault(); depth = 0; root.classList.remove('drag'); addFiles(e.dataTransfer.files); });

    /* Textbausteine */
    $('.sb-qbtn').addEventListener('click', function () { root.classList.toggle('show-quick'); });
    $('.sb-quick').addEventListener('click', function (e) {
        var b = e.target.closest('button'); if (!b) return;
        ta.value = ta.value.trim() ? ta.value.replace(/\s*$/, '\n') + b.textContent : b.textContent;
        root.classList.remove('show-quick'); grow(); ta.focus();
    });

    /* ═══ Bildvorschau mit Blättern ═══ */
    var lbList = [], lbIdx = 0, lbImg = lb.querySelector('img');
    function lbShow(i) {
        lbIdx = (i + lbList.length) % lbList.length;
        lbImg.src = lbList[lbIdx]; lb.querySelector('.sb-lb-open').href = lbList[lbIdx];
        lb.querySelector('.sb-lb-pos').textContent = lbList.length > 1 ? (lbIdx + 1) + ' / ' + lbList.length + ' ·' : '';
        lb.classList.toggle('multi', lbList.length > 1);
    }
    function lbClose() { lb.hidden = true; lbImg.removeAttribute('src'); }
    msgs.addEventListener('click', function (e) {
        var img = e.target.closest('.sb-img'); if (!img) return;
        e.preventDefault();
        lbList = Array.prototype.map.call(img.closest('.sb-msg').querySelectorAll('.sb-img'), function (x) { return x.getAttribute('data-full'); });
        lb.hidden = false; lbShow(Math.max(0, lbList.indexOf(img.getAttribute('data-full'))));
    });
    lb.querySelector('.sb-lb-prev').addEventListener('click', function (e) { e.stopPropagation(); lbShow(lbIdx - 1); });
    lb.querySelector('.sb-lb-next').addEventListener('click', function (e) { e.stopPropagation(); lbShow(lbIdx + 1); });
    lb.querySelector('.sb-lb-x').addEventListener('click', lbClose);
    lb.addEventListener('click', function (e) { if (e.target === lb) lbClose(); });

    /* ═══ Bedienung ═══ */
    fab.addEventListener('click', function () { root.classList.contains('is-open') ? close() : open(); });
    $('.sb-close').addEventListener('click', close);
    $('.sb-wide').addEventListener('click', function () {
        var on = !root.classList.contains('is-wide'); root.classList.toggle('is-wide', on);
        try { localStorage.setItem('sb_wide', on ? '1' : '0'); } catch (e) {}
    });
    backBtn.addEventListener('click', backToList);
    list.addEventListener('click', function (e) { var b = e.target.closest('.sb-item'); if (b) openThread(parseInt(b.getAttribute('data-id'), 10)); });
    document.addEventListener('keydown', function (e) {
        if (!lb.hidden) {
            if (e.key === 'Escape') lbClose(); else if (e.key === 'ArrowLeft') lbShow(lbIdx - 1); else if (e.key === 'ArrowRight') lbShow(lbIdx + 1);
            return;
        }
        if (e.key === 'Escape' && root.classList.contains('is-open')) { if (root.classList.contains('show-quick')) root.classList.remove('show-quick'); else close(); }
    });
    function grow() { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 128) + 'px'; }
    ta.addEventListener('input', grow);
    ta.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && window.innerWidth > 575) { e.preventDefault(); form.requestSubmit(); }
    });

    function setStatus(v) {
        var body = new URLSearchParams(); body.set('status', v); body.set('_csrf', csrf);
        return api('/api/admin/support/threads/' + current + '/status', { method: 'POST', body: body, headers: { 'X-CSRF-Token': csrf } });
    }
    statusSel.addEventListener('change', function () {
        if (!current) return;
        var v = statusSel.value; statusSel.disabled = true;
        setStatus(v).then(function (j) {
            if (j.success) { statusSel.setAttribute('data-s', v); if (v === 'resolved' || v === 'closed') backToList(); else loadList(); }
            else showErr(j.message || 'Status konnte nicht geändert werden.');
        }).catch(function () { showErr('Keine Verbindung.'); }).then(function () { statusSel.disabled = false; });
    });

    /* Senden: Text + beliebig viele Dateien. Dateien gehen nacheinander raus; nur die letzte
       Teil-Nachricht benachrichtigt die Praxis (eine E-Mail statt einer pro Bild). */
    function postReply(id, text, file, notify, mailText) {
        var fd = new FormData(); fd.append('message', text); fd.append('_csrf', csrf);
        fd.append('notify', notify ? '1' : '0'); if (mailText) fd.append('mail_text', mailText);
        if (file) fd.append('file', file, file.name);
        return api('/api/admin/support/threads/' + id + '/reply', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': csrf } });
    }
    function sendAll(andResolve) {
        var text = ta.value.trim(), id = current;
        if ((!text && !pending.length) || !id || send.disabled) { if (andResolve && id && !text && !pending.length) { resolveOnly(id); } return; }
        send.disabled = doneBtn.disabled = true; showErr('');
        var queue = pending.length ? pending.slice() : [null], last = null, i = 0;
        function next() {
            if (i >= queue.length) return Promise.resolve(last);
            var isLast = i === queue.length - 1;
            return postReply(id, i === 0 ? text : '', queue[i], isLast, isLast && i > 0 ? text : '').then(function (j) {
                if (!j.success) throw new Error(j.message || 'Senden fehlgeschlagen.');
                last = j;
                if (i === 0) { ta.value = ''; grow(); }
                if (queue[i]) { var f = queue[i]; pending = pending.filter(function (x) { return x !== f; }); renderChips(); }
                i++; return next();
            });
        }
        next().then(function (j) {
            pending = []; renderChips();
            if (andResolve) {
                return setStatus('resolved').then(function () { backToList(); });
            }
            return loadThread(id, false).then(loadList).then(function () { showDelivery(j); });
        }).catch(function (e) {
            showErr((e && e.message && e.message !== 'Failed to fetch' ? e.message : 'Keine Verbindung. Bitte erneut versuchen.') + (i > 0 ? ' (' + i + ' von ' + queue.length + ' gesendet)' : ''));
            if (i > 0) loadThread(id, true);
        }).then(function () { send.disabled = doneBtn.disabled = false; if (window.innerWidth > 575 && current) ta.focus(); });
    }
    function resolveOnly(id) {
        doneBtn.disabled = true;
        setStatus('resolved').then(function (j) { if (j.success) backToList(); else showErr(j.message || 'Status konnte nicht geändert werden.'); })
            .catch(function () { showErr('Keine Verbindung.'); }).then(function () { doneBtn.disabled = false; });
    }
    form.addEventListener('submit', function (e) { e.preventDefault(); sendAll(false); });
    doneBtn.addEventListener('click', function () { sendAll(true); });

    /* Zähler im Hintergrund aktuell halten; relative Zeiten auffrischen */
    function poll() { if (!document.hidden && !(root.classList.contains('is-open') && current)) loadList(); }
    loadList();
    setInterval(poll, 30000);
    setInterval(function () { if (root.classList.contains('is-open') && !current) renderList(); }, 60000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });
})();
