/* TheraPano — öffentliche Seiten: Navigation, Reveal, Zähler, Hero-Bewegung, FAQ, Formulare.
   Keine Abhängigkeiten. Ohne dieses Skript bleibt jede Seite vollständig lesbar. */
(function () {
    'use strict';
    var doc = document, root = doc.documentElement;
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var $ = function (s, c) { return (c || doc).querySelector(s); };
    var $$ = function (s, c) { return Array.prototype.slice.call((c || doc).querySelectorAll(s)); };

    /* Navigation: Zustand beim Scrollen, Fortschrittsbalken */
    var nav = $('.tp-nav'), bar = $('.pp-progress'), ticking = false;
    function onScroll() {
        var y = window.pageYOffset || 0;
        if (nav) nav.classList.toggle('is-stuck', y > 12);
        if (bar) {
            var h = doc.documentElement.scrollHeight - window.innerHeight;
            bar.style.transform = 'scaleX(' + (h > 0 ? Math.min(1, y / h) : 0) + ')';
        }
        ticking = false;
    }
    window.addEventListener('scroll', function () { if (!ticking) { ticking = true; requestAnimationFrame(onScroll); } }, { passive: true });
    onScroll();

    /* Mobile Menü */
    var toggle = $('#tp-menu-toggle'), menu = $('#tp-mobile-menu');
    if (toggle && menu) {
        var setMenu = function (open) {
            menu.classList.toggle('open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggle.innerHTML = '<i class="bi ' + (open ? 'bi-x-lg' : 'bi-list') + '"></i>';
            doc.body.style.overflow = open ? 'hidden' : '';
        };
        toggle.addEventListener('click', function () { setMenu(!menu.classList.contains('open')); });
        $$('a', menu).forEach(function (a) { a.addEventListener('click', function () { setMenu(false); }); });
        doc.addEventListener('keydown', function (e) { if (e.key === 'Escape') setMenu(false); });
    }

    /* Sanftes Scrollen zu Ankern (CSS scroll-padding regelt den Versatz) */
    $$('a[href^="#"]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            var id = a.getAttribute('href');
            if (id.length < 2) return;
            var t = $(id);
            if (t) { e.preventDefault(); t.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' }); history.replaceState(null, '', id); }
        });
    });

    /* Reveal beim Scrollen */
    var revealEls = $$('.reveal-hidden, .reveal-left');
    function showAll() { revealEls.forEach(function (el) { el.classList.add('is-in'); }); $$('.pp-stage, .pp-chart').forEach(function (e) { e.classList.add('is-in'); }); }
    if (!('IntersectionObserver' in window) || reduce) {
        showAll(); root.classList.add('no-anim');
    } else {
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (!en.isIntersecting) return;
                en.target.classList.add('is-in'); io.unobserve(en.target);
            });
        }, { threshold: 0.12, rootMargin: '0px 0px -6% 0px' });
        revealEls.forEach(function (el, i) {
            /* Geschwister gestaffelt einblenden */
            var sibs = el.parentElement ? $$(':scope > .reveal-hidden', el.parentElement) : [];
            var idx = sibs.indexOf(el);
            if (idx > 0) el.style.setProperty('--d', Math.min(idx * 0.08, 0.4) + 's');
            io.observe(el);
        });
        /* Sicherheitsnetz: nichts bleibt dauerhaft unsichtbar */
        setTimeout(function () { revealEls.forEach(function (el) { if (!el.classList.contains('is-in')) { var r = el.getBoundingClientRect(); if (r.top < window.innerHeight) el.classList.add('is-in'); } }); }, 2500);
        var stageIo = new IntersectionObserver(function (es) { es.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('is-in'); stageIo.unobserve(e.target); } }); }, { threshold: .2 });
        $$('.pp-chart').forEach(function (e) { stageIo.observe(e); });
    }

    /* Zähler */
    function fmt(n, dec) { return n.toLocaleString('de-DE', { minimumFractionDigits: dec, maximumFractionDigits: dec }); }
    $$('[data-count]').forEach(function (el) {
        var end = parseFloat(el.getAttribute('data-count')), dec = parseInt(el.getAttribute('data-dec') || '0', 10),
            suf = el.getAttribute('data-suffix') || '', pre = el.getAttribute('data-prefix') || '';
        el.textContent = pre + fmt(end, dec) + suf;
        if (reduce || !('IntersectionObserver' in window)) return;
        var run = function () {
            var t0 = performance.now(), dur = 1600;
            (function step(t) {
                var p = Math.min(1, (t - t0) / dur), e = 1 - Math.pow(1 - p, 3);
                el.textContent = pre + fmt(end * e, dec) + suf;
                if (p < 1) requestAnimationFrame(step);
            })(t0);
        };
        el.textContent = pre + fmt(0, dec) + suf;
        var cio = new IntersectionObserver(function (es) { es.forEach(function (e) { if (e.isIntersecting) { run(); cio.disconnect(); } }); }, { threshold: .6 });
        cio.observe(el);
    });

    /* Wechselndes Wort im Hero */
    var rot = $('.pp-rotator');
    if (rot && !reduce) {
        var words = (rot.getAttribute('data-words') || '').split('|').filter(Boolean), wi = 0, cur = $('.w', rot);
        if (words.length > 1 && cur) {
            setInterval(function () {
                if (doc.hidden) return;
                cur.classList.add('out');
                setTimeout(function () {
                    wi = (wi + 1) % words.length; cur.textContent = words[wi];
                    cur.classList.remove('out'); cur.classList.add('in');
                    setTimeout(function () { cur.classList.remove('in'); }, 520);
                }, 340);
            }, 2600);
        }
    }

    /* Hero: Produktfenster folgt sanft der Maus (nur mit feinem Zeiger) */
    var stage = $('.pp-stage'), win = stage && $('.pp-window', stage);
    if (stage && win && !reduce && window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
        stage.addEventListener('mousemove', function (e) {
            var r = stage.getBoundingClientRect(), x = (e.clientX - r.left) / r.width - .5, y = (e.clientY - r.top) / r.height - .5;
            win.style.transform = 'rotateY(' + (x * 7) + 'deg) rotateX(' + (-y * 6) + 'deg)';
        });
        stage.addEventListener('mouseleave', function () { win.style.transform = ''; });
    }

    /* Karten: Lichtfleck folgt dem Zeiger */
    if (window.matchMedia('(hover: hover)').matches) {
        $$('.glass-card').forEach(function (c) {
            c.addEventListener('mousemove', function (e) {
                var r = c.getBoundingClientRect();
                c.style.setProperty('--mx', (e.clientX - r.left) + 'px'); c.style.setProperty('--my', (e.clientY - r.top) + 'px');
            });
        });
    }

    /* FAQ: eine Antwort offen, mit Tastatur bedienbar */
    $$('.faq-question').forEach(function (q) {
        var item = q.closest('.faq-item');
        q.setAttribute('aria-expanded', 'false');
        q.addEventListener('click', function () {
            var open = !item.classList.contains('active');
            $$('.faq-item.active').forEach(function (o) { if (o !== item) { o.classList.remove('active'); $('.faq-question', o).setAttribute('aria-expanded', 'false'); } });
            item.classList.toggle('active', open);
            q.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    });

    /* Passwort anzeigen / verbergen, Stärke-Anzeige, Ladezustand beim Absenden */
    $$('.pa-eye').forEach(function (b) {
        b.addEventListener('click', function () {
            var inp = b.parentElement.querySelector('input'); if (!inp) return;
            var show = inp.type === 'password'; inp.type = show ? 'text' : 'password';
            b.innerHTML = '<i class="bi ' + (show ? 'bi-eye-slash' : 'bi-eye') + '"></i>';
            b.setAttribute('aria-label', show ? 'Passwort verbergen' : 'Passwort anzeigen');
        });
    });
    var pw = $('[data-strength]'), meter = $('.pa-meter i');
    if (pw && meter) {
        pw.addEventListener('input', function () {
            var v = pw.value, s = 0;
            if (v.length >= 8) s++; if (v.length >= 12) s++; if (/[A-Z]/.test(v) && /[a-z]/.test(v)) s++; if (/\d/.test(v)) s++; if (/[^A-Za-z0-9]/.test(v)) s++;
            meter.style.width = (s * 20) + '%';
            meter.style.background = s <= 2 ? '#FB7185' : (s <= 3 ? '#FFB454' : '#2DD4BF');
        });
    }
    $$('form').forEach(function (f) {
        f.addEventListener('submit', function () {
            var b = $('.pa-submit', f) || $('button[type="submit"].btn-primary', f);
            if (b && f.checkValidity()) { setTimeout(function () { b.classList.add('is-loading'); }, 0); }
        });
    });
})();
