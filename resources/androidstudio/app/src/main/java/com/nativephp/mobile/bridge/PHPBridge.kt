@file:Suppress("DEPRECATION")

package com.nativephp.mobile.bridge

import android.content.Context
import android.util.Log
import android.webkit.CookieManager
import org.json.JSONObject
import java.util.concurrent.ConcurrentHashMap
import com.nativephp.mobile.network.CapturedBody
import com.nativephp.mobile.network.PHPRequest
import com.nativephp.mobile.security.LaravelCookieStore
import kotlin.concurrent.withLock
import com.nativephp.mobile.utils.NativeLog

class PHPBridge(private val context: Context) {
    private var lastPostData: String? = null
    private val requestDataMap = ConcurrentHashMap<String, String>()

    // Request bodies the page's JS handed over, waiting for the matching
    // request in shouldInterceptRequest. Keyed by X-NativePHP-Req-Id, or by
    // URL and path for form submits. Unclaimed bodies (an aborted fetch, a
    // prevented submit) expire, and the total size is capped.
    private class StoredBody(val body: CapturedBody, val storedAt: Long)
    private val postDataByKey = ConcurrentHashMap<String, StoredBody>()

    private val nativePhpScript: String
        get() = "${getLaravelPath()}/vendor/nativephp/mobile/bootstrap/android/native.php"

    /**
     * Serves this bridge's requests on a dedicated per-webview PHP context
     * instead of phpExecutor — REQUIRED for php-mode webviews embedded in
     * native screens, where phpExecutor is parked inside the screen's
     * event-loop dispatch and would never answer.
     */
    var dedicatedWebviewRuntime: WebviewPHPRuntime? = null

    internal val webviewBootstrapScript: String
        get() = "${getLaravelPath()}/vendor/nativephp/mobile/bootstrap/android/persistent.php"

    internal val webviewNativeScript: String
        get() = nativePhpScript

    private val persistentBootstrapScript: String
        get() = "${getLaravelPath()}/vendor/nativephp/mobile/bootstrap/android/persistent.php"

    private val workerBootstrapScript: String
        get() = "${getLaravelPath()}/vendor/nativephp/mobile/bootstrap/android/persistent.php"

    external fun nativeExecuteScript(filename: String): String
    external fun nativeSetEnv(name: String, value: String, overwrite: Int): Int
    external fun runArtisanCommand(command: String): String
    external fun initialize()
    external fun setRequestInfo(method: String, uri: String, postData: String?)
    external fun getLaravelPublicPath(): String
    external fun getLaravelRootPath(): String
    external fun shutdown()
    external fun nativeRuntimeInit()
    external fun nativeRuntimeShutdown()
    external fun nativeHandleRequest(
        method: String,
        uri: String,
        postData: String?,
        scriptPath: String
    ): String
    external fun nativeHandleRequestOnce(
        method: String,
        uri: String,
        postData: String?,
        scriptPath: String
    ): String

    // Persistent runtime JNI methods
    external fun nativePersistentBoot(bootstrapPath: String): Int
    external fun nativePersistentDispatch(
        method: String,
        uri: String,
        postData: String?,
        scriptPath: String
    ): String
    external fun nativePersistentArtisan(command: String): String
    external fun nativePersistentShutdown()

    // Worker (background queue) JNI methods — runs on a separate thread with its own TSRM context
    external fun nativeWorkerBoot(bootstrapPath: String): Int
    external fun nativeWorkerArtisan(command: String): String
    external fun nativeWorkerShutdown()

    // Ephemeral runtime JNI methods — generic background TSRM context for plugin use
    external fun nativeEphemeralBoot(bootstrapPath: String): Int
    external fun nativeEphemeralArtisan(command: String): String
    external fun nativeEphemeralShutdown()

    // Async task lane JNI methods — one TSRM context per async pool thread.
    // Call ONLY from that pool thread; the context is thread-local.
    external fun nativeAsyncBoot(bootstrapPath: String): Int
    external fun nativeAsyncRun(taskId: String): String
    external fun nativeAsyncThreadShutdown()

    // Webview runtime (dedicated context per embedded php-mode webview).
    // Call ONLY from that webview's single-thread executor — the TSRM
    // context is bound to the calling thread.
    external fun nativeWebviewPhpBoot(bootstrapPath: String): Int
    external fun nativeWebviewPhpRequest(
        method: String,
        uri: String,
        cookieHeader: String,
        body: String,
        contentType: String,
        scriptPath: String
    ): String
    external fun nativeWebviewPhpShutdown()

    // Binary-safe request entry points. Bodies and header blocks are byte[]
    // and the raw HTTP response comes back as byte[], so no body ever
    // crosses JNI as a Java string. Null means the native side ran out of
    // memory (an OutOfMemoryError is pending).
    external fun nativePersistentDispatchBytes(
        method: String,
        uri: String,
        body: ByteArray?,
        contentType: String,
        cookie: String,
        headers: ByteArray?,
        scriptPath: String
    ): ByteArray?
    external fun nativeWebviewPhpRequestBytes(
        method: String,
        uri: String,
        cookieHeader: String,
        body: ByteArray?,
        contentType: String,
        headers: ByteArray?,
        scriptPath: String
    ): ByteArray?
    external fun nativeHandleRequestBytes(
        method: String,
        uri: String,
        body: ByteArray?,
        contentType: String,
        scriptPath: String
    ): ByteArray?

    fun ensureRuntimeInitialized() {
        if (!runtimeInitialized) {
            nativeRuntimeInit()
            runtimeInitialized = true
            NativeLog.i(TAG) { "PHP runtime initialized (persistent)" }
        }
    }

    companion object {
        private const val TAG = "PHPBridge"
        private const val MAX_REQUEST_AGE = 5 * 60 * 1000L

        // Captured request bodies: how long an unclaimed one is kept, and the
        // most kept at once across all keys.
        private const val POST_BODY_TTL_MS = 30_000L
        private const val POST_BODY_MAX_TOTAL_BYTES = 64L * 1024 * 1024

        // ── PROCESS-level runtime state ──────────────────────────────
        // MainActivity constructs a fresh PHPBridge per activity, but the
        // native PHP runtime, its single executor thread, and the
        // booted/initialized flags belong to the PROCESS. When a plugin
        // foreground service keeps the process alive across activity
        // re-creation, a new activity's bridge instance must see (and
        // reuse) the runtime the previous one booted — instance-level
        // flags made it boot a SECOND runtime beside the live one, which
        // hangs in native code. Park/reuse only works with this state
        // shared here.
        private val phpExecutor = java.util.concurrent.Executors.newSingleThreadExecutor()

        @Volatile
        private var runtimeInitialized = false

        @Volatile
        private var persistentMode = false

        @Volatile
        private var persistentBooted = false

        // The ephemeral runtime is a PHP context on the thread that boots
        // it, so runArtisan() boots, runs and shuts it down on one thread
        // while holding this.
        private val headlessLock = Any()

        init {
            System.loadLibrary("php_wrapper")
        }

        /**
         * Makes the app's PHP usable without a screen, for work Android runs
         * with no Activity: a launcher shortcut's trampoline, a WorkManager
         * job, a broadcast receiver. Returns whether the persistent runtime
         * is booted. To run a command from there, use runArtisan().
         *
         * Registers the bridge functions that need no Activity, sets up the
         * environment and unpacks the bundle if needed, and boots the
         * persistent runtime, or reuses the one the app already booted.
         * MainActivity takes the same lock for the same steps, so whichever
         * of the app and a caller gets there first boots, and the other waits
         * and reuses it. The runtime stays up for the app. Returns false in
         * classic mode, which has no persistent runtime, and when the boot
         * fails.
         *
         * Blocks while PHP boots, a second or more on a cold start, so call
         * it off the main thread.
         */
        @JvmStatic
        fun bootRuntime(context: Context): Boolean {
            val appContext = context.applicationContext

            if (LaravelEnvironment.getRuntimeMode(appContext) == "classic") {
                return false
            }

            registerContextBridgeFunctions(appContext)

            return try {
                LaravelEnvironment(appContext).initializeForBackground()
                PHPBridge(appContext).bootPersistentRuntime()
            } catch (e: RuntimeException) {
                Log.e(TAG, "Headless PHP boot failed", e)
                false
            }
        }

        /**
         * Runs an artisan command for work without a screen, booting PHP
         * first as bootRuntime() does, and returns its output. Null when PHP
         * isn't available, so the command didn't run.
         *
         * The command runs in the ephemeral runtime, a PHP context on the
         * calling thread beside the app's: while a native screen is live,
         * its event loop holds the persistent runtime's only thread.
         *
         * Blocks until the command finishes, so call it off the main thread.
         */
        @JvmStatic
        fun runArtisan(context: Context, command: String): String? = synchronized(headlessLock) {
            if (!bootRuntime(context)) {
                return null
            }

            val bridge = PHPBridge(context.applicationContext)

            if (bridge.nativeEphemeralBoot(bridge.persistentBootstrapScript) != 0) {
                return null
            }

            try {
                bridge.nativeEphemeralArtisan(command)
            } finally {
                bridge.nativeEphemeralShutdown()
            }
        }
    }

    /**
     * Boot the persistent PHP runtime. Call once during app startup.
     * PHP interpreter stays alive — no init/shutdown per request.
     */
    fun bootPersistentRuntime(): Boolean = LaravelEnvironment.extractionLock.withLock {
        // The lock is shared with LaravelEnvironment.initialize(): a
        // concurrently-created activity may still be extracting the bundle or
        // cycling classic-embed artisan commands, and the persistent
        // php_embed_init must not overlap either (different native mutexes;
        // a classic php_embed_shutdown mid-boot guts the persistent
        // interpreter — it "boots" in ~10ms with no classes loaded and every
        // dispatch 500s until the process dies).

        // Process reuse: a plugin foreground service kept the process alive
        // past the previous activity, which parked (not tore down) the
        // runtime. Reuse it — native PHP re-init in a used process is
        // exactly what SEGVs/hangs.
        if (persistentBooted) {
            NativeLog.perf(TAG) { "Persistent runtime already booted — reusing (process outlived its activity)" }
            WebviewPHPRuntime.resumeAfterRuntimeReboot()
            return true
        }

        val future = phpExecutor.submit<Boolean> {
            val start = System.currentTimeMillis()

            // Set up env vars needed for bootstrap
            ensureRuntimeInitialized()

            val result = nativePersistentBoot(persistentBootstrapScript)
            val elapsed = System.currentTimeMillis() - start

            if (result == 0) {
                persistentBooted = true
                persistentMode = true
                NativeLog.perf(TAG) { "Persistent runtime booted in ${elapsed}ms" }
                true
            } else {
                Log.e(TAG, "Persistent runtime boot FAILED (code=$result) after ${elapsed}ms")
                false
            }
        }
        val booted = future.get()

        // Re-open the window shutdownPersistentRuntime() closed, so webview
        // contexts suspended for this reboot can boot again. No-op on a cold
        // launch.
        WebviewPHPRuntime.resumeAfterRuntimeReboot()

        return booted
    }

    /**
     * Park the persistent runtime: end the element runloop (freeing the
     * single PHP executor thread) but leave the runtime booted and all
     * native PHP state untouched. Used at activity destroy — the process
     * may outlive the activity (plugin foreground services), and native
     * PHP does not survive a full teardown + re-init in the same process
     * (TSRM SEGV in ts_resource_ex; nativePersistentBoot hangs). A
     * re-created activity reuses the parked runtime via
     * bootPersistentRuntime()'s already-booted guard; when nothing pins
     * the process, the OS reclaims everything anyway.
     *
     * No blocking wait: the loop exits asynchronously, and any work a new
     * activity queues on phpExecutor is naturally serialized behind it.
     */
    fun parkPersistentRuntime() {
        if (!persistentBooted) return
        NativeLog.i(TAG) { "Parking persistent runtime — asking runloop to exit" }
        try {
            com.nativephp.mobile.ui.nativerender.NativeElementBridge.sendShutdownEvent()
        } catch (t: Throwable) {
            NativeLog.d(TAG) { "park wake skipped: ${t.javaClass.simpleName}" }
        }
    }

    /**
     * Shut down the persistent runtime. Called before hot reload reboot,
     * which re-boots immediately afterwards on the same executor — the one
     * teardown/re-init cycle native PHP handles reliably.
     *
     * The PHP runloop occupies the single phpExecutor thread, parked inside
     * `nativephp_element_wait_event`, so a shutdown task queued here can only
     * run after the loop exits. Post a SHUTDOWN event first to wake the loop
     * and make it return (hot reload already worked because it posts its own
     * HOT_RELOAD event; a plain activity destroy posted nothing and hung the
     * main thread forever once a foreground service kept the process alive).
     * The bounded get() is a backstop: an unkillable runtime must not take
     * the main thread down with it — worst case we leak the runtime thread
     * in a process that is already tearing down.
     */
    fun shutdownPersistentRuntime() {
        if (!persistentBooted) return

        // Embedded php-mode webviews each own a PHP context on their own
        // thread, built on the process-wide Zend module state that
        // php_embed_shutdown() is about to destroy. Take them down first or
        // they are left dereferencing freed memory — same hazard as the
        // queue worker, and why a hot reload with a php webview on screen
        // crashed. They re-boot on their next request once
        // bootPersistentRuntime() reopens the window.
        WebviewPHPRuntime.suspendAllForRuntimeReboot()

        try {
            com.nativephp.mobile.ui.nativerender.NativeElementBridge.sendShutdownEvent()
        } catch (t: Throwable) {
            // No element region (webview-only screen) or JNI unavailable —
            // the executor may already be free; fall through to the wait.
            NativeLog.d(TAG) { "shutdown wake skipped: ${t.javaClass.simpleName}" }
        }

        val future = phpExecutor.submit<Unit> {
            nativePersistentShutdown()
            persistentBooted = false
            NativeLog.i(TAG) { "Persistent runtime shut down" }
        }
        try {
            future.get(5, java.util.concurrent.TimeUnit.SECONDS)
        } catch (e: java.util.concurrent.TimeoutException) {
            Log.e(TAG, "Persistent runtime shutdown timed out — runloop did not exit; abandoning")
            future.cancel(true)
        }
    }

    /**
     * Run an artisan command through the persistent interpreter (no boot/shutdown per command).
     */
    fun runPersistentArtisan(command: String): String {
        if (!persistentBooted) {
            Log.w(TAG, "Persistent runtime not booted, falling back to classic artisan")
            return runArtisanCommand(command)
        }
        val future = phpExecutor.submit<String> {
            nativePersistentArtisan(command)
        }
        return future.get()
    }

    fun isPersistentMode(): Boolean = persistentMode && persistentBooted

    /**
     * Runs [block] with an artisan runner on the ephemeral runtime: one PHP
     * context on the calling thread, booted once for all the commands and
     * shut down after. Unlike runPersistentArtisan this leaves the persistent
     * interpreter's request state alone, so the next native dispatch still
     * sees its own path. Needs the persistent runtime booted. Returns false
     * when the context would not boot.
     */
    fun withEphemeralArtisan(block: ((String) -> String) -> Unit): Boolean = synchronized(headlessLock) {
        if (nativeEphemeralBoot(persistentBootstrapScript) != 0) {
            return false
        }
        try {
            block { nativeEphemeralArtisan(it) }
        } finally {
            nativeEphemeralShutdown()
        }
        true
    }

    /**
     * Boot the worker PHP runtime on a dedicated TSRM context.
     * Does NOT use phpExecutor — no contention with UI requests.
     */
    fun bootWorkerRuntime(): Boolean {
        ensureRuntimeInitialized()
        val result = nativeWorkerBoot(workerBootstrapScript)
        if (result == 0) {
            NativeLog.i(TAG) { "Worker runtime booted" }
        } else {
            Log.e(TAG, "Worker runtime boot FAILED (code=$result)")
        }
        return result == 0
    }

    /**
     * Run an artisan command through the worker interpreter.
     * Runs on the caller's thread — no phpExecutor involvement.
     */
    fun runWorkerArtisan(command: String): String {
        return nativeWorkerArtisan(command)
    }

    /**
     * Shut down the worker runtime.
     */
    fun shutdownWorkerRuntime() {
        nativeWorkerShutdown()
        NativeLog.i(TAG) { "Worker runtime shut down" }
    }

    // ── Async task lane ─────────────────────────────
    // Reuses the persistent bootstrap script; each async pool thread boots its
    // own context once and runs `native:async:run` for tasks handed to it.
    // Every call below MUST run on the same pool thread (thread-local context).

    fun bootAsyncContext(): Boolean {
        ensureRuntimeInitialized()
        val result = nativeAsyncBoot(workerBootstrapScript)
        if (result != 0) {
            Log.e(TAG, "Async context boot FAILED (code=$result)")
        }
        return result == 0
    }

    fun runAsyncTask(taskId: String): String = nativeAsyncRun(taskId)

    fun shutdownAsyncContext() = nativeAsyncThreadShutdown()

    /**
     * Serve one request and return the raw HTTP response as bytes, exactly
     * as PHP wrote it. The body, its content type, the request headers and
     * the cookie all travel as dispatch arguments; nothing is left in the
     * process env for the next request to pick up.
     */
    fun handleLaravelRequestBytes(request: PHPRequest): ByteArray {
        // Embedded php-mode webview — its own context serves the request;
        // phpExecutor may be parked inside a native screen's event-loop
        // dispatch and would never answer.
        dedicatedWebviewRuntime?.let {
            return processRawPHPResponse(it.requestBytes(request))
        }

        val requestStart = System.currentTimeMillis()

        val future = phpExecutor.submit<ByteArray> {
            val prepStart = System.currentTimeMillis()

            val body = request.bodyAsBytes()
            val contentType = request.effectiveContentType()
            val cookieHeader = LaravelCookieStore.asCookieHeader()
            val usePersistent = persistentMode && persistentBooted

            if (!usePersistent) {
                // Classic mode still reads request headers from the env.
                val inertiaEnvVars = listOf(
                    "HTTP_X_INERTIA",
                    "HTTP_X_INERTIA_VERSION",
                    "HTTP_X_INERTIA_PARTIAL_DATA",
                    "HTTP_X_INERTIA_PARTIAL_COMPONENT",
                    "HTTP_X_INERTIA_PARTIAL_EXCEPT"
                )
                inertiaEnvVars.forEach { envVar ->
                    nativeSetEnv(envVar, "", 1)
                }

                request.headers.forEach { (key, value) ->
                    val envKey = "HTTP_" + key.replace("-", "_").uppercase()
                    nativeSetEnv(envKey, value, 1)
                }
                nativeSetEnv("HTTP_COOKIE", cookieHeader, 1)
                nativeSetEnv("HTTP_CONTENT_TYPE", contentType, 1)
            }

            val prepTime = System.currentTimeMillis() - prepStart
            val jniStart = System.currentTimeMillis()

            val output = if (usePersistent) {
                // Persistent mode: dispatch through the already-running interpreter
                nativePersistentDispatchBytes(
                    request.method,
                    request.uri,
                    body,
                    contentType,
                    cookieHeader,
                    request.headerBlock(),
                    nativePhpScript
                )
            } else {
                // Classic mode: full init/shutdown per request
                ensureRuntimeInitialized()
                nativeHandleRequestBytes(
                    request.method,
                    request.uri,
                    body,
                    contentType,
                    nativePhpScript
                )
            } ?: ByteArray(0)

            val jniTime = System.currentTimeMillis() - jniStart
            val processStart = System.currentTimeMillis()

            val processedOutput = processRawPHPResponse(output)

            val processTime = System.currentTimeMillis() - processStart
            val mode = if (usePersistent) "PERSISTENT" else "CLASSIC"
            NativeLog.perf("PerfTiming") { "BRIDGE[$mode] [${request.uri}] prep=${prepTime}ms jni=${jniTime}ms process=${processTime}ms bytes=${processedOutput.size}" }

            processedOutput
        }

        val result = future.get()
        val totalTime = System.currentTimeMillis() - requestStart
        NativeLog.perf("PerfTiming") { "BRIDGE_TOTAL [${request.uri}] ${totalTime}ms" }
        return result
    }

    /**
     * The raw response as text, for callers that only need the head (native
     * session exits, older plugins). Decoded leniently as UTF-8; use
     * [handleLaravelRequestBytes] for anything that carries a body.
     */
    fun handleLaravelRequest(request: PHPRequest): String =
        String(handleLaravelRequestBytes(request), Charsets.UTF_8)

    // New function to store request data with a key
    fun storeRequestData(key: String, data: String) {
        requestDataMap[key] = data
        NativeLog.d(TAG) { "Stored request data with key: $key (length=${data.length})" }

        // Also update last post data for backward compatibility
        lastPostData = data

        // Clean up old requests occasionally
        if (requestDataMap.size > 10) {
            cleanupOldRequests()
        }
    }

    // Clean up old request data
    private fun cleanupOldRequests() {
        val now = System.currentTimeMillis()
        val keysToRemove = mutableListOf<String>()

        // Find keys with timestamps older than MAX_REQUEST_AGE
        requestDataMap.keys.forEach { key ->
            if (key.contains("-")) {
                val timestampStr = key.substringAfterLast("-")
                try {
                    val timestamp = timestampStr.toLong()
                    if (now - timestamp > MAX_REQUEST_AGE) {
                        keysToRemove.add(key)
                    }
                } catch (e: NumberFormatException) {
                    // Key doesn't have a valid timestamp format, ignore
                }
            }
        }

        // Remove old entries
        keysToRemove.forEach { requestDataMap.remove(it) }
        if (keysToRemove.isNotEmpty()) {
            NativeLog.d(TAG) { "Cleaned up ${keysToRemove.size} old request entries" }
        }
    }

    /** Keep a captured body until the request that carries it arrives. */
    fun storePostBody(key: String, body: CapturedBody) {
        val now = System.currentTimeMillis()
        evictPostBodies(now)
        postDataByKey[key] = StoredBody(body, now)
        NativeLog.d(TAG) { "Stored POST body for key=$key (${body.size} bytes, type=${body.contentType.ifEmpty { "none" }})" }
    }

    /**
     * Take the body stored under [key], waiting up to 50ms for the JS side to
     * hand it over. Other keys holding the same body (a form stored by URL
     * and by path) are dropped with it.
     */
    fun consumePostBody(key: String): CapturedBody? {
        var stored = postDataByKey.remove(key)

        // If not found, the JS bridge may not have fired yet — wait briefly
        if (stored == null) {
            for (i in 1..10) {
                Thread.sleep(5)
                stored = postDataByKey.remove(key)
                if (stored != null) {
                    NativeLog.d(TAG) { "POST body for key=$key arrived after ${i * 5}ms wait" }
                    break
                }
            }
        }

        if (stored == null) {
            NativeLog.d(TAG) { "No POST body for key=$key after 50ms — request may have no body" }
            return null
        }

        postDataByKey.entries.removeIf { it.value === stored }
        NativeLog.d(TAG) { "Consumed POST body for key=$key (${stored.body.size} bytes)" }
        return stored.body
    }

    /** Drop expired bodies, then the oldest ones while over the size cap. */
    private fun evictPostBodies(now: Long) {
        postDataByKey.entries.removeIf { now - it.value.storedAt > POST_BODY_TTL_MS }

        var total = postDataByKey.values.distinct().sumOf { it.body.size.toLong() }
        if (total <= POST_BODY_MAX_TOTAL_BYTES) return

        for (stored in postDataByKey.values.distinct().sortedBy { it.storedAt }) {
            if (total <= POST_BODY_MAX_TOTAL_BYTES) break
            postDataByKey.entries.removeIf { it.value === stored }
            total -= stored.body.size
            Log.w(TAG, "Dropped an unclaimed ${stored.body.size} byte POST body (over the size cap)")
        }
    }

    /** Text wrapper kept for older callers: stores [data] as UTF-8. */
    fun storePostData(key: String, data: String) {
        storePostBody(key, CapturedBody(data.toByteArray(Charsets.UTF_8)))
    }

    /** Text wrapper kept for older callers. */
    fun consumePostData(key: String): String? =
        consumePostBody(key)?.let { String(it.bytes, Charsets.UTF_8) }

    /**
     * Dispatch a native route as a native session. Blocks the calling thread
     * for the life of the session, until navigation leaves it. Returns what
     * the persistent runtime wrote, untouched: the session's exit response,
     * or whatever PHP printed before it died part-way. Run it through
     * [NativeSession], which restarts a session that died.
     *
     * Classic mode runs it as an ordinary request, which always comes back
     * as a complete response.
     */
    fun executeNativeRoute(uri: String): ByteArray {
        if (!(persistentMode && persistentBooted)) {
            return handleLaravelRequestBytes(PHPRequest(url = uri, headers = mapOf("Accept" to "text/html")))
        }

        val future = phpExecutor.submit<ByteArray> {
            nativePersistentDispatchBytes(
                "GET", uri, null, "",
                LaravelCookieStore.asCookieHeader(),
                "Accept: text/html".toByteArray(Charsets.UTF_8),
                nativePhpScript
            ) ?: ByteArray(0)
        }
        return future.get()  // Block caller — native UI route runs until navigation exits
    }

    fun getLastPostData(): String? {
        return lastPostData
    }

    fun getLaravelPath(): String {
        val storageDir = context.getDir("storage", Context.MODE_PRIVATE)
        return "${storageDir.absolutePath}/laravel"
    }

    /**
     * Check a raw response from the bridge and store its cookies. PHP always
     * writes one complete HTTP/1.1 response. Anything else means PHP stopped
     * part-way (a fatal error, a timeout), so it becomes a 500 that shows
     * what was captured. Only the head is ever decoded; the body is untouched.
     */
    fun processRawPHPResponse(response: ByteArray): ByteArray {
        if (!isCompleteResponse(response)) {
            Log.e(TAG, "Bridge returned an incomplete response (${response.size} bytes)")
            val captured = String(response, 0, minOf(response.size, 64 * 1024), Charsets.UTF_8)
            val body = ("The PHP bridge did not get a complete HTTP response back. " +
                "PHP probably stopped part-way (a fatal error or a timeout). " +
                "What it wrote (${response.size} bytes):\n\n$captured").toByteArray(Charsets.UTF_8)
            val head = "HTTP/1.1 500 Internal Server Error\r\nContent-Type: text/plain; charset=utf-8\r\n" +
                "Content-Length: ${body.size}\r\n\r\n"
            return head.toByteArray(Charsets.UTF_8) + body
        }

        val head = String(response, 0, indexOfHeadEnd(response), Charsets.UTF_8)
        val setCookies = head.split("\r\n")
            .filter { it.startsWith("Set-Cookie:", ignoreCase = true) }
            .map { it.substringAfter(":", "").trim() }
            .filter { it.isNotEmpty() }

        if (setCookies.isNotEmpty()) {
            setCookies.forEach { cookieValue ->
                // Store is the source of truth; the WebView jar is a gated
                // mirror (no-op until a WebRenderer exists).
                com.nativephp.mobile.security.LaravelCookieStore.storeFromSetCookieHeader(cookieValue)
                com.nativephp.mobile.security.WebCookieMirror.set(cookieValue)
                NativeLog.d(TAG) { "Stored cookie: ${com.nativephp.mobile.security.LogRedaction.cookieName(cookieValue)}" }
            }
            com.nativephp.mobile.security.WebCookieMirror.flush()
        }

        return response
    }

    /**
     * Whether [response] is a whole HTTP response: a status line and a head
     * that ends. PHP always writes one when it finishes a request.
     */
    fun isCompleteResponse(response: ByteArray): Boolean {
        val prefix = "HTTP/1.1 ".toByteArray(Charsets.US_ASCII)
        val startsWithStatus = response.size >= prefix.size &&
            prefix.indices.all { response[it] == prefix[it] }

        return startsWithStatus && indexOfHeadEnd(response) >= 0
    }

    /** Offset of the first CRLF CRLF in [raw], or -1. */
    private fun indexOfHeadEnd(raw: ByteArray): Int {
        var i = 0
        while (i + 3 < raw.size) {
            if (raw[i] == '\r'.code.toByte() && raw[i + 1] == '\n'.code.toByte() &&
                raw[i + 2] == '\r'.code.toByte() && raw[i + 3] == '\n'.code.toByte()) {
                return i
            }
            i++
        }
        return -1
    }

    fun processRawPHPResponse(response: String): String {
        // Only the first line: the headers below it can carry Set-Cookie values
        NativeLog.d(TAG) { "Response first line: ${response.substringBefore("\r\n").take(200)}" }

        // Check for Set-Cookie headers regardless of response format
        if (response.contains("Set-Cookie:", ignoreCase = true)) {
            NativeLog.d(TAG) { "Found Set-Cookie in raw response!" }

            // Extract all Set-Cookie lines
            val setCookieLines = response.split("\r\n")
                .filter { it.startsWith("Set-Cookie:", ignoreCase = true) }

            setCookieLines.forEach { cookieLine ->
                // Extract the cookie value (after "Set-Cookie:")
                val cookieValue = cookieLine.substringAfter(":", "").trim()
                if (cookieValue.isNotEmpty()) {
                    // Store is the source of truth; the WebView jar is a
                    // gated mirror (no-op until a WebRenderer exists, so a
                    // native-only boot never loads the Chromium provider).
                    com.nativephp.mobile.security.LaravelCookieStore.storeFromSetCookieHeader(cookieValue)
                    com.nativephp.mobile.security.WebCookieMirror.set(cookieValue)
                    NativeLog.d(TAG) { "Stored cookie: ${com.nativephp.mobile.security.LogRedaction.cookieName(cookieValue)}" }
                }
            }

            com.nativephp.mobile.security.WebCookieMirror.flush()
            NativeLog.d(TAG) { "Flushed cookies after extraction" }
        } else {
            NativeLog.d(TAG) { "No Set-Cookie headers found in the response" }
        }

        // Continue with your existing logic for different response types
        if (response.trim().startsWith("{") && response.trim().endsWith("}")) {
            try {
                val json = JSONObject(response)
                if (json.has("message") && json.getString("message")
                        .contains("CSRF token mismatch")
                ) {
                    Log.e(TAG, "CSRF token mismatch detected. Adding 419 status.")
                    return "HTTP/1.1 419 Page Expired\r\n" +
                            "Content-Type: application/json\r\n" +
                            "X-CSRF-Error: true\r\n" +
                            "\r\n" +
                            response
                }

                // Regular JSON response
                return "HTTP/1.1 200 OK\r\n" +
                        "Content-Type: application/json\r\n" +
                        "\r\n" +
                        response
            } catch (e: Exception) {
                Log.e(TAG, "Error parsing JSON response", e)
            }
        }

        // If it already has headers (check for common header fields)
        if (response.contains("Content-Type:", ignoreCase = true) ||
            response.contains("Set-Cookie:", ignoreCase = true)
        ) {

            // It has some headers, but might not have the status line
            // Add a status line if it doesn't have one
            if (!response.startsWith("HTTP/")) {
                return "HTTP/1.1 200 OK\r\n" + response
            }
            return response
        }

        // Default case: assume it's just content without headers
        return "HTTP/1.1 200 OK\r\n" +
                "Content-Type: text/html\r\n" +
                "\r\n" +
                response
    }

    // All native bridge methods have been migrated to god method pattern
    // See BridgeFunctionRegistry.kt and bridge/functions/* for implementations
}
