package com.orbitsoftware.liquidityhub.data

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import android.net.Uri
import android.provider.Settings
import org.json.JSONArray
import org.json.JSONObject
import java.security.MessageDigest
import java.util.UUID

enum class SiteEngineType(val label: String) {
    MEDCORE("MedCore SaaS"),
    WOOCOMMERCE("WooCommerce Store"),
    CUSTOM("Custom Webhook")
}

data class SiteConfig(
    val id: String = UUID.randomUUID().toString(),
    val name: String,
    val engineType: SiteEngineType = SiteEngineType.MEDCORE,
    val baseUrl: String,
    val secretKey: String,
    val simFilter: String = "ALL", // ALL | SIM1 | SIM2
    val enabled: Boolean = true,
    val lastStatus: String = "Idle",
    val lastHeartbeatAt: Long = 0L,
    val totalMatched: Int = 0
) {
    fun normalizedRestRoot(): String {
        val raw = baseUrl.trim().trimEnd('/')
        return when {
            raw.endsWith("/ewallet/sms-webhook", ignoreCase = true) ->
                raw.removeSuffix("/ewallet/sms-webhook")
            raw.contains("/wp-json/", ignoreCase = true) -> raw
            else -> "$raw/wp-json/lp-crypto/v1"
        }
    }

    fun toJson(): JSONObject = JSONObject().apply {
        put("id", id)
        put("name", name)
        put("engineType", engineType.name)
        put("baseUrl", baseUrl)
        put("secretKey", secretKey)
        put("simFilter", simFilter)
        put("enabled", enabled)
        put("lastStatus", lastStatus)
        put("lastHeartbeatAt", lastHeartbeatAt)
        put("totalMatched", totalMatched)
    }

    companion object {
        fun fromJson(obj: JSONObject): SiteConfig {
            val eng = runCatching { SiteEngineType.valueOf(obj.optString("engineType", "MEDCORE")) }
                .getOrDefault(SiteEngineType.MEDCORE)
            return SiteConfig(
                id = obj.optString("id", UUID.randomUUID().toString()),
                name = obj.optString("name", "WordPress Site"),
                engineType = eng,
                baseUrl = obj.optString("baseUrl", ""),
                secretKey = obj.optString("secretKey", ""),
                simFilter = obj.optString("simFilter", "ALL"),
                enabled = obj.optBoolean("enabled", true),
                lastStatus = obj.optString("lastStatus", "Idle"),
                lastHeartbeatAt = obj.optLong("lastHeartbeatAt", 0L),
                totalMatched = obj.optInt("totalMatched", 0)
            )
        }
    }
}

data class ForwardLogEntry(
    val id: Long = 0,
    val timestampMs: Long,
    val sourceType: String,
    val sender: String,
    val messagePreview: String,
    val refNumber: String,
    val amount: String,
    val smartCode: String,
    val siteName: String,
    val resultStatus: String,
    val detail: String
)

data class QueuedWebhookEvent(
    val id: Long = 0,
    val eventUuid: String,
    val sender: String,
    val message: String,
    val simSlot: String,
    val sourceType: String,
    val messageHash: String,
    val attempts: Int = 0,
    val nextRetryMs: Long = 0L,
    val createdAtMs: Long = System.currentTimeMillis()
)

class OfflineQueueDbHelper(context: Context) :
    SQLiteOpenHelper(context, "orbit_liquidity_hub.db", null, 2) {

    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL(
            """
            CREATE TABLE IF NOT EXISTS queued_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_uuid TEXT UNIQUE,
                sender TEXT NOT NULL,
                message TEXT NOT NULL,
                sim_slot TEXT DEFAULT '',
                source_type TEXT DEFAULT 'sms',
                message_hash TEXT NOT NULL,
                attempts INTEGER DEFAULT 0,
                next_retry_ms INTEGER DEFAULT 0,
                created_at_ms INTEGER DEFAULT 0
            )
            """.trimIndent()
        )
        db.execSQL(
            """
            CREATE TABLE IF NOT EXISTS forward_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                timestamp_ms INTEGER NOT NULL,
                source_type TEXT,
                sender TEXT,
                message_preview TEXT,
                ref_number TEXT,
                amount TEXT,
                smart_code TEXT,
                site_name TEXT,
                result_status TEXT,
                detail TEXT
            )
            """.trimIndent()
        )
        db.execSQL(
            """
            CREATE TABLE IF NOT EXISTS dedup_hashes (
                msg_hash TEXT PRIMARY KEY,
                seen_at_ms INTEGER NOT NULL
            )
            """.trimIndent()
        )
    }

    override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) {
        onCreate(db)
    }
}

object HubRepository {
    private const val PREFS_NAME = "orbit_liquidity_hub_prefs"
    private const val KEY_SITES = "sites_json"
    private const val KEY_HUB_ACTIVE = "hub_active"
    private const val KEY_TOTAL_FORWARDED = "total_forwarded"

    fun getDeviceId(context: Context): String {
        val prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        var cached = prefs.getString("device_id", null)
        if (cached.isNullOrBlank()) {
            val androidId = runCatching {
                Settings.Secure.getString(context.contentResolver, Settings.Secure.ANDROID_ID)
            }.getOrNull()
            cached = if (!androidId.isNullOrBlank()) "orbit-$androidId" else "orbit-${UUID.randomUUID().toString().take(10)}"
            prefs.edit().putString("device_id", cached).apply()
        }
        return cached
    }

    fun isHubActive(context: Context): Boolean {
        val prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        return prefs.getBoolean(KEY_HUB_ACTIVE, true)
    }

    fun setHubActive(context: Context, active: Boolean) {
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .edit().putBoolean(KEY_HUB_ACTIVE, active).apply()
    }

    fun getTotalForwarded(context: Context): Int {
        return context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .getInt(KEY_TOTAL_FORWARDED, 0)
    }

    fun incrementTotalForwarded(context: Context): Int {
        val prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        val next = prefs.getInt(KEY_TOTAL_FORWARDED, 0) + 1
        prefs.edit().putInt(KEY_TOTAL_FORWARDED, next).apply()
        return next
    }

    @Synchronized
    fun getSites(context: Context): List<SiteConfig> {
        val raw = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .getString(KEY_SITES, "[]") ?: "[]"
        val out = mutableListOf<SiteConfig>()
        runCatching {
            val arr = JSONArray(raw)
            for (i in 0 until arr.length()) {
                out.add(SiteConfig.fromJson(arr.getJSONObject(i)))
            }
        }
        return out
    }

    @Synchronized
    fun saveSites(context: Context, sites: List<SiteConfig>) {
        val arr = JSONArray()
        sites.forEach { arr.put(it.toJson()) }
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .edit().putString(KEY_SITES, arr.toString()).apply()
    }

    @Synchronized
    fun upsertSite(context: Context, site: SiteConfig) {
        val cur = getSites(context).toMutableList()
        val idx = cur.indexOfFirst { it.id == site.id }
        if (idx >= 0) cur[idx] = site else cur.add(site)
        saveSites(context, cur)
    }

    @Synchronized
    fun deleteSite(context: Context, siteId: String) {
        saveSites(context, getSites(context).filterNot { it.id == siteId })
    }

    fun updateSiteTelemetry(context: Context, siteId: String, status: String, matchedDelta: Int = 0) {
        val cur = getSites(context).map {
            if (it.id == siteId) {
                it.copy(
                    lastStatus = status,
                    lastHeartbeatAt = System.currentTimeMillis(),
                    totalMatched = it.totalMatched + matchedDelta
                )
            } else it
        }
        saveSites(context, cur)
    }

    fun sha256(text: String): String {
        val digest = MessageDigest.getInstance("SHA-256").digest(text.toByteArray(Charsets.UTF_8))
        return digest.joinToString("") { "%02x".format(it) }
    }

    @Synchronized
    fun checkAndMarkDuplicateWindow(context: Context, rawText: String, windowMs: Long = 60_000L): Pair<Boolean, String> {
        val normalized = rawText.trim().replace(Regex("\\s+"), " ").lowercase()
        val hash = sha256(normalized)
        val helper = OfflineQueueDbHelper(context)
        val db = helper.writableDatabase
        val now = System.currentTimeMillis()
        db.delete("dedup_hashes", "seen_at_ms < ?", arrayOf((now - 300_000L).toString()))
        val cursor = db.rawQuery("SELECT seen_at_ms FROM dedup_hashes WHERE msg_hash = ?", arrayOf(hash))
        val dup = cursor.use {
            it.moveToFirst() && (now - it.getLong(0)) <= windowMs
        }
        if (!dup) {
            val cv = ContentValues().apply {
                put("msg_hash", hash)
                put("seen_at_ms", now)
            }
            db.insertWithOnConflict("dedup_hashes", null, cv, SQLiteDatabase.CONFLICT_REPLACE)
        }
        return dup to hash
    }

    @Synchronized
    fun enqueueEvent(context: Context, ev: QueuedWebhookEvent) {
        val db = OfflineQueueDbHelper(context).writableDatabase
        val cv = ContentValues().apply {
            put("event_uuid", ev.eventUuid)
            put("sender", ev.sender)
            put("message", ev.message)
            put("sim_slot", ev.simSlot)
            put("source_type", ev.sourceType)
            put("message_hash", ev.messageHash)
            put("attempts", ev.attempts)
            put("next_retry_ms", ev.nextRetryMs)
            put("created_at_ms", ev.createdAtMs)
        }
        db.insertWithOnConflict("queued_events", null, cv, SQLiteDatabase.CONFLICT_IGNORE)
    }

    @Synchronized
    fun getDueEvents(context: Context, nowMs: Long = System.currentTimeMillis()): List<QueuedWebhookEvent> {
        val db = OfflineQueueDbHelper(context).readableDatabase
        val list = mutableListOf<QueuedWebhookEvent>()
        val c = db.rawQuery(
            "SELECT id, event_uuid, sender, message, sim_slot, source_type, message_hash, attempts, next_retry_ms, created_at_ms FROM queued_events WHERE next_retry_ms <= ? ORDER BY id ASC LIMIT 25",
            arrayOf(nowMs.toString())
        )
        c.use {
            while (it.moveToNext()) {
                list.add(
                    QueuedWebhookEvent(
                        id = it.getLong(0),
                        eventUuid = it.getString(1),
                        sender = it.getString(2),
                        message = it.getString(3),
                        simSlot = it.getString(4),
                        sourceType = it.getString(5),
                        messageHash = it.getString(6),
                        attempts = it.getInt(7),
                        nextRetryMs = it.getLong(8),
                        createdAtMs = it.getLong(9)
                    )
                )
            }
        }
        return list
    }

    @Synchronized
    fun countQueued(context: Context): Int {
        val db = OfflineQueueDbHelper(context).readableDatabase
        db.rawQuery("SELECT COUNT(*) FROM queued_events", null).use {
            return if (it.moveToFirst()) it.getInt(0) else 0
        }
    }

    @Synchronized
    fun removeQueued(context: Context, id: Long) {
        OfflineQueueDbHelper(context).writableDatabase
            .delete("queued_events", "id = ?", arrayOf(id.toString()))
    }

    @Synchronized
    fun bumpRetry(context: Context, id: Long, attempts: Int) {
        val backoffSec = (15L * (1 shl attempts.coerceAtMost(5))).coerceAtMost(600L)
        val cv = ContentValues().apply {
            put("attempts", attempts + 1)
            put("next_retry_ms", System.currentTimeMillis() + backoffSec * 1000L)
        }
        OfflineQueueDbHelper(context).writableDatabase
            .update("queued_events", cv, "id = ?", arrayOf(id.toString()))
    }

    @Synchronized
    fun addLog(context: Context, log: ForwardLogEntry) {
        val db = OfflineQueueDbHelper(context).writableDatabase
        val cv = ContentValues().apply {
            put("timestamp_ms", log.timestampMs)
            put("source_type", log.sourceType)
            put("sender", log.sender)
            put("message_preview", log.messagePreview.take(220))
            put("ref_number", log.refNumber)
            put("amount", log.amount)
            put("smart_code", log.smartCode)
            put("site_name", log.siteName)
            put("result_status", log.resultStatus)
            put("detail", log.detail.take(250))
        }
        db.insert("forward_logs", null, cv)
        db.execSQL("DELETE FROM forward_logs WHERE id NOT IN (SELECT id FROM forward_logs ORDER BY id DESC LIMIT 150)")
    }

    @Synchronized
    fun getLogs(context: Context): List<ForwardLogEntry> {
        val list = mutableListOf<ForwardLogEntry>()
        val db = OfflineQueueDbHelper(context).readableDatabase
        db.rawQuery(
            "SELECT id, timestamp_ms, source_type, sender, message_preview, ref_number, amount, smart_code, site_name, result_status, detail FROM forward_logs ORDER BY id DESC LIMIT 120",
            null
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    ForwardLogEntry(
                        id = c.getLong(0),
                        timestampMs = c.getLong(1),
                        sourceType = c.getString(2) ?: "",
                        sender = c.getString(3) ?: "",
                        messagePreview = c.getString(4) ?: "",
                        refNumber = c.getString(5) ?: "",
                        amount = c.getString(6) ?: "",
                        smartCode = c.getString(7) ?: "",
                        siteName = c.getString(8) ?: "",
                        resultStatus = c.getString(9) ?: "",
                        detail = c.getString(10) ?: ""
                    )
                )
            }
        }
        return list
    }

    @Synchronized
    fun clearLogs(context: Context) {
        OfflineQueueDbHelper(context).writableDatabase.delete("forward_logs", null, null)
    }

    fun parsePairingPayload(rawInput: String): SiteConfig? {
        val raw = rawInput.trim()
        if (raw.isEmpty()) return null

        // Format 1: JSON Pairing QR exported from MedCore or Universal WooCommerce plugin
        if (raw.startsWith("{")) {
            return runCatching {
                val obj = JSONObject(raw)
                val siteName = obj.optString("site_name", obj.optString("name", "Paired Site"))
                val url = obj.optString("webhook_url", obj.optString("base_url", obj.optString("url", "")))
                val key = obj.optString("secret_key", obj.optString("sms_key", obj.optString("key", "")))
                val engineRaw = obj.optString("engine", obj.optString("type", "MEDCORE")).uppercase()
                val engine = when {
                    engineRaw.contains("WOO") -> SiteEngineType.WOOCOMMERCE
                    engineRaw.contains("CUSTOM") -> SiteEngineType.CUSTOM
                    else -> SiteEngineType.MEDCORE
                }
                if (url.isBlank() || key.isBlank()) null
                else SiteConfig(name = siteName, engineType = engine, baseUrl = url, secretKey = key)
            }.getOrNull()
        }

        // Format 2: URI medcore://pair?... or https://...?...
        if (raw.contains("://")) {
            return runCatching {
                val uri = Uri.parse(raw)
                val url = uri.getQueryParameter("url") ?: uri.getQueryParameter("base_url") ?: return@runCatching null
                val key = uri.getQueryParameter("key") ?: uri.getQueryParameter("secret") ?: return@runCatching null
                val name = uri.getQueryParameter("name") ?: Uri.parse(url).host ?: "Paired Site"
                val engStr = (uri.getQueryParameter("engine") ?: "MEDCORE").uppercase()
                val engine = if (engStr.contains("WOO")) SiteEngineType.WOOCOMMERCE else SiteEngineType.MEDCORE
                SiteConfig(name = name, engineType = engine, baseUrl = url, secretKey = key)
            }.getOrNull()
        }

        return null
    }
}
