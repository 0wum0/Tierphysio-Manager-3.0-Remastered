package de.therapano.admin.ui

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Lock
import androidx.compose.material.icons.rounded.Mail
import androidx.compose.material.icons.rounded.Visibility
import androidx.compose.material.icons.rounded.VisibilityOff
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.OutlinedTextFieldDefaults
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import de.therapano.admin.R
import de.therapano.admin.data.Api
import de.therapano.admin.data.ApiException
import de.therapano.admin.data.Store
import kotlinx.coroutines.launch

@Composable
fun LoginScreen(onLoggedIn: () -> Unit) {
    val p = P.c
    var email by remember { mutableStateOf("") }
    var pw by remember { mutableStateOf("") }
    var show by remember { mutableStateOf(false) }
    var busy by remember { mutableStateOf(false) }
    var err by remember { mutableStateOf<String?>(null) }
    val scope = rememberCoroutineScope()

    fun submit() {
        if (busy) return
        if (email.isBlank() || pw.isBlank()) { err = "Bitte E-Mail und Passwort eingeben."; return }
        busy = true; err = null
        scope.launch {
            try {
                val j = Api.login(email.trim(), pw)
                Store.token = j.getString("token")
                val a = j.getJSONObject("admin"); Store.adminName = a.optString("name"); Store.adminEmail = a.optString("email"); Store.adminRole = a.optString("role")
                onLoggedIn()
            } catch (e: ApiException) { err = e.message } catch (e: Exception) { err = "Anmeldung fehlgeschlagen." }
            busy = false
        }
    }

    Box(Modifier.fillMaxSize().background(p.bg)) {
        Box(Modifier.fillMaxSize().background(Brush.radialGradient(listOf(p.accent2.copy(alpha = .30f), Color.Transparent), center = androidx.compose.ui.geometry.Offset(150f, 100f), radius = 900f)))
        Box(Modifier.fillMaxSize().background(Brush.radialGradient(listOf(p.teal.copy(alpha = .20f), Color.Transparent), center = androidx.compose.ui.geometry.Offset(1100f, 1900f), radius = 900f)))
        Column(Modifier.fillMaxSize().statusBarsPadding().navigationBarsPadding().imePadding().verticalScroll(rememberScrollState()).padding(28.dp),
            horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.Center) {
            Box(Modifier.size(84.dp).clip(RoundedCornerShape(26.dp)).background(p.brand), contentAlignment = Alignment.Center) {
                Icon(painterResource(R.drawable.ic_paw_mono), null, tint = Color(0xFF06101F), modifier = Modifier.size(48.dp))
            }
            Spacer(Modifier.height(22.dp))
            Text("TheraPano", style = MaterialTheme.typography.headlineLarge, color = p.tx)
            Text("Admin", style = MaterialTheme.typography.headlineLarge, color = p.accent)
            Spacer(Modifier.height(6.dp))
            Text("Die Verwaltung deiner Plattform – immer dabei.", color = p.tx2, textAlign = TextAlign.Center)
            Spacer(Modifier.height(32.dp))
            Column(Modifier.fillMaxWidth().card(28.dp, 22.dp), verticalArrangement = Arrangement.spacedBy(14.dp)) {
                val fieldColors = OutlinedTextFieldDefaults.colors(focusedBorderColor = p.accent2, unfocusedBorderColor = p.line, focusedTextColor = p.tx, unfocusedTextColor = p.tx,
                    cursorColor = p.accent2, focusedLabelColor = p.accent2, unfocusedLabelColor = p.tx2, focusedContainerColor = p.surface, unfocusedContainerColor = p.surface)
                OutlinedTextField(email, { email = it }, Modifier.fillMaxWidth(), label = { Text("E-Mail-Adresse") }, singleLine = true, shape = RoundedCornerShape(16.dp),
                    leadingIcon = { Icon(Icons.Rounded.Mail, null, tint = p.tx3) }, colors = fieldColors,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Email, autoCorrectEnabled = false))
                OutlinedTextField(pw, { pw = it }, Modifier.fillMaxWidth(), label = { Text("Passwort") }, singleLine = true, shape = RoundedCornerShape(16.dp),
                    leadingIcon = { Icon(Icons.Rounded.Lock, null, tint = p.tx3) }, colors = fieldColors,
                    trailingIcon = { IconButton({ show = !show }) { Icon(if (show) Icons.Rounded.VisibilityOff else Icons.Rounded.Visibility, null, tint = p.tx3) } },
                    visualTransformation = if (show) VisualTransformation.None else PasswordVisualTransformation(),
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password), keyboardActions = androidx.compose.foundation.text.KeyboardActions(onDone = { submit() }))
                AnimatedVisibility(err != null) {
                    Text(err ?: "", color = p.red, style = MaterialTheme.typography.bodyMedium, modifier = Modifier.fillMaxWidth().clip(RoundedCornerShape(12.dp)).background(p.red.copy(alpha = .12f)).padding(12.dp))
                }
                GradientButton("Anmelden", { submit() }, Modifier.fillMaxWidth(), loading = busy)
            }
            Spacer(Modifier.height(20.dp))
            Text("Verschlüsselte Verbindung · nur für Administratoren", color = p.tx3, style = MaterialTheme.typography.bodySmall, textAlign = TextAlign.Center)
        }
    }
}
