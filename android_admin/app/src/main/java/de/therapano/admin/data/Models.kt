package de.therapano.admin.data

import org.json.JSONArray
import org.json.JSONObject

fun JSONObject.s(k: String): String = if (isNull(k)) "" else optString(k, "")
fun JSONObject.sn(k: String): String? = if (isNull(k) || optString(k).isBlank()) null else optString(k)
fun JSONObject.d(k: String): Double = if (isNull(k)) 0.0 else optDouble(k, 0.0)
fun JSONObject.i(k: String): Int = if (isNull(k)) 0 else optInt(k, 0)
fun JSONObject.b(k: String): Boolean = optBoolean(k, false)
inline fun <T> JSONArray?.mapObjects(f: (JSONObject) -> T): List<T> {
    if (this == null) return emptyList()
    val out = ArrayList<T>(length()); for (n in 0 until length()) out.add(f(getJSONObject(n))); return out
}

data class Point(val label: String, val value: Double)

data class Stats(
    val total: Int, val active: Int, val trial: Int, val pending: Int, val suspended: Int, val cancelled: Int, val paused: Int,
    val mrr: Double, val arr: Double, val paidThisMonth: Double, val newThisMonth: Int, val churn: Int,
    val trialExpiring: Int, val openFeedback: Int, val unreadFeedback: Int, val activeSubs: Int,
)

data class TenantRow(
    val id: Int, val practice: String, val owner: String, val email: String, val city: String, val status: String,
    val plan: String?, val createdAt: String?, val trialEndsAt: String?, val lastLogin: String?, val founder: Boolean,
    val grandfathered: Double?, val nextBilling: String?,
) { val name get() = practice.ifBlank { owner.ifBlank { "Praxis #$id" } } }

data class Dashboard(
    val stats: Stats, val revenue: List<Point>, val registrations: List<Point>, val plans: List<Point>, val statuses: List<Point>,
    val trials: List<Pair<String, Int>>, val recent: List<TenantRow>,
)

data class TenantList(val total: Int, val hasNext: Boolean, val counts: Map<String, Int>, val items: List<TenantRow>)

data class InvoiceRow(val id: Int, val number: String, val status: String, val total: Double, val issue: String?, val due: String?, val tenant: String?, val daysOverdue: Int?)
data class InvoiceStats(val revMonth: Double, val revYear: Double, val openCount: Int, val openAmount: Double, val overdueCount: Int, val overdueAmount: Double, val paidCount: Int, val draftCount: Int)
data class InvoiceList(val stats: InvoiceStats, val total: Int, val hasNext: Boolean, val items: List<InvoiceRow>)
data class Position(val description: String, val qty: Double, val unit: Double, val tax: Double, val total: Double)
data class InvoiceDetail(val row: InvoiceRow, val net: Double, val taxSum: Double, val paidAt: String?, val tenantId: Int, val tenantEmail: String?, val positions: List<Position>)

data class TenantDetail(
    val row: TenantRow, val phone: String?, val address: String, val maxUsers: Int?, val canManage: Boolean,
    val subStatus: String?, val subAmount: Double?, val cycle: String?, val subNext: String?,
    val invoices: List<InvoiceRow>, val feedback: List<Triple<Int, String, String>>,
)

data class Attachment(val url: String, val name: String, val image: Boolean, val ext: String, val size: Long?)
data class Msg(val id: Int, val mine: Boolean, val name: String, val text: String, val at: String, val read: Boolean?, val att: Attachment?)
data class Thread(val id: Int, val tenantId: Int?, val tenant: String, val tenantStatus: String, val subject: String, val status: String)
data class ThreadRow(val id: Int, val tenant: String, val tenantStatus: String, val subject: String, val preview: String, val needsReply: Boolean, val lastAt: String, val status: String)
data class ThreadList(val waiting: Int, val items: List<ThreadRow>)
data class Plan(val id: Int, val name: String, val priceMonth: Double?, val priceYear: Double?, val maxUsers: Int?, val active: Boolean, val subscribers: Int)
data class Activity(val id: Int, val action: String, val actor: String, val subject: String?, val detail: String?, val at: String?)
