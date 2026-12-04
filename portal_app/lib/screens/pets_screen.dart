import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../services/portal_data.dart';
import '../ui/kit.dart';
import 'dashboard_screen.dart';
import 'pet_detail_screen.dart';

/// Alle Tiere als große Fotokarten.
class PetsScreen extends StatelessWidget {
  const PetsScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final d = context.watch<PortalData>();
    final n = d.pets.length;
    return Scaffold(
      body: RefreshIndicator(
        onRefresh: d.load,
        edgeOffset: MediaQuery.paddingOf(context).top,
        child: CustomScrollView(slivers: [
          SliverToBoxAdapter(
            child: SafeArea(
              bottom: false,
              child: PageTitle(
                d.isTrainer ? 'Ihre Hunde' : 'Ihre Tiere',
                eyebrow: 'Familie',
                subtitle: n == 0 ? null : (n == 1 ? 'Ein Liebling in guten Händen' : '$n Lieblinge in guten Händen'),
              ),
            ),
          ),
          if (!d.loaded)
            const SliverToBoxAdapter(child: SkeletonList(count: 2, height: 210))
          else if (d.error != null && d.pets.isEmpty)
            SliverToBoxAdapter(child: ErrorState(message: ErrorState.friendly(d.error!), onRetry: d.load))
          else if (d.pets.isEmpty && d.memorial.isEmpty)
            const SliverToBoxAdapter(
              child: EmptyState(
                icon: Icons.pets_rounded,
                title: 'Noch keine Tiere',
                text: 'Sobald Ihre Praxis Ihr Tier angelegt hat, erscheint es hier.',
              ),
            )
          else
            SliverPadding(
              padding: const EdgeInsets.fromLTRB(20, 4, 20, 0),
              sliver: SliverList.separated(
                itemCount: n,
                separatorBuilder: (_, __) => const SizedBox(height: 18),
                itemBuilder: (_, i) => PetHeroCard(pet: d.pets[i], height: 214),
              ),
            ),
          if (d.loaded && d.memorial.isNotEmpty) ...[
            const SliverToBoxAdapter(child: SectionTitle('In Erinnerung')),
            SliverList.builder(itemCount: d.memorial.length, itemBuilder: (_, i) => _MemorialTile(pet: d.memorial[i])),
          ],
          const SliverToBoxAdapter(child: SizedBox(height: 120)),
        ]),
      ),
    );
  }
}

/// Verstorbenes Tier: ruhig, ohne Verlauf, mit Datum.
class _MemorialTile extends StatelessWidget {
  final Map<String, dynamic> pet;
  const _MemorialTile({required this.pet});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final id = int.tryParse('${pet['id']}') ?? 0;
    final name = '${pet['name'] ?? ''}';
    final at = Fmt.parse(pet['deceased_date']);
    return PCard(
      color: cs.surfaceContainer,
      shadow: false,
      padding: const EdgeInsets.all(14),
      onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => PetDetailScreen(petId: id, initial: pet))),
      child: Row(children: [
        ColorFiltered(
          colorFilter: const ColorFilter.matrix(<double>[
            0.33, 0.33, 0.33, 0, 0, //
            0.33, 0.33, 0.33, 0, 0,
            0.33, 0.33, 0.33, 0, 0,
            0, 0, 0, 1, 0,
          ]),
          child: PetAvatar(url: pet['photo_url'] as String?, name: name, size: 52, ring: false),
        ),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(name, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
            Text(at != null ? 'verstorben am ${Fmt.date(at)}' : 'verstorben',
                style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13)),
          ]),
        ),
        Icon(Icons.local_florist_rounded, color: cs.onSurfaceVariant, size: 20),
      ]),
    );
  }
}
