import 'package:cached_network_image/cached_network_image.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:intl/intl.dart';
import 'package:shimmer/shimmer.dart';

import '../core/theme.dart';
import '../services/api_service.dart';

/* ═══════════════════════════════════════════════════════════════════════
 *  TheraPano UI-Baukasten
 *  Alle neuen Bildschirme bauen auf diesen wenigen Bausteinen auf, damit
 *  die App überall gleich ruhig und vorhersehbar wirkt.
 * ═══════════════════════════════════════════════════════════════════════ */

/// Formatierung (deutsch).
class Fmt {
  static final _eur = NumberFormat.currency(locale: 'de_DE', symbol: '€');
  static final _eur0 = NumberFormat.currency(locale: 'de_DE', symbol: '€', decimalDigits: 0);

  static String euro(dynamic v, {bool round = false}) {
    final n = v is num ? v.toDouble() : double.tryParse('${v ?? ''}') ?? 0;
    return round ? _eur0.format(n) : _eur.format(n);
  }

  static double num0(dynamic v) => v is num ? v.toDouble() : double.tryParse('${v ?? ''}') ?? 0;
  static int int0(dynamic v) => v is int ? v : int.tryParse('${v ?? ''}') ?? 0;

  /// Server-Format „YYYY-MM-DD HH:MM:SS“ oder ISO.
  static DateTime? parse(dynamic v) {
    if (v == null) return null;
    final s = v.toString().trim();
    if (s.isEmpty) return null;
    return DateTime.tryParse(s.replaceFirst(' ', 'T'));
  }

  static String time(DateTime? d) => d == null ? '' : DateFormat('HH:mm').format(d);
  static String day(DateTime d) => DateFormat('EEE, d. MMM', 'de_DE').format(d);
  static String dayLong(DateTime d) => DateFormat('EEEE, d. MMMM', 'de_DE').format(d);
  static String date(dynamic v) {
    final d = v is DateTime ? v : parse(v);
    return d == null ? '' : DateFormat('dd.MM.yyyy').format(d);
  }

  static String ymd(DateTime d) => DateFormat('yyyy-MM-dd').format(d);

  static String relDay(DateTime d) {
    final now = DateTime.now();
    final a = DateTime(now.year, now.month, now.day);
    final b = DateTime(d.year, d.month, d.day);
    final diff = b.difference(a).inDays;
    if (diff == 0) return 'Heute';
    if (diff == 1) return 'Morgen';
    if (diff == -1) return 'Gestern';
    return day(d);
  }

  static String duration(int minutes) {
    if (minutes < 60) return '$minutes Min';
    final h = minutes ~/ 60, m = minutes % 60;
    return m == 0 ? '$h Std' : '$h Std $m Min';
  }

  static String initials(String name) {
    final parts = name.trim().split(RegExp(r'\s+')).where((p) => p.isNotEmpty).toList();
    if (parts.isEmpty) return '?';
    if (parts.length == 1) return parts.first.substring(0, 1).toUpperCase();
    return (parts.first.substring(0, 1) + parts.last.substring(0, 1)).toUpperCase();
  }
}

/// Status-Farben und -Texte für Rechnungen und Termine.
class TpStatus {
  static Color invoiceColor(String? s) => switch (s) {
        'paid' => AppTheme.success,
        'overdue' => AppTheme.danger,
        'open' => AppTheme.warning,
        'draft' => AppTheme.tertiary,
        'cancelled' => Colors.blueGrey,
        _ => Colors.blueGrey,
      };

  static String invoiceLabel(String? s) => switch (s) {
        'paid' => 'Bezahlt',
        'overdue' => 'Überfällig',
        'open' => 'Offen',
        'draft' => 'Entwurf',
        'cancelled' => 'Storniert',
        _ => s ?? '–',
      };

  static Color appointmentColor(String? s) => switch (s) {
        'confirmed' => AppTheme.success,
        'done' || 'completed' => AppTheme.tertiary,
        'cancelled' => AppTheme.danger,
        'noshow' || 'no_show' => AppTheme.warning,
        _ => AppTheme.primary,
      };

  static String appointmentLabel(String? s) => switch (s) {
        'scheduled' => 'Geplant',
        'confirmed' => 'Bestätigt',
        'done' || 'completed' => 'Erledigt',
        'cancelled' => 'Abgesagt',
        'noshow' || 'no_show' => 'Nicht erschienen',
        _ => s ?? '',
      };

  static IconData speciesIcon(String? species) {
    final s = (species ?? '').toLowerCase();
    if (s.contains('pferd') || s.contains('pony')) return Icons.bedroom_baby_outlined;
    if (s.contains('katze')) return Icons.pets_rounded;
    return Icons.pets_rounded;
  }

  static Color hexColor(dynamic hex, [Color fallback = AppTheme.primary]) {
    final s = (hex ?? '').toString().replaceAll('#', '').trim();
    if (s.length != 6) return fallback;
    final v = int.tryParse(s, radix: 16);
    return v == null ? fallback : Color(0xFF000000 | v);
  }
}

/// Weiche Karte mit optionalem Tippen (leichtes Einsinken beim Drücken).
class TpCard extends StatefulWidget {
  final Widget child;
  final VoidCallback? onTap;
  final VoidCallback? onLongPress;
  final EdgeInsetsGeometry padding;
  final EdgeInsetsGeometry margin;
  final Color? color;
  final Gradient? gradient;
  final double radius;
  final bool outlined;

  const TpCard({
    super.key,
    required this.child,
    this.onTap,
    this.onLongPress,
    this.padding = const EdgeInsets.all(16),
    this.margin = const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
    this.color,
    this.gradient,
    this.radius = AppTheme.radius,
    this.outlined = true,
  });

  @override
  State<TpCard> createState() => _TpCardState();
}

class _TpCardState extends State<TpCard> {
  bool _down = false;

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final isDark = cs.brightness == Brightness.dark;
    final bg = widget.color ?? (isDark ? AppTheme.darkCard : AppTheme.lightCard);
    final br = BorderRadius.circular(widget.radius);
    final interactive = widget.onTap != null || widget.onLongPress != null;

    return Padding(
      padding: widget.margin,
      child: AnimatedScale(
        scale: _down ? 0.985 : 1,
        duration: const Duration(milliseconds: 120),
        child: DecoratedBox(
          decoration: BoxDecoration(
            color: widget.gradient == null ? bg : null,
            gradient: widget.gradient,
            borderRadius: br,
            border: widget.outlined && widget.gradient == null
                ? Border.all(color: cs.outlineVariant.withValues(alpha: isDark ? 0.9 : 0.6))
                : null,
            boxShadow: isDark
                ? null
                : [
                    BoxShadow(
                      color: const Color(0xFF1B1F4B).withValues(alpha: 0.045),
                      blurRadius: 18,
                      offset: const Offset(0, 6),
                    ),
                  ],
          ),
          child: Material(
            type: MaterialType.transparency,
            borderRadius: br,
            clipBehavior: Clip.antiAlias,
            child: InkWell(
              onTap: widget.onTap == null
                  ? null
                  : () {
                      HapticFeedback.selectionClick();
                      widget.onTap!();
                    },
              onLongPress: widget.onLongPress,
              onHighlightChanged: interactive ? (v) => setState(() => _down = v) : null,
              child: Padding(padding: widget.padding, child: widget.child),
            ),
          ),
        ),
      ),
    );
  }
}

/// Großer Seitenkopf (zieht beim Scrollen elegant zusammen).
class TpSliverHeader extends StatelessWidget {
  final String title;
  final String? subtitle;
  final List<Widget> actions;
  final Widget? bottom;
  final double bottomHeight;
  final Widget? leading;

  const TpSliverHeader({
    super.key,
    required this.title,
    this.subtitle,
    this.actions = const [],
    this.bottom,
    this.bottomHeight = 0,
    this.leading,
  });

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    final canPop = Navigator.of(context).canPop();
    return SliverAppBar(
      pinned: true,
      stretch: true,
      expandedHeight: (subtitle != null ? 128 : 112) + bottomHeight,
      collapsedHeight: kToolbarHeight,
      backgroundColor: cs.surface,
      leading: leading ?? (canPop ? const BackButton() : null),
      automaticallyImplyLeading: canPop,
      actions: [...actions, const SizedBox(width: 8)],
      bottom: bottom == null
          ? null
          : PreferredSize(preferredSize: Size.fromHeight(bottomHeight), child: bottom!),
      flexibleSpace: LayoutBuilder(builder: (context, c) {
        final top = MediaQuery.paddingOf(context).top;
        final max = (subtitle != null ? 128 : 112) + bottomHeight + top;
        final min = kToolbarHeight + top + bottomHeight;
        final f = ((c.maxHeight - min) / (max - min)).clamp(0.0, 1.0);
        return Stack(children: [
          Positioned(
            left: 20 + (canPop ? (1 - f) * 36 : 0),
            right: 20,
            bottom: bottomHeight + 10 + f * 6,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                if (subtitle != null && f > 0.25)
                  Opacity(
                    opacity: ((f - 0.25) / 0.75).clamp(0.0, 1.0),
                    child: Text(subtitle!,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: t.bodyMedium?.copyWith(color: cs.onSurfaceVariant, fontWeight: FontWeight.w500)),
                  ),
                Text(title,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle.lerp(
                      t.titleLarge?.copyWith(fontSize: 19),
                      t.headlineMedium?.copyWith(fontSize: 30),
                      f,
                    )),
              ],
            ),
          ),
        ]);
      }),
    );
  }
}

/// Abschnittstitel mit optionaler Aktion.
class TpSection extends StatelessWidget {
  final String title;
  final String? action;
  final VoidCallback? onAction;
  final EdgeInsetsGeometry padding;
  const TpSection(this.title, {super.key, this.action, this.onAction, this.padding = const EdgeInsets.fromLTRB(20, 20, 12, 6)});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: padding,
      child: Row(children: [
        Expanded(
          child: Text(title.toUpperCase(),
              style: TextStyle(fontSize: 12, letterSpacing: 1.1, fontWeight: FontWeight.w700, color: cs.onSurfaceVariant)),
        ),
        if (action != null)
          TextButton(onPressed: onAction, style: TextButton.styleFrom(visualDensity: VisualDensity.compact), child: Text(action!)),
      ]),
    );
  }
}

/// Kleine farbige Kennzeichnung.
class TpPill extends StatelessWidget {
  final String label;
  final Color color;
  final IconData? icon;
  final bool solid;
  const TpPill(this.label, {super.key, required this.color, this.icon, this.solid = false});

  @override
  Widget build(BuildContext context) {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    final fg = solid ? Colors.white : (isDark ? Color.lerp(color, Colors.white, 0.35)! : color);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3.5),
      decoration: BoxDecoration(
        color: solid ? color : color.withValues(alpha: isDark ? 0.22 : 0.11),
        borderRadius: BorderRadius.circular(999),
      ),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        if (icon != null) ...[Icon(icon, size: 12.5, color: fg), const SizedBox(width: 4)],
        Text(label, style: TextStyle(color: fg, fontSize: 11.5, fontWeight: FontWeight.w700, letterSpacing: 0.1)),
      ]),
    );
  }
}

/// Avatar mit Initialen auf zartem Farbverlauf (Farbe stabil je Name).
class TpAvatar extends StatelessWidget {
  final String name;
  final double size;
  final IconData? icon;
  final Color? color;
  const TpAvatar(this.name, {super.key, this.size = 44, this.icon, this.color});

  static const _palette = [
    Color(0xFF4F5BD5), Color(0xFF8A5CC2), Color(0xFF128A7E),
    Color(0xFFD9744F), Color(0xFF2F7FC1), Color(0xFFB4508A), Color(0xFF5D8A2E),
  ];

  static Color colorFor(String name) {
    var h = 0;
    for (final c in name.codeUnits) {
      h = (h * 31 + c) & 0x7fffffff;
    }
    return _palette[h % _palette.length];
  }

  @override
  Widget build(BuildContext context) {
    final c = color ?? colorFor(name);
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(size * 0.34),
        gradient: LinearGradient(
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
          colors: [c.withValues(alpha: 0.95), Color.lerp(c, Colors.black, 0.18)!],
        ),
      ),
      alignment: Alignment.center,
      child: icon != null
          ? Icon(icon, color: Colors.white, size: size * 0.48)
          : Text(Fmt.initials(name),
              style: TextStyle(color: Colors.white, fontWeight: FontWeight.w700, fontSize: size * 0.36, letterSpacing: 0.3)),
    );
  }
}

/// Runder Icon-Knopf mit zarter Fläche.
class TpIconBadge extends StatelessWidget {
  final IconData icon;
  final Color color;
  final double size;
  const TpIconBadge(this.icon, {super.key, required this.color, this.size = 42});

  @override
  Widget build(BuildContext context) {
    final isDark = Theme.of(context).brightness == Brightness.dark;
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(
        color: color.withValues(alpha: isDark ? 0.22 : 0.11),
        borderRadius: BorderRadius.circular(size * 0.36),
      ),
      child: Icon(icon, color: isDark ? Color.lerp(color, Colors.white, 0.3) : color, size: size * 0.5),
    );
  }
}

/// Kennzahl-Kachel.
class TpStat extends StatelessWidget {
  final String label;
  final String value;
  final IconData icon;
  final Color color;
  final String? hint;
  final VoidCallback? onTap;
  const TpStat({super.key, required this.label, required this.value, required this.icon, required this.color, this.hint, this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return TpCard(
      onTap: onTap,
      margin: EdgeInsets.zero,
      padding: const EdgeInsets.fromLTRB(14, 14, 14, 12),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          TpIconBadge(icon, color: color, size: 34),
          const Spacer(),
          if (onTap != null) Icon(Icons.chevron_right_rounded, size: 18, color: cs.onSurfaceVariant),
        ]),
        const SizedBox(height: 12),
        FittedBox(
          fit: BoxFit.scaleDown,
          alignment: Alignment.centerLeft,
          child: Text(value, style: const TextStyle(fontSize: 21, fontWeight: FontWeight.w800, letterSpacing: -0.5)),
        ),
        const SizedBox(height: 2),
        Text(label, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 12.5, color: cs.onSurfaceVariant, fontWeight: FontWeight.w500)),
        if (hint != null) ...[
          const SizedBox(height: 2),
          Text(hint!, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 11.5, color: color, fontWeight: FontWeight.w600)),
        ],
      ]),
    );
  }
}

/// Leerzustand – freundlich statt leer.
class TpEmpty extends StatelessWidget {
  final IconData icon;
  final String title;
  final String? text;
  final String? actionLabel;
  final VoidCallback? onAction;
  const TpEmpty({super.key, required this.icon, required this.title, this.text, this.actionLabel, this.onAction});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 32, vertical: 40),
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        Container(
          width: 84,
          height: 84,
          decoration: BoxDecoration(shape: BoxShape.circle, color: cs.primary.withValues(alpha: 0.08)),
          child: Icon(icon, size: 38, color: cs.primary.withValues(alpha: 0.75)),
        ),
        const SizedBox(height: 18),
        Text(title, textAlign: TextAlign.center, style: Theme.of(context).textTheme.titleMedium),
        if (text != null) ...[
          const SizedBox(height: 6),
          Text(text!, textAlign: TextAlign.center, style: TextStyle(color: cs.onSurfaceVariant)),
        ],
        if (actionLabel != null) ...[
          const SizedBox(height: 18),
          FilledButton.tonal(onPressed: onAction, child: Text(actionLabel!)),
        ],
      ]),
    );
  }
}

/// Fehleranzeige mit „Erneut versuchen“.
class TpError extends StatelessWidget {
  final String message;
  final VoidCallback onRetry;
  const TpError({super.key, required this.message, required this.onRetry});

  @override
  Widget build(BuildContext context) {
    return TpEmpty(
      icon: Icons.cloud_off_rounded,
      title: 'Das hat nicht geklappt',
      text: message.replaceFirst('Exception: ', ''),
      actionLabel: 'Erneut versuchen',
      onAction: onRetry,
    );
  }
}

/// Lade-Platzhalter in Listenform.
class TpSkeleton extends StatelessWidget {
  final int rows;
  final double height;
  const TpSkeleton({super.key, this.rows = 6, this.height = 72});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final isDark = cs.brightness == Brightness.dark;
    return Shimmer.fromColors(
      baseColor: isDark ? const Color(0xFF1A1E33) : const Color(0xFFECECF4),
      highlightColor: isDark ? const Color(0xFF262B45) : const Color(0xFFF8F8FC),
      child: Column(
        children: List.generate(
          rows,
          (_) => Container(
            height: height,
            margin: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
            decoration: BoxDecoration(color: Colors.white, borderRadius: BorderRadius.circular(AppTheme.radius)),
          ),
        ),
      ),
    );
  }
}

/// Suchfeld in Pillenform.
class TpSearchField extends StatelessWidget {
  final TextEditingController? controller;
  final String hint;
  final ValueChanged<String>? onChanged;
  final VoidCallback? onTap;
  final bool readOnly;
  final bool autofocus;
  const TpSearchField({super.key, this.controller, this.hint = 'Suchen …', this.onChanged, this.onTap, this.readOnly = false, this.autofocus = false});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return TextField(
      controller: controller,
      onChanged: onChanged,
      onTap: onTap,
      readOnly: readOnly,
      autofocus: autofocus,
      textInputAction: TextInputAction.search,
      decoration: InputDecoration(
        hintText: hint,
        prefixIcon: Icon(Icons.search_rounded, color: cs.onSurfaceVariant),
        suffixIcon: controller != null && controller!.text.isNotEmpty
            ? IconButton(
                icon: const Icon(Icons.close_rounded),
                onPressed: () {
                  controller!.clear();
                  onChanged?.call('');
                },
              )
            : null,
        contentPadding: const EdgeInsets.symmetric(vertical: 12),
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(999), borderSide: BorderSide(color: cs.outlineVariant)),
        enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(999), borderSide: BorderSide(color: cs.outlineVariant)),
        focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(999), borderSide: BorderSide(color: cs.primary, width: 1.5)),
      ),
    );
  }
}

/// Einheitliches Bottom-Sheet.
Future<T?> showTpSheet<T>(BuildContext context, {required WidgetBuilder builder, bool scrollable = true}) {
  return showModalBottomSheet<T>(
    context: context,
    isScrollControlled: scrollable,
    useSafeArea: true,
    builder: builder,
  );
}

/// Kurze Rückmeldung.
void tpToast(BuildContext context, String msg, {bool error = false}) {
  final messenger = ScaffoldMessenger.maybeOf(context);
  if (messenger == null) return;
  messenger
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(
      content: Row(children: [
        Icon(error ? Icons.error_outline_rounded : Icons.check_circle_rounded,
            color: error ? const Color(0xFFFF8A9B) : const Color(0xFF7FE0B5), size: 20),
        const SizedBox(width: 10),
        Expanded(child: Text(msg)),
      ]),
    ));
}

/// Zeile mit Icon für Detail-/Aktionslisten.
class TpRow extends StatelessWidget {
  final IconData icon;
  final String title;
  final String? subtitle;
  final Color? color;
  final Widget? trailing;
  final VoidCallback? onTap;
  const TpRow({super.key, required this.icon, required this.title, this.subtitle, this.color, this.trailing, this.onTap});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(AppTheme.radiusSm),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 11),
        child: Row(children: [
          TpIconBadge(icon, color: color ?? cs.primary, size: 38),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title, style: const TextStyle(fontWeight: FontWeight.w600, fontSize: 15)),
              if (subtitle != null && subtitle!.isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(top: 2),
                  child: Text(subtitle!, maxLines: 2, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 13, color: cs.onSurfaceVariant)),
                ),
            ]),
          ),
          if (trailing != null) trailing! else if (onTap != null) Icon(Icons.chevron_right_rounded, color: cs.onSurfaceVariant),
        ]),
      ),
    );
  }
}

/// Avatar mit Foto vom Server (Bearer-Token), sonst Initialen.
class TpPhotoAvatar extends StatelessWidget {
  final String name;
  final String? photoPath;
  final double size;
  const TpPhotoAvatar({super.key, required this.name, this.photoPath, this.size = 48});

  static Future<String?>? _token;
  static void resetToken() => _token = null;

  @override
  Widget build(BuildContext context) {
    if (photoPath == null || photoPath!.isEmpty) return TpAvatar(name, size: size);
    _token ??= ApiService.getToken();
    return FutureBuilder<String?>(
      future: _token,
      builder: (_, snap) {
        if (!snap.hasData) return TpAvatar(name, size: size);
        return ClipRRect(
          borderRadius: BorderRadius.circular(size * 0.34),
          child: CachedNetworkImage(
            imageUrl: ApiService.mediaUrl(photoPath!),
            httpHeaders: {'Authorization': 'Bearer ${snap.data}'},
            width: size,
            height: size,
            fit: BoxFit.cover,
            placeholder: (_, __) => TpAvatar(name, size: size),
            errorWidget: (_, __, ___) => TpAvatar(name, size: size),
          ),
        );
      },
    );
  }
}
