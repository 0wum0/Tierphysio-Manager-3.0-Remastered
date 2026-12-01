package de.therapano.admin

import android.Manifest
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.Constraints
import androidx.work.NetworkType
import de.therapano.admin.data.Api
import de.therapano.admin.data.Store
import java.util.concurrent.TimeUnit

/** Prüft alle ~15 Min., ob neue Support-Anfragen auf Antwort warten, und meldet es als Benachrichtigung. */
class SupportPoller(ctx: Context, p: WorkerParameters) : CoroutineWorker(ctx, p) {
    override suspend fun doWork(): Result {
        Store.init(applicationContext)
        if (Store.token == null || !Store.notifications) return Result.success()
        return try {
            val t = Api.threads()
            if (t.waiting > Store.lastWaiting) notify(t.waiting, t.items.firstOrNull { it.needsReply }?.tenant)
            Store.lastWaiting = t.waiting
            Result.success()
        } catch (e: Exception) { Result.retry() }
    }

    private fun notify(waiting: Int, tenant: String?) {
        val ctx = applicationContext
        if (Build_VERSION_T && ContextCompat.checkSelfPermission(ctx, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) return
        val nm = ctx.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        nm.createNotificationChannel(NotificationChannel(CHANNEL, "Support-Nachrichten", NotificationManager.IMPORTANCE_HIGH))
        val pi = PendingIntent.getActivity(ctx, 0, Intent(ctx, MainActivity::class.java).putExtra("open", "support").addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
        val n = NotificationCompat.Builder(ctx, CHANNEL).setSmallIcon(R.drawable.ic_chat).setContentTitle("Neue Support-Nachricht")
            .setContentText(if (waiting == 1 && tenant != null) "$tenant wartet auf Antwort" else "$waiting Anfragen warten auf Antwort")
            .setPriority(NotificationCompat.PRIORITY_HIGH).setAutoCancel(true).setContentIntent(pi).build()
        NotificationManagerCompat.from(ctx).notify(1, n)
    }

    companion object {
        private const val CHANNEL = "support"
        private val Build_VERSION_T get() = android.os.Build.VERSION.SDK_INT >= 33
        fun schedule(ctx: Context) {
            val req = PeriodicWorkRequestBuilder<SupportPoller>(15, TimeUnit.MINUTES)
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()).build()
            WorkManager.getInstance(ctx).enqueueUniquePeriodicWork("support", ExistingPeriodicWorkPolicy.UPDATE, req)
        }
        fun cancel(ctx: Context) { WorkManager.getInstance(ctx).cancelUniqueWork("support") }
    }
}
