import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:intl/intl.dart';
import 'package:provider/provider.dart';

import 'core/theme.dart';
import 'screens/home_screen.dart';
import 'screens/login_screen.dart';
import 'screens/splash_screen.dart';
import 'services/portal_api_service.dart';
import 'services/portal_auth_service.dart';
import 'services/portal_data.dart';

void main() async {
  WidgetsFlutterBinding.ensureInitialized();
  await initializeDateFormatting('de_DE');
  Intl.defaultLocale = 'de_DE';
  LicenseRegistry.addLicense(() async* {
    for (final (pkg, file) in const [('Fraunces', 'OFL-Fraunces.txt'), ('Plus Jakarta Sans', 'OFL-PlusJakartaSans.txt')]) {
      yield LicenseEntryWithLineBreaks([pkg], await rootBundle.loadString('assets/fonts/$file'));
    }
  });
  SystemChrome.setPreferredOrientations([DeviceOrientation.portraitUp, DeviceOrientation.portraitDown]);
  SystemChrome.setEnabledSystemUIMode(SystemUiMode.edgeToEdge);
  SystemChrome.setSystemUIOverlayStyle(const SystemUiOverlayStyle(
    statusBarColor: Colors.transparent,
    systemNavigationBarColor: Colors.transparent,
  ));
  runApp(const PortalApp());
}

class PortalApp extends StatefulWidget {
  const PortalApp({super.key});
  @override
  State<PortalApp> createState() => _PortalAppState();
}

class _PortalAppState extends State<PortalApp> {
  final _auth = PortalAuthService();
  bool _splashDone = false;

  @override
  Widget build(BuildContext context) {
    return MultiProvider(
      providers: [
        ChangeNotifierProvider.value(value: _auth),
        // Über der ganzen App, damit auch Unterseiten die Daten sehen.
        ChangeNotifierProxyProvider<PortalAuthService, PortalData>(
          create: (_) => PortalData(const PortalApiService()),
          update: (_, auth, data) {
            data ??= PortalData(const PortalApiService());
            final token = auth.isLoggedIn ? auth.token : null;
            if (data.api.token != token) {
              data.rebind(PortalApiService(token: token));
              if (token != null) Future.microtask(data.load);
            }
            return data;
          },
        ),
      ],
      child: MaterialApp(
        title: 'TheraPano Portal',
        debugShowCheckedModeBanner: false,
        theme: AppTheme.light(),
        darkTheme: AppTheme.dark(),
        themeMode: ThemeMode.system,
        localizationsDelegates: const [
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        supportedLocales: const [Locale('de', 'DE')],
        locale: const Locale('de', 'DE'),
        home: Stack(children: [
          // Die App liegt unter dem Splash – Daten laden schon während der Animation.
          const _MainContent(),
          if (!_splashDone)
            Material(
              type: MaterialType.transparency,
              child: SplashScreen(authService: _auth, onComplete: () => setState(() => _splashDone = true)),
            ),
        ]),
      ),
    );
  }
}

class _MainContent extends StatelessWidget {
  const _MainContent();

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<PortalAuthService>();
    return AnimatedSwitcher(
      duration: const Duration(milliseconds: 450),
      child: auth.isLoggedIn
          // Pro Anmeldung ein frischer Datenspeicher (Schlüssel = Besitzer).
          ? HomeScreen(key: ValueKey('owner-${auth.ownerId}'))
          : const LoginScreen(),
    );
  }
}
