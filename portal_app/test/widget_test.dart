import 'dart:typed_data';

import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:package_info_plus/package_info_plus.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:therapano_portal/core/theme.dart';
import 'package:therapano_portal/screens/consents_screen.dart';
import 'package:therapano_portal/screens/dog_consents_screen.dart';
import 'package:therapano_portal/screens/course_booking_screen.dart';
import 'package:therapano_portal/screens/dog_packages_screen.dart';
import 'package:therapano_portal/ui/signature_pad.dart';
import 'package:therapano_portal/screens/training_screen.dart';
import 'package:therapano_portal/screens/home_screen.dart';
import 'package:therapano_portal/screens/invoices_screen.dart';
import 'package:therapano_portal/screens/login_screen.dart';
import 'package:therapano_portal/screens/pet_detail_screen.dart';
import 'package:therapano_portal/screens/pet_edit_screen.dart';
import 'package:therapano_portal/screens/pets_screen.dart';
import 'package:therapano_portal/screens/profile_edit_screen.dart';
import 'package:therapano_portal/screens/profile_screen.dart';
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

  final calls = <String, dynamic>{};

  @override
  Future<List<dynamic>> getPets({bool all = false}) async => [
        {'id': 1, 'name': 'Bello von der langen Wiese', 'species': 'Hund', 'breed': 'Labrador Retriever', 'birth_date': '2018-05-01', 'photo_url': null, 'status': 'aktiv'},
        {'id': 2, 'name': 'Minka', 'species': 'Katze', 'breed': '', 'birth_date': null, 'photo_url': null},
        if (all) {'id': 3, 'name': 'Rex', 'species': 'Hund', 'status': 'verstorben', 'deceased_date': '2025-06-01', 'photo_url': null},
      ];

  @override
  Future<Map<String, dynamic>> getProfile() async => {
        'id': 1,
        'owner_id': 1,
        'email': 'test@example.invalid',
        'name': 'Alex Beispiel',
        'first_name': 'Alex',
        'last_name': 'Beispiel',
        'phone': '030 123',
        'contact': {'first_name': 'Alex', 'last_name': 'Beispiel', 'phone': '030 123', 'birth_date': '1985-04-02', 'street': 'Musterweg 1', 'zip': '10115', 'city': 'Berlin', 'email': 'test@example.invalid'},
      };

  @override
  Future<Map<String, dynamic>> saveProfile(Map<String, String> fields) async {
    calls['profile'] = fields;
    return Map<String, dynamic>.from(fields);
  }

  @override
  Future<List<Map<String, dynamic>>> getConsents() async => [
        {'id': 'gdpr', 'title': 'Datenschutz-Einwilligung', 'type': 'data_protection', 'text': 'Einwilligung zur Datenverarbeitung.', 'status': 'signed', 'signed_at': '2026-01-10 09:00:00'},
        {'id': 'ds-1', 'title': 'Foto- und Videoaufnahmen im Training mit sehr langem Titel', 'type': 'photo_video', 'text': 'Fotos erlaubt.', 'status': 'revoked', 'signed_at': '2026-02-01 10:00:00', 'revoked_at': '2026-03-01 10:00:00', 'pet_name': 'Bello', 'version': '1.1'},
      ];

  @override
  Future<void> savePet(int id, Map<String, dynamic> fields) async => calls['pet'] = {'id': id, ...fields};

  @override
  Future<String?> uploadPetPhoto(int id, List<int> bytes, String filename) async {
    calls['photo'] = '$id/${bytes.length}/$filename';
    return null;
  }

  @override
  Future<void> markPetDeceased(int id, DateTime date, String note) async => calls['deceased'] = '$id/${date.year}/$note';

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

/// Hundeschul-Kunde: Trainer-Praxis mit Kursen, Plan, Hausaufgaben, Karten, Einwilligungen.
class TrainerApi extends FakeApi {
  final hw = <String>[];
  final signed = <String>[];
  String _d(int days, [int h = 10]) {
    final d = DateTime.now().add(Duration(days: days));
    return DateTime(d.year, d.month, d.day, h).toIso8601String().substring(0, 19).replaceFirst('T', ' ');
  }

  @override
  Future<Map<String, dynamic>> getDashboard() async =>
      {'owner_name': 'Alex Beispiel', 'practice_name': 'Hundeschule Pfote', 'practice_type': 'trainer', 'is_trainer': true, 'unread_messages': 0};

  @override
  Future<Map<String, dynamic>> getDogschool() async => {
        'next': {'at': _d(1, 18), 'course': 'Welpenkurs Gruppe A', 'course_id': 1, 'location': 'Platz 1', 'patient': 'Luna'},
        'stats': {'courses_active': 2, 'attendance_rate': 75, 'attended': 3, 'marked': 4, 'homework_open': 1, 'units_left': 7, 'consents_missing': 1},
        'courses': [
          {'course_id': 1, 'course_name': 'Welpenkurs Gruppe A', 'status': 'active', 'patient_name': 'Luna', 'location': 'Platz 1', 'next_session': _d(1, 18), 'rate': 75, 'attended': 3, 'marked': 4},
          {'course_id': 2, 'course_name': 'Junghunde Fortgeschritten mit sehr langem Kursnamen', 'status': 'active', 'patient_name': 'Bello von der langen Wiese', 'location': 'Wiese Nord', 'next_session': null, 'rate': null, 'attended': 0, 'marked': 0},
        ],
        'waitlist': [{'id': 44, 'course_name': 'Agility Einsteiger', 'status': 'waiting', 'position': 2}],
        'plans': [
          {'id': 5, 'plan_name': 'Welpen-Grundkurs (8 Wochen)', 'status': 'active', 'patient_name': 'Luna', 'pct': 25, 'mastered': 2, 'total_exercises': 8,
            'weeks': [
              {'week': 1, 'exercises': [
                {'name': 'Sitz', 'instructions': 'Leckerli über die Nase führen.', 'mastery': 4, 'target_repetitions': 5},
                {'name': 'Platz', 'mastery': null},
              ]},
            ]},
        ],
        'packages': [{'package_name': '10er-Karte', 'units_total': 10, 'left': 7, 'status': 'active', 'patient_name': null, 'expires_at': '2027-04-01', 'expiring': false}],
        'homework_all': [
          {'id': 91, 'title': 'Sitz an der Bordsteinkante', 'status': 'open', 'patient_name': 'Luna', 'due_date': _d(-1).substring(0, 10), 'late': true, 'description': 'Vor jedem Überqueren kurz absitzen lassen.'},
          {'id': 92, 'title': 'Rückruf im Park', 'status': 'done', 'patient_name': 'Luna', 'completed_at': _d(-2), 'owner_feedback': 'Klappt gut!'},
        ],
      };

  @override
  Future<void> setDogHomework(int id, {required bool done, String feedback = ''}) async => hw.add('$id/$done/$feedback');

  @override
  Future<Map<String, dynamic>> getDogConsents() async => {
        'owner_name': 'Alex Beispiel',
        'items': [
          {'id': 5, 'name': 'Haftungsausschluss', 'content': 'Die Teilnahme erfolgt auf eigene Gefahr.', 'version': '1.0', 'type': 'liability', 'is_required': true, 'sig_status': null, 'signed_at': null},
          {'id': 6, 'name': 'Foto und Video', 'content': 'Fotos dürfen gemacht werden.', 'version': '1.1', 'type': 'photo_video', 'is_required': false, 'sig_status': 'signed', 'signed_at': '2026-03-01 10:00:00'},
        ],
      };

  @override
  Future<void> signDogConsent(int id, String name, {String? signature}) async =>
      signed.add('$id/$name/${signature != null && signature.startsWith('data:image/png;base64,') && signature.length > 200 ? 'png' : '-'}');

  final booked = <String>[];

  Map<String, dynamic> _course(int id) => {
        'id': id,
        'name': id == 3 ? 'Agility Einsteiger mit sehr langem Namen für kleine Bildschirme' : 'Junghunde Fortgeschritten',
        'level': 'Einsteiger',
        'location': 'Wiese Nord',
        'start_date': _d(2).substring(0, 10),
        'start_time': '18:00:00',
        'duration_minutes': 60,
        'num_sessions': 6,
        'price_cents': 15000,
        'max_participants': 8,
        'enrolled_count': id == 3 ? 8 : 3,
        'free_spots': id == 3 ? 0 : 5,
        'is_full': id == 3,
        'next_date': _d(2).substring(0, 10),
        'description': 'Für Hunde ab 6 Monaten.',
        'enrolled_dog_ids': id == 2 ? [950] : [],
        'waitlist_dog_ids': [],
      };

  @override
  Future<List<Map<String, dynamic>>> getDogCourses() async => [_course(2), _course(3)];

  @override
  Future<Map<String, dynamic>> getDogCourse(int id) async => {
        ..._course(id),
        'sessions': [
          {'session_number': 1, 'session_date': _d(-3).substring(0, 10), 'start_time': '18:00:00', 'topic': 'Kennenlernen', 'status': 'done'},
          {'session_number': 2, 'session_date': _d(2).substring(0, 10), 'start_time': '18:00:00', 'topic': null, 'status': 'scheduled'},
        ],
        'dogs': [
          {'id': 1, 'name': 'Bello von der langen Wiese', 'status': booked.contains('$id/1') ? 'enrolled' : 'free'},
          {'id': 7, 'name': 'Kira', 'status': 'free'},
          {'id': 950, 'name': 'Luna', 'status': id == 2 ? 'enrolled' : 'free'},
        ],
      };

  final bought = <String>[];
  final left = <int>[];

  @override
  Future<Map<String, dynamic>> getDogPackages() async => {
        'packages': [
          {'id': 3, 'name': '5er-Karte Social Walk mit sehr langem Namen', 'description': 'Gemeinsame Spaziergänge.', 'total_units': 5, 'valid_days': 90, 'price_cents': 7500, 'unit_cents': 1500},
          {'id': 4, 'name': 'Einzelstunde', 'description': null, 'total_units': 1, 'valid_days': null, 'price_cents': 6000, 'unit_cents': 6000},
        ],
        'balances': [
          {'id': 9, 'package_name': '10er-Karte', 'patient_name': 'Luna', 'units_total': 10, 'units_left': 1, 'expires_at': _d(10).substring(0, 10), 'status': 'active', 'expiring': true},
          {'id': 8, 'package_name': 'Alte Karte', 'patient_name': null, 'units_total': 5, 'units_left': 0, 'expires_at': '2026-01-01', 'status': 'used_up', 'expiring': false},
        ],
        'dogs': [
          {'id': 1, 'name': 'Bello von der langen Wiese'},
          {'id': 950, 'name': 'Luna'},
        ],
      };

  @override
  Future<String> buyDogPackage(int id, {int? patientId}) async {
    bought.add('$id/${patientId ?? '-'}');
    return 'Gekauft! Die Rechnung finden Sie unter „Rechnungen“.';
  }

  @override
  Future<void> leaveDogWaitlist(int id) async => left.add(id);

  @override
  Future<String> bookDogCourse(int id, int patientId) async {
    booked.add('$id/$patientId');
    return 'Angemeldet! Die Rechnung finden Sie unter „Rechnungen“.';
  }
}

/// Gültiges 1×1-PNG für den Foto-Test.
const _png1x1 = <int>[137,80,78,71,13,10,26,10,0,0,0,13,73,72,68,82,0,0,0,1,0,0,0,1,8,2,0,0,0,144,119,83,222,0,0,0,12,73,68,65,84,120,156,99,248,223,224,0,0,4,65,1,192,12,209,237,145,0,0,0,0,73,69,78,68,174,66,96,130];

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
      expect(d.memorial.map((p) => p['name']), ['Rex']);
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

  group('Hundeschule', () {
    test('Hundeschul-Daten nur bei Hundeschulen', () async {
      final t = PortalData(TrainerApi());
      await t.load();
      expect(t.hasDogschool, isTrue);
      expect(t.dsHomeworkOpen, 1);
      expect(t.dsConsentsMissing, 1);
      final p = await loaded();
      expect(p.hasDogschool, isFalse);
    });

    test('Hausaufgabe abhaken wird gesendet', () async {
      final api = TrainerApi();
      final d = PortalData(api);
      await d.load();
      await d.setDogHomework(91, done: true, feedback: 'Super');
      expect(api.hw, ['91/true/Super']);
    });

    for (final (w, scale) in [(320.0, 1.8), (412.0, 1.0)]) {
      testWidgets('Training & Kurse ohne Überlauf (Breite $w, Schrift $scale)', (tester) async {
        setSize(tester, Size(w, 2600));
        final d = PortalData(TrainerApi());
        await d.load();
        await pumpApp(tester, const TrainingScreen(), data: d, textScale: scale);
        await tester.pump(const Duration(milliseconds: 400));
        expect(find.text('Welpenkurs Gruppe A'), findsWidgets);
        expect(find.text('Sitz an der Bordsteinkante'), findsOneWidget);
        expect(find.text('überfällig'), findsOneWidget);
        expect(find.textContaining('Klappt gut'), findsOneWidget);
        await tester.ensureVisible(find.text('Übungen ansehen'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('Übungen ansehen'));
        await tester.pumpAndSettle();
        expect(find.text('Sitz'), findsOneWidget);
      });
    }

    testWidgets('Erledigt mit Rückmeldung', (tester) async {
      setSize(tester, const Size(412, 2400));
      final api = TrainerApi();
      final d = PortalData(api);
      await d.load();
      await pumpApp(tester, const TrainingScreen(), data: d);
      await tester.pump(const Duration(milliseconds: 300));
      await tester.tap(find.text('Erledigt'));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField), 'Lief prima');
      await tester.tap(find.text('Als erledigt markieren'));
      await tester.pumpAndSettle();
      expect(api.hw, ['91/true/Lief prima']);
    });

    testWidgets('Einwilligung zustimmen', (tester) async {
      setSize(tester, const Size(412, 1600));
      final api = TrainerApi();
      final d = PortalData(api);
      await d.load();
      await pumpApp(tester, const DogConsentsScreen(), data: d);
      await tester.pumpAndSettle();
      expect(find.textContaining('Zugestimmt am'), findsOneWidget);
      await tester.tap(find.text('Lesen & zustimmen'));
      await tester.pumpAndSettle();
      // ohne Häkchen: Hinweis, nichts gesendet
      await tester.tap(find.text('Verbindlich zustimmen'));
      await tester.pumpAndSettle();
      expect(api.signed, isEmpty);
      expect(find.textContaining('Bitte Namen eingeben'), findsOneWidget);
      await tester.tap(find.byType(Checkbox));
      // ohne Unterschrift: Hinweis, nichts gesendet
      await tester.ensureVisible(find.text('Verbindlich zustimmen'));
      await tester.tap(find.text('Verbindlich zustimmen'));
      await tester.pumpAndSettle();
      expect(api.signed, isEmpty);
      expect(find.textContaining('Bitte unterschreiben'), findsOneWidget);
      // unterschreiben
      final pad = find.byType(SignaturePad);
      await tester.ensureVisible(pad);
      await tester.pumpAndSettle();
      final o = tester.getTopLeft(pad);
      final g = await tester.startGesture(o + const Offset(30, 110));
      for (var i = 1; i <= 12; i++) {
        await g.moveTo(o + Offset(30.0 + i * 20, 110 - (i.isEven ? 40 : 0)));
        await tester.pump();
      }
      await g.up();
      await tester.pump();
      await tester.ensureVisible(find.text('Verbindlich zustimmen'));
      await tester.tap(find.text('Verbindlich zustimmen'));
      await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 300)));
      await tester.pumpAndSettle();
      expect(api.signed, ['5/Alex Beispiel/png']);
    });

    for (final (w, scale) in [(320.0, 1.8), (412.0, 1.0)]) {
      testWidgets('Kurs buchen ohne Überlauf (Breite $w, Schrift $scale)', (tester) async {
        setSize(tester, Size(w, 2000));
        final d = PortalData(TrainerApi());
        await d.load();
        await pumpApp(tester, const CourseCatalogScreen(), data: d, textScale: scale);
        await tester.pumpAndSettle();
        expect(find.text('Junghunde Fortgeschritten'), findsOneWidget);
        expect(find.text('Angemeldet'), findsOneWidget);
        expect(find.text('Ausgebucht'), findsOneWidget);
        await tester.tap(find.text('Junghunde Fortgeschritten'));
        await tester.pumpAndSettle();
        expect(find.text('5 von 8 frei'), findsOneWidget);
        await tester.scrollUntilVisible(find.text('Kennenlernen'), 200);
        expect(find.text('Kennenlernen'), findsOneWidget);
      });
    }

    testWidgets('Kurs buchen: Hund wählen, bestätigen, senden', (tester) async {
      setSize(tester, const Size(412, 2000));
      final api = TrainerApi();
      final d = PortalData(api);
      await d.load();
      await pumpApp(tester, const CourseDetailScreen(courseId: 2, title: 'Junghunde'), data: d);
      await tester.pumpAndSettle();
      // Luna ist schon dabei, zwei Hunde frei -> erst auswählen
      expect(find.text('angemeldet'), findsOneWidget);
      expect(find.text('Hund auswählen'), findsOneWidget);
      await tester.tap(find.text('Kira'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Kira anmelden'));
      await tester.pumpAndSettle();
      expect(find.textContaining('Rechnung über 150,00'), findsWidgets);
      await tester.tap(find.widgetWithText(FilledButton, 'Anmelden'));
      await tester.pumpAndSettle();
      expect(api.booked, ['2/7']);
      expect(find.textContaining('Angemeldet!'), findsOneWidget);
    });

    for (final (w, scale) in [(320.0, 1.8), (412.0, 1.0)]) {
      testWidgets('Karten & Pakete ohne Überlauf (Breite $w, Schrift $scale)', (tester) async {
        setSize(tester, Size(w, 2400));
        final d = PortalData(TrainerApi());
        await d.load();
        await pumpApp(tester, const DogPackagesScreen(), data: d, textScale: scale);
        await tester.pumpAndSettle();
        expect(find.text('läuft bald ab'), findsOneWidget);
        expect(find.text('aufgebraucht'), findsOneWidget);
        await tester.scrollUntilVisible(find.text('Einzelstunde'), 300);
        expect(find.textContaining('je Einheit'), findsOneWidget);
        expect(find.text('Einzelstunde'), findsOneWidget);
      });
    }

    testWidgets('Karte kaufen: Hund wählen, senden', (tester) async {
      setSize(tester, const Size(412, 2000));
      final api = TrainerApi();
      final d = PortalData(api);
      await d.load();
      await pumpApp(tester, const DogPackagesScreen(), data: d);
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'Kaufen').first);
      await tester.pumpAndSettle();
      expect(find.text('Für alle meine Hunde'), findsOneWidget);
      await tester.tap(find.text('Nur für Luna'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Verbindlich kaufen'));
      await tester.pumpAndSettle();
      expect(api.bought, ['3/950']);
      expect(find.textContaining('Gekauft!'), findsOneWidget);
      // ohne Auswahl: für alle Hunde
      await tester.tap(find.widgetWithText(FilledButton, 'Kaufen').last);
      await tester.pumpAndSettle();
      await tester.tap(find.text('Verbindlich kaufen'));
      await tester.pumpAndSettle();
      expect(api.bought, ['3/950', '4/-']);
    });

    testWidgets('Warteliste verlassen', (tester) async {
      setSize(tester, const Size(412, 3000));
      final api = TrainerApi();
      final d = PortalData(api);
      await d.load();
      await pumpApp(tester, const TrainingScreen(), data: d);
      await tester.pump(const Duration(milliseconds: 400));
      await tester.ensureVisible(find.byTooltip('Warteliste verlassen'));
      await tester.pumpAndSettle();
      await tester.tap(find.byTooltip('Warteliste verlassen'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Abbrechen'));
      await tester.pumpAndSettle();
      expect(api.left, isEmpty);
      await tester.tap(find.byTooltip('Warteliste verlassen'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'Verlassen'));
      await tester.pumpAndSettle();
      expect(api.left, [44]);
      expect(find.textContaining('nicht mehr auf der Warteliste'), findsOneWidget);
    });

    testWidgets('Voller Kurs: Warteliste', (tester) async {
      setSize(tester, const Size(412, 2000));
      final api = TrainerApi();
      final d = PortalData(api);
      await d.load();
      await pumpApp(tester, const CourseDetailScreen(courseId: 3), data: d);
      await tester.pumpAndSettle();
      expect(find.text('ausgebucht – Warteliste'), findsOneWidget);
      await tester.tap(find.text('Luna'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Luna auf die Warteliste'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'Warteliste'));
      await tester.pumpAndSettle();
      expect(api.booked, ['3/950']);
    });

    testWidgets('Startseite zeigt Hundeschule, Therapie-Praxis nicht', (tester) async {
      setSize(tester, const Size(412, 2400));
      final d = PortalData(TrainerApi());
      await d.load();
      await pumpApp(tester, const HomeScreen(), data: d);
      await tester.pump(const Duration(milliseconds: 600));
      expect(find.text('Hundeschule'), findsOneWidget);
      expect(find.textContaining('Dokument wartet'), findsOneWidget);
      expect(find.text('Training & Kurse'), findsOneWidget);
      expect(find.text('Kurs buchen'), findsOneWidget);

      final p = await loaded();
      await pumpApp(tester, const HomeScreen(), data: p);
      await tester.pump(const Duration(milliseconds: 600));
      expect(find.text('Hundeschule'), findsNothing);
      expect(find.text('Training & Kurse'), findsNothing);
      expect(find.text('Kurs buchen'), findsNothing);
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

    testWidgets('Profil: Daten ansehen und bearbeiten', (tester) async {
      setSize(tester, const Size(320, 3000));
      final api = FakeApi();
      final d = await loaded(api);
      await pumpApp(tester, const ProfileScreen(), data: d, textScale: 1.8);
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.text('Musterweg 1\n10115 Berlin'), findsOneWidget);
      expect(find.text('02.04.1985'), findsOneWidget);
      await tester.tap(find.text('Daten bearbeiten'));
      await tester.pumpAndSettle();
      expect(find.byType(ProfileEditScreen), findsOneWidget);
      await tester.enterText(find.widgetWithText(TextFormField, '030 123'), '0171 999 88');
      await tester.enterText(find.widgetWithText(TextFormField, 'Berlin'), 'Potsdam');
      await tester.ensureVisible(find.text('Speichern'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Speichern'));
      await tester.pumpAndSettle();
      final sent = api.calls['profile'] as Map<String, String>;
      expect(sent['phone'], '0171 999 88');
      expect(sent['city'], 'Potsdam');
      expect(sent['birth_date'], '1985-04-02');
      expect(find.byType(ProfileEditScreen), findsNothing);
    });

    testWidgets('Profil: ungültige Telefonnummer wird nicht gesendet', (tester) async {
      setSize(tester, const Size(412, 1400));
      final api = FakeApi();
      final d = await loaded(api);
      await pumpApp(tester, ProfileEditScreen(contact: (await api.getProfile())['contact'] as Map<String, dynamic>, email: 'x@example.invalid'), data: d);
      await tester.enterText(find.widgetWithText(TextFormField, '030 123'), 'abc');
      await tester.tap(find.text('Speichern'));
      await tester.pumpAndSettle();
      expect(find.text('Bitte nur Ziffern, Leerzeichen und + ( ) / -'), findsOneWidget);
      expect(api.calls['profile'], isNull);
    });

    testWidgets('Einwilligungen', (tester) async {
      setSize(tester, const Size(320, 2000));
      final d = await loaded();
      await pumpApp(tester, const ConsentsScreen(), data: d, textScale: 1.8);
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.text('Erteilt am 10.01.2026'), findsOneWidget);
      expect(find.text('Widerrufen am 01.03.2026'), findsOneWidget);
      await tester.tap(find.text('Datenschutz-Einwilligung'));
      await tester.pumpAndSettle();
      expect(find.text('Einwilligung zur Datenverarbeitung.'), findsOneWidget);
    });

    testWidgets('Tier bearbeiten mit Foto', (tester) async {
      setSize(tester, const Size(320, 2400));
      final api = FakeApi();
      final d = await loaded(api);
      final pet = await api.getPetDetail(1);
      await pumpApp(
        tester,
        PetEditScreen(pet: pet, pickImage: (_) async => XFile.fromData(Uint8List.fromList(_png1x1), name: 'bello.png')),
        data: d,
        textScale: 1.6,
      );
      await tester.pump();
      expect(find.widgetWithText(TextFormField, '31,5'), findsOneWidget);
      await tester.enterText(find.widgetWithText(TextFormField, '31,5'), '32,4');
      await tester.tap(find.text('Weiblich'));
      await tester.tap(find.text('Foto ändern'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Aus der Galerie wählen'));
      await tester.pumpAndSettle();
      expect(find.text('Anderes Foto wählen'), findsOneWidget);
      await tester.tap(find.text('Speichern'));
      await tester.pumpAndSettle();
      final sent = api.calls['pet'] as Map;
      expect(sent['id'], 1);
      expect(sent['weight'], '32,4');
      expect(sent['gender'], 'weiblich');
      expect(sent['birth_date'], '2018-05-01');
      expect(api.calls['photo'], startsWith('1/${_png1x1.length}/'));
    });

    testWidgets('Tier als verstorben melden', (tester) async {
      setSize(tester, const Size(360, 1800));
      final api = FakeApi();
      final d = await loaded(api);
      PetEditResult? result;
      await pumpApp(
        tester,
        Builder(
          builder: (context) => Center(
            child: TextButton(
              onPressed: () async => result = await Navigator.of(context).push<PetEditResult>(
                MaterialPageRoute(builder: (_) => PetEditScreen(pet: {'id': 2, 'name': 'Minka'})),
              ),
              child: const Text('öffnen'),
            ),
          ),
        ),
        data: d,
        textScale: 1.3,
      );
      await tester.tap(find.text('öffnen'));
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.text('Minka ist verstorben'));
      await tester.tap(find.text('Minka ist verstorben'));
      await tester.pumpAndSettle();
      expect(find.text('Es tut uns sehr leid'), findsOneWidget);
      await tester.enterText(find.byType(TextFormField).last, 'Danke für alles');
      await tester.ensureVisible(find.text('Praxis informieren').last);
      await tester.tap(find.text('Praxis informieren').last);
      await tester.pumpAndSettle();
      expect(api.calls['deceased'], '2/${DateTime.now().year}/Danke für alles');
      expect(result, PetEditResult.deceased);
    });

    testWidgets('Tierliste zeigt verstorbene Tiere getrennt', (tester) async {
      setSize(tester, const Size(320, 1600));
      final d = await loaded();
      await pumpApp(tester, const PetsScreen(), data: d, textScale: 1.6);
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.text('In Erinnerung'), findsOneWidget);
      expect(find.text('Rex'), findsOneWidget);
      expect(find.text('verstorben am 01.06.2025'), findsOneWidget);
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
