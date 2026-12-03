import 'dart:async';
import 'dart:io';
import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:path_provider/path_provider.dart';
import 'package:provider/provider.dart';
import 'package:record/record.dart';

import '../core/theme.dart';
import '../services/api_service.dart';
import '../services/feature_service.dart';
import 'kit.dart';

/// Öffnet das Diktat-Sheet und liefert den korrigierten Text (oder null).
/// Nur Ultra – ist das Diktat nicht freigeschaltet, erscheint ein Hinweis.
Future<String?> showDictationSheet(BuildContext context, {int? patientId, String title = 'Diktieren'}) async {
  final f = context.read<FeatureService>();
  if (!f.loaded) await f.refresh();
  if (!context.mounted) return null;
  if (!f.dictation) {
    await showTpSheet(context, scrollable: false, builder: (_) => const _UltraHint());
    return null;
  }
  return showModalBottomSheet<String>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    isDismissible: false,
    enableDrag: false,
    builder: (_) => _DictationSheet(patientId: patientId, title: title),
  );
}

/// Kleiner Mikrofon-Knopf, der diktierten Text in ein Textfeld einfügt.
class DictationButton extends StatelessWidget {
  final TextEditingController controller;
  final int? patientId;
  const DictationButton({super.key, required this.controller, this.patientId});

  @override
  Widget build(BuildContext context) {
    final f = context.watch<FeatureService>();
    if (f.loaded && !f.dictation) return const SizedBox.shrink();
    return IconButton(
      tooltip: 'Diktieren',
      icon: const Icon(Icons.mic_none_rounded),
      onPressed: () async {
        final text = await showDictationSheet(context, patientId: patientId);
        if (text == null || text.trim().isEmpty) return;
        insertAtCursor(controller, text.trim());
      },
    );
  }

  static void insertAtCursor(TextEditingController c, String text) {
    final v = c.text;
    var s = c.selection.start, e = c.selection.end;
    if (s < 0 || e < 0) s = e = v.length;
    final before = v.substring(0, s);
    final pre = before.isNotEmpty && !RegExp(r'\s$').hasMatch(before) ? ' ' : '';
    c.text = before + pre + text + v.substring(e);
    final pos = s + pre.length + text.length;
    c.selection = TextSelection.collapsed(offset: pos);
  }
}

enum _Phase { ready, recording, working, error }

class _DictationSheet extends StatefulWidget {
  final int? patientId;
  final String title;
  const _DictationSheet({this.patientId, required this.title});
  @override
  State<_DictationSheet> createState() => _DictationSheetState();
}

class _DictationSheetState extends State<_DictationSheet> with SingleTickerProviderStateMixin {
  final _rec = AudioRecorder();
  final _api = ApiService();
  late final AnimationController _pulse =
      AnimationController(vsync: this, duration: const Duration(milliseconds: 1400))..repeat();
  _Phase _phase = _Phase.ready;
  String? _error;
  int _seconds = 0;
  Timer? _timer;
  StreamSubscription<Amplitude>? _ampSub;
  final List<double> _levels = List.filled(28, 0.05, growable: true);
  String? _path;

  static const _maxSeconds = 15 * 60;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _start());
  }

  @override
  void dispose() {
    _timer?.cancel();
    _ampSub?.cancel();
    _pulse.dispose();
    _rec.dispose();
    if (_path != null) {
      try {
        File(_path!).deleteSync();
      } catch (_) {}
    }
    super.dispose();
  }

  Future<void> _start() async {
    setState(() {
      _phase = _Phase.ready;
      _error = null;
      _seconds = 0;
    });
    try {
      if (!await _rec.hasPermission()) {
        setState(() {
          _phase = _Phase.error;
          _error = 'Bitte erlaube den Zugriff aufs Mikrofon in den Einstellungen des Geräts.';
        });
        return;
      }
      final dir = await getTemporaryDirectory();
      _path = '${dir.path}/diktat_${DateTime.now().millisecondsSinceEpoch}.m4a';
      await _rec.start(
        const RecordConfig(
          encoder: AudioEncoder.aacLc,
          sampleRate: 16000,
          numChannels: 1,
          bitRate: 48000,
          noiseSuppress: true,
          echoCancel: true,
          autoGain: true,
        ),
        path: _path!,
      );
      HapticFeedback.mediumImpact();
      _ampSub = _rec.onAmplitudeChanged(const Duration(milliseconds: 110)).listen((a) {
        // dBFS (-60 … 0) → 0 … 1
        final v = ((a.current + 55) / 55).clamp(0.04, 1.0);
        if (!mounted) return;
        setState(() {
          _levels.removeAt(0);
          _levels.add(v);
        });
      });
      _timer = Timer.periodic(const Duration(seconds: 1), (_) {
        if (!mounted) return;
        setState(() => _seconds++);
        if (_seconds >= _maxSeconds) _stop();
      });
      setState(() => _phase = _Phase.recording);
    } catch (e) {
      setState(() {
        _phase = _Phase.error;
        _error = 'Die Aufnahme konnte nicht gestartet werden.';
      });
    }
  }

  Future<void> _stop() async {
    if (_phase != _Phase.recording) return;
    _timer?.cancel();
    await _ampSub?.cancel();
    HapticFeedback.lightImpact();
    final path = await _rec.stop();
    if (path == null || _seconds < 1) {
      setState(() {
        _phase = _Phase.error;
        _error = 'Die Aufnahme war zu kurz.';
      });
      return;
    }
    setState(() => _phase = _Phase.working);
    try {
      final res = await _api.dictate(File(path), patientId: widget.patientId);
      final text = (res['text'] ?? '').toString().trim();
      if (!mounted) return;
      if (text.isEmpty) {
        setState(() {
          _phase = _Phase.error;
          _error = 'Es wurde keine Sprache erkannt.';
        });
        return;
      }
      Navigator.of(context).pop(text);
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _phase = _Phase.error;
        _error = e.toString().replaceFirst('Exception: ', '');
      });
    }
  }

  Future<void> _cancel() async {
    _timer?.cancel();
    await _ampSub?.cancel();
    try {
      await _rec.cancel();
    } catch (_) {}
    if (mounted) Navigator.of(context).pop();
  }

  String get _clock => '${_seconds ~/ 60}:${(_seconds % 60).toString().padLeft(2, '0')}';

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    final recording = _phase == _Phase.recording;

    return Padding(
      padding: const EdgeInsets.fromLTRB(24, 28, 24, 28),
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        Text(widget.title, style: t.titleLarge),
        const SizedBox(height: 6),
        Text(
          switch (_phase) {
            _Phase.ready => 'Mikrofon wird vorbereitet …',
            _Phase.recording => 'Sprich ganz normal. „Punkt“, „Komma“ und „neuer Absatz“ werden umgesetzt.',
            _Phase.working => 'Wird abgeschrieben und Korrektur gelesen …',
            _Phase.error => _error ?? 'Fehler',
          },
          textAlign: TextAlign.center,
          style: TextStyle(color: _phase == _Phase.error ? cs.error : cs.onSurfaceVariant),
        ),
        const SizedBox(height: 28),

        // Mikrofon-Orb mit Puls
        SizedBox(
          width: 180,
          height: 180,
          child: AnimatedBuilder(
            animation: _pulse,
            builder: (_, __) {
              final level = recording ? _levels.last : 0.0;
              return Stack(alignment: Alignment.center, children: [
                if (recording)
                  for (var i = 0; i < 2; i++)
                    Builder(builder: (_) {
                      final p = (_pulse.value + i * 0.5) % 1.0;
                      return Container(
                        width: 110 + p * 70,
                        height: 110 + p * 70,
                        decoration: BoxDecoration(
                          shape: BoxShape.circle,
                          color: AppTheme.danger.withValues(alpha: (1 - p) * 0.18),
                        ),
                      );
                    }),
                AnimatedContainer(
                  duration: const Duration(milliseconds: 110),
                  width: 104 + level * 18,
                  height: 104 + level * 18,
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    gradient: recording
                        ? const LinearGradient(colors: [Color(0xFFE4566C), Color(0xFFC63A55)])
                        : AppTheme.brandGradient,
                    boxShadow: [
                      BoxShadow(
                        color: (recording ? AppTheme.danger : AppTheme.primary).withValues(alpha: 0.35),
                        blurRadius: 28,
                        offset: const Offset(0, 10),
                      ),
                    ],
                  ),
                  child: Material(
                    type: MaterialType.transparency,
                    child: InkWell(
                      customBorder: const CircleBorder(),
                      onTap: recording ? _stop : (_phase == _Phase.error ? _start : null),
                      child: Center(
                        child: _phase == _Phase.working || _phase == _Phase.ready
                            ? const SizedBox(width: 34, height: 34, child: CircularProgressIndicator(color: Colors.white, strokeWidth: 3))
                            : Icon(recording ? Icons.stop_rounded : Icons.mic_rounded, color: Colors.white, size: 46),
                      ),
                    ),
                  ),
                ),
              ]);
            },
          ),
        ),
        const SizedBox(height: 18),

        // Pegel + Zeit
        SizedBox(
          height: 40,
          child: recording
              ? Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                  for (final l in _levels)
                    AnimatedContainer(
                      duration: const Duration(milliseconds: 110),
                      width: 4,
                      height: 6 + l * 32,
                      margin: const EdgeInsets.symmetric(horizontal: 1.5),
                      decoration: BoxDecoration(color: AppTheme.danger.withValues(alpha: 0.35 + l * 0.6), borderRadius: BorderRadius.circular(3)),
                    ),
                ])
              : null,
        ),
        if (recording)
          Text(_clock, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w700, fontFeatures: [FontFeature.tabularFigures()])),
        const SizedBox(height: 22),
        Row(children: [
          Expanded(
            child: OutlinedButton(
              onPressed: _phase == _Phase.working ? null : _cancel,
              child: const Text('Abbrechen'),
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: FilledButton.icon(
              onPressed: recording ? _stop : (_phase == _Phase.error ? _start : null),
              icon: Icon(recording ? Icons.check_rounded : Icons.refresh_rounded),
              label: Text(recording ? 'Fertig' : 'Neu aufnehmen'),
            ),
          ),
        ]),
        const SizedBox(height: 6),
        Text('Die Aufnahme wird nur zum Abschreiben verwendet und danach gelöscht.',
            textAlign: TextAlign.center, style: TextStyle(fontSize: 11.5, color: cs.onSurfaceVariant)),
      ]),
    );
  }
}

class _UltraHint extends StatelessWidget {
  const _UltraHint();
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.fromLTRB(24, 8, 24, 32),
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        Transform.rotate(
          angle: -math.pi / 18,
          child: const TpIconBadge(Icons.auto_awesome_rounded, color: AppTheme.secondary, size: 64),
        ),
        const SizedBox(height: 16),
        Text('Diktat ist im Ultra-Tarif enthalten', style: Theme.of(context).textTheme.titleLarge, textAlign: TextAlign.center),
        const SizedBox(height: 8),
        Text(
          'Sprich deine Behandlungsnotizen einfach ein – TheraPano schreibt sie ab und korrigiert Rechtschreibung und Fachbegriffe.',
          textAlign: TextAlign.center,
          style: TextStyle(color: cs.onSurfaceVariant),
        ),
        const SizedBox(height: 20),
        SizedBox(width: double.infinity, child: FilledButton(onPressed: () => Navigator.pop(context), child: const Text('Verstanden'))),
      ]),
    );
  }
}
