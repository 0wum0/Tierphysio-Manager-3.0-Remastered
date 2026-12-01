package de.therapano.admin.data

import java.text.NumberFormat
import java.util.Locale

private val de = Locale.GERMANY
fun money(v: Double): String = NumberFormat.getCurrencyInstance(de).format(v)
fun moneyShort(v: Double): String = if (v >= 1000) String.format(de, "%.1f Tsd. €", v / 1000) else String.format(de, "%.0f €", v)
fun num(v: Int): String = NumberFormat.getIntegerInstance(de).format(v)
fun dateDe(s: String?): String {
    if (s.isNullOrBlank()) return "–"
    val m = Regex("^(\\d{4})-(\\d{2})-(\\d{2})").find(s) ?: return s
    return "${m.groupValues[3]}.${m.groupValues[2]}.${m.groupValues[1]}"
}
fun timeDe(s: String?): String { val m = Regex("(\\d{2}):(\\d{2})").find(s ?: "") ?: return ""; return "${m.groupValues[1]}:${m.groupValues[2]}" }
fun statusDe(s: String): String = when (s) {
    "active" -> "Aktiv"; "trial", "trialing" -> "Testphase"; "pending" -> "Ausstehend"; "paused" -> "Pausiert"
    "cancelled" -> "Gekündigt"; "suspended" -> "Gesperrt"; "paid" -> "Bezahlt"; "open" -> "Offen"; "overdue" -> "Überfällig"
    "draft" -> "Entwurf"; "in_progress" -> "In Bearbeitung"; "resolved" -> "Erledigt"; "closed" -> "Geschlossen"; else -> s
}
fun sizeDe(n: Long?): String = when { n == null -> ""; n > 1_048_576 -> String.format(de, "%.1f MB", n / 1_048_576.0); else -> "${maxOf(1, n / 1024)} KB" }
