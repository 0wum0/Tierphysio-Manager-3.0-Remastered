import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../core/theme.dart';
import '../ui/kit.dart';

/// Neue Nachricht an die Praxis. Gibt `true` zurück, wenn gesendet.
class NewMessageScreen extends StatefulWidget {
  const NewMessageScreen({super.key});
  @override
  State<NewMessageScreen> createState() => _NewMessageScreenState();
}

class _NewMessageScreenState extends State<NewMessageScreen> {
  final _form = GlobalKey<FormState>();
  final _subject = TextEditingController();
  final _body = TextEditingController();
  bool _sending = false;

  static const _ideas = ['Terminwunsch', 'Frage zur Übung', 'Rückmeldung', 'Rechnung'];

  @override
  void dispose() {
    _subject.dispose();
    _body.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    if (_sending || !(_form.currentState?.validate() ?? false)) return;
    setState(() => _sending = true);
    try {
      await apiOf(context).newThread(_subject.text.trim(), _body.text.trim());
      HapticFeedback.mediumImpact();
      if (!mounted) return;
      toast(context, 'Nachricht gesendet');
      Navigator.of(context).pop(true);
    } catch (e) {
      if (mounted) toast(context, ErrorState.friendly(e), error: true);
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: const Text('Neue Nachricht')),
      body: Form(
        key: _form,
        child: ListView(padding: const EdgeInsets.fromLTRB(20, 8, 20, 32), children: [
          Text('Worum geht es?', style: AppTheme.serif(26, color: cs.onSurface)),
          const SizedBox(height: 6),
          Text('Ihre Praxis antwortet hier im Portal.', style: TextStyle(color: cs.onSurfaceVariant)),
          const SizedBox(height: 18),
          Wrap(spacing: 8, runSpacing: 8, children: [
            for (final s in _ideas)
              ActionChip(
                label: Text(s),
                avatar: const Icon(Icons.auto_awesome_rounded, size: 16, color: AppTheme.rose),
                onPressed: () {
                  HapticFeedback.selectionClick();
                  _subject.text = s;
                },
              ),
          ]),
          const SizedBox(height: 18),
          TextFormField(
            controller: _subject,
            textCapitalization: TextCapitalization.sentences,
            textInputAction: TextInputAction.next,
            decoration: const InputDecoration(hintText: 'Betreff', prefixIcon: Icon(Icons.short_text_rounded)),
            validator: (v) => (v == null || v.trim().isEmpty) ? 'Bitte einen Betreff eingeben' : null,
          ),
          const SizedBox(height: 12),
          TextFormField(
            controller: _body,
            minLines: 7,
            maxLines: 14,
            textCapitalization: TextCapitalization.sentences,
            decoration: const InputDecoration(hintText: 'Ihre Nachricht …', alignLabelWithHint: true),
            validator: (v) => (v == null || v.trim().isEmpty) ? 'Bitte eine Nachricht eingeben' : null,
          ),
          const SizedBox(height: 22),
          SunsetButton(label: 'Senden', icon: Icons.send_rounded, loading: _sending, onPressed: _send),
        ]),
      ),
    );
  }
}
