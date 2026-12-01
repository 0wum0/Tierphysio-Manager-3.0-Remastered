package de.therapano.admin.data

import de.therapano.admin.BuildConfig
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.FormBody
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody
import okhttp3.RequestBody.Companion.toRequestBody
import okhttp3.Response
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.util.concurrent.TimeUnit

class ApiException(val code: Int, override val message: String) : IOException(message)

object Api {
    val base: String = BuildConfig.ADMIN_BASE_URL

    /** Wird bei 401 aufgerufen (abgelaufener/ungültiger Token) → Abmeldung. */
    @Volatile var onUnauthorized: (() -> Unit)? = null

    val client: OkHttpClient = OkHttpClient.Builder()
        .connectTimeout(15, TimeUnit.SECONDS).readTimeout(40, TimeUnit.SECONDS).writeTimeout(60, TimeUnit.SECONDS)
        .followRedirects(false)
        .addInterceptor { chain ->
            val b = chain.request().newBuilder().header("Accept", "application/json").header("User-Agent", "TheraPanoAdminApp/" + BuildConfig.VERSION_NAME)
            Store.token?.let { b.header("X-Admin-Token", it).header("Authorization", "Bearer $it") }
            chain.proceed(b.build())
        }.build()

    /** Für Bilder/Dateien: folgt Weiterleitungen, sendet ebenfalls den Token. */
    val fileClient: OkHttpClient = client.newBuilder().followRedirects(true).build()

    fun abs(path: String) = if (path.startsWith("http")) path else base + path

    private fun parse(r: Response): JSONObject {
        val body = r.body?.string().orEmpty()
        if (r.code == 401) { onUnauthorized?.invoke(); throw ApiException(401, "Sitzung abgelaufen. Bitte erneut anmelden.") }
        val j = try { JSONObject(body) } catch (e: Exception) { null }
        if (r.code == 403) throw ApiException(403, j?.optString("message").takeUnless { it.isNullOrBlank() } ?: "Dafür fehlt die Berechtigung.")
        if (!r.isSuccessful || (j != null && j.has("success") && !j.optBoolean("success", true))) {
            throw ApiException(r.code, j?.optString("message").takeUnless { it.isNullOrBlank() } ?: "Fehler (${r.code})")
        }
        return j ?: throw ApiException(r.code, "Unerwartete Antwort vom Server.")
    }

    private suspend fun call(req: Request): JSONObject = withContext(Dispatchers.IO) {
        try { client.newCall(req).execute().use { parse(it) } }
        catch (e: ApiException) { throw e }
        catch (e: IOException) { throw ApiException(0, "Keine Verbindung zum Server.") }
    }

    suspend fun get(path: String): JSONObject = call(Request.Builder().url(abs(path)).get().build())

    suspend fun postForm(path: String, fields: Map<String, String>): JSONObject {
        val fb = FormBody.Builder(); fields.forEach { (k, v) -> fb.add(k, v) }
        return call(Request.Builder().url(abs(path)).post(fb.build()).build())
    }

    /** Admin-Aktionen der Weboberfläche antworten mit Weiterleitung (302) → gilt als Erfolg. */
    suspend fun action(path: String, fields: Map<String, String> = emptyMap()) = withContext(Dispatchers.IO) {
        val fb = FormBody.Builder(); fields.forEach { (k, v) -> fb.add(k, v) }
        try {
            client.newCall(Request.Builder().url(abs(path)).post(fb.build()).build()).execute().use { r ->
                when {
                    r.code == 401 -> { onUnauthorized?.invoke(); throw ApiException(401, "Sitzung abgelaufen.") }
                    r.code == 403 -> throw ApiException(403, "Dafür fehlt dir die Berechtigung.")
                    r.code in 200..399 -> Unit
                    else -> throw ApiException(r.code, "Aktion fehlgeschlagen (${r.code}).")
                }
            }
        } catch (e: ApiException) { throw e } catch (e: IOException) { throw ApiException(0, "Keine Verbindung zum Server.") }
    }

    suspend fun login(email: String, password: String): JSONObject = withContext(Dispatchers.IO) {
        val body = JSONObject().put("email", email).put("password", password)
            .put("device", android.os.Build.MANUFACTURER + " " + android.os.Build.MODEL).toString()
            .toRequestBody("application/json".toMediaType())
        try {
            client.newCall(Request.Builder().url(abs("/api/admin/v1/login")).post(body).build()).execute().use { r ->
                val j = try { JSONObject(r.body?.string().orEmpty()) } catch (e: Exception) { null }
                if (!r.isSuccessful || j?.optBoolean("success") != true) throw ApiException(r.code, j?.optString("message").takeUnless { it.isNullOrBlank() } ?: "Anmeldung fehlgeschlagen (${r.code}).")
                j
            }
        } catch (e: ApiException) { throw e } catch (e: IOException) { throw ApiException(0, "Keine Verbindung zum Server.") }
    }

    // ── Lesen ──────────────────────────────────────────────────────────────
    suspend fun dashboard(): Dashboard {
        val j = get("/api/admin/v1/dashboard"); val s = j.getJSONObject("stats")
        fun pts(k: String) = j.optJSONArray(k).mapObjects { Point(it.s("label"), it.d("value")) }
        return Dashboard(
            Stats(s.i("total"), s.i("active"), s.i("trial"), s.i("pending"), s.i("suspended"), s.i("cancelled"), s.i("paused"),
                s.d("mrr"), s.d("arr"), s.d("paid_this_month"), s.i("new_this_month"), s.i("churn_this_month"),
                s.i("trial_expiring_soon"), s.i("open_feedback"), s.i("unread_feedback"), s.i("active_subscriptions")),
            pts("revenue_chart"), pts("registrations_chart"), pts("plans"), pts("statuses"),
            j.optJSONArray("trials_expiring").mapObjects { (it.s("practice_name").ifBlank { it.s("owner_name") }) to it.i("days_left") },
            j.optJSONArray("recent_tenants").mapObjects(::tenantRow),
        )
    }

    fun tenantRow(o: JSONObject) = TenantRow(o.i("id"), o.s("practice_name"), o.s("owner_name"), o.s("email"), o.s("city"), o.s("status"),
        o.sn("plan_name"), o.sn("created_at"), o.sn("trial_ends_at"), o.sn("last_login_at"), o.b("is_founder"),
        if (o.isNull("grandfathered_price")) null else o.d("grandfathered_price"), o.sn("next_billing"))

    suspend fun tenants(q: String, status: String, page: Int): TenantList {
        val j = get("/api/admin/v1/tenants?page=$page&q=${enc(q)}&status=${enc(status)}")
        val c = j.optJSONObject("counts"); val counts = HashMap<String, Int>()
        c?.keys()?.forEach { counts[it] = c.optInt(it) }
        return TenantList(j.i("total"), j.b("has_next"), counts, j.optJSONArray("items").mapObjects(::tenantRow))
    }

    fun invoiceRow(o: JSONObject) = InvoiceRow(o.i("id"), o.s("number"), o.s("status"), o.d("total"), o.sn("issue_date"), o.sn("due_date"), o.sn("tenant"),
        if (o.isNull("days_overdue")) null else o.i("days_overdue"))

    suspend fun tenant(id: Int): TenantDetail {
        val j = get("/api/admin/v1/tenants/$id"); val t = j.getJSONObject("tenant"); val sub = j.optJSONObject("subscription")
        return TenantDetail(tenantRow(t), t.sn("phone"), t.s("address"), if (t.isNull("max_users")) null else t.i("max_users"), j.b("can_manage"),
            sub?.sn("status"), if (sub == null || sub.isNull("amount")) null else sub.d("amount"), sub?.sn("billing_cycle"), sub?.sn("next_billing"),
            j.optJSONArray("invoices").mapObjects(::invoiceRow),
            j.optJSONArray("feedback").mapObjects { Triple(it.i("id"), it.s("subject").ifBlank { "Anfrage #${it.i("id")}" }, it.s("status")) })
    }

    suspend fun invoices(status: String, search: String, page: Int): InvoiceList {
        val j = get("/api/admin/v1/invoices?page=$page&status=${enc(status)}&search=${enc(search)}"); val s = j.getJSONObject("stats")
        return InvoiceList(InvoiceStats(s.d("revenue_month"), s.d("revenue_year"), s.i("open_count"), s.d("open_amount"), s.i("overdue_count"), s.d("overdue_amount"), s.i("paid_count"), s.i("draft_count")),
            j.i("total"), j.b("has_next"), j.optJSONArray("items").mapObjects(::invoiceRow))
    }

    suspend fun invoice(id: Int): InvoiceDetail {
        val j = get("/api/admin/v1/invoices/$id"); val i = j.getJSONObject("invoice")
        return InvoiceDetail(invoiceRow(i).copy(tenant = i.sn("tenant")), i.d("total_net"), i.d("total_tax"), i.sn("paid_at"), i.i("tenant_id"), i.sn("tenant_email"),
            j.optJSONArray("positions").mapObjects { Position(it.s("description"), it.d("quantity"), it.d("unit_price"), it.d("tax_rate"), it.d("total")) })
    }

    suspend fun plans(): List<Plan> = get("/api/admin/v1/plans").optJSONArray("items").mapObjects {
        Plan(it.i("id"), it.s("name"), if (it.isNull("price_month")) null else it.d("price_month"), if (it.isNull("price_year")) null else it.d("price_year"),
            if (it.isNull("max_users")) null else it.i("max_users"), it.b("is_active"), it.i("subscribers"))
    }

    suspend fun activity(page: Int): Pair<List<Activity>, Boolean> {
        val j = get("/api/admin/v1/activity?page=$page")
        return j.optJSONArray("items").mapObjects { Activity(it.i("id"), it.s("action"), it.s("actor"), it.sn("subject"), it.sn("detail"), it.sn("created_at")) } to j.b("has_next")
    }

    // ── Support-Chat (vorhandene Admin-Endpunkte, Token-fähig) ─────────────
    suspend fun threads(): ThreadList {
        val j = get("/api/admin/support/threads")
        return ThreadList(j.i("waiting"), j.optJSONArray("items").mapObjects {
            ThreadRow(it.i("id"), it.s("tenant"), it.s("tenant_status"), it.s("subject"), it.s("preview"), it.b("needs_reply"), it.s("last_at"), it.s("status"))
        })
    }

    private fun att(o: JSONObject?): Attachment? = o?.let { Attachment(abs(it.s("url")), it.s("name"), it.b("image"), it.s("ext"), if (it.isNull("size")) null else it.optLong("size")) }

    suspend fun thread(id: Int): Pair<Thread, List<Msg>> {
        val j = get("/api/admin/support/threads/$id"); val t = j.getJSONObject("thread")
        val th = Thread(t.i("id"), if (t.isNull("tenant_id")) null else t.i("tenant_id"), t.s("tenant"), t.s("tenant_status"), t.s("subject"), t.s("status"))
        val msgs = j.optJSONArray("messages").mapObjects {
            Msg(it.i("id"), it.s("from") == "admin", it.s("name"), it.s("message"), it.s("at"), if (it.isNull("read")) null else it.b("read"), att(it.optJSONObject("attachment")))
        }
        return th to msgs
    }

    suspend fun reply(id: Int, text: String, file: File?, mime: String?, fileName: String?) = withContext(Dispatchers.IO) {
        val mb = MultipartBody.Builder().setType(MultipartBody.FORM).addFormDataPart("message", text)
        if (file != null) mb.addFormDataPart("file", fileName ?: file.name, file.asRequestBody2(mime ?: "application/octet-stream"))
        try {
            client.newCall(Request.Builder().url(abs("/api/admin/support/threads/$id/reply")).post(mb.build()).build()).execute().use { parse(it) }
        } catch (e: ApiException) { throw e } catch (e: IOException) { throw ApiException(0, "Keine Verbindung zum Server.") }
    }

    suspend fun setThreadStatus(id: Int, status: String) = postForm("/api/admin/support/threads/$id/status", mapOf("status" to status))

    suspend fun logout() { try { withContext(Dispatchers.IO) { client.newCall(Request.Builder().url(abs("/api/admin/v1/logout")).post(ByteArray(0).toRequestBody(null)).build()).execute().close() } } catch (_: Exception) { } }

    private fun enc(s: String) = java.net.URLEncoder.encode(s, "UTF-8")
    private fun File.asRequestBody2(mime: String): RequestBody = this.readBytes().toRequestBody(mime.toMediaType())
}
