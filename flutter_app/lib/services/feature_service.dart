import 'package:flutter/foundation.dart';

import 'api_service.dart';

/// Welche Funktionen der Tarif der Praxis freischaltet (GET /api/mobile/features).
/// Ältere Server ohne diesen Endpunkt → alles bleibt wie bisher sichtbar,
/// nur KI/Diktat wird ausgeblendet.
class FeatureService extends ChangeNotifier {
  final _api = ApiService();
  Map<String, dynamic> _flags = {};
  bool _ki = false;
  bool _dictation = false;
  bool _tours = true;
  bool _loaded = false;
  String _practiceType = '';
  bool _connect = false;
  Map<String, dynamic> _vet = {};

  bool get loaded => _loaded;
  bool get kiAssistance => _ki;
  bool get dictation => _dictation;
  bool get tours => _tours;
  String get practiceType => _practiceType;

  /// TheraPano Connect (Befundaustausch mit Partnerpraxen) – nur bei Freischaltung.
  bool get connect => _connect;

  /// Tierarzt-Bereich (nur Praxisart tierarzt, Modul `records` freigeschaltet).
  bool get vet => _vet['records'] == true;
  bool vetModule(String key) => _vet[key] == true;

  /// Unbekannte Keys gelten als freigeschaltet (Server entscheidet ohnehin).
  bool isEnabled(String key) {
    final v = _flags[key];
    return v == null ? true : v == true;
  }

  Future<void> refresh() async {
    try {
      final d = await _api.features();
      _flags = Map<String, dynamic>.from((d['features'] as Map?) ?? const {});
      _ki = d['ki_assistance'] == true;
      _dictation = d['dictation'] == true;
      _tours = d['tours'] != false;
      _practiceType = (d['practice_type'] as String?) ?? '';
      _connect = d['connect'] == true;
      _vet = d['tierarzt'] is Map ? Map<String, dynamic>.from(d['tierarzt'] as Map) : {};
    } catch (_) {
      // Endpunkt fehlt (alter Server) oder offline → Diktat aus, Rest an.
      _ki = false;
      _dictation = false;
      _connect = false;
      _vet = {};
    }
    _loaded = true;
    notifyListeners();
  }

  void reset() {
    _flags = {};
    _ki = _dictation = false;
    _tours = true;
    _practiceType = '';
    _connect = false;
    _vet = {};
    _loaded = false;
    notifyListeners();
  }
}
