import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:therapano/app/screens/dictation_note_screen.dart';
import 'package:therapano/app/screens/login_view.dart';
import 'package:therapano/screens/splash_screen.dart';
import 'package:therapano/services/auth_service.dart';
import 'package:therapano/services/feature_service.dart';

import 'app_redesign_test.dart' as helpers;

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(helpers.loadTestFonts);
  setUp(() => SharedPreferences.setMockInitialValues({}));

  for (final config in [
    (320.0, 640.0, false, 1.0),
    (390.0, 844.0, true, 1.0),
    (320.0, 640.0, false, 1.8),
    (1100.0, 820.0, false, 1.0),
  ]) {
    testWidgets('Neuer Login passt bei $config und prüft leere Felder', (tester) async {
      helpers.viewport(tester, config.$1, config.$2);
      await tester.pumpWidget(ChangeNotifierProvider(
        create: (_) => FeatureService(),
        child: helpers.host(const LoginView(), dark: config.$3, scale: config.$4),
      ));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      await tester.tap(find.text('Anmelden'));
      await tester.pumpAndSettle();
      expect(find.text('Bitte eine gültige E-Mail eingeben'), findsOneWidget);
      expect(find.text('Bitte Passwort eingeben'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('Login verhindert Doppelklick', (tester) async {
    helpers.viewport(tester, 390);
    final auth = helpers.ControlledAuth();
    await tester.pumpWidget(ChangeNotifierProvider(
      create: (_) => FeatureService(),
      child: helpers.host(const LoginView(), auth: auth),
    ));
    await tester.enterText(find.byType(TextFormField).first, 'praxis@example.com');
    await tester.enterText(find.byType(TextFormField).last, 'geheim');
    await tester.tap(find.text('Anmelden'));
    await tester.pump();
    await tester.tap(find.byType(FilledButton));
    await tester.pump();
    expect(auth.calls, 1);
    auth.response.complete(const LoginResult.fail(LoginError.invalidCredentials, 'Falsche Daten'));
    await tester.pumpAndSettle();
    expect(find.text('Falsche Daten'), findsOneWidget);
  });

  for (final config in [(320.0, 640.0, 1.0), (320.0, 640.0, 1.8), (390.0, 844.0, 1.0), (1100.0, 820.0, 1.0)]) {
    testWidgets('Animierter Splash läuft fehlerfrei bei $config und endet', (tester) async {
      helpers.viewport(tester, config.$1, config.$2);
      var done = false;
      await tester.pumpWidget(helpers.host(
        Material(child: SplashScreen(authService: _InstantAuth(), onComplete: () => done = true)),
        scale: config.$3,
      ));
      for (var i = 0; i < 60 && !done; i++) {
        await tester.pump(const Duration(milliseconds: 100));
        expect(tester.takeException(), isNull);
      }
      expect(done, isTrue);
      await tester.pumpWidget(const SizedBox());
    });
  }

  test('plainToHtml maskiert HTML und bildet Absätze', () {
    expect(plainToHtml('A <b>\nZeile 2\n\nAbsatz'), '<p>A &lt;b&gt;<br>Zeile 2</p><p>Absatz</p>');
  });
}

class _InstantAuth extends AuthService {
  @override
  Future<void> init() async {}
}
