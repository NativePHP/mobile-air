<?php

namespace Native\Mobile\Edge;

use Native\Mobile\Edge\Exceptions\UnknownElementException;
use Native\Mobile\Edge\Exceptions\UnreadableTagException;

/**
 * Compiles <native:*> tags directly into NativeElementCollector calls,
 * bypassing the Blade component lifecycle (IoC, class instantiation,
 * render(), sub-view resolution) for significantly faster rendering.
 */
class NativeTagPrecompiler
{
    /**
     * Elements that capture their slot content as a text prop.
     * tag name => prop name for the captured text
     */
    private const TEXT_ELEMENTS = [
        'text' => 'text',
        'button' => 'label',
    ];

    /**
     * Elements that capture their slot content as a raw markup prop —
     * no strip_tags or entity decoding, because the markup itself is the
     * payload (e.g. <webview> renders its slot as an inline HTML document).
     * An explicit `:prop` attribute takes precedence over the slot.
     * tag name => prop name for the captured markup
     */
    private const RAW_SLOT_ELEMENTS = [
        'webview' => 'html',
    ];

    /** camelCase modifier → Transition enum value */
    private const NAVIGATE_TRANSITIONS = [
        'fade' => 'fade',
        'slideFromRight' => 'slide_from_right',
        'slideFromLeft' => 'slide_from_left',
        'slideFromBottom' => 'slide_from_bottom',
        'fadeFromBottom' => 'fade_from_bottom',
        'scaleFromCenter' => 'scale_from_center',
        'parallaxPush' => 'parallax_push',
        'morph' => 'morph',
        'none' => 'none',
    ];

    /**
     * Alias directive → canonical press-family directive. Both spellings are
     * permanent; the alias is normalized away at compile time so the rest of
     * the pipeline only ever sees the canonical name.
     */
    private const TAP_ALIASES = [
        'tap' => 'press',
        'longTap' => 'longPress',
        'tapDown' => 'pressDown',
        'tapUp' => 'pressUp',
    ];

    /**
     * A gesture area's `@zoomEnd` is `@pinchEnd` under the name that also
     * covers a double tap's zoom. Normalized away like the tap aliases.
     */
    private const ZOOM_ALIASES = [
        'zoomEnd' => 'pinchEnd',
    ];

    /**
     * Built-in `@event` names rewritten to `_event` before Blade treats `@` as a directive.
     *
     * @var string[]
     */
    private const CORE_ELEMENT_EVENTS = [
        'tapDown',
        'tapUp',
        'tap',
        'pressDown',
        'pressUp',
        'press',
        'longPress',
        'doubleTap',
        'selectionChange',
        'change',
        'submit',
        'dismiss',
        'refresh',
        'endReached',
        'swipeDelete',
        'swipe',
        'pinchEnd',
        'dragEnd',
        'trigger',
        'navigated',
        'entered',
    ];

    /** @var string[] Plugin-declared `@event` names. */
    private static array $customElementEvents = [];

    /** @var array<string, string> What compiledName() found, by the name it was given. */
    private static array $compiledNames = [];

    private const C = '\\Native\\Mobile\\Edge\\NativeElementCollector';

    /**
     * What is between the quotes of an attribute, as patterns. A Blade echo
     * counts as a whole, so the quotes in it don't end the attribute:
     *
     *     src="{{ public_path("img/logo.png") }}"
     */
    private const IN_DOUBLE_QUOTES = '(?:[^"{]++|'.self::BLADE_ECHO.'|\{)*+';

    private const IN_SINGLE_QUOTES = '(?:[^\'{]++|'.self::BLADE_ECHO.'|\{)*+';

    /** Stops at the next opening, so a stray `{{` doesn't run into a later echo. */
    private const BLADE_ECHO = '(?>\{\{(?:[^{}]++|\{(?!\{)|\}(?!\}))*+\}\}|\{!!(?:[^{!]++|\{(?!!!)|!(?!!\}))*+!!\})';

    /**
     * What is between a tag's name and its end, as a pattern. Its quantifiers
     * are possessive (`*+`) to keep PCRE from catastrophically backtracking
     * when a long template has many tags and quoted attribute values. The
     * earlier non-possessive form hit PHP's pcre.backtrack_limit on
     * templates above ~9KB, returning NULL silently — caller saw
     * "No root element was built" because tags weren't transformed.
     *
     * The character class also excludes `/` so the trailing `/>`
     * terminator of a self-closing tag stays visible to the closing
     * pattern. Without that exclusion the possessive `*+` would
     * swallow the `/` and the regex would fail to match (where the
     * non-possessive form previously backtracked to release it).
     *
     * An echo such as `{{ $attributes->class('p-4') }}` is one piece,
     * so that the `>` in its arrow is not taken for the tag's end.
     */
    private const ATTRIBUTES = '(?:[^>"\'\/{]++|"'.self::IN_DOUBLE_QUOTES.'"|\''.self::IN_SINGLE_QUOTES.'\'|'.self::BLADE_ECHO.'|\{)*+';

    /**
     * A `@navigate` and its route, as a pattern:
     *
     * - `@navigate='/route'`, or `@navigate.fade='/route'`
     * - `@navigate.fade="'/route', ['data' => 'val']"`
     * - `@navigate.fade('/route', ['data' => 'val'])`
     * - `@navigate.back`
     *
     * A name that has a quote right after it is a string in PHP, as in
     * `$attributes->only('@navigate')`, which is left alone. So are
     * the keys of the arrays that Blade makes of the attributes.
     */
    private const NAVIGATE = '@navigate\b(?:\.([\w.]++))?+(?!\.?["\'])(?:=\'([^\']*)\'|="([^"]*)"|(\((?:[^()]++|(?-1))*+\)))?';

    /** The tag of a Blade component, as a pattern that skips the places Blade reads no tags in. */
    private const COMPONENT_TAG = '(?:\{\{--.*?--\}\}|(?<!@)@verbatim.*?@endverbatim|(?<!@)@php.*?@endphp)(*SKIP)(*F)'
        .'|<\s*x[-:](?:[^>"\'({]++|"[^"]*+"|\'[^\']*+\'|'.self::BLADE_ECHO.'|(\((?:[^()]++|(?-1))*+\))|[({])*+>';

    /** Blade conditionals other than @if that take an @else. */
    private const OTHER_ELSE_BLOCKS = ['auth', 'guest', 'can', 'cannot', 'canany', 'env', 'production', 'session', 'context', 'hasSection', 'sectionMissing'];

    /**
     * Marker stamped into every natively-compiled view (prepended to the
     * template as a raw PHP block, so it survives Blade compilation into
     * the compiled file's first bytes).
     *
     * Blade's compiled-view cache is keyed by path + mtime only — whether
     * THIS precompiler was active is not part of the key. So a view first
     * compiled by a web render (or `artisan view:cache`) is cached with
     * its native tags untouched, and a later native render would include
     * that poisoned file and collect zero elements ("No root element was
     * built by the Blade template"). The marker makes compiled output
     * self-describing: the native render path force-recompiles any
     * compiled file that lacks it. See compiledFileIsNative().
     *
     * Its number goes up when a change here must reach the views that
     * are compiled already, so they compile again. Those without a
     * number lose what a Blade component hands to a native tag.
     */
    public const COMPILED_MARKER = '/*nphp:native:2*/';

    /**
     * Whether the compiled file at $compiledPath was produced with this
     * precompiler active. Missing files return false; the caller's
     * compile() handles both cases identically.
     *
     * Not memoized across frames: in a long-lived dev-server process a web
     * request can recompile the same view without the marker between
     * native frames, so a cached "marked" answer could go stale. Within a
     * frame, use compiledFileIsNativeThisFrame(): the same view renders
     * once per row of a list of child components or @include partials,
     * and a head read each time adds up across the list.
     */
    public static function compiledFileIsNative(string $compiledPath): bool
    {
        if (! is_file($compiledPath)) {
            return false;
        }

        $head = @file_get_contents($compiledPath, false, null, 0, 256);

        return $head !== false && str_contains($head, self::COMPILED_MARKER);
    }

    /**
     * compiledFileIsNative(), read once per compiled file per native render
     * (beginRender()): a file found marked stays marked until the next one.
     * Outside a native render it reads the file every time.
     */
    public static function compiledFileIsNativeThisFrame(string $compiledPath): bool
    {
        if (self::$renderDepth > 0 && (self::$markedInFrame[$compiledPath] ?? null) === self::$frame) {
            return true;
        }

        if (! self::compiledFileIsNative($compiledPath)) {
            return false;
        }

        self::$markedInFrame[$compiledPath] = self::$frame;

        return true;
    }

    /**
     * Whether $key was already settled in this native render, recording it as
     * settled. The native render path checks a root view is compiled and
     * current once per render with it, however many child components render
     * that view. Outside a native render nothing is ever settled.
     */
    public static function onceThisFrame(string $key): bool
    {
        if (self::$renderDepth === 0) {
            return false;
        }

        if ((self::$settledInFrame[$key] ?? null) === self::$frame) {
            return true;
        }

        self::$settledInFrame[$key] = self::$frame;

        return false;
    }

    /**
     * A native Blade render begins. The outermost one (a screen's frame, a
     * partial() built outside render(), a streaming render) starts a new frame,
     * so compiled views are checked again, once each; nested ones (child
     * components, partials) share it. Pair with endRender().
     *
     * @internal NativeComponent brackets each native Blade render with these.
     */
    public static function beginRender(): void
    {
        if (self::$renderDepth++ === 0) {
            self::$frame++;
        }
    }

    /** @internal A native Blade render ended (see beginRender()). */
    public static function endRender(): void
    {
        self::$renderDepth = max(0, self::$renderDepth - 1);
    }

    /**
     * Whether native-tag transformation is currently active.
     *
     * The precompiler is registered globally on the Blade compiler, so it is
     * invoked while compiling *every* view — including plain web pages,
     * Livewire components, Flux, and Laravel's own exception renderer. Bare
     * short-form tags like `<button>` collide with real HTML, so transforming
     * those views would rewrite legitimate markup (e.g. an Alpine
     * `<button :class="{ ... }">` becomes invalid PHP and fatals).
     *
     * Native views are only ever compiled from `NativeComponent`'s render path,
     * which flips this flag on for the duration of the compile. Everywhere else
     * the precompiler is a no-op. See NativeComponent::renderBladeBoundToSelf().
     */
    private static bool $active = false;

    /** Counts outermost native renders (beginRender()), to scope the per-frame checks. */
    private static int $frame = 0;

    /** How many native Blade renders are open (beginRender() / endRender()). */
    private static int $renderDepth = 0;

    /** @var array<string, int> Compiled path => the frame it was last found marked in */
    private static array $markedInFrame = [];

    /** @var array<string, int> onceThisFrame() key => the frame it was settled in */
    private static array $settledInFrame = [];

    public static function active(): bool
    {
        return self::$active;
    }

    /**
     * Toggle native-tag transformation, returning the previous state so callers
     * can restore it (the render path can re-enter for nested partials).
     */
    public static function setActive(bool $active): bool
    {
        $previous = self::$active;
        self::$active = $active;

        return $previous;
    }

    /**
     * Register extra `@event` names so they compile like `@change`.
     * Names are global at compile time. Core names are ignored.
     *
     * @param  string[]  $names
     */
    public static function registerElementEvents(array $names): void
    {
        foreach ($names as $name) {
            if (! is_string($name) || $name === '' || ! preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/', $name)) {
                continue;
            }

            if (in_array($name, self::CORE_ELEMENT_EVENTS, true) || in_array($name, self::$customElementEvents, true)) {
                continue;
            }

            self::$customElementEvents[] = $name;
        }

        self::$compiledNames = [];
    }

    /**
     * @return string[]
     */
    public static function customElementEvents(): array
    {
        return self::$customElementEvents;
    }

    /** Drop plugin-registered names. Used by tests. */
    public static function resetElementEvents(): void
    {
        self::$customElementEvents = [];
        self::$compiledNames = [];
    }

    /** Known `@event` names, longest first, preg_quoted. */
    private static function elementEventAlternation(): string
    {
        $names = array_merge(self::CORE_ELEMENT_EVENTS, self::$customElementEvents);
        usort($names, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return implode('|', array_map(static fn (string $name) => preg_quote($name, '/'), $names));
    }

    /**
     * Bare tag names (without the `native:` prefix) that should also be
     * recognized as native elements. Populated by the service provider
     * from `ElementRegistry::all()` (types converted snake_case →
     * kebab-case) so both `<native:column>` and `<column>` compile to
     * the same NativeElementCollector calls.
     *
     * @var string[]
     */
    private array $shortFormTags;

    /** Precomputed alternation regex group (e.g. `column|row|stack|...`). */
    private ?string $shortFormAlt;

    /**
     * @param  string[]  $shortFormTags  Bare tag names to recognize alongside `<native:*>`.
     */
    public function __construct(array $shortFormTags = [])
    {
        $this->shortFormTags = $shortFormTags;

        // Sort by descending length so the regex alternation matches the
        // longest tag first — otherwise `<top-bar-action>` would tokenize
        // as `<top-bar>` with `-action` left over as attrs when both
        // names are in the list.
        $sorted = $shortFormTags;
        usort($sorted, fn ($a, $b) => strlen($b) - strlen($a));

        $this->shortFormAlt = $sorted === []
            ? null
            : implode('|', array_map('preg_quote', $sorted));
    }

    public function __invoke(string $value): string
    {
        // Only rewrite native tags when compiling a native view. For every
        // other view (web pages, Livewire, Flux, the exception renderer) leave
        // the source untouched so bare `<button>`/`<text>` etc. stay as HTML.
        if (! self::$active) {
            return $value;
        }

        // A bare tag no registered element claims is left as markup, and a
        // native render drops markup on the floor. Say so before that happens.
        $this->reportUnknownBareTags($value);

        // Stamp the compiled output as natively-compiled (see COMPILED_MARKER).
        // No trailing newline — line numbers in compile errors stay unchanged.
        $value = '<?php '.self::COMPILED_MARKER.' ?>'.$value;

        // The directives ahead of renameAttributes() are more than a name.
        // ForwardedAttributes::compile() does the same for those that a
        // Blade component hands on, so one that is new goes in both.

        // Expand `native:poll` into a `native-poll="<ms>"` attribute. The
        // attribute parser doesn't accept ':' in names, so the directive
        // is normalized here (compile-time) to a plain hyphenated attr the
        // collector reads to register a frame-level re-render timer:
        //
        //     native:poll              — default 2s
        //     native:poll="1s"         — value form (1s / 500ms / 1500)
        //     native:poll.2s           — Livewire-style modifier form
        //
        // Re-rendering is whole-screen (like Livewire's wire:poll), so the
        // value is the cadence at which this screen re-renders; any live
        // expression inside (e.g. {{ now() }}) refreshes on each tick.
        //
        // A name with a quote right after it is a string in PHP, as in
        // `$attributes->only('native:poll')`, and is left as it is.
        $value = preg_replace_callback(
            '/native:poll\b(?:\.([a-zA-Z0-9.]++))?+(?!\.?["\'])(?:=["\']([^"\']*)["\'])?/',
            fn ($m) => 'native-poll="'.self::pollMs(
                ($m[2] ?? '') !== '' ? $m[2] : ($m[1] ?? '')
            ).'"',
            $value
        );

        $value = preg_replace_callback('/'.self::NAVIGATE.'/', fn ($m) => self::compileNavigateDirective('_navigate', $m), $value);

        $value = self::renameAttributes($value);

        $this->reportUnreadableTags($value);

        return $this->compileBlocks($this->compileTags($value));
    }

    /**
     * Bind a `@navigate` on the tag of a Blade component to its route. Blade
     * reads those tags before this class does and keeps the attributes as
     * text, so without this, the PHP that names a route would not run.
     */
    public function bindNavigation(string $value): string
    {
        if (! self::$active || ! str_contains($value, '@navigate')) {
            return $value;
        }

        return preg_replace_callback('/'.self::COMPONENT_TAG.'/s', fn ($tag) => preg_replace_callback(
            '/(?:"[^"]*+"|\'[^\']*+\'|'.self::BLADE_ECHO.')(*SKIP)(*F)|'.self::NAVIGATE.'/',
            fn ($m) => self::compileNavigateDirective('@navigate', $m),
            $tag[0],
        ), $value);
    }

    /**
     * Give the directives and events of a tag the names that the attribute
     * parser takes, and their aliases the one name they each stand for.
     */
    private static function renameAttributes(string $value): string
    {
        // Rename `native:key="…"` → `native-key="…"` so the attribute parser
        // (which rejects ':' in names) preserves it. This is a pure name rename
        // (value untouched, so blade expressions like "{{ $m['id'] }}" survive),
        // giving list items a stable node id (FNV-1a hash of parent_path/key) —
        // the blade equivalent of ->key() in the programmatic path. Keyed items
        // keep their identity as a list grows/reorders, instead of falling back
        // to positional ids that shift following siblings.
        $value = str_replace('native:key=', 'native-key=', $value);

        // `@model` is the older way to write a live `native:model`. It's
        // kept for older views, so prefer `native:model` in new ones.
        $value = preg_replace('/@model(?==["\'])/', 'native:model', $value);

        // Tap spellings are aliases of the press family — `@tap` is the
        // mobile-native way to say `@tap`, and both are supported for
        // good. They rewrite straight to the *canonical* underscored attr,
        // so nothing downstream (collector, Element, wire format, testing
        // suite) ever learns a second name, and every existing app written
        // against `@tap` compiles byte-identically.
        // Longer spellings precede their prefix, as in the canonical pass
        // below. `@doubleTap` is untouched: the alternation is anchored at
        // `@`, so `tap` can't match mid-word.
        $value = preg_replace_callback(
            '/@(longTap|tapDown|tapUp|tap)=/',
            fn ($m) => '_'.self::TAP_ALIASES[$m[1]].'=',
            $value
        );

        $value = preg_replace_callback(
            '/@(zoomEnd)=/',
            fn ($m) => '_'.self::ZOOM_ALIASES[$m[1]].'=',
            $value
        );

        // A modifier on a known event, `@doubleTap.zoom="2"`, makes the value
        // data for the element instead of a handler: nothing registers a
        // callback, and the element reads `_doubleTap.zoom` itself (a gesture
        // area zooms on the phone without asking PHP). An element with no
        // use for a modifier ignores it, as it does any attr it doesn't know.
        // Runs before the plain pass, which needs `=` straight after the name.
        $value = preg_replace('/@('.self::elementEventAlternation().')\.([a-zA-Z][a-zA-Z0-9]*)=/', '_$1.$2=', $value);

        // Convert known `@event=` attributes (core + plugin-registered) to
        // underscored versions before Blade interprets @ as a directive.
        // Longer spellings precede their prefix (`pressDown`/`pressUp` before
        // `press`, `swipeDelete` before `swipe`) so they win the longer match.
        $value = preg_replace('/@('.self::elementEventAlternation().')=/', '_$1=', $value);

        // Any REMAINING `@name="..."` attribute is a child-component event
        // binding — the tag-level half of `$this->emit()`:
        //
        //     <native:order-row :order="$o" @order-shipped="markShipped({{ $o->id }})" />
        //
        // Rewritten to a plain `_event-name` attribute (the attr parser
        // rejects '@'), which mountChildComponent() strips off and maps to
        // the parent method when the child emits that event. Runs AFTER
        // every known directive pass, so only unknown `@x=` spellings reach
        // it; the leading whitespace requirement keeps it in attribute
        // position (an inline `a@b=` in text is left alone). On a plain
        // element the attribute is stripped by the collector — components
        // are resolved at runtime, so compile time can't tell the two apart.
        return preg_replace('/(?<=\s)@([a-zA-Z][a-zA-Z0-9_-]*)=/', '_event-$1=', $value);
    }

    private function compileTags(string $value): string
    {
        $attrs = '('.self::ATTRIBUTES.')';

        // 1. Self-closing tags: <native:type attrs />
        $value = preg_replace_callback(
            '/<\s*native\s*:\s*([a-zA-Z0-9\-_]+)\s*'.$attrs.'\s*\/>/s',
            fn ($m) => $this->compileSelfClosing($m[1], trim($m[2] ?? '')),
            $value
        );

        // 2. Closing tags: </native:type>
        $value = preg_replace_callback(
            '/<\/\s*native\s*:\s*([a-zA-Z0-9\-_]+)\s*>/s',
            fn ($m) => $this->compileClosing($m[1]),
            $value
        );

        // 3. Opening tags: <native:type attrs>
        $value = preg_replace_callback(
            '/<\s*native\s*:\s*([a-zA-Z0-9\-_]+)\s*'.$attrs.'\s*>/s',
            fn ($m) => $this->compileOpening($m[1], trim($m[2] ?? '')),
            $value
        );

        // Short-form pass — same compilation, no `native:` prefix required.
        // Tag must be in the registered-element allowlist so we don't
        // accidentally rewrite arbitrary markup. Order matches the
        // prefixed pass: self-closing, then closing, then opening.
        if ($this->shortFormAlt !== null) {
            $alt = $this->shortFormAlt;

            $value = preg_replace_callback(
                '/<\s*('.$alt.')\s*'.$attrs.'\s*\/>/s',
                fn ($m) => $this->compileSelfClosing($m[1], trim($m[2] ?? '')),
                $value
            );

            $value = preg_replace_callback(
                '/<\/\s*('.$alt.')\s*>/s',
                fn ($m) => $this->compileClosing($m[1]),
                $value
            );

            $value = preg_replace_callback(
                '/<\s*('.$alt.')\s*'.$attrs.'\s*>/s',
                fn ($m) => $this->compileOpening($m[1], trim($m[2] ?? '')),
                $value
            );
        }

        return $value;
    }

    /**
     * What a native tag calls an attribute that was written on the tag of
     * a Blade component. Blade keeps the name as it is, so `@press` is
     * `_press` here, and the other events are renamed the same way.
     *
     * Directives that change more than a name, like `native:poll`, are
     * not known here. ForwardedAttributes::compile() handles those.
     *
     * @internal
     */
    public static function compiledName(string $name): string
    {
        // It is written as in a tag, which is what the patterns read.
        return self::$compiledNames[$name] ??= trim(self::renameAttributes(" {$name}="), ' =');
    }

    /**
     * Mark each Blade `@if`, `@unless`, `@isset`, `@switch`, loop and
     * `@include` so the collector gives the whole block one position among
     * its parent's children, and numbers what it emits within the block (see
     * NativeElementCollector::openBlock()). An element's id then only
     * changes when something before it in its own block changes, not when
     * an `@if` above it starts or stops rendering.
     *
     * Runs last, on what the tag passes left, and only touches the
     * template's text, so a directive inside a compiled tag's attributes is
     * left as it was.
     */
    private function compileBlocks(string $value): string
    {
        if (! str_contains($value, '@')) {
            return $value;
        }

        // Open blocks, innermost last: [kind, branches so far].
        $open = [];
        $out = '';

        foreach (token_get_all($value) as $token) {
            if (! is_array($token) || $token[0] !== T_INLINE_HTML) {
                $out .= is_array($token) ? $token[1] : $token;

                continue;
            }

            // Echoes are PHP, not directives: `{{ '@if(' }}` stays as it is.
            foreach (preg_split('/(\{\{.*?\}\}|\{!!.*?!!\})/s', $token[1], -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
                $out .= $i % 2 === 1 ? $part : $this->compileBlocksIn($part, $open);
            }
        }

        return $out;
    }

    /** @param  list<array{0: string, 1: int}>  $open */
    private function compileBlocksIn(string $html, array &$open): string
    {
        $out = '';
        $offset = 0;

        while (preg_match('/\B@(@?\w+)([ \t]*)/', $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $m[0][1];
            $name = $m[1][0];
            $end = $start + strlen($m[0][0]);

            if ($args = (($html[$end] ?? '') === '(')) {
                $end = $this->endOfParentheses($html, $end) ?? $end;
            } else {
                // Only the name belongs to the directive.
                $end = $start + 1 + strlen($name);
            }

            [$before, $after] = $this->blockCalls($name, $args, $open);
            $out .= substr($html, $offset, $start - $offset).$before.substr($html, $start, $end - $start).$after;
            $offset = $end;
        }

        return $out.substr($html, $offset);
    }

    /**
     * The collector calls to put before and after one directive.
     *
     * @param  list<array{0: string, 1: int}>  $open
     * @return array{0: string, 1: string}
     */
    private function blockCalls(string $name, bool $args, array &$open): array
    {
        $C = self::C;
        $top = $open === [] ? null : $open[count($open) - 1][0];
        $block = "<?php {$C}::openBlock(); ?>";
        $close = "<?php {$C}::closeBlock(); ?>";

        switch (true) {
            case $args && in_array($name, ['if', 'unless', 'isset'], true):
                $open[] = ['if', 0];

                return [$block, "<?php {$C}::blockSegment(0); ?>"];

            case $top === 'if' && (($name === 'elseif' && $args) || $name === 'else'):
            case $top === 'switch' && (($name === 'case' && $args) || $name === 'default'):
                $branch = ++$open[count($open) - 1][1];

                return ['', "<?php {$C}::blockSegment({$branch}); ?>"];

            case $top === 'if' && in_array($name, ['endif', 'endunless', 'endisset'], true):
            case $top === 'loop' && in_array($name, ['endforeach', 'endfor', 'endwhile', 'endforelse'], true):
            case $top === 'switch' && $name === 'endswitch':
                array_pop($open);

                return ['', $close];

            case $args && in_array($name, ['foreach', 'forelse', 'for', 'while'], true):
                $open[] = ['loop', 0];

                return [$block, "<?php {$C}::blockSegment(); ?>"];

            case $top === 'loop' && $name === 'empty' && ! $args:
                // @forelse's empty branch.
                return ['', "<?php {$C}::blockSegment('empty'); ?>"];

            case $args && $name === 'switch':
                // Nothing may sit between @switch and its first @case, so
                // the branches are marked after each case instead.
                $open[] = ['switch', -1];

                return [$block, ''];

            case $args && preg_match('/^(include(If|When|Unless|First)?|each)$/', $name) === 1:
                return [$block, $close];

                // Blocks with an @else of their own: tracked so their @else isn't
                // taken for an enclosing @if's.
            case in_array($name, self::OTHER_ELSE_BLOCKS, true) || ($args && $name === 'empty'):
                $open[] = [$name, 0];

                return ['', ''];

            case $top !== null && $name === 'end'.$top:
                array_pop($open);

                return ['', ''];
        }

        return ['', ''];
    }

    /**
     * Offset just past the `)` closing the `(` at $offset, or null if none.
     *
     * Picks the same `)` Blade does in BladeCompiler::compileStatements():
     * the first one where the arguments so far tokenise as PHP with as many
     * `(` as `)`, ending in that `)`. Strings and comments are tokens of
     * their own, so a bracket or quote inside one doesn't count.
     */
    private function endOfParentheses(string $html, int $offset): ?int
    {
        $end = $offset;

        while (($end = strpos($html, ')', $end)) !== false) {
            $end++;

            if ($this->hasBalancedParentheses(substr($html, $offset, $end - $offset))) {
                return $end;
            }
        }

        return null;
    }

    /** BladeCompiler::hasEvenNumberOfParentheses(), which is protected. */
    private function hasBalancedParentheses(string $expression): bool
    {
        $tokens = token_get_all('<?php '.$expression);

        if (end($tokens) !== ')') {
            return false;
        }

        $depth = 0;

        foreach ($tokens as $token) {
            if ($token === '(') {
                $depth++;
            } elseif ($token === ')') {
                $depth--;
            }
        }

        return $depth === 0;
    }

    /**
     * Find bare tags in a native view that will not compile to an element,
     * and report the ones that were clearly meant as one: a first-party
     * plugin element that isn't registered, a child component written
     * without the `native:` prefix, or any hyphenated custom-element name.
     * Single-word unknown tags are left alone, since those could be stray
     * HTML inside a text slot.
     *
     * With app.debug on this throws, so the compile fails with the tag named
     * in the error screen and in render tests. With it off the tag is
     * reported to the log and the screen renders without it, as before.
     * A release build should not lose a whole screen to a missing element.
     */
    private function reportUnknownBareTags(string $value): void
    {
        $scan = $this->withoutWebviews($value);

        if (! preg_match_all('/<([a-zA-Z][a-zA-Z0-9]*(?:[-_][a-zA-Z0-9]+)*)(?=[\s\/>])/', $scan, $matches)) {
            return;
        }

        $known = array_flip($this->shortFormTags);

        $unknown = array_values(array_filter(
            array_unique($matches[1]),
            fn (string $tag) => ! isset($known[$tag]) && $this->looksLikeElement($tag),
        ));

        if ($unknown === []) {
            return;
        }

        $this->fail(UnknownElementException::forBareTags($unknown, $this->currentViewPath()));
    }

    /**
     * Find element tags that the passes below can't read, going by the same
     * pattern for the attributes, and report the first. They would be left as
     * markup, and dropped like an unknown tag.
     */
    private function reportUnreadableTags(string $value): void
    {
        $name = 'native\s*:\s*[a-zA-Z0-9\-_]+';

        if ($this->shortFormAlt !== null) {
            $name .= '|(?:'.$this->shortFormAlt.')(?=[\s\/>])';
        }

        // A tag that can be read is stepped over whole, with what is in its
        // attributes.
        $unreadable = "/<\s*(?:{$name})\s*".self::ATTRIBUTES."\s*\/?>(*SKIP)(*FAIL)|<\s*(?:{$name})/s";

        $scan = $this->withoutWebviews($value);

        if (preg_match($unreadable, $scan, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return;
        }

        // The events were renamed for the passes. Show them as they were.
        $source = preg_replace('/(?<=\s)_(?:event-)?(?=[a-zA-Z][\w.-]*=)/', '@', substr($scan, $m[0][1]));

        $this->fail(UnreadableTagException::forTag($source, $this->currentViewPath()));
    }

    /** A webview slot is an HTML document; its tags are not elements. */
    private function withoutWebviews(string $value): string
    {
        return preg_replace('/<\s*(?:native\s*:\s*)?webview\b.*?<\/\s*(?:native\s*:\s*)?webview\s*>/s', '', $value) ?? $value;
    }

    /** Stop a debug build. A release build carries on without the element. */
    private function fail(\RuntimeException $exception): void
    {
        if (config('app.debug', false)) {
            throw $exception;
        }

        report($exception);
    }

    private function looksLikeElement(string $tag): bool
    {
        if (str_contains($tag, '-')) {
            return true;
        }

        return UnknownElementHint::for($this->tagToType($tag)) !== null;
    }

    private function currentViewPath(): ?string
    {
        try {
            return app('blade.compiler')->getPath() ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function tagToType(string $tag): string
    {
        return str_replace('-', '_', $tag);
    }

    /**
     * What a `native:model="propName"`, with optional Livewire-style
     * modifiers, compiles to: `value`, `_change` and `sync-mode`.
     *
     *     native:model="name"                 — default live, echo-prevention
     *     native:model.live="name"            — explicit live
     *     native:model.blur="name"            — dispatch only on focus loss
     *     native:model.lazy="name"            — alias for .blur
     *     native:model.debounce.300ms="name"  — dispatch after Nms of inactivity
     *
     * This is the native counterpart to Livewire's `wire:model`. The two
     * address different rendering paths (native tree vs. WebView DOM) and
     * are not meant to be mixed on a single element.
     *
     * @return non-empty-list<string> The attributes, as items of a PHP array.
     */
    private function compileNativeModel(string $path, string $modifiers): array
    {
        [$syncMode, $debounceMs] = self::syncMode($modifiers);

        $parts = [
            "'value' => (".$this->compileModelRead($path).')',
            "'_change' => ".$this->compileAttributeValue("__syncProperty('{$path}')"),
            "'sync-mode' => '{$syncMode}'",
        ];

        if ($debounceMs > 0) {
            $parts[] = "'debounce-ms' => '{$debounceMs}'";
        }

        return $parts;
    }

    /**
     * When a `native:model` sends its value, by modifiers such as `blur` or
     * `debounce.300ms`, and how long it waits for one that is debounced.
     *
     * @internal
     *
     * @return array{string, int} The mode, and milliseconds.
     */
    public static function syncMode(string $modifiers): array
    {
        [$mode, $wait] = explode('.', $modifiers) + ['', ''];

        return match ($mode) {
            'blur', 'lazy' => ['blur', 0],
            // A wait that is missing or misspelled is 300ms, so a typo keeps the mode.
            'debounce' => ['debounce', preg_match('/^(\d+)ms$/', $wait, $m) === 1 ? (int) $m[1] : 300],
            default => ['live', 0],
        };
    }

    /**
     * The PHP expression a model binding reads its value from: the view
     * variable itself (`name` → `$name`), or a path into it, read the way
     * ComponentState::set() writes it (`profile.name` →
     * `data_get($profile, 'name')`).
     *
     * The root is read directly, so a binding to a variable the view
     * doesn't have fails like `{{ $usrname }}` does, with "Undefined
     * variable $usrname". Such a binding could never be written either:
     * ComponentState::set() ignores a root that isn't a public property.
     * A missing key below the root reads as null, because the first
     * write creates it.
     *
     * A root that isn't a variable name, such as one built with `{{ }}`,
     * can't be read directly and keeps the lookup through the view's
     * variables.
     */
    private function compileModelRead(string $path): string
    {
        [$root, $rest] = array_pad(explode('.', $path, 2), 2, null);

        if ($root === 'this' || preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $root) !== 1) {
            return 'data_get(get_defined_vars(), '.var_export($path, true).')';
        }

        return $rest === null ? '$'.$root : 'data_get($'.$root.', '.$this->compileAttributeValue($rest).')';
    }

    private function compileSelfClosing(string $tag, string $rawAttrs): string
    {
        $type = $this->tagToType($tag);
        $attrs = $this->compileAttributes($rawAttrs);

        // A self-closing <text /> carries attribute text only. Route it
        // through textLeaf so a whitespace-* class governs `:text`
        // exactly as the paired form does at textClose.
        if ($tag === 'text') {
            return '<?php '.self::C."::textLeaf({$attrs}); ?>";
        }

        // <native:virtual-list /> is special: open the element, loop the
        // window, render the `item` Blade view once per index (each render
        // streams its own native tags into the same collector), then close.
        // Lets the user write a single self-closing tag while we silently
        // open/iterate/close behind the scenes — keeps the DX symmetric
        // with `<native:list>` even though semantically this is a
        // container element.
        if ($type === 'virtual_list') {
            return $this->compileVirtualList($attrs);
        }

        return '<?php '.self::C."::leaf('{$type}', {$attrs}); ?>";
    }

    private function compileVirtualList(string $attrs): string
    {
        $C = self::C;

        return "<?php \$__vlAttrs = {$attrs};
            \$__vlItem = \$__vlAttrs['item'] ?? null;
            unset(\$__vlAttrs['item']);
            \$__vlFrom = (int)(\$__vlAttrs['from'] ?? \$__vlAttrs['window_from'] ?? \$__vlAttrs['windowFrom'] ?? 0);
            \$__vlTo = (int)(\$__vlAttrs['to'] ?? \$__vlAttrs['window_to'] ?? \$__vlAttrs['windowTo'] ?? \$__vlFrom + 29);
            \$__vlCount = (int)(\$__vlAttrs['count'] ?? 0);
            {$C}::open('virtual_list', \$__vlAttrs);
            {$C}::openBlock();
            if (\$__vlItem && \$__vlCount > 0) {
                \$__vlEnd = min(\$__vlTo, \$__vlCount - 1);
                for (\$__vlI = max(0, \$__vlFrom); \$__vlI <= \$__vlEnd; \$__vlI++) {
                    {$C}::blockSegment(\$__vlI);
                    view(\$__vlItem, ['index' => \$__vlI])->render();
                }
            }
            {$C}::closeBlock();
            {$C}::close(); ?>";
    }

    private function compileOpening(string $tag, string $rawAttrs): string
    {
        $type = $this->tagToType($tag);
        $attrs = $this->compileAttributes($rawAttrs);

        // <text> captures its slot as ordered inline runs (nested <text> +
        // interleaved raw text, in document order) so the renderer composes one
        // wrapping attributed string. Other text-capture elements (button) keep
        // the flat-string slot path.
        if ($tag === 'text') {
            return '<?php '.self::C."::textOpen({$attrs}); ?>";
        }

        // Text-capture elements: save attrs and start output buffering
        if (isset(self::TEXT_ELEMENTS[$tag])) {
            return "<?php \$__nativeSlotAttrs = {$attrs}; ob_start(); ?>";
        }

        // Raw-slot elements: same buffering, but the slot is kept verbatim
        // on close — the markup itself is the payload.
        if (isset(self::RAW_SLOT_ELEMENTS[$tag])) {
            return "<?php \$__nativeSlotAttrs = {$attrs}; ob_start(); ?>";
        }

        // Container: push onto collector stack
        return '<?php '.self::C."::open('{$type}', {$attrs}); ?>";
    }

    private function compileClosing(string $tag): string
    {
        // <text> close — emit its captured inline runs (see textOpen).
        if ($tag === 'text') {
            return '<?php '.self::C.'::textClose(); ?>';
        }

        if (isset(self::TEXT_ELEMENTS[$tag])) {
            $propName = self::TEXT_ELEMENTS[$tag];
            $type = $this->tagToType($tag);

            $code = '<?php $__nativeSlot = preg_replace(\'/\s+/\', \' \', trim(html_entity_decode(strip_tags(ob_get_clean()), ENT_QUOTES, \'UTF-8\')));';

            if ($tag === 'button') {
                $code .= " if (\$__nativeSlot !== '' && !isset(\$__nativeSlotAttrs['label'])) { \$__nativeSlotAttrs['label'] = \$__nativeSlot; }";
            } else {
                $code .= " if (\$__nativeSlot !== '') { \$__nativeSlotAttrs['{$propName}'] = \$__nativeSlot; }";
            }

            $code .= ' '.self::C."::leaf('{$type}', \$__nativeSlotAttrs); ?>";

            return $code;
        }

        if (isset(self::RAW_SLOT_ELEMENTS[$tag])) {
            $propName = self::RAW_SLOT_ELEMENTS[$tag];
            $type = $this->tagToType($tag);

            // No strip_tags/entity decoding — the markup is the payload. An
            // explicit attribute (e.g. `:html`) wins over the captured slot.
            $code = '<?php $__nativeSlot = trim(ob_get_clean());';
            $code .= " if (\$__nativeSlot !== '' && !isset(\$__nativeSlotAttrs['{$propName}'])) { \$__nativeSlotAttrs['{$propName}'] = \$__nativeSlot; }";
            $code .= ' '.self::C."::leaf('{$type}', \$__nativeSlotAttrs); ?>";

            return $code;
        }

        // Container: pop from collector stack
        return '<?php '.self::C.'::close(); ?>';
    }

    /**
     * Compile an attribute value, interpolating Blade {{ }} and {!! !!} syntax.
     *
     * In native context we skip e() since there's no HTML to escape.
     *   "{{ $category }}"          → ($category)
     *   "{!! $raw !!}"             → ($raw)
     *   "Price: {{ $price }}/night" → 'Price: ' . ($price) . '/night'
     *   "plain text"                → 'plain text'
     */
    private function compileAttributeValue(string $value): string
    {
        // No Blade interpolation — return as literal string
        if (! preg_match('/\{\{|\{!!/', $value)) {
            return "'".addslashes($value)."'";
        }

        // Split on {{ expr }} and {!! expr !!} boundaries, keeping delimiters
        $parts = preg_split('/(\{\{.*?\}\}|\{!!.*?!!\})/s', $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        $segments = [];

        foreach ($parts as $part) {
            if (preg_match('/^\{\{\s*(.+?)\s*\}\}$/s', $part, $m)) {
                $segments[] = '('.trim($m[1]).')';
            } elseif (preg_match('/^\{!!\s*(.+?)\s*!!\}$/s', $part, $m)) {
                $segments[] = '('.trim($m[1]).')';
            } else {
                $segments[] = "'".addslashes($part)."'";
            }
        }

        return count($segments) === 1 ? $segments[0] : implode(' . ', $segments);
    }

    private static function compileNavigateDirective(string $name, array $directive): string
    {
        [, $modifiers, $route, $args, $parentheses] = $directive + ['', '', '', '', ''];

        ['type' => $type, 'transition' => $transition] = self::navigation(explode('.', $modifiers));
        $transition = $transition === null ? 'null' : "'{$transition}'";

        $args = trim(match (true) {
            $parentheses !== '' => substr($parentheses, 1, -1),
            $route !== '' => "'{$route}'",
            default => $args,
        });
        $nav = '\\'.self::class.'::nav';

        if ($args === '') {
            return ":{$name}=\"{$nav}('{$type}', {$transition})\"";
        }

        return ":{$name}=\"{$nav}('{$type}', {$transition}, {$args})\"";
    }

    /**
     * What the modifiers of a `@navigate` ask for, as arguments of nav().
     *
     * @internal
     *
     * @param  list<string>  $modifiers
     * @return array{type: string, transition: string|null}
     */
    public static function navigation(array $modifiers): array
    {
        $type = 'navigate';
        $transition = null;

        foreach ($modifiers as $modifier) {
            if (isset(self::NAVIGATE_TRANSITIONS[$modifier])) {
                $transition = self::NAVIGATE_TRANSITIONS[$modifier];
            } elseif (in_array($modifier, ['replace', 'exitToWeb', 'back'], true)) {
                $type = $modifier;
            }
        }

        return compact('type', 'transition');
    }

    /**
     * Runtime helper called from compiled templates to build navigation config.
     */
    public static function nav(string $type, ?string $transition, string $uri = '', array $data = []): array
    {
        return compact('type', 'transition', 'uri', 'data');
    }

    /**
     * Parse a `native:poll` duration spec into milliseconds.
     *   ''      → 2000 (default 2s)
     *   '500ms' → 500
     *   '1s' / '1.5s' → 1000 / 1500
     *   '750'   → 750 (bare number = ms, matching #[Poll(ms)])
     *
     * @internal
     */
    public static function pollMs(string $spec): int
    {
        $spec = trim($spec);

        if ($spec === '') {
            return 2000;
        }
        if (str_ends_with($spec, 'ms')) {
            return max(1, (int) round((float) substr($spec, 0, -2)));
        }
        if (str_ends_with($spec, 's')) {
            return max(1, (int) round((float) substr($spec, 0, -1) * 1000));
        }

        return max(1, (int) round((float) $spec));
    }

    private function compileAttributes(string $rawAttrs): string
    {
        if ($rawAttrs === '') {
            return '[]';
        }

        $parts = [];
        $echoes = [];
        $models = [];
        $changes = [];
        $remaining = $rawAttrs;

        while (($remaining = ltrim($remaining)) !== '') {
            // An echo hands over attributes of its own, most often
            // those of the Blade component that this tag is in.
            if (preg_match('/^'.self::BLADE_ECHO.'/', $remaining, $m)) {
                $echoes[] = $this->compileAttributeValue($m[0]);
                $remaining = substr($remaining, strlen($m[0]));

                continue;
            }

            // A model becomes several parts, and the second is its change.
            // The place of that one is kept, so that it can be replaced
            // when there is a handler or an echo on the tag as well.
            if (preg_match('/^native:model(?:\.([a-zA-Z0-9.]+))?\s*=\s*(?|"('.self::IN_DOUBLE_QUOTES.')"|\'('.self::IN_SINGLE_QUOTES.')\')/s', $remaining, $m)) {
                $models[count($parts) + 1] = $m[2];
                array_push($parts, ...$this->compileNativeModel($m[2], $m[1]));
                $remaining = substr($remaining, strlen($m[0]));

                continue;
            }

            // Dynamic attribute :name="expr"
            if (preg_match('/^:([a-zA-Z0-9_\-]+)\s*=\s*"('.self::IN_DOUBLE_QUOTES.')"/s', $remaining, $m)) {
                $parts[] = "'".addslashes($m[1])."' => (".$m[2].')';
                $remaining = substr($remaining, strlen($m[0]));

                continue;
            }

            // Dynamic attribute :name='expr'
            if (preg_match("/^:([a-zA-Z0-9_\\-]+)\\s*=\\s*'(".self::IN_SINGLE_QUOTES.")'/s", $remaining, $m)) {
                $parts[] = "'".addslashes($m[1])."' => (".$m[2].')';
                $remaining = substr($remaining, strlen($m[0]));

                continue;
            }

            // Static attribute name="value". The name may end in one
            // `.modifier`, as `_doubleTap.zoom` does (an event with a
            // modifier, renamed in renameAttributes()).
            if (preg_match('/^([a-zA-Z0-9_\-]+(?:\.[a-zA-Z][a-zA-Z0-9]*)?)\s*=\s*"('.self::IN_DOUBLE_QUOTES.')"/s', $remaining, $m)) {
                if ($m[1] === '_change') {
                    $changes[count($parts)] = $m[2];
                }
                $parts[] = "'".addslashes($m[1])."' => ".$this->compileAttributeValue($m[2]);
                $remaining = substr($remaining, strlen($m[0]));

                continue;
            }

            // Static attribute name='value'
            if (preg_match("/^([a-zA-Z0-9_\\-]+(?:\\.[a-zA-Z][a-zA-Z0-9]*)?)\\s*=\\s*'(".self::IN_SINGLE_QUOTES.")'/s", $remaining, $m)) {
                if ($m[1] === '_change') {
                    $changes[count($parts)] = $m[2];
                }
                $parts[] = "'".addslashes($m[1])."' => ".$this->compileAttributeValue($m[2]);
                $remaining = substr($remaining, strlen($m[0]));

                continue;
            }

            // Boolean attribute (standalone word)
            if (preg_match('/^([a-zA-Z0-9_\-]+)/', $remaining, $m)) {
                $parts[] = "'".$m[1]."' => true";
                $remaining = substr($remaining, strlen($m[0]));

                continue;
            }

            // Skip unrecognized character
            $remaining = substr($remaining, 1);
        }

        // The echo can bring a model or a handler of its own, so on this
        // tag they are folded together only as the view renders, when
        // the attributes of the tag, and of its echoes, are known.
        if ($echoes !== []) {
            foreach ($models as $at => $path) {
                $parts[$at] = "'native:model' => ".$this->compileAttributeValue($path);
            }

            return '\\'.ForwardedAttributes::class.'::over(['.implode(', ', $parts).'], '.implode(', ', $echoes).')';
        }

        // A model has a `_change` of its own, so an authored `@change` on
        // the same element is a second `_change` key and the later one
        // would silently win. Fold the pair into one callback instead —
        // sync the property, then call the handler with the same value
        // (see NativeComponent::__syncPropertyThen) — so the element still
        // carries a single change callback id. The handler is quoted at
        // runtime, after any `{{ }}` inside it has been interpolated.
        if (count($models) === 1 && count($changes) === 1) {
            $modelAt = array_key_first($models);
            $handlerAt = array_key_first($changes);

            $parts[$modelAt] = "'_change' => ".$this->compileAttributeValue("__syncPropertyThen('{$models[$modelAt]}', ")
                .'.var_export((string) '.$this->compileAttributeValue($changes[$handlerAt]).", true).')'";
            unset($parts[$handlerAt]);
        }

        return '['.implode(', ', $parts).']';
    }
}
