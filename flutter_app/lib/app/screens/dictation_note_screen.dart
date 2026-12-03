import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';

import '../../core/terminology.dart';
import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../services/auth_service.dart';
import '../../services/feature_service.dart';
import '../../ui/dictation.dart';
import '../../ui/kit.dart';
import 'appointment_editor.dart' show PatientPicker;

String _esc(String s) => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');

/// Klartext (Absätze durch Leerzeilen) → HTML für die Akte.
String plainToHtml(String plain) => plain
    .trim()
    .split(RegExp(r'\n\s*\n'))
    .where((p) => p.trim().isNotEmpty)
    .map((p) => '<p>${_esc(p.trim()).replaceAll('\n', '<br>')}</p>')
    .join();

/// Diktat direkt in die Akte: Patient wählen → einsprechen → prüfen → speichern.
class DictationNoteScreen extends StatefulWidget {
  final int? patientId;
  final String? patientName;
  const DictationNoteScreen({super.key, this.patientId, this.patientName});
  @override
  State<DictationNoteScreen> createState() => _DictationNoteScreenState();
}

class _DictationNoteScreenState extends State<DictationNoteScreen> {
  final _api = ApiService();
  final _text = TextEditingController();
  final _title = TextEditingController();
  Map<String, dynamic>? _patient;
  String _type = 'treatment';
  int? _typeId;
  List<dynamic> _types = [];
  bool _saving = false;

  @override
  void initState() {
    super.initState();
    if (widget.patientId != null) _patient = {'id': widget.patientId, 'name': widget.patientName ?? 'Patient'};
    _api.treatmentTypes().then((t) {
      if (mounted) setState(() => _types = t);
    }).catchError((_) {});
  }

  @override
  void dispose() {
    _text.dispose();
    _title.dispose();
    super.dispose();
  }

  Future<void> _dictate() async {
    final t = await showDictationSheet(context, patientId: int.tryParse('${_patient?['id'] ?? ''}'), title: 'Behandlung diktieren');
    if (t == null || t.trim().isEmpty) return;
    setState(() {
      if (_text.text.trim().isEmpty) {
        _text.text = t.trim();
      } else {
        _text.text = '${_text.text.trimRight()}\n\n${t.trim()}';
      }
    });
  }

  Future<void> _save() async {
    final pid = int.tryParse('${_patient?['id'] ?? ''}');
    if (pid == null) {
      tpToast(context, 'Bitte zuerst den Patienten wählen.', error: true);
      return;
    }
    if (_text.text.trim().isEmpty) {
      tpToast(context, 'Der Text ist noch leer.', error: true);
      return;
    }
    setState(() => _saving = true);
    try {
      final type = _types.cast<Map?>().firstWhere((t) => int.tryParse('${t?['id']}') == _typeId, orElse: () => null);
      await _api.patientTimelineCreate(pid, {
        'type': _type,
        'title': _title.text.trim().isNotEmpty ? _title.text.trim() : (type?['name'] ?? (_type == 'treatment' ? 'Behandlung' : 'Notiz')),
        'content': plainToHtml(_text.text),
        'entry_date': Fmt.ymd(DateTime.now()),
        if (_type == 'treatment' && _typeId != null) 'treatment_type_id': _typeId,
      });
      if (!mounted) return;
      tpToast(context, 'In der Akte gespeichert');
      if (context.canPop()) {
        context.pop(true);
      } else {
        context.go('/patienten/$pid');
      }
    } catch (e) {
      if (!mounted) return;
      setState(() => _saving = false);
      tpToast(context, e.toString(), error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final term = Terminology(isTrainer: context.read<AuthService>().isTrainer);
    final f = context.watch<FeatureService>();

    return Scaffold(
      appBar: AppBar(title: const Text('Diktat')),
      body: ListView(padding: const EdgeInsets.fromLTRB(16, 4, 16, 120), children: [
        TpCard(
          margin: EdgeInsets.zero,
          onTap: () async {
            final p = await showModalBottomSheet<Map<String, dynamic>>(
              context: context,
              isScrollControlled: true,
              useSafeArea: true,
              builder: (_) => const PatientPicker(),
            );
            if (p != null) setState(() => _patient = p);
          },
          child: Row(children: [
            _patient == null ? TpIconBadge(Icons.pets_rounded, color: cs.primary) : TpAvatar('${_patient!['name']}', size: 42),
            const SizedBox(width: 14),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(_patient == null ? '${term.patientSingular} wählen' : '${_patient!['name']}',
                    style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
                Text(_patient == null ? 'Für wen ist der Eintrag?' : 'Eintrag landet in der ${term.patientRecord}',
                    style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13)),
              ]),
            ),
            Icon(Icons.chevron_right_rounded, color: cs.onSurfaceVariant),
          ]),
        ),
        const SizedBox(height: 14),
        SegmentedButton<String>(
          segments: const [
            ButtonSegment(value: 'treatment', icon: Icon(Icons.healing_rounded), label: Text('Behandlung')),
            ButtonSegment(value: 'note', icon: Icon(Icons.sticky_note_2_outlined), label: Text('Notiz')),
          ],
          selected: {_type},
          onSelectionChanged: (s) => setState(() => _type = s.first),
        ),
        if (_type == 'treatment' && _types.isNotEmpty) ...[
          const SizedBox(height: 12),
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final t in _types)
              ChoiceChip(
                selected: int.tryParse('${t['id']}') == _typeId,
                avatar: CircleAvatar(radius: 5, backgroundColor: TpStatus.hexColor(t['color'])),
                label: Text('${t['name']}'),
                onSelected: (v) => setState(() => _typeId = v ? int.tryParse('${t['id']}') : null),
              ),
          ]),
        ],
        const SizedBox(height: 14),
        TextField(controller: _title, decoration: const InputDecoration(labelText: 'Titel (optional)')),
        const SizedBox(height: 12),

        // Großer Diktier-Knopf
        if (f.dictation || !f.loaded)
          TpCard(
            margin: EdgeInsets.zero,
            gradient: AppTheme.brandGradient,
            onTap: _dictate,
            padding: const EdgeInsets.symmetric(vertical: 18, horizontal: 18),
            child: Row(children: [
              Container(
                width: 52,
                height: 52,
                decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.2), shape: BoxShape.circle),
                child: const Icon(Icons.mic_rounded, color: Colors.white, size: 28),
              ),
              const SizedBox(width: 14),
              Expanded(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(_text.text.isEmpty ? 'Jetzt einsprechen' : 'Weiter diktieren',
                      style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 17)),
                  const Text('Wird abgeschrieben und Korrektur gelesen', style: TextStyle(color: Colors.white70, fontSize: 12.5)),
                ]),
              ),
            ]),
          ),
        const SizedBox(height: 12),
        TextField(
          controller: _text,
          minLines: 8,
          maxLines: 20,
          onChanged: (_) => setState(() {}),
          textCapitalization: TextCapitalization.sentences,
          decoration: const InputDecoration(
            labelText: 'Text',
            alignLabelWithHint: true,
            hintText: 'Diktierter Text erscheint hier – du kannst ihn vor dem Speichern bearbeiten.',
          ),
        ),
      ]),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 12),
          child: FilledButton.icon(
            onPressed: _saving ? null : _save,
            icon: _saving
                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                : const Icon(Icons.save_rounded),
            label: const Text('In die Akte speichern'),
          ),
        ),
      ),
    );
  }
}
