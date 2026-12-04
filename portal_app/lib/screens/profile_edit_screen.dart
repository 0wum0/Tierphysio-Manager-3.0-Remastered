import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../ui/form_kit.dart';
import '../ui/kit.dart';

/// Eigene Kontaktdaten bearbeiten: Name, Geburtsdatum, Telefon, Anschrift.
/// Gibt die gespeicherten Daten zurück (oder null, wenn nichts gespeichert wurde).
class ProfileEditScreen extends StatefulWidget {
  final Map<String, dynamic> contact;
  final String email;
  const ProfileEditScreen({super.key, required this.contact, required this.email});

  @override
  State<ProfileEditScreen> createState() => _ProfileEditScreenState();
}

class _ProfileEditScreenState extends State<ProfileEditScreen> {
  final _form = GlobalKey<FormState>();
  late final Map<String, TextEditingController> _c = {
    for (final k in const ['first_name', 'last_name', 'phone', 'street', 'zip', 'city'])
      k: TextEditingController(text: _s(widget.contact[k])),
  };
  late DateTime? _birth = DateTime.tryParse(_s(widget.contact['birth_date']));
  late final DateTime? _birthBefore = _birth;
  bool _saving = false;

  static String _s(dynamic v) {
    final s = '${v ?? ''}'.trim();
    return s == 'null' ? '' : s;
  }

  bool get _dirty =>
      _c.entries.any((e) => e.value.text.trim() != _s(widget.contact[e.key])) || isoDate(_birth) != isoDate(_birthBefore);

  @override
  void dispose() {
    for (final c in _c.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _save() async {
    if (_saving || !(_form.currentState?.validate() ?? false)) return;
    FocusScope.of(context).unfocus();
    setState(() => _saving = true);
    try {
      final saved = await apiOf(context).saveProfile({
        for (final e in _c.entries) e.key: e.value.text.trim(),
        'birth_date': isoDate(_birth),
      });
      HapticFeedback.mediumImpact();
      if (!mounted) return;
      toast(context, 'Ihre Daten sind gespeichert');
      Navigator.of(context).pop(saved);
    } catch (e) {
      if (mounted) toast(context, ErrorState.friendly(e), error: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  String? _required(String? s, String what) => (s == null || s.trim().isEmpty) ? 'Bitte $what angeben' : null;

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;
        if (!_dirty || await confirmDiscard(context)) {
          if (context.mounted) Navigator.of(context).pop();
        }
      },
      child: Scaffold(
        appBar: AppBar(title: const Text('Meine Daten')),
        body: Form(
          key: _form,
          child: AutofillGroup(
            child: ListView(padding: const EdgeInsets.only(top: 6, bottom: 40), children: [
              PCard(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  const FormSection('Persönliche Daten', icon: Icons.person_rounded),
                  LabeledField(
                    controller: _c['first_name']!,
                    label: 'Vorname',
                    autofillHints: const [AutofillHints.givenName],
                    capitalization: TextCapitalization.words,
                    maxLength: 100,
                    validator: (s) => _required(s, 'Ihren Vornamen'),
                  ),
                  LabeledField(
                    controller: _c['last_name']!,
                    label: 'Nachname',
                    autofillHints: const [AutofillHints.familyName],
                    capitalization: TextCapitalization.words,
                    maxLength: 100,
                    validator: (s) => _required(s, 'Ihren Nachnamen'),
                  ),
                  DateField(
                    label: 'Geburtsdatum',
                    icon: Icons.cake_rounded,
                    value: _birth,
                    first: DateTime(1900),
                    onChanged: (d) => setState(() => _birth = d),
                  ),
                ]),
              ),
              PCard(
                child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  const FormSection('Kontakt & Anschrift', icon: Icons.home_rounded),
                  LabeledField(
                    controller: _c['phone']!,
                    label: 'Telefon',
                    icon: Icons.phone_rounded,
                    keyboardType: TextInputType.phone,
                    autofillHints: const [AutofillHints.telephoneNumber],
                    maxLength: 50,
                    validator: (s) => (s != null && s.trim().isNotEmpty && !RegExp(r'^[0-9+()/\-.\s]{3,50}$').hasMatch(s.trim()))
                        ? 'Bitte nur Ziffern, Leerzeichen und + ( ) / -'
                        : null,
                  ),
                  LabeledField(
                    controller: _c['street']!,
                    label: 'Straße und Hausnummer',
                    icon: Icons.signpost_rounded,
                    autofillHints: const [AutofillHints.streetAddressLine1],
                    capitalization: TextCapitalization.words,
                    maxLength: 100,
                  ),
                  Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                    SizedBox(
                      width: 120,
                      child: LabeledField(
                        controller: _c['zip']!,
                        label: 'PLZ',
                        keyboardType: TextInputType.number,
                        autofillHints: const [AutofillHints.postalCode],
                        maxLength: 10,
                        validator: (s) => (s != null && s.trim().isNotEmpty && !RegExp(r'^[0-9A-Za-z\- ]{3,10}$').hasMatch(s.trim()))
                            ? 'Ungültig'
                            : null,
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: LabeledField(
                        controller: _c['city']!,
                        label: 'Ort',
                        autofillHints: const [AutofillHints.addressCity],
                        capitalization: TextCapitalization.words,
                        maxLength: 100,
                        action: TextInputAction.done,
                      ),
                    ),
                  ]),
                ]),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(28, 4, 28, 0),
                child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Icon(Icons.info_outline_rounded, size: 18, color: cs.onSurfaceVariant),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      'Ihre E-Mail-Adresse (${widget.email}) ist Ihr Login. Für eine neue Adresse schreiben Sie bitte Ihrer Praxis.',
                      style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5, height: 1.4),
                    ),
                  ),
                ]),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(20, 22, 20, 0),
                child: SunsetButton(label: 'Speichern', icon: Icons.check_rounded, loading: _saving, onPressed: _save),
              ),
            ]),
          ),
        ),
      ),
    );
  }
}
