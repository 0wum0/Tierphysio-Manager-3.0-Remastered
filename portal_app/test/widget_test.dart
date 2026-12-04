import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:package_info_plus/package_info_plus.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:therapano_portal/core/theme.dart';
import 'package:therapano_portal/screens/home_screen.dart';
import 'package:therapano_portal/screens/invoices_screen.dart';
import 'package:therapano_portal/screens/login_screen.dart';
import 'package:therapano_portal/screens/pet_detail_screen.dart';
import 'package:therapano_portal/screens/splash_screen.dart';
import 'package:therapano_portal/services/portal_api_service.dart';
import 'package:therapano_portal/services/portal_auth_service.dart';
import 'package:therapano_portal/services/portal_data.dart';

/// Testdaten – frei erfunden.
class FakeApi extends PortalApiService {
  FakeApi() : super(token: 'test-token');
  final toggled = <String>[];

  final _future = DateTime.now().add(const Duration(days: 2));
  String _iso(DateTime d) => d.toIso8601String().substring(0, 19).replaceFirst('T', ' ');

  @override
  Future<Map<String, dynamic>> getDashboard() async =>
      {'owner_name': 'Alex Beispiel', 'practice_name': 'Praxis Sonnenschein', 'practice_type': 'therapeut', 'is_trainer': false, 'unread_messages': 1};

  @override
  Future<List<dynamic>> getPets() async => [
        {'id': 1, 'name': 'Bello von der langen Wiese', 'species': 'Hund', 'breed': 'Labrador Retriever', 'birth_date': '2018-05-01', 'photo_url': null},
        {'id': 2, 'name': 'Minka', 'species': 'Katze', 'breed': '', 'birth_date': null, 'photo_url': null},
      ];

  @override
  Future<Map<String, dynamic>> getPetDetail(int id) async => {
        'id': id,
        'name': 'Bello von der langen Wiese',
        'species': 'Hund',
        'breed': 'Labrador Retriever',
        'gender': 'male',
        'weight': '31.5',
        'chip_number': '276000000000000',
        'birth_date': '2018-05-01',
        'timeline': [
          {'type': 'photo', 'title': 'Foto', 'entry_date': '2026-11-01', 'media': [{'kind': 'document', 'url': 'https://example.invalid/a.pdf', 'filename': 'Bericht.pdf'}]},
          {'type': 'note', 'title': 'Interne Notiz', 'media': []},
        ],
        'exercises': [{'title': 'Pfote geben', 'description': 'Zehn Wiederholungen', 'video_url': 'https://example.invalid/v'}],
        'homework_plans': [
          {'id': 9, 'plan_date': '2026-11-20', 'tasks': [{'id': 1, 'title': 'Treppe laufen'}], 'checks': []},
        ],
        'befunde': [{'id': 3, 'datum': '2026-10-10', 'title': 'Befundbogen', 'pdf_url': 'https://example.invalid/b.pdf'}],
      };

  @override
  Future<List<dynamic>> getAppointments() async => [
        {'id': 5, 'title': 'Physiotherapie mit sehr langem Titel für den Test', 'start_at': _iso(_future), 'end_at': _iso(_future.add(const Duration(hours: 1))), 'status': 'confirmed', 'patient_name': 'Bello', 'can_cancel': true},
        {'id': 6, 'title': 'Erstbefund', 'start_at': '2025-01-10 10:00:00', 'end_at': '2025-01-10 11:00:00', 'status': 'completed', 'patient_name': 'Minka'},
      ];

  @override
  Future<List<dynamic>> getHomework() async => [
        {
          'id': 7,
          'title': 'Muskelaufbau',
          'patient_name': 'Bello',
          'plan_date': '2026-11-28',
          'tasks': [
            {'id': 11, 'title': 'Slalom', 'frequency': '2× täglich'},
            {'id': 12, 'title': 'Sitz – Platz', 'duration': '5 Minuten'},
          ],
          'checks': {'11': true},
        },
      ];

  @override
  Future<List<dynamic>> getInvoices() async => [
        {'id': 21, 'invoice_number': 'RE-2026-0042', 'date': '2026-11-15', 'total_eur': 89.5, 'status': 'open'},
        {'id': 20, 'invoice_number': 'RE-2026-0030', 'date': '2026-10-01', 'total_eur': 60, 'status': 'paid'},
      ];

  @override
  Future<Map<String, dynamic>> getInvoicePaymentInfo(int id) async => {
        'recipient': 'Praxis Sonnenschein',
        'iban': 'DE89370400440532013000',
        'bic': 'COBADEFFXXX',
        'amount': 89.5,
        'reference': 'RE-2026-0042',
        'status': 'open',
        'online': {'enabled': true, 'card': true, 'pay_url': 'https://example.invalid/pay', 'paypal_url': null},
      };

  @override
  Future<List<dynamic>> getThreads() async => [
        {'id': 31, 'subject': 'Frage zur Übung', 'last_message_at': '2026-11-30 09:00:00', 'unread_count': 1, 'last_body': 'Gerne, so machen wir es.'},
      ];

  @override
  Future<void> toggleHomeworkTask(int planId, int taskId, {required bool checked}) async => toggled.add('$planId/$taskId/$checked');
}

late PortalAuthService auth;

/// Anmeldung, die wie der Server nach zu vielen Fehlversuchen sperrt.
class LockedAuth extends PortalAuthService {
  int calls = 0;
  @override
  Future<LoginResult> login(String email, String password) async {
    calls++;
    return const LoginResult.fail('Zu viele Anmeldeversuche.', retryAfter: 90);
  }
}

Future<void> pumpApp(WidgetTester tester, Widget child, {PortalData? data, double textScale = 1}) async {
  await tester.pumpWidget(MultiProvider(
    providers: [
      ChangeNotifierProvider.value(value: auth),
      if (data != null) ChangeNotifierProvider.value(value: data),
    ],
    child: MaterialApp(
      theme: AppTheme.light(),
      locale: const Locale('de', 'DE'),
      supportedLocales: const [Locale('de', 'DE')],
      localizationsDelegates: const [GlobalMaterialLocalizations.delegate, GlobalWidgetsLocalizations.delegate, GlobalCupertinoLocalizations.delegate],
      builder: (context, c) => MediaQuery(data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(textScale)), child: c!),
      home: child,
    ),
  ));
}

void setSize(WidgetTester tester, Size s) {
  tester.view.physicalSize = s;
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);
}

void main() {
  setUpAll(() async {
    await initializeDateFormatting('de_DE');
  });

  setUp(() async {
    SharedPreferences.setMockInitialValues({'portal_token': 'test-token', 'portal_name': 'Alex Beispiel', 'portal_owner_id': '1'});
    PackageInfo.setMockInitialValues(appName: 'p', packageName: 'p', version: '2.0.0', buildNumber: '7', buildSignature: '');
    auth = PortalAuthService();
    await auth.init();
  });

  Future<PortalData> loaded([FakeApi? api]) async {
    final d = PortalData(api ?? FakeApi());
    await d.load();
    return d;
  }

  group('Daten', () {
    test('Ableitungen aus den Serverdaten', () async {
      final d = await loaded();
      expect(d.pets, hasLength(2));
      expect(d.upcoming, hasLength(1));
      expect(d.past, hasLength(1));
      expect(d.openInvoices, hasLength(1));
      expect(d.openTotal, 89.5);
      expect(d.homeworkProgress, (1, 2));
      expect(d.unread, 1);
    });

    test('Häkchen wird sofort gesetzt und gesendet', () async {
      final api = FakeApi();
      final d = await loaded(api);
      await d.toggleTask(7, 12, true);
      expect(d.homeworkProgress, (2, 2));
      expect(api.toggled, ['7/12/true']);
    });

    test('Abmelden verwirft alle Daten', () async {
      final d = await loaded();
      d.rebind(const PortalApiService());
      expect(d.pets, isEmpty);
      expect(d.loaded, isFalse);
      await d.load(); // ohne Token: nichts laden
      expect(d.loaded, isFalse);
    });

    test('checksOf versteht Liste und Map', () {
      expect(PortalData.checksOf({'checks': []}), isEmpty);
      expect(PortalData.checksOf({'checks': {'3': 1, '4': false}}), {'3': true, '4': false});
    });
  });

  group('Oberfläche', () {
    for (final (w, scale) in [(320.0, 1.8), (412.0, 1.0)]) {
      testWidgets('Alle Bereiche ohne Überlauf (Breite $w, Schrift $scale)', (tester) async {
        setSize(tester, Size(w, 780));
        final d = await loaded();
        await pumpApp(tester, const HomeScreen(), data: d, textScale: scale);
        await tester.pump(const Duration(milliseconds: 600));
        expect(find.textContaining('Bello'), findsWidgets);

        for (final tab in ['Tiere', 'Termine', 'Nachrichten', 'Ich', 'Heute']) {
          await tester.tap(find.text(tab).last);
          await tester.pump(const Duration(milliseconds: 600));
        }
      });
    }

    testWidgets('Häkchen auf der Startseite', (tester) async {
      setSize(tester, const Size(412, 1400));
      final api = FakeApi();
      final d = await loaded(api);
      await pumpApp(tester, const HomeScreen(), data: d);
      await tester.pump(const Duration(milliseconds: 600));
      await tester.tap(find.text('Sitz – Platz'));
      await tester.pump(const Duration(milliseconds: 600));
      expect(api.toggled, ['7/12/true']);
      expect(find.text('Großartig gemacht!'), findsOneWidget);
    });

    testWidgets('Rechnungen und Bezahlen', (tester) async {
      setSize(tester, const Size(360, 800));
      final d = await loaded();
      await pumpApp(tester, const InvoicesScreen(), data: d, textScale: 1.4);
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.text('Jetzt bezahlen'), findsOneWidget);
      await tester.tap(find.text('Jetzt bezahlen'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      expect(find.text('DE89 3704 0044 0532 0130 00'), findsOneWidget);
      expect(find.text('Alle Daten kopieren'), findsOneWidget);
    });

    testWidgets('Tierakte', (tester) async {
      setSize(tester, const Size(360, 3200));
      final d = await loaded();
      await pumpApp(tester, PetDetailScreen(petId: 1, initial: d.pets.first), data: d, textScale: 1.3);
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      expect(find.text('Übungspläne'), findsOneWidget);
      expect(find.text('Treppe laufen'), findsOneWidget);
      expect(find.text('Bericht.pdf'), findsOneWidget);
      expect(find.text('Interne Notiz'), findsNothing);
      expect(find.text('Befundbogen'), findsOneWidget);
    });

    testWidgets('Anmeldung bei kleiner Breite und großer Schrift', (tester) async {
      setSize(tester, const Size(320, 640));
      await pumpApp(tester, const LoginScreen(), textScale: 1.8);
      await tester.pump();
      expect(find.text('Anmelden'), findsWidgets);
      await tester.ensureVisible(find.text('Anmelden').last);
      await tester.pump();
      await tester.tap(find.text('Anmelden').last);
      await tester.pump();
      expect(find.text('Bitte eine gültige E-Mail eingeben'), findsOneWidget);
    });

    testWidgets('Sperre zählt herunter und gibt Anmelden wieder frei', (tester) async {
      setSize(tester, const Size(360, 900));
      var fake = DateTime(2026, 12, 4, 10);
      LoginScreen.now = () => fake;
      addTearDown(() => LoginScreen.now = DateTime.now);
      Future<void> wait(int s) async {
        fake = fake.add(Duration(seconds: s));
        await tester.pump(Duration(seconds: s));
      }

      final locked = LockedAuth();
      await locked.init();
      auth = locked;
      await pumpApp(tester, const LoginScreen());
      await tester.enterText(find.byType(TextFormField).first, 'test@example.invalid');
      await tester.enterText(find.byType(TextFormField).last, 'falsch');
      await tester.tap(find.text('Anmelden').last);
      await tester.pump();
      expect(find.text('Bitte warten · 1:30'), findsOneWidget);
      expect(find.byKey(const ValueKey('login-lock')), findsOneWidget);

      await wait(1);
      expect(find.text('Bitte warten · 1:29'), findsOneWidget);

      // Während der Sperre wird nichts gesendet
      await tester.tap(find.text('Bitte warten · 1:29'));
      await tester.pump();
      expect(locked.calls, 1);

      for (var i = 0; i < 90; i++) {
        await wait(1);
      }
      expect(find.byKey(const ValueKey('login-lock')), findsNothing);
      expect(find.text('Anmelden'), findsNWidgets(2));
    });

    testWidgets('Splash läuft durch und meldet Ende', (tester) async {
      setSize(tester, const Size(320, 640));
      var done = false;
      await pumpApp(tester, SplashScreen(authService: auth, onComplete: () => done = true), textScale: 1.8);
      for (var i = 0; i < 40 && !done; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(done, isTrue);
    });
  });
}
