import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import '../ui/kit.dart';

String _s(dynamic v) {
  final t = '${v ?? ''}'.trim();
  return t == 'null' ? '' : t;
}

int _n(dynamic v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}') ?? 0;

String _price(dynamic cents) => Fmt.euro(_n(cents) / 100);

/// „Mi, 23.12. · 18:00 Uhr“
String _when(dynamic date, [dynamic time]) {
  final d = Fmt.parse(date);
  if (d == null) return '';
  final t = _s(time);
  return '${Fmt.weekdayShort(d)}, ${Fmt.date(d)}${t.length >= 5 ? ' · ${t.substring(0, 5)} Uhr' : ''}';
}

/// Kurskatalog der Hundeschule: freie Plätze sehen und Hunde direkt anmelden.
class CourseCatalogScreen extends StatefulWidget {
  const CourseCatalogScreen({super.key});
  @override
  State<CourseCatalogScreen> createState() => _CourseCatalogScreenState();
}

class _CourseCatalogScreenState extends State<CourseCatalogScreen> {
  late Future<List<Map<String, dynamic>>> _future = apiOf(context).getDogCourses();

  void _reload() {
    final f = apiOf(context).getDogCourses();
    setState(() {
      _future = f;
    });
  }

  Future<void> _open(Map<String, dynamic> c) async {
    final changed = await Navigator.of(context).push<bool>(
      MaterialPageRoute(builder: (_) => CourseDetailScreen(courseId: _n(c['id']), title: _s(c['name']))),
    );
    if (changed == true && mounted) _reload();
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: const Text('Kurs buchen')),
      body: RefreshIndicator(
        onRefresh: () async {
          _reload();
          await _future.catchError((_) => <Map<String, dynamic>>[]);
        },
        child: FutureBuilder<List<Map<String, dynamic>>>(
          future: _future,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return const SkeletonList(count: 3, height: 130);
            if (snap.hasError) return ListView(children: [ErrorState(message: ErrorState.friendly(snap.error!), onRetry: _reload)]);
            final items = snap.data ?? const [];
            return ListView(padding: const EdgeInsets.only(top: 4, bottom: 40), children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(24, 4, 24, 8),
                child: Text(
                  'Alle aktuellen Kurse. Ist ein Kurs voll, kommen Sie auf die Warteliste.',
                  style: TextStyle(color: cs.onSurfaceVariant, height: 1.45),
                ),
              ),
              if (items.isEmpty)
                const EmptyState(
                  icon: Icons.school_rounded,
                  title: 'Gerade keine Kurse',
                  text: 'Im Moment sind keine Kurse buchbar. Schauen Sie bald wieder vorbei.',
                )
              else
                for (final c in items) CourseTile(c: c, onTap: () => _open(c)),
            ]);
          },
        ),
      ),
    );
  }
}

/// Kurs-Kachel im Katalog.
class CourseTile extends StatelessWidget {
  final Map<String, dynamic> c;
  final VoidCallback onTap;
  const CourseTile({super.key, required this.c, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final full = c['is_full'] == true;
    final free = c['free_spots'];
    final mine = (c['enrolled_dog_ids'] is List ? (c['enrolled_dog_ids'] as List).length : 0);
    final waiting = (c['waitlist_dog_ids'] is List ? (c['waitlist_dog_ids'] as List).length : 0);
    final next = _when(c['next_date'] ?? c['start_date'], c['start_time']);
    final level = _s(c['level']);
    final location = _s(c['location']);
    final (label, color) = mine > 0
        ? ('Angemeldet', AppTheme.success)
        : waiting > 0
            ? ('Warteliste', AppTheme.warning)
            : full
                ? ('Ausgebucht', AppTheme.danger)
                : (free == null ? 'Plätze frei' : '$free ${_n(free) == 1 ? 'Platz' : 'Plätze'} frei', AppTheme.success);

    return PCard(
      onTap: onTap,
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        IconBadge(Icons.school_rounded, color: full ? AppTheme.warning : AppTheme.violet, size: 44),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(_s(c['name']), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15.5)),
            if (next.isNotEmpty || location.isNotEmpty)
              Padding(
                padding: const EdgeInsets.only(top: 4),
                child: Text(
                  [if (next.isNotEmpty) next, if (location.isNotEmpty) location].join(' · '),
                  style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13),
                ),
              ),
            const SizedBox(height: 8),
            Wrap(spacing: 6, runSpacing: 6, children: [
              Pill(label, color: color),
              if (_n(c['price_cents']) > 0) Pill(_price(c['price_cents']), color: AppTheme.violet),
              if (level.isNotEmpty) Pill(level, color: cs.onSurfaceVariant),
            ]),
          ]),
        ),
        Icon(Icons.chevron_right_rounded, color: cs.onSurfaceVariant),
      ]),
    );
  }
}

/// Kurs im Detail: Termine, freie Plätze und Anmeldung je Hund.
class CourseDetailScreen extends StatefulWidget {
  final int courseId;
  final String title;
  const CourseDetailScreen({super.key, required this.courseId, this.title = 'Kurs'});
  @override
  State<CourseDetailScreen> createState() => _CourseDetailScreenState();
}

class _CourseDetailScreenState extends State<CourseDetailScreen> {
  late Future<Map<String, dynamic>> _future = apiOf(context).getDogCourse(widget.courseId);
  int? _dog;
  bool _busy = false;
  bool _changed = false;

  void _reload() {
    final f = apiOf(context).getDogCourse(widget.courseId);
    setState(() {
      _future = f;
    });
  }

  Future<void> _book(Map<String, dynamic> c, Map<String, dynamic> dog) async {
    final full = c['is_full'] == true;
    final price = _n(c['price_cents']);
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(full ? 'Auf die Warteliste?' : 'Verbindlich anmelden?'),
        content: Text(full
            ? '${_s(dog['name'])} kommt auf die Warteliste für „${_s(c['name'])}“. Wir melden uns, sobald ein Platz frei wird.'
            : '${_s(dog['name'])} wird für „${_s(c['name'])}“ angemeldet.'
                '${price > 0 ? ' Sie erhalten danach eine Rechnung über ${_price(price)}.' : ''}'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Abbrechen')),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text(full ? 'Warteliste' : 'Anmelden')),
        ],
      ),
    );
    if (ok != true || !mounted) return;
    setState(() => _busy = true);
    try {
      final data = context.read<PortalData>();
      final msg = await apiOf(context).bookDogCourse(widget.courseId, _n(dog['id']));
      _changed = true;
      if (!mounted) return;
      toast(context, msg);
      setState(() {
        _busy = false;
        _dog = null;
      });
      _reload();
      data.reloadDogschool();
    } catch (e) {
      if (!mounted) return;
      setState(() => _busy = false);
      toast(context, ErrorState.friendly(e), error: true);
      _reload();
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) Navigator.of(context).pop(_changed);
      },
      child: Scaffold(
        appBar: AppBar(title: Text(widget.title)),
        body: FutureBuilder<Map<String, dynamic>>(
          future: _future,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done && !snap.hasData) return const SkeletonList(count: 3, height: 120);
            if (snap.hasError) return ListView(children: [ErrorState(message: ErrorState.friendly(snap.error!), onRetry: _reload)]);
            final c = snap.data ?? const <String, dynamic>{};
            final dogs = asMaps(c['dogs']);
            final freeDogs = dogs.where((d) => _s(d['status']) == 'free').toList();
            if (freeDogs.length == 1) _dog = _n(freeDogs.first['id']);
            final selected = freeDogs.where((d) => _n(d['id']) == _dog).firstOrNull;
            final full = c['is_full'] == true;
            final sessions = asMaps(c['sessions']);
            final desc = _s(c['description']);
            final max = _n(c['max_participants']);

            final facts = <(IconData, String, String)>[
              if (_s(c['start_date']).isNotEmpty) (Icons.event_rounded, 'Start', _when(c['start_date'], c['start_time'])),
              if (_n(c['duration_minutes']) > 0) (Icons.timer_outlined, 'Dauer', '${_n(c['duration_minutes'])} Min. je Termin'),
              if (_s(c['location']).isNotEmpty) (Icons.place_outlined, 'Ort', _s(c['location'])),
              if (_n(c['num_sessions']) > 0)
                (Icons.repeat_rounded, 'Umfang', '${_n(c['num_sessions'])} ${_n(c['num_sessions']) == 1 ? 'Termin' : 'Termine'}'),
              if (_n(c['price_cents']) > 0) (Icons.euro_rounded, 'Preis', _price(c['price_cents'])),
              (
                Icons.groups_rounded,
                'Plätze',
                max > 0 ? (full ? 'ausgebucht – Warteliste' : '${_n(c['free_spots'])} von $max frei') : 'frei',
              ),
            ];

            return ListView(padding: const EdgeInsets.only(bottom: 40), children: [
              PCard(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  for (final f in facts)
                    Padding(
                      padding: const EdgeInsets.symmetric(vertical: 5),
                      child: Row(children: [
                        Icon(f.$1, size: 19, color: cs.primary),
                        const SizedBox(width: 10),
                        SizedBox(width: 66, child: Text(f.$2, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13))),
                        Expanded(child: Text(f.$3, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 14))),
                      ]),
                    ),
                  if (desc.isNotEmpty) ...[
                    const SizedBox(height: 10),
                    Text(desc, style: const TextStyle(height: 1.5, fontSize: 14)),
                  ],
                ]),
              ),
              SectionTitle(full ? 'Warteliste' : 'Anmelden'),
              PCard(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  if (dogs.isEmpty)
                    Text('Für Ihr Konto ist noch kein Hund hinterlegt. Bitte melden Sie sich bei uns.',
                        style: TextStyle(color: cs.onSurfaceVariant))
                  else ...[
                    for (final d in dogs)
                      _DogRow(
                        dog: d,
                        selected: _n(d['id']) == _dog,
                        selectable: freeDogs.length > 1 && _s(d['status']) == 'free' && !_busy,
                        onTap: () => setState(() => _dog = _n(d['id'])),
                      ),
                    const SizedBox(height: 12),
                    if (freeDogs.isEmpty)
                      Text('Alle Ihre Hunde sind schon dabei. 🎉',
                          style: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w600))
                    else
                      SunsetButton(
                        label: selected == null
                            ? 'Hund auswählen'
                            : full
                                ? '${_s(selected['name'])} auf die Warteliste'
                                : '${_s(selected['name'])} anmelden',
                        icon: full ? Icons.hourglass_top_rounded : Icons.check_rounded,
                        loading: _busy,
                        onPressed: selected == null || _busy ? null : () => _book(c, selected),
                      ),
                    if (freeDogs.isNotEmpty && !full && _n(c['price_cents']) > 0)
                      Padding(
                        padding: const EdgeInsets.only(top: 8),
                        child: Text('Nach der Anmeldung erhalten Sie eine Rechnung über ${_price(c['price_cents'])}.',
                            style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
                      ),
                  ],
                ]),
              ),
              if (sessions.isNotEmpty) ...[
                SectionTitle('Termine · ${sessions.length}'),
                PCard(
                  child: Column(children: [
                    for (final (i, s) in sessions.indexed) _SessionRow(s: s, index: i + 1, last: i == sessions.length - 1),
                  ]),
                ),
              ],
            ]);
          },
        ),
      ),
    );
  }
}

class _DogRow extends StatelessWidget {
  final Map<String, dynamic> dog;
  final bool selected;
  final bool selectable;
  final VoidCallback onTap;
  const _DogRow({required this.dog, required this.selected, required this.selectable, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final status = _s(dog['status']);
    return InkWell(
      onTap: selectable ? onTap : null,
      borderRadius: BorderRadius.circular(12),
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 6),
        child: Row(children: [
          if (selectable)
            Icon(selected ? Icons.radio_button_checked_rounded : Icons.radio_button_off_rounded,
                color: selected ? cs.primary : cs.onSurfaceVariant, size: 22)
          else
            Icon(Icons.pets_rounded, color: cs.primary, size: 20),
          const SizedBox(width: 10),
          Expanded(
            child: Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
              Text(_s(dog['name']), style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
              if (status == 'enrolled') const Pill('angemeldet', color: AppTheme.success, icon: Icons.check_rounded),
              if (status == 'waitlist') const Pill('Warteliste', color: AppTheme.warning, icon: Icons.hourglass_top_rounded),
            ]),
          ),
        ]),
      ),
    );
  }
}

class _SessionRow extends StatelessWidget {
  final Map<String, dynamic> s;
  final int index;
  final bool last;
  const _SessionRow({required this.s, required this.index, required this.last});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final d = Fmt.parse(s['session_date']);
    final today = DateTime.now();
    final past = d != null && d.isBefore(DateTime(today.year, today.month, today.day));
    final cancelled = _s(s['status']) == 'cancelled';
    final topic = _s(s['topic']);
    final nr = _n(s['session_number']) > 0 ? _n(s['session_number']) : index;
    return Opacity(
      opacity: past ? 0.55 : 1,
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 9),
        decoration: BoxDecoration(border: last ? null : Border(bottom: BorderSide(color: cs.outlineVariant.withValues(alpha: 0.5)))),
        child: Row(children: [
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(_when(s['session_date'], s['start_time']),
                  style: TextStyle(fontWeight: FontWeight.w700, decoration: cancelled ? TextDecoration.lineThrough : null)),
              Text(topic.isNotEmpty ? topic : 'Termin $nr', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
            ]),
          ),
          if (cancelled) const Pill('fällt aus', color: AppTheme.danger) else if (past) Pill('vorbei', color: cs.onSurfaceVariant),
        ]),
      ),
    );
  }
}
