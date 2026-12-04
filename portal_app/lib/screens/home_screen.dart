import 'dart:ui' show ImageFilter;

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import 'appointments_screen.dart';
import 'dashboard_screen.dart';
import 'messages_screen.dart';
import 'more_screen.dart';
import 'pets_screen.dart';

/// Grundgerüst mit schwebender Navigationsleiste.
class HomeScreen extends StatefulWidget {
  const HomeScreen({super.key});

  /// Erlaubt Unterseiten, zu einem Bereich zu wechseln (z. B. „Alle Termine“).
  static void goTab(BuildContext context, int index) =>
      context.findAncestorStateOfType<_HomeScreenState>()?._select(index);

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> with WidgetsBindingObserver {
  int _index = 0;

  static const _tabs = [
    (Icons.wb_sunny_outlined, Icons.wb_sunny_rounded, 'Heute'),
    (Icons.pets_outlined, Icons.pets_rounded, 'Tiere'),
    (Icons.event_outlined, Icons.event_rounded, 'Termine'),
    (Icons.chat_bubble_outline_rounded, Icons.chat_bubble_rounded, 'Nachrichten'),
    (Icons.person_outline_rounded, Icons.person_rounded, 'Ich'),
  ];

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  // Beim Zurückkehren in die App aktualisieren (höchstens alle 2 Minuten).
  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state != AppLifecycleState.resumed || !mounted) return;
    final d = context.read<PortalData>();
    if (d.lastLoad == null || DateTime.now().difference(d.lastLoad!) > const Duration(minutes: 2)) d.load();
  }

  void _select(int i) {
    if (i == _index) return;
    HapticFeedback.selectionClick();
    setState(() => _index = i);
  }

  @override
  Widget build(BuildContext context) {
    final unread = context.select<PortalData, int>((d) => d.unread);
    return PopScope(
      // Zurück auf einem anderen Bereich führt erst zu „Heute“, dann aus der App.
      canPop: _index == 0,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) _select(0);
      },
      child: Scaffold(
        extendBody: true,
        body: IndexedStack(index: _index, children: const [
          DashboardScreen(),
          PetsScreen(),
          AppointmentsScreen(),
          MessagesScreen(),
          MoreScreen(),
        ]),
        bottomNavigationBar: _NavBar(
          index: _index,
          tabs: _tabs,
          badges: {3: unread},
          onTap: _select,
        ),
      ),
    );
  }
}

class _NavBar extends StatelessWidget {
  final int index;
  final List<(IconData, IconData, String)> tabs;
  final Map<int, int> badges;
  final ValueChanged<int> onTap;
  const _NavBar({required this.index, required this.tabs, required this.badges, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final dark = cs.brightness == Brightness.dark;
    final bottom = MediaQuery.paddingOf(context).bottom;
    return Padding(
      padding: EdgeInsets.fromLTRB(16, 0, 16, bottom > 0 ? bottom + 4 : 14),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(30),
        child: BackdropFilter(
          filter: ImageFilter.blur(sigmaX: 20, sigmaY: 20),
          child: Container(
            height: 70,
            decoration: BoxDecoration(
              color: (dark ? const Color(0xFF1E1830) : Colors.white).withValues(alpha: dark ? 0.86 : 0.9),
              borderRadius: BorderRadius.circular(30),
              border: Border.all(color: cs.outlineVariant.withValues(alpha: 0.8)),
              boxShadow: [BoxShadow(color: AppTheme.ink.withValues(alpha: dark ? 0.4 : 0.1), blurRadius: 30, offset: const Offset(0, 10))],
            ),
            child: Row(children: [
              for (var i = 0; i < tabs.length; i++)
                Expanded(
                  child: Semantics(
                    selected: i == index,
                    button: true,
                    label: tabs[i].$3,
                    child: InkWell(
                      borderRadius: BorderRadius.circular(24),
                      onTap: () => onTap(i),
                      child: _NavItem(
                        icon: i == index ? tabs[i].$2 : tabs[i].$1,
                        label: tabs[i].$3,
                        selected: i == index,
                        badge: badges[i] ?? 0,
                      ),
                    ),
                  ),
                ),
            ]),
          ),
        ),
      ),
    );
  }
}

class _NavItem extends StatelessWidget {
  final IconData icon;
  final String label;
  final bool selected;
  final int badge;
  const _NavItem({required this.icon, required this.label, required this.selected, required this.badge});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Column(mainAxisAlignment: MainAxisAlignment.center, children: [
      AnimatedContainer(
        duration: const Duration(milliseconds: 260),
        curve: Curves.easeOutCubic,
        width: selected ? 54 : 40,
        height: 32,
        decoration: BoxDecoration(
          gradient: selected ? AppTheme.sunset : null,
          borderRadius: BorderRadius.circular(16),
          boxShadow: selected ? [BoxShadow(color: AppTheme.rose.withValues(alpha: 0.35), blurRadius: 14, offset: const Offset(0, 5))] : null,
        ),
        child: Badge(
          isLabelVisible: badge > 0,
          label: Text('$badge'),
          backgroundColor: AppTheme.danger,
          offset: const Offset(10, -6),
          child: Icon(icon, size: 21, color: selected ? Colors.white : cs.onSurfaceVariant),
        ),
      ),
      const SizedBox(height: 4),
      Text(
        label,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
        style: TextStyle(
          fontSize: 10.5,
          fontWeight: selected ? FontWeight.w800 : FontWeight.w600,
          color: selected ? cs.onSurface : cs.onSurfaceVariant,
        ),
      ),
    ]);
  }
}
