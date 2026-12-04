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

  void markThreadRead(int id) {
    for (final t in threads) {
      if ('${t['id']}' == '$id') t['unread_count'] = 0;
    }
    notifyListeners();
  }
}
