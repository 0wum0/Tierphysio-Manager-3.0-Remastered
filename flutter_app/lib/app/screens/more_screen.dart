import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:package_info_plus/package_info_plus.dart';
import 'package:provider/provider.dart';

import '../../core/navigation.dart';
import '../../core/terminology.dart';
import '../../core/theme.dart';
import '../../services/auth_service.dart';
import '../../services/feature_service.dart';
import '../../services/theme_service.dart';
import '../../ui/kit.dart';
import '../app_shell.dart';

/// „Mehr“ – alle Module der Praxissoftware an einem Ort.
class MoreScreen extends StatelessWidget {
  const MoreScreen({super.key});

  static const _tabRoutes = {'/dashboard', '/kalender', '/patienten', '/rechnungen'};

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthService>();
    final b = context.watch<ShellBadges>();
    final term = Terminology(isTrainer: auth.isTrainer);
    final f = context.watch<FeatureService>();
    final sections = buildNavSections(
      term: term,
      isTrainer: auth.isTrainer,
      connect: f.connect,
      vet: f.vet,
      badges: NavBadges(unreadMessages: b.unread, overdueInvoices: b.overdue, newIntakes: b.intakes, supportUnread: b.support),
    )
        .map((s) => NavSection(s.title, s.items.where((i) => !_tabRoutes.contains(i.route) && i.route != '/suche').toList()))
        .where((s) => s.items.isNotEmpty)
        .toList();
    final cols = MediaQuery.sizeOf(context).width >= 700 ? 6 : 3;

    return Scaffold(
      body: CustomScrollView(slivers: [
        TpSliverHeader(
          title: 'Mehr',
          subtitle: 'Alle Bereiche deiner Praxis',
          actions: [IconButton(onPressed: () => context.push('/suche'), icon: const Icon(Icons.search_rounded))],
        ),
        SliverToBoxAdapter(child: _ProfileCard(auth: auth)),
        for (final s in sections) ...[
          SliverToBoxAdapter(child: TpSection(s.title)),
          SliverPadding(
            padding: const EdgeInsets.symmetric(horizontal: 16),
            sliver: SliverGrid.count(
              crossAxisCount: cols,
              mainAxisSpacing: 10,
              crossAxisSpacing: 10,
              childAspectRatio: 0.98,
              children: [for (final i in s.items) _ModuleTile(item: i)],
            ),
          ),
        ],
        const SliverToBoxAdapter(child: TpSection('Darstellung')),
        const SliverToBoxAdapter(child: _ThemeSwitch()),
        SliverToBoxAdapter(
          child: Padding(
            padding: const EdgeInsets.fromLTRB(16, 20, 16, 0),
            child: OutlinedButton.icon(
              style: OutlinedButton.styleFrom(foregroundColor: AppTheme.danger, side: BorderSide(color: AppTheme.danger.withValues(alpha: 0.4))),
              onPressed: () => _logout(context),
              icon: const Icon(Icons.logout_rounded),
              label: const Text('Abmelden'),
            ),
          ),
        ),
        SliverToBoxAdapter(
          child: FutureBuilder<PackageInfo>(
            future: PackageInfo.fromPlatform(),
            builder: (_, s) => Padding(
              padding: const EdgeInsets.fromLTRB(16, 14, 16, 140),
              child: Text(
                s.hasData ? 'TheraPano ${s.data!.version} (${s.data!.buildNumber})' : 'TheraPano',
                textAlign: TextAlign.center,
                style: TextStyle(fontSize: 12, color: Theme.of(context).colorScheme.onSurfaceVariant),
              ),
            ),
          ),
        ),
      ]),
    );
  }

  Future<void> _logout(BuildContext context) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('Abmelden?'),
        content: const Text('Du kannst dich jederzeit wieder anmelden.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Abbrechen')),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('Abmelden')),
        ],
      ),
    );
    if (ok != true || !context.mounted) return;
    context.read<FeatureService>().reset();
    TpPhotoAvatar.resetToken();
    await context.read<AuthService>().logout();
    if (context.mounted) context.go('/login');
  }
}

class _ProfileCard extends StatelessWidget {
  final AuthService auth;
  const _ProfileCard({required this.auth});

  @override
  Widget build(BuildContext context) {
    final f = context.watch<FeatureService>();
    return TpCard(
      gradient: AppTheme.brandGradient,
      margin: const EdgeInsets.fromLTRB(16, 4, 16, 4),
      onTap: () => context.push('/profil'),
      child: Row(children: [
        Container(
          width: 52,
          height: 52,
          decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.2), borderRadius: BorderRadius.circular(18)),
          alignment: Alignment.center,
          child: Text(Fmt.initials(auth.userName.isEmpty ? '?' : auth.userName),
              style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 18)),
        ),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(auth.userName.isEmpty ? 'Mein Profil' : auth.userName,
                style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 17)),
            Text(auth.userEmail, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Colors.white70, fontSize: 13)),
            if (f.kiAssistance)
              const Padding(
                padding: EdgeInsets.only(top: 6),
                child: TpPill('ULTRA', color: Colors.white, icon: Icons.auto_awesome_rounded),
              ),
          ]),
        ),
        const Icon(Icons.chevron_right_rounded, color: Colors.white),
      ]),
    );
  }
}

class _ModuleTile extends StatelessWidget {
  final NavItem item;
  const _ModuleTile({required this.item});

  @override
  Widget build(BuildContext context) {
    return TpCard(
      margin: EdgeInsets.zero,
      padding: const EdgeInsets.fromLTRB(10, 14, 10, 10),
      onTap: () => context.push(item.route),
      child: Column(mainAxisAlignment: MainAxisAlignment.center, children: [
        Badge(
          isLabelVisible: item.badge > 0,
          label: Text('${item.badge}'),
          child: TpIconBadge(item.selectedIcon, color: item.color, size: 46),
        ),
        const SizedBox(height: 10),
        Text(item.label,
            textAlign: TextAlign.center,
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 12.5, height: 1.2)),
      ]),
    );
  }
}

class _ThemeSwitch extends StatelessWidget {
  const _ThemeSwitch();
  @override
  Widget build(BuildContext context) {
    final t = context.watch<ThemeService>();
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16),
      child: SegmentedButton<ThemeMode>(
        segments: const [
          ButtonSegment(value: ThemeMode.light, icon: Icon(Icons.light_mode_outlined), label: Text('Hell')),
          ButtonSegment(value: ThemeMode.system, icon: Icon(Icons.brightness_auto_outlined), label: Text('Auto')),
          ButtonSegment(value: ThemeMode.dark, icon: Icon(Icons.dark_mode_outlined), label: Text('Dunkel')),
        ],
        selected: {t.mode},
        onSelectionChanged: (s) => t.setMode(s.first),
      ),
    );
  }
}
