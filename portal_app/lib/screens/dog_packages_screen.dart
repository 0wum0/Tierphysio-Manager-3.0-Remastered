import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import '../ui/kit.dart';

String _s(dynamic v) {
  final t = '${v ?? ''}'.trim();
  return t == 'null' ? '' : t;
}

int _n(dynamic v) => v is num ? v.toInt() : int.tryParse('${v ?? ''}') ?? 0;

String _price(dynamic cents) => Fmt.euro(_n(cents) / 100);

/// Karten & Pakete der Hundeschule: eigene Karten sehen, neue kaufen.
class DogPackagesScreen extends StatefulWidget {
  const DogPackagesScreen({super.key});
  @override
  State<DogPackagesScreen> createState() => _DogPackagesScreenState();
}

class _DogPackagesScreenState extends State<DogPackagesScreen> {
  late Future<Map<String, dynamic>> _future = apiOf(context).getDogPackages();

  void _reload() {
    final f = apiOf(context).getDogPackages();
    setState(() {
      _future = f;
    });
  }

  Future<void> _buy(Map<String, dynamic> p, List<Map<String, dynamic>> dogs) async {
    final msg = await showModalBottomSheet<String>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => _BuySheet(p: p, dogs: dogs),
    );
    if (msg != null && mounted) {
      toast(context, msg);
      _reload();
      context.read<PortalData>().reloadDogschool();
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: const Text('Karten & Pakete')),
      body: RefreshIndicator(
        onRefresh: () async {
          _reload();
          await _future.catchError((_) => <String, dynamic>{});
        },
        child: FutureBuilder<Map<String, dynamic>>(
          future: _future,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return const SkeletonList(count: 3, height: 120);
            if (snap.hasError) return ListView(children: [ErrorState(message: ErrorState.friendly(snap.error!), onRetry: _reload)]);
            final packages = asMaps(snap.data?['packages']);
            final balances = asMaps(snap.data?['balances']);
            final dogs = asMaps(snap.data?['dogs']);
            return ListView(padding: const EdgeInsets.only(top: 4, bottom: 40), children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(24, 4, 24, 4),
                child: Text(
                  'Mit einer Mehrfachkarte trainieren Sie flexibel – die Einheiten werden bei Ihren Terminen abgebucht.',
                  style: TextStyle(color: cs.onSurfaceVariant, height: 1.45),
                ),
              ),
              if (balances.isNotEmpty) ...[
                SectionTitle('Ihre Karten · ${balances.length}'),
                for (final b in balances) BalanceCard(b: b),
              ],
              const SectionTitle('Zum Kaufen'),
              if (packages.isEmpty)
                const EmptyState(
                  icon: Icons.confirmation_number_outlined,
                  title: 'Gerade keine Karten',
                  text: 'Die Hundeschule bietet im Moment keine Karten online an.',
                )
              else
                for (final p in packages) _PackageOffer(p: p, onBuy: () => _buy(p, dogs)),
            ]);
          },
        ),
      ),
    );
  }
}

/// Eine gekaufte Karte mit Restanzeige.
class BalanceCard extends StatelessWidget {
  final Map<String, dynamic> b;
  const BalanceCard({super.key, required this.b});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final total = _n(b['units_total']);
    final left = b.containsKey('units_left') ? _n(b['units_left']) : _n(b['left']);
    final exp = Fmt.parse(b['expires_at']);
    final status = _s(b['status']);
    final dog = _s(b['patient_name']);
    final active = status == 'active';
    return Opacity(
      opacity: active ? 1 : 0.6,
      child: PCard(
        child: Row(children: [
          ProgressRing(
            value: total == 0 ? 0 : left / total,
            size: 54,
            child: Text('$left', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15)),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(_s(b['package_name']).isEmpty ? 'Karte' : _s(b['package_name']), style: const TextStyle(fontWeight: FontWeight.w800)),
              Text(
                [
                  '$left von $total Einheiten übrig',
                  dog.isNotEmpty ? 'für $dog' : 'für alle Hunde',
                  exp != null ? 'bis ${Fmt.date(exp)}' : 'unbegrenzt gültig',
                ].join(' · '),
                style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5),
              ),
              if (!active || b['expiring'] == true)
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: active
                      ? const Pill('läuft bald ab', color: AppTheme.warning)
                      : Pill(
                          switch (status) {
                            'used_up' => 'aufgebraucht',
                            'expired' => 'abgelaufen',
                            'cancelled' => 'storniert',
                            _ => status,
                          },
                          color: cs.onSurfaceVariant),
                ),
            ]),
          ),
        ]),
      ),
    );
  }
}

class _PackageOffer extends StatelessWidget {
  final Map<String, dynamic> p;
  final VoidCallback onBuy;
  const _PackageOffer({required this.p, required this.onBuy});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final units = _n(p['total_units']);
    final days = _n(p['valid_days']);
    final desc = _s(p['description']);
    return PCard(
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          const IconBadge(Icons.confirmation_number_rounded, color: AppTheme.violet, size: 44),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(_s(p['name']), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15.5)),
              const SizedBox(height: 6),
              Wrap(spacing: 6, runSpacing: 6, children: [
                Pill('$units ${units == 1 ? 'Einheit' : 'Einheiten'}', color: AppTheme.violet),
                Pill(days > 0 ? '$days Tage gültig' : 'unbegrenzt gültig', color: cs.onSurfaceVariant),
              ]),
            ]),
          ),
        ]),
        if (desc.isNotEmpty) ...[
          const SizedBox(height: 10),
          Text(desc, style: TextStyle(color: cs.onSurfaceVariant, height: 1.45, fontSize: 13.5)),
        ],
        const SizedBox(height: 12),
        Row(children: [
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(_price(p['price_cents']), style: AppTheme.serif(24)),
              if (units > 1 && _n(p['unit_cents']) > 0)
                Text('${_price(p['unit_cents'])} je Einheit', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12)),
            ]),
          ),
          FilledButton(onPressed: onBuy, child: const Text('Kaufen')),
        ]),
      ]),
    );
  }
}

class _BuySheet extends StatefulWidget {
  final Map<String, dynamic> p;
  final List<Map<String, dynamic>> dogs;
  const _BuySheet({required this.p, required this.dogs});
  @override
  State<_BuySheet> createState() => _BuySheetState();
}

class _BuySheetState extends State<_BuySheet> {
  /// null = für alle Hunde
  late int? _dog = widget.dogs.length == 1 ? _n(widget.dogs.first['id']) : null;
  bool _busy = false;
  String? _error;

  Future<void> _submit() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final msg = await apiOf(context).buyDogPackage(_n(widget.p['id']), patientId: _dog);
      if (mounted) Navigator.pop(context, msg);
    } catch (e) {
      if (mounted) {
        setState(() {
          _busy = false;
          _error = ErrorState.friendly(e);
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final p = widget.p;
    Widget option(int? id, String label) => InkWell(
          onTap: _busy ? null : () => setState(() => _dog = id),
          borderRadius: BorderRadius.circular(12),
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 9),
            child: Row(children: [
              Icon(_dog == id ? Icons.radio_button_checked_rounded : Icons.radio_button_off_rounded,
                  color: _dog == id ? cs.primary : cs.onSurfaceVariant, size: 22),
              const SizedBox(width: 10),
              Expanded(child: Text(label, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 15))),
            ]),
          ),
        );
    return Padding(
      padding: EdgeInsets.fromLTRB(24, 0, 24, 20 + MediaQuery.viewInsetsOf(context).bottom),
      child: SingleChildScrollView(
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(_s(p['name']), style: AppTheme.serif(23)),
          const SizedBox(height: 4),
          Text('${_n(p['total_units'])} Einheiten · ${_price(p['price_cents'])}', style: TextStyle(color: cs.onSurfaceVariant)),
          if (widget.dogs.length > 1) ...[
            const SizedBox(height: 14),
            const Text('Für welchen Hund?', style: TextStyle(fontWeight: FontWeight.w700)),
            option(null, 'Für alle meine Hunde'),
            for (final d in widget.dogs) option(_n(d['id']), 'Nur für ${_s(d['name'])}'),
          ],
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text(_error!, style: const TextStyle(color: AppTheme.danger, fontWeight: FontWeight.w600)),
            ),
          const SizedBox(height: 16),
          SunsetButton(label: 'Verbindlich kaufen', icon: Icons.check_rounded, loading: _busy, onPressed: _busy ? null : _submit),
          const SizedBox(height: 8),
          Text('Sie erhalten danach eine Rechnung über ${_price(p['price_cents'])}. Sie finden sie unter „Rechnungen“.',
              style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12)),
        ]),
      ),
    );
  }
}
