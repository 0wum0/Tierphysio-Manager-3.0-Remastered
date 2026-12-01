package de.therapano.admin.data

import android.content.Context

/** Lokale Einstellungen und der Anmelde-Token (nur in der App, kein Backup). */
object Store {
    private lateinit var app: Context
    fun init(c: Context) { app = c.applicationContext }
    private fun p() = app.getSharedPreferences("admin", Context.MODE_PRIVATE)

    var token: String?
        get() = p().getString("token", null)
        set(v) { p().edit().apply { if (v == null) remove("token") else putString("token", v) }.apply() }
    var adminName: String
        get() = p().getString("name", "") ?: ""
        set(v) { p().edit().putString("name", v).apply() }
    var adminEmail: String
        get() = p().getString("email", "") ?: ""
        set(v) { p().edit().putString("email", v).apply() }
    var adminRole: String
        get() = p().getString("role", "") ?: ""
        set(v) { p().edit().putString("role", v).apply() }
    var biometricLock: Boolean
        get() = p().getBoolean("lock", false)
        set(v) { p().edit().putBoolean("lock", v).apply() }
    var notifications: Boolean
        get() = p().getBoolean("notify", true)
        set(v) { p().edit().putBoolean("notify", v).apply() }
    var lastWaiting: Int
        get() = p().getInt("waiting", 0)
        set(v) { p().edit().putInt("waiting", v).apply() }

    fun clearSession() { token = null; adminName = ""; adminEmail = ""; adminRole = ""; lastWaiting = 0 }
}
