import 'dart:async';
import 'dart:io';

import 'package:flutter/gestures.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../ui/kit.dart';
import 'support_common.dart';
import 'support_compose.dart';

/// Ein Support-Verlauf im Chat-Stil – gleiches Verhalten wie der Web-Messenger:
/// Tagestrenner, „Neue Nachrichten“, Gruppierung, Bild-Galerien, Lightbox,
/// Schnellantworten, Erledigt/Wieder öffnen, Systemnotizen, Polling alle 8 s.
class SupportThreadScreen extends StatefulWidget {
  final int id;
  const SupportThreadScreen({super.key, required this.id});

  @override
  State<SupportThreadScreen> createState() => _SupportThreadScreenState();
}

class _Msg {
  final String senderType, senderName, message;
  DateTime? at;
  int isRead;
  final List<Map> atts;
  bool unread;
  _Msg({
    required this.senderType,
    required this.senderName,
    required this.message,
    required this.at,
    required this.isRead,
    required this.atts,
    this.unread = false,
  });
  bool get mine => senderType != 'admin';
  bool get isSys => mine && RegExp(r'^(✅ Als erledigt markiert|🔄 Anfrage wieder geöffnet)').hasMatch(message);
}

class _SupportThreadScreenState extends State<SupportThreadScreen> {
  final _api = ApiService();
  final _input = TextEditingController();
  final _scroll = ScrollController();
  Map<String, dynamic>? _original;
  List<Map<String, dynamic>> _replies = [];
  List<File> _pending = [];
  bool _loading = true, _sending = false, _first = true;
  String? _error, _sig;
  Timer? _poll;
  final _newKey = GlobalKey();

  static const _quick = [
    'Danke! 🙏',
    'Hat funktioniert ✓',
    'Das Problem besteht leider weiterhin.',
    'Ich habe noch eine Frage:',
  ];

  @override
  void initState() {
    super.initState();
    _input.addListener(() => setState(() {}));
    _load();
    _poll = Timer.periodic(const Duration(seconds: 8), (_) => _load(silent: true));
  }

  @override
  void dispose() {
    _poll?.cancel();
    _input.dispose();
    _scroll.dispose();
    super.dispose();
  }

  String _signature(Map o, List<Map> r) =>
      '${r.length}:${r.isEmpty ? '' : r.last['id']}:${r.where((x) => Fmt.int0(x['is_read']) == 1).length}:${o['status']}';

  Future<void> _load({bool silent = false}) async {
    if (_sending && silent) return;
    try {
      final d = await _api.supportThread(widget.id);
      final o = Map<String, dynamic>.from(d['original'] as Map);
      final r = ((d['replies'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
      final sig = _signature(o, r);
      if (!mounted) return;
      if (sig == _sig && !_loading) return;
      final atBottom = !_scroll.hasClients || _scroll.position.pixels >= _scroll.position.maxScrollExtent - 120;
      setState(() {
        _original = o;
        _replies = r;
        _sig = sig;
        _loading = false;
        _error = null;
      });
      if (_first) {
        _first = false;
        WidgetsBinding.instance.addPostFrameCallback((_) {
          final ctx = _newKey.currentContext;
          if (ctx != null) {
            Scrollable.ensureVisible(ctx, alignment: 0.1);
          } else {
            _toBottom(jump: true);
          }
        });
      } else if (atBottom) {
        _toBottom();
      }
    } catch (e) {
      if (!mounted || silent) return;
      setState(() {
        _loading = false;
        _error = e is ApiException ? e.message : 'Verlauf konnte nicht geladen werden.';
      });
    }
  }

  void _toBottom({bool jump = false}) {
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!_scroll.hasClients) return;
      final max = _scroll.position.maxScrollExtent;
      if (jump) {
        _scroll.jumpTo(max);
      } else {
        _scroll.animateTo(max, duration: const Duration(milliseconds: 280), curve: Curves.easeOutCubic);
      }
    });
  }

  /* ── Nachrichten aufbereiten ───────────────────────────────────────── */

  List<_Msg> _messages() {
    final o = _original!;
    final isBc = o['type'] == 'broadcast';
    final seen = o['seen'];
    final raw = <_Msg>[
      _Msg(
        senderType: (o['sender_type'] ?? (isBc ? 'admin' : 'tenant')).toString(),
        senderName: (o['sender_name'] ?? (isBc ? 'TheraPano.de' : 'Du')).toString(),
        message: (o['message'] ?? '').toString(),
        at: Fmt.parse(o['created_at']),
        isRead: seen == null ? 1 : (Fmt.int0(seen) == 1 ? 1 : 0),
        atts: o['attachment'] is Map ? [o['attachment'] as Map] : [],
      ),
    ];
    var reps = _replies;
    if (isBc && reps.isNotEmpty && reps.first['message'] == o['message']) reps = reps.sublist(1);
    for (final r in reps) {
      raw.add(_Msg(
        senderType: (r['sender_type'] ?? 'tenant').toString(),
        senderName: (r['sender_name'] ?? '').toString(),
        message: (r['message'] ?? '').toString(),
        at: Fmt.parse(r['created_at']),
        isRead: Fmt.int0(r['is_read']),
        atts: r['attachment'] is Map ? [r['attachment'] as Map] : [],
        unread: r['sender_type'] == 'admin' && Fmt.int0(r['is_read']) == 0,
      ));
    }
    // Dateien ohne Text innerhalb von 5 Min. nach einer Nachricht derselben Seite → eine Blase.
    final out = <_Msg>[];
    for (final m in raw) {
      final p = out.isEmpty ? null : out.last;
      if (p != null &&
          !p.isSys &&
          p.senderType == m.senderType &&
          m.message.trim().isEmpty &&
          m.atts.isNotEmpty &&
          p.at != null &&
          m.at != null &&
          m.at!.difference(p.at!).inSeconds.abs() <= 300) {
        p.atts.addAll(m.atts);
        p.at = m.at;
        p.isRead = m.isRead;
        if (m.unread) p.unread = true;
        continue;
      }
      out.add(m);
    }
    return out;
  }

  List<Widget> _buildList(BuildContext context) {
    final out = <Widget>[];
    String lastDay = '';
    _Msg? prev;
    var newShown = false;
    for (final m in _messages()) {
      final day = m.at == null ? '' : Fmt.relDay(m.at!);
      if (day.isNotEmpty && day != lastDay) {
        out.add(_DayDivider(day));
        lastDay = day;
        prev = null;
      }
      if (!newShown && m.unread) {
        out.add(_NewDivider(key: _newKey));
        newShown = true;
        prev = null;
      }
      if (m.isSys) {
        out.add(_SysNote(m.message));
        prev = null;
        continue;
      }
      final cont = prev != null &&
          prev.senderType == m.senderType &&
          prev.senderName == m.senderName &&
          prev.at != null &&
          m.at != null &&
          m.at!.difference(prev.at!).inSeconds.abs() < 300;
      out.add(_Bubble(msg: m, cont: cont));
      prev = m;
    }
    return out;
  }

  /* ── Aktionen ───────────────────────────────────────────────────────── */

  Future<void> _send() async {
    final text = _input.text.trim();
    if (text.isEmpty && _pending.isEmpty) return;
    HapticFeedback.lightImpact();
    setState(() => _sending = true);
    final files = List<File>.from(_pending);
    var failed = 0;
    try {
      // Text zuerst (mit der ersten Datei), weitere Dateien einzeln – wie im Web.
      final firstFile = files.isNotEmpty ? files.removeAt(0) : null;
      final res = await _api.supportReply(widget.id, text, file: firstFile);
      if (res['reply'] is Map) _replies.add(Map<String, dynamic>.from(res['reply'] as Map));
      _input.clear();
      setState(() => _pending = files);
      for (final f in files) {
        try {
          final r = await _api.supportReply(widget.id, '', file: f);
          if (r['reply'] is Map) _replies.add(Map<String, dynamic>.from(r['reply'] as Map));
          setState(() => _pending = [..._pending]..remove(f));
        } catch (_) {
          failed++;
        }
      }
      // Antwort auf eine erledigte Anfrage öffnet sie serverseitig wieder → neu laden.
      _sig = null;
      _toBottom();
    } on ApiException catch (e) {
      if (mounted) tpToast(context, e.message, error: true);
    } catch (_) {
      if (mounted) tpToast(context, 'Senden fehlgeschlagen. Bitte prüfe deine Verbindung.', error: true);
    } finally {
      if (mounted) {
        setState(() => _sending = false);
        if (failed > 0) tpToast(context, '$failed Datei(en) konnten nicht gesendet werden.', error: true);
        _load(silent: true);
      }
    }
  }

  Future<void> _setStatus(String status) async {
    if (status == 'resolved') {
      final ok = await showDialog<bool>(
        context: context,
        builder: (c) => AlertDialog(
          title: const Text('Als erledigt markieren?'),
          content: const Text('Du kannst die Anfrage jederzeit wieder öffnen oder einfach antworten.'),
          actions: [
            TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Abbrechen')),
            FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('Erledigt')),
          ],
        ),
      );
      if (ok != true) return;
    }
    try {
      final r = await _api.supportStatus(widget.id, status);
      if (!mounted) return;
      setState(() {
        _original?['status'] = r['status'] ?? status;
        if (r['reply'] is Map) _replies.add(Map<String, dynamic>.from(r['reply'] as Map));
        _sig = null;
      });
      tpToast(context, status == 'resolved' ? 'Als erledigt markiert' : 'Anfrage wieder geöffnet');
      _toBottom();
    } catch (e) {
      if (mounted) tpToast(context, e is ApiException ? e.message : 'Status konnte nicht geändert werden.', error: true);
    }
  }

  Future<void> _attach() async {
    final f = await pickSupportFiles(context);
    if (f.isEmpty) return;
    setState(() => _pending = [..._pending, ...f].take(10).toList());
  }

  void _copy() {
    final o = _original!;
    final st = (o['status'] ?? 'open').toString();
    final lines = ['Anfrage #${o['id']} – ${SupportLabels.title(o)} (${SupportLabels.status[st] ?? st})', ''];
    for (final m in _messages()) {
      final who = m.isSys ? 'System' : (m.mine ? 'Du' : (m.senderName.isEmpty ? 'TheraPano Support' : m.senderName));
      final when = m.at == null ? '' : '${Fmt.date(m.at)} ${Fmt.time(m.at)}';
      lines.add('[$when] $who: ${m.message}${m.atts.isNotEmpty ? ' (📎 ${m.atts.map((a) => a['name']).join(', ')})' : ''}');
    }
    Clipboard.setData(ClipboardData(text: lines.join('\n')));
    tpToast(context, 'Verlauf kopiert');
  }

  /* ── UI ─────────────────────────────────────────────────────────────── */

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final o = _original;
    final st = (o?['status'] ?? 'open').toString();
    final isBc = o?['type'] == 'broadcast';
    final done = st == 'resolved' || st == 'closed';

    return Scaffold(
      appBar: AppBar(
        titleSpacing: 0,
        title: o == null
            ? const Text('Support')
            : Row(children: [
                SupportTypeAvatar((o['type'] ?? 'other').toString(), size: 38),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(SupportLabels.title(o),
                        maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800)),
                    Text(
                      isBc
                          ? 'Neuigkeit von TheraPano'
                          : '${SupportLabels.type[o['type']] ?? ''} · #${o['id']} · ${SupportLabels.status[st] ?? st}',
                      style: TextStyle(fontSize: 12, color: cs.onSurfaceVariant),
                    ),
                  ]),
                ),
              ]),
        actions: [
          if (o != null && !isBc && !done)
            IconButton(
              tooltip: 'Als erledigt markieren',
              onPressed: () => _setStatus('resolved'),
              icon: const Icon(Icons.task_alt_rounded, color: AppTheme.success),
            ),
          if (o != null)
            PopupMenuButton<String>(
              onSelected: (v) {
                if (v == 'copy') _copy();
                if (v == 'reopen') _setStatus('open');
                if (v == 'resolve') _setStatus('resolved');
                if (v == 'reload') _load();
              },
              itemBuilder: (_) => [
                if (!isBc && st == 'resolved') const PopupMenuItem(value: 'reopen', child: Text('Wieder öffnen')),
                if (!isBc && !done) const PopupMenuItem(value: 'resolve', child: Text('Als erledigt markieren')),
                const PopupMenuItem(value: 'copy', child: Text('Verlauf kopieren')),
                const PopupMenuItem(value: 'reload', child: Text('Aktualisieren')),
              ],
            ),
        ],
      ),
      body: _loading
          ? const TpSkeleton(rows: 5, height: 64)
          : _error != null
              ? TpError(message: _error!, onRetry: _load)
              : Column(children: [
                  Expanded(
                    child: ListView(
                      controller: _scroll,
                      padding: const EdgeInsets.fromLTRB(12, 12, 12, 16),
                      children: _buildList(context),
                    ),
                  ),
                  if (done) _DoneBar(closed: st == 'closed', onReopen: st == 'resolved' && !isBc ? () => _setStatus('open') : null),
                  if (st != 'closed') _composer(cs),
                ]),
    );
  }

  Widget _composer(ColorScheme cs) {
    final showQuick = _input.text.trim().isEmpty && _pending.isEmpty && _original?['type'] != 'broadcast';
    final canSend = !_sending && (_input.text.trim().isNotEmpty || _pending.isNotEmpty);
    return Container(
      decoration: BoxDecoration(
        color: Theme.of(context).brightness == Brightness.dark ? AppTheme.darkCard : AppTheme.lightCard,
        border: Border(top: BorderSide(color: cs.outlineVariant.withValues(alpha: 0.5))),
      ),
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(8, 8, 8, 8),
          child: Column(mainAxisSize: MainAxisSize.min, children: [
            if (_pending.isNotEmpty)
              SizedBox(
                height: 80,
                child: ListView(
                  scrollDirection: Axis.horizontal,
                  padding: const EdgeInsets.only(left: 4, bottom: 8),
                  children: [
                    for (final f in _pending)
                      SupportFileChip(file: f, onRemove: _sending ? () {} : () => setState(() => _pending = [..._pending]..remove(f))),
                  ],
                ),
              ),
            if (showQuick)
              SizedBox(
                height: 38,
                child: ListView(
                  scrollDirection: Axis.horizontal,
                  padding: const EdgeInsets.only(left: 4, bottom: 6),
                  children: [
                    for (final q in _quick)
                      Padding(
                        padding: const EdgeInsets.only(right: 6),
                        child: ActionChip(
                          label: Text(q, style: const TextStyle(fontSize: 12)),
                          visualDensity: VisualDensity.compact,
                          onPressed: () {
                            _input.text = q.endsWith(':') ? '$q ' : q;
                            _input.selection = TextSelection.collapsed(offset: _input.text.length);
                          },
                        ),
                      ),
                  ],
                ),
              ),
            Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
              IconButton(
                tooltip: 'Bild oder Dokument anhängen',
                onPressed: _sending ? null : _attach,
                icon: Icon(Icons.attach_file_rounded, color: cs.onSurfaceVariant),
              ),
              Expanded(
                child: TextField(
                  controller: _input,
                  minLines: 1,
                  maxLines: 6,
                  textCapitalization: TextCapitalization.sentences,
                  decoration: InputDecoration(
                    hintText: 'Nachricht schreiben …',
                    filled: true,
                    isDense: true,
                    contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                    border: OutlineInputBorder(borderRadius: BorderRadius.circular(24), borderSide: BorderSide.none),
                    enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(24), borderSide: BorderSide.none),
                    focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(24), borderSide: BorderSide(color: cs.primary)),
                  ),
                ),
              ),
              const SizedBox(width: 6),
              AnimatedScale(
                scale: canSend ? 1 : 0.9,
                duration: const Duration(milliseconds: 150),
                child: Container(
                  decoration: BoxDecoration(
                    gradient: canSend ? AppTheme.brandGradient : null,
                    color: canSend ? null : cs.surfaceContainerHighest,
                    shape: BoxShape.circle,
                  ),
                  child: IconButton(
                    tooltip: 'Senden',
                    onPressed: canSend ? _send : null,
                    icon: _sending
                        ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2.2, color: Colors.white))
                        : Icon(Icons.send_rounded, color: canSend ? Colors.white : cs.onSurfaceVariant),
                  ),
                ),
              ),
            ]),
          ]),
        ),
      ),
    );
  }
}

/* ── Bausteine ───────────────────────────────────────────────────────── */

class _DayDivider extends StatelessWidget {
  final String label;
  const _DayDivider(this.label);

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Center(
      child: Container(
        margin: const EdgeInsets.symmetric(vertical: 10),
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
        decoration: BoxDecoration(color: cs.surfaceContainerHighest, borderRadius: BorderRadius.circular(99)),
        child: Text(label, style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w600, color: cs.onSurfaceVariant)),
      ),
    );
  }
}

class _NewDivider extends StatelessWidget {
  const _NewDivider({super.key});

  @override
  Widget build(BuildContext context) {
    final c = Theme.of(context).colorScheme.primary;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 10),
      child: Row(children: [
        Expanded(child: Divider(color: c.withValues(alpha: 0.5))),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 10),
          child: Text('Neue Nachrichten', style: TextStyle(color: c, fontSize: 12, fontWeight: FontWeight.w800)),
        ),
        Expanded(child: Divider(color: c.withValues(alpha: 0.5))),
      ]),
    );
  }
}

class _SysNote extends StatelessWidget {
  final String text;
  const _SysNote(this.text);

  @override
  Widget build(BuildContext context) {
    final reopen = text.startsWith('🔄');
    final c = reopen ? AppTheme.warning : AppTheme.success;
    return Center(
      child: Container(
        margin: const EdgeInsets.symmetric(vertical: 8, horizontal: 24),
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 7),
        decoration: BoxDecoration(
          color: c.withValues(alpha: 0.1),
          borderRadius: BorderRadius.circular(99),
          border: Border.all(color: c.withValues(alpha: 0.3)),
        ),
        child: Text(text, textAlign: TextAlign.center, style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: c)),
      ),
    );
  }
}

class _DoneBar extends StatelessWidget {
  final bool closed;
  final VoidCallback? onReopen;
  const _DoneBar({required this.closed, this.onReopen});

  @override
  Widget build(BuildContext context) {
    final c = closed ? const Color(0xFF7A7F99) : AppTheme.success;
    return Container(
      width: double.infinity,
      color: c.withValues(alpha: 0.1),
      padding: const EdgeInsets.fromLTRB(16, 8, 8, 8),
      child: Row(children: [
        Expanded(
          child: Text(
            closed
                ? '🔒 Diese Anfrage ist geschlossen. Für ein neues Anliegen starte bitte eine neue Anfrage.'
                : '✅ Diese Anfrage ist erledigt.',
            style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600, color: c),
          ),
        ),
        if (onReopen != null) TextButton(onPressed: onReopen, child: const Text('Wieder öffnen')),
      ]),
    );
  }
}

class _Bubble extends StatelessWidget {
  final _Msg msg;
  final bool cont;
  const _Bubble({required this.msg, required this.cont});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final dark = Theme.of(context).brightness == Brightness.dark;
    final mine = msg.mine;
    final imgs = msg.atts.where((a) => a['image'] == true || a['image'] == 1).toList();
    final docs = msg.atts.where((a) => !(a['image'] == true || a['image'] == 1)).toList();
    final fg = mine ? Colors.white : cs.onSurface;
    final sub = mine ? Colors.white70 : cs.onSurfaceVariant;
    final name = msg.senderName.isEmpty ? 'TheraPano Support' : msg.senderName;
    final r = const Radius.circular(20);
    final small = const Radius.circular(6);

    final bubble = Container(
      constraints: BoxConstraints(maxWidth: MediaQuery.sizeOf(context).width * 0.78),
      padding: EdgeInsets.all(imgs.isNotEmpty && msg.message.isEmpty ? 4 : 10),
      decoration: BoxDecoration(
        gradient: mine ? AppTheme.brandGradient : null,
        color: mine ? null : (dark ? AppTheme.darkCard : AppTheme.lightCard),
        borderRadius: BorderRadius.only(
          topLeft: !mine && cont ? small : r,
          topRight: mine && cont ? small : r,
          bottomLeft: mine ? r : small,
          bottomRight: mine ? small : r,
        ),
        boxShadow:
            mine ? null : [BoxShadow(color: Colors.black.withValues(alpha: dark ? 0.2 : 0.05), blurRadius: 8, offset: const Offset(0, 2))],
      ),
      child: IntrinsicWidth(
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisSize: MainAxisSize.min, children: [
          if (!mine && !cont)
            Padding(
              padding: EdgeInsets.fromLTRB(imgs.isNotEmpty && msg.message.isEmpty ? 6 : 0, 0, 0, 4),
              child: Text(name, style: TextStyle(fontSize: 12, fontWeight: FontWeight.w800, color: cs.primary)),
            ),
          if (imgs.isNotEmpty) Align(alignment: Alignment.centerLeft, widthFactor: 1, child: _Gallery(images: imgs)),
          for (final d in docs) Align(alignment: Alignment.centerLeft, widthFactor: 1, child: _DocTile(att: d, mine: mine)),
          if (msg.message.isNotEmpty)
            Padding(
              padding:
                  EdgeInsets.only(top: imgs.isNotEmpty || docs.isNotEmpty ? 8 : 0, left: imgs.isNotEmpty && docs.isEmpty ? 6 : 0, right: 4),
              child: _LinkText(msg.message, color: fg),
            ),
          const SizedBox(height: 4),
          Padding(
            padding: EdgeInsets.only(
                right: imgs.isNotEmpty && msg.message.isEmpty ? 6 : 0, bottom: imgs.isNotEmpty && msg.message.isEmpty ? 2 : 0),
            child: Row(mainAxisAlignment: MainAxisAlignment.end, children: [
              Text(
                '${msg.atts.length > 1 ? '${msg.atts.length} Dateien · ' : ''}${Fmt.time(msg.at)}',
                style: TextStyle(fontSize: 10.5, color: sub),
              ),
              if (mine) ...[
                const SizedBox(width: 4),
                Icon(msg.isRead == 1 ? Icons.done_all_rounded : Icons.done_rounded,
                    size: 14, color: msg.isRead == 1 ? const Color(0xFFB9F6CA) : sub),
              ],
            ]),
          ),
        ]),
      ),
    );

    return Padding(
      padding: EdgeInsets.only(top: cont ? 2 : 8),
      child: Row(
        mainAxisAlignment: mine ? MainAxisAlignment.end : MainAxisAlignment.start,
        crossAxisAlignment: CrossAxisAlignment.end,
        children: [
          if (!mine) ...[
            cont ? const SizedBox(width: 32) : TpAvatar(name, size: 32, color: AppTheme.primary),
            const SizedBox(width: 6),
          ],
          Flexible(child: bubble),
        ],
      ),
    );
  }
}

/// Bild-Galerie in der Blase: 1 Bild groß, sonst 2-spaltiges Raster,
/// bei 3 Bildern das erste über volle Breite, ab 5 „+N“ auf dem vierten.
class _Gallery extends StatelessWidget {
  final List<Map> images;
  const _Gallery({required this.images});

  @override
  Widget build(BuildContext context) {
    void open(int i) => SupportLightbox.open(context, images, i);
    Widget tile(int i, {double? h}) => GestureDetector(
          onTap: () => open(i),
          child: ClipRRect(
            borderRadius: BorderRadius.circular(14),
            child: SizedBox(
              height: h,
              child: Stack(fit: StackFit.expand, children: [
                SupportImage(images[i]['url'].toString()),
                if (i == 3 && images.length > 4)
                  Container(
                    color: Colors.black54,
                    alignment: Alignment.center,
                    child: Text('+${images.length - 4}',
                        style: const TextStyle(color: Colors.white, fontSize: 24, fontWeight: FontWeight.w800)),
                  ),
              ]),
            ),
          ),
        );

    if (images.length == 1) {
      return SizedBox(
        width: 240,
        height: 200,
        child: GestureDetector(
          onTap: () => open(0),
          child: ClipRRect(
            borderRadius: BorderRadius.circular(14),
            child: SupportImage(images[0]['url'].toString(), fit: BoxFit.cover),
          ),
        ),
      );
    }
    final n = images.length.clamp(2, 4);
    const gap = 4.0;
    return SizedBox(
      width: 240,
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        if (n == 3) ...[
          tile(0, h: 130),
          const SizedBox(height: gap),
          Row(children: [Expanded(child: tile(1, h: 100)), const SizedBox(width: gap), Expanded(child: tile(2, h: 100))]),
        ] else ...[
          Row(children: [Expanded(child: tile(0, h: 110)), const SizedBox(width: gap), Expanded(child: tile(1, h: 110))]),
          if (n == 4) ...[
            const SizedBox(height: gap),
            Row(children: [Expanded(child: tile(2, h: 110)), const SizedBox(width: gap), Expanded(child: tile(3, h: 110))]),
          ],
        ],
      ]),
    );
  }
}

class _DocTile extends StatelessWidget {
  final Map att;
  final bool mine;
  const _DocTile({required this.att, required this.mine});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final ext = (att['ext'] ?? '').toString().toUpperCase();
    final size = supportFileSize(att['size']);
    return Padding(
      padding: const EdgeInsets.only(bottom: 4),
      child: Material(
        color: mine ? Colors.white.withValues(alpha: 0.16) : cs.surfaceContainerHighest.withValues(alpha: 0.7),
        borderRadius: BorderRadius.circular(12),
        child: InkWell(
          borderRadius: BorderRadius.circular(12),
          onTap: () => openSupportFile(context, att),
          child: Padding(
            padding: const EdgeInsets.all(10),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              Container(
                width: 38,
                height: 38,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  color: mine ? Colors.white24 : cs.primary.withValues(alpha: 0.12),
                  borderRadius: BorderRadius.circular(10),
                ),
                child: Text(ext.isEmpty ? '📄' : (ext.length > 4 ? ext.substring(0, 4) : ext),
                    style: TextStyle(fontSize: 10.5, fontWeight: FontWeight.w800, color: mine ? Colors.white : cs.primary)),
              ),
              const SizedBox(width: 10),
              Flexible(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
                  Text((att['name'] ?? 'Datei').toString(),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13, color: mine ? Colors.white : cs.onSurface)),
                  if (size.isNotEmpty) Text(size, style: TextStyle(fontSize: 11, color: mine ? Colors.white70 : cs.onSurfaceVariant)),
                ]),
              ),
              const SizedBox(width: 8),
              Icon(Icons.download_rounded, size: 18, color: mine ? Colors.white : cs.onSurfaceVariant),
            ]),
          ),
        ),
      ),
    );
  }
}

/// Text mit klickbaren Links (wie `linkify` im Web), lange Drücken = kopieren.
class _LinkText extends StatefulWidget {
  final String text;
  final Color color;
  const _LinkText(this.text, {required this.color});

  @override
  State<_LinkText> createState() => _LinkTextState();
}

class _LinkTextState extends State<_LinkText> {
  static final _re = RegExp(r'(https?://[^\s<]+[^\s<.,;:!?)\]"])', caseSensitive: false);
  final _recognizers = <TapGestureRecognizer>[];

  @override
  void dispose() {
    for (final r in _recognizers) {
      r.dispose();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    for (final r in _recognizers) {
      r.dispose();
    }
    _recognizers.clear();
    final spans = <InlineSpan>[];
    var last = 0;
    for (final m in _re.allMatches(widget.text)) {
      if (m.start > last) spans.add(TextSpan(text: widget.text.substring(last, m.start)));
      final url = m.group(0)!;
      final rec = TapGestureRecognizer()..onTap = () => launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
      _recognizers.add(rec);
      spans.add(
          TextSpan(text: url, recognizer: rec, style: const TextStyle(decoration: TextDecoration.underline, fontWeight: FontWeight.w600)));
      last = m.end;
    }
    if (last < widget.text.length) spans.add(TextSpan(text: widget.text.substring(last)));
    return GestureDetector(
      onLongPress: () {
        Clipboard.setData(ClipboardData(text: widget.text));
        HapticFeedback.selectionClick();
        tpToast(context, 'Text kopiert');
      },
      child: Text.rich(
        TextSpan(children: spans),
        style: TextStyle(color: widget.color, fontSize: 14.5, height: 1.38),
      ),
    );
  }
}
