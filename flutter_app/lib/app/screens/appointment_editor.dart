import 'dart:async';

import 'package:flutter/material.dart';
import 'package:intl/intl.dart';
import 'package:provider/provider.dart';

import '../../core/terminology.dart';
import '../../services/api_service.dart';
import '../../services/auth_service.dart';
import '../../ui/dictation.dart';
import '../../ui/kit.dart';

/// Termin anlegen oder bearbeiten – als Bottom-Sheet.
/// Gibt `true` zurück, wenn gespeichert wurde.
class AppointmentEditor extends StatefulWidget {
  final Map<String, dynamic>? existing;
  final DateTime? initialStart;
  final Map<String, dynamic>? patient; // vorbelegter Patient (id, name, owner_id)

  const AppointmentEditor({super.key, this.existing, this.initialStart, this.patient});

  static Future<bool> show(BuildContext context, {Map<String, dynamic>? existing, DateTime? start, Map<String, dynamic>? patient}) async {
    final r = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => AppointmentEditor(existing: existing, initialStart: start, patient: patient),
    );
    return r == true;
  }

  @override
  State<AppointmentEditor> createState() => _AppointmentEditorState();
}

class _AppointmentEditorState extends State<AppointmentEditor> {
  final _api = ApiService();
  final _title = TextEditingController();
  final _notes = TextEditingController();
  bool _titleTouched = false;

  late DateTime _start;
  int _minutes = 60;
  String _status = 'scheduled';

  Map<String, dynamic>? _patient;
  int? _ownerId;
  List<dynamic> _types = [];
  int? _typeId;
  bool _saving = false;

  @override
  void initState() {
    super.initState();
    final e = widget.existing;
    if (e != null) {
      _start = Fmt.parse(e['start_at']) ?? DateTime.now();
      final end = Fmt.parse(e['end_at']);
      if (end != null) _minutes = end.difference(_start).inMinutes.clamp(5, 600);
      _title.text = (e['title'] ?? '').toString();
      _titleTouched = _title.text.isNotEmpty;
      _notes.text = (e['notes'] ?? '').toString();
      _status = (e['status'] ?? 'scheduled').toString();
      _typeId = int.tryParse('${e['treatment_type_id'] ?? ''}');
      _ownerId = int.tryParse('${e['owner_id'] ?? ''}');
      final pid = int.tryParse('${e['patient_id'] ?? ''}');
      if (pid != null) _patient = {'id': pid, 'name': e['patient_name'] ?? 'Patient', 'owner_id': _ownerId};
    } else {
      final now = DateTime.now();
      final base = widget.initialStart ??
          DateTime(now.year, now.month, now.day, now.hour + 1); // nächste volle Stunde
      _start = base;
      if (widget.patient != null) {
        _patient = widget.patient;
        _ownerId = int.tryParse('${widget.patient!['owner_id'] ?? ''}');
      }
    }
    _loadTypes();
  }

  @override
  void dispose() {
    _title.dispose();
    _notes.dispose();
    super.dispose();
  }

  Future<void> _loadTypes() async {
    try {
      final t = await _api.treatmentTypes();
      if (mounted) setState(() => _types = t.where((x) => (x as Map)['active'] == null || '${x['active']}' != '0').toList());
    } catch (_) {}
  }

  void _autoTitle() {
    if (_titleTouched) return;
    final type = _types.cast<Map?>().firstWhere((t) => int.tryParse('${t?['id']}') == _typeId, orElse: () => null);
    final parts = [if (type != null) type['name'], if (_patient != null) _patient!['name']].whereType<Object>().map((e) => '$e');
    _title.text = parts.join(' · ');
  }

  Future<void> _pickPatient() async {
    final p = await showModalBottomSheet<Map<String, dynamic>>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => const PatientPicker(),
    );
    if (p == null) return;
    setState(() {
      _patient = p;
      _ownerId = int.tryParse('${p['owner_id'] ?? ''}');
      _autoTitle();
    });
  }

  Future<void> _pickDate() async {
    final d = await showDatePicker(
      context: context,
      initialDate: _start,
      firstDate: DateTime.now().subtract(const Duration(days: 365)),
      lastDate: DateTime.now().add(const Duration(days: 730)),
      locale: const Locale('de', 'DE'),
    );
    if (d != null) setState(() => _start = DateTime(d.year, d.month, d.day, _start.hour, _start.minute));
  }

  Future<void> _pickTime() async {
    final t = await showTimePicker(
      context: context,
      initialTime: TimeOfDay.fromDateTime(_start),
      builder: (c, child) => MediaQuery(data: MediaQuery.of(c).copyWith(alwaysUse24HourFormat: true), child: child!),
    );
    if (t != null) setState(() => _start = DateTime(_start.year, _start.month, _start.day, t.hour, t.minute));
  }

  String _api0(DateTime d) => DateFormat('yyyy-MM-dd HH:mm:ss').format(d);

  Future<void> _save() async {
    if (_title.text.trim().isEmpty) _autoTitle();
    if (_title.text.trim().isEmpty) {
      tpToast(context, 'Bitte einen Titel oder Patienten wählen.', error: true);
      return;
    }
    setState(() => _saving = true);
    final end = _start.add(Duration(minutes: _minutes));
    final payload = <String, dynamic>{
      'title': _title.text.trim(),
      'start_at': _api0(_start),
      'end_at': _api0(end),
      'status': _status,
      'notes': _notes.text.trim(),
    };
    final pid = int.tryParse('${_patient?['id'] ?? ''}');
    try {
      if (widget.existing == null) {
        if (pid != null) payload['patient_id'] = pid;
        if (_ownerId != null) payload['owner_id'] = _ownerId;
        if (_typeId != null) payload['treatment_type_id'] = _typeId;
        await _api.appointmentCreate(payload);
      } else {
        // Beim Bearbeiten alle Verknüpfungen mitsenden (null = entfernen)
        payload['patient_id'] = pid;
        payload['owner_id'] = _ownerId;
        payload['treatment_type_id'] = _typeId;
        await _api.appointmentUpdate(int.parse('${widget.existing!['id']}'), payload);
      }
      if (!mounted) return;
      tpToast(context, widget.existing == null ? 'Termin angelegt' : 'Termin gespeichert');
      Navigator.pop(context, true);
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
    final end = _start.add(Duration(minutes: _minutes));
    final today = DateTime.now();

    return Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: DraggableScrollableSheet(
        expand: false,
        initialChildSize: 0.92,
        maxChildSize: 0.96,
        minChildSize: 0.5,
        builder: (_, scroll) => ListView(
          controller: scroll,
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 24),
          children: [
            Text(widget.existing == null ? 'Neuer Termin' : 'Termin bearbeiten', style: Theme.of(context).textTheme.headlineSmall),
            const SizedBox(height: 18),

            // Patient
            TpCard(
              margin: EdgeInsets.zero,
              onTap: _pickPatient,
              child: Row(children: [
                _patient == null
                    ? TpIconBadge(Icons.pets_rounded, color: cs.primary)
                    : TpAvatar('${_patient!['name']}', size: 42),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(_patient == null ? '${term.patientSingular} wählen' : '${_patient!['name']}',
                        style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16)),
                    Text(
                      _patient == null ? 'optional – z. B. für Besprechungen weglassen' : (_patient!['owner_name'] ?? 'Antippen zum Ändern').toString(),
                      style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13),
                    ),
                  ]),
                ),
                if (_patient != null)
                  IconButton(onPressed: () => setState(() {
                        _patient = null;
                        _ownerId = null;
                        _autoTitle();
                      }), icon: const Icon(Icons.close_rounded))
                else
                  Icon(Icons.chevron_right_rounded, color: cs.onSurfaceVariant),
              ]),
            ),

            // Behandlungsart
            if (_types.isNotEmpty) ...[
              const TpSection('Behandlung', padding: EdgeInsets.fromLTRB(4, 18, 0, 8)),
              Wrap(spacing: 8, runSpacing: 8, children: [
                for (final t in _types)
                  ChoiceChip(
                    selected: int.tryParse('${t['id']}') == _typeId,
                    avatar: CircleAvatar(radius: 5, backgroundColor: TpStatus.hexColor(t['color'])),
                    label: Text('${t['name']}'),
                    onSelected: (v) => setState(() {
                      _typeId = v ? int.tryParse('${t['id']}') : null;
                      _autoTitle();
                    }),
                  ),
              ]),
            ],

            // Zeit
            const TpSection('Wann', padding: EdgeInsets.fromLTRB(4, 18, 0, 8)),
            Wrap(spacing: 8, runSpacing: 8, children: [
              for (final o in [0, 1, 2, 7])
                ChoiceChip(
                  selected: DateUtils.isSameDay(_start, today.add(Duration(days: o))),
                  label: Text(switch (o) { 0 => 'Heute', 1 => 'Morgen', 2 => 'Übermorgen', _ => 'In 1 Woche' }),
                  onSelected: (_) => setState(() {
                    final d = today.add(Duration(days: o));
                    _start = DateTime(d.year, d.month, d.day, _start.hour, _start.minute);
                  }),
                ),
            ]),
            const SizedBox(height: 10),
            Row(children: [
              Expanded(
                child: _PickerBox(icon: Icons.calendar_month_rounded, label: 'Datum', value: Fmt.day(_start), onTap: _pickDate),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: _PickerBox(icon: Icons.schedule_rounded, label: 'Beginn', value: '${Fmt.time(_start)} Uhr', onTap: _pickTime),
              ),
            ]),
            const SizedBox(height: 10),
            Wrap(spacing: 8, runSpacing: 8, crossAxisAlignment: WrapCrossAlignment.center, children: [
              for (final m in [30, 45, 60, 90, 120])
                ChoiceChip(selected: _minutes == m, label: Text(Fmt.duration(m)), onSelected: (_) => setState(() => _minutes = m)),
              Padding(
                padding: const EdgeInsets.only(left: 4),
                child: Text('bis ${Fmt.time(end)} Uhr', style: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w600)),
              ),
            ]),

            // Titel & Notiz
            const TpSection('Details', padding: EdgeInsets.fromLTRB(4, 18, 0, 8)),
            TextField(
              controller: _title,
              onChanged: (_) => _titleTouched = true,
              textCapitalization: TextCapitalization.sentences,
              decoration: const InputDecoration(labelText: 'Titel'),
            ),
            const SizedBox(height: 10),
            TextField(
              controller: _notes,
              minLines: 2,
              maxLines: 5,
              textCapitalization: TextCapitalization.sentences,
              decoration: InputDecoration(
                labelText: 'Notiz (optional)',
                suffixIcon: DictationButton(controller: _notes, patientId: int.tryParse('${_patient?['id'] ?? ''}')),
              ),
            ),
            if (widget.existing != null) ...[
              const TpSection('Status', padding: EdgeInsets.fromLTRB(4, 18, 0, 8)),
              Wrap(spacing: 8, runSpacing: 8, children: [
                for (final s in ['scheduled', 'confirmed', 'completed', 'noshow', 'cancelled'])
                  ChoiceChip(
                    selected: _status == s,
                    label: Text(TpStatus.appointmentLabel(s)),
                    onSelected: (_) => setState(() => _status = s),
                  ),
              ]),
            ],
            const SizedBox(height: 24),
            FilledButton.icon(
              onPressed: _saving ? null : _save,
              icon: _saving
                  ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                  : const Icon(Icons.check_rounded),
              label: Text(widget.existing == null ? 'Termin anlegen' : 'Speichern'),
            ),
          ],
        ),
      ),
    );
  }
}

class _PickerBox extends StatelessWidget {
  final IconData icon;
  final String label, value;
  final VoidCallback onTap;
  const _PickerBox({required this.icon, required this.label, required this.value, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return TpCard(
      margin: EdgeInsets.zero,
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      onTap: onTap,
      child: Row(children: [
        Icon(icon, color: cs.primary, size: 20),
        const SizedBox(width: 10),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(label, style: TextStyle(fontSize: 11.5, color: cs.onSurfaceVariant)),
            Text(value, style: const TextStyle(fontWeight: FontWeight.w700)),
          ]),
        ),
      ]),
    );
  }
}

/// Patientensuche als Sheet – liefert {id, name, owner_id, owner_name, species}.
class PatientPicker extends StatefulWidget {
  const PatientPicker({super.key});
  @override
  State<PatientPicker> createState() => _PatientPickerState();
}

class _PatientPickerState extends State<PatientPicker> {
  final _api = ApiService();
  final _q = TextEditingController();
  Timer? _debounce;
  List<dynamic> _items = [];
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _q.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _loading = true);
    try {
      final r = await _api.patients(perPage: 40, search: _q.text.trim());
      if (mounted) setState(() => _items = (r['items'] as List?) ?? []);
    } catch (_) {}
    if (mounted) setState(() => _loading = false);
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final term = Terminology(isTrainer: context.read<AuthService>().isTrainer);
    return Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SizedBox(
        height: MediaQuery.sizeOf(context).height * 0.8,
        child: Column(children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
            child: TpSearchField(
              controller: _q,
              autofocus: true,
              hint: '${term.patientSingular} oder ${term.ownerSingular} suchen …',
              onChanged: (_) {
                _debounce?.cancel();
                _debounce = Timer(const Duration(milliseconds: 300), _load);
              },
            ),
          ),
          Expanded(
            child: _loading && _items.isEmpty
                ? const TpSkeleton(rows: 6, height: 60)
                : _items.isEmpty
                    ? TpEmpty(icon: Icons.search_off_rounded, title: term.patientsFoundEmpty())
                    : ListView.builder(
                        itemCount: _items.length,
                        itemBuilder: (_, i) {
                          final p = Map<String, dynamic>.from(_items[i] as Map);
                          final name = '${p['name'] ?? ''}';
                          return ListTile(
                            leading: TpAvatar(name, size: 40),
                            title: Text(name),
                            subtitle: Text([p['species'], p['owner_name']].where((e) => e != null && '$e'.isNotEmpty).join(' · '),
                                style: TextStyle(color: cs.onSurfaceVariant)),
                            onTap: () => Navigator.pop(context, {
                              'id': p['id'],
                              'name': name,
                              'owner_id': p['owner_id'],
                              'owner_name': p['owner_name'],
                              'species': p['species'],
                            }),
                          );
                        },
                      ),
          ),
        ]),
      ),
    );
  }
}
