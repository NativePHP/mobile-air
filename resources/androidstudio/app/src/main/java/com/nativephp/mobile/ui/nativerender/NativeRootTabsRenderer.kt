package com.nativephp.mobile.ui.nativerender

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedContent
import androidx.compose.animation.ExperimentalSharedTransitionApi
import androidx.compose.animation.SharedTransitionLayout
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.togetherWith
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Badge
import androidx.compose.material3.BadgeDefaults
import androidx.compose.material3.BadgedBox
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.IconButton
import androidx.compose.material3.LargeTopAppBar
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarDefaults
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationBarItemDefaults
import androidx.compose.material3.Scaffold
import androidx.compose.material3.ScaffoldDefaults
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.TopAppBarDefaults
import androidx.compose.material3.TopAppBarState
import androidx.compose.material3.contentColorFor
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshots.SnapshotStateMap
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.scale
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.input.nestedscroll.nestedScroll
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.rememberTextMeasurer
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.nativephp.mobile.ui.MaterialIcon
import kotlinx.coroutines.delay

/**
 * Compose port of iOS's `NativeRootTabsRenderer`. Renders the
 * `native_root_tabs` sentinel via Material 3 `Scaffold` +
 * `NavigationBar`, with an optional inner `TopAppBar` when the layout
 * supplies both bars.
 *
 * iOS 26-only modifiers (`Tab(role: .search)` floating Liquid Glass
 * capsule, `tabBarMinimizeBehavior`, `tabViewBottomAccessory`) have no
 * exact Android equivalent. The search-role tab renders as a regular
 * tab with a magnifying-glass icon; tapping it swaps the content area
 * to an `AndroidSearchTabRoot` that mirrors iOS's `NativeSearchTabRoot`
 * — same three-kind item dispatch (string / object / element), same
 * static / dynamic filter modes.
 */
@OptIn(ExperimentalMaterial3Api::class, ExperimentalSharedTransitionApi::class)
@Composable
fun NativeRootTabsRenderer(node: NativeUINode, modifier: Modifier = Modifier) {
    val tabs = node.children.filter { it.type == "bottom_nav_item" }
    val accessory = node.children.firstOrNull { it.type == "tab_accessory" }
    // NavBar actions folded onto the tabs sentinel by `wrapWithNativeChrome`
    // when both bars are present — render trailing on the top bar.
    val actions = node.children.filter { it.type == "top_bar_action" }
    // Custom principal-slot content (logo / titleView) — replaces the
    // string title when present.
    val titleNode = node.children.firstOrNull { it.type == "top_bar_title" }
    // Search items live as `search_item` children on the tabs root —
    // PHP can't carry the mixed string/object/element shapes through a
    // prop, so they ride the tree wire format instead.
    val searchItemNodes = node.children.filter { it.type == "search_item" }
    val screenContent = node.children.firstOrNull {
        it.type != "bottom_nav_item"
            && it.type != "top_bar_action"
            && it.type != "tab_accessory"
            && it.type != "search_item"
            && it.type != "top_bar_title"
            && it.type != "bottom_bar"
            && !NativeRootHostRegistry.consumes(it.type)
    }
    // Bottom-pinned content (inline `<native:bottom-bar>` or layout
    // `bottomBar()`). Rendered below the screen content and above the tab
    // bar; the root `.imePadding()` lifts it over the keyboard — the Android
    // analogue of iOS's `.safeAreaInset(.bottom)`.
    val bottomBarNode = node.children.firstOrNull { it.type == "bottom_bar" }

    // Activeness flows from `tab_highlight` (TabBarOptions::highlight()) or
    // `BottomNavItem.active` (TabBar::highlight() set it).
    val tabHighlight = node.props.getString("tab_highlight", "")
    val highlightedTabIdx = if (tabHighlight.isNotEmpty()) {
        tabs.indexOfFirst { it.props.getString("id", "") == tabHighlight }.takeIf { it >= 0 }
    } else null
    val activeTabIdx = (highlightedTabIdx ?: tabs.indexOfFirst { it.props.getBool("active") }).coerceAtLeast(0)

    // Stable per-tab identity for the in-flight-navigation trackers below —
    // FlatBuffer node ids regenerate every publish, so use the PHP-side slug.
    val tabIds = tabs.mapIndexed { idx, tab ->
        tab.props.getString("id", "").ifEmpty { "tab_$idx" }
    }
    val activeTabId = tabIds.getOrElse(activeTabIdx) { "" }

    // Local selection mirrors PHP's active flag, but also responds to taps so
    // the bar UI updates instantly while we wait for PHP to republish.
    var selection by remember { mutableIntStateOf(activeTabIdx) }

    // Rapid re-tap trackers, mirroring iOS's NativeRootTabsRenderer (see
    // "Rapid re-taps" in its header comment). Tab navigations aren't
    // cancellable PHP-side, so a tap sequence Home → Contacts (slow render) →
    // Home used to settle on Contacts: the Home re-tap was swallowed
    // (selection == active tab) and the late Contacts publish then yanked
    // `selection` back. `pendingTabId` is the user's latest tap while its
    // `replace` navigation is in flight; tabs it displaced go in
    // `supersededTabIds`, whose late publishes must not move `selection`.
    // (The content pane still keys off `activeTabIdx`, so it can show the
    // superseded screen for the beat until the re-fired press republishes —
    // Android keeps no per-tab tree cache to hold the selected tab's content.)
    var pendingTabId by remember { mutableStateOf<String?>(null) }
    val supersededTabIds = remember { mutableSetOf<String>() }

    LaunchedEffect(activeTabIdx) {
        val pending = pendingTabId
        if (pending != null && activeTabId != pending) {
            val pendingTab = tabs.getOrNull(tabIds.indexOf(pending))
            if (supersededTabIds.contains(activeTabId) && pendingTab != null && pendingTab.onPress != 0) {
                // Stale publish: a navigation the user superseded by tapping
                // again finished late. Hold `selection` where the user put it
                // and re-fire the pending tab's press — the tap-time press
                // carried the previous tree's callback id, which the component
                // that just published doesn't own, so PHP dropped it. This
                // tree's id is live.
                NativeElementBridge.sendPressEvent(pendingTab.onPress, pendingTab.id)
                return@LaunchedEffect
            }
            // Unrelated navigation won the race (programmatic replace,
            // mount() redirect, or the pending tab left the layout) — accept
            // the publish as authoritative.
        }
        pendingTabId = null
        supersededTabIds.clear()
        if (selection != activeTabIdx) selection = activeTabIdx
    }

    // `TabBar::labelVisibility('labeled'|'selected'|'unlabeled')`, as on iOS.
    val labelVisibility = node.props.getString("label_visibility", "labeled")
    // `TabBar::labelMaxLines()` and `labelMinScale()`: Android only.
    val labelMaxLines = node.props.getInt("label_max_lines", 1).coerceAtLeast(1)
    val labelMinScale = node.props.getFloat("label_min_scale", 0.3f).coerceIn(0.1f, 1f)
    val activeColorArgb = node.props.getColor("active_color", 0)
    val textColorArgb = node.props.getColor("text_color", 0)
    val bgArgb = node.props.getColor("background_color", 0)

    // Per-screen explicit signal from PHP (`$hidesTabBar` shortcut or
    // `tabBarOptions()->hidden()` builder, folded onto the sentinel).
    val hideTabBar = node.props.getBool("hide_tab_bar")

    // Per-screen nav-bar opt-out (`$hidesNavBar` /
    // `navigationOptions()->hidden()`) — suppresses the TopAppBar for
    // this screen only; the Scaffold padding follows automatically.
    val hideNavBar = node.props.getBool("hide_nav_bar")

    // Active screen URI — used as part of the inner AnimatedContent's
    // key so within-tab navigation (chats list → chat detail) animates
    // even when the tab index doesn't change.
    val currentUri = node.props.getString("current_uri", "")

    // Whether this screen was pushed inside the active tab (e.g. chats list
    // → chat detail). Mirrors iOS, where the per-tab NavigationStack gives
    // pushed levels a back button and `HideTabBarOnPushModifier` hides the
    // tab bar. Same depth reconciliation as `PerTabNavigationCoordinator`:
    // each tab remembers the router depth seen at its own URL (1 until
    // learned), and a deeper `stack_depth` is a pushed level. A screen
    // swapped in at the root depth (a cold deep link, a `replace()`)
    // stays a root.
    val stackDepth = node.props.getInt("stack_depth", 0)
    val activeTabUrl = tabs.getOrNull(activeTabIdx)?.props?.getString("url", "").orEmpty()
    val atTabRoot = activeTabUrl.isNotEmpty() && tabUriPath(currentUri) == tabUriPath(activeTabUrl)
    val tabRootDepths = remember { mutableStateMapOf<String, Int>() }
    SideEffect {
        if (atTabRoot && stackDepth > 0) tabRootDepths[activeTabId] = stackDepth
    }
    val isPushed = !atTabRoot && stackDepth > (tabRootDepths[activeTabId] ?: 1)
    // `TabBar::hideOnPush()`: unset hides the bar on pushed screens, the
    // same as iOS. `hideOnPush(false)` keeps it, and so does
    // `tabBarOptions()->hidden(false)` (show_tab_bar) on this screen.
    val hidesOnPush = !node.props.has("hide_on_push") || node.props.getBool("hide_on_push")
    val hiddenForPush = isPushed && hidesOnPush && !node.props.getBool("show_tab_bar")

    // Folded NavBar config — present when the layout supplied both bars.
    // Pushed levels always get a back button, as on iOS.
    val navBack = node.props.getBool("nav_back") || isPushed
    val navTitle = node.props.getString("nav_title", "")
    val navSubtitle = node.props.getString("nav_subtitle", "")
    val navBgArgb = node.props.getColor("nav_background_color", 0)
    val navTextArgb = node.props.getColor("nav_text_color", 0)

    // Search config folded from the NavBar (`nav_search_*`). With a
    // search-role tab, these props are that tab's config (see below);
    // without one, they're the screen's inline search field, which the
    // top bar draws like the stack renderer does. iOS makes the same
    // split before applying `SearchableNavBarModifier` to each tab.
    val searchTabIdx = tabs.indexOfFirst { it.props.getBool("search") }
    val searchPlaceholder = node.props.getString("nav_search_placeholder", "")
    val searchMode = node.props.getString("nav_search_mode", "static")
    val searchDebounceMs = node.props.getInt("nav_search_debounce_ms", 250)
    val searchOnQueryCb = node.props.getCallbackId("nav_search_on_query")
    val searchOnSubmitCb = node.props.getCallbackId("nav_search_on_submit")
    val hasInlineSearch = searchTabIdx < 0 && searchPlaceholder.isNotEmpty()

    // a bar carrying only actions (or only a search field) must still render.
    val hasNavActions = node.children.any { it.type == "top_bar_action" }
    val hasNavBar = navBack || navTitle.isNotEmpty() || titleNode != null || hasNavActions || hasInlineSearch
    // With no title of any kind the field takes the title slot; otherwise
    // it sits under the bar, as on the stack path.
    val searchInTitleSlot = hasInlineSearch && titleNode == null &&
        navTitle.isEmpty() && navSubtitle.isEmpty()

    // Inline search text per stack level (see InlineNavSearchField). PHP
    // keeps a pushed-over screen alive and shows it again on back, so its
    // query outlives the push. A level's query goes when PHP pops or
    // replaces that level, and a tab change replaces the whole stack.
    val searchLevel = "$stackDepth|$currentUri"
    val searchQueries = remember { mutableStateMapOf<String, String>() }
    val searchLevels = remember { HashMap<Int, String>() }
    var searchLevelsTabId by remember { mutableStateOf(activeTabId) }
    LaunchedEffect(activeTabId, searchLevel) {
        if (activeTabId != searchLevelsTabId) {
            searchLevels.clear()
            searchLevelsTabId = activeTabId
        }
        searchLevels.keys.removeAll { it > stackDepth }
        searchLevels[stackDepth] = searchLevel
        searchQueries.keys.retainAll(searchLevels.values.toSet())
    }
    val reservesNavigationBarSlot = NativeRootHostRegistry.reservesNavigationBarSlot(node)

    // `nav_display_mode` / `nav_scroll_behavior` map the same way the stack
    // renderer maps `display_mode` / `scroll_behavior`: `large` gets
    // Material's `LargeTopAppBar`, and an unset scroll behavior collapses
    // large titles and pins everything else.
    val useLargeTitle = node.props.getString("nav_display_mode", "") == "large" &&
        (navTitle.isNotEmpty() || navSubtitle.isNotEmpty())
    val scrollMode = node.props.getString("nav_scroll_behavior", "")
        .ifEmpty { if (useLargeTitle) "collapse" else "pinned" }
    // Each screen starts with its bar expanded, so a large title collapsed
    // on one tab doesn't arrive collapsed on the next.
    val topAppBarState = remember(activeTabIdx, currentUri) {
        TopAppBarState(-Float.MAX_VALUE, 0f, 0f)
    }
    val scrollBehavior = when (scrollMode) {
        "enterAlways" -> TopAppBarDefaults.enterAlwaysScrollBehavior(topAppBarState)
        "pinned"      -> TopAppBarDefaults.pinnedScrollBehavior(topAppBarState)
        else          -> TopAppBarDefaults.exitUntilCollapsedScrollBehavior(topAppBarState)
    }
    val barReactsToScroll = hasNavBar && !hideNavBar && scrollMode != "pinned"
    val chromeScrollController = rememberChromeScrollController(scrollBehavior, barReactsToScroll)

    // Per-layout / per-bar chrome fonts, resolved through the plugin seam.
    // `font_name` = the tab bar's font; `nav_font_name` = the folded nav
    // bar's font (falls back to the tab bar's). Null → inherit the ambient
    // typography unchanged.
    val chromeFontFamily = com.nativephp.mobile.ui.NativeUIThemeProvider
        .resolveChromeFontFamily(node.props.getString("font_name", ""))
    val navChromeFontFamily = com.nativephp.mobile.ui.NativeUIThemeProvider
        .resolveChromeFontFamily(node.props.getString("nav_font_name", ""))
        ?: chromeFontFamily

    // Search-tab config — search-role tab plus its items live as children.
    // Show the search-role tab when any of:
    //   - dynamic mode (results come on demand; tab must be tappable
    //     even with zero items since that's the pre-typing state)
    //   - the active screen declared static items
    //   - the user is currently on the search tab (sticky — keeps the
    //     tab from yanking itself out the instant they tap it)
    val shouldShowSearchTab = searchMode == "dynamic"
        || searchItemNodes.isNotEmpty()
        || (searchTabIdx >= 0 && selection == searchTabIdx)

    val visibleTabEntries = tabs.mapIndexedNotNull { idx, tab ->
        if (idx == searchTabIdx && !shouldShowSearchTab) null else idx to tab
    }

    val presentationIdentifier = node.props.getString("tab_presentation_id", "")
    val presentationConfigurationJson = node.props.getString("tab_presentation_configuration", "")
    val requestsCustomPresentation = presentationIdentifier.isNotEmpty() && presentationIdentifier != "system"
    val presentationConfiguration = remember(requestsCustomPresentation, presentationConfigurationJson) {
        presentationConfigurationJson.takeIf { requestsCustomPresentation && it.isNotEmpty() }
            ?.let(NativeTabPresentationConfiguration::parse)
    }
    val customPresenter = NativeTabPresentationRegistry.resolve(
        identifier = presentationIdentifier,
        configuration = presentationConfiguration,
    )

    LaunchedEffect(presentationIdentifier, presentationConfigurationJson, customPresenter) {
        if (requestsCustomPresentation && customPresenter == null) {
            val reason = if (presentationConfiguration == null) "invalid configuration" else "not registered"
            android.util.Log.w(
                "NativePHP",
                "Tab presenter '$presentationIdentifier' $reason; using the system tab bar.",
            )
        }
    }

    val activateTabAt: (Int) -> Unit = activate@{ actualIdx ->
        if (actualIdx < 0 || actualIdx >= tabs.size) return@activate
        val tab = tabs[actualIdx]
        val requestedId = tabIds[actualIdx]
        val isSearchTab = tab.props.getBool("search")
        selection = actualIdx
        val tapNavigates = actualIdx != activeTabIdx || pendingTabId != null
        if (!isSearchTab && tapNavigates && tab.onPress != 0) {
            if (tab.props.getString("url", "").isNotEmpty()) {
                pendingTabId?.let { previous ->
                    if (previous != requestedId) supersededTabIds.add(previous)
                }
                pendingTabId = requestedId
            }
            NativeElementBridge.sendPressEvent(tab.onPress, tab.id)
        }
    }

    val descriptorEntries = if (customPresenter != null) visibleTabEntries.map { (actualIdx, tab) ->
        val label = tab.props.getString("label", "")
        val url = tab.props.getString("url", "")
        actualIdx to NativeTabDescriptor(
            id = nativeTabPresentationIdentifier(tabIds.getOrElse(actualIdx) { "tab_$actualIdx" }, actualIdx),
            label = label,
            accessibilityLabel = label,
            icon = tab.props.getString("icon", "circle"),
            badge = tab.props.getString("badge", "").ifEmpty { null },
            showsNews = tab.props.getBool("news"),
            role = when {
                tab.props.getBool("search") -> NativeTabRole.SEARCH
                url.isEmpty() -> NativeTabRole.ACTION
                else -> NativeTabRole.NAVIGATION
            },
        )
    } else emptyList()
    val tabDescriptors = descriptorEntries.map { it.second }
    val descriptorIndexByIdentifier = descriptorEntries.associate { (index, descriptor) ->
        descriptor.id to index
    }
    val activatePresentedTab: (String) -> Unit = { identifier ->
        descriptorIndexByIdentifier[identifier]?.let(activateTabAt)
    }

    val isOnSearchTab = searchTabIdx >= 0 && selection == searchTabIdx

    // A navigation changed the active URI (e.g. the user tapped a search
    // result, which `navigate`s to its route). If we're parked on the search
    // tab, snap back to the active tab so the pushed screen is revealed and the
    // search UI dismisses. The `LaunchedEffect(activeTabIdx)` sync above is not
    // enough: when the result's route is owned by the same tab that was active
    // when the search ran (e.g. searching the docs from the Docs tab, then
    // opening a docs page), `activeTabIdx` never changes, so that effect never
    // fires — and the user is stranded on the search tab, which now shows an
    // empty result set because the new publish carries no search items.
    LaunchedEffect(currentUri) {
        if (searchTabIdx >= 0 && selection == searchTabIdx && selection != activeTabIdx) {
            selection = activeTabIdx
        }
    }

    // System back: defer to PHP (the tabs root has nowhere to pop within Compose).
    BackHandler(enabled = true) {
        NativeElementBridge.sendSystemBackEvent()
    }

    Scaffold(
        // A persistent background layer (map behind the app) needs the
        // content canvas transparent; otherwise keep the themed surface.
        containerColor = if (LocalBackgroundLayerPresent.current) {
            androidx.compose.ui.graphics.Color.Transparent
        } else {
            MaterialTheme.colorScheme.background
        },
        topBar = {
            if (hasNavBar && !hideNavBar && !isOnSearchTab) {
                val searchField: @Composable (Modifier) -> Unit = { fieldModifier ->
                    InlineNavSearchField(
                        placeholder = searchPlaceholder,
                        callbackId = searchOnQueryCb,
                        nodeId = node.id,
                        debounceMs = searchDebounceMs,
                        queries = searchQueries,
                        level = searchLevel,
                        modifier = fieldModifier,
                    )
                }
                val titleContent: @Composable () -> Unit = {
                    if (titleNode != null) {
                        Row(verticalAlignment = Alignment.CenterVertically) {
                            titleNode.children.forEach { child -> NodeView(node = child) }
                        }
                    } else if (searchInTitleSlot) {
                        searchField(Modifier)
                    } else if (navSubtitle.isNotEmpty()) {
                        Column {
                            // Large mode lets the bar drive the headline title
                            // style, like the stack renderer.
                            if (useLargeTitle) {
                                Text(navTitle, fontWeight = FontWeight.SemiBold, fontFamily = navChromeFontFamily)
                            } else {
                                Text(navTitle, fontWeight = FontWeight.SemiBold, style = MaterialTheme.typography.titleMedium, fontFamily = navChromeFontFamily)
                            }
                            Text(navSubtitle, style = MaterialTheme.typography.labelSmall, fontFamily = navChromeFontFamily)
                        }
                    } else {
                        Text(navTitle, fontWeight = FontWeight.SemiBold, fontFamily = navChromeFontFamily)
                    }
                }
                val navIconContent: @Composable () -> Unit = {
                    if (navBack) {
                        IconButton(onClick = { NativeElementBridge.sendSystemBackEvent() }) {
                            // Font glyphs don't auto-mirror like AutoMirrored ImageVectors; flip for RTL.
                            val rtl = LocalLayoutDirection.current == LayoutDirection.Rtl
                            MaterialIcon(
                                name = "arrow_back",
                                contentDescription = "Back",
                                modifier = if (rtl) Modifier.scale(scaleX = -1f, scaleY = 1f) else Modifier
                            )
                        }
                    } else if (reservesNavigationBarSlot) {
                        Spacer(modifier = Modifier.width(48.dp))
                    }
                }
                val barColors = if (navBgArgb != 0) {
                    val bg = argbToComposeColor(navBgArgb)
                    val fg = if (navTextArgb != 0) argbToComposeColor(navTextArgb) else Color.White
                    TopAppBarDefaults.topAppBarColors(
                        containerColor = bg,
                        scrolledContainerColor = bg,
                        titleContentColor = fg,
                        navigationIconContentColor = fg,
                        actionIconContentColor = fg
                    )
                } else {
                    TopAppBarDefaults.topAppBarColors()
                }
                val barContainerColor = if (navBgArgb != 0) argbToComposeColor(navBgArgb)
                    else MaterialTheme.colorScheme.surface
                Column(modifier = Modifier.background(barContainerColor)) {
                    if (useLargeTitle) {
                        LargeTopAppBar(
                            title = titleContent,
                            navigationIcon = navIconContent,
                            actions = { actions.forEach { action -> TopBarActionView(action) } },
                            colors = barColors,
                            scrollBehavior = scrollBehavior,
                        )
                    } else {
                        TopAppBar(
                            title = titleContent,
                            navigationIcon = navIconContent,
                            actions = { actions.forEach { action -> TopBarActionView(action) } },
                            colors = barColors,
                            scrollBehavior = scrollBehavior,
                        )
                    }
                    // Under a titled bar, the same full-width pill as the
                    // stack renderer (iOS draws `.searchable` below the title).
                    if (hasInlineSearch && !searchInTitleSlot) {
                        searchField(
                            Modifier
                                .fillMaxWidth()
                                .padding(horizontal = 16.dp, vertical = 8.dp)
                                .clip(RoundedCornerShape(28.dp))
                                .background(MaterialTheme.colorScheme.surfaceVariant)
                                .padding(horizontal = 16.dp, vertical = 12.dp),
                        )
                    }
                }
            }
        },
        bottomBar = bottomBar@{
            // Mirror iOS's `HideTabBarOnPushModifier`: pushed-detail
            // screens hide the tab strip entirely (iMessage / Music /
            // Mail pattern). Driven by the push depth above (unless the bar
            // or this screen keeps it, see `hiddenForPush`), or by the
            // `hide_tab_bar` wire prop set by the screen via `$hidesTabBar`
            // or `tabBarOptions()->hidden()`.
            if (hideTabBar || hiddenForPush) return@bottomBar

            Column {
                // Persistent accessory pinned above the NavigationBar
                // (Apple Music / Spotify / YouTube Music MiniPlayer
                // pattern). Best-effort idiomatic M3 — tonal Surface at
                // `surfaceContainerHigh` with rounded top corners.
                accessory?.children?.firstOrNull()?.let { acc ->
                    Surface(
                        color = MaterialTheme.colorScheme.surfaceContainerHigh,
                        shape = RoundedCornerShape(topStart = 16.dp, topEnd = 16.dp),
                        tonalElevation = 3.dp,
                        shadowElevation = 4.dp,
                        modifier = Modifier.fillMaxWidth(),
                    ) {
                        NodeView(node = acc)
                    }
                }

                val tabLabels = rememberRootTabLabels(
                    labels = visibleTabEntries.map { (_, tab) -> tab.props.getString("label", "") },
                    maxLines = labelMaxLines,
                    minScale = labelMinScale,
                    fontFamily = chromeFontFamily,
                )

                if (customPresenter != null && presentationConfiguration != null) {
                    customPresenter(
                        NativeTabPresentationContext(
                            tabs = tabDescriptors,
                            selectedTabIdentifier = nativeTabPresentationIdentifier(
                                tabIds.getOrElse(selection) { activeTabId },
                                selection,
                            ),
                            configuration = presentationConfiguration,
                            isHidden = false,
                            activation = activatePresentedTab,
                        ),
                    )
                } else NavigationBar(
                    containerColor = if (bgArgb != 0)
                        argbToComposeColor(bgArgb)
                    else
                        NavigationBarDefaults.containerColor
                ) {
                    visibleTabEntries.forEach { (actualIdx, tab) ->
                        val label = tab.props.getString("label", "")
                        val icon = tab.props.getString("icon", "circle")
                        val badge = tab.props.getString("badge", "")
                        // `Tab::badge($text, $color)` / `badge-color="…"`. 0 keeps
                        // the M3 error colour, as iOS keeps the system red.
                        val badgeArgb = tab.props.getColor("badge_color", 0)
                        val news = tab.props.getBool("news")
                        // PHP `ref` (`Tab::ref()` / `ref="…"`) → testTag on the
                        // item, published as its resource-id by the
                        // `testTagsAsResourceId` set at the NativeUIContent root.
                        val ref = tab.props.getString("ref", "")
                        NavigationBarItem(
                            selected = actualIdx == selection,
                            onClick = { activateTabAt(actualIdx) },
                            modifier = if (ref.isNotEmpty()) Modifier.testTag(ref) else Modifier,
                            icon = {
                                if (badge.isNotEmpty() || news) {
                                    BadgedBox(badge = {
                                        // A custom colour keeps white text, as iOS's
                                        // UITabBarItem.badgeColor does; contentColorFor()
                                        // has no pairing for a colour outside the theme.
                                        val badgeContainer = if (badgeArgb != 0) argbToComposeColor(badgeArgb) else BadgeDefaults.containerColor
                                        Badge(
                                            containerColor = badgeContainer,
                                            contentColor = if (badgeArgb != 0) Color.White else contentColorFor(badgeContainer),
                                        ) {
                                            if (badge.isNotEmpty()) Text(badge, fontFamily = chromeFontFamily)
                                        }
                                    }) {
                                        MaterialIcon(name = icon, contentDescription = label)
                                    }
                                } else {
                                    MaterialIcon(name = icon, contentDescription = label)
                                }
                            },
                            // Shrunk with the other labels to fit (see rememberRootTabLabels), then
                            // cut off with an ellipsis on its last line. Android Material design wants labels
                            // short enough to neither wrap nor truncate, but it's not always
                            // possible to do that. This is the best of a limited set of options.
                            label = if (labelVisibility == "unlabeled") null else {
                                {
                                    Text(
                                        label,
                                        style = tabLabels.style,
                                        maxLines = if (label in tabLabels.oneLine) 1 else labelMaxLines,
                                        overflow = TextOverflow.Ellipsis,
                                        textAlign = TextAlign.Center,
                                    )
                                }
                            },
                            alwaysShowLabel = labelVisibility != "selected",
                            // `active_color` (TabBar::activeColor) tints the selected
                            // tab; `text_color` (TabBar::textColor) tints the inactive
                            // icons + labels. Layer both onto the M3 defaults via copy()
                            // so anything PHP doesn't supply keeps the themed default.
                            colors = run {
                                var c = NavigationBarItemDefaults.colors()
                                if (activeColorArgb != 0) {
                                    val active = argbToComposeColor(activeColorArgb)
                                    c = c.copy(
                                        selectedIconColor = active,
                                        selectedTextColor = active,
                                        selectedIndicatorColor = active.copy(alpha = 0.16f),
                                    )
                                }
                                if (textColorArgb != 0) {
                                    val inactive = argbToComposeColor(textColorArgb)
                                    c = c.copy(
                                        unselectedIconColor = inactive,
                                        unselectedTextColor = inactive,
                                    )
                                }
                                c
                            }
                        )
                    }
                }
            }
        },
        // With the TopAppBar hidden per-screen, Scaffold's default
        // contentWindowInsets would turn the status-bar inset into hard top
        // padding — a dead strip nothing can draw behind. Drop the top side
        // so hidden-bar screens are genuinely edge-to-edge (mirrors
        // NativeRootStackRenderer). Layouts with no nav bar at all keep the
        // default insets — that's long-standing behavior for bar-less tabs.
        // `!isOnSearchTab`: the search tab swaps the whole content area for
        // the search UI WITHOUT a new publish, so hideNavBar still reflects
        // the underlying screen (e.g. a hidden-bar home). Dropping the top
        // inset there put the search field behind the status bar / camera
        // cutout, where it can't be tapped — the search UI always needs it.
        contentWindowInsets = if (hasNavBar && hideNavBar && !isOnSearchTab) {
            ScaffoldDefaults.contentWindowInsets
                .only(WindowInsetsSides.Horizontal + WindowInsetsSides.Bottom)
        } else {
            ScaffoldDefaults.contentWindowInsets
        },
        modifier = modifier.fillMaxSize()
    ) { padding ->
        // The search-role tab swaps the entire content area to the
        // Android equivalent of iOS's NativeSearchTabRoot — a search
        // TextField above a results list, with `search_item` children
        // dispatched by kind. Other tabs render their PHP-published
        // content normally.
        if (isOnSearchTab) {
            AndroidSearchTabRoot(
                placeholder = searchPlaceholder,
                itemNodes = searchItemNodes,
                mode = searchMode,
                onQueryCallbackId = searchOnQueryCb,
                onSubmitCallbackId = searchOnSubmitCb,
                debounceMs = searchDebounceMs,
                modifier = Modifier.fillMaxSize().padding(padding),
            )
            return@Scaffold
        }

        // Animate tab switch (cross-fade) vs within-tab push (PHP-
        // signaled transition). iOS gets within-tab transitions for
        // free via per-tab NavigationStack; Compose lacks that, so we
        // drive both off `pendingTransition` and the (tabIdx, uri) key.
        val pendingTransition by NativeUIBridge.pendingTransition
        //
        // Saved view state per mounted screen (#298): the pane a screen
        // is pushed over is disposed, so its list scroll position is
        // parked under its screen token until PHP resumes it. With tokens
        // the pane is keyed by the top screen's token rather than its URI,
        // so a fresh mount of the same URI (replace) starts clean and a
        // republish of the same screen keeps its pane. The tab index stays
        // in front: the transition and morph checks read it from the key.
        val screenTokens = ScreenTokens.parse(node.props.getString("screen_tokens", ""))
        val screenStates = rememberScreenStateHolder(screenTokens)
        val topToken = screenTokens.lastOrNull()
        val targetKey = "$activeTabIdx|${topToken ?: currentUri}"
        // The token each pane was keyed with, for its saved-state scope.
        val paneTokens = remember { HashMap<String, String>() }
        if (topToken != null) {
            paneTokens[targetKey] = topToken
        }

        // Scaffold padding follows the current screen's bars (nav bar
        // presence, hidden tab bar), which swap instantly on navigation.
        // Padding the AnimatedContent wrapper re-anchored both sliding
        // screens to the new bar heights mid-transition, turning a
        // horizontal push into a diagonal slide whenever the two screens'
        // bars differ. Pad each screen individually instead: entering
        // uses the live padding, exiting keeps the padding it was last
        // laid out with.
        val screenPaddings = remember { HashMap<String, PaddingValues>() }
        // Pin each pane's nodes to its key, mirroring NativeUIContent's
        // treesByKey: the exiting pane recomposes when a new publish lands,
        // and reading the live `screenContent` there made the old screen
        // snap to the destination's content before the slide/fade ran —
        // the "new page flashes, then the transition kicks in" stutter.
        val paneNodes = remember { HashMap<String, Pair<NativeUINode?, NativeUINode?>>() }
        // A `morph` push within one tab cross-fades the two screens while
        // every `ref` they share flies between its old and new bounds, the
        // same as the full-screen morph. The tracker remembers which screens
        // arrived by morph so that back (which PHP stages as a plain
        // slide_from_left) morphs them back out. See ChromeMorphTracker.
        val morphTracker = remember { ChromeMorphTracker() }
        val morphing = morphTracker.settle(
            key = targetKey,
            depth = node.props.getInt("stack_depth", 0),
            nav = ChromeMorphTracker.NavStamp(
                NativeUIBridge.navigationSerial.longValue,
                NativeUIBridge.navigationTransition.value,
            ),
            canMorph = { from -> from.substringBefore('|') == targetKey.substringBefore('|') },
            honourStagedPop = true,
        )
        SharedTransitionLayout(modifier = Modifier.fillMaxSize()) {
            AnimatedContent(
                targetState = rememberChromeTransitionKey(targetKey, morphing),
                transitionSpec = {
                    val initialIdx = initialState.substringBefore('|')
                    val targetIdx = targetState.substringBefore('|')
                    if (initialIdx != targetIdx) {
                        fadeIn(tween(180)) togetherWith fadeOut(tween(180))
                    } else if (morphing) {
                        // Cross-fade, not the push slide: a screen sliding past
                        // an element that is flying across it reads as two
                        // competing motions. iOS's morph holds the screens still
                        // for the same reason.
                        transitionFor("morph")
                    } else {
                        transitionFor(pendingTransition)
                    }
                },
                label = "tab-content",
                modifier = Modifier.fillMaxSize()
            ) { key ->
                ChromeMorphPane(
                    sharedScope = this@SharedTransitionLayout,
                    paneScope = this@AnimatedContent,
                    morphing = morphing,
                    held = key != targetKey,
                ) {
                    DisposableEffect(key) {
                        onDispose {
                            paneNodes.remove(key)
                            screenPaddings.remove(key)
                            paneTokens.remove(key)
                        }
                    }
                    val screenPadding = if (key == targetKey) {
                        screenPaddings[key] = padding
                        padding
                    } else {
                        screenPaddings[key] ?: padding
                    }
                    val (paneScreen, paneBottomBar) = if (key == targetKey) {
                        Pair(screenContent, bottomBarNode).also { paneNodes[key] = it }
                    } else {
                        paneNodes[key] ?: Pair(screenContent, bottomBarNode)
                    }
                    // The bar's nested-scroll connection wraps the screen content
                    // directly, inside AnimatedContent, for the same reason as the
                    // stack renderer: outside it, the list's scroll deltas never reach
                    // the bar. Only the entering pane drives the bar.
                    val drivesBar = barReactsToScroll && key == targetKey
                    val scrollModifier = if (drivesBar) {
                        Modifier.nestedScroll(scrollBehavior.nestedScrollConnection)
                    } else {
                        Modifier
                    }
                    CompositionLocalProvider(
                        LocalChromeScrollController provides if (drivesBar) chromeScrollController else null
                    ) {
                        ScreenStateScope(screenStates, paneTokens[key]) {
                            Box(modifier = scrollModifier.fillMaxSize().screenBackground(paneScreen).padding(screenPadding)) {
                                if (paneBottomBar != null) {
                                    // Screen content fills the space above the pinned bar; the
                                    // bar sits at the bottom. Root `imePadding` shrinks this
                                    // column when the keyboard opens so the bar rides above it.
                                    Column(modifier = Modifier.fillMaxSize()) {
                                        Box(modifier = Modifier.weight(1f).fillMaxWidth()) {
                                            if (paneScreen != null) NodeView(node = paneScreen)
                                        }
                                        paneBottomBar.children.firstOrNull()?.let { NodeView(node = it) }
                                    }
                                } else if (paneScreen != null) {
                                    NodeView(node = paneScreen)
                                } else {
                                    Box(modifier = Modifier.fillMaxSize())
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

/**
 * Compose mirror of iOS's `NativeSearchTabRoot`. Replaces the active
 * screen's content with a search experience when the search-role tab
 * is selected: a top search field plus a list of `search_item` nodes
 * dispatched by `kind` prop:
 *
 *   - `kind = "string"`  → single `Text(value)` row, no tap.
 *   - `kind = "object"`  → title + optional subtitle/leading/trailing,
 *                          tap fires the node's `on_press`.
 *   - `kind = "element"` → `NodeView(child)` for the user-provided
 *                          subtree; tap handled by its own `onPress`.
 *
 * `mode = "static"` filters locally against the typed query (string/
 * object items only — element items always pass through). `mode =
 * "dynamic"` fires a debounced TEXT_CHANGE to PHP's `onSearchQuery($q)`
 * which republishes new `search_item` children. The keyboard's Search
 * action sends the query to PHP's `onSearchSubmit($q)` as a SUBMIT event,
 * when the screen defines one.
 */
@Composable
private fun AndroidSearchTabRoot(
    placeholder: String,
    itemNodes: List<NativeUINode>,
    mode: String,
    onQueryCallbackId: Int,
    onSubmitCallbackId: Int,
    debounceMs: Int,
    modifier: Modifier = Modifier,
) {
    var query by remember { mutableStateOf("") }
    var hasInteracted by remember { mutableStateOf(false) }

    // Dynamic mode: debounced TEXT_CHANGE → PHP → new items on next
    // publish. Static mode skips this entirely; iOS-side filtering
    // happens below.
    if (mode == "dynamic" && onQueryCallbackId != 0) {
        LaunchedEffect(query) {
            if (!hasInteracted) {
                hasInteracted = true
                return@LaunchedEffect
            }
            if (debounceMs > 0) delay(debounceMs.toLong())
            NativeUIBridge.sendTextChangeEvent(onQueryCallbackId, 0, query)
        }
    }

    val displayed = if (mode == "dynamic" || query.isEmpty()) {
        itemNodes
    } else {
        itemNodes.filter { item ->
            val text = androidSearchableText(item) ?: return@filter true
            text.contains(query, ignoreCase = true)
        }
    }

    Column(modifier = modifier) {
        SearchHeaderField(
            placeholder = placeholder,
            value = query,
            onValueChange = { query = it },
            onSubmit = {
                if (onSubmitCallbackId != 0) {
                    NativeUIBridge.sendSubmitEvent(onSubmitCallbackId, 0, query)
                }
            },
        )
        HorizontalDivider()

        if (itemNodes.isEmpty()) {
            val (icon, headline, body) = when {
                mode == "dynamic" && query.isEmpty() ->
                    Triple("search", "Type to search", "")
                mode == "dynamic" ->
                    Triple("search_off", "No results", "Nothing matched \"$query\".")
                else ->
                    Triple(
                        "search",
                        "Nothing to search here",
                        "This screen hasn't declared searchItems() or onSearchQuery().",
                    )
            }
            Column(
                modifier = Modifier.fillMaxSize().padding(24.dp),
                horizontalAlignment = Alignment.CenterHorizontally,
            ) {
                Spacer(modifier = Modifier.height(64.dp))
                MaterialIcon(
                    name = icon,
                    contentDescription = null,
                    size = 44.dp,
                    tint = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                Spacer(modifier = Modifier.height(12.dp))
                Text(
                    headline,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    style = MaterialTheme.typography.titleMedium,
                )
                if (body.isNotEmpty()) {
                    Spacer(modifier = Modifier.height(4.dp))
                    Text(
                        body,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        style = MaterialTheme.typography.bodySmall,
                    )
                }
            }
        } else {
            LazyColumn(modifier = Modifier.fillMaxSize()) {
                items(displayed, key = { it.id }) { item ->
                    SearchItemRow(item)
                    HorizontalDivider()
                }
            }
        }
    }
}

/**
 * Top-of-screen search field for `AndroidSearchTabRoot`. Standalone
 * row with a magnifying-glass leading icon, a `BasicTextField`, and a
 * placeholder when empty.
 */
@Composable
private fun SearchHeaderField(
    placeholder: String,
    value: String,
    onValueChange: (String) -> Unit,
    onSubmit: () -> Unit = {},
) {
    Surface(
        color = MaterialTheme.colorScheme.surface,
        modifier = Modifier.fillMaxWidth(),
    ) {
        Row(
            verticalAlignment = Alignment.CenterVertically,
            modifier = Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 12.dp),
        ) {
            MaterialIcon(
                name = "search",
                contentDescription = null,
                size = 22.dp,
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            Spacer(modifier = Modifier.width(12.dp))
            BasicTextField(
                value = value,
                onValueChange = onValueChange,
                modifier = Modifier.fillMaxWidth(),
                singleLine = true,
                textStyle = TextStyle(
                    fontSize = 17.sp,
                    color = MaterialTheme.colorScheme.onSurface,
                ),
                cursorBrush = SolidColor(MaterialTheme.colorScheme.primary),
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                keyboardActions = KeyboardActions(onSearch = { onSubmit() }),
                decorationBox = { inner ->
                    if (value.isEmpty() && placeholder.isNotEmpty()) {
                        Text(
                            placeholder,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            fontSize = 17.sp,
                        )
                    }
                    inner()
                },
            )
        }
    }
}

/**
 * One row in the search results list. Dispatches by `kind`:
 *   - "string"  → plain `Text`
 *   - "object"  → standard List-style row (leading / title+subtitle / trailing)
 *   - "element" → `NodeView` over the first child subtree
 */
@Composable
private fun SearchItemRow(item: NativeUINode) {
    when (item.props.getString("kind", "")) {
        "string" -> {
            Text(
                item.props.getString("value", ""),
                modifier = Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 14.dp),
            )
        }
        "object" -> {
            ObjectResultRow(item)
        }
        "element" -> {
            item.children.firstOrNull()?.let { NodeView(node = it) }
        }
        else -> {
            // Forward-compat: ignore unknown kinds rather than crash.
        }
    }
}

/**
 * Standard search-result row for object-kind items. Optional leading
 * Material icon (icon name from PHP), title + optional subtitle,
 * optional trailing icon, tappable surface (`on_press` fires the
 * registered callback — typically a `__navigate(...)` for url-form
 * items or a regular method callback for method-form items).
 */
@Composable
private fun ObjectResultRow(item: NativeUINode) {
    val title = item.props.getString("title", "")
    val subtitle = item.props.getString("subtitle", "")
    val leading = item.props.getString("leading", "")
    val trailing = item.props.getString("trailing", "")
    val tapCallback = item.onPress

    Row(
        verticalAlignment = Alignment.CenterVertically,
        modifier = Modifier
            .fillMaxWidth()
            .background(MaterialTheme.colorScheme.surface)
            .clickable(enabled = tapCallback != 0) {
                NativeElementBridge.sendPressEvent(tapCallback, item.id)
            }
            .padding(horizontal = 16.dp, vertical = 12.dp),
    ) {
            if (leading.isNotEmpty()) {
                MaterialIcon(
                    name = leading,
                    contentDescription = null,
                    size = 24.dp,
                    tint = MaterialTheme.colorScheme.onSurfaceVariant,
                )
                Spacer(modifier = Modifier.width(16.dp))
            }
            Column(modifier = Modifier.weight(1f)) {
                Text(title, color = MaterialTheme.colorScheme.onSurface)
                if (subtitle.isNotEmpty()) {
                    Text(
                        subtitle,
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
            }
        if (trailing.isNotEmpty()) {
            Spacer(modifier = Modifier.width(8.dp))
            MaterialIcon(
                name = trailing,
                contentDescription = null,
                size = 18.dp,
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

/** Extracted plain-text view of an item for static-mode client filter. */
private fun androidSearchableText(item: NativeUINode): String? {
    return when (item.props.getString("kind", "")) {
        "string" -> item.props.getString("value", "")
        "object" -> {
            val title = item.props.getString("title", "")
            val subtitle = item.props.getString("subtitle", "")
            if (subtitle.isEmpty()) title else "$title $subtitle"
        }
        else -> null
    }
}

/**
 * Inline search field drawn in or under the `TopAppBar` when a chrome
 * screen carries `search_placeholder` / `search_on_query` props (set via
 * `NavBarOptions::searchBar()`), folded to `nav_search_*` on the tabs
 * root. Used by `NativeRootStackRenderer`, and by this renderer when the
 * layout has no search-role tab; a search-role tab uses
 * `AndroidSearchTabRoot` instead.
 *
 * Debounce semantics mirror iOS's `SearchableNavBarModifier`: changes
 * are coalesced over `debounceMs` ms before firing the bridge event.
 * `LaunchedEffect(text)` cancels the in-flight delay on the next
 * keystroke.
 *
 * The text lives in `queries` under `level`, the stack level showing
 * the field, so going back to a level shows the query PHP still holds
 * for it, as iOS keeps each level's `.searchable` text. Returning to a
 * level doesn't resend its query. The renderer drops a level's entry
 * once PHP's stack no longer holds that level.
 */
@Composable
internal fun InlineNavSearchField(
    placeholder: String,
    callbackId: Int,
    nodeId: Int,
    debounceMs: Int,
    queries: SnapshotStateMap<String, String>,
    level: String,
    modifier: Modifier = Modifier,
) = key(level) {
    val text = queries[level] ?: ""
    var hasInteracted by remember { mutableStateOf(false) }

    LaunchedEffect(text) {
        if (!hasInteracted) {
            hasInteracted = true
            return@LaunchedEffect
        }
        if (callbackId == 0) return@LaunchedEffect
        if (debounceMs > 0) {
            delay(debounceMs.toLong())
        }
        NativeUIBridge.sendTextChangeEvent(callbackId, nodeId, text)
    }

    Row(modifier = modifier, verticalAlignment = Alignment.CenterVertically) {
        MaterialIcon(
            name = "search",
            contentDescription = null,
            size = 20.dp,
            tint = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        BasicTextField(
            value = text,
            onValueChange = { queries[level] = it },
            modifier = Modifier
                .padding(start = 8.dp)
                .fillMaxWidth(),
            singleLine = true,
            textStyle = TextStyle(
                fontSize = 16.sp,
                color = MaterialTheme.colorScheme.onSurface,
            ),
            cursorBrush = SolidColor(MaterialTheme.colorScheme.primary),
            keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
            keyboardActions = KeyboardActions(onSearch = { /* IME submits via debounce */ }),
            decorationBox = { inner ->
                if (text.isEmpty() && placeholder.isNotEmpty()) {
                    Text(
                        placeholder,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        fontSize = 16.sp,
                    )
                }
                inner()
            },
        )
    }
}

/**
 * The path a navigation URI addresses, without its query string, fragment
 * or trailing slash — so `/chats?x=1` and `/chats/` both read as `/chats`.
 * Mirrors iOS's `PerTabNavigationCoordinator.path(of:)`.
 */
private fun tabUriPath(uri: String): String {
    val path = uri.substringBefore('#').substringBefore('?')
    return "/" + path.trim('/')
}

/**
 * The style every root tab label shares, and the labels to keep on one line.
 * NavigationBar gives each item the same width, so when a label won't fit in
 * [maxLines] lines without breaking a word, every label shrinks by the same
 * amount until it does, down to [minScale]. A label with a word that still
 * won't fit stays on one line, so it's cut off rather than broken mid-word.
 */
@Composable
private fun rememberRootTabLabels(
    labels: List<String>,
    maxLines: Int,
    minScale: Float,
    fontFamily: FontFamily?,
): RootTabLabels {
    val base = MaterialTheme.typography.labelMedium.let { if (fontFamily != null) it.copy(fontFamily = fontFamily) else it }
    val measurer = rememberTextMeasurer()
    val density = LocalDensity.current
    val layoutDirection = LocalLayoutDirection.current
    val insets = NavigationBarDefaults.windowInsets
    // The bar spans the window, less its insets, with 8dp between items.
    val barPx = LocalWindowInfo.current.containerSize.width -
        insets.getLeft(density, layoutDirection) - insets.getRight(density, layoutDirection)

    return remember(labels, maxLines, minScale, base, barPx, density) {
        val gapsPx = with(density) { 8.dp.roundToPx() } * (labels.size - 1)
        val itemPx = ((barPx - gapsPx) / labels.size.coerceAtLeast(1)).coerceAtLeast(0)

        fun wordsFit(label: String, style: TextStyle) =
            label.split(' ').all { measurer.measure(it, style, softWrap = false).size.width <= itemPx }

        fun fits(style: TextStyle) = labels.all {
            wordsFit(it, style) &&
                !measurer.measure(it, style, maxLines = maxLines, constraints = Constraints(maxWidth = itemPx)).hasVisualOverflow
        }

        // Scaled in pixels, since Android scales large sp sizes non-linearly.
        fun scaled(scale: Float) = with(density) {
            base.copy(
                fontSize = (base.fontSize.toPx() * scale).toSp(),
                lineHeight = if (base.lineHeight.isSp) (base.lineHeight.toPx() * scale).toSp() else base.lineHeight,
            )
        }

        var style = base
        if (minScale < 1f && !fits(base)) {
            // The largest scale that fits, to within about 1%.
            var fitting = minScale
            var tooBig = 1f
            repeat(6) {
                val scale = (fitting + tooBig) / 2
                if (fits(scaled(scale))) fitting = scale else tooBig = scale
            }
            style = scaled(fitting)
        }
        RootTabLabels(style, labels.filterNot { wordsFit(it, style) }.toSet())
    }
}

private class RootTabLabels(val style: TextStyle, val oneLine: Set<String>)
