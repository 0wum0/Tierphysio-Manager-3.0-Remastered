import 'dart:convert';
import 'dart:ui' as ui;

import 'package:flutter/material.dart';

/// Steuerung für [SignaturePad]: Striche merken, löschen, als PNG ausgeben.
class SignatureController extends ChangeNotifier {
  final List<List<Offset>> _strokes = [];
  Size _size = Size.zero;

  List<List<Offset>> get strokes => _strokes;

  /// Mindestens ein echter Strich (nicht nur ein Tipp).
  bool get isEmpty => !_strokes.any((s) => s.length > 2);

  void _start(Offset p) {
    _strokes.add([p]);
    notifyListeners();
  }

  void _add(Offset p) {
    if (_strokes.isEmpty) return;
    _strokes.last.add(p);
    notifyListeners();
  }

  void clear() {
    _strokes.clear();
    notifyListeners();
  }

  /// PNG (weißer Hintergrund, max. 1000 px breit) als data-URL – oder null, wenn leer.
  Future<String?> toDataUrl() async {
    if (isEmpty || _size.isEmpty) return null;
    final scale = (1000 / _size.width).clamp(0.5, 2.0);
    final w = (_size.width * scale).round();
    final h = (_size.height * scale).round();
    final rec = ui.PictureRecorder();
    final c = Canvas(rec);
    c.drawRect(Rect.fromLTWH(0, 0, w.toDouble(), h.toDouble()), Paint()..color = Colors.white);
    c.scale(scale);
    _SignaturePainter(_strokes, const Color(0xFF111827)).paint(c, _size);
    final img = await rec.endRecording().toImage(w, h);
    final bytes = await img.toByteData(format: ui.ImageByteFormat.png);
    if (bytes == null) return null;
    return 'data:image/png;base64,${base64Encode(bytes.buffer.asUint8List())}';
  }
}

/// Weißes Feld zum Unterschreiben mit dem Finger.
class SignaturePad extends StatelessWidget {
  final SignatureController controller;
  final double height;
  final bool enabled;
  const SignaturePad({super.key, required this.controller, this.height = 170, this.enabled = true});

  @override
  Widget build(BuildContext context) {
    return Container(
      height: height,
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: const Color(0xFFCBD5E1), width: 1.5),
      ),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(13),
        child: LayoutBuilder(builder: (context, box) {
          controller._size = Size(box.maxWidth, box.maxHeight);
          return Stack(children: [
            Positioned(
              left: 16,
              right: 16,
              bottom: 34,
              child: Container(height: 1, color: const Color(0xFFCBD5E1)),
            ),
            const Positioned(
              left: 16,
              bottom: 10,
              child: Text('Hier mit dem Finger unterschreiben', style: TextStyle(fontSize: 11.5, color: Color(0xFF64748B))),
            ),
            Positioned.fill(
              child: GestureDetector(
                behavior: HitTestBehavior.opaque,
                // vertikales Scrollen der Seite beim Zeichnen verhindern
                onVerticalDragStart: enabled ? (d) => controller._start(d.localPosition) : null,
                onVerticalDragUpdate: enabled ? (d) => controller._add(d.localPosition) : null,
                onHorizontalDragStart: enabled ? (d) => controller._start(d.localPosition) : null,
                onHorizontalDragUpdate: enabled ? (d) => controller._add(d.localPosition) : null,
                child: ListenableBuilder(
                  listenable: controller,
                  builder: (_, __) => CustomPaint(
                    painter: _SignaturePainter(controller.strokes, const Color(0xFF111827)),
                    size: Size.infinite,
                  ),
                ),
              ),
            ),
          ]);
        }),
      ),
    );
  }
}

class _SignaturePainter extends CustomPainter {
  final List<List<Offset>> strokes;
  final Color color;
  _SignaturePainter(this.strokes, this.color);

  @override
  void paint(Canvas canvas, Size size) {
    final paint = Paint()
      ..color = color
      ..strokeWidth = 2.6
      ..strokeCap = StrokeCap.round
      ..strokeJoin = StrokeJoin.round
      ..style = PaintingStyle.stroke;
    for (final s in strokes) {
      if (s.length < 2) continue;
      final path = Path()..moveTo(s.first.dx, s.first.dy);
      for (var i = 1; i < s.length; i++) {
        path.lineTo(s[i].dx, s[i].dy);
      }
      canvas.drawPath(path, paint);
    }
  }

  @override
  bool shouldRepaint(covariant _SignaturePainter old) => true;
}
