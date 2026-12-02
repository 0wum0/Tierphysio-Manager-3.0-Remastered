/* Pro Polish — kleine Verbesserungen ohne Abhängigkeiten
   1) Tabellen: Spaltenbeschriftung für die Kartenansicht auf dem Handy
   2) Formulare: Absende-Knopf zeigt Ladezustand, verhindert Doppel-Absenden */
(function () {
    'use strict';

    function labelTables() {
        document.querySelectorAll('.card table.table, .panel table.table, .table-responsive table.table').forEach(function (table) {
            if (table.classList.contains('no-stack') || table.dataset.ppDone) return;
            var ths = table.querySelectorAll('thead th');
            if (ths.length < 3) return;
            var labels = Array.prototype.map.call(ths, function (th) {
                var t = (th.textContent || '').trim();
                return /^aktionen?$/i.test(t) ? '' : t;
            });
            table.querySelectorAll('tbody > tr').forEach(function (tr) {
                var i = 0;
                Array.prototype.forEach.call(tr.children, function (td) {
                    if (td.tagName !== 'TD') return;
                    var span = td.colSpan || 1;
                    td.setAttribute('data-label', span > 1 ? '' : (labels[i] || ''));
                    i += span;
                });
            });
            table.classList.add('pp-stack');
            table.dataset.ppDone = '1';
            table.querySelectorAll('tbody > tr').forEach(function (tr) {
                var first = tr.querySelector('td a[href]:not([href^="mailto:"]):not([href^="tel:"])');
                if (first && tr.children[0] && tr.children[0].contains(first)) tr.classList.add('pp-row-link');
            });
        });
    }

    /* Handy-Kartenansicht: die ganze Karte öffnet den Eintrag (nicht nur der kleine Namens-Link) */
    document.addEventListener('click', function (e) {
        var tr = e.target.closest && e.target.closest('tr.pp-row-link');
        if (!tr || e.defaultPrevented || !window.matchMedia('(max-width: 640px)').matches) return;
        if (e.target.closest('a, button, input, select, textarea, label, .dropdown, .dropdown-menu, [data-bs-toggle]')) return;
        var link = tr.querySelector('td:first-child a[href]');
        if (link) window.location.href = link.getAttribute('href');
    });

    function lockSubmit(e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement) || e.defaultPrevented) return;
        if (form.target === '_blank' || form.hasAttribute('data-no-lock')) return;
        var btn = e.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
        if (!btn || btn.classList.contains('pp-loading')) return;
        btn.classList.add('pp-loading');
        window.setTimeout(function () { btn.classList.remove('pp-loading'); }, 8000);
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (form && form.dataset && form.dataset.ppSubmitting === '1' && !e.defaultPrevented) {
            e.preventDefault();
            return;
        }
        window.setTimeout(function () {
            if (!e.defaultPrevented && form instanceof HTMLFormElement && form.target !== '_blank' && !form.hasAttribute('data-no-lock')) {
                form.dataset.ppSubmitting = '1';
                window.setTimeout(function () { delete form.dataset.ppSubmitting; }, 8000);
            }
        }, 0);
        lockSubmit(e);
    });
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('.pp-loading').forEach(function (b) { b.classList.remove('pp-loading'); });
        document.querySelectorAll('form[data-pp-submitting]').forEach(function (f) { delete f.dataset.ppSubmitting; });
    });

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', labelTables);
    else labelTables();
})();
