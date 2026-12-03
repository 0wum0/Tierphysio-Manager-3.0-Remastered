import 'package:flutter/material.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:intl/intl.dart';

import 'core/router.dart';
import 'core/theme.dart';
import 'services/auth_service.dart';
import 'services/api_service.dart';
import 'services/notification_service.dart';
import 'services/theme_service.dart';
import 'services/feature_service.dart';
import 'services/offline_service.dart';
import 'services/owner_portal_auth_service.dart';
import 'screens/splash_screen.dart';

void main() async {
  WidgetsFlutterBinding.ensureInitialized();
  LicenseRegistry.addLicense(() async* {
    yield LicenseEntryWithLineBreaks([
      'Inter',
    ], await rootBundle.loadString('assets/fonts/OFL.txt'));
  });
  await initializeDateFormatting('de_DE');
  Intl.defaultLocale = 'de_DE';
  await ApiService.init();
  await NotificationService.init();
  final themeService = ThemeService();
  await themeService.init();
  final offlineService = OfflineService();
  await offlineService.init();
  final portalAuth = OwnerPortalAuthService();
  await portalAuth.init();
  SystemChrome.setPreferredOrientations([
    DeviceOrientation.portraitUp,
    DeviceOrientation.portraitDown,
    DeviceOrientation.landscapeLeft,
    DeviceOrientation.landscapeRight,
  ]);
  runApp(
    TheraPanoApp(
      themeService: themeService,
      offlineService: offlineService,
      portalAuth: portalAuth,
    ),
  );
}

class TheraPanoApp extends StatefulWidget {
  final ThemeService themeService;
  final OfflineService offlineService;
  final OwnerPortalAuthService portalAuth;
  const TheraPanoApp({
    super.key,
    required this.themeService,
    required this.offlineService,
    required this.portalAuth,
  });

  @override
  State<TheraPanoApp> createState() => _TheraPanoAppState();
}

class _TheraPanoAppState extends State<TheraPanoApp> {
  final _authService = AuthService();
  final _features = FeatureService();
  late final _appRouter = AppRouter(_authService);
  @override
  void dispose() {
    _appRouter.router.dispose();
    _authService.dispose();
    _features.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return MultiProvider(
      providers: [
        ChangeNotifierProvider.value(value: _authService),
        ChangeNotifierProvider.value(value: _features),
        ChangeNotifierProvider.value(value: widget.themeService),
        ChangeNotifierProvider.value(value: widget.offlineService),
        ChangeNotifierProvider.value(value: widget.portalAuth),
        Provider(create: (_) => ApiService()),
      ],
      child: Builder(
        builder: (context) {
          final themeMode = context.watch<ThemeService>().mode;
          return MaterialApp.router(
            title: 'TheraPano',
            debugShowCheckedModeBanner: false,
            theme: AppTheme.light(),
            darkTheme: AppTheme.dark(),
            themeMode: themeMode,
            routerConfig: _appRouter.router,
            builder: (context, child) {
              // Show splash on top until it signals completion.
              // This avoids a black frame from widget tree swap.
              return _SplashOverlay(
                authService: _authService,
                child:
                    child ??
                    Container(color: Theme.of(context).scaffoldBackgroundColor),
              );
            },
            localizationsDelegates: const [
              GlobalMaterialLocalizations.delegate,
              GlobalWidgetsLocalizations.delegate,
              GlobalCupertinoLocalizations.delegate,
            ],
            supportedLocales: const [Locale('de', 'DE')],
            locale: const Locale('de', 'DE'),
          );
        },
      ),
    );
  }
}

// Renders the real app UNDER the splash overlay — no black frame ever.
class _SplashOverlay extends StatefulWidget {
  final AuthService authService;
  final Widget child;
  const _SplashOverlay({required this.authService, required this.child});

  @override
  State<_SplashOverlay> createState() => _SplashOverlayState();
}

class _SplashOverlayState extends State<_SplashOverlay> {
  bool _splashDone = false;

  @override
  Widget build(BuildContext context) {
    return Stack(
      children: [
        widget.child,
        if (!_splashDone)
          Material(
            type: MaterialType.transparency,
            child: SplashScreen(
              authService: widget.authService,
              onComplete: () => setState(() => _splashDone = true),
            ),
          ),
      ],
    );
  }
}
