import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';
import 'package:therapano/core/theme.dart';
import 'package:therapano/app/app_shell.dart';
import 'package:therapano/services/auth_service.dart';
import 'package:therapano/services/theme_service.dart';

import 'app_redesign_test.dart' as helpers;

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(helpers.loadTestFonts);
  backNavigationTests();
  for (final width in [320.0, 760.0, 1200.0]) {
    testWidgets('Shell navigates without duplicated Navigator at $width', (
      tester,
    ) async {
      helpers.viewport(tester, width);
      final router = GoRouter(
        initialLocation: '/dashboard',
        routes: [
          ShellRoute(
            builder: (_, __, child) =>
                AppShell(backgroundTasks: false, child: child),
            routes: [
              for (final route in [
                '/dashboard',
                '/patienten',
                '/kalender',
                '/rechnungen',
              ])
                GoRoute(
                  path: route,
                  builder: (_, __) => Scaffold(body: Text(route)),
                ),
            ],
          ),
        ],
      );
      await tester.pumpWidget(
        MultiProvider(
          providers: [
            ChangeNotifierProvider(create: (_) => AuthService()),
            ChangeNotifierProvider(create: (_) => ThemeService()),
          ],
          child: MaterialApp.router(
            theme: AppTheme.light(),
            routerConfig: router,
            localizationsDelegates: GlobalMaterialLocalizations.delegates,
            supportedLocales: const [Locale('de', 'DE')],
            locale: const Locale('de', 'DE'),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      for (final route in [
        '/patienten',
        '/kalender',
        '/rechnungen',
        '/dashboard',
      ]) {
        router.go(route);
        await tester.pump();
        await tester.pump(const Duration(milliseconds: 400));
        expect(tester.takeException(), isNull);
        expect(router.routeInformationProvider.value.uri.path, route);
      }
      await tester.pumpWidget(const SizedBox());
      router.dispose();
    });
  }
}

/// Zurück-Geste (Bildschirmrand) darf die App nur auf „Heute“ beenden.
void backNavigationTests() {
  Future<GoRouter> pumpShell(WidgetTester tester, String start) async {
    helpers.viewport(tester, 390);
    final router = GoRouter(
      initialLocation: start,
      routes: [
        ShellRoute(
          builder: (_, __, child) => AppShell(backgroundTasks: false, child: child),
          routes: [
            for (final route in ['/dashboard', '/kalender', '/patienten', '/rechnungen', '/mehr', '/einstellungen', '/tierhalter'])
              GoRoute(
                path: route,
                builder: (_, __) => Scaffold(appBar: AppBar(title: Text(route)), body: Text('Seite $route')),
              ),
            GoRoute(path: '/tierhalter/:id', builder: (_, s) => Scaffold(appBar: AppBar(), body: Text('Halter ${s.pathParameters['id']}'))),
          ],
        ),
      ],
    );
    await tester.pumpWidget(MultiProvider(
      providers: [
        ChangeNotifierProvider(create: (_) => AuthService()),
        ChangeNotifierProvider(create: (_) => ThemeService()),
      ],
      child: MaterialApp.router(theme: AppTheme.light(), routerConfig: router),
    ));
    await tester.pumpAndSettle();
    return router;
  }

  String loc(GoRouter r) => r.routeInformationProvider.value.uri.path;

  testWidgets('Einstellungen aus „Mehr“ geöffnet: Zurück führt zu „Mehr“', (tester) async {
    final router = await pumpShell(tester, '/mehr');
    router.push('/einstellungen');
    await tester.pumpAndSettle();
    expect(find.byType(BackButton), findsOneWidget);
    await tester.binding.handlePopRoute();
    await tester.pumpAndSettle();
    expect(loc(router), '/mehr');
    router.dispose();
  });

  testWidgets('Direkt geöffnete Unterseite: Zurück geht eine Ebene höher statt die App zu beenden', (tester) async {
    final calls = <MethodCall>[];
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(SystemChannels.platform, (c) async {
      calls.add(c);
      return null;
    });
    final router = await pumpShell(tester, '/einstellungen');
    await tester.binding.handlePopRoute();
    await tester.pumpAndSettle();
    expect(loc(router), '/mehr');
    await tester.binding.handlePopRoute();
    await tester.pumpAndSettle();
    expect(loc(router), '/dashboard');
    expect(calls.where((c) => c.method == 'SystemNavigator.pop'), isEmpty);

    router.go('/tierhalter/7');
    await tester.pumpAndSettle();
    await tester.binding.handlePopRoute();
    await tester.pumpAndSettle();
    expect(loc(router), '/tierhalter');

    router.go('/dashboard');
    await tester.pumpAndSettle();
    await tester.binding.handlePopRoute();
    await tester.pumpAndSettle();
    expect(calls.where((c) => c.method == 'SystemNavigator.pop'), isNotEmpty);
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(SystemChannels.platform, null);
    router.dispose();
  });
}
