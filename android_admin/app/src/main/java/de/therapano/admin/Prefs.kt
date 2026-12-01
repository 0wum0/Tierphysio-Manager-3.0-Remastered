package de.therapano.admin

import android.content.Context

object Prefs {
    private fun p(c: Context) = c.getSharedPreferences("admin", Context.MODE_PRIVATE)
    fun biometricLock(c: Context) = p(c).getBoolean("lock", false)
    fun setBiometricLock(c: Context, v: Boolean) = p(c).edit().putBoolean("lock", v).apply()
    fun notificationsEnabled(c: Context) = p(c).getBoolean("notify", true)
    fun setNotificationsEnabled(c: Context, v: Boolean) = p(c).edit().putBoolean("notify", v).apply()
    fun lastWaiting(c: Context) = p(c).getInt("waiting", 0)
    fun setLastWaiting(c: Context, v: Int) = p(c).edit().putInt("waiting", v).apply()
}
