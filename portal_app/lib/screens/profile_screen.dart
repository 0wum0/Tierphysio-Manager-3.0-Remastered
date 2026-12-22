import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:flutter/services.dart';

import '../core/theme.dart';
import '../services/portal_data.dart';
import '../ui/kit.dart';
import 'consents_screen.dart';
import 'dog_consents_screen.dart';
import 'profile_edit_screen.dart';

/// Profil: eigene Daten ansehen/ändern, Einwilligungen, Passwort ändern.
class ProfileScreen extends StatefulWidget {
  const ProfileScreen({super.key});
  @override
  State<ProfileScreen> createState() => _ProfileScreenState();
}

class _ProfileScreenState extends State<ProfileScreen> {
  late Future<Map<String, dynamic>> _future = apiOf(context).getProfile();
  final _form = GlobalKey<FormState>();
  final _current = TextEditingController();
  final _new = TextEditingController();
  final _confirm = TextEditingController();
  bool _saving = false;
  bool _show = false;

  void _reload() {
    final f = apiOf(context).getProfile();
    setState(() { _future = f; });
  }

  @override
  void dispose() {
    _current.dispose();
    _new.dispose();
    _confirm.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (_saving || !(_form.currentState?.validate() ?? false)) return;
    FocusScope.of(context).unfocus();
    setState(() => _saving = true);
    try {
      await apiOf(context).changePassword(_current.text, _new.text, _confirm.text);
      HapticFeedback.mediumImpact();
      _current.clear();
      _new.clear();
      _confirm.clear();
      if (mounted) toast(context, 'Passwort wurde geändert');
    } catch (e) {
      if (mounted) toast(context, ErrorState.friendly(e), error: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Scaffold(
      appBar: AppBar(title: const Text('Mein Profil')),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _future,
        builder: (context, snap) {
          if (snap.connectionState != ConnectionState.done) return const SkeletonList(count: 3, height: 70);
          if (snap.hasError) {
            return ErrorState(message: ErrorState.friendly(snap.error!), onRetry: _reload);
          }
          final p = snap.data ?? const {};
          String v(String k) => '${p[k] ?? ''}'.trim() == 'null' ? '' : '${p[k] ?? ''}'.trim();
          final contact = p['contact'] is Map
              ? Map<String, dynamic>.from(p['contact'] as Map)
              : <String, dynamic>{'first_name': v('first_name'), 'last_name': v('last_name'), 'phone': v('phone')};
          String c(String k) => '${contact[k] ?? ''}'.trim() == 'null' ? '' : '${contact[k] ?? ''}'.trim();
          final name = '${c('first_name')} ${c('last_name')}'.trim().isNotEmpty ? '${c('first_name')} ${c('last_name')}'.trim() : v('name');
          final address = [c('street'), '${c('zip')} ${c('city')}'.trim()].where((e) => e.isNotEmpty).join('\n');
          final birth = Fmt.parse(c('birth_date'));
          final canEdit = p['contact'] is Map;
          return ListView(padding: const EdgeInsets.only(bottom: 40), children: [
            PCard(
              child: Column(children: [
                _InfoRow(icon: Icons.person_rounded, label: 'Name', value: name),
                if (birth != null) _InfoRow(icon: Icons.cake_rounded, label: 'Geburtsdatum', value: Fmt.date(birth)),
                _InfoRow(icon: Icons.alternate_email_rounded, label: 'E-Mail', value: v('email')),
                _InfoRow(icon: Icons.phone_rounded, label: 'Telefon', value: c('phone')),
                _InfoRow(icon: Icons.home_rounded, label: 'Anschrift', value: address, last: true),
                if (canEdit) ...[
                  const SizedBox(height: 12),
                  SizedBox(
                    width: double.infinity,
                    child: FilledButton.tonalIcon(
                      onPressed: () async {
                        final saved = await Navigator.of(context).push<Map<String, dynamic>>(MaterialPageRoute(
                          builder: (_) => ProfileEditScreen(contact: contact, email: v('email')),
                        ));
                        if (saved != null && mounted) _reload();
                      },
                      icon: const Icon(Icons.edit_rounded),
                      label: const Text('Daten bearbeiten'),
                    ),
                  ),
                ],
              ]),
            ),
            if (!canEdit)
              Padding(
                padding: const EdgeInsets.fromLTRB(28, 2, 28, 0),
                child: Text('Änderungen an Ihren Kontaktdaten nimmt Ihre Praxis vor.',
                    style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
              ),
            const SectionTitle('Datenschutz'),
            PCard(
              onTap: () => Navigator.of(context).push(MaterialPageRoute(
                  builder: (_) => context.read<PortalData>().hasDogschool ? const DogConsentsScreen() : const ConsentsScreen())),
              child: Row(children: [
                const IconBadge(Icons.verified_user_rounded, color: AppTheme.violet, size: 44),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    const Text('Meine Einwilligungen', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15.5)),
                    Text('Ansehen, wozu Sie zugestimmt haben', style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13)),
                  ]),
                ),
                Icon(Icons.chevron_right_rounded, color: cs.onSurfaceVariant),
              ]),
            ),
            const SectionTitle('Passwort ändern'),
            PCard(
              child: Form(
                key: _form,
                child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                  TextFormField(
                    controller: _current,
                    obscureText: !_show,
                    autofillHints: const [AutofillHints.password],
                    decoration: InputDecoration(
                      hintText: 'Aktuelles Passwort',
                      prefixIcon: const Icon(Icons.lock_outline_rounded),
                      suffixIcon: IconButton(
                        tooltip: _show ? 'Passwörter verbergen' : 'Passwörter anzeigen',
                        onPressed: () => setState(() => _show = !_show),
                        icon: Icon(_show ? Icons.visibility_off_outlined : Icons.visibility_outlined),
                      ),
                    ),
                    validator: (s) => (s == null || s.isEmpty) ? 'Bitte aktuelles Passwort eingeben' : null,
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: _new,
                    obscureText: !_show,
                    autofillHints: const [AutofillHints.newPassword],
                    decoration: const InputDecoration(hintText: 'Neues Passwort (mind. 8 Zeichen)', prefixIcon: Icon(Icons.key_rounded)),
                    validator: (s) => (s == null || s.length < 8) ? 'Mindestens 8 Zeichen' : null,
                  ),
                  const SizedBox(height: 12),
                  TextFormField(
                    controller: _confirm,
                    obscureText: !_show,
                    decoration: const InputDecoration(hintText: 'Neues Passwort wiederholen', prefixIcon: Icon(Icons.key_rounded)),
                    validator: (s) => s != _new.text ? 'Die Passwörter stimmen nicht überein' : null,
                  ),
                  const SizedBox(height: 18),
                  SunsetButton(label: 'Passwort speichern', icon: Icons.check_rounded, loading: _saving, onPressed: _save),
                ]),
              ),
            ),
          ]);
        },
      ),
    );
  }
}

class _InfoRow extends StatelessWidget {
  final IconData icon;
  final String label, value;
  final bool last;
  const _InfoRow({required this.icon, required this.label, required this.value, this.last = false});
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.symmetric(vertical: 10),
      decoration: BoxDecoration(border: last ? null : Border(bottom: BorderSide(color: cs.outlineVariant.withValues(alpha: 0.6)))),
      child: Row(children: [
        Icon(icon, color: AppTheme.rose, size: 20),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(label, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12, fontWeight: FontWeight.w700)),
            Text(value.isEmpty ? '–' : value, style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15)),
          ]),
        ),
      ]),
    );
  }
}
