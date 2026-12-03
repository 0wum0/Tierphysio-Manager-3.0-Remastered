/* TheraPano – Diktat (Sprachaufnahme → korrigierter Text)
 * Verwendung:
 *   TPDictation.attach(buttonEl, {
 *     insert:       function (text) { ... },   // Text einfügen
 *     getPatientId: function () { return 12; }, // optional, verbessert Namen
 *     statusEl:     element                     // optional, für Hinweise
 *   });
 */
(function () {
    if (window.TPDictation) return;

    var MAX_SECONDS = 15 * 60;

    function supported() {
        return !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder);
    }
    function pickMime() {
        var c = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus', 'audio/ogg'];
        for (var i = 0; i < c.length; i++) {
            try { if (MediaRecorder.isTypeSupported(c[i])) return c[i]; } catch (e) {}
        }
        return '';
    }
    function csrf() {
        var el = document.querySelector('input[name="_csrf_token"]') || document.querySelector('meta[name="csrf-token"]');
        return el ? (el.value || el.getAttribute('content') || '') : '';
    }
    function fmt(sec) {
        var m = Math.floor(sec / 60), s = sec % 60;
        return m + ':' + (s < 10 ? '0' : '') + s;
    }

    var active = null; // nur eine Aufnahme gleichzeitig

    function attach(btn, opts) {
        if (!btn || btn.dataset.tpDictation === '1') return;
        btn.dataset.tpDictation = '1';
        opts = opts || {};
        var idleHtml = btn.innerHTML;
        var status = opts.statusEl || null;

        function say(msg, isErr) {
            if (!status) { if (isErr) alert(msg); return; }
            status.textContent = msg || '';
            status.style.color = isErr ? 'var(--bs-danger, #dc3545)' : 'var(--bs-secondary-color, #888)';
        }
        function setIdle() {
            btn.disabled = false;
            btn.classList.remove('tp-dict-rec');
            btn.innerHTML = idleHtml;
        }

        if (!supported()) {
            btn.title = 'Diktat wird von diesem Browser nicht unterstützt';
            btn.disabled = true;
            return;
        }

        btn.addEventListener('click', function (e) {
            e.preventDefault();
            if (active && active.btn === btn) { active.stop(); return; }
            if (active) { say('Es läuft bereits eine Aufnahme.', true); return; }
            start();
        });

        function start() {
            say('');
            navigator.mediaDevices.getUserMedia({
                audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true }
            }).then(function (stream) {
                var mime = pickMime();
                var rec;
                try {
                    rec = new MediaRecorder(stream, mime ? { mimeType: mime, audioBitsPerSecond: 48000 } : undefined);
                } catch (err) {
                    rec = new MediaRecorder(stream);
                }
                var chunks = [], sec = 0, timer = null;
                rec.ondataavailable = function (ev) { if (ev.data && ev.data.size) chunks.push(ev.data); };
                rec.onstop = function () {
                    clearInterval(timer);
                    stream.getTracks().forEach(function (t) { t.stop(); });
                    active = null;
                    var type = (rec.mimeType || mime || 'audio/webm');
                    var blob = new Blob(chunks, { type: type });
                    if (sec < 1 || blob.size < 800) { setIdle(); say('Aufnahme zu kurz.', true); return; }
                    upload(blob, type);
                };
                rec.start(1000);
                btn.classList.add('tp-dict-rec');
                btn.innerHTML = '⏹ Stopp <span class="tp-dict-time">0:00</span>';
                say('Aufnahme läuft – deutlich sprechen. „Punkt“, „Komma“, „neuer Absatz“ werden umgesetzt.');
                timer = setInterval(function () {
                    sec++;
                    var t = btn.querySelector('.tp-dict-time'); if (t) t.textContent = fmt(sec);
                    if (sec >= MAX_SECONDS) rec.stop();
                }, 1000);
                active = { btn: btn, stop: function () { if (rec.state !== 'inactive') rec.stop(); } };
            }).catch(function (err) {
                setIdle();
                var denied = err && (err.name === 'NotAllowedError' || err.name === 'SecurityError');
                say(denied ? 'Mikrofon-Zugriff wurde verweigert. Bitte im Browser erlauben.' : 'Kein Mikrofon gefunden.', true);
            });
        }

        function upload(blob, type) {
            btn.disabled = true;
            btn.classList.remove('tp-dict-rec');
            btn.innerHTML = '<span class="pd-spinner" style="width:12px;height:12px;border-width:2px;display:inline-block;vertical-align:middle;"></span> Wird geschrieben…';
            say('Text wird erkannt und korrigiert …');
            var ext = type.indexOf('mp4') >= 0 ? 'm4a' : (type.indexOf('ogg') >= 0 ? 'ogg' : 'webm');
            var fd = new FormData();
            fd.append('audio', blob, 'diktat.' + ext);
            fd.append('_csrf_token', csrf());
            var pid = opts.getPatientId ? opts.getPatientId() : '';
            if (pid) fd.append('patient_id', pid);
            fd.append('polish', '1');
            fetch('/api/diktat', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unerwartete Antwort (' + r.status + ').' }; }); })
                .then(function (d) {
                    setIdle();
                    if (!d || !d.ok) { say((d && d.error) || 'Diktat fehlgeschlagen.', true); return; }
                    if (opts.insert) opts.insert(d.text);
                    say(d.polished ? '✓ Diktat eingefügt und korrigiert – bitte kurz gegenlesen.' : '✓ Diktat eingefügt – bitte kurz gegenlesen.');
                })
                .catch(function () { setIdle(); say('Keine Verbindung – Diktat konnte nicht gesendet werden.', true); });
        }
    }

    /** Text an Cursorposition (oder am Ende) in eine Quill-Instanz einfügen. */
    function insertIntoQuill(quill, text) {
        if (!quill || !text) return;
        var sel = quill.getSelection();
        var len = quill.getLength();
        var idx = sel ? sel.index : Math.max(0, len - 1);
        var before = idx > 0 ? quill.getText(idx - 1, 1) : '';
        var prefix = (before && !/\s/.test(before)) ? ' ' : '';
        quill.insertText(idx, prefix + text, 'user');
        quill.setSelection(idx + prefix.length + text.length, 0, 'user');
    }

    var css = document.createElement('style');
    css.textContent = '.tp-dict-btn{display:inline-flex;align-items:center;gap:.3rem;font-size:.75rem;padding:.15rem .55rem;}'
        + '.tp-dict-rec{background:#dc3545!important;border-color:#dc3545!important;color:#fff!important;animation:tpDictPulse 1.2s infinite;}'
        + '@keyframes tpDictPulse{0%,100%{box-shadow:0 0 0 0 rgba(220,53,69,.5)}50%{box-shadow:0 0 0 6px rgba(220,53,69,0)}}'
        + '.tp-dict-status{font-size:.74rem;margin-top:.25rem;min-height:1em;}';
    document.head.appendChild(css);

    window.TPDictation = { attach: attach, insertIntoQuill: insertIntoQuill, supported: supported };
})();
