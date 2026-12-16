<?php

namespace Native\Mobile\Edge;

use Illuminate\Http\Request;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Support\Facades\Log;
use Native\Mobile\Events\Screen\ScreenMounted;
use Native\Mobile\Events\Screen\ScreenResumed;
use Native\Mobile\Events\Screen\ScreenUnmounted;
use SuperNative\Core\Edge\CallbackRegistry;
use SuperNative\Core\Edge\ComponentRouteBinder;
use SuperNative\Core\Edge\Contracts\NavigationHost;
use SuperNative\Core\Edge\NativeDumpException;
use SuperNative\Core\Edge\ScreenRegistry;
use SuperNative\Core\Edge\Transition;
use SuperNative\Core\Http\Bridge\RequestFactory;

/**
 * Implements [NavigationHost] because that is the whole of what core's half of
 * NativeComponent needs from the thing driving it: `currentUri()` and
 * `isRootScreen()`. Everything else below — deferred transitions, stack
 * serialization for a hot restart, screen intents from `native:watch` — is
 * mobile navigation policy, reached for by the mobile traits on
 * NativeComponent and deliberately not named in the contract.
 */
class NativeRouter implements NavigationHost
{
    /**
     * Where `native:watch` leaves a screen-change intent for the app to pick
     * up, relative to base_path().
     *
     * base_path() rather than storage_path() on purpose: on device
     * storage_path() points into a private container the host can't reach,
     * whereas base_path() is exactly where the watcher already syncs files —
     * so the intent rides in on the same primitives as an edited Blade file.
     *
     * At the root rather than under storage/framework because that directory
     * is excluded from the bundle and so may not exist on device, and
     * `xcrun devicectl device copy to` has no way to create it.
     */
    public const SCREEN_INTENT_PATH = '.native_screen';

    /**
     * How long a screen-change intent stays actionable. Bounds how far into
     * the future an intent pushed while the app was closed can hijack a
     * later hot reload.
     */
    protected const SCREEN_INTENT_TTL = 60;

    /** Memoized once per process; see debugLoggingEnabled(). */
    private static ?bool $debugLogging = null;

    /**
     * Whether the edge-nav log is being written.
     *
     * This log is a development aid, but the runloop calls debugLog() at least
     * twice per tick — and a screen with `native:poll="1ms"` ticks up to 1000
     * times a second. Left on, that is an unbounded append-only file growing
     * by ~110 bytes a frame (megabytes per minute on a polling screen) plus an
     * open/write/close syscall in the middle of every frame. So it follows
     * APP_DEBUG: on while you're developing, off in a release build.
     *
     * Hot-path callers should check this before building their message, so the
     * sprintf() is skipped too — not just the write.
     */
    public static function debugLoggingEnabled(): bool
    {
        return static::$debugLogging ??= function_exists('config')
            ? (bool) config('app.debug', false)
            : false;
    }

    /**
     * File-based debug logging — error_log() doesn't reach Android logcat,
     * so we write to a file on device instead.
     */
    public static function debugLog(string $msg): void
    {
        if (! static::debugLoggingEnabled()) {
            return;
        }

        $logPath = function_exists('storage_path')
            ? storage_path('logs/edge-nav.log')
            : sys_get_temp_dir().'/edge-nav.log';
        @file_put_contents($logPath, date('[H:i:s.').substr(microtime(), 2, 3).'] '.$msg."\n", FILE_APPEND);
    }

    /**
     * Where iOS and Android leave what PHP printed when a native session
     * died part-way (a fatal error, most often the memory limit), relative
     * to storage_path(). Must match `NativeSession.crashOutputPath` (iOS)
     * and `NativeSession.CRASH_OUTPUT_PATH` (Android).
     */
    public const CRASH_OUTPUT_PATH = 'framework/.native_session_crash';

    /**
     * Log why the last native session died, if the app restarted it after
     * PHP stopped part-way. PHP couldn't report it then: Laravel reports fatal
     * errors from a shutdown function, and the persistent runtime's request
     * never shuts down.
     */
    public static function logRestartAfterCrash(): void
    {
        $path = storage_path(self::CRASH_OUTPUT_PATH);
        if (! is_file($path)) {
            return;
        }

        $output = trim((string) @file_get_contents($path));
        @unlink($path);

        static::debugLog("RESTARTED: the last native session died part-way: {$output}");

        try {
            Log::error('The native session died part-way and was restarted', ['output' => $output]);
        } catch (\Throwable) {
            // A broken log channel mustn't stop the screen from starting.
        }

        // The restarted session runs in a fresh interpreter, so the devtools
        // check at the top of start() can't find this fatal in
        // error_get_last(). Spool it here instead, for native:tail --fatals.
        if (function_exists('nativephp_devtools_write_event')
            && preg_match('/PHP Fatal error: (.*) in (.*?) on line (\d+)$/s', $output, $fatal)) {
            nativephp_devtools_write_event('fatal', 'dispatch', [
                'class' => 'PHP Fatal Error',
                'message' => $fatal[1],
                'file' => $fatal[2],
                'line' => (int) $fatal[3],
                'trace' => [],
            ], storage_path());
        }
    }

    /**
     * Reset shared memory buffers between component swaps.
     * Falls back gracefully if the C function isn't available yet.
     */
    protected static function resetBuffers(): void
    {
        nativephp_element_reset();
    }

    /**
     * Signal a view transition to the native renderer.
     *
     * The handler lives in the native-ui plugin (NativeUI.Transition.Set);
     * core mobile-air doesn't ship UI logic.
     */
    protected static function signalTransition(Transition|string $type): void
    {
        $value = $type instanceof Transition ? $type->value : $type;

        if (function_exists('nativephp_call')) {
            nativephp_call('NativeUI.Transition.Set', json_encode(['type' => $value]));
        }
    }

    /**
     * Render a lightweight placeholder frame to shared memory.
     * Available for long-loading screens that want to show a skeleton
     * before the real content renders.
     */
    protected static function renderPlaceholder(): void
    {
        $callbacks = new CallbackRegistry;
        $placeholder = Elements\Column::make()->fill()->safeArea();
        $tree = $placeholder->toArray($callbacks);

        nativephp_element_publish($tree);
    }

    /**
     * The layout each native route renders inside — mobile's half of the
     * path → screen mapping. Populated by Route::native() calls.
     *
     * The component class is deliberately *not* here. It lives in
     * [\SuperNative\Core\Edge\ScreenRegistry], which desktop reads too, and this
     * table asks for it by pattern rather than keeping a second copy that could
     * drift. Layouts stay behind because they are mobile's own concept: a stack
     * with a back chevron, a tab bar — nothing a desktop window has.
     *
     * Each entry also retains the actual Illuminate route so native navigation
     * and HTTP routing share matching, constraints, decoding, and route binders.
     *
     * Keyed by pattern so it still answers "which routes did *mobile* declare",
     * which the route manifest and the app-wide test sweeps depend on; the
     * shared registry also holds screens declared by other surfaces.
     *
     * @var array<string, array{layout: ?string, route: IlluminateRoute}>
     */
    protected static array $routes = [];

    /**
     * Named route tables a package fills at runtime, see setRouteTable().
     * Matched only after every app route, in the order the tables were
     * first set, so a table can add a screen and never replace one of the
     * app's.
     *
     * @var array<string, array<string, array{class: string, layout: ?string, route: IlluminateRoute, context: mixed, table: string}>>
     */
    protected static array $routeTables = [];

    /**
     * Layout class active during a Route::nativeGroup(layout: ..., ...) closure.
     * Applied to any Route::native() registered while the group is open.
     */
    protected static ?string $currentGroupLayout = null;

    /**
     * Navigation stack. Each entry holds a live component instance
     * so state is preserved on back().
     *
     * @var array<int, array{component: NativeComponent, uri: string, params: array}>
     */
    protected array $stack = [];

    /**
     * Deferred transition — set during navigation, flushed just before
     * the first publish() so the old tree stays visible until the new
     * one is ready.
     */
    protected ?Transition $deferredTransition = null;

    /**
     * Native events kept from the reset in flushDeferredTransition(), for
     * the runloop of the screen that's showing to handle next.
     *
     * @var list<array<string, mixed>>
     */
    protected array $carriedEvents = [];

    /**
     * Flush the deferred transition — resets buffers and signals the
     * transition type to Kotlin. Called just before the first publish()
     * of a new component so the old tree stays visible until the new
     * one is ready.
     *
     * The reset drops every queued event, which is right for taps on the
     * screen going away. But a task or a bridge call the new screen started
     * from mount() can answer before that first frame, and its native event
     * would be dropped with them: an async completion whose timeout is
     * already disarmed, or a device answer such as a position fix that never
     * comes again. The screen would wait for it forever. Native events are
     * kept.
     *
     * They're taken after the transition is signalled, right before the
     * reset. On iOS the signal waits for the main thread, which is busy
     * with the outgoing screen, and a task can finish in that wait.
     */
    public function flushDeferredTransition(): void
    {
        if ($this->deferredTransition === null) {
            return;
        }

        $t = $this->deferredTransition;
        $this->deferredTransition = null;

        static::signalTransition($t);

        $this->carriedEvents = [...$this->carriedEvents, ...static::drainEvents()['native_events']];

        static::resetBuffers();
    }

    /**
     * The next native event kept from a transition reset, if any.
     *
     * @return array<string, mixed>|null
     */
    public function takeCarriedEvent(): ?array
    {
        return array_shift($this->carriedEvents);
    }

    /**
     * Count the system backs queued behind the one that just popped a screen,
     * carrying any native events on to the next runloop.
     *
     * Picking an entry from the iOS back button's history menu pops several
     * screens at once, and native navigation posts one system back for each.
     * The first ends the top screen's runloop. The rest would be dropped with
     * every other queued event when the next screen draws its first frame,
     * leaving PHP one screen down while native navigation is several.
     */
    protected function takeQueuedSystemBacks(): int
    {
        ['native_events' => $nativeEvents, 'system_backs' => $backs] = static::drainEvents();

        $this->carriedEvents = [...$this->carriedEvents, ...$nativeEvents];

        return $backs;
    }

    /**
     * Drain the event queue, keeping native events and a count of system
     * backs. UI events are dropped: their callback ids belong to the screen
     * going away. A native event is meant for whichever screen listens: an
     * async completion carries its task id, and NativeComponent checks which
     * screen dispatched it, and an #[On] listener filters on the payload, so
     * handing it to the next runloop is what a moment later would have done.
     *
     * @return array{native_events: list<array<string, mixed>>, system_backs: int}
     */
    protected static function drainEvents(): array
    {
        $nativeEvents = [];
        $backs = 0;

        while (($event = nativephp_element_wait_event(0)) !== null) {
            if (($event['type'] ?? null) === NativeComponent::EVENT_SYSTEM_BACK) {
                $backs++;

                continue;
            }

            if (($event['type'] ?? null) === NativeComponent::EVENT_NATIVE) {
                $nativeEvents[] = $event;
            }
        }

        return ['native_events' => $nativeEvents, 'system_backs' => $backs];
    }

    // ── Static registry ─────────────────────────────

    /**
     * Record a native route: the component in the shared registry, the layout
     * here.
     *
     * Safe to call directly, and safe to call twice — `Route::native()` reaches
     * this through core's macro, and registering the same pattern again replaces
     * it, as it always has.
     */
    public static function register(string|IlluminateRoute $uri, string $class, ?string $layout = null): void
    {
        if ($uri instanceof IlluminateRoute) {
            // Held as the live instance, not a copy: `->middleware()` chains
            // onto the route after Route::native() returns, and ScreenGuard
            // has to see the final list.
            $route = $uri;
            $pattern = '/'.ltrim($route->uri(), '/');
        } else {
            $pattern = '/'.ltrim($uri, '/');
            $route = new IlluminateRoute(['GET'], ltrim($pattern, '/'), fn () => null);

            if (function_exists('app') && app()->bound('router')) {
                $route->setRouter(app('router'));
                $route->setContainer(app());
            }
        }

        ScreenRegistry::register($pattern, $class);

        static::$routes[$pattern] = [
            'layout' => $layout ?? static::$currentGroupLayout,
            'route' => $route,
        ];
    }

    /**
     * Replace the named route table with these entries, keyed by URI
     * pattern: `['/promos/{id}' => ['class' => PromoScreen::class,
     * 'context' => 'promos.show']]`. An empty list removes the table.
     *
     * For a package that learns its screens while the app runs. The
     * entry's `context` is handed to the screen it opens through
     * NativeComponent::setRouteContext() before it mounts, so one screen
     * class can serve many routes. An optional `layout` sets its chrome.
     *
     * Tables are matched only after every app route, so a table route
     * never shadows one of the app's, even a parameterized one. An entry
     * whose pattern an app route already has, or whose class is not a
     * NativeComponent, is dropped and logged. Returns how many entries
     * were kept. clearRoutes() clears every table.
     *
     * @param  array<string, array{class: class-string<NativeComponent>, context?: mixed, layout?: ?string}>  $entries
     */
    public static function setRouteTable(string $name, array $entries): int
    {
        $kept = [];

        foreach ($entries as $uri => $entry) {
            $class = is_array($entry) ? ($entry['class'] ?? null) : null;

            if (! is_string($uri) || $uri === '' || ! is_string($class) || ! is_subclass_of($class, NativeComponent::class)) {
                static::debugLog("route table [{$name}]: dropped a malformed entry for ".json_encode($uri));

                continue;
            }

            $pattern = '/'.ltrim($uri, '/');

            if (isset(static::$routes[$pattern])) {
                static::debugLog("route table [{$name}]: dropped {$pattern}, the app has a route there");

                continue;
            }

            $route = new IlluminateRoute(['GET'], ltrim($pattern, '/'), fn () => null);

            if (function_exists('app') && app()->bound('router')) {
                $route->setRouter(app('router'));
                $route->setContainer(app());
            }

            $kept[$pattern] = [
                'class' => $class,
                'layout' => $entry['layout'] ?? null,
                'route' => $route,
                'context' => $entry['context'] ?? null,
                'table' => $name,
            ];
        }

        if ($kept === []) {
            unset(static::$routeTables[$name]);
        } else {
            static::$routeTables[$name] = $kept;
        }

        return count($kept);
    }

    /**
     * The named route table's entries, keyed by URI pattern.
     *
     * @return array<string, array{class: string, context: mixed}>
     */
    public static function routeTable(string $name): array
    {
        return array_map(
            fn (array $entry) => ['class' => $entry['class'], 'context' => $entry['context']],
            static::$routeTables[$name] ?? [],
        );
    }

    /**
     * The route table entry a URI opens, as `['table' => ..., 'class' =>
     * ..., 'context' => ...]`, or null when it matches an app route or no
     * route at all. Nothing is bound, so it is safe to ask.
     *
     * @return array{table: string, class: string, context: mixed}|null
     */
    public static function routeEntryFor(string $uri): ?array
    {
        try {
            $entry = static::matchRoute($uri)['entry'] ?? null;
        } catch (\Throwable) {
            return null;
        }

        if (! isset($entry['table'])) {
            return null;
        }

        return ['table' => $entry['table'], 'class' => $entry['class'], 'context' => $entry['context']];
    }

    /**
     * Every registered native route, keyed by URI pattern — each value a
     * ['class' => ..., 'layout' => ..., 'route' => ...] entry. Powers app-wide
     * test sweeps (smoke tests, accessibility audits) that should cover new
     * screens automatically as they are registered.
     *
     * The class half comes back out of the shared registry, so this reads the
     * same as it did when both halves were stored here.
     */
    public static function registeredRoutes(): array
    {
        $routes = [];

        foreach (static::$routes as $pattern => $entry) {
            $routes[$pattern] = [
                'class' => ScreenRegistry::classFor($pattern),
                'layout' => $entry['layout'] ?? null,
                'route' => $entry['route'],
            ];
        }

        return $routes;
    }

    /**
     * Update the layout for an already-registered route. Used by the
     * Route::native(...)->layout(...) fluent chain.
     */
    public static function setLayout(string $uri, string $layout): void
    {
        $pattern = '/'.ltrim($uri, '/');
        if (isset(static::$routes[$pattern])) {
            static::$routes[$pattern]['layout'] = $layout;
        }
    }

    public static function beginGroup(string $layout): void
    {
        static::$currentGroupLayout = $layout;
    }

    public static function endGroup(): void
    {
        static::$currentGroupLayout = null;
    }

    /**
     * The path a navigation URI addresses, with no query string or fragment,
     * in the shape a cold launch gets from request()->path().
     *
     * Fragments never come from the shells' deep links, but app code can pass
     * one to navigate(), and it is never part of a route.
     */
    public static function pathOf(string $uri): string
    {
        $uri = explode('#', $uri, 2)[0];

        return '/'.trim(explode('?', $uri, 2)[0], '/');
    }

    /**
     * The query parameters a navigation URI carries, parsed as PHP fills $_GET
     * for a cold launch. Past max_input_vars the rest are dropped, as they
     * would be at request startup, instead of throwing.
     *
     * @return array<array-key, mixed>
     */
    public static function queryOf(string $uri): array
    {
        $uri = explode('#', $uri, 2)[0];
        $mark = strpos($uri, '?');

        return $mark === false ? [] : RequestFactory::query(substr($uri, $mark + 1));
    }

    /**
     * Which screen a URI shows, with its layout and any captured parameters.
     *
     * Matching stays here, against mobile's own patterns, rather than delegating
     * to the shared registry's `resolve()`: this must answer for the routes
     * mobile declared and nothing else, so a screen another surface registered
     * at a colliding path can't quietly become the answer to a mobile request.
     * Only the class is fetched from the registry, and by exact pattern.
     */
    public static function resolve(string $uri): ?array
    {
        $match = static::matchRoute($uri);

        if ($match === null) {
            return null;
        }

        $entry = $match['entry'];
        $class = $entry['class'] ?? ScreenRegistry::classFor($entry['pattern']);
        $route = clone $match['route'];
        $route->bind($match['request']);

        if (function_exists('app') && app()->bound('router')) {
            $router = app('router');
            $router->substituteBindings($route);
            ComponentRouteBinder::resolve($route, $class);
        }

        return [
            'class' => $class,
            'layout' => $entry['layout'] ?? null,
            'params' => $route->parametersWithoutNulls(),
            'query' => static::queryOf($uri),
            'route' => $route,
            'context' => $entry['context'] ?? null,
        ];
    }

    /**
     * Match a registered route without binding its parameters.
     *
     * @return array{entry: array, route: IlluminateRoute, request: Request}|null
     */
    private static function matchRoute(string $uri): ?array
    {
        // Routes match on the path. Leaving the query off also keeps Symfony
        // from parsing it here, where too many parameters would throw.
        $request = Request::create(static::pathOf($uri), 'GET');

        // App routes first, all of them, then each route table in turn: a
        // table route never shadows an app route, even a parameterized one.
        $ordered = [];

        foreach ([static::$routes, ...array_values(static::$routeTables)] as $table) {
            $literalRoutes = [];
            $parameterizedRoutes = [];

            foreach ($table as $pattern => $entry) {
                $entry['pattern'] = $pattern;

                if ($entry['route']->parameterNames() === []) {
                    $literalRoutes[] = $entry;
                } else {
                    $parameterizedRoutes[] = $entry;
                }
            }

            array_push($ordered, ...$literalRoutes, ...$parameterizedRoutes);
        }

        foreach ($ordered as $entry) {
            $registeredRoute = $entry['route'];

            if (function_exists('app') && app()->bound('router')) {
                $registeredRoute->setRouter(app('router'));
                $registeredRoute->setContainer(app());
            }

            // Match the registered route so its compiled pattern is retained
            // across this long-lived process. Binding happens only in
            // resolve(); predicates such as isNativeRoute() stay side-effect
            // free and cannot trigger model lookups.
            if (! $registeredRoute->matches($request)) {
                continue;
            }

            return [
                'entry' => $entry,
                'route' => $registeredRoute,
                'request' => $request,
            ];
        }

        return null;
    }

    public static function isNativeRoute(string $uri): bool
    {
        try {
            return static::matchRoute($uri) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Ask the native screen on show to open a native route, for a lane that
     * cannot run one itself, and answer whether native took the request.
     *
     * Only the main lane can run a native screen. There is one element tree
     * per app and the main lane's thread made it, so another lane that
     * publishes into it frees memory of a Zend heap that is not its own,
     * and Zend aborts the app. The route goes as the `__deeplink` signal
     * the shell sends for a link, which the loop of the screen on show
     * turns into a navigation to it.
     */
    public static function openOnMainLane(string $uri): bool
    {
        return function_exists('nativephp_post_event')
            && nativephp_post_event('__deeplink', ['uri' => $uri]) === true;
    }

    /**
     * Consume a screen change requested from the `native:watch` terminal UI.
     * Returns the target URI, or null when nothing usable is waiting.
     *
     * The intent is always removed, even when rejected — a file we refuse to
     * act on must not sit there and be reconsidered on every reload.
     */
    public static function takeScreenIntent(): ?string
    {
        $path = base_path(self::SCREEN_INTENT_PATH);

        // The intent is written by another process (the host's watcher) into a
        // path this long-lived runtime may already have stat'd and cached as
        // missing, so don't trust a cached answer here.
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        @unlink($path);

        $data = $raw ? json_decode($raw, true) : null;
        $uri = is_array($data) ? ($data['uri'] ?? null) : null;

        if (! is_string($uri) || $uri === '') {
            return null;
        }

        $uri = '/'.ltrim($uri, '/');

        if (time() - (int) ($data['ts'] ?? 0) > self::SCREEN_INTENT_TTL) {
            static::debugLog("screen intent for $uri ignored — stale");

            return null;
        }

        if (! static::isNativeRoute($uri)) {
            static::debugLog("screen intent for $uri ignored — not a native route");

            return null;
        }

        return $uri;
    }

    public static function clearRoutes(): void
    {
        static::$routes = [];
        static::$routeTables = [];
        static::$currentGroupLayout = null;
    }

    /**
     * Number of components currently on the navigation stack.
     * 1 means the user is at the root screen.
     */
    public function stackDepth(): int
    {
        return count($this->stack);
    }

    /**
     * True if the current screen is the first one on the stack
     * (i.e., it was not pushed from anything).
     */
    public function isRootScreen(): bool
    {
        return $this->stackDepth() <= 1;
    }

    /**
     * URI of the screen currently on top of the stack.
     */
    public function currentUri(): ?string
    {
        if (empty($this->stack)) {
            return null;
        }

        return $this->stack[count($this->stack) - 1]['uri'] ?? null;
    }

    /**
     * Full ordered list of stack entries — bottom (root) first, top
     * (current screen) last. Each entry is `['uri' => ..., 'params' => [...]]`.
     * Used by the hot-reload path to serialize the user's navigation
     * history into `.hot_restart` so back-button history survives a
     * PHP reboot.
     *
     * @return list<array{uri: string, params: array}>
     */
    public function getStackEntries(): array
    {
        return array_map(
            fn ($entry) => [
                'uri' => $entry['uri'] ?? '',
                'params' => $entry['params'] ?? [],
            ],
            $this->stack
        );
    }

    /**
     * Replay a list of stack entries below the current top. Each
     * entry is resolved through the route registry, the component is
     * instantiated + mounted, and the entry is pushed onto the stack
     * — so when the user taps back, the runloop's `onResume` path
     * picks up a fully-initialised component.
     *
     * Invalid / unresolvable URIs are skipped (e.g. a route renamed
     * since the hot-reload was triggered). Caller is responsible for
     * NOT including the current top — `start()` pushes that itself.
     *
     * @param  list<array{uri: string, params?: array}>  $entries
     */
    public function preloadStack(array $entries): void
    {
        foreach ($entries as $entry) {
            $uri = $entry['uri'] ?? null;
            if (! is_string($uri) || $uri === '') {
                continue;
            }

            try {
                $resolved = static::resolve($uri);
                if ($resolved === null) {
                    continue;
                }

                $component = $this->createComponent(
                    $resolved['class'],
                    $resolved['params'] ?: ($entry['params'] ?? []),
                    query: $resolved['query'],
                    context: $resolved['context'],
                );
                if (! empty($resolved['layout'])) {
                    $component->setLayout($resolved['layout']);
                }
                $component->mountComponent();
            } catch (\Throwable $e) {
                static::debugLog("preloadStack: skipped $uri — ".$e->getMessage());

                continue;
            }

            $this->stack[] = [
                'component' => $component,
                'uri' => $uri,
                'params' => $resolved['params'] ?: ($entry['params'] ?? []),
            ];
        }
    }

    // ── Instance: session lifecycle ─────────────────

    /**
     * Entry point. Init shared memory, run the navigation loop,
     * shutdown when done.
     *
     * `$uri` is the URI the app launched at, query string included, so the
     * launch screen's query() answers the same as on any later screen.
     *
     * @return string|null Exit URI for redirect, or null
     */
    public function start(string $class, array $params = [], string $uri = ''): ?string
    {
        // A fatal in a previous render bails out past PHP catch and the host
        // survives, so report it now — the earliest re-entry after the fatal.
        if (function_exists('nativephp_devtools_report_last_fatal')) {
            nativephp_devtools_report_last_fatal(function_exists('storage_path') ? storage_path() : null);
        }

        NativeComponent::registerDumpHandler();

        nativephp_element_init();

        try {
            static::debugLog("start: class=$class uri=$uri");

            // A route table entry hands its screen a context only the route
            // knows, so it is looked up before the component is made.
            $resolved = $uri !== '' ? static::resolve($uri) : null;
            $context = ($resolved['class'] ?? null) === $class ? ($resolved['context'] ?? null) : null;

            $component = $this->createComponent($class, $params, query: static::queryOf($uri), context: $context);

            // Hydrate layout from the registered route entry so the
            // component knows its chrome before mount() runs.
            if ($resolved !== null && ! empty($resolved['layout'])) {
                $component->setLayout($resolved['layout']);
            }

            // The launch screen has always been recorded by its path, and the
            // shells look its tab up by that. Keep it that way.
            $this->stack[] = [
                'component' => $component,
                'uri' => $uri === '' ? '' : static::pathOf($uri),
                'params' => $params,
                // The launch screen arrived as a real HTTP request, so the
                // kernel already ran this route's middleware against the real
                // request. Running it again here would double-count anything
                // stateful (rate limiters, "last seen" writes).
                'guarded' => true,
            ];

            return $this->loop();
        } catch (\Throwable $e) {
            static::debugLog('start EXCEPTION: '.$e->getMessage()."\n".$e->getTraceAsString());

            return null;
        } finally {
            nativephp_element_shutdown();
        }
    }

    /**
     * Navigation loop — runs until the stack is empty or
     * we need to exit to a web route.
     */
    protected function loop(): ?string
    {
        $freshPush = true;
        $reenterCurrentScreen = false;
        $queuedSystemBacks = 0;

        while (! empty($this->stack)) {
            // Hold no reference into the stack here. A job that copies this
            // screen runs Laravel's closure serializer, which writes the
            // copy through such a reference into this router's stack.
            $top = count($this->stack) - 1;
            $entry = $this->stack[$top];
            $component = $entry['component'];
            $poppedByQueuedBack = false;

            static::debugLog('loop: top, component='.get_class($component).' freshPush='.($freshPush ? 'Y' : 'N').' stack='.count($this->stack));

            // Run the route's middleware before the screen is allowed to
            // mount. Denial is expressed as a navigation intent on the
            // component, which runLoop() honors by returning immediately —
            // so mount() never runs and the guarded screen performs none of
            // its data loading before being turned away.
            if ($freshPush && ! ($entry['guarded'] ?? false)) {
                $this->stack[$top]['guarded'] = true;
                $denial = $this->guard($component, $entry['uri'] ?? '');

                if ($denial !== null) {
                    static::debugLog('loop: guard DENIED '.get_class($component)." type={$denial->type} uri={$denial->uri}");
                    $component->setNavigationIntent($denial);
                }
            }

            // This component is what's driving the screen from here until its
            // runLoop() returns — including mount()/onResume(), which run before
            // runLoop() gets to mark itself. "Start loading when the screen
            // opens" is the canonical async dispatch and it lives in mount(), so
            // without this the task would scope to the screen being replaced and
            // its completion (and its timeout) would be dropped as off-screen.
            $previousActiveComponent = NativeComponent::markActive($component);

            try {
                if ($freshPush && ! $component->hasNavigationIntent()) {
                    // For #[Lazy] screens, paint the placeholder before the
                    // (potentially slow) mount() so navigation feels instant.
                    $component->publishPlaceholder();
                    static::debugLog('loop: calling mount() on '.get_class($component));
                    $component->mountComponent();
                    $this->announce(new ScreenMounted(get_class($component), $entry['uri'] ?? null));
                } elseif (! $freshPush && ! $reenterCurrentScreen) {
                    // Native navigation already popped past this screen too, so
                    // answer its system back before it resumes and draws a frame
                    // nobody will see. The root is never popped this way: native
                    // navigation can't pop it, and answering a back there would
                    // end the session.
                    if ($queuedSystemBacks > 0 && count($this->stack) > 1) {
                        static::debugLog('loop: answering a queued system back on '.get_class($component));
                        $component->handleSystemBack();
                        $poppedByQueuedBack = $component->getNavigationIntent()?->type === NavigationIntent::BACK;
                    }

                    if (! $component->hasNavigationIntent()) {
                        static::debugLog('loop: calling onResume() on '.get_class($component));
                        $component->onResume();
                        $this->announce(new ScreenResumed(get_class($component), $entry['uri'] ?? null));
                    }
                }
            } catch (NativeDumpException $e) {
                $component->renderDumpScreen($e);
            } catch (\Throwable $e) {
                static::debugLog('mount/onResume FAILED in '.get_class($component).': '.$e->getMessage());
                $component->renderErrorScreen($e);
            }

            $reenterCurrentScreen = false;

            static::debugLog('loop: entering runLoop() on '.get_class($component));
            $component->runLoop();
            static::debugLog('loop: runLoop() returned on '.get_class($component));

            NativeComponent::restoreActive($previousActiveComponent);

            $intent = $component->getNavigationIntent();

            // Consume it: a component that stays on the stack (the one below a
            // push) must not keep a stale intent, or runLoop()'s "honor an
            // intent set during mount()" path would re-fire it on resume and
            // bounce the user forward again.
            $component->resetNavigationIntent();

            // The rest of a history pop carries on only while each screen
            // answers its queued back by going back.
            $queuedSystemBacks = $poppedByQueuedBack ? $queuedSystemBacks - 1 : 0;

            if ($intent === null) {
                static::debugLog('loop: no intent, popping '.get_class($component));
                $this->unmountComponent($component);
                array_pop($this->stack);
                $freshPush = false;

                if (! empty($this->stack)) {
                    $this->deferredTransition = Transition::SlideFromLeft;
                }

                continue;
            }

            static::debugLog("loop: intent type={$intent->type} uri={$intent->uri} stack=".count($this->stack));

            switch ($intent->type) {
                case NavigationIntent::NAVIGATE:
                    static::debugLog("NAVIGATE: resolving uri={$intent->uri}");
                    try {
                        $resolved = static::resolve($intent->uri);
                    } catch (\Throwable $e) {
                        static::debugLog('NAVIGATE binding FAILED: '.$e->getMessage()."\n".$e->getTraceAsString());
                        $component->renderErrorScreen($e);
                        $freshPush = false;
                        $reenterCurrentScreen = true;

                        break;
                    }

                    if ($resolved === null) {
                        static::debugLog('NAVIGATE: unresolved, exiting to web');
                        $this->unmountComponent($component);
                        $this->stack = [];

                        return $intent->uri;
                    }

                    static::debugLog("NAVIGATE: resolved to {$resolved['class']}, deferring transition");
                    $this->deferredTransition = $intent->transition ?? Transition::SlideFromRight;

                    static::debugLog("NAVIGATE: creating component {$resolved['class']}");
                    $next = $this->createComponent(
                        $resolved['class'],
                        $resolved['params'],
                        $intent->data,
                        $resolved['query'],
                        $resolved['context'],
                    );
                    if (! empty($resolved['layout'])) {
                        $next->setLayout($resolved['layout']);
                    }
                    static::debugLog('NAVIGATE: component created, pushing to stack');

                    $this->stack[] = [
                        'component' => $next,
                        'uri' => $intent->uri,
                        'params' => $resolved['params'],
                    ];

                    $freshPush = true;
                    break;

                case NavigationIntent::BACK:
                    static::debugLog('BACK: popping '.get_class($component));
                    $this->unmountComponent($component);
                    array_pop($this->stack);
                    $freshPush = false;

                    if (empty($this->stack)) {
                        static::debugLog('BACK: stack empty, returning null');

                        return null;
                    }

                    static::debugLog('BACK: deferring transition, stack='.count($this->stack));
                    $this->deferredTransition = $intent->transition ?? Transition::SlideFromLeft;
                    $queuedSystemBacks += $this->takeQueuedSystemBacks();
                    break;

                case NavigationIntent::REPLACE:
                    static::debugLog("REPLACE: resolving uri={$intent->uri}");
                    try {
                        $resolved = static::resolve($intent->uri);
                    } catch (\Throwable $e) {
                        static::debugLog('REPLACE binding FAILED: '.$e->getMessage()."\n".$e->getTraceAsString());
                        $component->renderErrorScreen($e);
                        $freshPush = false;
                        $reenterCurrentScreen = true;

                        break;
                    }

                    if ($resolved === null) {
                        static::debugLog('REPLACE: unresolved, exiting to web');
                        $this->unmountComponent($component);
                        $this->stack = [];

                        return $intent->uri;
                    }

                    static::debugLog("REPLACE: resolved to {$resolved['class']}");
                    $this->unmountComponent($component);
                    array_pop($this->stack);

                    static::debugLog('REPLACE: deferring transition, stack='.count($this->stack));
                    $this->deferredTransition = $intent->transition ?? Transition::Fade;

                    try {
                        static::debugLog("REPLACE: creating component {$resolved['class']}");
                        $next = $this->createComponent(
                            $resolved['class'],
                            $resolved['params'],
                            $intent->data,
                            $resolved['query'],
                            $resolved['context'],
                        );
                        if (! empty($resolved['layout'])) {
                            $next->setLayout($resolved['layout']);
                        }

                        $this->stack[] = [
                            'component' => $next,
                            'uri' => $intent->uri,
                            'params' => $resolved['params'],
                        ];

                        static::debugLog('REPLACE: pushed '.get_class($next).' to stack');
                    } catch (\Throwable $e) {
                        static::debugLog('REPLACE FAILED: '.$e->getMessage()."\n".$e->getTraceAsString());

                        return null;
                    }

                    $freshPush = true;
                    break;

                case NavigationIntent::EXIT_WEB:
                    static::debugLog("EXIT_WEB: uri={$intent->uri}");
                    $this->unmountComponent($component);
                    $this->stack = [];

                    return $intent->uri;

                case NavigationIntent::RESTART:
                    static::debugLog('RESTART: hot reload — PHP will exit, Kotlin handles re-execution');
                    // Unmount the entire stack — clean exit
                    while (! empty($this->stack)) {
                        $this->unmountComponent($this->stack[count($this->stack) - 1]['component']);
                        array_pop($this->stack);
                    }

                    // Return null — the .hot_restart file tells Kotlin to re-execute
                    return null;
            }
        }

        static::debugLog('loop: stack empty, returning null');

        return null;
    }

    /**
     * Unmount a component and tell the app it happened.
     *
     * Every pop in the loop above goes through here, so the event has one
     * home rather than seven.
     */
    protected function unmountComponent(NativeComponent $component): void
    {
        $component->unmount();
        $this->announce(new ScreenUnmounted(get_class($component), $this->currentUri()));
    }

    /**
     * Run the target route's middleware for a screen about to mount.
     * Null means the navigation is allowed.
     *
     * A guard that throws is treated as a denial rather than taking the
     * runloop down: failing open would silently grant access, which is the
     * bug this whole mechanism exists to fix. ScreenGuard::failed() decides
     * where the user goes instead.
     */
    protected function guard(NativeComponent $component, string $uri): ?NavigationIntent
    {
        if ($uri === '') {
            return null;
        }

        try {
            // Match without binding: the route's own SubstituteBindings runs
            // inside the guard's pipeline, after auth, as it would over HTTP.
            $match = static::matchRoute($uri);

            if ($match === null) {
                return null;
            }

            return ScreenGuard::check($match['route'], $uri);
        } catch (\Throwable $e) {
            return ScreenGuard::failed($e, $uri);
        }
    }

    /**
     * Fire a lifecycle event, best-effort.
     *
     * A listener that throws must not take the navigation loop down with
     * it — an observer is not allowed to break the app it observes. The
     * guard also keeps the router usable outside a booted container,
     * which the testing helpers rely on.
     */
    protected function announce(object $event): void
    {
        try {
            if (function_exists('event')) {
                event($event);
            }
        } catch (\Throwable $e) {
            static::debugLog('lifecycle event failed: '.$e->getMessage());
        }
    }

    /** `$context` is the route table entry's context, null for an app route. */
    protected function createComponent(string $class, array $params = [], array $data = [], array $query = [], mixed $context = null): NativeComponent
    {
        $component = new $class;
        $component->setRouteContext($context);
        $component->setRouter($this);
        $component->setParams($params);
        $component->setData($data);
        $component->setQuery($query);

        return $component;
    }
}
