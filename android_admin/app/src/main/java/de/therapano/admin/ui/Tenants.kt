package de.therapano.admin.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ArrowBack
import androidx.compose.material.icons.rounded.Business
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.Search
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import de.therapano.admin.data.Api
import de.therapano.admin.data.ApiException
import de.therapano.admin.data.TenantRow
import de.therapano.admin.data.dateDe
import de.therapano.admin.data.money
import de.therapano.admin.data.statusDe
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

@Composable
fun SearchField(value: String, onChange: (String) -> Unit, hint: String, modifier: Modifier = Modifier) {
    val p = P.c
    Row(modifier.fillMaxWidth().height(50.dp).clip(RoundedCornerShape(16.dp)).background(p.card).padding(horizontal = 14.dp), verticalAlignment = Alignment.CenterVertically) {
        Icon(Icons.Rounded.Search, null, tint = p.tx3); Spacer(Modifier.width(10.dp))
        Box(Modifier.weight(1f)) {
            if (value.isEmpty()) Text(hint, color = p.tx3, fontSize = 15.sp)
            BasicTextField(value, onChange, singleLine = true, textStyle = TextStyle(color = p.tx, fontSize = 15.sp), cursorBrush = SolidColor(p.accent2), modifier = Modifier.fillMaxWidth())
        }
        if (value.isNotEmpty()) IconButton({ onChange("") }, Modifier.size(28.dp)) { Icon(Icons.Rounded.Close, null, tint = p.tx3, modifier = Modifier.size(18.dp)) }
    }
}

@Composable
fun FilterChips(options: List<Pair<String, String>>, selected: String, onSelect: (String) -> Unit) {
    val p = P.c
    LazyRow(horizontalArrangement = Arrangement.spacedBy(8.dp), contentPadding = PaddingValues(horizontal = 16.dp)) {
        items(options) { (key, label) ->
            val on = key == selected
            Box(Modifier.clip(RoundedCornerShape(50)).background(if (on) p.brand else Brush.linearGradient(listOf(p.card, p.card)))
                .clickable { onSelect(key) }.padding(horizontal = 16.dp, vertical = 9.dp)) {
                Text(label, color = if (on) Color(0xFF06101F) else p.tx2, fontWeight = FontWeight.Bold, fontSize = 13.sp)
            }
        }
    }
}

@Composable
fun TenantsScreen(initialStatus: String, onTenant: (Int) -> Unit) {
    val p = P.c
    var q by remember { mutableStateOf("") }
    var status by remember { mutableStateOf(initialStatus) }
    var page by remember { mutableStateOf(1) }
    val items = remember { mutableStateListOf<TenantRow>() }
    var total by remember { mutableStateOf(0) }
    var hasNext by remember { mutableStateOf(false) }
    var counts by remember { mutableStateOf<Map<String, Int>>(emptyMap()) }
    var error by remember { mutableStateOf<String?>(null) }
    var loading by remember { mutableStateOf(true) }
    var tick by remember { mutableStateOf(0) }

    LaunchedEffect(q, status, page, tick) {
        if (page == 1 && q.isNotEmpty()) delay(300)
        loading = true; error = null
        try {
            val r = Api.tenants(q, status, page)
            if (page == 1) items.clear(); items.addAll(r.items); total = r.total; hasNext = r.hasNext; counts = r.counts
        } catch (e: ApiException) { error = e.message } catch (e: kotlinx.coroutines.CancellationException) { throw e } catch (e: Exception) { error = "Unerwartete Antwort." }
        loading = false
    }
    fun opts(): List<Pair<String, String>> = buildList {
        add("" to "Alle ${counts["total"] ?: ""}".trim())
        listOf("active" to "Aktiv", "trial" to "Testphase", "pending" to "Ausstehend", "paused" to "Pausiert", "suspended" to "Gesperrt", "cancelled" to "Gekündigt").forEach { (k, v) ->
            val c = counts[k] ?: 0; if (c > 0 || k == status) add(k to "$v $c")
        }
    }

    Column(Modifier.fillMaxSize().statusBarsPadding()) {
        Column(Modifier.padding(16.dp, 12.dp, 16.dp, 10.dp)) {
            Text("Praxen", style = MaterialTheme.typography.headlineMedium, color = p.tx)
            Text("$total ${if (total == 1) "Praxis" else "Praxen"}", color = p.tx2)
            Spacer(Modifier.height(12.dp))
            SearchField(q, { q = it; page = 1 }, "Name, E-Mail oder Ort suchen …")
        }
        FilterChips(opts(), status) { status = it; page = 1 }
        Spacer(Modifier.height(10.dp))
        when {
            error != null && items.isEmpty() -> ErrorView(error!!) { page = 1; tick++ }
            loading && items.isEmpty() -> LoadingList()
            items.isEmpty() -> EmptyView("Keine Praxis gefunden", "Passe Suche oder Filter an.", Icons.Rounded.Business)
            else -> LazyColumn(contentPadding = PaddingValues(16.dp, 4.dp, 16.dp, 120.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                items(items, key = { it.id }) { TenantCard(it) { onTenant(it.id) } }
                if (hasNext) item { Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) { GradientButton("Mehr laden", { page++ }, loading = loading) } }
            }
        }
    }
}

@Composable
fun TenantDetailScreen(id: Int, onBack: () -> Unit, onInvoice: (Int) -> Unit, onChat: (Int) -> Unit, onWeb: (String) -> Unit) {
    val p = P.c; val scope = rememberCoroutineScope()
    val l = rememberLoader { Api.tenant(id) }
    var confirm by remember { mutableStateOf<Triple<String, String, String>?>(null) } // path, title, text
    var busy by remember { mutableStateOf(false) }
    var msg by remember { mutableStateOf<String?>(null) }
    val ctx = LocalContext.current

    Column(Modifier.fillMaxSize().statusBarsPadding()) {
        Row(Modifier.padding(8.dp, 6.dp), verticalAlignment = Alignment.CenterVertically) {
            IconButton(onBack) { Icon(Icons.AutoMirrored.Rounded.ArrowBack, null, tint = p.tx) }
            Text("Praxis", style = MaterialTheme.typography.titleLarge, color = p.tx)
        }
        LoaderBox(l) { d ->
            val t = d.row
            LazyColumn(contentPadding = PaddingValues(16.dp, 4.dp, 16.dp, 60.dp), verticalArrangement = Arrangement.spacedBy(14.dp)) {
                item {
                    Column(Modifier.fillMaxWidth().card(28.dp, 20.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                        Avatar(t.name, 72.dp, statusColor(p, t.status)); Spacer(Modifier.height(12.dp))
                        Text(t.name, style = MaterialTheme.typography.headlineMedium, color = p.tx)
                        Text(listOf(t.owner, t.city).filter { it.isNotBlank() }.joinToString(" · "), color = p.tx2)
                        Spacer(Modifier.height(10.dp))
                        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) { StatusPill(t.status); t.plan?.let { StatusPill("", it) }; if (t.founder) StatusPill("pending", "Founder") }
                    }
                }
                if (t.status == "suspended" || t.status == "cancelled") item {
                    val c = statusColor(p, t.status)
                    Text(if (t.status == "suspended") "Diese Praxis ist gesperrt. Mitarbeiter können sich nicht anmelden." else "Das Abo dieser Praxis ist gekündigt.",
                        color = c, fontWeight = FontWeight.SemiBold, modifier = Modifier.fillMaxWidth().clip(RoundedCornerShape(16.dp)).background(c.copy(alpha = .13f)).padding(14.dp))
                }
                item {
                    Column(Modifier.fillMaxWidth().card(24.dp, 18.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                        Text("Kontakt & Daten", style = MaterialTheme.typography.titleMedium, color = p.tx)
                        InfoRow("E-Mail", t.email); InfoRow("Telefon", d.phone ?: "–"); InfoRow("Adresse", d.address.ifBlank { "–" })
                        InfoRow("Registriert", dateDe(t.createdAt)); InfoRow("Letzter Login", dateDe(t.lastLogin))
                        if (t.trialEndsAt != null) InfoRow("Testphase bis", dateDe(t.trialEndsAt))
                        d.maxUsers?.let { InfoRow("Max. Benutzer", if (it < 0) "Unbegrenzt" else it.toString()) }
                    }
                }
                item {
                    Column(Modifier.fillMaxWidth().card(24.dp, 18.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                        Text("Abo", style = MaterialTheme.typography.titleMedium, color = p.tx)
                        InfoRow("Status", d.subStatus?.let(::statusDe) ?: "–"); InfoRow("Betrag", d.subAmount?.let(::money) ?: "–")
                        InfoRow("Intervall", when (d.cycle) { "monthly" -> "Monatlich"; "yearly" -> "Jährlich"; "lifetime" -> "Lebenslang"; null -> "–"; else -> d.cycle })
                        InfoRow("Nächste Abrechnung", dateDe(d.subNext))
                        t.grandfathered?.let { InfoRow("Founder-Preis", money(it)) }
                    }
                }
                if (d.canManage) item {
                    Column(Modifier.fillMaxWidth().card(24.dp, 18.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                        Text("Aktionen", style = MaterialTheme.typography.titleMedium, color = p.tx)
                        if (t.status == "pending") ActionButton("Aktivieren", p.green) { confirm = Triple("/admin/tenants/$id/activate", "Praxis aktivieren?", "Die Praxis wird freigeschaltet.") }
                        if (t.status in listOf("active", "trial", "paused")) ActionButton("Sperren", p.amber) { confirm = Triple("/admin/tenants/$id/suspend", "Praxis sperren?", "Mitarbeiter können sich danach nicht mehr anmelden.") }
                        if (t.status in listOf("suspended", "paused")) ActionButton("Reaktivieren", p.green) { confirm = Triple("/admin/tenants/$id/reactivate", "Praxis reaktivieren?", "Die Praxis ist danach wieder nutzbar.") }
                        if (t.status != "cancelled") ActionButton("Abo kündigen", p.red) { confirm = Triple("/admin/tenants/$id/cancel", "Abo wirklich kündigen?", "Das Abo wird beendet.") }
                        ActionButton("Im Web öffnen (Erweitert)", p.accent2) { onWeb("/admin/tenants/$id") }
                    }
                }
                if (d.feedback.isNotEmpty()) item {
                    Column(Modifier.fillMaxWidth().card(24.dp, 18.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Text("Support-Anfragen", style = MaterialTheme.typography.titleMedium, color = p.tx)
                        d.feedback.forEach { (fid, subject, st) ->
                            Row(Modifier.fillMaxWidth().clickable { onChat(fid) }.padding(vertical = 8.dp), verticalAlignment = Alignment.CenterVertically) {
                                Text(subject, color = p.tx, modifier = Modifier.weight(1f), maxLines = 1); StatusPill(st)
                            }
                        }
                    }
                }
                if (d.invoices.isNotEmpty()) item {
                    Column(Modifier.fillMaxWidth().card(24.dp, 18.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Text("Rechnungen", style = MaterialTheme.typography.titleMedium, color = p.tx)
                        d.invoices.forEach { inv ->
                            Row(Modifier.fillMaxWidth().clickable { onInvoice(inv.id) }.padding(vertical = 8.dp), verticalAlignment = Alignment.CenterVertically) {
                                Column(Modifier.weight(1f)) { Text(inv.number, color = p.tx, fontWeight = FontWeight.SemiBold); Text(dateDe(inv.issue), color = p.tx2, fontSize = 12.sp) }
                                Text(money(inv.total), color = p.tx, fontWeight = FontWeight.Bold); Spacer(Modifier.width(8.dp)); StatusPill(inv.status)
                            }
                        }
                    }
                }
                item { msg?.let { Text(it, color = p.accent, modifier = Modifier.fillMaxWidth().padding(8.dp)) } }
            }
        }
    }

    confirm?.let { (path, title, text) ->
        AlertDialog(onDismissRequest = { confirm = null }, containerColor = p.surface, titleContentColor = p.tx, textContentColor = p.tx2,
            title = { Text(title) }, text = { Text(text) },
            confirmButton = { TextButton(onClick = {
                confirm = null; busy = true
                scope.launch {
                    try { Api.action(path); msg = "Erledigt."; l.reload() } catch (e: ApiException) { msg = e.message }
                    busy = false
                }
            }) { Text("Bestätigen", color = p.accent) } },
            dismissButton = { TextButton({ confirm = null }) { Text("Abbrechen", color = p.tx2) } })
    }
}

@Composable
fun InfoRow(label: String, value: String) {
    Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.Top) {
        Text(label, color = P.c.tx2, fontSize = 13.sp, modifier = Modifier.width(128.dp)); Text(value.ifBlank { "–" }, color = P.c.tx, fontSize = 14.sp, fontWeight = FontWeight.Medium, modifier = Modifier.weight(1f))
    }
}

@Composable
fun ActionButton(text: String, tint: Color, onClick: () -> Unit) {
    Box(Modifier.fillMaxWidth().height(48.dp).clip(RoundedCornerShape(14.dp)).background(tint.copy(alpha = .14f)).clickable(onClick = onClick), contentAlignment = Alignment.Center) {
        Text(text, color = tint, fontWeight = FontWeight.Bold)
    }
}
