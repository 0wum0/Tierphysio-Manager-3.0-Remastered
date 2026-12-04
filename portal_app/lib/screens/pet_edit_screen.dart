
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';

import '../core/theme.dart';
import '../ui/form_kit.dart';
import '../ui/kit.dart';
import '../widgets/auth_image.dart';

/// Ergebnis der Bearbeiten-Seite.
enum PetEditResult { saved, deceased }

/// Tierdaten und Foto ändern; „verstorben“ melden.
class PetEditScreen extends StatefulWidget {
  final Map<String, dynamic> pet;

  /// Für Tests austauschbar (ImagePicker braucht eine Plattform).
  final Future<XFile?> Function(ImageSource source)? pickImage;

  const PetEditScreen({super.key, required this.pet, this.pickImage});

  @override
  State<PetEditScreen> createState() => _PetEditScreenState();
}

const _genders = <(String, String)>[
  ('männlich', 'Männlich'),
  ('weiblich', 'Weiblich'),
  ('kastriert', 'Männlich, kastriert'),
  ('sterilisiert', 'Weiblich, kastriert'),
  ('unbekannt', 'Unbekannt'),
];

class _PetEditScreenState extends State<PetEditScreen> {
  final _form = GlobalKey<FormState>();
  late final int _id = int.tryParse('${widget.pet['id']}') ?? 0;
  late final Map<String, TextEditingController> _c = {
    for (final k in const ['name', 'species', 'breed', 'color', 'chip_number']) k: TextEditingController(text: _s(widget.pet[k])),
    'weight': TextEditingController(text: _weightText(widget.pet['weight'])),
  };
  late DateTime? _birth = DateTime.tryParse(_s(widget.pet['birth_date']));
  late String _gender = _genders.any((g) => g.$1 == _s(widget.pet['gender'])) ? _s(widget.pet['gender']) : 'unbekannt';
  Uint8List? _photo;
  String _photoName = 'foto.jpg';
  bool _saving = false;

  static String _s(dynamic v) {
    final s = '${v ?? ''}'.trim();
    return s == 'null' ? '' : s;
  }

  static String _weightText(dynamic v) {
    final d = double.tryParse(_s(v));
    if (d == null || d <= 0) return '';
    final t = d.toStringAsFixed(2).replaceFirst(RegExp(r'\.?0+$'), '');
    return t.replaceAll('.', ',');
  }

  String get _name => _c['name']!.text.trim().isEmpty ? _s(widget.pet['name']) : _c['name']!.text.trim();

  bool get _dirty =>
      _photo != null ||
      _c.entries.any((e) => e.value.text.trim() != (e.key == 'weight' ? _weightText(widget.pet['weight']) : _s(widget.pet[e.key]))) ||
      isoDate(_birth) != isoDate(DateTime.tryParse(_s(widget.pet['birth_date']))) ||
      _gender != (_genders.any((g) => g.$1 == _s(widget.pet['gender'])) ? _s(widget.pet['gender']) : 'unbekannt');

  @override
  void dispose() {
    for (final c in _c.values) {
      c.dispose();
    }
    super.dispose();
  }

  /* ── Foto ─────────────────────────────────────────────────────── */

  Future<void> _choosePhoto() async {
    final source = await showModalBottomSheet<ImageSource>(
      context: context,
      showDragHandle: true,
      builder: (c) => SafeArea(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          ListTile(
            leading: const Icon(Icons.photo_library_rounded),
            title: const Text('Aus der Galerie wählen'),
            onTap: () => Navigator.pop(c, ImageSource.gallery),
          ),
          ListTile(
            leading: const Icon(Icons.photo_camera_rounded),
            title: const Text('Foto aufnehmen'),
            onTap: () => Navigator.pop(c, ImageSource.camera),
          ),
          const SizedBox(height: 8),
        ]),
      ),
    );
    if (source == null) return;
    try {
      final file = await (widget.pickImage ??
          (s) => ImagePicker().pickImage(source: s, maxWidth: 1800, maxHeight: 1800, imageQuality: 85))(source);
      if (file == null) return;
      final bytes = await file.readAsBytes();
      if (!mounted) return;
      setState(() {
        _photo = bytes;
        _photoName = file.name.isEmpty ? 'foto.jpg' : file.name;
      });
    } catch (e) {
      if (mounted) toast(context, 'Das Foto konnte nicht geladen werden.', error: true);
    }
  }

  /* ── Speichern ────────────────────────────────────────────────── */

  Future<void> _save() async {
    if (_saving || !(_form.currentState?.validate() ?? false)) return;
    FocusScope.of(context).unfocus();
    setState(() => _saving = true);
    final api = apiOf(context);
    try {
      await api.savePet(_id, {
        for (final e in _c.entries) e.key: e.value.text.trim(),
        'birth_date': isoDate(_birth),
        'gender': _gender,
      });
      if (_photo != null) {
        await api.uploadPetPhoto(_id, _photo!, _photoName);
      }
      HapticFeedback.mediumImpact();
      if (!mounted) return;
      toast(context, 'Änderungen gespeichert');
      Navigator.of(context).pop(PetEditResult.saved);
    } catch (e) {
      if (mounted) toast(context, ErrorState.friendly(e), error: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  /* ── Verstorben ───────────────────────────────────────────────── */

  Future<void> _deceased() async {
    final done = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => DeceasedSheet(petId: _id, petName: _name),
    );
    if (done == true && mounted) Navigator.of(context).pop(PetEditResult.deceased);
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final url = widget.pet['photo_url'] as String?;
    final deceased = _s(widget.pet['status']) == 'verstorben' || _s(widget.pet['deceased_date']).isNotEmpty;

    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;
        if (!_dirty || await confirmDiscard(context)) {
          if (context.mounted) Navigator.of(context).pop();
        }
      },
      child: Scaffold(
        appBar: AppBar(title: Text('${_s(widget.pet['name'])} bearbeiten', overflow: TextOverflow.ellipsis)),
        body: Form(
          key: _form,
          child: ListView(padding: const EdgeInsets.only(top: 6, bottom: 40), children: [
            // Foto
            Center(
              child: GestureDetector(
                onTap: _saving ? null : _choosePhoto,
                child: Stack(clipBehavior: Clip.none, children: [
                  Container(
                    width: 148,
                    height: 148,
                    padding: const EdgeInsets.all(4),
                    decoration: const BoxDecoration(shape: BoxShape.circle, gradient: AppTheme.sunset),
                    child: ClipOval(
                      child: ColoredBox(
                        color: cs.surface,
                        child: _photo != null
                            ? Image.memory(_photo!, fit: BoxFit.cover, width: 140, height: 140, errorBuilder: (_, __, ___) => _initial(cs))
                            : (url != null && url.isNotEmpty)
                                ? AuthImage(url: url, errorWidget: _initial(cs))
                                : _initial(cs),
                      ),
                    ),
                  ),
                  Positioned(
                    right: 4,
                    bottom: 4,
                    child: Container(
                      width: 44,
                      height: 44,
                      decoration: BoxDecoration(
                        color: AppTheme.ink,
                        shape: BoxShape.circle,
                        border: Border.all(color: cs.surface, width: 3),
                      ),
                      child: const Icon(Icons.photo_camera_rounded, color: Colors.white, size: 20),
                    ),
                  ),
                ]),
              ),
            ),
            Center(
              child: TextButton(
                onPressed: _saving ? null : _choosePhoto,
                child: Text(_photo != null ? 'Anderes Foto wählen' : 'Foto ändern'),
              ),
            ),
            PCard(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                const FormSection('Steckbrief', icon: Icons.pets_rounded),
                LabeledField(
                  controller: _c['name']!,
                  label: 'Name',
                  capitalization: TextCapitalization.words,
                  maxLength: 100,
                  validator: (s) => (s == null || s.trim().isEmpty) ? 'Bitte einen Namen angeben' : null,
                ),
                LabeledField(controller: _c['species']!, label: 'Tierart', hint: 'z. B. Hund, Katze, Pferd', maxLength: 100),
                LabeledField(controller: _c['breed']!, label: 'Rasse', maxLength: 100),
                DateField(
                  label: 'Geburtsdatum',
                  icon: Icons.cake_rounded,
                  value: _birth,
                  first: DateTime(1970),
                  onChanged: (d) => setState(() => _birth = d),
                ),
                Padding(
                  padding: const EdgeInsets.only(left: 4, bottom: 6),
                  child: Text('Geschlecht', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5, fontWeight: FontWeight.w800)),
                ),
                Padding(
                  padding: const EdgeInsets.only(bottom: 14),
                  child: Wrap(spacing: 8, runSpacing: 8, children: [
                    for (final g in _genders)
                      ChoiceChip(
                        label: Text(g.$2),
                        selected: _gender == g.$1,
                        onSelected: (_) => setState(() => _gender = g.$1),
                      ),
                  ]),
                ),
                LabeledField(
                  controller: _c['weight']!,
                  label: 'Gewicht in kg',
                  icon: Icons.monitor_weight_rounded,
                  hint: 'z. B. 12,5',
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  formatters: [FilteringTextInputFormatter.allow(RegExp(r'[0-9.,]'))],
                  validator: (s) {
                    final t = (s ?? '').trim().replaceAll(',', '.');
                    if (t.isEmpty) return null;
                    final d = double.tryParse(t);
                    return (d == null || d <= 0 || d > 2000) ? 'Bitte eine Zahl in kg angeben' : null;
                  },
                ),
                LabeledField(controller: _c['color']!, label: 'Farbe / Zeichnung', maxLength: 100),
                LabeledField(
                  controller: _c['chip_number']!,
                  label: 'Chipnummer',
                  icon: Icons.qr_code_2_rounded,
                  keyboardType: TextInputType.visiblePassword,
                  capitalization: TextCapitalization.none,
                  maxLength: 50,
                  action: TextInputAction.done,
                ),
              ]),
            ),
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 18, 20, 0),
              child: SunsetButton(label: 'Speichern', icon: Icons.check_rounded, loading: _saving, onPressed: _save),
            ),
            if (!deceased) ...[
              const SizedBox(height: 26),
              PCard(
                color: cs.surfaceContainer,
                shadow: false,
                onTap: _saving ? null : _deceased,
                child: Row(children: [
                  Icon(Icons.local_florist_rounded, color: cs.onSurfaceVariant),
                  const SizedBox(width: 14),
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text('${_s(widget.pet['name'])} ist verstorben',
                          style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                      const SizedBox(height: 2),
                      Text('Ihre Praxis informieren', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13)),
                    ]),
                  ),
                  Icon(Icons.chevron_right_rounded, color: cs.onSurfaceVariant),
                ]),
              ),
            ],
          ]),
        ),
      ),
    );
  }

  Widget _initial(ColorScheme cs) => Container(
        decoration: BoxDecoration(gradient: AppTheme.sunsetSoft(cs.brightness)),
        alignment: Alignment.center,
        child: SunsetMask(child: Icon(Icons.pets_rounded, size: 56, color: cs.onSurface)),
      );
}

/// Einfühlsamer Dialog: Datum + optionale Nachricht, dann Meldung an die Praxis.
class DeceasedSheet extends StatefulWidget {
  final int petId;
  final String petName;
  const DeceasedSheet({super.key, required this.petId, required this.petName});
  @override
  State<DeceasedSheet> createState() => _DeceasedSheetState();
}

class _DeceasedSheetState extends State<DeceasedSheet> {
  DateTime _date = DateUtils.dateOnly(DateTime.now());
  final _note = TextEditingController();
  bool _sending = false;

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    if (_sending) return;
    setState(() => _sending = true);
    try {
      await apiOf(context).markPetDeceased(widget.petId, _date, _note.text.trim());
      HapticFeedback.lightImpact();
      if (mounted) Navigator.of(context).pop(true);
    } catch (e) {
      if (mounted) {
        toast(context, ErrorState.friendly(e), error: true);
        setState(() => _sending = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(24, 0, 24, 20),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
            Center(
              child: Container(
                width: 72,
                height: 72,
                decoration: BoxDecoration(shape: BoxShape.circle, gradient: AppTheme.sunsetSoft(cs.brightness)),
                child: const SunsetMask(child: Icon(Icons.local_florist_rounded, size: 34)),
              ),
            ),
            const SizedBox(height: 16),
            Center(
              child: Text('Es tut uns sehr leid',
                  textAlign: TextAlign.center, style: AppTheme.serif(26, color: cs.onSurface, weight: FontWeight.w700)),
            ),
            const SizedBox(height: 8),
            Text(
              'Wenn Sie hier eintragen, dass ${widget.petName} verstorben ist, wird Ihre Praxis benachrichtigt '
              'und kümmert sich um alles Weitere, zum Beispiel um offene Termine. '
              'Übungs-Erinnerungen werden beendet, die Unterlagen bleiben für Sie erhalten.',
              textAlign: TextAlign.center,
              style: TextStyle(color: cs.onSurfaceVariant, height: 1.45),
            ),
            const SizedBox(height: 20),
            DateField(
              label: 'Verstorben am',
              icon: Icons.event_rounded,
              value: _date,
              clearable: false,
              first: DateTime(1990),
              onChanged: (d) => setState(() => _date = d ?? _date),
            ),
            LabeledField(
              controller: _note,
              label: 'Nachricht an die Praxis (optional)',
              hint: 'Möchten Sie noch etwas sagen?',
              maxLines: 4,
              maxLength: 2000,
            ),
            const SizedBox(height: 6),
            SizedBox(
              width: double.infinity,
              height: 54,
              child: FilledButton(
                style: FilledButton.styleFrom(backgroundColor: AppTheme.ink, foregroundColor: Colors.white),
                onPressed: _sending ? null : _send,
                child: _sending
                    ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.4, color: Colors.white))
                    : const Text('Praxis informieren', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
              ),
            ),
            const SizedBox(height: 6),
            SizedBox(
              width: double.infinity,
              child: TextButton(onPressed: _sending ? null : () => Navigator.of(context).pop(false), child: const Text('Abbrechen')),
            ),
          ]),
        ),
      ),
    );
  }
}
