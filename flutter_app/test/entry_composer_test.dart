import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:therapano/app/screens/entry_composer.dart';
import 'package:therapano/services/auth_service.dart';
import 'package:therapano/services/feature_service.dart';
import 'package:therapano/ui/entry_text.dart';

import 'app_redesign_test.dart' as helpers;

Widget _host(Widget child, {double scale = 1}) => ChangeNotifierProvider(
      create: (_) => FeatureService(),
      child: helpers.host(child, scale: scale, auth: AuthService()),
    );

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(helpers.loadTestFonts);
  setUp(() => SharedPreferences.setMockInitialValues({}));

  group('Textumwandlung', () {
    test('Absätze, Aufzählung und Fett werden zu HTML', () {
      expect(
        plainToHtml('**Befund:** Verspannung\n\n- Massage\n- Dehnung\nDanach ruhig'),
        '<p><strong>Befund:</strong> Verspannung</p><ul><li>Massage</li><li>Dehnung</li></ul><p>Danach ruhig</p>',
      );
    });

    test('HTML aus der Web-App wird zum Bearbeiten lesbar', () {
      expect(
        htmlToPlain('<p><strong>Befund:</strong> Verspannung&nbsp;links</p><ul><li>Massage</li><li>Dehnung</li></ul><p>A &amp; B<br>Zeile 2</p>'),
        '**Befund:** Verspannung links\n\n- Massage\n- Dehnung\n\nA & B\nZeile 2',
      );
    });

    test('Hin und zurück bleibt der Text gleich', () {
      const plain = '**Behandlung:** 30 min\n\n- Wärme\n- Massage\n\nTier war entspannt.\nGut mitgemacht.';
      expect(htmlToPlain(plainToHtml(plain)), plain);
    });

    test('Klartext ohne HTML bleibt unverändert', () {
      expect(htmlToPlain('Alter Eintrag ohne HTML'), 'Alter Eintrag ohne HTML');
    });
  });

  for (final config in [(320.0, 640.0, 1.0), (390.0, 844.0, 1.0), (320.0, 640.0, 1.6), (1100.0, 820.0, 1.0)]) {
    testWidgets('Editor passt bei $config', (tester) async {
      helpers.viewport(tester, config.$1, config.$2);
      await tester.pumpWidget(_host(const EntryComposer(patientId: 1, patientName: 'Bello'), scale: config.$3));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      expect(find.text('Behandlung dokumentieren'), findsOneWidget);
      expect(find.text('Speichern'), findsOneWidget);
    });
  }

  testWidgets('Textbaustein, Aufzählung und Fett werden eingefügt', (tester) async {
    helpers.viewport(tester, 390);
    await tester.pumpWidget(_host(const EntryComposer(patientId: 1)));
    await tester.pumpAndSettle();
    final text = find.byType(TextField).last;
    await tester.enterText(text, 'Start');
    await tester.tap(find.text('Befund'));
    await tester.pump();
    await tester.tap(find.byTooltip('Aufzählung'));
    await tester.pump();
    final ctrl = tester.widget<TextField>(text).controller!;
    expect(ctrl.text, 'Start\n\n**Befund:** \n- ');
    await tester.tap(find.byTooltip('Fett'));
    await tester.pump();
    expect(ctrl.text, 'Start\n\n**Befund:** \n- **fett**');
    expect(ctrl.selection.textInside(ctrl.text), 'fett');
  });

  testWidgets('Bestehender Eintrag wird zum Bearbeiten geladen', (tester) async {
    helpers.viewport(tester, 390);
    await tester.pumpWidget(_host(const EntryComposer(
      patientId: 1,
      existing: {'id': 5, 'type': 'note', 'title': 'Hinweis', 'content': '<p>Nicht <b>füttern</b></p>', 'entry_date': '2026-11-30'},
    )));
    await tester.pumpAndSettle();
    expect(find.text('Eintrag bearbeiten'), findsOneWidget);
    expect(find.text('Hinweis'), findsOneWidget);
    expect(find.text('Nicht **füttern**'), findsOneWidget);
    expect(find.text('30.11.2026'), findsOneWidget);
  });

  testWidgets('Leerer Eintrag wird nicht gespeichert', (tester) async {
    helpers.viewport(tester, 390);
    await tester.pumpWidget(_host(const EntryComposer(patientId: 1)));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Speichern'));
    await tester.pump();
    expect(find.text('Bitte einen Titel oder Text eingeben.'), findsOneWidget);
    await tester.pumpAndSettle(const Duration(seconds: 4));
  });
}
