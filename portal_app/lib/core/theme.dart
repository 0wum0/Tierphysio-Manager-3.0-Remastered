import 'package:flutter/cupertino.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

/// Designsystem „Wärme & Wiedererkennung“ – Besitzerportal.
///
/// Erkennungsmerkmale:
/// - Sonnenuntergangs-Verlauf (Pfirsich → Rosé → Violett) als Markenzeichen
/// - Serifenschrift „Fraunces“ für Überschriften, „Plus Jakarta Sans“ für Text
/// - warmer Creme-Hintergrund (hell) bzw. tiefes Pflaume-Nachtblau (dunkel)
class AppTheme {
  // ── Farben ────────────────────────────────────────────────────────────
  static const peach = Color(0xFFFF9A62);
  static const rose = Color(0xFFEC5B7E);
  static const violet = Color(0xFF8B5CF0);
  static const mint = Color(0xFF2BB3A3);
  static const ink = Color(0xFF1D1733);

  static const primary = rose;
  static const secondary = violet;
  static const tertiary = mint;
  static const success = Color(0xFF23A26D);
  static const warning = Color(0xFFF0A33A);
  static const danger = Color(0xFFE5484D);

  static const creamBg = Color(0xFFFBF6F1);
  static const nightBg = Color(0xFF120E1D);

  /// Das Markenzeichen.
  static const sunset = LinearGradient(
    begin: Alignment.topLeft,
    end: Alignment.bottomRight,
    colors: [peach, rose, violet],
    stops: [0.0, 0.5, 1.0],
  );

  /// Sanfte Variante für Flächen.
  static LinearGradient sunsetSoft(Brightness b) => LinearGradient(
        begin: Alignment.topLeft,
        end: Alignment.bottomRight,
        colors: b == Brightness.dark
            ? const [Color(0xFF3A2238), Color(0xFF2A1F45)]
            : const [Color(0xFFFFE6D8), Color(0xFFFCE0EA), Color(0xFFEDE3FF)],
      );

  static const display = 'Fraunces';
  static const body = 'Jakarta';

  static const radiusL = 28.0;
  static const radiusM = 18.0;

  /// Überschrift in der Serifenschrift.
  static TextStyle serif(double size, {FontWeight weight = FontWeight.w600, Color? color, double height = 1.12}) =>
      TextStyle(fontFamily: display, fontSize: size, fontWeight: weight, color: color, height: height, letterSpacing: -0.3);

  static ThemeData light() => _build(Brightness.light);
  static ThemeData dark() => _build(Brightness.dark);

  static ThemeData _build(Brightness b) {
    final dark = b == Brightness.dark;
    final cs = ColorScheme(
      brightness: b,
      primary: rose,
      onPrimary: Colors.white,
      primaryContainer: dark ? const Color(0xFF4A2234) : const Color(0xFFFFE1E9),
      onPrimaryContainer: dark ? const Color(0xFFFFD9E2) : const Color(0xFF5B1730),
      secondary: violet,
      onSecondary: Colors.white,
      secondaryContainer: dark ? const Color(0xFF33265A) : const Color(0xFFEDE4FF),
      onSecondaryContainer: dark ? const Color(0xFFE6DBFF) : const Color(0xFF2E1868),
      tertiary: mint,
      onTertiary: Colors.white,
      tertiaryContainer: dark ? const Color(0xFF123C38) : const Color(0xFFD5F4EF),
      onTertiaryContainer: dark ? const Color(0xFFC4F1EA) : const Color(0xFF0B3B35),
      error: danger,
      onError: Colors.white,
      surface: dark ? const Color(0xFF1A1528) : Colors.white,
      onSurface: dark ? const Color(0xFFF3EEF8) : ink,
      onSurfaceVariant: dark ? const Color(0xFFB4ABC4) : const Color(0xFF6D6580),
      surfaceContainerLowest: dark ? nightBg : creamBg,
      surfaceContainerLow: dark ? const Color(0xFF17121F) : const Color(0xFFF8F2EC),
      surfaceContainer: dark ? const Color(0xFF211A31) : const Color(0xFFF4EDE6),
      surfaceContainerHigh: dark ? const Color(0xFF29213B) : const Color(0xFFEFE7DF),
      surfaceContainerHighest: dark ? const Color(0xFF322946) : const Color(0xFFE9E0D7),
      outline: dark ? const Color(0xFF51486A) : const Color(0xFFD9CFC6),
      outlineVariant: dark ? const Color(0xFF2F2742) : const Color(0xFFEDE4DB),
      shadow: Colors.black,
      inverseSurface: dark ? const Color(0xFFF3EEF8) : ink,
      onInverseSurface: dark ? ink : Colors.white,
    );

    final text = _text(cs);
    final bg = dark ? nightBg : creamBg;

    return ThemeData(
      useMaterial3: true,
      brightness: b,
      colorScheme: cs,
      fontFamily: body,
      textTheme: text,
      scaffoldBackgroundColor: bg,
      splashFactory: InkSparkle.splashFactory,
      appBarTheme: AppBarTheme(
        backgroundColor: bg,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        scrolledUnderElevation: 0,
        centerTitle: false,
        foregroundColor: cs.onSurface,
        titleTextStyle: serif(24, color: cs.onSurface),
        systemOverlayStyle: dark ? SystemUiOverlayStyle.light : SystemUiOverlayStyle.dark,
      ),
      cardTheme: CardThemeData(
        color: cs.surface,
        elevation: 0,
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(radiusL)),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          minimumSize: const Size(48, 52),
          padding: const EdgeInsets.symmetric(horizontal: 22, vertical: 14),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
          textStyle: const TextStyle(fontFamily: body, fontWeight: FontWeight.w700, fontSize: 15),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          minimumSize: const Size(48, 50),
          padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 12),
          side: BorderSide(color: cs.outline),
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
          textStyle: const TextStyle(fontFamily: body, fontWeight: FontWeight.w700, fontSize: 14.5),
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: TextButton.styleFrom(textStyle: const TextStyle(fontFamily: body, fontWeight: FontWeight.w700)),
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: dark ? const Color(0xFF211A31) : Colors.white,
        contentPadding: const EdgeInsets.symmetric(horizontal: 18, vertical: 16),
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(16), borderSide: BorderSide(color: cs.outlineVariant)),
        enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(16), borderSide: BorderSide(color: cs.outlineVariant)),
        focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(16), borderSide: const BorderSide(color: rose, width: 1.6)),
        errorBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(16), borderSide: const BorderSide(color: danger)),
        hintStyle: TextStyle(color: cs.onSurfaceVariant.withValues(alpha: 0.8)),
      ),
      chipTheme: ChipThemeData(
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(999)),
        side: BorderSide(color: cs.outlineVariant),
        labelStyle: TextStyle(fontFamily: body, fontWeight: FontWeight.w600, color: cs.onSurface),
        backgroundColor: cs.surface,
        selectedColor: cs.primaryContainer,
      ),
      dividerTheme: DividerThemeData(color: cs.outlineVariant, space: 1, thickness: 1),
      bottomSheetTheme: BottomSheetThemeData(
        backgroundColor: cs.surface,
        surfaceTintColor: Colors.transparent,
        showDragHandle: true,
        shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(32))),
      ),
      dialogTheme: DialogThemeData(
        backgroundColor: cs.surface,
        surfaceTintColor: Colors.transparent,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(radiusL)),
        titleTextStyle: serif(22, color: cs.onSurface),
      ),
      snackBarTheme: SnackBarThemeData(
        behavior: SnackBarBehavior.floating,
        backgroundColor: cs.inverseSurface,
        contentTextStyle: TextStyle(fontFamily: body, color: cs.onInverseSurface, fontWeight: FontWeight.w600),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
      ),
      progressIndicatorTheme: const ProgressIndicatorThemeData(color: rose),
      pageTransitionsTheme: const PageTransitionsTheme(builders: {
        TargetPlatform.android: FadeForwardsPageTransitionsBuilder(),
        TargetPlatform.iOS: CupertinoPageTransitionsBuilder(),
      }),
    );
  }

  static TextTheme _text(ColorScheme cs) {
    TextStyle s(double size, FontWeight w, {String family = body, double? height, double ls = 0}) =>
        TextStyle(fontFamily: family, fontSize: size, fontWeight: w, height: height, letterSpacing: ls, color: cs.onSurface);
    return TextTheme(
      displayLarge: s(48, FontWeight.w600, family: display, height: 1.05, ls: -1),
      displayMedium: s(40, FontWeight.w600, family: display, height: 1.05, ls: -0.8),
      displaySmall: s(34, FontWeight.w600, family: display, height: 1.1, ls: -0.6),
      headlineLarge: s(30, FontWeight.w600, family: display, height: 1.12, ls: -0.5),
      headlineMedium: s(26, FontWeight.w600, family: display, height: 1.15, ls: -0.4),
      headlineSmall: s(22, FontWeight.w600, family: display, height: 1.2, ls: -0.3),
      titleLarge: s(19, FontWeight.w700, ls: -0.2),
      titleMedium: s(16, FontWeight.w700),
      titleSmall: s(14, FontWeight.w700),
      bodyLarge: s(16, FontWeight.w500, height: 1.5),
      bodyMedium: s(14.5, FontWeight.w500, height: 1.45),
      bodySmall: s(12.5, FontWeight.w500, height: 1.4).copyWith(color: cs.onSurfaceVariant),
      labelLarge: s(14.5, FontWeight.w700),
      labelMedium: s(12.5, FontWeight.w700),
      labelSmall: s(11, FontWeight.w700, ls: 0.4),
    );
  }
}
