import 'dart:async';

import 'package:fl_chart/fl_chart.dart';
import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';

import '../../core/terminology.dart';
import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../services/auth_service.dart';
import '../../services/feature_service.dart';
import '../../ui/kit.dart';
import '../app_shell.dart';
import 'appointment_editor.dart';
import 'notification_center.dart';

/// „Heute“ – der Startpunkt des Praxistags.
class TodayScreen extends StatefulWidget {
  const TodayScreen({super.key});
  @override
  State<TodayScreen> createState() => _TodayScreenState();
}

class _TodayScreenState extends State<TodayScreen> {
  final _api = ApiService();
  Map<String, dynamic>? _d;
  String? _error;
  Timer? _tick;
  DateTime _now = DateTime.now();

  @override
  void initState() {
    super.initState();
    _load();
    _tick = Timer.periodic(const Duration(seconds: 30), (_) {
      if (mounted) setState(() => _now = DateTime.now());
    });
  }

  @override
  void dispose() {
    _tick?.cancel();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final d = await _api.dashboard();
      if (mounted) setState(() {
        _d = d;
        _error = null;
      });
    } catch (e) {
      if (mounted) setState(() => _error = e.toString());
    }
  }

  String _greeting() {
    final h = _now.hour;
    if (h < 11) return 'Guten Morgen';
    if (h < 17) return 'Hallo';
    return 'Guten Abend';
  }

  List<Map<String, dynamic>> get _todayApts =>
      ((_d?['today_appointments'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();

  List<Map<String, dynamic>> get _nextApts =>
      ((_d?['next_appointments'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();

  /// Laufender oder nächster Termin.
  Map<String, dynamic>? get _focus {
    for (final a in _todayApts) {
      final end = Fmt.parse(a['end_at']);
      if (end != null && end.isAfter(_now) && a['status'] != 'done' && a['status'] != 'completed') return a;
    }
    return _nextApts.isNotEmpty ? _nextApts.first : null;
  }

  Future<void> _markDone(Map<String, dynamic> a) async {
    try {
      await _api.appointmentStatusUpdate(int.parse('${a['id']}'), 'completed');
      if (mounted) tpToast(context, 'Als erledigt markiert');
      _load();
    } catch (e) {
      if (mounted) tpToast(context, e.toString(), error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthService>();
    final term = Terminology(isTrainer: auth.isTrainer);
    final first = (auth.userName.isNotEmpty ? auth.userName : (_d?['user_name'] ?? '').toString()).split(' ').first;

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: _load,
        edgeOffset: 120,
        child: CustomScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          slivers: [
            TpSliverHeader(
              title: first.isEmpty ? _greeting() : '${_greeting()}, $first',
              subtitle: Fmt.dayLong(_now),
              actions: [
                Consumer<ShellBadges>(
                  builder: (_, b, __) => IconButton(
                    tooltip: 'Benachrichtigungen',
                    onPressed: () => NotificationCenter.show(context),
                    icon: Badge(isLabelVisible: b.bell > 0, label: Text('${b.bell}'), child: const Icon(Icons.notifications_none_rounded)),
                  ),
                ),
                IconButton(tooltip: 'Suche', onPressed: () => context.push('/suche'), icon: const Icon(Icons.search_rounded)),
              ],
            ),
            if (_d == null && _error == null)
              const SliverToBoxAdapter(child: TpSkeleton(rows: 4, height: 110))
            else if (_d == null)
              SliverToBoxAdapter(child: TpError(message: _error!, onRetry: _load))
            else ...[
              SliverToBoxAdapter(child: _FocusCard(apt: _focus, now: _now, onDone: _markDone, term: term)),
              SliverToBoxAdapter(child: _Shortcuts(term: term)),
              SliverToBoxAdapter(child: _Attention(d: _d!)),
              SliverToBoxAdapter(
                child: TpSection(
                  _todayApts.isEmpty ? 'Heute' : 'Heute · ${_todayApts.length} Termine',
                  action: 'Kalender',
                  onAction: () => context.go('/kalender'),
                ),
              ),
              SliverToBoxAdapter(child: _DayTimeline(apts: _todayApts, now: _now, onChanged: _load)),
              if (_nextApts.isNotEmpty) ...[
                const SliverToBoxAdapter(child: TpSection('Demnächst')),
                SliverList.builder(
                  itemCount: _nextApts.length,
                  itemBuilder: (_, i) => AppointmentTile(apt: _nextApts[i], showDay: true, onChanged: _load),
                ),
              ],
              const SliverToBoxAdapter(child: TpSection('Praxis in Zahlen')),
              SliverToBoxAdapter(child: _Kpis(d: _d!, term: term)),
              SliverToBoxAdapter(child: _RevenueChart(d: _d!)),
              const SliverToBoxAdapter(child: SizedBox(height: 140)),
            ],
          ],
        ),
      ),
    );
  }
}

/* ── Hero: laufender/nächster Termin ─────────────────────────────────── */

class _FocusCard extends StatelessWidget {
  final Map<String, dynamic>? apt;
  final DateTime now;
  final void Function(Map<String, dynamic>) onDone;
  final Terminology term;
  const _FocusCard({required this.apt, required this.now, required this.onDone, required this.term});

  @override
  Widget build(BuildContext context) {
    if (apt == null) {
      return TpCard(
        gradient: AppTheme.brandGradient,
        margin: const EdgeInsets.fromLTRB(16, 4, 16, 6),
        padding: const EdgeInsets.all(20),
        child: Row(children: [
          const Icon(Icons.spa_rounded, color: Colors.white, size: 34),
          const SizedBox(width: 14),
          const Expanded(
            child: Text('Keine Termine mehr geplant.\nZeit zum Durchatmen.',
                style: TextStyle(color: Colors.white, fontWeight: FontWeight.w700, fontSize: 16, height: 1.35)),
          ),
          IconButton.filledTonal(
            style: IconButton.styleFrom(backgroundColor: Colors.white24, foregroundColor: Colors.white),
            onPressed: () => AppointmentEditor.show(context),
            icon: const Icon(Icons.add_rounded),
          ),
        ]),
      );
    }

    final a = apt!;
    final start = Fmt.parse(a['start_at']) ?? now;
    final end = Fmt.parse(a['end_at']) ?? start.add(const Duration(hours: 1));
    final running = !now.isBefore(start) && now.isBefore(end);
    final isToday = DateUtils.isSameDay(start, now);
    final mins = start.difference(now).inMinutes;
    final progress = running ? (now.difference(start).inSeconds / end.difference(start).inSeconds).clamp(0.0, 1.0) : 0.0;
    final pid = int.tryParse('${a['patient_id'] ?? ''}');

    final when = running
        ? 'Läuft gerade · noch ${Fmt.duration(end.difference(now).inMinutes.clamp(0, 999))}'
        : isToday
            ? (mins <= 0 ? 'Jetzt' : 'In ${Fmt.duration(mins)} · ${Fmt.time(start)} Uhr')
            : '${Fmt.relDay(start)} · ${Fmt.time(start)} Uhr';

    return TpCard(
      gradient: AppTheme.brandGradient,
      margin: const EdgeInsets.fromLTRB(16, 4, 16, 6),
      padding: const EdgeInsets.fromLTRB(20, 18, 20, 16),
      onTap: pid != null ? () => context.push('/patienten/$pid') : null,
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
            decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.18), borderRadius: BorderRadius.circular(999)),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              if (running) ...[
                Container(width: 7, height: 7, decoration: const BoxDecoration(color: Color(0xFF7FE0B5), shape: BoxShape.circle)),
                const SizedBox(width: 6),
              ],
              Text(running ? 'JETZT' : 'ALS NÄCHSTES',
                  style: const TextStyle(color: Colors.white, fontSize: 11, fontWeight: FontWeight.w800, letterSpacing: 1)),
            ]),
          ),
          const Spacer(),
          Text(when, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w600, fontSize: 13)),
        ]),
        const SizedBox(height: 14),
        Text('${a['patient_name'] ?? a['title'] ?? 'Termin'}',
            maxLines: 1, overflow: TextOverflow.ellipsis,
            style: const TextStyle(color: Colors.white, fontSize: 26, fontWeight: FontWeight.w800, letterSpacing: -0.6)),
        const SizedBox(height: 2),
        Text(
          [a['treatment_type_name'] ?? a['title'], a['owner_name']].where((e) => e != null && '$e'.trim().isNotEmpty).join(' · '),
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          style: TextStyle(color: Colors.white.withValues(alpha: 0.85), fontWeight: FontWeight.w500),
        ),
        if (running) ...[
          const SizedBox(height: 14),
          ClipRRect(
            borderRadius: BorderRadius.circular(99),
            child: LinearProgressIndicator(value: progress, minHeight: 6, backgroundColor: Colors.white24, color: Colors.white),
          ),
        ],
        const SizedBox(height: 16),
        Row(children: [
          if (pid != null)
            _HeroButton(icon: Icons.folder_open_rounded, label: term.patientRecord.replaceAll('akte', 'akte'), onTap: () => context.push('/patienten/$pid')),
          if (pid != null) const SizedBox(width: 8),
          if (isToday) _HeroButton(icon: Icons.check_rounded, label: 'Erledigt', onTap: () => onDone(a)),
          const Spacer(),
          if (pid != null && context.watch<FeatureService>().dictation)
            IconButton.filled(
              style: IconButton.styleFrom(backgroundColor: Colors.white, foregroundColor: AppTheme.primary),
              tooltip: 'Behandlung diktieren',
              onPressed: () => context.push('/diktat', extra: {'patient_id': pid, 'patient_name': a['patient_name']}),
              icon: const Icon(Icons.mic_rounded),
            ),
        ]),
      ]),
    );
  }
}

class _HeroButton extends StatelessWidget {
  final IconData icon;
  final String label;
  final VoidCallback onTap;
  const _HeroButton({required this.icon, required this.label, required this.onTap});

  @override
  Widget build(BuildContext context) {
    return Material(
      color: Colors.white.withValues(alpha: 0.18),
      borderRadius: BorderRadius.circular(12),
      child: InkWell(
        borderRadius: BorderRadius.circular(12),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 9),
          child: Row(mainAxisSize: MainAxisSize.min, children: [
            Icon(icon, color: Colors.white, size: 18),
            const SizedBox(width: 6),
            Text(label, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w700, fontSize: 13)),
          ]),
        ),
      ),
    );
  }
}

/* ── Schnellzugriffe ─────────────────────────────────────────────────── */

class _Shortcuts extends StatelessWidget {
  final Terminology term;
  const _Shortcuts({required this.term});

  @override
  Widget build(BuildContext context) {
    final f = context.watch<FeatureService>();
    final items = <(IconData, String, Color, VoidCallback)>[
      if (f.tours && !term.isTrainer) (Icons.route_rounded, 'Tour', AppTheme.success, () => context.push('/touren')),
      if (f.dictation) (Icons.mic_rounded, 'Diktat', AppTheme.danger, () => context.push('/diktat')),
      (Icons.chat_bubble_outline_rounded, 'Nachrichten', AppTheme.secondary, () => context.push('/nachrichten')),
      (Icons.people_alt_outlined, 'Warteliste', AppTheme.warning, () => context.push('/warteliste')),
      (Icons.person_outline_rounded, term.ownerPlural, AppTheme.primary, () => context.push('/tierhalter')),
    ];
    return SizedBox(
      height: 92,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.fromLTRB(16, 10, 16, 0),
        itemCount: items.length,
        separatorBuilder: (_, __) => const SizedBox(width: 10),
        itemBuilder: (_, i) {
          final (icon, label, color, onTap) = items[i];
          return SizedBox(
            width: 78,
            child: InkWell(
              borderRadius: BorderRadius.circular(18),
              onTap: onTap,
              child: Column(children: [
                TpIconBadge(icon, color: color, size: 50),
                const SizedBox(height: 6),
                Text(label, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600)),
              ]),
            ),
          );
        },
      ),
    );
  }
}

/* ── Braucht Aufmerksamkeit ──────────────────────────────────────────── */

class _Attention extends StatelessWidget {
  final Map<String, dynamic> d;
  const _Attention({required this.d});

  @override
  Widget build(BuildContext context) {
    final b = context.watch<ShellBadges>();
    final overdue = Fmt.int0(d['overdue_invoices']);
    final rows = <Widget>[
      if (b.intakes > 0)
        TpRow(
          icon: Icons.assignment_ind_rounded,
          color: AppTheme.primary,
          title: '${b.intakes} neue Anmeldung${b.intakes == 1 ? '' : 'en'}',
          subtitle: 'Online-Anmeldungen prüfen und übernehmen',
          onTap: () => context.push('/anmeldungen'),
        ),
      if (overdue > 0)
        TpRow(
          icon: Icons.warning_amber_rounded,
          color: AppTheme.danger,
          title: '$overdue überfällige Rechnung${overdue == 1 ? '' : 'en'}',
          subtitle: '${Fmt.euro(d['overdue_amount'])} offen – Erinnerung senden?',
          onTap: () => context.push('/mahnungen'),
        ),
      if (b.unread > 0)
        TpRow(
          icon: Icons.mark_chat_unread_rounded,
          color: AppTheme.secondary,
          title: '${b.unread} ungelesene Nachricht${b.unread == 1 ? '' : 'en'}',
          onTap: () => context.push('/nachrichten'),
        ),
      for (final bd in b.birthdaysToday.take(3))
        TpRow(
          icon: Icons.cake_rounded,
          color: AppTheme.accent,
          title: '${(bd as Map)['name'] ?? 'Ein Patient'} hat heute Geburtstag',
          subtitle: [bd['species'], bd['owner_name']].where((e) => e != null && '$e'.isNotEmpty).join(' · '),
          onTap: bd['id'] != null ? () => context.push('/patienten/${bd['id']}') : null,
        ),
    ];
    if (rows.isEmpty) return const SizedBox(height: 4);
    return Column(children: [
      const TpSection('Braucht Aufmerksamkeit'),
      TpCard(padding: const EdgeInsets.symmetric(vertical: 4), child: Column(children: rows)),
    ]);
  }
}

/* ── Tagesablauf mit Jetzt-Linie ─────────────────────────────────────── */

class _DayTimeline extends StatelessWidget {
  final List<Map<String, dynamic>> apts;
  final DateTime now;
  final VoidCallback onChanged;
  const _DayTimeline({required this.apts, required this.now, required this.onChanged});

  @override
  Widget build(BuildContext context) {
    if (apts.isEmpty) {
      return TpCard(
        child: Row(children: [
          const TpIconBadge(Icons.event_available_rounded, color: AppTheme.tertiary),
          const SizedBox(width: 14),
          const Expanded(child: Text('Heute sind keine Termine eingetragen.')),
          TextButton(onPressed: () => AppointmentEditor.show(context).then((ok) => ok ? onChanged() : null), child: const Text('Anlegen')),
        ]),
      );
    }
    final children = <Widget>[];
    var nowShown = false;
    for (final a in apts) {
      final s = Fmt.parse(a['start_at']);
      if (!nowShown && s != null && s.isAfter(now)) {
        children.add(_NowLine(now: now));
        nowShown = true;
      }
      children.add(AppointmentTile(apt: a, onChanged: onChanged, past: Fmt.parse(a['end_at'])?.isBefore(now) ?? false));
    }
    if (!nowShown && DateUtils.isSameDay(now, DateTime.now())) children.add(_NowLine(now: now));
    return Column(children: children);
  }
}

class _NowLine extends StatelessWidget {
  final DateTime now;
  const _NowLine({required this.now});
  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(22, 4, 20, 4),
      child: Row(children: [
        Text(Fmt.time(now), style: const TextStyle(color: AppTheme.danger, fontWeight: FontWeight.w800, fontSize: 12)),
        const SizedBox(width: 8),
        Container(width: 8, height: 8, decoration: const BoxDecoration(color: AppTheme.danger, shape: BoxShape.circle)),
        Expanded(child: Container(height: 1.5, color: AppTheme.danger.withValues(alpha: 0.6))),
      ]),
    );
  }
}

/// Termin-Zeile (wird auch im Kalender verwendet).
class AppointmentTile extends StatelessWidget {
  final Map<String, dynamic> apt;
  final bool showDay;
  final bool past;
  final VoidCallback? onChanged;
  const AppointmentTile({super.key, required this.apt, this.showDay = false, this.past = false, this.onChanged});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final s = Fmt.parse(apt['start_at']);
    final e = Fmt.parse(apt['end_at']);
    final color = TpStatus.hexColor(apt['treatment_color'] ?? apt['treatment_type_color'] ?? apt['color'], AppTheme.primary);
    final status = '${apt['status'] ?? ''}';
    final done = status == 'done' || status == 'completed';
    final google = apt['source'] == 'google';

    return Opacity(
      opacity: past || done ? 0.6 : 1,
      child: TpCard(
        padding: const EdgeInsets.fromLTRB(14, 12, 12, 12),
        onTap: () => showAppointmentSheet(context, apt, onChanged: onChanged),
        child: IntrinsicHeight(
          child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            SizedBox(
              width: 52,
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                if (showDay && s != null)
                  Text(Fmt.relDay(s), style: TextStyle(fontSize: 11, color: cs.onSurfaceVariant, fontWeight: FontWeight.w600)),
                Text(Fmt.time(s), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
                Text(Fmt.time(e), style: TextStyle(fontSize: 12, color: cs.onSurfaceVariant)),
              ]),
            ),
            Container(width: 4, margin: const EdgeInsets.symmetric(horizontal: 10), decoration: BoxDecoration(color: color, borderRadius: BorderRadius.circular(4))),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisAlignment: MainAxisAlignment.center, children: [
                Text('${apt['patient_name'] ?? apt['title'] ?? 'Termin'}',
                    maxLines: 1, overflow: TextOverflow.ellipsis,
                    style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15.5, decoration: done ? TextDecoration.lineThrough : null)),
                const SizedBox(height: 2),
                Text(
                  [apt['treatment_type_name'] ?? (apt['patient_name'] != null ? apt['title'] : null), apt['owner_name']]
                      .where((x) => x != null && '$x'.trim().isNotEmpty)
                      .join(' · '),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(fontSize: 13, color: cs.onSurfaceVariant),
                ),
              ]),
            ),
            if (google) const Padding(padding: EdgeInsets.only(left: 6), child: TpPill('Google', color: Colors.blueGrey)),
            if (status == 'confirmed') const Padding(padding: EdgeInsets.only(left: 6), child: Icon(Icons.verified_rounded, size: 18, color: AppTheme.success)),
          ]),
        ),
      ),
    );
  }
}

/// Termin-Details mit Aktionen.
Future<void> showAppointmentSheet(BuildContext context, Map<String, dynamic> apt, {VoidCallback? onChanged}) {
  final api = ApiService();
  final id = int.tryParse('${apt['id']}');
  final pid = int.tryParse('${apt['patient_id'] ?? ''}');
  final s = Fmt.parse(apt['start_at']);
  final e = Fmt.parse(apt['end_at']);
  final google = apt['source'] == 'google' || '${apt['id']}'.startsWith('google_');

  Future<void> setStatus(BuildContext sheet, String status) async {
    if (id == null) return;
    try {
      await api.appointmentStatusUpdate(id, status);
      if (sheet.mounted) Navigator.pop(sheet);
      if (context.mounted) tpToast(context, 'Status: ${TpStatus.appointmentLabel(status)}');
      onChanged?.call();
    } catch (err) {
      if (context.mounted) tpToast(context, err.toString(), error: true);
    }
  }

  return showTpSheet(context, scrollable: true, builder: (sheet) {
    final cs = Theme.of(sheet).colorScheme;
    return SingleChildScrollView(
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 28),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          TpAvatar('${apt['patient_name'] ?? apt['title'] ?? '?'}', size: 52),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('${apt['patient_name'] ?? apt['title'] ?? 'Termin'}', style: Theme.of(sheet).textTheme.titleLarge),
              Text('${s != null ? Fmt.day(s) : ''} · ${Fmt.time(s)}–${Fmt.time(e)} Uhr', style: TextStyle(color: cs.onSurfaceVariant)),
            ]),
          ),
          if (apt['status'] != null)
            TpPill(TpStatus.appointmentLabel('${apt['status']}'), color: TpStatus.appointmentColor('${apt['status']}')),
        ]),
        const SizedBox(height: 14),
        if ((apt['treatment_type_name'] ?? '').toString().isNotEmpty)
          TpRow(icon: Icons.healing_rounded, title: '${apt['treatment_type_name']}', color: TpStatus.hexColor(apt['treatment_color'] ?? apt['treatment_type_color'])),
        if ((apt['owner_name'] ?? '').toString().trim().isNotEmpty)
          TpRow(
            icon: Icons.person_rounded,
            title: '${apt['owner_name']}',
            color: AppTheme.secondary,
            onTap: apt['owner_id'] != null
                ? () {
                    Navigator.pop(sheet);
                    context.push('/tierhalter/${apt['owner_id']}');
                  }
                : null,
          ),
        if ((apt['notes'] ?? apt['description'] ?? '').toString().trim().isNotEmpty)
          TpRow(icon: Icons.sticky_note_2_outlined, title: 'Notiz', subtitle: '${apt['notes'] ?? apt['description']}', color: AppTheme.warning),
        const SizedBox(height: 12),
        if (pid != null)
          FilledButton.icon(
            onPressed: () {
              Navigator.pop(sheet);
              context.push('/patienten/$pid');
            },
            icon: const Icon(Icons.folder_open_rounded),
            label: const Text('Akte öffnen'),
          ),
        if (!google && id != null) ...[
          const SizedBox(height: 10),
          Row(children: [
            Expanded(child: OutlinedButton.icon(onPressed: () => setStatus(sheet, 'completed'), icon: const Icon(Icons.check_rounded), label: const Text('Erledigt'))),
            const SizedBox(width: 8),
            Expanded(child: OutlinedButton.icon(onPressed: () => setStatus(sheet, 'confirmed'), icon: const Icon(Icons.verified_outlined), label: const Text('Bestätigt'))),
          ]),
          const SizedBox(height: 8),
          Row(children: [
            Expanded(
              child: OutlinedButton.icon(
                onPressed: () async {
                  Navigator.pop(sheet);
                  final ok = await AppointmentEditor.show(context, existing: apt);
                  if (ok) onChanged?.call();
                },
                icon: const Icon(Icons.edit_outlined),
                label: const Text('Bearbeiten'),
              ),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: OutlinedButton.icon(
                style: OutlinedButton.styleFrom(foregroundColor: AppTheme.danger),
                onPressed: () => setStatus(sheet, 'cancelled'),
                icon: const Icon(Icons.event_busy_outlined),
                label: const Text('Absagen'),
              ),
            ),
          ]),
          if (pid != null) ...[
            const SizedBox(height: 8),
            TextButton.icon(
              onPressed: () {
                Navigator.pop(sheet);
                context.push('/rechnungen/neu', extra: {'patient_id': pid, 'owner_id': apt['owner_id'], 'from_appointments': true});
              },
              icon: const Icon(Icons.receipt_long_outlined),
              label: const Text('Rechnung aus Terminen erstellen'),
            ),
          ],
        ],
        if (google)
          Padding(
            padding: const EdgeInsets.only(top: 10),
            child: Text('Dieser Termin stammt aus Google Kalender und wird dort bearbeitet.', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
          ),
      ]),
    );
  });
}

/* ── Kennzahlen ──────────────────────────────────────────────────────── */

class _Kpis extends StatelessWidget {
  final Map<String, dynamic> d;
  final Terminology term;
  const _Kpis({required this.d, required this.term});

  @override
  Widget build(BuildContext context) {
    final change = Fmt.num0(d['month_change']);
    final cols = MediaQuery.sizeOf(context).width >= 700 ? 4 : 2;
    final tiles = [
      TpStat(
        label: 'Umsatz diesen Monat',
        value: Fmt.euro(d['revenue_month'], round: true),
        icon: Icons.trending_up_rounded,
        color: AppTheme.success,
        hint: change == 0 ? null : '${change > 0 ? '+' : ''}${change.toStringAsFixed(0)} % zum Vormonat',
        onTap: () => context.go('/rechnungen'),
      ),
      TpStat(
        label: 'Offene Rechnungen',
        value: Fmt.euro(d['open_amount'], round: true),
        icon: Icons.hourglass_bottom_rounded,
        color: AppTheme.warning,
        hint: '${Fmt.int0(d['open_invoices'])} Stück',
        onTap: () => context.go('/rechnungen'),
      ),
      TpStat(
        label: term.patientPlural,
        value: '${Fmt.int0(d['patients_total'])}',
        icon: Icons.pets_rounded,
        color: AppTheme.primary,
        hint: Fmt.int0(d['patients_new']) > 0 ? '+${Fmt.int0(d['patients_new'])} in 30 Tagen' : null,
        onTap: () => context.go('/patienten'),
      ),
      TpStat(
        label: 'Kommende Termine',
        value: '${Fmt.int0(d['upcoming_apts'])}',
        icon: Icons.event_rounded,
        color: AppTheme.tertiary,
        onTap: () => context.go('/kalender'),
      ),
    ];
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16),
      child: GridView.count(
        crossAxisCount: cols,
        shrinkWrap: true,
        physics: const NeverScrollableScrollPhysics(),
        crossAxisSpacing: 10,
        mainAxisSpacing: 10,
        childAspectRatio: 1.32,
        children: tiles,
      ),
    );
  }
}

class _RevenueChart extends StatelessWidget {
  final Map<String, dynamic> d;
  const _RevenueChart({required this.d});

  @override
  Widget build(BuildContext context) {
    final rows = ((d['monthly_revenue'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
    if (rows.length < 2) return const SizedBox.shrink();
    final cs = Theme.of(context).colorScheme;
    final maxY = rows.map((r) => Fmt.num0(r['revenue'])).fold<double>(0, (a, b) => a > b ? a : b);
    return TpCard(
      margin: const EdgeInsets.fromLTRB(16, 12, 16, 0),
      padding: const EdgeInsets.fromLTRB(16, 16, 16, 10),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        const Text('Bezahlter Umsatz · 6 Monate', style: TextStyle(fontWeight: FontWeight.w700)),
        const SizedBox(height: 14),
        SizedBox(
          height: 150,
          child: BarChart(BarChartData(
            maxY: maxY <= 0 ? 1 : maxY * 1.15,
            gridData: const FlGridData(show: false),
            borderData: FlBorderData(show: false),
            titlesData: FlTitlesData(
              leftTitles: const AxisTitles(sideTitles: SideTitles(showTitles: false)),
              rightTitles: const AxisTitles(sideTitles: SideTitles(showTitles: false)),
              topTitles: const AxisTitles(sideTitles: SideTitles(showTitles: false)),
              bottomTitles: AxisTitles(
                sideTitles: SideTitles(
                  showTitles: true,
                  reservedSize: 22,
                  getTitlesWidget: (v, _) {
                    final i = v.toInt();
                    if (i < 0 || i >= rows.length) return const SizedBox.shrink();
                    return Padding(
                      padding: const EdgeInsets.only(top: 6),
                      child: Text('${rows[i]['month']}', style: TextStyle(fontSize: 11, color: cs.onSurfaceVariant)),
                    );
                  },
                ),
              ),
            ),
            barTouchData: BarTouchData(
              touchTooltipData: BarTouchTooltipData(
                getTooltipColor: (_) => cs.inverseSurface,
                getTooltipItem: (g, _, r, __) => BarTooltipItem(Fmt.euro(r.toY, round: true), TextStyle(color: cs.onInverseSurface, fontWeight: FontWeight.w700)),
              ),
            ),
            barGroups: [
              for (var i = 0; i < rows.length; i++)
                BarChartGroupData(x: i, barRods: [
                  BarChartRodData(
                    toY: Fmt.num0(rows[i]['revenue']),
                    width: 22,
                    borderRadius: BorderRadius.circular(7),
                    gradient: i == rows.length - 1
                        ? AppTheme.brandGradient
                        : LinearGradient(colors: [cs.primary.withValues(alpha: 0.25), cs.primary.withValues(alpha: 0.4)], begin: Alignment.bottomCenter, end: Alignment.topCenter),
                  ),
                ]),
            ],
          )),
        ),
      ]),
    );
  }
}
