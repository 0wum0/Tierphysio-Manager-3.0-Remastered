/* Admin Pro — Tabellen werden auf dem Handy zu Karten (Beschriftung aus dem Tabellenkopf).
   Ausnahmen: Tabellen mit Eingabefeldern, Klasse .no-stack, weniger als 3 Spalten. */
(function () {
    'use strict';
    function labelTables() {
        document.querySelectorAll('.page-inner table, .card table').forEach(function (table) {
            if (table.dataset.apDone || table.classList.contains('no-stack')) return;
            if (table.querySelector('input, select, textarea')) return;
            var ths = table.querySelectorAll('thead th');
            if (ths.length < 3) return;
            var labels = Array.prototype.map.call(ths, function (th) {
                var t = (th.textContent || '').trim();
                return /^(aktionen?|#)?$/i.test(t) ? '' : t;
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
            /* Zelleninhalt bündeln, damit mehrzeilige Zellen (Name + Untertitel + Badge) als Block rechts stehen */
            table.querySelectorAll('tbody > tr > td').forEach(function (td) {
                if (td.firstElementChild && td.firstElementChild.classList.contains('ap-cell')) return;
                var wrap = document.createElement('span');
                wrap.className = 'ap-cell';
                while (td.firstChild) wrap.appendChild(td.firstChild);
                td.appendChild(wrap);
            });
            table.classList.add('ap-stack');
            table.dataset.apDone = '1';
        });
    }
    /* Seiten mit eigener Überschrift im Inhalt: Seitenkopf wird zur kleinen Orientierungszeile (keine doppelte Überschrift) */
    function compactSubheader() {
        var sub = document.querySelector('.subheader');
        var inner = document.querySelector('.page-inner');
        if (!sub || !inner) return;
        var h = inner.querySelector('h1, h2, h3, h4, h5');
        if (!h) return;
        var top = h.getBoundingClientRect().top - inner.getBoundingClientRect().top;
        if (top < 140) sub.classList.add('subheader--crumb');
    }
    function init() { labelTables(); compactSubheader(); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
