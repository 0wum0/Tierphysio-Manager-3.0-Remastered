import 'package:flutter/material.dart';
import 'package:package_info_plus/package_info_plus.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_auth_service.dart';
import '../services/portal_data.dart';
import 'course_booking_screen.dart';
import 'dog_packages_screen.dart';
import '../ui/kit.dart';
import 'befunde_screen.dart';
import 'dog_consents_screen.dart';
import 'homework_screen.dart';
import 'invoices_screen.dart';
import 'training_screen.dart';
import 'profile_screen.dart';

/// „Ich“: Profil, Unterlagen, Abmelden.
class MoreScreen extends StatelessWidget {
  const MoreScreen({super.key});

  Future<void> _logout(BuildContext context) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Abmelden?'),
        content: const Text('Sie können sich jederzeit wieder mit Ihrer E-Mail anmelden.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Abbrechen')),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: const Text('Abmelden')),
        ],
      ),
    );
    if (ok == true && context.mounted) await context.read<PortalAuthService>().logout();
  }

  void _push(BuildContext context, Widget w) => Navigator.of(context).push(MaterialPageRoute(builder: (_) => w));

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<PortalAuthService>();
    final d = context.watch<PortalData>();
    final cs = Theme.of(context).colorScheme;
    final name = auth.name.isNotEmpty ? auth.name : '${d.dashboard['owner_name'] ?? ''}';
    final initials = name.trim().split(RegExp(r'\s+')).where((e) => e.isNotEmpty).take(2).map((e) => e[0].toUpperCase()).join();
    final trainer = d.isTrainer || auth.isTrainer;
    final practice = d.practiceName.isNotEmpty ? d.practiceName : auth.practiceName;

    return Scaffold(
      body: ListView(padding: EdgeInsets.zero, children: [
        // ── Kopf ──────────────────────────────────────────────────
        Container(
          decoration: const BoxDecoration(
            gradient: AppTheme.sunset,
            borderRadius: BorderRadius.vertical(bottom: Radius.circular(36)),
          ),
          child: Stack(children: [
            Positioned(right: -30, top: -10, child: Icon(Icons.pets_rounded, size: 180, color: Colors.white.withValues(alpha: 0.1))),
            SafeArea(
              bottom: false,
              child: Padding(
                padding: const EdgeInsets.fromLTRB(24, 24, 24, 30),
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Container(
                    width: 74,
                    height: 74,
                    alignment: Alignment.center,
                    decoration: BoxDecoration(
                      color: Colors.white,
                      shape: BoxShape.circle,
                      boxShadow: [BoxShadow(color: AppTheme.ink.withValues(alpha: 0.2), blurRadius: 24, offset: const Offset(0, 10))],
                    ),
                    child: SunsetMask(child: Text(initials.isEmpty ? '?' : initials, style: AppTheme.serif(30, weight: FontWeight.w700))),
                  ),
                  const SizedBox(height: 16),
                  Text(name.isEmpty ? 'Mein Konto' : name, style: AppTheme.serif(30, color: Colors.white, weight: FontWeight.w700)),
                  if (auth.email.isNotEmpty)
                    Text(auth.email, style: TextStyle(color: Colors.white.withValues(alpha: 0.9), fontWeight: FontWeight.w600)),
                  const SizedBox(height: 14),
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 7),
                    decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.2), borderRadius: BorderRadius.circular(30)),
                    child: Row(mainAxisSize: MainAxisSize.min, children: [
                      const Icon(Icons.favorite_rounded, color: Colors.white, size: 15),
                      const SizedBox(width: 6),
                      Flexible(
                        child: Text(practice,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 13)),
                      ),
                    ]),
                  ),
                ]),
              ),
            ),
          ]),
        ),
        const SizedBox(height: 8),
        const SectionTitle('Unterlagen'),
        _Group(children: [
          _Item(
            icon: Icons.receipt_long_rounded,
            color: AppTheme.warning,
            title: 'Rechnungen',
            sub: d.openInvoices.isEmpty ? 'Alles bezahlt' : '${d.openInvoices.length} offen · ${Fmt.euro(d.openTotal)}',
            onTap: () => _push(context, const InvoicesScreen()),
          ),
          if (trainer && d.hasDogschool) ...[
            _Item(
              icon: Icons.flag_rounded,
              color: AppTheme.violet,
              title: 'Training & Kurse',
              sub: d.dsHomeworkOpen > 0 ? '${d.dsHomeworkOpen} Hausaufgaben offen' : 'Kurse, Trainingspläne, Karten',
              onTap: () => _push(context, const TrainingScreen()),
            ),
            _Item(
              icon: Icons.school_rounded,
              color: AppTheme.mint,
              title: 'Kurs buchen',
              sub: 'Freie Kurse ansehen und Hund anmelden',
              onTap: () => _push(context, const CourseCatalogScreen()),
            ),
            _Item(
              icon: Icons.confirmation_number_rounded,
              color: AppTheme.warning,
              title: 'Karten & Pakete',
              sub: d.dsPackages.isEmpty
                  ? 'Mehrfachkarten kaufen'
                  : '${d.dsPackages.length} ${d.dsPackages.length == 1 ? 'Karte' : 'Karten'} · weitere kaufen',
              onTap: () => _push(context, const DogPackagesScreen()),
            ),
            _Item(
              icon: Icons.draw_rounded,
              color: d.dsConsentsMissing > 0 ? AppTheme.warning : AppTheme.success,
              title: 'Einwilligungen',
              sub: d.dsConsentsMissing > 0 ? '${d.dsConsentsMissing} warten auf Ihre Zustimmung' : 'Alles bestätigt',
              onTap: () => _push(context, const DogConsentsScreen()),
            ),
          ],
          _Item(
            icon: Icons.self_improvement_rounded,
            color: AppTheme.rose,
            title: trainer ? 'Hausaufgaben' : 'Übungspläne',
            sub: 'Zum Abhaken und als PDF',
            onTap: () => _push(context, const HomeworkScreen()),
          ),
          if (!trainer)
            _Item(
              icon: Icons.description_rounded,
              color: AppTheme.mint,
              title: 'Befunde',
              sub: 'Freigegebene Befundbögen',
              onTap: () => _push(context, const BefundeScreen()),
            ),
        ]),
        const SectionTitle('Konto'),
        _Group(children: [
          _Item(
              icon: Icons.person_rounded,
              color: AppTheme.violet,
              title: 'Mein Profil',
              sub: 'Kontaktdaten und Passwort',
              onTap: () => _push(context, const ProfileScreen())),
          _Item(
            icon: Icons.info_outline_rounded,
            color: cs.onSurfaceVariant,
            title: 'Über die App',
            sub: 'Version und Lizenzen',
            onTap: () async {
              final info = await PackageInfo.fromPlatform();
              if (!context.mounted) return;
              showLicensePage(
                context: context,
                applicationName: 'TheraPano Portal',
                applicationVersion: info.version,
                applicationLegalese: 'Schriften: Fraunces und Plus Jakarta Sans (SIL Open Font License 1.1)',
              );
            },
          ),
          _Item(icon: Icons.logout_rounded, color: AppTheme.danger, title: 'Abmelden', onTap: () => _logout(context), danger: true),
        ]),
        const SizedBox(height: 18),
        FutureBuilder<PackageInfo>(
          future: PackageInfo.fromPlatform(),
          builder: (_, s) => Text(
            s.hasData ? 'TheraPano Portal ${s.data!.version}' : 'TheraPano Portal',
            textAlign: TextAlign.center,
            style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12),
          ),
        ),
        const SizedBox(height: 4),
        Row(mainAxisAlignment: MainAxisAlignment.center, children: [
          Text('Mit ', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12)),
          const Icon(Icons.favorite_rounded, size: 12, color: AppTheme.rose),
          Text(' für Tiere gemacht', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12)),
        ]),
        const SizedBox(height: 130),
      ]),
    );
  }
}

class _Group extends StatelessWidget {
  final List<Widget> children;
  const _Group({required this.children});
  @override
  Widget build(BuildContext context) => PCard(
        padding: const EdgeInsets.symmetric(vertical: 6),
        child: Column(children: [
          for (var i = 0; i < children.length; i++) ...[
            if (i > 0) Divider(height: 1, indent: 72, color: Theme.of(context).colorScheme.outlineVariant.withValues(alpha: 0.6)),
            children[i],
          ],
        ]),
      );
}

class _Item extends StatelessWidget {
  final IconData icon;
  final Color color;
  final String title;
  final String? sub;
  final VoidCallback onTap;
  final bool danger;
  const _Item({required this.icon, required this.color, required this.title, this.sub, required this.onTap, this.danger = false});
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
        child: Row(children: [
          IconBadge(icon, color: color, size: 42),
          const SizedBox(width: 16),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title, style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15, color: danger ? AppTheme.danger : cs.onSurface)),
              if (sub != null)
                Text(sub!, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
            ]),
          ),
          if (!danger) Icon(Icons.chevron_right_rounded, color: cs.onSurfaceVariant),
        ]),
      ),
    );
  }
}
