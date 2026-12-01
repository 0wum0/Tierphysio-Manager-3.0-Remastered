package de.therapano.admin.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ArrowBack
import androidx.compose.material.icons.rounded.Receipt
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import de.therapano.admin.data.Api
import de.therapano.admin.data.ApiException
import de.therapano.admin.data.InvoiceRow
import de.therapano.admin.data.InvoiceStats
import de.therapano.admin.data.dateDe
import de.therapano.admin.data.money
import kotlinx.coroutines.delay

@Composable
fun InvoicesScreen(onInvoice: (Int) -> Unit) {
    val p = P.c
    var q by remember { mutableStateOf("") }
    var status by remember { mutableStateOf("") }
    var page by remember { mutableStateOf(1) }
    val items = remember { mutableStateListOf<InvoiceRow>() }
    var stats by remember { mutableStateOf<InvoiceStats?>(null) }
    var hasNext by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var loading by remember { mutableStateOf(true) }
    var tick by remember { mutableStateOf(0) }
    LaunchedEffect(q, status, page, tick) {
        if (page == 1 && q.isNotEmpty()) delay(300)
        loading = true; error = null
        try { val r = Api.invoices(status, q, page); if (page == 1) items.clear(); items.addAll(r.items); stats = r.stats; hasNext = r.hasNext }
        catch (e: ApiException) { error = e.message } catch (e: kotlinx.coroutines.CancellationException) { throw e } catch (e: Exception) { error = "Unerwartete Antwort." }
        loading = false
    }
    Column(Modifier.fillMaxSize().statusBarsPadding()) {
        Column(Modifier.padding(16.dp, 12.dp, 16.dp, 10.dp)) {
            Text("Rechnungen", style = MaterialTheme.typography.headlineMedium, color = p.tx)
            stats?.let { s -> Text("${money(s.revMonth)} in diesem Monat", color = p.tx2) }
            Spacer(Modifier.height(12.dp))
            SearchField(q, { q = it; page = 1 }, "Rechnungsnummer oder Praxis …")
        }
        FilterChips(listOf("" to "Alle", "sent" to "Offen", "overdue" to "Überfällig", "paid" to "Bezahlt", "draft" to "Entwurf"), status) { status = it; page = 1 }
        Spacer(Modifier.height(10.dp))
        when {
            error != null && items.isEmpty() -> ErrorView(error!!) { page = 1; tick++ }
            loading && items.isEmpty() -> LoadingList()
            else -> LazyColumn(contentPadding = PaddingValues(16.dp, 4.dp, 16.dp, 120.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                stats?.let { s -> item {
                    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                        Column(Modifier.weight(1f).card(20.dp, 14.dp)) { Text("Offen", color = p.tx2, fontSize = 12.sp); Text(money(s.openAmount), color = p.tx, fontWeight = FontWeight.ExtraBold, fontSize = 17.sp); Text("${s.openCount} Rechnungen", color = p.tx3, fontSize = 11.sp) }
                        Column(Modifier.weight(1f).card(20.dp, 14.dp)) { Text("Überfällig", color = p.tx2, fontSize = 12.sp); Text(money(s.overdueAmount), color = if (s.overdueCount > 0) p.red else p.tx, fontWeight = FontWeight.ExtraBold, fontSize = 17.sp); Text("${s.overdueCount} Rechnungen", color = p.tx3, fontSize = 11.sp) }
                    }
                } }
                if (items.isEmpty()) item { EmptyView("Keine Rechnungen", "Passe Suche oder Filter an.", Icons.Rounded.Receipt) }
                items(items, key = { it.id }) { inv ->
                    Row(Modifier.fillMaxWidth().card(20.dp, 14.dp, onClick = { onInvoice(inv.id) }), verticalAlignment = Alignment.CenterVertically) {
                        Column(Modifier.weight(1f)) {
                            Text(inv.number, color = p.tx, fontWeight = FontWeight.Bold)
                            Text(inv.tenant ?: "–", color = p.tx2, fontSize = 13.sp, maxLines = 1)
                            Text("Fällig ${dateDe(inv.due)}", color = if (inv.status == "overdue") p.red else p.tx3, fontSize = 12.sp)
                        }
                        Column(horizontalAlignment = Alignment.End, verticalArrangement = Arrangement.spacedBy(6.dp)) { Text(money(inv.total), color = p.tx, fontWeight = FontWeight.ExtraBold); StatusPill(inv.status) }
                    }
                }
                if (hasNext) item { Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.Center) { GradientButton("Mehr laden", { page++ }, loading = loading) } }
            }
        }
    }
}

@Composable
fun InvoiceDetailScreen(id: Int, onBack: () -> Unit, onTenant: (Int) -> Unit) {
    val p = P.c
    val l = rememberLoader { Api.invoice(id) }
    Column(Modifier.fillMaxSize().statusBarsPadding()) {
        Row(Modifier.padding(8.dp, 6.dp), verticalAlignment = Alignment.CenterVertically) {
            IconButton(onBack) { Icon(Icons.AutoMirrored.Rounded.ArrowBack, null, tint = p.tx) }
            Text("Rechnung", style = MaterialTheme.typography.titleLarge, color = p.tx)
        }
        LoaderBox(l) { d ->
            LazyColumn(contentPadding = PaddingValues(16.dp, 4.dp, 16.dp, 60.dp), verticalArrangement = Arrangement.spacedBy(14.dp)) {
                item {
                    Column(Modifier.fillMaxWidth().card(28.dp, 22.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                        Text(d.row.number, color = p.tx2, fontWeight = FontWeight.SemiBold)
                        Spacer(Modifier.height(6.dp))
                        CountUp(d.row.total, ::money, style = MaterialTheme.typography.headlineLarge)
                        Spacer(Modifier.height(10.dp)); StatusPill(d.row.status)
                        d.row.daysOverdue?.takeIf { it > 0 }?.let { Text("$it Tage überfällig", color = p.red, modifier = Modifier.padding(top = 8.dp), fontWeight = FontWeight.SemiBold) }
                    }
                }
                item {
                    Column(Modifier.fillMaxWidth().card(24.dp, 18.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                        InfoRow("Praxis", d.row.tenant ?: "–"); InfoRow("E-Mail", d.tenantEmail ?: "–")
                        InfoRow("Ausgestellt", dateDe(d.row.issue)); InfoRow("Fällig", dateDe(d.row.due)); if (d.paidAt != null) InfoRow("Bezahlt am", dateDe(d.paidAt))
                        if (d.tenantId > 0) ActionButton("Praxis öffnen", p.accent2) { onTenant(d.tenantId) }
                    }
                }
                item {
                    Column(Modifier.fillMaxWidth().card(24.dp, 18.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                        Text("Positionen", style = MaterialTheme.typography.titleMedium, color = p.tx)
                        d.positions.forEach { pos ->
                            Row(Modifier.fillMaxWidth()) {
                                Column(Modifier.weight(1f)) { Text(pos.description, color = p.tx, fontWeight = FontWeight.Medium); Text("${pos.qty.let { if (it % 1.0 == 0.0) it.toInt().toString() else it.toString() }} × ${money(pos.unit)} · ${pos.tax.toInt()} % MwSt.", color = p.tx3, fontSize = 12.sp) }
                                Text(money(pos.total), color = p.tx, fontWeight = FontWeight.Bold)
                            }
                        }
                        Spacer(Modifier.height(4.dp))
                        InfoRow("Netto", money(d.net)); InfoRow("MwSt.", money(d.taxSum)); InfoRow("Gesamt", money(d.row.total))
                    }
                }
            }
        }
    }
}
