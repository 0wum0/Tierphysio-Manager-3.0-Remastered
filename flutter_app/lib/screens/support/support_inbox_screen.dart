import 'dart:async';

import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';

import '../../app/app_shell.dart';
import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../ui/kit.dart';
import 'support_common.dart';
import 'support_compose.dart';

/// Support-Posteingang: eigene Anfragen + Neuigkeiten vom TheraPano-Team.
/// Gleicher Funktionsumfang wie der Web-Messenger (Suche, Filter, Ungelesen, Polling).
class SupportInboxScreen extends StatefulWidget {
  const SupportInboxScreen({super.key});

  @override
  State<SupportInboxScreen> createState() => _SupportInboxScreenState();
}

class _SupportInboxScreenState extends State<SupportInboxScreen> {
  final _api = ApiService();
  final _search = TextEditingController();
  List<Map<String, dynamic>> _items = [];
  bool _loading = true;
  String? _error;
  String _filter = 'all';
  Timer? _poll;

  @override
  void initState() {
    super.initState();
    _load();
    _poll = Timer.periodic(const Duration(seconds: 20), (_) => _load(silent: true));
  }

  @override
  void dispose() {
    _poll?.cancel();
    _search.dispose();
    super.dispose();
  }

  Future<void> _load({bool silent = false}) async {
    if (!silent && _items.isEmpty) setState(() => _loading = true);
    try {
      final d = await _api.supportList();
      final items = ((d['items'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();
      if (!mounted) return;
      setState(() {
        _items = items;
        _error = null;
        _loading = false;
      });
      try {
        context.read<ShellBadges>().update((b) => b.support = Fmt.int0(d['unread']));
      } catch (_) {}
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        if (!silent || _items.isEmpty) _error = e is ApiException ? e.message : 'Support konnte nicht geladen werden.';
      });
    }
  }

  bool _isDone(Map m) => m['status'] == 'resolved' || m['status'] == 'closed';

  List<Map<String, dynamic>> _visible(bool broadcast) {
    final q = _search.text.trim().toLowerCase();
    return _items.where((it) {
      if ((it['type'] == 'broadcast') != broadcast) return false;
      final unread = Fmt.int0(it['unread_replies']) > 0;
      if (!broadcast) {
        if (_filter == 'unread' && !unread) return false;
        if (_filter == 'open' && _isDone(it)) return false;
        if (_filter == 'done' && !_isDone(it)) return false;
      } else if (_filter == 'unread' && !unread) {
        return false;
      }
      if (q.isNotEmpty) {
        final hay = '${it['subject'] ?? ''} ${it['last_message'] ?? ''} #${it['id']} ${SupportLabels.type[it['type']] ?? ''}'.toLowerCase();
        if (!hay.contains(q)) return false;
      }
      return true;
    }).toList();
  }

  Future<void> _new() async {
    final id = await SupportComposeSheet.open(context);
    if (id == null || !mounted) return;
    tpToast(context, 'Anfrage gesendet – wir melden uns!');
    await _load(silent: true);
    if (mounted) _openThread(id);
  }

  Future<void> _openThread(int id) async {
    await context.push('/support/$id');
    if (mounted) _load(silent: true);
  }

  @override
  Widget build(BuildContext context) {
    final mine = _visible(false);
    final news = _filter == 'open' || _filter == 'done' ? <Map<String, dynamic>>[] : _visible(true);
    final unread = _items.fold<int>(0, (s, e) => s + Fmt.int0(e['unread_replies']));
    final openCount = _items.where((e) => e['type'] != 'broadcast' && !_isDone(e)).length;

    return Scaffold(
      floatingActionButton: FloatingActionButton.extended(
        heroTag: 'support_new',
        onPressed: _new,
        icon: const Icon(Icons.edit_rounded),
        label: const Text('Neue Anfrage'),
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: CustomScrollView(
          physics: const AlwaysScrollableScrollPhysics(),
          slivers: [
            TpSliverHeader(
              title: 'Support',
              subtitle: unread > 0 ? '$unread neue Antwort${unread == 1 ? '' : 'en'}' : 'Direkt zum TheraPano-Team',
              actions: [IconButton(onPressed: _load, icon: const Icon(Icons.refresh_rounded))],
            ),
            SliverToBoxAdapter(child: _Hero(open: openCount, unread: unread, onNew: _new)),
            SliverToBoxAdapter(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 12, 16, 4),
                child: TpSearchField(controller: _search, hint: 'Anfragen durchsuchen …', onChanged: (_) => setState(() {})),
              ),
            ),
            SliverToBoxAdapter(
              child: SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                padding: const EdgeInsets.fromLTRB(16, 6, 16, 2),
                child: Row(children: [
                  for (final f in const [('all', 'Alle'), ('unread', 'Ungelesen'), ('open', 'Offen'), ('done', 'Erledigt')])
                    Padding(
                      padding: const EdgeInsets.only(right: 8),
                      child: ChoiceChip(
                        label: Text(f.$2),
                        selected: _filter == f.$1,
                        onSelected: (_) => setState(() => _filter = f.$1),
                        showCheckmark: false,
                      ),
                    ),
                ]),
              ),
            ),
            if (_loading)
              const SliverToBoxAdapter(child: TpSkeleton(rows: 5))
            else if (_error != null)
              SliverFillRemaining(hasScrollBody: false, child: TpError(message: _error!, onRetry: _load))
            else if (mine.isEmpty && news.isEmpty)
              SliverFillRemaining(
                hasScrollBody: false,
                child: TpEmpty(
                  icon: Icons.forum_outlined,
                  title: _items.isEmpty ? 'Noch keine Anfragen' : 'Nichts gefunden',
                  text: _items.isEmpty ? 'Fehler entdeckt, Frage oder Idee? Schreib uns – wir helfen gern.' : 'Passe Suche oder Filter an.',
                  actionLabel: _items.isEmpty ? 'Neue Anfrage' : null,
                  onAction: _items.isEmpty ? _new : null,
                ),
              )
            else ...[
              if (news.isNotEmpty) ...[
                const SliverToBoxAdapter(child: TpSection('Neuigkeiten')),
                SliverList.list(children: [for (final n in news) _Tile(item: n, onTap: () => _openThread(Fmt.int0(n['id'])))]),
              ],
              if (mine.isNotEmpty) ...[
                _SectionSliver(title: 'Meine Anfragen', count: mine.length),
                SliverList.list(children: [for (final m in mine) _Tile(item: m, onTap: () => _openThread(Fmt.int0(m['id'])))]),
              ],
            ],
            const SliverToBoxAdapter(child: SizedBox(height: 120)),
          ],
        ),
      ),
    );
  }
}

class _SectionSliver extends StatelessWidget {
  final String title;
  final int count;
  const _SectionSliver({required this.title, required this.count});

  @override
  Widget build(BuildContext context) => SliverToBoxAdapter(child: TpSection('$title ($count)'));
}

class _Hero extends StatelessWidget {
  final int open, unread;
  final VoidCallback onNew;
  const _Hero({required this.open, required this.unread, required this.onNew});

  @override
  Widget build(BuildContext context) {
    return TpCard(
      gradient: AppTheme.brandGradient,
      margin: const EdgeInsets.fromLTRB(16, 4, 16, 4),
      onTap: onNew,
      child: Row(children: [
        Container(
          width: 52,
          height: 52,
          decoration: BoxDecoration(color: Colors.white.withValues(alpha: 0.2), borderRadius: BorderRadius.circular(18)),
          child: const Icon(Icons.support_agent_rounded, color: Colors.white, size: 28),
        ),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            const Text('Wie können wir helfen?', style: TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 17)),
            const SizedBox(height: 2),
            Text(
              open == 0
                  ? 'Fehler, Fragen, Ideen – schreib uns einfach.'
                  : '$open offene Anfrage${open == 1 ? '' : 'n'}${unread > 0 ? ' · $unread ungelesen' : ''}',
              style: const TextStyle(color: Colors.white70, fontSize: 13),
            ),
          ]),
        ),
        const Icon(Icons.add_circle_rounded, color: Colors.white, size: 28),
      ]),
    );
  }
}

class _Tile extends StatelessWidget {
  final Map<String, dynamic> item;
  final VoidCallback onTap;
  const _Tile({required this.item, required this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final type = (item['type'] ?? 'other').toString();
    final st = (item['status'] ?? 'open').toString();
    final unread = Fmt.int0(item['unread_replies']);
    final last = Fmt.parse(item['last_at'] ?? item['created_at']);
    final when = last == null
        ? ''
        : (DateTime.now().difference(last).inHours < 20 && last.day == DateTime.now().day ? Fmt.time(last) : Fmt.relDay(last));
    var preview = (item['last_message'] ?? '').toString().replaceAll('\n', ' ').trim();
    if (preview.isEmpty) preview = '📎 Anhang';
    final fromSupport = item['last_sender'] == 'admin';
    final isBc = type == 'broadcast';

    return TpCard(
      margin: const EdgeInsets.fromLTRB(16, 0, 16, 8),
      padding: const EdgeInsets.all(14),
      onTap: onTap,
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        SupportTypeAvatar(type),
        const SizedBox(width: 12),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(
                child: Text(
                  SupportLabels.title(item),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(fontWeight: unread > 0 ? FontWeight.w800 : FontWeight.w700, fontSize: 15),
                ),
              ),
              const SizedBox(width: 8),
              Text(when,
                  style: TextStyle(
                    fontSize: 12,
                    color: unread > 0 ? cs.primary : cs.onSurfaceVariant,
                    fontWeight: unread > 0 ? FontWeight.w700 : FontWeight.w500,
                  )),
            ]),
            const SizedBox(height: 3),
            Row(children: [
              Expanded(
                child: Text(
                  '${fromSupport && !isBc ? 'Support: ' : (!fromSupport && Fmt.int0(item['reply_count']) > 0 ? 'Du: ' : '')}$preview',
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    fontSize: 13,
                    height: 1.3,
                    color: unread > 0 ? cs.onSurface : cs.onSurfaceVariant,
                    fontWeight: unread > 0 ? FontWeight.w600 : FontWeight.w400,
                  ),
                ),
              ),
              if (unread > 0) ...[
                const SizedBox(width: 8),
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 7, vertical: 2),
                  decoration: BoxDecoration(color: cs.primary, borderRadius: BorderRadius.circular(99)),
                  child: Text('$unread', style: const TextStyle(color: Colors.white, fontSize: 11.5, fontWeight: FontWeight.w800)),
                ),
              ],
            ]),
            const SizedBox(height: 8),
            Wrap(spacing: 6, runSpacing: 4, children: [
              if (!isBc) TpPill(SupportLabels.status[st] ?? st, color: SupportLabels.statusColor(st)),
              TpPill(SupportLabels.type[type] ?? type, color: SupportLabels.typeColor(type)),
              if (!isBc) TpPill('#${item['id']}', color: cs.onSurfaceVariant),
            ]),
          ]),
        ),
      ]),
    );
  }
}
