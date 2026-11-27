package com.orbitsoftware.liquidityhub

import android.Manifest
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.PowerManager
import android.provider.Settings
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.compose.setContent
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.core.content.ContextCompat
import com.journeyapps.barcodescanner.ScanContract
import com.journeyapps.barcodescanner.ScanOptions
import com.orbitsoftware.liquidityhub.data.ForwardLogEntry
import com.orbitsoftware.liquidityhub.data.HubRepository
import com.orbitsoftware.liquidityhub.data.SiteConfig
import com.orbitsoftware.liquidityhub.data.SiteEngineType
import com.orbitsoftware.liquidityhub.network.GatewayApiClient
import com.orbitsoftware.liquidityhub.service.GatewayMonitorService
import com.orbitsoftware.liquidityhub.service.PaymentNotificationListenerService
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.text.SimpleDateFormat
import java.util.*

class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (HubRepository.isHubActive(this) && HubRepository.getSites(this).any { it.enabled }) {
            GatewayMonitorService.startService(this)
        }
        setContent {
            OrbitLiquidityHubTheme {
                OrbitHubApp()
            }
        }
    }
}

@Composable
fun OrbitLiquidityHubTheme(content: @Composable () -> Unit) {
    val scheme = darkColorScheme(
        primary = Color(0xFF6366F1),
        secondary = Color(0xFF10B981),
        background = Color(0xFF070B14),
        surface = Color(0xFF0F172A),
        surfaceVariant = Color(0xFF1E293B),
        onBackground = Color(0xFFF8FAFC),
        onSurface = Color(0xFFF8FAFC)
    )
    MaterialTheme(colorScheme = scheme, content = content)
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun OrbitHubApp() {
    val ctx = LocalContext.current
    val scope = rememberCoroutineScope()

    var currentTab by remember { mutableIntStateOf(0) }
    var hubActive by remember { mutableStateOf(HubRepository.isHubActive(ctx)) }
    var sites by remember { mutableStateOf(HubRepository.getSites(ctx)) }
    var logs by remember { mutableStateOf(HubRepository.getLogs(ctx)) }
    var queuedCount by remember { mutableIntStateOf(HubRepository.countQueued(ctx)) }
    var totalForwarded by remember { mutableIntStateOf(HubRepository.getTotalForwarded(ctx)) }
    var showAddDialog by remember { mutableStateOf(false) }
    var editingSite by remember { mutableStateOf<SiteConfig?>(null) }

    fun refreshAll() {
        sites = HubRepository.getSites(ctx)
        logs = HubRepository.getLogs(ctx)
        queuedCount = HubRepository.countQueued(ctx)
        totalForwarded = HubRepository.getTotalForwarded(ctx)
    }

    LaunchedEffect(Unit) {
        while (true) {
            refreshAll()
            delay(3000)
        }
    }

    val permLauncher = rememberLauncherForActivityResult(
        ActivityResultContracts.RequestMultiplePermissions()
    ) { refreshAll() }

    Scaffold(
        topBar = {
            TopAppBar(
                title = {
                    Column {
                        Text("Orbit Liquidity Hub v2.0", fontWeight = FontWeight.Black, fontSize = 18.sp)
                        Text(
                            "Multi-Site Payment Gateway • MedCore & WooCommerce",
                            fontSize = 11.sp,
                            color = Color(0xFF94A3B8)
                        )
                    }
                },
                actions = {
                    Switch(
                        checked = hubActive,
                        onCheckedChange = { checked ->
                            hubActive = checked
                            HubRepository.setHubActive(ctx, checked)
                            if (checked) GatewayMonitorService.startService(ctx)
                        }
                    )
                },
                colors = TopAppBarDefaults.topAppBarColors(
                    containerColor = Color(0xFF0F172A),
                    titleContentColor = Color.White
                )
            )
        },
        floatingActionButton = {
            if (currentTab == 1) {
                FloatingActionButton(
                    onClick = {
                        editingSite = null
                        showAddDialog = true
                    },
                    containerColor = Color(0xFF6366F1)
                ) {
                    Icon(Icons.Default.Add, contentDescription = "Add Site", tint = Color.White)
                }
            }
        },
        bottomBar = {
            NavigationBar(containerColor = Color(0xFF0F172A)) {
                NavigationBarItem(
                    selected = currentTab == 0,
                    onClick = { currentTab = 0 },
                    icon = { Icon(Icons.Default.Dashboard, null) },
                    label = { Text("Dashboard") }
                )
                NavigationBarItem(
                    selected = currentTab == 1,
                    onClick = { currentTab = 1 },
                    icon = { Icon(Icons.Default.Hub, null) },
                    label = { Text("Sites (${sites.size})") }
                )
                NavigationBarItem(
                    selected = currentTab == 2,
                    onClick = { currentTab = 2 },
                    icon = { Icon(Icons.Default.ReceiptLong, null) },
                    label = { Text("Logs (${logs.size})") }
                )
            }
        }
    ) { pad ->
        Box(modifier = Modifier.fillMaxSize().padding(pad)) {
            when (currentTab) {
                0 -> DashboardTab(
                    ctx = ctx,
                    sites = sites,
                    queuedCount = queuedCount,
                    totalForwarded = totalForwarded,
                    hubActive = hubActive,
                    onRequestPerms = {
                        val req = mutableListOf(
                            Manifest.permission.RECEIVE_SMS,
                            Manifest.permission.READ_SMS,
                            Manifest.permission.READ_PHONE_STATE,
                            Manifest.permission.CAMERA
                        )
                        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                            req.add(Manifest.permission.POST_NOTIFICATIONS)
                        }
                        permLauncher.launch(req.toTypedArray())
                    },
                    onHeartbeatNow = {
                        GatewayMonitorService.triggerHeartbeatNow(ctx)
                        Toast.makeText(ctx, "Sending Heartbeat to all sites...", Toast.LENGTH_SHORT).show()
                    },
                    onAddSiteQuick = {
                        editingSite = null
                        showAddDialog = true
                    }
                )
                1 -> SitesTab(
                    ctx = ctx,
                    sites = sites,
                    onToggleSite = { s, en ->
                        HubRepository.upsertSite(ctx, s.copy(enabled = en))
                        refreshAll()
                    },
                    onEditSite = { s ->
                        editingSite = s
                        showAddDialog = true
                    },
                    onDeleteSite = { s ->
                        HubRepository.deleteSite(ctx, s.id)
                        refreshAll()
                    },
                    onTestSite = { s ->
                        scope.launch {
                            val (ok, msg) = withContext(Dispatchers.IO) {
                                GatewayApiClient.sendHeartbeatForSite(ctx, s)
                            }
                            Toast.makeText(ctx, if (ok) "Connected: $msg" else "Error: $msg", Toast.LENGTH_LONG).show()
                            refreshAll()
                        }
                    }
                )
                2 -> LogsTab(
                    logs = logs,
                    onClear = {
                        HubRepository.clearLogs(ctx)
                        refreshAll()
                    }
                )
            }
        }
    }

    if (showAddDialog) {
        SiteEditorDialog(
            initial = editingSite,
            onDismiss = { showAddDialog = false },
            onSave = { saved ->
                HubRepository.upsertSite(ctx, saved)
                GatewayMonitorService.startService(ctx)
                refreshAll()
                showAddDialog = false
            }
        )
    }
}

@Composable
fun DashboardTab(
    ctx: Context,
    sites: List<SiteConfig>,
    queuedCount: Int,
    totalForwarded: Int,
    hubActive: Boolean,
    onRequestPerms: () -> Unit,
    onHeartbeatNow: () -> Unit,
    onAddSiteQuick: () -> Unit
) {
    val smsGranted = ContextCompat.checkSelfPermission(ctx, Manifest.permission.RECEIVE_SMS) == PackageManager.PERMISSION_GRANTED
    val notifEnabled = isNotificationServiceEnabled(ctx)
    val pm = ctx.getSystemService(Context.POWER_SERVICE) as? PowerManager
    val batteryIgnored = pm?.isIgnoringBatteryOptimizations(ctx.packageName) ?: false

    LazyColumn(
        modifier = Modifier.fillMaxSize().padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        item {
            Card(
                colors = CardDefaults.cardColors(containerColor = Color(0xFF0F172A)),
                shape = RoundedCornerShape(18.dp)
            ) {
                Column(modifier = Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.SpaceBetween,
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Text(
                            if (hubActive) "GATEWAY HUB ONLINE" else "GATEWAY PAUSED",
                            color = if (hubActive) Color(0xFF10B981) else Color(0xFFF59E0B),
                            fontWeight = FontWeight.Black,
                            fontFamily = FontFamily.Monospace
                        )
                        Text("ID: ${HubRepository.getDeviceId(ctx)}", fontSize = 11.sp, color = Color(0xFF94A3B8), fontFamily = FontFamily.Monospace)
                    }

                    Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        StatChip("Active Sites", sites.count { it.enabled }.toString(), Modifier.weight(1f))
                        StatChip("Forwarded", totalForwarded.toString(), Modifier.weight(1f))
                        StatChip("Offline Queue", queuedCount.toString(), Modifier.weight(1f))
                    }

                    Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        Button(onClick = onAddSiteQuick, modifier = Modifier.weight(1f)) {
                            Icon(Icons.Default.QrCodeScanner, null, modifier = Modifier.size(16.dp))
                            Spacer(Modifier.width(6.dp))
                            Text("Pair Site QR")
                        }
                        OutlinedButton(onClick = onHeartbeatNow, modifier = Modifier.weight(1f)) {
                            Icon(Icons.Default.Sync, null, modifier = Modifier.size(16.dp))
                            Spacer(Modifier.width(6.dp))
                            Text("Ping Sites")
                        }
                    }
                }
            }
        }

        item {
            Text("Permissions & Background Reliability", fontWeight = FontWeight.Bold, fontSize = 14.sp)
        }

        item {
            PermissionRowCard(
                title = "SMS & Dual-SIM Listener",
                ok = smsGranted,
                btnLabel = if (smsGranted) "Granted" else "Grant SMS",
                onClick = onRequestPerms
            )
        }
        item {
            PermissionRowCard(
                title = "InstaPay / App Notification Listener",
                ok = notifEnabled,
                btnLabel = if (notifEnabled) "Enabled" else "Open Settings",
                onClick = {
                    ctx.startActivity(Intent(Settings.ACTION_NOTIFICATION_LISTENER_SETTINGS))
                }
            )
        }
        item {
            PermissionRowCard(
                title = "Unrestricted Battery (24/7 Service)",
                ok = batteryIgnored,
                btnLabel = if (batteryIgnored) "Unrestricted" else "Allow Always",
                onClick = {
                    runCatching {
                        val i = Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS).apply {
                            data = Uri.parse("package:${ctx.packageName}")
                        }
                        ctx.startActivity(i)
                    }
                }
            )
        }

        item {
            Card(
                colors = CardDefaults.cardColors(containerColor = Color(0xFF111827)),
                shape = RoundedCornerShape(16.dp),
                modifier = Modifier.fillMaxWidth().clickable {
                    ctx.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse("https://orbitsoftware.xyz")))
                }
            ) {
                Row(
                    modifier = Modifier.padding(16.dp).fillMaxWidth(),
                    horizontalArrangement = Arrangement.SpaceBetween,
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    Column {
                        Text("Developed by Orbit Software", fontWeight = FontWeight.Black, color = Color(0xFF38BDF8))
                        Text("https://orbitsoftware.xyz • Click to visit", fontSize = 12.sp, color = Color(0xFF94A3B8))
                    }
                    Icon(Icons.Default.OpenInNew, null, tint = Color(0xFF38BDF8))
                }
            }
        }
    }
}

@Composable
fun StatChip(label: String, valText: String, modifier: Modifier) {
    Column(
        modifier = modifier
            .background(Color(0xFF1E293B), RoundedCornerShape(12.dp))
            .padding(10.dp),
        horizontalAlignment = Alignment.CenterHorizontally
    ) {
        Text(valText, fontWeight = FontWeight.Black, fontSize = 18.sp, fontFamily = FontFamily.Monospace, color = Color.White)
        Text(label, fontSize = 11.sp, color = Color(0xFF94A3B8))
    }
}

@Composable
fun PermissionRowCard(title: String, ok: Boolean, btnLabel: String, onClick: () -> Unit) {
    Card(colors = CardDefaults.cardColors(containerColor = Color(0xFF0F172A)), shape = RoundedCornerShape(14.dp)) {
        Row(
            modifier = Modifier.fillMaxWidth().padding(14.dp),
            horizontalArrangement = Arrangement.SpaceBetween,
            verticalAlignment = Alignment.CenterVertically
        ) {
            Row(verticalAlignment = Alignment.CenterVertically, modifier = Modifier.weight(1f)) {
                Icon(
                    if (ok) Icons.Default.CheckCircle else Icons.Default.Warning,
                    null,
                    tint = if (ok) Color(0xFF10B981) else Color(0xFFF59E0B)
                )
                Spacer(Modifier.width(10.dp))
                Text(title, fontSize = 13.sp, fontWeight = FontWeight.Bold)
            }
            TextButton(onClick = onClick) {
                Text(btnLabel, fontWeight = FontWeight.Bold)
            }
        }
    }
}

@Composable
fun SitesTab(
    ctx: Context,
    sites: List<SiteConfig>,
    onToggleSite: (SiteConfig, Boolean) -> Unit,
    onEditSite: (SiteConfig) -> Unit,
    onDeleteSite: (SiteConfig) -> Unit,
    onTestSite: (SiteConfig) -> Unit
) {
    if (sites.isEmpty()) {
        Box(modifier = Modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
            Text("No sites connected yet. Tap + to scan QR or add site.", color = Color(0xFF94A3B8))
        }
        return
    }
    LazyColumn(
        modifier = Modifier.fillMaxSize().padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        items(sites, key = { it.id }) { s ->
            Card(colors = CardDefaults.cardColors(containerColor = Color(0xFF0F172A)), shape = RoundedCornerShape(16.dp)) {
                Column(modifier = Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Row(
                        modifier = Modifier.fillMaxWidth(),
                        horizontalArrangement = Arrangement.SpaceBetween,
                        verticalAlignment = Alignment.CenterVertically
                    ) {
                        Column(modifier = Modifier.weight(1f)) {
                            Text(s.name, fontWeight = FontWeight.Black, fontSize = 15.sp)
                            Text("${s.engineType.label} • ${s.simFilter}", fontSize = 11.sp, color = Color(0xFF38BDF8))
                        }
                        Switch(checked = s.enabled, onCheckedChange = { onToggleSite(s, it) })
                    }
                    Text(
                        s.baseUrl,
                        fontSize = 11.sp,
                        fontFamily = FontFamily.Monospace,
                        color = Color(0xFF94A3B8),
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis
                    )
                    Text(
                        "Status: ${s.lastStatus} • Matched: ${s.totalMatched}",
                        fontSize = 11.sp,
                        color = Color(0xFF10B981)
                    )
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        OutlinedButton(onClick = { onTestSite(s) }, contentPadding = PaddingValues(horizontal = 12.dp, vertical = 4.dp)) {
                            Text("Test Ping", fontSize = 12.sp)
                        }
                        OutlinedButton(onClick = { onEditSite(s) }, contentPadding = PaddingValues(horizontal = 12.dp, vertical = 4.dp)) {
                            Text("Edit", fontSize = 12.sp)
                        }
                        TextButton(onClick = { onDeleteSite(s) }) {
                            Text("Delete", color = Color(0xFFF87171), fontSize = 12.sp)
                        }
                    }
                }
            }
        }
    }
}

@Composable
fun LogsTab(logs: List<ForwardLogEntry>, onClear: () -> Unit) {
    val fmt = remember { SimpleDateFormat("HH:mm:ss dd/MM", Locale.US) }
    Column(modifier = Modifier.fillMaxSize().padding(16.dp)) {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.SpaceBetween,
            verticalAlignment = Alignment.CenterVertically
        ) {
            Text("Forwarded Activity Stream", fontWeight = FontWeight.Bold)
            TextButton(onClick = onClear) { Text("Clear Logs") }
        }
        LazyColumn(verticalArrangement = Arrangement.spacedBy(8.dp)) {
            items(logs, key = { it.id }) { log ->
                val badgeColor = when (log.resultStatus.lowercase()) {
                    "matched" -> Color(0xFF10B981)
                    "claimed_elsewhere" -> Color(0xFFF59E0B)
                    "error" -> Color(0xFFEF4444)
                    else -> Color(0xFF64748B)
                }
                Card(colors = CardDefaults.cardColors(containerColor = Color(0xFF0F172A)), shape = RoundedCornerShape(14.dp)) {
                    Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
                            Text("[${log.sourceType.uppercase()}] ${log.siteName}", fontWeight = FontWeight.Bold, fontSize = 12.sp)
                            Text(log.resultStatus.uppercase(), color = badgeColor, fontWeight = FontWeight.Black, fontSize = 11.sp)
                        }
                        Text("${log.sender}: ${log.messagePreview}", fontSize = 12.sp, color = Color(0xFFCBD5E1), maxLines = 2)
                        Text(
                            "Ref: ${log.refNumber.ifBlank { "—" }} • Smart: ${log.smartCode.ifBlank { "—" }} • ${fmt.format(Date(log.timestampMs))}",
                            fontSize = 10.sp,
                            fontFamily = FontFamily.Monospace,
                            color = Color(0xFF94A3B8)
                        )
                    }
                }
            }
        }
    }
}

@Composable
fun SiteEditorDialog(
    initial: SiteConfig?,
    onDismiss: () -> Unit,
    onSave: (SiteConfig) -> Unit
) {
    val ctx = LocalContext.current
    var name by remember { mutableStateOf(initial?.name ?: "") }
    var baseUrl by remember { mutableStateOf(initial?.baseUrl ?: "") }
    var secretKey by remember { mutableStateOf(initial?.secretKey ?: "") }
    var engineType by remember { mutableStateOf(initial?.engineType ?: SiteEngineType.MEDCORE) }
    var simFilter by remember { mutableStateOf(initial?.simFilter ?: "ALL") }
    var pasteJson by remember { mutableStateOf("") }

    val qrLauncher = rememberLauncherForActivityResult(ScanContract()) { res ->
        val txt = res?.contents ?: return@rememberLauncherForActivityResult
        val parsed = HubRepository.parsePairingPayload(txt)
        if (parsed != null) {
            name = parsed.name
            baseUrl = parsed.baseUrl
            secretKey = parsed.secretKey
            engineType = parsed.engineType
            Toast.makeText(ctx, "QR Paired: ${parsed.name}", Toast.LENGTH_SHORT).show()
        } else {
            Toast.makeText(ctx, "Unrecognized QR pairing payload", Toast.LENGTH_SHORT).show()
        }
    }

    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(if (initial == null) "Connect New Website" else "Edit Site") },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                Button(
                    onClick = {
                        val opts = ScanOptions().apply {
                            setDesiredBarcodeFormats(ScanOptions.QR_CODE)
                            setPrompt("Scan QR code from MedCore or WooCommerce Admin")
                            setBeepEnabled(true)
                        }
                        qrLauncher.launch(opts)
                    },
                    modifier = Modifier.fillMaxWidth()
                ) {
                    Icon(Icons.Default.QrCodeScanner, null)
                    Spacer(Modifier.width(6.dp))
                    Text("Scan Pairing QR Code")
                }

                OutlinedTextField(
                    value = pasteJson,
                    onValueChange = { raw ->
                        pasteJson = raw
                        HubRepository.parsePairingPayload(raw)?.let { p ->
                            name = p.name
                            baseUrl = p.baseUrl
                            secretKey = p.secretKey
                            engineType = p.engineType
                        }
                    },
                    label = { Text("Or Paste Pairing JSON / URL") },
                    singleLine = true
                )

                OutlinedTextField(value = name, onValueChange = { name = it }, label = { Text("Site Label") }, singleLine = true)
                OutlinedTextField(
                    value = baseUrl,
                    onValueChange = { baseUrl = it },
                    label = { Text("Base URL (https://example.com/wp-json/lp-crypto/v1)") },
                    singleLine = true
                )
                OutlinedTextField(value = secretKey, onValueChange = { secretKey = it }, label = { Text("Secret X-LP-SMS-Key") }, singleLine = true)

                Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    SiteEngineType.entries.forEach { t ->
                        FilterChip(
                            selected = engineType == t,
                            onClick = { engineType = t },
                            label = { Text(t.name, fontSize = 10.sp) }
                        )
                    }
                }
                Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    listOf("ALL", "SIM1", "SIM2").forEach { sim ->
                        FilterChip(
                            selected = simFilter == sim,
                            onClick = { simFilter = sim },
                            label = { Text(sim, fontSize = 10.sp) }
                        )
                    }
                }
            }
        },
        confirmButton = {
            Button(
                onClick = {
                    if (name.isBlank() || baseUrl.isBlank() || secretKey.isBlank()) {
                        Toast.makeText(ctx, "All fields required", Toast.LENGTH_SHORT).show()
                        return@Button
                    }
                    onSave(
                        (initial ?: SiteConfig(name = name, baseUrl = baseUrl, secretKey = secretKey)).copy(
                            name = name.trim(),
                            baseUrl = baseUrl.trim(),
                            secretKey = secretKey.trim(),
                            engineType = engineType,
                            simFilter = simFilter
                        )
                    )
                }
            ) {
                Text("Save Site")
            }
        },
        dismissButton = {
            TextButton(onClick = onDismiss) { Text("Cancel") }
        }
    )
}

fun isNotificationServiceEnabled(context: Context): Boolean {
    val pkgName = context.packageName
    val flat = Settings.Secure.getString(context.contentResolver, "enabled_notification_listeners") ?: return false
    val cn = ComponentName(pkgName, PaymentNotificationListenerService::class.java.name).flattenToString()
    return flat.split(":").any { it.equals(cn, ignoreCase = true) || it.contains(pkgName) }
}
