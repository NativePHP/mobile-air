<?php

namespace Native\Mobile\Edge;

use Illuminate\Support\Facades\Log;

/**
 * The development hint for a method that keeps rendering the frame on screen.
 * With app.debug on, it names such a method once in Laravel's log, so that
 * a developer learns where #[Renderless] or skipRender() saves renders.
 *
 * A screen tells it who asked for each frame, and the frame it rendered.
 * It keeps both in WeakMaps, keyed by the screen, so they go with it,
 * and run() and runLoop() forget both, as each new session starts.
 *
 * @internal
 */
class RenderHints
{
    /** How often one method renders the frame on screen before it is named. */
    private const NAME_AFTER = 30;

    /** Whether the hint runs, from app.debug, which is read once per process. */
    private static ?bool $enabled = null;

    /** @var array<string, int|false> "class::method" → its renders of the frame on screen in a row, false once it changed one */
    private static array $renders = [];

    /** @var \WeakMap<NativeComponent, string>|null screen → the one method that asked for its next frame, or '' once something else asked too */
    private static ?\WeakMap $askers = null;

    /** @var \WeakMap<NativeComponent, string|null>|null screen → the fingerprint of the frame it rendered last */
    private static ?\WeakMap $frames = null;

    /** Whether the hint runs, which app.debug decides the first time it is asked. */
    public static function enabled(): bool
    {
        return self::$enabled ??= (bool) config('app.debug', false);
    }

    /**
     * Note who asked for the screen's next frame: a method of a component, or
     * something unnamed, such as a timer or a closure, when $method is ''.
     * A second method, or anything unnamed, leaves the frame no method.
     */
    public static function asked(NativeComponent $screen, string $class, string $method): void
    {
        self::$askers ??= new \WeakMap;
        $asked = self::$askers[$screen] ?? null;

        if ($asked === '') {
            return;
        }

        $asker = $method === '' ? '' : $class.'::'.$method;
        self::$askers[$screen] = ($asked ?? $asker) === $asker ? $asker : '';
    }

    /**
     * Count a frame the screen rendered for the one method that asked for it.
     * Once that method has rendered the frame on screen 30 times in a row,
     * name it, unless it changed the frame since the PHP process began.
     *
     * It compares the fingerprint memoizedToArray() built already with
     * the one of the last frame this screen rendered, so each frame
     * sent again in full, or one held back, counts all the same.
     */
    public static function rendered(NativeComponent $screen, ?string $fingerprint): void
    {
        self::$frames ??= new \WeakMap;
        $method = self::$askers[$screen] ?? '';
        $last = self::$frames[$screen] ?? null;

        unset(self::$askers[$screen]);
        self::$frames[$screen] = $fingerprint;

        $renders = self::$renders[$method] ?? 0;

        if ($method === '' || $fingerprint === null || $last === null || $renders === false) {
            return;
        }

        // A method that changed the frame once is never named, and one that
        // reaches the count is named once, as the count goes on past it.
        // A method has an entry only when it asked for a frame alone.
        self::$renders[$method] = $renders = $fingerprint === $last ? $renders + 1 : false;

        if ($renders === self::NAME_AFTER) {
            Log::info(sprintf(
                "%s() rendered %d times without changing the frame.\n"
                ."If it never changes what the view shows, mark it #[Renderless].\n"
                ."If it only sometimes does, call \$this->skipRender() when it doesn't.",
                class_basename($method), self::NAME_AFTER,
            ));
        }
    }

    /** Forget who asked for the screen's next frame, and the frame it rendered last. */
    public static function forget(NativeComponent $screen): void
    {
        self::$askers?->offsetUnset($screen);
        self::$frames?->offsetUnset($screen);
    }

    /** Forget everything, and read app.debug again, as a new PHP process would. For the test suites. */
    public static function reset(): void
    {
        self::$enabled = null;
        self::$renders = [];
        self::$askers = null;
        self::$frames = null;
    }
}
