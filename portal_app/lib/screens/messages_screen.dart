import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import '../ui/kit.dart';
import 'message_thread_screen.dart';
import 'new_message_screen.dart';

/// Zeitpunkt der letzten Aktivität (Server liefert `last_message_at`).
String _when(Map t) => '${t['last_message_at'] ?? t['updated_at'] ?? t['created_at'] ?? ''}';

/// Gespräche mit der Praxis.
class MessagesScreen extends StatelessWidget {
  const MessagesScreen({super.key});

  Future<void> _compose(BuildContext context) async {
    final sent = await Navigator.of(context).push<bool>(MaterialPageRoute(builder: (_) => const NewMessageScreen()));
    if (sent == true && context.mounted) context.read<PortalData>().load();
  }

  @override
  Widget build(BuildContext context) {
    final d = context.watch<PortalData>();
    final threads = [...d.threads]
      ..sort((a, b) => _when(b).compareTo(_when(a)));

    return Scaffold(
      floatingActionButtonLocation: FloatingActionButtonLocation.endFloat,
      floatingActionButton: Padding(
        padding: const EdgeInsets.only(bottom: 92),
        child: _ComposeButton(onTap: () => _compose(context)),
      ),
      body: RefreshIndicator(
        onRefresh: d.load,
        edgeOffset: MediaQuery.paddingOf(context).top,
        child: CustomScrollView(slivers: [
          SliverToBoxAdapter(
            child: SafeArea(
              bottom: false,
              child: PageTitle(
                'Nachrichten',
                eyebrow: 'Ihre Praxis',
                subtitle: d.unread > 0 ? (d.unread == 1 ? 'Eine neue Antwort' : '${d.unread} neue Antworten') : 'Direkter Draht zu Ihrem Team',
              ),
            ),
          ),
          if (!d.loaded)
            const SliverToBoxAdapter(child: SkeletonList(count: 4, height: 84))
          else if (d.error != null && d.threads.isEmpty)
            SliverToBoxAdapter(child: ErrorState(message: ErrorState.friendly(d.error!), onRetry: d.load))
          else if (threads.isEmpty)
            SliverToBoxAdapter(
              child: EmptyState(
                icon: Icons.forum_rounded,
                title: 'Noch keine Nachrichten',
                text: 'Fragen zur Behandlung, ein Terminwunsch oder ein Foto vom Fortschritt? Schreiben Sie uns.',
                action: 'Nachricht schreiben',
                onAction: () => _compose(context),
              ),
            )
          else
            SliverList.builder(itemCount: threads.length, itemBuilder: (_, i) => _ThreadTile(t: threads[i])),
          const SliverToBoxAdapter(child: SizedBox(height: 180)),
        ]),
      ),
    );
  }
}

class _ComposeButton extends StatelessWidget {
  final VoidCallback onTap;
  const _ComposeButton({required this.onTap});
  @override
  Widget build(BuildContext context) {
    return DecoratedBox(
      decoration: BoxDecoration(
        gradient: AppTheme.sunset,
        borderRadius: BorderRadius.circular(22),
        boxShadow: [BoxShadow(color: AppTheme.rose.withValues(alpha: 0.4), blurRadius: 22, offset: const Offset(0, 10))],
      ),
      child: Material(
        type: MaterialType.transparency,
        child: InkWell(
          borderRadius: BorderRadius.circular(22),
          onTap: onTap,
          child: const Padding(
            padding: EdgeInsets.symmetric(horizontal: 20, vertical: 16),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              Icon(Icons.edit_rounded, color: Colors.white, size: 20),
              SizedBox(width: 8),
              Text('Schreiben', style: TextStyle(color: Colors.white, fontWeight: FontWeight.w800)),
            ]),
          ),
        ),
      ),
    );
  }
}

class _ThreadTile extends StatelessWidget {
  final Map<String, dynamic> t;
  const _ThreadTile({required this.t});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final id = int.tryParse('${t['id']}') ?? 0;
    final unread = int.tryParse('${t['unread_count'] ?? 0}') ?? 0;
    final subject = '${t['subject'] ?? ''}'.trim();
    final preview = '${t['last_body'] ?? t['last_message'] ?? ''}'.replaceAll(RegExp(r'\s+'), ' ').trim();
    final when = Fmt.parse(_when(t));

    return PCard(
      padding: const EdgeInsets.all(16),
      onTap: () async {
        await Navigator.of(context).push(MaterialPageRoute(builder: (_) => MessageThreadScreen(threadId: id, subject: subject)));
        if (context.mounted) context.read<PortalData>().markThreadRead(id);
      },
      child: Row(children: [
        Stack(clipBehavior: Clip.none, children: [
          Container(
            width: 50,
            height: 50,
            decoration: BoxDecoration(
              gradient: unread > 0 ? AppTheme.sunset : null,
              color: unread > 0 ? null : AppTheme.violet.withValues(alpha: 0.1),
              borderRadius: BorderRadius.circular(18),
            ),
            child: Icon(Icons.chat_bubble_rounded, color: unread > 0 ? Colors.white : AppTheme.violet, size: 22),
          ),
          if (unread > 0)
            Positioned(
              right: -4,
              top: -4,
              child: Container(
                padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
                decoration: BoxDecoration(
                  color: AppTheme.ink,
                  borderRadius: BorderRadius.circular(10),
                  border: Border.all(color: cs.surface, width: 2),
                ),
                child: Text('$unread', style: const TextStyle(color: Colors.white, fontSize: 11, fontWeight: FontWeight.w800)),
              ),
            ),
        ]),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(
                flex: 3,
                child: Text(subject.isEmpty ? 'Nachricht' : subject,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(fontWeight: unread > 0 ? FontWeight.w800 : FontWeight.w700, fontSize: 15.5)),
              ),
              if (when != null) ...[
                const SizedBox(width: 8),
                Flexible(
                  flex: 2,
                  child: Text(Fmt.relDay(when),
                      maxLines: 1,
                      textAlign: TextAlign.right,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(fontSize: 12, color: unread > 0 ? AppTheme.rose : cs.onSurfaceVariant, fontWeight: FontWeight.w700)),
                ),
              ],
            ]),
            if (preview.isNotEmpty)
              Padding(
                padding: const EdgeInsets.only(top: 3),
                child: Text(preview,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(color: unread > 0 ? cs.onSurface : cs.onSurfaceVariant, fontSize: 13.5, height: 1.35)),
              ),
          ]),
        ),
      ]),
    );
  }
}
