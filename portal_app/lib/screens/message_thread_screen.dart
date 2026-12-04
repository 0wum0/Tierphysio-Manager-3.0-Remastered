import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../core/theme.dart';
import '../ui/kit.dart';

/// Ein Gespräch als Chat.
class MessageThreadScreen extends StatefulWidget {
  final int threadId;
  final String subject;
  const MessageThreadScreen({super.key, required this.threadId, required this.subject});
  @override
  State<MessageThreadScreen> createState() => _MessageThreadScreenState();
}

class _MessageThreadScreenState extends State<MessageThreadScreen> {
  List<Map<String, dynamic>> _messages = [];
  bool _loading = true;
  bool _sending = false;
  Object? _error;
  final _reply = TextEditingController();

  @override
  void initState() {
    super.initState();
    _load();
    _reply.addListener(() => setState(() {}));
  }

  @override
  void dispose() {
    _reply.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final data = await apiOf(context).getThread(widget.threadId);
      if (mounted) {
        setState(() {
          _messages = asMaps(data['messages']);
          _error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _send() async {
    final text = _reply.text.trim();
    if (text.isEmpty || _sending) return;
    setState(() => _sending = true);
    try {
      await apiOf(context).replyThread(widget.threadId, text);
      HapticFeedback.lightImpact();
      _reply.clear();
      await _load();
    } catch (e) {
      if (mounted) toast(context, ErrorState.friendly(e), error: true);
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final msgs = _messages.reversed.toList();

    return Scaffold(
      appBar: AppBar(
        titleSpacing: 0,
        title: Row(children: [
          Container(
            width: 38,
            height: 38,
            decoration: BoxDecoration(gradient: AppTheme.sunset, borderRadius: BorderRadius.circular(14)),
            child: const Icon(Icons.pets_rounded, color: Colors.white, size: 20),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(widget.subject.isEmpty ? 'Nachricht' : widget.subject,
                  maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
              Text('Ihre Praxis', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5, fontWeight: FontWeight.w600)),
            ]),
          ),
        ]),
      ),
      body: Column(children: [
        Expanded(
          child: _loading
              ? const Center(child: CircularProgressIndicator())
              : _error != null && _messages.isEmpty
                  ? ErrorState(message: ErrorState.friendly(_error!), onRetry: _load)
                  : RefreshIndicator(
                      onRefresh: _load,
                      child: ListView.builder(
                        reverse: true,
                        padding: const EdgeInsets.fromLTRB(14, 16, 14, 16),
                        itemCount: msgs.length,
                        itemBuilder: (_, i) {
                          final m = msgs[i];
                          final d = Fmt.parse(m['created_at']);
                          final older = i + 1 < msgs.length ? Fmt.parse(msgs[i + 1]['created_at']) : null;
                          final newDay = d != null && (older == null || older.day != d.day || older.month != d.month || older.year != d.year);
                          return Column(children: [
                            if (newDay)
                              Padding(
                                padding: const EdgeInsets.symmetric(vertical: 14),
                                child: Container(
                                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 5),
                                  decoration: BoxDecoration(color: cs.surfaceContainerHigh, borderRadius: BorderRadius.circular(20)),
                                  child: Text(Fmt.relDay(d),
                                      style: TextStyle(fontSize: 12, fontWeight: FontWeight.w700, color: cs.onSurfaceVariant)),
                                ),
                              ),
                            _Bubble(m: m),
                          ]);
                        },
                      ),
                    ),
        ),
        // ── Eingabe ─────────────────────────────────────────────────
        Container(
          decoration: BoxDecoration(
            color: cs.surface,
            boxShadow: [BoxShadow(color: AppTheme.ink.withValues(alpha: 0.06), blurRadius: 20, offset: const Offset(0, -4))],
          ),
          padding: EdgeInsets.fromLTRB(14, 10, 10, 10 + MediaQuery.paddingOf(context).bottom),
          child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
            Expanded(
              child: TextField(
                controller: _reply,
                minLines: 1,
                maxLines: 5,
                textCapitalization: TextCapitalization.sentences,
                decoration: const InputDecoration(hintText: 'Antwort schreiben …'),
              ),
            ),
            const SizedBox(width: 8),
            AnimatedScale(
              scale: _reply.text.trim().isEmpty ? 0.85 : 1,
              duration: const Duration(milliseconds: 180),
              child: GestureDetector(
                onTap: _send,
                child: Container(
                  width: 52,
                  height: 52,
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    gradient: _reply.text.trim().isEmpty ? null : AppTheme.sunset,
                    color: _reply.text.trim().isEmpty ? cs.surfaceContainerHigh : null,
                  ),
                  child: _sending
                      ? const Padding(padding: EdgeInsets.all(15), child: CircularProgressIndicator(strokeWidth: 2.4, color: Colors.white))
                      : Icon(Icons.send_rounded, color: _reply.text.trim().isEmpty ? cs.onSurfaceVariant : Colors.white),
                ),
              ),
            ),
          ]),
        ),
      ]),
    );
  }
}

class _Bubble extends StatelessWidget {
  final Map<String, dynamic> m;
  const _Bubble({required this.m});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final mine = '${m['sender_type'] ?? ''}' == 'owner';
    final d = Fmt.parse(m['created_at']);
    final sender = '${m['sender_name'] ?? ''}'.trim();
    final maxW = MediaQuery.sizeOf(context).width * 0.78;

    return Align(
      alignment: mine ? Alignment.centerRight : Alignment.centerLeft,
      child: Container(
        constraints: BoxConstraints(maxWidth: maxW),
        margin: const EdgeInsets.only(bottom: 8),
        padding: const EdgeInsets.fromLTRB(16, 11, 16, 9),
        decoration: BoxDecoration(
          gradient: mine ? AppTheme.sunset : null,
          color: mine ? null : cs.surfaceContainerHigh,
          borderRadius: BorderRadius.only(
            topLeft: const Radius.circular(22),
            topRight: const Radius.circular(22),
            bottomLeft: Radius.circular(mine ? 22 : 6),
            bottomRight: Radius.circular(mine ? 6 : 22),
          ),
        ),
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          if (!mine && sender.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(bottom: 3),
              child: Text(sender, style: const TextStyle(color: AppTheme.rose, fontWeight: FontWeight.w800, fontSize: 12.5)),
            ),
          SelectableText('${m['body'] ?? ''}',
              style: TextStyle(color: mine ? Colors.white : cs.onSurface, fontSize: 15, height: 1.4)),
          if (d != null)
            Align(
              alignment: Alignment.centerRight,
              child: Padding(
                padding: const EdgeInsets.only(top: 3),
                child: Text(Fmt.time(d),
                    style: TextStyle(fontSize: 11, color: mine ? Colors.white.withValues(alpha: 0.8) : cs.onSurfaceVariant)),
              ),
            ),
        ]),
      ),
    );
  }
}
