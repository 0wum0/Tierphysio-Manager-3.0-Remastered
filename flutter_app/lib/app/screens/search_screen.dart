import 'dart:async';

import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';

import '../../core/navigation.dart';
import '../../core/terminology.dart';
import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../services/auth_service.dart';
import '../../services/feature_service.dart';
import '../../ui/kit.dart';

/// Globale Suche – findet Patienten, Halter, Rechnungen, Termine und Bereiche.
class GlobalSearchScreen extends StatefulWidget {
  const GlobalSearchScreen({super.key});
  @override
  State<GlobalSearchScreen> createState() => _GlobalSearchScreenState();
}

class _GlobalSearchScreenState extends State<GlobalSearchScreen> {
  final _api = ApiService();
  final _q = TextEditingController();
  Timer? _debounce;
  List<dynamic> _results = [];
  bool _loading = false;

  @override
  void dispose() {
    _debounce?.cancel();
    _q.dispose();
    super.dispose();
  }

  Future<void> _search() async {
    final q = _q.text.trim();
    if (q.length < 2) {
      setState(() => _results = []);
      return;
    }
    setState(() => _loading = true);
    try {
      final r = await _api.globalSearch(q);
      if (mounted && _q.text.trim() == q) setState(() => _results = r);
    } catch (_) {}
    if (mounted) setState(() => _loading = false);
  }

  (IconData, Color, String) _meta(String type, Terminology term) => switch (type) {
        'patient' => (Icons.pets_rounded, AppTheme.primary, term.patientPlural),
        'owner' => (Icons.person_rounded, AppTheme.secondary, term.ownerPlural),
        'invoice' => (Icons.receipt_long_rounded, AppTheme.warning, 'Rechnungen'),
        'appointment' => (Icons.event_rounded, AppTheme.tertiary, 'Termine'),
        _ => (Icons.circle_outlined, Colors.blueGrey, 'Weitere'),
      };

  void _open(Map r) {
    final id = r['id'];
    switch (r['type']) {
      case 'patient':
        context.push('/patienten/$id');
      case 'owner':
        context.push('/tierhalter/$id');
      case 'invoice':
        context.push('/rechnungen/$id');
      case 'appointment':
        context.go('/kalender');
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final auth = context.read<AuthService>();
    final term = Terminology(isTrainer: auth.isTrainer);
    final q = _q.text.trim().toLowerCase();

    // Bereiche der App, die zum Suchbegriff passen („Befehle“)
    final modules = q.length < 2
        ? <NavItem>[]
        : flattenNav(buildNavSections(term: term, isTrainer: auth.isTrainer, connect: context.read<FeatureService>().connect, vet: context.read<FeatureService>().vet)).where((i) => i.label.toLowerCase().contains(q)).toList();

    final grouped = <String, List<Map>>{};
    for (final r in _results) {
      final m = r as Map;
      (grouped['${m['type']}'] ??= []).add(m);
    }

    return Scaffold(
      appBar: AppBar(
        titleSpacing: 0,
        title: Padding(
          padding: const EdgeInsets.only(right: 16),
          child: TpSearchField(
            controller: _q,
            autofocus: true,
            hint: term.searchHint(),
            onChanged: (_) {
              setState(() {});
              _debounce?.cancel();
              _debounce = Timer(const Duration(milliseconds: 280), _search);
            },
          ),
        ),
      ),
      body: q.length < 2
          ? ListView(padding: const EdgeInsets.only(bottom: 40), children: [
              const TpSection('Schnell erreichbar'),
              for (final i in flattenNav(buildNavSections(term: term, isTrainer: auth.isTrainer, connect: context.read<FeatureService>().connect, vet: context.read<FeatureService>().vet)).take(10))
                ListTile(
                  leading: TpIconBadge(i.selectedIcon, color: i.color, size: 36),
                  title: Text(i.label),
                  onTap: () => context.push(i.route),
                ),
            ])
          : ListView(padding: const EdgeInsets.only(bottom: 40), children: [
              if (_loading) const LinearProgressIndicator(minHeight: 2),
              if (modules.isNotEmpty) ...[
                const TpSection('Bereiche'),
                for (final i in modules)
                  ListTile(
                    leading: TpIconBadge(i.selectedIcon, color: i.color, size: 36),
                    title: Text(i.label),
                    trailing: const Icon(Icons.north_east_rounded, size: 18),
                    onTap: () => context.push(i.route),
                  ),
              ],
              for (final e in grouped.entries) ...[
                TpSection(_meta(e.key, term).$3),
                for (final r in e.value)
                  ListTile(
                    leading: e.key == 'patient'
                        ? TpAvatar('${r['title']}', size: 40)
                        : TpIconBadge(_meta(e.key, term).$1, color: _meta(e.key, term).$2, size: 40),
                    title: Text('${r['title']}'),
                    subtitle: '${r['subtitle'] ?? ''}'.isEmpty ? null : Text('${r['subtitle']}', style: TextStyle(color: cs.onSurfaceVariant)),
                    onTap: () => _open(r),
                  ),
              ],
              if (!_loading && grouped.isEmpty && modules.isEmpty)
                const TpEmpty(icon: Icons.search_off_rounded, title: 'Nichts gefunden', text: 'Versuche es mit einem anderen Begriff.'),
            ]),
    );
  }
}
