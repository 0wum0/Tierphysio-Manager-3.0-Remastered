import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:provider/provider.dart';

import '../core/theme.dart';
import '../services/portal_api_service.dart';
import '../services/portal_auth_service.dart';
import '../services/portal_data.dart';
import '../ui/kit.dart';
import '../ui/ticket.dart';

/// Rechnungen mit Summenkarte und Bezahlen.
class InvoicesScreen extends StatelessWidget {
  const InvoicesScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final d = context.watch<PortalData>();
    final cs = Theme.of(context).colorScheme;
    final open = d.openInvoices;
    final list = [...d.invoices]..sort((a, b) {
        final ao = invoiceStatus('${a['status']}').$3, bo = invoiceStatus('${b['status']}').$3;
        if (ao != bo) return ao ? -1 : 1;
        return '${b['date'] ?? ''}'.compareTo('${a['date'] ?? ''}');
      });

    return Scaffold(
      appBar: AppBar(title: const Text('Rechnungen')),
      body: RefreshIndicator(
        onRefresh: d.load,
        child: ListView(padding: const EdgeInsets.only(bottom: 40), children: [
          // ── Summenkarte ─────────────────────────────────────────
          Padding(
            padding: const EdgeInsets.fromLTRB(20, 4, 20, 8),
            child: Container(
              padding: const EdgeInsets.all(24),
              decoration: BoxDecoration(
                gradient: open.isEmpty
                    ? const LinearGradient(colors: [AppTheme.mint, Color(0xFF3A8FD6)], begin: Alignment.topLeft, end: Alignment.bottomRight)
                    : AppTheme.sunset,
                borderRadius: BorderRadius.circular(AppTheme.radiusL),
                boxShadow: [
                  BoxShadow(color: (open.isEmpty ? AppTheme.mint : AppTheme.rose).withValues(alpha: 0.3), blurRadius: 30, offset: const Offset(0, 14)),
                ],
              ),
              child: Stack(clipBehavior: Clip.none, children: [
                Positioned(
                  right: -16,
                  top: -14,
                  child: Icon(open.isEmpty ? Icons.verified_rounded : Icons.receipt_long_rounded, size: 110, color: Colors.white.withValues(alpha: 0.16)),
                ),
                Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                  Text(open.isEmpty ? 'ALLES ERLEDIGT' : 'OFFENER BETRAG',
                      style: TextStyle(color: Colors.white.withValues(alpha: 0.85), fontWeight: FontWeight.w800, letterSpacing: 1.4, fontSize: 12)),
                  const SizedBox(height: 6),
                  FittedBox(
                    fit: BoxFit.scaleDown,
                    child: Text(open.isEmpty ? 'Danke!' : Fmt.euro(d.openTotal),
                        style: AppTheme.serif(44, color: Colors.white, weight: FontWeight.w700)),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    open.isEmpty ? 'Alle Rechnungen sind bezahlt.' : (open.length == 1 ? 'Eine Rechnung ist offen' : '${open.length} Rechnungen sind offen'),
                    style: TextStyle(color: Colors.white.withValues(alpha: 0.92), fontWeight: FontWeight.w600),
                  ),
                  if (open.length == 1) ...[
                    const SizedBox(height: 16),
                    FilledButton.icon(
                      style: FilledButton.styleFrom(backgroundColor: Colors.white, foregroundColor: AppTheme.rose),
                      onPressed: () => showPaymentSheet(context, open.first),
                      icon: const Icon(Icons.bolt_rounded),
                      label: const Text('Jetzt bezahlen'),
                    ),
                  ],
                ]),
              ]),
            ),
          ),
          if (!d.loaded)
            const SkeletonList(count: 4, height: 80)
          else if (d.error != null && d.invoices.isEmpty)
            ErrorState(message: ErrorState.friendly(d.error!), onRetry: d.load)
          else if (list.isEmpty)
            const EmptyState(icon: Icons.receipt_long_rounded, title: 'Keine Rechnungen', text: 'Hier erscheinen Ihre Rechnungen, sobald die Praxis sie erstellt.')
          else ...[
            const SectionTitle('Alle Rechnungen'),
            for (final inv in list) _InvoiceTile(inv: inv),
          ],
          const SizedBox(height: 8),
          Text('Fragen zu einer Rechnung? Schreiben Sie Ihrer Praxis.',
              textAlign: TextAlign.center, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
        ]),
      ),
    );
  }
}

class _InvoiceTile extends StatelessWidget {
  final Map<String, dynamic> inv;
  const _InvoiceTile({required this.inv});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final (label, color, isOpen) = invoiceStatus('${inv['status'] ?? ''}');
    final date = Fmt.parse(inv['date']);
    final id = int.tryParse('${inv['id']}') ?? 0;
    final token = context.read<PortalAuthService>().token ?? '';

    return PCard(
      padding: const EdgeInsets.fromLTRB(16, 14, 8, 14),
      onTap: () => isOpen
          ? showPaymentSheet(context, inv)
          : openExternal(context, PortalApiService.invoicePdfUrl(id, token), fail: 'PDF konnte nicht geöffnet werden'),
      child: Row(children: [
        IconBadge(isOpen ? Icons.receipt_long_rounded : Icons.check_circle_rounded, color: color),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text('Nr. ${inv['invoice_number'] ?? id}', maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w800)),
            const SizedBox(height: 3),
            Wrap(spacing: 8, runSpacing: 4, crossAxisAlignment: WrapCrossAlignment.center, children: [
              Pill(label, color: color),
              if (date != null) Text(Fmt.date(date), style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
            ]),
          ]),
        ),
        const SizedBox(width: 8),
        Text(Fmt.euro(inv['total_eur']), style: AppTheme.serif(18, color: cs.onSurface, weight: FontWeight.w700)),
        IconButton(
          tooltip: 'PDF öffnen',
          onPressed: () => openExternal(context, PortalApiService.invoicePdfUrl(id, token), fail: 'PDF konnte nicht geöffnet werden'),
          icon: const Icon(Icons.picture_as_pdf_outlined),
        ),
      ]),
    );
  }
}

/* ── Bezahlen ─────────────────────────────────────────────────────── */

Future<void> showPaymentSheet(BuildContext context, Map<String, dynamic> inv) {
  final id = int.tryParse('${inv['id']}') ?? 0;
  final api = apiOf(context);
  return showModalBottomSheet(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (_) => FutureBuilder<Map<String, dynamic>>(
      future: api.getInvoicePaymentInfo(id),
      builder: (ctx, snap) => _PaymentSheet(
        inv: inv,
        info: snap.data,
        error: snap.hasError ? snap.error : null,
      ),
    ),
  );
}

class _PaymentSheet extends StatelessWidget {
  final Map<String, dynamic> inv;
  final Map<String, dynamic>? info;
  final Object? error;
  const _PaymentSheet({required this.inv, this.info, this.error});

  static String formatIban(String raw) {
    final clean = raw.replaceAll(' ', '');
    final buf = StringBuffer();
    for (var i = 0; i < clean.length; i++) {
      if (i > 0 && i % 4 == 0) buf.write(' ');
      buf.write(clean[i]);
    }
    return buf.toString();
  }

  String _s(String k) => '${info?[k] ?? ''}'.trim();

  void _copyAll(BuildContext context) {
    final text = [
      'Empfänger: ${_s('recipient')}',
      'IBAN: ${formatIban(_s('iban'))}',
      if (_s('bic').isNotEmpty) 'BIC: ${_s('bic')}',
      'Betrag: ${Fmt.euro(info?['amount'])}',
      'Verwendungszweck: ${_s('reference')}',
    ].join('\n');
    Clipboard.setData(ClipboardData(text: text));
    HapticFeedback.lightImpact();
    toast(context, 'Überweisungsdaten kopiert');
  }

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return SingleChildScrollView(
      padding: const EdgeInsets.fromLTRB(24, 4, 24, 28),
      child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('Rechnung ${inv['invoice_number'] ?? ''}'.trim(),
            style: TextStyle(color: cs.onSurfaceVariant, fontWeight: FontWeight.w700, fontSize: 13)),
        const SizedBox(height: 2),
        Text(Fmt.euro(info?['amount'] ?? inv['total_eur']), style: AppTheme.serif(40, color: cs.onSurface, weight: FontWeight.w700)),
        const SizedBox(height: 18),
        if (error != null)
          ErrorState(message: 'Die Zahlungsdaten konnten nicht geladen werden.', onRetry: () => Navigator.pop(context))
        else if (info == null)
          const Padding(padding: EdgeInsets.all(32), child: Center(child: CircularProgressIndicator()))
        else ...[
          ..._online(context),
          Container(
            padding: const EdgeInsets.fromLTRB(16, 6, 6, 6),
            decoration: BoxDecoration(color: cs.surfaceContainer, borderRadius: BorderRadius.circular(22)),
            child: Column(children: [
              _PayRow(label: 'Empfänger', value: _s('recipient')),
              _PayRow(label: 'IBAN', value: formatIban(_s('iban')), mono: true),
              if (_s('bic').isNotEmpty) _PayRow(label: 'BIC', value: _s('bic'), mono: true),
              _PayRow(label: 'Betrag', value: Fmt.euro(info?['amount'])),
              _PayRow(label: 'Verwendungszweck', value: _s('reference'), last: true),
            ]),
          ),
          const SizedBox(height: 18),
          SunsetButton(label: 'Alle Daten kopieren', icon: Icons.copy_all_rounded, onPressed: () => _copyAll(context)),
          const SizedBox(height: 6),
          TextButton(onPressed: () => Navigator.pop(context), child: const Text('Schließen')),
        ],
      ]),
    );
  }

  /// Online-Zahlung – nur wenn die Praxis sie aktiviert hat.
  List<Widget> _online(BuildContext context) {
    final raw = info?['online'];
    if (raw is! Map || raw['enabled'] != true) return const [];
    final cs = Theme.of(context).colorScheme;
    final payUrl = '${raw['pay_url'] ?? ''}'.trim();
    final paypal = '${raw['paypal_url'] ?? ''}'.trim();
    final card = raw['card'] == true;
    void open(String u) => openExternal(context, u, fail: 'Zahlungsseite konnte nicht geöffnet werden');

    final opts = <Widget>[
      if (card && payUrl.isNotEmpty)
        _PayOption(icon: Icons.credit_card_rounded, title: 'Karte, Apple Pay, Google Pay', sub: 'Sofort und sicher', color: AppTheme.violet, onTap: () => open(payUrl)),
      if (paypal.isNotEmpty) _PayOption(icon: Icons.account_balance_wallet_rounded, title: 'PayPal', sub: 'Mit Ihrem PayPal-Konto', color: const Color(0xFF1F6FD6), onTap: () => open(paypal)),
      if (!card && paypal.isEmpty && payUrl.isNotEmpty)
        _PayOption(icon: Icons.qr_code_2_rounded, title: 'Zahlungsseite mit QR-Code', sub: 'Für Ihre Banking-App', color: AppTheme.mint, onTap: () => open(payUrl)),
    ];
    if (opts.isEmpty) return const [];
    return [
      Text('Online bezahlen', style: TextStyle(fontWeight: FontWeight.w800, color: cs.onSurface)),
      const SizedBox(height: 10),
      ...opts,
      const SizedBox(height: 14),
      Row(children: [
        Expanded(child: Divider(color: cs.outlineVariant)),
        Flexible(
          flex: 3,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 10),
            child: Text('oder per Überweisung', textAlign: TextAlign.center, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
          ),
        ),
        Expanded(child: Divider(color: cs.outlineVariant)),
      ]),
      const SizedBox(height: 14),
    ];
  }
}

class _PayOption extends StatelessWidget {
  final IconData icon;
  final String title, sub;
  final Color color;
  final VoidCallback onTap;
  const _PayOption({required this.icon, required this.title, required this.sub, required this.color, required this.onTap});
  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return PCard(
      margin: const EdgeInsets.only(bottom: 10),
      padding: const EdgeInsets.all(14),
      onTap: onTap,
      child: Row(children: [
        IconBadge(icon, color: color, size: 44),
        const SizedBox(width: 14),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(title, style: const TextStyle(fontWeight: FontWeight.w800)),
            Text(sub, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5)),
          ]),
        ),
        Icon(Icons.arrow_forward_rounded, color: cs.onSurfaceVariant),
      ]),
    );
  }
}

class _PayRow extends StatelessWidget {
  final String label, value;
  final bool mono, last;
  const _PayRow({required this.label, required this.value, this.mono = false, this.last = false});

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Container(
      decoration: BoxDecoration(border: last ? null : Border(bottom: BorderSide(color: cs.outlineVariant.withValues(alpha: 0.6)))),
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(children: [
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(label.toUpperCase(), style: TextStyle(fontSize: 10.5, letterSpacing: 1, fontWeight: FontWeight.w800, color: cs.onSurfaceVariant)),
            const SizedBox(height: 2),
            Text(value.isEmpty ? '–' : value,
                style: TextStyle(fontWeight: FontWeight.w700, fontSize: 15, letterSpacing: mono ? 0.6 : 0, fontFeatures: mono ? const [FontFeature.tabularFigures()] : null)),
          ]),
        ),
        IconButton(
          tooltip: '$label kopieren',
          onPressed: value.isEmpty
              ? null
              : () {
                  Clipboard.setData(ClipboardData(text: label == 'IBAN' ? value.replaceAll(' ', '') : value));
                  HapticFeedback.lightImpact();
                  toast(context, '$label kopiert');
                },
          icon: const Icon(Icons.copy_rounded, size: 19),
        ),
      ]),
    );
  }
}
