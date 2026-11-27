package com.orbitsoftware.liquidityhub.receiver

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.provider.Telephony
import com.orbitsoftware.liquidityhub.data.HubRepository
import com.orbitsoftware.liquidityhub.service.GatewayMonitorService

class SmsBroadcastReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return
        if (!HubRepository.isHubActive(context)) return

        val messages = Telephony.Sms.Intents.getMessagesFromIntent(intent)
        if (messages.isNullOrEmpty()) return

        val grouped = linkedMapOf<String, StringBuilder>()
        for (sms in messages) {
            val sender = sms.displayOriginatingAddress ?: sms.originatingAddress ?: "SMS"
            grouped.getOrPut(sender) { StringBuilder() }.append(sms.displayMessageBody ?: "")
        }

        val extras = intent.extras
        val slotInt = extras?.getInt("slot", extras.getInt("android.telephony.extra.SLOT_INDEX", -1)) ?: -1
        val simSlot = when (slotInt) {
            0 -> "SIM1"
            1 -> "SIM2"
            else -> ""
        }

        for ((sender, bodySb) in grouped) {
            val body = bodySb.toString().trim()
            if (body.isNotEmpty()) {
                GatewayMonitorService.submitIncoming(
                    context = context.applicationContext,
                    sender = sender,
                    message = body,
                    simSlot = simSlot,
                    sourceType = "sms"
                )
            }
        }
    }
}
