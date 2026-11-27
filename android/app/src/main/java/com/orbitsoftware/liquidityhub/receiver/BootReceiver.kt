package com.orbitsoftware.liquidityhub.receiver

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import com.orbitsoftware.liquidityhub.data.HubRepository
import com.orbitsoftware.liquidityhub.service.GatewayMonitorService

class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action == Intent.ACTION_BOOT_COMPLETED || intent.action == Intent.ACTION_MY_PACKAGE_REPLACED) {
            if (HubRepository.isHubActive(context) && HubRepository.getSites(context).any { it.enabled }) {
                GatewayMonitorService.startService(context.applicationContext)
            }
        }
    }
}
