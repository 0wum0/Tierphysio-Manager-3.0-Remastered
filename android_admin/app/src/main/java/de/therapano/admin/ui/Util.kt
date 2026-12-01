package de.therapano.admin.ui

import android.content.Context
import android.content.Intent
import android.net.Uri
import android.provider.OpenableColumns
import androidx.browser.customtabs.CustomTabsIntent
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.core.content.FileProvider
import coil.ImageLoader
import de.therapano.admin.data.Api
import de.therapano.admin.data.Attachment
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.Request
import java.io.File

class Loader<T>(val state: UiState<T>, val refreshing: Boolean, val reload: () -> Unit)

/** Lädt Daten (mit Fehlerzustand und Aktualisieren); `key` ändern löst neu laden aus. */
@Composable
fun <T> rememberLoader(key: Any? = null, load: suspend () -> T): Loader<T> {
    var tick by remember { mutableIntStateOf(0) }
    var state by remember { mutableStateOf<UiState<T>>(UiState.Loading) }
    var refreshing by remember { mutableStateOf(false) }
    LaunchedEffect(key, tick) {
        if (state is UiState.Data) refreshing = true
        try { state = UiState.Data(load()) }
        catch (e: CancellationException) { throw e }
        catch (e: Exception) { if (state !is UiState.Data) state = UiState.Error(e.message ?: "Unbekannter Fehler") }
        refreshing = false
    }
    return Loader(state, refreshing) { tick++ }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun <T> LoaderBox(l: Loader<T>, modifier: Modifier = Modifier, skeleton: @Composable () -> Unit = { LoadingList() }, content: @Composable (T) -> Unit) {
    PullToRefreshBox(isRefreshing = l.refreshing, onRefresh = l.reload, modifier = modifier.fillMaxSize()) {
        when (val s = l.state) {
            is UiState.Loading -> Box(Modifier.fillMaxSize()) { skeleton() }
            is UiState.Error -> ErrorView(s.msg, l.reload)
            is UiState.Data -> content(s.v)
        }
    }
}

object Img {
    @Volatile private var loader: ImageLoader? = null
    fun loader(ctx: Context): ImageLoader = loader ?: ImageLoader.Builder(ctx.applicationContext).okHttpClient(Api.fileClient).crossfade(220).build().also { loader = it }
}

fun openWeb(ctx: Context, url: String) {
    try { CustomTabsIntent.Builder().build().launchUrl(ctx, Uri.parse(url)) } catch (_: Exception) { ctx.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(url))) }
}

/** Datei (Dokument/PDF) mit Token laden und mit passender App öffnen. */
suspend fun openRemoteFile(ctx: Context, url: String, name: String): String? = withContext(Dispatchers.IO) {
    try {
        val dir = File(ctx.cacheDir, "dl").apply { mkdirs() }
        val f = File(dir, name.replace(Regex("[^A-Za-z0-9._-]"), "_").ifBlank { "datei" })
        Api.fileClient.newCall(Request.Builder().url(url).build()).execute().use { r ->
            if (!r.isSuccessful) return@withContext "Download fehlgeschlagen (${r.code})."
            f.outputStream().use { o -> r.body!!.byteStream().copyTo(o) }
        }
        val uri = FileProvider.getUriForFile(ctx, "${ctx.packageName}.files", f)
        val mime = android.webkit.MimeTypeMap.getSingleton().getMimeTypeFromExtension(f.extension.lowercase()) ?: "*/*"
        withContext(Dispatchers.Main) {
            try { ctx.startActivity(Intent(Intent.ACTION_VIEW).setDataAndType(uri, mime).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK)) }
            catch (e: Exception) { ctx.startActivity(Intent.createChooser(Intent(Intent.ACTION_SEND).setType(mime).putExtra(Intent.EXTRA_STREAM, uri).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION), "Öffnen mit").addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) }
        }
        null
    } catch (e: Exception) { "Datei konnte nicht geöffnet werden." }
}

fun copyUriToCache(ctx: Context, uri: Uri): Triple<File, String, String>? = try {
    var name = "datei"
    ctx.contentResolver.query(uri, null, null, null, null)?.use { c -> if (c.moveToFirst()) { val i = c.getColumnIndex(OpenableColumns.DISPLAY_NAME); if (i >= 0) name = c.getString(i) ?: name } }
    val out = File(ctx.cacheDir, "up_" + System.currentTimeMillis() + "_" + name.replace(Regex("[^A-Za-z0-9._-]"), "_"))
    ctx.contentResolver.openInputStream(uri)?.use { i -> out.outputStream().use { o -> i.copyTo(o) } }
    Triple(out, name, ctx.contentResolver.getType(uri) ?: "application/octet-stream")
} catch (e: Exception) { null }
