package com.orbitsoftware.liquidityhub.service

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.IBinder
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import com.orbitsoftware.liquidityhub.MainActivity
import com.orbitsoftware.liquidityhub.data.HubRepository
import com.orbitsoftware.liquidityhub.data.QueuedWebhookEvent
import com.orbitsoftware.liquidityhub.network.GatewayApiClient
import java.util.UUID
import java.util.concurrent.Executors
import java.util.concurrent.ScheduledFuture
import java.util.concurrent.TimeUnit

class GatewayMonitorService : Service() {

    private val executor = Executors.newSingleThreadScheduledExecutor()
    private var retryTask: ScheduledFuture<*>? = null
    private var heartbeatTask: ScheduledFuture<*>? = null

    override fun onCreate() {
        super.onCreate()
        ensureChannel()
        startForeground(NOTIF_ID, buildNotification())

        retryTask = executor.scheduleWithFixedDelay({
            runCatching { drainQueue() }
        }, 2, 15, TimeUnit.SECONDS)

        heartbeatTask = executor.scheduleWithFixedDelay({
            runCatching { sendAllHeartbeats() }
        }, 5, 300, TimeUnit.SECONDS)
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        updateNotification()
        if (intent?.action == ACTION_DRAIN_NOW) {
            executor.execute {
                runCatching { drainQueue() }
            }
        } else if (intent?.action == ACTION_HEARTBEAT_NOW) {
            executor.execute {
                runCatching { sendAllHeartbeats() }
            }
        }
        return START_STICKY
    }

    override fun onDestroy() {
        retryTask?.cancel(false)
        heartbeatTask?.cancel(false)
        executor.shutdown()
        super.onDestroy()
    }

    override fun onBind(intent: Intent?): IBinder? = null

    private fun drainQueue() {
        if (!HubRepository.isHubActive(applicationContext)) return
        val due = HubRepository.getDueEvents(applicationContext)
        for (ev in due) {
            val outcome = GatewayApiClient.dispatchToEnabledSites(applicationContext, ev)
            if (outcome.allSucceededOrDelivered || ev.attempts >= 20) {
                HubRepository.removeQueued(applicationContext, ev.id)
            } else {
                HubRepository.bumpRetry(applicationContext, ev.id, ev.attempts)
            }
        }
        updateNotification()
    }

    private fun sendAllHeartbeats() {
        if (!HubRepository.isHubActive(applicationContext)) return
        val enabled = HubRepository.getSites(applicationContext).filter { it.enabled && it.baseUrl.isNotBlank() && it.secretKey.isNotBlank() }
        for (site in enabled) {
            GatewayApiClient.sendHeartbeatForSite(applicationContext, site)
        }
        updateNotification()
    }

    private fun ensureChannel() {
        val nm = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (nm.getNotificationChannel(CHANNEL_ID) == null) {
            val ch = NotificationChannel(
                CHANNEL_ID,
                "Orbit Liquidity Hub Gateway",
                NotificationManager.IMPORTANCE_LOW
            )
            nm.createNotificationChannel(ch)
        }
    }

    private fun buildNotification(): Notification {
        val pi = PendingIntent.getActivity(
            this,
            0,
            Intent(this, MainActivity::class.java),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT
        )
        val sitesCount = HubRepository.getSites(this).count { it.enabled }
        val queuedCount = HubRepository.countQueued(this)
        val total = HubRepository.getTotalForwarded(this)
        val content = "Active Sites: $sitesCount • Forwarded: $total • Queue: $queuedCount"

        return NotificationCompat.Builder(this, CHANNEL_ID)
            .setContentTitle("Orbit Liquidity Hub v2.0 Active")
            .setContentText(content)
            .setSmallIcon(android.R.drawable.stat_sys_upload_done)
            .setOngoing(true)
            .setContentIntent(pi)
            .build()
    }

    private fun updateNotification() {
        val nm = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        nm.notify(NOTIF_ID, buildNotification())
    }

    companion object {
        private const val CHANNEL_ID = "orbit_gateway_channel"
        private const val NOTIF_ID = 4042
        const val ACTION_DRAIN_NOW = "com.orbitsoftware.liquidityhub.DRAIN_NOW"
        const val ACTION_HEARTBEAT_NOW = "com.orbitsoftware.liquidityhub.HEARTBEAT_NOW"

        fun startService(context: Context) {
            val intent = Intent(context, GatewayMonitorService::class.java)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                ContextCompat.startForegroundService(context, intent)
            } else {
                context.startService(intent)
            }
        }

        fun triggerHeartbeatNow(context: Context) {
            val intent = Intent(context, GatewayMonitorService::class.java).apply {
                action = ACTION_HEARTBEAT_NOW
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                ContextCompat.startForegroundService(context, intent)
            } else {
                context.startService(intent)
            }
        }

        fun submitIncoming(
            context: Context,
            sender: String,
            message: String,
            simSlot: String,
            sourceType: String
        ) {
            val (isDup, hash) = HubRepository.checkAndMarkDuplicateWindow(context, message)
            if (isDup) return

            HubRepository.enqueueEvent(
                context,
                QueuedWebhookEvent(
                    eventUuid = UUID.randomUUID().toString(),
                    sender = sender,
                    message = message,
                    simSlot = simSlot,
                    sourceType = sourceType,
                    messageHash = hash
                )
            )
            val intent = Intent(context, GatewayMonitorService::class.java).apply {
                action = ACTION_DRAIN_NOW
            }
            runCatching {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                    ContextCompat.startForegroundService(context, intent)
                } else {
                    context.startService(intent)
                }
            }
        }
    }
}
