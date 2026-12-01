/* TheraPano — Pro Design: weiches Einblenden, hochzählende Kennzahlen, Kopfzeilen-Schatten.
   Ohne Abhängigkeiten. Alles ist auch ohne dieses Skript sichtbar (Klasse pd-js setzt das Layout im <head>). */
(function () {
    'use strict';
    var doc = document, root = doc.documentElement;
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var $$ = function (s, c) { return Array.prototype.slice.call((c || doc).querySelectorAll(s)); };

    function ready(fn) { if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', fn); else fn(); }

    ready(function () {
        /* ── 1. Einblenden beim Erscheinen ── */
        var sel = '.portal-body .card, .portal-body .pet-card, .portal-body .portal-card, .content-wrapper .panel, .content-wrapper .card, .content-wrapper .stat-card, .content-wrapper .patient-card, .content-wrapper .glass-card, .content-wrapper .list-group, .content-wrapper .table-responsive';
        var targets = $$(sel).filter(function (el) { return !el.closest('.modal, .dropdown-menu, .offcanvas, .tab-pane:not(.active)'); });
        if (reduce || !('IntersectionObserver' in window)) { return; }
        var seen = 0;
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (!en.isIntersecting) return;
                var el = en.target; io.unobserve(el);
                el.style.setProperty('--pd-d', Math.min((seen++ % 8) * 0.045, 0.32) + 's');
                el.classList.add('pd-in');
            });
        }, { threshold: 0.06, rootMargin: '0px 0px -4% 0px' });
        targets.forEach(function (el) { el.classList.add('pd-reveal'); io.observe(el); });
        /* Sicherheitsnetz: nichts bleibt dauerhaft unsichtbar */
        setTimeout(function () { targets.forEach(function (el) { el.classList.add('pd-in'); }); }, 2200);

        /* ── 2. Kennzahlen zählen hoch (nur reine Zahlen, einmalig) ── */
        $$('.stat-card-value').forEach(function (el) {
            if (el.children.length) return;
            var raw = (el.textContent || '').trim();
            var m = raw.match(/^(-?)([\d.]*\d(?:,\d+)?)(\s*(?:€|%|\w{1,4})?)$/);
            if (!m) return;
            var dec = (m[2].split(',')[1] || '').length;
            var end = parseFloat(m[2].replace(/\./g, '').replace(',', '.'));
            if (!isFinite(end) || end === 0) return;
            var sign = m[1], suf = m[3] || '';
            var fmt = function (n) { return sign + n.toLocaleString('de-DE', { minimumFractionDigits: dec, maximumFractionDigits: dec }) + suf; };
            var cio = new IntersectionObserver(function (es) {
                es.forEach(function (e) {
                    if (!e.isIntersecting) return; cio.disconnect();
                    var t0 = performance.now(), dur = 900;
                    (function step(t) {
                        var p = Math.min(1, (t - t0) / dur), k = 1 - Math.pow(1 - p, 3);
                        el.textContent = p < 1 ? fmt(end * k) : raw;
                        if (p < 1) requestAnimationFrame(step);
                    })(t0);
                });
            }, { threshold: 0.4 });
            cio.observe(el);
        });
    });

    /* ── 3. Kopfzeile: Schatten erst beim Scrollen ── */
    var header = doc.querySelector('.app-header'), scroller = doc.querySelector('.app-content') || window, tick = false;
    function onScroll() {
        var y = scroller === window ? window.pageYOffset : scroller.scrollTop;
        if (header) header.classList.toggle('pd-scrolled', (y || window.pageYOffset) > 4);
        tick = false;
    }
    [window, scroller].forEach(function (s) { s.addEventListener('scroll', function () { if (!tick) { tick = true; requestAnimationFrame(onScroll); } }, { passive: true }); });
})();
