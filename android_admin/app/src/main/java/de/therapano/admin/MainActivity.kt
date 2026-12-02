package de.therapano.admin

import android.Manifest
import android.os.Build
import android.os.Bundle
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.biometric.BiometricManager
import androidx.biometric.BiometricPrompt
import androidx.compose.animation.AnimatedContent
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInHorizontally
import androidx.compose.animation.slideOutHorizontally
import androidx.compose.animation.togetherWith
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ReceiptLong
import androidx.compose.material.icons.rounded.Business
import androidx.compose.material.icons.rounded.Forum
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.MoreHoriz
import androidx.compose.material.icons.rounded.SpaceDashboard
import androidx.compose.material3.Icon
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
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.compose.foundation.layout.Spacer
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.core.content.ContextCompat
import androidx.core.splashscreen.SplashScreen.Companion.installSplashScreen
import androidx.lifecycle.lifecycleScope
import de.therapano.admin.data.Api
import de.therapano.admin.data.Store
import de.therapano.admin.ui.*
import kotlinx.coroutines.launch

sealed interface Route {
    data class Tab(val id: String) : Route
    data class TenantsFiltered(val status: String) : Route
    data class TenantDetail(val id: Int) : Route
    data class Chat(val id: Int) : Route
    data class InvoiceDetail(val id: Int) : Route
    data object Plans : Route
    data object Activity : Route
    data object Settings : Route
    data class Web(val path: String) : Route
}

class MainActivity : AppCompatActivity() {
    private var openSupport by mutableStateOf(false)

    private fun canUseLock() = BiometricManager.from(this).canAuthenticate(
        BiometricManager.Authenticators.BIOMETRIC_WEAK or BiometricManager.Authenticators.DEVICE_CREDENTIAL) == BiometricManager.BIOMETRIC_SUCCESS

    private fun authenticate(onOk: () -> Unit) {
        val prompt = BiometricPrompt(this, ContextCompat.getMainExecutor(this), object : BiometricPrompt.AuthenticationCallback() {
            override fun onAuthenticationSucceeded(result: BiometricPrompt.AuthenticationResult) { onOk() }
        })
        prompt.authenticate(BiometricPrompt.PromptInfo.Builder().setTitle("TheraPano Admin entsperren")
            .setAllowedAuthenticators(BiometricManager.Authenticators.BIOMETRIC_WEAK or BiometricManager.Authenticators.DEVICE_CREDENTIAL).build())
    }

    override fun onNewIntent(intent: android.content.Intent) { super.onNewIntent(intent); if (intent.getStringExtra("open") == "support") openSupport = true }

    override fun onCreate(savedInstanceState: Bundle?) {
        installSplashScreen() // wechselt von Theme.SplashScreen zum AppCompat-Theme (sonst Absturz beim Start)
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        if (intent?.getStringExtra("open") == "support") openSupport = true
        val askNotif = registerForActivityResult(ActivityResultContracts.RequestPermission()) { }
        setContent {
            AdminTheme {
                val p = P.c
                var loggedIn by remember { mutableStateOf(Store.token != null) }
                var locked by remember { mutableStateOf(Store.token != null && Store.biometricLock && canUseLock()) }
                LaunchedEffect(locked) { if (locked) authenticate { locked = false } }
                LaunchedEffect(loggedIn) {
                    if (loggedIn) {
                        if (Build.VERSION.SDK_INT >= 33) askNotif.launch(Manifest.permission.POST_NOTIFICATIONS)
                        if (Store.notifications) SupportPoller.schedule(applicationContext)
                    }
                }
                Api.onUnauthorized = { Store.clearSession(); SupportPoller.cancel(applicationContext); loggedIn = false }
                Box(Modifier.fillMaxSize().background(p.bg)) {
                    when {
                        !loggedIn -> LoginScreen { loggedIn = true; locked = false }
                        locked -> Box(Modifier.fillMaxSize().clickable { authenticate { locked = false } }, contentAlignment = Alignment.Center) {
                            Column(horizontalAlignment = Alignment.CenterHorizontally) {
                                Icon(Icons.Rounded.Lock, null, tint = p.accent, modifier = Modifier.size(56.dp)); Spacer(Modifier.size(12.dp))
                                Text("Gesperrt – tippen zum Entsperren", color = p.tx2)
                            }
                        }
                        else -> Shell(openSupport, { openSupport = false },
                            onLogout = { lifecycleScopeLogout { loggedIn = false } }, biometricAvailable = canUseLock(),
                            onNotifyChanged = { if (it) SupportPoller.schedule(applicationContext) else SupportPoller.cancel(applicationContext) })
                    }
                }
            }
        }
    }

    private fun lifecycleScopeLogout(done: () -> Unit) {
        lifecycleScope.launch { Api.logout(); Store.clearSession(); SupportPoller.cancel(applicationContext); done() }
    }
}

private data class TabDef(val id: String, val label: String, val icon: ImageVector)

@Composable
private fun Shell(openSupport: Boolean, consumeSupport: () -> Unit, onLogout: () -> Unit, biometricAvailable: Boolean, onNotifyChanged: (Boolean) -> Unit) {
    val p = P.c
    val stack = remember { mutableStateListOf<Route>(Route.Tab("home")) }
    val current = stack.last()
    LaunchedEffect(openSupport) { if (openSupport) { stack.clear(); stack.add(Route.Tab("support")); consumeSupport() } }
    fun push(r: Route) { stack.add(r) }
    fun back() { if (stack.size > 1) stack.removeAt(stack.lastIndex) }
    fun tab(id: String) { stack.clear(); stack.add(Route.Tab(id)) }
    androidx.activity.compose.BackHandler(enabled = stack.size > 1 || (current as? Route.Tab)?.id != "home") { if (stack.size > 1) back() else tab("home") }

    val tabs = listOf(TabDef("home", "Übersicht", Icons.Rounded.SpaceDashboard), TabDef("tenants", "Praxen", Icons.Rounded.Business),
        TabDef("support", "Support", Icons.Rounded.Forum), TabDef("invoices", "Rechnungen", Icons.AutoMirrored.Rounded.ReceiptLong), TabDef("more", "Mehr", Icons.Rounded.MoreHoriz))

    Box(Modifier.fillMaxSize()) {
        AnimatedContent(current, transitionSpec = {
            val deeper = stack.size > 1
            (if (deeper) slideInHorizontally { it / 6 } + fadeIn() else fadeIn()) togetherWith (if (deeper) fadeOut() else fadeOut())
        }, label = "route") { r ->
            Box(Modifier.fillMaxSize()) {
                when (r) {
                    is Route.Tab -> when (r.id) {
                        "home" -> DashboardScreen(onTenant = { push(Route.TenantDetail(it)) }, onTenants = { push(Route.TenantsFiltered(it)) }, onSupport = { tab("support") }, onSettings = { push(Route.Settings) })
                        "tenants" -> TenantsScreen("") { push(Route.TenantDetail(it)) }
                        "support" -> SupportScreen { push(Route.Chat(it)) }
                        "invoices" -> InvoicesScreen { push(Route.InvoiceDetail(it)) }
                        else -> MoreScreen({ push(Route.Plans) }, { push(Route.Activity) }, { push(Route.Settings) }, { push(Route.Web(it)) }, onLogout)
                    }
                    is Route.TenantsFiltered -> Column { Box(Modifier.weight(1f)) { TenantsScreen(r.status) { push(Route.TenantDetail(it)) } } }
                    is Route.TenantDetail -> TenantDetailScreen(r.id, ::back, { push(Route.InvoiceDetail(it)) }, { push(Route.Chat(it)) }, { push(Route.Web(it)) })
                    is Route.Chat -> ChatScreen(r.id, ::back) { push(Route.TenantDetail(it)) }
                    is Route.InvoiceDetail -> InvoiceDetailScreen(r.id, ::back) { push(Route.TenantDetail(it)) }
                    Route.Plans -> PlansScreen(::back)
                    Route.Activity -> ActivityScreen(::back)
                    Route.Settings -> SettingsScreen(biometricAvailable, ::back, onNotifyChanged)
                    is Route.Web -> WebScreen(r.path, ::back)
                }
            }
        }
        // schwebende Navigationsleiste nur auf Hauptseiten
        if (current is Route.Tab) {
            val active = current.id
            Row(Modifier.align(Alignment.BottomCenter).navigationBarsPadding().padding(16.dp, 0.dp, 16.dp, 12.dp).fillMaxWidth()
                .shadow(18.dp, RoundedCornerShape(28.dp), ambientColor = p.accent2, spotColor = p.accent2).clip(RoundedCornerShape(28.dp))
                .background(p.surface).border(1.dp, p.line, RoundedCornerShape(28.dp)).padding(6.dp),
                horizontalArrangement = androidx.compose.foundation.layout.Arrangement.SpaceEvenly) {
                tabs.forEach { t ->
                    val on = t.id == active
                    Column(Modifier.weight(1f).clip(RoundedCornerShape(22.dp)).background(if (on) p.accent2.copy(alpha = .18f) else Color.Transparent)
                        .clickable { tab(t.id) }.padding(vertical = 8.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                        Icon(t.icon, null, tint = if (on) p.accent else p.tx3, modifier = Modifier.size(24.dp))
                        Text(t.label, color = if (on) p.accent else p.tx3, fontSize = 10.sp, fontWeight = if (on) FontWeight.Bold else FontWeight.Medium, maxLines = 1)
                    }
                }
            }
        }
    }
}
