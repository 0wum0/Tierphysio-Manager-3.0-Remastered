import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import '../../services/api_service.dart';

class OwnerFormScreen extends StatefulWidget {
  final int? ownerId;
  const OwnerFormScreen({super.key, this.ownerId});

  @override
  State<OwnerFormScreen> createState() => _OwnerFormScreenState();
}

class _OwnerFormScreenState extends State<OwnerFormScreen> {
  final _api     = ApiService();
  final _formKey = GlobalKey<FormState>();
  bool _loading  = false;
  bool _loadingData = false;

  final _firstNameCtrl = TextEditingController();
  final _lastNameCtrl  = TextEditingController();
  final _emailCtrl     = TextEditingController();
  final _phoneCtrl     = TextEditingController();
  final _addressCtrl   = TextEditingController();
  final _cityCtrl      = TextEditingController();
  final _zipCtrl       = TextEditingController();
  final _notesCtrl     = TextEditingController();

  /// DSGVO: Datenschutzerklärung erhalten und zugestimmt (wie Web: owners.gdpr_consent)
  bool _gdprConsent = false;
  bool _gdprWasGiven = false;
  String? _gdprAt;
  bool _gdprRevoke = false;

  bool get _isEdit => ownerId != null;
  int? get ownerId => widget.ownerId;

  @override
  void initState() {
    super.initState();
    if (_isEdit) _loadOwner();
  }

  Future<void> _loadOwner() async {
    setState(() => _loadingData = true);
    try {
      final o = await _api.ownerShow(ownerId!);
      _firstNameCtrl.text = o['first_name'] as String? ?? '';
      _lastNameCtrl.text  = o['last_name']  as String? ?? '';
      _emailCtrl.text     = o['email']      as String? ?? '';
      _phoneCtrl.text     = o['phone']      as String? ?? '';
      _addressCtrl.text   = (o['street'] ?? o['address']) as String? ?? '';
      _cityCtrl.text      = o['city']       as String? ?? '';
      _zipCtrl.text       = o['zip']        as String? ?? '';
      _notesCtrl.text     = o['notes']      as String? ?? '';
      final g = o['gdpr_consent'];
      _gdprWasGiven = g == 1 || g == true || g == '1';
      _gdprConsent  = _gdprWasGiven;
      _gdprAt       = o['gdpr_consent_at'] as String?;
      setState(() => _loadingData = false);
    } catch (e) {
      setState(() => _loadingData = false);
      if (mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(e.toString())));
    }
  }

  @override
  void dispose() {
    _firstNameCtrl.dispose(); _lastNameCtrl.dispose(); _emailCtrl.dispose();
    _phoneCtrl.dispose(); _addressCtrl.dispose(); _cityCtrl.dispose();
    _zipCtrl.dispose(); _notesCtrl.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() => _loading = true);
    final data = <String, dynamic>{
      if (_gdprConsent && !_gdprWasGiven) 'gdpr_consent': true,
      if (_isEdit && _gdprWasGiven && _gdprRevoke) 'gdpr_revoke': true,
      'first_name': _firstNameCtrl.text.trim(),
      'last_name':  _lastNameCtrl.text.trim(),
      'email':      _emailCtrl.text.trim(),
      'phone':      _phoneCtrl.text.trim(),
      'street':     _addressCtrl.text.trim(),
      'city':       _cityCtrl.text.trim(),
      'zip':        _zipCtrl.text.trim(),
      'notes':      _notesCtrl.text.trim(),
    };
    try {
      if (_isEdit) {
        await _api.ownerUpdate(ownerId!, data);
      } else {
        final created = await _api.ownerCreate(data);
        final newId = int.tryParse('${created['id'] ?? ''}');
        if (!mounted) return;
        // Vor Ort: direkt das Tier dazu anlegen
        final addPet = newId != null && await showDialog<bool>(
              context: context,
              builder: (ctx) => AlertDialog(
                title: const Text('Tierhalter angelegt'),
                content: const Text('Möchtest du jetzt gleich das Tier dazu anlegen?'),
                actions: [
                  TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Später')),
                  FilledButton(onPressed: () => Navigator.pop(ctx, true), child: const Text('Tier anlegen')),
                ],
              ),
            ) == true;
        if (!mounted) return;
        if (addPet) {
          context.pushReplacement('/patienten/neu?halter=$newId');
          return;
        }
      }
      if (mounted) context.pop();
    } catch (e) {
      if (mounted) {
        setState(() => _loading = false);
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(e.toString())));
      }
    }
  }

  String _fmtDate(String? iso) {
    final d = iso == null ? null : DateTime.tryParse(iso);
    if (d == null) return '';
    String two(int n) => n.toString().padLeft(2, '0');
    return '${two(d.day)}.${two(d.month)}.${d.year}';
  }

  Widget _buildGdpr(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    if (_isEdit && _gdprWasGiven) {
      final at = _fmtDate(_gdprAt);
      return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        ListTile(
          contentPadding: EdgeInsets.zero,
          leading: Icon(Icons.verified_user_outlined, color: cs.primary),
          title: const Text('Datenschutz-Einwilligung liegt vor'),
          subtitle: at.isNotEmpty ? Text('seit $at') : null,
        ),
        CheckboxListTile(
          contentPadding: EdgeInsets.zero,
          controlAffinity: ListTileControlAffinity.leading,
          value: _gdprRevoke,
          onChanged: (v) => setState(() => _gdprRevoke = v ?? false),
          title: const Text('Einwilligung widerrufen'),
          subtitle: const Text('Nur ankreuzen, wenn der Tierhalter ausdrücklich widerrufen hat.'),
        ),
      ]);
    }
    return CheckboxListTile(
      contentPadding: EdgeInsets.zero,
      controlAffinity: ListTileControlAffinity.leading,
      value: _gdprConsent,
      onChanged: (v) => setState(() => _gdprConsent = v ?? false),
      title: const Text('Datenschutzerklärung erhalten und zugestimmt'),
      subtitle: const Text('Der Tierhalter hat die Datenschutzerklärung der Praxis erhalten und der Verarbeitung seiner Daten zugestimmt. Zeitpunkt wird gespeichert.'),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(_isEdit ? 'Tierhalter bearbeiten' : 'Neuer Tierhalter')),
      body: _loadingData
          ? const Center(child: CircularProgressIndicator())
          : Form(
              key: _formKey,
              child: SingleChildScrollView(
                padding: const EdgeInsets.all(16),
                child: Column(
                  children: [
                    Row(children: [
                      Expanded(child: TextFormField(
                        controller: _firstNameCtrl,
                        decoration: const InputDecoration(labelText: 'Vorname'),
                      )),
                      const SizedBox(width: 12),
                      Expanded(child: TextFormField(
                        controller: _lastNameCtrl,
                        decoration: const InputDecoration(labelText: 'Nachname *'),
                        validator: (v) => (v == null || v.isEmpty) ? 'Nachname eingeben' : null,
                      )),
                    ]),
                    const SizedBox(height: 14),
                    TextFormField(
                      controller: _emailCtrl,
                      decoration: const InputDecoration(labelText: 'E-Mail', prefixIcon: Icon(Icons.email_outlined)),
                      keyboardType: TextInputType.emailAddress,
                    ),
                    const SizedBox(height: 14),
                    TextFormField(
                      controller: _phoneCtrl,
                      decoration: const InputDecoration(labelText: 'Telefon', prefixIcon: Icon(Icons.phone_outlined)),
                      keyboardType: TextInputType.phone,
                    ),
                    const Divider(height: 28),
                    TextFormField(
                      controller: _addressCtrl,
                      decoration: const InputDecoration(labelText: 'Straße & Hausnummer', prefixIcon: Icon(Icons.home_outlined)),
                    ),
                    const SizedBox(height: 14),
                    Row(children: [
                      SizedBox(width: 100, child: TextFormField(
                        controller: _zipCtrl,
                        decoration: const InputDecoration(labelText: 'PLZ'),
                        keyboardType: TextInputType.number,
                      )),
                      const SizedBox(width: 12),
                      Expanded(child: TextFormField(
                        controller: _cityCtrl,
                        decoration: const InputDecoration(labelText: 'Stadt'),
                      )),
                    ]),
                    const Divider(height: 28),
                    _buildGdpr(context),
                    const Divider(height: 28),
                    TextFormField(
                      controller: _notesCtrl,
                      decoration: const InputDecoration(labelText: 'Notizen', prefixIcon: Icon(Icons.notes)),
                      maxLines: 3,
                    ),
                    const SizedBox(height: 24),
                    FilledButton(
                      onPressed: _loading ? null : _submit,
                      child: _loading
                          ? const SizedBox(height: 20, width: 20, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                          : Text(_isEdit ? 'Speichern' : 'Tierhalter erstellen'),
                    ),
                  ],
                ),
              ),
            ),
    );
  }
}
