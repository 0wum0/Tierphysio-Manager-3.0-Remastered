/* TheraPano — Mehrere Dateien/Fotos anhängen
   1) TPFiles.init(input): Auswahl wird gesammelt. Jede neue Auswahl wird zu den bisherigen Dateien HINZUGEFÜGT
      (auch wenn der Handy-Dateiwähler pro Tipp nur eine Datei erlaubt). Liste mit Vorschau und „✕".
      Aktivierung automatisch für <input type="file" data-multi-add>.
   2) TPFiles.shrink(file): große Handy-Fotos (> 1,2 MB) verkleinern (max. 2000 px, JPEG) → Uploads scheitern nicht mehr an der Größe. */
(function () {
    'use strict';
    var MAX_SIDE = 2000, SHRINK_OVER = 1200 * 1024;

    function shrink(file) {
        return new Promise(function (resolve) {
            if (!file || !/^image\/(jpeg|png|webp)$/.test(file.type) || file.size <= SHRINK_OVER) { resolve(file); return; }
            var url = URL.createObjectURL(file), img = new Image();
            img.onload = function () {
                try {
                    var w = img.naturalWidth, h = img.naturalHeight, s = Math.min(1, MAX_SIDE / Math.max(w, h));
                    var c = document.createElement('canvas'); c.width = Math.round(w * s); c.height = Math.round(h * s);
                    var ctx = c.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
                    ctx.drawImage(img, 0, 0, c.width, c.height);
                    c.toBlob(function (blob) {
                        URL.revokeObjectURL(url);
                        if (!blob || blob.size >= file.size) { resolve(file); return; }
                        resolve(new File([blob], file.name.replace(/\.(png|webp|jpe?g)$/i, '') + '.jpg', { type: 'image/jpeg', lastModified: Date.now() }));
                    }, 'image/jpeg', 0.86);
                } catch (e) { URL.revokeObjectURL(url); resolve(file); }
            };
            img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
            img.src = url;
        });
    }

    function sig(f) { return f.name + '|' + f.size + '|' + f.lastModified; }
    function size(n) { return n > 1048576 ? (n / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; }

    var styled = false;
    function addStyle() {
        if (styled) return; styled = true;
        var s = document.createElement('style');
        s.textContent = '.tp-files{display:flex;flex-wrap:wrap;gap:.4rem;margin-top:.45rem}'
          + '.tp-chip{display:flex;align-items:center;gap:.4rem;max-width:100%;padding:.25rem .45rem;border:1px solid var(--bs-border-color,rgba(128,128,128,.35));border-radius:10px;font-size:.76rem;background:var(--bs-tertiary-bg,transparent)}'
          + '.tp-chip img{width:30px;height:30px;object-fit:cover;border-radius:6px;flex:none}'
          + '.tp-chip span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:160px}'
          + '.tp-chip button{border:0;background:none;color:inherit;opacity:.65;cursor:pointer;padding:0 .15rem;font-size:.95rem;line-height:1}'
          + '.tp-note{width:100%;font-size:.72rem;opacity:.65}';
        document.head.appendChild(s);
    }

    function init(input) {
        if (!input || input.__tpMulti) return;
        input.__tpMulti = true; input.multiple = true; addStyle();
        var list = [], box = document.createElement('div');
        box.className = 'tp-files'; input.insertAdjacentElement('afterend', box);

        function render() {
            box.innerHTML = '';
            list.forEach(function (f, i) {
                var chip = document.createElement('div'); chip.className = 'tp-chip';
                if (/^image\//.test(f.type)) { var im = document.createElement('img'); im.alt = ''; im.src = URL.createObjectURL(f); chip.appendChild(im); }
                var nm = document.createElement('span'); nm.textContent = f.name + ' · ' + size(f.size); chip.appendChild(nm);
                var x = document.createElement('button'); x.type = 'button'; x.title = 'Entfernen'; x.textContent = '✕';
                x.addEventListener('click', function () { list.splice(i, 1); sync(); });
                chip.appendChild(x); box.appendChild(chip);
            });
            if (list.length) { var n = document.createElement('div'); n.className = 'tp-note'; n.textContent = list.length + (list.length === 1 ? ' Datei' : ' Dateien') + ' ausgewählt – mit dem Auswahl-Feld oben weitere hinzufügen.'; box.appendChild(n); }
        }
        function sync() {
            try { var dt = new DataTransfer(); list.forEach(function (f) { dt.items.add(f); }); input.files = dt.files; } catch (e) {}
            render();
        }
        input.addEventListener('change', function () {
            Array.prototype.slice.call(input.files || []).forEach(function (f) {
                if (!list.some(function (x) { return sig(x) === sig(f); })) list.push(f);
            });
            sync();
        });
        if (input.form) input.form.addEventListener('reset', function () { list = []; setTimeout(render, 0); });
    }

    window.TPFiles = { shrink: shrink, init: init };
    function auto() { document.querySelectorAll('input[type=file][data-multi-add]').forEach(init); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', auto); else auto();
})();
