import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_auth_service.dart';
import '../ui/kit.dart';

/// Anmeldung: oben der Markenverlauf mit geschwungener Kante, darunter das Formular.
class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  /// Uhr für die Sperr-Anzeige (in Tests austauschbar).
  @visibleForTesting
  static DateTime Function() now = DateTime.now;
  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _form = GlobalKey<FormState>();
  final _email = TextEditingController();
  final _password = TextEditingController();
  bool _obscure = true;
  bool _loading = false;
  String? _error;
  DateTime? _lockedUntil;
  Timer? _ticker;

  int get _lockLeft {
    if (_lockedUntil == null) return 0;
    final ms = _lockedUntil!.difference(LoginScreen.now()).inMilliseconds;
    return ms <= 0 ? 0 : (ms + 999) ~/ 1000; // aufrunden: nie zu kurz anzeigen
  }

  static String _mmss(int s) => '${s ~/ 60}:${(s % 60).toString().padLeft(2, '0')}';

  void _startLock(int seconds) {
    _lockedUntil = LoginScreen.now().add(Duration(seconds: seconds));
    _ticker?.cancel();
    _ticker = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted) return t.cancel();
      if (_lockLeft <= 0) {
        t.cancel();
        setState(() {
          _lockedUntil = null;
          _error = null;
        });
      } else {
        setState(() {});
      }
    });
  }

  @override
  void dispose() {
    _ticker?.cancel();
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_loading || _lockLeft > 0 || !(_form.currentState?.validate() ?? false)) return;
    FocusScope.of(context).unfocus();
    setState(() {
      _loading = true;
      _error = null;
    });
    final r = await context.read<PortalAuthService>().login(_email.text, _password.text);
    if (!mounted) return;
    if (r.success) {
      TextInput.finishAutofillContext();
      HapticFeedback.mediumImpact();
    }
    if (!r.success && (r.retryAfter ?? 0) > 0) _startLock(r.retryAfter!);
    setState(() {
      _loading = false;
      _error = r.success ? null : r.message;
    });
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final h = MediaQuery.sizeOf(context).height;
    final heroH = (h * 0.38).clamp(250.0, 360.0);

    return Scaffold(
      body: SingleChildScrollView(
        keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
        child: Column(children: [
          // ── Markenbereich ─────────────────────────────────────────
          ClipPath(
            clipper: _WaveClipper(),
            child: Container(
              constraints: BoxConstraints(minHeight: heroH),
              width: double.infinity,
              decoration: const BoxDecoration(gradient: AppTheme.sunset),
              child: Stack(alignment: AlignmentDirectional.bottomStart, children: [
                Positioned(top: -60, right: -40, child: _bubble(200, 0.16)),
                Positioned(bottom: 30, left: -50, child: _bubble(160, 0.10)),
                for (final p in const [(0.12, 0.30, -0.5, 26.0), (0.78, 0.58, 0.4, 20.0), (0.62, 0.20, -0.2, 16.0)])
                  Positioned(
                    left: MediaQuery.sizeOf(context).width * p.$1,
                    top: heroH * p.$2,
                    child: Transform.rotate(
                      angle: p.$3,
                      child: Icon(Icons.pets_rounded, color: Colors.white.withValues(alpha: 0.18), size: p.$4),
                    ),
                  ),
                SafeArea(
                  child: Padding(
                    padding: const EdgeInsets.fromLTRB(28, 24, 28, 56),
                    child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
                      Container(
                        width: 58,
                        height: 58,
                        decoration: BoxDecoration(
                          color: Colors.white,
                          borderRadius: BorderRadius.circular(20),
                          boxShadow: [BoxShadow(color: AppTheme.ink.withValues(alpha: 0.2), blurRadius: 24, offset: const Offset(0, 10))],
                        ),
                        child: const SunsetMask(child: Icon(Icons.pets_rounded, size: 32)),
                      ),
                      const SizedBox(height: 28),
                      Text('Schön, dass\nSie da sind.', style: AppTheme.serif(36, color: Colors.white, weight: FontWeight.w700, height: 1.08)),
                      const SizedBox(height: 8),
                      Text('Alles rund um Ihr Tier – an einem Ort.',
                          style: TextStyle(color: Colors.white.withValues(alpha: 0.92), fontSize: 15, fontWeight: FontWeight.w600)),
                    ]),
                  ),
                ),
              ]),
            ),
          ),

          // ── Formular ──────────────────────────────────────────────
          Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 460),
              child: Padding(
                padding: const EdgeInsets.fromLTRB(24, 8, 24, 24),
                child: AutofillGroup(
                  child: Form(
                    key: _form,
                    child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                      Text('Anmelden', style: Theme.of(context).textTheme.headlineMedium),
                      const SizedBox(height: 4),
                      Text('Mit Ihren Zugangsdaten für das Besitzerportal.', style: TextStyle(color: cs.onSurfaceVariant)),
                      const SizedBox(height: 22),
                      TextFormField(
                        controller: _email,
                        keyboardType: TextInputType.emailAddress,
                        autofillHints: const [AutofillHints.email, AutofillHints.username],
                        textInputAction: TextInputAction.next,
                        autocorrect: false,
                        decoration: const InputDecoration(hintText: 'E-Mail-Adresse', prefixIcon: Icon(Icons.alternate_email_rounded)),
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
                          hintText: 'Passwort',
                          prefixIcon: const Icon(Icons.lock_outline_rounded),
                          suffixIcon: IconButton(
                            tooltip: _obscure ? 'Passwort anzeigen' : 'Passwort verbergen',
                            onPressed: () => setState(() => _obscure = !_obscure),
                            icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined),
                          ),
                        ),
                        validator: (v) => (v == null || v.isEmpty) ? 'Bitte Passwort eingeben' : null,
                      ),
                      AnimatedSize(
                        duration: const Duration(milliseconds: 220),
                        child: _lockLeft > 0
                            ? _LockBox(text: 'Zu viele Anmeldeversuche. Neuer Versuch möglich in', time: _mmss(_lockLeft))
                            : _error == null
                            ? const SizedBox(width: double.infinity)
                            : Container(
                                margin: const EdgeInsets.only(top: 14),
                                padding: const EdgeInsets.all(14),
                                decoration: BoxDecoration(
                                  color: AppTheme.danger.withValues(alpha: 0.1),
                                  borderRadius: BorderRadius.circular(16),
                                ),
                                child: Row(children: [
                                  const Icon(Icons.error_outline_rounded, color: AppTheme.danger, size: 20),
                                  const SizedBox(width: 10),
                                  Expanded(child: Text(_error!, style: const TextStyle(color: AppTheme.danger, fontWeight: FontWeight.w700))),
                                ]),
                              ),
                      ),
                      const SizedBox(height: 22),
                      SunsetButton(
                        label: _lockLeft > 0 ? 'Bitte warten · ${_mmss(_lockLeft)}' : 'Anmelden',
                        icon: _lockLeft > 0 ? Icons.hourglass_top_rounded : Icons.arrow_forward_rounded,
                        loading: _loading,
                        onPressed: _lockLeft > 0 ? null : _submit,
                      ),
                      const SizedBox(height: 22),
                      Container(
                        padding: const EdgeInsets.all(14),
                        decoration: BoxDecoration(color: cs.surfaceContainer, borderRadius: BorderRadius.circular(16)),
                        child: Row(children: [
                          Icon(Icons.mark_email_unread_outlined, color: cs.onSurfaceVariant, size: 20),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Text('Noch kein Zugang? Ihre Praxis schickt Ihnen eine Einladung per E-Mail.',
                                style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13)),
                          ),
                        ]),
                      ),
                      const SizedBox(height: 16),
                      Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                        Icon(Icons.lock_rounded, size: 13, color: cs.onSurfaceVariant),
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
        ]),
      ),
    );
  }

  Widget _bubble(double size, double a) => Container(
        width: size,
        height: size,
        decoration: BoxDecoration(shape: BoxShape.circle, color: Colors.white.withValues(alpha: a)),
      );
}

/// Hinweis während der Anmeldesperre mit herunterlaufender Zeit.
class _LockBox extends StatelessWidget {
  final String text;
  final String time;
  const _LockBox({required this.text, required this.time});

  @override
  Widget build(BuildContext context) {
    return Container(
      key: const ValueKey('login-lock'),
      width: double.infinity,
      margin: const EdgeInsets.only(top: 14),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(color: AppTheme.warning.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(16)),
      child: Row(children: [
        const Icon(Icons.timer_outlined, color: AppTheme.warning, size: 22),
        const SizedBox(width: 12),
        Expanded(
          child: Text.rich(
            TextSpan(children: [
              TextSpan(text: '$text '),
              TextSpan(text: time, style: const TextStyle(fontWeight: FontWeight.w800, fontFeatures: [FontFeature.tabularFigures()])),
              const TextSpan(text: ' Minuten.'),
            ]),
            style: TextStyle(color: Theme.of(context).colorScheme.onSurface, fontWeight: FontWeight.w600),
          ),
        ),
      ]),
    );
  }
}

class _WaveClipper extends CustomClipper<Path> {
  @override
  Path getClip(Size s) {
    final p = Path()..lineTo(0, s.height - 46);
    p.cubicTo(s.width * 0.25, s.height + 6, s.width * 0.6, s.height - 70, s.width, s.height - 18);
    p.lineTo(s.width, 0);
    p.close();
    return p;
  }

  @override
  bool shouldReclip(_WaveClipper old) => false;
}
