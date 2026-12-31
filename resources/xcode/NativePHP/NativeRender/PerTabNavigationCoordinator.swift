import SwiftUI

/// Per-tab navigation coordinator for `NativeRootTabsRenderer`.
///
/// Same shape as `NavigationCoordinator` but parameterized by the tab's
/// declared URL — every coordinator knows which URL is its tab's root,
/// so we don't seed a `rootUri` from the first publish (which would mix
/// up tabs when the publish belongs to a *different* tab).
///
/// Multiple tabs each get their own instance; the `TabCoordinatorBag`
/// holds them by tab index so they survive recompositions.
final class PerTabNavigationCoordinator: ObservableObject {

    /// The tab's declared URL — pushes onto this tab's stack must
    /// either equal this URL (re-render of root) or start with
    /// `rootUri + "/"` (push of a sub-route within the tab).
    let rootUri: String

    /// SwiftUI's `NavigationStack(path:)` binds to this. Pushed levels
    /// only — the root URI is implicit and rendered by the closure body.
    @Published var path: [String] = [] {
        // Every change to the tab's stack, PHP-driven or the user's chevron
        // and swipe-back alike, lands here before SwiftUI lays out the new
        // top level. That is the moment a `morph` push or pop has to hide its
        // shared elements. See `HeroFlightStore.stackChanged`.
        didSet {
            guard path != oldValue else { return }
            let root = rootLevelUri
            let incoming = nodeCache[path.last ?? root]
            let before = [root] + oldValue
            let after = [root] + path
            let stack = rootUri
            // The app only ever moves the path on main (SwiftUI's binding,
            // or `receive()` deferred to the main queue). Unit tests drive
            // coordinators from a background executor and never fly anything.
            guard Thread.isMainThread else { return }
            MainActor.assumeIsolated {
                HeroFlightStore.shared.stackChanged(
                    stack: stack, before: before, after: after, incoming: incoming
                )
            }
        }
    }

    /// The URI whose cached tree the root level shows. Usually `rootUri`,
    /// but a screen opened at the tab's path with a query
    /// (`/home?ref=push` under `/home`) is the tab's root too. Its tree
    /// stays cached under the URI as navigated, so this points at it.
    @Published private(set) var rootLevelUri: String

    /// Most-recent rendered tree per URI for this tab (root + pushed).
    /// Plain storage, NOT `@Published`. The tabs
    /// renderer fills it from inside `body` (`cache(uri:node:)`), and a
    /// published write there is "Publishing changes from within view
    /// updates" — undefined behaviour that SwiftUI logged as a fault on
    /// every tab-root publish. Observers still recompose when the cache fills
    /// in for an inactive tab (sibling tabs would otherwise stay at their
    /// `Color.clear` cache-miss fallback): every write bumps
    /// `cacheGeneration` on the next main-queue turn, outside the update.
    private var nodeCache: [String: NativeUINode] = [:]

    @Published private(set) var cacheGeneration: Int = 0

    var rootNodeCache: [String: NativeUINode] { nodeCache }

    /// Per-URI observable trees for the pushed levels' views. See `StackLevel`.
    private let levels = StackLevels()

    private func storeNode(_ node: NativeUINode?, for uri: String) {
        if let node {
            nodeCache[uri] = node
        } else {
            nodeCache.removeValue(forKey: uri)
        }
        DispatchQueue.main.async { [weak self] in
            self?.cacheGeneration &+= 1
        }
    }

    /// Snapshot of `path` immediately after each PHP-driven mutation.
    /// `onPathChange` compares against this to differentiate PHP changes
    /// (no-op) from user-initiated pops (fire `sendSystemBackEvent`).
    private var phpSnapshot: [String] = []

    /// Last node ref the path-reconciliation logic acted on. Used to
    /// recognize stale body re-runs that would otherwise re-push the
    /// same URI; mirrors the guard in `NavigationCoordinator`.
    private var lastProcessedNode: NativeUINode?

    /// PHP router stack depth observed at this tab's root (a publish
    /// whose uri == rootUri). Lets pushed-level publishes translate
    /// absolute depth to a path length; 1 until learned.
    private var rootDepth: Int = 1

    init(rootUri: String) {
        self.rootUri = rootUri
        self.rootLevelUri = rootUri
    }

    /// The path a navigation URI addresses, without its query string or
    /// fragment. Mirrors PHP's `NativeRouter::pathOf()`.
    static func path(of uri: String) -> String {
        let withoutFragment = uri.split(separator: "#", maxSplits: 1, omittingEmptySubsequences: false).first ?? ""
        let path = withoutFragment.split(separator: "?", maxSplits: 1, omittingEmptySubsequences: false).first ?? ""
        return "/" + path.trimmingCharacters(in: CharacterSet(charactersIn: "/"))
    }

    /// The tab a pushed screen belongs to: the one whose own screen sits
    /// highest on PHP's router stack below it. `/people/42` opened from a
    /// Home tab at `/` (stack `/`, `/people/42`) stays in Home, though it
    /// starts with a People tab's URL. Nil when the screen is itself a
    /// tab's screen (a tab tap, or a navigation to another tab), or when
    /// no tab's screen is under it (an app launched into a sub-route), so
    /// the URL prefix match decides, as before.
    static func tabIndex(pushing uri: String, stack: [String], tabUrls: [String]) -> Int? {
        func tab(of entry: String) -> Int? {
            tabUrls.firstIndex { !$0.isEmpty && ($0 == entry || $0 == path(of: entry)) }
        }

        guard stack.last == uri, tab(of: uri) == nil else { return nil }

        return stack.dropLast().reversed().lazy.compactMap { tab(of: $0) }.first
    }

    /// Whether a publish's URI is this tab's root: the tab's URL itself,
    /// or the tab's path with a query.
    private func isRoot(_ uri: String) -> Bool {
        uri == rootUri || Self.path(of: uri) == rootUri
    }

    /// Whether a publish for `uri` at router `depth` is a level pushed on
    /// top of this tab's root, rather than the root itself. Read while
    /// rendering, before `receive` has moved `path`, so the renderer can
    /// keep the NavigationStack for a pushed screen from its first frame.
    func isPushedLevel(uri: String, depth: Int) -> Bool {
        guard !uri.isEmpty, !isRoot(uri) else { return false }
        // Same rule as Android's tabs renderer: deeper than the tab's root.
        return depth > rootDepth
    }

    /// Synchronously update the cache for this URI. Safe to call during
    /// a SwiftUI `body` evaluation: the store is plain and the
    /// recompose trigger is deferred.
    func cache(uri: String, node: NativeUINode) {
        guard !uri.isEmpty else { return }
        storeNode(node, for: uri)
    }

    /// Reconcile this tab's path with a PHP publish whose `currentUri`
    /// has been determined to belong to this tab.
    ///
    /// `depth` is the PHP router stack depth (`stack_depth` prop, 0 when
    /// absent). Depth-based reconciliation distinguishes pushing a NEW
    /// level whose URI already exists on this tab's stack from popping
    /// back to that level — see `NavigationCoordinator.receive`.
    ///
    /// `stack` is the URI of every screen on PHP's router stack, bottom
    /// first (`stack_uris` prop, empty when absent). The renderer only
    /// calls this when SwiftUI redraws the tabs, so a publish that lands
    /// just before another is never seen. When a tab root mounts and
    /// pushes a screen straight away (a tab opened from a push
    /// notification that opens what it's about), the root's publish is
    /// the one lost, and `rootDepth` is left where the tab last stood.
    /// The stack says where the root really is and what sits above it.
    func receive(uri: String, depth: Int = 0, stack: [String] = [], rootNode: NativeUINode) {
        guard !uri.isEmpty else { return }

        storeNode(rootNode, for: uri)
        // Redraw the level showing this URI: a pushed destination doesn't
        // redraw with the renderer's body while its push animates.
        levels.publish(rootNode, for: uri)

        if lastProcessedNode === rootNode {
            return
        }
        lastProcessedNode = rootNode

        let levelsAboveRoot = learnRoot(uri: uri, depth: depth, stack: stack)

        // Re-render of tab root — pop all pushed levels.
        if isRoot(uri) {
            if depth > 0 {
                rootDepth = depth
            }
            if rootLevelUri != uri {
                rootLevelUri = uri
            }
            if !path.isEmpty {
                path = []
            }
            phpSnapshot = path
            scheduleEviction()
            return
        }

        if depth > 0 {
            receiveByDepth(uri: uri, depth: depth, levelsAboveRoot: levelsAboveRoot)
            return
        }

        // ── Legacy URI-based reconciliation (no stack_depth prop) ──

        // Re-render of the current top-of-stack (state change at pushed level).
        if path.last == uri {
            phpSnapshot = path
            return
        }

        // PHP popped to an intermediate pushed level — trim path.
        if let idx = path.firstIndex(of: uri) {
            let nextPath = Array(path.prefix(idx + 1))
            phpSnapshot = nextPath
            path = nextPath
            scheduleEviction()
            return
        }

        // Push a new pushed level onto this tab's stack.
        let nextPath = path + [uri]
        phpSnapshot = nextPath
        path = nextPath
        scheduleEviction()
    }

    /// Moves `rootDepth` to the level of this tab's root on PHP's stack,
    /// and returns the URIs above it, top last. Nil when the publish
    /// carries no stack, the stack doesn't match the publish, or the
    /// tab's root isn't on it (an app launched straight into one of the
    /// tab's sub-routes), which leaves `rootDepth` as it was.
    private func learnRoot(uri: String, depth: Int, stack: [String]) -> [String]? {
        guard depth > 0, stack.count == depth, stack.last == uri,
              let rootIndex = stack.lastIndex(where: { isRoot($0) }) else {
            return nil
        }
        rootDepth = rootIndex + 1

        return Array(stack[(rootIndex + 1)...])
    }

    /// Depth-authoritative reconciliation for pushed levels; mirrors
    /// `NavigationCoordinator.receiveByDepth`.
    private func receiveByDepth(uri: String, depth: Int, levelsAboveRoot: [String]? = nil) {
        let target = depth - rootDepth
        guard target > 0 else {
            // Below/at root depth with a non-root URI — treat as a root
            // swap within the tab (replace at root); clear pushed levels.
            // The root level must show the swapped-in screen, or it keeps
            // the tab URL's tree — empty when the app launched straight
            // into a sub-route such as `/components/icon-button`.
            if rootLevelUri != uri {
                rootLevelUri = uri
            }
            if !path.isEmpty {
                path = []
            }
            phpSnapshot = path
            scheduleEviction()
            return
        }

        if path.count == target, path.last == uri {
            phpSnapshot = path
            return
        }

        var next = path
        if next.count > target {
            next = Array(next.prefix(target))
            if next.last != uri {
                next[target - 1] = uri
            }
        } else if next.count == target {
            next[target - 1] = uri
        } else if let levelsAboveRoot, levelsAboveRoot.count == target {
            // Pushed, and the stack names every level, including any whose
            // publish this tab never saw.
            next = levelsAboveRoot
        } else {
            // Pushed. Normally one level; backfill defensively if PHP
            // skipped levels (each backfilled entry renders from the same
            // cached URI until its own publish lands).
            while next.count < target - 1 {
                next.append(uri)
            }
            next.append(uri)
        }
        phpSnapshot = next
        path = next
        scheduleEviction()
    }

    /// Called from the renderer's `.onChange(of: coord.path)` for this
    /// tab. If the path matches our last PHP-driven snapshot the change
    /// is ours (no-op); otherwise a user-initiated swipe-back / system-
    /// back gesture shrunk the path — fire `sendSystemBackEvent` for
    /// each level lost so the PHP runloop pops to match.
    func onPathChange(newPath: [String]) {
        if newPath == phpSnapshot {
            return
        }
        let popsNeeded = phpSnapshot.count - newPath.count
        if popsNeeded > 0 {
            for _ in 0..<popsNeeded {
                NativeElementBridge.sendSystemBackEvent()
            }
        }
        phpSnapshot = newPath
    }

    /// Evict AFTER the transition window, never synchronously — same
    /// rationale as `NavigationCoordinator.scheduleEviction()`: PHP
    /// republishes within ~10ms of a back event, so a synchronous evict
    /// blanks the popping screen to `Color.clear` mid-animation and
    /// flashes the level below. Liveness is recomputed at fire time, so
    /// overlapping schedules are harmless.
    private func scheduleEviction() {
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.6) { [weak self] in
            self?.evictStaleCacheEntries()
        }
    }

    /// The observable tree for the pushed level at `uri`, for its view
    /// to observe. Safe to call from a view's `body`.
    func level(for uri: String) -> StackLevel {
        levels.level(for: uri)
    }

    /// Drop cache entries whose URI is no longer on this tab's stack.
    /// `rootUri` and the root level's URI are always live; pushed entries
    /// are live while present.
    private func evictStaleCacheEntries() {
        var live = Set(path)
        live.insert(rootUri)
        live.insert(rootLevelUri)
        for uri in nodeCache.keys where !live.contains(uri) {
            storeNode(nil, for: uri)
        }
        levels.retain(live)
    }
}

/// Holds per-tab coordinators by tab index. Used as `@StateObject` on
/// the tabs renderer so coordinators survive across publishes / body
/// re-runs (the bag is created once per renderer instance).
final class TabCoordinatorBag: ObservableObject {
    private var coords: [Int: PerTabNavigationCoordinator] = [:]

    /// Returns the coordinator for the given tab index, lazily creating
    /// one bound to `rootUri` on first access. Identity is (index +
    /// rootUri): a tabs→tabs chrome swap (two layouts that both use
    /// native tab chrome) reuses the renderer instance — and with it
    /// this bag — so index alone would hand the new layout's tab a
    /// stale coordinator rooted at the OLD layout's URL. `receive()`
    /// then treats the new tab root as a pushed level, which hides the
    /// tab bar. A mismatched `rootUri` mints a fresh coordinator
    /// (empty path → root level) instead.
    func coordinator(forIdx idx: Int, rootUri: String) -> PerTabNavigationCoordinator {
        if let existing = coords[idx], existing.rootUri == rootUri {
            return existing
        }
        let fresh = PerTabNavigationCoordinator(rootUri: rootUri)
        coords[idx] = fresh
        return fresh
    }
}
