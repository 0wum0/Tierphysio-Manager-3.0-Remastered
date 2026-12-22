import 'dart:io';

import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:open_file/open_file.dart';
import 'package:path_provider/path_provider.dart';

import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../ui/kit.dart';

/// Anzeige-Text + Farbe für den Status eines Connect-Falls.
(String, Color) connectStatus(String s) => switch (s) {
      'active' => ('Freigegeben', AppTheme.success),
      'awaiting_consent' => ('Wartet auf Halter', AppTheme.warning),
      'revoked' => ('Widerrufen', AppTheme.danger),
      'closed' => ('Abgeschlossen', AppTheme.secondary),
      _ => (s, AppTheme.secondary),
    };

/// TheraPano Connect – Fälle mit Partnerpraxen (Befundaustausch nach Halter-Freigabe).
class ConnectScreen extends StatefulWidget {
  const ConnectScreen({super.key});
  @override
  State<ConnectScreen> createState() => _ConnectScreenState();
}

class _ConnectScreenState extends State<ConnectScreen> {
  final _api = ApiService();
  late Future<Map<String, dynamic>> _f = _api.connectIndex();

  Future<void> _reload() async {
    setState(() { _f = _api.connectIndex(); });
    await _f.catchError((_) => <String, dynamic>{});
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: RefreshIndicator(
        onRefresh: _reload,
        child: FutureBuilder<Map<String, dynamic>>(
          future: _f,
          builder: (context, s) {
            final cases = (s.data?['cases'] as List?) ?? const [];
            return CustomScrollView(slivers: [
              TpSliverHeader(title: 'Connect', subtitle: (s.data?['me'] as Map?)?['name']?.toString() ?? 'Befundaustausch mit Partnerpraxen'),
              if (s.connectionState != ConnectionState.done)
                const SliverToBoxAdapter(child: TpSkeleton(rows: 4))
              else if (s.hasError)
                SliverFillRemaining(hasScrollBody: false, child: TpError(message: s.error.toString(), onRetry: _reload))
              else if (cases.isEmpty)
                const SliverFillRemaining(
                  hasScrollBody: false,
                  child: TpEmpty(
                    icon: Icons.hub_outlined,
                    title: 'Noch keine Fälle',
                    text: 'Fälle legst du in der Web-App unter „Connect“ an. Der Halter gibt den Austausch per Link frei.',
                  ),
                )
              else
                SliverList.builder(
                  itemCount: cases.length,
                  itemBuilder: (_, i) => _CaseTile(c: Map<String, dynamic>.from(cases[i] as Map), onBack: _reload),
                ),
              const SliverToBoxAdapter(child: SizedBox(height: 120)),
            ]);
          },
        ),
      ),
    );
  }
}

class _CaseTile extends StatelessWidget {
  final Map<String, dynamic> c;
  final VoidCallback onBack;
  const _CaseTile({required this.c, required this.onBack});

  @override
  Widget build(BuildContext context) {
    final (label, color) = connectStatus('${c['status']}');
    final newCount = (c['new_count'] as num?)?.toInt() ?? 0;
    return TpCard(
      margin: const EdgeInsets.fromLTRB(16, 6, 16, 6),
      onTap: () async {
        await context.push('/connect/${c['id']}');
        onBack();
      },
      child: Row(children: [
        Badge(
          isLabelVisible: newCount > 0,
          label: Text('$newCount'),
          child: TpIconBadge(c['is_origin'] == true ? Icons.north_east_rounded : Icons.south_west_rounded, color: color),
        ),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('${c['animal_name'] ?? '—'}', maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
            const SizedBox(height: 2),
            Text(
              '${c['is_origin'] == true ? 'an' : 'von'} ${c['other_name']} · ${c['doc_count'] ?? 0} Dokument(e)',
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(fontSize: 13, color: Theme.of(context).colorScheme.onSurfaceVariant),
            ),
            const SizedBox(height: 6),
            FittedBox(fit: BoxFit.scaleDown, alignment: Alignment.centerLeft, child: TpPill(label, color: color)),
          ]),
        ),
      ]),
    );
  }
}

/// Ein Fall: Freigabe-Status, PDF-Befunde beider Praxen, Upload.
class ConnectCaseScreen extends StatefulWidget {
  final int id;
  const ConnectCaseScreen({super.key, required this.id});
  @override
  State<ConnectCaseScreen> createState() => _ConnectCaseScreenState();
}

class _ConnectCaseScreenState extends State<ConnectCaseScreen> {
  final _api = ApiService();
  late Future<Map<String, dynamic>> _f = _api.connectCase(widget.id);
  bool _busy = false;

  Future<void> _reload() async {
    setState(() { _f = _api.connectCase(widget.id); });
    await _f.catchError((_) => <String, dynamic>{});
  }

  Future<void> _open(Map d) async {
    setState(() => _busy = true);
    try {
      final dir = await getTemporaryDirectory();
      final safe = '${d['filename']}'.replaceAll(RegExp(r'[^A-Za-z0-9._-]'), '_');
      final f = File('${dir.path}/connect_${widget.id}_${d['id']}_$safe');
      await _api.connectDownload(widget.id, (d['id'] as num).toInt(), f);
      await OpenFile.open(f.path);
      _reload();
    } catch (e) {
      if (mounted) tpToast(context, '$e', error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _upload() async {
    final r = await FilePicker.platform.pickFiles(type: FileType.custom, allowedExtensions: ['pdf']);
    final path = r?.files.single.path;
    if (path == null || !mounted) return;
    final ctrl = TextEditingController(text: r!.files.single.name.replaceAll(RegExp(r'\.pdf$', caseSensitive: false), ''));
    final title = await showDialog<String>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('Befund senden'),
        content: TextField(controller: ctrl, decoration: const InputDecoration(labelText: 'Titel')),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c), child: const Text('Abbrechen')),
          FilledButton(onPressed: () => Navigator.pop(c, ctrl.text.trim()), child: const Text('Senden')),
        ],
      ),
    );
    if (title == null || !mounted) return;
    setState(() => _busy = true);
    try {
      await _api.connectUpload(widget.id, File(path), title);
      if (mounted) tpToast(context, 'Befund an die Partnerpraxis gesendet.');
      await _reload();
    } catch (e) {
      if (mounted) tpToast(context, '$e', error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return FutureBuilder<Map<String, dynamic>>(
      future: _f,
      builder: (context, s) {
        final c = (s.data?['case'] as Map?) ?? const {};
        final docs = (s.data?['documents'] as List?) ?? const [];
        final open = c['exchange_open'] == true;
        final (label, color) = connectStatus('${c['status'] ?? ''}');
        return Scaffold(
          floatingActionButton: open
              ? FloatingActionButton.extended(
                  onPressed: _busy ? null : _upload,
                  icon: const Icon(Icons.upload_file_rounded),
                  label: const Text('PDF senden'),
                )
              : null,
          body: RefreshIndicator(
            onRefresh: _reload,
            child: CustomScrollView(slivers: [
              TpSliverHeader(title: '${c['animal_name'] ?? 'Fall'}', subtitle: c.isEmpty ? null : '${c['is_origin'] == true ? 'Mit' : 'Von'} ${c['other_name']}'),
              if (_busy) const SliverToBoxAdapter(child: LinearProgressIndicator()),
              if (s.connectionState != ConnectionState.done)
                const SliverToBoxAdapter(child: TpSkeleton(rows: 3))
              else if (s.hasError)
                SliverFillRemaining(hasScrollBody: false, child: TpError(message: s.error.toString(), onRetry: _reload))
              else ...[
                SliverToBoxAdapter(
                  child: TpCard(
                    margin: const EdgeInsets.fromLTRB(16, 8, 16, 4),
                    child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Wrap(spacing: 8, runSpacing: 6, crossAxisAlignment: WrapCrossAlignment.center, children: [
                        TpPill(label, color: color),
                        if (c['animal_species'] != null) Text('${c['animal_species']}'),
                      ]),
                      if ((c['purpose'] ?? '').toString().isNotEmpty) ...[
                        const SizedBox(height: 10),
                        Text('Zweck', style: TextStyle(fontSize: 12, color: cs.onSurfaceVariant)),
                        Text('${c['purpose']}'),
                      ],
                      if (c['owner_name'] != null) ...[
                        const SizedBox(height: 10),
                        Text('Halter', style: TextStyle(fontSize: 12, color: cs.onSurfaceVariant)),
                        Text('${c['owner_name']}'),
                      ],
                      const SizedBox(height: 10),
                      Text(
                        open
                            ? 'Der Halter hat den Austausch freigegeben. Jeder Abruf wird protokolliert.'
                            : 'Kein Austausch möglich: Die Freigabe des Halters fehlt, wurde widerrufen oder der Fall ist abgeschlossen.',
                        style: TextStyle(fontSize: 13, color: open ? cs.onSurfaceVariant : AppTheme.danger),
                      ),
                    ]),
                  ),
                ),
                const SliverToBoxAdapter(child: TpSection('Befunde (PDF)')),
                if (docs.isEmpty)
                  SliverToBoxAdapter(
                    child: Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 8),
                      child: Text(open ? 'Noch keine Befunde ausgetauscht.' : 'Dokumente sind gesperrt.', style: TextStyle(color: cs.onSurfaceVariant)),
                    ),
                  )
                else
                  SliverList.builder(
                    itemCount: docs.length,
                    itemBuilder: (_, i) {
                      final d = Map<String, dynamic>.from(docs[i] as Map);
                      final own = d['own'] == true;
                      final seen = d['seen_by_partner_at'] != null;
                      return TpRow(
                        icon: Icons.picture_as_pdf_rounded,
                        color: own ? AppTheme.secondary : AppTheme.danger,
                        title: '${d['title']}',
                        subtitle: '${own ? 'Gesendet' : 'Empfangen'} · ${Fmt.date(d['created_at'])}'
                            '${own ? (seen ? ' · von Partner geöffnet' : ' · noch ungelesen') : (seen ? '' : ' · neu')}',
                        onTap: _busy ? null : () => _open(d),
                      );
                    },
                  ),
              ],
              const SliverToBoxAdapter(child: SizedBox(height: 140)),
            ]),
          ),
        );
      },
    );
  }
}
