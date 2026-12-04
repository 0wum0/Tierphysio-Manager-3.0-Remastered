import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import '../ui/kit.dart';
import '../ui/ticket.dart';

/// Alle Übungspläne zum Abhaken.
class HomeworkScreen extends StatelessWidget {
  const HomeworkScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final d = context.watch<PortalData>();
    final cs = Theme.of(context).colorScheme;
    final (done, total) = d.homeworkProgress;
    final plans = [...d.homework]..sort((a, b) => '${b['plan_date'] ?? ''}'.compareTo('${a['plan_date'] ?? ''}'));

    return Scaffold(
      appBar: AppBar(title: Text(d.isTrainer ? 'Trainingspläne' : 'Übungspläne')),
      body: RefreshIndicator(
        onRefresh: d.load,
        child: ListView(padding: const EdgeInsets.only(bottom: 40), children: [
          if (total > 0)
            Padding(
              padding: const EdgeInsets.fromLTRB(24, 4, 24, 10),
              child: Row(children: [
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    Text(done == total ? 'Alles geschafft!' : 'Weiter so!', style: AppTheme.serif(28, color: cs.onSurface)),
                    const SizedBox(height: 4),
                    Text('$done von $total Übungen abgehakt', style: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w600)),
                    const SizedBox(height: 12),
                    ClipRRect(
                      borderRadius: BorderRadius.circular(10),
                      child: Stack(children: [
                        Container(height: 10, color: cs.surfaceContainerHigh),
                        AnimatedFractionallySizedBox(
                          duration: const Duration(milliseconds: 400),
                          curve: Curves.easeOutCubic,
                          widthFactor: total == 0 ? 0 : done / total,
                          child: Container(height: 10, decoration: const BoxDecoration(gradient: AppTheme.sunset)),
                        ),
                      ]),
                    ),
                  ]),
                ),
              ]),
            ),
          if (!d.loaded)
            const SkeletonList(count: 2, height: 220)
          else if (d.error != null && d.homework.isEmpty)
            ErrorState(message: ErrorState.friendly(d.error!), onRetry: d.load)
          else if (plans.isEmpty)
            const EmptyState(
              icon: Icons.self_improvement_rounded,
              title: 'Noch keine Pläne',
              text: 'Wenn Ihre Praxis Übungen für zu Hause freigibt, können Sie sie hier abhaken.',
            )
          else
            for (final p in plans) PlanCard(plan: p),
        ]),
      ),
    );
  }
}
