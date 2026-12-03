import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/theme.dart';
import '../../services/auth_service.dart';
import '../../services/feature_service.dart';
import '../../ui/kit.dart';

/// Anmeldung – ruhig, klar, ohne Domain-Auswahl (immer app.therapano.de).
class LoginView extends StatefulWidget {
  const LoginView({super.key});
  @override
  State<LoginView> createState() => _LoginViewState();
}

class _LoginViewState extends State<LoginView> {
  final _form = GlobalKey<FormState>();
  final _email = TextEditingController();
  final _password = TextEditingController();
  bool _obscure = true;
  bool _loading = false;
  String? _error;

  @override
  void dispose() {
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_loading || !_form.currentState!.validate()) return;
    FocusScope.of(context).unfocus();
    setState(() {
      _loading = true;
      _error = null;
    });
    final r = await context.read<AuthService>().loginWithResult(_email.text.trim(), _password.text);
    if (!mounted) return;
    if (r.success) {
      TextInput.finishAutofillContext();
      TpPhotoAvatar.resetToken();
      context.read<FeatureService>().refresh();
    }
    setState(() {
      _loading = false;
      _error = r.success ? null : (r.message ?? 'Anmeldung fehlgeschlagen. Bitte erneut versuchen.');
    });
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final isDark = cs.brightness == Brightness.dark;
    return Scaffold(
      body: Stack(children: [
        // Hintergrund: weicher Markenverlauf mit Lichtkreisen
        Positioned.fill(
          child: DecoratedBox(
            decoration: BoxDecoration(
              gradient: LinearGradient(
                begin: Alignment.topLeft,
                end: Alignment.bottomRight,
                colors: isDark
                    ? const [Color(0xFF151A3A), Color(0xFF0C0F1D)]
                    : const [Color(0xFFE9EBFF), Color(0xFFF7F2FF), Color(0xFFF5F5FA)],
              ),
            ),
          ),
        ),
        Positioned(top: -90, right: -60, child: _glow(AppTheme.primary, 260)),
        Positioned(bottom: -120, left: -80, child: _glow(AppTheme.secondary, 300)),
        SafeArea(
          child: Center(
            child: SingleChildScrollView(
              keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
              padding: const EdgeInsets.all(24),
              child: ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 420),
                child: AutofillGroup(
                  child: Form(
                    key: _form,
                    child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                      Center(
                        child: Container(
                          width: 76,
                          height: 76,
                          decoration: BoxDecoration(
                            gradient: AppTheme.brandGradient,
                            borderRadius: BorderRadius.circular(24),
                            boxShadow: [BoxShadow(color: AppTheme.primary.withValues(alpha: 0.35), blurRadius: 30, offset: const Offset(0, 12))],
                          ),
                          child: const Icon(Icons.pets_rounded, color: Colors.white, size: 40),
                        ),
                      ),
                      const SizedBox(height: 22),
                      Text('Willkommen zurück', textAlign: TextAlign.center, style: Theme.of(context).textTheme.headlineMedium),
                      const SizedBox(height: 6),
                      Text('Mehr Zeit fürs Tier, weniger Zeit am Schreibtisch.',
                          textAlign: TextAlign.center, style: TextStyle(color: cs.onSurfaceVariant)),
                      const SizedBox(height: 28),
                      TpCard(
                        margin: EdgeInsets.zero,
                        padding: const EdgeInsets.all(20),
                        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                          TextFormField(
                            controller: _email,
                            keyboardType: TextInputType.emailAddress,
                            autofillHints: const [AutofillHints.email, AutofillHints.username],
                            textInputAction: TextInputAction.next,
                            autocorrect: false,
                            decoration: const InputDecoration(labelText: 'E-Mail', prefixIcon: Icon(Icons.alternate_email_rounded)),
                            validator: (v) => (v == null || !v.contains('@')) ? 'Bitte eine gültige E-Mail eingeben' : null,
                          ),
                          const SizedBox(height: 12),
                          TextFormField(
                            controller: _password,
                            obscureText: _obscure,
                            autofillHints: const [AutofillHints.password],
                            textInputAction: TextInputAction.done,
                            onFieldSubmitted: (_) => _submit(),
                            decoration: InputDecoration(
                              labelText: 'Passwort',
                              prefixIcon: const Icon(Icons.lock_outline_rounded),
                              suffixIcon: IconButton(
                                tooltip: _obscure ? 'Anzeigen' : 'Verbergen',
                                onPressed: () => setState(() => _obscure = !_obscure),
                                icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined),
                              ),
                            ),
                            validator: (v) => (v == null || v.isEmpty) ? 'Bitte Passwort eingeben' : null,
                          ),
                          AnimatedSize(
                            duration: const Duration(milliseconds: 200),
                            child: _error == null
                                ? const SizedBox(width: double.infinity)
                                : Container(
                                    margin: const EdgeInsets.only(top: 14),
                                    padding: const EdgeInsets.all(12),
                                    decoration: BoxDecoration(
                                      color: AppTheme.danger.withValues(alpha: 0.1),
                                      borderRadius: BorderRadius.circular(12),
                                    ),
                                    child: Row(children: [
                                      const Icon(Icons.error_outline_rounded, color: AppTheme.danger, size: 20),
                                      const SizedBox(width: 10),
                                      Expanded(child: Text(_error!, style: const TextStyle(color: AppTheme.danger, fontWeight: FontWeight.w600))),
                                    ]),
                                  ),
                          ),
                          const SizedBox(height: 18),
                          FilledButton(
                            onPressed: _loading ? null : _submit,
                            child: _loading
                                ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.4, color: Colors.white))
                                : const Text('Anmelden'),
                          ),
                          TextButton(
                            onPressed: () => launchUrl(Uri.parse('https://app.therapano.de/forgot-password'), mode: LaunchMode.externalApplication),
                            child: const Text('Passwort vergessen?'),
                          ),
                        ]),
                      ),
                      const SizedBox(height: 20),
                      Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                        Icon(Icons.lock_rounded, size: 14, color: cs.onSurfaceVariant),
                        const SizedBox(width: 6),
                        Flexible(
                          child: Text('Verschlüsselt · Daten in Deutschland',
                              textAlign: TextAlign.center, style: TextStyle(fontSize: 12, color: cs.onSurfaceVariant)),
                        ),
                      ]),
                    ]),
                  ),
                ),
              ),
            ),
          ),
        ),
      ]),
    );
  }

  Widget _glow(Color c, double size) => IgnorePointer(
        child: Container(
          width: size,
          height: size,
          decoration: BoxDecoration(
            shape: BoxShape.circle,
            gradient: RadialGradient(colors: [c.withValues(alpha: 0.28), c.withValues(alpha: 0)]),
          ),
        ),
      );
}
