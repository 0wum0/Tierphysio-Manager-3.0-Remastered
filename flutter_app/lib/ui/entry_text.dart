/// Umwandlung zwischen dem Schreibfeld der App und dem HTML der Akte (Web-App).
///
/// Im Schreibfeld gilt eine einfache Schreibweise:
/// - Leerzeile = neuer Absatz
/// - Zeile mit „- “ oder „• “ am Anfang = Aufzählungspunkt
/// - **Text** = fett
library;

String _esc(String s) => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');

String _inline(String s) => _esc(s).replaceAllMapped(RegExp(r'\*\*(.+?)\*\*'), (m) => '<strong>${m[1]}</strong>');

final _bullet = RegExp(r'^\s*[-•*]\s+');

/// Schreibfeld-Text → HTML für die Akte.
String plainToHtml(String plain) {
  final blocks = plain.trim().split(RegExp(r'\n\s*\n')).where((b) => b.trim().isNotEmpty);
  final out = StringBuffer();
  for (final block in blocks) {
    final lines = block.trim().split('\n');
    final para = <String>[];
    final items = <String>[];
    void flushPara() {
      if (para.isNotEmpty) out.write('<p>${para.join('<br>')}</p>');
      para.clear();
    }

    void flushList() {
      if (items.isNotEmpty) out.write('<ul>${items.map((i) => '<li>$i</li>').join()}</ul>');
      items.clear();
    }

    for (final raw in lines) {
      final line = raw.trimRight();
      if (_bullet.hasMatch(line)) {
        flushPara();
        items.add(_inline(line.replaceFirst(_bullet, '').trim()));
      } else {
        flushList();
        para.add(_inline(line.trim()));
      }
    }
    flushPara();
    flushList();
  }
  return out.toString();
}

/// HTML aus der Akte → Schreibfeld-Text (zum Bearbeiten).
String htmlToPlain(String html) {
  var s = html.replaceAll('\r', '');
  // Kein HTML (z. B. alter Klartext-Eintrag): unverändert übernehmen.
  if (!RegExp(r'<[a-zA-Z/][^>]*>').hasMatch(s)) return s.trim();
  s = s.replaceAll('\n', ' ');
  s = s.replaceAllMapped(RegExp(r'<(strong|b)\b[^>]*>(.*?)</\1>', caseSensitive: false), (m) => '**${m[2]}**');
  s = s.replaceAll(RegExp(r'<br\s*/?>', caseSensitive: false), '\n');
  s = s.replaceAll(RegExp(r'<li\b[^>]*>', caseSensitive: false), '\n- ');
  s = s.replaceAll(RegExp(r'</(p|div|h[1-6]|ul|ol|blockquote)>', caseSensitive: false), '\n\n');
  s = s.replaceAll(RegExp(r'<[^>]+>'), '');
  s = s
      .replaceAll('&nbsp;', ' ')
      .replaceAll('&lt;', '<')
      .replaceAll('&gt;', '>')
      .replaceAll('&quot;', '"')
      .replaceAll('&#39;', "'")
      .replaceAll('&amp;', '&');
  s = s.split('\n').map((l) => l.trimRight()).join('\n');
  s = s.replaceAll(RegExp(r'[ \t]+\n'), '\n').replaceAll(RegExp(r'\n{3,}'), '\n\n');
  return s.trim();
}
