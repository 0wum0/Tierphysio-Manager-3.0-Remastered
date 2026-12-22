import 'dart:async';
import 'dart:io';
import 'dart:ui' show ImageFilter;

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';

import '../core/navigation.dart';
import '../core/terminology.dart';
import '../core/theme.dart';
import '../services/api_service.dart';
import '../services/auth_service.dart';
import '../services/feature_service.dart';
import '../services/notification_service.dart';
import '../ui/kit.dart';
import 'quick_actions.dart';

/// Zentrale Zähler (Badges) – von der Shell gepflegt, überall lesbar.
class ShellBadges extends ChangeNotifier {
  int unread = 0, overdue = 0, intakes = 0, birthdays = 0, support = 0;
  List<Map<String, dynamic>> pendingIntakes = [];
  List<dynamic> birthdaysToday = [];
  bool offline = false;
  int get bell => intakes + birthdays + overdue;
  void update(void Function(ShellBadges b) fn) {
    fn(this);
    notifyListeners();
  }
}

class _Tab {
  final String route;
  final String label;
  final IconData icon, iconOn;
  const _Tab(this.route, this.label, this.icon, this.iconOn);
}

/// Rahmen der App: Navigation, Schnellaktionen und Hintergrundaufgaben.
class AppShell extends StatefulWidget {
  final Widget child;
  final bool backgroundTasks;
  const AppShell({super.key, required this.child, this.backgroundTasks = true});

  @override
  State<AppShell> createState() => _AppShellState();
}

class _AppShellState extends State<AppShell> {
  final _api = ApiService();
  final _badges = ShellBadges();
  Timer? _connTimer;
  bool _railExpanded = true;

  List<_Tab> _tabs(Terminology term) => [
        const _Tab('/dashboard', 'Heute', Icons.wb_sunny_outlined,
            Icons.wb_sunny_rounded),
        const _Tab('/kalender', 'Kalender', Icons.calendar_today_outlined,
            Icons.calendar_today_rounded),
        _Tab('/patienten', term.patientPlural, Icons.pets_outlined,
            Icons.pets_rounded),
        const _Tab('/rechnungen', 'Rechnungen', Icons.receipt_long_outlined,
            Icons.receipt_long_rounded),
        const _Tab(
            '/mehr', 'Mehr', Icons.grid_view_outlined, Icons.grid_view_rounded),
      ];

  @override
  void initState() {
    super.initState();
    if (!widget.backgroundTasks) return;
    context.read<FeatureService>().refresh();
    _pollUnread();
    _pollNotifications();
    _loadOverdue();
    NotificationService.requestPermission();
    NotificationService.onTap = (route) {
      if (mounted) context.go(route);
    };
    _checkConnectivity();
    _connTimer = Timer.periodic(
        const Duration(seconds: 15), (_) => _checkConnectivity());
    Future.delayed(const Duration(seconds: 3), _autoGoogleSync);
  }

  @override
  void dispose() {
    _connTimer?.cancel();
    _badges.dispose();
    super.dispose();
  }

  /* ── Hintergrund ───────────────────────────────────────────────────── */

  Future<void> _checkConnectivity() async {
    bool off;
    try {
      final r = await InternetAddress.lookup(Uri.parse(ApiService.baseUrl).host)
          .timeout(const Duration(seconds: 4));
      off = r.isEmpty || r.first.rawAddress.isEmpty;
    } catch (_) {
      off = true;
    }
    if (mounted && off != _badges.offline)
      _badges.update((b) => b.offline = off);
  }

  Future<void> _autoGoogleSync() async {
    if (!mounted) return;
    if (!_badges.offline) {
      try {
        final s = await _api.googleSyncStatus();
        if ((s['connected'] == true) && (s['sync_enabled'] == true)) {
          await Future.wait([
            _api.googleSyncPush().catchError((_) => <String, dynamic>{}),
            _api.googleSyncPull().catchError((_) => <String, dynamic>{}),
          ]);
        }
      } catch (_) {}
    }
    Future.delayed(const Duration(minutes: 30), _autoGoogleSync);
  }

  Future<void> _pollNotifications() async {
    if (!mounted) return;
    try {
      final res = await Future.wait([
        _api.dashboard(),
        _api.intakeInbox().catchError((_) => <String, dynamic>{}),
      ]);
      final d = res[0];
      final pending = ((res[1]['items'] as List?) ?? [])
          .where((e) {
            final s = (e as Map)['status'] as String? ?? 'neu';
            return s == 'neu' || s == 'in_bearbeitung' || s == 'pending';
          })
          .map((e) => Map<String, dynamic>.from(e as Map))
          .toList();
      if (mounted) {
        _badges.update((b) {
          b.pendingIntakes = pending;
          b.intakes = pending.length;
          b.birthdaysToday = (d['birthdays_today'] as List?) ?? [];
          b.birthdays = b.birthdaysToday.length;
        });
      }
      NotificationService.checkNow(d, _api).ignore();
    } catch (_) {}
    Future.delayed(const Duration(minutes: 5), _pollNotifications);
  }

  Future<void> _pollUnread() async {
    if (!mounted) return;
    try {
      final c = await _api.messageUnread();
      if (mounted) _badges.update((b) => b.unread = c);
    } catch (_) {}
    try {
      final s = await _api.supportList();
      final n = s['unread'] is int ? s['unread'] as int : int.tryParse('${s['unread'] ?? 0}') ?? 0;
      if (mounted) _badges.update((b) => b.support = n);
    } catch (_) {}
    Future.delayed(const Duration(seconds: 60), _pollUnread);
  }

  Future<void> _loadOverdue() async {
    try {
      final l = await _api.overdueAlerts();
      if (mounted) _badges.update((b) => b.overdue = l.length);
    } catch (_) {}
  }

  /* ── Aufbau ────────────────────────────────────────────────────────── */

  int _index(String loc, List<_Tab> tabs) {
    for (var i = 0; i < tabs.length; i++) {
      if (loc == tabs[i].route || loc.startsWith('${tabs[i].route}/')) return i;
    }
    return 4; // alle anderen Module gehören zu „Mehr“
  }

  bool _isRoot(String loc, List<_Tab> tabs) => tabs.any((t) => t.route == loc);

  /// Wohin „Zurück“ führt, wenn es keine vorherige Seite gibt:
  /// Unterseite → zugehörige Hauptseite (oder „Mehr“), Hauptseite → „Heute“.
  /// Nur auf „Heute“ darf die App geschlossen werden.
  static String? backTarget(String loc, Iterable<String> roots) {
    if (loc == '/dashboard') return null;
    if (roots.contains(loc)) return '/dashboard';
    final segs =
        Uri.parse(loc).pathSegments.where((e) => e.isNotEmpty).toList();
    if (segs.length > 1) return '/${segs.first}';
    return '/mehr';
  }

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthService>();
    final term = Terminology(isTrainer: auth.isTrainer);
    final tabs = _tabs(term);
    final loc = GoRouterState.of(context).uri.path;
    final idx = _index(loc, tabs);
    final wide = MediaQuery.sizeOf(context).width >= 900;

    final back = backTarget(loc, tabs.map((t) => t.route));
    return PopScope(
      // Gibt es eine vorherige Seite, übernimmt der Navigator selbst.
      // Sonst nicht die App beenden, sondern eine Ebene höher gehen.
      canPop: back == null,
      onPopInvokedWithResult: (didPop, _) {
        if (didPop || back == null) return;
        final router = GoRouter.of(context);
        if (router.canPop()) {
          router.pop();
        } else {
          router.go(back);
        }
      },
      child: ChangeNotifierProvider.value(
        value: _badges,
        child: Consumer<ShellBadges>(builder: (context, b, _) {
          final body = Column(children: [
            AnimatedSize(
              duration: const Duration(milliseconds: 250),
              child: b.offline
                  ? const _OfflineBanner()
                  : const SizedBox(width: double.infinity),
            ),
            Expanded(child: widget.child),
          ]);

          if (wide) {
            return Scaffold(
              body: Row(children: [
                _Sidebar(
                  expanded: _railExpanded,
                  onToggle: () =>
                      setState(() => _railExpanded = !_railExpanded),
                  location: loc,
                  sections: buildNavSections(
                    term: term,
                    isTrainer: auth.isTrainer,
                    connect: _features(context)?.connect ?? false,
                    vet: _features(context)?.vet ?? false,
                    badges: NavBadges(
                        unreadMessages: b.unread,
                        overdueInvoices: b.overdue,
                        newIntakes: b.intakes,
                        supportUnread: b.support),
                  ),
                ),
                Expanded(child: body),
              ]),
              floatingActionButton:
                  _isRoot(loc, tabs) ? const QuickActionOrb() : null,
            );
          }

          // Leiste nur auf den Hauptseiten. Unterseiten (Akte, Formulare, Module)
          // bekommen die volle Höhe, und ihre eigenen Knöpfe liegen nie dahinter.
          final root = _isRoot(loc, tabs);
          return Scaffold(
            body: body,
            floatingActionButton: root ? const QuickActionOrb() : null,
            floatingActionButtonLocation: FloatingActionButtonLocation.endFloat,
            bottomNavigationBar: !root
                ? null
                : _FloatingNavBar(
                    tabs: tabs,
                    index: idx,
                    badgeFor: (t) => switch (t.route) {
                      '/rechnungen' => b.overdue,
                      '/mehr' => b.unread + b.intakes,
                      _ => 0,
                    },
                    onTap: (i) {
                      HapticFeedback.selectionClick();
                      context.go(tabs[i].route);
                    },
                  ),
          );
        }),
      ),
    );
  }
}

/// Schwebende, halbtransparente Navigationsleiste.
class _FloatingNavBar extends StatelessWidget {
  final List<_Tab> tabs;
  final int index;
  final int Function(_Tab) badgeFor;
  final ValueChanged<int> onTap;
  const _FloatingNavBar(
      {required this.tabs,
      required this.index,
      required this.badgeFor,
      required this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final isDark = cs.brightness == Brightness.dark;
    final bottom = MediaQuery.paddingOf(context).bottom;
    return Padding(
      padding: EdgeInsets.fromLTRB(12, 0, 12, bottom > 0 ? bottom : 12),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(26),
        child: BackdropFilter(
          filter: ImageFilter.blur(sigmaX: 18, sigmaY: 18),
          child: Container(
            decoration: BoxDecoration(
              color: (isDark ? const Color(0xFF171B2E) : Colors.white)
                  .withValues(alpha: isDark ? 0.82 : 0.86),
              borderRadius: BorderRadius.circular(26),
              border:
                  Border.all(color: cs.outlineVariant.withValues(alpha: 0.7)),
              boxShadow: [
                BoxShadow(
                    color: Colors.black.withValues(alpha: isDark ? 0.3 : 0.07),
                    blurRadius: 24,
                    offset: const Offset(0, 8))
              ],
            ),
            child: NavigationBar(
              selectedIndex: index,
              onDestinationSelected: onTap,
              destinations: [
                for (final t in tabs)
                  NavigationDestination(
                    icon: Badge(
                        isLabelVisible: badgeFor(t) > 0,
                        label: Text('${badgeFor(t)}'),
                        child: Icon(t.icon)),
                    selectedIcon: Badge(
                        isLabelVisible: badgeFor(t) > 0,
                        label: Text('${badgeFor(t)}'),
                        child: Icon(t.iconOn)),
                    label: t.label,
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Seitenleiste für Tablets/Desktop – zeigt alle Module gruppiert.
class _Sidebar extends StatelessWidget {
  final bool expanded;
  final VoidCallback onToggle;
  final String location;
  final List<NavSection> sections;
  const _Sidebar(
      {required this.expanded,
      required this.onToggle,
      required this.location,
      required this.sections});

  bool _active(String route) =>
      location == route || location.startsWith('$route/');

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final isDark = cs.brightness == Brightness.dark;
    final w = expanded ? 260.0 : 76.0;
    return AnimatedContainer(
      duration: const Duration(milliseconds: 220),
      curve: Curves.easeOutCubic,
      width: w,
      decoration: BoxDecoration(
        color: isDark ? const Color(0xFF10132A) : Colors.white,
        border: Border(right: BorderSide(color: cs.outlineVariant)),
      ),
      child: SafeArea(
        right: false,
        child: Column(children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(14, 14, 8, 8),
            child: Row(children: [
              Container(
                width: 40,
                height: 40,
                decoration: BoxDecoration(
                    gradient: AppTheme.brandGradient,
                    borderRadius: BorderRadius.circular(13)),
                child: const Icon(Icons.pets_rounded,
                    color: Colors.white, size: 22),
              ),
              if (expanded) ...[
                const SizedBox(width: 10),
                const Expanded(
                    child: Text('TheraPano',
                        style: TextStyle(
                            fontWeight: FontWeight.w800,
                            fontSize: 18,
                            letterSpacing: -0.4))),
              ],
              IconButton(
                onPressed: onToggle,
                icon: Icon(
                    expanded
                        ? Icons.keyboard_double_arrow_left_rounded
                        : Icons.keyboard_double_arrow_right_rounded,
                    size: 20),
              ),
            ]),
          ),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
            child: expanded
                ? TpSearchField(
                    readOnly: true,
                    hint: 'Suchen …',
                    onTap: () => context.push('/suche'))
                : IconButton(
                    onPressed: () => context.push('/suche'),
                    icon: const Icon(Icons.search_rounded)),
          ),
          Expanded(
            child: ListView(
                padding: const EdgeInsets.fromLTRB(10, 4, 10, 20),
                children: [
                  for (final s in sections) ...[
                    if (expanded)
                      Padding(
                        padding: const EdgeInsets.fromLTRB(10, 14, 0, 4),
                        child: Text(s.title.toUpperCase(),
                            style: TextStyle(
                                fontSize: 11,
                                fontWeight: FontWeight.w700,
                                letterSpacing: 1,
                                color: cs.onSurfaceVariant)),
                      )
                    else
                      const SizedBox(height: 10),
                    for (final i in s.items)
                      _SideItem(
                          item: i,
                          active: _active(i.route),
                          expanded: expanded),
                  ],
                ]),
          ),
        ]),
      ),
    );
  }
}

class _SideItem extends StatelessWidget {
  final NavItem item;
  final bool active;
  final bool expanded;
  const _SideItem(
      {required this.item, required this.active, required this.expanded});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final fg = active ? cs.primary : cs.onSurface;
    final tile = Material(
      color: active ? cs.primary.withValues(alpha: 0.1) : Colors.transparent,
      borderRadius: BorderRadius.circular(12),
      child: InkWell(
        borderRadius: BorderRadius.circular(12),
        onTap: () => context.go(item.route),
        child: Padding(
          padding:
              EdgeInsets.symmetric(horizontal: expanded ? 12 : 0, vertical: 10),
          child: Row(
            mainAxisAlignment:
                expanded ? MainAxisAlignment.start : MainAxisAlignment.center,
            children: [
              Badge(
                isLabelVisible: !expanded && item.badge > 0,
                label: Text('${item.badge}'),
                child: Icon(active ? item.selectedIcon : item.icon,
                    size: 21, color: active ? cs.primary : cs.onSurfaceVariant),
              ),
              if (expanded) ...[
                const SizedBox(width: 12),
                Expanded(
                    child: Text(item.label,
                        style: TextStyle(
                            fontWeight:
                                active ? FontWeight.w700 : FontWeight.w500,
                            color: fg))),
                if (item.badge > 0)
                  TpPill('${item.badge}', color: AppTheme.danger, solid: true),
              ],
            ],
          ),
        ),
      ),
    );
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 1.5),
      child: expanded ? tile : Tooltip(message: item.label, child: tile),
    );
  }
}

class _OfflineBanner extends StatelessWidget {
  const _OfflineBanner();
  @override
  Widget build(BuildContext context) {
    return Material(
      color: AppTheme.warning,
      child: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 7),
          child: Row(children: const [
            Icon(Icons.cloud_off_rounded, color: Colors.white, size: 17),
            SizedBox(width: 8),
            Expanded(
              child: Text(
                  'Keine Verbindung – Daten werden synchronisiert, sobald du wieder online bist.',
                  style: TextStyle(
                      color: Colors.white,
                      fontWeight: FontWeight.w600,
                      fontSize: 12.5)),
            ),
          ]),
        ),
      ),
    );
  }
}

/// FeatureService, falls vorhanden (in Tests/Vorschauen ohne Provider: null → neue Bereiche ausgeblendet).
FeatureService? _features(BuildContext context) {
  try {
    return context.watch<FeatureService>();
  } on ProviderNotFoundException {
    return null;
  }
}
