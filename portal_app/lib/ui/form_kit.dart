import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../core/theme.dart';
import 'kit.dart';

/// Formularbausteine für die Bearbeiten-Seiten (Profil, Tier).

/// Textfeld mit Beschriftung über dem Feld – gut lesbar auch bei großer Schrift.
class LabeledField extends StatelessWidget {
  final TextEditingController controller;
  final String label;
  final IconData? icon;
  final String? hint;
  final TextInputType? keyboardType;
  final Iterable<String>? autofillHints;
  final FormFieldValidator<String>? validator;
  final TextCapitalization capitalization;
  final List<TextInputFormatter>? formatters;
  final int maxLines;
  final int? maxLength;
  final TextInputAction action;

  const LabeledField({
    super.key,
    required this.controller,
    required this.label,
    this.icon,
    this.hint,
    this.keyboardType,
    this.autofillHints,
    this.validator,
    this.capitalization = TextCapitalization.sentences,
    this.formatters,
    this.maxLines = 1,
    this.maxLength,
    this.action = TextInputAction.next,
  });

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    return Padding(
      padding: const EdgeInsets.only(bottom: 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Padding(
          padding: const EdgeInsets.only(left: 4, bottom: 6),
          child: Text(label, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5, fontWeight: FontWeight.w800)),
        ),
        TextFormField(
          controller: controller,
          keyboardType: keyboardType,
          autofillHints: autofillHints,
          validator: validator,
          textCapitalization: capitalization,
          inputFormatters: formatters,
          maxLines: maxLines,
          minLines: 1,
          maxLength: maxLength,
          textInputAction: maxLines > 1 ? TextInputAction.newline : action,
          decoration: InputDecoration(
            hintText: hint,
            prefixIcon: icon == null ? null : Icon(icon),
            counterText: '',
          ),
        ),
      ]),
    );
  }
}

/// Datumsfeld: öffnet den Kalender, zeigt TT.MM.JJJJ, kann geleert werden.
class DateField extends StatelessWidget {
  final String label;
  final DateTime? value;
  final ValueChanged<DateTime?> onChanged;
  final DateTime? first;
  final DateTime? last;
  final bool clearable;
  final IconData icon;

  const DateField({
    super.key,
    required this.label,
    required this.value,
    required this.onChanged,
    this.first,
    this.last,
    this.clearable = true,
    this.icon = Icons.event_rounded,
  });

  @override
  Widget build(BuildContext context) {
    final cs = Theme.of(context).colorScheme;
    final today = DateTime.now();
    return Padding(
      padding: const EdgeInsets.only(bottom: 14),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Padding(
          padding: const EdgeInsets.only(left: 4, bottom: 6),
          child: Text(label, style: TextStyle(color: cs.onSurfaceVariant, fontSize: 12.5, fontWeight: FontWeight.w800)),
        ),
        InkWell(
          borderRadius: BorderRadius.circular(16),
          onTap: () async {
            FocusScope.of(context).unfocus();
            final lastDay = last ?? DateTime(today.year, today.month, today.day);
            var initial = value ?? lastDay;
            if (initial.isAfter(lastDay)) initial = lastDay;
            final picked = await showDatePicker(
              context: context,
              initialDate: initial,
              firstDate: first ?? DateTime(1950),
              lastDate: lastDay,
              locale: const Locale('de', 'DE'),
              helpText: label,
              cancelText: 'Abbrechen',
              confirmText: 'Übernehmen',
            );
            if (picked != null) onChanged(picked);
          },
          child: InputDecorator(
            decoration: InputDecoration(
              prefixIcon: Icon(icon),
              suffixIcon: clearable && value != null
                  ? IconButton(tooltip: 'Datum entfernen', icon: const Icon(Icons.close_rounded), onPressed: () => onChanged(null))
                  : null,
            ),
            child: Text(
              value == null ? 'Nicht angegeben' : Fmt.date(value!),
              style: TextStyle(
                fontSize: 16,
                fontWeight: FontWeight.w600,
                color: value == null ? cs.onSurfaceVariant : cs.onSurface,
              ),
            ),
          ),
        ),
      ]),
    );
  }
}

/// ISO-Datum (YYYY-MM-DD) für die API; leer bei null.
String isoDate(DateTime? d) => d == null
    ? ''
    : '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

/// Kleine Überschrift innerhalb einer Formularkarte.
class FormSection extends StatelessWidget {
  final String title;
  final IconData icon;
  const FormSection(this.title, {super.key, required this.icon});
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(bottom: 14),
        child: Row(children: [
          Icon(icon, color: AppTheme.rose, size: 20),
          const SizedBox(width: 10),
          Expanded(child: Text(title, style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800))),
        ]),
      );
}

/// Fragt beim Verlassen nach, wenn ungespeicherte Änderungen existieren.
Future<bool> confirmDiscard(BuildContext context) async {
  final r = await showDialog<bool>(
    context: context,
    builder: (c) => AlertDialog(
      title: const Text('Änderungen verwerfen?'),
      content: const Text('Ihre Eingaben sind noch nicht gespeichert.'),
      actions: [
        TextButton(onPressed: () => Navigator.pop(c, false), child: const Text('Weiter bearbeiten')),
        TextButton(onPressed: () => Navigator.pop(c, true), child: const Text('Verwerfen')),
      ],
    ),
  );
  return r == true;
}
