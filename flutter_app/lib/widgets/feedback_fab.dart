import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

/// Kleiner Support-Button (nur noch in der alten Shell). Öffnet den neuen
/// Support-Messenger unter /support.
class FeedbackFab extends StatelessWidget {
  const FeedbackFab({super.key});

  @override
  Widget build(BuildContext context) {
    try {
      final location = GoRouterState.of(context).matchedLocation;
      if (location.contains('nachrichten') || location.contains('chat') || location.startsWith('/support')) {
        return const SizedBox.shrink();
      }
    } catch (_) {}
    return FloatingActionButton.small(
      heroTag: 'feedback_fab',
      tooltip: 'Support',
      onPressed: () => context.push('/support'),
      child: const Icon(Icons.support_agent_rounded, size: 20),
    );
  }
}
