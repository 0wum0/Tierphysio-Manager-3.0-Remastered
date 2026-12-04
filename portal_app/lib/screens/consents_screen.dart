import 'package:flutter/material.dart';

import '../core/theme.dart';
import '../ui/kit.dart';

/// Übersicht der erteilten Einwilligungen (nur lesen).
class ConsentsScreen extends StatefulWidget {
  const ConsentsScreen({super.key});
  @override
  State<ConsentsScreen> createState() => _ConsentsScreenState();
}

class _ConsentsScreenState extends State<ConsentsScreen> {
  late Future<List<Map<String, dynamic>>> _future = apiOf(context).getConsents();

  void _reload() {
    final f = apiOf(context).getConsents();
    setState(() { _future = f; });
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: const Text('Meine Einwilligungen')),
      body: RefreshIndicator(
        onRefresh: () async {
          _reload();
          await _future.catchError((_) => <Map<String, dynamic>>[]);
        },
        child: FutureBuilder<List<Map<String, dynamic>>>(
          future: _future,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return const SkeletonList(count: 3, height: 90);
            if (snap.hasError) return ListView(children: [ErrorState(message: ErrorState.friendly(snap.error!), onRetry: _reload)]);
            final items = snap.data ?? const [];
            return ListView(padding: const EdgeInsets.only(top: 4, bottom: 40), children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(24, 4, 24, 8),
                child: Text(
                  'Hier sehen Sie, welchen Einwilligungen Sie zugestimmt haben. '
                  'Möchten Sie etwas widerrufen, schreiben Sie Ihrer Praxis einfach eine Nachricht.',
                  style: TextStyle(color: cs.onSurfaceVariant, height: 1.45),
                ),
              ),
              if (items.isEmpty)
                const EmptyState(
                  icon: Icons.verified_user_rounded,
                  title: 'Keine Einwilligungen',
                  text: 'Für Sie sind derzeit keine Einwilligungen hinterlegt.',
                )
              else
                for (final c in items) _ConsentCard(c: c),
            ]);
          },
        ),
      ),
    );
  }
}

class _ConsentCard extends StatefulWidget {
  final Map<String, dynamic> c;
  const _ConsentCard({required this.c});
  @override
  State<_ConsentCard> createState() => _ConsentCardState();
}

class _ConsentCardState extends State<_ConsentCard> {
  bool _open = false;

  String _s(String k) {
    final s = '${widget.c[k] ?? ''}'.trim();
    return s == 'null' ? '' : s;
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final status = _s('status');
    final signed = Fmt.parse(_s('signed_at'));
    final revoked = Fmt.parse(_s('revoked_at'));
    final (label, color, icon) = switch (status) {
      'signed' => (signed != null ? 'Erteilt am ${Fmt.date(signed)}' : 'Erteilt', AppTheme.success, Icons.check_circle_rounded),
      'revoked' => (revoked != null ? 'Widerrufen am ${Fmt.date(revoked)}' : 'Widerrufen', cs.onSurfaceVariant, Icons.remove_circle_rounded),
      _ => ('Nicht hinterlegt', AppTheme.warning, Icons.help_rounded),
    };
    final typeIcon = switch (_s('type')) {
      'data_protection' => Icons.shield_rounded,
      'photo_video' => Icons.photo_camera_rounded,
      'liability' => Icons.gavel_rounded,
      'vaccination' => Icons.vaccines_rounded,
      'participation' => Icons.groups_rounded,
      _ => Icons.description_rounded,
    };
    final text = _s('text');
    final meta = [
      if (_s('pet_name').isNotEmpty) 'Für ${_s('pet_name')}',
      if (_s('version').isNotEmpty) 'Version ${_s('version')}',
      if (_s('signed_by').isNotEmpty) 'Unterschrift: ${_s('signed_by')}',
    ].join(' · ');

    return PCard(
      onTap: text.isEmpty ? null : () => setState(() => _open = !_open),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          IconBadge(typeIcon, color: AppTheme.violet, size: 42),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(_s('title'), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15.5)),
              const SizedBox(height: 6),
              Pill(label, color: color, icon: icon),
              if (meta.isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: Text(meta, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
                ),
            ]),
          ),
          if (text.isNotEmpty)
            AnimatedRotation(
              turns: _open ? 0.5 : 0,
              duration: const Duration(milliseconds: 200),
              child: Icon(Icons.expand_more_rounded, color: cs.onSurfaceVariant),
            ),
        ]),
        AnimatedCrossFade(
          duration: const Duration(milliseconds: 220),
          crossFadeState: _open ? CrossFadeState.showSecond : CrossFadeState.showFirst,
          firstChild: const SizedBox(width: double.infinity),
          secondChild: Padding(
            padding: const EdgeInsets.only(top: 14),
            child: Container(
              width: double.infinity,
              padding: const EdgeInsets.all(14),
              decoration: BoxDecoration(color: cs.surfaceContainer, borderRadius: BorderRadius.circular(14)),
              child: Text(text, style: const TextStyle(height: 1.5, fontSize: 14)),
            ),
          ),
        ),
      ]),
    );
  }
}
