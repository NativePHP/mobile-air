import SwiftUI

/// Native chrome renderer for the `native_root_tabs` sentinel. Uses
/// SwiftUI's `TabView` — system tab styling, selection
/// animation, and (on iOS 26+) Liquid Glass material on the bar by
/// default.
///
/// **Tab content semantics.** TabView wants every tab view alive at
/// once, but PHP only ever has the active tab's tree in hand. So:
///   - Inactive tabs render `Color.clear` placeholders (zero memory)
///   - Active tab renders the screen content child (the non-tab,
///     non-action child of the sentinel)
///   - The "active" index is read from `bottom_nav_item.active` (the
///     framework's `TabBar::highlight()` already sets exactly one
///     tab's `active` based on the current URI)
///
/// **Selection sync.**
///   - User taps a tab → SwiftUI's `selection` updates → onChange fires
///     `sendPressEvent` on that tab's `onPress` (auto-wired by
///     `BottomNavItem::resolveProps()` to a `replace` navigation toward
///     the tab's URL) → PHP publishes the new tree at the new URL →
///     re-rendered tree has `active = true` on the just-tapped tab →
///     activeTabIdx updates → set `selection` to match (no-op, already
///     there).
///   - PHP-initiated tab swap (e.g. programmatic `replace()`): same
///     publish flow → activeTabIdx changes → set `selection` → SwiftUI
///     animates the swap. We don't fire press (already at activeTabIdx).
///
/// **Rapid re-taps (stale publish suppression).** Tab navigations aren't
/// cancellable PHP-side: once a tap's `replace` starts rendering, the
/// runloop publishes that screen no matter what the user taps meanwhile.
/// So a tap sequence Home → Contacts (slow) → Home used to end up on
/// Contacts: the Home re-tap was swallowed (selection == owning tab),
/// and the late Contacts publish then yanked `selection` back. Tracked
/// intent fixes both halves:
///   - `pendingTabId` records the user's latest tab tap while its
///     navigation is in flight; tabs it displaced go in
///     `supersededTabIds`.
///   - A publish for a superseded tab is stale: don't sync `selection`
///     to it. The user's re-tap press was sent against a tree whose
///     component had already exited, so PHP dropped its callback id —
///     re-fire the pending tab's press with THIS publish's fresh id and
///     wait for the next publish instead.
///   - A publish for the pending tab (or any unrelated URI — e.g. a
///     mount() redirect) settles the race: clear the trackers and sync
///     selection as before.
///
/// **Three-tier appearance** (matches NavigationStack):
///   - No `background_color` → defaults; on iOS 26+ Liquid Glass.
///   - `background_color` set → `.toolbarBackground(.visible, .tabBar)`
///     with the explicit color → opaque native bar.
///   - Inline `<native:bottom-nav>` blade bypasses entirely.
struct NativeRootTabsRenderer: View {
    let node: NativeUINode

    // String-id-based selection rather than Int index — the tabs list
    // can change between publishes (e.g. when a search-role tab is
    // omitted because the active screen doesn't define searchItems()),
    // and an Int index can fall out of range during reconciliation,
    // which silently breaks the TabView's rendering. The string id is
    // stable across publishes for the same tab.
    @State private var selection: String = ""
    @StateObject private var tabBag = TabCoordinatorBag()
    @State private var customPresentationHiddenForPush = false

    /// The tab the user most recently tapped, while its `replace`
    /// navigation is still in flight PHP-side. Cleared when a publish
    /// settles the race (see "Rapid re-taps" in the header comment).
    @State private var pendingTabId: String?

    /// Tabs whose in-flight navigation the user superseded by tapping
    /// another tab before the publish landed. A publish for one of these
    /// is stale — it must not move `selection`.
    @State private var supersededTabIds: Set<String> = []

    var body: some View {
        let tabs = node.children.filter { $0.type == "bottom_nav_item" }
        let accessory = node.children.first { $0.type == "tab_accessory" }
        let currentUri = node.props.getString("current_uri", default: "")
        let tabHighlight = node.props.getString("tab_highlight", default: "")
        let highlightedIdx: Int? = tabHighlight.isEmpty
            ? nil
            : tabs.firstIndex { $0.props.getString("id", default: "") == tabHighlight }
        // Determine which tab "owns" the current URI via an explicit
        // `TabBarOptions::highlight()` override first, then longest URL
        // prefix match against tab URLs. This is what lets a pushed
        // sub-route (e.g. `/syncup-native/chat/123` under a
        // `/syncup-native` Chats tab) render INSIDE the Chats tab's
        // NavigationStack rather than full-screen-replacing the layout.
        // Falls back to `BottomNavItem.active` (TabBar::highlight set
        // the same way) so non-prefix tab layouts still pick correctly.
        let owningIdx = highlightedIdx
            ?? owningTabIndex(for: currentUri, tabs: tabs)
            ?? (tabs.firstIndex { $0.props.getBool("active") } ?? 0)
        let owningId = owningIdx < tabs.count
            ? tabs[owningIdx].props.getString("id", default: "")
            : ""

        // Sync the owning tab's coordinator with this publish — cache
        // synchronously so the destination resolver always sees the
        // freshest tree, then defer the path mutation (push / pop) via
        // async since `path` is @Published.
        if !currentUri.isEmpty, owningIdx < tabs.count {
            let owningRootUri = tabs[owningIdx].props.getString("url", default: "")
            let stackDepth = node.props.getInt("stack_depth", default: 0)
            let stackUris = node.props.getString("stack_uris", default: "")
                .split(separator: "\n", omittingEmptySubsequences: false)
                .map(String.init)
            let coord = tabBag.coordinator(forIdx: owningIdx, rootUri: owningRootUri)
            coord.cache(uri: currentUri, node: node)
            DispatchQueue.main.async {
                coord.receive(uri: currentUri, depth: stackDepth, stack: stackUris, rootNode: node)
            }
        }

        let activeArgb = node.props.getColor("active_color", default: 0)
        let activeColor: Color = activeArgb != 0 ? Color(argb: activeArgb) : .accentColor
        let bgArgb = node.props.getColor("background_color", default: 0)
        let isDark = node.props.getBool("dark")
        // iOS 26's scroll edge effect under the bar, for each tab's root
        // level: "soft" (default), "hard" or "none". See
        // `TabBarEdgeBlurModifier`.
        let edgeBlur = node.props.getString("edge_blur", default: "soft")

        // `TabBar::labelVisibility('labeled'|'selected'|'unlabeled')`.
        // Defaults to "labeled" — matches Apple's TabView default.
        //   - "unlabeled" → Instagram pattern (icons only). We pass an
        //     empty title to `Tab(_:systemImage:value:)` AND configure
        //     `UITabBarAppearance` to suppress the title slot so the
        //     icon centers vertically in the bar.
        //   - "selected" → only the currently-active tab shows its label
        //     (matches the legacy custom `NativeBottomNav` behavior).
        //   - "labeled" → always show labels (default).
        let labelVisibility = node.props.getString("label_visibility", default: "labeled")
        // Per-layout / per-bar tab-label font (font_name prop), resolved
        // through the plugin seam. Applied via UITabBarAppearance below —
        // iOS 26 Liquid Glass bars reject appearance overrides, so labels
        // keep the default font there (documented best-effort).
        let chromeFontName = NativeChromeFontResolver.postScriptName(
            for: node.props.getString("font_name", default: "")
        )

        // Folded NavBar config — present when the layout supplies both
        // bars. Tabs render an inner NavigationStack with toolbar even
        // when this is empty (so per-tab pushes still get a back chevron).
        let navBack = node.props.getBool("nav_back")
        let navTitleText = node.props.getString("nav_title", default: "")
        let navBgArgb = node.props.getColor("nav_background_color", default: 0)
        let navTextArgb = node.props.getColor("nav_text_color", default: 0)
        // A custom title view (logo / titleView) is reason enough to show the
        // bar even with no string title / back button — otherwise a layout that
        // sets only `titleView()` gets no nav bar and the logo never renders.
        let hasTitleView = node.children.contains { $0.type == "top_bar_title" }
        // a bar carrying only actions must still render.
        let hasNavActions = node.children.contains { $0.type == "top_bar_action" }
        // A screen pushed inside a tab always keeps the tab's NavigationStack,
        // whatever its title: the stack is what pushes it and gives it a
        // back button. Without this, a pushed screen whose first frame has an
        // empty title (still loading its name) tore the stack down to the
        // bare tab root, the bar disappeared and the content jumped up, and
        // the push only happened once a frame arrived with a title.
        let isPushedLevel: Bool = {
            guard !currentUri.isEmpty, owningIdx < tabs.count else { return false }
            let owningRootUri = tabs[owningIdx].props.getString("url", default: "")
            return tabBag.coordinator(forIdx: owningIdx, rootUri: owningRootUri)
                .isPushedLevel(uri: currentUri, depth: node.props.getInt("stack_depth", default: 0))
        }()
        let hasNavBar = navBack || isPushedLevel || !navTitleText.isEmpty || hasTitleView || hasNavActions

        // Search-tab plumbing for iOS 26's `Tab(role: .search)` floating
        // Liquid Glass capsule. `SearchTabContainer` owns the query state
        // and attaches `.searchable` to its `NavigationStack` (Apple's
        // documented structure); `NativeSearchTabRoot` renders the results
        // list inside it. These props configure that container.
        let searchPlaceholder = node.props.getString("nav_search_placeholder", default: "")
        let searchMode = node.props.getString("nav_search_mode", default: "static")
        let searchDebounceMs = node.props.getInt("nav_search_debounce_ms", default: 250)
        let searchOnQueryCb = Int(node.props.getCallbackId("nav_search_on_query"))
        let searchOnSubmitCb = Int(node.props.getCallbackId("nav_search_on_submit"))
        // Each search item is a `search_item` child node of the tabs
        // root (parallel to `bottom_nav_item`). PHP couldn't carry the
        // mixed string/object/element item shapes through the prop
        // wire format, so they ride the existing tree path instead.
        let searchItemNodes = node.children.filter { $0.type == "search_item" }

        // Explicit `return` switches the body out of @ViewBuilder mode so
        // the side-effect `if !currentUri.isEmpty { … }` block above is a
        // plain statement (not a "view" with a `()` result) — same pattern
        // as `NativeRootStackRenderer.body`.
        // Pre-extract stable string ids alongside each tab — `NativeUINode.id`
        // is a per-publish FlatBuffer index that regenerates each tree, so
        // it isn't a stable ForEach identity across publishes. The PHP-side
        // slugified id (e.g. "home", "profile") is stable.
        let regularTabEntries: [(id: String, idx: Int, tab: NativeUINode)] = tabs
            .enumerated()
            .compactMap { idx, tab in
                tab.props.getBool("search")
                    ? nil
                    : (id: tab.props.getString("id", default: "tab_\(idx)"), idx: idx, tab: tab)
            }
        // Search-role tab is handled OUTSIDE the ForEach via a separate
        // conditional `if` — Apple's documented pattern for conditional
        // search tabs (`if selectedTab == 0 || selectedTab == 3`).
        // Putting it inside a ForEach with the regular tabs causes the
        // entire bar to drop out when the tab appears/disappears.
        let searchTabIdx = tabs.firstIndex { $0.props.getBool("search") }
        let searchTabIdString: String? = searchTabIdx.map { idx in
            tabs[idx].props.getString("id", default: "tab_\(idx)")
        }
        // Show the search tab when any of:
        //   - dynamic mode (results come on demand after the user
        //     types — the tab must be tappable even with zero items
        //     since that's the pre-typing state)
        //   - the active screen has static items injected
        //   - the user is currently on the search tab (sticky — keeps
        //     the tab from yanking itself out the instant they tap it)
        let shouldShowSearchTab = searchMode == "dynamic"
            || !searchItemNodes.isEmpty
            || selection == searchTabIdString

        let visibleTabEntries = tabs.enumerated().compactMap { index, tab in
            (!tab.props.getBool("search") || shouldShowSearchTab) ? (index, tab) : nil
        }
        let presentationIdentifier = node.props.getString("tab_presentation_id", default: "")
        let requestsCustomPresentation = !presentationIdentifier.isEmpty && presentationIdentifier != "system"
        let presentationJSON = requestsCustomPresentation
            ? node.props.getString("tab_presentation_configuration", default: "")
            : ""
        let presentationConfiguration = requestsCustomPresentation
            ? NativeTabPresentationConfiguration(json: presentationJSON)
            : nil
        let customPresenter = NativeTabPresentationRegistry.shared.resolve(
            identifier: presentationIdentifier,
            configuration: presentationConfiguration
        )
        let descriptorEntries: [(index: Int, descriptor: NativeTabDescriptor)] = customPresenter == nil
            ? []
            : visibleTabEntries.map { index, tab in
            let sourceId = tab.props.getString("id", default: "tab_\(index)")
            let label = tab.props.getString("label", default: "")
            let url = tab.props.getString("url", default: "")
            let role: NativeTabRole = tab.props.getBool("search")
                ? .search
                : (url.isEmpty ? .action : .navigation)
            let badge = tab.props.getString("badge", default: "")
            return (
                index: index,
                descriptor: NativeTabDescriptor(
                    id: nativeTabPresentationIdentifier(sourceIdentifier: sourceId, index: index),
                    label: label,
                    accessibilityLabel: label,
                    icon: tab.props.getString("icon", default: "circle"),
                    badge: badge.isEmpty ? nil : badge,
                    showsNews: tab.props.getBool("news"),
                    role: role
                )
            )
        }
        let tabDescriptors = descriptorEntries.map(\.descriptor)
        let isRegularTabSelected = searchTabIdString.map { selection != $0 } ?? true
        let hidesCustomPresentation = nativeTabPresentationIsHidden(
            explicitlyHidden: node.props.getBool("hide_tab_bar"),
            hasPushedDestination: isRegularTabSelected && customPresentationHiddenForPush
                && tabBarHidesOnPush(node) && !node.props.getBool("show_tab_bar")
        )
        let presentationContext = presentationConfiguration.map { configuration in
            return NativeTabPresentationContext(
                tabs: tabDescriptors,
                selectedTabIdentifier: nativeTabPresentationSelectedIdentifier(
                    sourceIdentifiers: tabs.enumerated().map { index, tab in
                        tab.props.getString("id", default: "tab_\(index)")
                    },
                    selectedSourceIdentifier: selection,
                    fallbackIndex: owningIdx
                ),
                configuration: configuration,
                isHidden: hidesCustomPresentation,
                activate: { identifier in
                    guard let entry = descriptorEntries.first(where: { $0.descriptor.id == identifier }) else { return }
                    requestTabActivation(at: entry.index, tabs: tabs, owningId: owningId)
                }
            )
        }

        // Tab refs in the order the bar shows them (regular tabs, then the
        // search tab when it is shown), for TabBarItemIdentifierProbe.
        let barItems: [TabBarItemIdentifierProbe.Item] = (
            regularTabEntries.map(\.tab)
                + (shouldShowSearchTab ? searchTabIdx.map { [tabs[$0]] } ?? [] : [])
        ).map {
            .init(
                title: $0.props.getString("label", default: ""),
                ref: tabRef($0),
                badgeArgb: $0.props.getColor("badge_color", default: 0)
            )
        }

        return TabView(selection: $selection) {
            // Regular (non-search) tabs via ForEach. Keyed off the
            // stable PHP-side id so SwiftUI preserves identity across
            // publishes (was previously keyed off enumerated offset,
            // which shifted when tab counts changed and mangled
            // TabView's internal state).
            ForEach(regularTabEntries, id: \.id) { entry in
                let tab = entry.tab
                let idx = entry.idx
                let rawLabel = tab.props.getString("label", default: "")
                let icon = tab.props.getString("icon", default: "circle")
                let tabId = entry.id
                let tabRootUri = tab.props.getString("url", default: "")
                let coord = tabBag.coordinator(forIdx: idx, rootUri: tabRootUri)

                // Per-tab label visibility resolution — passing an
                // empty string keeps the system Tab styling intact
                // (the closure-`label:` form would opt out of Liquid
                // Glass entirely). The empty title space is suppressed
                // by the `UITabBarAppearance` modifier applied below.
                //
                // No outline → fill swap: iOS 26 Liquid Glass tab bars
                // auto-promote every SF symbol to `.fill` regardless
                // of what we pass, and the selection indicator is the
                // pill background (not the icon variant). Trying to
                // fight the system here is pointless — Apple's own
                // apps (Music, Mail, Photos) all show filled icons in
                // every tab state on iOS 26.
                let label: String = {
                    switch labelVisibility {
                    case "unlabeled":
                        return ""
                    case "selected":
                        return tabId == selection ? rawLabel : ""
                    default:
                        return rawLabel
                    }
                }()

                Tab(label, nativeIcon: icon, value: tabId) {
                    PerTabContent(
                        coordinator: coord,
                        hasNavBar: hasNavBar,
                        fallbackTitle: navTitleText,
                        fallbackDisplayMode: node.props.getString("nav_display_mode", default: "inline"),
                        fallbackShowBack: navBack,
                        fallbackTextArgb: navTextArgb,
                        fallbackBgArgb: navBgArgb,
                        edgeBlur: edgeBlur,
                        isSelected: tabId == selection,
                        onPushVisibilityChange: { hidden in
                            if customPresentationHiddenForPush != hidden {
                                customPresentationHiddenForPush = hidden
                            }
                        }
                    )
                    .modifier(SystemTabBarSuppressionModifier(
                        suppressed: customPresenter != nil
                    ))
                    .background(TabBarItemIdentifierProbe(items: barItems, selection: selection))

                }
                .badge(badgeFor(tab))
                // PHP `ref` → the tab button's accessibility identifier.
                // SwiftUI copies this onto the UITab once an accessibility
                // client is running (without it, it writes the icon name
                // there), which can be too late for a test that reads the
                // bar at launch; TabBarItemIdentifierProbe covers that.
                .accessibilityIdentifier(tabRef(tab), isEnabled: !tabRef(tab).isEmpty)
            }

            // Conditional search tab — Apple's "if inside TabView" pattern.
            // Declaring it outside ForEach (with a static `if`) keeps the
            // TabView declarative structure stable enough for SwiftUI to
            // diff add/remove correctly. Inside a ForEach this broke and
            // dropped the entire bar.
            if shouldShowSearchTab, let searchIdx = searchTabIdx, let searchId = searchTabIdString {
                let searchTab = tabs[searchIdx]
                let searchLabel = searchTab.props.getString("label", default: "Search")
                let searchIcon = searchTab.props.getString("icon", default: "magnifyingglass")
                Tab(searchLabel, nativeIcon: searchIcon, value: searchId, role: .search) {
                    SearchTabContainer(
                        placeholder: searchPlaceholder,
                        itemNodes: searchItemNodes,
                        mode: searchMode,
                        onQueryCallbackId: searchOnQueryCb,
                        onSubmitCallbackId: searchOnSubmitCb,
                        debounceMs: searchDebounceMs
                    )
                    .modifier(SystemTabBarSuppressionModifier(
                        suppressed: customPresenter != nil
                    ))
                }
                .badge(badgeFor(searchTab))
                .accessibilityIdentifier(tabRef(searchTab), isEnabled: !tabRef(searchTab).isEmpty)
            }
        }
        .tint(activeColor)
        .modifier(ExplicitBarBackgroundModifier(
            argb: bgArgb,
            placement: .tabBar
        ))
        .preferredColorScheme(isDark ? .dark : nil)
        .modifier(TabBarLabelVisibilityModifier(mode: labelVisibility, fontName: chromeFontName))
        .modifier(TabBarMinimizeModifier(
            onScrollDown: node.props.getBool("minimize_on_scroll")
        ))
        .modifier(TabBarAccessoryModifier(accessory: customPresenter == nil ? accessory : nil))
        .modifier(SearchTabActivationModifier())
        .modifier(CustomTabPresentationModifier(
            presenter: customPresenter,
            context: presentationContext,
            accessory: accessory
        ))
        .onAppear {
            selection = owningId
            if requestsCustomPresentation, customPresenter == nil {
                let reason = presentationConfiguration == nil ? "invalid configuration" : "is not registered"
                NativeTabPresentationRegistry.diagnostic(
                    "Tab presenter '\(presentationIdentifier)' \(reason); using the system tab bar."
                )
            }
        }
        .onChange(of: presentationIdentifier) { _ in
            if requestsCustomPresentation, customPresenter == nil {
                let reason = presentationConfiguration == nil ? "invalid configuration" : "is not registered"
                NativeTabPresentationRegistry.diagnostic(
                    "Tab presenter '\(presentationIdentifier)' \(reason); using the system tab bar."
                )
            }
        }
        .onChange(of: owningId) { newId in
            // PHP-driven owning-tab change (publish landed under a
            // different tab's URL prefix) — sync our SwiftUI selection.
            if let pending = pendingTabId, newId != pending {
                if supersededTabIds.contains(newId),
                   let tab = tabs.first(where: { $0.props.getString("id", default: "") == pending }),
                   tab.onPress != 0 {
                    // Stale publish: a navigation the user superseded by
                    // tapping again finished late. Hold `selection` where
                    // the user put it, and re-fire the pending tab's
                    // press — the tap-time press carried the previous
                    // tree's callback id, which the component that just
                    // published doesn't own, so PHP dropped it. This
                    // tree's id is live.
                    NativeElementBridge.sendPressEvent(tab.onPress, nodeId: tab.id)
                    return
                }
                // Unrelated navigation won the race (programmatic
                // replace, mount() redirect, or the pending tab left
                // the layout) — accept the publish as authoritative.
            }
            pendingTabId = nil
            supersededTabIds.removeAll()
            if selection != newId {
                selection = newId
            }
        }
        .onChange(of: currentUri) { _ in
            // A navigation changed the active URI (e.g. the user tapped
            // a search result, which `navigate`s to its route). If we're
            // parked on the search-role tab, move selection to the
            // destination's owning tab so the pushed screen is revealed
            // and the search UI dismisses.
            //
            // The `.onChange(of: owningId)` sync above is NOT enough:
            // when the result's route is owned by the same tab that was
            // active when the search ran (e.g. searching the docs from
            // the Docs tab, then opening a docs page), `owningId` never
            // changes, so that handler never fires — and the user is
            // stranded on the search tab, which now shows an empty
            // result set because the new publish carries no search items.
            guard let searchId = searchTabIdString else { return }
            if selection == searchId, owningId != searchId {
                selection = owningId
            }
        }
        .onChange(of: selection) { newId in
            activateSelection(newId, tabs: tabs, owningId: owningId)
        }
    }

    private func requestTabActivation(at index: Int, tabs: [NativeUINode], owningId: String) {
        guard tabs.indices.contains(index) else { return }
        let identifier = tabs[index].props.getString("id", default: "tab_\(index)")
        if selection == identifier {
            activateTab(at: index, tabs: tabs, owningId: owningId)
        } else {
            selection = identifier
        }
    }

    private func activateSelection(_ newId: String, tabs: [NativeUINode], owningId: String) {
        if newId == owningId && pendingTabId == nil { return }
        guard let index = tabs.firstIndex(where: { $0.props.getString("id", default: "") == newId }) else { return }
        activateTab(at: index, tabs: tabs, owningId: owningId)
    }

    private func activateTab(at index: Int, tabs: [NativeUINode], owningId: String) {
        guard tabs.indices.contains(index) else { return }
        let tab = tabs[index]
        let newId = tab.props.getString("id", default: "tab_\(index)")
        if newId == owningId && pendingTabId == nil { return }
        let url = tab.props.getString("url", default: "")
        let isSearch = tab.props.getBool("search")
        if tab.onPress != 0 {
            if !url.isEmpty && !isSearch {
                if let previous = pendingTabId, previous != newId {
                    supersededTabIds.insert(previous)
                }
                pendingTabId = newId
            }
            NativeElementBridge.sendPressEvent(tab.onPress, nodeId: tab.id)
        }
        if url.isEmpty && !isSearch {
            DispatchQueue.main.async {
                selection = pendingTabId ?? owningId
            }
        }
    }

    /// Longest URL prefix match against tab URLs. A pushed sub-route
    /// (e.g. `/syncup-native/chat/123`) returns the index of the tab
    /// whose URL is the longest prefix of `currentUri`. Returns nil if
    /// no tab claims the URI; the caller should fall back to PHP's
    /// `BottomNavItem.active` flag.
    ///
    /// Matches on the path, so a screen opened with a query
    /// (`/home?ref=push`) still belongs to the `/home` tab. A tab whose
    /// own URL carries a query (`/remotes?tab=closed`) matches the full
    /// URI, and being longer, wins. Same rule as `TabBar::highlight()`.
    private func owningTabIndex(for currentUri: String, tabs: [NativeUINode]) -> Int? {
        guard !currentUri.isEmpty else { return nil }
        let currentPath = PerTabNavigationCoordinator.path(of: currentUri)
        var bestIdx: Int? = nil
        var bestLen: Int = -1
        for (idx, tab) in tabs.enumerated() {
            let tabUrl = tab.props.getString("url", default: "")
            guard !tabUrl.isEmpty else { continue }
            let isMatch = currentUri == tabUrl
                || currentPath == tabUrl
                || currentPath.hasPrefix(tabUrl + "/")
            if isMatch && tabUrl.count > bestLen {
                bestIdx = idx
                bestLen = tabUrl.count
            }
        }
        return bestIdx
    }

    /// The tab item's PHP `ref` (`Tab::ref()` / `ref="…"`), or "".
    private func tabRef(_ tab: NativeUINode) -> String {
        tab.props.getString("ref", default: "")
    }

    /// On the new `Tab(value:role:)` API, `.badge` accepts a `Text?` — nil
    /// means "no badge". Passing an empty string would render an empty
    /// red presence bubble (the iOS 18+ behavior), so explicit-text vs.
    /// nil is the only correct distinction.
    ///   - `badge` prop set → show that string
    ///   - `news` flag set → show a bullet (renders as a red dot)
    ///   - neither → return nil so no badge is drawn at all
    private func badgeFor(_ tab: NativeUINode) -> Text? {
        let badge = tab.props.getString("badge", default: "")
        if !badge.isEmpty { return Text(badge) }
        if tab.props.getBool("news") { return Text("•") }
        return nil
    }
}

/// One tab's content area — hosts its own NavigationStack bound to the
/// per-tab coordinator's path. Each pushed level inside the tab reads
/// its toolbar config (title, back, actions, colors) from its own
/// cached node, so a chat detail (pushed) gets its own title + actions
/// independently of the tab root's toolbar.
///
/// `fallback*` props come from the layout's folded NavBar — used only
/// before the tab's coordinator has cached anything (cold-start frame
/// for an inactive tab) so the inner NavigationStack still renders
/// something with a sensible toolbar.
private struct PerTabContent: View {
    @ObservedObject var coordinator: PerTabNavigationCoordinator
    let hasNavBar: Bool
    let fallbackTitle: String
    let fallbackDisplayMode: String
    let fallbackShowBack: Bool
    let fallbackTextArgb: Int
    let fallbackBgArgb: Int
    let edgeBlur: String
    let isSelected: Bool
    let onPushVisibilityChange: (Bool) -> Void

    var body: some View {
        if hasNavBar {
            NavigationStack(path: $coordinator.path) {
                // Each level names itself to the morph store (`heroScreen`),
                // scoped by tab so two tabs can't collide. See
                // `HeroFlightStore`.
                levelView(uri: coordinator.rootLevelUri, isRoot: true)
                    .environment(\.heroScreen, HeroFlightStore.screenId(
                        stack: coordinator.rootUri, uri: coordinator.rootLevelUri
                    ))
                    .navigationDestination(for: String.self) { uri in
                        StackLevelView(level: coordinator.level(for: uri)) {
                            levelView(uri: uri, isRoot: false)
                                .environment(\.heroScreen, HeroFlightStore.screenId(
                                    stack: coordinator.rootUri, uri: uri
                                ))
                        }
                    }
            }
            .id(coordinator.rootUri)
            .onChange(of: coordinator.path) { newPath in
                coordinator.onPathChange(newPath: newPath)
                reportPushVisibility(path: newPath)
            }
            .onAppear { reportPushVisibility(path: coordinator.path) }
            .onChange(of: isSelected) { _ in reportPushVisibility(path: coordinator.path) }
        } else {
            levelContent(for: coordinator.rootNodeCache[coordinator.rootLevelUri])
                .onAppear { reportPushVisibility(path: []) }
                .onChange(of: isSelected) { _ in reportPushVisibility(path: []) }
        }
    }

    private func reportPushVisibility(path: [String]) {
        guard isSelected else { return }
        onPushVisibilityChange(!path.isEmpty)
    }

    @ViewBuilder
    private func levelView(uri: String, isRoot: Bool) -> some View {
        if let cached = coordinator.rootNodeCache[uri] {
            renderLevel(cached, isRoot: isRoot)
        } else {
            // Nothing cached for this level yet. `levelContent` backgrounds
            // the rendered path; this branch never reaches it, so it takes
            // the window background itself rather than flashing the
            // TabView's container on the first tap of a fresh tab.
            let titleDisplayMode = tabsTitleDisplayMode(fallbackDisplayMode, hasTitleView: false)
            Color.clear
                .navigationTitle(fallbackTitle)
                .navigationBarTitleDisplayMode(titleDisplayMode)
                .modifier(TabsToolbarModifier(
                    showBack: fallbackShowBack && isRoot,
                    title: fallbackTitle,
                    subtitle: "",
                    titleNode: nil,
                    actions: [],
                    textArgb: fallbackTextArgb,
                    bgArgb: fallbackBgArgb,
                    inline: titleDisplayMode == .inline
                ))
                .modifier(WindowBackgroundModifier())
        }
    }

    @ViewBuilder
    private func renderLevel(_ root: NativeUINode, isRoot: Bool) -> some View {
        let title = root.props.getString("nav_title", default: fallbackTitle)
        let subtitle = root.props.getString("nav_subtitle", default: "")
        // Per-screen explicit hide signal (PHP-side `$hidesTabBar` /
        // `tabBarOptions()->hidden()`). Unions with the `!isRoot`
        // path-depth signal in `HideTabBarOnPushModifier` so either can
        // request hiding — useful for tab-root screens that want the bar
        // hidden anyway, which path-depth alone can't express.
        let forceHideTabBar = root.props.getBool("hide_tab_bar")
        // Bar-level `TabBar::hideOnPush(false)` and per-screen
        // `tabBarOptions()->hidden(false)` keep the bar on pushed levels.
        let hidesOnPush = tabBarHidesOnPush(root)
        let forceShowTabBar = root.props.getBool("show_tab_bar")
        // Per-screen nav-bar opt-out (PHP-side `$hidesNavBar` /
        // `navigationOptions()->hidden()`). Hides the toolbar for this
        // destination only — the NavigationStack survives so push / pop
        // keep working.
        let hideNavBar = root.props.getBool("hide_nav_bar")
        // Manual back chevron only shows at the tab's root level — at
        // that level there's no NavigationStack history to pop, so the
        // chevron fires `sendSystemBackEvent` to leave the tabs entirely
        // (back to the launcher / wherever the user came from).
        // Pushed levels get NavigationStack's automatic system chevron
        // which pops the path natively.
        let layoutShowBack = root.props.getBool("nav_back") || fallbackShowBack
        let manualBack = layoutShowBack && isRoot
        let textArgb = root.props.getColor("nav_text_color", default: fallbackTextArgb)
        let bgArgb = root.props.getColor("nav_background_color", default: fallbackBgArgb)
        let actions = root.children.filter { $0.type == "top_bar_action" }
        // Custom principal-slot content (logo / titleView) — replaces the
        // string title when present.
        let titleNode = root.children.first { $0.type == "top_bar_title" }
        // Bottom-pinned content (chat input, search bar, etc.) — extracted
        // out of children so it doesn't render inline; the actual content
        // is the BottomBar wrapper's first child.
        let bottomBar = root.children.first { $0.type == "bottom_bar" }
        let screenContent = root.children.first {
            $0.type != "bottom_nav_item"
                && $0.type != "top_bar_action"
                && $0.type != "tab_accessory"
                && $0.type != "bottom_bar"
                && $0.type != "top_bar_title"
                && !NativeRootHostRegistry.shared.consumes($0.type)
        }

        // Inline search field — Apple HIG pattern. iOS attaches
        // `.searchable` to the destination's nav bar when the screen's
        // `NavBarOptions::searchBar(...)` set `nav_search_*` props on
        // the folded chrome. `placeholder.isEmpty` no-ops the modifier
        // so non-search screens render unchanged.
        //
        // BUT when the layout has a dedicated search-role tab, those same
        // `nav_search_*` props on the tabs root are that TAB's search
        // config (consumed by `SearchTabContainer`), not a per-screen
        // search bar. Applying them here too would put a SECOND search
        // field at the top of every regular tab that forwards the query
        // but shows no results — the results only render in the search
        // tab. Suppress the nav-bar searchable whenever a search tab
        // exists so search lives solely in the search-role capsule.
        let hasSearchTab = root.children.contains {
            $0.type == "bottom_nav_item" && $0.props.getBool("search")
        }
        let searchPlaceholder = hasSearchTab
            ? ""
            : root.props.getString("nav_search_placeholder", default: "")
        let searchOnQueryCb = Int(root.props.getCallbackId("nav_search_on_query"))
        let searchDebounceMs = root.props.getInt("nav_search_debounce_ms", default: 300)
        let titleDisplayMode = tabsTitleDisplayMode(
            root.props.getString("nav_display_mode", default: fallbackDisplayMode),
            hasTitleView: titleNode != nil
        )

        levelContent(for: root, screenContent: screenContent)
            // Always set the string title, even when a titleView lockup owns
            // the visible slot (the `.principal` toolbar item overrides what
            // is drawn): the back-chevron long-press history menu and
            // accessibility label this level from `navigationTitle` —
            // blanking it renders those entries as empty glass pills.
            .navigationTitle(title)
            .navigationBarTitleDisplayMode(titleDisplayMode)
            // Large and automatic bars take the subtitle from the system
            // (iOS 26+); inline bars stack it under the title in the
            // `.principal` slot, as the stack renderer does.
            .modifier(NavigationSubtitleModifier(
                subtitle: subtitle,
                showsAsPrincipal: titleDisplayMode == .inline
            ))
            .modifier(TabsToolbarModifier(
                showBack: manualBack,
                title: title,
                subtitle: subtitle,
                titleNode: titleNode,
                actions: actions,
                textArgb: textArgb,
                bgArgb: bgArgb,
                inline: titleDisplayMode == .inline
            ))
            .modifier(HideNavBarModifier(hidden: hideNavBar))
            .modifier(SearchableNavBarModifier(
                placeholder: searchPlaceholder,
                callbackId: searchOnQueryCb,
                nodeId: root.id,
                debounceMs: searchDebounceMs,
                // Same mapping as the stack renderer.
                alwaysVisible: ["collapse", "pinned"].contains(
                    root.props.getString("nav_scroll_behavior", default: "")
                )
            ))
            // Hide the parent TabView's tab bar on any pushed level
            // FIRST — matches Apple's iMessage / Music / Mail pattern
            // where pushed levels (chat detail, now-playing) get the
            // full screen. Crucially, this changes the available safe
            // area, so any subsequent `safeAreaInset(.bottom)` (the
            // bottom-bar modifier below) pins to the correct edge.
            // Inverting the order leaves the bar latched to where the
            // tab bar *used to be* — visually mid-screen.
            .modifier(HideTabBarOnPushModifier(
                isRoot: isRoot,
                forceHide: forceHideTabBar,
                hidesOnPush: hidesOnPush,
                forceShow: forceShowTabBar
            ))
            .modifier(BottomBarInsetModifier(bottomBar: bottomBar))
            // Outside the bottom bar, so a root-level bar's own edge blur
            // wins for its region. Only where the tab bar shows. Soft draws
            // our own progressive blur band over the level, under the tab
            // bar (see `TabBarProgressiveBlur`).
            .modifier(TabBarEdgeBlurModifier(
                style: isRoot && !forceHideTabBar ? edgeBlur : "",
                hasBottomBar: bottomBar != nil
            ))
    }

    @ViewBuilder
    private func levelContent(for cached: NativeUINode?, screenContent: NativeUINode? = nil) -> some View {
        let content: NativeUINode? = screenContent ?? cached?.children.first {
            $0.type != "bottom_nav_item"
                && $0.type != "top_bar_action"
                && $0.type != "tab_accessory"
                && $0.type != "bottom_bar"
                && $0.type != "top_bar_title"
                && !NativeRootHostRegistry.shared.consumes($0.type)
        }
        Group {
            if let content {
                NodeView(node: content)
                    // Tapping outside a focused field dismisses the keyboard, the
                    // same as on a chrome-less screen. Attached to the screen
                    // content, not the TabView — a tap on the tab bar is the bar's
                    // business, and wrapping the TabView risks iOS 26's search
                    // capsule (mobile-air #308).
                    .dismissesKeyboardOnTap()
            } else {
                // Placeholder until this level's tree publishes.
                Color.clear
            }
        }
        // TabView hosts its screens on its own container background
        // (systemBackground — white in light mode) with no SwiftUI
        // override hook, so a themed app shows a system-background band
        // wherever the safe-area-inset screen content cannot reach:
        // behind the nav bar and behind the tab bar. Paint the PHP-set
        // window background (`UI.SetBackground`) there, extended through
        // the safe areas — the same treatment the stack renderer gives
        // its screens. Wraps both branches so a tab's first frame, before
        // its tree publishes, doesn't flash the container through. No-op
        // when unset, preserving the stock appearance.
        .modifier(WindowBackgroundModifier())
    }
}

/// The per-level toolbar (back chevron + actions) plus background /
/// color-scheme modifiers, factored out so the SwiftUI type-checker
/// doesn't time out chasing the chained modifiers in renderLevel.
private struct TabsToolbarModifier: ViewModifier {
    let showBack: Bool
    let title: String
    let subtitle: String
    let titleNode: NativeUINode?
    let actions: [NativeUINode]
    let textArgb: Int
    let bgArgb: Int
    let inline: Bool

    func body(content: Content) -> some View {
        let textColor: Color = textArgb != 0 ? Color(argb: textArgb) : .primary
        let toolbarScheme: ColorScheme? = {
            guard textArgb != 0 else { return nil }
            let r = Double((textArgb >> 16) & 0xFF) / 255.0
            let g = Double((textArgb >>  8) & 0xFF) / 255.0
            let b = Double( textArgb        & 0xFF) / 255.0
            let luminance = 0.299 * r + 0.587 * g + 0.114 * b
            return luminance > 0.5 ? .dark : .light
        }()

        content
            .toolbar {
                ToolbarItem(id: "back", placement: .topBarLeading) {
                    if showBack {
                        Button {
                            NativeElementBridge.sendSystemBackEvent()
                        } label: {
                            Image(systemName: "chevron.backward")
                                .font(.system(size: 17, weight: .semibold))
                                .foregroundColor(textColor)
                                // the tappable region
                                // must cover the 44pt glass pill, not just the
                                // glyph — edge taps otherwise only highlight.
                                // 32pt wide keeps the pill a circle (it grows
                                // with the label + 12pt); the inset covers the rest.
                                .frame(minWidth: 32, minHeight: 44)
                                .contentShape(Rectangle().inset(by: -6))
                        }
                    }
                }
                // Custom title view (logo / titleView) owns the centered
                // principal slot, replacing the string title.
                if let titleNode {
                    ToolbarItem(placement: .principal) {
                        HStack(spacing: 6) {
                            ForEach(titleNode.children) { child in
                                NodeView(node: child).equatable()
                            }
                        }
                    }
                } else if inline && !subtitle.isEmpty {
                    // The system inline title has no subtitle line, so draw
                    // both in the principal slot, matching the stack
                    // renderer's inline title.
                    ToolbarItem(placement: .principal) {
                        VStack(spacing: 0) {
                            Text(title)
                                .font(.headline)
                                .foregroundColor(textColor)
                            Text(subtitle)
                                .font(.caption)
                                .foregroundColor(textColor.opacity(0.7))
                        }
                    }
                }
                ToolbarItemGroup(placement: .topBarTrailing) {
                    ForEach(actions) { action in
                        TabsActionView(action: action, textColor: textColor)
                    }
                }
            }
            .toolbarColorScheme(toolbarScheme, for: .navigationBar)
            .modifier(TabsNavBarBackgroundModifier(argb: bgArgb, inline: inline))
    }
}

/// Inline bars keep the tabs renderer's existing background treatment.
/// Large and automatic bars use the stack renderer's, which doesn't force
/// the bar background visible: under Liquid Glass that drops the large
/// title row (see `StackBarBackgroundModifier`).
private struct TabsNavBarBackgroundModifier: ViewModifier {
    let argb: Int
    let inline: Bool

    func body(content: Content) -> some View {
        if inline {
            content.modifier(ExplicitBarBackgroundModifier(argb: argb, placement: .navigationBar))
        } else {
            content.modifier(StackBarBackgroundModifier(argb: argb, inline: false))
        }
    }
}

/// Maps the folded `nav_display_mode` prop the same way the stack renderer
/// maps `display_mode`. A custom title view lives in the centered
/// `.principal` slot, which only reads right inline.
private func tabsTitleDisplayMode(_ mode: String, hasTitleView: Bool) -> NavigationBarItem.TitleDisplayMode {
    if hasTitleView { return .inline }
    switch mode {
    case "large":     return .large
    case "automatic": return .automatic
    default:          return .inline
    }
}

/// Single trailing toolbar action — plain Button when no sub-items,
/// pull-down Menu when `NavAction::items()` produced sub-actions.
private struct TabsActionView: View {
    let action: NativeUINode
    let textColor: Color

    var body: some View {
        let icon = action.props.getString("icon", default: "ellipsis")
        let disabled = action.props.getBool("disabled")
        let subItems = action.children.filter { $0.type == "top_bar_action" }

        let label = action.props.getString("label", default: "")
        let showLabel = action.props.getBool("show_label") && !label.isEmpty
        let hasIcon = !action.props.getString("icon", default: "").isEmpty
        let image = action.props.getString("image", default: "")

        if subItems.isEmpty {
            Button {
                if action.onPress != 0 {
                    NativeElementBridge.sendPressEvent(action.onPress, nodeId: action.id)
                }
            } label: {
                Group {
                    if showLabel && (hasIcon || !image.isEmpty) {
                        // Toolbars collapse a Label to icon-only by default.
                        Label {
                            Text(label)
                        } icon: {
                            TopBarActionGlyph(icon: icon, image: image)
                        }
                        .labelStyle(.titleAndIcon)
                    } else if showLabel {
                        Text(label)
                    } else {
                        TopBarActionGlyph(icon: icon, image: image)
                    }
                }
                .font(.system(size: 17, weight: .semibold))
                .foregroundColor(textColor)
                // Explicit dim: the hard-set foregroundColor above keeps
                // SwiftUI's automatic disabled greying from showing.
                .opacity(disabled ? 0.4 : 1)
                // same pill-sized hit region for
                // the trailing actions (plain Button and Menu labels alike).
                .frame(minWidth: 32, minHeight: 44)
                .contentShape(Rectangle().inset(by: -6))
            }
            .disabled(disabled)
            .modifier(TopBarActionA11yLabelModifier(action: action))
        } else {
            Menu {
                ForEach(subItems) { item in
                    if item.props.getBool("divider") {
                        Divider()
                    } else {
                        let itemLabel = item.props.getString("label", default: "")
                        let itemIcon = item.props.getString("icon", default: "")
                        let isDestructive = item.props.getBool("destructive")
                        Button(role: isDestructive ? .destructive : nil) {
                            if item.onPress != 0 {
                                NativeElementBridge.sendPressEvent(item.onPress, nodeId: item.id)
                            }
                        } label: {
                            if !itemIcon.isEmpty {
                                Label {
                                    Text(itemLabel)
                                } icon: {
                                    NativeIcon.image(itemIcon)
                                }
                            } else {
                                Text(itemLabel)
                            }
                        }
                        .disabled(item.props.getBool("disabled"))
                        // See NativeRootStackRenderer.swift for the rationale —
                        // .tint on the Button is what SwiftUI's Menu actually
                        // routes to the Label's icon in destructive rows.
                        .tint(isDestructive ? .red : nil)
                    }
                }
            } label: {
                TopBarActionGlyph(
                    icon: icon,
                    image: action.props.getString("image", default: "")
                )
                    .font(.system(size: 17, weight: .semibold))
                    .foregroundColor(textColor)
                    .opacity(disabled ? 0.4 : 1)
                    // same pill-sized hit region for
                    // the trailing actions (plain Button and Menu labels alike).
                    .frame(minWidth: 32, minHeight: 44)
                    .contentShape(Rectangle().inset(by: -6))
            }
            .disabled(disabled)
            .modifier(TopBarActionA11yLabelModifier(action: action))
        }
    }
}

/// Pins a `bottom_bar` element above the safe-area-bottom (and above
/// the keyboard when one is presented). Renders nothing if the layout
/// didn't supply a bottom bar for this level.
///
/// Uses `.safeAreaInset(.bottom)` — the battle-tested primitive that
/// reserves space above the safe-area-bottom and renders the bar inside
/// it. Keyboard avoidance is automatic. Bar content is responsible for
/// its own visible chrome (bg color or glass class), except that a
/// `bottom_bar` carrying `glass` gets soft glass behind the whole bar
/// (see `BottomBarSoftGlass`).
///
/// A bar that opts into the scroll edge effect (`edge-blur="soft"` or
/// `"hard"`, sent as `edge_blur`) is placed with
/// `.safeAreaBar(.bottom)` on iOS 26+ instead, so the system draws its
/// scroll edge effect on the scroll view under the bar, and the soft glass
/// is left out there (see `BottomBarScrollEdge`). Before iOS 26 the bar is
/// placed and drawn as without it.
private struct BottomBarInsetModifier: ViewModifier {
    let bottomBar: NativeUINode?

    @Environment(\.colorScheme) private var colorScheme

    func body(content: Content) -> some View {
        // `.safeAreaInset(.bottom)` — the battle-tested primitive for
        // pinning content above the safe-area bottom.
        //
        // Earlier this path branched to `.safeAreaBar(.bottom)` on iOS 26+
        // and was reverted when the bar latched mid-screen with a glass
        // plate washing out the content above it. Root cause found since
        // (see the stack renderer's twin): the inset APIs propose a FINITE
        // height, and a FlexContainer fills any finite proposal, so a bar
        // whose root has no explicit height inflated to the proposal —
        // `.safeAreaBar` was never at fault. `.fixedSize(vertical:)` pins
        // the bar to its intrinsic height either way. `.safeAreaBar` is
        // only taken for a bar that asks for the scroll edge effect, so a
        // bar that doesn't keeps exactly the placement it had.
        if let bottomBar, let inner = bottomBar.children.first {
            let edgeBlur = bottomBar.props.getString("edge_blur", default: "")
            #if compiler(>=6.2)
            if !edgeBlur.isEmpty, #available(iOS 26.0, *) {
                content
                    .safeAreaBar(edge: .bottom) {
                        barContent(inner, bottomBar, softGlass: false)
                    }
                    .bottomBarScrollEdgeStyle(edgeBlur)
            } else {
                inset(content, inner, bottomBar)
            }
            #else
            inset(content, inner, bottomBar)
            #endif
        } else {
            content
        }
    }

    private func inset(_ content: Content, _ inner: NativeUINode, _ bottomBar: NativeUINode) -> some View {
        content.safeAreaInset(edge: .bottom, spacing: 0) {
            barContent(inner, bottomBar, softGlass: true)
        }
    }

    @ViewBuilder
    private func barContent(_ inner: NativeUINode, _ bottomBar: NativeUINode, softGlass: Bool) -> some View {
        NodeView(node: inner)
            .fixedSize(horizontal: false, vertical: true)
            .frame(maxWidth: .infinity)
            .background(barBackgroundColor(inner).ignoresSafeArea(edges: .bottom))
            .background(alignment: .top) {
                BottomBarSoftGlass(
                    flags: softGlass ? bottomBar.props.getInt("glass", default: 0) : 0,
                    opacity: CGFloat(bottomBar.props.getFloat("glass_opacity", default: 1))
                )
            }
    }

    /// The bar root's resolved background color for the active appearance,
    /// extended through the bottom safe area so the strip beneath the bar
    /// doesn't show the window background — see the stack renderer's twin.
    private func barBackgroundColor(_ node: NativeUINode) -> Color {
        let darkBg = colorScheme == .dark ? node.props.getColor("dark_bg_color", default: 0) : 0
        let argb = darkBg != 0 ? darkBg : (node.style?.bgColor ?? 0)
        return argb != 0 ? Color(argb: argb) : .clear
    }
}

/// Hides the enclosing TabView's tab bar on pushed levels (mirrors
/// Apple's iMessage / Music / Mail pattern). Tab root level keeps the
/// bar visible so the user can still switch tabs from there.
///
/// `.toolbar(.hidden, for: .tabBar)` hides the bar visually but doesn't
/// release its reserved safe-area space — that's a documented SwiftUI
/// behavior. We also `.ignoresSafeArea(.container, edges: .bottom)` so
/// the screen content actually fills the released vertical space.
/// Device-level safe areas (home indicator) are NOT in the `.container`
/// region, so they stay intact and our content still pins above the
/// home indicator correctly.
///
/// Two signals can request hiding:
///   - `!isRoot` — the per-tab `NavigationStack` has pushed levels, so
///     this is a detail screen (iOS-native path-depth signal).
///   - `forceHide` — the screen explicitly requested it via PHP-side
///     `$hidesTabBar` / `tabBarOptions()->hidden()`, folded onto the
///     chrome sentinel as `hide_tab_bar`. Lets the dev override the
///     default for cases where path-depth alone doesn't capture intent.
///
/// Bar hides if EITHER is true. The push signal only counts when the bar
/// hides on push (`hidesOnPush`, from `TabBar::hideOnPush()`, default true
/// on iOS) and the screen didn't ask to keep it (`forceShow`, from
/// `tabBarOptions()->hidden(false)`).
private struct HideTabBarOnPushModifier: ViewModifier {
    let isRoot: Bool
    let forceHide: Bool
    var hidesOnPush: Bool = true
    var forceShow: Bool = false

    func body(content: Content) -> some View {
        let hiddenForPush = !isRoot && hidesOnPush && !forceShow
        if !hiddenForPush && !forceHide {
            content
        } else {
            content
                .toolbar(.hidden, for: .tabBar)
                .ignoresSafeArea(.container, edges: .bottom)
        }
    }
}

/// Hides the navigation bar for a single destination when the screen
/// opted out via PHP-side `$hidesNavBar` / `navigationOptions()->hidden()`,
/// folded onto the chrome sentinel as `hide_nav_bar`. The enclosing
/// `NavigationStack` survives — push / pop and per-URI caching keep
/// working; only the toolbar chrome disappears. Unlike the tab bar,
/// hiding the nav bar releases its space automatically, and the
/// status-bar safe area stays intact.
///
/// Note: SwiftUI disables the interactive edge-swipe-back gesture while
/// the bar is hidden — screens that hide it on a pushed level should
/// render their own back affordance (e.g. a `@navigate` overlay button).
///
/// Shared with `NativeRootStackRenderer` (file-internal by design, like
/// `SearchableNavBarModifier`).
struct HideNavBarModifier: ViewModifier {
    let hidden: Bool

    func body(content: Content) -> some View {
        if hidden {
            content
                .toolbar(.hidden, for: .navigationBar)
                .background(NavBarHider().frame(width: 0, height: 0))
        } else {
            content
        }
    }
}

/// Hides the bar on the `UINavigationController` itself.
///
/// SwiftUI ignores `.toolbar(.hidden, for: .navigationBar)` on a level pushed
/// while the level below has an active `.searchable` field: the bar stays,
/// with the system back button, and pushes the content down.
private struct NavBarHider: UIViewControllerRepresentable {
    func makeUIViewController(context: Context) -> Controller { Controller() }

    func updateUIViewController(_ controller: Controller, context: Context) {
        controller.hideBar()
    }

    final class Controller: UIViewController {
        override func viewWillAppear(_ animated: Bool) {
            super.viewWillAppear(animated)
            hideBar()
        }

        override func viewDidAppear(_ animated: Bool) {
            super.viewDidAppear(animated)
            hideBar()
        }

        func hideBar() {
            guard let navigation = navigationController, !navigation.isNavigationBarHidden else { return }
            navigation.setNavigationBarHidden(true, animated: false)
        }
    }
}

/// Conditionally applies `.toolbarBackground` only when the layout
/// supplied an explicit color. Applying `.toolbarBackground(.clear, ...)`
/// to a default-styled bar disables iOS 26 Liquid Glass, which manifests
/// as the bar visibly going white during tab transitions and
/// republishes. Skipping the modifier entirely lets the system keep its
/// adaptive material.
private struct ExplicitBarBackgroundModifier: ViewModifier {
    let argb: Int
    let placement: ToolbarPlacement

    func body(content: Content) -> some View {
        if argb != 0 {
            content
                .toolbarBackground(Color(argb: argb), for: placement)
                .toolbarBackground(.visible, for: placement)
        } else {
            content
        }
    }
}

/// `TabBar::hideOnPush()` from the chrome sentinel. Unset keeps the iOS
/// default of hiding the bar on pushed levels.
private func tabBarHidesOnPush(_ node: NativeUINode) -> Bool {
    node.props.has("hide_on_push") ? node.props.getBool("hide_on_push") : true
}

/// Applies `UITabBarAppearance` tweaks based on the
/// `TabBar::labelVisibility(...)` PHP-side setting. For "unlabeled"
/// tabs (Instagram pattern) we zero out the title font and push the
/// position off-screen so the icon centers vertically in the bar slot
/// without the title strip taking layout space.
///
/// SwiftUI's new iOS 18+ `Tab(_:systemImage:value:)` initializer
/// requires a `String` title (no overload for "icon only"), so we pass
/// an empty title from the renderer and let the appearance config below
/// suppress the slot itself.
///
/// `.labeled` is the default — no appearance changes; SwiftUI handles
/// the standard outline→fill on-select / Liquid Glass progressive-fill
/// styling on its own.
///
/// `.selected` is handled at the title-resolution site (empty title for
/// non-selected tabs) — no appearance tweak needed.
private struct TabBarLabelVisibilityModifier: ViewModifier {
    let mode: String
    var fontName: String? = nil

    func body(content: Content) -> some View {
        content.onAppear {
            applyAppearance()
        }
        .onChange(of: mode) { _ in
            applyAppearance()
        }
    }

    private func applyAppearance() {
        if #available(iOS 26.0, *) {
            // iOS 26 Liquid Glass tab bars own their own appearance —
            // setting ANY UITabBarAppearance (even a default-init one)
            // forces the bar into the legacy opaque rendering path,
            // which breaks both the glass material and
            // .tabBarMinimizeBehavior. The empty-string label passed to
            // Tab(_:systemImage:value:) is sufficient on Liquid Glass;
            // the bar auto-centers the icon without title spacing.
            // Consequence: per-bar label FONTS are also unavailable on
            // Liquid Glass — labels keep the system font there.
            return
        }

        guard mode == "unlabeled" || fontName != nil else { return }

        let appearance = UITabBarAppearance()
        appearance.configureWithDefaultBackground()

        if mode == "unlabeled" {
            let clear: [NSAttributedString.Key: Any] = [.foregroundColor: UIColor.clear]
            let offscreen = UIOffset(horizontal: 0, vertical: 1000)

            for itemAppearance in [
                appearance.stackedLayoutAppearance,
                appearance.inlineLayoutAppearance,
                appearance.compactInlineLayoutAppearance,
            ] {
                itemAppearance.normal.titleTextAttributes = clear
                itemAppearance.selected.titleTextAttributes = clear
                itemAppearance.normal.titlePositionAdjustment = offscreen
                itemAppearance.selected.titlePositionAdjustment = offscreen
            }
        } else if let fontName, let font = UIFont(name: fontName, size: 10) {
            // Custom tab-label font (chrome font_name). 10pt matches UIKit's
            // stacked tab-item label size.
            for itemAppearance in [
                appearance.stackedLayoutAppearance,
                appearance.inlineLayoutAppearance,
                appearance.compactInlineLayoutAppearance,
            ] {
                itemAppearance.normal.titleTextAttributes = [.font: font]
                itemAppearance.selected.titleTextAttributes = [.font: font]
            }
        }

        UITabBar.appearance().standardAppearance = appearance
        if #available(iOS 15.0, *) {
            UITabBar.appearance().scrollEdgeAppearance = appearance
        }
    }
}

/// `TabBar::minimizeOnScroll()` / `minimize-on-scroll`: on iOS 26+ the
/// Liquid Glass bar shrinks to its selected tab while the content scrolls
/// down. Unset leaves the system default. Older iOS has no such bar, so
/// the prop is ignored there. The `#if` keeps the symbol out of pre-Xcode-26
/// builds, as for the other iOS 26 modifiers in this file.
private struct TabBarMinimizeModifier: ViewModifier {
    let onScrollDown: Bool

    func body(content: Content) -> some View {
        #if compiler(>=6.2)
        if #available(iOS 26.0, *), onScrollDown {
            content.tabBarMinimizeBehavior(.onScrollDown)
        } else {
            content
        }
        #else
        content
        #endif
    }
}

/// The `#if` keeps `.tabViewBottomAccessory` out of the compilation entirely
/// on pre-Xcode-26 toolchains, whose SDK has no such symbol — see
/// `LiquidGlassAvailability.swift`. This is the call site that broke the
/// build outright on Xcode 16 ("has no member 'tabViewBottomAccessory'").
private struct TabBarAccessoryModifier: ViewModifier {
    let accessory: NativeUINode?

    func body(content: Content) -> some View {
        #if compiler(>=6.2)
        if #available(iOS 26.0, *) {
            if let inner = accessory?.children.first {
                content
                    .tabViewBottomAccessory {
                        NodeView(node: inner)
                    }
            } else {
                content
            }
        } else {
            content
        }
        #else
        content
        #endif
    }
}

/// Keeps the search tab as its own round button beside the bar, and makes
/// tapping it open the search field, as iOS 26 did by default.
///
/// From the iOS 27 SDK, the default activation (`.automatic`) puts a
/// `Tab(role: .search)` inside the bar as an ordinary tab, and selecting it
/// no longer brings up the field. An app built with Xcode 26 keeps the old
/// look even on iOS 27, so the change only shows once an app is rebuilt with
/// Xcode 27. Asking for `.searchTabSelection` restores the iOS 26 behaviour.
private struct SearchTabActivationModifier: ViewModifier {
    func body(content: Content) -> some View {
        #if compiler(>=6.2)
        if #available(iOS 26.0, *) {
            content.tabViewSearchActivation(.searchTabSelection)
        } else {
            content
        }
        #else
        content
        #endif
    }
}

/// Replaces only the visual tab strip. The underlying TabView and every
/// per-tab NavigationStack remain mounted and owned by NativePHP.
private struct CustomTabPresentationModifier: ViewModifier {
    let presenter: NativeTabPresenter?
    let context: NativeTabPresentationContext?
    let accessory: NativeUINode?

    func body(content: Content) -> some View {
        if let presenter, let context {
            content
                .safeAreaInset(edge: .bottom, spacing: 0) {
                    if !context.isHidden {
                        VStack(spacing: 0) {
                            if let inner = accessory?.children.first {
                                NodeView(node: inner)
                            }
                            presenter(context)
                        }
                    }
                }
        } else {
            content
        }
    }
}

/// Sets each PHP tab `ref` (`Tab::ref()` / `ref="…"`) as the accessibility
/// identifier of its tab bar button, so XCUITest finds
/// `app.tabBars.buttons["tab-home"]`.
///
/// `TabContent.accessibilityIdentifier` on each Tab is only half the job
/// (seen on iOS 27): SwiftUI copies it onto the UIKit `UITab` only once an
/// accessibility client is running, so a test reading the bar right after
/// launch often finds no identifiers. This sets them itself, through the
/// UITabBarController behind the TabView, using only public API:
///
/// - It names each `UITab` and `UITabBarItem` by position (the order the Tabs
///   are declared in). The tab buttons' accessibility reads these, so
///   XCUITest, which turns accessibility on before launch, sees them at once.
/// - On iOS 27, a client that attaches to an app that is already running
///   (such as `axe describe-ui`) doesn't see the UITab's identifier on its
///   first query, only on later ones. So it also names the button views:
///   each `UIControl` in the tab bar, matched by the text of the `UILabel`
///   inside it, else by position. If a later iOS builds the buttons some
///   other way, this part finds nothing and only that first query misses.
///
/// It also sets each tab's `badge_color` (`Tab::badge($text, $color)` /
/// `badge-color="…"`) as its `UITabBarItem.badgeColor`. SwiftUI's `.badge`
/// takes no colour, and a `UITabBarAppearance` would push the iOS 26 glass
/// bar onto the legacy opaque path (see `TabBarLabelVisibilityModifier`).
///
/// It lives in the tab content because only that is inside the controller's
/// hierarchy. The selected tab is always loaded and it names every item, so
/// unvisited tabs are named too. It does nothing when no tab has a ref or a
/// badge colour.
private struct TabBarItemIdentifierProbe: UIViewRepresentable {
    struct Item: Equatable {
        let title: String
        let ref: String
        /// ARGB from `badge_color`; 0 keeps the system red.
        var badgeArgb: Int = 0
    }

    let items: [Item]
    /// Not read; it makes a tab switch reach `updateUIView`, so the names
    /// are put back if the bar rewrote them during the switch.
    let selection: String

    func makeUIView(context: Context) -> ProbeView {
        let view = ProbeView()
        view.isUserInteractionEnabled = false
        view.isAccessibilityElement = false
        view.items = items
        return view
    }

    func updateUIView(_ view: ProbeView, context: Context) {
        view.items = items
        view.apply()
    }

    final class ProbeView: UIView {
        var items: [Item] = []
        /// Set once a badge colour has been applied, so dropping the last
        /// one puts the bar back to the system red.
        private var coloredBadges = false

        override func didMoveToWindow() {
            super.didMoveToWindow()
            apply()
        }

        func apply() {
            let hasRefs = items.contains(where: { !$0.ref.isEmpty })
            let colorsBadges = coloredBadges || items.contains(where: { $0.badgeArgb != 0 })
            guard window != nil, hasRefs || colorsBadges else { return }
            // Defer a turn so the controller has its tabs on first attach.
            DispatchQueue.main.async { [weak self] in
                guard let self, let controller = self.tabBarController() else { return }
                let barItems = controller.tabBar.items ?? []
                if hasRefs {
                    for (index, tab) in controller.tabs.enumerated() where index < self.items.count {
                        tab.accessibilityIdentifier = self.identifier(at: index)
                    }
                    for (index, item) in barItems.enumerated() where index < self.items.count {
                        item.accessibilityIdentifier = self.identifier(at: index)
                    }
                    self.nameTabButtons(in: controller.tabBar)
                }
                if colorsBadges {
                    for (index, item) in barItems.enumerated() where index < self.items.count {
                        let argb = self.items[index].badgeArgb
                        item.badgeColor = argb != 0 ? UIColor(argb: argb) : nil
                    }
                    self.coloredBadges = self.items.contains(where: { $0.badgeArgb != 0 })
                }
            }
        }

        private func identifier(at index: Int) -> String? {
            items[index].ref.isEmpty ? nil : items[index].ref
        }

        /// The tab buttons are the only controls in the bar. A glass bar has
        /// several sets of them side by side in separate containers (the
        /// selected-tab layer, the plain layer, the separate search button),
        /// so each container's controls are matched on their own.
        private func nameTabButtons(in view: UIView) {
            let buttons = view.subviews
                .compactMap { $0 as? UIControl }
                .sorted { $0.frame.minX < $1.frame.minX }
            for (index, button) in buttons.enumerated() {
                let title = firstLabelText(in: button)
                if let title, !title.isEmpty, let match = items.first(where: { $0.title == title }) {
                    button.accessibilityIdentifier = match.ref.isEmpty ? nil : match.ref
                } else if buttons.count == items.count {
                    button.accessibilityIdentifier = identifier(at: index)
                }
            }
            for sub in view.subviews where !(sub is UIControl) { nameTabButtons(in: sub) }
        }

        private func firstLabelText(in view: UIView) -> String? {
            if let label = view as? UILabel { return label.text }
            for sub in view.subviews {
                if let text = firstLabelText(in: sub) { return text }
            }
            return nil
        }

        private func tabBarController() -> UITabBarController? {
            var responder: UIResponder? = self
            while let current = responder {
                if let controller = current as? UIViewController, let tabs = controller.tabBarController {
                    return tabs
                }
                responder = current.next
            }
            return nil
        }
    }
}

/// Tab-bar visibility is a preference produced by the selected TabView
/// content. Apply custom-presentation suppression inside every tab rather than
/// to the TabView container, matching the placement used by hide-on-push.
private struct SystemTabBarSuppressionModifier: ViewModifier {
    let suppressed: Bool

    func body(content: Content) -> some View {
        if suppressed {
            content
                .toolbar(.hidden, for: .tabBar)
                .ignoresSafeArea(.container, edges: .bottom)
        } else {
            content
        }
    }
}

/// Attaches `.searchable` to a destination view when the chrome
/// sentinel carries `nav_search_*` props (PHP-side
/// `NavBarOptions::searchBar(...)`). Local `@State` holds the field
/// text; a debounced effect forwards changes to PHP via the existing
/// TEXT_CHANGE event type. iOS gets free Liquid Glass + scroll-collapse
/// + keyboard handling for the search field.
///
/// `placeholder.isEmpty` no-ops the modifier so screens without a
/// configured search bar render unchanged.
struct SearchableNavBarModifier: ViewModifier {
    let placeholder: String
    let callbackId: Int
    let nodeId: Int
    let debounceMs: Int
    /// When true, pin the search field so it stays visible as content
    /// scrolls (`.navigationBarDrawer(displayMode: .always)`) — the
    /// counterpart to Android's `collapse`/`pinned` scroll behaviors,
    /// where the large title collapses but search remains. When false
    /// (default), use `.automatic` so the field tucks under the large
    /// title until pulled down.
    var alwaysVisible: Bool = false

    @State private var text: String = ""
    @State private var debounceTask: Task<Void, Never>? = nil

    private var placement: SearchFieldPlacement {
        alwaysVisible ? .navigationBarDrawer(displayMode: .always) : .automatic
    }

    func body(content: Content) -> some View {
        if placeholder.isEmpty {
            content
        } else {
            content
                .searchable(text: $text, placement: placement, prompt: placeholder)
                .onChange(of: text) { _, newValue in
                    guard callbackId != 0 else { return }
                    debounceTask?.cancel()
                    if debounceMs <= 0 {
                        NativeElementBridge.sendTextChangeEvent(callbackId, nodeId: nodeId, text: newValue)
                        return
                    }
                    debounceTask = Task { @MainActor in
                        try? await Task.sleep(nanoseconds: UInt64(debounceMs) * 1_000_000)
                        if Task.isCancelled { return }
                        NativeElementBridge.sendTextChangeEvent(callbackId, nodeId: nodeId, text: newValue)
                    }
                }
        }
    }
}

/// Owns the search field's query state and wraps the results view in a
/// `NavigationStack` with `.searchable` attached to the STACK — Apple's
/// documented iOS 26 structure for `Tab(role: .search)`. Attaching
/// `.searchable` to the inner `List` instead makes iOS 26 present the
/// search field over the previously-selected tab WITHOUT switching to
/// the search tab, so the results (which live in `NativeSearchTabRoot`)
/// never come on screen — the field just floats over the old content.
///
/// Debounced query changes forward to PHP's `onSearchQuery` via the
/// existing TEXT_CHANGE event (dynamic mode); static mode filters
/// locally inside `NativeSearchTabRoot`. Submitting the field (the
/// keyboard's Search key) sends its text to PHP's `onSearchSubmit` as a
/// SUBMIT event, when the screen defines one.
private struct SearchTabContainer: View {
    let placeholder: String
    let itemNodes: [NativeUINode]
    let mode: String
    let onQueryCallbackId: Int
    let onSubmitCallbackId: Int
    let debounceMs: Int

    @State private var query: String = ""
    @State private var debounceTask: Task<Void, Never>? = nil

    var body: some View {
        NavigationStack {
            NativeSearchTabRoot(query: query, itemNodes: itemNodes, mode: mode)
                // The search tab is declared as a sibling of the `ForEach`,
                // so it never passes through `PerTabContent` and needs the
                // window background applied here. Inside the NavigationStack,
                // matching the other renderers: outside it, the stack's own
                // container would cover the paint.
                .modifier(WindowBackgroundModifier())
        }
        .searchable(text: $query, prompt: placeholder.isEmpty ? "Search" : placeholder)
        .onSubmit(of: .search) {
            guard onSubmitCallbackId != 0 else { return }
            // The submit carries the whole query, so a keystroke still
            // waiting on the debounce has nothing left to add.
            debounceTask?.cancel()
            NativeElementBridge.sendSubmitEvent(onSubmitCallbackId, nodeId: 0, text: query)
        }
        .onChange(of: query) { _, newValue in
            guard mode == "dynamic", onQueryCallbackId != 0 else { return }
            debounceTask?.cancel()
            if debounceMs <= 0 {
                NativeElementBridge.sendTextChangeEvent(onQueryCallbackId, nodeId: 0, text: newValue)
                return
            }
            debounceTask = Task { @MainActor in
                try? await Task.sleep(nanoseconds: UInt64(debounceMs) * 1_000_000)
                if Task.isCancelled { return }
                NativeElementBridge.sendTextChangeEvent(onQueryCallbackId, nodeId: 0, text: newValue)
            }
        }
    }
}

/// Display-only results view for the `Tab(role: .search)` capsule. Owns
/// no search field — `SearchTabContainer` holds the query state and the
/// `.searchable` (see there for why placement matters). Receives the
/// current `query` for static-mode local filtering and empty-state copy.
///
/// Search items arrive as `search_item` child nodes on the tabs root
/// (PHP can't carry mixed shapes through a prop, so items ride the
/// regular tree wire). Each item's `kind` prop drives the row UI:
///
///   - `kind = "string"`  → `Text(value)` row, no tap.
///   - `kind = "object"`  → standard row with title/subtitle/leading/trailing.
///                          Tap fires the node's `on_press` (URL nav or method).
///   - `kind = "element"` → `NodeView(node: child)` for the user-provided
///                          subtree; tap handled by its own `->onPress(...)`.
///
/// Filter mode forks on the `mode` prop:
///   - `"static"`  → iOS filters locally against `query`.
///   - `"dynamic"` → `SearchTabContainer` fires debounced TEXT_CHANGE; PHP
///                   returns new items via `search_item` children next publish.
private struct NativeSearchTabRoot: View {
    let query: String
    let itemNodes: [NativeUINode]
    let mode: String

    @ObservedObject private var windowBackground = WindowBackgroundState.shared

    /// Plain-text representation of an item for client-side filtering.
    /// Element-kind items aren't filtered (no generic text extraction)
    /// — they always pass through.
    private func searchableText(for item: NativeUINode) -> String? {
        let kind = item.props.getString("kind", default: "")
        switch kind {
        case "string":
            return item.props.getString("value", default: "")
        case "object":
            let title = item.props.getString("title", default: "")
            let subtitle = item.props.getString("subtitle", default: "")
            return subtitle.isEmpty ? title : "\(title) \(subtitle)"
        default:
            return nil
        }
    }

    private var displayed: [NativeUINode] {
        if mode == "dynamic" {
            return itemNodes
        }
        if query.isEmpty {
            return itemNodes
        }
        let q = query
        return itemNodes.filter { item in
            guard let text = searchableText(for: item) else { return true }
            return text.localizedCaseInsensitiveContains(q)
        }
    }

    var body: some View {
        // List + overlay rather than putting the empty-state inside the
        // List. A `Label` row inside a List visually resembles a search
        // field — confusing alongside the real `.searchable`.
        // `ContentUnavailableView` centers the icon above the text
        // (Apple's canonical empty state, see Photos / Music / Mail)
        // which reads unambiguously as a placeholder.
        List(displayed) { item in
            rowView(for: item)
        }
        // A List paints its own `systemGroupedBackground`, which would
        // cover the window background painted behind it and leave the
        // search tab light in a themed app. Hidden only while an override
        // is set, so the stock appearance is untouched without one.
        .scrollContentBackground(windowBackground.color == nil ? .automatic : .hidden)
        .overlay {
            if itemNodes.isEmpty {
                if mode == "dynamic" {
                    if query.isEmpty {
                        ContentUnavailableView(
                            "Type to search",
                            systemImage: "magnifyingglass"
                        )
                    } else {
                        ContentUnavailableView.search(text: query)
                    }
                } else {
                    ContentUnavailableView(
                        "Nothing to search here",
                        systemImage: "magnifyingglass",
                        description: Text("This screen hasn't declared `searchItems()` or `onSearchQuery()`.")
                    )
                }
            }
        }
        .navigationTitle("Search")
        .navigationBarTitleDisplayMode(.inline)
    }

    @ViewBuilder
    private func rowView(for item: NativeUINode) -> some View {
        let kind = item.props.getString("kind", default: "")
        switch kind {
        case "string":
            Text(item.props.getString("value", default: ""))
        case "object":
            ObjectResultRow(
                title: item.props.getString("title", default: ""),
                subtitle: emptyToNil(item.props.getString("subtitle", default: "")),
                leading: emptyToNil(item.props.getString("leading", default: "")),
                trailing: emptyToNil(item.props.getString("trailing", default: "")),
                tapCallback: Int(item.onPress),
                tapNodeId: item.id
            )
        case "element":
            // The user-provided Element comes through as the first
            // child of the `search_item` wrapper. Defer to NodeView so
            // any onPress / styling on the element works as normal.
            if let inner = item.children.first {
                NodeView(node: inner)
            }
        default:
            // Forward-compat: ignore unknown item kinds rather than crash.
            EmptyView()
        }
    }

    private func emptyToNil(_ s: String) -> String? { s.isEmpty ? nil : s }
}

/// Standard search-result row for object-kind items. Apple's
/// People-List style: optional leading SF Symbol, title + optional
/// subtitle, optional trailing chevron, tappable surface.
private struct ObjectResultRow: View {
    let title: String
    let subtitle: String?
    let leading: String?
    let trailing: String?
    let tapCallback: Int
    let tapNodeId: Int

    var body: some View {
        Button {
            guard tapCallback != 0 else { return }
            NativeElementBridge.sendPressEvent(tapCallback, nodeId: tapNodeId)
        } label: {
            HStack(spacing: 12) {
                // Route icon names through `getIconForName` so cross-
                // platform names like `article` (a Material icon, not
                // an SF Symbol) get mapped to their SF equivalent.
                // Using the raw name with `Image(systemName:)` for an
                // unknown symbol leaves a 24pt empty gap on the left —
                // that's what the visible padding was. NativeIconView
                // also draws `custom:` icons, scaled with the body text
                // like the symbols.
                if let leading, !leading.isEmpty {
                    NativeIconView(leading, pointSize: 17, relativeTo: .body)
                        .foregroundStyle(.secondary)
                        .frame(width: 24)
                }
                VStack(alignment: .leading, spacing: 2) {
                    Text(title)
                        .foregroundStyle(.primary)
                    if let subtitle, !subtitle.isEmpty {
                        Text(subtitle)
                            .font(.subheadline)
                            .foregroundStyle(.secondary)
                    }
                }
                Spacer(minLength: 0)
                if let trailing, !trailing.isEmpty {
                    NativeIconView(trailing, pointSize: 17, relativeTo: .body)
                        .foregroundStyle(.tertiary)
                }
            }
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .disabled(tapCallback == 0)
    }
}

/// The scroll edge effect a `bottom_bar` asks for with `edge-blur="soft"`
/// or `edge-blur="hard"` (sent as `edge_blur`). On iOS 26+ both renderers
/// place such a bar with `.safeAreaBar(.bottom)`, which is what makes the
/// system draw its scroll edge effect on a scroll view running under the
/// bar: a progressive blur (soft) or an opaque fade (hard), as under the
/// system's own toolbars. `.safeAreaInset` draws none. The effect stands in
/// for the bar's soft glass, so a bar carrying both (`class="glass/80"
/// edge-blur="soft"`) gets the edge effect on iOS 26+ and the glass before.
/// Elements inside the bar draw as they always do, so a bar that tints or
/// fades its own rows covers the effect where it does.
#if compiler(>=6.2)
extension View {
    @available(iOS 26.0, *)
    @ViewBuilder
    func bottomBarScrollEdgeStyle(_ edgeBlur: String) -> some View {
        if edgeBlur == "hard" {
            scrollEdgeEffectStyle(.hard, for: .bottom)
        } else {
            scrollEdgeEffectStyle(.soft, for: .bottom)
        }
    }
}
#endif

/// Liquid Glass behind a bottom bar whose `bottom_bar` element carries the
/// `glass` class (`<native:bottom-bar class="glass">`). The glass runs on
/// through the bottom safe area, under the home indicator, and fades in over
/// the bar's top `fade` points, so what scrolls under the bar blurs into it
/// without the hard top edge (rim and lensing) a plain `glass` surface has.
/// The bar's own content draws on top; give it a translucent fill to tint
/// the glass. `glass:clear` takes the clear variant. Before iOS 26 it's
/// `.regularMaterial`, faded the same way. `opacity` (`glass/80` on the bar
/// sends `glass_opacity` 0.8) is how opaque the glass gets once it has
/// faded in, so an app can let more of what's under the bar show through.
/// Shared with the stack renderer's `StackBottomBarInsetModifier`.
struct BottomBarSoftGlass: View {
    let flags: Int
    var opacity: CGFloat = 1
    var fade: CGFloat = 28

    var body: some View {
        if flags & 1 != 0 {
            GeometryReader { geo in
                glass.mask(
                    LinearGradient(
                        stops: Self.fadeIn(
                            until: min(1, fade / max(geo.size.height, 1)),
                            to: min(1, max(0, opacity))
                        ),
                        startPoint: .top,
                        endPoint: .bottom
                    )
                )
            }
            // Past the screen's sides, so the glass draws no rim down them.
            .padding(.horizontal, -24)
            .ignoresSafeArea(edges: .bottom)
            .allowsHitTesting(false)
        }
    }

    /// Clear to `peak` opacity on an ease-in-out curve, which leaves no line
    /// where a straight ramp would stop. The last stop holds `peak` down the
    /// rest of the bar.
    static func fadeIn(until end: CGFloat, to peak: CGFloat = 1) -> [Gradient.Stop] {
        (0...8).map { step in
            let t = CGFloat(step) / 8
            return .init(color: .black.opacity(peak * t * t * (3 - 2 * t)), location: t * end)
        }
    }

    @ViewBuilder
    private var glass: some View {
        #if compiler(>=6.2)
        if #available(iOS 26.0, *) {
            Rectangle().fill(.clear).glassEffect(flags & 8 != 0 ? .clear : .regular, in: Rectangle())
        } else {
            Rectangle().fill(.regularMaterial)
        }
        #else
        Rectangle().fill(.regularMaterial)
        #endif
    }
}
