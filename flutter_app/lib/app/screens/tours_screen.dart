import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';
import 'package:latlong2/latlong.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/theme.dart';
import '../../services/api_service.dart';
import '../../ui/kit.dart';

/// Tourenplanung für Hausbesuche (Karte, Fahrzeiten, Optimierungsvorschlag).
class ToursScreen extends StatefulWidget {
  final String? date;
  const ToursScreen({super.key, this.date});
  @override
  State<ToursScreen> createState() => _ToursScreenState();
}

class _ToursScreenState extends State<ToursScreen> {
  final _api = ApiService();
  late DateTime _day = DateTime.tryParse(widget.date ?? '') ?? DateUtils.dateOnly(DateTime.now());
  bool _fromPractice = true;
  final Set<int> _excluded = {};
  Map<String, dynamic>? _d;
  String? _error;
  bool _loading = true;
  bool _applying = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final d = await _api.tours(Fmt.ymd(_day), fromPractice: _fromPractice, exclude: _excluded.toList());
      if (mounted) setState(() {
        _d = d;
        _loading = false;
      });
    } catch (e) {
      if (mounted) setState(() {
        _error = e.toString();
        _loading = false;
      });
    }
  }

  void _shift(int days) {
    setState(() {
      _day = _day.add(Duration(days: days));
      _excluded.clear();
    });
    _load();
  }

  List<Map<String, dynamic>> get _stops => ((_d?['stops'] as List?) ?? []).map((e) => Map<String, dynamic>.from(e as Map)).toList();

  static int _toMin(String hm) {
    final p = hm.split(':');
    return (int.tryParse(p[0]) ?? 0) * 60 + (int.tryParse(p.length > 1 ? p[1] : '0') ?? 0);
  }

  static String _hm(int m) => '${(m ~/ 60).toString().padLeft(2, '0')}:${(m % 60).toString().padLeft(2, '0')}';

  /// Vorschlag übernehmen: Termine tauschen ihre Zeitfenster, Dauer bleibt.
  Future<void> _applySuggestion() async {
    final sug = _d?['suggestion'] as Map?;
    if (sug == null) return;
    final byId = {for (final s in _stops) Fmt.int0(s['id']): s};
    final slots = _stops.map((s) => _toMin('${s['start']}')).toList()..sort();
    final order = (sug['order'] as List).map((e) => Fmt.int0(e)).toList();
    final plan = <Map<String, dynamic>>[];
    for (var i = 0; i < order.length && i < slots.length; i++) {
      final s = byId[order[i]];
      if (s == null) continue;
      var dur = _toMin('${s['end']}') - _toMin('${s['start']}');
      if (dur <= 0) dur += 1440;
      plan.add({'id': order[i], 'label': s['patient'] ?? s['title'], 'old': '${s['start']}–${s['end']}', 'ns': slots[i], 'ne': slots[i] + dur, 'changed': slots[i] != _toMin('${s['start']}')});
    }
    final changes = plan.where((p) => p['changed'] == true).toList();
    if (changes.isEmpty) return;
    if (plan.any((p) => (p['ne'] as int) > 1439)) {
      tpToast(context, 'Ein Termin ginge über Mitternacht – bitte im Kalender anpassen.', error: true);
      return;
    }
    // Überschneidungen prüfen
    final all = [
      for (final p in plan) (p['ns'] as int, p['ne'] as int),
      for (final s in ((_d?['no_address'] as List?) ?? [])) (_toMin('${(s as Map)['start']}'), _toMin('${s['end']}')),
    ]..sort((a, b) => a.$1.compareTo(b.$1));
    var clash = false;
    for (var i = 1; i < all.length; i++) {
      if (all[i].$1 < all[i - 1].$2) clash = true;
    }

    final ok = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: const Text('Reihenfolge übernehmen?'),
        content: SingleChildScrollView(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
            for (final p in changes)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: Text('${p['label']}\n${p['old']}  →  ${_hm(p['ns'] as int)}–${_hm(p['ne'] as int)}',
                    style: const TextStyle(fontWeight: FontWeight.w600)),
              ),
            if (clash)
              const Padding(
                padding: EdgeInsets.only(top: 4),
                child: Text('⚠ Danach überschneiden sich Termine.', style: TextStyle(color: AppTheme.danger, fontWeight: FontWeight.w600)),
              ),
            const SizedBox(height: 8),
            const Text('Denk daran, die Tierhalter über neue Uhrzeiten zu informieren.'),
          ]),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Abbrechen')),
          FilledButton(onPressed: () => Navigator.pop(c, true), child: const Text('Übernehmen')),
        ],
      ),
    );
    if (ok != true) return;

    setState(() => _applying = true);
    final failed = <String>[];
    final ymd = Fmt.ymd(_day);
    for (final p in changes) {
      try {
        // Vollständigen Termin laden, damit Verknüpfungen erhalten bleiben
        final full = await _api.appointmentShow(p['id'] as int);
        final a = full['appointment'] is Map ? Map<String, dynamic>.from(full['appointment'] as Map) : full;
        await _api.appointmentUpdate(p['id'] as int, {
          'start_at': '$ymd ${_hm(p['ns'] as int)}:00',
          'end_at': '$ymd ${_hm(p['ne'] as int)}:00',
          'patient_id': a['patient_id'],
          'owner_id': a['owner_id'],
          'treatment_type_id': a['treatment_type_id'],
        });
      } catch (_) {
        failed.add('${p['label']}');
      }
    }
    try {
      await _api.googleSyncPush();
    } catch (_) {}
    if (!mounted) return;
    setState(() => _applying = false);
    tpToast(context, failed.isEmpty ? 'Reihenfolge übernommen' : 'Nicht verschoben: ${failed.join(', ')}', error: failed.isNotEmpty);
    _load();
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final d = _d;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Tourenplanung'),
        actions: [
          if (d != null && (d['maps_url'] ?? '').toString().isNotEmpty && _stops.isNotEmpty)
            IconButton(
              tooltip: 'In Google Maps navigieren',
              onPressed: () => launchUrl(Uri.parse('${d['maps_url']}'), mode: LaunchMode.externalApplication),
              icon: const Icon(Icons.navigation_rounded),
            ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(padding: const EdgeInsets.only(bottom: 40), children: [
          // Datum
          Padding(
            padding: const EdgeInsets.fromLTRB(8, 0, 8, 4),
            child: Row(children: [
              IconButton(onPressed: () => _shift(-1), icon: const Icon(Icons.chevron_left_rounded)),
              Expanded(
                child: InkWell(
                  borderRadius: BorderRadius.circular(12),
                  onTap: () async {
                    final p = await showDatePicker(
                      context: context,
                      initialDate: _day,
                      firstDate: DateTime(2020),
                      lastDate: DateTime(2035),
                      locale: const Locale('de', 'DE'),
                    );
                    if (p != null) {
                      setState(() {
                        _day = p;
                        _excluded.clear();
                      });
                      _load();
                    }
                  },
                  child: Padding(
                    padding: const EdgeInsets.symmetric(vertical: 8),
                    child: Column(children: [
                      Text(Fmt.relDay(_day), style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 17)),
                      Text(DateFormat('EEEE, d. MMMM', 'de_DE').format(_day), style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
                    ]),
                  ),
                ),
              ),
              IconButton(onPressed: () => _shift(1), icon: const Icon(Icons.chevron_right_rounded)),
            ]),
          ),
          SwitchListTile(
            value: _fromPractice,
            onChanged: (v) {
              setState(() => _fromPractice = v);
              _load();
            },
            title: const Text('Start und Ende an der Praxis'),
            subtitle: d != null && d['practice_set'] == false
                ? const Text('Praxisadresse fehlt – in den Einstellungen hinterlegen.', style: TextStyle(color: AppTheme.warning))
                : null,
          ),
          if (_loading && d == null)
            const TpSkeleton(rows: 3, height: 110)
          else if (_error != null && d == null)
            TpError(message: _error!, onRetry: _load)
          else if (d != null) ...[
            if (_stops.isEmpty && ((d['no_address'] as List?) ?? []).isEmpty)
              const TpEmpty(icon: Icons.route_rounded, title: 'Keine Hausbesuche', text: 'An diesem Tag sind keine Termine mit Adresse eingetragen.')
            else ...[
              _summary(d),
              if (_stops.isNotEmpty) _map(d),
              for (final w in ((d['warnings'] as List?) ?? []))
                TpCard(
                  color: AppTheme.warning.withValues(alpha: 0.1),
                  outlined: false,
                  padding: const EdgeInsets.all(12),
                  child: Row(children: [
                    const Icon(Icons.timer_outlined, color: AppTheme.warning),
                    const SizedBox(width: 10),
                    Expanded(child: Text('$w', style: const TextStyle(fontSize: 13))),
                  ]),
                ),
              if (d['suggestion'] is Map) _suggestion(d['suggestion'] as Map),
              const TpSection('Ablauf'),
              if (d['start'] is Map) _stopRow(label: 'P', title: 'Start: ${(d['start'] as Map)['label'] ?? 'Praxis'}', sub: '${(d['start'] as Map)['address'] ?? ''}', color: AppTheme.tertiary),
              for (var i = 0; i < _stops.length; i++) ...[
                if (_stops[i]['leg'] is Map) _leg(_stops[i]['leg'] as Map),
                _stopCard(i, _stops[i]),
              ],
              if (d['return_leg'] is Map) ...[
                _leg(d['return_leg'] as Map, back: true),
                _stopRow(label: 'P', title: 'Zurück an der Praxis', sub: '', color: AppTheme.tertiary),
              ],
              if (((d['no_address'] as List?) ?? []).isNotEmpty) ...[
                const TpSection('Ohne Adresse'),
                for (final s in (d['no_address'] as List))
                  TpCard(
                    padding: const EdgeInsets.all(12),
                    onTap: (s as Map)['patient_id'] != null ? () => context.push('/patienten/${s['patient_id']}') : null,
                    child: Row(children: [
                      const TpIconBadge(Icons.location_off_outlined, color: Colors.blueGrey, size: 36),
                      const SizedBox(width: 12),
                      Expanded(child: Text('${s['start']} · ${s['patient'] ?? s['title']}\nAdresse beim Tierhalter ergänzen', style: const TextStyle(fontSize: 13))),
                    ]),
                  ),
              ],
              if (_excluded.isNotEmpty)
                TextButton(
                  onPressed: () {
                    setState(_excluded.clear);
                    _load();
                  },
                  child: Text('${_excluded.length} entfernte Stopps wieder aufnehmen'),
                ),
              if (d['route_source'] == 'luftlinie')
                Padding(
                  padding: const EdgeInsets.fromLTRB(20, 8, 20, 0),
                  child: Text('Fahrzeiten geschätzt (Routendienst nicht erreichbar).', style: TextStyle(fontSize: 12, color: cs.onSurfaceVariant)),
                ),
            ],
          ],
        ]),
      ),
    );
  }

  Widget _summary(Map<String, dynamic> d) {
    return TpCard(
      gradient: AppTheme.brandGradient,
      padding: const EdgeInsets.symmetric(vertical: 16, horizontal: 12),
      child: Row(children: [
        _kpi('${_stops.length}', 'Stopps'),
        _kpi('${'${d['total_km'] ?? 0}'.replaceAll('.', ',')} km', 'Strecke'),
        _kpi(Fmt.duration(Fmt.int0(d['total_min'])), 'Fahrzeit'),
      ]),
    );
  }

  Widget _kpi(String v, String l) => Expanded(
        child: Column(children: [
          FittedBox(child: Text(v, style: const TextStyle(color: Colors.white, fontSize: 20, fontWeight: FontWeight.w800))),
          Text(l, style: const TextStyle(color: Colors.white70, fontSize: 12)),
        ]),
      );

  Widget _map(Map<String, dynamic> d) {
    final pts = <LatLng>[
      if (d['start'] is Map && (d['start'] as Map)['lat'] != null) LatLng(Fmt.num0((d['start'] as Map)['lat']), Fmt.num0((d['start'] as Map)['lng'])),
      for (final s in _stops)
        if (s['lat'] != null) LatLng(Fmt.num0(s['lat']), Fmt.num0(s['lng'])),
    ];
    if (pts.isEmpty) return const SizedBox.shrink();
    final geo = (d['geometry'] as List?)?.map((c) => LatLng(Fmt.num0((c as List)[1]), Fmt.num0(c[0]))).toList();
    final line = (geo != null && geo.length > 1) ? geo : pts;
    return TpCard(
      padding: EdgeInsets.zero,
      child: SizedBox(
        height: 260,
        child: FlutterMap(
          key: ValueKey('${Fmt.ymd(_day)}-${_stops.length}-$_fromPractice'),
          options: MapOptions(
            initialCameraFit: pts.length > 1
                ? CameraFit.bounds(bounds: LatLngBounds.fromPoints(pts), padding: const EdgeInsets.all(36))
                : CameraFit.coordinates(coordinates: pts, maxZoom: 13),
            interactionOptions: const InteractionOptions(flags: InteractiveFlag.all & ~InteractiveFlag.rotate),
          ),
          children: [
            TileLayer(urlTemplate: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', userAgentPackageName: 'de.therapano.app'),
            PolylineLayer(polylines: [Polyline(points: line, strokeWidth: 4.5, color: AppTheme.primary.withValues(alpha: 0.85))]),
            MarkerLayer(markers: [
              if (d['start'] is Map && (d['start'] as Map)['lat'] != null)
                Marker(
                  point: LatLng(Fmt.num0((d['start'] as Map)['lat']), Fmt.num0((d['start'] as Map)['lng'])),
                  width: 30,
                  height: 30,
                  child: _pin('P', AppTheme.tertiary),
                ),
              for (var i = 0; i < _stops.length; i++)
                if (_stops[i]['lat'] != null)
                  Marker(
                    point: LatLng(Fmt.num0(_stops[i]['lat']), Fmt.num0(_stops[i]['lng'])),
                    width: 30,
                    height: 30,
                    child: _pin('${i + 1}', _stops[i]['warning'] != null ? AppTheme.warning : AppTheme.primary),
                  ),
            ]),
            const RichAttributionWidget(attributions: [TextSourceAttribution('OpenStreetMap-Mitwirkende')]),
          ],
        ),
      ),
    );
  }

  Widget _pin(String t, Color c) => Container(
        decoration: BoxDecoration(color: c, shape: BoxShape.circle, border: Border.all(color: Colors.white, width: 2.5), boxShadow: const [BoxShadow(color: Colors.black26, blurRadius: 6)]),
        alignment: Alignment.center,
        child: Text(t, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w800, fontSize: 12)),
      );

  Widget _suggestion(Map s) {
    return TpCard(
      color: AppTheme.primary.withValues(alpha: 0.07),
      outlined: false,
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          const Icon(Icons.auto_awesome_rounded, color: AppTheme.primary),
          const SizedBox(width: 8),
          Expanded(
            child: Text('Andere Reihenfolge spart ${Fmt.duration(Fmt.int0(s['saving_min']))} · ${'${s['saving_km']}'.replaceAll('.', ',')} km',
                style: const TextStyle(fontWeight: FontWeight.w700)),
          ),
        ]),
        const SizedBox(height: 8),
        for (var i = 0; i < ((s['labels'] as List?) ?? []).length; i++)
          Padding(
            padding: const EdgeInsets.only(bottom: 3),
            child: Text('${i + 1}. ${(s['labels'] as List)[i]}', style: const TextStyle(fontSize: 13)),
          ),
        const SizedBox(height: 10),
        FilledButton.icon(
          onPressed: _applying ? null : _applySuggestion,
          icon: _applying
              ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
              : const Icon(Icons.swap_vert_rounded),
          label: const Text('In den Kalender übernehmen'),
        ),
      ]),
    );
  }

  Widget _leg(Map leg, {bool back = false}) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.fromLTRB(36, 0, 16, 0),
      child: Row(children: [
        Container(width: 2, height: 28, color: cs.outlineVariant),
        const SizedBox(width: 14),
        Icon(Icons.directions_car_filled_outlined, size: 16, color: cs.onSurfaceVariant),
        const SizedBox(width: 6),
        Text('${back ? 'Rückfahrt ' : ''}${Fmt.duration(Fmt.int0(leg['duration_min']))} · ${'${leg['distance_km']}'.replaceAll('.', ',')} km',
            style: TextStyle(fontSize: 12.5, color: cs.onSurfaceVariant, fontWeight: FontWeight.w600)),
      ]),
    );
  }

  Widget _stopRow({required String label, required String title, required String sub, required Color color}) {
    return TpCard(
      padding: const EdgeInsets.all(12),
      child: Row(children: [
        _pin(label, color),
        const SizedBox(width: 12),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(title, style: const TextStyle(fontWeight: FontWeight.w700)),
            if (sub.isNotEmpty) Text(sub, style: TextStyle(fontSize: 12.5, color: Theme.of(context).colorScheme.onSurfaceVariant)),
          ]),
        ),
      ]),
    );
  }

  Widget _stopCard(int i, Map<String, dynamic> s) {
    final cs = Theme.of(context).colorScheme;
    final phone = '${s['phone'] ?? ''}'.replaceAll(RegExp(r'[^0-9+]'), '');
    return TpCard(
      padding: const EdgeInsets.fromLTRB(12, 12, 6, 12),
      onTap: s['patient_id'] != null ? () => context.push('/patienten/${s['patient_id']}') : null,
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        _pin('${i + 1}', s['warning'] != null ? AppTheme.warning : AppTheme.primary),
        const SizedBox(width: 12),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('${s['start']}–${s['end']} · ${s['patient'] ?? s['title']}', style: const TextStyle(fontWeight: FontWeight.w700)),
            if ('${s['owner'] ?? ''}'.isNotEmpty) Text('${s['owner']}', style: const TextStyle(fontSize: 13)),
            Text('${s['address'] ?? ''}', style: TextStyle(fontSize: 12.5, color: cs.onSurfaceVariant)),
            if (s['warning'] != null)
              Padding(
                padding: const EdgeInsets.only(top: 4),
                child: Text('⚠ ${s['warning']}', style: const TextStyle(fontSize: 12.5, color: AppTheme.warning, fontWeight: FontWeight.w600)),
              ),
          ]),
        ),
        Column(children: [
          if (phone.isNotEmpty)
            IconButton(
              tooltip: 'Anrufen',
              onPressed: () => launchUrl(Uri.parse('tel:$phone')),
              icon: const Icon(Icons.call_outlined, size: 20),
            ),
          IconButton(
            tooltip: 'Aus der Tour nehmen',
            onPressed: () {
              setState(() => _excluded.add(Fmt.int0(s['id'])));
              _load();
            },
            icon: Icon(Icons.remove_circle_outline_rounded, size: 20, color: cs.onSurfaceVariant),
          ),
        ]),
      ]),
    );
  }
}
