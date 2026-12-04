import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';
import 'package:url_launcher/url_launcher.dart';

import '../core/theme.dart';
import '../services/portal_api_service.dart';
import '../services/portal_auth_service.dart';
import '../services/portal_data.dart';
import 'kit.dart';

/// Öffnet eine Adresse außerhalb der App (PDF, Video, Zahlungsseite).
Future<void> openExternal(BuildContext context, String? url, {String fail = 'Konnte nicht geöffnet werden'}) async {
  final uri = Uri.tryParse(url ?? '');
  if (uri == null || url!.isEmpty) {
    toast(context, fail, error: true);
    return;
  }
  var ok = false;
  try {
    ok = await launchUrl(uri, mode: LaunchMode.externalApplication);
  } catch (_) {}
  if (!ok && context.mounted) toast(context, fail, error: true);
}

/* ── Termin als Ticket ─────────────────────────────────────────────── */

/// Termin im Stil eines Tickets: links der Datumsabschnitt, gestrichelte
/// Trennlinie mit Einkerbungen, rechts die Details.
class AppointmentTicket extends StatelessWidget {
  final Map<String, dynamic> apt;
  final bool highlight;
  final bool muted;
  final VoidCallback? onTap;
  final Widget? action;
  const AppointmentTicket({super.key, required this.apt, this.highlight = false, this.muted = false, this.onTap, this.action});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final dark = Theme.of(context).brightness == Brightness.dark;
    final start = Fmt.parse(apt['start_at']);
    final end = Fmt.parse(apt['end_at']);
    final (label, color) = appointmentStatus('${apt['status'] ?? ''}');
    final title = '${apt['title'] ?? ''}'.trim();
    final pet = '${apt['patient_name'] ?? ''}'.trim();
    final notes = '${apt['notes'] ?? ''}'.trim();
    final bg = dark ? const Color(0xFF1E1830) : Colors.white;

    final stub = Container(
      width: 86,
      decoration: BoxDecoration(
        gradient: highlight ? AppTheme.sunset : null,
        color: highlight ? null : (muted ? cs.surfaceContainerHigh : AppTheme.violet.withValues(alpha: dark ? 0.22 : 0.09)),
      ),
      padding: const EdgeInsets.symmetric(vertical: 16, horizontal: 6),
      child: start == null
          ? const Icon(Icons.event_rounded)
          : Column(mainAxisAlignment: MainAxisAlignment.center, children: [
              Text(Fmt.weekdayShort(start).toUpperCase(),
                  style: TextStyle(
                      fontSize: 11,
                      fontWeight: FontWeight.w800,
                      letterSpacing: 1.2,
                      color: highlight ? Colors.white.withValues(alpha: 0.85) : cs.onSurfaceVariant)),
              Text('${start.day}',
                  style: AppTheme.serif(36, weight: FontWeight.w700, color: highlight ? Colors.white : cs.onSurface, height: 1.05)),
              Text(Fmt.monthShort(start),
                  style: TextStyle(
                      fontSize: 11.5,
                      fontWeight: FontWeight.w800,
                      letterSpacing: 1.2,
                      color: highlight ? Colors.white.withValues(alpha: 0.85) : (muted ? cs.onSurfaceVariant : AppTheme.violet))),
            ]),
    );

    final body = Padding(
      padding: const EdgeInsets.fromLTRB(18, 14, 14, 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
        Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
          if (start != null)
            Text(
              end != null ? '${Fmt.time(start)} – ${Fmt.time(end)}' : '${Fmt.time(start)} Uhr',
              style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15, color: muted ? cs.onSurfaceVariant : cs.onSurface),
            ),
          Pill(label, color: color),
        ]),
        const SizedBox(height: 4),
        Text(title.isEmpty ? 'Termin' : title,
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: AppTheme.serif(19, color: muted ? cs.onSurfaceVariant : cs.onSurface)),
        if (pet.isNotEmpty) ...[
          const SizedBox(height: 4),
          Row(children: [
            Icon(Icons.pets_rounded, size: 14, color: cs.onSurfaceVariant),
            const SizedBox(width: 5),
            Flexible(child: Text(pet, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w600))),
          ]),
        ],
        if (notes.isNotEmpty && !muted) ...[
          const SizedBox(height: 6),
          Text(notes, maxLines: 2, overflow: TextOverflow.ellipsis, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13)),
        ],
        if (highlight && start != null && start.isAfter(DateTime.now())) ...[
          const SizedBox(height: 10),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
            decoration: BoxDecoration(color: AppTheme.rose.withValues(alpha: 0.1), borderRadius: BorderRadius.circular(30)),
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              const Icon(Icons.schedule_rounded, size: 14, color: AppTheme.rose),
              const SizedBox(width: 5),
              Flexible(
                child: Text(Fmt.countdown(start),
                    style: const TextStyle(color: AppTheme.rose, fontWeight: FontWeight.w800, fontSize: 12.5)),
              ),
            ]),
          ),
        ],
        if (action != null) ...[const SizedBox(height: 8), action!],
      ]),
    );

    return GestureDetector(
      onTap: onTap,
      child: Container(
        decoration: BoxDecoration(
          boxShadow: [
            BoxShadow(
              color: (highlight ? AppTheme.rose : AppTheme.ink).withValues(alpha: highlight ? 0.16 : (dark ? 0 : 0.05)),
              blurRadius: highlight ? 28 : 18,
              offset: const Offset(0, 10),
            ),
          ],
        ),
        child: ClipPath(
          clipper: _TicketClipper(notchX: 86),
          child: Container(
            color: bg,
            child: IntrinsicHeight(
              child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                stub,
                CustomPaint(size: const Size(1, double.infinity), painter: _DashPainter(cs.outlineVariant)),
                Expanded(child: body),
              ]),
            ),
          ),
        ),
      ),
    );
  }
}

class _TicketClipper extends CustomClipper<Path> {
  final double notchX;
  _TicketClipper({required this.notchX});

  @override
  Path getClip(Size s) {
    const r = 22.0, n = 9.0;
    final card = Path()..addRRect(RRect.fromRectAndRadius(Offset.zero & s, const Radius.circular(r)));
    final notches = Path()
      ..addOval(Rect.fromCircle(center: Offset(notchX, 0), radius: n))
      ..addOval(Rect.fromCircle(center: Offset(notchX, s.height), radius: n));
    return Path.combine(PathOperation.difference, card, notches);
  }

  @override
  bool shouldReclip(_TicketClipper old) => old.notchX != notchX;
}

class _DashPainter extends CustomPainter {
  final Color color;
  _DashPainter(this.color);
  @override
  void paint(Canvas canvas, Size size) {
    final p = Paint()
      ..color = color
      ..strokeWidth = 1.4;
    var y = 14.0;
    while (y < size.height - 14) {
      canvas.drawLine(Offset(0, y), Offset(0, y + 5), p);
      y += 10;
    }
  }

  @override
  bool shouldRepaint(_DashPainter old) => old.color != color;
}

/* ── Hausaufgaben ──────────────────────────────────────────────────── */

/// Eine Übung zum Abhaken. Liegt der Plan in [PortalData.homework], wird dort
/// optimistisch umgeschaltet; sonst greift [onChanged].
class TaskCheckTile extends StatelessWidget {
  final Map<String, dynamic> plan;
  final Map<String, dynamic> task;
  final bool checked;
  final bool dense;
  final Future<void> Function(bool value)? onChanged;
  const TaskCheckTile({super.key, required this.plan, required this.task, required this.checked, this.dense = false, this.onChanged});

  Future<void> _toggle(BuildContext context) async {
    HapticFeedback.lightImpact();
    final planId = int.tryParse('${plan['id']}') ?? 0;
    final taskId = int.tryParse('${task['id']}') ?? 0;
    try {
      if (onChanged != null) {
        await onChanged!(!checked);
      } else {
        await context.read<PortalData>().toggleTask(planId, taskId, !checked);
      }
    } catch (e) {
      // Echten Grund mitliefern (z. B. Server-Meldung), sonst bleibt ein Fehler unsichtbar.
      if (context.mounted) toast(context, 'Konnte nicht gespeichert werden: ${ErrorState.friendly(e)}', error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final name = '${task['title'] ?? task['name'] ?? ''}'.trim();
    final sub = [task['frequency'], task['duration']].map((e) => '${e ?? ''}'.trim()).where((e) => e.isNotEmpty && e != 'null').join(' · ');
    final desc = '${task['description'] ?? ''}'.trim();

    return InkWell(
      borderRadius: BorderRadius.circular(16),
      onTap: () => _toggle(context),
      child: Padding(
        padding: EdgeInsets.symmetric(vertical: dense ? 7 : 10, horizontal: 4),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          AnimatedContainer(
            duration: const Duration(milliseconds: 260),
            curve: Curves.easeOutBack,
            width: 28,
            height: 28,
            margin: const EdgeInsets.only(top: 1),
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              gradient: checked ? AppTheme.sunset : null,
              border: checked ? null : Border.all(color: cs.outline, width: 2),
            ),
            child: AnimatedScale(
              scale: checked ? 1 : 0,
              duration: const Duration(milliseconds: 260),
              curve: Curves.easeOutBack,
              child: const Icon(Icons.check_rounded, size: 18, color: Colors.white),
            ),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              AnimatedDefaultTextStyle(
                duration: const Duration(milliseconds: 220),
                style: TextStyle(
                  fontFamily: AppTheme.body,
                  fontSize: 15,
                  fontWeight: FontWeight.w700,
                  color: checked ? cs.onSurfaceVariant : cs.onSurface,
                  decoration: checked ? TextDecoration.lineThrough : null,
                  decorationColor: cs.onSurfaceVariant,
                ),
                child: Text(name.isEmpty ? 'Übung' : name),
              ),
              if (sub.isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(top: 2),
                  child: Text(sub, style: TextStyle(color: AppTheme.rose, fontSize: 12.5, fontWeight: FontWeight.w700)),
                ),
              if (!dense && desc.isNotEmpty)
                Padding(
                  padding: const EdgeInsets.only(top: 4),
                  child: Text(desc, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13, height: 1.4)),
                ),
            ]),
          ),
        ]),
      ),
    );
  }
}

/// Ein Übungsplan als Karte mit Fortschritt, Notizen, Aufgaben und PDF.
class PlanCard extends StatelessWidget {
  final Map<String, dynamic> plan;
  final bool showPet;
  /// Für Pläne außerhalb von [PortalData] (z. B. in der Tierakte).
  final Future<void> Function(int taskId, bool value)? onToggle;
  const PlanCard({super.key, required this.plan, this.showPet = true, this.onToggle});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final checks = PortalData.checksOf(plan);
    final tasks = PortalData.tasksOf(plan);
    final done = tasks.where((t) => checks['${t['id']}'] == true).length;
    final planId = int.tryParse('${plan['id']}') ?? 0;
    final date = Fmt.parse(plan['plan_date']);
    final title = '${plan['title'] ?? ''}'.trim();
    final pet = '${plan['patient_name'] ?? ''}'.trim();
    final notes = '${plan['general_notes'] ?? plan['description'] ?? ''}'.trim();
    final token = context.read<PortalAuthService>().token ?? '';

    return PCard(
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          ProgressRing(
            value: tasks.isEmpty ? 0 : done / tasks.length,
            size: 54,
            stroke: 6,
            child: Text('$done/${tasks.length}', style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 12.5)),
          ),
          const SizedBox(width: 14),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(title.isNotEmpty ? title : 'Übungsplan', maxLines: 2, overflow: TextOverflow.ellipsis, style: AppTheme.serif(19, color: cs.onSurface)),
              Text(
                [if (showPet && pet.isNotEmpty) pet, if (date != null) 'vom ${Fmt.date(date)}'].join(' · '),
                style: TextStyle(color: cs.onSurfaceVariant, fontSize: 13, fontWeight: FontWeight.w600),
              ),
            ]),
          ),
          if (planId > 0)
            IconButton(
              tooltip: 'Als PDF öffnen',
              onPressed: () => openExternal(context, PortalApiService.homeworkPdfUrl(planId, token), fail: 'PDF konnte nicht geöffnet werden'),
              icon: const Icon(Icons.picture_as_pdf_outlined),
            ),
        ]),
        if (notes.isNotEmpty) ...[
          const SizedBox(height: 12),
          Container(
            width: double.infinity,
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(color: AppTheme.peach.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(14)),
            child: Text(notes, style: TextStyle(color: cs.onSurface, fontSize: 13.5, height: 1.45)),
          ),
        ],
        if (tasks.isNotEmpty) ...[
          const SizedBox(height: 8),
          for (final t in tasks)
            TaskCheckTile(
              plan: plan,
              task: t,
              checked: checks['${t['id']}'] == true,
              onChanged: onToggle == null ? null : (v) => onToggle!(int.tryParse('${t['id']}') ?? 0, v),
            ),
        ],
      ]),
    );
  }
}
