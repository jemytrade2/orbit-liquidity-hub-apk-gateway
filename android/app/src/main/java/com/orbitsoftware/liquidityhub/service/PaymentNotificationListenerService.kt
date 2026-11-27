package com.orbitsoftware.liquidityhub.service

import android.app.Notification
import android.service.notification.NotificationListenerService
import android.service.notification.StatusBarNotification
import com.orbitsoftware.liquidityhub.data.HubRepository

class PaymentNotificationListenerService : NotificationListenerService() {

    private val knownWalletPackages = setOf(
        "com.egyptianbanks.instapay",
        "com.vodafone.vodafoneegypt",
        "com.orange.myorange.egypt",
        "com.etisalat",
        "com.fawry.myfawry",
        "com.cib.cibmobile",
        "com.nbe.alahlymobile",
        "com.te.wepay"
    )

    private val financialRegex = Regex(
        "(تم\\s*(استلام|تحويل|إيداع|ايداع)|instapay|vodafone|etisalat|orange|fawry|credited|received|egp|جنيه|ج\\.م|mc-\\d{4}|lp-\\d{4})",
        RegexOption.IGNORE_CASE
    )

    override fun onNotificationPosted(sbn: StatusBarNotification?) {
        if (sbn == null || !HubRepository.isHubActive(applicationContext)) return
        val pkg = sbn.packageName ?: return
        if (pkg == applicationContext.packageName) return

        val extras = sbn.notification?.extras ?: return
        val title = extras.getCharSequence(Notification.EXTRA_TITLE)?.toString()?.trim().orEmpty()
        val bigText = extras.getCharSequence(Notification.EXTRA_BIG_TEXT)?.toString()?.trim().orEmpty()
        val text = bigText.ifBlank {
            extras.getCharSequence(Notification.EXTRA_TEXT)?.toString()?.trim().orEmpty()
        }
        val combined = listOf(title, text).filter { it.isNotBlank() }.joinToString(" — ")
        if (combined.length < 8) return

        val isKnownPkg = knownWalletPackages.any { pkg.contains(it, ignoreCase = true) }
        if (!isKnownPkg && !financialRegex.containsMatchIn(combined)) {
            return
        }

        val senderLabel = title.ifBlank { pkg.substringAfterLast('.') }
        GatewayMonitorService.submitIncoming(
            context = applicationContext,
            sender = senderLabel,
            message = combined,
            simSlot = "",
            sourceType = "notification"
        )
    }
}
