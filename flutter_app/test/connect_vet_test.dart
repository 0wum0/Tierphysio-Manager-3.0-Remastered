import 'dart:convert';
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:therapano/app/screens/connect_screen.dart';
import 'package:therapano/app/screens/vet_screen.dart';
import 'package:therapano/core/navigation.dart';
import 'package:therapano/core/terminology.dart';
import 'package:therapano/core/theme.dart';
import 'package:therapano/services/api_service.dart';

/// Echte Antworten des lokalen Servers (Phase-6-API, fiktive Testdaten).
final Map<String, dynamic> fx = jsonDecode(File('test/fixtures/connect_vet.json').readAsStringSync()) as Map<String, dynamic>;

http.Response _j(Object o, [int s = 200]) => http.Response(jsonEncode(o), s, headers: {'content-type': 'application/json; charset=utf-8'});

final posted = <String, Map<String, dynamic>>{};

MockClient _client() => MockClient((req) async {
      final p = req.url.path;
      if (req.method == 'POST') {
        posted[p] = jsonDecode(req.body) as Map<String, dynamic>;
        return _j({'ok': true, 'id': 99}, 201);
      }
      if (p.endsWith('/api/mobile/connect')) return _j(fx['connect']);
      if (p.endsWith('/api/mobile/connect/faelle/901')) return _j(fx['connect_case']);
      if (p.endsWith('/api/mobile/connect/faelle/902')) return _j(fx['connect_case_partner']);
      if (p.endsWith('/api/mobile/tierarzt')) return _j(fx['vet']);
      if (p.endsWith('/api/mobile/tierarzt/patient/1')) return _j(fx['vet_patient']);
      if (p.endsWith('/api/mobile/tierarzt/patient/7')) return _j({'error': 'feature_disabled'}, 403);
      return http.Response('', 404);
    });

Widget _app(Widget child, {ThemeMode mode = ThemeMode.light}) =>
    MaterialApp(theme: AppTheme.light(), darkTheme: AppTheme.dark(), themeMode: mode, home: child);

Future<void> _load(WidgetTester t, Widget w, ThemeMode mode) async {
  await http.runWithClient(() async {
    await t.pumpWidget(_app(w, mode: mode));
    for (var i = 0; i < 8; i++) {
      await t.runAsync(() => Future.delayed(const Duration(milliseconds: 30)));
      await t.pump(const Duration(milliseconds: 50));
    }
  }, _client);
}

void main() {
  setUpAll(() async {
    await initializeDateFormatting('de_DE');
    SharedPreferences.setMockInitialValues({});
    await ApiService.init();
    final tmp = Directory.systemTemp.createTempSync('tp_p6_test').path;
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      const MethodChannel('plugins.flutter.io/path_provider'),
      (_) async => tmp,
    );
  });

  test('Navigation: Connect/Tierarzt nur bei Freischaltung', () {
    const term = Terminology(isTrainer: false);
    List<String> routes({bool c = false, bool v = false}) =>
        flattenNav(buildNavSections(term: term, isTrainer: false, connect: c, vet: v)).map((i) => i.route).toList();
    expect(routes(), isNot(contains('/connect')));
    expect(routes(), isNot(contains('/tierarzt')));
    expect(routes(c: true), contains('/connect'));
    expect(routes(v: true), contains('/tierarzt'));
    expect(routes(c: true, v: true).where((r) => r == '/connect' || r == '/tierarzt').length, 2);
  });

  for (final size in const [Size(320, 640), Size(412, 915), Size(900, 1200)]) {
    for (final mode in const [ThemeMode.light, ThemeMode.dark]) {
      testWidgets('Connect-Liste ${size.width} $mode', (t) async {
        await t.binding.setSurfaceSize(size);
        await _load(t, const ConnectScreen(), mode);
        expect(find.text('Bello Test'), findsOneWidget);
        expect(find.text('Freigegeben'), findsOneWidget);
        expect(find.text('Wartet auf Halter'), findsOneWidget);
        expect(t.takeException(), isNull);
      });

      testWidgets('Connect-Fall mit Befunden ${size.width} $mode', (t) async {
        await t.binding.setSurfaceSize(size);
        await _load(t, const ConnectCaseScreen(id: 901), mode);
        expect(find.text('App-Befund'), findsNWidgets(2));
        expect(find.textContaining('Empfangen'), findsOneWidget);
        expect(find.textContaining('Gesendet'), findsOneWidget);
        expect(find.text('PDF senden'), findsOneWidget);
        expect(t.takeException(), isNull);
      });

      testWidgets('Tierarzt-Übersicht ${size.width} $mode', (t) async {
        await t.binding.setSurfaceSize(size);
        await _load(t, const VetScreen(), mode);
        expect(find.text('IMPFUNGEN FÄLLIG (30 TAGE)'), findsOneWidget);
        expect(find.textContaining('Tollwut-Testimpfstoff'), findsOneWidget);
        expect(find.textContaining('Tierart fehlt'), findsOneWidget); // Minka ohne Tierart
        expect(t.takeException(), isNull);
      });

      testWidgets('Tierarzt-Akte ${size.width} $mode', (t) async {
        await t.binding.setSurfaceSize(size);
        await _load(t, const VetPatientScreen(id: 1), mode);
        expect(find.text('Rex Test'), findsOneWidget);
        expect(find.text('Verdacht Kreuzbandriss'), findsOneWidget);
        expect(find.text('Impfungen'), findsOneWidget);
        expect(find.text('Labor'), findsOneWidget);
        expect(find.textContaining('GOT netto'), findsOneWidget);
        expect(find.text('Konsultation'), findsOneWidget);
        expect(t.takeException(), isNull);
      });
    }
  }

  testWidgets('Partner ohne Freigabe: gesperrt, kein Upload', (t) async {
    await t.binding.setSurfaceSize(const Size(412, 915));
    await _load(t, const ConnectCaseScreen(id: 902), ThemeMode.light);
    expect(find.text('PDF senden'), findsNothing);
    expect(find.text('Dokumente sind gesperrt.'), findsOneWidget);
    expect(find.textContaining('Kein Austausch möglich'), findsOneWidget);
  });

  testWidgets('Berichtigung sendet corrects_id', (t) async {
    await t.binding.setSurfaceSize(const Size(412, 915));
    await http.runWithClient(() async {
      await t.pumpWidget(_app(const VetPatientScreen(id: 1)));
      for (var i = 0; i < 8; i++) {
        await t.runAsync(() => Future.delayed(const Duration(milliseconds: 30)));
        await t.pump(const Duration(milliseconds: 50));
      }
      await t.tap(find.text('Berichtigen'));
      await t.pumpAndSettle();
      expect(find.textContaining('Berichtigung zu #1'), findsOneWidget);
      await t.enterText(find.widgetWithText(TextField, 'Diagnose'), 'Kreuzbandriss bestätigt');
      await t.ensureVisible(find.text('Speichern'));
      await t.tap(find.text('Speichern'));
      for (var i = 0; i < 6; i++) {
        await t.runAsync(() => Future.delayed(const Duration(milliseconds: 30)));
        await t.pump(const Duration(milliseconds: 50));
      }
    }, _client);
    final body = posted['/api/mobile/tierarzt/patient/1/konsultation']!;
    expect(body['corrects_id'], 1);
    expect(body['diagnosis'], 'Kreuzbandriss bestätigt');
    expect(body['reason'], 'Lahmheit hinten links');
  });

  testWidgets('Gesperrtes Tier: Fehlermeldung statt Absturz', (t) async {
    await _load(t, const VetPatientScreen(id: 7), ThemeMode.light);
    expect(find.textContaining('nicht verfuegbar'), findsWidgets);
    expect(t.takeException(), isNull);
  });
}
