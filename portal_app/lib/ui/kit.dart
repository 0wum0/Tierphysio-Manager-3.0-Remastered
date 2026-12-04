import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:intl/intl.dart';
import 'package:provider/provider.dart';
import 'package:shimmer/shimmer.dart';

import '../core/theme.dart';
import '../services/portal_api_service.dart';
import '../services/portal_data.dart';
import '../widgets/auth_image.dart';

/* ─────────────────────────── Helfer ─────────────────────────── */

PortalApiService apiOf(BuildContext context) => context.read<PortalData>().api;

List<Map<String, dynamic>> asMaps(dynamic v) =>
    v is List ? v.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList() : <Map<String, dynamic>>[];

/// Formatierung für Datum, Zeit, Geld und Alter.
class Fmt {
  static final _euro = NumberFormat.currency(locale: 'de_DE', symbol: '€');

  static DateTime? parse(dynamic v) {
    if (v == null) return null;
    final s = '$v'.trim();
    if (s.isEmpty || s == 'null' || s.startsWith('0000')) return null;
    return DateTime.tryParse(s.replaceFirst(' ', 'T'));
  }

  static double num0(dynamic v) => v is num ? v.toDouble() : double.tryParse('${v ?? ''}'.replaceAll(',', '.')) ?? 0;
  static String euro(dynamic v) => _euro.format(num0(v));
  static String time(DateTime d) => DateFormat('HH:mm', 'de_DE').format(d);
  static String date(DateTime d) => DateFormat('dd.MM.yyyy', 'de_DE').format(d);
  static String dayMonth(DateTime d) => DateFormat('d. MMMM', 'de_DE').format(d);
  static String weekday(DateTime d) => DateFormat('EEEE', 'de_DE').format(d);
  static String weekdayShort(DateTime d) => DateFormat('EEE', 'de_DE').format(d).replaceAll('.', '');
  static String monthShort(DateTime d) => DateFormat('MMM', 'de_DE').format(d).replaceAll('.', '').toUpperCase();
  static String long(DateTime d) => DateFormat('EEEE, d. MMMM', 'de_DE').format(d);

  static String relDay(DateTime d) {
    final today = DateTime.now();
    final a = DateTime(today.year, today.month, today.day);
    final b = DateTime(d.year, d.month, d.day);
    final diff = b.difference(a).inDays;
    if (diff == 0) return 'Heute';
    if (diff == 1) return 'Morgen';
    if (diff == -1) return 'Gestern';
    if (diff > 1 && diff < 7) return weekday(d);
    return dayMonth(d);
  }

  /// „in 3 Tagen“, „in 5 Std.“, „jetzt“
  static String countdown(DateTime d) {
    final diff = d.difference(DateTime.now());
    if (diff.isNegative) return 'läuft';
    if (diff.inMinutes < 60) return 'in ${math.max(1, diff.inMinutes)} Min.';
    if (diff.inHours < 24) return 'in ${diff.inHours} Std.';
    final days = (diff.inHours / 24).ceil();
    return days == 1 ? 'morgen' : 'in $days Tagen';
  }

  static String age(dynamic birth) {
    final b = parse(birth);
    if (b == null) return '';
    final now = DateTime.now();
    var years = now.year - b.year;
    var months = now.month - b.month;
    if (now.day < b.day) months--;
    if (months < 0) {
      years--;
      months += 12;
    }
    if (years <= 0) return months <= 1 ? '1 Monat' : '$months Monate';
    return years == 1 ? '1 Jahr' : '$years Jahre';
  }

  static String firstName(String full) => full.trim().split(RegExp(r'\s+')).first;

  static String greeting() {
    final h = DateTime.now().hour;
    if (h < 11) return 'Guten Morgen';
    if (h < 17) return 'Hallo';
    if (h < 22) return 'Guten Abend';
    return 'Gute Nacht';
  }
}

void toast(BuildContext context, String text, {bool error = false}) {
  ScaffoldMessenger.of(context)
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(
      content: Row(children: [
        Icon(error ? Icons.error_outline_rounded : Icons.check_circle_rounded,
            color: error ? const Color(0xFFFF9AA2) : const Color(0xFF8BE3C4), size: 20),
        const SizedBox(width: 10),
        Expanded(child: Text(text)),
      ]),
    ));
}

/* ─────────────────────────── Flächen ─────────────────────────── */

/// Karte mit sanftem Drück-Effekt.
class PCard extends StatefulWidget {
  final Widget child;
  final VoidCallback? onTap;
  final EdgeInsetsGeometry padding;
  final EdgeInsetsGeometry margin;
  final Gradient? gradient;
  final Color? color;
  final double radius;
  final bool shadow;

  const PCard({
    super.key,
    required this.child,
    this.onTap,
    this.padding = const EdgeInsets.all(18),
    this.margin = const EdgeInsets.symmetric(horizontal: 20, vertical: 7),
    this.gradient,
    this.color,
    this.radius = AppTheme.radiusL,
    this.shadow = true,
  });

  @override
  State<PCard> createState() => _PCardState();
}

class _PCardState extends State<PCard> {
  bool _down = false;

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final dark = cs.brightness == Brightness.dark;
    final box = AnimatedScale(
      scale: _down ? 0.975 : 1,
      duration: const Duration(milliseconds: 140),
      curve: Curves.easeOut,
      child: Container(
        decoration: BoxDecoration(
          color: widget.gradient == null ? (widget.color ?? cs.surface) : null,
          gradient: widget.gradient,
          borderRadius: BorderRadius.circular(widget.radius),
          border: widget.gradient == null && widget.color == null
              ? Border.all(color: cs.outlineVariant.withValues(alpha: dark ? 1 : 0.7))
              : null,
          boxShadow: widget.shadow
              ? [
                  BoxShadow(
                    color: (widget.gradient != null ? AppTheme.rose : const Color(0xFF6B4A3A))
                        .withValues(alpha: dark ? 0.12 : (widget.gradient != null ? 0.28 : 0.06)),
                    blurRadius: widget.gradient != null ? 28 : 22,
                    offset: const Offset(0, 10),
                  ),
                ]
              : null,
        ),
        child: Material(
          type: MaterialType.transparency,
          child: InkWell(
            borderRadius: BorderRadius.circular(widget.radius),
            onTap: widget.onTap == null
                ? null
                : () {
                    HapticFeedback.selectionClick();
                    widget.onTap!();
                  },
            onHighlightChanged: widget.onTap == null ? null : (v) => setState(() => _down = v),
            child: Padding(padding: widget.padding, child: widget.child),
          ),
        ),
      ),
    );
    return Padding(padding: widget.margin, child: box);
  }
}

/// Text oder Icon im Markenverlauf.
class SunsetMask extends StatelessWidget {
  final Widget child;
  const SunsetMask({super.key, required this.child});
  @override
  Widget build(BuildContext context) => ShaderMask(
        blendMode: BlendMode.srcIn,
        shaderCallback: (r) => AppTheme.sunset.createShader(r),
        child: child,
      );
}

/// Knopf im Markenverlauf.
class SunsetButton extends StatelessWidget {
  final String label;
  final IconData? icon;
  final VoidCallback? onPressed;
  final bool loading;
  const SunsetButton({super.key, required this.label, this.icon, this.onPressed, this.loading = false});

  @override
  Widget build(BuildContext context) {
    final enabled = onPressed != null && !loading;
    return AnimatedOpacity(
      duration: const Duration(milliseconds: 200),
      opacity: enabled ? 1 : 0.6,
      child: Container(
        height: 56,
        decoration: BoxDecoration(
          gradient: AppTheme.sunset,
          borderRadius: BorderRadius.circular(18),
          boxShadow: [BoxShadow(color: AppTheme.rose.withValues(alpha: 0.35), blurRadius: 22, offset: const Offset(0, 10))],
        ),
        child: Material(
          type: MaterialType.transparency,
          child: InkWell(
            borderRadius: BorderRadius.circular(18),
            onTap: enabled ? onPressed : null,
            child: Center(
              child: loading
                  ? const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2.6, color: Colors.white))
                  : Row(mainAxisSize: MainAxisSize.min, children: [
                      if (icon != null) ...[Icon(icon, color: Colors.white, size: 20), const SizedBox(width: 10)],
                      Flexible(
                        child: Text(label,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 16, letterSpacing: 0.2)),
                      ),
                    ]),
            ),
          ),
        ),
      ),
    );
  }
}

/// Großer Seitentitel in Serifenschrift.
class PageTitle extends StatelessWidget {
  final String title;
  final String? eyebrow;
  final String? subtitle;
  final Widget? trailing;
  const PageTitle(this.title, {super.key, this.eyebrow, this.subtitle, this.trailing});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.fromLTRB(24, 12, 16, 10),
      child: Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            if (eyebrow != null)
              Padding(
                padding: const EdgeInsets.only(bottom: 4),
                child: Text(eyebrow!.toUpperCase(),
                    style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w800, letterSpacing: 1.4, color: cs.primary)),
              ),
            Text(title, style: Theme.of(context).textTheme.displaySmall),
            if (subtitle != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(subtitle!, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 14.5)),
              ),
          ]),
        ),
        if (trailing != null) trailing!,
      ]),
    );
  }
}

class SectionTitle extends StatelessWidget {
  final String title;
  final String? action;
  final VoidCallback? onAction;
  const SectionTitle(this.title, {super.key, this.action, this.onAction});

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(24, 22, 14, 6),
      child: Row(children: [
        Expanded(child: Text(title, style: Theme.of(context).textTheme.headlineSmall)),
        if (action != null) TextButton(onPressed: onAction, child: Text(action!)),
      ]),
    );
  }
}

class Pill extends StatelessWidget {
  final String text;
  final Color color;
  final IconData? icon;
  const Pill(this.text, {super.key, required this.color, this.icon});

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
      decoration: BoxDecoration(color: color.withValues(alpha: 0.13), borderRadius: BorderRadius.circular(999)),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        if (icon != null) ...[Icon(icon, size: 13, color: color), const SizedBox(width: 4)],
        Flexible(
          child: Text(text, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(color: color, fontSize: 11.5, fontWeight: FontWeight.w800)),
        ),
      ]),
    );
  }
}

class IconBadge extends StatelessWidget {
  final IconData icon;
  final Color color;
  final double size;
  const IconBadge(this.icon, {super.key, required this.color, this.size = 46});

  @override
  Widget build(BuildContext context) {
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(color: color.withValues(alpha: 0.13), borderRadius: BorderRadius.circular(size * 0.34)),
      child: Icon(icon, color: color, size: size * 0.48),
    );
  }
}

/* ─────────────────────────── Tiere ─────────────────────────── */

/// Tierfoto rund mit Markenverlauf-Ring (wie eine „Story“).
class PetAvatar extends StatelessWidget {
  final String? url;
  final String name;
  final double size;
  final bool ring;
  const PetAvatar({super.key, this.url, this.name = '', this.size = 56, this.ring = true});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final inner = size - (ring ? 7 : 0);
    final fallback = Container(
      width: inner,
      height: inner,
      decoration: BoxDecoration(shape: BoxShape.circle, gradient: AppTheme.sunsetSoft(cs.brightness)),
      child: Center(
        child: name.isEmpty
            ? Icon(Icons.pets_rounded, color: AppTheme.rose, size: inner * 0.45)
            : Text(name.characters.first.toUpperCase(), style: AppTheme.serif(inner * 0.42, color: AppTheme.rose)),
      ),
    );
    final photo = (url == null || url!.isEmpty)
        ? fallback
        : ClipOval(child: AuthImage(url: url!, width: inner, height: inner, errorWidget: fallback));
    if (!ring) return SizedBox(width: size, height: size, child: photo);
    return Container(
      width: size,
      height: size,
      padding: const EdgeInsets.all(2.5),
      decoration: const BoxDecoration(shape: BoxShape.circle, gradient: AppTheme.sunset),
      child: Container(
        padding: const EdgeInsets.all(1.5),
        decoration: BoxDecoration(shape: BoxShape.circle, color: Theme.of(context).scaffoldBackgroundColor),
        child: photo,
      ),
    );
  }
}

/* ─────────────────────────── Fortschritt ─────────────────────────── */

/// Ring mit Verlaufsfüllung.
class ProgressRing extends StatelessWidget {
  final double value;
  final double size;
  final double stroke;
  final Widget? child;
  const ProgressRing({super.key, required this.value, this.size = 64, this.stroke = 7, this.child});

  @override
  Widget build(BuildContext context) {
    final track = Theme.of(context).colorScheme.outlineVariant;
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: 0, end: value.clamp(0.0, 1.0)),
      duration: const Duration(milliseconds: 700),
      curve: Curves.easeOutCubic,
      builder: (_, v, __) => SizedBox(
        width: size,
        height: size,
        child: CustomPaint(
          painter: _RingPainter(v, stroke, track),
          child: Center(child: child),
        ),
      ),
    );
  }
}

class _RingPainter extends CustomPainter {
  final double v;
  final double stroke;
  final Color track;
  _RingPainter(this.v, this.stroke, this.track);

  @override
  void paint(Canvas canvas, Size size) {
    final rect = Offset.zero & size;
    final r = rect.deflate(stroke / 2);
    canvas.drawArc(r, 0, math.pi * 2, false, Paint()
      ..color = track
      ..style = PaintingStyle.stroke
      ..strokeWidth = stroke);
    if (v <= 0) return;
    final p = Paint()
      ..shader = const SweepGradient(
        startAngle: -math.pi / 2,
        endAngle: math.pi * 1.5,
        colors: [AppTheme.peach, AppTheme.rose, AppTheme.violet, AppTheme.peach],
        stops: [0, 0.45, 0.85, 1],
      ).createShader(rect)
      ..style = PaintingStyle.stroke
      ..strokeCap = StrokeCap.round
      ..strokeWidth = stroke;
    canvas.drawArc(r, -math.pi / 2, math.pi * 2 * v, false, p);
  }

  @override
  bool shouldRepaint(_RingPainter o) => o.v != v || o.track != track;
}

/* ─────────────────────────── Zustände ─────────────────────────── */

class EmptyState extends StatelessWidget {
  final IconData icon;
  final String title;
  final String text;
  final String? action;
  final VoidCallback? onAction;
  const EmptyState({super.key, required this.icon, required this.title, required this.text, this.action, this.onAction});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.fromLTRB(36, 48, 36, 48),
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        Container(
          width: 104,
          height: 104,
          decoration: BoxDecoration(shape: BoxShape.circle, gradient: AppTheme.sunsetSoft(cs.brightness)),
          child: SunsetMask(child: Icon(icon, size: 46)),
        ),
        const SizedBox(height: 22),
        Text(title, textAlign: TextAlign.center, style: Theme.of(context).textTheme.headlineSmall),
        const SizedBox(height: 8),
        Text(text, textAlign: TextAlign.center, style: TextStyle(color: cs.onSurfaceVariant, height: 1.45)),
        if (action != null) ...[
          const SizedBox(height: 22),
          FilledButton.tonal(onPressed: onAction, child: Text(action!)),
        ],
      ]),
    );
  }
}

class ErrorState extends StatelessWidget {
  final String message;
  final VoidCallback onRetry;
  const ErrorState({super.key, required this.message, required this.onRetry});

  static String friendly(Object e) {
    final s = e.toString();
    if (s.contains('SocketException') || s.contains('Failed host lookup') || s.contains('TimeoutException')) {
      return 'Keine Verbindung. Bitte prüfen Sie Ihr Internet.';
    }
    if (s.contains('(401)')) return 'Ihre Sitzung ist abgelaufen. Bitte melden Sie sich neu an.';
    if (e is PortalApiException && e.message.length < 160 && !e.message.contains('<')) return e.message;
    return 'Etwas ist schiefgelaufen. Bitte versuchen Sie es erneut.';
  }

  @override
  Widget build(BuildContext context) {
    return EmptyState(icon: Icons.cloud_off_rounded, title: 'Das hat nicht geklappt', text: message, action: 'Erneut versuchen', onAction: onRetry);
  }
}

/// Platzhalter beim Laden.
class SkeletonList extends StatelessWidget {
  final int count;
  final double height;
  const SkeletonList({super.key, this.count = 4, this.height = 92});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Shimmer.fromColors(
      baseColor: cs.surfaceContainer,
      highlightColor: cs.surface,
      child: Column(children: [
        for (var i = 0; i < count; i++)
          Container(
            height: height,
            margin: const EdgeInsets.symmetric(horizontal: 20, vertical: 7),
            decoration: BoxDecoration(color: cs.surfaceContainer, borderRadius: BorderRadius.circular(AppTheme.radiusL)),
          ),
      ]),
    );
  }
}

/// Status für Termine.
(String, Color) appointmentStatus(String? s) => switch (s) {
      'confirmed' || 'bestätigt' => ('Bestätigt', AppTheme.success),
      'cancelled' || 'storniert' => ('Abgesagt', AppTheme.danger),
      'completed' || 'abgeschlossen' => ('Erledigt', AppTheme.mint),
      'noshow' || 'no_show' => ('Verpasst', AppTheme.warning),
      _ => ('Geplant', AppTheme.violet),
    };

/// Status für Rechnungen.
(String, Color, bool) invoiceStatus(String? s) => switch (s) {
      'paid' || 'bezahlt' => ('Bezahlt', AppTheme.success, false),
      'overdue' || 'überfällig' => ('Überfällig', AppTheme.danger, true),
      'open' || 'offen' || 'sent' || 'versendet' => ('Offen', AppTheme.warning, true),
      'cancelled' || 'storniert' => ('Storniert', Colors.blueGrey, false),
      'draft' || 'entwurf' => ('Entwurf', Colors.blueGrey, false),
      _ => (s ?? '–', Colors.blueGrey, false),
    };
