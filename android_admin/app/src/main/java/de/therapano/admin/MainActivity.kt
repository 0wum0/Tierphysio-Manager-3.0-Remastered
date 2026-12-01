package de.therapano.admin

import android.Manifest
import android.annotation.SuppressLint
import android.app.DownloadManager
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Bitmap
import android.graphics.Color
import android.graphics.drawable.GradientDrawable
import android.net.ConnectivityManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Environment
import android.os.Handler
import android.os.Looper
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.view.WindowManager
import android.webkit.CookieManager
import android.webkit.JavascriptInterface
import android.webkit.URLUtil
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.LinearLayout
import android.widget.TextView
import androidx.activity.OnBackPressedCallback
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.biometric.BiometricManager
import androidx.biometric.BiometricPrompt
import androidx.core.content.ContextCompat
import androidx.core.content.FileProvider
import androidx.core.splashscreen.SplashScreen.Companion.installSplashScreen
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.updatePadding
import com.google.android.material.bottomsheet.BottomSheetDialog
import com.google.android.material.materialswitch.MaterialSwitch
import de.therapano.admin.databinding.ActivityMainBinding
import java.io.File
import java.util.concurrent.Executors

class MainActivity : AppCompatActivity() {

    private lateinit var b: ActivityMainBinding
    private val base = BuildConfig.ADMIN_BASE_URL
    private val main = Handler(Looper.getMainLooper())
    private val io = Executors.newSingleThreadExecutor()
    private var fileCallback: ValueCallback<Array<Uri>>? = null
    private var cameraFile: File? = null
    private var suppressNav = false
    private var pausedAt = 0L
    private var locked = false
    private var failed = false

    private val pollTick = object : Runnable {
        override fun run() { refreshBadge(); main.postDelayed(this, 30_000) }
    }

    private val chooser = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { r ->
        var result: Array<Uri>? = WebChromeClient.FileChooserParams.parseResult(r.resultCode, r.data)
        if (result == null && r.resultCode == RESULT_OK) {
            cameraFile?.takeIf { it.exists() && it.length() > 0 }?.let {
                result = arrayOf(FileProvider.getUriForFile(this, "$packageName.files", it))
            }
        }
        fileCallback?.onReceiveValue(result); fileCallback = null; cameraFile = null
    }

    private val notifPermission = registerForActivityResult(ActivityResultContracts.RequestPermission()) { }

    override fun onCreate(savedInstanceState: Bundle?) {
        installSplashScreen()
        super.onCreate(savedInstanceState)
        WindowCompat.setDecorFitsSystemWindows(window, false)
        b = ActivityMainBinding.inflate(layoutInflater)
        setContentView(b.root)
        WindowCompat.getInsetsController(window, b.root).apply { isAppearanceLightStatusBars = false; isAppearanceLightNavigationBars = false }
        applySecureFlag()

        ViewCompat.setOnApplyWindowInsetsListener(b.root) { _, insets ->
            val bars = insets.getInsets(WindowInsetsCompat.Type.systemBars())
            val ime = insets.getInsets(WindowInsetsCompat.Type.ime())
            val imeOpen = insets.isVisible(WindowInsetsCompat.Type.ime())
            b.root.updatePadding(top = bars.top, bottom = if (imeOpen) ime.bottom else 0)
            b.bottomNav.updatePadding(bottom = bars.bottom)
            b.bottomNav.visibility = if (imeOpen || b.bottomNav.tag == "hidden") View.GONE else View.VISIBLE
            insets
        }

        setupWeb()
        setupNav()
        b.btnReload.setOnClickListener { reload() }
        b.btnRetry.setOnClickListener { reload() }
        b.btnUnlock.setOnClickListener { promptUnlock() }
        b.refresh.setColorSchemeResources(R.color.accent2, R.color.teal)
        b.refresh.setProgressBackgroundColorSchemeResource(R.color.surface2)
        b.refresh.setOnRefreshListener { reload() }

        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() { if (b.web.canGoBack()) b.web.goBack() else finish() }
        })

        if (Build.VERSION.SDK_INT >= 33 && Prefs.notificationsEnabled(this) &&
            ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
            notifPermission.launch(Manifest.permission.POST_NOTIFICATIONS)
        }

        if (savedInstanceState == null) loadPath(intent.getStringExtra("path") ?: "/admin") else b.web.restoreState(savedInstanceState)
        if (Prefs.biometricLock(this)) lockNow()
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        intent.getStringExtra("path")?.let { loadPath(it) }
    }

    override fun onSaveInstanceState(outState: Bundle) { super.onSaveInstanceState(outState); b.web.saveState(outState) }

    override fun onStart() {
        super.onStart()
        if (Prefs.biometricLock(this) && pausedAt > 0 && System.currentTimeMillis() - pausedAt > 30_000) lockNow()
    }

    override fun onResume() { super.onResume(); b.web.onResume(); main.post(pollTick) }
    override fun onPause() { super.onPause(); b.web.onPause(); pausedAt = System.currentTimeMillis(); main.removeCallbacks(pollTick); CookieManager.getInstance().flush() }
    override fun onDestroy() { main.removeCallbacksAndMessages(null); b.web.destroy(); super.onDestroy() }

    // ── WebView ────────────────────────────────────────────────────────────
    @SuppressLint("SetJavaScriptEnabled")
    private fun setupWeb() {
        val w = b.web
        w.setBackgroundColor(ContextCompat.getColor(this, R.color.ink))
        with(w.settings) {
            javaScriptEnabled = true; domStorageEnabled = true
            allowFileAccess = false; allowContentAccess = false
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
            setSupportZoom(false); builtInZoomControls = false; displayZoomControls = false
            loadWithOverviewMode = false; useWideViewPort = true
            setSupportMultipleWindows(false)
            mediaPlaybackRequiresUserGesture = true
            userAgentString = userAgentString + " TheraPanoAdminApp/" + BuildConfig.VERSION_NAME
            if (Build.VERSION.SDK_INT >= 33) isAlgorithmicDarkeningAllowed = false
        }
        // Android-WebView sendet sonst bei JEDER Anfrage "X-Requested-With: de.therapano.admin" – der Server hielt Seitenaufrufe dadurch für AJAX
        if (androidx.webkit.WebViewFeature.isFeatureSupported(androidx.webkit.WebViewFeature.REQUESTED_WITH_HEADER_ALLOW_LIST)) {
            androidx.webkit.WebSettingsCompat.setRequestedWithHeaderOriginAllowList(w.settings, emptySet())
        }
        CookieManager.getInstance().apply { setAcceptCookie(true); setAcceptThirdPartyCookies(w, false) }
        w.addJavascriptInterface(JsBridge(), "TPAdmin")

        w.webViewClient = object : WebViewClient() {
            override fun shouldOverrideUrlLoading(v: WebView, r: WebResourceRequest): Boolean {
                val u = r.url
                if (u.scheme == "https" && u.host == Uri.parse(base).host) return false
                try { startActivity(Intent(Intent.ACTION_VIEW, u)) } catch (_: ActivityNotFoundException) { }
                return true
            }
            override fun onPageStarted(v: WebView, url: String, f: Bitmap?) {
                failed = false; b.progress.visibility = View.VISIBLE; b.progress.setProgressCompat(8, true)
            }
            override fun onPageFinished(v: WebView, url: String) {
                b.progress.visibility = View.GONE; b.refresh.isRefreshing = false
                if (!failed) b.offline.visibility = View.GONE
                afterNavigation(url, v.title)
                v.evaluateJavascript(
                    "(function(){var r=document.getElementById('sb-root');if(!r||window.__tpObs)return;window.__tpObs=1;" +
                    "var f=function(){TPAdmin.bubbleOpen(r.classList.contains('is-open'))};" +
                    "new MutationObserver(f).observe(r,{attributes:true,attributeFilter:['class']});f();})();", null)
            }
            override fun onReceivedError(v: WebView, r: WebResourceRequest, e: WebResourceError) {
                if (r.isForMainFrame) { failed = true; b.offline.visibility = View.VISIBLE; b.refresh.isRefreshing = false; b.progress.visibility = View.GONE }
            }
            override fun onRenderProcessGone(v: WebView, d: android.webkit.RenderProcessGoneDetail): Boolean { recreate(); return true }
        }
        w.webChromeClient = object : WebChromeClient() {
            override fun onProgressChanged(v: WebView, p: Int) { if (b.progress.visibility == View.VISIBLE) b.progress.setProgressCompat(p.coerceAtLeast(8), true) }
            override fun onShowFileChooser(v: WebView, cb: ValueCallback<Array<Uri>>, p: FileChooserParams): Boolean {
                fileCallback?.onReceiveValue(null); fileCallback = cb
                val pick = p.createIntent()
                val extra = mutableListOf<Intent>()
                val cam = Intent(android.provider.MediaStore.ACTION_IMAGE_CAPTURE)
                if (cam.resolveActivity(packageManager) != null) {
                    cameraFile = File(cacheDir, "foto_${System.currentTimeMillis()}.jpg").also { it.createNewFile() }
                    cam.putExtra(android.provider.MediaStore.EXTRA_OUTPUT, FileProvider.getUriForFile(this@MainActivity, "$packageName.files", cameraFile!!))
                    cam.addFlags(Intent.FLAG_GRANT_WRITE_URI_PERMISSION or Intent.FLAG_GRANT_READ_URI_PERMISSION)
                    extra.add(cam)
                }
                val ch = Intent.createChooser(pick, "Datei wählen").putExtra(Intent.EXTRA_INITIAL_INTENTS, extra.toTypedArray())
                return try { chooser.launch(ch); true } catch (e: Exception) { fileCallback = null; false }
            }
        }
        w.setDownloadListener { url, ua, disp, mime, _ ->
            try {
                val name = URLUtil.guessFileName(url, disp, mime)
                val req = DownloadManager.Request(Uri.parse(url))
                    .setMimeType(mime).addRequestHeader("User-Agent", ua)
                    .addRequestHeader("Cookie", CookieManager.getInstance().getCookie(url) ?: "")
                    .setTitle(name).setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
                    .setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name)
                getSystemService(DownloadManager::class.java).enqueue(req)
                android.widget.Toast.makeText(this, "Download gestartet: $name", android.widget.Toast.LENGTH_SHORT).show()
            } catch (e: Exception) { try { startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(url))) } catch (_: Exception) { } }
        }
    }

    inner class JsBridge {
        @JavascriptInterface fun bubbleOpen(open: Boolean) { runOnUiThread { b.refresh.isEnabled = !open } }
    }

    private fun online(): Boolean {
        val cm = getSystemService(ConnectivityManager::class.java)
        val caps = cm.getNetworkCapabilities(cm.activeNetwork)
        return caps != null && caps.hasCapability(android.net.NetworkCapabilities.NET_CAPABILITY_INTERNET)
    }

    private fun loadPath(path: String) {
        if (!online()) { failed = true; b.offline.visibility = View.VISIBLE; pendingPath = path; return }
        b.offline.visibility = View.GONE
        b.web.loadUrl(base + path)
    }
    private var pendingPath: String? = null

    private fun reload() {
        if (!online()) { b.refresh.isRefreshing = false; failed = true; b.offline.visibility = View.VISIBLE; return }
        b.offline.visibility = View.GONE
        if (b.web.url.isNullOrBlank() || b.web.url == "about:blank") loadPath(pendingPath ?: "/admin") else b.web.reload()
    }

    // ── Navigation ─────────────────────────────────────────────────────────
    private fun setupNav() {
        b.bottomNav.setOnItemSelectedListener { item ->
            if (suppressNav) return@setOnItemSelectedListener true
            when (item.itemId) {
                R.id.nav_dashboard -> loadPath("/admin")
                R.id.nav_tenants -> loadPath("/admin/tenants")
                R.id.nav_support -> loadPath("/admin/feedback")
                R.id.nav_invoices -> loadPath("/admin/invoices")
                R.id.nav_more -> { showMore(); return@setOnItemSelectedListener false }
            }
            true
        }
        b.bottomNav.setOnItemReselectedListener { item ->
            when (item.itemId) {
                R.id.nav_dashboard -> loadPath("/admin"); R.id.nav_tenants -> loadPath("/admin/tenants")
                R.id.nav_support -> loadPath("/admin/feedback"); R.id.nav_invoices -> loadPath("/admin/invoices")
                R.id.nav_more -> showMore()
            }
        }
    }

    private fun afterNavigation(url: String, title: String?) {
        val path = Uri.parse(url).path ?: ""
        val onLogin = path.startsWith("/admin/login") || path.startsWith("/admin/forgot") || path.startsWith("/admin/reset")
        b.bottomNav.tag = if (onLogin) "hidden" else null
        b.bottomNav.visibility = if (onLogin) View.GONE else View.VISIBLE
        b.header.visibility = if (onLogin) View.GONE else View.VISIBLE
        val id = when {
            path == "/admin" || path == "/admin/" -> R.id.nav_dashboard
            path.startsWith("/admin/tenants") -> R.id.nav_tenants
            path.startsWith("/admin/feedback") -> R.id.nav_support
            path.startsWith("/admin/invoices") -> R.id.nav_invoices
            else -> R.id.nav_more
        }
        suppressNav = true; b.bottomNav.selectedItemId = id; suppressNav = false
        val t = (title ?: "").substringBefore(" – ").substringBefore(" | ").trim()
        b.title.text = if (t.isBlank() || t.startsWith("http")) getString(R.string.app_name) else t
        b.subtitle.text = "TheraPano Verwaltung"
        if (!onLogin) refreshBadge()
    }

    private fun refreshBadge() {
        io.execute {
            val w = Api.fetchWaiting() ?: return@execute
            Prefs.setLastWaiting(this, w.count)
            main.post {
                if (isFinishing) return@post
                val badge = b.bottomNav.getOrCreateBadge(R.id.nav_support)
                badge.backgroundColor = ContextCompat.getColor(this, R.color.red)
                badge.badgeTextColor = Color.WHITE
                badge.isVisible = w.count > 0; badge.number = w.count
            }
        }
    }

    // ── „Mehr"-Menü ────────────────────────────────────────────────────────
    private data class Tile(val emoji: String, val label: String, val path: String)

    private val tiles = listOf(
        Tile("📈", "Umsatz", "/admin/revenue"), Tile("📦", "Abo-Pläne", "/admin/plans"), Tile("🧩", "Feature-Gating", "/admin/features"),
        Tile("📥", "Daten-Import", "/admin/migration"), Tile("🔔", "Benachrichtigungen", "/admin/notifications"), Tile("📣", "Massen-Nachricht", "/admin/feedback/broadcast"),
        Tile("⏱", "Cron-Monitoring", "/admin/cron-monitoring"), Tile("🛠", "Praxis-Cron", "/admin/praxis-cron"), Tile("🧾", "Audit-Log", "/admin/audit-log"),
        Tile("📜", "Dokumente", "/admin/legal"), Tile("🤖", "KI-Einstellungen", "/admin/ai-settings"), Tile("📅", "Google-Kalender", "/admin/google-settings"),
        Tile("💳", "Zahlungen", "/admin/payment-settings"), Tile("⬆️", "Updates", "/admin/updates"), Tile("⚙️", "Einstellungen", "/admin/settings"),
        Tile("📤", "Steuer-Export", "/admin/invoices/tax-export"), Tile("🧮", "DATEV-Export", "/admin/invoices/datev-export"),
    )

    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()

    private fun showMore() {
        val dlg = BottomSheetDialog(this)
        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; setPadding(dp(18), dp(10), dp(18), dp(24))
            background = GradientDrawable().apply { setColor(ContextCompat.getColor(context, R.color.surface)); cornerRadii = floatArrayOf(dp(28).toFloat(), dp(28).toFloat(), dp(28).toFloat(), dp(28).toFloat(), 0f, 0f, 0f, 0f) }
        }
        root.addView(View(this).apply { background = GradientDrawable().apply { setColor(ContextCompat.getColor(context, R.color.line)); cornerRadius = dp(3).toFloat() } },
            LinearLayout.LayoutParams(dp(44), dp(5)).apply { gravity = Gravity.CENTER_HORIZONTAL; bottomMargin = dp(14) })
        root.addView(label("Alle Bereiche", 20f, R.color.tx, bold = true))
        root.addView(label("Die komplette SaaS-Verwaltung", 13f, R.color.tx2).apply { setPadding(0, 0, 0, dp(12)) })

        val grid = android.widget.GridLayout(this).apply { columnCount = 3 }
        tiles.forEach { t ->
            val cell = LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER; setPadding(dp(6), dp(14), dp(6), dp(12))
                background = ContextCompat.getDrawable(context, R.drawable.bg_tile)
                isClickable = true; isFocusable = true
                foreground = ContextCompat.getDrawable(context, android.R.drawable.list_selector_background)
                setOnClickListener { dlg.dismiss(); loadPath(t.path) }
            }
            cell.addView(TextView(this).apply { text = t.emoji; textSize = 24f; gravity = Gravity.CENTER })
            cell.addView(TextView(this).apply {
                text = t.label; textSize = 12f; gravity = Gravity.CENTER; maxLines = 2
                setTextColor(ContextCompat.getColor(context, R.color.tx)); setPadding(0, dp(6), 0, 0)
            })
            grid.addView(cell, android.widget.GridLayout.LayoutParams(
                android.widget.GridLayout.spec(android.widget.GridLayout.UNDEFINED, 1f), android.widget.GridLayout.spec(android.widget.GridLayout.UNDEFINED, 1f)
            ).apply { width = 0; height = ViewGroup.LayoutParams.WRAP_CONTENT; setMargins(dp(4), dp(4), dp(4), dp(4)) })
        }
        val scroll = android.widget.ScrollView(this).apply { addView(LinearLayout(context).apply {
            orientation = LinearLayout.VERTICAL
            addView(grid)
            addView(label("App", 13f, R.color.tx2, bold = true).apply { setPadding(0, dp(18), 0, dp(6)) })
            addView(switchRow("Support-Benachrichtigungen", Prefs.notificationsEnabled(context)) { on ->
                Prefs.setNotificationsEnabled(context, on); App.schedulePoller(context)
                if (on && Build.VERSION.SDK_INT >= 33) notifPermission.launch(Manifest.permission.POST_NOTIFICATIONS)
            })
            addView(switchRow("Mit Biometrie sperren", Prefs.biometricLock(context)) { on ->
                if (on && BiometricManager.from(context).canAuthenticate(AUTH) != BiometricManager.BIOMETRIC_SUCCESS) {
                    android.widget.Toast.makeText(context, "Auf diesem Gerät ist keine Bildschirmsperre eingerichtet.", android.widget.Toast.LENGTH_LONG).show()
                } else { Prefs.setBiometricLock(context, on); applySecureFlag() }
            })
            addView(actionRow("🌐  Im Browser öffnen", R.color.tx) { dlg.dismiss(); startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(b.web.url ?: (base + "/admin")))) })
            addView(actionRow("🚪  Abmelden", R.color.red) { dlg.dismiss(); Prefs.setLastWaiting(this@MainActivity, 0); loadPath("/admin/logout") })
            addView(label("TheraPano Admin ${BuildConfig.VERSION_NAME}", 11f, R.color.tx2).apply { gravity = Gravity.CENTER; setPadding(0, dp(14), 0, 0) })
        }) }
        root.addView(scroll)
        dlg.setContentView(root)
        dlg.setOnShowListener { (root.parent as? View)?.setBackgroundColor(Color.TRANSPARENT); dlg.behavior.state = com.google.android.material.bottomsheet.BottomSheetBehavior.STATE_EXPANDED; dlg.behavior.skipCollapsed = true }
        dlg.show()
    }

    private fun label(text: String, size: Float, color: Int, bold: Boolean = false) = TextView(this).apply {
        this.text = text; textSize = size; setTextColor(ContextCompat.getColor(context, color)); if (bold) setTypeface(typeface, android.graphics.Typeface.BOLD)
    }

    private fun switchRow(text: String, checked: Boolean, onChange: (Boolean) -> Unit) = LinearLayout(this).apply {
        orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL; setPadding(0, dp(4), 0, dp(4))
        addView(TextView(context).apply { this.text = text; textSize = 15f; setTextColor(ContextCompat.getColor(context, R.color.tx)) }, LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f))
        addView(MaterialSwitch(context).apply { isChecked = checked; setOnCheckedChangeListener { _, v -> onChange(v) } })
    }

    private fun actionRow(text: String, color: Int, click: () -> Unit) = TextView(this).apply {
        this.text = text; textSize = 15f; setTextColor(ContextCompat.getColor(context, color)); setPadding(0, dp(14), 0, dp(14))
        isClickable = true; setOnClickListener { click() }
    }

    // ── Sperre (Biometrie / Geräte-PIN) ────────────────────────────────────
    private val AUTH = BiometricManager.Authenticators.BIOMETRIC_WEAK or BiometricManager.Authenticators.DEVICE_CREDENTIAL

    private fun applySecureFlag() {
        if (Prefs.biometricLock(this)) window.addFlags(WindowManager.LayoutParams.FLAG_SECURE) else window.clearFlags(WindowManager.LayoutParams.FLAG_SECURE)
    }

    private fun lockNow() {
        if (BiometricManager.from(this).canAuthenticate(AUTH) != BiometricManager.BIOMETRIC_SUCCESS) return
        locked = true; b.lock.visibility = View.VISIBLE
        promptUnlock()
    }

    private fun promptUnlock() {
        val prompt = BiometricPrompt(this, ContextCompat.getMainExecutor(this), object : BiometricPrompt.AuthenticationCallback() {
            override fun onAuthenticationSucceeded(result: BiometricPrompt.AuthenticationResult) { locked = false; b.lock.visibility = View.GONE }
        })
        prompt.authenticate(BiometricPrompt.PromptInfo.Builder()
            .setTitle("TheraPano Admin entsperren").setSubtitle("Bestätige, dass du es bist")
            .setAllowedAuthenticators(AUTH).build())
    }
}
