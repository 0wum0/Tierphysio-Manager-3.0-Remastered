package de.therapano.admin

import android.app.Application
import android.app.NotificationChannel
import android.app.NotificationManager
import androidx.work.Constraints
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.NetworkType
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import java.util.concurrent.TimeUnit

class App : Application() {
    override fun onCreate() {
        super.onCreate()
        val nm = getSystemService(NotificationManager::class.java)
        val ch = NotificationChannel(SupportPoller.CHANNEL, getString(R.string.channel_support), NotificationManager.IMPORTANCE_HIGH)
        ch.description = getString(R.string.channel_support_desc)
        ch.enableVibration(true)
        nm.createNotificationChannel(ch)
        schedulePoller(this as android.content.Context)
    }

    companion object {
        fun schedulePoller(ctx: android.content.Context) {
            val wm = WorkManager.getInstance(ctx)
            if (!Prefs.notificationsEnabled(ctx)) { wm.cancelUniqueWork("support-poll"); return }
            val req = PeriodicWorkRequestBuilder<SupportPoller>(15, TimeUnit.MINUTES)
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .build()
            wm.enqueueUniquePeriodicWork("support-poll", ExistingPeriodicWorkPolicy.UPDATE, req)
        }
    }
}
