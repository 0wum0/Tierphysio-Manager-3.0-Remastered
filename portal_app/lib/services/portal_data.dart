import 'package:flutter/foundation.dart';

import 'portal_api_service.dart';

/// Gemeinsame Daten des Portals. Lädt alle Bereiche parallel; fällt einer aus,
/// bleiben die anderen nutzbar.
class PortalData extends ChangeNotifier {
  PortalApiService api;
  PortalData(this.api);

  /// Neue Sitzung (Anmelden/Abmelden): alles verwerfen. Benachrichtigt nicht,
  /// weil es aus dem Provider-Update heraus aufgerufen wird.
  void rebind(PortalApiService next) {
    api = next;
    dashboard = {};
    allPets = [];
    appointments = [];
    homework = [];
    invoices = [];
    threads = [];
    dogschool = {};
    loading = false;
    loaded = false;
    error = null;
    lastLoad = null;
  }

  Map<String, dynamic> dashboard = {};
  /// Alle Tiere inkl. verstorbener (Server liefert sie mit `?alle=1`).
  List<Map<String, dynamic>> allPets = [];

  static bool isDeceased(Map p) =>
      '${p['status'] ?? ''}' == 'verstorben' || '${p['deceased_date'] ?? ''}'.trim().isNotEmpty && '${p['deceased_date']}' != 'null';

  /// Lebende Tiere – für Start, Tierliste usw.
  List<Map<String, dynamic>> get pets => allPets.where((p) => !isDeceased(p)).toList();

  /// Verstorbene Tiere – „In Erinnerung“.
  List<Map<String, dynamic>> get memorial => allPets.where(isDeceased).toList();
  List<Map<String, dynamic>> appointments = [];
  List<Map<String, dynamic>> homework = [];
  List<Map<String, dynamic>> invoices = [];
  List<Map<String, dynamic>> threads = [];

  /// Hundeschul-Daten (nur bei Hundeschulen geladen, sonst leer).
  Map<String, dynamic> dogschool = {};

  bool loading = false;
  bool loaded = false;
  Object? error;
  DateTime? lastLoad;

  static List<Map<String, dynamic>> _maps(dynamic v) =>
      v is List ? v.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList() : <Map<String, dynamic>>[];

  Future<void> load() async {
    if (loading || api.token == null) return;
    final session = api;
    loading = true;
    notifyListeners();
    var failures = 0;
    Object? lastError;
    Future<T?> safe<T>(Future<T> f) async {
      try {
        return await f;
      } catch (e) {
        failures++;
        lastError = e;
        return null;
      }
    }

    final r = await Future.wait([
      safe(api.getDashboard()),
      safe(api.getPets(all: true)),
      safe(api.getAppointments()),
      safe(api.getHomework()),
      safe(api.getInvoices()),
      safe(api.getThreads()),
    ]);
    // Inzwischen abgemeldet oder anderes Konto: Ergebnis verwerfen.
    if (!identical(session, api)) return;
    if (r[0] != null) dashboard = Map<String, dynamic>.from(r[0] as Map);
    if (r[1] != null) allPets = _maps(r[1]);
    if (r[2] != null) appointments = _maps(r[2]);
    if (r[3] != null) homework = _maps(r[3]);
    if (r[4] != null) invoices = _maps(r[4]);
    if (r[5] != null) threads = _maps(r[5]);

    // Hundeschule: erst nach dem Dashboard bekannt; Fehler hier stören den Rest nicht.
    if (isTrainer) {
      try {
        final ds = await api.getDogschool();
        if (!identical(session, api)) return;
        dogschool = ds;
      } catch (_) {}
    } else {
      dogschool = {};
    }

    // Nur als Fehler werten, wenn gar nichts geladen werden konnte.
    error = failures == r.length ? lastError : null;
    loading = false;
    loaded = true;
    lastLoad = DateTime.now();
    notifyListeners();
  }

  /* ── Abgeleitete Werte ─────────────────────────────────────────── */

  String get practiceName => '${dashboard['practice_name'] ?? ''}'.trim();
  bool get isTrainer => dashboard['is_trainer'] == true;

  static DateTime? _dt(dynamic v) {
    final s = '${v ?? ''}'.trim();
    if (s.isEmpty) return null;
    return DateTime.tryParse(s.replaceFirst(' ', 'T'));
  }

  bool _active(Map a) => !['cancelled', 'storniert', 'noshow', 'no_show'].contains('${a['status']}');

  List<Map<String, dynamic>> get upcoming {
    final now = DateTime.now();
    final l = appointments.where((a) {
      final end = _dt(a['end_at']) ?? _dt(a['start_at'])?.add(const Duration(hours: 1));
      return end != null && end.isAfter(now) && _active(a);
    }).toList()
      ..sort((a, b) => (_dt(a['start_at']) ?? now).compareTo(_dt(b['start_at']) ?? now));
    return l;
  }

  List<Map<String, dynamic>> get past {
    final now = DateTime.now();
    final l = appointments.where((a) {
      final end = _dt(a['end_at']) ?? _dt(a['start_at'])?.add(const Duration(hours: 1));
      return end == null || end.isBefore(now) || !_active(a);
    }).toList()
      ..sort((a, b) => (_dt(b['start_at']) ?? now).compareTo(_dt(a['start_at']) ?? now));
    return l;
  }

  Map<String, dynamic>? get nextAppointment => upcoming.isEmpty ? null : upcoming.first;

  List<Map<String, dynamic>> get openInvoices =>
      invoices.where((i) => ['open', 'offen', 'overdue', 'überfällig'].contains('${i['status']}')).toList();

  double get openTotal => openInvoices.fold(0.0, (s, i) {
        final v = i['total_eur'];
        return s + (v is num ? v.toDouble() : double.tryParse('${v ?? ''}') ?? 0);
      });

  int get unread {
    final fromThreads = threads.fold<int>(0, (s, t) => s + (int.tryParse('${t['unread_count'] ?? 0}') ?? 0));
    final fromDash = int.tryParse('${dashboard['unread_messages'] ?? 0}') ?? 0;
    return fromThreads > fromDash ? fromThreads : fromDash;
  }

  /// Hausaufgaben-Häkchen: Server liefert {task_id: bool} (oder leere Liste).
  static Map<String, bool> checksOf(Map plan) {
    final raw = plan['checks'];
    if (raw is Map) return raw.map((k, v) => MapEntry('$k', v == true || v == 1 || v == '1'));
    return {};
  }

  static List<Map<String, dynamic>> tasksOf(Map plan) => _maps(plan['tasks'] ?? plan['exercises']);

  (int done, int total) get homeworkProgress {
    var done = 0, total = 0;
    for (final p in homework) {
      final c = checksOf(p);
      for (final t in tasksOf(p)) {
        total++;
        if (c['${t['id']}'] == true) done++;
      }
    }
    return (done, total);
  }

  /// Häkchen setzen – sofort sichtbar, bei Fehler zurückgenommen.
  Future<void> toggleTask(int planId, int taskId, bool checked) async {
    final plan = homework.firstWhere((p) => '${p['id']}' == '$planId', orElse: () => <String, dynamic>{});
    if (plan.isEmpty) return;
    final c = checksOf(plan);
    final before = c['$taskId'] ?? false;
    c['$taskId'] = checked;
    plan['checks'] = c;
    notifyListeners();
    try {
      await api.toggleHomeworkTask(planId, taskId, checked: checked);
    } catch (e) {
      c['$taskId'] = before;
      plan['checks'] = c;
      notifyListeners();
      rethrow;
    }
  }

  /* ── Hundeschule ───────────────────────────────────────────────── */

  bool get hasDogschool => dogschool.isNotEmpty;
  Map<String, dynamic> get dsStats => dogschool['stats'] is Map ? Map<String, dynamic>.from(dogschool['stats']) : {};
  Map<String, dynamic>? get dsNext => dogschool['next'] is Map ? Map<String, dynamic>.from(dogschool['next']) : null;
  List<Map<String, dynamic>> get dsCourses => _maps(dogschool['courses']);
  List<Map<String, dynamic>> get dsWaitlist => _maps(dogschool['waitlist']);
  List<Map<String, dynamic>> get dsPlans => _maps(dogschool['plans']);
  List<Map<String, dynamic>> get dsPackages => _maps(dogschool['packages']);
  List<Map<String, dynamic>> get dsHomework => _maps(dogschool['homework_all']);
  int get dsHomeworkOpen => dsHomework.where((h) => '${h['status']}' == 'open').length;
  int get dsConsentsMissing => int.tryParse('${dsStats['consents_missing'] ?? 0}') ?? 0;

  /// Nur die Hundeschul-Daten neu laden (nach Abhaken/Zustimmen).
  Future<void> reloadDogschool() async {
    if (!isTrainer) return;
    final session = api;
    try {
      final ds = await api.getDogschool();
      if (!identical(session, api)) return;
      dogschool = ds;
      notifyListeners();
    } catch (_) {}
  }

  /// Hausaufgabe abhaken – sofort sichtbar, bei Fehler zurückgenommen.
  Future<void> setDogHomework(int id, {required bool done, String feedback = ''}) async {
    final list = dogschool['homework_all'];
    Map? h;
    if (list is List) {
      for (final e in list) {
        if (e is Map && '${e['id']}' == '$id') h = e;
      }
    }
    final before = h == null ? null : Map.of(h);
    if (h != null) {
      h['status'] = done ? 'done' : 'open';
      h['owner_feedback'] = done && feedback.trim().isNotEmpty ? feedback.trim() : (done ? null : h['owner_feedback']);
      h['completed_at'] = done ? DateTime.now().toIso8601String() : null;
      h['late'] = false;
      notifyListeners();
    }
    try {
      await api.setDogHomework(id, done: done, feedback: feedback);
      await reloadDogschool();
    } catch (e) {
      if (h != null && before != null) {
        h..clear()..addAll(before);
        notifyListeners();
      }
      rethrow;
    }
  }

  void markThreadRead(int id) {
    for (final t in threads) {
      if ('${t['id']}' == '$id') t['unread_count'] = 0;
    }
    notifyListeners();
  }
}
