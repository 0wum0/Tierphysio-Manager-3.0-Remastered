package de.therapano.admin.ui

import android.annotation.SuppressLint
import android.webkit.CookieManager
import android.webkit.WebResourceRequest
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.compose.foundation.clickable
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
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ArrowBack
import androidx.compose.material.icons.automirrored.rounded.ArrowForwardIos
import androidx.compose.material.icons.automirrored.rounded.Logout
import androidx.compose.material.icons.automirrored.rounded.ReceiptLong
import androidx.compose.material.icons.rounded.Dashboard
import androidx.compose.material.icons.rounded.History
import androidx.compose.material.icons.rounded.Language
import androidx.compose.material.icons.rounded.Layers
import androidx.compose.material.icons.rounded.Settings
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Switch
import androidx.compose.material3.SwitchDefaults
import androidx.compose.material3.Text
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
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.ui.viewinterop.AndroidView
import de.therapano.admin.BuildConfig
import de.therapano.admin.data.Activity
import de.therapano.admin.data.Api
import de.therapano.admin.data.ApiException
import de.therapano.admin.data.Store
import de.therapano.admin.data.dateDe
import de.therapano.admin.data.money
import kotlinx.coroutines.launch

@Composable
private fun MenuRow(icon: ImageVector, title: String, sub: String, onClick: () -> Unit) {
    val p = P.c
    Row(Modifier.fillMaxWidth().card(20.dp, 14.dp, onClick = onClick), verticalAlignment = Alignment.CenterVertically) {
        IconChip(icon, p.accent); Column(Modifier.weight(1f).padding(horizontal = 14.dp)) { Text(title, color = p.tx, fontWeight = FontWeight.Bold); Text(sub, color = p.tx2, fontSize = 13.sp) }
        Icon(Icons.AutoMirrored.Rounded.ArrowForwardIos, null, tint = p.tx3, modifier = Modifier.padding(4.dp))
    }
}

@Composable
fun MoreScreen(onPlans: () -> Unit, onActivity: () -> Unit, onSettings: () -> Unit, onWeb: (String) -> Unit, onLogout: () -> Unit) {
    val p = P.c
    Column(Modifier.fillMaxSize().statusBarsPadding(), verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Column(Modifier.padding(16.dp, 12.dp, 16.dp, 4.dp)) {
            Text("Mehr", style = MaterialTheme.typography.headlineMedium, color = p.tx)
        }
        Row(Modifier.padding(horizontal = 16.dp).fillMaxWidth().card(24.dp, 16.dp), verticalAlignment = Alignment.CenterVertically) {
            Avatar(Store.adminName.ifBlank { "A" }, 52.dp)
            Column(Modifier.padding(start = 14.dp)) { Text(Store.adminName.ifBlank { "Administrator" }, color = p.tx, fontWeight = FontWeight.Bold, fontSize = 17.sp); Text(Store.adminEmail, color = p.tx2, fontSize = 13.sp); Text(Store.adminRole, color = p.accent, fontSize = 12.sp, fontWeight = FontWeight.SemiBold) }
        }
        Column(Modifier.padding(horizontal = 16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            MenuRow(Icons.Rounded.Layers, "Pläne & Preise", "Tarife und Abonnenten", onPlans)
            MenuRow(Icons.Rounded.History, "Aktivitätsprotokoll", "Wer hat was geändert", onActivity)
            MenuRow(Icons.Rounded.Language, "Weitere Werkzeuge (Web)", "E-Mail-Vorlagen, Einstellungen, Admins …", { onWeb("/admin") })
            MenuRow(Icons.Rounded.Settings, "App-Einstellungen", "Sperre, Benachrichtigungen", onSettings)
            MenuRow(Icons.AutoMirrored.Rounded.Logout, "Abmelden", "Dieses Gerät abmelden", onLogout)
            Text("Version ${BuildConfig.VERSION_NAME}", color = p.tx3, fontSize = 12.sp, modifier = Modifier.padding(8.dp))
        }
    }
}

@Composable
fun PlansScreen(onBack: () -> Unit) {
    val p = P.c; val l = rememberLoader { Api.plans() }
    Column(Modifier.fillMaxSize().statusBarsPadding()) {
        Row(Modifier.padding(8.dp, 6.dp), verticalAlignment = Alignment.CenterVertically) { IconButton(onBack) { Icon(Icons.AutoMirrored.Rounded.ArrowBack, null, tint = p.tx) }; Text("Pläne & Preise", style = MaterialTheme.typography.titleLarge, color = p.tx) }
        LoaderBox(l) { items ->
            LazyColumn(contentPadding = PaddingValues(16.dp, 4.dp, 16.dp, 60.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                items(items, key = { it.id }) { pl ->
                    Column(Modifier.fillMaxWidth().card(24.dp, 18.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                        Row(verticalAlignment = Alignment.CenterVertically) { Text(pl.name, color = p.tx, style = MaterialTheme.typography.titleLarge, modifier = Modifier.weight(1f)); StatusPill(if (pl.active) "active" else "paused", if (pl.active) "Aktiv" else "Inaktiv") }
                        Text(listOfNotNull(pl.priceMonth?.let { money(it) + " / Monat" }, pl.priceYear?.let { money(it) + " / Jahr" }).joinToString("  ·  ").ifBlank { "Kostenlos" }, color = p.accent, fontWeight = FontWeight.Bold)
                        Text("${pl.subscribers} Abonnenten · " + (pl.maxUsers?.let { if (it < 0) "unbegrenzt Benutzer" else "bis $it Benutzer" } ?: "–"), color = p.tx2, fontSize = 13.sp)
                    }
                }
            }
        }
    }
}

@Composable
fun ActivityScreen(onBack: () -> Unit) {
    val p = P.c
    var page by remember { mutableStateOf(1) }
    val items = remember { mutableStateListOf<Activity>() }
    var hasNext by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    var loading by remember { mutableStateOf(true) }
    var tick by remember { mutableStateOf(0) }
    LaunchedEffect(page, tick) {
        loading = true; error = null
        try { val (a, n) = Api.activity(page); if (page == 1) items.clear(); items.addAll(a); hasNext = n }
        catch (e: ApiException) { error = e.message } catch (e: kotlinx.coroutines.CancellationException) { throw e } catch (e: Exception) { error = "Unerwartete Antwort." }
        loading = false
    }
    Column(Modifier.fillMaxSize().statusBarsPadding()) {
        Row(Modifier.padding(8.dp, 6.dp), verticalAlignment = Alignment.CenterVertically) { IconButton(onBack) { Icon(Icons.AutoMirrored.Rounded.ArrowBack, null, tint = p.tx) }; Text("Aktivität", style = MaterialTheme.typography.titleLarge, color = p.tx) }
        when {
            error != null && items.isEmpty() -> ErrorView(error!!) { page = 1; tick++ }
            loading && items.isEmpty() -> LoadingList()
            else -> LazyColumn(contentPadding = PaddingValues(16.dp, 4.dp, 16.dp, 60.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                items(items, key = { it.id }) { a ->
                    Column(Modifier.fillMaxWidth().card(18.dp, 14.dp), verticalArrangement = Arrangement.spacedBy(2.dp)) {
                        Text(a.action, color = p.tx, fontWeight = FontWeight.Bold)
                        Text(listOfNotNull(a.actor.ifBlank { null }, a.subject).joinToString(" · "), color = p.tx2, fontSize = 13.sp)
                        a.detail?.let { Text(it, color = p.tx3, fontSize = 12.sp) }
                        Text(dateDe(a.at), color = p.tx3, fontSize = 11.sp)
                    }
                }
                if (hasNext) item { Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.Center) { GradientButton("Mehr laden", { page++ }, loading = loading) } }
            }
        }
    }
}

@Composable
fun SettingsScreen(biometricAvailable: Boolean, onBack: () -> Unit, onNotifyChanged: (Boolean) -> Unit) {
    val p = P.c
    var lock by remember { mutableStateOf(Store.biometricLock) }
    var notify by remember { mutableStateOf(Store.notifications) }
    val colors = SwitchDefaults.colors(checkedTrackColor = p.accent2, checkedThumbColor = Color_White)
    Column(Modifier.fillMaxSize().statusBarsPadding()) {
        Row(Modifier.padding(8.dp, 6.dp), verticalAlignment = Alignment.CenterVertically) { IconButton(onBack) { Icon(Icons.AutoMirrored.Rounded.ArrowBack, null, tint = p.tx) }; Text("Einstellungen", style = MaterialTheme.typography.titleLarge, color = p.tx) }
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            Row(Modifier.fillMaxWidth().card(20.dp, 16.dp), verticalAlignment = Alignment.CenterVertically) {
                Column(Modifier.weight(1f)) { Text("Support-Benachrichtigungen", color = p.tx, fontWeight = FontWeight.Bold); Text("Meldung bei neuen Nachrichten aus dem Support-Chat (Prüfung alle ~15 Min.)", color = p.tx2, fontSize = 13.sp) }
                Switch(notify, { notify = it; Store.notifications = it; onNotifyChanged(it) }, colors = colors)
            }
            Row(Modifier.fillMaxWidth().card(20.dp, 16.dp), verticalAlignment = Alignment.CenterVertically) {
                Column(Modifier.weight(1f)) { Text("App-Sperre", color = p.tx, fontWeight = FontWeight.Bold); Text(if (biometricAvailable) "Fingerabdruck / Gesichts- oder Geräte-PIN beim Öffnen verlangen" else "Auf diesem Gerät ist keine Bildschirmsperre eingerichtet", color = p.tx2, fontSize = 13.sp) }
                Switch(lock && biometricAvailable, { lock = it; Store.biometricLock = it }, enabled = biometricAvailable, colors = colors)
            }
        }
    }
}

private val Color_White = androidx.compose.ui.graphics.Color.White

/** Eingebettete Weboberfläche für Werkzeuge ohne native Ansicht (z. B. E-Mail-Vorlagen). */
@SuppressLint("SetJavaScriptEnabled")
@Composable
fun WebScreen(path: String, onBack: () -> Unit) {
    val p = P.c
    var title by remember { mutableStateOf("Web") }
    Column(Modifier.fillMaxSize().statusBarsPadding()) {
        Row(Modifier.padding(8.dp, 6.dp), verticalAlignment = Alignment.CenterVertically) { IconButton(onBack) { Icon(Icons.AutoMirrored.Rounded.ArrowBack, null, tint = p.tx) }; Text(title, style = MaterialTheme.typography.titleLarge, color = p.tx) }
        AndroidView(modifier = Modifier.fillMaxSize(), factory = { c ->
            WebView(c).apply {
                settings.javaScriptEnabled = true; settings.domStorageEnabled = true
                settings.userAgentString = settings.userAgentString + " TheraPanoAdminApp/" + BuildConfig.VERSION_NAME
                CookieManager.getInstance().setAcceptCookie(true)
                webViewClient = object : WebViewClient() {
                    override fun shouldOverrideUrlLoading(v: WebView, r: WebResourceRequest): Boolean = !r.url.toString().startsWith(Api.base)
                    override fun onPageFinished(v: WebView, url: String?) { title = v.title?.takeIf { it.isNotBlank() } ?: "Web" }
                }
                val h = mapOf("X-Admin-Token" to (Store.token ?: ""))
                loadUrl(Api.base + "/api/admin/v1/web-session?to=" + java.net.URLEncoder.encode(path, "UTF-8"), h)
            }
        })
    }
}
