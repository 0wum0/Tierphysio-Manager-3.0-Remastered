import 'dart:io';

import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';

import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../ui/kit.dart';
import 'support_common.dart';

const _imgExt = {'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif'};
const _docExt = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'zip'];

String _ext(File f) {
  final n = f.path.split('/').last;
  final i = n.lastIndexOf('.');
  return i < 0 ? '' : n.substring(i + 1).toLowerCase();
}

bool supportIsImage(File f) => _imgExt.contains(_ext(f));

/// Dateien auswählen: Kamera, Galerie (mehrere) oder Dokumente.
Future<List<File>> pickSupportFiles(BuildContext context) async {
  final choice = await showTpSheet<String>(
    context,
    scrollable: false,
    builder: (c) => SafeArea(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(8, 4, 8, 12),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          TpRow(icon: Icons.photo_camera_rounded, title: 'Foto aufnehmen', color: AppTheme.primary, onTap: () => Navigator.pop(c, 'cam')),
          TpRow(
              icon: Icons.photo_library_rounded,
              title: 'Bilder aus Galerie',
              subtitle: 'Mehrere möglich',
              color: AppTheme.secondary,
              onTap: () => Navigator.pop(c, 'gal')),
          TpRow(
              icon: Icons.description_rounded,
              title: 'Dokument',
              subtitle: 'PDF, Word, Excel, Text, ZIP',
              color: AppTheme.tertiary,
              onTap: () => Navigator.pop(c, 'doc')),
        ]),
      ),
    ),
  );
  try {
    switch (choice) {
      case 'cam':
        final x = await ImagePicker().pickImage(source: ImageSource.camera, imageQuality: 85, maxWidth: 2400);
        return x == null ? [] : [File(x.path)];
      case 'gal':
        final xs = await ImagePicker().pickMultiImage(imageQuality: 85, maxWidth: 2400);
        return xs.map((x) => File(x.path)).toList();
      case 'doc':
        final r = await FilePicker.platform.pickFiles(
          allowMultiple: true,
          type: FileType.custom,
          allowedExtensions: [..._docExt, ..._imgExt],
        );
        return (r?.files ?? []).where((f) => f.path != null).map((f) => File(f.path!)).toList();
    }
  } catch (_) {
    if (context.mounted) tpToast(context, 'Dateiauswahl nicht möglich.', error: true);
  }
  return [];
}

/// Ausgewählte Datei als Chip (Vorschau + Entfernen).
class SupportFileChip extends StatelessWidget {
  final File file;
  final VoidCallback onRemove;
  const SupportFileChip({super.key, required this.file, required this.onRemove});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final img = supportIsImage(file);
    return Container(
      width: 72,
      height: 72,
      margin: const EdgeInsets.only(right: 8),
      decoration: BoxDecoration(
        color: cs.surfaceContainerHighest,
        borderRadius: BorderRadius.circular(AppTheme.radiusSm),
      ),
      clipBehavior: Clip.antiAlias,
      child: Stack(fit: StackFit.expand, children: [
        if (img)
          Image.file(file, fit: BoxFit.cover, cacheWidth: 200)
        else
          Padding(
            padding: const EdgeInsets.all(6),
            child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
              Icon(Icons.insert_drive_file_rounded, color: cs.primary),
              const SizedBox(height: 2),
              Text(file.path.split('/').last, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 9.5)),
            ]),
          ),
        Positioned(
          top: 2,
          right: 2,
          child: GestureDetector(
            onTap: onRemove,
            child: Container(
              decoration: const BoxDecoration(color: Colors.black54, shape: BoxShape.circle),
              padding: const EdgeInsets.all(3),
              child: const Icon(Icons.close_rounded, color: Colors.white, size: 14),
            ),
          ),
        ),
      ]),
    );
  }
}

/// „Neue Anfrage“ – Kategorie-Kacheln, Dringlichkeit, Betreff, Nachricht, Dateien.
/// Gibt die neue Anfrage-ID zurück.
class SupportComposeSheet extends StatefulWidget {
  const SupportComposeSheet({super.key});

  static Future<int?> open(BuildContext context) => showTpSheet<int>(context, builder: (_) => const SupportComposeSheet());

  @override
  State<SupportComposeSheet> createState() => _SupportComposeSheetState();
}

/// Entwurf bleibt erhalten, wenn das Formular geschlossen wird (wie im Web).
class _Draft {
  static String type = 'support', priority = 'normal', subject = '', message = '';
  static List<File> files = [];
  static void clear() {
    type = 'support';
    priority = 'normal';
    subject = '';
    message = '';
    files = [];
  }
}

class _SupportComposeSheetState extends State<SupportComposeSheet> {
  final _api = ApiService();
  late final _subject = TextEditingController(text: _Draft.subject);
  late final _message = TextEditingController(text: _Draft.message);
  bool _sending = false;
  String? _error;

  static const _cats = [
    ('bug', 'Fehler melden', 'Etwas funktioniert nicht'),
    ('support', 'Hilfe', 'Ich komme nicht weiter'),
    ('question', 'Frage', 'Wie geht …?'),
    ('feature', 'Idee', 'Wunsch oder Verbesserung'),
    ('praise', 'Lob', 'Das gefällt mir'),
    ('other', 'Sonstiges', 'Alles andere'),
  ];
  static const _prios = [
    ('low', 'Niedrig'),
    ('normal', 'Normal'),
    ('high', 'Hoch'),
    ('critical', 'Dringend'),
  ];

  @override
  void initState() {
    super.initState();
    _subject.addListener(() => _Draft.subject = _subject.text);
    _message.addListener(() => _Draft.message = _message.text);
  }

  @override
  void dispose() {
    _subject.dispose();
    _message.dispose();
    super.dispose();
  }

  Future<void> _addFiles() async {
    final f = await pickSupportFiles(context);
    if (f.isEmpty) return;
    setState(() => _Draft.files = [..._Draft.files, ...f].take(10).toList());
  }

  Future<void> _send() async {
    final msg = _message.text.trim();
    if (msg.isEmpty) {
      setState(() => _error = 'Bitte beschreibe kurz dein Anliegen.');
      return;
    }
    setState(() {
      _sending = true;
      _error = null;
    });
    try {
      // Erstes Bild/PDF bis 5 MB wird direkt an die Anfrage gehängt, weitere als Nachrichten (wie im Web).
      final files = List<File>.from(_Draft.files);
      File? first;
      for (final f in files) {
        final e = _ext(f);
        if ((_imgExt.contains(e) || e == 'pdf') && await f.length() <= 5 * 1024 * 1024) {
          first = f;
          break;
        }
      }
      if (first != null) files.remove(first);
      final res = await _api.supportCreate(
        type: _Draft.type,
        priority: _Draft.priority,
        subject: _subject.text.trim(),
        message: msg,
        attachment: first,
      );
      final id = Fmt.int0(res['feedback_id'] ?? res['id']);
      var failed = 0;
      if (id > 0) {
        for (final f in files) {
          try {
            await _api.supportReply(id, '', file: f);
          } catch (_) {
            failed++;
          }
        }
      }
      _Draft.clear();
      if (!mounted) return;
      if (failed > 0) tpToast(context, '$failed Datei(en) konnten nicht gesendet werden.', error: true);
      Navigator.pop(context, id > 0 ? id : null);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (_) {
      setState(() => _error = 'Senden fehlgeschlagen. Bitte prüfe deine Verbindung.');
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    return Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(20, 8, 20, 24),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            const TpIconBadge(Icons.support_agent_rounded, color: AppTheme.primary),
            const SizedBox(width: 12),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text('Neue Anfrage', style: t.titleLarge?.copyWith(fontWeight: FontWeight.w800)),
                Text('Wir antworten in der Regel innerhalb eines Werktags.', style: t.bodySmall?.copyWith(color: cs.onSurfaceVariant)),
              ]),
            ),
          ]),
          const SizedBox(height: 18),
          Text('Worum geht es?', style: t.labelLarge?.copyWith(fontWeight: FontWeight.w700)),
          const SizedBox(height: 8),
          GridView.count(
            crossAxisCount: 3,
            shrinkWrap: true,
            physics: const NeverScrollableScrollPhysics(),
            mainAxisSpacing: 8,
            crossAxisSpacing: 8,
            childAspectRatio: 1.05,
            children: [
              for (final c in _cats)
                _CatTile(
                  type: c.$1,
                  label: c.$2,
                  hint: c.$3,
                  selected: _Draft.type == c.$1,
                  onTap: () => setState(() => _Draft.type = c.$1),
                ),
            ],
          ),
          const SizedBox(height: 16),
          Text('Dringlichkeit', style: t.labelLarge?.copyWith(fontWeight: FontWeight.w700)),
          const SizedBox(height: 8),
          SizedBox(
            width: double.infinity,
            child: SegmentedButton<String>(
              showSelectedIcon: false,
              segments: [for (final p in _prios) ButtonSegment(value: p.$1, label: Text(p.$2, style: const TextStyle(fontSize: 12.5)))],
              selected: {_Draft.priority},
              onSelectionChanged: (s) => setState(() => _Draft.priority = s.first),
            ),
          ),
          const SizedBox(height: 16),
          TextField(
            controller: _subject,
            textCapitalization: TextCapitalization.sentences,
            maxLength: 255,
            decoration: const InputDecoration(labelText: 'Betreff (optional)', counterText: ''),
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _message,
            minLines: 4,
            maxLines: 10,
            textCapitalization: TextCapitalization.sentences,
            decoration: const InputDecoration(
              labelText: 'Deine Nachricht',
              hintText: 'Was ist passiert? Was hast du erwartet?',
              alignLabelWithHint: true,
            ),
          ),
          const SizedBox(height: 12),
          Row(children: [
            Expanded(
              child: SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                child: Row(children: [
                  for (final f in _Draft.files)
                    SupportFileChip(file: f, onRemove: () => setState(() => _Draft.files = [..._Draft.files]..remove(f))),
                  InkWell(
                    borderRadius: BorderRadius.circular(AppTheme.radiusSm),
                    onTap: _sending ? null : _addFiles,
                    child: Container(
                      width: 72,
                      height: 72,
                      decoration: BoxDecoration(
                        borderRadius: BorderRadius.circular(AppTheme.radiusSm),
                        border: Border.all(color: cs.outlineVariant),
                      ),
                      child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
                        Icon(Icons.attach_file_rounded, color: cs.primary),
                        const Text('Anhang', style: TextStyle(fontSize: 11)),
                      ]),
                    ),
                  ),
                ]),
              ),
            ),
          ]),
          if (_error != null) ...[
            const SizedBox(height: 10),
            Text(_error!, style: TextStyle(color: cs.error, fontWeight: FontWeight.w600)),
          ],
          const SizedBox(height: 18),
          SizedBox(
            width: double.infinity,
            height: 52,
            child: FilledButton.icon(
              onPressed: _sending ? null : _send,
              icon: _sending
                  ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2.2, color: Colors.white))
                  : const Icon(Icons.send_rounded),
              label: Text(_sending ? 'Wird gesendet …' : 'Anfrage senden'),
            ),
          ),
        ]),
      ),
    );
  }
}

class _CatTile extends StatelessWidget {
  final String type, label, hint;
  final bool selected;
  final VoidCallback onTap;
  const _CatTile({required this.type, required this.label, required this.hint, required this.selected, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final c = SupportLabels.typeColor(type);
    return AnimatedContainer(
      duration: const Duration(milliseconds: 180),
      decoration: BoxDecoration(
        color: selected ? c.withValues(alpha: 0.12) : cs.surfaceContainerLow,
        borderRadius: BorderRadius.circular(AppTheme.radiusSm),
        border: Border.all(color: selected ? c : cs.outlineVariant.withValues(alpha: 0.6), width: selected ? 1.6 : 1),
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(AppTheme.radiusSm),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(6),
          child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
            Text(SupportLabels.emoji[type] ?? '💬', style: const TextStyle(fontSize: 22)),
            const SizedBox(height: 4),
            Text(label, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 12.5)),
            Text(hint,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                textAlign: TextAlign.center,
                style: TextStyle(fontSize: 10, color: cs.onSurfaceVariant)),
          ]),
        ),
      ),
    );
  }
}
