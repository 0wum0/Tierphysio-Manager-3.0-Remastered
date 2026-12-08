import 'dart:convert';
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';
import 'package:therapano/core/theme.dart';
import 'package:therapano/screens/support/support_inbox_screen.dart';
import 'package:therapano/screens/support/support_thread_screen.dart';
import 'package:therapano/services/api_service.dart';

String _ts(Duration ago) {
  final d = DateTime.now().subtract(ago);
  String two(int v) => v.toString().padLeft(2, '0');
  return '${d.year}-${two(d.month)}-${two(d.day)} ${two(d.hour)}:${two(d.minute)}:${two(d.second)}';
}

Map<String, dynamic> _img(int id) => {
      'url': '/api/mobile/support/file/$id',
      'name': 'bild$id.jpg',
      'mime': 'image/jpeg',
      'size': 120000,
      'image': true,
      'ext': 'jpg',
    };

final _list = {
  'unread': 2,
  'items': [
    {
      'id': 12, 'subject': 'Rechnung lässt sich nicht drucken', 'type': 'bug', 'status': 'open', 'priority': 'high',
      'created_at': _ts(const Duration(hours: 3)), 'unread_replies': 2, 'last_at': _ts(const Duration(minutes: 5)),
      'last_sender': 'admin', 'reply_count': 4, 'last_message': 'Wir haben das Problem gefunden und behoben – bitte noch einmal testen.',
    },
    {
      'id': 9, 'subject': '', 'type': 'feature', 'status': 'resolved', 'priority': 'normal',
      'created_at': _ts(const Duration(days: 3)), 'unread_replies': 0, 'last_at': _ts(const Duration(days: 2)),
      'last_sender': 'tenant', 'reply_count': 2, 'last_message': '',
    },
    {
      'id': 3, 'subject': 'Neue Funktion: Tourenplanung', 'type': 'broadcast', 'status': 'open', 'priority': 'normal',
      'created_at': _ts(const Duration(days: 5)), 'unread_replies': 0, 'last_at': _ts(const Duration(days: 5)),
      'last_sender': 'admin', 'reply_count': 0, 'last_message': 'Ab sofort könnt ihr Hausbesuche als Tour planen.',
    },
  ],
};

final _thread = {
  'original': {
    'id': 12, 'subject': 'Rechnung lässt sich nicht drucken', 'type': 'bug',
    'message': 'Beim Klick auf Drucken passiert nichts.', 'created_at': _ts(const Duration(days: 1, hours: 2)),
    'status': 'open', 'seen': 1, 'sender_name': 'Praxis', 'sender_type': 'tenant',
    'attachment': _img(1),
  },
  'replies': [
    {'id': 1, 'sender_type': 'tenant', 'sender_name': 'Praxis', 'message': '', 'created_at': _ts(const Duration(days: 1, hours: 1, minutes: 58)), 'is_read': 1, 'attachment': _img(2)},
    {'id': 2, 'sender_type': 'tenant', 'sender_name': 'Praxis', 'message': '', 'created_at': _ts(const Duration(days: 1, hours: 1, minutes: 57)), 'is_read': 1, 'attachment': _img(3)},
    {'id': 3, 'sender_type': 'admin', 'sender_name': 'TheraPano Support', 'message': 'Danke! Siehe https://app.therapano.de/hilfe', 'created_at': _ts(const Duration(minutes: 30)), 'is_read': 0, 'attachment': null},
    {'id': 4, 'sender_type': 'admin', 'sender_name': 'TheraPano Support', 'message': 'Anleitung anbei.', 'created_at': _ts(const Duration(minutes: 29)), 'is_read': 0,
      'attachment': {'url': '/api/mobile/support/file/4', 'name': 'Anleitung.pdf', 'mime': 'application/pdf', 'size': 340000, 'image': false, 'ext': 'pdf'}},
    {'id': 5, 'sender_type': 'tenant', 'sender_name': 'Praxis', 'message': '✅ Als erledigt markiert (von der Praxis).', 'created_at': _ts(const Duration(minutes: 10)), 'is_read': 1, 'attachment': null},
  ],
};

MockClient _client() => MockClient((req) async {
      final p = req.url.path;
      if (p.endsWith('/api/mobile/support')) return http.Response(jsonEncode(_list), 200, headers: {'content-type': 'application/json; charset=utf-8'});
      if (p.endsWith('/api/mobile/support/12')) return http.Response(jsonEncode(_thread), 200, headers: {'content-type': 'application/json; charset=utf-8'});
      return http.Response('', 404);
    });

Widget _app(Widget child, {ThemeMode mode = ThemeMode.light}) =>
    MaterialApp(theme: AppTheme.light(), darkTheme: AppTheme.dark(), themeMode: mode, home: child);

void main() {
  setUpAll(() async {
    // Bild-Cache (flutter_cache_manager) braucht eine Datenbank – auf macOS/Linux-CI ohne Plattformkanal.
    sqfliteFfiInit();
    databaseFactory = databaseFactoryFfi;
    await initializeDateFormatting('de_DE');
    SharedPreferences.setMockInitialValues({});
    await ApiService.init();
    final tmp = Directory.systemTemp.createTempSync('tp_support_test').path;
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      const MethodChannel('plugins.flutter.io/path_provider'),
      (_) async => tmp,
    );
  });

  for (final size in const [Size(320, 640), Size(412, 915), Size(900, 1200)]) {
    for (final mode in const [ThemeMode.light, ThemeMode.dark]) {
      testWidgets('Support inbox renders ${size.width} $mode', (t) async {
        await t.binding.setSurfaceSize(size);
        await http.runWithClient(() async {
          await t.pumpWidget(_app(const SupportInboxScreen(), mode: mode));
          for (var i = 0; i < 8; i++) {
            await t.runAsync(() => Future.delayed(const Duration(milliseconds: 30)));
            await t.pump(const Duration(milliseconds: 50));
          }
        }, _client);
        expect(find.text('NEUIGKEITEN'), findsOneWidget);
        await t.drag(find.byType(CustomScrollView), const Offset(0, -500));
        await t.pump(const Duration(milliseconds: 300));
        expect(find.text('Rechnung lässt sich nicht drucken'), findsOneWidget);
        expect(find.text('MEINE ANFRAGEN (2)'), findsOneWidget);
        expect(t.takeException(), isNull);
        await t.pumpWidget(const SizedBox());
        await t.pump(const Duration(seconds: 11));
      });

      testWidgets('Support thread renders ${size.width} $mode', (t) async {
        await t.binding.setSurfaceSize(size);
        await http.runWithClient(() async {
          await t.pumpWidget(_app(const SupportThreadScreen(id: 12), mode: mode));
          for (var i = 0; i < 8; i++) {
            await t.runAsync(() => Future.delayed(const Duration(milliseconds: 30)));
            await t.pump(const Duration(milliseconds: 50));
          }
        }, _client);
        expect(find.text('Neue Nachrichten'), findsOneWidget);
        expect(find.text('Anleitung.pdf'), findsOneWidget);
        expect(find.textContaining('Als erledigt markiert'), findsOneWidget);
        await t.drag(find.byType(ListView).first, const Offset(0, 2000));
        await t.pump(const Duration(milliseconds: 300));
        expect(find.textContaining('3 Dateien'), findsOneWidget);
        expect(t.takeException(), isNull);
        await t.pumpWidget(const SizedBox());
        await t.pump(const Duration(seconds: 11));
      });
    }
  }
}
