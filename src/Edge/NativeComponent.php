<?php

namespace Native\Mobile\Edge;

use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\BackedEnumCaseNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\View;
use Livewire\Features\SupportEvents\BaseOn;
use Native\Mobile\AsyncTask;
use Native\Mobile\Attributes\Computed;
use Native\Mobile\Attributes\Lazy;
use Native\Mobile\Attributes\Locked;
use Native\Mobile\Attributes\Memo;
use Native\Mobile\Attributes\On;
use Native\Mobile\Attributes\OnNative;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Attributes\Renderless;
use Native\Mobile\Browser;
use Native\Mobile\Edge\Contracts\RunloopExtension;
use Native\Mobile\Edge\Elements\ActivityIndicator;
use Native\Mobile\Edge\Elements\BottomBar;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\Elements\NativeRootStack;
use Native\Mobile\Edge\Elements\NativeRootTabs;
use Native\Mobile\Edge\Elements\TabAccessory;
use Native\Mobile\Edge\Elements\TopBarTitle;
use Native\Mobile\Edge\Enums\ActionSource;
use Native\Mobile\Edge\Exceptions\InvalidHandlerException;
use Native\Mobile\Edge\Exceptions\LockedPropertyException;
use Native\Mobile\Edge\Layouts\Builders\NavBar;
use Native\Mobile\Edge\Layouts\Builders\NavBarOptions;
use Native\Mobile\Edge\Layouts\Builders\TabBar;
use Native\Mobile\Edge\Layouts\Builders\TabBarOptions;
use Native\Mobile\Edge\Layouts\NativeLayout;
use Native\Mobile\Events\Async\AsyncTaskFailed;
use Native\Mobile\Events\Async\AsyncTaskFinished;
use Native\Mobile\Events\Concerns\BroadcastsGlobally;
use Native\Mobile\Events\GlobalEventDispatcher;
use Native\Mobile\Exceptions\AsyncTaskException;
use Native\Mobile\Facades\System as SystemFacade;
use Native\Mobile\JumpBridge;
use Native\Mobile\PendingAsyncTask;
use Native\Mobile\Support\AsyncTaskRegistry;
use Native\Mobile\Support\AsyncTaskTransport;
use Native\Mobile\Support\GlobalEventTransport;
use Native\Mobile\Support\NativeCallbacks;
use Native\Mobile\System;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;
use Symfony\Component\VarDumper\VarDumper;

abstract class NativeComponent
{
    /**
     * The hardware back button, the back chevron, or an edge-swipe pop.
     * On iOS native navigation has usually popped the screen already, and
     * PHP pops to match.
     */
    const EVENT_SYSTEM_BACK = 8;

    const EVENT_HOT_RELOAD = 15;

    /**
     * App teardown (activity destroyed while the process lives on — e.g. a
     * plugin foreground service pins it). The Kotlin side posts this before
     * waiting on persistent-runtime shutdown so the runloop exits and frees
     * the PHP executor thread; without it, shutdown queues behind a wait
     * that never returns and the main thread hangs (ANR).
     */
    const EVENT_SHUTDOWN = 16;

    /**
     * The native reader couldn't build a frame from what it holds: a REUSE
     * marker named a node it doesn't have, or it had to drop frames. It
     * keeps the screen as it was, and takes no frame with REUSE markers
     * until one without arrives. The runloop forgets what it published and
     * renders, so the next frame goes out in full.
     */
    const EVENT_FULL_FRAME = 17;

    const EVENT_NATIVE = 20;

    private static bool $dumpHandlerRegistered = false;

    /**
     * Packages hooked into every screen's runloop, in the order they were
     * registered. See {@see extend()}.
     *
     * @var list<RunloopExtension>
     */
    private static array $nativeExtensions = [];

    /**
     * The component currently driving the runloop (rendering or handling an
     * event). Async tasks capture this at dispatch time so a completion arriving
     * after the user has navigated away can be dropped instead of firing against
     * the wrong live component. Only ever one component runs at a time.
     *
     * Held WEAKLY, and restored to its previous value when a runloop exits: a
     * strong static would keep the last screen a user ever visited — and its
     * whole state graph — alive for the life of the process.
     *
     * @var \WeakReference<self>|null
     */
    private static ?\WeakReference $nativeActiveComponent = null;

    /** @var \WeakMap<ValidationException, true>|null ValidationExceptions that left a handler of a component without ValidatesInput. */
    private static ?\WeakMap $nativeUnkeptValidation = null;

    private ?NativeDumpException $dumpException = null;

    private ?\Throwable $errorException = null;

    private int $overlayFontSize = 12;

    private array $overlayCallbackIds = [];

    /** @var array<string, list<array{method: string, when: array<array-key, mixed>}>> event name → listeners, in declared order */
    private array $nativeEventListeners = [];

    /** Whether the last native event ran nothing here, so no render has to follow: no #[On] filter matched it or it only woke the loop for an event of another lane, and no Laravel listener ran for it. */
    private bool $nativeEventUnheard = false;

    /**
     * Whether the running handler of this component skips its render,
     * from #[Renderless] or skipRender(), or null while none runs,
     * so skipRender() outside of a handler does nothing at all.
     */
    private ?bool $nativeSkipsRender = null;

    /**
     * Whether this screen keeps its frame, by what ran since its last one.
     * Null while nothing ran, true while all of it needed no frame, and
     * false once a handler, a timer or an extension asked to render.
     */
    private ?bool $nativeKeepsFrame = null;

    /** @var array<string, bool> "class::method" → whether the method carries #[Renderless] */
    private static array $nativeRenderlessMethods = [];

    /** @var list<object> Events that PHP fired with event(), waiting for the next turn of this screen's loop. */
    private array $nativeEventInbox = [];

    /** Called when an event lands in the inbox. Only the test harness sets it, to take the turn a loop would. */
    private ?\Closure $nativeEventInboxWatcher = null;

    /** #[Computed] map: property name → ['method' => string, 'persist' => bool]. Null until reflected. */
    private ?array $computedMeta = null;

    /** Memoized #[Computed] results for the current frame (persist entries survive across frames). */
    private array $computedCache = [];

    /** #[Poll] definitions: list of ['method' => ?string, 'ms' => int, 'next' => float(ms)]. Null until reflected. */
    private ?array $pollDefinitions = null;

    /** Blade `native:poll` re-render timers: interval(ms) → next deadline(ms). Rebuilt from the template each frame. */
    private array $bladePollDeadlines = [];

    /** Whether this component class carries #[Lazy]. Null until reflected. */
    private ?bool $lazy = null;

    /** Guards publishPlaceholder() so a lazy screen paints its placeholder at most once. */
    private bool $placeholderPublished = false;

    // Internal component state — prefixed `native*` so a user component's own
    // public props (e.g. $running, $params, $layout) can never shadow and crash
    // the render loop. Do not name a public prop with one of these.
    protected CallbackRegistry $nativeCallbacks;

    protected bool $nativeHasError = false;

    protected bool $nativeRunning = true;

    protected ?NavigationIntent $nativeNavigationIntent = null;

    /** True while dispatching a system back (type 8) from native navigation. */
    protected bool $nativeAnsweringSystemBack = false;

    protected ?NativeRouter $nativeRouter = null;

    protected array $nativeParams = [];

    protected array $nativeNavigationData = [];

    protected array $nativeQuery = [];

    /** @var list<array{source: NativeComponent, event: ComponentEvent}> */
    private array $nativePendingComponentEvents = [];

    /** @var list<array{name: string, params: array, self?: bool, component?: string}> */
    /**
     * How many dispatched events are kept for test assertions. The list is
     * only ever read by TestableComponent's assertDispatched(), which looks for
     * one specific dispatch — never the whole history — so a window is enough.
     */
    private const MAX_RECORDED_DISPATCHES = 500;

    private array $nativeDispatchedComponentEvents = [];

    private bool $nativeFlushingComponentEvents = false;

    /** Layout class for this screen (set by router from route metadata). */
    protected ?string $nativeLayout = null;

    /** Imperative navbar overrides — merged onto layout's NavBar at render time. */
    protected array $nativePendingNavBarState = [];

    /** Imperative tabbar overrides — merged onto layout's TabBar at render time. */
    protected array $nativePendingTabBarState = [];

    /**
     * Phase 2 — per-id content hashes from the previously-published frame.
     * Element::toArray() consults this to emit compact REUSE markers for
     * subtrees whose hash hasn't changed, instead of re-serializing them.
     *
     * Only maintained across frames when NPHP_FLAG_SUBTREE_MEMO is set in
     * the runtime flags (see Phase 0). When the bit is clear we pass an
     * empty array (and discard the populated one toArray hands back), so
     * every node is emitted FULL — identical wire bytes as pre-Phase-2.
     *
     * Also force-cleared every NPHP_FORCE_FULL_FRAME_EVERY frames as a
     * self-healing heartbeat against hash collisions / missed updates
     * (§3 Phase 2 pitfalls). Cleared on screen change via the natural
     * component-instance lifetime.
     */
    private array $lastNodeHashes = [];

    /** Publish counter for the forceFullFrame heartbeat. */
    private int $publishCount = 0;

    /**
     * Opt out of subtree memoization for this component: every publish emits
     * all nodes FULL (no REUSE markers), at the cost of serializing the whole
     * tree every frame.
     */
    protected bool $forceFullFrames = false;

    /** Last-seen value of the region's `force_full_frame_epoch` atomic.
     *  When the bridge or framework bumps that atomic (on
     *  nativephp_element_reset(), screen-stop, hot reload, navigation
     *  away/back), the next memoizedToArray() call notices the epoch
     *  shifted and discards $lastNodeHashes — so we never emit REUSE
     *  markers that reference ids the native reader's previousTree
     *  no longer has, which would otherwise truncate the rendered tree
     *  (and silently strip on_press from spliced children). */
    private int $lastSeenForceFullFrameEpoch = 0;

    /** Heartbeat period — every Nth publish, drop the hash store so the
     *  next frame re-validates the whole tree. ~2s at 60fps publish rate. */
    private const NPHP_FORCE_FULL_FRAME_EVERY = 120;

    /**
     * Fingerprint of the last frame the runloop published (see
     * memoizedToArray()), and the force_full_frame epoch it went out under.
     * The next frame is not published when it has the same fingerprint and
     * the epoch hasn't moved: the native side already has it.
     *
     * Null at the start of every runloop session, on the memo heartbeat,
     * and whenever this component draws something else (error or dump
     * screen, placeholder, final state, streamed frame), so the next frame
     * always goes out.
     */
    private ?string $publishedFrame = null;

    private int $publishedFrameEpoch = 0;

    public function render(): Element|View
    {
        return $this->view(static::inferViewName());
    }

    /**
     * Invoke the subclass's `render()` and normalize its return value
     * to an `Element`. Subclasses may return either an `Element`
     * (built via `$this->view(...)` / element builders) or a Laravel
     * `View` instance (built via the global `view('native.foo')`
     * helper — preferred for IDE CMD-click navigation). Centralizing
     * the dispatch here keeps the three call sites in the runloop
     * from each having to repeat the type check.
     */
    private function renderToElement(): Element
    {
        // Frame bookkeeping for nested child components: occurrence
        // counters restart, and children whose tags disappeared from
        // this render are unmounted afterwards. Reconciliation only
        // runs on success — a throwing render must not tear down child
        // state the next (recovered) frame still wants.
        $this->beginChildComponentFrame();

        // Called here rather than off the collector's reset() because a
        // screen can render without the collector at all (a programmatic
        // Element tree).
        foreach (self::$nativeExtensions as $extension) {
            $extension->beginFrame();
        }

        $result = $this->render();

        $element = $result instanceof View
            ? $this->fromView($result)
            : $result;

        $this->endChildComponentFrame();

        foreach (self::$nativeExtensions as $extension) {
            $extension->endFrame($this);
        }

        return $element;
    }

    /**
     * Phase 2 — serialize the rendered Element to its wire array, with
     * subtree-memo (REUSE markers) enabled when the runtime flag is on.
     *
     * When NPHP_FLAG_SUBTREE_MEMO is set:
     *   - `$lastNodeHashes` is threaded through `toArray()` and updated
     *     after each FULL emit. Next frame compares against it and emits
     *     REUSE markers for unchanged subtrees.
     *   - Every NPHP_FORCE_FULL_FRAME_EVERY frames the hash store is
     *     dropped on entry, forcing a clean re-validation (defense-in-
     *     depth against hash collisions / missed updates).
     *
     * When the flag is clear: pass a throwaway hashes array — toArray()
     * never finds a matching prior, so every node is emitted FULL.
     * Wire bytes are identical to pre-Phase-2.
     */
    /**
     * Whether the native runtime advertises NPHP_FLAG_SUBTREE_MEMO.
     * Seam for tests — off-device the polyfilled flags are always 0,
     * so the memoized path could never be exercised otherwise.
     */
    protected function subtreeMemoEnabled(): bool
    {
        return (nativephp_runtime_flags() & 0x02) !== 0;
    }

    /**
     * @param  ?string  $fingerprint  Set to what the frame looks like to the
     *                                native side, see frameFingerprint().
     */
    private function memoizedToArray(Element $element, ?string &$fingerprint = null): array
    {
        $this->publishCount++;

        $memoEnabled = $this->subtreeMemoEnabled();
        $nextId = 1;
        $emitted = [];

        if (! $memoEnabled || $this->forceFullFrames) {
            // Throwaway array — never read across frames. Emits every node FULL
            // (no REUSE markers).
            $throwaway = [];

            $tree = $element->toArray($this->nativeCallbacks, $nextId, '', 0, $emitted, $throwaway);
            $fingerprint = self::frameFingerprint($tree);

            return $tree;
        }

        // Explicit invalidation: when the C extension bumps the region's
        // force_full_frame_epoch (nativephp_element_reset, screen
        // teardown, hot reload — anything that swaps the native
        // previousTree out from under us), drop the hash store so the
        // next publish emits FULL across the whole tree. Without this,
        // PHP-side REUSE markers would reference ids that the native
        // reader's index can no longer resolve, silently truncating the
        // rendered tree and stripping on_press handlers from spliced
        // children (= why nav links appear broken after going to a sub-
        // screen and back).
        $epoch = nativephp_force_full_frame_epoch();
        if ($epoch !== $this->lastSeenForceFullFrameEpoch) {
            $this->lastNodeHashes = [];
            $this->lastSeenForceFullFrameEpoch = $epoch;
        }

        // forceFullFrame heartbeat. Resets one frame in 120; the cost is
        // amortized across frames and self-heals any stale entries.
        if ($this->publishCount % self::NPHP_FORCE_FULL_FRAME_EVERY === 1) {
            $this->lastNodeHashes = [];

            // The heartbeat re-sends the whole tree, so it must not be held
            // back as unchanged.
            $this->publishedFrame = null;
        }

        $tree = $element->toArray(
            $this->nativeCallbacks,
            $nextId,
            '',
            0,
            $emitted,
            $this->lastNodeHashes,
        );

        // Prune hashes for ids absent from this frame. When a conditional
        // subtree unmounts (e.g. `@if(count($photos))` going empty), the
        // native reader drops those nodes from its previousTree — but their
        // hashes lingered here. If the subtree later remounts with identical
        // content (same positional ids, same hash), toArray() would emit
        // REUSE markers the native side can no longer splice, silently
        // truncating the remounted subtree. Keeping only ids emitted this
        // frame guarantees a remounting node always re-emits FULL.
        $this->lastNodeHashes = array_intersect_key($this->lastNodeHashes, $emitted);

        $fingerprint = self::frameFingerprint($tree);

        return $tree;
    }

    /**
     * What a built frame looks like to the native side, cheaply. toArray()
     * folds every node's id, type, layout, style, props, callbacks and
     * children into the root's `_hash`, so two frames with the same
     * fingerprint publish the same tree.
     *
     * @param  array<string, mixed>  $tree
     */
    private static function frameFingerprint(array $tree): ?string
    {
        return $tree['_hash'] ?? null;
    }

    /**
     * Forget what the native side holds, so the next frame is published
     * and goes out in full. For a tree published without memoizedToArray()
     * (an overlay, the farewell frame, a streamed frame), and for when the
     * native reader asks for a full frame. Their ids aren't what
     * $lastNodeHashes records, and the overlays' positional ids are the
     * screen's own, so a REUSE marker after one would splice an overlay
     * node into the screen.
     */
    private function forgetPublishedTree(): void
    {
        $this->lastNodeHashes = [];
        $this->publishedFrame = null;
    }

    /**
     * Publish a frame the runloop rendered, unless the native side already
     * has it: same fingerprint as the last frame published, and nothing has
     * reset the region or bumped its force_full_frame epoch since (a reset,
     * a refused frame, nativephp_force_full_frame()). Returns whether the
     * frame was published.
     *
     * The C extension already drops a frame whose bytes match the last one
     * it published, before the native side sees it. Holding it back here
     * also saves building those bytes: a walk of the whole tree, a few ms
     * on a long list.
     *
     * Not under Jump: the epoch there is a constant 0, so PHP can't see
     * the phone drop its tree, and every frame is sent as before.
     *
     * @param  array<string, mixed>  $tree
     */
    private function publishRenderedFrame(array $tree, ?string $fingerprint): bool
    {
        // Both loops and the test harness publish here, so the hint sees
        // every frame any of them renders. Out of development, all it
        // costs is one call, which reads a boolean stored already.
        if (RenderHints::enabled()) {
            RenderHints::rendered($this, $fingerprint);
        }

        // Read before publishing: a frame the extension refuses bumps the
        // epoch, so the next one goes out even if it is the same.
        $epoch = nativephp_force_full_frame_epoch();

        if ($this->nativeSideHolds($fingerprint, $epoch)) {
            return false;
        }

        nativephp_element_publish($tree);

        $this->publishedFrame = $fingerprint;
        $this->publishedFrameEpoch = $epoch;

        return true;
    }

    /**
     * Whether the native side still holds this frame: the last frame this
     * screen published, with no reset since. Not under Jump, where PHP
     * can't see. publishRenderedFrame() and keepsNativeFrame() ask.
     */
    private function nativeSideHolds(?string $fingerprint, int $epoch): bool
    {
        return $fingerprint !== null
            && $fingerprint === $this->publishedFrame
            && $epoch === $this->publishedFrameEpoch
            && ! System::runningInJump();
    }

    /**
     * Infer the Blade view name from the class name, Livewire-style.
     * e.g. Explore → explore, UserProfile → user-profile
     */
    public static function inferViewName(): string
    {
        return Str::kebab(class_basename(static::class));
    }

    /**
     * Override to render directly into the C flat buffer via streaming.
     * Call streamView() here instead of view().
     * Return true to skip legacy toArray/publish path.
     */
    protected function renderStreaming(): bool
    {
        return false;
    }

    protected function view(string $name, array $data = []): Element
    {
        $viewData = array_merge($this->getPublicProperties(), $data);

        // Rendering as a nested child component: the parent's tree is live
        // in the collector, so emit in place — no reset, no chrome, and no
        // poll drain (a child's `native:poll` rolls up into the screen's
        // frame-level sync after the full render). The returned marker
        // tells renderAsChild() there is nothing left to attach.
        if (NativeElementCollector::inComponentScope()) {
            $this->renderBladeBoundToSelf("native.{$name}", $viewData);

            return NativeElementCollector::scopeMarker();
        }

        NativeElementCollector::reset();
        NativeElementCollector::setCallbacks($this->nativeCallbacks);
        NativeElementCollector::setOwner($this);

        $this->renderBladeBoundToSelf("native.{$name}", $viewData);

        $this->syncBladePolls(NativeElementCollector::takePollIntervals());

        $content = NativeElementCollector::collect();

        return $this->wrapWithChrome($content);
    }

    /**
     * Render a Blade partial into an `Element` tree without wrapping
     * it in layout chrome. Useful for any place that builds Elements
     * outside a `render()` call — most notably custom search-result
     * rows from `onSearchQuery()` / `searchItems()`:
     *
     *     return collect($posts)
     *         ->map(fn ($p) => $this->partial('search-row', ['post' => $p]))
     *         ->toArray();
     *
     * Counterpart of `view()` minus the `wrapWithChrome()` call. Safe
     * to call multiple times in a loop — each call resets the static
     * collector and returns a fresh detached subtree.
     */
    protected function partial(string $name, array $data = []): Element
    {
        $viewData = array_merge($this->getPublicProperties(), $data);

        // Inside a child component's render the hard reset below would wipe
        // the parent's live tree — capture() collects the detached subtree
        // against saved-and-restored collector state instead.
        if (NativeElementCollector::inComponentScope()) {
            return NativeElementCollector::capture(
                fn () => $this->renderBladeBoundToSelf("native.{$name}", $viewData)
            );
        }

        NativeElementCollector::reset();
        NativeElementCollector::setCallbacks($this->nativeCallbacks);
        NativeElementCollector::setOwner($this);

        $this->renderBladeBoundToSelf("native.{$name}", $viewData);

        return NativeElementCollector::collect();
    }

    /**
     * Convert a Laravel `View` instance into a screen-level `Element`
     * tree. Equivalent to `view($name, $data)` but accepting an
     * already-constructed `View` — so devs can write
     *
     *     public function render(): View
     *     {
     *         return view('native.home');
     *     }
     *
     * and let the IDE CMD-click the view name to the Blade file
     * (PhpStorm / Laravel Idea / Intelephense all recognize the global
     * `view()` helper). The runloop calls this when `render()` returns
     * a `View`; devs don't usually invoke it directly.
     */
    protected function fromView(View $view): Element
    {
        $viewData = array_merge($this->getPublicProperties(), $view->getData());

        // Nested child render — same in-place emission as view() above.
        if (NativeElementCollector::inComponentScope()) {
            $this->renderBladeBoundToSelf($view->getName(), $viewData);

            return NativeElementCollector::scopeMarker();
        }

        NativeElementCollector::reset();
        NativeElementCollector::setCallbacks($this->nativeCallbacks);
        NativeElementCollector::setOwner($this);

        $this->renderBladeBoundToSelf($view->getName(), $viewData);

        $this->syncBladePolls(NativeElementCollector::takePollIntervals());

        $content = NativeElementCollector::collect();

        return $this->wrapWithChrome($content);
    }

    /**
     * Convert a Laravel `View` to an `Element` tree without wrapping
     * in layout chrome — partial equivalent of `fromView`. Lets devs
     * use `view('native.search-row', [...])` anywhere `partial(...)`
     * would have been used, with IDE-navigable view names:
     *
     *     return collect($posts)
     *         ->map(fn ($p) => view('native.search-row', ['post' => $p]))
     *         ->toArray();
     *
     * `wrapWithNativeChrome` calls this automatically when it spots a
     * `View` instance in a screen's search-items list.
     */
    protected function fromViewPartial(View $view): Element
    {
        $viewData = array_merge($this->getPublicProperties(), $view->getData());

        // Same child-scope safety as partial() — never hard-reset the
        // parent's live tree from inside a nested component render.
        if (NativeElementCollector::inComponentScope()) {
            return NativeElementCollector::capture(
                fn () => $this->renderBladeBoundToSelf($view->getName(), $viewData)
            );
        }

        NativeElementCollector::reset();
        NativeElementCollector::setCallbacks($this->nativeCallbacks);
        NativeElementCollector::setOwner($this);

        $this->renderBladeBoundToSelf($view->getName(), $viewData);

        return NativeElementCollector::collect();
    }

    /**
     * Wrap the screen's element tree with chrome from its layout and/or
     * inline chrome in its blade.
     *
     * - Looks up the layout class declared by the route or the component.
     * - Hoists inline `<native:top-bar>` / `<native:bottom-nav>` elements
     *   out of the content tree and reconstructs NavBar / TabBar builders
     *   from them (`fromElement`) — an inline bar WINS over the layout's
     *   builder bar for that slot, while the other slot still comes from
     *   the layout. Hoisted bars always drive the native-chrome sentinels
     *   (NativeRootStack / NativeRootTabs), even with no layout at all.
     * - A bar tagged with the boolean `custom` attribute is NOT hoisted:
     *   it stays in the content tree and renders as an ordinary drawn
     *   element, but still suppresses the layout's bar for that slot.
     * - Otherwise asks the layout for a NavBar / TabBar, merges in the
     *   screen's navigationOptions() and pendingNavBarState, and wraps
     *   via native chrome or the custom Column path per
     *   `NativeLayout::usesNativeChrome()`.
     */
    protected function wrapWithChrome(Element $content): Element
    {
        $layout = $this->chromeLayout();

        // ── Inline chrome (screen blade) ──
        // Non-custom bars are hoisted out of the content tree so they
        // aren't drawn inline AND translated into the same native-root
        // prop shape the layout builders produce. Custom bars stay put.
        [$inlineTopBar, $content] = $this->hoistInlineBar($content, 'top_bar');
        [$inlineBottomNav, $content] = $this->hoistInlineBar($content, 'bottom_nav');
        [$inlineSideNav, $content] = $this->hoistInlineBar($content, 'side_nav');

        // Whatever bars remain in the tree are `custom` — the dev took
        // manual control of that slot, so the layout's bar is suppressed.
        $hasCustomTopBar = $this->treeContainsType($content, 'top_bar');
        $hasCustomBottomNav = $this->treeContainsType($content, 'bottom_nav');

        // Hoist a top-level `<native:fab>` into a Stack overlay so it
        // floats above the content (its absolute insets then resolve
        // against the whole content area, not whatever container the
        // blade happened to declare it in).
        $content = $this->hoistFabOverlay($content);

        // Base case: no layout (or no bars) → the screen content is the root,
        // and it is the dev's own tree, so we must NOT append siblings to it
        // directly. `$rootOwnsChildren` tracks whether the root is a container
        // we built (and may freely append hoistable chrome to) vs. raw content.
        $root = $content;
        $rootOwnsChildren = false;

        // Inline (non-custom) chrome always renders through the native
        // sentinels; a layout additionally opts its own bars in via
        // usesNativeChrome().
        $usesNativeChrome = $inlineTopBar !== null
            || $inlineBottomNav !== null
            || ($layout?->usesNativeChrome() ?? false);

        $navBar = null;
        if ($inlineTopBar !== null) {
            $navBar = NavBar::fromElement($inlineTopBar);
            // Layout-wide chrome font still applies as a default — the
            // inline bar's own font-name attribute wins.
            $navBar->defaultFont($layout?->chromeFont());
        } elseif (! $hasCustomTopBar && $layout !== null) {
            $navBar = $layout->navBar($this);
            // Per-screen opt-out ($hidesNavBar shortcut + navigationOptions()
            // builder). On the custom-Column path hiding is identical to
            // the layout returning null. The native-chrome path instead
            // keeps the bar config and folds a `hide_nav_bar` prop onto
            // the sentinel — the NavigationStack must survive for push /
            // pop to keep working.
            if ($navBar !== null && ! $usesNativeChrome && $this->shouldHideNavBar()) {
                $navBar = null;
            }
            if ($navBar !== null) {
                $navBar->mergeOptions($this->navigationOptions());
                if (! empty($this->nativePendingNavBarState)) {
                    $navBar->mergeState($this->nativePendingNavBarState);
                }
                // Layout-wide chrome font — loses to any ->font() the
                // bar (or per-screen options/state) already set.
                $navBar->defaultFont($layout->chromeFont());
            }
        }

        $tabBar = null;
        $tabOptions = null;
        if ($inlineBottomNav !== null) {
            $tabOptions = $this->tabBarOptions();
            $tabBar = TabBar::fromElement($inlineBottomNav);
            $tabBar->defaultFont($layout?->chromeFont());
            // Auto-highlight the tab owning the current URI — unless the
            // blade marked one `active` explicitly (highlight() respects
            // explicit choices on inline items).
            $currentUri = $this->nativeRouter?->currentUri();
            if ($currentUri !== null || $tabOptions?->highlight !== null) {
                $tabBar->highlight($currentUri, $tabOptions?->highlight);
            }
        } elseif (! $hasCustomBottomNav && $layout !== null) {
            $tabBar = $layout->tabBar($this);
            if ($tabBar !== null) {
                $tabOptions = $this->tabBarOptionsWithPendingState();
                // Per-screen opt-out ($hidesTabBar shortcut + tabBarOptions()
                // builder), mirroring the NavBar handling above. On the
                // custom-Column path hiding is identical to the layout
                // returning null — dropping the bar also hands the bottom
                // safe-area edge back to the wrapper in buildChromeColumn().
                // The native-chrome path instead keeps the config and folds a
                // `hide_tab_bar` prop onto the sentinel, so the TabView
                // survives for tab switching.
                if (! $usesNativeChrome && $this->resolveHideTabBar($tabOptions)) {
                    $tabBar = null;
                }
            }
            if ($tabBar !== null) {
                if (! empty($this->nativePendingTabBarState)) {
                    $tabBar->mergeState($this->nativePendingTabBarState);
                }
                $currentUri = $this->nativeRouter?->currentUri();
                if ($currentUri !== null || $tabOptions?->highlight !== null) {
                    $tabBar->highlight($currentUri, $tabOptions?->highlight);
                }
                $tabBar->defaultFont($layout->chromeFont());
            }
        }

        if ($navBar !== null || $tabBar !== null) {
            if ($usesNativeChrome) {
                // Native chrome path: emit a `native_root_*` sentinel
                // element carrying the bar config as serialized props
                // instead of a Column of [navBar, content, tabBar]. The
                // native iOS / Android renderers for those types take over
                // and use NavigationStack / TabView / NavHost / Scaffold to
                // render chrome system-natively.
                $root = $this->wrapWithNativeChrome($content, $navBar, $tabBar, $layout, $tabOptions);
            } else {
                $root = $this->buildChromeColumn($content, $navBar, $tabBar);
            }
            $rootOwnsChildren = true;
        }

        // A hoisted side_nav has no layout-builder counterpart; re-attach
        // it as a sentinel child of the chrome root so a drawer host
        // (plugin / NativeRootHostRegistry consumer) can pull it out —
        // mirroring how bottom_bar and chrome-contributor sentinels ride
        // on the root outside the flex flow.
        if ($inlineSideNav !== null) {
            if (! $rootOwnsChildren) {
                $wrapper = Column::make()->fill()->safeArea();
                $root->flexGrow(1);
                $wrapper->addChild($root);
                $root = $wrapper;
                $rootOwnsChildren = true;
            }
            $root->addChild($inlineSideNav);
        }

        return $this->applyChromeContributors($root, $layout, $rootOwnsChildren);
    }

    /**
     * The layout whose chrome wraps this screen: the route's layout class,
     * or null for none. A screen that builds its chrome some other way
     * (from data it loaded, say) overrides this.
     */
    protected function chromeLayout(): ?NativeLayout
    {
        return ($this->nativeLayout !== null && class_exists($this->nativeLayout))
            ? new ($this->nativeLayout)()
            : null;
    }

    /**
     * Hoist a top-level `<native:fab>` (an `Elements\Fab` — wire type
     * `pressable`, so type-matching can't find it) out of the content's
     * flex flow and float it over the content. The fab styles itself
     * (absolute bottom-corner insets); this just guarantees the insets
     * resolve against the full content area. Scope matches the other
     * inline-chrome hoists: direct children of the root. A fab nested
     * deeper stays where it is and positions within its own container.
     *
     * When the content root is a full-size flex container (which includes
     * the collector's implicit multi-root Column — always `->fill()`),
     * the fab simply becomes the root's LAST child: it is absolutely
     * positioned, both platforms' flex renderers keep absolute children
     * out of flow measurement AND draw them last (on top), and its insets
     * resolve against the root = the full content area. Crucially the
     * measured content tree stays byte-identical to the no-fab tree.
     *
     * We must NOT wrap such content in a `Stack` overlay (the previous
     * approach): the iOS stack layout measures a non-scroll child via an
     * `.unspecified` proposal, so a `scroll_view` nested one level down
     * (stack → column → scroll_view) gets measured at its intrinsic
     * CONTENT height instead of the viewport — the scrollable range
     * collapses to ~one viewport and the list rubber-bands ("elastic"
     * scroll that never reaches the bottom). Only roots that cannot host
     * an overlay child (a `scroll_view` root would render the fab as a
     * list item, plugin roots may treat children specially) still get the
     * Stack wrapper — the shape the iOS stack layout explicitly supports
     * (it skips scroll_view children in sizeThatFits and honors their
     * fill modes in placement).
     */
    protected function hoistFabOverlay(Element $content): Element
    {
        $fab = null;
        $remaining = [];
        foreach ($content->getChildren() as $child) {
            if ($fab === null && $child instanceof Elements\Fab) {
                $fab = $child;

                continue;
            }
            $remaining[] = $child;
        }
        if ($fab === null) {
            return $content;
        }

        $layout = $content->getLayout();
        $isFullSizeFlexRoot = in_array($content->getType(), ['column', 'row', 'stack'], true)
            && ($layout['width'] ?? null) === 'fill'
            && ($layout['height'] ?? null) === 'fill';

        if ($isFullSizeFlexRoot) {
            // Re-append LAST so the fab draws above its siblings (both
            // renderers honor child order for z). Everything else —
            // including any `<native:bottom-bar>` sentinel, which stays a
            // direct child of the tree handed to `resolveBottomBar` —
            // keeps its position; the flow layout is untouched.
            $remaining[] = $fab;
            $content->setChildren($remaining);

            return $content;
        }

        // Non-flex root — float the fab over it in a Stack overlay.
        $sentinels = [];
        $kept = [];
        foreach ($remaining as $child) {
            // Keep hoistable sentinels (inline `<native:bottom-bar>`)
            // discoverable as direct children of the tree handed to
            // `resolveBottomBar` — lift them onto the Stack alongside
            // the content instead of burying them one level deeper.
            if ($child->getType() === 'bottom_bar') {
                $sentinels[] = $child;

                continue;
            }
            $kept[] = $child;
        }
        $content->setChildren($kept);

        // The content used to receive the viewport proposal as the direct
        // chrome child; inside the Stack it must opt into fill explicitly
        // or the stack places it at its intrinsic content size (breaking
        // a scroll_view root's viewport). Only fill dimensions the dev
        // left unsized — explicit sizes still win.
        if (! isset($layout['width'])) {
            $content->fillWidth();
        }
        if (! isset($layout['height'])) {
            $content->fillHeight();
        }

        $stack = Elements\Stack::make();
        $stack->fill();
        $stack->addChild($content);
        $stack->addChild($fab);
        foreach ($sentinels as $sentinel) {
            $stack->addChild($sentinel);
        }

        return $stack;
    }

    /**
     * Find (and remove) an inline chrome element of `$type` in the screen
     * tree, returning `[bar|null, content]`. Matches the scope of
     * `treeContainsType`: the root itself, or a direct child (the
     * collector's implicit Column wrapper puts top-level blade tags
     * there). Elements marked `custom` are left in place — they render
     * as ordinary drawn elements.
     *
     * @return array{0: ?Element, 1: Element}
     */
    protected function hoistInlineBar(Element $content, string $type): array
    {
        // Root IS the bar (a blade whose only top-level tag is the bar).
        if ($content->getType() === $type && ! $content->isCustomChrome()) {
            return [$content, Column::make()->fill()];
        }

        $found = null;
        $remaining = [];
        foreach ($content->getChildren() as $child) {
            if ($found === null && $child->getType() === $type && ! $child->isCustomChrome()) {
                $found = $child;

                continue;
            }
            $remaining[] = $child;
        }
        if ($found !== null) {
            $content->setChildren($remaining);
        }

        return [$found, $content];
    }

    /**
     * Build the custom `Column` wrapper for the non-native chrome path:
     * [navBar?, content, tabBar?] with the right safe-area edges freed.
     */
    private function buildChromeColumn(
        Element $content,
        ?NavBar $navBar,
        ?TabBar $tabBar,
    ): Element {
        // Pick the right safe-area variant based on which bars own which
        // edges. When a TabBar exists at the bottom, it handles its own
        // home-indicator inset internally so its bg can reach the screen
        // edge — the wrapper frees the bottom edge by using `safeAreaTop()`.
        // Same logic mirrored for the top edge when a NavBar exists.
        // When both bars exist, the wrapper applies neither edge — both
        // bars handle their own.
        $wrapper = Column::make()->fill();
        if ($navBar !== null && $tabBar === null) {
            $wrapper->safeAreaBottom();   // navBar owns top, wrapper owns bottom
        } elseif ($tabBar !== null && $navBar === null) {
            $wrapper->safeAreaTop();      // tabBar owns bottom, wrapper owns top
        }
        // Both bars present: neither edge applied at the wrapper level.

        if ($navBar !== null) {
            $wrapper->addChild($navBar->toElement());
        }

        // Force the content slot to flex-grow so it gets a bounded height
        // (= screen − chrome) inside the wrapper column. Without this, a
        // SwiftUI ScrollView at the blade root reports its intrinsic content
        // height, FlexContainer gives it that much, and scrolling never
        // engages because viewport == content.
        //
        // NOTE: do NOT also apply ->fillWidth() here. fillWidth maps to
        // .frame(maxWidth: .infinity), which eats SwiftUI's height proposal
        // on the way through to the inner ScrollView and re-creates the
        // "no scroll" symptom. flex-grow alone is enough — FlexContainer's
        // place(at:proposal:) gives the content the right height directly.
        $content->flexGrow(1);
        $wrapper->addChild($content);

        if ($tabBar !== null) {
            $wrapper->addChild($tabBar->toElement());
        }

        return $wrapper;
    }

    /**
     * Run plugin-registered chrome contributors (the PHP half of the chrome
     * seam) and append any hoistable sentinel elements they produce to the
     * published root. Core stays chrome-agnostic — it never knows what the
     * sentinels are; a native root host pulls them out and renders the chrome.
     *
     * When the root is the dev's own content (no chrome wrapper built), append
     * would mutate their tree, so we wrap content + sentinels in a minimal
     * safe-area Column instead. This only happens when a contributor actually
     * produces something, so chrome-less, contributor-less screens are
     * returned untouched — preserving existing behavior exactly.
     */
    private function applyChromeContributors(Element $root, ?NativeLayout $layout, bool $rootOwnsChildren): Element
    {
        $renderPartial = fn (View $view): Element => $this->fromViewPartial($view);

        $extras = ChromeContributorRegistry::collect($this, $layout, $renderPartial);
        if (empty($extras)) {
            return $root;
        }

        if (! $rootOwnsChildren) {
            // Root is the dev's raw content — wrap it so the hoistable
            // sentinels ride alongside without altering the content's layout.
            $wrapper = Column::make()->fill()->safeArea();
            $root->flexGrow(1);
            $wrapper->addChild($root);
            $root = $wrapper;
        }

        foreach ($extras as $extra) {
            $root->addChild($extra);
        }

        return $root;
    }

    /**
     * Native-chrome path. Emits a `NativeRootStack` or `NativeRootTabs`
     * sentinel element instead of a custom Column-of-bars layout. The
     * iOS / Android renderers for those types route to NavigationStack /
     * TabView / NavHost / Scaffold.
     *
     * Layout, in either case:
     *   - Bar config serialized as flat element props
     *   - Tabs (when present) emitted as `bottom_nav_item` children
     *   - NavBar actions (when present) emitted as `top_bar_action` children
     *   - Screen content appended as the final child
     */
    protected function wrapWithNativeChrome(
        Element $content,
        ?NavBar $navBar,
        ?TabBar $tabBar,
        ?NativeLayout $layout,
        ?TabBarOptions $tabOptions = null,
    ): Element {
        if ($tabBar !== null) {
            $root = NativeRootTabs::make();
            $attrs = $tabBar->toRootProps();

            // Fold NavBar config in via nav-prefixed keys when both exist
            // (each tab hosts its own NavigationStack natively).
            if ($navBar !== null) {
                foreach ($navBar->toRootProps() as $key => $value) {
                    $attrs['nav'.ucfirst($key)] = $value;
                }
            }
            // Active tab's screen URI — used by the iOS bridge's per-URI
            // diff to keep tab-switch animations smooth.
            $attrs['currentUri'] = $this->nativeRouter?->currentUri() ?? '';
            // Router stack depth — lets the native coordinators reconcile
            // push/pop by LEVEL instead of URI membership, so revisiting a
            // URI that is already on the stack pushes a new level rather
            // than being misread as a pop back to the earlier one.
            $attrs['stackDepth'] = $this->nativeRouter?->stackDepth() ?? 0;
            // The URI of every screen on the router stack, bottom first. iOS
            // only reconciles a tab's stack when SwiftUI redraws the tabs, so
            // when two publishes land before a redraw it sees only the second.
            // A tab root that mounts and pushes a screen at once then goes
            // unseen, and the tab can't tell where its levels start. With the
            // stack it finds its root and the screens above it in any frame.
            $attrs['stackUris'] = array_column($this->nativeRouter?->getStackEntries() ?? [], 'uri');

            if (func_num_args() < 5) {
                $tabOptions = $this->tabBarOptionsWithPendingState();
            }

            // Per-screen tab-bar overrides ($hidesTabBar shortcut +
            // tabBarOptions() builder). Folded onto the chrome sentinel
            // as flat props so the iOS / Android renderers don't need to
            // re-derive visibility from URI matching or `nav_back`.
            if ($this->resolveHideTabBar($tabOptions)) {
                $attrs['hideTabBar'] = true;
            } elseif ($tabOptions?->hidden === false) {
                // An explicit `hidden(false)` keeps the bar on this screen
                // even when it is a pushed screen and the bar hides on push.
                $attrs['showTabBar'] = true;
            }
            // Per-screen nav-bar opt-out, same shape as `hideTabBar` — the
            // renderers hide the toolbar for this destination only.
            if ($navBar !== null && $this->shouldHideNavBar()) {
                $attrs['hideNavBar'] = true;
            }
            if ($tabOptions !== null) {
                if ($tabOptions->highlight !== null) {
                    $attrs['tabHighlight'] = $tabOptions->highlight;
                }
                if ($tabOptions->activeColor !== null) {
                    $attrs['activeColor'] = $tabOptions->activeColor;
                }
                if ($tabOptions->backgroundColor !== null) {
                    $attrs['backgroundColor'] = $tabOptions->backgroundColor;
                }
                if ($tabOptions->font !== null) {
                    $attrs['fontName'] = $tabOptions->font;
                }
            }

            // Two sources contribute to the search corpus on the
            // active screen, in priority order:
            //
            //   1. `$pendingSearchResults` — latest return from
            //      `onSearchQuery($q)` if the screen overrides it.
            //      Written by `dispatch()` when a `search_query`-kinded
            //      callback fires.
            //   2. `searchItems()` — static corpus.
            //
            // We intentionally DON'T pre-call `onSearchQuery('')` here
            // — that runs synchronously on the runloop's render thread
            // and would block navigation if the screen hits the network
            // for its seed data. Dynamic-mode screens start with an
            // empty list; the renderer shows a "Type to search" empty
            // state until the first keystroke fires TEXT_CHANGE.
            $hasDynamicQuery = $this->hasOnSearchQueryOverride();
            $screenSearchItems = $this->pendingSearchResults
                ?? $this->searchItems();

            // Devs can return Laravel `View` instances in their search
            // items (so they can write `view('native.row', [...])` and
            // get IDE CMD-click navigation to the Blade file). Convert
            // them to `Element` instances here before they reach
            // `SearchItem::from` — that's a static normalizer with no
            // component reference, so the conversion can't happen
            // further down.
            if (is_array($screenSearchItems)) {
                $screenSearchItems = array_map(
                    fn ($item) => $item instanceof View
                        ? $this->fromViewPartial($item)
                        : $item,
                    $screenSearchItems
                );
            }

            if ($hasDynamicQuery) {
                $attrs['navSearchOnQueryMethod'] = 'onSearchQuery';
            }

            // The search field's submit (the keyboard's Search key) goes
            // to `onSearchSubmit($q)` when the screen overrides it.
            if ($this->hasOnSearchSubmitOverride()) {
                $attrs['navSearchOnSubmitMethod'] = 'onSearchSubmit';
            }

            $root->applyAttributes($attrs);

            // Tab items as bottom_nav_item children — builder tabs and
            // prebuilt inline items uniformly via tabElements(). For the
            // search-role tab we inject the resolved corpus above; when
            // it's null (screen opted out — neither `searchItems()` nor
            // `onSearchQuery()` overridden), the iOS / Android
            // renderer hides the search tab via the sticky-inclusion
            // pattern (visible only when currently selected, so the
            // TabView reconciliation stays clean).
            foreach ($tabBar->tabElements() as $item) {
                if ($item->isSearchTab() && $screenSearchItems !== null) {
                    $item->setRawSearchItems($screenSearchItems);
                }
                $root->addChild($item);
            }
            // NavBar actions (if any) as top_bar_action children.
            if ($navBar !== null) {
                foreach ($navBar->actionElements() as $action) {
                    $root->addChild($action);
                }
                // Optional custom principal-slot content (logo / titleView)
                // wrapped in a `TopBarTitle` marker so the renderer renders it
                // in place of the string title.
                if (($titleEl = $this->topBarTitleElement($navBar)) !== null) {
                    $root->addChild($titleEl);
                }
            }
            // Optional persistent accessory pinned above the tab bar
            // (Apple's MiniPlayer pattern). Wrapped in a `TabAccessory`
            // marker element so the renderer can pick it out of children
            // alongside tabs and screen content.
            $accessory = $layout?->tabBarAccessory($this);
            if ($accessory !== null) {
                $wrapper = TabAccessory::make();
                $wrapper->addChild($accessory);
                $root->addChild($wrapper);
            }
            // Optional bottom-pinned content (chat input, search bar,
            // contextual menu) — from an inline `<native:bottom-bar>` in the
            // screen blade or the layout's `bottomBar()`. Pinned via
            // `.safeAreaInset(.bottom)`, which keeps it above the keyboard.
            // Resolved (and hoisted out of `$content`) BEFORE appending the
            // screen content so an inline bar isn't rendered twice.
            $bottomBar = $this->resolveBottomBar($content, $layout);
            if ($bottomBar !== null) {
                $root->addChild($bottomBar);
            }
            // Active screen content as the final child.
            $root->addChild($content);

            return $root;
        }

        if ($navBar !== null) {
            $root = NativeRootStack::make();
            $attrs = $navBar->toRootProps();
            // The per-URI tree cache on iOS keys off this so the
            // NavigationCoordinator can route push / pop / no-op
            // correctly across publishes.
            $attrs['currentUri'] = $this->nativeRouter?->currentUri() ?? '';
            // Router stack depth — depth-based reconciliation (see the
            // tabs sentinel above for rationale).
            $attrs['stackDepth'] = $this->nativeRouter?->stackDepth() ?? 0;
            // Per-screen nav-bar opt-out — the sentinel (and its
            // NavigationStack) survives; only the toolbar hides.
            if ($this->shouldHideNavBar()) {
                $attrs['hideNavBar'] = true;
            }
            $root->applyAttributes($attrs);
            foreach ($navBar->actionElements() as $action) {
                $root->addChild($action);
            }
            // Optional custom principal-slot content (logo / titleView).
            if (($titleEl = $this->topBarTitleElement($navBar)) !== null) {
                $root->addChild($titleEl);
            }
            // Optional bottom-pinned content — same shape as the tabs
            // path above so a stack-only layout (no tab bar) can still
            // pin a chat input / search bar above the keyboard. Prefers an
            // inline `<native:bottom-bar>` from the screen blade, else the
            // layout's `bottomBar()`; hoisted out of `$content` here.
            $bottomBar = $this->resolveBottomBar($content, $layout);
            if ($bottomBar !== null) {
                $root->addChild($bottomBar);
            }
            $root->addChild($content);

            return $root;
        }

        return $content;
    }

    /**
     * Wrap a NavBar's `titleView()` / `logo()` content in a `TopBarTitle`
     * marker for the native-chrome renderers to render in the bar's principal
     * slot, or null when the bar uses a plain string title. A Blade view is
     * rendered against this screen (so `@tap` / bindings resolve) first.
     */
    protected function topBarTitleElement(NavBar $navBar): ?Element
    {
        $titleView = $navBar->getTitleView();
        if ($titleView === null) {
            return null;
        }

        // An inline `<native:top-bar-title>` arrives already wrapped (the
        // collector built the marker itself) — re-wrapping would nest a
        // `top_bar_title` inside a `top_bar_title` and the renderers, which
        // draw the marker's direct children, would paint nothing.
        if ($titleView instanceof TopBarTitle) {
            return $titleView;
        }

        $wrapper = TopBarTitle::make();
        $wrapper->addChild($titleView instanceof View ? $this->fromViewPartial($titleView) : $titleView);

        return $wrapper;
    }

    /**
     * Walk the root element (and one level of children if it's an implicit
     * Column wrapper) looking for an element of $type.
     *
     * NativeElementCollector::collect() wraps multi-root trees in an
     * implicit Column, so checking only $tree's direct children doesn't
     * catch top-level <native:top-bar> when the blade also has siblings.
     */
    protected function treeContainsType(Element $tree, string $type): bool
    {
        if ($tree->getType() === $type) {
            return true;
        }
        foreach ($tree->getChildren() as $child) {
            if ($child->getType() === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * Find and REMOVE the first direct child of `$tree` matching `$type`,
     * returning it (or null). Shallow by design — matches
     * `treeContainsType`'s scope, and inline chrome sentinels like
     * `<native:bottom-bar>` are authored as top-level children of the screen
     * root. Used to hoist that sentinel out of the screen tree so it can be
     * re-attached to the native-chrome root without also rendering inline.
     */
    protected function extractDirectChildOfType(Element $tree, string $type): ?Element
    {
        $found = null;
        $remaining = [];
        foreach ($tree->getChildren() as $child) {
            if ($found === null && $child->getType() === $type) {
                $found = $child;

                continue;
            }
            $remaining[] = $child;
        }
        if ($found !== null) {
            $tree->setChildren($remaining);
        }

        return $found;
    }

    /**
     * Resolve the `bottom_bar` sentinel to attach to a native-chrome root.
     *
     * An inline `<native:bottom-bar>` in the screen blade wins — the dev
     * placed it explicitly. It's already a `bottom_bar` marker (its content
     * is its children), so it's hoisted out of `$content` and used as-is.
     * Otherwise fall back to the layout's `bottomBar()` builder, wrapping its
     * result in the same marker the renderers expect.
     *
     * Either way the renderers pin it via `.safeAreaInset(.bottom)` (iOS) /
     * `Scaffold(bottomBar=)` + `imePadding()` (Android), which keeps it above
     * the software keyboard using each platform's native mechanism.
     */
    protected function resolveBottomBar(Element $content, ?NativeLayout $layout): ?Element
    {
        $inline = $this->extractDirectChildOfType($content, 'bottom_bar');
        if ($inline !== null) {
            return $inline;
        }

        $layoutBar = $layout?->bottomBar($this);
        if ($layoutBar !== null) {
            $wrapper = BottomBar::make();
            $wrapper->addChild($layoutBar);

            return $wrapper;
        }

        return null;
    }

    /**
     * Override to provide a default screen title that the layout's
     * NavBar can read.
     */
    public function navTitle(): string
    {
        return '';
    }

    /**
     * Override to provide a static search corpus for this screen.
     * Returned items can be strings, structured arrays (`title`,
     * `subtitle`, `leading`, `trailing`, `url` or `method`), or
     * `Element` instances for fully custom rows. iOS filters locally
     * against the user's query for snappy per-keystroke response.
     *
     * Returning `null` (the default) causes the search tab to be
     * omitted entirely while this screen is active. That's how a layout
     * shared across multiple screens can scope search to only the
     * screens where it makes sense — e.g. Home defines a list of
     * articles, Profile returns null and gets no search tab.
     *
     * @return list<mixed>|null
     */
    public function searchItems(): ?array
    {
        return null;
    }

    /**
     * Override for dynamic-mode search — fires on each (debounced)
     * keystroke. The return value replaces the search items for the
     * next frame. Ideal for Eloquent queries, external APIs, or
     * anything that can't be pre-computed.
     *
     *     public function onSearchQuery(string $query): array
     *     {
     *         return User::where('name', 'like', "%{$query}%")
     *             ->limit(20)
     *             ->get()
     *             ->map(fn ($u) => [
     *                 'title' => $u->name,
     *                 'subtitle' => $u->email,
     *                 'url' => "/people/{$u->id}",
     *             ])
     *             ->toArray();
     *     }
     *
     * When overridden, the framework treats this as the source of
     * truth and disables iOS-side client filtering. `searchItems()`
     * (if also overridden) still seeds the initial item list shown
     * before the user types.
     *
     * The default returns an empty array; the framework detects
     * "overridden" via reflection (declaring-class != NativeComponent).
     *
     * @return list<mixed>
     */
    public function onSearchQuery(string $query): array
    {
        return [];
    }

    /**
     * True when this component overrides `onSearchQuery()`. Used by
     * `wrapWithNativeChrome` to decide whether to enable dynamic mode
     * and register the search-query callback.
     */
    final protected function hasOnSearchQueryOverride(): bool
    {
        $reflection = new \ReflectionMethod($this, 'onSearchQuery');

        return $reflection->getDeclaringClass()->getName() !== self::class;
    }

    /**
     * Override to act when the user submits the search tab's field —
     * the keyboard's Search key — for example to open a full results
     * screen for what they typed. Receives the field's text.
     *
     *     public function onSearchSubmit(string $query): void
     *     {
     *         $this->navigate('/search?q='.urlencode($query));
     *     }
     *
     * Independent of `onSearchQuery()` / `searchItems()`, which supply
     * the rows shown while typing: a screen can define any of them.
     * The default does nothing, and the framework detects "overridden"
     * via reflection, as for `onSearchQuery()`.
     */
    public function onSearchSubmit(string $query): void
    {
        //
    }

    /**
     * True when this component overrides `onSearchSubmit()`. Used by
     * `wrapWithNativeChrome` to decide whether to register the
     * search-submit callback.
     */
    final protected function hasOnSearchSubmitOverride(): bool
    {
        $reflection = new \ReflectionMethod($this, 'onSearchSubmit');

        return $reflection->getDeclaringClass()->getName() !== self::class;
    }

    /**
     * Latest results returned by `onSearchQuery($q)`. Written by
     * `dispatch()` when a `search_query`-kinded callback fires;
     * consumed by `wrapWithNativeChrome` (preferred over
     * `searchItems()`'s static return).
     *
     * @var list<mixed>|null
     */
    protected ?array $pendingSearchResults = null;

    /**
     * Override to provide structured per-screen NavBar overrides that
     * merge onto the layout's NavBar.
     */
    public function navigationOptions(): ?NavBarOptions
    {
        return null;
    }

    /**
     * Hide the nav bar on this screen — shorthand for the full-bleed /
     * immersive case (photo viewer, onboarding, video). Equivalent to
     * `navigationOptions()->hidden()`. When both are set the explicit
     * builder wins. Default `false` → the layout's nav bar shows.
     */
    protected bool $hidesNavBar = false;

    /**
     * Resolved "should the nav bar be hidden on this screen?" — combines
     * the boolean shortcut and the builder. The builder wins on conflict
     * (more explicit). On the custom-Column chrome path [wrapWithChrome]
     * simply skips the bar; on the native-chrome path
     * [wrapWithNativeChrome] folds a `hide_nav_bar` prop onto the chrome
     * sentinel (the sentinel itself must survive — iOS keys push / pop
     * off it).
     */
    public function shouldHideNavBar(): bool
    {
        $options = $this->navigationOptions();
        if ($options !== null && $options->hidden !== null) {
            return $options->isHidden();
        }

        return $this->hidesNavBar;
    }

    /**
     * Hide the tab bar on this screen — Filament-style shorthand for the
     * common "pushed detail screen" case. Equivalent to
     * `tabBarOptions()->hidden()`. When both are set the explicit builder
     * wins. Default `false` → tab bar shows (tab-root behavior).
     */
    protected bool $hidesTabBar = false;

    /**
     * Override to provide structured per-screen tab-bar overrides that
     * merge onto the layout's TabBar — visibility, active highlight,
     * colors. Per-screen tab content edits (insert/remove tabs) are
     * intentionally out of scope; define tabs once at the layout level.
     *
     *   public function tabBarOptions(): ?TabBarOptions
     *   {
     *       return TabBarOptions::make()
     *           ->hidden()
     *           ->highlight('chats');
     *   }
     */
    public function tabBarOptions(): ?TabBarOptions
    {
        return null;
    }

    /**
     * Resolved "should the tab bar be hidden on this screen?" — combines
     * the boolean shortcut and the builder. The builder wins on conflict
     * (more explicit). Used by [wrapWithNativeChrome] to fold the
     * `hide_tab_bar` prop onto the chrome sentinel.
     */
    public function shouldHideTabBar(): bool
    {
        return $this->resolveHideTabBar($this->tabBarOptionsWithPendingState());
    }

    /**
     * The screen's tabBarOptions() with the per-screen keys of any
     * `$this->setTabBar([...])` state (`hidden`, `highlight`,
     * `activeColor`, `backgroundColor`, `font`) laid over it, so
     * imperative state wins on both chrome paths — the same precedence
     * setNavBar() state has over navigationOptions(). The bar-level keys
     * reach the layout's TabBar through TabBar::mergeState().
     */
    private function tabBarOptionsWithPendingState(): ?TabBarOptions
    {
        $options = $this->tabBarOptions();
        $state = array_filter(
            array_intersect_key($this->nativePendingTabBarState, array_flip(['hidden', 'highlight', 'activeColor', 'backgroundColor', 'font'])),
            fn ($value) => $value !== null,
        );

        if ($state === []) {
            return $options;
        }

        // Copy, so a screen that hands back a cached instance isn't mutated.
        $options = $options !== null ? clone $options : TabBarOptions::make();

        if (isset($state['hidden'])) {
            $options->hidden = (bool) $state['hidden'];
        }
        foreach (['highlight', 'activeColor', 'backgroundColor', 'font'] as $key) {
            if (isset($state[$key])) {
                $options->{$key} = (string) $state[$key];
            }
        }

        return $options;
    }

    private function resolveHideTabBar(?TabBarOptions $options): bool
    {
        if ($options !== null && $options->hidden !== null) {
            return $options->isHidden();
        }

        return $this->hidesTabBar;
    }

    /**
     * Imperative override: mutate the navbar at any time during the
     * runloop. The next render reads the merged result.
     */
    public function setNavBar(array $options): void
    {
        $this->nativePendingNavBarState = array_merge($this->nativePendingNavBarState, $options);
    }

    /**
     * Imperative override: mutate the layout's tab bar at any time during
     * the runloop. The next render reads the merged result. Keys mirror
     * the TabBar builder (`activeColor`, `backgroundColor`, `textColor`,
     * `font`, `labelVisibility`, `labelMaxLines`, `labelMinScale`, `dark`,
     * `minimizeOnScroll`, `edgeBlur`, `hideOnPush`) plus the per-screen
     * `hidden` and `highlight` (a tab id) from TabBarOptions. It wins over
     * tabBarOptions(), and applies to the layout's bar only, not to an
     * inline `<native:bottom-nav>`.
     */
    public function setTabBar(array $options): void
    {
        $this->nativePendingTabBarState = array_merge($this->nativePendingTabBarState, $options);
    }

    /**
     * Set by the router from the resolved route's metadata so the
     * component knows which layout class wraps it.
     */
    public function setLayout(?string $layoutClass): void
    {
        $this->nativeLayout = $layoutClass;
    }

    /**
     * Render a Blade view with `$this` bound to the component instance, so
     * templates can call methods and read properties on the component
     * directly — same convenience Livewire components offer.
     *
     * Mirrors what Livewire's `ExtendedCompilerEngine::evaluatePath()` does
     * for its components, but applies it to NativeComponent renders. Without
     * this, `$this` evaluates to the view engine (or nothing in some paths)
     * and bare `$this->property` from the blade fails with "Using $this when
     * not in object context."
     */
    private function renderBladeBoundToSelf(string $name, array $data): void
    {
        // `view()` with no args returns the Factory itself; `view($name, $data)`
        // returns a View. We need the View to access its engine + path.
        $view = view($name, $data);
        $engine = $view->getEngine();
        TailwindParser::beginViewDiagnostics($view->getName());

        if (! $engine instanceof CompilerEngine) {
            // Non-blade engine — fall back to the standard render path.
            // $this won't be bound, but at least the view still runs.
            try {
                $view->render();
            } finally {
                TailwindParser::endViewDiagnostics();
            }

            return;
        }

        $compiler = $engine->getCompiler();
        $bladePath = $view->getPath();

        // Enable native-tag precompilation only for the duration of this native
        // render. Both the initial compile and any nested compiles triggered
        // during execution (native partials, `<native:virtual-list>` items)
        // must run under the flag; everything outside stays plain HTML. Restore
        // the previous state so nested native renders unwind cleanly.
        $wasActive = NativeTagPrecompiler::setActive(true);
        NativeTagPrecompiler::beginRender();

        try {
            $compiledPath = $compiler->getCompiledPath($bladePath);

            // Recompile when stale — or when the cached compiled file was
            // produced WITHOUT the native precompiler (a web render or
            // `view:cache` got there first), which would include as plain
            // HTML and collect zero elements. Nested @includes get the
            // same guard via the view creator in NativeServiceProvider.
            // Once per view per frame: a list of child components renders the
            // same view once per row, and each check stats the file twice and
            // reads its head. A view edited (or hot reloaded) is still picked
            // up on the next frame.
            if (! NativeTagPrecompiler::onceThisFrame('current:'.$compiledPath)
                && ($compiler->isExpired($bladePath)
                    || ! NativeTagPrecompiler::compiledFileIsNative($compiledPath))) {
                $compiler->compile($bladePath);
            }

            // Use the View's full data set — Factory injects `$__env` and other
            // helpers compiled views depend on (`@include`, `@yield`, the loop
            // stack, etc.). Skipping that produces "Undefined variable $__env".
            $viewData = $view->gatherData();

            // Closure::bind ties `$this` inside the include to the component
            // instance and grants access to protected/private members via the
            // class-scope second argument.
            //
            // Participate in the Factory's render counting, mirroring
            // View::render()/renderContents(). The direct include below runs
            // outside Factory::render(), so without our increment the first
            // nested @include drops the count 0→1→0 and its
            // flushStateIfDoneRendering() wipes sections and component slot
            // storage mid-render — crashing any open <x-*> component in the
            // template. On success, flush only once the outermost render
            // finishes; on throw, flushState() (which resets the count
            // itself — a `finally` decrement after a nested flush would
            // drive it negative, which is why Laravel uses catch-flush too).
            $factory = view();
            $factory->incrementRender();

            // Buffer and discard the include's textual output: a native view
            // builds its element tree via collector side effects, so anything
            // echoed is just the literal whitespace between <native:*> tags in
            // the template. Unbuffered, that leaks to stdout — harmless on
            // device, but it litters test runs and Jump's dev server output
            // with blank lines.
            ob_start();
            try {
                \Closure::bind(function () use ($compiledPath, $viewData) {
                    extract($viewData, EXTR_SKIP);
                    include $compiledPath;
                }, $this, static::class)();
            } catch (\Throwable $e) {
                $factory->flushState();
                throw $e;
            } finally {
                ob_end_clean();
            }

            $factory->decrementRender();
            $factory->flushStateIfDoneRendering();
        } finally {
            NativeTagPrecompiler::endRender();
            NativeTagPrecompiler::setActive($wasActive);
            TailwindParser::endViewDiagnostics();
        }
    }

    /**
     * Streaming view — renders Blade directly into C flat buffer.
     * No Element objects, no toArray(), no intermediate PHP arrays.
     */
    protected function streamView(string $name, array $data = []): void
    {
        $viewData = array_merge($this->getPublicProperties(), $data);

        NativeElementCollector::setCallbacks($this->nativeCallbacks);
        NativeElementCollector::setOwner($this);
        NativeElementCollector::setStreaming(true);

        nphp_frame_begin();

        try {
            $t0 = microtime(true);
            $this->beginChildComponentFrame();

            foreach (self::$nativeExtensions as $extension) {
                $extension->beginFrame();
            }

            $this->renderBladeBoundToSelf("native.{$name}", $viewData);
            $this->endChildComponentFrame();
            $this->syncBladePolls(NativeElementCollector::takePollIntervals());
            $t1 = microtime(true);

            nphp_frame_end();
            $t2 = microtime(true);

            // Same as renderToElement().
            foreach (self::$nativeExtensions as $extension) {
                $extension->endFrame($this);
            }

            NativeRouter::debugLog(sprintf(
                'PERF streamView(%s) blade=%.1fms frame_end=%.1fms total=%.1fms',
                $name, ($t1 - $t0) * 1000, ($t2 - $t1) * 1000, ($t2 - $t0) * 1000
            ));
        } finally {
            NativeElementCollector::setStreaming(false);
        }
    }

    private function getPublicProperties(): array
    {
        $props = [];

        foreach (self::publicPropertiesOf(static::class) as $name => $prop) {
            $props[$name] = $this->{$name};
        }

        return $props;
    }

    /**
     * A component class's public instance properties, reflected once per class.
     * They're read on every render (view data and, for a #[Memo] child, its
     * fingerprint), once per child in a list.
     *
     * @param  class-string<NativeComponent>  $class
     * @return array<string, \ReflectionProperty>
     */
    private static function publicPropertiesOf(string $class): array
    {
        if (isset(self::$nativePublicProperties[$class])) {
            return self::$nativePublicProperties[$class];
        }

        $props = [];
        foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
            if (! $prop->isStatic()) {
                $props[$prop->getName()] = $prop;
            }
        }

        return self::$nativePublicProperties[$class] = $props;
    }

    // ── Computed properties (#[Computed]) ────────────

    /**
     * Lazily reflect #[Computed] methods into a name → metadata map.
     * The method name IS the property name (Livewire-style): a method
     * `revenue()` is read as `$this->revenue`.
     */
    private function computedMeta(): array
    {
        if ($this->computedMeta !== null) {
            return $this->computedMeta;
        }

        $meta = [];
        $reflect = new \ReflectionClass($this);

        foreach ($reflect->getMethods() as $method) {
            $attrs = $method->getAttributes(Computed::class);
            if ($attrs) {
                $name = $method->getName();
                $meta[$name] = [
                    'method' => $name,
                    'persist' => $attrs[0]->newInstance()->persist,
                ];
            }
        }

        return $this->computedMeta = $meta;
    }

    /**
     * Drop memoized computed values at the start of a frame, keeping any
     * declared `persist: true`. Called once per render-loop iteration.
     */
    private function resetComputedCache(): void
    {
        if (empty($this->computedCache)) {
            return;
        }

        $meta = $this->computedMeta();
        foreach (array_keys($this->computedCache) as $name) {
            if (! ($meta[$name]['persist'] ?? false)) {
                unset($this->computedCache[$name]);
            }
        }
    }

    /** Resolve `$this->foo` to a #[Computed] method (memoized per frame). */
    public function __get($name)
    {
        $meta = $this->computedMeta();

        if (isset($meta[$name])) {
            if (! array_key_exists($name, $this->computedCache)) {
                $this->computedCache[$name] = $this->{$meta[$name]['method']}();
            }

            return $this->computedCache[$name];
        }

        trigger_error(
            'Undefined property: '.static::class.'::$'.$name,
            E_USER_WARNING
        );

        return null;
    }

    /** So `isset($this->foo)` / Blade null-coalescing see computed props. */
    public function __isset($name): bool
    {
        return isset($this->computedMeta()[$name]);
    }

    /** `unset($this->foo)` busts a computed value (incl. persisted ones). */
    public function __unset($name): void
    {
        unset($this->computedCache[$name]);
    }

    // ── Polling (#[Poll]) ────────────────────────────

    /**
     * Lazily reflect #[Poll] attributes (class- and method-level) into a
     * list of due-tracked timers. Class-level polls have a null method
     * (re-render only); method-level polls invoke the method then re-render.
     */
    private function pollDefinitions(): array
    {
        if ($this->pollDefinitions !== null) {
            return $this->pollDefinitions;
        }

        $defs = [];
        $now = microtime(true) * 1000;
        $reflect = new \ReflectionClass($this);

        foreach ($reflect->getAttributes(Poll::class) as $attr) {
            $ms = $attr->newInstance()->ms;
            $defs[] = ['method' => null, 'ms' => $ms, 'next' => $now + $ms];
        }

        foreach ($reflect->getMethods() as $method) {
            foreach ($method->getAttributes(Poll::class) as $attr) {
                $ms = $attr->newInstance()->ms;
                $defs[] = ['method' => $method->getName(), 'ms' => $ms, 'next' => $now + $ms];
            }
        }

        return $this->pollDefinitions = $defs;
    }

    /**
     * Reconcile the Blade `native:poll` timers with the intervals declared
     * in the template this frame. New intervals get a fresh deadline;
     * intervals no longer present are dropped. Existing deadlines are left
     * intact so re-rendering (poll or user event) doesn't reset the clock.
     */
    private function syncBladePolls(array $intervals): void
    {
        $now = microtime(true) * 1000;

        foreach ($intervals as $ms) {
            if ($ms > 0 && ! isset($this->bladePollDeadlines[$ms])) {
                $this->bladePollDeadlines[$ms] = $now + $ms;
            }
        }

        foreach (array_keys($this->bladePollDeadlines) as $ms) {
            if (! in_array($ms, $intervals, true)) {
                unset($this->bladePollDeadlines[$ms]);
            }
        }
    }

    /**
     * Timeout (ms) to pass to `nativephp_element_wait_event`. Returns -1
     * (block indefinitely) when there are no polls (class #[Poll] or Blade
     * native:poll); otherwise the time until the soonest-due timer,
     * floored at 1ms.
     *
     * One exception comes first. While the error screen is up, runDuePolls()
     * is deliberately skipped (see the runloop) so a throwing callback cannot
     * repaint the overlay on every tick. Nothing then advances the poll
     * deadlines, so they all sit permanently in the past — and the floor below
     * hands back 1ms, forever. On any screen with a poll that was ~1000
     * wake-ups a second, for as long as the overlay showed, to do nothing at
     * all. Block instead: everything the overlay needs — its own controls, hot
     * reload, shutdown — arrives as an event, which is already how a screen
     * with no polls at all behaves.
     */
    private function nextEventTimeout(): int
    {
        // Prime the timers before the early exit: a screen whose mount() or
        // first render failed enters the loop with nativeHasError already set,
        // and returning without priming would stamp the deadlines only once the
        // user dismisses the overlay — so a #[Poll(30000)] that IS that
        // screen's refresh would idle another 30s after recovery.
        $definitions = $this->pollDefinitions();

        if ($this->nativeHasError) {
            return -1;
        }

        $polls = $this->nextPollTimeout($definitions);
        $wake = $this->nextExtensionWake();

        if ($wake === null) {
            return $polls;
        }

        return $polls === -1 ? $wake : min($polls, $wake);
    }

    /** The #[Poll] and native:poll part of nextEventTimeout(). */
    private function nextPollTimeout(array $definitions): int
    {
        $deadlines = array_map(fn ($def) => $def['next'], $definitions);
        foreach ($this->bladePollDeadlines as $next) {
            $deadlines[] = $next;
        }

        if (empty($deadlines)) {
            return -1;
        }

        $soonest = min($deadlines);
        $now = microtime(true) * 1000;

        // Already due: run it now rather than sleeping first. The 1ms floor was
        // applied even to a deadline that had already passed — so a screen whose
        // frame costs 5ms and asked for a 1ms poll, already 4ms behind before it
        // starts, got another millisecond of sleep in front of the work it was
        // late for. Only screens polling faster than they can render were ever
        // affected; a 1-second poll on a 4ms frame is never late.
        //
        // This cannot spin without doing work: every pass renders and publishes,
        // and runDuePolls() advances both the #[Poll] deadlines and the Blade
        // native:poll ones past `now` on the same pass, using this same
        // comparison — so a deadline reported due here is one that pass services.
        if ($soonest <= $now) {
            return 0;
        }

        return max(1, (int) ceil($soonest - $now));
    }

    /**
     * The soonest turn a runloop extension asked for, in milliseconds, or
     * null when none is waiting on anything. 0 means repaint now.
     */
    private function nextExtensionWake(): ?int
    {
        if (self::$nativeExtensions === []) {
            return null;
        }

        $tree = iterator_to_array($this->componentTree(), false);
        $soonest = null;

        foreach (self::$nativeExtensions as $extension) {
            $wake = $extension->nextWake($tree);

            if ($wake !== null) {
                $soonest = $soonest === null ? $wake : min($soonest, $wake);
            }
        }

        return $soonest === null ? null : max(0, $soonest);
    }

    /**
     * Give each runloop extension its turn (RunloopExtension::tick()), at
     * the top of each turn of the loop. What one throws shows the error
     * screen, as any interaction does, and an extension that ends the loop
     * (by navigating, say) stops the rest from ticking. Returns whether
     * any of them asked for a new frame.
     */
    private function tickExtensions(): bool
    {
        if (self::$nativeExtensions === []) {
            return false;
        }

        $repaint = false;

        $this->runGuardedInteraction('RunloopExtension::tick()', function () use (&$repaint) {
            $tree = iterator_to_array($this->componentTree(), false);

            foreach (self::$nativeExtensions as $extension) {
                if (! $this->nativeRunning) {
                    break;
                }

                $repaint = $extension->tick($tree) || $repaint;
            }

            $this->flushDispatchedEvents();
        });

        if ($repaint) {
            $this->askForFrame();
        }

        return $repaint;
    }

    /**
     * Fire any polls whose interval has elapsed, then reschedule them.
     * Called on an idle tick (wait_event returned null) before the loop
     * re-renders. Blade native:poll timers carry no callback — they just
     * trigger the re-render. Rescheduling off `$now` (not the prior
     * deadline) avoids catch-up storms after a long-blocked frame.
     */
    private function runDuePolls(): void
    {
        $now = microtime(true) * 1000;

        if (! empty($this->pollDefinitions)) {
            foreach ($this->pollDefinitions as $i => $def) {
                if ($now < $def['next']) {
                    continue;
                }

                // Reschedule before user code runs so a failing callback is
                // contained by the error screen without becoming a hot-loop.
                $this->pollDefinitions[$i]['next'] = $now + $def['ms'];

                if ($def['method'] !== null && method_exists($this, $def['method'])) {
                    $this->runAction($def['method'], [], ActionSource::Poll);
                } elseif ($def['method'] === null) {
                    // A poll on the class runs no handler, and is only
                    // there to draw the screen again. It asks for a
                    // frame, which a renderless poll might skip.
                    $this->askForFrame();
                }
            }
        }

        foreach ($this->bladePollDeadlines as $ms => $next) {
            if ($now >= $next) {
                $this->bladePollDeadlines[$ms] = $now + $ms;
                $this->askForFrame();
            }
        }

        $this->flushDispatchedEvents();
    }

    /** Keep callback failures inside the component's error-screen lifecycle. */
    private function runGuardedInteraction(string $operation, callable $interaction): void
    {
        try {
            $interaction();
        } catch (NativeDumpException $e) {
            $this->renderDumpScreen($e);
        } catch (\Throwable $e) {
            NativeRouter::debugLog($operation.' FAILED in '.static::class.': '.$e->getMessage());
            $this->renderErrorScreen($e);
        }
    }

    // ── Lazy placeholder (#[Lazy]) ───────────────────

    /** Whether this component class is marked #[Lazy]. */
    private function isLazy(): bool
    {
        if ($this->lazy !== null) {
            return $this->lazy;
        }

        return $this->lazy = ! empty((new \ReflectionClass($this))->getAttributes(Lazy::class));
    }

    /**
     * The frame shown while a #[Lazy] component's mount() runs. Override
     * to provide a skeleton; the default is a centered activity indicator
     * wrapped in the screen's layout chrome.
     */
    protected function placeholder(): Element|View
    {
        return $this->wrapWithChrome(
            Column::make(ActivityIndicator::make())->fill()->center()
        );
    }

    /**
     * Publish the placeholder for a #[Lazy] component. Called by the
     * router (and standalone run()) right before mount(), so the screen
     * paints instantly while the heavy mount work proceeds. No-op for
     * non-lazy components, and runs at most once per instance.
     */
    public function publishPlaceholder(): void
    {
        if (! $this->isLazy() || $this->placeholderPublished) {
            return;
        }

        $this->placeholderPublished = true;
        $this->nativeCallbacks ??= new CallbackRegistry;
        $this->nativeCallbacks->reset();

        try {
            $result = $this->placeholder();
            $element = $result instanceof View
                ? $this->fromView($result)
                : $result;
            $this->publishedFrame = null;
            nativephp_element_publish($this->memoizedToArray($element));
        } catch (\Throwable $e) {
            NativeRouter::debugLog('placeholder() FAILED in '.static::class.': '.$e->getMessage());
        }
    }

    /**
     * Scan this component's methods for #[OnNative] attributes
     * and build the event name → listeners map.
     */
    private function registerNativeEventListeners(): void
    {
        // Each scan starts from an empty map, so that a screen which
        // is scanned twice still lists every listener only once.
        $this->nativeEventListeners = [];

        $reflect = new \ReflectionClass($this);

        foreach ($reflect->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            // `On` is the Livewire-free attribute; `OnNative` is kept for
            // backward compatibility. IS_INSTANCEOF autoloads the filter
            // class itself, and OnNative extends Livewire's BaseOn — so the
            // legacy scan must be skipped entirely when Livewire isn't
            // installed or every component fatals with "BaseOn not found".
            // IS_INSTANCEOF so plugin attributes that extend On (e.g. the vibe
            // plugin's #[OnEcho]) are discovered, not just literal #[On].
            $attributes = [
                ...$method->getAttributes(On::class, \ReflectionAttribute::IS_INSTANCEOF),
                ...(class_exists(BaseOn::class)
                    ? $method->getAttributes(OnNative::class, \ReflectionAttribute::IS_INSTANCEOF)
                    : []),
            ];

            foreach ($attributes as $attribute) {
                $instance = $attribute->newInstance();

                // Two filters on one method are two listeners, and the dispatch
                // runs their method once. Without a filter, as on the legacy
                // attribute, the listener gets an empty one and hears all.
                $this->nativeEventListeners[$instance->event][] = [
                    'method' => $method->getName(),
                    'when' => $instance->when ?? [],
                ];
            }
        }
    }

    /**
     * Persistent closure listeners registered via the fluent ->on('Event', fn)
     * API (e.g. Vibe::subscribe($ch)->on('Msg', fn ($e) => ...)). Keyed by event
     * name; fired every time the event arrives, then cleared on unmount.
     *
     * @var array<string, array<int, \Closure>>
     */
    protected array $nativeEventClosures = [];

    /**
     * Register a persistent closure listener for a native event by name. The
     * closure fires (rebound to this component) every time the event arrives.
     * This is the generic primitive behind fluent APIs like Vibe's ->on().
     */
    public function registerNativeEventListener(string $event, \Closure $callback): void
    {
        $this->nativeEventClosures[$event][] = $callback;
    }

    /**
     * Cleanup hooks run when this component unmounts (navigates away). Plugins
     * like vibe register one to unsubscribe from channels / presence rooms so a
     * screen exit also leaves the room.
     *
     * @var array<int, \Closure>
     */
    protected array $cleanupCallbacks = [];

    public function registerCleanup(\Closure $callback): void
    {
        $this->cleanupCallbacks[] = $callback;
    }

    /**
     * Can this app render the target of a deep link?
     *
     * True for a Route::native screen, and also for a plain Laravel route —
     * those legitimately exit to the WebView and render there, which is how
     * WebView and hybrid apps have always handled deep links. Only a URI that
     * matches neither is a guaranteed 404.
     */
    protected static function routableDeepLink(string $uri): bool
    {
        if (NativeRouter::isNativeRoute($uri)) {
            return true;
        }

        // Deliberately not RouteCollection::match() — that binds the request to
        // the matched Route object the collection holds, mutating shared state
        // from what is only meant to be a question.
        $request = Request::create($uri, 'GET');

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true) && $route->matches($request)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Leave the user where they are rather than open a link nothing can show,
     * and say so in the log, which is the only place a dropped link shows up.
     * Only the path goes in the log: a query can carry a token.
     */
    protected static function dropUnroutedDeepLink(string $uri): void
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);

        NativeRouter::debugLog("DEEPLINK: no route for $uri — staying on the current screen");

        try {
            Log::warning('NativePHP ignored a deep link that no route matches.', ['path' => $path === '' ? '/' : $path]);
        } catch (\Throwable) {
            // A failing log channel must not cost the user the screen they're on.
        }
    }

    /**
     * Give a deep link back to the browser.
     *
     * Android goes through the core System.OpenInBrowser. A plain
     * Browser::open() there resolves the app's own verified App Link straight
     * back to the app, which delivers the link here again, in a loop that never
     * reaches the browser. iOS sends an app's own universal link to Safari when
     * the app opens it, so there the browser plugin's open() is enough. Android
     * projects installed before System.OpenInBrowser existed take that path
     * too, and keep the old behaviour until the native project is reinstalled.
     */
    protected static function openDeepLinkInBrowser(string $url): bool
    {
        if (function_exists('nativephp_call')) {
            $result = nativephp_call('System.OpenInBrowser', json_encode(['url' => $url]));

            // Null means the platform doesn't have it, not that it failed.
            if ($result !== null) {
                return (json_decode($result, true)['success'] ?? false) === true;
            }
        }

        // A no-op when the app doesn't ship the browser plugin.
        return (new Browser)->open($url);
    }

    /**
     * Handle a native event (type 20) by looking up #[OnNative] listeners.
     */
    protected function dispatchNativeEvent(array $event): void
    {
        $eventName = $event['event'] ?? '';
        $payload = $event['payload'] ?? [];
        $this->nativeEventUnheard = false;

        // Deep link / universal link arriving while the app is already running.
        // The native shell (DeepLinkRouter) posts this to wake the blocked event
        // loop — a warm php:// load can't route because this loop owns the PHP
        // thread. Turn it into a NAVIGATE intent and exit; NativeRouter resolves
        // the URI (with route params) and pushes the target screen, exactly like
        // an in-app @tap navigate.
        if ($eventName === '__deeplink') {
            $this->noteNativeEvent(answered: false);

            $uri = is_array($payload) ? ($payload['uri'] ?? null) : null;
            $url = is_array($payload) ? ($payload['url'] ?? null) : null;

            if (is_string($uri) && $uri !== '') {
                // A link the app has no route for. Navigating would tear the
                // native UI down and hand the path to the WebView, which serves
                // a local 404 — a dead end the user can't back out of. A verified
                // app link belongs to the site we took it from, so give it back
                // to the browser. Anything else (a custom scheme, a tapped push
                // notification, an app link the browser won't take) is dropped,
                // and the user stays on the screen they were on.
                if (! static::routableDeepLink($uri)) {
                    if (is_string($url) && $url !== '') {
                        NativeRouter::debugLog("DEEPLINK: no route for $uri — opening $url in the browser");

                        if (static::openDeepLinkInBrowser($url)) {
                            return;
                        }

                        NativeRouter::debugLog('DEEPLINK: browser handoff unavailable');
                    }

                    static::dropUnroutedDeepLink($uri);

                    return;
                }

                NativeRouter::debugLog("DEEPLINK: navigating to $uri");
                $this->nativeNavigationIntent = new NavigationIntent(NavigationIntent::NAVIGATE, $uri);
                $this->stop();
            }

            return;
        }

        // A motion with a `finished` callback has ended (SharedValue).
        if ($eventName === SharedValue::FINISHED_EVENT) {
            $this->nativeEventUnheard = ! $this->runMotionFinished($payload);

            return;
        }

        // Something a SharedValue's onChange() watches has changed.
        if ($eventName === SharedValue::CHANGED_EVENT) {
            $this->nativeEventUnheard = ! $this->runValueChanged($payload);

            return;
        }

        // A runloop extension may claim the event as its own plumbing (an
        // answer to a request it made while the loop blocked, say). A
        // claimed event reaches no listener, and the re-render at the top
        // of the loop paints whatever the extension changed.
        foreach (self::$nativeExtensions as $extension) {
            if ($extension->handleNativeEvent($eventName, $payload)) {
                $this->noteNativeEvent(answered: false);

                return;
            }
        }

        // An event marked BroadcastsGlobally that another lane has fired. This
        // frame carries it, serialized and signed with the key of the app.
        // It is fired here as if this lane had fired it to begin with.
        if ($eventName === GlobalEventTransport::EVENT_NAME) {
            $this->fireEventOfAnotherLane($payload);
            $this->noteNativeEvent(answered: false);

            return;
        }

        // Async task completion (AsyncTask::dispatch()->finished()/failed()).
        // Handled before the generic callback path because it carries its own
        // screen-scoping and shared-alias delivery policy.
        $asyncClass = str_starts_with($eventName, 'native:') ? substr($eventName, 7) : $eventName;
        if ($asyncClass === AsyncTaskFinished::class || $asyncClass === AsyncTaskFailed::class) {
            $this->handleAsyncCompletion($asyncClass, is_array($payload) ? $payload : []);
            $this->noteNativeEvent(answered: false);

            return;
        }

        // Fire any fluent callback registered for this event
        // (e.g. Camera::getPhoto()->photoTaken(...)). Independent of #[On] — it must
        // run even when the component declares no listener for this event.
        //
        // Screen-level only: NativeCallbacks is a global registry keyed by
        // id + event class with no record of the component that registered the
        // callback, so firing it per component would run a one-shot callback
        // once per component in the tree.
        $callbackFired = $this->fireNativeCallback($eventName, is_array($payload) ? $payload : []);

        // System-level events tagged BroadcastsGlobally are ALSO pushed through
        // Laravel's dispatcher so listeners anywhere in the app react — not just
        // component #[On] handlers. Runs once per event, before component
        // delivery, so it fires even when no component declares a listener.
        $laravelHeard = $this->dispatchGloballyIfMarked($eventName, is_array($payload) ? $payload : []);

        // Deliver to this screen AND every nested child component, so an #[On]
        // listener works wherever it's declared — a child that owns a piece of
        // state (a Logo tracking the system appearance) reacts without the
        // screen having to relay the event down to it.
        [$listening, $closuresRan, $methodsRan] = $this->deliverNativeEventToTree($eventName, $payload);

        // A component listens for this event, yet none of its filters matched
        // and no callback, closure or Laravel listener ran for it. Nothing
        // here changed, so the loops keep the frame that is on screen.
        // A component event that still waits to be delivered by the
        // flush after this one is a change, and needs its frame.
        $this->nativeEventUnheard = $listening
            && ! $methodsRan && ! $callbackFired && ! $closuresRan && ! $laravelHeard
            && $this->nativePendingComponentEvents === [];

        $this->noteNativeEvent(answered: ! $laravelHeard && ($methodsRan || $callbackFired || $closuresRan));
    }

    /**
     * Note in the turn what a native event needs, once all that heard it ran.
     * One that went unheard keeps the frame, as a renderless handler does.
     * Any other event asks for a frame unless its handlers answered it.
     *
     * The handlers of the screen answer for an event, as each notes what
     * it needs. A host, an extension or a Laravel listener that heard
     * it may change what the screen shows, as may an event itself.
     */
    private function noteNativeEvent(bool $answered): void
    {
        if ($this->nativeEventUnheard) {
            $this->noteRenderless();
        } elseif (! $answered) {
            $this->askForFrame();
        }
    }

    /**
     * Run every component's listeners for a native event, this screen first
     * and then its children, depth first. Each component runs its fluent
     * ->on('Event', fn) closures, then its #[On] listeners. Every listening
     * component receives it; there is no stopPropagation, matching how
     * emit() reaches every listening ancestor.
     *
     * The tree is snapshotted because a handler may mount or unmount children
     * mid-walk; this event still reaches the tree as it stood on arrival.
     *
     * @return array{bool, bool, bool} whether any component listens, whether
     *                                 a closure ran, and whether a listener ran
     */
    private function deliverNativeEventToTree(string $eventName, mixed $payload): array
    {
        $listening = $closuresRan = $methodsRan = false;

        foreach (iterator_to_array($this->componentTree(), false) as $component) {
            $listening = $listening || $component->nativeListenersFor($eventName) !== [];

            // Fluent closure listeners registered via ->on('Event', fn) — persistent
            // and keyed by event name, so they fire every time the event arrives
            // (unlike the one-shot camera callbacks above). The payload is exposed as
            // a plain object so handlers can read $event->someField.
            $closuresRan = $component->runNativeEventClosures($eventName, $payload) || $closuresRan;
            $methodsRan = $component->runNativeEventListeners($eventName, $payload) || $methodsRan;
        }

        return [$listening, $closuresRan, $methodsRan];
    }

    /**
     * Fire the event that another lane sent to this one, which the
     * payload of its frame carries. Laravel's listeners run in
     * here, and the screen hears it on its next loop turn.
     */
    private function fireEventOfAnotherLane(mixed $payload): void
    {
        $event = GlobalEventTransport::receive($payload);
        $laravelHeard = $event !== null && $this->fireThroughLaravel($event);

        // The arrival changed nothing on the screen, so the loops keep the
        // frame. A handler that runs for the event on the next turn gets
        // its frame there. A Laravel listener that ran for the event
        // is a change and needs a frame, and so does a component
        // event that still waits for the flush after this one.
        $this->nativeEventUnheard = ! $laravelHeard && $this->nativePendingComponentEvents === [];
    }

    /**
     * Fire an event through Laravel's event(), and answer whether a listener
     * was registered for it there. Such a listener may have changed what
     * a render reads, as this package's own do for the theme, so the
     * frame that is on screen is drawn again once it has run.
     */
    private function fireThroughLaravel(object $event): bool
    {
        // Asked before the event is fired, as a listener may take itself off.
        $heard = GlobalEventDispatcher::laravelListensFor($event);

        event($event);

        return $heard;
    }

    /**
     * Run the ->on() closures that this screen holds for an event name.
     * Each is bound to the screen and gets the payload as an object.
     * Answers whether the screen had a closure for the event.
     */
    private function runNativeEventClosures(string $eventName, mixed $payload): bool
    {
        $closures = $this->nativeEventClosures[$eventName]
            ?? $this->nativeEventClosures['native:'.$eventName]
            ?? [];

        if ($closures !== []) {
            $eventObject = is_array($payload) ? (object) $payload : $payload;
            foreach ($closures as $closure) {
                $bound = ($closure instanceof \Closure && ! (new \ReflectionFunction($closure))->isStatic())
                    ? \Closure::bind($closure, $this, static::class)
                    : $closure;
                $this->__runHandler(fn () => $bound($eventObject));
            }
        }

        return $closures !== [];
    }

    /**
     * Run the #[On] listeners of this screen whose filter a payload passes.
     * Answers whether any method ran. None ran when no filter matched,
     * and none when the screen declares no listener for the event.
     */
    private function runNativeEventListeners(string $eventName, mixed $payload): bool
    {
        $methods = $this->matchingListenerMethods($this->nativeListenersFor($eventName), $payload);

        foreach ($methods as $method) {
            $this->invokeNativeEventListener($method, $payload);
        }

        return $methods !== [];
    }

    /**
     * The #[On] listeners that this screen declares for an event name.
     * The attribute stores a name with the `native:` prefix, so the
     * name is looked up as it came in, and then with the prefix.
     *
     * @return list<array{method: string, when: array<array-key, mixed>}>
     */
    private function nativeListenersFor(string $eventName): array
    {
        return $this->nativeEventListeners[$eventName]
            ?? $this->nativeEventListeners['native:'.$eventName]
            ?? [];
    }

    /**
     * @internal Put an event that PHP fired with event() in this screen's inbox.
     *           The loop of the screen delivers it on its next turn, so that
     *           no handler runs inside event() and a burst is one render.
     */
    public function receiveGlobalEvent(object $event): void
    {
        $this->nativeEventInbox[] = $event;

        if ($this->nativeEventInboxWatcher !== null) {
            ($this->nativeEventInboxWatcher)();
        }
    }

    /**
     * Deliver the events that wait in the inbox, and answer whether any
     * closure or listener ran for them. A failing handler shows the
     * overlay of a failing native event, and the rest still follow.
     * The harness passes false, so that its tests see the failure.
     */
    private function deliverGlobalEvents(bool $guarded = true): bool
    {
        $events = $this->nativeEventInbox;
        $this->nativeEventInbox = [];
        $heard = false;

        foreach ($events as $event) {
            // A handler that navigated has ended the loop, and what is
            // left of this turn is dropped with the rest of the inbox.
            if (! $this->nativeRunning) {
                break;
            }

            $deliver = function () use ($event, &$heard) {
                $heard = $this->hearGlobalEvent($event) || $heard;
                $this->flushDispatchedEvents();
            };

            $guarded ? $this->runGuardedInteraction('deliverGlobalEvents()', $deliver) : $deliver();
        }

        return $heard;
    }

    /**
     * Run this screen's ->on() closures and #[On] listeners for one event
     * object. Its public properties are the payload, and a backed enum
     * among them is given as its backing value, as a device sends it.
     *
     * Screen only: unlike a device event, an event that PHP fired does
     * not reach the nested components of the screen.
     */
    private function hearGlobalEvent(object $event): bool
    {
        $payload = array_map(
            fn (mixed $value) => $value instanceof \BackedEnum ? $value->value : $value,
            get_object_vars($event),
        );

        $closuresRan = $this->runNativeEventClosures($event::class, $payload);
        $methodsRan = $this->runNativeEventListeners($event::class, $payload);

        return $closuresRan || $methodsRan;
    }

    /**
     * Pick the methods to run for one event out of its #[On] listeners.
     * A listener is used when its `when` filter matches the payload,
     * and its method is picked once, also when two filters match.
     *
     * @param  list<array{method: string, when: array<array-key, mixed>}>  $listeners
     * @return list<string>
     */
    private function matchingListenerMethods(array $listeners, mixed $payload): array
    {
        $methods = [];

        foreach ($listeners as ['method' => $method, 'when' => $when]) {
            if (! in_array($method, $methods, true) && $this->listenerFilterMatches($when, $payload)) {
                $methods[] = $method;
            }
        }

        return $methods;
    }

    /**
     * Tell whether a payload passes the `when` filter of an #[On] listener.
     * Every key of the filter has to be in the payload and has to hold
     * its value. An empty filter lets all payloads pass, of any type.
     */
    private function listenerFilterMatches(array $when, mixed $payload): bool
    {
        if ($when === []) {
            return true;
        }

        if (! is_array($payload)) {
            return false;
        }

        foreach ($when as $key => $expected) {
            if (! $this->payloadHolds($payload, (string) $key, $expected)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tell whether a payload holds the expected value under a filter key.
     * A key that the payload has as it is written wins. Otherwise, its
     * dots lead into nested arrays and into the values of objects.
     */
    private function payloadHolds(array $payload, string $key, mixed $expected): bool
    {
        $segments = array_key_exists($key, $payload) ? [$key] : explode('.', $key);
        $actual = $payload;

        foreach ($segments as $segment) {
            $public = is_object($actual) ? get_mangled_object_vars($actual) : $actual;

            // An object without that public property is asked for an item,
            // and then for a magic property. That is how a collection
            // and a model hold values, and a null reads as missing.
            if (is_array($public) && array_key_exists($segment, $public)) {
                $actual = $public[$segment];
            } elseif ($actual instanceof \ArrayAccess && isset($actual[$segment])) {
                $actual = $actual[$segment];
            } elseif (is_object($actual) && isset($actual->{$segment})) {
                $actual = $actual->{$segment};
            } else {
                return false;
            }
        }

        // A backed enum on either side stands for its own backing value,
        // and a pure enum only matches its own case. This runs before
        // a type hint of the handler has coerced the payload.
        $actual = $actual instanceof \BackedEnum ? $actual->value : $actual;
        $expected = $expected instanceof \BackedEnum ? $expected->value : $expected;

        // Two numbers match when they are equal as numbers, as JSON has
        // one number type: a device sends a whole float as an int,
        // and an event that PHP fired holds the float itself.
        if ((is_int($actual) || is_float($actual)) && (is_int($expected) || is_float($expected))) {
            return $actual == $expected;
        }

        // Every other pair is compared strictly: 1 is not '1', nor true.
        return $actual === $expected;
    }

    /**
     * Invoke one #[On] listener method with a native event payload.
     * An array payload is bound to the parameters by their name,
     * and any other payload is passed as the single argument.
     */
    private function invokeNativeEventListener(string $method, mixed $payload): void
    {
        if (! method_exists($this, $method)) {
            return;
        }

        if (is_array($payload)) {
            $parameters = [];
            foreach ((new \ReflectionMethod($this, $method))->getParameters() as $parameter) {
                if (array_key_exists($parameter->getName(), $payload)) {
                    $parameters[$parameter->getName()] = $this->coerceNativePayloadValue(
                        $parameter,
                        $payload[$parameter->getName()],
                    );
                }
            }

            $this->runAction($method, $parameters, ActionSource::NativeEvent);

            return;
        }

        $this->runAction($method, [$payload], ActionSource::NativeEvent);
    }

    private function coerceNativePayloadValue(\ReflectionParameter $parameter, mixed $value): mixed
    {
        $type = $parameter->getType();

        if (! $type instanceof \ReflectionNamedType || ! $type->isBuiltin()) {
            return $value;
        }

        // A null stays a null for a parameter that allows one. An event
        // that PHP fired holds a null for a property it left empty,
        // and its listener has to tell such a null from a zero.
        if ($value === null && $type->allowsNull()) {
            return null;
        }

        return match ($type->getName()) {
            'int' => (int) $value,
            'float' => (float) $value,
            'string' => (string) $value,
            'bool' => (bool) $value,
            default => $value,
        };
    }

    /**
     * If the event class implements BroadcastsGlobally, rebuild it from the
     * payload and dispatch it through Laravel's event() so app-wide listeners
     * (Event::listen / subscribers) react — in addition to component #[On].
     * Answers whether a Laravel listener ran for it, which asks for a frame.
     */
    private function dispatchGloballyIfMarked(string $eventName, array $payload): bool
    {
        $class = str_starts_with($eventName, 'native:') ? substr($eventName, 7) : $eventName;

        if (! class_exists($class)
            || ! is_subclass_of($class, BroadcastsGlobally::class)) {
            return false;
        }

        $instance = $this->buildEventInstance($class, $payload);
        if ($instance === null) {
            return false;
        }

        // The screen hears this event right here, on its way in. The
        // mark keeps the dispatcher from handing the same object
        // to the screen a second time when event() runs it.
        GlobalEventDispatcher::markFromNative($instance);

        return $this->fireThroughLaravel($instance);
    }

    /**
     * Reconstruct an event object from a native payload, binding payload keys
     * to constructor parameters by name (with the same scalar coercion the
     * #[On] method path uses). Returns null if a required param is missing or
     * construction throws.
     */
    private function buildEventInstance(string $class, array $payload): ?object
    {
        try {
            $ctor = (new \ReflectionClass($class))->getConstructor();
            if ($ctor === null) {
                return new $class;
            }

            $args = [];
            foreach ($ctor->getParameters() as $param) {
                $name = $param->getName();
                if (array_key_exists($name, $payload)) {
                    $value = $this->coercePayloadValue($payload[$name], $param->getType());
                    $args[$name] = $value;
                } elseif ($param->isDefaultValueAvailable()) {
                    $args[$name] = $param->getDefaultValue();
                } elseif (! $param->allowsNull()) {
                    return null; // required param with no payload value
                }
            }

            return new $class(...$args);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Coerce a native payload value to a constructor / #[On] parameter type.
     * Scalars match the builtin hint; backed enums are hydrated via tryFrom
     * so handlers can type-hint ThermalState (etc.) instead of raw strings.
     */
    private function coercePayloadValue(mixed $value, ?\ReflectionType $type): mixed
    {
        if (! $type instanceof \ReflectionNamedType) {
            return $value;
        }

        if ($type->isBuiltin()) {
            // A null stays a null for a parameter that allows one, so that
            // a listener can tell it from a zero or an empty string. A
            // parameter that allows none still has the null cast.
            if ($value === null && $type->allowsNull()) {
                return null;
            }

            return match ($type->getName()) {
                'int' => (int) $value,
                'float' => (float) $value,
                'string' => (string) $value,
                'bool' => (bool) $value,
                default => $value,
            };
        }

        $typeName = $type->getName();
        if ((is_string($value) || is_int($value)) && is_subclass_of($typeName, \BackedEnum::class)) {
            return $typeName::tryFrom($value) ?? $value;
        }

        return $value;
    }

    /**
     * Resolve and invoke a fluent callback (then()/catch()) correlated by the
     * event's `id`. Fires once, then drops the registration. Runs in the active
     * component's event loop, so the component re-renders afterward. Returns
     * whether a callback fired.
     */
    private function fireNativeCallback(string $eventName, array $payload): bool
    {
        $id = $payload['id'] ?? null;

        // The incoming name is the raw event FQCN (the #[On] map adds the
        // native: prefix); normalise just in case it arrives prefixed.
        $eventClass = str_starts_with($eventName, 'native:')
            ? substr($eventName, 7)
            : $eventName;

        if (! class_exists($eventClass)) {
            return false;
        }

        // Exact correlation by id (camera). Only when no id came back (some
        // native paths drop it across a lifecycle bounce, e.g. the gallery
        // picker) fall back to the single in-flight callback for this event
        // class. An id that matches nothing belongs to an operation that
        // registered no callback; handing it another operation's callback would
        // run that callback with the wrong result and leave its own unanswered.
        $callback = ($id !== null) ? NativeCallbacks::resolve($id, $eventClass) : null;

        if ($callback === null && blank($id)) {
            [$id, $callback] = NativeCallbacks::resolveByEvent($eventClass) ?? [null, null];
        }

        if ($callback === null) {
            return false;
        }

        if (is_string($callback) && class_exists($callback)) {
            $callback = app($callback);
        }

        // Bind the closure to this live component so then()/catch() can use
        // $this (e.g. $this->images[] = ...). Static closures can't be bound, so
        // they keep running without $this.
        if ($callback instanceof \Closure && ! (new \ReflectionFunction($callback))->isStatic()) {
            $callback = \Closure::bind($callback, $this, static::class);
        }

        try {
            $this->__runHandler(fn () => call_user_func($callback, $this->makeEventInstance($eventClass, $payload)));
        } finally {
            // One outcome per capture — drop success/cancel/denied siblings too.
            NativeCallbacks::forget($id, $eventClass);
        }

        return true;
    }

    /**
     * Handle an async task completion (finished or failed).
     *
     * Delivery policy:
     *   - shared('alias')  → re-dispatch as the named event so any active
     *     component's #[On('alias')] / ->on('alias') handles it, no matter which
     *     screen is showing. No origin-screen check.
     *   - otherwise (scoped) → DROP if the screen that dispatched the task is no
     *     longer topmost (firing a component-bound callback against the wrong
     *     live component is a footgun). Else run the finished()/failed() callback
     *     with the raw result / an AsyncTaskException: against the child
     *     component that wrote it while that child is still mounted, otherwise
     *     rebound to this live component.
     */
    private function handleAsyncCompletion(string $eventClass, array $payload): void
    {
        $id = $payload['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return;
        }

        $failed = $eventClass === AsyncTaskFailed::class;
        $scope = AsyncTaskRegistry::scope($id);

        // A task fails before it has run when its watchdog fires while it still
        // waits for a free background context, as every one can be when a server
        // takes requests and never answers them. Without its payload it does
        // nothing once a context frees up, rather than doing work the screen
        // has already been told failed, such as sending a write it handed back
        // to be sent again. A task that ran has read its payload already.
        if ($failed) {
            AsyncTaskTransport::forgetPayload($id);
        }

        // Shared: deliver as a named event to whatever component is active.
        if ($scope !== null && $scope['shared'] !== null) {
            $status = $failed ? 'failed' : 'finished';
            $this->dispatchNativeEvent([
                'event' => $scope['shared'],
                'payload' => $payload + ['status' => $status],
            ]);
            AsyncTaskRegistry::forget($id);
            NativeCallbacks::forget($id);

            return;
        }

        // Scoped: drop if the originating screen has been left. The weak
        // reference reads back as null once that component has been freed, which
        // is never === $this — so a recycled object id can't smuggle a callback
        // onto an unrelated screen that happens to sit at the same address.
        if ($scope !== null && $scope['origin'] !== null && $scope['origin']->get() !== $this) {
            NativeRouter::debugLog("async {$id}: dropped completion — origin screen no longer topmost");
            AsyncTaskRegistry::forget($id);
            NativeCallbacks::forget($id);

            return;
        }

        $callback = NativeCallbacks::resolve($id, $eventClass);

        try {
            if ($callback === null) {
                return;
            }

            if (is_string($callback) && class_exists($callback)) {
                $callback = app($callback);
            }

            // A closure written inside a child component keeps that child as
            // $this, as long as the child is still mounted on this screen. A
            // child that has since unmounted, or been replaced by a new
            // instance under the same key, drops the result. Any other
            // closure is bound to this screen so finished()/failed() can
            // mutate its state. Static closures run without $this.
            if ($callback instanceof \Closure && ! ($reflection = new \ReflectionFunction($callback))->isStatic()) {
                $owner = $reflection->getClosureThis();

                if (! $owner instanceof self) {
                    $callback = \Closure::bind($callback, $this, static::class);
                } elseif (! in_array($owner, iterator_to_array($this->componentTree(), false), true)) {
                    return;
                }
            }

            if ($failed) {
                $callback(new AsyncTaskException(
                    (string) ($payload['message'] ?? 'Async task failed.'),
                    (string) ($payload['exceptionClass'] ?? 'Exception'),
                    $payload['trace'] ?? null,
                ));
            } else {
                $callback($payload['result'] ?? null);
            }
        } finally {
            // One outcome per task — drop the finished/failed sibling too.
            NativeCallbacks::forget($id);
            AsyncTaskRegistry::forget($id);
        }
    }

    /**
     * Run the `finished` callback of a motion, on the component it was
     * written in. Like an async task's, it is dropped once that component, or
     * the screen that started the motion, is no longer showing. Returns
     * whether it ran.
     */
    private function runMotionFinished(mixed $payload): bool
    {
        $token = is_array($payload) ? ($payload['token'] ?? null) : null;
        $taken = is_string($token) ? SharedValue::takeFinished($token) : null;

        if ($taken === null) {
            return false;
        }

        [$callback, $origin] = $taken;
        $writtenIn = (new \ReflectionFunction($callback))->getClosureThis();

        return $this->runWhereShowing($callback, $writtenIn instanceof self ? $writtenIn : $origin, 'motion finished');
    }

    /** Run what `SharedValue::onChange()` was given. Returns whether it ran. */
    private function runValueChanged(mixed $payload): bool
    {
        $token = is_array($payload) ? ($payload['token'] ?? null) : null;
        $value = is_array($payload) ? ($payload['value'] ?? null) : null;

        if (! is_string($token) || ! is_numeric($value)) {
            return false;
        }

        $changed = SharedValue::changed($token, (float) $value);

        if ($changed === null) {
            return false;
        }

        [$callback, $owner] = $changed;

        try {
            return $this->runWhereShowing(fn () => $callback((float) $value), $owner, 'value changed');
        } finally {
            SharedValue::heard($token);
        }
    }

    private function runWhereShowing(\Closure $callback, ?self $owner, string $why): bool
    {
        if ($owner !== null && ! in_array($owner, iterator_to_array($this->componentTree(), false), true)) {
            NativeRouter::debugLog("{$why}: dropped, the component it belongs to is no longer showing");

            return false;
        }

        ($owner ?? $this)->__runHandler($callback);

        return true;
    }

    /**
     * Build an event object from a native payload, binding constructor
     * parameters by name and tolerating extra/missing keys.
     */
    private function makeEventInstance(string $eventClass, array $payload): object
    {
        $constructor = (new \ReflectionClass($eventClass))->getConstructor();

        if ($constructor === null) {
            return new $eventClass;
        }

        $args = [];
        foreach ($constructor->getParameters() as $param) {
            $name = $param->getName();

            if (array_key_exists($name, $payload)) {
                $args[] = $payload[$name];
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } elseif ($param->allowsNull()) {
                $args[] = null;
            }
        }

        return new $eventClass(...$args);
    }

    /**
     * Hook a package into every screen's runloop. See RunloopExtension for
     * what each hook is called for. Usually called from a service
     * provider's boot(). Registering the same instance twice does nothing.
     */
    public static function extend(RunloopExtension $extension): void
    {
        if (! in_array($extension, self::$nativeExtensions, true)) {
            self::$nativeExtensions[] = $extension;
        }
    }

    /** @return list<RunloopExtension> The registered runloop extensions, in order. */
    public static function extensions(): array
    {
        return self::$nativeExtensions;
    }

    /** @internal Forget every runloop extension. For tests. */
    public static function forgetExtensions(): void
    {
        self::$nativeExtensions = [];
    }

    /**
     * The component currently driving the runloop, or null when none is active
     * (or the last active one has since been freed). Used by
     * {@see PendingAsyncTask} to scope async completion callbacks to the screen
     * that dispatched them.
     */
    public static function active(): ?self
    {
        return self::$nativeActiveComponent?->get();
    }

    /**
     * Mark this component as the one driving the runloop, returning whatever was
     * active before so a nested runloop can hand the baton back on the way out.
     *
     * @internal Public only so {@see NativeRouter} can cover the mount() it runs
     *           before handing over to runLoop() — a task dispatched from mount()
     *           must scope to the screen being mounted, not the one it replaced.
     *
     * @return \WeakReference<self>|null
     */
    public static function markActive(self $component): ?\WeakReference
    {
        $previous = self::$nativeActiveComponent;
        self::$nativeActiveComponent = \WeakReference::create($component);

        return $previous;
    }

    /**
     * @internal Pairs with {@see markActive()}.
     *
     * @param  \WeakReference<self>|null  $previous
     */
    public static function restoreActive(?\WeakReference $previous): void
    {
        self::$nativeActiveComponent = $previous;
    }

    /**
     * Dispatch background work on a separate PHP thread and handle the result
     * back on this component — sugar for {@see AsyncTask::dispatch()} that reads
     * naturally inside a handler:
     *
     *     $this->async(static fn () => ExpensiveReport::build()->toArray())
     *         ->finished(fn ($result) => $this->report = $result);
     *
     * The work MUST be a static closure — it runs in another interpreter and
     * cannot capture `$this`. Mutate state from `->finished()`/`->failed()`.
     * `->failed()` also covers a task that never started or outran its timeout,
     * so a spinner started here always has something to switch it off.
     */
    protected function async(\Closure $work): PendingAsyncTask
    {
        return AsyncTask::dispatch($work);
    }

    /**
     * Hydrate route-bound public properties and invoke the component's
     * optional mount() method through Laravel's container.
     *
     * NativeComponent deliberately does not declare mount() itself. That lets
     * application components use any signature, including route-bound models
     * and container dependencies, without violating PHP's inheritance rules.
     *
     * @internal Called by the router, runloop, and test harness.
     */
    final public function mountComponent(): void
    {
        $this->hydrateRouteBoundProperties();

        if (! method_exists($this, 'mount')) {
            return;
        }

        $parameters = [];

        foreach ((new \ReflectionMethod($this, 'mount'))->getParameters() as $parameter) {
            $routeParameter = $this->routeParameterFor($parameter->getName());

            if ($routeParameter === null) {
                continue;
            }

            [$routeParameterName, $value] = $routeParameter;
            $value = $this->resolveRouteValue($parameter->getType(), $value);

            $parameters[$parameter->getName()] = $value;
            $this->nativeParams[$routeParameterName] = $value;
        }

        ComponentMethodInvoker::invokeLifecycle($this, 'mount', $parameters);
    }

    /** Hydrate typed public properties from matching route parameters. */
    private function hydrateRouteBoundProperties(): void
    {
        $reflection = new \ReflectionClass($this);

        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $routeParameter = $this->routeParameterFor($property->getName());

            if ($routeParameter === null) {
                continue;
            }

            [$routeParameterName, $value] = $routeParameter;
            $value = $this->resolveRouteValue($property->getType(), $value);

            $property->setValue($this, $value);
            $this->nativeParams[$routeParameterName] = $value;
        }
    }

    /** @return array{string, mixed}|null */
    private function routeParameterFor(string $name): ?array
    {
        foreach ([$name, Str::snake($name)] as $candidate) {
            if (array_key_exists($candidate, $this->nativeParams)) {
                return [$candidate, $this->nativeParams[$candidate]];
            }
        }

        return null;
    }

    private function resolveRouteValue(?\ReflectionType $type, mixed $value): mixed
    {
        if (! $type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return $value;
        }

        $class = $type->getName();

        // Match ComponentMethodInvoker: an empty value for a nullable binding
        // means "absent", not "case not found".
        if ($value === '' && $type->allowsNull()) {
            return null;
        }

        if (enum_exists($class) && is_subclass_of($class, \BackedEnum::class)) {
            return $this->resolveRouteEnum($class, $value);
        }

        if (is_a($class, UrlRoutable::class, true)) {
            return $this->resolveRouteBinding($class, $value);
        }

        return $value;
    }

    /** @param class-string<\BackedEnum> $class */
    private function resolveRouteEnum(string $class, mixed $value): ?\BackedEnum
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof $class) {
            return $value;
        }

        $resolved = $class::tryFrom($value);

        if ($resolved === null) {
            throw new BackedEnumCaseNotFoundException($class, $value);
        }

        return $resolved;
    }

    /** @param class-string<UrlRoutable> $class */
    private function resolveRouteBinding(string $class, mixed $value): ?UrlRoutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof $class) {
            return $value;
        }

        /** @var UrlRoutable $instance */
        $instance = app()->make($class);
        $resolved = $instance->resolveRouteBinding($value);

        if (! $resolved instanceof $class) {
            throw (new ModelNotFoundException)->setModel($class, [$value]);
        }

        return $resolved;
    }

    public function unmount(): void
    {
        // Tear down nested child components first (recursively) — leaving
        // a screen unmounts its whole component subtree.
        foreach ($this->nativeChildComponents as $child) {
            $child->unmount();
        }
        $this->nativeChildComponents = [];

        // Run cleanup hooks (e.g. vibe unsubscribing from channels/presence
        // rooms) before dropping listeners, so leaving a screen also leaves its
        // channels. Best-effort — a failing hook must not break teardown.
        foreach ($this->cleanupCallbacks as $cleanup) {
            try {
                $cleanup();
            } catch (\Throwable $e) {
                NativeRouter::debugLog('unmount cleanup failed: '.$e->getMessage());
            }
        }
        $this->cleanupCallbacks = [];

        // Drop fluent ->on() listeners so they don't leak onto the next screen.
        $this->nativeEventClosures = [];

        // An unmounted screen is not the live one, so an event that PHP
        // fires from here on is not put in its inbox any more.
        if (self::active() === $this) {
            self::$nativeActiveComponent = null;
        }

        // Extensions drop whatever they hold for this component. Children
        // were unmounted above, so theirs went first.
        foreach (self::$nativeExtensions as $extension) {
            try {
                $extension->componentUnmounted($this);
            } catch (\Throwable $e) {
                NativeRouter::debugLog('RunloopExtension::componentUnmounted() failed: '.$e->getMessage());
            }
        }
    }

    public function onResume(): void
    {
        //
    }

    public function stop(): void
    {
        $this->nativeRunning = false;
    }

    /**
     * Called when the device back button is pressed.
     * Override in subclasses for custom behavior.
     * Default: navigate back.
     */
    public function onBackPressed(): void
    {
        $this->back();
    }

    /**
     * Dispatch a system back — the hardware button, the system back
     * chevron, or an edge-swipe pop. While it runs, back() knows the
     * event came from native navigation and skips its farewell publish;
     * see back() for why that matters.
     */
    public function handleSystemBack(): void
    {
        $this->nativeAnsweringSystemBack = true;

        try {
            $this->__runHandler(fn () => $this->onBackPressed());
        } finally {
            $this->nativeAnsweringSystemBack = false;
        }
    }

    public static function registerDumpHandler(): void
    {
        if (self::$dumpHandlerRegistered) {
            return;
        }

        self::$dumpHandlerRegistered = true;

        VarDumper::setHandler(function ($var) {
            $trace = debug_backtrace(0, 10);

            $ddFrame = null;
            foreach ($trace as $frame) {
                if (($frame['function'] ?? '') === 'dd') {
                    $ddFrame = $frame;
                    break;
                }
            }

            if ($ddFrame !== null) {
                // dd() call — grab all args and throw immediately
                $args = $ddFrame['args'] ?? [$var];
                $file = $ddFrame['file'] ?? 'unknown';
                $line = $ddFrame['line'] ?? 0;

                throw new NativeDumpException($args, $file, $line);
            }

            // Plain dump() call — log to file without throwing
            $cloner = new VarCloner;
            $dumper = new CliDumper;
            $dumper->setColors(false);

            $data = $cloner->cloneVar($var);
            $formatted = $dumper->dump($data, true);

            $logPath = storage_path('logs/edge-nav.log');
            @file_put_contents($logPath, '[dump] '.$formatted."\n", FILE_APPEND);
        });
    }

    /**
     * Full standalone lifecycle — init, mount, loop, unmount, shutdown.
     * Used when running without the NativeRouter.
     */
    public function run(): void
    {
        static::registerDumpHandler();

        $this->nativeCallbacks = new CallbackRegistry;
        $this->registerNativeEventListeners();

        // Phase 2 — every (re-)entry is a fresh session from the native
        // reader's perspective; discard any prior memo hashes.
        $this->lastNodeHashes = [];
        $this->publishCount = 0;
        $this->publishedFrame = null;
        RenderHints::forget($this);

        nativephp_element_init();

        // For #[Lazy] screens, paint the placeholder before the
        // (potentially slow) mount() so the first frame is instant.
        $this->publishPlaceholder();

        // Before mount(), not after: "start loading when the screen opens" is
        // the canonical async dispatch, and it happens IN mount(). Marking
        // active afterwards would scope that task to the previous screen, so
        // its completion — and its timeout failure, dropped by the same
        // origin check — would never reach the screen that asked for it.
        $previousActiveComponent = self::markActive($this);

        try {
            $this->mountComponent();
        } catch (NativeDumpException $e) {
            $this->renderDumpScreen($e);
        } catch (\Throwable $e) {
            NativeRouter::debugLog('mount() FAILED in '.static::class.': '.$e->getMessage());
            $this->renderErrorScreen($e);
        }

        $skipRender = false;

        while ($this->nativeRunning) {
            self::markActive($this);

            // What PHP fired with event() since the last turn is delivered
            // first. A handler that ran for it gets its frame, also
            // when the turn before this one kept the frame.
            if ($this->deliverGlobalEvents()) {
                $skipRender = false;
            }

            // A handler that navigated ends the loop, as any interaction does.
            if (! $this->nativeRunning) {
                break;
            }

            // Runloop extensions take their turn: timers that came due
            // while the loop slept, work that finished without an event.
            if ($this->tickExtensions()) {
                $skipRender = false;
            }

            if (! $this->nativeRunning) {
                break;
            }

            $this->runGuardedInteraction(
                'flushDispatchedEvents()',
                fn () => $this->flushDispatchedEvents(),
            );

            // A turn whose handlers were all renderless keeps the frame on
            // screen. Asking settles the turn, so it is asked each turn
            // and before anything resets what that frame still uses.
            $skipRender = $this->keepsNativeFrame() || $skipRender;

            // A native event that went unheard leaves the frame on screen
            // as it is. Its callback ids and computed values are still
            // in use, so both remain until the next frame is drawn.
            if (! $skipRender) {
                $this->nativeCallbacks->reset();
                $this->resetComputedCache();
            }

            if (! $this->nativeHasError && ! $skipRender) {
                try {
                    if ($this->renderStreaming()) {
                        $this->forgetPublishedTree();
                    } else {
                        $element = $this->renderToElement();
                        $tree = $this->memoizedToArray($element, $fingerprint);

                        if ($this->publishRenderedFrame($tree, $fingerprint)) {
                            TreeObservers::tree(
                                $tree, $this->nativeRouter?->currentUri() ?? '/'
                            );
                        }
                    }
                } catch (NativeDumpException $e) {
                    $this->renderDumpScreen($e);
                } catch (\Throwable $e) {
                    NativeRouter::debugLog('render() FAILED in '.static::class.': '.$e->getMessage());
                    $this->renderErrorScreen($e);
                }
            }

            $skipRender = false;
            $timeout = $this->nextEventTimeout();

            // An event in the inbox does not wait for a tap or a poll. The
            // wait is cut to its floor of one millisecond, which still
            // lets a device event in first. When none came, the next
            // turn keeps this frame, unless a component event waits
            // to be delivered or a handler of the inbox runs.
            $inboxWaits = $this->nativeEventInbox !== [] && $timeout !== 1;
            $event = nativephp_element_wait_event($inboxWaits ? 1 : $timeout);

            if ($event === null && $inboxWaits) {
                $skipRender = $this->nativePendingComponentEvents === [];

                continue;
            }

            if ($event === null) {
                // Idle tick (poll interval elapsed, or no event yet) —
                // fire any due polls, then loop back to re-render. Polls stay
                // parked while the error screen is up, so a throwing callback
                // cannot repaint the overlay on every tick.
                if (! $this->nativeHasError) {
                    $this->runGuardedInteraction(
                        'runDuePolls()',
                        fn () => $this->runDuePolls(),
                    );
                }

                continue;
            }

            // Broadcast user-facing frames to observers; system frames like
            // hot reload / shutdown are dev-loop noise, not user actions.
            if (TreeObservers::any()
                && ! in_array($event['type'] ?? -1, [self::EVENT_HOT_RELOAD, self::EVENT_SHUTDOWN, self::EVENT_FULL_FRAME], true)) {
                TreeObservers::event(
                    $event,
                    $this->nativeCallbacks->resolve((int) ($event['callback_id'] ?? 0))['method'] ?? null
                );
            }

            // Hot reload: write restart signal and exit so Kotlin re-executes with fresh PHP
            if (($event['type'] ?? -1) === self::EVENT_HOT_RELOAD) {
                $this->flushCompiledViews();
                ['uri' => $uri, 'stack' => $stack] = $this->hotRestartPayload();
                @file_put_contents(
                    storage_path('framework/.hot_restart'),
                    json_encode(['uri' => $uri, 'stack' => $stack, 'ts' => time()])
                );
                $this->stop();

                continue;
            }

            if (($event['type'] ?? -1) === self::EVENT_FULL_FRAME) {
                $this->forgetPublishedTree();

                continue;
            }

            // App teardown: exit the loop (no hot-restart state) so the
            // persistent runtime can shut down or park.
            if (($event['type'] ?? -1) === self::EVENT_SHUTDOWN) {
                NativeRouter::debugLog('SHUTDOWN event received — exiting runloop in '.static::class);
                $this->stop();

                continue;
            }

            // Native event from bridge function — dispatch to #[OnNative] listeners
            if (($event['type'] ?? -1) === self::EVENT_NATIVE) {
                try {
                    $this->dispatchNativeEvent($event);
                    $this->flushDispatchedEvents();
                    $skipRender = $this->nativeEventUnheard;
                } catch (NativeDumpException $e) {
                    $this->renderDumpScreen($e);
                } catch (\Throwable $e) {
                    NativeRouter::debugLog('dispatchNativeEvent() FAILED in '.static::class.': '.$e->getMessage());
                    $this->renderErrorScreen($e);
                }

                continue;
            }

            // Don't dispatch UI events while showing the error/dump screen
            // (except overlay controls like font size buttons)
            if (! $this->nativeHasError) {
                try {
                    $this->dispatchUiEvent($event);
                } catch (NativeDumpException $e) {
                    $this->renderDumpScreen($e);
                } catch (\Throwable $e) {
                    NativeRouter::debugLog('dispatchUiEvent() FAILED in '.static::class.': '.$e->getMessage());
                    $this->renderErrorScreen($e);
                }
            } elseif (in_array($event['callback_id'] ?? 0, $this->overlayCallbackIds)) {
                $this->dispatchUiEvent($event);
            }
        }

        // Hand the baton back: this screen is done driving the runloop, so it
        // must stop being what a later AsyncTask::dispatch() scopes itself to.
        self::restoreActive($previousActiveComponent);

        // What still waits in the inbox was meant for the turn that will
        // not come, so it is dropped here and never arrives later on.
        $this->nativeEventInbox = [];

        $this->unmount();

        nativephp_element_shutdown();
    }

    /**
     * Just the render/event loop — no init/shutdown.
     * Used by NativeRouter for hot-swap navigation.
     */
    public function runLoop(): void
    {
        // The native runloop holds a single request open for the entire
        // lifetime of the screen — it blocks in `nativephp_element_wait_event()`
        // between user interactions and re-renders on every event. Under the
        // Jump dev server (`artisan serve`) the request inherits PHP's default
        // `max_execution_time = 30`, which counts the request's accumulated
        // run time. So a busy session (rapid taps, slider drags, navigation)
        // burns through 30s and PHP fatals mid-loop — at the blocking bridge
        // read in JumpBridge::readExact() — killing the request and freezing
        // the app. On-device there is no Symfony request lifecycle, so this
        // never bites there. Disable the limit: this loop is intentionally
        // long-running, exactly like the on-device runloop.
        @set_time_limit(0);

        // Jump hybrid mode only. The immortal request above is necessary on the
        // dev server but creates a hazard unique to Jump: when a WebView reload
        // or a re-scan opens a new `GET /`, the previous runloop's request is
        // abandoned by the client yet keeps running forever, publishing over the
        // SHARED device bridge and ping-ponging WaitEvents with the new session.
        // Claim this runloop as the current native session; the check at the top
        // of the loop makes any older, superseded runloop bail out so exactly one
        // ever drives the device.
        $jumpSessionToken = null;
        if (System::runningInJump()) {
            $jumpSessionToken = $this->claimJumpSession();
        }

        static::registerDumpHandler();

        $this->nativeCallbacks ??= new CallbackRegistry;

        // A navigation intent set during mount() — e.g. an auth gate calling
        // $this->replace('/login') — must be honored: don't clear it and don't
        // enter the loop, so the router navigates immediately.
        if ($this->nativeNavigationIntent !== null) {
            $this->nativeEventInbox = [];

            return;
        }

        $this->nativeRunning = true;
        $this->nativeNavigationIntent = null;

        // Phase 2 — every (re-)entry is a fresh session from the native
        // reader's perspective; discard any prior memo hashes. The
        // epoch handshake in memoizedToArray() handles mid-session
        // resets too, but clearing here ensures the very first publish
        // of this session can't emit REUSE.
        $this->lastNodeHashes = [];
        $this->publishCount = 0;
        $this->publishedFrame = null;
        RenderHints::forget($this);

        if (empty($this->nativeEventListeners)) {
            $this->registerNativeEventListeners();
        }

        $previousActiveComponent = self::markActive($this);
        $skipRender = false;

        while ($this->nativeRunning) {
            // Superseded by a newer Jump native session — this runloop is an
            // orphan (its WebView is gone). The device-side bridge wakes us from
            // wait_event() via supersession; bail WITHOUT touching the bridge so
            // our teardown (unmount → element_shutdown) can't wipe the live
            // session's tree. mute() turns every subsequent bridge call into a
            // no-op; the null navigation intent then unwinds the stack quietly.
            if ($jumpSessionToken !== null && ! $this->isCurrentJumpSession($jumpSessionToken)) {
                if (class_exists(JumpBridge::class)) {
                    JumpBridge::instance()->mute();
                }
                $this->nativeRunning = false;
                break;
            }

            self::markActive($this);

            // What PHP fired with event() since the last turn is delivered
            // first. A handler that ran for it gets its frame, also
            // when the turn before this one kept the frame.
            if ($this->deliverGlobalEvents()) {
                $skipRender = false;
            }

            // A handler that navigated ends the loop, as any interaction does.
            if (! $this->nativeRunning) {
                break;
            }

            // Runloop extensions take their turn: timers that came due
            // while the loop slept, work that finished without an event.
            if ($this->tickExtensions()) {
                $skipRender = false;
            }

            if (! $this->nativeRunning) {
                break;
            }

            $this->runGuardedInteraction(
                'flushDispatchedEvents()',
                fn () => $this->flushDispatchedEvents(),
            );

            // A turn whose handlers were all renderless keeps the frame on
            // screen. Asking settles the turn, so it is asked each turn
            // and before anything resets what that frame still uses.
            $skipRender = $this->keepsNativeFrame() || $skipRender;

            // A native event that went unheard leaves the frame on screen
            // as it is. Its callback ids and computed values are still
            // in use, so both remain until the next frame is drawn.
            if (! $skipRender) {
                $this->nativeCallbacks->reset();
                $this->resetComputedCache();
            }

            if (! $this->nativeHasError && ! $skipRender) {
                try {
                    // Resolved once per tick: when the edge-nav log is off, the
                    // PERF sprintf() is skipped along with the write.
                    $perf = NativeRouter::debugLoggingEnabled();
                    $t0 = $perf ? microtime(true) : 0.0;

                    if ($this->renderStreaming()) {
                        // Explicit streaming path
                        $this->forgetPublishedTree();
                        $this->nativeRouter?->flushDeferredTransition();
                        if ($perf) {
                            NativeRouter::debugLog(sprintf(
                                'PERF [%s] streaming total=%.1fms',
                                static::class, (microtime(true) - $t0) * 1000
                            ));
                        }
                    } else {
                        $element = $this->renderToElement();

                        $t1 = $perf ? microtime(true) : 0.0;
                        $tree = $this->memoizedToArray($element, $fingerprint);
                        $t2 = $perf ? microtime(true) : 0.0;

                        $this->nativeRouter?->flushDeferredTransition();

                        $published = $this->publishRenderedFrame($tree, $fingerprint);
                        if ($published) {
                            TreeObservers::tree(
                                $tree, $this->nativeRouter?->currentUri() ?? '/'
                            );
                        }

                        if ($perf) {
                            $t3 = microtime(true);
                            NativeRouter::debugLog(sprintf(
                                'PERF [%s] render=%.1fms toArray=%.1fms publish=%.1fms total=%.1fms%s',
                                static::class, ($t1 - $t0) * 1000, ($t2 - $t1) * 1000,
                                ($t3 - $t2) * 1000, ($t3 - $t0) * 1000,
                                $published ? '' : ' unchanged, not published'
                            ));
                        }
                    }
                } catch (NativeDumpException $e) {
                    $this->renderDumpScreen($e);
                } catch (\Throwable $e) {
                    NativeRouter::debugLog('render() FAILED in '.static::class.': '.$e->getMessage()."\n".$e->getTraceAsString());
                    $this->renderErrorScreen($e);
                }
            }

            $skipRender = false;
            $timeout = $this->nextEventTimeout();

            // An event in the inbox does not wait for a tap or a poll. The
            // wait is cut to its floor of one millisecond, which still
            // lets a device event in first. When none came, the next
            // turn keeps this frame, unless a component event waits
            // to be delivered or a handler of the inbox runs.
            $inboxWaits = $this->nativeEventInbox !== [] && $timeout !== 1;
            $event = $this->nativeRouter?->takeCarriedEvent() ?? nativephp_element_wait_event($inboxWaits ? 1 : $timeout);

            if ($event === null && $inboxWaits) {
                $skipRender = $this->nativePendingComponentEvents === [];

                continue;
            }

            if ($event === null) {
                // Idle tick (poll interval elapsed, or no event yet) —
                // fire any due polls, then loop back to re-render. Polls stay
                // parked while the error screen is up, so a throwing callback
                // cannot repaint the overlay on every tick.
                if (! $this->nativeHasError) {
                    $this->runGuardedInteraction(
                        'runDuePolls()',
                        fn () => $this->runDuePolls(),
                    );
                }

                continue;
            }

            // Broadcast user-facing frames to observers; system frames like
            // hot reload / shutdown are dev-loop noise, not user actions.
            if (TreeObservers::any()
                && ! in_array($event['type'] ?? -1, [self::EVENT_HOT_RELOAD, self::EVENT_SHUTDOWN, self::EVENT_FULL_FRAME], true)) {
                TreeObservers::event(
                    $event,
                    $this->nativeCallbacks->resolve((int) ($event['callback_id'] ?? 0))['method'] ?? null
                );
            }

            // Hot reload: write restart signal and exit so Kotlin re-executes with fresh PHP
            if (($event['type'] ?? -1) === self::EVENT_HOT_RELOAD) {
                $this->flushCompiledViews();
                ['uri' => $uri, 'stack' => $stack] = $this->hotRestartPayload();
                @file_put_contents(
                    storage_path('framework/.hot_restart'),
                    json_encode(['uri' => $uri, 'stack' => $stack, 'ts' => time()])
                );
                NativeRouter::debugLog("HOT_RELOAD: wrote restart signal for $uri (stack depth=".count($stack).')');
                $this->nativeNavigationIntent = new NavigationIntent(NavigationIntent::RESTART, $uri);
                $this->stop();

                continue;
            }

            if (($event['type'] ?? -1) === self::EVENT_FULL_FRAME) {
                $this->forgetPublishedTree();

                continue;
            }

            // App teardown: exit the loop (no hot-restart state, no
            // navigation intent) so the persistent runtime can shut down
            // or park.
            if (($event['type'] ?? -1) === self::EVENT_SHUTDOWN) {
                NativeRouter::debugLog('SHUTDOWN event received — exiting runloop in '.static::class);
                $this->stop();

                continue;
            }

            // System back button
            if (($event['type'] ?? -1) === self::EVENT_SYSTEM_BACK) {
                if ($this->nativeHasError) {
                    // Dismiss error/dump screen and re-render the component
                    $this->clearOverlayState();

                    continue;
                }
                $this->runGuardedInteraction('onBackPressed()', function () {
                    $this->handleSystemBack();
                    $this->flushDispatchedEvents();
                });

                continue;
            }

            // Native event from bridge function — dispatch to #[OnNative] listeners
            if (($event['type'] ?? -1) === self::EVENT_NATIVE) {
                try {
                    $this->dispatchNativeEvent($event);
                    $this->flushDispatchedEvents();
                    $skipRender = $this->nativeEventUnheard;
                } catch (NativeDumpException $e) {
                    $this->renderDumpScreen($e);
                } catch (\Throwable $e) {
                    NativeRouter::debugLog('dispatchNativeEvent() FAILED in '.static::class.': '.$e->getMessage());
                    $this->renderErrorScreen($e);
                }

                continue;
            }

            // Don't dispatch UI events while showing the error/dump screen
            // (except overlay controls like font size buttons)
            if (! $this->nativeHasError) {
                try {
                    $this->dispatchUiEvent($event);
                } catch (NativeDumpException $e) {
                    $this->renderDumpScreen($e);
                } catch (\Throwable $e) {
                    NativeRouter::debugLog('dispatchUiEvent() FAILED in '.static::class.': '.$e->getMessage());
                    $this->renderErrorScreen($e);
                }
            } elseif (in_array($event['callback_id'] ?? 0, $this->overlayCallbackIds)) {
                $this->dispatchUiEvent($event);
            }
        }

        // Hand the baton back to whatever was driving before this hot-swapped
        // loop took over, so a later dispatch scopes to the right screen.
        self::restoreActive($previousActiveComponent);

        // What still waits in the inbox was meant for the turn that will
        // not come. A covered screen gets none of it when it returns.
        $this->nativeEventInbox = [];
    }

    public function getNavigationIntent(): ?NavigationIntent
    {
        return $this->nativeNavigationIntent;
    }

    public function hasNavigationIntent(): bool
    {
        return $this->nativeNavigationIntent !== null;
    }

    /**
     * Set the navigation intent from outside the component — the router uses
     * this to turn a middleware denial into a redirect BEFORE mount() runs,
     * so a guarded screen never executes its data loading.
     */
    public function setNavigationIntent(NavigationIntent $intent): void
    {
        $this->nativeNavigationIntent = $intent;
    }

    /**
     * Clear a consumed navigation intent. The router calls this after reading the
     * intent so a component that STAYS on the stack (e.g. the launcher below a
     * pushed screen) doesn't retain a stale intent that would re-fire when it's
     * resumed — runLoop() honors an already-set intent (to support redirects from
     * mount()), so a leftover one would bounce the user straight back.
     */
    public function resetNavigationIntent(): void
    {
        $this->nativeNavigationIntent = null;
    }

    /**
     * Where the rebooted runtime should land after a hot reload, plus the
     * history to restore beneath it.
     *
     * Normally that's wherever the user actually IS — the native router's
     * top-of-stack URI, not `request()->path()` (the original HTTP entry
     * point, typically `/`), otherwise every reload dumps them back at the
     * root — with the full stack serialized so the back button survives the
     * reboot. `Route::native`'s handler replays the entries below the top via
     * NativeRouter::preloadStack().
     *
     * A screen change requested from the `native:watch` terminal wins over
     * the live stack: it is asking to GO somewhere, so the chosen screen
     * becomes the new root rather than being pushed onto history the user is
     * no longer in.
     *
     * @return array{uri: string, stack: list<array{uri: string, params: array}>}
     */
    private function hotRestartPayload(): array
    {
        if ($requested = NativeRouter::takeScreenIntent()) {
            NativeRouter::debugLog("HOT_RELOAD: screen change requested — $requested");

            return ['uri' => $requested, 'stack' => []];
        }

        return [
            'uri' => $this->nativeRouter?->currentUri() ?? '/'.ltrim(request()->path(), '/'),
            'stack' => $this->nativeRouter?->getStackEntries() ?? [],
        ];
    }

    /**
     * Shared marker naming the most recently started Jump native session.
     * One dev server drives one device, so a single file is sufficient.
     */
    protected function jumpSessionFile(): string
    {
        return sys_get_temp_dir().'/nativephp_jump_session';
    }

    /**
     * Stamp this runloop as the current Jump native session and return its
     * unique token. The last writer wins, so the newest `GET /` supersedes
     * every older runloop (which then exits via isCurrentJumpSession()).
     */
    protected function claimJumpSession(): string
    {
        $token = getmypid().'-'.hrtime(true).'-'.mt_rand(1000, 9999);
        @file_put_contents($this->jumpSessionFile(), $token, LOCK_EX);

        return $token;
    }

    /**
     * True while this runloop still owns the session marker. Fails open: a
     * missing/unreadable marker never kills the loop.
     */
    protected function isCurrentJumpSession(string $token): bool
    {
        $current = @file_get_contents($this->jumpSessionFile());

        return $current === false || $current === '' || $current === $token;
    }

    // ── Navigation methods ──────────────────────────

    public function navigate(string $uri, array $data = [], Transition|string|null $transition = null): static
    {
        if ($this->openedExternally($uri)) {
            return $this;
        }

        // Navigation is a screen-level concern: a nested child forwards to
        // the screen so the intent lands where the runloop reads it (and
        // publishFinalState renders the full screen, not the child alone).
        if ($this->nativeParentComponent !== null) {
            $this->rootScreen()->navigate($uri, $data, $transition);

            return $this;
        }

        $this->flushDispatchedEvents();
        $this->nativeNavigationIntent = new NavigationIntent(NavigationIntent::NAVIGATE, static::appPath($uri), $data, $transition);
        $this->publishFinalState();
        $this->stop();

        return $this;
    }

    public function back(Transition|string|null $transition = null): static
    {
        // Screen-level concern — see navigate().
        if ($this->nativeParentComponent !== null) {
            $this->rootScreen()->back($transition);

            return $this;
        }
        // At the root of the native stack there is nothing to pop — letting
        // the intent through would empty the router's stack, exit the
        // runloop, and strand the user on the blank WebView underneath.
        // Follow platform convention instead: on Android the system back
        // button backgrounds the app; on iOS the press is ignored. The
        // platform is null under Native::test() (no device), so the
        // harness keeps its BACK-intent assertions.
        if ($this->nativeRouter?->isRootScreen()
            && ($platform = SystemFacade::platform()) !== null) {
            if ($platform === 'android' && function_exists('nativephp_call')) {
                nativephp_call('System.MinimizeApp', '{}');
            }

            return $this;
        }

        $this->flushDispatchedEvents();
        $this->nativeNavigationIntent = new NavigationIntent(NavigationIntent::BACK, transition: $transition);

        // The farewell frame keeps a PHP-initiated pop looking fresh while
        // the native side animates it. Answering a SYSTEM back is the
        // opposite situation: native navigation may already have removed
        // this screen and shrunk its path, so a farewell frame reaches the
        // coordinator as an unknown URI — which its reconciliation can only
        // read as a brand-new push. Skip it to avoid reintroducing a screen
        // that native navigation is backing away from.
        if (! $this->nativeAnsweringSystemBack) {
            $this->publishFinalState();
        }

        $this->stop();

        return $this;
    }

    public function replace(string $uri, array $data = [], Transition|string|null $transition = null): static
    {
        if ($this->openedExternally($uri)) {
            return $this;
        }

        // Screen-level concern — see navigate().
        if ($this->nativeParentComponent !== null) {
            $this->rootScreen()->replace($uri, $data, $transition);

            return $this;
        }

        $this->flushDispatchedEvents();
        $this->nativeNavigationIntent = new NavigationIntent(NavigationIntent::REPLACE, static::appPath($uri), $data, $transition);
        $this->publishFinalState();
        $this->stop();

        return $this;
    }

    /**
     * Re-render and publish ONE more time before stopping the runloop.
     *
     * The runloop is `render → wait → dispatch → loop`. State mutations
     * inside a handler that ALSO calls `navigate()` / `back()` /
     * `replace()` happen AFTER the iteration's render, so they never
     * reach the renderer — the loop exits via `stop()` before looping
     * back to render again.
     *
     * Without this, a handler that closes a bottom sheet AND navigates
     * (`$this->showNewMessage = false; $this->navigate(...)`) leaves
     * iOS / Compose with the pre-mutation tree on screen — sheet stays
     * visible over the newly-pushed view. Worse, the sheet's later
     * onDismiss callback ID lands on the wrong active component (see
     * the ID-collision rationale in `CallbackRegistry`) and can fire an
     * arbitrary method, with destructive consequences when the
     * collided ID maps to something like `confirmClearHistory`.
     *
     * One extra render+publish per navigation is negligible compared
     * to the wire/diff cost of every other publish.
     */
    protected function publishFinalState(): void
    {
        if ($this->nativeHasError) {
            return;
        }
        try {
            $element = $this->renderToElement();
            $tree = self::closeSheetsAndModals($element->toArray($this->nativeCallbacks));

            if ($this->subtreeMemoEnabled()
                && ! $this->forceFullFrames
                && nativephp_force_full_frame_epoch() === $this->lastSeenForceFullFrameEpoch) {
                $tree = $this->reuseWhatNativeHolds($tree);
            }

            $this->forgetPublishedTree();
            nativephp_element_publish($tree);
        } catch (\Throwable $e) {
            // Render failure on the way out — outgoing component is
            // about to unmount anyway, swallow.
            NativeRouter::debugLog('publishFinalState failed in '.static::class.': '.$e->getMessage());
        }
    }

    /**
     * Close every bottom sheet and modal in the farewell frame, child
     * components' too, along with any plugin element whose class opts in
     * through Element::closesOnNavigation(). All are presented over the
     * whole window, so one still open would cover the next screen until
     * its first frame arrives. The frame is built as a full emit (no REUSE
     * markers), so each of them is in it with all of its props.
     *
     * A node closed here, and every node above it, loses its `_hash`: it
     * no longer shows what the hash says, so it must not be sent as REUSE.
     *
     * `bottom_sheet` and `modal` are listed by type because the UI plugin
     * that registers them may not declare closesOnNavigation().
     */
    private static function closeSheetsAndModals(array $node, bool &$closed = false): array
    {
        $closed = false;

        if (in_array($node['type'], ['bottom_sheet', 'modal'], true) || ElementRegistry::closesOnNavigation($node['type'])) {
            $node['props']['visible'] = false;
            $closed = true;
        }

        foreach ($node['children'] ?? [] as $index => $child) {
            $childClosed = false;
            $node['children'][$index] = self::closeSheetsAndModals($child, $childClosed);
            $closed = $closed || $childClosed;
        }

        if ($closed) {
            unset($node['_hash']);
        }

        return $node;
    }

    /**
     * The farewell frame as memoizedToArray() sends any frame: a subtree
     * the native side already holds, by id and hash, goes as a REUSE
     * marker. Without this, every navigation away from a screen whose
     * frames went out partially sent the whole screen once more, because
     * its bytes no longer matched the last frame's and the extension's
     * identical-frame check let it through.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function reuseWhatNativeHolds(array $node): array
    {
        if (isset($node['_hash']) && ($this->lastNodeHashes[$node['id']] ?? null) === $node['_hash']) {
            return [
                'id' => $node['id'],
                'type' => $node['type'],
                'flags' => 1, // NPHP_NODE_FLAG_REUSE
                '_hash' => $node['_hash'],
            ];
        }

        foreach ($node['children'] ?? [] as $index => $child) {
            $node['children'][$index] = $this->reuseWhatNativeHolds($child);
        }

        return $node;
    }

    public function transition(Transition $type): static
    {
        // Screen-level concern — the intent lives on the screen.
        if ($this->nativeParentComponent !== null) {
            $this->rootScreen()->transition($type);

            return $this;
        }

        if ($this->nativeNavigationIntent) {
            $this->nativeNavigationIntent = new NavigationIntent(
                $this->nativeNavigationIntent->type,
                $this->nativeNavigationIntent->uri,
                $this->nativeNavigationIntent->data,
                $type,
            );
        }

        return $this;
    }

    public function exitToWeb(string $uri): void
    {
        if ($this->openedExternally($uri)) {
            return;
        }

        // Screen-level concern — see navigate().
        if ($this->nativeParentComponent !== null) {
            $this->rootScreen()->exitToWeb($uri);

            return;
        }

        $this->nativeNavigationIntent = new NavigationIntent(NavigationIntent::EXIT_WEB, static::appPath($uri));
        $this->stop();
    }

    // ── Route helper ────────────────────────────────

    /**
     * Resolve a named route to a URI path for native navigation.
     *
     *   $this->navigate($this->route('listing.show', ['id' => 5]));
     */
    public function route(string $name, mixed $parameters = []): string
    {
        return URL::route($name, $parameters, absolute: false);
    }

    /**
     * Reduce an absolute URL on the app's own host to its path, so the
     * global route() / url() helpers work anywhere a URI is accepted. They
     * prefix the request root (or APP_URL), which never matches a native
     * route and would exit to the WebView with a URL it can't load.
     */
    protected static function appPath(string $uri): string
    {
        $parts = parse_url($uri);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || static::isExternalUrl($uri)) {
            return $uri;
        }

        return '/'.ltrim($parts['path'] ?? '', '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }

    /**
     * A URL with a scheme that doesn't point at the app: another host, or a
     * hostless scheme like mailto: or tel:.
     */
    protected static function isExternalUrl(string $uri): bool
    {
        $parts = parse_url($uri);

        if ($parts === false || ! isset($parts['scheme'])) {
            return false;
        }

        if (! isset($parts['host'])) {
            return true;
        }

        $appHosts = array_filter([
            parse_url(URL::to('/'), PHP_URL_HOST),
            parse_url((string) config('app.url'), PHP_URL_HOST),
        ]);

        return ! in_array(strtolower($parts['host']), array_map('strtolower', $appHosts), true);
    }

    /**
     * Hand an external URL to the system browser and keep the current screen.
     * Exiting to the WebView can't show it: the shells load only the path of
     * an exit URL, so the native UI would be torn down for a blank page — the
     * same dead end deep links avoid by opening the browser. Browser::open()
     * needs the nativephp/mobile-browser plugin; without it the tap is a
     * no-op rather than a broken screen.
     */
    protected function openedExternally(string $uri): bool
    {
        if (! static::isExternalUrl($uri)) {
            return false;
        }

        if (! (new Browser)->open($uri)) {
            NativeRouter::debugLog("NAVIGATE: no browser handler for $uri — is nativephp/mobile-browser installed?");
        }

        return true;
    }

    // ── Parameter / data access ─────────────────────

    public function param(string $key, $default = null)
    {
        return $this->nativeParams[$key] ?? $default;
    }

    public function data(string $key, $default = null)
    {
        return $this->nativeNavigationData[$key] ?? $default;
    }

    /**
     * The query string the screen was opened with, from a deep link, a cold
     * launch or a navigate('/search?q=x'). Reads like `$request->query()`:
     * no key gives them all, and dot notation reaches into arrays.
     *
     * Anyone who can open a link to the app controls these values, so treat
     * them as user input. data() only ever holds what the app passed itself.
     */
    protected function query(?string $key = null, mixed $default = null): mixed
    {
        return data_get($this->nativeQuery, $key, $default);
    }

    // ── Injection (called by NativeRouter) ──────────

    /**
     * The context of the route table entry that opened this screen (see
     * NativeRouter::setRouteTable()), or null for an app route. Called
     * before mount(). Does nothing by default: a screen class that serves
     * a route table overrides it to learn which of its routes it is.
     */
    public function setRouteContext(mixed $context): void
    {
        //
    }

    public function setRouter(NativeRouter $router): void
    {
        $this->nativeRouter = $router;
    }

    public function setParams(array $params): void
    {
        $this->nativeParams = $params;
    }

    public function setData(array $data): void
    {
        $this->nativeNavigationData = $data;
    }

    public function setQuery(array $query): void
    {
        $this->nativeQuery = $query;
    }

    // ── Element resolution helper ──────────────────

    private function resolveElement(string $type, array $attrs = []): ?Element
    {
        $el = ElementRegistry::resolve($type);

        if ($el !== null) {
            $el->applyAttributes($attrs);
        }

        return $el;
    }

    // ── Error screen ────────────────────────────────

    public function renderErrorScreen(\Throwable $e): void
    {
        // The exception message, its origin and the stack trace are for whoever is BUILDING
        // the app, never for whoever is using it. With debug off a released app would
        // otherwise show a customer the sandbox path, compiled view hashes, internal class
        // names, and whatever the message itself carries - an API error body, a token
        // fragment, a database detail.
        $showDetail = (bool) config('app.debug', false);

        // Every path here has caught the exception without rethrowing, so hand
        // it to Laravel's reporter before drawing over it. The identity check
        // stops a font-size re-render from reporting it twice, and a reporter
        // that throws must not cost the user the error screen.
        if ($this->errorException !== $e) {
            try {
                report($e);
            } catch (\Throwable) {
            }
        }

        $this->nativeHasError = true;
        $this->errorException = $e;
        $this->nativeCallbacks ??= new CallbackRegistry;

        try {
            $screen = Column::make()->fill()->bg('#FEF2F2')->safeArea();

            // ── Fixed header ──
            $header = Column::make()->fillWidth()->padding(24, 20, 12, 20)->gap(4);
            $this->overlayAddText($header, 'Something went wrong', ['fontSize' => 22, 'fontWeight' => 7, 'color' => '#7F1D1D']);
            $this->overlayAddText($header, $showDetail
                ? class_basename($e).' · '.class_basename(static::class)
                : 'Please try again, or go back.', ['fontSize' => 13, 'color' => '#B91C1C']);

            if ($showDetail) {
                $slider = $this->resolveElement('slider', ['value' => (float) $this->overlayFontSize, 'min' => 6, 'max' => 40, 'step' => 2, 'color' => '#DC2626', 'trackColor' => '#FECACA']);
                if ($slider) {
                    if (method_exists($slider, 'onChange')) {
                        $slider->onChange('__overlaySetFontSize');
                    }
                    $header->addChild($slider->fillWidth());
                }
            }

            $screen->addChild($header);

            // ── Scrollable detail ──
            $scroll = Elements\ScrollView::make()->fillWidth()->flexGrow(1);
            $body = Column::make()->fillWidth()->padding(4, 20, 12, 20)->gap(12);

            if ($showDetail) {
                // What happened — the message, then where it points in the
                // developer's own code (the origin can be deep in vendor).
                $card = Column::make()->fillWidth()->bg('#FFFFFF')->borderRadius(16)->border(1, '#FECACA')->padding(16, 16, 16, 16)->gap(8);
                $message = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
                $this->overlayAddText($card, $message, ['fontSize' => max(15, $this->overlayFontSize + 3), 'fontWeight' => 6, 'color' => '#B91C1C']);

                $origin = str_replace(base_path().'/', '', $e->getFile()).':'.$e->getLine();
                $appFrame = $this->firstApplicationFrame($e);

                if ($appFrame === $origin) {
                    $this->overlayAddText($card, 'YOUR CODE', ['fontSize' => 11, 'fontWeight' => 6, 'color' => '#A8A29E']);
                    $this->overlayAddText($card, $origin, ['fontSize' => 12, 'fontWeight' => 6, 'color' => '#B91C1C']);
                } else {
                    $this->overlayAddText($card, 'THROWN AT', ['fontSize' => 11, 'fontWeight' => 6, 'color' => '#A8A29E']);
                    $this->overlayAddText($card, $origin, ['fontSize' => 12, 'color' => '#57534E']);
                    if ($appFrame !== null) {
                        $this->overlayAddText($card, 'YOUR CODE', ['fontSize' => 11, 'fontWeight' => 6, 'color' => '#A8A29E']);
                        $this->overlayAddText($card, $appFrame, ['fontSize' => 12, 'fontWeight' => 6, 'color' => '#B91C1C']);
                    }
                }
                $body->addChild($card);

                // Stack trace, condensed and vendor-path-stripped.
                $traceCard = Column::make()->fillWidth()->bg('#FFFFFF')->borderRadius(16)->border(1, '#FECACA')->padding(16, 16, 16, 16)->gap(8);
                $this->overlayAddText($traceCard, 'STACK TRACE', ['fontSize' => 11, 'fontWeight' => 6, 'color' => '#A8A29E']);

                $trace = str_replace(base_path().'/', '', $e->getTraceAsString());
                $traceLines = explode("\n", $trace);
                $shortTrace = implode("\n", array_slice($traceLines, 0, 15));
                if (count($traceLines) > 15) {
                    $shortTrace .= "\n… (".count($traceLines).' frames total)';
                }
                $this->overlayAddText($traceCard, $shortTrace, ['fontSize' => $this->overlayFontSize, 'color' => '#78716C']);
                $body->addChild($traceCard);
            }

            $scroll->addChild($body);
            $screen->addChild($scroll);

            // ── Always-visible actions ──
            $screen->addChild($this->overlayActions(
                dismissLabel: 'Try again',
                primaryBg: '#7F1D1D',
                primaryText: '#FFFFFF',
                secondaryBg: '#FFFFFF',
                secondaryText: '#7F1D1D',
                secondaryBorder: '#FECACA',
            ));

            $errorTree = $screen->toArray($this->nativeCallbacks);

            $this->overlayCallbackIds = array_filter([
                $this->nativeCallbacks->lookup('__overlaySetFontSize'),
                $this->nativeCallbacks->lookup('__overlayBack'),
                $this->nativeCallbacks->lookup('__overlayDismiss'),
            ]);

            $this->nativeRouter?->flushDeferredTransition();
            $this->forgetPublishedTree();
            nativephp_element_publish($errorTree);
        } catch (\Throwable $renderError) {
            NativeRouter::debugLog('Error screen render failed: '.$renderError->getMessage());
        }
    }

    // ── Dump screen (dd) ─────────────────────────────

    public function renderDumpScreen(NativeDumpException $e): void
    {
        $this->nativeHasError = true;
        $this->dumpException = $e;
        $this->nativeCallbacks ??= new CallbackRegistry;

        try {
            $screen = Column::make()->fill()->bg('#0F172A')->safeArea();

            // ── Fixed header ──
            $header = Column::make()->fillWidth()->padding(24, 20, 12, 20)->gap(4);
            $this->overlayAddText($header, 'dd()', ['fontSize' => 22, 'fontWeight' => 7, 'color' => '#22D3EE']);
            $file = str_replace(base_path().'/', '', $e->getSourceFile());
            $this->overlayAddText($header, "{$file}:{$e->getSourceLine()}", ['fontSize' => 13, 'color' => '#64748B']);
            $screen->addChild($header);

            // ── Scrollable dumps ──
            $scroll = Elements\ScrollView::make()->fillWidth()->flexGrow(1);
            $body = Column::make()->fillWidth()->padding(4, 20, 12, 20)->gap(12);

            $card = Column::make()->fillWidth()->bg('#1E293B')->borderRadius(16)->border(1, '#334155')->padding(16, 16, 16, 16)->gap(8);
            $this->overlayAddText($card, $e->getFormattedDumps(), ['fontSize' => $this->overlayFontSize, 'color' => '#E2E8F0']);

            $slider = $this->resolveElement('slider', ['value' => (float) $this->overlayFontSize, 'min' => 6, 'max' => 40, 'step' => 2, 'color' => '#22D3EE', 'trackColor' => '#164E63']);
            if ($slider) {
                if (method_exists($slider, 'onChange')) {
                    $slider->onChange('__overlaySetFontSize');
                }
                $card->addChild($slider->fillWidth());
            }
            $body->addChild($card);

            $scroll->addChild($body);
            $screen->addChild($scroll);

            // ── Always-visible actions ──
            $screen->addChild($this->overlayActions(
                dismissLabel: 'Continue',
                primaryBg: '#22D3EE',
                primaryText: '#0F172A',
                secondaryBg: '#1E293B',
                secondaryText: '#94A3B8',
                secondaryBorder: '#334155',
            ));

            $dumpTree = $screen->toArray($this->nativeCallbacks);

            $this->overlayCallbackIds = array_filter([
                $this->nativeCallbacks->lookup('__overlaySetFontSize'),
                $this->nativeCallbacks->lookup('__overlayBack'),
                $this->nativeCallbacks->lookup('__overlayDismiss'),
            ]);

            $this->nativeRouter?->flushDeferredTransition();
            $this->forgetPublishedTree();
            nativephp_element_publish($dumpTree);
        } catch (\Throwable $renderError) {
            NativeRouter::debugLog('Dump screen render failed: '.$renderError->getMessage());
        }
    }

    // ── Overlay chrome shared by the error + dump screens ──

    /**
     * Append a text element to $parent via the element registry (a UI
     * plugin may own the `text` renderer); silently skipped when the
     * type is unavailable so the overlay can never itself fatal.
     */
    private function overlayAddText(Element $parent, string $text, array $attrs = []): void
    {
        $el = $this->resolveElement('text', ['text' => $text] + $attrs);
        if ($el) {
            $parent->addChild($el);
        }
    }

    /**
     * The overlay's bottom action row: "Go back" whenever there is a
     * screen below this one on the stack, plus a dismiss action that
     * clears the overlay and lets the runloop re-render. Built from core
     * elements (pressable + text) so it renders without any UI plugin.
     */
    private function overlayActions(
        string $dismissLabel,
        string $primaryBg,
        string $primaryText,
        string $secondaryBg,
        string $secondaryText,
        string $secondaryBorder,
    ): Element {
        $row = Elements\Row::make()->fillWidth()->gap(10)->padding(12, 20, 20, 20);

        if ($this->nativeRouter !== null && ! $this->nativeRouter->isRootScreen()) {
            $row->addChild($this->overlayButton('Go back', '__overlayBack', $primaryBg, $primaryText));
        }

        $row->addChild($this->overlayButton($dismissLabel, '__overlayDismiss', $secondaryBg, $secondaryText, $secondaryBorder));

        return $row;
    }

    private function overlayButton(string $label, string $method, string $bg, string $color, ?string $border = null): Element
    {
        $button = Elements\Pressable::make()
            ->onPress($method)
            ->flexGrow(1)
            ->flexBasis(0)
            ->bg($bg)
            ->borderRadius(14)
            ->padding(14, 12, 14, 12)
            ->alignItems(1)
            ->justifyContent(1);

        if ($border !== null) {
            $button->border(1, $border);
        }

        $this->overlayAddText($button, $label, ['fontSize' => 15, 'fontWeight' => 6, 'color' => $color]);

        return $button;
    }

    /**
     * The first stack frame inside the app's own code — the line the
     * developer actually wants to look at when the throw site is buried
     * in vendor internals. Null when the whole trace is framework code.
     */
    private function firstApplicationFrame(\Throwable $e): ?string
    {
        $base = base_path();
        $vendor = DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR;

        if (str_starts_with($e->getFile(), $base) && ! str_contains($e->getFile(), $vendor)) {
            return str_replace($base.'/', '', $e->getFile()).':'.$e->getLine();
        }

        foreach ($e->getTrace() as $frame) {
            $file = $frame['file'] ?? null;
            if ($file !== null && str_starts_with($file, $base) && ! str_contains($file, $vendor)) {
                return str_replace($base.'/', '', $file).':'.($frame['line'] ?? 0);
            }
        }

        return null;
    }

    /** Clear the error/dump overlay so the next frame renders the component. */
    private function clearOverlayState(): void
    {
        $this->nativeHasError = false;
        $this->dumpException = null;
        $this->errorException = null;
        $this->overlayCallbackIds = [];
    }

    /** Overlay "Go back" — leave the broken screen for the one below it. */
    public function __overlayBack(): void
    {
        $this->clearOverlayState();
        $this->back();
    }

    /** Overlay "Try again" / "Continue" — dismiss and re-render in place. */
    public function __overlayDismiss(): void
    {
        $this->clearOverlayState();
    }

    public function __overlaySetFontSize(float $size): void
    {
        $this->overlayFontSize = (int) max(6, min(40, $size));

        if ($this->dumpException) {
            $this->renderDumpScreen($this->dumpException);
        } elseif ($this->errorException) {
            $this->renderErrorScreen($this->errorException);
        }
    }

    // ── Hot reload ──────────────────────────────────

    protected function flushCompiledViews(): void
    {
        $viewPath = storage_path('framework/views');

        if (is_dir($viewPath)) {
            foreach (glob("{$viewPath}/*.php") as $file) {
                // Skip .blade.php source files — these are created by
                // Laravel's createBladeViewFromString() for inline component
                // views (e.g. self-closing components returning ''). Deleting
                // them causes "View [hash] not found" errors.
                if (str_ends_with($file, '.blade.php')) {
                    continue;
                }

                @unlink($file);
            }
        }

        // Critical: clear stat cache AFTER deleting files so PHP sees
        // the deletions. Long-running processes cache stat() results,
        // and Blade's isExpired() uses file_exists() / filemtime().
        clearstatcache();

        // Clear the view finder cache so Blade re-discovers templates
        if (function_exists('app') && app()->bound('view')) {
            app('view')->getFinder()->flush();
        }

        // Reset OPcache if available — the long-running process may
        // have cached bytecode for the old compiled views
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }
    }

    // ── Declarative navigation ────────────────────

    public function __navigate(string $key): void
    {
        $config = $this->nativeCallbacks->resolveNavigation($key);

        if ($config === null) {
            return;
        }

        match ($config['type']) {
            'back' => $this->back(),
            'replace' => $this->replace($config['uri'] ?? '', $config['data'] ?? []),
            'exitToWeb' => $this->exitToWeb($config['uri'] ?? ''),
            default => $this->navigate($config['uri'] ?? '', $config['data'] ?? []),
        };

        if (($config['transition'] ?? null) !== null) {
            $this->transition(Transition::from($config['transition']));
        }
    }

    // ── Model binding ──────────────────────────────

    /**
     * Apply an externally supplied state update through the shared pipeline.
     *
     * @throws LockedPropertyException when the root property has #[Locked]
     *
     * @see Locked
     */
    public function __syncProperty(string $property, mixed $value): void
    {
        ComponentState::set($this, $property, $value);
    }

    /**
     * Run a `$property = <literal>` handler (CallbackRegistry::parse()).
     * The value was a literal in the view. It goes through the same state
     * pipeline as a model sync, so #[Locked] and the updating/updated
     * hooks apply. Extra arguments a UI event appends are ignored.
     *
     * @internal
     */
    public function __assignProperty(string $property, mixed $value = null): void
    {
        if ($this->handlerProperty($property)) {
            ComponentState::set($this, $property, $value);
        }
    }

    /**
     * Run a `$property = !$property` handler (CallbackRegistry::parse()).
     *
     * @internal
     */
    public function __toggleProperty(string $property): void
    {
        if (! $this->handlerProperty($property)) {
            return;
        }

        $current = $this->{$property} ?? null;

        if (! is_bool($current)) {
            $this->reportInvalidHandler(InvalidHandlerException::notBool($this, $property, $current));

            return;
        }

        ComponentState::set($this, $property, ! $current);
    }

    /** Whether a handler may set this property. Reports it when not. */
    private function handlerProperty(string $property): bool
    {
        $settable = property_exists($this, $property)
            && ($reflection = new \ReflectionProperty($this, $property))->isPublic()
            && ! $reflection->isStatic();

        if (! $settable) {
            $this->reportInvalidHandler(InvalidHandlerException::property($this, $property));
        }

        return $settable;
    }

    /**
     * A handler that cannot run: thrown while debugging, so the error
     * screen names it, and logged otherwise. Never silently dropped.
     */
    final protected function reportInvalidHandler(InvalidHandlerException $e): void
    {
        if (config('app.debug')) {
            throw $e;
        }

        NativeRouter::debugLog($e->getMessage());
        error_log('NativePHP: '.$e->getMessage());
    }

    /**
     * `native:model` and `@change` on the same element: sync the property
     * exactly as `native:model` alone does, then call the authored handler
     * with the same value, exactly as `@change` alone would.
     *
     * The handler runs even when the sync throws (a ValidationException
     * from an updated*() hook, a #[Locked] property), because the element's
     * value changed either way. Each step is its own interaction, so
     * ValidatesInput keeps the messages from both.
     */
    public function __syncPropertyThen(string $property, string $handler, mixed $value): void
    {
        try {
            $this->__invokeInteraction('__syncProperty', [$property, $value]);
        } finally {
            $callback = CallbackRegistry::parse($handler);

            if (method_exists($this, $callback['method'])) {
                $this->__invokeInteraction($callback['method'], [...$callback['args'], $value]);
            } else {
                $this->reportInvalidHandler(InvalidHandlerException::unknown($this, $callback['method']));
            }
        }
    }

    /** @internal State pipeline hook dispatch, scoped inside the component. */
    final public function __invokeStateHook(string $method, array $parameters): void
    {
        if (method_exists($this, $method)) {
            $this->{$method}(...$parameters);
        }
    }

    /** @internal State pipeline computed-cache invalidation. */
    final public function __forgetComputedAfterStateMutation(): void
    {
        $this->computedCache = [];
    }

    // ── Child components (nested <native:*> component tags) ──

    /**
     * Live child component instances mounted by this component's render,
     * keyed by stable identity: the tag's explicit `key` attribute when
     * given, else tag name + occurrence index within this render. Reused
     * across frames so a child's own (non-prop) state persists.
     *
     * @var array<string, NativeComponent>
     */
    protected array $nativeChildComponents = [];

    /** Per-tag occurrence counters for the current render frame. */
    private array $nativeChildTagOccurrences = [];

    /** Identities mounted during the current render frame. */
    private array $nativeChildComponentsSeen = [];

    /** The component that mounted this one, or null for a screen. */
    protected ?NativeComponent $nativeParentComponent = null;

    /**
     * Tag-level event bindings from `@event="method(...)"` attributes on
     * THIS component's mounting tag: event name → parent-method expression.
     * Refreshed on every parent render (the binding may interpolate loop
     * data). Consumed by emit().
     *
     * @var array<string, string>
     */
    protected array $nativeChildEventBindings = [];

    /**
     * #[Memo]: what this child rendered from at its last render (memoState()),
     * or null when it must render (never rendered, or state not comparable).
     *
     * @var array{0: array<string, mixed>, 1: array<string, string>, 2: array<string, mixed>, 3: int}|null
     */
    private ?array $nativeMemoState = null;

    /** #[Memo]: that state serialised, kept only when it holds an object that could change in place. */
    private ?string $nativeMemoSerialized = null;

    /**
     * #[Memo]: the top-level elements this child built at its last render.
     *
     * @var list<Element>|null
     */
    private ?array $nativeMemoRoots = null;

    /** @var array<class-string, bool> Which component classes carry #[Memo] */
    private static array $nativeMemoClasses = [];

    /** @var array<class-string, array<string, \ReflectionProperty>> */
    private static array $nativePublicProperties = [];

    /** @var array<class-string, array<string, \ReflectionProperty|null>> */
    private static array $nativeChildPropMatches = [];

    /**
     * Start a render frame's child bookkeeping: occurrence counters restart
     * so unkeyed identities stay positional, and the seen-set is cleared
     * for the end-of-frame unmount reconciliation.
     */
    private function beginChildComponentFrame(): void
    {
        $this->nativeChildTagOccurrences = [];
        $this->nativeChildComponentsSeen = [];
    }

    /**
     * Unmount and drop every child whose identity was present last frame
     * but absent from the one just rendered.
     */
    private function endChildComponentFrame(): void
    {
        foreach ($this->nativeChildComponents as $identity => $child) {
            if (! isset($this->nativeChildComponentsSeen[$identity])) {
                $child->unmount();
                unset($this->nativeChildComponents[$identity]);
            }
        }
    }

    /**
     * Mount (or re-render) the child component registered for `$tag` at the
     * collector's current tree position. Called by NativeElementCollector
     * when a `<native:*>` tag resolves through the ComponentRegistry.
     *
     * Lifecycle per identity: new → instantiate, assign props, mount(),
     * render; existing → assign fresh props (its own non-prop state
     * persists), render. Attributes that don't match a public property on
     * the child are ignored. Children never get a runLoop — they are
     * render-and-event participants inside the owning screen's loop.
     *
     * @internal invoked by NativeElementCollector::mountComponent()
     */
    public function mountChildComponent(string $tag, array $attrs): void
    {
        $class = ComponentRegistry::resolve($tag);

        if ($class === null) {
            throw new \RuntimeException("No child component registered for <native:{$tag}>.");
        }

        // Identity: explicit `key` attribute wins; otherwise tag name +
        // occurrence index within this parent's render.
        $key = $attrs['key'] ?? null;
        unset($attrs['key']);

        if ($key !== null) {
            $identity = $tag.'|key:'.$key;
        } else {
            $index = $this->nativeChildTagOccurrences[$tag] ?? 0;
            $this->nativeChildTagOccurrences[$tag] = $index + 1;
            $identity = $tag.'|i:'.$index;
        }

        // `@event="method(...)"` tag bindings arrive as `_event-*` attrs.
        $bindings = [];
        foreach ($attrs as $attrName => $value) {
            if (str_starts_with($attrName, '_event-')) {
                $bindings[substr($attrName, 7)] = (string) $value;
                unset($attrs[$attrName]);
            }
        }

        $child = $this->nativeChildComponents[$identity] ?? null;

        // A reused identity now resolving to a different class (registry
        // changed, or a keyed slot renders another component) is a fresh
        // mount, not a prop update.
        if ($child !== null && get_class($child) !== $class) {
            $child->unmount();
            $child = null;
        }

        $isNew = $child === null;

        if ($isNew) {
            $child = new $class;
            $child->nativeCallbacks = new CallbackRegistry(
                ($parentScope = $this->nativeCallbacks->scope()) === ''
                    ? $identity
                    : $parentScope.'>'.$identity
            );
            $child->nativeParentComponent = $this;
            if ($this->nativeRouter !== null) {
                $child->setRouter($this->nativeRouter);
            }
            $child->registerNativeEventListeners();
            $this->nativeChildComponents[$identity] = $child;
        }

        $child->nativeChildEventBindings = $bindings;
        $this->applyChildProps($child, $attrs);
        $this->nativeChildComponentsSeen[$identity] = true;

        if ($isNew) {
            $child->mountComponent();
        }

        $this->renderChild($child, $isNew);
    }

    /**
     * Render a mounted child in place, or for a #[Memo] child whose props and
     * state are what they were at its last render, put back the elements it
     * built then. Skipping the render skips its Blade view, its element
     * building and its nested children; the elements re-attached are the same
     * instances, so toArray() emits the same nodes, ids and callbacks.
     */
    private function renderChild(NativeComponent $child, bool $isNew): void
    {
        if (! $child->rendersMemoized() || NativeElementCollector::isStreaming()) {
            $child->renderAsChild();

            return;
        }

        if (! $isNew && $child->nativeMemoRoots !== null && $child->memoUnchanged()) {
            foreach ($child->nativeMemoRoots as $root) {
                NativeElementCollector::attachElement($root);
            }

            return;
        }

        $roots = NativeElementCollector::captureRoots(fn () => $child->renderAsChild());

        foreach ($roots as $root) {
            NativeElementCollector::attachElement($root->markReusedAsBuilt());
        }

        // Taken after the render, so state the render itself settles counts
        // as the baseline for the next frame.
        $child->nativeMemoRoots = $roots;
        $child->rememberMemoState();
    }

    /** Whether this component's class opts in to #[Memo]. */
    private function rendersMemoized(): bool
    {
        return self::$nativeMemoClasses[static::class] ??= (new \ReflectionClass($this))->getAttributes(Memo::class) !== [];
    }

    /**
     * What this component renders from: its public properties (its props and
     * its own state), its @event bindings, the same for every nested child, and
     * the force-full-frame epoch (a region reset or hot reload drops every memo).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: array<string, mixed>, 3: int}
     */
    private function memoState(): array
    {
        $children = [];
        foreach ($this->nativeChildComponents as $identity => $child) {
            $children[$identity] = $child->memoState();
        }

        return [
            $this->getPublicProperties(),
            $this->nativeChildEventBindings,
            $children,
            nativephp_force_full_frame_epoch(),
        ];
    }

    /**
     * Record what this #[Memo] child rendered from, to compare the next frame
     * against. Arrays and scalars compare with ===. State holding an object (an
     * enum aside) compares as a serialised copy instead, which catches an object
     * changed in place and matches an equal fresh instance. State that can't be
     * serialised (a closure, a resource) isn't recorded, so the child renders
     * every frame.
     */
    private function rememberMemoState(): void
    {
        $state = $this->memoState();
        $this->nativeMemoState = $state;
        $this->nativeMemoSerialized = null;

        if (! self::holdsMutableObject($state)) {
            return;
        }

        try {
            $this->nativeMemoSerialized = serialize($state);
        } catch (\Throwable) {
            $this->nativeMemoState = null;
        }
    }

    /** Whether this #[Memo] child's state is what it was at its last render. */
    private function memoUnchanged(): bool
    {
        if ($this->nativeMemoState === null) {
            return false;
        }

        $state = $this->memoState();

        // Plain values compare as they are. State holding objects compares by
        // value instead: `===` would miss an object mutated in place, and
        // would re-render a child handed an equal but fresh instance each frame.
        if ($this->nativeMemoSerialized === null) {
            return $state === $this->nativeMemoState;
        }

        try {
            return serialize($state) === $this->nativeMemoSerialized;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param  array<array-key, mixed>  $values */
    private static function holdsMutableObject(array $values): bool
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                if (self::holdsMutableObject($value)) {
                    return true;
                }
            } elseif (is_object($value) && ! $value instanceof \UnitEnum) {
                return true;
            }
        }

        return false;
    }

    /**
     * Render this component as a nested child: open a collector scope (so
     * callbacks and further component tags belong to this instance), reset
     * the per-frame computed cache, run render(), and reconcile this
     * component's own children afterwards. Elements emit into the parent's
     * tree at the mounting tag's position.
     */
    protected function renderAsChild(): void
    {
        $scope = NativeElementCollector::beginComponentScope($this->nativeCallbacks, $this);
        $this->beginChildComponentFrame();
        $this->resetComputedCache();

        try {
            $result = $this->render();

            if ($result instanceof View) {
                // The child-scope guard in fromView() emits in place.
                $this->fromView($result);
            } elseif ($result !== NativeElementCollector::scopeMarker()) {
                // render() built a programmatic Element tree — attach it,
                // pinned to this child's registry (toArray() propagates the
                // pin to descendants) so its callbacks dispatch back here.
                NativeElementCollector::attachElement(
                    $result->ownCallbacks($this->nativeCallbacks)
                );
            }

            $this->endChildComponentFrame();
        } finally {
            NativeElementCollector::endComponentScope($scope);
        }
    }

    /**
     * Assign the mounting tag's attributes to the child's declared props —
     * a prop is any public non-static property matching the attribute name
     * (exact, or camelCase of a kebab-case attr). Scalar values are coerced
     * to the property's builtin type; unmatched attributes are ignored.
     */
    private function applyChildProps(NativeComponent $child, array $attrs): void
    {
        foreach ($attrs as $attrName => $value) {
            // Collector-internal leftovers are never props.
            if (str_starts_with($attrName, 'native-') || str_starts_with($attrName, '_')) {
                continue;
            }

            $property = self::matchChildProp($child::class, (string) $attrName);

            if ($property === null) {
                continue;
            }

            $type = $property->getType();
            if ($type instanceof \ReflectionNamedType && $type->isBuiltin() && is_scalar($value)) {
                $value = match ($type->getName()) {
                    'int' => (int) $value,
                    'float' => (float) $value,
                    'string' => (string) $value,
                    'bool' => (bool) $value,
                    default => $value,
                };
            }

            $property->setValue($child, $value);
        }
    }

    /**
     * Resolve an attribute name to the child's public prop, if declared. Cached
     * per class and attribute: every child tag in a list resolves the same
     * attributes on every frame.
     *
     * @param  class-string<NativeComponent>  $class
     */
    private static function matchChildProp(string $class, string $attrName): ?\ReflectionProperty
    {
        if (array_key_exists($attrName, self::$nativeChildPropMatches[$class] ?? [])) {
            return self::$nativeChildPropMatches[$class][$attrName];
        }

        $props = self::publicPropertiesOf($class);
        $match = null;
        foreach (array_unique([$attrName, Str::camel($attrName)]) as $candidate) {
            if (isset($props[$candidate])) {
                $match = $props[$candidate];
                break;
            }
        }

        return self::$nativeChildPropMatches[$class][$attrName] = $match;
    }

    /**
     * The component owning a callback id: this instance when its own
     * registry resolves it, else the first descendant that does. The global
     * id counter guarantees ids never collide across components, so at most
     * one owner exists; foreign/stale ids resolve to null and are dropped.
     */
    protected function findCallbackOwner(int $callbackId): ?NativeComponent
    {
        if ($callbackId !== 0
            && isset($this->nativeCallbacks)
            && $this->nativeCallbacks->resolve($callbackId) !== null) {
            return $this;
        }

        foreach ($this->nativeChildComponents as $child) {
            if (($owner = $child->findCallbackOwner($callbackId)) !== null) {
                return $owner;
            }
        }

        return null;
    }

    /** The screen at the root of this component's parent chain. */
    protected function rootScreen(): NativeComponent
    {
        $component = $this;
        while ($component->nativeParentComponent !== null) {
            $component = $component->nativeParentComponent;
        }

        return $component;
    }

    /**
     * Queue a component event for delivery after the current interaction.
     *
     * Delivery happens after the current action returns, leaving time for the
     * returned event to be narrowed with ->self() or ->to(Component::class).
     */
    public function dispatch(string $event, mixed ...$params): ComponentEvent
    {
        $dispatch = new ComponentEvent($event, $params);
        $this->rootScreen()->nativePendingComponentEvents[] = [
            'source' => $this,
            'event' => $dispatch,
        ];

        return $dispatch;
    }

    /** @internal Flush events queued during the preceding interaction. */
    public function flushDispatchedEvents(): void
    {
        $root = $this->rootScreen();

        if ($root !== $this) {
            $root->flushDispatchedEvents();

            return;
        }

        if ($this->nativeFlushingComponentEvents) {
            return;
        }

        $this->nativeFlushingComponentEvents = true;

        try {
            while ($queued = array_shift($this->nativePendingComponentEvents)) {
                $source = $queued['source'];
                $event = $queued['event'];

                $this->nativeDispatchedComponentEvents[] = $event->serialize();

                // Nothing ever cleared this, and a native screen holds one PHP
                // request open for its whole life — so on a screen somebody
                // leaves open it is every payload ever delivered, held for
                // hours. A #[Poll(1)] dispatching once a tick reaches it in
                // minutes. Keep a bounded window instead.
                if (count($this->nativeDispatchedComponentEvents) > self::MAX_RECORDED_DISPATCHES) {
                    array_shift($this->nativeDispatchedComponentEvents);
                }

                $this->deliverComponentEvent($source, $event);
            }
        } finally {
            $this->nativeFlushingComponentEvents = false;
        }
    }

    /**
     * @internal Test-harness and runloop introspection of flushed events.
     *
     * @return list<array{name: string, params: array, self?: bool, component?: string}>
     */
    public function dispatchedEvents(): array
    {
        return $this->rootScreen()->nativeDispatchedComponentEvents;
    }

    private function deliverComponentEvent(NativeComponent $source, ComponentEvent $event): void
    {
        if ($event->isSelfOnly()) {
            $source->invokeComponentEventListener($event->name(), $event->params());

            return;
        }

        if (($target = $event->target()) !== null) {
            foreach ($this->componentTree() as $component) {
                $matches = $target instanceof NativeComponent
                    ? $component === $target
                    : is_a($component, $target);

                if ($matches) {
                    $component->invokeComponentEventListener($event->name(), $event->params());
                }
            }

            return;
        }

        // Native component events bubble from their source through its parent
        // chain, preserving parent-first component event bubbling.
        $source->invokeComponentEventListener($event->name(), $event->params());

        $parent = $source->nativeParentComponent;
        if ($parent !== null && isset($source->nativeChildEventBindings[$event->name()])) {
            $this->invokeChildEventBinding($parent, $source->nativeChildEventBindings[$event->name()], $event->params());
        }

        for ($ancestor = $parent; $ancestor !== null; $ancestor = $ancestor->nativeParentComponent) {
            $ancestor->invokeComponentEventListener($event->name(), $event->params());
        }
    }

    /** @return \Generator<int, NativeComponent> */
    private function componentTree(): \Generator
    {
        yield $this;

        foreach ($this->nativeChildComponents as $child) {
            yield from $child->componentTree();
        }
    }

    /**
     * Emit a component event up the ancestor chain (child → parent → … →
     * screen). Delivery, per ancestor:
     *
     *   1. Tag-level: an `@event-name="method(...)"` attribute on THIS
     *      component's mounting tag invokes that method on the direct
     *      parent, with the expression's bound arguments first and the
     *      emit arguments appended.
     *   2. Method-level: a `#[On('event-name')]` listener on any ancestor
     *      receives the emit arguments.
     *
     * The event bubbles to ALL listening ancestors — there is no
     * stopPropagation. Emitting from a screen (no ancestors) is a no-op.
     * The runloop re-renders after the dispatch that triggered the emit,
     * so state changes in handlers paint on the next frame.
     */
    public function emit(string $event, mixed ...$args): void
    {
        $parent = $this->nativeParentComponent;

        if ($parent !== null && isset($this->nativeChildEventBindings[$event])) {
            $this->invokeChildEventBinding($parent, $this->nativeChildEventBindings[$event], $args);
        }

        for ($ancestor = $parent; $ancestor !== null; $ancestor = $ancestor->nativeParentComponent) {
            $ancestor->invokeComponentEventListener($event, $args);
        }
    }

    /**
     * Fire this component's `#[On('event-name')]` listeners for a component
     * event, if any are declared. The attribute stores string names with the
     * `native:` prefix (see Attributes\On), so both spellings are checked.
     * A `when` filter is matched against the named arguments of the event.
     */
    protected function invokeComponentEventListener(string $event, array $args): void
    {
        foreach ($this->matchingListenerMethods($this->nativeListenersFor($event), $args) as $method) {
            if (! method_exists($this, $method)) {
                continue;
            }

            // An #[On] listener names itself through the attribute, so it is
            // never remote input. ActionSource::ComponentEvent is unguarded
            // for that reason: a listener may be protected, and may
            // legitimately be named updatedFoo().
            $this->runAction($method, $args, ActionSource::ComponentEvent);
        }
    }

    /**
     * Run an `@event="..."` binding from a child's mounting tag on its
     * parent: a method with the binding's arguments first and the event's
     * after, or a property handler (`$open = false`), which takes none of
     * the event's. A binding the parent cannot run is reported.
     */
    private function invokeChildEventBinding(NativeComponent $parent, string $expression, array $params): void
    {
        $binding = CallbackRegistry::parse($expression);
        $method = $binding['method'];

        if ($method === CallbackRegistry::ASSIGN || $method === CallbackRegistry::TOGGLE) {
            $parent->__runHandler(fn () => $parent->{$method}(...$binding['args']));

            return;
        }

        if (! method_exists($parent, $method)) {
            $parent->reportInvalidHandler(InvalidHandlerException::unknown($parent, $method));

            return;
        }

        $parent->runAction($method, [...$binding['args'], ...$params], ActionSource::ParentBinding);
    }

    // ── Action invocation ───────────────────────────

    /**
     * The one way the framework invokes a developer's action method. Every
     * framework-initiated call goes through here: a tap and the other UI
     * interactions, a #[Poll] tick, a native event, a component event, a
     * parent's `@event` tag binding, a search query, a virtual window range,
     * a text selection, a drag end.
     *
     * Do not call `$this->$method(...)` directly from a new path. Adding a
     * path means adding an {@see ActionSource} case, deciding its
     * {@see ActionSource::guarded()} answer, and calling this.
     *
     * It applies the callable guard and then hands over to the overridable
     * {@see callAction()}. The guard runs here, before the hook, so that an
     * override cannot drop it: whatever callAction() does, a name that a
     * template or the device chose has already been held to
     * {@see ComponentMethodInvoker::assertCallable()}. A name the developer
     * chose by writing an attribute (#[Poll], a component #[On]) skips the
     * guard, so those methods may be protected. A name and arguments chosen
     * outside the app ({@see ActionSource::Remote}) are also held to
     * {@see ComponentMethodInvoker::assertRemoteCallable()} here, for the
     * same reason.
     *
     * callAction() runs inside {@see __runHandler()}, again here rather than
     * in the hook, so ValidatesInput sees every action whether or not an
     * override of callAction() calls parent. Runloop extensions'
     * aroundAction() runs inside it as well.
     *
     * Private on purpose, so nothing can override it. It is called on other
     * instances too (`emit()` runs it on the parent), which private allows
     * because it is declared on this class.
     *
     * Callers check `method_exists()` first; that check stays with them,
     * because `emit()` runs it against the parent instance.
     *
     * Three nearby invocations are deliberately NOT routed through here:
     *
     *  - `fireNativeCallback()`'s `call_user_func()`. That invokes a bound
     *    closure or an invokable class, not a named method, so there is no
     *    name to resolve and no method attributes to read.
     *  - `#[Computed]` getters, via `__get()`. Pure memoized reads evaluated
     *    while rendering. Not actions.
     *  - `updated{Property}` hooks, via `__invokeStateHook()`. A side effect
     *    of a property write rather than an interaction in its own right.
     *
     * Framework-owned callbacks that templates register (`__navigate`,
     * `__syncProperty` and the navigation helpers) are dispatched by
     * {@see __invokeInteraction()} before reaching here, as they are not
     * developer actions.
     */
    private function runAction(string $method, array $args, ActionSource $source): mixed
    {
        if ($source->guarded()) {
            ComponentMethodInvoker::assertCallable($this, $method);
        }

        if ($source->isRemote()) {
            ComponentMethodInvoker::assertRemoteCallable($this, $method, $args);
        }

        // Runloop extensions wrap the call only now, once the guards above
        // have passed, so a refused call never reaches one. The first
        // registered is the outermost. $next takes no arguments, so no
        // extension can swap in a method or arguments the guards did not see.
        $next = fn () => $this->callAction($method, $args, $source);

        foreach (array_reverse(self::$nativeExtensions) as $extension) {
            $inner = $next;
            $next = fn () => $extension->aroundAction($this, $method, $args, $source, $inner);
        }

        // Extensions run inside __runHandler() too, so a ValidationException
        // from a method body an extension runs itself reaches ValidatesInput
        // the same way as one from callAction().
        return $this->__runHandler($next, $method);
    }

    /**
     * Run a developer's action method. Override it to wrap every
     * framework-initiated call at once (a tap, a poll, an event); the
     * {@see ActionSource} tells you which kind of call it is.
     *
     * By the time this runs the method name has already passed the callable
     * guard where its source needs one, so an override that never calls
     * parent cannot widen what remote input reaches. Call parent to keep
     * container injection and implicit model / enum binding of the arguments.
     *
     * @param  string  $method  Method to call. It exists, and is callable for this source.
     * @param  array  $args  Arguments, resolved with container injection and
     *                       implicit model / enum binding. Not for
     *                       {@see ActionSource::Remote}: something outside
     *                       the app chose those, so they are passed as they are.
     * @param  ActionSource  $source  What triggered the call.
     * @return mixed The return value. {@see ActionSource::SearchQuery} depends on it.
     */
    protected function callAction(string $method, array $args, ActionSource $source): mixed
    {
        if ($source->isRemote()) {
            return (new \ReflectionMethod($this, $method))->invokeArgs($this, array_values($args));
        }

        return ComponentMethodInvoker::invokeLifecycle($this, $method, $args);
    }

    // ── Event dispatch ──────────────────────────────

    protected function dispatchUiEvent(array $event): void
    {
        $callbackId = (int) ($event['callback_id'] ?? 0);

        // Child components own their callbacks. When this registry misses,
        // walk the child instances (recursively) and dispatch on the owner
        // — so `@tap` inside a child calls the child's method with the
        // child as $this, and `native:model` syncs the child's property.
        // Ids no component owns are dropped, exactly as before.
        $owner = $this->findCallbackOwner($callbackId);

        // A runloop extension may have registered callbacks of its own
        // on a component. Ids are derived from expressions, and an
        // extension's could come from outside the app, so one could be made
        // to equal a callback the screen owns, or one another extension
        // registered. An id more than one scope claims is dropped rather
        // than guessed at.
        $claims = $this->extensionCallbackClaims($callbackId);

        if ($claims !== []) {
            if ($owner !== null || count($claims) > 1) {
                NativeRouter::debugLog("callback id [{$callbackId}] is claimed by more than one scope, dropped.");

                return;
            }

            [$component, $handler] = $claims[0];
            $arguments = $this->uiEventArgs($event);
            $component->__runHandler(fn () => $handler(...$arguments));
            $component->flushDispatchedEvents();

            return;
        }

        if ($owner === null) {
            return;
        }

        if ($owner !== $this) {
            $owner->dispatchUiEvent($event);

            return;
        }

        $callback = $this->nativeCallbacks->resolve($callbackId);

        if ($callback === null) {
            return;
        }

        $method = $callback['method'];
        $args = $callback['args'];

        if (! method_exists($this, $method)) {
            $this->reportInvalidHandler(InvalidHandlerException::unknown($this, $method));

            return;
        }

        $eventArgs = $this->uiEventArgs($event);

        // Dispatch path forks based on callback kind. Default kind
        // (null) is fire-and-forget — return value is discarded.
        // `search_query` kind captures the `array` return into
        // `$pendingSearchResults`, which the next publish reads as
        // the new `nav_search_items` corpus.
        $kind = $this->nativeCallbacks->kind($event['callback_id'] ?? 0);

        if ($kind === 'search_query') {
            $result = $this->invokeUiInteraction($method, [...$args, ...$eventArgs], ActionSource::SearchQuery);
            if (is_array($result)) {
                $this->pendingSearchResults = array_values($result);
            }

            return;
        }

        // 'virtual_window' callbacks ride on the TEXT_CHANGE event format
        // (the C extension parses payloads by event type — reusing
        // TEXT_CHANGE keeps the extension untouched). Native packs
        // "from,to" as the text; we decode and pass two ints.
        if ($kind === 'virtual_window') {
            $payload = $event['text'] ?? '';
            $parts = explode(',', $payload, 2);
            $from = (int) ($parts[0] ?? 0);
            $to = (int) ($parts[1] ?? 0);
            $this->invokeUiInteraction($method, [...$args, $from, $to], ActionSource::VirtualWindow);

            return;
        }

        // 'drag_end' callbacks (gesture-area `@dragEnd`) also ride the
        // TEXT_CHANGE format: native packs the final pan translation as
        // "x,y" (points); we decode and pass two floats.
        if ($kind === 'drag_end') {
            $parts = explode(',', $event['text'] ?? '', 2);
            $x = (float) ($parts[0] ?? 0);
            $y = (float) ($parts[1] ?? 0);
            $this->invokeUiInteraction($method, [...$args, $x, $y], ActionSource::DragEnd);

            return;
        }

        // 'text_selection' callbacks (registered by text-input elements
        // for `@selectionChange`) also ride the TEXT_CHANGE format.
        // Native packs "{start},{end}\x1F{text}": the selection header
        // sits before the FIRST U+001F unit separator, the input's full
        // text after it (the text may itself contain U+001F — only the
        // first one is structural). Offsets are Unicode code points into
        // the text with 0 <= start <= end; caret == (start === end). A
        // malformed header degrades to the whole payload as text with a
        // caret at its end, so the handler still sees what was typed.
        if ($kind === 'text_selection') {
            $payload = $event['text'] ?? '';
            $sep = strpos($payload, "\x1F");
            $header = $sep === false ? '' : substr($payload, 0, $sep);

            if ($sep !== false && preg_match('/^(\d+),(\d+)$/', $header, $m) === 1) {
                $text = substr($payload, $sep + 1);
                $length = mb_strlen($text, 'UTF-8');
                $start = min((int) $m[1], $length);
                $end = min((int) $m[2], $length);
                if ($start > $end) {
                    [$start, $end] = [$end, $start];
                }
            } else {
                $text = $payload;
                $start = $end = mb_strlen($text, 'UTF-8');
            }

            $this->invokeUiInteraction($method, [...$args, $text, $start, $end], ActionSource::TextSelection);

            return;
        }

        $this->invokeUiInteraction($method, [...$args, ...$eventArgs], ActionSource::Interaction);
    }

    /** The value a UI event carries, as the arguments appended to a callback's own. */
    private function uiEventArgs(array $event): array
    {
        return match ($event['type'] ?? -1) {
            2, 4 => [$event['text'] ?? ''],                      // TEXT_CHANGE, SUBMIT
            3, 10 => [(bool) ($event['value'] ?? false)],          // TOGGLE_CHANGE, CHECKBOX_CHANGE
            9 => [(float) ($event['value'] ?? 0.0)],           // SLIDER_CHANGE
            11, 12 => [(string) ($event['value'] ?? '')],           // RADIO_CHANGE, SELECT_CHANGE
            13 => [(int) ($event['value'] ?? 0)],               // TAB_CHANGE
            default => [],                                           // PRESS, LONG_PRESS, SHEET_DISMISS
        };
    }

    /**
     * Every runloop extension's handler for the id, on any component in
     * this one's tree, as `[component, handler]`. More than one is a clash.
     *
     * @return list<array{0: NativeComponent, 1: \Closure}>
     */
    private function extensionCallbackClaims(int $callbackId): array
    {
        if ($callbackId === 0 || self::$nativeExtensions === []) {
            return [];
        }

        $claims = [];

        foreach ($this->componentTree() as $component) {
            foreach (self::$nativeExtensions as $extension) {
                if (($handler = $extension->resolveCallback($component, $callbackId)) !== null) {
                    $claims[] = [$component, $handler];
                }
            }
        }

        return $claims;
    }

    private function invokeUiInteraction(string $method, array $parameters, ActionSource $source): mixed
    {
        $result = $this->__invokeInteraction($method, $parameters, $source);
        $this->flushDispatchedEvents();

        return $result;
    }

    /**
     * @internal The single interaction entry point shared by the device
     *           runloop and the test harness, so both accept the same methods.
     *           Pass {@see ActionSource::Remote} for a call whose name and
     *           arguments came from outside the app.
     */
    public function __invokeInteraction(
        string $method,
        array $parameters,
        ActionSource $source = ActionSource::Interaction,
    ): mixed {
        // A remote call goes straight to the chokepoint: something outside
        // the app chose the name, so none of the shortcuts below apply.
        if ($source->isRemote()) {
            return $this->runAction($method, $parameters, $source);
        }

        $internalCallbacks = [
            '__navigate',
            '__overlayBack',
            '__overlayDismiss',
            '__overlaySetFontSize',
            '__syncProperty',
            '__syncPropertyThen',
            CallbackRegistry::ASSIGN,
            CallbackRegistry::TOGGLE,
        ];

        // Direct template navigation remains supported for compatibility.
        // New templates should prefer @navigate; component PHP can continue
        // calling these methods normally.
        $navigationCallbacks = [
            'navigate',
            'back',
            'replace',
            'exitToWeb',
            'emit',
        ];

        if (in_array($method, [...$internalCallbacks, ...$navigationCallbacks], true)) {
            return $this->__runHandler(fn () => $this->{$method}(...$parameters));
        }

        return $this->runAction($method, $parameters, $source);
    }

    /**
     * @internal Run one handler of this component: every action that
     *           {@see runAction()} invokes, plus the handlers that don't go
     *           through it (a native:model sync and the other framework
     *           callbacks, an `->on()` closure listener, a fluent native
     *           callback, a parent's assign/toggle binding and a system
     *           back). ValidatesInput keeps a ValidationException in this
     *           component's bag here, whichever component triggered it.
     *
     *           A ValidationException that leaves a handler here, on a
     *           component without the trait, is marked so that a
     *           component further out with the trait (a child whose
     *           emit() ran this listener) lets it reach the overlay.
     *
     *           runAction() names the method it runs, and its #[Renderless]
     *           is read here from that name, which the hint also learns.
     *           A closure has no name, so a turn with one names none.
     */
    public function __runHandler(\Closure $handler, string $method = ''): mixed
    {
        // Each handler starts out with its own answer, from #[Renderless].
        // Nested ones keep theirs, which the screen hears as each ends,
        // and one that throws, or keeps failed validation, asks too.
        $outer = $this->nativeSkipsRender;
        $this->nativeSkipsRender = $method !== '' && self::isRenderless($this, $method);
        $skips = false;

        try {
            $result = $handler();
            $skips = $this->nativeSkipsRender;

            return $result;
        } catch (ValidationException $exception) {
            if (! self::validationLeftUnkept($exception) && $this->keepValidationErrors($exception)) {
                return null;
            }

            self::$nativeUnkeptValidation ??= new \WeakMap;
            self::$nativeUnkeptValidation[$exception] = true;

            throw $exception;
        } finally {
            $this->nativeSkipsRender = $outer;
            $skips ? $this->noteRenderless() : $this->askForFrame($method);
        }
    }

    /**
     * Keep the errors of a failed validation that a handler threw, and say
     * whether this component kept them. ValidatesInput puts them in its
     * bag, for its view to show. Without it, they reach the overlay.
     *
     * @internal
     */
    protected function keepValidationErrors(ValidationException $exception): bool
    {
        return false;
    }

    /**
     * Keep the frame on screen after the handler that runs now, as the
     * #[Renderless] attribute does, for a method that decides as it
     * runs. Outside a handler, such as mount(), it does nothing.
     */
    public function skipRender(): void
    {
        if ($this->nativeSkipsRender !== null) {
            $this->nativeSkipsRender = true;
        }
    }

    /**
     * Whether this screen keeps the frame it shows, as all that ran since its
     * last frame was renderless, and nothing else asked for a frame. It is
     * what the loops and the test harness ask first. Asking settles it.
     *
     * Only while the native side still holds the last frame that this
     * screen published, so not after a reset, a full frame request
     * or an overlay, nor ever under Jump, as it sends them all.
     */
    protected function keepsNativeFrame(): bool
    {
        $keeps = $this->nativeKeepsFrame === true
            && $this->nativePendingComponentEvents === []
            && ! $this->nativeHasError
            && $this->nativeSideHolds($this->publishedFrame, nativephp_force_full_frame_epoch());

        $this->nativeKeepsFrame = null;

        return $keeps;
    }

    /** Note in this screen's turn that something ran which needs no frame. What asks for one wins. */
    private function noteRenderless(): void
    {
        $this->rootScreen()->nativeKeepsFrame ??= true;
    }

    /** Ask for this screen's next frame, for a handler, a timer or an extension. */
    private function askForFrame(string $method = ''): void
    {
        $screen = $this->rootScreen();
        $screen->nativeKeepsFrame = false;

        if (RenderHints::enabled()) {
            RenderHints::asked($screen, static::class, $method);
        }
    }

    /**
     * Whether a method carries #[Renderless], read once per method
     * of its class, by instance as the other attributes are, so
     * an alias of the attribute, or a subclass, is seen too.
     */
    private static function isRenderless(object $component, string $method): bool
    {
        $key = $component::class.'::'.$method;

        return self::$nativeRenderlessMethods[$key] ??= method_exists($component, $method)
            && (new \ReflectionMethod($component, $method))->getAttributes(Renderless::class, \ReflectionAttribute::IS_INSTANCEOF) !== [];
    }

    /** Whether a ValidationException left a handler of a component that could not keep it. */
    private static function validationLeftUnkept(ValidationException $exception): bool
    {
        return isset(self::$nativeUnkeptValidation[$exception]);
    }
}
