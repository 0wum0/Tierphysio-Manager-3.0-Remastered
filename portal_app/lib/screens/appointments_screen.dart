import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import '../ui/kit.dart';
import '../ui/ticket.dart';

/// Termine: bevorstehend und vergangen, als Tickets.
class AppointmentsScreen extends StatefulWidget {
  const AppointmentsScreen({super.key});
  @override
  State<AppointmentsScreen> createState() => _AppointmentsScreenState();
}

class _AppointmentsScreenState extends State<AppointmentsScreen> {
  bool _past = false;
  int? _cancelling;

  Future<void> _cancel(Map<String, dynamic> apt) async {
    final id = int.tryParse('${apt['id']}') ?? 0;
    final start = Fmt.parse(apt['start_at']);
    final ok = await showModalBottomSheet<bool>(
      context: context,
      builder: (ctx) {
        final cs = Theme.of(ctx).colorScheme;
        return SafeArea(
          child: Padding(
            padding: const EdgeInsets.fromLTRB(24, 8, 24, 20),
            child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              const Center(child: IconBadge(Icons.event_busy_rounded, color: AppTheme.danger, size: 60)),
              const SizedBox(height: 16),
              Text('Termin absagen?', textAlign: TextAlign.center, style: AppTheme.serif(24, color: cs.onSurface)),
              const SizedBox(height: 6),
              Text(
                start == null ? 'Die Praxis wird informiert.' : '${Fmt.long(start)} um ${Fmt.time(start)} Uhr.\nDie Praxis wird informiert.',
                textAlign: TextAlign.center,
                style: TextStyle(color: cs.onSurfaceVariant, height: 1.45),
              ),
              const SizedBox(height: 22),
              FilledButton(
                style: FilledButton.styleFrom(backgroundColor: AppTheme.danger),
                onPressed: () => Navigator.pop(ctx, true),
                child: const Text('Ja, absagen'),
              ),
              const SizedBox(height: 8),
              TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Termin behalten')),
            ]),
          ),
        );
      },
    );
    if (ok != true || !mounted) return;
    setState(() => _cancelling = id);
    final data = context.read<PortalData>();
    try {
      await data.api.cancelAppointment(id);
      HapticFeedback.mediumImpact();
      await data.load();
      if (mounted) toast(context, 'Termin wurde abgesagt');
    } catch (e) {
      if (mounted) toast(context, ErrorState.friendly(e), error: true);
    } finally {
      if (mounted) setState(() => _cancelling = null);
    }
  }

  @override
  Widget build(BuildContext context) {
    final d = context.watch<PortalData>();
    final cs = Theme.of(context).colorScheme;
    final list = _past ? d.past : d.upcoming;

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: d.load,
        edgeOffset: MediaQuery.paddingOf(context).top,
        child: CustomScrollView(slivers: [
          SliverToBoxAdapter(
            child: SafeArea(
              bottom: false,
              child: PageTitle(
                'Termine',
                eyebrow: 'Kalender',
                subtitle: d.upcoming.isEmpty
                    ? 'Aktuell nichts geplant'
                    : (d.upcoming.length == 1 ? 'Ein Termin steht an' : '${d.upcoming.length} Termine stehen an'),
              ),
            ),
          ),
          SliverToBoxAdapter(
            child: Padding(
              padding: const EdgeInsets.fromLTRB(20, 4, 20, 8),
              child: _Segment(
                left: 'Bevorstehend',
                right: 'Vergangen',
                rightSelected: _past,
                onChanged: (v) {
                  HapticFeedback.selectionClick();
                  setState(() => _past = v);
                },
              ),
            ),
          ),
          if (!d.loaded)
            const SliverToBoxAdapter(child: SkeletonList(count: 3, height: 130))
          else if (d.error != null && d.appointments.isEmpty)
            SliverToBoxAdapter(child: ErrorState(message: ErrorState.friendly(d.error!), onRetry: d.load))
          else if (list.isEmpty)
            SliverToBoxAdapter(
              child: EmptyState(
                icon: _past ? Icons.history_rounded : Icons.event_available_rounded,
                title: _past ? 'Noch keine vergangenen Termine' : 'Kein Termin geplant',
                text: _past ? 'Hier sehen Sie später Ihre bisherigen Besuche.' : 'Möchten Sie einen Termin? Schreiben Sie Ihrer Praxis einfach eine Nachricht.',
              ),
            )
          else
            SliverPadding(
              padding: const EdgeInsets.fromLTRB(20, 8, 20, 0),
              sliver: SliverList.builder(
                itemCount: list.length,
                itemBuilder: (_, i) {
                  final a = list[i];
                  final start = Fmt.parse(a['start_at']);
                  final prev = i > 0 ? Fmt.parse(list[i - 1]['start_at']) : null;
                  final newMonth = start != null && (prev == null || prev.month != start.month || prev.year != start.year);
                  final canCancel = !_past && a['can_cancel'] == true;
                  final id = int.tryParse('${a['id']}') ?? 0;
                  return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    if (newMonth)
                      Padding(
                        padding: EdgeInsets.only(top: i == 0 ? 6 : 18, bottom: 10, left: 4),
                        child: Text(
                          '${Fmt.monthShort(start)} ${start.year}',
                          style: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w800, letterSpacing: 1.4, fontSize: 12),
                        ),
                      ),
                    Padding(
                      padding: const EdgeInsets.only(bottom: 14),
                      child: AppointmentTicket(
                        apt: a,
                        highlight: !_past && i == 0,
                        muted: _past,
                        action: canCancel
                            ? Align(
                                alignment: Alignment.centerLeft,
                                child: TextButton.icon(
                                  style: TextButton.styleFrom(
                                    foregroundColor: AppTheme.danger,
                                    padding: const EdgeInsets.symmetric(horizontal: 10),
                                    minimumSize: const Size(0, 36),
                                  ),
                                  onPressed: _cancelling == null ? () => _cancel(a) : null,
                                  icon: _cancelling == id
                                      ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2))
                                      : const Icon(Icons.close_rounded, size: 18),
                                  label: const Text('Absagen'),
                                ),
                              )
                            : null,
                      ),
                    ),
                  ]);
                },
              ),
            ),
          if (!_past && d.upcoming.isNotEmpty)
            SliverToBoxAdapter(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(28, 4, 28, 0),
                child: Text('Absagen ist bis 24 Stunden vor dem Termin möglich.',
                    textAlign: TextAlign.center, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
              ),
            ),
          const SliverToBoxAdapter(child: SizedBox(height: 120)),
        ]),
      ),
    );
  }
}

class _Segment extends StatelessWidget {
  final String left, right;
  final bool rightSelected;
  final ValueChanged<bool> onChanged;
  const _Segment({required this.left, required this.right, required this.rightSelected, required this.onChanged});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Container(
      height: 50,
      padding: const EdgeInsets.all(5),
      decoration: BoxDecoration(color: cs.surfaceContainerHigh, borderRadius: BorderRadius.circular(30)),
      child: LayoutBuilder(builder: (context, c) {
        final w = c.maxWidth / 2;
        return Stack(children: [
          AnimatedPositioned(
            duration: const Duration(milliseconds: 280),
            curve: Curves.easeOutCubic,
            left: rightSelected ? w : 0,
            top: 0,
            bottom: 0,
            width: w,
            child: Container(decoration: BoxDecoration(gradient: AppTheme.sunset, borderRadius: BorderRadius.circular(26))),
          ),
          Row(children: [
            for (final (i, t) in [left, right].indexed)
              Expanded(
                child: GestureDetector(
                  behavior: HitTestBehavior.opaque,
                  onTap: () => onChanged(i == 1),
                  child: Center(
                    child: AnimatedDefaultTextStyle(
                      duration: const Duration(milliseconds: 200),
                      style: TextStyle(
                        fontFamily: AppTheme.body,
                        fontWeight: FontWeight.w800,
                        fontSize: 14,
                        color: (i == 1) == rightSelected ? Colors.white : cs.onSurfaceVariant,
                      ),
                      child: Text(t, maxLines: 1, overflow: TextOverflow.ellipsis),
                    ),
                  ),
                ),
              ),
          ]),
        ]);
      }),
    );
  }
}
