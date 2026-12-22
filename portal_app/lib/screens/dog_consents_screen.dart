import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import '../ui/kit.dart';
import '../ui/signature_pad.dart';

/// Einwilligungen der Hundeschule: lesen und digital zustimmen.
class DogConsentsScreen extends StatefulWidget {
  const DogConsentsScreen({super.key});
  @override
  State<DogConsentsScreen> createState() => _DogConsentsScreenState();
}

class _DogConsentsScreenState extends State<DogConsentsScreen> {
  late Future<Map<String, dynamic>> _future = apiOf(context).getDogConsents();

  void _reload() {
    final f = apiOf(context).getDogConsents();
    setState(() {
      _future = f;
    });
  }

  static String _s(dynamic v) {
    final t = '${v ?? ''}'.trim();
    return t == 'null' ? '' : t;
  }

  Future<void> _sign(Map<String, dynamic> c, String ownerName) async {
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => _SignSheet(consent: c, ownerName: ownerName),
    );
    if (ok == true && mounted) {
      toast(context, 'Danke! Ihre Zustimmung ist gespeichert.');
      _reload();
      context.read<PortalData>().reloadDogschool();
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: const Text('Einwilligungen')),
      body: RefreshIndicator(
        onRefresh: () async {
          _reload();
          await _future.catchError((_) => <String, dynamic>{});
        },
        child: FutureBuilder<Map<String, dynamic>>(
          future: _future,
          builder: (context, snap) {
            if (snap.connectionState != ConnectionState.done) return const SkeletonList(count: 3, height: 110);
            if (snap.hasError) return ListView(children: [ErrorState(message: ErrorState.friendly(snap.error!), onRetry: _reload)]);
            final items = asMaps(snap.data?['items']);
            final ownerName = _s(snap.data?['owner_name']);
            final missing = items.where((c) => _s(c['sig_status']) != 'signed').length;
            return ListView(padding: const EdgeInsets.only(top: 4, bottom: 40), children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(24, 4, 24, 8),
                child: Text(
                  missing == 0 && items.isNotEmpty
                      ? 'Alles erledigt – Sie haben allen Dokumenten zugestimmt. Für einen Widerruf schreiben Sie uns einfach eine Nachricht.'
                      : 'Teilnahmebedingungen, Haftung, Foto/Video & Co. – hier können Sie alles bequem digital bestätigen.',
                  style: TextStyle(color: cs.onSurfaceVariant, height: 1.45),
                ),
              ),
              if (items.isEmpty)
                const EmptyState(icon: Icons.verified_user_rounded, title: 'Keine Dokumente', text: 'Aktuell gibt es nichts zu bestätigen.')
              else
                for (final c in items) _Card(c: c, onSign: () => _sign(c, ownerName)),
            ]);
          },
        ),
      ),
    );
  }
}

class _Card extends StatefulWidget {
  final Map<String, dynamic> c;
  final VoidCallback onSign;
  const _Card({required this.c, required this.onSign});
  @override
  State<_Card> createState() => _CardState();
}

class _CardState extends State<_Card> {
  bool _open = false;

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final c = widget.c;
    final status = _DogConsentsScreenState._s(c['sig_status']);
    final required = c['is_required'] == true || '${c['is_required']}' == '1';
    final signedAt = Fmt.parse(c['signed_at']);
    final text = _DogConsentsScreenState._s(c['content']);
    final version = _DogConsentsScreenState._s(c['version']);
    final (label, color, icon) = switch (status) {
      'signed' => (signedAt != null ? 'Zugestimmt am ${Fmt.date(signedAt)}' : 'Zugestimmt', AppTheme.success, Icons.check_circle_rounded),
      'revoked' => ('Widerrufen', cs.onSurfaceVariant, Icons.remove_circle_rounded),
      _ => (required ? 'Offen · Pflicht' : 'Offen · freiwillig', required ? AppTheme.danger : AppTheme.warning, Icons.draw_rounded),
    };
    final typeIcon = switch (_DogConsentsScreenState._s(c['type'])) {
      'data_protection' => Icons.shield_rounded,
      'photo_video' => Icons.photo_camera_rounded,
      'liability' => Icons.gavel_rounded,
      'vaccination' || 'health' => Icons.vaccines_rounded,
      'participation' => Icons.groups_rounded,
      _ => Icons.description_rounded,
    };
    final signed = status == 'signed';

    return PCard(
      onTap: text.isEmpty ? null : () => setState(() => _open = !_open),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          IconBadge(typeIcon, color: signed ? AppTheme.success : AppTheme.violet, size: 42),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(_DogConsentsScreenState._s(c['name']), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15.5)),
              const SizedBox(height: 6),
              Pill(label, color: color, icon: icon),
              if (version.isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(top: 6),
                  child: Text('Version $version', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
                ),
            ]),
          ),
          if (text.isNotEmpty)
            AnimatedRotation(
              turns: _open ? 0.5 : 0,
              duration: const Duration(milliseconds: 200),
              child: Icon(Icons.expand_more_rounded, color: cs.onSurfaceVariant),
            ),
        ]),
        AnimatedCrossFade(
          duration: const Duration(milliseconds: 220),
          crossFadeState: _open ? CrossFadeState.showSecond : CrossFadeState.showFirst,
          firstChild: const SizedBox(width: double.infinity),
          secondChild: Padding(
            padding: const EdgeInsets.only(top: 14),
            child: Container(
              width: double.infinity,
              padding: const EdgeInsets.all(14),
              decoration: BoxDecoration(color: cs.surfaceContainer, borderRadius: BorderRadius.circular(14)),
              child: Text(text, style: const TextStyle(height: 1.5, fontSize: 14)),
            ),
          ),
        ),
        if (!signed) ...[
          const SizedBox(height: 12),
          SizedBox(
            width: double.infinity,
            child: FilledButton.icon(
              onPressed: widget.onSign,
              icon: const Icon(Icons.draw_rounded, size: 18),
              label: const Text('Lesen & zustimmen'),
            ),
          ),
        ],
      ]),
    );
  }
}

class _SignSheet extends StatefulWidget {
  final Map<String, dynamic> consent;
  final String ownerName;
  const _SignSheet({required this.consent, required this.ownerName});
  @override
  State<_SignSheet> createState() => _SignSheetState();
}

class _SignSheetState extends State<_SignSheet> {
  late final _name = TextEditingController(text: widget.ownerName);
  final _sig = SignatureController();
  bool _confirm = false;
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _name.dispose();
    _sig.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_name.text.trim().isEmpty || !_confirm) {
      setState(() => _error = 'Bitte Namen eingeben und bestätigen, dass Sie den Text gelesen haben.');
      return;
    }
    if (_sig.isEmpty) {
      setState(() => _error = 'Bitte unterschreiben Sie im weißen Feld.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final api = apiOf(context);
      final signature = await _sig.toDataUrl();
      await api.signDogConsent(int.parse('${widget.consent['id']}'), _name.text.trim(), signature: signature);
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) {
        setState(() {
          _busy = false;
          _error = 'Das hat nicht geklappt. Bitte erneut versuchen.';
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final text = _DogConsentsScreenState._s(widget.consent['content']);
    final version = _DogConsentsScreenState._s(widget.consent['version']);
    return Padding(
      padding: EdgeInsets.fromLTRB(24, 0, 24, 20 + MediaQuery.viewInsetsOf(context).bottom),
      child: SingleChildScrollView(
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(_DogConsentsScreenState._s(widget.consent['name']), style: AppTheme.serif(23)),
          const SizedBox(height: 12),
          ConstrainedBox(
            constraints: BoxConstraints(maxHeight: MediaQuery.sizeOf(context).height * 0.26),
            child: Container(
              width: double.infinity,
              padding: const EdgeInsets.all(14),
              decoration: BoxDecoration(color: cs.surfaceContainer, borderRadius: BorderRadius.circular(14)),
              child: SingleChildScrollView(child: Text(text, style: const TextStyle(height: 1.5, fontSize: 14))),
            ),
          ),
          const SizedBox(height: 6),
          CheckboxListTile(
            value: _confirm,
            onChanged: _busy ? null : (v) => setState(() => _confirm = v == true),
            contentPadding: EdgeInsets.zero,
            controlAffinity: ListTileControlAffinity.leading,
            title: Text('Ich habe den Text gelesen und stimme zu${version.isNotEmpty ? ' (Version $version)' : ''}.',
                style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600)),
          ),
          TextField(
            controller: _name,
            enabled: !_busy,
            textCapitalization: TextCapitalization.words,
            decoration: const InputDecoration(labelText: 'Vor- und Nachname'),
          ),
          const SizedBox(height: 14),
          Row(children: [
            const Expanded(child: Text('Unterschrift', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 14))),
            ListenableBuilder(
              listenable: _sig,
              builder: (_, __) => TextButton.icon(
                onPressed: _busy || _sig.isEmpty ? null : _sig.clear,
                icon: const Icon(Icons.refresh_rounded, size: 18),
                label: const Text('Neu zeichnen'),
              ),
            ),
          ]),
          SignaturePad(controller: _sig, enabled: !_busy, height: 160),
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text(_error!, style: const TextStyle(color: AppTheme.danger, fontWeight: FontWeight.w600)),
            ),
          const SizedBox(height: 14),
          SunsetButton(label: 'Verbindlich zustimmen', icon: Icons.check_rounded, loading: _busy, onPressed: _busy ? null : _submit),
          const SizedBox(height: 8),
          Text('Gespeichert werden Ihr Name, Ihre Unterschrift, Datum, Uhrzeit und Gerät als Nachweis.',
              style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12)),
        ]),
      ),
    );
  }
}
