package com.orbitsoftware.liquidityhub.network

import android.Manifest
import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.PackageManager
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.BatteryManager
import android.os.Build
import android.telephony.SubscriptionManager
import androidx.core.content.ContextCompat
import com.orbitsoftware.liquidityhub.BuildConfig
import com.orbitsoftware.liquidityhub.data.ForwardLogEntry
import com.orbitsoftware.liquidityhub.data.HubRepository
import com.orbitsoftware.liquidityhub.data.QueuedWebhookEvent
import com.orbitsoftware.liquidityhub.data.SiteConfig
import org.json.JSONObject
import java.io.BufferedReader
import java.io.InputStreamReader
import java.io.OutputStreamWriter
import java.net.HttpURLConnection
import java.net.URL

data class DispatchOutcome(
    val allSucceededOrDelivered: Boolean,
    val matchedSiteName: String? = null
)

object GatewayApiClient {

    private fun postJson(endpointUrl: String, secretKey: String, bodyJson: JSONObject): Pair<Int, String> {
        val conn = (URL(endpointUrl).openConnection() as HttpURLConnection).apply {
            requestMethod = "POST"
            connectTimeout = 12_000
            readTimeout = 15_000
            doOutput = true
            setRequestProperty("Content-Type", "application/json; charset=UTF-8")
            setRequestProperty("Accept", "application/json")
            setRequestProperty("X-LP-SMS-Key", secretKey)
            setRequestProperty("User-Agent", "OrbitLiquidityHub/${BuildConfig.VERSION_NAME}")
        }
        return try {
            OutputStreamWriter(conn.outputStream, Charsets.UTF_8).use { writer ->
                writer.write(bodyJson.toString())
                writer.flush()
            }
            val code = conn.responseCode
            val stream = if (code in 200..399) conn.inputStream else conn.errorStream
            val text = stream?.let { s ->
                BufferedReader(InputStreamReader(s, Charsets.UTF_8)).use { it.readText() }
            } ?: ""
            code to text
        } finally {
            conn.disconnect()
        }
    }

    fun dispatchToEnabledSites(context: Context, event: QueuedWebhookEvent): DispatchOutcome {
        val allSites = HubRepository.getSites(context).filter { it.enabled && it.baseUrl.isNotBlank() && it.secretKey.isNotBlank() }
        val eligibleSites = allSites.filter { site ->
            site.simFilter == "ALL" || event.simSlot.isBlank() || site.simFilter.equals(event.simSlot, ignoreCase = true)
        }
        if (eligibleSites.isEmpty()) {
            return DispatchOutcome(allSucceededOrDelivered = true)
        }

        var hadNetworkFailure = false
        var claimingSite: SiteConfig? = null
        var claimedRef = ""
        val contactedSites = mutableListOf<SiteConfig>()

        val payload = JSONObject().apply {
            put("sender", event.sender)
            put("message", event.message)
            put("event_uuid", event.eventUuid)
            put("sim_slot", event.simSlot)
            put("source_type", event.sourceType)
        }

        for (site in eligibleSites) {
            val endpoint = "${site.normalizedRestRoot()}/ewallet/sms-webhook"
            val result = runCatching { postJson(endpoint, site.secretKey, payload) }
            if (result.isFailure) {
                hadNetworkFailure = true
                val err = result.exceptionOrNull()?.message ?: "Network unreachable"
                HubRepository.updateSiteTelemetry(context, site.id, "Offline: ${err.take(35)}")
                HubRepository.addLog(
                    context,
                    ForwardLogEntry(
                        timestampMs = System.currentTimeMillis(),
                        sourceType = event.sourceType,
                        sender = event.sender,
                        messagePreview = event.message,
                        refNumber = "",
                        amount = "",
                        smartCode = "",
                        siteName = site.name,
                        resultStatus = "error",
                        detail = err
                    )
                )
                continue
            }

            contactedSites.add(site)
            val (code, respBody) = result.getOrThrow()
            val json = runCatching { JSONObject(respBody) }.getOrNull()
            val statusStr = json?.optString("status", "") ?: ""
            val isMatched = statusStr.equals("matched", ignoreCase = true) ||
                (json?.optBoolean("success", false) == true &&
                    (!json.optString("matched_order_code", "").isNullOrBlank() || json.optInt("order_id", 0) > 0))
            val parsedObj = json?.optJSONObject("parsed")
            val ref = json?.optString("ref_number")?.takeIf { it.isNotBlank() }
                ?: parsedObj?.optString("ref_number", "") ?: ""
            val amount = parsedObj?.optString("amount", "")
                ?: json?.optString("amount", "") ?: ""
            val smartCode = json?.optString("smart_code", "") ?: ""

            if (code in 200..299) {
                HubRepository.incrementTotalForwarded(context)
                HubRepository.updateSiteTelemetry(context, site.id, if (isMatched) "Matched" else "Online", if (isMatched) 1 else 0)
                HubRepository.addLog(
                    context,
                    ForwardLogEntry(
                        timestampMs = System.currentTimeMillis(),
                        sourceType = event.sourceType,
                        sender = event.sender,
                        messagePreview = event.message,
                        refNumber = ref,
                        amount = amount,
                        smartCode = smartCode,
                        siteName = site.name,
                        resultStatus = if (isMatched) "matched" else if (statusStr.isNotBlank()) statusStr else "unmatched",
                        detail = json?.optString("message", respBody) ?: respBody
                    )
                )
                if (isMatched) {
                    claimingSite = site
                    claimedRef = ref
                    break // Stop forwarding to lower-priority sites once claimed!
                }
            } else {
                if (code >= 500 || code == 429) hadNetworkFailure = true
                HubRepository.updateSiteTelemetry(context, site.id, "HTTP $code")
                HubRepository.addLog(
                    context,
                    ForwardLogEntry(
                        timestampMs = System.currentTimeMillis(),
                        sourceType = event.sourceType,
                        sender = event.sender,
                        messagePreview = event.message,
                        refNumber = ref,
                        amount = amount,
                        smartCode = smartCode,
                        siteName = site.name,
                        resultStatus = "error",
                        detail = "HTTP $code: ${respBody.take(120)}"
                    )
                )
            }
        }

        // Broadcast Cross-Site Claim Lock to all other enabled sites so no transfer activates two sites
        if (claimingSite != null) {
            val lockPayload = JSONObject().apply {
                put("message_hash", event.messageHash)
                put("ref_number", claimedRef)
                put("claimed_by_site", claimingSite.name)
            }
            for (other in eligibleSites) {
                if (other.id == claimingSite.id) continue
                val lockUrl = "${other.normalizedRestRoot()}/ewallet/claim-lock"
                runCatching { postJson(lockUrl, other.secretKey, lockPayload) }
            }
            return DispatchOutcome(allSucceededOrDelivered = true, matchedSiteName = claimingSite.name)
        }

        return DispatchOutcome(allSucceededOrDelivered = !hadNetworkFailure)
    }

    @SuppressLint("MissingPermission")
    private fun collectDeviceInfo(context: Context): JSONObject {
        val bm = context.getSystemService(Context.BATTERY_SERVICE) as? BatteryManager
        val battPct = bm?.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY)?.coerceIn(0, 100) ?: 100

        val cm = context.getSystemService(Context.CONNECTIVITY_SERVICE) as? ConnectivityManager
        val caps = cm?.getNetworkCapabilities(cm.activeNetwork)
        val netType = when {
            caps?.hasTransport(NetworkCapabilities.TRANSPORT_WIFI) == true -> "WiFi"
            caps?.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR) == true -> "Cellular"
            else -> "Online"
        }

        var simSummary = "Dual-SIM Ready"
        if (ContextCompat.checkSelfPermission(context, Manifest.permission.READ_PHONE_STATE) == PackageManager.PERMISSION_GRANTED) {
            runCatching {
                val sm = context.getSystemService(Context.TELEPHONY_SUBSCRIPTION_SERVICE) as? SubscriptionManager
                val activeSubs = sm?.activeSubscriptionInfoList
                if (!activeSubs.isNullOrEmpty()) {
                    simSummary = activeSubs.joinToString(" | ") { info ->
                        "SIM${info.simSlotIndex + 1}:${info.carrierName}"
                    }
                }
            }
        }

        return JSONObject().apply {
            put("device_id", HubRepository.getDeviceId(context))
            put("device_name", "${Build.MANUFACTURER} ${Build.MODEL}")
            put("battery_pct", battPct)
            put("network_type", netType)
            put("sim_info", simSummary)
            put("app_version", BuildConfig.VERSION_NAME)
            put("total_forwarded", HubRepository.getTotalForwarded(context))
        }
    }

    fun sendHeartbeatForSite(context: Context, site: SiteConfig): Pair<Boolean, String> {
        val body = collectDeviceInfo(context)
        val url = "${site.normalizedRestRoot()}/ewallet/heartbeat"
        return runCatching {
            val (code, resp) = postJson(url, site.secretKey, body)
            if (code in 200..299) {
                HubRepository.updateSiteTelemetry(context, site.id, "Online (Heartbeat OK)")
                true to "Connected ($code)"
            } else {
                HubRepository.updateSiteTelemetry(context, site.id, "Auth/Error $code")
                false to "HTTP $code: ${resp.take(120)}"
            }
        }.getOrElse { ex ->
            HubRepository.updateSiteTelemetry(context, site.id, "Unreachable")
            false to (ex.message ?: "Connection failed")
        }
    }
}
