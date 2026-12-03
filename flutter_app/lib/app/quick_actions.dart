import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';

import '../core/terminology.dart';
import '../core/theme.dart';
import '../services/auth_service.dart';
import '../services/feature_service.dart';
import 'screens/appointment_editor.dart';

/// Leuchtende Aktions-Kugel unten rechts – öffnet die Schnellaktionen.
class QuickActionOrb extends StatelessWidget {
  const QuickActionOrb({super.key});

  @override
  Widget build(BuildContext context) {
    final wide = MediaQuery.sizeOf(context).width >= 900;
    return Padding(
      padding: EdgeInsets.only(bottom: wide ? 0 : 76),
      child: DecoratedBox(
        decoration: BoxDecoration(
          gradient: AppTheme.brandGradient,
          borderRadius: BorderRadius.circular(22),
          boxShadow: [BoxShadow(color: AppTheme.primary.withValues(alpha: 0.38), blurRadius: 22, offset: const Offset(0, 10))],
        ),
        child: Material(
          type: MaterialType.transparency,
          child: InkWell(
            borderRadius: BorderRadius.circular(22),
            onTap: () {
              HapticFeedback.mediumImpact();
              showQuickActions(context);
            },
            child: const SizedBox(
              width: 62,
              height: 62,
              child: Icon(Icons.add_rounded, color: Colors.white, size: 32),
            ),
          ),
        ),
      ),
    );
  }
}

class _Action {
  final IconData icon;
  final String label;
  final String hint;
  final Color color;
  final void Function(BuildContext) run;
  const _Action(this.icon, this.label, this.hint, this.color, this.run);
}

Future<void> showQuickActions(BuildContext context) {
  final term = Terminology(isTrainer: context.read<AuthService>().isTrainer);
  final features = context.read<FeatureService>();
  final router = GoRouter.of(context);

  final actions = <_Action>[
    _Action(Icons.event_available_rounded, 'Termin', 'neu anlegen', AppTheme.tertiary,
        (ctx) => AppointmentEditor.show(ctx)),
    _Action(Icons.pets_rounded, term.patientSingular, 'neu anlegen', AppTheme.primary,
        (_) => router.push('/patienten/neu')),
    _Action(Icons.receipt_long_rounded, 'Rechnung', 'schreiben', AppTheme.warning,
        (_) => router.push('/rechnungen/neu')),
    if (features.dictation || !features.loaded)
      _Action(Icons.mic_rounded, 'Diktat', 'in die Akte', AppTheme.danger, (_) => router.push('/diktat')),
    if (features.tours && !term.isTrainer)
      _Action(Icons.route_rounded, 'Tour', 'heute planen', AppTheme.success, (_) => router.push('/touren')),
    _Action(Icons.chat_bubble_rounded, 'Nachricht', 'an Halter', AppTheme.secondary,
        (_) => router.go('/nachrichten')),
    _Action(Icons.person_add_alt_1_rounded, term.ownerSingular, 'neu anlegen', AppTheme.secondary,
        (_) => router.push('/tierhalter/neu')),
    _Action(Icons.search_rounded, 'Suche', 'überall', Colors.blueGrey, (_) => router.push('/suche')),
  ];

  return showModalBottomSheet(
    context: context,
    useSafeArea: true,
    builder: (sheet) {
      final cs = Theme.of(sheet).colorScheme;
      return Padding(
        padding: const EdgeInsets.fromLTRB(18, 0, 18, 24),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(4, 0, 0, 14),
            child: Text('Was möchtest du tun?', style: Theme.of(sheet).textTheme.titleLarge),
          ),
          GridView.count(
            crossAxisCount: 4,
            shrinkWrap: true,
            physics: const NeverScrollableScrollPhysics(),
            mainAxisSpacing: 10,
            crossAxisSpacing: 10,
            childAspectRatio: 0.82,
            children: [
              for (var i = 0; i < actions.length; i++)
                TweenAnimationBuilder<double>(
                  tween: Tween(begin: 0, end: 1),
                  duration: Duration(milliseconds: 220 + i * 35),
                  curve: Curves.easeOutBack,
                  builder: (_, v, child) => Transform.scale(scale: 0.7 + 0.3 * v, child: Opacity(opacity: v.clamp(0, 1), child: child)),
                  child: _ActionTile(
                    a: actions[i],
                    onTap: () {
                      Navigator.pop(sheet);
                      actions[i].run(context);
                    },
                    cs: cs,
                  ),
                ),
            ],
          ),
        ]),
      );
    },
  );
}

class _ActionTile extends StatelessWidget {
  final _Action a;
  final VoidCallback onTap;
  final ColorScheme cs;
  const _ActionTile({required this.a, required this.onTap, required this.cs});

  @override
  Widget build(BuildContext context) {
    final isDark = cs.brightness == Brightness.dark;
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(18),
      child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
        Container(
          width: 58,
          height: 58,
          decoration: BoxDecoration(
            color: a.color.withValues(alpha: isDark ? 0.22 : 0.12),
            borderRadius: BorderRadius.circular(20),
          ),
          child: Icon(a.icon, color: isDark ? Color.lerp(a.color, Colors.white, 0.3) : a.color, size: 27),
        ),
        const SizedBox(height: 8),
        Text(a.label, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13)),
        Text(a.hint, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 11, color: cs.onSurfaceVariant)),
      ]),
    );
  }
}
