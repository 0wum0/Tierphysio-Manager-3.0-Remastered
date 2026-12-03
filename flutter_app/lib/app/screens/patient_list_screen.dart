import 'dart:async';

import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';

import '../../core/terminology.dart';
import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../services/auth_service.dart';
import '../../ui/kit.dart';

/// Patientenliste mit Sofortsuche und endlosem Scrollen.
class PatientListScreen extends StatefulWidget {
  const PatientListScreen({super.key});
  @override
  State<PatientListScreen> createState() => _PatientListScreenState();
}

class _PatientListScreenState extends State<PatientListScreen> {
  final _api = ApiService();
  final _q = TextEditingController();
  final _scroll = ScrollController();
  Timer? _debounce;

  final List<Map<String, dynamic>> _items = [];
  int _page = 1, _total = 0;
  bool _loading = false, _done = false;
  String? _error;
  String _filter = '';

  @override
  void initState() {
    super.initState();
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
      final r = await _api.get('/patients', query: {
        'page': _page,
        'per_page': 30,
        if (_q.text.trim().isNotEmpty) 'search': _q.text.trim(),
        if (_filter.isNotEmpty) 'filter': _filter,
      });
      final m = Map<String, dynamic>.from(r as Map);
      final list = ((m['items'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
      if (!mounted) return;
      setState(() {
        if (reset) _items.clear();
        _items.addAll(list);
        _total = Fmt.int0(m['total']);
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

  @override
  Widget build(BuildContext context) {
    final term = Terminology(isTrainer: context.watch<AuthService>().isTrainer);
    final cs = Theme.of(context).colorScheme;

    return Scaffold(
      body: RefreshIndicator(
        onRefresh: () => _load(reset: true),
        edgeOffset: 120,
        child: CustomScrollView(
          controller: _scroll,
          slivers: [
            TpSliverHeader(
              title: term.patientPlural,
              subtitle: _total > 0 ? '$_total insgesamt' : null,
              actions: [
                IconButton(
                  tooltip: term.ownerPlural,
                  onPressed: () => context.go('/tierhalter'),
                  icon: const Icon(Icons.people_outline_rounded),
                ),
                IconButton(
                  tooltip: term.newPatient,
                  onPressed: () async {
                    await context.push('/patienten/neu');
                    _load(reset: true);
                  },
                  icon: const Icon(Icons.add_rounded),
                ),
              ],
            ),
            SliverToBoxAdapter(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 4, 16, 8),
                child: TpSearchField(
                  controller: _q,
                  hint: 'Name, Rasse oder ${term.ownerSingular} …',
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
                    for (final f in const [('', 'Alle'), ('aktiv', 'Aktiv'), ('in_behandlung', 'In Behandlung'), ('kontrolltermin', 'Kontrolltermin'), ('schmerzfrei', 'Schmerzfrei'), ('inaktiv', 'Inaktiv')])
                      Padding(
                        padding: const EdgeInsets.only(right: 8),
                        child: ChoiceChip(
                          selected: _filter == f.$1,
                          label: Text(f.$2),
                          onSelected: (_) {
                            setState(() => _filter = f.$1);
                            _load(reset: true);
                          },
                        ),
                      ),
                  ],
                ),
              ),
            ),
            if (_items.isEmpty && _loading)
              const SliverToBoxAdapter(child: TpSkeleton(rows: 7, height: 72))
            else if (_items.isEmpty && _error != null)
              SliverToBoxAdapter(child: TpError(message: _error!, onRetry: () => _load(reset: true)))
            else if (_items.isEmpty)
              SliverToBoxAdapter(
                child: TpEmpty(
                  icon: Icons.pets_rounded,
                  title: term.patientsFoundEmpty(),
                  text: _q.text.isEmpty ? 'Lege deinen ersten ${term.patientSingular} an.' : 'Versuche einen anderen Suchbegriff.',
                  actionLabel: _q.text.isEmpty ? term.newPatient : null,
                  onAction: () => context.push('/patienten/neu'),
                ),
              )
            else
              SliverList.builder(
                itemCount: _items.length + (_done ? 0 : 1),
                itemBuilder: (_, i) {
                  if (i >= _items.length) {
                    return const Padding(padding: EdgeInsets.all(20), child: Center(child: CircularProgressIndicator()));
                  }
                  final p = _items[i];
                  return _PatientCard(p: p, cs: cs, onReturn: () => _load(reset: true));
                },
              ),
            const SliverToBoxAdapter(child: SizedBox(height: 140)),
          ],
        ),
      ),
    );
  }
}

class _PatientCard extends StatelessWidget {
  final Map<String, dynamic> p;
  final ColorScheme cs;
  final VoidCallback onReturn;
  const _PatientCard({required this.p, required this.cs, required this.onReturn});

  int? _age() {
    final b = Fmt.parse(p['birth_date']);
    if (b == null) return null;
    final now = DateTime.now();
    var y = now.year - b.year;
    if (now.month < b.month || (now.month == b.month && now.day < b.day)) y--;
    return y < 0 ? null : y;
  }

  @override
  Widget build(BuildContext context) {
    final name = '${p['name'] ?? ''}';
    final age = _age();
    final status = '${p['status'] ?? 'active'}';
    final meta = [
      p['species'],
      p['breed'],
      if (age != null) '$age ${age == 1 ? 'Jahr' : 'Jahre'}',
    ].where((e) => e != null && '$e'.trim().isNotEmpty).join(' · ');

    return TpCard(
      padding: const EdgeInsets.fromLTRB(12, 12, 10, 12),
      onTap: () async {
        await context.push('/patienten/${p['id']}');
        onReturn();
      },
      child: Row(children: [
        Hero(tag: 'patient-${p['id']}', child: TpPhotoAvatar(name: name, photoPath: p['photo_url'] as String?, size: 52)),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Flexible(child: Text(name, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16))),
              if (status == 'verstorben') ...[const SizedBox(width: 6), const Text('🕊️')],
              if (status == 'in_behandlung') ...[const SizedBox(width: 6), const TpPill('in Behandlung', color: AppTheme.primary)],
              if (status == 'kontrolltermin') ...[const SizedBox(width: 6), const TpPill('Kontrolle', color: AppTheme.warning)],
              if (status == 'inaktiv') ...[const SizedBox(width: 6), const TpPill('inaktiv', color: Colors.blueGrey)],
            ]),
            if (meta.isNotEmpty)
              Text(meta, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 13, color: cs.onSurfaceVariant)),
            if ('${p['owner_name'] ?? ''}'.trim().isNotEmpty)
              Padding(
                padding: const EdgeInsets.only(top: 2),
                child: Row(children: [
                  Icon(Icons.person_outline_rounded, size: 14, color: cs.onSurfaceVariant),
                  const SizedBox(width: 4),
                  Expanded(
                    child: Text('${p['owner_name']}',
                        maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 12.5, color: cs.onSurfaceVariant)),
                  ),
                ]),
              ),
          ]),
        ),
        Icon(Icons.chevron_right_rounded, color: cs.onSurfaceVariant),
      ]),
    );
  }
}

/// Farbakzent je Tierart (für spätere Erweiterungen genutzt).
Color speciesColor(String? s) {
  final v = (s ?? '').toLowerCase();
  if (v.contains('hund')) return AppTheme.primary;
  if (v.contains('katze')) return AppTheme.secondary;
  if (v.contains('pferd')) return AppTheme.tertiary;
  return AppTheme.accent;
}
