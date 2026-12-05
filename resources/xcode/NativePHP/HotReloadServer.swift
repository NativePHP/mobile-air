import Foundation
import Network
import WebKit

/// Owns the actual reload work triggered by `reloadWebViewNotification`
/// (hot reload connections in DEBUG, OTA updates via `AppUpdateManager`).
///
/// This observer used to live on the WebView's Coordinator, registered inside
/// `WebView.makeUIView` — but a native-direct boot withholds the WebView
/// entirely (and ContentView unmounts it whenever native UI is active), so
/// fully-native apps never registered an observer and reload triggers were
/// silently dropped. Registering here at app launch decouples reload handling
/// from the WebView lifecycle; the WebView, when one exists, is resolved
/// lazily through `SharedWebView.shared`.
class HotReloadCoordinator {
    static let shared = HotReloadCoordinator()

    private var reloadInProgress = false

    /// A trigger that arrived while a reload was in flight. The watcher emits
    /// one event per changed file (and one for the containing directory), so
    /// dropping the extras outright can discard the *last* file's trigger and
    /// leave the app running stale code until the next save.
    private var reloadPending = false
    private var activated = false

    /// Invalidation counter for the hot-reload event retrigger loop — see
    /// `scheduleEventRetrigger`. Bumping it orphans any scheduled re-post.
    /// Only touched on the main queue.
    private var retriggerGeneration = 0

    /// Set by `applyPendingUpdateAndReload()`: the next reboot installs the
    /// pending OTA payload between shutting PHP down and booting it again.
    /// Only touched on the main queue.
    private var installPendingUpdate = false

    private init() {}

    #if NATIVEPHP_OTA
    /// Apply Documents/updates/pending.zip now and restart PHP in place, the
    /// same reboot a hot reload does: the process, the native chrome and the
    /// current screen stay, PHP comes back running the new payload.
    func applyPendingUpdateAndReload() {
        DispatchQueue.main.async {
            self.installPendingUpdate = true
            self.reload()
        }
    }
    #endif

    /// Register for reload notifications. Called once at app launch —
    /// unconditionally, not only in DEBUG, because `AppUpdateManager`
    /// posts the same notification after applying an OTA update.
    func activate() {
        guard !activated else { return }
        activated = true

        NotificationCenter.default.addObserver(
            self,
            selector: #selector(reload),
            name: .reloadWebViewNotification,
            object: nil
        )
    }

    /// Release the in-flight guard and, if a trigger arrived while we were
    /// busy, run exactly one more pass so the newest files are picked up.
    private func finishReload() {
        reloadInProgress = false

        guard reloadPending else { return }
        reloadPending = false

        DispatchQueue.main.async { [weak self] in
            self?.reload()
        }
    }

    private func startEventRetrigger() {
        DispatchQueue.main.async { [weak self] in
            guard let self else { return }
            self.retriggerGeneration += 1
            self.scheduleEventRetrigger(self.retriggerGeneration, attempt: 0)
        }
    }

    private func stopEventRetrigger() {
        retriggerGeneration += 1
    }

    /// Re-post the hot-reload event every 500ms until the reboot block starts.
    ///
    /// Re-posts that land while the region is dead are destroyed with it —
    /// harmless. The first one to land after the rebooted PHP re-registers the
    /// region and enters its event loop unblocks the serial queue, at which
    /// point the reboot block cancels this loop. Fires and cancellation both
    /// run on the main queue, so no re-post can slip in after cancellation.
    /// Bounded as a backstop: if PHP hasn't come back after 30s something
    /// bigger is wrong, and re-posting forever would only mask it.
    private func scheduleEventRetrigger(_ generation: Int, attempt: Int) {
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.5) { [weak self] in
            guard let self, self.retriggerGeneration == generation else { return }

            guard attempt < 60 else {
                NativeLog.debug("⚠️ Hot reload retrigger gave up after 30s — PHP never left its event loop")
                return
            }

            NativeUIBridge.sendHotReloadEvent()
            self.scheduleEventRetrigger(generation, attempt: attempt + 1)
        }
    }

    @objc func reload() {
        // Guard against rapid-fire file change events (file + directory)
        // triggering concurrent reboots that race on php_embed_shutdown.
        guard !reloadInProgress else {
            reloadPending = true

            return
        }
        reloadInProgress = true
        reloadPending = false

        let installUpdate = installPendingUpdate
        installPendingUpdate = false
        let reloadStarted = Date()

        let isNativeUI = NativeUIBridge.shared.isActive
        // Capture current route for native UI re-execution
        let currentPath = SharedWebView.shared.webView?.url?.path ?? NativePHPApp.getStartURL()

        if isNativeUI {
            // Show the "Reloading…" overlay (ContentView watches this).
            // Cleared in `NativeElementBridge.postTreeUpdateFromRegion`
            // when the first new tree from the rebooted PHP arrives.
            DispatchQueue.main.async {
                NativeUIBridge.shared.isReloading = true
            }

            // CRITICAL: Send the hot reload event BEFORE queuing on the serial
            // dispatch queue. For native UI routes the serial queue is blocked by
            // the component's event-loop dispatch (PHPSchemeHandler also uses
            // executeOnPHPThreadAsync). Writing the event to the mmap region here
            // wakes nativephp_element_wait_event(), causing PHP to exit the event
            // loop and return from dispatch() — which frees the serial queue so
            // the block below can execute.
            NativeUIBridge.sendHotReloadEvent()

            // That post is fire-and-forget, and the event ring buffer does not
            // survive a runtime reboot. When this trigger lands inside another
            // reload's reboot window (a rapid second save, or the
            // `reloadPending` replay — `finishReload` runs before the previous
            // pass's dispatch re-registers the region), the event is destroyed
            // with the buffer. The serial queue then stays blocked by the
            // previous dispatch, the block below never runs, and
            // `reloadInProgress` latches shut for the rest of the app session.
            // Keep re-posting until the block below starts and cancels us.
            startEventRetrigger()
        }

        // All reboot work runs off the main thread — persistent_php_shutdown
        // blocks on a semaphore and must not run on the main queue.
        PersistentPHPRuntime.shared.executeOnPHPThreadAsync { [weak self] in
            // Reaching here proves the serial queue was freed — the hot-reload
            // event was consumed — so stop re-posting it.
            DispatchQueue.main.async { self?.stopEventRetrigger() }

            // By the time this block runs, the native route dispatch has already
            // returned (the hot reload event caused PHP to exit its event loop).
            if isNativeUI {
                // `preserveTree: true` keeps the last published tree
                // on screen while PHP reboots (~500ms). The next
                // publish from the dispatch below replaces it
                // atomically — no white flash through the WebView
                // root.
                NativeElementBridge.stopWatching(preserveTree: true)
                NativeElementBridge.unregisterRegion()
            }

            // Reboot persistent runtime to pick up changed code.
            // The queue worker MUST be stopped first — php_embed_shutdown()
            // destroys global Zend module state, and the worker's live TSRM
            // context would reference freed memory, causing a heap-corruption crash.
            // Embedded php-mode webviews own TSRM contexts with the same
            // hazard; `PersistentPHPRuntime.shutdown()` suspends those itself
            // (see `WebviewPHPRuntime.suspendAllForRuntimeReboot`).
            if PersistentPHPRuntime.shared.isBooted {
                PHPQueueWorker.shared.stopAndWait()
                // Same reason as the queue worker: the async slots' live TSRM
                // contexts reference Zend module state that php_embed_shutdown
                // frees. stop() serializes shutdown after any in-flight task.
                AsyncTaskExecutor.shared.stop()
                if installUpdate {
                    // installUpdate() runs artisan migrate through php_embed,
                    // which must not overlap the persistent runtime.
                    PersistentPHPRuntime.shared.shutdown()
                    #if NATIVEPHP_OTA
                    let installed = AppUpdateManager.shared.applyPendingUpdateNow()
                    NativeLog.perf("[OTA] in-place install \(installed ? "succeeded" : "FAILED") after \(Int(Date().timeIntervalSince(reloadStarted) * 1000))ms")
                    #endif
                    _ = PersistentPHPRuntime.shared.boot()
                } else {
                    _ = PersistentPHPRuntime.shared.reboot()
                }
                // Clear compiled Blade views so templates are recompiled from
                // the updated source files copied by the watcher.
                _ = PersistentPHPRuntime.shared.artisan(command: "view:clear")
                PHPQueueWorker.shared.start()
                AsyncTaskExecutor.shared.start()
            } else {
                #if NATIVEPHP_OTA
                if installUpdate {
                    AppUpdateManager.shared.applyPendingUpdateNow()
                }
                #endif
                _ = NativePHPApp.shared?.artisan(additionalArgs: ["view:clear"])
            }

            if installUpdate {
                NativeLog.perf("[OTA] PHP back up on the new payload after \(Int(Date().timeIntervalSince(reloadStarted) * 1000))ms; re-rendering")
            }

            if isNativeUI {
                // Allow future hot reloads BEFORE re-entering the event loop.
                // The serial queue will be blocked by the new dispatch, but the
                // next reload() can still send a hot reload event (above)
                // to break out of it.
                self?.finishReload()

                // Prefer the URI PHP wrote into .hot_restart over the WebView's
                // URL — for native-chrome routes the WebView URL isn't kept in
                // sync with the active component, so otherwise we'd lose the
                // screen on every reload and land on `/`. Android already does
                // the same (MainActivity.kt::startHotReloadWatcher).
                //
                // The file is written by `NativeComponent::runLoop` after the
                // EVENT_HOT_RELOAD event fires (PHP-side), and by this point
                // PHP has already exited the event loop and the file is on
                // disk. Read once, delete, then use.
                // Peek at the URI PHP wrote into `.hot_restart`
                // (full stack + top URI). We don't delete the
                // file here — the PHP-side `Route::native` macro
                // handler is the sole consumer; it reads the full
                // stack and removes the file. Otherwise we'd lose
                // the back-history payload.
                let hotRestartUri: String? = {
                    let storageDir = FileManager.default
                        .urls(for: .applicationSupportDirectory, in: .userDomainMask)
                        .first
                    guard let path = storageDir?
                        .appendingPathComponent("storage/framework/.hot_restart")
                        .path,
                        let data = FileManager.default.contents(atPath: path),
                        let json = try? JSONSerialization.jsonObject(with: data) as? [String: Any],
                        let uri = json["uri"] as? String,
                        !uri.isEmpty
                    else { return nil }
                    return uri
                }()

                // Native element mode: re-execute the route directly through
                // the persistent runtime (same as Android's executeNativeRoute).
                // PHP re-registers the mmap region and publishes a new tree.
                _ = NativeSession.run(uri: hotRestartUri ?? currentPath)
            } else {
                // WebView mode: reload with cache-bust
                DispatchQueue.main.async {
                    guard let webView = SharedWebView.shared.webView else {
                        self?.finishReload()
                        return
                    }
                    webView.stopLoading()
                    let currentUrl = webView.url?.absoluteString ?? "php://127.0.0.1/"
                    let separator = currentUrl.contains("?") ? "&" : "?"
                    let cacheBustUrl = "\(currentUrl)\(separator)_cb=\(Int(Date().timeIntervalSince1970 * 1000))"
                    if let url = URL(string: cacheBustUrl) {
                        webView.load(URLRequest(url: url))
                    }
                    self?.finishReload()
                }
            }
        }
    }
}

class HotReloadServer {
    /// The request that triggers a reload. `WatchesIos::triggerIosReload()`
    /// in the PHP package sends it, newline-terminated, whenever
    /// `native:watch` wants the app to reload. Keep the two in sync.
    static let reloadCommand = "nativephp:hot-reload"

    /// Where `native:run` puts the port to listen on, in the launch
    /// environment. Matches `ManagesIosHotReloadPort::IOS_HOT_RELOAD_PORT_KEY`
    /// in the PHP package.
    static let portKey = "NATIVEPHP_HOT_RELOAD_PORT"

    private var listener: NWListener?
    private let port = HotReloadServer.resolvePort()
    private let queue = DispatchQueue(label: "HotReloadServer")
    private var retryCount = 0
    private let maxRetries = 15

    /// Most bytes buffered while waiting for a newline. The reload command is
    /// far shorter, so a client that sends more is dropped without a reload.
    private static let maxRequestLength = 64

    static let shared = HotReloadServer()

    private init() {}

    /// Every simulator app shares the Mac's network stack, so `native:run`
    /// gives each launch a free port instead of a fixed one. The port is kept
    /// so a relaunch from the home screen or Xcode listens where `native:watch`
    /// expects. Apps on a physical device never get one and use 9999, which
    /// the watcher's iproxy forwards to.
    private static func resolvePort() -> NWEndpoint.Port {
        let defaults = UserDefaults.standard

        if let value = ProcessInfo.processInfo.environment[portKey].flatMap({ UInt16($0) }), value > 0 {
            defaults.set(Int(value), forKey: portKey)
        }

        let saved = defaults.integer(forKey: portKey)

        if let value = UInt16(exactly: saved), value > 0, let port = NWEndpoint.Port(rawValue: value) {
            return port
        }

        return 9999
    }

    func start() {
        guard listener == nil else { return }

        do {
            let params = NWParameters.tcp
            // SO_REUSEADDR: lets us rebind immediately if a just-terminated
            // previous instance left the port in TIME_WAIT.
            params.allowLocalEndpointReuse = true

            let listener = try NWListener(using: params, on: port)
            listener.newConnectionHandler = { [weak self] connection in
                self?.handleConnection(connection)
            }
            // NWListener.start() does NOT throw on bind failure — the error
            // ("Address already in use" when a stale instance still holds the
            // port) arrives asynchronously here. Without this handler the
            // server silently isn't listening while claiming it started, so
            // host reload triggers hit the stale instance and the live app
            // never reloads. Detect it, tear down, and retry a bounded number
            // of times so a transient hold resolves on its own.
            listener.stateUpdateHandler = { [weak self] state in
                guard let self = self else { return }
                switch state {
                case .ready:
                    self.retryCount = 0
                    NativeLog.debug("🔥 Hot reload server listening on port \(self.port.rawValue)")
                case .failed(let error):
                    NativeLog.debug("❌ Hot reload server bind failed: \(error)")
                    self.listener?.cancel()
                    self.listener = nil
                    if self.retryCount < self.maxRetries {
                        self.retryCount += 1
                        NativeLog.debug("🔁 Retrying hot reload server bind (\(self.retryCount)/\(self.maxRetries)) in 1s…")
                        self.queue.asyncAfter(deadline: .now() + 1) { self.start() }
                    } else {
                        NativeLog.debug("⛔️ Hot reload server gave up binding port \(self.port.rawValue) — is another app instance still running?")
                    }
                default:
                    break
                }
            }

            self.listener = listener
            listener.start(queue: queue)
        } catch {
            NativeLog.debug("❌ Failed to start hot reload server: \(error)")
        }
    }
    
    func stop() {
        listener?.cancel()
        listener = nil
        NativeLog.debug("🔥 Hot reload server stopped")
    }
    
    private func handleConnection(_ connection: NWConnection) {
        connection.start(queue: queue)

        // Cut off a client that never finishes its request. Cancelling ends
        // the pending receive just like the client closing would, so note the
        // timeout: a command without its newline mustn't count as complete.
        // Both closures run on `queue`.
        var timedOut = false
        let timeout = DispatchWorkItem {
            timedOut = true
            connection.cancel()
        }
        queue.asyncAfter(deadline: .now() + 2, execute: timeout)

        // Only the explicit command reloads, not any connection. Dev tools
        // probe listening ports (SimDeck sends HTTP requests to anything whose
        // process name contains "native" while looking for DevTools targets),
        // and every probe used to reboot the app.
        HotReloadServer.receiveRequest(on: connection, buffer: Data()) { request in
            timeout.cancel()
            connection.cancel()

            let command = request.map {
                String(decoding: $0, as: UTF8.self).trimmingCharacters(in: .whitespacesAndNewlines)
            }

            guard !timedOut, command == HotReloadServer.reloadCommand else {
                NativeLog.debug("🙈 Ignored a connection to the hot reload port: not a reload request")
                return
            }

            DispatchQueue.main.async {
                NotificationCenter.default.post(name: .reloadWebViewNotification, object: nil)
            }
            NativeLog.debug("🔄 Hot reload triggered")
        }
    }

    /// Accumulate bytes until a newline or EOF and pass on what came before
    /// the newline. Passes nil when the client sends too much or the
    /// connection fails.
    private static func receiveRequest(on connection: NWConnection, buffer: Data, completion: @escaping (Data?) -> Void) {
        connection.receive(minimumIncompleteLength: 1, maximumLength: maxRequestLength) { content, _, isComplete, error in
            var buffer = buffer
            if let content {
                buffer.append(content)
            }

            if let newline = buffer.firstIndex(of: UInt8(ascii: "\n")) {
                completion(buffer[..<newline])
            } else if error != nil || buffer.count > maxRequestLength {
                completion(nil)
            } else if isComplete {
                completion(buffer)
            } else {
                receiveRequest(on: connection, buffer: buffer, completion: completion)
            }
        }
    }
}

