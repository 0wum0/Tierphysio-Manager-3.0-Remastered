package de.therapano.admin.ui

import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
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
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.statusBarsPadding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.rounded.ArrowBack
import androidx.compose.material.icons.automirrored.rounded.Send
import androidx.compose.material.icons.rounded.AttachFile
import androidx.compose.material.icons.rounded.Close
import androidx.compose.material.icons.rounded.Description
import androidx.compose.material.icons.rounded.Forum
import androidx.compose.material.icons.rounded.MoreVert
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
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
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import coil.compose.AsyncImage
import coil.request.ImageRequest
import de.therapano.admin.data.Api
import de.therapano.admin.data.ApiException
import de.therapano.admin.data.Attachment
import de.therapano.admin.data.Msg
import de.therapano.admin.data.sizeDe
import de.therapano.admin.data.statusDe
import de.therapano.admin.data.timeDe
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import java.io.File

@Composable
fun SupportScreen(onThread: (Int) -> Unit) {
    val p = P.c
    val l = rememberLoader { Api.threads() }
    LaunchedEffect(Unit) { while (isActive) { delay(20_000); l.reload() } }
    Column(Modifier.fillMaxSize().statusBarsPadding()) {
        Column(Modifier.padding(16.dp, 12.dp, 16.dp, 10.dp)) {
            Text("Support", style = MaterialTheme.typography.headlineMedium, color = p.tx)
            val w = (l.state as? UiState.Data)?.v?.waiting ?: 0
            Text(if (w > 0) "$w ${if (w == 1) "Anfrage wartet" else "Anfragen warten"} auf Antwort" else "Alles beantwortet", color = if (w > 0) p.amber else p.tx2, fontWeight = FontWeight.Medium)
        }
        LoaderBox(l) { d ->
            if (d.items.isEmpty()) EmptyView("Noch keine Anfragen", "Nachrichten aus den Praxen erscheinen hier.", Icons.Rounded.Forum)
            else LazyColumn(contentPadding = PaddingValues(16.dp, 4.dp, 16.dp, 120.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                items(d.items, key = { it.id }) { t ->
                    Row(Modifier.fillMaxWidth().card(22.dp, 14.dp, onClick = { onThread(t.id) }), verticalAlignment = Alignment.CenterVertically) {
                        Box { Avatar(t.tenant, 48.dp, statusColor(p, t.tenantStatus)); if (t.needsReply) Box(Modifier.align(Alignment.TopEnd).size(14.dp).clip(CircleShape).background(p.amber)) }
                        Column(Modifier.weight(1f).padding(horizontal = 12.dp)) {
                            Text(t.tenant, color = p.tx, fontWeight = FontWeight.Bold, maxLines = 1, overflow = TextOverflow.Ellipsis)
                            Text(t.subject, color = p.tx2, fontSize = 13.sp, maxLines = 1, overflow = TextOverflow.Ellipsis)
                            Text(t.preview, color = p.tx3, fontSize = 13.sp, maxLines = 1, overflow = TextOverflow.Ellipsis)
                        }
                        Column(horizontalAlignment = Alignment.End, verticalArrangement = Arrangement.spacedBy(6.dp)) {
                            Text(t.lastAt, color = p.tx3, fontSize = 11.sp); StatusPill(t.status)
                        }
                    }
                }
            }
        }
    }
}

@Composable
fun ChatScreen(id: Int, onBack: () -> Unit, onTenant: (Int) -> Unit) {
    val p = P.c; val ctx = LocalContext.current; val scope = rememberCoroutineScope()
    var data by remember { mutableStateOf<Pair<de.therapano.admin.data.Thread, List<Msg>>?>(null) }
    var error by remember { mutableStateOf<String?>(null) }
    var text by remember { mutableStateOf("") }
    var picked by remember { mutableStateOf<Triple<File, String, String>?>(null) }
    var sending by remember { mutableStateOf(false) }
    var menu by remember { mutableStateOf(false) }
    var tick by remember { mutableStateOf(0) }
    val list = rememberLazyListState()

    LaunchedEffect(id, tick) {
        while (isActive) {
            try { val prev = data?.second?.size; data = Api.thread(id); error = null; if (prev == null || prev != data!!.second.size) list.animateScrollToItem(maxOf(0, data!!.second.size - 1)) }
            catch (e: kotlinx.coroutines.CancellationException) { throw e }
            catch (e: ApiException) { if (data == null) error = e.message }
            catch (e: Exception) { if (data == null) error = "Unerwartete Antwort." }
            delay(8_000)
        }
    }
    val pick = rememberLauncherForActivityResult(ActivityResultContracts.GetContent()) { uri: Uri? -> uri?.let { picked = copyUriToCache(ctx, it) } }
    fun send() {
        if (sending || (text.isBlank() && picked == null)) return
        sending = true
        scope.launch {
            try { Api.reply(id, text.trim(), picked?.first, picked?.third, picked?.second); text = ""; picked = null; tick++ }
            catch (e: ApiException) { error = e.message }
            sending = false
        }
    }

    Column(Modifier.fillMaxSize().statusBarsPadding().navigationBarsPadding().imePadding()) {
        val th = data?.first
        Row(Modifier.fillMaxWidth().background(p.surface).padding(4.dp, 8.dp, 4.dp, 8.dp), verticalAlignment = Alignment.CenterVertically) {
            IconButton(onBack) { Icon(Icons.AutoMirrored.Rounded.ArrowBack, null, tint = p.tx) }
            Row(Modifier.weight(1f).clickable(enabled = th?.tenantId != null) { th?.tenantId?.let(onTenant) }, verticalAlignment = Alignment.CenterVertically) {
                Avatar(th?.tenant ?: "?", 40.dp, statusColor(p, th?.tenantStatus ?: ""))
                Column(Modifier.padding(start = 10.dp)) {
                    Text(th?.tenant ?: "Lade …", color = p.tx, fontWeight = FontWeight.Bold, maxLines = 1, overflow = TextOverflow.Ellipsis)
                    Text(th?.subject ?: "", color = p.tx2, fontSize = 12.sp, maxLines = 1, overflow = TextOverflow.Ellipsis)
                }
            }
            if (th != null) Box {
                IconButton({ menu = true }) { Icon(Icons.Rounded.MoreVert, null, tint = p.tx) }
                DropdownMenu(menu, { menu = false }, containerColor = p.surface) {
                    listOf("open" to "Offen", "in_progress" to "In Bearbeitung", "resolved" to "Erledigt", "closed" to "Geschlossen").forEach { (k, v) ->
                        DropdownMenuItem(text = { Text(v + if (th.status == k) "  ✓" else "", color = p.tx) }, onClick = {
                            menu = false
                            scope.launch { try { Api.setThreadStatus(id, k); tick++ } catch (e: ApiException) { error = e.message } }
                        })
                    }
                }
            }
        }
        if (th != null) Row(Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 6.dp), horizontalArrangement = Arrangement.Center) { StatusPill(th.status) }
        Box(Modifier.weight(1f).fillMaxWidth()) {
            val msgs = data?.second
            when {
                msgs == null && error != null -> ErrorView(error!!) { error = null; tick++ }
                msgs == null -> LoadingList(4)
                else -> LazyColumn(state = list, contentPadding = PaddingValues(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) { items(msgs, key = { it.id }) { Bubble(it) } }
            }
        }
        if (error != null && data != null) Text(error!!, color = p.red, fontSize = 13.sp, modifier = Modifier.padding(horizontal = 16.dp, vertical = 4.dp))
        picked?.let { (_, name, _) ->
            Row(Modifier.fillMaxWidth().padding(12.dp, 4.dp).clip(RoundedCornerShape(14.dp)).background(p.card).padding(10.dp), verticalAlignment = Alignment.CenterVertically) {
                Icon(Icons.Rounded.Description, null, tint = p.accent); Text(name, color = p.tx, modifier = Modifier.weight(1f).padding(horizontal = 8.dp), maxLines = 1, overflow = TextOverflow.Ellipsis)
                IconButton({ picked = null }, Modifier.size(28.dp)) { Icon(Icons.Rounded.Close, null, tint = p.tx3) }
            }
        }
        Row(Modifier.fillMaxWidth().background(p.surface).padding(8.dp), verticalAlignment = Alignment.Bottom) {
            IconButton({ pick.launch("*/*") }) { Icon(Icons.Rounded.AttachFile, null, tint = p.tx2) }
            Box(Modifier.weight(1f).heightIn(min = 44.dp, max = 140.dp).clip(RoundedCornerShape(22.dp)).background(p.card).padding(horizontal = 16.dp, vertical = 11.dp), contentAlignment = Alignment.CenterStart) {
                if (text.isEmpty()) Text("Antwort schreiben …", color = p.tx3, fontSize = 15.sp)
                BasicTextField(text, { text = it }, textStyle = TextStyle(color = p.tx, fontSize = 15.sp), cursorBrush = SolidColor(p.accent2), modifier = Modifier.fillMaxWidth())
            }
            Spacer(Modifier.size(8.dp))
            Box(Modifier.size(44.dp).clip(CircleShape).background(p.brand).clickable { send() }, contentAlignment = Alignment.Center) {
                Icon(Icons.AutoMirrored.Rounded.Send, null, tint = Color(0xFF06101F), modifier = Modifier.size(22.dp))
            }
        }
    }
}

@Composable
private fun Bubble(m: Msg) {
    val p = P.c; val ctx = LocalContext.current; val scope = rememberCoroutineScope()
    val shape = RoundedCornerShape(18.dp, 18.dp, if (m.mine) 4.dp else 18.dp, if (m.mine) 18.dp else 4.dp)
    Row(Modifier.fillMaxWidth(), horizontalArrangement = if (m.mine) Arrangement.End else Arrangement.Start) {
        Column(Modifier.widthIn(max = 300.dp).clip(shape).background(if (m.mine) p.accent2.copy(alpha = if (p.dark) .30f else .16f) else p.card).padding(12.dp, 8.dp)) {
            if (!m.mine) Text(m.name, color = p.accent, fontSize = 12.sp, fontWeight = FontWeight.Bold)
            m.att?.let { a -> AttachmentView(a) { scope.launch { openRemoteFile(ctx, a.url, a.name)?.let { } } } }
            if (m.text.isNotBlank()) Text(m.text, color = p.tx, fontSize = 15.sp)
            Text(m.at.let { timeDe(it).ifBlank { it } } + if (m.mine && m.read == true) "  ✓✓" else "", color = p.tx3, fontSize = 11.sp, modifier = Modifier.align(Alignment.End))
        }
    }
}

@Composable
private fun AttachmentView(a: Attachment, onOpen: () -> Unit) {
    val p = P.c; val ctx = LocalContext.current
    if (a.image) {
        AsyncImage(ImageRequest.Builder(ctx).data(a.url).crossfade(true).build(), a.name, imageLoader = Img.loader(ctx), contentScale = ContentScale.Crop,
            modifier = Modifier.padding(vertical = 4.dp).fillMaxWidth().heightIn(max = 220.dp).clip(RoundedCornerShape(12.dp)).clickable(onClick = onOpen))
    } else {
        Row(Modifier.padding(vertical = 4.dp).clip(RoundedCornerShape(12.dp)).background(p.bg.copy(alpha = .4f)).clickable(onClick = onOpen).padding(10.dp), verticalAlignment = Alignment.CenterVertically) {
            Icon(Icons.Rounded.Description, null, tint = p.accent)
            Column(Modifier.padding(start = 8.dp)) { Text(a.name, color = p.tx, fontSize = 13.sp, maxLines = 1, overflow = TextOverflow.Ellipsis); Text((a.ext.uppercase() + " " + sizeDe(a.size)).trim(), color = p.tx3, fontSize = 11.sp) }
        }
    }
}
