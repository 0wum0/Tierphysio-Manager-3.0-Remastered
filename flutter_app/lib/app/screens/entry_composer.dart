import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../services/auth_service.dart';
import '../../services/feature_service.dart';
import '../../ui/dictation.dart';
import '../../ui/entry_text.dart';
import '../../ui/kit.dart';

/// Schreiben in der Akte – Behandlung oder Notiz, neu oder bearbeiten.
///
/// Vollbild mit großem Textfeld, Formatleiste (Fett, Aufzählung),
/// Textbausteinen, Diktat (Ultra), Datum und Markierung.
/// Neue Einträge werden laufend als Entwurf auf dem Gerät gesichert.
class EntryComposer extends StatefulWidget {
  final int patientId;
  final String patientName;
  final String initialType;
  final Map<String, dynamic>? existing;

  const EntryComposer({
    super.key,
    required this.patientId,
    this.patientName = '',
    this.initialType = 'treatment',
    this.existing,
  });

  /// Öffnet den Editor. Liefert `true`, wenn gespeichert wurde.
  static Future<bool> open(
    BuildContext context, {
    required int patientId,
    String patientName = '',
    String type = 'treatment',
    Map<String, dynamic>? existing,
  }) async {
    final r = await Navigator.of(context).push<bool>(MaterialPageRoute(
      fullscreenDialog: true,
      builder: (_) => EntryComposer(patientId: patientId, patientName: patientName, initialType: type, existing: existing),
    ));
    return r == true;
  }

  @override
  State<EntryComposer> createState() => _EntryComposerState();
}

class _EntryComposerState extends State<EntryComposer> {
  final _api = ApiService();
  final _title = TextEditingController();
  final _text = TextEditingController();
  final _textFocus = FocusNode();
  late String _type;
  late DateTime _date;
  int? _typeId;
  String? _badge;
  List<dynamic> _types = [];
  bool _saving = false;
  bool _dirty = false;
  Timer? _draftTimer;

  bool get _isEdit => widget.existing != null;
  bool get _textType => _type == 'treatment' || _type == 'note';
  String get _draftKey => 'entry_draft_${widget.patientId}';

  @override
  void initState() {
    super.initState();
    final e = widget.existing;
    _type = '${e?['type'] ?? widget.initialType}';
    _date = Fmt.parse(e?['entry_date'] ?? e?['created_at']) ?? DateTime.now();
    if (e != null) {
      _title.text = '${e['title'] ?? ''}';
      _text.text = htmlToPlain('${e['content'] ?? ''}');
      _typeId = int.tryParse('${e['treatment_type_id'] ?? ''}');
      final b = '${e['status_badge'] ?? ''}';
      _badge = b.isEmpty || b == 'null' ? null : b;
    } else {
      _restoreDraft();
    }
    _title.addListener(_changed);
    _text.addListener(_changed);
    _api.treatmentTypes().then((t) {
      if (mounted) setState(() => _types = t);
    }).catchError((_) {});
  }

  @override
  void dispose() {
    _draftTimer?.cancel();
    if (!_isEdit && _dirty && !_saving) _writeDraft();
    _title.dispose();
    _text.dispose();
    _textFocus.dispose();
    super.dispose();
  }

  /* ── Entwurf ─────────────────────────────────────────────────────── */

  void _changed() {
    if (!_dirty) setState(() => _dirty = true);
    if (_isEdit) return;
    _draftTimer?.cancel();
    _draftTimer = Timer(const Duration(milliseconds: 600), _writeDraft);
  }

  Future<void> _writeDraft() async {
    final prefs = await SharedPreferences.getInstance();
    if (_title.text.trim().isEmpty && _text.text.trim().isEmpty) {
      await prefs.remove(_draftKey);
      return;
    }
    await prefs.setString(
      _draftKey,
      jsonEncode({'type': _type, 'title': _title.text, 'text': _text.text, 'type_id': _typeId, 'badge': _badge, 'date': Fmt.ymd(_date)}),
    );
  }

  Future<void> _restoreDraft() async {
    final prefs = await SharedPreferences.getInstance();
    final raw = prefs.getString(_draftKey);
    if (raw == null || !mounted) return;
    try {
      final d = Map<String, dynamic>.from(jsonDecode(raw) as Map);
      setState(() {
        _type = '${d['type'] ?? _type}';
        _title.text = '${d['title'] ?? ''}';
        _text.text = '${d['text'] ?? ''}';
        _typeId = d['type_id'] as int?;
        _badge = d['badge'] as String?;
        _date = Fmt.parse(d['date']) ?? _date;
      });
      if (mounted) tpToast(context, 'Entwurf wiederhergestellt');
    } catch (_) {}
  }

  Future<void> _clearDraft() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(_draftKey);
  }

  /* ── Bearbeiten-Helfer ───────────────────────────────────────────── */

  void _wrapBold() {
    final v = _text.text;
    var s = _text.selection.start, e = _text.selection.end;
    if (s < 0 || e < 0) s = e = v.length;
    final sel = v.substring(s, e);
    final insert = '**${sel.isEmpty ? 'fett' : sel}**';
    _text.text = v.substring(0, s) + insert + v.substring(e);
    _text.selection = sel.isEmpty
        ? TextSelection(baseOffset: s + 2, extentOffset: s + 6)
        : TextSelection.collapsed(offset: s + insert.length);
    _textFocus.requestFocus();
  }

  void _bullet() {
    final v = _text.text;
    var pos = _text.selection.start;
    if (pos < 0) pos = v.length;
    final lineStart = v.lastIndexOf('\n', pos > 0 ? pos - 1 : 0) + 1;
    final atLineStart = pos == lineStart || v.substring(lineStart, pos).trim().isEmpty;
    final insert = atLineStart ? '- ' : '\n- ';
    final at = atLineStart ? lineStart : pos;
    final rest = atLineStart ? v.substring(lineStart).replaceFirst(RegExp(r'^\s*'), '') : v.substring(pos);
    _text.text = v.substring(0, at) + insert + rest;
    _text.selection = TextSelection.collapsed(offset: at + insert.length);
    _textFocus.requestFocus();
  }

  void _snippet(String label) {
    final v = _text.text;
    var pos = _text.selection.start;
    if (pos < 0) pos = v.length;
    final before = v.substring(0, pos);
    final needsBreak = before.isNotEmpty && !before.endsWith('\n');
    final insert = '${needsBreak ? '\n\n' : (before.isNotEmpty && !before.endsWith('\n\n') ? '\n' : '')}**$label:** ';
    _text.text = before + insert + v.substring(pos);
    _text.selection = TextSelection.collapsed(offset: pos + insert.length);
    _textFocus.requestFocus();
  }

  Future<void> _dictate() async {
    final t = await showDictationSheet(context, patientId: widget.patientId, title: 'Diktieren');
    if (t == null || t.trim().isEmpty) return;
    DictationButton.insertAtCursor(_text, t.trim());
  }

  Future<void> _pickDate() async {
    final d = await showDatePicker(
      context: context,
      initialDate: _date,
      firstDate: DateTime(2000),
      lastDate: DateTime.now().add(const Duration(days: 365)),
    );
    if (d != null) {
      setState(() => _date = d);
      _changed();
    }
  }

  /* ── Speichern ───────────────────────────────────────────────────── */

  Future<void> _save() async {
    if (_title.text.trim().isEmpty && _text.text.trim().isEmpty) {
      tpToast(context, 'Bitte einen Titel oder Text eingeben.', error: true);
      return;
    }
    FocusScope.of(context).unfocus();
    setState(() => _saving = true);
    final tt = _types.cast<Map?>().firstWhere((t) => int.tryParse('${t?['id']}') == _typeId, orElse: () => null);
    final fallbackTitle = tt?['name'] ?? (_type == 'treatment' ? 'Behandlung' : _type == 'note' ? 'Notiz' : 'Eintrag');
    final data = <String, dynamic>{
      'type': _type,
      'title': _title.text.trim().isNotEmpty ? _title.text.trim() : fallbackTitle,
      'content': plainToHtml(_text.text),
      'entry_date': Fmt.ymd(_date),
      // Beim Bearbeiten setzt der Server alle Felder – deshalb immer mitsenden.
      'treatment_type_id': _type == 'treatment' ? _typeId : null,
      'status_badge': _badge,
    };
    try {
      if (_isEdit) {
        await _api.patientTimelineUpdate(widget.patientId, int.parse('${widget.existing!['id']}'), data);
      } else {
        data.removeWhere((k, v) => v == null);
        await _api.patientTimelineCreate(widget.patientId, data);
        await _clearDraft();
      }
      if (!mounted) return;
      _dirty = false;
      tpToast(context, _isEdit ? 'Änderungen gespeichert' : 'In der Akte gespeichert');
      Navigator.of(context).pop(true);
    } catch (e) {
      if (!mounted) return;
      setState(() => _saving = false);
      tpToast(context, e.toString(), error: true);
    }
  }

  Future<bool> _confirmLeave() async {
    if (!_dirty || _saving) return true;
    if (!_isEdit) {
      // Neue Einträge bleiben als Entwurf erhalten.
      tpToast(context, 'Als Entwurf gesichert');
      return true;
    }
    final r = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('Änderungen verwerfen?'),
        content: const Text('Deine Änderungen an diesem Eintrag gehen verloren.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Weiter bearbeiten')),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('Verwerfen')),
        ],
      ),
    );
    return r == true;
  }

  /* ── Aufbau ──────────────────────────────────────────────────────── */

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final trainer = context.read<AuthService>().isTrainer;
    final dictation = context.watch<FeatureService>().dictation;
    final snippets = trainer
        ? const ['Training', 'Verhalten', 'Fortschritt', 'Hausaufgabe', 'Nächstes Mal']
        : const ['Befund', 'Behandlung', 'Reaktion', 'Hausaufgabe', 'Nächster Termin'];
    final heading = _isEdit
        ? 'Eintrag bearbeiten'
        : _type == 'note'
            ? 'Notiz schreiben'
            : 'Behandlung dokumentieren';

    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;
        if (await _confirmLeave() && context.mounted) Navigator.of(context).pop(false);
      },
      child: Scaffold(
        appBar: AppBar(
          leading: IconButton(
            tooltip: 'Schließen',
            icon: const Icon(Icons.close_rounded),
            onPressed: () => Navigator.maybePop(context),
          ),
          title: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(heading, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700)),
            if (widget.patientName.isNotEmpty)
              Text(widget.patientName, style: TextStyle(fontSize: 12.5, color: cs.onSurfaceVariant, fontWeight: FontWeight.w500)),
          ]),
          actions: [
            Padding(
              padding: const EdgeInsets.only(right: 12),
              child: FilledButton(
                onPressed: _saving ? null : _save,
                child: _saving
                    ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                    : const Text('Speichern'),
              ),
            ),
          ],
        ),
        body: Column(children: [
          Expanded(
            child: ListView(
              keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.manual,
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 16),
              children: [
                if (_textType && !_isEdit) ...[
                  SegmentedButton<String>(
                    segments: const [
                      ButtonSegment(value: 'treatment', icon: Icon(Icons.healing_rounded), label: Text('Behandlung')),
                      ButtonSegment(value: 'note', icon: Icon(Icons.sticky_note_2_outlined), label: Text('Notiz')),
                    ],
                    selected: {_type},
                    onSelectionChanged: (s) {
                      setState(() => _type = s.first);
                      _changed();
                    },
                  ),
                  const SizedBox(height: 12),
                ],
                if (_type == 'treatment' && _types.isNotEmpty) ...[
                  Wrap(spacing: 8, runSpacing: 8, children: [
                    for (final t in _types)
                      ChoiceChip(
                        selected: int.tryParse('${t['id']}') == _typeId,
                        avatar: CircleAvatar(radius: 5, backgroundColor: TpStatus.hexColor(t['color'])),
                        label: Text('${t['name']}'),
                        onSelected: (v) {
                          setState(() => _typeId = v ? int.tryParse('${t['id']}') : null);
                          _changed();
                        },
                      ),
                  ]),
                  const SizedBox(height: 12),
                ],
                Row(children: [
                  ActionChip(
                    avatar: const Icon(Icons.calendar_today_rounded, size: 16),
                    label: Text(Fmt.ymd(_date) == Fmt.ymd(DateTime.now()) ? 'Heute' : Fmt.date(_date)),
                    onPressed: _pickDate,
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: SingleChildScrollView(
                      scrollDirection: Axis.horizontal,
                      child: Row(children: [
                        for (final b in const [('info', 'Info', AppTheme.primary), ('warning', 'Wichtig', AppTheme.warning), ('danger', 'Kritisch', AppTheme.danger), ('success', 'Erledigt', AppTheme.success)])
                          Padding(
                            padding: const EdgeInsets.only(right: 6),
                            child: FilterChip(
                              selected: _badge == b.$1,
                              avatar: Icon(Icons.bookmark_rounded, size: 16, color: b.$3),
                              label: Text(b.$2),
                              onSelected: (v) {
                                setState(() => _badge = v ? b.$1 : null);
                                _changed();
                              },
                            ),
                          ),
                      ]),
                    ),
                  ),
                ]),
                const SizedBox(height: 12),
                TextField(
                  controller: _title,
                  textCapitalization: TextCapitalization.sentences,
                  textInputAction: TextInputAction.next,
                  onSubmitted: (_) => _textFocus.requestFocus(),
                  style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w700),
                  decoration: const InputDecoration(hintText: 'Titel (optional)'),
                ),
                const SizedBox(height: 10),
                TextField(
                  controller: _text,
                  focusNode: _textFocus,
                  autofocus: !_isEdit,
                  minLines: 10,
                  maxLines: null,
                  keyboardType: TextInputType.multiline,
                  textCapitalization: TextCapitalization.sentences,
                  style: const TextStyle(fontSize: 16, height: 1.45),
                  decoration: InputDecoration(
                    hintText: _type == 'note'
                        ? 'Was möchtest du festhalten?'
                        : trainer
                            ? 'Was habt ihr heute trainiert? Wie lief es?'
                            : 'Befund, Behandlung, Reaktion des Tieres, Empfehlungen …',
                    alignLabelWithHint: true,
                  ),
                ),
                const SizedBox(height: 8),
                Text('Tipp: Leerzeile = neuer Absatz · „- “ am Zeilenanfang = Aufzählung · **Text** = fett',
                    style: TextStyle(fontSize: 11.5, color: cs.onSurfaceVariant)),
              ],
            ),
          ),
          // Werkzeugleiste – sitzt immer direkt über der Tastatur.
          Material(
            color: cs.surfaceContainerHigh,
            child: SafeArea(
              top: false,
              child: SizedBox(
                height: 52,
                child: ListView(
                  scrollDirection: Axis.horizontal,
                  padding: const EdgeInsets.symmetric(horizontal: 6),
                  children: [
                    if (dictation)
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 8),
                        child: FilledButton.tonalIcon(
                          onPressed: _dictate,
                          icon: const Icon(Icons.mic_rounded, size: 18),
                          label: const Text('Diktat'),
                        ),
                      ),
                    IconButton(tooltip: 'Fett', onPressed: _wrapBold, icon: const Icon(Icons.format_bold_rounded)),
                    IconButton(tooltip: 'Aufzählung', onPressed: _bullet, icon: const Icon(Icons.format_list_bulleted_rounded)),
                    const VerticalDivider(width: 12, indent: 12, endIndent: 12),
                    for (final s in snippets)
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 3, vertical: 9),
                        child: ActionChip(
                          visualDensity: VisualDensity.compact,
                          label: Text(s),
                          onPressed: () => _snippet(s),
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ),
        ]),
      ),
    );
  }
}
