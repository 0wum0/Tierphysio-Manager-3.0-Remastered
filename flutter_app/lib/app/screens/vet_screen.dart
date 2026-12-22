import 'dart:async';

import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../ui/kit.dart';

/// 2.00 → „2“, 2.30 → „2,3“ (deutsche Schreibweise).
String _fac(dynamic v) {
  final d = double.tryParse('$v') ?? 0;
  var t = d.toStringAsFixed(2).replaceAll(RegExp(r'0+$'), '').replaceAll(RegExp(r'\.$'), '');
  return t.replaceAll('.', ',');
}

/// Tierart oder Hinweis (ohne Tierart ist keine GOT-Rechnung möglich, § 7 Abs. 4 GOT).
String _species(Map p) => '${p['species'] ?? ''}'.trim().isEmpty ? 'Tierart fehlt' : '${p['species']}';

String _ownerName(Map p) => '${p['owner_first'] ?? ''} ${p['owner_last'] ?? ''}'.trim();

/// Tierarzt – Übersicht: Suche, fällige Impfungen, letzte Konsultationen.
class VetScreen extends StatefulWidget {
  const VetScreen({super.key});
  @override
  State<VetScreen> createState() => _VetScreenState();
}

class _VetScreenState extends State<VetScreen> {
  final _api = ApiService();
  String _q = '';
  Timer? _deb;
  late Future<Map<String, dynamic>> _f = _api.vetIndex();

  Future<void> _reload() async {
    setState(() { _f = _api.vetIndex(q: _q); });
    await _f.catchError((_) => <String, dynamic>{});
  }

  @override
  void dispose() {
    _deb?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      body: RefreshIndicator(
        onRefresh: _reload,
        child: FutureBuilder<Map<String, dynamic>>(
          future: _f,
          builder: (context, s) {
            final patients = (s.data?['patients'] as List?) ?? const [];
            final due = (s.data?['due'] as List?) ?? const [];
            return CustomScrollView(slivers: [
              const TpSliverHeader(title: 'Tierärztliche Akte', subtitle: 'Konsultationen, Impfungen, Befunde'),
              SliverToBoxAdapter(
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(16, 4, 16, 4),
                  child: TpSearchField(
                    hint: 'Tier oder Halter suchen …',
                    onChanged: (v) {
                      _deb?.cancel();
                      _deb = Timer(const Duration(milliseconds: 350), () {
                        _q = v.trim();
                        _reload();
                      });
                    },
                  ),
                ),
              ),
              if (s.connectionState != ConnectionState.done)
                const SliverToBoxAdapter(child: TpSkeleton(rows: 5))
              else if (s.hasError)
                SliverFillRemaining(hasScrollBody: false, child: TpError(message: s.error.toString(), onRetry: _reload))
              else ...[
                if (_q.isEmpty && due.isNotEmpty) ...[
                  const SliverToBoxAdapter(child: TpSection('Impfungen fällig (30 Tage)')),
                  SliverList.builder(
                    itemCount: due.length,
                    itemBuilder: (_, i) {
                      final v = Map<String, dynamic>.from(due[i] as Map);
                      final overdue = DateTime.tryParse('${v['next_due']}')?.isBefore(DateTime.now()) ?? false;
                      return TpRow(
                        icon: Icons.vaccines_rounded,
                        color: overdue ? AppTheme.danger : AppTheme.warning,
                        title: '${v['patient_name']} · ${v['vaccine']}',
                        subtitle: '${overdue ? 'Überfällig seit' : 'Fällig am'} ${Fmt.date(v['next_due'])} · ${_ownerName(v)}',
                        onTap: () => context.push('/tierarzt/${v['patient_id']}'),
                      );
                    },
                  ),
                ],
                SliverToBoxAdapter(child: TpSection(_q.isEmpty ? 'Tiere' : 'Treffer (${patients.length})')),
                if (patients.isEmpty)
                  SliverToBoxAdapter(
                    child: Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 8),
                      child: Text('Keine Tiere gefunden.', style: TextStyle(color: cs.onSurfaceVariant)),
                    ),
                  )
                else
                  SliverList.builder(
                    itemCount: patients.length,
                    itemBuilder: (_, i) {
                      final p = Map<String, dynamic>.from(patients[i] as Map);
                      return TpRow(
                        icon: Icons.pets_rounded,
                        title: '${p['name']}',
                        subtitle: [_species(p), _ownerName(p)].where((x) => '$x'.isNotEmpty).join(' · '),
                        onTap: () => context.push('/tierarzt/${p['id']}'),
                      );
                    },
                  ),
              ],
              const SliverToBoxAdapter(child: SizedBox(height: 120)),
            ]);
          },
        ),
      ),
    );
  }
}

/// Akte eines Tiers. Einträge werden nie überschrieben – Korrekturen als Berichtigung.
class VetPatientScreen extends StatefulWidget {
  final int id;
  const VetPatientScreen({super.key, required this.id});
  @override
  State<VetPatientScreen> createState() => _VetPatientScreenState();
}

class _VetPatientScreenState extends State<VetPatientScreen> {
  final _api = ApiService();
  late Future<Map<String, dynamic>> _f = _api.vetPatient(widget.id);

  Future<void> _reload() async {
    setState(() { _f = _api.vetPatient(widget.id); });
    await _f.catchError((_) => <String, dynamic>{});
  }

  Future<void> _newRecord({Map? corrects}) async {
    final ok = await showTpSheet<bool>(context, builder: (_) => _RecordForm(patientId: widget.id, corrects: corrects));
    if (ok == true) _reload();
  }

  Future<void> _newVaccination() async {
    final ok = await showTpSheet<bool>(context, builder: (_) => _VaccinationForm(patientId: widget.id));
    if (ok == true) _reload();
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<Map<String, dynamic>>(
      future: _f,
      builder: (context, s) {
        if (s.connectionState != ConnectionState.done) {
          return const Scaffold(body: SafeArea(child: TpSkeleton(rows: 6)));
        }
        if (s.hasError) {
          return Scaffold(appBar: AppBar(), body: TpError(message: s.error.toString(), onRetry: _reload));
        }
        final d = s.data!;
        final p = Map<String, dynamic>.from(d['patient'] as Map);
        final m = Map<String, dynamic>.from((d['modules'] as Map?) ?? const {});
        final tabs = <(String, Widget)>[
          ('Akte', _RecordList(records: (d['records'] as List?) ?? const [], onCorrect: (r) => _newRecord(corrects: r), showGot: m['got_billing'] == true)),
          if (m['vaccinations'] == true) ('Impfungen', _SimpleList(items: (d['vaccinations'] as List?) ?? const [], kind: 'vacc')),
          if (m['surgery'] == true) ('OP & Narkose', _SimpleList(items: (d['surgeries'] as List?) ?? const [], kind: 'op')),
          if (m['lab'] == true) ('Labor', _SimpleList(items: (d['labs'] as List?) ?? const [], kind: 'lab')),
        ];
        return DefaultTabController(
          length: tabs.length,
          child: Builder(builder: (context) {
            return Scaffold(
              appBar: AppBar(
                title: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text('${p['name']}'),
                  Text([_species(p), p['breed'], _ownerName(p)].where((x) => x != null && '$x'.isNotEmpty).join(' · '),
                      style: const TextStyle(fontSize: 12.5, fontWeight: FontWeight.w400)),
                ]),
                bottom: TabBar(isScrollable: true, tabs: [for (final t in tabs) Tab(text: t.$1)]),
              ),
              floatingActionButton: _Fab(
                onRecord: () => _newRecord(),
                onVaccination: m['vaccinations'] == true ? _newVaccination : null,
              ),
              body: RefreshIndicator(
                onRefresh: _reload,
                child: TabBarView(children: [for (final t in tabs) t.$2]),
              ),
            );
          }),
        );
      },
    );
  }
}

class _Fab extends StatelessWidget {
  final VoidCallback onRecord;
  final VoidCallback? onVaccination;
  const _Fab({required this.onRecord, this.onVaccination});

  @override
  Widget build(BuildContext context) {
    final tc = DefaultTabController.of(context);
    return AnimatedBuilder(
      animation: tc,
      builder: (_, __) {
        final vacc = onVaccination != null && tc.index == 1;
        return FloatingActionButton.extended(
          onPressed: vacc ? onVaccination : onRecord,
          icon: Icon(vacc ? Icons.vaccines_rounded : Icons.add_rounded),
          label: Text(vacc ? 'Impfung' : 'Konsultation'),
        );
      },
    );
  }
}

class _RecordList extends StatelessWidget {
  final List records;
  final void Function(Map) onCorrect;
  final bool showGot;
  const _RecordList({required this.records, required this.onCorrect, required this.showGot});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    if (records.isEmpty) {
      return ListView(children: const [
        SizedBox(height: 60),
        TpEmpty(icon: Icons.medical_services_outlined, title: 'Noch keine Konsultation', text: 'Lege die erste Konsultation über den Knopf unten an.'),
      ]);
    }
    Widget field(String label, dynamic v) => (v == null || '$v'.trim().isEmpty)
        ? const SizedBox.shrink()
        : Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(label, style: TextStyle(fontSize: 12, color: cs.onSurfaceVariant)),
              Text('$v'),
            ]),
          );
    return ListView.builder(
      padding: const EdgeInsets.only(bottom: 120, top: 6),
      itemCount: records.length,
      itemBuilder: (_, i) {
        final r = Map<String, dynamic>.from(records[i] as Map);
        final got = (r['got'] as List?) ?? const [];
        final sum = got.fold<double>(0, (a, x) => a + (double.tryParse('${(x as Map)['amount']}') ?? 0));
        return TpCard(
          margin: const EdgeInsets.fromLTRB(16, 6, 16, 6),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(
                child: Text('${Fmt.date(r['visit_at'])} · ${r['reason'] ?? ''}'.trim(),
                    style: const TextStyle(fontWeight: FontWeight.w700)),
              ),
              if ('${r['emergency']}' == '1') const TpPill('Notdienst', color: AppTheme.danger),
            ]),
            if (r['corrects_id'] != null)
              Padding(
                padding: const EdgeInsets.only(top: 4),
                child: TpPill('Berichtigung zu #${r['corrects_id']}', color: AppTheme.warning, icon: Icons.edit_note_rounded),
              ),
            field('Anamnese', r['anamnesis']),
            field('Befund', r['findings']),
            field('Diagnose', r['diagnosis']),
            field('Therapie', r['therapy']),
            field('Notizen', r['notes']),
            if (showGot && got.isNotEmpty) ...[
              const Divider(height: 22),
              for (final g in got)
                Padding(
                  padding: const EdgeInsets.only(bottom: 4),
                  child: Row(children: [
                    SizedBox(width: 44, child: Text('${(g as Map)['got_number']}', style: const TextStyle(fontWeight: FontWeight.w600))),
                    Expanded(child: Text('${g['description']} (${_fac(g['factor'])}-fach)', maxLines: 2, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 13))),
                    Text(Fmt.euro(g['amount'])),
                  ]),
                ),
              Align(alignment: Alignment.centerRight, child: Text('GOT netto ${Fmt.euro(sum)}', style: const TextStyle(fontWeight: FontWeight.w700))),
            ],
            const SizedBox(height: 6),
            Row(children: [
              Expanded(
                child: Text('#${r['id']}${r['user_name'] != null ? ' · ${r['user_name']}' : ''}',
                    maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 12, color: cs.onSurfaceVariant)),
              ),
              TextButton.icon(onPressed: () => onCorrect(r), icon: const Icon(Icons.edit_note_rounded, size: 18), label: const Text('Berichtigen')),
            ]),
          ]),
        );
      },
    );
  }
}

class _SimpleList extends StatelessWidget {
  final List items;
  final String kind;
  const _SimpleList({required this.items, required this.kind});

  @override
  Widget build(BuildContext context) {
    if (items.isEmpty) {
      return ListView(children: const [SizedBox(height: 60), TpEmpty(icon: Icons.inbox_outlined, title: 'Noch keine Einträge')]);
    }
    return ListView.builder(
      padding: const EdgeInsets.only(bottom: 120, top: 6),
      itemCount: items.length,
      itemBuilder: (_, i) {
        final x = Map<String, dynamic>.from(items[i] as Map);
        final (icon, color, title, sub) = switch (kind) {
          'vacc' => (
              Icons.vaccines_rounded,
              AppTheme.success,
              '${x['vaccine']}',
              '${Fmt.date(x['vaccinated_on'])}${(x['batch_no'] ?? '') != '' ? ' · Charge ${x['batch_no']}' : ''}'
                  '${x['next_due'] != null ? ' · nächste ${Fmt.date(x['next_due'])}' : ''}'
            ),
          'op' => (
              Icons.monitor_heart_rounded,
              AppTheme.danger,
              '${x['procedure_name']}',
              '${Fmt.date(x['surgery_on'])}${x['asa_class'] != null ? ' · ASA ${x['asa_class']}' : ''}'
                  '${(x['complications'] ?? '') != '' ? ' · Komplikationen: ${x['complications']}' : ''}'
            ),
          _ => (
              Icons.science_rounded,
              AppTheme.tertiary,
              '${x['title'] ?? x['kind']}',
              '${Fmt.date(x['result_on'])} · ${[
                for (final v in ((x['values'] as List?) ?? const [])) '${(v as Map)['name']} ${v['value']} ${v['unit'] ?? ''}'.trim()
              ].join(', ')}'
            ),
        };
        return TpRow(icon: icon, color: color, title: title, subtitle: sub);
      },
    );
  }
}

class _RecordForm extends StatefulWidget {
  final int patientId;
  final Map? corrects;
  const _RecordForm({required this.patientId, this.corrects});
  @override
  State<_RecordForm> createState() => _RecordFormState();
}

class _RecordFormState extends State<_RecordForm> {
  late final Map<String, TextEditingController> _c = {
    for (final k in ['reason', 'anamnesis', 'findings', 'diagnosis', 'therapy', 'notes'])
      k: TextEditingController(text: widget.corrects == null ? '' : '${widget.corrects![k] ?? ''}'),
  };
  late bool _emergency = widget.corrects != null && '${widget.corrects!['emergency']}' == '1';
  bool _busy = false;

  Future<void> _save() async {
    setState(() => _busy = true);
    try {
      await ApiService().vetAddRecord(widget.patientId, {
        for (final e in _c.entries) e.key: e.value.text.trim(),
        'emergency': _emergency ? '1' : '0',
        if (widget.corrects != null) 'corrects_id': widget.corrects!['id'],
      });
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) tpToast(context, '$e', error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    const labels = {'reason': 'Grund der Konsultation', 'anamnesis': 'Anamnese', 'findings': 'Befund', 'diagnosis': 'Diagnose', 'therapy': 'Therapie', 'notes': 'Notizen'};
    return Padding(
      padding: EdgeInsets.fromLTRB(20, 16, 20, MediaQuery.viewInsetsOf(context).bottom + 20),
      child: SingleChildScrollView(
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text(widget.corrects == null ? 'Neue Konsultation' : 'Berichtigung zu #${widget.corrects!['id']}',
              style: Theme.of(context).textTheme.titleLarge),
          if (widget.corrects != null)
            const Padding(
              padding: EdgeInsets.only(top: 6),
              child: Text('Der ursprüngliche Eintrag bleibt unverändert erhalten.', style: TextStyle(fontSize: 13)),
            ),
          for (final e in labels.entries)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: TextField(
                controller: _c[e.key],
                minLines: e.key == 'reason' ? 1 : 2,
                maxLines: e.key == 'reason' ? 1 : 5,
                decoration: InputDecoration(labelText: e.value),
              ),
            ),
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            value: _emergency,
            onChanged: (v) => setState(() => _emergency = v),
            title: const Text('Notdienst'),
          ),
          FilledButton(onPressed: _busy ? null : _save, child: Text(_busy ? 'Speichern …' : 'Speichern')),
        ]),
      ),
    );
  }
}

class _VaccinationForm extends StatefulWidget {
  final int patientId;
  const _VaccinationForm({required this.patientId});
  @override
  State<_VaccinationForm> createState() => _VaccinationFormState();
}

class _VaccinationFormState extends State<_VaccinationForm> {
  final _vaccine = TextEditingController();
  final _batch = TextEditingController();
  final _diseases = TextEditingController();
  DateTime _on = DateTime.now();
  DateTime? _next;
  bool _busy = false;

  Future<void> _pick(bool next) async {
    final d = await showDatePicker(
      context: context,
      initialDate: next ? (_next ?? DateTime.now().add(const Duration(days: 365))) : _on,
      firstDate: DateTime(2000),
      lastDate: DateTime(2100),
    );
    if (d != null) setState(() => next ? _next = d : _on = d);
  }

  Future<void> _save() async {
    setState(() => _busy = true);
    try {
      await ApiService().vetAddVaccination(widget.patientId, {
        'vaccine': _vaccine.text.trim(),
        'batch_no': _batch.text.trim(),
        'diseases': _diseases.text.trim(),
        'vaccinated_on': Fmt.ymd(_on),
        if (_next != null) 'next_due': Fmt.ymd(_next!),
      });
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) tpToast(context, '$e', error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: EdgeInsets.fromLTRB(20, 16, 20, MediaQuery.viewInsetsOf(context).bottom + 20),
      child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('Impfung eintragen', style: Theme.of(context).textTheme.titleLarge),
        const SizedBox(height: 12),
        TextField(controller: _vaccine, decoration: const InputDecoration(labelText: 'Impfstoff *')),
        const SizedBox(height: 12),
        TextField(controller: _batch, decoration: const InputDecoration(labelText: 'Charge')),
        const SizedBox(height: 12),
        TextField(controller: _diseases, decoration: const InputDecoration(labelText: 'Gegen (z. B. Tollwut)')),
        const SizedBox(height: 8),
        ListTile(contentPadding: EdgeInsets.zero, title: const Text('Impfdatum'), trailing: Text(Fmt.date(Fmt.ymd(_on))), onTap: () => _pick(false)),
        ListTile(
          contentPadding: EdgeInsets.zero,
          title: const Text('Nächste Fälligkeit'),
          trailing: Text(_next == null ? 'keine' : Fmt.date(Fmt.ymd(_next!))),
          onTap: () => _pick(true),
        ),
        const SizedBox(height: 8),
        FilledButton(onPressed: _busy ? null : _save, child: Text(_busy ? 'Speichern …' : 'Speichern')),
      ]),
    );
  }
}
