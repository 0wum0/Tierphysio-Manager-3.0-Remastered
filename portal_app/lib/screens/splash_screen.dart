import 'dart:math' as math;

import 'package:flutter/material.dart';

import '../core/theme.dart';
import '../services/portal_auth_service.dart';

/// Start-Animation: Pfotenspur läuft zur Mitte → Logo mit Herzschlag → Schriftzug.
class SplashScreen extends StatefulWidget {
  final PortalAuthService authService;
  final VoidCallback onComplete;
  const SplashScreen({super.key, required this.authService, required this.onComplete});

  @override
  State<SplashScreen> createState() => _SplashScreenState();
}

class _SplashScreenState extends State<SplashScreen> with TickerProviderStateMixin {
  late final AnimationController _intro = AnimationController(vsync: this, duration: const Duration(milliseconds: 2100));
  late final AnimationController _beat = AnimationController(vsync: this, duration: const Duration(milliseconds: 1100));
  late final AnimationController _bg = AnimationController(vsync: this, duration: const Duration(seconds: 6));
  late final AnimationController _exit = AnimationController(vsync: this, duration: const Duration(milliseconds: 480));

  @override
  void initState() {
    super.initState();
    _bg.repeat(reverse: true);
    _run();
  }

  Future<void> _run() async {
    // Sitzung parallel laden; Fehler dürfen den Start nicht blockieren.
    final init = widget.authService.init().catchError((Object _) {});
    _intro.forward();
    await Future.delayed(const Duration(milliseconds: 1300));
    if (!mounted) return;
    _beat.repeat();
    await Future.wait([init, Future.delayed(const Duration(milliseconds: 1200))]);
    if (!mounted) return;
    await _exit.forward();
    if (mounted) widget.onComplete();
  }

  @override
  void dispose() {
    _intro.dispose();
    _beat.dispose();
    _bg.dispose();
    _exit.dispose();
    super.dispose();
  }

  double _seg(double t, double a, double b, [Curve c = Curves.easeOutCubic]) => c.transform(((t - a) / (b - a)).clamp(0.0, 1.0));

  @override
  Widget build(BuildContext context) {
    return AnimatedBuilder(
      animation: Listenable.merge([_intro, _beat, _bg, _exit]),
      builder: (context, _) {
        final t = _intro.value;
        final size = MediaQuery.sizeOf(context);
        final exit = _exit.value;
        final logoIn = _seg(t, 0.42, 0.72, Curves.easeOutBack);
        final word = _seg(t, 0.62, 0.9);
        final tag = _seg(t, 0.78, 1.0);
        final beat = _beat.isAnimating ? math.sin(_beat.value * math.pi * 2).abs() : 0.0;

        return Opacity(
          opacity: (1 - exit).clamp(0.0, 1.0),
          child: Transform.scale(
            scale: 1 + exit * 0.06,
            child: Container(
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment(-1 + _bg.value * 0.6, -1),
                  end: Alignment(1, 1 - _bg.value * 0.6),
                  colors: const [AppTheme.peach, AppTheme.rose, AppTheme.violet],
                ),
              ),
              child: Stack(children: [
                // Weiche Lichtkreise
                Positioned(top: -size.width * 0.3, right: -size.width * 0.25, child: _glow(size.width * 0.9, 0.18)),
                Positioned(bottom: -size.width * 0.35, left: -size.width * 0.3, child: _glow(size.width, 0.12)),

                // Pfotenspur: von unten links zur Mitte
                for (var i = 0; i < 5; i++) _print(i, t, size),

                SafeArea(
                  child: Center(
                    child: Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 28),
                      child: Column(mainAxisSize: MainAxisSize.min, children: [
                        Transform.scale(
                          scale: logoIn * (1 + beat * 0.06),
                          child: Opacity(
                            opacity: logoIn.clamp(0.0, 1.0),
                            child: Container(
                              width: 112,
                              height: 112,
                              decoration: BoxDecoration(
                                color: Colors.white,
                                borderRadius: BorderRadius.circular(36),
                                boxShadow: [
                                  BoxShadow(color: AppTheme.ink.withValues(alpha: 0.25), blurRadius: 40, offset: const Offset(0, 18)),
                                  BoxShadow(color: Colors.white.withValues(alpha: 0.35 * beat), blurRadius: 30, spreadRadius: 6),
                                ],
                              ),
                              child: ShaderMask(
                                blendMode: BlendMode.srcIn,
                                shaderCallback: (r) => AppTheme.sunset.createShader(r),
                                child: const Icon(Icons.pets_rounded, size: 60),
                              ),
                            ),
                          ),
                        ),
                        const SizedBox(height: 30),
                        Opacity(
                          opacity: word,
                          child: Transform.translate(
                            offset: Offset(0, (1 - word) * 18),
                            child: FittedBox(
                              fit: BoxFit.scaleDown,
                              child: Text('TheraPano', style: AppTheme.serif(46, color: Colors.white, weight: FontWeight.w700)),
                            ),
                          ),
                        ),
                        const SizedBox(height: 10),
                        Opacity(
                          opacity: tag,
                          child: Text(
                            'Ihr Tier. Ihre Praxis. Immer nah.',
                            textAlign: TextAlign.center,
                            style: TextStyle(
                              color: Colors.white.withValues(alpha: 0.9),
                              fontSize: 15,
                              fontWeight: FontWeight.w600,
                              letterSpacing: 0.3,
                            ),
                          ),
                        ),
                      ]),
                    ),
                  ),
                ),
              ]),
            ),
          ),
        );
      },
    );
  }

  Widget _glow(double size, double alpha) => Container(
        width: size,
        height: size,
        decoration: BoxDecoration(
          shape: BoxShape.circle,
          gradient: RadialGradient(colors: [Colors.white.withValues(alpha: alpha), Colors.white.withValues(alpha: 0)]),
        ),
      );

  /// Ein Pfotenabdruck der Spur – erscheint nacheinander und verblasst wieder.
  Widget _print(int i, double t, Size size) {
    final start = i * 0.08;
    final appear = _seg(t, start, start + 0.12);
    final fade = 1 - _seg(t, 0.5 + i * 0.04, 0.75 + i * 0.04);
    final o = (appear * fade).clamp(0.0, 1.0);
    // Zickzack-Spur diagonal nach oben
    final p = i / 4;
    final x = size.width * (0.12 + p * 0.34) + (i.isEven ? -14.0 : 14.0);
    final y = size.height * (0.86 - p * 0.3);
    return Positioned(
      left: x,
      top: y,
      child: Opacity(
        opacity: o * 0.55,
        child: Transform.rotate(
          angle: -0.6,
          child: Transform.scale(scale: 0.7 + appear * 0.3, child: const Icon(Icons.pets_rounded, color: Colors.white, size: 30)),
        ),
      ),
    );
  }
}
