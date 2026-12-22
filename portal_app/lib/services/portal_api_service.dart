import 'dart:convert';
import 'dart:io';
import 'package:http/http.dart' as http;

const _baseUrl = 'https://app.therapano.de';

class PortalApiException implements Exception {
  final int statusCode;
  final String message;

  /// Wartezeit in Sekunden bei 429 (Anmeldesperre), sonst null.
  final int? retryAfter;
  const PortalApiException(this.statusCode, this.message, {this.retryAfter});
  @override
  String toString() => 'PortalApiException($statusCode): $message';
}

class PortalApiService {
  final String? token;
  const PortalApiService({this.token});

  Map<String, String> get _headers => {
        HttpHeaders.contentTypeHeader: 'application/json',
        HttpHeaders.acceptHeader: 'application/json',
        if (token != null) HttpHeaders.authorizationHeader: 'Bearer $token',
      };

  Uri _uri(String path, [Map<String, dynamic>? query]) {
    final q = query?.map((k, v) => MapEntry(k, v.toString()));
    return Uri.parse('$_baseUrl$path').replace(queryParameters: q?.isEmpty ?? true ? null : q);
  }

  Future<dynamic> get(String path, {Map<String, dynamic>? query}) async {
    final res = await http.get(_uri(path, query), headers: _headers).timeout(const Duration(seconds: 30));
    return _parse(res);
  }

  Future<dynamic> post(String path, Map<String, dynamic> body) async {
    final res = await http.post(_uri(path), headers: _headers, body: jsonEncode(body)).timeout(const Duration(seconds: 30));
    return _parse(res);
  }

  Future<dynamic> postPublic(String path, Map<String, dynamic> body) async {
    final res = await http
        .post(
          _uri(path),
          headers: {
            HttpHeaders.contentTypeHeader: 'application/json',
            HttpHeaders.acceptHeader: 'application/json',
          },
          body: jsonEncode(body),
        )
        .timeout(const Duration(seconds: 30));
    return _parse(res);
  }

  dynamic _parse(http.Response res) {
    if (res.statusCode == 204) return {};
    final body = utf8.decode(res.bodyBytes);
    dynamic data;
    try {
      data = jsonDecode(body);
    } catch (_) {
      data = body;
    }
    if (res.statusCode >= 200 && res.statusCode < 300) return data;
    final msg = data is Map ? (data['message'] ?? data['error'] ?? body) : body;
    final retry = int.tryParse('${data is Map ? (data['retry_after'] ?? '') : ''}') ?? int.tryParse(res.headers['retry-after'] ?? '');
    throw PortalApiException(res.statusCode, msg.toString(), retryAfter: retry);
  }

  // ── URL builders ──────────────────────────────────────────────────────────

  static String petPhotoUrl(int petId, String filename) => '$_baseUrl/api/portal/mobile/tiere/$petId/foto/${Uri.encodeComponent(filename)}';

  static String petMediaUrl(int petId, String filename) =>
      '$_baseUrl/api/portal/mobile/tiere/$petId/media/${Uri.encodeComponent(filename)}';

  Map<String, String> get authHeaders => token != null ? {'Authorization': 'Bearer $token'} : {};

  // ── Dashboard ─────────────────────────────────────────────────────────────

  Future<Map<String, dynamic>> getDashboard() async => Map<String, dynamic>.from(await get('/api/portal/mobile/dashboard'));

  // ── Tiere ─────────────────────────────────────────────────────────────────

  /// Mit [all] auch verstorbene Tiere (Server ab cd061d0, `?alle=1`).
  Future<List<dynamic>> getPets({bool all = false}) async {
    final data = await get('/api/portal/mobile/tiere', query: all ? {'alle': 1} : null);
    return List<dynamic>.from(data is List ? data : (data['pets'] ?? []));
  }

  Future<void> savePet(int id, Map<String, dynamic> fields) async => await post('/api/portal/mobile/tiere/$id', fields);

  /// Lädt ein neues Tierfoto hoch und liefert die neue Foto-URL.
  Future<String?> uploadPetPhoto(int id, List<int> bytes, String filename) async {
    final req = http.MultipartRequest('POST', _uri('/api/portal/mobile/tiere/$id/foto'))
      ..headers.addAll({HttpHeaders.acceptHeader: 'application/json', ...authHeaders})
      ..files.add(http.MultipartFile.fromBytes('photo', bytes, filename: filename));
    final streamed = await req.send().timeout(const Duration(seconds: 90));
    final data = _parse(await http.Response.fromStream(streamed));
    return data is Map ? data['photo_url'] as String? : null;
  }

  Future<void> markPetDeceased(int id, DateTime date, String note) async => await post('/api/portal/mobile/tiere/$id/verstorben', {
        'date': '${date.year.toString().padLeft(4, '0')}-${date.month.toString().padLeft(2, '0')}-${date.day.toString().padLeft(2, '0')}',
        'note': note,
      });

  Future<Map<String, dynamic>> getPetDetail(int id) async => Map<String, dynamic>.from(await get('/api/portal/mobile/tiere/$id'));

  // ── Termine ───────────────────────────────────────────────────────────────

  Future<List<dynamic>> getAppointments() async {
    final data = await get('/api/portal/mobile/termine');
    return List<dynamic>.from(data is List ? data : (data['appointments'] ?? []));
  }

  Future<void> cancelAppointment(int id) async => await post('/api/portal/mobile/termine/$id/stornieren', {});

  // ── Rechnungen ────────────────────────────────────────────────────────────

  Future<List<dynamic>> getInvoices() async {
    final data = await get('/api/portal/mobile/rechnungen');
    return List<dynamic>.from(data is List ? data : (data['invoices'] ?? []));
  }

  /// Returns a URL that streams the invoice PDF directly (auth via ?token=).
  static String invoicePdfUrl(int id, String token) =>
      '$_baseUrl/api/portal/mobile/rechnungen/$id/pdf?token=${Uri.encodeQueryComponent(token)}';

  Future<Map<String, dynamic>> getInvoicePaymentInfo(int id) async =>
      Map<String, dynamic>.from(await get('/api/portal/mobile/rechnungen/$id/zahlen'));

  // ── Nachrichten ───────────────────────────────────────────────────────────

  Future<List<dynamic>> getThreads() async {
    final data = await get('/api/portal/mobile/nachrichten');
    return List<dynamic>.from(data is List ? data : (data['threads'] ?? []));
  }

  Future<Map<String, dynamic>> getThread(int id) async => Map<String, dynamic>.from(await get('/api/portal/mobile/nachrichten/$id'));

  Future<void> replyThread(int id, String body) async => await post('/api/portal/mobile/nachrichten/$id/antworten', {'message': body});

  Future<void> newThread(String subject, String body) async =>
      await post('/api/portal/mobile/nachrichten/neu', {'subject': subject, 'message': body});

  // ── Befundbögen ───────────────────────────────────────────────────────────

  Future<List<dynamic>> getBefunde() async {
    final data = await get('/api/portal/mobile/befunde');
    return List<dynamic>.from(data is List ? data : (data['befunde'] ?? []));
  }

  Future<String> getBefundPdfUrl(int id) async {
    final data = await get('/api/portal/mobile/befunde/$id/pdf');
    return data['url'] as String? ?? '';
  }

  // ── Hausaufgaben ──────────────────────────────────────────────────────────

  Future<List<dynamic>> getHomework() async {
    final data = await get('/api/portal/mobile/hausaufgaben');
    return List<dynamic>.from(data is List ? data : (data['plans'] ?? []));
  }

  /// Returns a URL that streams the homework PDF directly (auth via ?token=).
  static String homeworkPdfUrl(int planId, String token) =>
      '$_baseUrl/api/portal/mobile/hausaufgaben/$planId/pdf?token=${Uri.encodeQueryComponent(token)}';

  Future<void> toggleHomeworkTask(int planId, int taskId, {required bool checked}) async =>
      await post('/api/portal/mobile/hausaufgaben/$planId/aufgabe/$taskId/abhaken', {'checked': checked});

  // ── Profil ────────────────────────────────────────────────────────────────

  Future<Map<String, dynamic>> getProfile() async => Map<String, dynamic>.from(await get('/api/portal/mobile/profil'));

  /// Speichert Kontaktdaten; liefert die gespeicherten Daten zurück.
  Future<Map<String, dynamic>> saveProfile(Map<String, String> fields) async {
    final data = await post('/api/portal/mobile/profil', fields);
    return data is Map && data['contact'] is Map ? Map<String, dynamic>.from(data['contact']) : <String, dynamic>{};
  }

  Future<List<Map<String, dynamic>>> getConsents() async {
    final data = await get('/api/portal/mobile/einwilligungen');
    final items = data is Map ? data['items'] : data;
    return items is List ? items.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList() : [];
  }

  Future<void> changePassword(String current, String newPw, String newPwConfirm) async => await post('/api/portal/mobile/profil/passwort', {
        'current_password': current,
        'password': newPw,
        'confirm_password': newPwConfirm,
      });

  /* ── Hundeschule (nur bei Hundeschulen; sonst 404) ─────────────── */

  /// Kurse, nächster Termin, Trainingspläne (mit Wochen/Übungen), Hausaufgaben, Karten, Kennzahlen.
  Future<Map<String, dynamic>> getDogschool() async {
    final data = await get('/api/portal/mobile/hundeschule');
    return data is Map ? Map<String, dynamic>.from(data) : <String, dynamic>{};
  }

  /// Hausaufgabe erledigt (mit optionaler Rückmeldung) oder wieder offen.
  Future<void> setDogHomework(int id, {required bool done, String feedback = ''}) async =>
      await post('/api/portal/mobile/hundeschule/aufgaben/$id', {
        'action': done ? 'done' : 'reopen',
        if (done) 'feedback': feedback,
      });

  /// Alle aktiven Einwilligungen der Hundeschule mit Status + Name des Halters.
  Future<Map<String, dynamic>> getDogConsents() async {
    final data = await get('/api/portal/mobile/hundeschule/einwilligungen');
    return data is Map ? Map<String, dynamic>.from(data) : <String, dynamic>{};
  }

  /// Einwilligung digital bestätigen (Name + Bestätigung, optional Unterschrift als PNG-data-URL).
  Future<void> signDogConsent(int id, String name, {String? signature}) async =>
      await post('/api/portal/mobile/hundeschule/einwilligungen/$id', {
        'name': name,
        'confirm': true,
        if (signature != null) 'signature': signature,
      });

  /// Karten & Pakete: {packages, balances, dogs}.
  Future<Map<String, dynamic>> getDogPackages() async {
    final data = await get('/api/portal/mobile/hundeschule/pakete');
    return data is Map ? Map<String, dynamic>.from(data) : <String, dynamic>{};
  }

  /// Paket kaufen (optional nur für einen Hund). Liefert die Meldung des Servers.
  Future<String> buyDogPackage(int id, {int? patientId}) async {
    final data = await post('/api/portal/mobile/hundeschule/pakete/$id/kaufen', {if (patientId != null) 'patient_id': patientId});
    return data is Map ? '${data['message'] ?? 'Gekauft!'}' : 'Gekauft!';
  }

  /// Sich selbst von einer Warteliste nehmen.
  Future<void> leaveDogWaitlist(int id) async => await post('/api/portal/mobile/hundeschule/warteliste/$id/verlassen', {});

  /// Buchbare Kurse der Hundeschule.
  Future<List<Map<String, dynamic>>> getDogCourses() async {
    final data = await get('/api/portal/mobile/hundeschule/kurse');
    final items = data is Map ? data['items'] : data;
    return items is List ? items.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList() : [];
  }

  /// Ein Kurs mit Terminen und Status je Hund (enrolled | waitlist | free).
  Future<Map<String, dynamic>> getDogCourse(int id) async {
    final data = await get('/api/portal/mobile/hundeschule/kurse/$id');
    return data is Map ? Map<String, dynamic>.from(data) : <String, dynamic>{};
  }

  /// Hund für einen Kurs anmelden (bei vollem Kurs: Warteliste). Liefert die Meldung des Servers.
  Future<String> bookDogCourse(int id, int patientId) async {
    final data = await post('/api/portal/mobile/hundeschule/kurse/$id/buchen', {'patient_id': patientId});
    return data is Map ? '${data['message'] ?? 'Angemeldet!'}' : 'Angemeldet!';
  }
}
