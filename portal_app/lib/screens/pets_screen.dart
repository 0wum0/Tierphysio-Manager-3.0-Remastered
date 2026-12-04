import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../services/portal_data.dart';
import '../ui/kit.dart';
import 'dashboard_screen.dart';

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
          else if (d.pets.isEmpty)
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
          const SliverToBoxAdapter(child: SizedBox(height: 120)),
        ]),
      ),
    );
  }
}
