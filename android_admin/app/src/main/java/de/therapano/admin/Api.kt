package de.therapano.admin

import android.webkit.CookieManager
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL

/** Kleiner Client für die JSON-Endpunkte der SaaS-Verwaltung; nutzt die Anmelde-Cookies der WebView. */
object Api {
    data class Waiting(val count: Int, val newest: String?, val newestTenant: String?)

    /** @return null bei Netzwerkfehler oder wenn nicht angemeldet */
    fun fetchWaiting(): Waiting? = try {
        val url = URL(BuildConfig.ADMIN_BASE_URL + "/api/admin/support/threads")
        val c = url.openConnection() as HttpURLConnection
        c.connectTimeout = 8000; c.readTimeout = 10000
        c.setRequestProperty("Accept", "application/json")
        c.setRequestProperty("X-Requested-With", "XMLHttpRequest")
        c.setRequestProperty("User-Agent", "TheraPanoAdminApp/" + BuildConfig.VERSION_NAME)
        CookieManager.getInstance().getCookie(BuildConfig.ADMIN_BASE_URL)?.let { c.setRequestProperty("Cookie", it) }
        if (c.responseCode != 200) null else {
            val j = JSONObject(c.inputStream.bufferedReader().readText())
            if (!j.optBoolean("success", false)) null else {
                val items = j.optJSONArray("items")
                var first: String? = null; var tenant: String? = null
                if (items != null) for (i in 0 until items.length()) {
                    val it = items.getJSONObject(i)
                    if (it.optBoolean("needs_reply")) { first = it.optString("preview"); tenant = it.optString("tenant"); break }
                }
                Waiting(j.optInt("waiting", 0), first, tenant)
            }
        }
    } catch (e: Exception) { null }
}
