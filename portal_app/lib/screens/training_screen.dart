import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import 'course_booking_screen.dart';
import 'dog_packages_screen.dart';
import '../ui/kit.dart';
import 'dog_consents_screen.dart';

/// Hundeschule: Kurse, Hausaufgaben (abhaken mit Rückmeldung), Trainingspläne, Karten.
/// Nur bei Hundeschulen erreichbar.
class TrainingScreen extends StatelessWidget {
  const TrainingScreen({super.key});

  static String s(dynamic v) {
    final t = '${v ?? ''}'.trim();
    return t == 'null' ? '' : t;
  }

  static int n(dynamic v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}') ?? 0;

  @override
  Widget build(BuildContext context) {
    final d = context.watch<PortalData>();
    final open = d.dsHomework.where((h) => s(h['status']) == 'open').toList();
    final done = d.dsHomework.where((h) => s(h['status']) != 'open').toList();

    return Scaffold(
      appBar: AppBar(title: const Text('Training & Kurse')),
      body: RefreshIndicator(
        onRefresh: d.reloadDogschool,
        child: !d.hasDogschool
            ? ListView(children: const [
                EmptyState(
                  icon: Icons.pets_rounded,
                  title: 'Noch nichts da',
                  text: 'Sobald Sie in einem Kurs sind oder einen Trainingsplan haben, sehen Sie alles hier.',
                ),
              ])
            : ListView(padding: const EdgeInsets.only(bottom: 60), children: [
                NextSessionCard(next: d.dsNext, hasCourses: d.dsCourses.isNotEmpty),
                if (d.dsConsentsMissing > 0) ConsentsHint(count: d.dsConsentsMissing),
                DsStatsRow(stats: d.dsStats),
                SectionTitle('Hausaufgaben${open.isEmpty ? '' : ' · ${open.length} offen'}'),
                if (open.isEmpty && done.isEmpty)
                  const _Note('Gerade gibt es keine Hausaufgaben. 🎉')
                else ...[
                  for (final h in open) _HomeworkCard(h: h),
                  for (final h in done.take(10)) _HomeworkCard(h: h),
                ],
                if (d.dsPlans.isNotEmpty) ...[
                  const SectionTitle('Trainingspläne'),
                  for (final p in d.dsPlans) _PlanCard(p: p),
                ],
                SectionTitle('Kurse${d.dsCourses.isEmpty ? '' : ' · ${d.dsCourses.length}'}'),
                if (d.dsCourses.isEmpty && d.dsWaitlist.isEmpty)
                  const _Note('Sie sind noch in keinem Kurs. Unten finden Sie alle freien Kurse.')
                else ...[
                  for (final c in d.dsCourses) _CourseCard(c: c),
                  for (final w in d.dsWaitlist) _WaitCard(w: w),
                ],
                Padding(
                  padding: const EdgeInsets.fromLTRB(20, 6, 20, 0),
                  child: OutlinedButton.icon(
                    onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const CourseCatalogScreen())),
                    icon: const Icon(Icons.add_rounded),
                    label: const Text('Weiteren Kurs buchen'),
                  ),
                ),
                const SectionTitle('Karten & Pakete'),
                if (d.dsPackages.isEmpty) const _Note('Sie haben noch keine Mehrfachkarte.'),
                for (final b in d.dsPackages) _PackageCard(b: b),
                Padding(
                  padding: const EdgeInsets.fromLTRB(20, 6, 20, 0),
                  child: OutlinedButton.icon(
                    onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const DogPackagesScreen())),
                    icon: const Icon(Icons.confirmation_number_outlined),
                    label: const Text('Karte kaufen'),
                  ),
                ),
              ]),
      ),
    );
  }
}

/* ── Bausteine (auch für die Startseite) ─────────────────────────── */

class _Note extends StatelessWidget {
  final String text;
  const _Note(this.text);
  @override
  Widget build(BuildContext context) => PCard(
        child: Text(text, style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, height: 1.4)),
      );
}

/// Nächster Kurstermin als Hervorhebung.
class NextSessionCard extends StatelessWidget {
  final Map<String, dynamic>? next;
  final bool hasCourses;
  const NextSessionCard({super.key, required this.next, required this.hasCourses});

  @override
  Widget build(BuildContext context) {
    final at = Fmt.parse(next?['at']);
    if (next == null || at == null) {
      return PCard(
        child: Row(children: [
          const IconBadge(Icons.event_available_rounded, color: AppTheme.violet),
          const SizedBox(width: 14),
          Expanded(
            child: Text(hasCourses ? 'Gerade ist kein Kurstermin geplant.' : 'Noch kein Kurs gebucht.',
                style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontWeight: FontWeight.w600)),
          ),
        ]),
      );
    }
    final hasTime = !(at.hour == 0 && at.minute == 0);
    final loc = TrainingScreen.s(next!['location']);
    final dog = TrainingScreen.s(next!['patient']);
    return PCard(
      gradient: const LinearGradient(colors: [Color(0xFF8B5CF0), Color(0xFF6D3FD8)], begin: Alignment.topLeft, end: Alignment.bottomRight),
      child: Row(children: [
        Container(
          width: 64,
          padding: const EdgeInsets.symmetric(vertical: 10),
          decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.18), borderRadius: BorderRadius.circular(18)),
          child: Column(children: [
            Text('${at.day}', style: AppTheme.serif(26, color: Colors.white, weight: FontWeight.w700)),
            Text(Fmt.monthShort(at),
                style: const TextStyle(color: Colors.white, fontSize: 11, fontWeight: FontWeight.w800, letterSpacing: 1)),
          ]),
        ),
        const SizedBox(width: 16),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('NÄCHSTER KURSTERMIN',
                style: TextStyle(
                    color: Colors.white.withValues(alpha: 0.85), fontSize: 10.5, fontWeight: FontWeight.w800, letterSpacing: 1.2)),
            const SizedBox(height: 4),
            Text(TrainingScreen.s(next!['course']), style: AppTheme.serif(19, color: Colors.white, weight: FontWeight.w700)),
            const SizedBox(height: 4),
            Text(
              [
                '${Fmt.relDay(at)}${hasTime ? ' · ${Fmt.time(at)} Uhr' : ''}',
                if (loc.isNotEmpty) loc,
                if (dog.isNotEmpty) 'mit $dog',
              ].join(' · '),
              style: TextStyle(color: Colors.white.withValues(alpha: 0.92), fontSize: 13, fontWeight: FontWeight.w600),
            ),
          ]),
        ),
      ]),
    );
  }
}

/// Hinweis auf fehlende Einwilligungen.
class ConsentsHint extends StatelessWidget {
  final int count;
  const ConsentsHint({super.key, required this.count});
  @override
  Widget build(BuildContext context) => PCard(
        color: AppTheme.warning.withValues(alpha: 0.12),
        shadow: false,
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const DogConsentsScreen())),
        child: Row(children: [
          const IconBadge(Icons.draw_rounded, color: AppTheme.warning, size: 42),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(count == 1 ? '1 Dokument wartet auf Ihre Zustimmung' : '$count Dokumente warten auf Ihre Zustimmung',
                  style: const TextStyle(fontWeight: FontWeight.w800)),
              Text('Jetzt bequem in der App erledigen',
                  style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 12.5)),
            ]),
          ),
          const Icon(Icons.chevron_right_rounded),
        ]),
      );
}

/// Kennzahlen: Kurse, Anwesenheit, Hausaufgaben, Guthaben.
class DsStatsRow extends StatelessWidget {
  final Map<String, dynamic> stats;
  const DsStatsRow({super.key, required this.stats});
  @override
  Widget build(BuildContext context) {
    final rate = stats['attendance_rate'];
    final items = [
      ('Kurse', '${TrainingScreen.n(stats['courses_active'])}', 'laufen', AppTheme.violet),
      (
        'Anwesend',
        rate == null ? '–' : '${TrainingScreen.n(rate)} %',
        '${TrainingScreen.n(stats['attended'])} von ${TrainingScreen.n(stats['marked'])}',
        AppTheme.success
      ),
      ('Aufgaben', '${TrainingScreen.n(stats['homework_open'])}', 'offen', AppTheme.mint),
      ('Guthaben', '${TrainingScreen.n(stats['units_left'])}', 'Einheiten', AppTheme.warning),
    ];
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 14),
      child: Row(children: [
        for (final (t, v, h, c) in items)
          Expanded(
            child: PCard(
              margin: const EdgeInsets.all(6),
              padding: const EdgeInsets.symmetric(vertical: 14, horizontal: 8),
              child: Column(children: [
                Text(v, maxLines: 1, style: AppTheme.serif(21, color: c, weight: FontWeight.w700)),
                const SizedBox(height: 2),
                Text(t,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w800, color: cs.onSurface)),
                Text(h, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 10.5, color: cs.onSurfaceVariant)),
              ]),
            ),
          ),
      ]),
    );
  }
}

class _Bar extends StatelessWidget {
  final double value;
  final Color color;
  const _Bar({required this.value, required this.color});
  @override
  Widget build(BuildContext context) => ClipRRect(
        borderRadius: BorderRadius.circular(99),
        child: LinearProgressIndicator(
          value: value.clamp(0, 1),
          minHeight: 7,
          color: color,
          backgroundColor: Theme.of(context).colorScheme.surfaceContainerHighest,
        ),
      );
}

/* ── Hausaufgaben ─────────────────────────────────────────────── */

class _HomeworkCard extends StatelessWidget {
  final Map<String, dynamic> h;
  const _HomeworkCard({required this.h});

  Future<void> _done(BuildContext context) async {
    final ctrl = TextEditingController();
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (ctx) => Padding(
        padding: EdgeInsets.fromLTRB(24, 0, 24, 24 + MediaQuery.viewInsetsOf(ctx).bottom),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text('Geschafft? 🐾', style: AppTheme.serif(24)),
          const SizedBox(height: 4),
          Text(TrainingScreen.s(h['title']),
              style: TextStyle(color: Theme.of(ctx).colorScheme.onSurfaceVariant, fontWeight: FontWeight.w600)),
          const SizedBox(height: 16),
          TextField(
            controller: ctrl,
            maxLength: 1000,
            minLines: 2,
            maxLines: 4,
            decoration:
                const InputDecoration(labelText: 'Wie lief es? (optional)', hintText: 'z. B. klappt schon gut, bei Ablenkung noch schwer'),
          ),
          const SizedBox(height: 8),
          SunsetButton(label: 'Als erledigt markieren', icon: Icons.check_rounded, onPressed: () => Navigator.pop(ctx, true)),
        ]),
      ),
    );
    if (ok != true || !context.mounted) return;
    try {
      await context.read<PortalData>().setDogHomework(TrainingScreen.n(h['id']), done: true, feedback: ctrl.text);
      if (context.mounted) toast(context, 'Super – als erledigt markiert!');
    } catch (e) {
      if (context.mounted) toast(context, 'Das hat nicht geklappt. Bitte erneut versuchen.', error: true);
    }
  }

  Future<void> _reopen(BuildContext context) async {
    try {
      await context.read<PortalData>().setDogHomework(TrainingScreen.n(h['id']), done: false);
    } catch (e) {
      if (context.mounted) toast(context, 'Das hat nicht geklappt. Bitte erneut versuchen.', error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final isOpen = TrainingScreen.s(h['status']) == 'open';
    final due = Fmt.parse(h['due_date']);
    final late = h['late'] == true;
    final how = TrainingScreen.s(h['description']).isNotEmpty ? TrainingScreen.s(h['description']) : TrainingScreen.s(h['instructions']);
    final video = TrainingScreen.s(h['video_url']);
    final feedback = TrainingScreen.s(h['owner_feedback']);
    final doneAt = Fmt.parse(h['completed_at']);

    return PCard(
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          GestureDetector(
            onTap: () => isOpen ? _done(context) : _reopen(context),
            child: AnimatedContainer(
              duration: const Duration(milliseconds: 200),
              width: 30,
              height: 30,
              margin: const EdgeInsets.only(top: 2),
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                color: isOpen ? Colors.transparent : AppTheme.success,
                border: Border.all(color: isOpen ? cs.outline : AppTheme.success, width: 2),
              ),
              child: isOpen ? null : const Icon(Icons.check_rounded, color: Colors.white, size: 18),
            ),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(TrainingScreen.s(h['title']),
                  style: TextStyle(
                    fontWeight: FontWeight.w800,
                    fontSize: 15,
                    decoration: isOpen ? null : TextDecoration.lineThrough,
                    color: isOpen ? cs.onSurface : cs.onSurfaceVariant,
                  )),
              const SizedBox(height: 3),
              Text(
                [
                  TrainingScreen.s(h['patient_name']),
                  if (isOpen && due != null) 'bis ${Fmt.date(due)}',
                  if (!isOpen)
                    TrainingScreen.s(h['status']) == 'skipped'
                        ? 'übersprungen'
                        : 'erledigt${doneAt != null ? ' am ${Fmt.date(doneAt)}' : ''}',
                ].where((e) => e.isNotEmpty).join(' · '),
                style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5),
              ),
              if (isOpen && late) ...[
                const SizedBox(height: 6),
                const Pill('überfällig', color: AppTheme.danger, icon: Icons.schedule_rounded),
              ],
            ]),
          ),
        ]),
        if (isOpen && (how.isNotEmpty || video.isNotEmpty))
          Theme(
            data: Theme.of(context).copyWith(dividerColor: Colors.transparent),
            child: ExpansionTile(
              tilePadding: const EdgeInsets.only(left: 44),
              childrenPadding: const EdgeInsets.only(left: 44, bottom: 6),
              expandedAlignment: Alignment.centerLeft,
              dense: true,
              title: Text("So geht's", style: TextStyle(color: cs.primary, fontWeight: FontWeight.w800, fontSize: 13)),
              children: [
                if (how.isNotEmpty) Text(how, style: const TextStyle(height: 1.45)),
                if (video.isNotEmpty)
                  TextButton.icon(
                    onPressed: () => launchUrl(Uri.parse(video), mode: LaunchMode.externalApplication),
                    icon: const Icon(Icons.play_circle_rounded),
                    label: const Text('Video ansehen'),
                  ),
              ],
            ),
          ),
        if (!isOpen && feedback.isNotEmpty)
          Container(
            margin: const EdgeInsets.only(top: 10, left: 44),
            padding: const EdgeInsets.all(10),
            decoration: BoxDecoration(color: AppTheme.violet.withValues(alpha: 0.1), borderRadius: BorderRadius.circular(12)),
            child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
              const Icon(Icons.chat_bubble_outline_rounded, size: 15, color: AppTheme.violet),
              const SizedBox(width: 6),
              Expanded(child: Text(feedback, style: const TextStyle(fontSize: 13))),
            ]),
          ),
        if (isOpen)
          Padding(
            padding: const EdgeInsets.only(top: 10, left: 44),
            child: FilledButton.tonalIcon(
              onPressed: () => _done(context),
              icon: const Icon(Icons.check_rounded, size: 18),
              label: const Text('Erledigt'),
            ),
          ),
      ]),
    );
  }
}

/* ── Trainingspläne ───────────────────────────────────────────── */

class _PlanCard extends StatelessWidget {
  final Map<String, dynamic> p;
  const _PlanCard({required this.p});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final pct = TrainingScreen.n(p['pct']);
    final weeks = asMaps(p['weeks']);
    final active = TrainingScreen.s(p['status']) == 'active';
    return PCard(
      padding: const EdgeInsets.fromLTRB(18, 16, 18, 8),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          const IconBadge(Icons.flag_rounded, color: AppTheme.violet, size: 42),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(TrainingScreen.s(p['plan_name']).isEmpty ? 'Trainingsplan' : TrainingScreen.s(p['plan_name']),
                  style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15.5)),
              Text(
                '${TrainingScreen.s(p['patient_name'])} · ${TrainingScreen.n(p['mastered'])} von ${TrainingScreen.n(p['total_exercises'])} Übungen sitzen',
                style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5),
              ),
            ]),
          ),
          Pill(active ? 'aktiv' : (TrainingScreen.s(p['status']) == 'completed' ? 'abgeschlossen' : TrainingScreen.s(p['status'])),
              color: active ? AppTheme.success : cs.onSurfaceVariant),
        ]),
        const SizedBox(height: 12),
        Row(children: [
          Expanded(child: _Bar(value: pct / 100, color: AppTheme.violet)),
          const SizedBox(width: 10),
          Text('$pct %', style: const TextStyle(fontWeight: FontWeight.w800)),
        ]),
        if (weeks.isNotEmpty)
          Theme(
            data: Theme.of(context).copyWith(dividerColor: Colors.transparent),
            child: ExpansionTile(
              tilePadding: EdgeInsets.zero,
              title: Text('Übungen ansehen', style: TextStyle(color: cs.primary, fontWeight: FontWeight.w800, fontSize: 13.5)),
              children: [
                for (final w in weeks) ...[
                  Align(
                    alignment: Alignment.centerLeft,
                    child: Padding(
                      padding: const EdgeInsets.only(top: 8, bottom: 4),
                      child: Text(TrainingScreen.n(w['week']) > 0 ? 'WOCHE ${TrainingScreen.n(w['week'])}' : 'ÜBUNGEN',
                          style: TextStyle(fontSize: 11, fontWeight: FontWeight.w800, letterSpacing: 1.1, color: cs.onSurfaceVariant)),
                    ),
                  ),
                  for (final e in asMaps(w['exercises'])) _ExerciseRow(e: e),
                ],
              ],
            ),
          ),
      ]),
    );
  }
}

class _ExerciseRow extends StatelessWidget {
  final Map<String, dynamic> e;
  const _ExerciseRow({required this.e});

  void _show(BuildContext context) {
    final how = TrainingScreen.s(e['instructions']).isNotEmpty ? TrainingScreen.s(e['instructions']) : TrainingScreen.s(e['description']);
    final note = TrainingScreen.s(e['notes']);
    final video = TrainingScreen.s(e['video_url']);
    showModalBottomSheet(
      context: context,
      showDragHandle: true,
      isScrollControlled: true,
      builder: (ctx) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(24, 0, 24, 24),
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(TrainingScreen.s(e['name']), style: AppTheme.serif(24)),
            const SizedBox(height: 12),
            if (how.isNotEmpty) Text(how, style: const TextStyle(height: 1.5, fontSize: 15)),
            if (note.isNotEmpty) ...[
              const SizedBox(height: 12),
              Text('Hinweis: $note', style: const TextStyle(height: 1.45)),
            ],
            if (video.isNotEmpty)
              TextButton.icon(
                onPressed: () => launchUrl(Uri.parse(video), mode: LaunchMode.externalApplication),
                icon: const Icon(Icons.play_circle_rounded),
                label: const Text('Video ansehen'),
              ),
            if (how.isEmpty && note.isEmpty && video.isEmpty)
              Text('Ihre Trainerin bzw. Ihr Trainer zeigt Ihnen diese Übung in der Stunde.',
                  style: TextStyle(color: Theme.of(ctx).colorScheme.onSurfaceVariant)),
          ]),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final m = e['mastery'] == null ? null : TrainingScreen.n(e['mastery']);
    final sits = m != null && m >= 3;
    final meta = [
      if (TrainingScreen.n(e['target_repetitions']) > 0) '${TrainingScreen.n(e['target_repetitions'])}× wiederholen',
      if (TrainingScreen.n(e['target_duration_minutes']) > 0) '${TrainingScreen.n(e['target_duration_minutes'])} Min.',
      if (m != null) 'Stand $m/5',
    ].join(' · ');
    return InkWell(
      borderRadius: BorderRadius.circular(12),
      onTap: () => _show(context),
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 7),
        child: Row(children: [
          Container(
            width: 24,
            height: 24,
            alignment: Alignment.center,
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              color: sits ? AppTheme.success.withValues(alpha: 0.18) : cs.surfaceContainerHighest,
            ),
            child: sits
                ? const Icon(Icons.check_rounded, size: 15, color: AppTheme.success)
                : Icon(Icons.pets_rounded, size: 12, color: cs.onSurfaceVariant),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(TrainingScreen.s(e['name']), style: const TextStyle(fontWeight: FontWeight.w700)),
              if (meta.isNotEmpty) Text(meta, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12)),
            ]),
          ),
          Icon(Icons.chevron_right_rounded, color: cs.onSurfaceVariant, size: 20),
        ]),
      ),
    );
  }
}

/* ── Kurse, Warteliste, Karten ───────────────────────────────── */

class _CourseCard extends StatelessWidget {
  final Map<String, dynamic> c;
  const _CourseCard({required this.c});
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final next = Fmt.parse(c['next_session']);
    final rate = c['rate'] == null ? null : TrainingScreen.n(c['rate']);
    final marked = TrainingScreen.n(c['marked']);
    final status = TrainingScreen.s(c['status']);
    final loc = TrainingScreen.s(c['location']);
    return PCard(
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          const IconBadge(Icons.school_rounded, color: AppTheme.violet, size: 42),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(TrainingScreen.s(c['course_name']), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15.5)),
              Text(
                [
                  if (TrainingScreen.s(c['patient_name']).isNotEmpty) 'mit ${TrainingScreen.s(c['patient_name'])}',
                  if (loc.isNotEmpty) loc,
                ].join(' · '),
                style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5),
              ),
            ]),
          ),
          Pill(status == 'active' ? 'läuft' : (status == 'completed' ? 'abgeschlossen' : status),
              color: status == 'active' ? AppTheme.success : cs.onSurfaceVariant),
        ]),
        if (next != null) ...[
          const SizedBox(height: 10),
          Row(children: [
            Icon(Icons.event_rounded, size: 16, color: cs.primary),
            const SizedBox(width: 6),
            Expanded(
              child: Text('Nächster Termin: ${Fmt.relDay(next)}${next.hour == 0 && next.minute == 0 ? '' : ' · ${Fmt.time(next)} Uhr'}',
                  style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13)),
            ),
          ]),
        ],
        if (rate != null && marked > 0) ...[
          const SizedBox(height: 10),
          Row(children: [
            Expanded(
              child: _Bar(value: rate / 100, color: rate >= 80 ? AppTheme.success : (rate >= 50 ? AppTheme.warning : AppTheme.danger)),
            ),
            const SizedBox(width: 10),
            Flexible(
              child: Text('${TrainingScreen.n(c['attended'])} von $marked da',
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(fontSize: 12.5, color: cs.onSurfaceVariant, fontWeight: FontWeight.w700)),
            ),
          ]),
        ],
      ]),
    );
  }
}

class _WaitCard extends StatelessWidget {
  final Map<String, dynamic> w;
  const _WaitCard({required this.w});
  @override
  Widget build(BuildContext context) {
    final offered = TrainingScreen.s(w['status']) == 'offered';
    final pos = TrainingScreen.n(w['position']);
    return PCard(
      child: Row(children: [
        const IconBadge(Icons.hourglass_top_rounded, color: AppTheme.warning, size: 42),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(TrainingScreen.s(w['course_name']), style: const TextStyle(fontWeight: FontWeight.w800)),
            Text(offered ? 'Ein Platz ist frei – melden Sie sich gern!' : 'Sie stehen auf der Warteliste',
                style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 12.5)),
          ]),
        ),
        Pill(offered ? 'Platz frei' : (pos > 0 ? 'Platz $pos' : 'Warteliste'), color: AppTheme.warning),
        if (TrainingScreen.n(w['id']) > 0)
          IconButton(
            tooltip: 'Warteliste verlassen',
            icon: const Icon(Icons.close_rounded),
            onPressed: () => _leave(context),
          ),
      ]),
    );
  }

  Future<void> _leave(BuildContext context) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Warteliste verlassen?'),
        content: Text('Sie werden von der Warteliste für „${TrainingScreen.s(w['course_name'])}“ genommen.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Abbrechen')),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: const Text('Verlassen')),
        ],
      ),
    );
    if (ok != true || !context.mounted) return;
    final data = context.read<PortalData>();
    try {
      await data.api.leaveDogWaitlist(TrainingScreen.n(w['id']));
      if (context.mounted) toast(context, 'Sie stehen nicht mehr auf der Warteliste.');
      await data.reloadDogschool();
    } catch (e) {
      if (context.mounted) toast(context, ErrorState.friendly(e), error: true);
    }
  }
}

class _PackageCard extends StatelessWidget {
  final Map<String, dynamic> b;
  const _PackageCard({required this.b});
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final total = TrainingScreen.n(b['units_total']);
    final left = TrainingScreen.n(b['left']);
    final exp = Fmt.parse(b['expires_at']);
    final status = TrainingScreen.s(b['status']);
    final dog = TrainingScreen.s(b['patient_name']);
    return PCard(
      child: Row(children: [
        ProgressRing(
          value: total == 0 ? 0 : left / total,
          size: 54,
          child: Text('$left', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
        ),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(TrainingScreen.s(b['package_name']).isEmpty ? 'Karte' : TrainingScreen.s(b['package_name']),
                style: const TextStyle(fontWeight: FontWeight.w800)),
            Text(
              [
                '$left von $total Einheiten übrig',
                dog.isNotEmpty ? 'für $dog' : 'für alle Hunde',
                if (exp != null) 'bis ${Fmt.date(exp)}',
              ].join(' · '),
              style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5),
            ),
          ]),
        ),
        if (status != 'active')
          Pill(status == 'used_up' ? 'aufgebraucht' : (status == 'expired' ? 'abgelaufen' : status), color: cs.onSurfaceVariant)
        else if (b['expiring'] == true)
          const Pill('läuft bald ab', color: AppTheme.warning),
      ]),
    );
  }
}
