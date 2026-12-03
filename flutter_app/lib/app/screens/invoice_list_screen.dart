import 'dart:async';

import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../ui/kit.dart';

/// Rechnungen: Überblick über Geld, das reinkommt – und das fehlt.
class InvoiceListScreen extends StatefulWidget {
  const InvoiceListScreen({super.key});
  @override
  State<InvoiceListScreen> createState() => _InvoiceListScreenState();
}

class _InvoiceListScreenState extends State<InvoiceListScreen> {
  final _api = ApiService();
  final _q = TextEditingController();
  final _scroll = ScrollController();
  Timer? _debounce;

  Map<String, dynamic>? _stats;
  final List<Map<String, dynamic>> _items = [];
  String _status = '';
  int _page = 1, _total = 0;
  bool _loading = false, _done = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _loadStats();
    _load(reset: true);
    _scroll.addListener(() {
      if (_scroll.position.pixels > _scroll.position.maxScrollExtent - 600) _load();
    });
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _q.dispose();
    _scroll.dispose();
    super.dispose();
  }

  Future<void> _loadStats() async {
    try {
      final s = await _api.invoiceStats();
      if (mounted) setState(() => _stats = s);
    } catch (_) {}
  }

  Future<void> _load({bool reset = false}) async {
    if (_loading || (!reset && _done)) return;
    setState(() {
      _loading = true;
      if (reset) {
        _page = 1;
        _done = false;
        _error = null;
      }
    });
    try {
      final r = await _api.invoices(page: _page, perPage: 30, status: _status, search: _q.text.trim());
      final list = ((r['items'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
      if (!mounted) return;
      setState(() {
        if (reset) _items.clear();
        _items.addAll(list);
        _total = Fmt.int0(r['total']);
        _done = list.length < 30 || _items.length >= _total;
        _page++;
        _loading = false;
      });
    } catch (e) {
      if (mounted) setState(() {
        _loading = false;
        _error = e.toString();
      });
    }
  }

  Future<void> _refresh() async {
    await Future.wait([_loadStats(), _load(reset: true)]);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: RefreshIndicator(
        onRefresh: _refresh,
        edgeOffset: 120,
        child: CustomScrollView(controller: _scroll, slivers: [
          TpSliverHeader(
            title: 'Rechnungen',
            subtitle: _total > 0 ? '$_total Rechnungen' : null,
            actions: [
              PopupMenuButton<String>(
                tooltip: 'Mehr',
                onSelected: (v) => context.go(v),
                itemBuilder: (_) => const [
                  PopupMenuItem(value: '/mahnungen', child: Text('Mahnungen & Erinnerungen')),
                  PopupMenuItem(value: '/steuerexport', child: Text('Steuerexport')),
                ],
              ),
              IconButton(
                tooltip: 'Neue Rechnung',
                onPressed: () async {
                  await context.push('/rechnungen/neu');
                  _refresh();
                },
                icon: const Icon(Icons.add_rounded),
              ),
            ],
          ),
          SliverToBoxAdapter(child: _Summary(stats: _stats, onFilter: (s) {
            setState(() => _status = s);
            _load(reset: true);
          })),
          SliverToBoxAdapter(
            child: Padding(
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
              child: TpSearchField(
                controller: _q,
                hint: 'Nummer, Halter oder Patient …',
                onChanged: (_) {
                  setState(() {});
                  _debounce?.cancel();
                  _debounce = Timer(const Duration(milliseconds: 300), () => _load(reset: true));
                },
              ),
            ),
          ),
          SliverToBoxAdapter(
            child: SizedBox(
              height: 44,
              child: ListView(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.symmetric(horizontal: 16),
                children: [
                  for (final s in const ['', 'open', 'overdue', 'paid', 'draft', 'cancelled'])
                    Padding(
                      padding: const EdgeInsets.only(right: 8),
                      child: ChoiceChip(
                        selected: _status == s,
                        avatar: s.isEmpty ? null : CircleAvatar(radius: 4, backgroundColor: TpStatus.invoiceColor(s)),
                        label: Text(s.isEmpty ? 'Alle' : TpStatus.invoiceLabel(s)),
                        onSelected: (_) {
                          setState(() => _status = s);
                          _load(reset: true);
                        },
                      ),
                    ),
                ],
              ),
            ),
          ),
          if (_items.isEmpty && _loading)
            const SliverToBoxAdapter(child: TpSkeleton(rows: 6, height: 76))
          else if (_items.isEmpty && _error != null)
            SliverToBoxAdapter(child: TpError(message: _error!, onRetry: () => _load(reset: true)))
          else if (_items.isEmpty)
            SliverToBoxAdapter(
              child: TpEmpty(
                icon: Icons.receipt_long_rounded,
                title: 'Keine Rechnungen',
                text: _status.isEmpty && _q.text.isEmpty ? 'Erstelle deine erste Rechnung – auch direkt aus Terminen.' : 'Für diesen Filter gibt es nichts.',
                actionLabel: _status.isEmpty && _q.text.isEmpty ? 'Rechnung schreiben' : null,
                onAction: () => context.push('/rechnungen/neu'),
              ),
            )
          else
            SliverList.builder(
              itemCount: _items.length + (_done ? 0 : 1),
              itemBuilder: (_, i) {
                if (i >= _items.length) {
                  return const Padding(padding: EdgeInsets.all(20), child: Center(child: CircularProgressIndicator()));
                }
                return _InvoiceCard(inv: _items[i], onReturn: _refresh);
              },
            ),
          const SliverToBoxAdapter(child: SizedBox(height: 140)),
        ]),
      ),
    );
  }
}

class _Summary extends StatelessWidget {
  final Map<String, dynamic>? stats;
  final ValueChanged<String> onFilter;
  const _Summary({required this.stats, required this.onFilter});

  @override
  Widget build(BuildContext context) {
    final s = stats ?? const {};
    return SizedBox(
      height: 132,
      child: ListView(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.fromLTRB(16, 4, 16, 4),
        children: [
          _SumCard(
            gradient: AppTheme.brandGradient,
            label: 'Bezahlt diesen Monat',
            value: Fmt.euro(s['revenue_month'], round: true),
            sub: '${Fmt.int0(s['paid_count'])} bezahlt insgesamt',
            icon: Icons.savings_rounded,
            onTap: () => onFilter('paid'),
          ),
          _SumCard(
            color: AppTheme.warning,
            label: 'Offen',
            value: Fmt.euro(s['open_amount'], round: true),
            sub: '${Fmt.int0(s['open_count'])} Rechnungen',
            icon: Icons.hourglass_bottom_rounded,
            onTap: () => onFilter('open'),
          ),
          _SumCard(
            color: AppTheme.danger,
            label: 'Überfällig',
            value: Fmt.euro(s['overdue_amount'], round: true),
            sub: '${Fmt.int0(s['overdue_count'])} Rechnungen',
            icon: Icons.warning_amber_rounded,
            onTap: () => onFilter('overdue'),
          ),
        ],
      ),
    );
  }
}

class _SumCard extends StatelessWidget {
  final Gradient? gradient;
  final Color? color;
  final String label, value, sub;
  final IconData icon;
  final VoidCallback onTap;
  const _SumCard({this.gradient, this.color, required this.label, required this.value, required this.sub, required this.icon, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final onGradient = gradient != null;
    final fg = onGradient ? Colors.white : cs.onSurface;
    final sfg = onGradient ? Colors.white70 : cs.onSurfaceVariant;
    return SizedBox(
      width: 200,
      child: TpCard(
        gradient: gradient,
        margin: const EdgeInsets.only(right: 10),
        onTap: onTap,
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Row(children: [
            onGradient ? Icon(icon, color: Colors.white, size: 22) : TpIconBadge(icon, color: color!, size: 32),
            const Spacer(),
            Icon(Icons.chevron_right_rounded, color: sfg, size: 18),
          ]),
          const Spacer(),
          FittedBox(
            fit: BoxFit.scaleDown,
            alignment: Alignment.centerLeft,
            child: Text(value, style: TextStyle(color: fg, fontSize: 22, fontWeight: FontWeight.w800, letterSpacing: -0.5)),
          ),
          Text(label, style: TextStyle(color: fg, fontWeight: FontWeight.w600, fontSize: 13)),
          Text(sub, style: TextStyle(color: sfg, fontSize: 11.5)),
        ]),
      ),
    );
  }
}

class _InvoiceCard extends StatelessWidget {
  final Map<String, dynamic> inv;
  final VoidCallback onReturn;
  const _InvoiceCard({required this.inv, required this.onReturn});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final status = '${inv['status'] ?? ''}';
    final color = TpStatus.invoiceColor(status);
    final days = Fmt.int0(inv['days_overdue']);
    final who = [inv['owner_name'], inv['patient_name']].where((e) => e != null && '$e'.trim().isNotEmpty).join(' · ');

    return TpCard(
      padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
      onTap: () async {
        await context.push('/rechnungen/${inv['id']}');
        onReturn();
      },
      child: Row(children: [
        TpIconBadge(Icons.receipt_long_rounded, color: color, size: 44),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('${inv['invoice_number'] ?? '–'}', style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15.5)),
            if (who.isNotEmpty)
              Text(who, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 13, color: cs.onSurfaceVariant)),
            const SizedBox(height: 4),
            Row(children: [
              TpPill(TpStatus.invoiceLabel(status), color: color),
              const SizedBox(width: 8),
              Flexible(
                child: Text(
                  status == 'overdue' && days > 0 ? 'seit $days Tag${days == 1 ? '' : 'en'}' : Fmt.date(inv['issue_date']),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(fontSize: 12, color: status == 'overdue' ? AppTheme.danger : cs.onSurfaceVariant, fontWeight: FontWeight.w500),
                ),
              ),
            ]),
          ]),
        ),
        const SizedBox(width: 8),
        Text(Fmt.euro(inv['total_gross']),
            style: TextStyle(
              fontWeight: FontWeight.w800,
              fontSize: 16,
              decoration: status == 'cancelled' ? TextDecoration.lineThrough : null,
              color: status == 'cancelled' ? cs.onSurfaceVariant : null,
            )),
      ]),
    );
  }
}
