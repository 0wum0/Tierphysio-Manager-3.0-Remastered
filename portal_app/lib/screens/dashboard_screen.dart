import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_auth_service.dart';
import '../services/portal_data.dart';
import 'course_booking_screen.dart';
import '../ui/kit.dart';
import '../ui/ticket.dart';
import '../widgets/auth_image.dart';
import 'befunde_screen.dart';
import 'home_screen.dart';
import 'homework_screen.dart';
import 'invoices_screen.dart';
import 'pet_detail_screen.dart';
import 'training_screen.dart';

/// Startseite „Heute“.
class DashboardScreen extends StatelessWidget {
  const DashboardScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final d = context.watch<PortalData>();
    final auth = context.watch<PortalAuthService>();
    final cs = Theme.of(context).colorScheme;
    final first = Fmt.firstName(auth.name.isNotEmpty ? auth.name : '${d.dashboard['owner_name'] ?? ''}');
    final practice = d.practiceName.isNotEmpty ? d.practiceName : auth.practiceName;

    // Praxisdaten für andere Bereiche merken (wie bisher).
    if (d.practiceName.isNotEmpty && d.practiceName != auth.practiceName) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        auth.savePracticeInfo(d.practiceName, '${d.dashboard['practice_type'] ?? 'therapeut'}');
      });
    }

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: d.load,
        edgeOffset: MediaQuery.paddingOf(context).top,
        child: CustomScrollView(slivers: [
          SliverToBoxAdapter(
            child: SafeArea(
              bottom: false,
              child: Padding(
                padding: const EdgeInsets.fromLTRB(24, 14, 16, 6),
                child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(Fmt.long(DateTime.now()).toUpperCase(),
                          style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w800, letterSpacing: 1.3, color: cs.primary)),
                      const SizedBox(height: 6),
                      Text(first.isEmpty ? Fmt.greeting() : '${Fmt.greeting()},\n$first', style: Theme.of(context).textTheme.displaySmall),
                      if (practice.isNotEmpty) ...[
                        const SizedBox(height: 6),
                        Text(practice, style: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w600)),
                      ],
                    ]),
                  ),
                  GestureDetector(
                    onTap: () => HomeScreen.goTab(context, 4),
                    child: Container(
                      width: 48,
                      height: 48,
                      decoration: const BoxDecoration(shape: BoxShape.circle, gradient: AppTheme.sunset),
                      alignment: Alignment.center,
                      child: Text(first.isEmpty ? '?' : first.characters.first.toUpperCase(),
                          style: AppTheme.serif(22, color: Colors.white, weight: FontWeight.w700)),
                    ),
                  ),
                ]),
              ),
            ),
          ),
          if (!d.loaded)
            const SliverToBoxAdapter(child: Padding(padding: EdgeInsets.only(top: 12), child: SkeletonList(count: 3, height: 150)))
          else if (d.error != null && d.pets.isEmpty)
            SliverToBoxAdapter(child: ErrorState(message: ErrorState.friendly(d.error!), onRetry: d.load))
          else ...[
            if (d.pets.isNotEmpty) SliverToBoxAdapter(child: _PetCarousel(pets: d.pets)),
            if (d.hasDogschool) const SliverToBoxAdapter(child: _DogschoolToday()),
            SliverToBoxAdapter(child: _NextAppointment(apt: d.nextAppointment, count: d.upcoming.length)),
            if (d.homework.isNotEmpty) const SliverToBoxAdapter(child: _HomeworkToday()),
            SliverToBoxAdapter(child: _Tiles(data: d, isTrainer: d.isTrainer || auth.isTrainer)),
            const SliverToBoxAdapter(child: SizedBox(height: 120)),
          ],
        ]),
      ),
    );
  }
}

/* ── Tier-Karussell ─────────────────────────────────────────────────── */

class _PetCarousel extends StatefulWidget {
  final List<Map<String, dynamic>> pets;
  const _PetCarousel({required this.pets});
  @override
  State<_PetCarousel> createState() => _PetCarouselState();
}

class _PetCarouselState extends State<_PetCarousel> {
  late final PageController _pc = PageController(viewportFraction: widget.pets.length == 1 ? 1 : 0.84);
  double _page = 0;

  @override
  void initState() {
    super.initState();
    _pc.addListener(() => setState(() => _page = _pc.page ?? 0));
  }

  @override
  void dispose() {
    _pc.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final pets = widget.pets;
    return Column(children: [
      const SizedBox(height: 14),
      SizedBox(
        height: 236,
        child: PageView.builder(
          controller: _pc,
          itemCount: pets.length,
          padEnds: pets.length == 1,
          itemBuilder: (_, i) {
            final delta = (i - _page).abs().clamp(0.0, 1.0);
            return Transform.scale(
              scale: 1 - delta * 0.06,
              child: Padding(
                padding: EdgeInsets.only(left: i == 0 ? 20 : 6, right: i == pets.length - 1 ? 20 : 6),
                child: PetHeroCard(pet: pets[i]),
              ),
            );
          },
        ),
      ),
      if (pets.length > 1)
        Padding(
          padding: const EdgeInsets.only(top: 12),
          child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
            for (var i = 0; i < pets.length; i++)
              AnimatedContainer(
                duration: const Duration(milliseconds: 250),
                margin: const EdgeInsets.symmetric(horizontal: 3),
                width: (_page.round() == i) ? 22 : 7,
                height: 7,
                decoration: BoxDecoration(
                  gradient: _page.round() == i ? AppTheme.sunset : null,
                  color: _page.round() == i ? null : Theme.of(context).colorScheme.outline,
                  borderRadius: BorderRadius.circular(9),
                ),
              ),
          ]),
        ),
    ]);
  }
}

/// Große Tierkarte mit Foto.
class PetHeroCard extends StatelessWidget {
  final Map<String, dynamic> pet;
  final double height;
  const PetHeroCard({super.key, required this.pet, this.height = 236});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final id = int.tryParse('${pet['id']}') ?? 0;
    final name = '${pet['name'] ?? ''}';
    final url = pet['photo_url'] as String?;
    final meta = [Fmt.age(pet['birth_date']), '${pet['breed'] ?? ''}'.trim(), '${pet['species'] ?? ''}'.trim()]
        .where((e) => e.isNotEmpty && e != 'null')
        .take(2)
        .join(' · ');

    return GestureDetector(
      onTap: () {
        HapticFeedback.selectionClick();
        Navigator.of(context).push(PageRouteBuilder(
          transitionDuration: const Duration(milliseconds: 520),
          reverseTransitionDuration: const Duration(milliseconds: 420),
          pageBuilder: (_, __, ___) => PetDetailScreen(petId: id, initial: pet),
          transitionsBuilder: (_, a, __, child) => FadeTransition(opacity: CurvedAnimation(parent: a, curve: Curves.easeOut), child: child),
        ));
      },
      child: Hero(
        tag: 'pet-$id',
        child: Container(
          height: height,
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(AppTheme.radiusL + 4),
            boxShadow: [BoxShadow(color: AppTheme.rose.withValues(alpha: 0.18), blurRadius: 30, offset: const Offset(0, 14))],
          ),
          child: ClipRRect(
            borderRadius: BorderRadius.circular(AppTheme.radiusL + 4),
            child: Stack(fit: StackFit.expand, children: [
              if (url != null && url.isNotEmpty) AuthImage(url: url, errorWidget: _fallback(cs, name)) else _fallback(cs, name),
              const DecoratedBox(
                decoration: BoxDecoration(
                  gradient: LinearGradient(
                    begin: Alignment.topCenter,
                    end: Alignment.bottomCenter,
                    colors: [Color(0x00000000), Color(0x00000000), Color(0xB3140C22)],
                    stops: [0, 0.45, 1],
                  ),
                ),
              ),
              Positioned(
                left: 20,
                right: 20,
                bottom: 18,
                child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
                  Expanded(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Text(name,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: AppTheme.serif(32, color: Colors.white, weight: FontWeight.w700)
                              .copyWith(shadows: const [Shadow(blurRadius: 12, color: Color(0x66000000))])),
                      if (meta.isNotEmpty)
                        Padding(
                          padding: const EdgeInsets.only(top: 2),
                          child: Text(meta,
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: TextStyle(color: Colors.white.withValues(alpha: 0.92), fontWeight: FontWeight.w600)),
                        ),
                    ]),
                  ),
                  Container(
                    width: 42,
                    height: 42,
                    decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.22), shape: BoxShape.circle),
                    child: const Icon(Icons.arrow_forward_rounded, color: Colors.white),
                  ),
                ]),
              ),
            ]),
          ),
        ),
      ),
    );
  }

  Widget _fallback(ColorScheme cs, String name) => Container(
        decoration: const BoxDecoration(gradient: AppTheme.sunset),
        child: Stack(children: [
          Positioned(right: -30, top: -20, child: Icon(Icons.pets_rounded, size: 190, color: Colors.white.withValues(alpha: 0.14))),
          Center(
            child: Text(name.isEmpty ? '' : name.characters.first.toUpperCase(),
                style: AppTheme.serif(96, color: Colors.white.withValues(alpha: 0.9), weight: FontWeight.w700)),
          ),
        ]),
      );
}

/* ── Nächster Termin ───────────────────────────────────────────────── */

class _NextAppointment extends StatelessWidget {
  final Map<String, dynamic>? apt;
  final int count;
  const _NextAppointment({required this.apt, required this.count});

  @override
  Widget build(BuildContext context) {
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      SectionTitle('Nächster Termin', action: count > 1 ? 'Alle $count' : null, onAction: () => HomeScreen.goTab(context, 2)),
      if (apt == null)
        PCard(
          onTap: () => HomeScreen.goTab(context, 2),
          child: Row(children: [
            const IconBadge(Icons.event_available_rounded, color: AppTheme.violet),
            const SizedBox(width: 14),
            Expanded(
              child: Text('Gerade ist kein Termin geplant.',
                  style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontWeight: FontWeight.w600)),
            ),
          ]),
        )
      else
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 20),
          child: AppointmentTicket(apt: apt!, highlight: true, onTap: () => HomeScreen.goTab(context, 2)),
        ),
    ]);
  }
}

/* ── Hundeschule ───────────────────────────────────────────────────── */

class _DogschoolToday extends StatelessWidget {
  const _DogschoolToday();

  @override
  Widget build(BuildContext context) {
    final d = context.watch<PortalData>();
    final open = d.dsHomeworkOpen;
    void go() => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const TrainingScreen()));
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      SectionTitle('Hundeschule', action: 'Alles', onAction: go),
      GestureDetector(onTap: go, child: NextSessionCard(next: d.dsNext, hasCourses: d.dsCourses.isNotEmpty)),
      if (d.dsConsentsMissing > 0) ConsentsHint(count: d.dsConsentsMissing),
      if (open > 0)
        PCard(
          onTap: go,
          child: Row(children: [
            const IconBadge(Icons.checklist_rounded, color: AppTheme.mint, size: 42),
            const SizedBox(width: 14),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(open == 1 ? '1 Hausaufgabe offen' : '$open Hausaufgaben offen', style: const TextStyle(fontWeight: FontWeight.w800)),
                Text('Abhaken und Rückmeldung geben',
                    style: TextStyle(color: Theme.of(context).colorScheme.onSurfaceVariant, fontSize: 12.5)),
              ]),
            ),
            const Icon(Icons.chevron_right_rounded),
          ]),
        ),
    ]);
  }
}

/* ── Hausaufgaben ──────────────────────────────────────────────────── */

class _HomeworkToday extends StatelessWidget {
  const _HomeworkToday();

  @override
  Widget build(BuildContext context) {
    final d = context.watch<PortalData>();
    final cs = Theme.of(context).colorScheme;
    final (done, total) = d.homeworkProgress;
    final allDone = total > 0 && done == total;
    // Die nächsten offenen Aufgaben (max. 3) quer über alle Pläne
    final open = <(Map<String, dynamic>, Map<String, dynamic>)>[];
    for (final p in d.homework) {
      final c = PortalData.checksOf(p);
      for (final t in PortalData.tasksOf(p)) {
        if (c['${t['id']}'] != true) open.add((p, t));
      }
    }

    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      SectionTitle(d.isTrainer ? 'Training zu Hause' : 'Übungen zu Hause',
          action: 'Alle', onAction: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const HomeworkScreen()))),
      PCard(
        gradient: allDone ? AppTheme.sunset : null,
        child: Column(children: [
          Row(children: [
            ProgressRing(
              value: total == 0 ? 0 : done / total,
              size: 66,
              child: allDone
                  ? const Icon(Icons.favorite_rounded, color: Colors.white)
                  : Text('$done/$total', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 14)),
            ),
            const SizedBox(width: 16),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(allDone ? 'Großartig gemacht!' : '$done von $total erledigt',
                    style: AppTheme.serif(21, color: allDone ? Colors.white : cs.onSurface)),
                const SizedBox(height: 3),
                Text(
                  allDone ? 'Alle Übungen sind abgehakt. Ihr Tier sagt danke.' : 'Haken Sie ab, was Sie geschafft haben.',
                  style: TextStyle(color: allDone ? Colors.white.withValues(alpha: 0.9) : cs.onSurfaceVariant, fontSize: 13),
                ),
              ]),
            ),
          ]),
          if (!allDone && open.isNotEmpty) ...[
            const SizedBox(height: 10),
            for (final (p, t) in open.take(3))
              TaskCheckTile(
                plan: p,
                task: t,
                checked: false,
                dense: true,
              ),
          ],
        ]),
      ),
    ]);
  }
}

/* ── Kacheln ───────────────────────────────────────────────────────── */

class _Tiles extends StatelessWidget {
  final PortalData data;
  final bool isTrainer;
  const _Tiles({required this.data, required this.isTrainer});

  @override
  Widget build(BuildContext context) {
    final open = data.openInvoices.length;
    final unread = data.unread;
    final tiles = <Widget>[
      _Tile(
        icon: Icons.receipt_long_rounded,
        color: open > 0 ? AppTheme.warning : AppTheme.success,
        title: 'Rechnungen',
        value: open > 0 ? Fmt.euro(data.openTotal) : 'Alles bezahlt',
        hint: open > 0 ? '$open offen' : null,
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const InvoicesScreen())),
      ),
      _Tile(
        icon: Icons.chat_bubble_rounded,
        color: AppTheme.violet,
        title: 'Nachrichten',
        value: unread > 0 ? '$unread neu' : 'Schreiben',
        hint: unread > 0 ? 'Antwort wartet' : 'an die Praxis',
        onTap: () => HomeScreen.goTab(context, 3),
      ),
      if (isTrainer && data.hasDogschool)
        _Tile(
          icon: Icons.flag_rounded,
          color: AppTheme.violet,
          title: 'Training & Kurse',
          value: data.dsHomeworkOpen > 0
              ? '${data.dsHomeworkOpen} offen'
              : '${data.dsCourses.length} ${data.dsCourses.length == 1 ? 'Kurs' : 'Kurse'}',
          hint: data.dsHomeworkOpen > 0 ? 'Hausaufgaben' : 'Pläne & Karten',
          onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const TrainingScreen())),
        ),
      if (isTrainer && data.hasDogschool)
        _Tile(
          icon: Icons.school_rounded,
          color: AppTheme.mint,
          title: 'Kurs buchen',
          value: 'Kurse',
          hint: 'freie Plätze',
          onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const CourseCatalogScreen())),
        ),
      if (!isTrainer)
        _Tile(
          icon: Icons.description_rounded,
          color: AppTheme.mint,
          title: 'Befunde',
          value: 'Ansehen',
          hint: 'als PDF',
          onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const BefundeScreen())),
        ),
      _Tile(
        icon: Icons.self_improvement_rounded,
        color: AppTheme.rose,
        title: isTrainer ? 'Hausaufgaben' : 'Übungspläne',
        value: '${data.homework.length}',
        hint: data.homework.length == 1 ? 'aktiver Plan' : 'aktive Pläne',
        onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const HomeworkScreen())),
      ),
    ];
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      const SectionTitle('Auf einen Blick'),
      Padding(
        padding: const EdgeInsets.symmetric(horizontal: 14),
        child: LayoutBuilder(builder: (context, c) {
          final w = (c.maxWidth - 12) / 2;
          return Wrap(spacing: 0, runSpacing: 0, children: [for (final t in tiles) SizedBox(width: w + 6, child: t)]);
        }),
      ),
    ]);
  }
}

class _Tile extends StatelessWidget {
  final IconData icon;
  final Color color;
  final String title;
  final String value;
  final String? hint;
  final VoidCallback onTap;
  const _Tile({required this.icon, required this.color, required this.title, required this.value, this.hint, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return PCard(
      margin: const EdgeInsets.all(6),
      padding: const EdgeInsets.all(16),
      onTap: onTap,
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        IconBadge(icon, color: color, size: 42),
        const SizedBox(height: 14),
        Text(title, style: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w700, fontSize: 12.5)),
        const SizedBox(height: 2),
        Text(value, maxLines: 1, overflow: TextOverflow.ellipsis, style: AppTheme.serif(20, color: cs.onSurface)),
        if (hint != null)
          Text(hint!, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12)),
      ]),
    );
  }
}
