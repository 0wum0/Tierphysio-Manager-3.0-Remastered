import 'package:flutter/material.dart';

import '../core/theme.dart';
import '../ui/kit.dart';
import '../ui/ticket.dart';

/// Befundbögen als PDF.
class BefundeScreen extends StatefulWidget {
  const BefundeScreen({super.key});
  @override
  State<BefundeScreen> createState() => _BefundeScreenState();
}

class _BefundeScreenState extends State<BefundeScreen> {
  late Future<List<Map<String, dynamic>>> _future = _load();
  int? _opening;

  Future<List<Map<String, dynamic>>> _load() async => asMaps(await apiOf(context).getBefunde());

  Future<void> _open(int id) async {
    setState(() => _opening = id);
    try {
      final url = await apiOf(context).getBefundPdfUrl(id);
      if (mounted) await openExternal(context, url, fail: 'PDF konnte nicht geöffnet werden');
    } catch (e) {
      if (mounted) toast(context, ErrorState.friendly(e), error: true);
    } finally {
      if (mounted) setState(() => _opening = null);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: const Text('Befunde')),
      body: RefreshIndicator(
        onRefresh: () async {
          final f = _load();
          setState(() { _future = f; });
          await f;
        },
        child: FutureBuilder<List<Map<String, dynamic>>>(
          future: _future,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return const SkeletonList(count: 4, height: 80);
            if (snap.hasError) {
              return ListView(children: [
                ErrorState(message: ErrorState.friendly(snap.error!), onRetry: () {
                  final f = _load();
                  setState(() { _future = f; });
                }),
              ]);
            }
            final list = snap.data ?? const [];
            if (list.isEmpty) {
              return ListView(children: const [
                EmptyState(icon: Icons.description_rounded, title: 'Keine Befunde', text: 'Freigegebene Befundbögen Ihrer Praxis erscheinen hier.'),
              ]);
            }
            return ListView.builder(
              padding: const EdgeInsets.only(top: 4, bottom: 40),
              itemCount: list.length,
              itemBuilder: (_, i) {
                final b = list[i];
                final id = int.tryParse('${b['id']}') ?? 0;
                final date = Fmt.parse(b['date'] ?? b['created_at']);
                final pet = '${b['patient_name'] ?? ''}'.trim();
                return PCard(
                  onTap: _opening == null ? () => _open(id) : null,
                  child: Row(children: [
                    const IconBadge(Icons.description_rounded, color: AppTheme.mint),
                    const SizedBox(width: 14),
                    Expanded(
                      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                        Text('${b['title'] ?? 'Befundbogen'}', style: const TextStyle(fontWeight: FontWeight.w800)),
                        Text([if (pet.isNotEmpty) pet, if (date != null) Fmt.date(date)].join(' · '),
                            style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13)),
                      ]),
                    ),
                    _opening == id
                        ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.4))
                        : Icon(Icons.picture_as_pdf_outlined, color: cs.onSurfaceVariant),
                  ]),
                );
              },
            );
          },
        ),
      ),
    );
  }
}
