import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';

import '../../core/theme.dart';
import '../../ui/kit.dart';
import '../app_shell.dart';

/// Benachrichtigungszentrale: Anmeldungen, Geburtstage, Überfälliges, Nachrichten.
class NotificationCenter {
  static Future<void> show(BuildContext context) {
    final b = context.read<ShellBadges>();
    return showTpSheet(context, builder: (sheet) {
      void go(String r) {
        Navigator.pop(sheet);
        context.go(r);
      }

      final items = <Widget>[
        for (final i in b.pendingIntakes.take(6))
          TpRow(
            icon: Icons.assignment_ind_rounded,
            color: AppTheme.primary,
            title: 'Neue Anmeldung: ${i['patient_name'] ?? i['pet_name'] ?? i['name'] ?? 'Tier'}',
            subtitle: [i['owner_name'] ?? '${i['first_name'] ?? ''} ${i['last_name'] ?? ''}'.trim(), Fmt.date(i['created_at'])]
                .where((e) => '$e'.isNotEmpty)
                .join(' · '),
            onTap: () => go(i['id'] != null ? '/anmeldungen/${i['id']}' : '/anmeldungen'),
          ),
        for (final bd in b.birthdaysToday)
          TpRow(
            icon: Icons.cake_rounded,
            color: AppTheme.accent,
            title: '${(bd as Map)['name'] ?? 'Patient'} hat heute Geburtstag 🎉',
            onTap: bd['id'] != null ? () => go('/patienten/${bd['id']}') : null,
          ),
        if (b.overdue > 0)
          TpRow(
            icon: Icons.warning_amber_rounded,
            color: AppTheme.danger,
            title: '${b.overdue} überfällige Rechnung${b.overdue == 1 ? '' : 'en'}',
            onTap: () => go('/mahnungen'),
          ),
        if (b.unread > 0)
          TpRow(
            icon: Icons.mark_chat_unread_rounded,
            color: AppTheme.secondary,
            title: '${b.unread} ungelesene Nachricht${b.unread == 1 ? '' : 'en'}',
            onTap: () => go('/nachrichten'),
          ),
      ];

      return Padding(
        padding: const EdgeInsets.fromLTRB(8, 0, 8, 24),
        child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.start, children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(14, 0, 14, 10),
            child: Text('Benachrichtigungen', style: Theme.of(sheet).textTheme.titleLarge),
          ),
          if (items.isEmpty)
            const TpEmpty(icon: Icons.notifications_off_outlined, title: 'Alles erledigt', text: 'Gerade gibt es nichts Neues.')
          else
            Flexible(child: ListView(shrinkWrap: true, children: items)),
        ]),
      );
    });
  }
}
