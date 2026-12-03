import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';
import 'package:provider/provider.dart';
import 'package:table_calendar/table_calendar.dart';

import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../services/auth_service.dart';
import '../../services/feature_service.dart';
import '../../ui/kit.dart';
import 'appointment_editor.dart';
import 'today_screen.dart' show AppointmentTile;

/// Kalender: Wochenstreifen + Tagesagenda, optional Monatsansicht.
class AgendaScreen extends StatefulWidget {
  const AgendaScreen({super.key});
  @override
  State<AgendaScreen> createState() => _AgendaScreenState();
}

class _AgendaScreenState extends State<AgendaScreen> {
  final _api = ApiService();
  DateTime _day = DateUtils.dateOnly(DateTime.now());
  bool _month = false;
  final Map<DateTime, List<Map<String, dynamic>>> _byDay = {};
  DateTime? _loadedFrom, _loadedTo;
  bool _loading = false;
  String? _error;
  late final PageController _weeks = PageController(initialPage: 500);

  static DateTime _monday(DateTime d) => DateUtils.dateOnly(d.subtract(Duration(days: d.weekday - 1)));

  @override
  void initState() {
    super.initState();
    _ensureLoaded(_day, force: true);
  }

  @override
  void dispose() {
    _weeks.dispose();
    super.dispose();
  }

  Future<void> _ensureLoaded(DateTime around, {bool force = false}) async {
    final from = DateTime(around.year, around.month - 1, 1);
    final to = DateTime(around.year, around.month + 2, 0);
    if (!force && _loadedFrom != null && !from.isBefore(_loadedFrom!) && !to.isAfter(_loadedTo!)) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final list = await _api.appointments(start: Fmt.ymd(from), end: Fmt.ymd(to));
      final map = <DateTime, List<Map<String, dynamic>>>{};
      for (final e in list) {
        final a = Map<String, dynamic>.from(e as Map);
        final s = Fmt.parse(a['start_at']);
        if (s == null) continue;
        (map[DateUtils.dateOnly(s)] ??= []).add(a);
      }
      for (final l in map.values) {
        l.sort((a, b) => '${a['start_at']}'.compareTo('${b['start_at']}'));
      }
      if (!mounted) return;
      setState(() {
        if (force) _byDay.clear();
        _byDay.addAll(map);
        _loadedFrom = force || _loadedFrom == null || from.isBefore(_loadedFrom!) ? from : _loadedFrom;
        _loadedTo = force || _loadedTo == null || to.isAfter(_loadedTo!) ? to : _loadedTo;
        _loading = false;
      });
    } catch (e) {
      if (mounted) setState(() {
        _loading = false;
        _error = e.toString();
      });
    }
  }

  Future<void> _reload() => _ensureLoaded(_day, force: true);

  void _select(DateTime d) {
    setState(() => _day = DateUtils.dateOnly(d));
    _ensureLoaded(d);
  }

  void _goToday() {
    final t = DateUtils.dateOnly(DateTime.now());
    final diffWeeks = (_monday(t).difference(_monday(_day)).inDays / 7).round();
    _select(t);
    if (_weeks.hasClients && !_month) {
      _weeks.animateToPage((_weeks.page?.round() ?? 500) + diffWeeks, duration: const Duration(milliseconds: 300), curve: Curves.easeOutCubic);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final apts = _byDay[_day] ?? const [];
    final isTrainer = context.watch<AuthService>().isTrainer;
    final tours = context.watch<FeatureService>().tours && !isTrainer;

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: _reload,
        edgeOffset: 120,
        child: CustomScrollView(slivers: [
          TpSliverHeader(
            title: DateFormat('MMMM yyyy', 'de_DE').format(_day),
            subtitle: 'Kalender',
            actions: [
              if (!DateUtils.isSameDay(_day, DateTime.now()))
                TextButton(onPressed: _goToday, child: const Text('Heute')),
              IconButton(
                tooltip: _month ? 'Wochenansicht' : 'Monatsansicht',
                onPressed: () => setState(() => _month = !_month),
                icon: Icon(_month ? Icons.view_week_outlined : Icons.calendar_view_month_outlined),
              ),
              PopupMenuButton<String>(
                onSelected: (v) => context.go(v),
                itemBuilder: (_) => const [
                  PopupMenuItem(value: '/warteliste', child: Text('Warteliste')),
                  PopupMenuItem(value: '/einstellungen', child: Text('Google-Kalender & Einstellungen')),
                ],
              ),
            ],
          ),
          SliverToBoxAdapter(child: _month ? _monthView(cs) : _weekStrip(cs)),
          SliverToBoxAdapter(
            child: Padding(
              padding: const EdgeInsets.fromLTRB(20, 14, 12, 4),
              child: Row(children: [
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(Fmt.relDay(_day) == Fmt.day(_day) ? Fmt.dayLong(_day) : '${Fmt.relDay(_day)} · ${Fmt.day(_day)}',
                        style: Theme.of(context).textTheme.titleMedium),
                    Text(apts.isEmpty ? 'Keine Termine' : '${apts.length} Termin${apts.length == 1 ? '' : 'e'} · ${_busy(apts)}',
                        style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13)),
                  ]),
                ),
                if (tours && apts.length >= 2)
                  TextButton.icon(
                    onPressed: () => context.push('/touren', extra: {'date': Fmt.ymd(_day)}),
                    icon: const Icon(Icons.route_rounded, size: 18),
                    label: const Text('Tour'),
                  ),
                IconButton.filledTonal(
                  tooltip: 'Termin an diesem Tag',
                  onPressed: () async {
                    final now = DateTime.now();
                    final start = DateUtils.isSameDay(_day, now)
                        ? DateTime(now.year, now.month, now.day, now.hour + 1)
                        : DateTime(_day.year, _day.month, _day.day, 9);
                    if (await AppointmentEditor.show(context, start: start)) _reload();
                  },
                  icon: const Icon(Icons.add_rounded),
                ),
              ]),
            ),
          ),
          if (_loading && apts.isEmpty)
            const SliverToBoxAdapter(child: TpSkeleton(rows: 3, height: 76))
          else if (_error != null && _byDay.isEmpty)
            SliverToBoxAdapter(child: TpError(message: _error!, onRetry: _reload))
          else if (apts.isEmpty)
            const SliverToBoxAdapter(
              child: TpEmpty(icon: Icons.event_available_rounded, title: 'Freier Tag', text: 'Tippe auf +, um einen Termin einzutragen.'),
            )
          else
            SliverList.builder(
              itemCount: apts.length,
              itemBuilder: (_, i) => AppointmentTile(
                apt: apts[i],
                onChanged: _reload,
                past: (Fmt.parse(apts[i]['end_at'])?.isBefore(DateTime.now()) ?? false),
              ),
            ),
          const SliverToBoxAdapter(child: SizedBox(height: 140)),
        ]),
      ),
    );
  }

  String _busy(List<Map<String, dynamic>> apts) {
    var m = 0;
    for (final a in apts) {
      final s = Fmt.parse(a['start_at']), e = Fmt.parse(a['end_at']);
      if (s != null && e != null) m += e.difference(s).inMinutes;
    }
    return '${Fmt.duration(m)} verplant';
  }

  Widget _weekStrip(ColorScheme cs) {
    final base = _monday(DateTime.now());
    return SizedBox(
      height: 86,
      child: PageView.builder(
        controller: _weeks,
        onPageChanged: (p) {
          final monday = base.add(Duration(days: (p - 500) * 7));
          _select(monday.add(Duration(days: _day.weekday - 1)));
        },
        itemBuilder: (_, p) {
          final monday = base.add(Duration(days: (p - 500) * 7));
          return Padding(
            padding: const EdgeInsets.symmetric(horizontal: 10),
            child: Row(children: [
              for (var i = 0; i < 7; i++) Expanded(child: _dayCell(cs, monday.add(Duration(days: i)))),
            ]),
          );
        },
      ),
    );
  }

  Widget _dayCell(ColorScheme cs, DateTime d) {
    final sel = DateUtils.isSameDay(d, _day);
    final today = DateUtils.isSameDay(d, DateTime.now());
    final count = _byDay[d]?.length ?? 0;
    final weekend = d.weekday >= 6;
    return GestureDetector(
      onTap: () => _select(d),
      child: AnimatedContainer(
        duration: const Duration(milliseconds: 200),
        margin: const EdgeInsets.symmetric(horizontal: 3, vertical: 6),
        decoration: BoxDecoration(
          gradient: sel ? AppTheme.brandGradient : null,
          color: sel ? null : (today ? cs.primary.withValues(alpha: 0.08) : Colors.transparent),
          borderRadius: BorderRadius.circular(18),
        ),
        child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
          Text(DateFormat('EE', 'de_DE').format(d).replaceAll('.', ''),
              style: TextStyle(
                fontSize: 12,
                fontWeight: FontWeight.w600,
                color: sel ? Colors.white70 : (weekend ? cs.onSurfaceVariant.withValues(alpha: 0.6) : cs.onSurfaceVariant),
              )),
          const SizedBox(height: 4),
          Text('${d.day}',
              style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800, color: sel ? Colors.white : (today ? cs.primary : cs.onSurface))),
          const SizedBox(height: 4),
          Row(mainAxisSize: MainAxisSize.min, children: [
            for (var i = 0; i < count.clamp(0, 3); i++)
              Container(
                width: 5,
                height: 5,
                margin: const EdgeInsets.symmetric(horizontal: 1.5),
                decoration: BoxDecoration(shape: BoxShape.circle, color: sel ? Colors.white : cs.primary.withValues(alpha: 0.7)),
              ),
            if (count == 0) const SizedBox(height: 5),
          ]),
        ]),
      ),
    );
  }

  Widget _monthView(ColorScheme cs) {
    return TpCard(
      margin: const EdgeInsets.fromLTRB(12, 4, 12, 0),
      padding: const EdgeInsets.fromLTRB(6, 6, 6, 10),
      child: TableCalendar<Map<String, dynamic>>(
        locale: 'de_DE',
        firstDay: DateTime(2020),
        lastDay: DateTime(2035),
        focusedDay: _day,
        startingDayOfWeek: StartingDayOfWeek.monday,
        selectedDayPredicate: (d) => DateUtils.isSameDay(d, _day),
        eventLoader: (d) => _byDay[DateUtils.dateOnly(d)] ?? const [],
        onDaySelected: (d, _) => _select(d),
        onPageChanged: (d) => _ensureLoaded(d),
        headerVisible: false,
        rowHeight: 46,
        availableGestures: AvailableGestures.horizontalSwipe,
        calendarStyle: CalendarStyle(
          outsideDaysVisible: false,
          todayDecoration: BoxDecoration(color: cs.primary.withValues(alpha: 0.12), shape: BoxShape.circle),
          todayTextStyle: TextStyle(color: cs.primary, fontWeight: FontWeight.w800),
          selectedDecoration: const BoxDecoration(gradient: AppTheme.brandGradient, shape: BoxShape.circle),
          markerDecoration: BoxDecoration(color: cs.primary.withValues(alpha: 0.7), shape: BoxShape.circle),
          markersMaxCount: 3,
          markerSize: 5,
        ),
        daysOfWeekStyle: DaysOfWeekStyle(
          weekdayStyle: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w600, fontSize: 12),
          weekendStyle: TextStyle(color: cs.onSurfaceVariant.withValues(alpha: 0.6), fontWeight: FontWeight.w600, fontSize: 12),
        ),
      ),
    );
  }
}
