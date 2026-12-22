import 'dart:io';

import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;
import 'package:open_file/open_file.dart';
import 'package:path_provider/path_provider.dart';

import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../ui/kit.dart';

/// Gemeinsame Texte, Farben und Bausteine des Support-Messengers.
/// Entspricht 1:1 dem Web-Messenger (templates/partials/support_messenger.twig).
class SupportLabels {
  static const status = {
    'open': 'Offen',
    'in_progress': 'In Bearbeitung',
    'resolved': 'Erledigt',
    'closed': 'Geschlossen',
  };
  static const type = {
    'bug': 'Fehler',
    'support': 'Hilfe',
    'feature': 'Idee',
    'question': 'Frage',
    'praise': 'Lob',
    'other': 'Sonstiges',
    'broadcast': 'Neuigkeit',
    'direct': 'Nachricht vom Support',
  };
  static const emoji = {
    'bug': '🐛',
    'support': '🆘',
    'feature': '💡',
    'question': '❓',
    'praise': '⭐',
    'other': '💬',
    'broadcast': '📢',
    'direct': '✉️',
  };

  static Color typeColor(String t) => switch (t) {
        'bug' => AppTheme.danger,
        'support' => AppTheme.warning,
        'feature' => AppTheme.secondary,
        'question' => AppTheme.primary,
        'praise' => AppTheme.success,
        'broadcast' => AppTheme.accent,
        'direct' => AppTheme.accent,
        _ => AppTheme.tertiary,
      };

  static Color statusColor(String s) => switch (s) {
        'resolved' => AppTheme.success,
        'closed' => const Color(0xFF7A7F99),
        'in_progress' => AppTheme.warning,
        _ => AppTheme.primary,
      };

  static String title(Map m) {
    final s = (m['subject'] ?? '').toString().trim();
    if (s.isNotEmpty) return s;
    return '${type[m['type']] ?? 'Anfrage'} #${m['id']}';
  }
}

/// Emoji-Avatar je Anfrage-Typ (wie `.fbx-av` im Web).
class SupportTypeAvatar extends StatelessWidget {
  final String type;
  final double size;
  const SupportTypeAvatar(this.type, {super.key, this.size = 46});

  @override
  Widget build(BuildContext context) {
    final c = SupportLabels.typeColor(type);
    return Container(
      width: size,
      height: size,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: c.withValues(alpha: 0.14),
        borderRadius: BorderRadius.circular(size * 0.34),
      ),
      child: Text(SupportLabels.emoji[type] ?? '💬', style: TextStyle(fontSize: size * 0.45)),
    );
  }
}

/// Token einmal laden und für alle Bilder wiederverwenden.
class SupportAuth {
  static Future<String?>? _token;
  static Future<String?> token() => _token ??= ApiService.getToken();
  static void reset() => _token = null;
}

String supportThumb(String url) => url.contains('?') ? '$url&thumb=1' : '$url?thumb=1';

/// Bild aus dem Support (braucht den Bearer-Header).
class SupportImage extends StatelessWidget {
  final String url;
  final BoxFit fit;
  final bool thumb;
  const SupportImage(this.url, {super.key, this.fit = BoxFit.cover, this.thumb = true});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return FutureBuilder<String?>(
      future: SupportAuth.token(),
      builder: (_, snap) {
        if (snap.connectionState != ConnectionState.done) {
          return Container(color: cs.surfaceContainerHighest);
        }
        return CachedNetworkImage(
          imageUrl: ApiService.mediaUrl(thumb ? supportThumb(url) : url),
          httpHeaders: {if (snap.data != null) 'Authorization': 'Bearer ${snap.data}'},
          fit: fit,
          placeholder: (_, __) => Container(color: cs.surfaceContainerHighest),
          errorWidget: (_, __, ___) => Container(
            color: cs.surfaceContainerHighest,
            alignment: Alignment.center,
            child: Icon(Icons.broken_image_outlined, color: cs.onSurfaceVariant),
          ),
        );
      },
    );
  }
}

/// Dokument herunterladen (mit Token) und mit der passenden App öffnen.
Future<void> openSupportFile(BuildContext context, Map att) async {
  final url = (att['url'] ?? '').toString();
  if (url.isEmpty) return;
  tpToast(context, 'Datei wird geladen …');
  try {
    final token = await SupportAuth.token();
    final res = await http.get(Uri.parse(ApiService.mediaUrl(url)),
        headers: {if (token != null) 'Authorization': 'Bearer $token'}).timeout(const Duration(seconds: 60));
    if (res.statusCode != 200) throw Exception('HTTP ${res.statusCode}');
    final dir = await getTemporaryDirectory();
    final name = (att['name'] ?? 'datei').toString().replaceAll(RegExp(r'[\\/:*?"<>|]'), '_');
    final f = File('${dir.path}/support_$name');
    await f.writeAsBytes(res.bodyBytes);
    final r = await OpenFile.open(f.path);
    if (r.type != ResultType.done && context.mounted) {
      tpToast(context, 'Keine App zum Öffnen dieser Datei gefunden.', error: true);
    }
  } catch (_) {
    if (context.mounted) tpToast(context, 'Datei konnte nicht geladen werden.', error: true);
  }
}

String supportFileSize(dynamic v) {
  final n = Fmt.int0(v);
  if (n <= 0) return '';
  if (n < 1024) return '$n B';
  if (n < 1024 * 1024) return '${(n / 1024).toStringAsFixed(0)} KB';
  return '${(n / 1024 / 1024).toStringAsFixed(1).replaceAll('.', ',')} MB';
}

/// Vollbild-Galerie mit Wischen (Lightbox mit Vor/Zurück wie im Web).
class SupportLightbox extends StatefulWidget {
  final List<Map> images;
  final int initial;
  const SupportLightbox({super.key, required this.images, this.initial = 0});

  static void open(BuildContext context, List<Map> images, int index) {
    Navigator.of(context, rootNavigator: true).push(PageRouteBuilder(
      opaque: false,
      barrierColor: Colors.black,
      pageBuilder: (_, __, ___) => SupportLightbox(images: images, initial: index),
      transitionsBuilder: (_, a, __, child) => FadeTransition(opacity: a, child: child),
    ));
  }

  @override
  State<SupportLightbox> createState() => _SupportLightboxState();
}

class _SupportLightboxState extends State<SupportLightbox> {
  late final PageController _pc = PageController(initialPage: widget.initial);
  late int _i = widget.initial;

  @override
  void dispose() {
    _pc.dispose();
    super.dispose();
  }

  void _go(int d) {
    final n = (_i + d).clamp(0, widget.images.length - 1);
    _pc.animateToPage(n, duration: const Duration(milliseconds: 260), curve: Curves.easeOutCubic);
  }

  @override
  Widget build(BuildContext context) {
    final many = widget.images.length > 1;
    final cur = widget.images[_i];
    return Scaffold(
      backgroundColor: Colors.black,
      body: Stack(children: [
        PageView.builder(
          controller: _pc,
          itemCount: widget.images.length,
          onPageChanged: (i) => setState(() => _i = i),
          itemBuilder: (_, i) => InteractiveViewer(
            maxScale: 5,
            child: Center(child: SupportImage(widget.images[i]['url'].toString(), fit: BoxFit.contain, thumb: false)),
          ),
        ),
        SafeArea(
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
            child: Row(children: [
              IconButton(
                onPressed: () => Navigator.pop(context),
                icon: const Icon(Icons.close_rounded, color: Colors.white),
              ),
              Expanded(
                child: Text(
                  (cur['name'] ?? '').toString(),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w600),
                ),
              ),
              if (many) Text('${_i + 1} / ${widget.images.length}', style: const TextStyle(color: Colors.white70)),
              IconButton(
                tooltip: 'Öffnen / Teilen',
                onPressed: () => openSupportFile(context, cur),
                icon: const Icon(Icons.open_in_new_rounded, color: Colors.white),
              ),
            ]),
          ),
        ),
        if (many && _i > 0)
          Align(
            alignment: Alignment.centerLeft,
            child: _NavBtn(icon: Icons.chevron_left_rounded, onTap: () => _go(-1)),
          ),
        if (many && _i < widget.images.length - 1)
          Align(
            alignment: Alignment.centerRight,
            child: _NavBtn(icon: Icons.chevron_right_rounded, onTap: () => _go(1)),
          ),
      ]),
    );
  }
}

class _NavBtn extends StatelessWidget {
  final IconData icon;
  final VoidCallback onTap;
  const _NavBtn({required this.icon, required this.onTap});

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.all(8),
        child: Material(
          color: Colors.white.withValues(alpha: 0.14),
          shape: const CircleBorder(),
          child: InkWell(
            customBorder: const CircleBorder(),
            onTap: onTap,
            child: Padding(padding: const EdgeInsets.all(8), child: Icon(icon, color: Colors.white, size: 30)),
          ),
        ),
      );
}
