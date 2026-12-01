package de.therapano.admin

import android.Manifest
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.work.Worker
import androidx.work.WorkerParameters

/** Prüft im Hintergrund auf Support-Nachrichten, die auf Antwort warten, und meldet neue per Benachrichtigung. */
class SupportPoller(ctx: Context, params: WorkerParameters) : Worker(ctx, params) {
    override fun doWork(): Result {
        val ctx = applicationContext
        if (!Prefs.notificationsEnabled(ctx)) return Result.success()
        val w = Api.fetchWaiting() ?: return Result.success()
        val before = Prefs.lastWaiting(ctx)
        Prefs.setLastWaiting(ctx, w.count)
        if (w.count > before && w.count > 0) notify(ctx, w)
        return Result.success()
    }

    companion object {
        const val CHANNEL = "support"

        fun notify(ctx: Context, w: Api.Waiting) {
            if (Build_SDK_33() && ContextCompat.checkSelfPermission(ctx, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) return
            val open = Intent(ctx, MainActivity::class.java).apply {
                putExtra("path", "/admin/feedback"); flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP
            }
            val pi = PendingIntent.getActivity(ctx, 1, open, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
            val title = if (w.count == 1) "Neue Support-Anfrage" else "${w.count} Support-Anfragen warten"
            val text = listOfNotNull(w.newestTenant, w.newest).joinToString(": ").ifBlank { "Eine Praxis wartet auf deine Antwort." }
            val n = NotificationCompat.Builder(ctx, CHANNEL)
                .setSmallIcon(R.drawable.ic_chat)
                .setContentTitle(title).setContentText(text)
                .setStyle(NotificationCompat.BigTextStyle().bigText(text))
                .setPriority(NotificationCompat.PRIORITY_HIGH).setCategory(NotificationCompat.CATEGORY_MESSAGE)
                .setColor(0xFF4F8CFF.toInt()).setContentIntent(pi).setAutoCancel(true).build()
            NotificationManagerCompat.from(ctx).notify(1001, n)
        }

        @Suppress("FunctionName")
        private fun Build_SDK_33() = android.os.Build.VERSION.SDK_INT >= 33
    }
}
