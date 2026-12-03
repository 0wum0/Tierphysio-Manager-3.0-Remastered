import 'dart:io';

import 'package:cached_network_image/cached_network_image.dart';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter_html/flutter_html.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/terminology.dart';
import '../../core/theme.dart';
import '../../screens/patients/patient_detail_screen.dart';
import '../../services/api_service.dart';
import '../../services/auth_service.dart';
import '../../services/feature_service.dart';
import '../../ui/dictation.dart';
import '../../ui/kit.dart';
import '../../widgets/media_viewer.dart';
import 'appointment_editor.dart';
import 'dictation_note_screen.dart';

/// Die Patientenakte – Kopf mit allem Wichtigen, darunter der Verlauf.
/// Fachmodule (Übungen, Hausaufgaben, Befunde, TCP, Berichte, Portal,
/// 3D-Schmerzanalyse) öffnen die vollständigen Modul-Ansichten.
class PatientRecordScreen extends StatefulWidget {
  final int id;
  const PatientRecordScreen({super.key, required this.id});
  @override
  State<PatientRecordScreen> createState() => _PatientRecordScreenState();
}

class _PatientRecordScreenState extends State<PatientRecordScreen> {
  final _api = ApiService();
  Map<String, dynamic>? _p;
  String? _error;
  String _filter = '';

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final p = await _api.patientShow(widget.id);
      if (mounted) setState(() {
        _p = p;
        _error = null;
      });
    } catch (e) {
      if (mounted) setState(() => _error = e.toString());
    }
  }

  List<Map<String, dynamic>> get _timeline {
    final all = ((_p?['timeline'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
    if (_filter.isEmpty) return all;
    return all.where((e) => '${e['type']}' == _filter).toList();
  }

  String get _ownerName => '${_p?['owner_first_name'] ?? ''} ${_p?['owner_last_name'] ?? ''}'.trim();

  /* ── Aktionen ──────────────────────────────────────────────────────── */

  Future<void> _addEntry() async {
    final f = context.read<FeatureService>();
    final choice = await showTpSheet<String>(context, scrollable: false, builder: (sheet) {
      Widget opt(String v, IconData i, Color c, String t, String s) =>
          TpRow(icon: i, color: c, title: t, subtitle: s, onTap: () => Navigator.pop(sheet, v));
      return Padding(
        padding: const EdgeInsets.fromLTRB(8, 0, 8, 20),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          if (f.dictation) opt('dictate', Icons.mic_rounded, AppTheme.danger, 'Diktieren', 'Einsprechen – wird abgeschrieben und korrigiert'),
          opt('treatment', Icons.healing_rounded, AppTheme.primary, 'Behandlung dokumentieren', 'Text eingeben'),
          opt('note', Icons.sticky_note_2_outlined, AppTheme.warning, 'Notiz', 'Kurze Information festhalten'),
          opt('file', Icons.attach_file_rounded, AppTheme.tertiary, 'Foto, Video oder Dokument', 'Aus Galerie oder Dateien'),
        ]),
      );
    });
    if (choice == null || !mounted) return;
    switch (choice) {
      case 'dictate':
        final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(
          builder: (_) => DictationNoteScreen(patientId: widget.id, patientName: '${_p?['name'] ?? ''}'),
        ));
        if (saved == true) _load();
      case 'treatment':
      case 'note':
        final ok = await showModalBottomSheet<bool>(
          context: context,
          isScrollControlled: true,
          useSafeArea: true,
          builder: (_) => _EntryEditor(patientId: widget.id, type: choice),
        );
        if (ok == true) _load();
      case 'file':
        await _upload();
    }
  }

  Future<void> _upload() async {
    final r = await FilePicker.platform.pickFiles(allowMultiple: true, type: FileType.any);
    if (r == null || r.files.isEmpty) return;
    final files = r.files.where((f) => f.path != null).map((f) => File(f.path!)).toList();
    if (files.isEmpty || !mounted) return;
    tpToast(context, 'Wird hochgeladen …');
    try {
      final first = r.files.first.name.toLowerCase();
      final type = RegExp(r'\.(jpe?g|png|heic|webp)$').hasMatch(first)
          ? 'photo'
          : RegExp(r'\.(mp4|mov|webm)$').hasMatch(first)
              ? 'video'
              : 'document';
      await _api.patientTimelineCreateMultipart(widget.id, type: type, files: files);
      if (mounted) tpToast(context, 'Hochgeladen');
      _load();
    } catch (e) {
      if (mounted) tpToast(context, e.toString(), error: true);
    }
  }

  Future<void> _deleteEntry(Map<String, dynamic> e) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('Eintrag löschen?'),
        content: Text('„${e['title'] ?? 'Eintrag'}“ wird endgültig entfernt.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Abbrechen')),
          FilledButton(style: FilledButton.styleFrom(backgroundColor: AppTheme.danger), onPressed: () => Navigator.pop(c, true), child: const Text('Löschen')),
        ],
      ),
    );
    if (ok != true) return;
    try {
      await _api.patientTimelineDelete(widget.id, int.parse('${e['id']}'));
      if (mounted) tpToast(context, 'Eintrag gelöscht');
      _load();
    } catch (err) {
      if (mounted) tpToast(context, err.toString(), error: true);
    }
  }

  void _openModule(int tab) {
    Navigator.of(context).push(MaterialPageRoute(builder: (_) => PatientDetailScreen(id: widget.id, initialTab: tab))).then((_) => _load());
  }

  /* ── Aufbau ────────────────────────────────────────────────────────── */

  @override
  Widget build(BuildContext context) {
    final term = Terminology(isTrainer: context.watch<AuthService>().isTrainer);
    if (_p == null) {
      return Scaffold(
        appBar: AppBar(),
        body: _error != null ? TpError(message: _error!, onRetry: _load) : const TpSkeleton(rows: 5, height: 100),
      );
    }
    final p = _p!;
    final tl = _timeline;

    return Scaffold(
      floatingActionButton: FloatingActionButton.extended(
        onPressed: _addEntry,
        icon: const Icon(Icons.add_rounded),
        label: const Text('Eintrag'),
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: CustomScrollView(slivers: [
          SliverAppBar(
            pinned: true,
            expandedHeight: 300,
            backgroundColor: Theme.of(context).colorScheme.surface,
            title: Text('${p['name'] ?? ''}'),
            actions: [
              IconButton(
                tooltip: 'Bearbeiten',
                onPressed: () async {
                  await context.push('/patienten/${widget.id}/edit');
                  _load();
                },
                icon: const Icon(Icons.edit_outlined),
              ),
              PopupMenuButton<int>(
                tooltip: 'Alle Module',
                onSelected: _openModule,
                itemBuilder: (_) => [
                  for (final m in _modules(term)) PopupMenuItem(value: m.$4, child: Text(m.$2)),
                ],
              ),
            ],
            flexibleSpace: FlexibleSpaceBar(
              collapseMode: CollapseMode.parallax,
              background: _Hero(p: p, ownerName: _ownerName),
            ),
          ),
          SliverToBoxAdapter(child: _quickActions(p, term)),
          SliverToBoxAdapter(child: _infoStrip(p)),
          const SliverToBoxAdapter(child: TpSection('Module')),
          SliverToBoxAdapter(child: _moduleRow(term)),
          SliverToBoxAdapter(
            child: Padding(
              padding: const EdgeInsets.fromLTRB(20, 18, 12, 4),
              child: Row(children: [
                Expanded(
                  child: Text('VERLAUF · ${tl.length}',
                      style: TextStyle(fontSize: 12, letterSpacing: 1.1, fontWeight: FontWeight.w700, color: Theme.of(context).colorScheme.onSurfaceVariant)),
                ),
              ]),
            ),
          ),
          SliverToBoxAdapter(
            child: SizedBox(
              height: 42,
              child: ListView(scrollDirection: Axis.horizontal, padding: const EdgeInsets.symmetric(horizontal: 16), children: [
                for (final f in const [('', 'Alle'), ('treatment', 'Behandlungen'), ('note', 'Notizen'), ('photo', 'Fotos'), ('document', 'Dokumente')])
                  Padding(
                    padding: const EdgeInsets.only(right: 8),
                    child: ChoiceChip(selected: _filter == f.$1, label: Text(f.$2), onSelected: (_) => setState(() => _filter = f.$1)),
                  ),
              ]),
            ),
          ),
          if (tl.isEmpty)
            SliverToBoxAdapter(
              child: TpEmpty(
                icon: Icons.history_edu_rounded,
                title: 'Noch keine Einträge',
                text: 'Dokumentiere die erste Behandlung – am schnellsten per Diktat.',
                actionLabel: 'Eintrag hinzufügen',
                onAction: _addEntry,
              ),
            )
          else
            SliverList.builder(
              itemCount: tl.length,
              itemBuilder: (_, i) => _TimelineCard(
                e: tl[i],
                first: i == 0,
                last: i == tl.length - 1,
                onDelete: () => _deleteEntry(tl[i]),
              ),
            ),
          const SliverToBoxAdapter(child: SizedBox(height: 110)),
        ]),
      ),
    );
  }

  /// (Icon, Titel, Farbe, Tab-Index der Modulansicht)
  List<(IconData, String, Color, int)> _modules(Terminology term) => term.isTrainer
      ? const [
          (Icons.fitness_center_rounded, 'Übungen', AppTheme.tertiary, 1),
          (Icons.assignment_rounded, 'Aufgaben', AppTheme.primary, 2),
          (Icons.description_rounded, 'Berichte', AppTheme.secondary, 3),
          (Icons.forum_rounded, 'Portal', AppTheme.secondary, 4),
          (Icons.info_outline_rounded, 'Alle Daten', Colors.blueGrey, 5),
        ]
      : const [
          (Icons.fitness_center_rounded, 'Übungen', AppTheme.tertiary, 1),
          (Icons.assignment_rounded, 'Hausaufgaben', AppTheme.primary, 2),
          (Icons.medical_information_rounded, 'Befunde', AppTheme.secondary, 3),
          (Icons.show_chart_rounded, 'Therapy Care', AppTheme.success, 4),
          (Icons.description_rounded, 'Berichte', AppTheme.warning, 5),
          (Icons.forum_rounded, 'Portal', AppTheme.secondary, 6),
          (Icons.view_in_ar_rounded, '3D-Schmerz', AppTheme.danger, 7),
          (Icons.info_outline_rounded, 'Alle Daten', Colors.blueGrey, 8),
        ];

  Widget _moduleRow(Terminology term) {
    final mods = _modules(term);
    return SizedBox(
      height: 96,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: 16),
        itemCount: mods.length,
        separatorBuilder: (_, __) => const SizedBox(width: 10),
        itemBuilder: (_, i) {
          final (icon, label, color, tab) = mods[i];
          return SizedBox(
            width: 84,
            child: InkWell(
              borderRadius: BorderRadius.circular(18),
              onTap: () => _openModule(tab),
              child: Column(children: [
                TpIconBadge(icon, color: color, size: 52),
                const SizedBox(height: 6),
                Text(label, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600)),
              ]),
            ),
          );
        },
      ),
    );
  }

  Widget _quickActions(Map<String, dynamic> p, Terminology term) {
    final phone = '${p['owner_phone'] ?? ''}'.replaceAll(RegExp(r'[^0-9+]'), '');
    final email = '${p['owner_email'] ?? ''}';
    final dictation = context.watch<FeatureService>().dictation;
    final actions = <(IconData, String, VoidCallback?)>[
      (Icons.call_rounded, 'Anrufen', phone.isEmpty ? null : () => launchUrl(Uri.parse('tel:$phone'))),
      (Icons.event_rounded, 'Termin', () async {
        final ok = await AppointmentEditor.show(context, patient: {'id': widget.id, 'name': p['name'], 'owner_id': p['owner_id'], 'owner_name': _ownerName});
        if (ok) _load();
      }),
      if (dictation)
        (Icons.mic_rounded, 'Diktat', () async {
          final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(
            builder: (_) => DictationNoteScreen(patientId: widget.id, patientName: '${p['name'] ?? ''}'),
          ));
          if (saved == true) _load();
        }),
      (Icons.receipt_long_rounded, 'Rechnung', () async {
        await context.push('/rechnungen/neu', extra: {'patient_id': widget.id, 'owner_id': p['owner_id'], 'from_appointments': true});
        _load();
      }),
      (Icons.mail_outline_rounded, 'E-Mail', email.isEmpty ? null : () => launchUrl(Uri.parse('mailto:$email'))),
    ];
    return Padding(
      padding: const EdgeInsets.fromLTRB(12, 14, 12, 4),
      child: Row(children: [
        for (final a in actions)
          Expanded(
            child: Opacity(
              opacity: a.$3 == null ? 0.4 : 1,
              child: InkWell(
                borderRadius: BorderRadius.circular(16),
                onTap: a.$3,
                child: Padding(
                  padding: const EdgeInsets.symmetric(vertical: 6),
                  child: Column(children: [
                    TpIconBadge(a.$1, color: AppTheme.primary, size: 46),
                    const SizedBox(height: 6),
                    Text(a.$2, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600)),
                  ]),
                ),
              ),
            ),
          ),
      ]),
    );
  }

  Widget _infoStrip(Map<String, dynamic> p) {
    final next = ((p['upcoming_appointments'] as List?) ?? []).cast<Map>();
    final stats = (p['invoice_stats'] as Map?) ?? const {};
    final open = Fmt.int0(stats['open_count']);
    final cards = <Widget>[
      if (next.isNotEmpty)
        _MiniCard(
          icon: Icons.event_available_rounded,
          color: AppTheme.tertiary,
          title: 'Nächster Termin',
          value: () {
            final s = Fmt.parse(next.first['start_at']);
            return s == null ? '–' : '${Fmt.relDay(s)}, ${Fmt.time(s)}';
          }(),
        ),
      if (open > 0)
        _MiniCard(
          icon: Icons.hourglass_bottom_rounded,
          color: AppTheme.warning,
          title: 'Halter-Rechnungen',
          value: '$open offen',
          onTap: () => context.go('/rechnungen'),
        ),
      if ('${p['weight'] ?? ''}'.isNotEmpty && '${p['weight']}' != 'null')
        _MiniCard(icon: Icons.monitor_weight_outlined, color: AppTheme.primary, title: 'Gewicht', value: '${p['weight']} kg'),
      if ('${p['vet_name'] ?? ''}'.trim().isNotEmpty)
        _MiniCard(icon: Icons.local_hospital_outlined, color: AppTheme.secondary, title: 'Tierarzt', value: '${p['vet_name']}'),
    ];
    final notes = '${p['notes'] ?? ''}'.trim();
    return Column(children: [
      if (cards.isNotEmpty)
        SizedBox(
          height: 82,
          child: ListView(scrollDirection: Axis.horizontal, padding: const EdgeInsets.fromLTRB(16, 8, 16, 0), children: cards),
        ),
      if (notes.isNotEmpty && notes != 'null')
        TpCard(
          color: AppTheme.warning.withValues(alpha: 0.08),
          outlined: false,
          margin: const EdgeInsets.fromLTRB(16, 10, 16, 0),
          padding: const EdgeInsets.all(14),
          child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
            const Icon(Icons.push_pin_rounded, color: AppTheme.warning, size: 18),
            const SizedBox(width: 10),
            Expanded(child: Text(notes, maxLines: 4, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 13.5))),
          ]),
        ),
    ]);
  }
}

class _Hero extends StatelessWidget {
  final Map<String, dynamic> p;
  final String ownerName;
  const _Hero({required this.p, required this.ownerName});

  int? _age() {
    final b = Fmt.parse(p['birth_date']);
    if (b == null) return null;
    final n = DateTime.now();
    var y = n.year - b.year;
    if (n.month < b.month || (n.month == b.month && n.day < b.day)) y--;
    return y < 0 ? null : y;
  }

  @override
  Widget build(BuildContext context) {
    final name = '${p['name'] ?? ''}';
    final age = _age();
    final meta = [p['species'], p['breed'], if (age != null) '$age ${age == 1 ? 'Jahr' : 'Jahre'}', p['gender']]
        .where((e) => e != null && '$e'.trim().isNotEmpty && '$e' != 'null')
        .join(' · ');
    final status = '${p['status'] ?? ''}';
    return Stack(fit: StackFit.expand, children: [
      const DecoratedBox(decoration: BoxDecoration(gradient: AppTheme.brandGradient)),
      Positioned(right: -40, top: -30, child: Icon(Icons.pets_rounded, size: 220, color: Colors.white.withValues(alpha: 0.07))),
      SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 56, 20, 20),
          child: Column(mainAxisAlignment: MainAxisAlignment.end, crossAxisAlignment: CrossAxisAlignment.start, children: [
            Hero(
              tag: 'patient-${p['id']}',
              child: Container(
                decoration: BoxDecoration(
                  borderRadius: BorderRadius.circular(32),
                  border: Border.all(color: Colors.white, width: 3),
                  boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 18, offset: Offset(0, 8))],
                ),
                child: TpPhotoAvatar(name: name, photoPath: p['photo_url'] as String?, size: 92),
              ),
            ),
            const SizedBox(height: 14),
            Row(children: [
              Flexible(
                child: Text(name,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(color: Colors.white, fontSize: 30, fontWeight: FontWeight.w800, letterSpacing: -0.8)),
              ),
              if (status.isNotEmpty && status != 'aktiv' && status != 'active') ...[
                const SizedBox(width: 10),
                TpPill(status.replaceAll('_', ' '), color: Colors.white),
              ],
            ]),
            if (meta.isNotEmpty) Text(meta, style: TextStyle(color: Colors.white.withValues(alpha: 0.88), fontWeight: FontWeight.w500)),
            if (ownerName.isNotEmpty) ...[
              const SizedBox(height: 8),
              InkWell(
                onTap: p['owner_id'] != null ? () => context.push('/tierhalter/${p['owner_id']}') : null,
                borderRadius: BorderRadius.circular(999),
                child: Container(
                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
                  decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.18), borderRadius: BorderRadius.circular(999)),
                  child: Row(mainAxisSize: MainAxisSize.min, children: [
                    const Icon(Icons.person_rounded, color: Colors.white, size: 15),
                    const SizedBox(width: 6),
                    Text(ownerName, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w600, fontSize: 13)),
                    const Icon(Icons.chevron_right_rounded, color: Colors.white, size: 16),
                  ]),
                ),
              ),
            ],
          ]),
        ),
      ),
    ]);
  }
}

class _MiniCard extends StatelessWidget {
  final IconData icon;
  final Color color;
  final String title, value;
  final VoidCallback? onTap;
  const _MiniCard({required this.icon, required this.color, required this.title, required this.value, this.onTap});

  @override
  Widget build(BuildContext context) {
    return TpCard(
      margin: const EdgeInsets.only(right: 10),
      padding: const EdgeInsets.fromLTRB(12, 10, 16, 10),
      onTap: onTap,
      child: Row(children: [
        TpIconBadge(icon, color: color, size: 36),
        const SizedBox(width: 10),
        Column(mainAxisAlignment: MainAxisAlignment.center, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(title, style: TextStyle(fontSize: 11.5, color: Theme.of(context).colorScheme.onSurfaceVariant)),
          ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 170),
            child: Text(value, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700)),
          ),
        ]),
      ]),
    );
  }
}

/// Verlaufseintrag mit Zeitstrahl links.
class _TimelineCard extends StatelessWidget {
  final Map<String, dynamic> e;
  final bool first, last;
  final VoidCallback onDelete;
  const _TimelineCard({required this.e, required this.first, required this.last, required this.onDelete});

  static (IconData, Color, String) meta(String t) => switch (t) {
        'treatment' => (Icons.healing_rounded, AppTheme.primary, 'Behandlung'),
        'note' => (Icons.sticky_note_2_rounded, AppTheme.warning, 'Notiz'),
        'photo' => (Icons.photo_rounded, AppTheme.tertiary, 'Foto'),
        'video' => (Icons.videocam_rounded, AppTheme.tertiary, 'Video'),
        'document' => (Icons.description_rounded, AppTheme.secondary, 'Dokument'),
        'befund' => (Icons.medical_information_rounded, AppTheme.secondary, 'Befund'),
        'payment' => (Icons.payments_rounded, AppTheme.success, 'Zahlung'),
        _ => (Icons.circle_rounded, Colors.blueGrey, 'Eintrag'),
      };

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final (icon, color, label) = meta('${e['type']}');
    final badge = '${e['status_badge'] ?? ''}';
    final badgeColor = switch (badge) {
      'info' => AppTheme.primary,
      'warning' => AppTheme.warning,
      'danger' => AppTheme.danger,
      'success' => AppTheme.success,
      _ => null,
    };
    final media = ((e['media'] as List?) ?? []).cast<Map>();
    final content = '${e['content'] ?? ''}'.trim();
    final date = Fmt.parse(e['entry_date'] ?? e['created_at']);

    return IntrinsicHeight(
      child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        SizedBox(
          width: 44,
          child: Column(children: [
            Expanded(child: Container(width: 2, color: first ? Colors.transparent : cs.outlineVariant)),
            Container(
              width: 30,
              height: 30,
              decoration: BoxDecoration(color: color, shape: BoxShape.circle, border: Border.all(color: cs.surface, width: 3)),
              child: Icon(icon, color: Colors.white, size: 15),
            ),
            Expanded(flex: 6, child: Container(width: 2, color: last ? Colors.transparent : cs.outlineVariant)),
          ]),
        ),
        Expanded(
          child: TpCard(
            margin: const EdgeInsets.fromLTRB(0, 6, 16, 6),
            padding: const EdgeInsets.fromLTRB(14, 12, 6, 12),
            onLongPress: onDelete,
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Row(children: [
                TpPill(e['treatment_type_name'] != null && '${e['treatment_type_name']}'.isNotEmpty ? '${e['treatment_type_name']}' : label, color: color),
                if (badgeColor != null) ...[const SizedBox(width: 6), Icon(Icons.bookmark_rounded, size: 16, color: badgeColor)],
                const Spacer(),
                Text(date == null ? '' : Fmt.date(date), style: TextStyle(fontSize: 12, color: cs.onSurfaceVariant, fontWeight: FontWeight.w600)),
                PopupMenuButton<String>(
                  padding: EdgeInsets.zero,
                  iconSize: 18,
                  onSelected: (v) {
                    if (v == 'delete') onDelete();
                  },
                  itemBuilder: (_) => const [PopupMenuItem(value: 'delete', child: Text('Löschen'))],
                ),
              ]),
              if ('${e['title'] ?? ''}'.trim().isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(top: 4, right: 8),
                  child: Text('${e['title']}', style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15.5)),
                ),
              if (content.isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(right: 8),
                  child: Html(
                    data: content,
                    style: {
                      'body': Style(margin: Margins.zero, padding: HtmlPaddings.zero, fontSize: FontSize(14), lineHeight: const LineHeight(1.45)),
                      'p': Style(margin: Margins.only(top: 4, bottom: 4)),
                    },
                  ),
                ),
              if (media.isNotEmpty) ...[
                const SizedBox(height: 8),
                Wrap(spacing: 8, runSpacing: 8, children: [for (final m in media) _MediaChip(m: m)]),
              ],
              if ('${e['author'] ?? ''}'.isNotEmpty && '${e['author']}' != 'null')
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: Text('von ${e['author']}', style: TextStyle(fontSize: 11.5, color: cs.onSurfaceVariant)),
                ),
            ]),
          ),
        ),
      ]),
    );
  }
}

class _MediaChip extends StatelessWidget {
  final Map m;
  const _MediaChip({required this.m});

  @override
  Widget build(BuildContext context) {
    final kind = '${m['kind'] ?? ''}';
    final url = ApiService.mediaUrl('${m['url'] ?? ''}');
    return FutureBuilder<String?>(
      future: ApiService.getToken(),
      builder: (context, snap) {
        final headers = {'Authorization': 'Bearer ${snap.data ?? ''}'};
        void open() {
          if (kind == 'image' || kind == 'video') {
            Navigator.of(context).push(MaterialPageRoute(builder: (_) => MediaViewerScreen(url: url, isVideo: kind == 'video', httpHeaders: headers)));
          } else {
            launchUrl(Uri.parse(url), mode: LaunchMode.externalApplication);
          }
        }

        if (kind == 'image' && snap.hasData) {
          return GestureDetector(
            onTap: open,
            child: ClipRRect(
              borderRadius: BorderRadius.circular(12),
              child: CachedNetworkImage(imageUrl: url, httpHeaders: headers, width: 92, height: 92, fit: BoxFit.cover),
            ),
          );
        }
        return ActionChip(
          avatar: Icon(kind == 'video' ? Icons.play_circle_outline_rounded : Icons.insert_drive_file_outlined, size: 18),
          label: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 160),
            child: Text('${m['original_name'] ?? m['filename'] ?? 'Datei'}', overflow: TextOverflow.ellipsis),
          ),
          onPressed: open,
        );
      },
    );
  }
}

/// Text-Eintrag (Behandlung/Notiz) mit Diktat und Behandlungsart.
class _EntryEditor extends StatefulWidget {
  final int patientId;
  final String type;
  const _EntryEditor({required this.patientId, required this.type});
  @override
  State<_EntryEditor> createState() => _EntryEditorState();
}

class _EntryEditorState extends State<_EntryEditor> {
  final _api = ApiService();
  final _title = TextEditingController();
  final _text = TextEditingController();
  List<dynamic> _types = [];
  int? _typeId;
  String? _badge;
  bool _saving = false;

  @override
  void initState() {
    super.initState();
    if (widget.type == 'treatment') {
      _api.treatmentTypes().then((t) {
        if (mounted) setState(() => _types = t);
      }).catchError((_) {});
    }
  }

  @override
  void dispose() {
    _title.dispose();
    _text.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (_title.text.trim().isEmpty && _text.text.trim().isEmpty) {
      tpToast(context, 'Bitte Titel oder Text eingeben.', error: true);
      return;
    }
    setState(() => _saving = true);
    try {
      final tt = _types.cast<Map?>().firstWhere((t) => int.tryParse('${t?['id']}') == _typeId, orElse: () => null);
      await _api.patientTimelineCreate(widget.patientId, {
        'type': widget.type,
        'title': _title.text.trim().isNotEmpty ? _title.text.trim() : (tt?['name'] ?? (widget.type == 'treatment' ? 'Behandlung' : 'Notiz')),
        'content': plainToHtml(_text.text),
        'entry_date': Fmt.ymd(DateTime.now()),
        if (_typeId != null) 'treatment_type_id': _typeId,
        if (_badge != null) 'status_badge': _badge,
      });
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (!mounted) return;
      setState(() => _saving = false);
      tpToast(context, e.toString(), error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: EdgeInsets.fromLTRB(20, 0, 20, MediaQuery.viewInsetsOf(context).bottom + 20),
      child: SingleChildScrollView(
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisSize: MainAxisSize.min, children: [
          Text(widget.type == 'treatment' ? 'Behandlung dokumentieren' : 'Notiz', style: Theme.of(context).textTheme.titleLarge),
          const SizedBox(height: 14),
          if (_types.isNotEmpty) ...[
            Wrap(spacing: 8, runSpacing: 8, children: [
              for (final t in _types)
                ChoiceChip(
                  selected: int.tryParse('${t['id']}') == _typeId,
                  avatar: CircleAvatar(radius: 5, backgroundColor: TpStatus.hexColor(t['color'])),
                  label: Text('${t['name']}'),
                  onSelected: (v) => setState(() => _typeId = v ? int.tryParse('${t['id']}') : null),
                ),
            ]),
            const SizedBox(height: 12),
          ],
          TextField(controller: _title, textCapitalization: TextCapitalization.sentences, decoration: const InputDecoration(labelText: 'Titel')),
          const SizedBox(height: 10),
          TextField(
            controller: _text,
            minLines: 5,
            maxLines: 14,
            textCapitalization: TextCapitalization.sentences,
            decoration: InputDecoration(
              labelText: 'Text',
              alignLabelWithHint: true,
              suffixIcon: DictationButton(controller: _text, patientId: widget.patientId),
            ),
          ),
          const SizedBox(height: 12),
          Wrap(spacing: 8, children: [
            for (final b in const [(null, 'Normal'), ('info', 'Info'), ('warning', 'Wichtig'), ('danger', 'Kritisch'), ('success', 'Abgeschlossen')])
              ChoiceChip(selected: _badge == b.$1, label: Text(b.$2), onSelected: (_) => setState(() => _badge = b.$1)),
          ]),
          const SizedBox(height: 18),
          FilledButton.icon(
            onPressed: _saving ? null : _save,
            icon: _saving
                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                : const Icon(Icons.check_rounded),
            label: const Text('Speichern'),
          ),
        ]),
      ),
    );
  }
}
