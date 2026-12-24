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

    private const C = '\\Native\\Mobile\\Edge\\NativeElementCollector';

    /** What Blade's component tag compiler leaves around a component, removed again at the end of its compile. */
    private const COMPONENT_BEGIN = '##BEGIN-COMPONENT-CLASS##';

    private const COMPONENT_END = '##END-COMPONENT-CLASS##';

    /** Cheap test for a view that has anything for compileComponentSlots() to do. */
    private const SLOT_DIRECTIVES = '/@(?:component|endComponentClass|slot|endslot|include|each)/i';

    /**
     * What is between the quotes of an attribute, as patterns. A Blade echo
     * counts as a whole, so the quotes in it don't end the attribute:
     *
     *     src="{{ public_path("img/logo.png") }}"
     */
    private const IN_DOUBLE_QUOTES = '(?:[^"{]++|'.self::BLADE_ECHO.'|\{)*+';

    private const IN_SINGLE_QUOTES = '(?:[^\'{]++|'.self::BLADE_ECHO.'|\{)*+';

    /** Stops at the next opening, so a stray `{{` doesn't run into a later echo. */
    private const BLADE_ECHO = '(?>\{\{(?:(?!\{\{).)*?\}\}|\{!!(?:(?!\{!!).)*?!!\})';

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
     */
    public const COMPILED_MARKER = '/*nphp:native*/';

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

        // Expand `native:model="propName"` (with optional Livewire-style
        // modifiers) into the equivalent `:value` + `_change` + `sync-mode`
        // attribute set. Supported shapes:
        //
        //     native:model="name"                 — default live, echo-prevention
        //     native:model.live="name"            — explicit live
        //     native:model.blur="name"            — dispatch only on focus loss
        //     native:model.lazy="name"            — alias for .blur
        //     native:model.debounce.300ms="name"  — dispatch after Nms of inactivity
        //
        // This is the native counterpart to Livewire's `wire:model`. The two
        // address different rendering paths (native tree vs. WebView DOM) and
        // are not meant to be mixed on a single element.
        $value = preg_replace_callback(
            '/native:model(\.[a-zA-Z0-9.]+)?=["\']([^"\']+)["\']/',
            fn ($m) => $this->compileNativeModel($m[2], $m[1] ?? ''),
            $value
        );

        // Legacy shorthand — `@model="propName"` expands to the live variant.
        // Kept for backwards compatibility; prefer `native:model` going forward.
        $value = preg_replace_callback(
            '/@model=["\']([^"\']+)["\']/',
            fn ($m) => $this->compileNativeModel($m[1], ''),
            $value
        );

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
        $value = preg_replace_callback(
            '/native:poll\b(?:\.([a-zA-Z0-9.]+))?(?:=["\']([^"\']*)["\'])?/',
            fn ($m) => 'native-poll="'.self::pollMsFromSpec(
                ($m[2] ?? '') !== '' ? $m[2] : ($m[1] ?? '')
            ).'"',
            $value
        );

        // Rename `native:key="…"` → `native-key="…"` so the attribute parser
        // (which rejects ':' in names) preserves it. This is a pure name rename
        // (value untouched, so blade expressions like "{{ $m['id'] }}" survive),
        // giving list items a stable node id (FNV-1a hash of parent_path/key) —
        // the blade equivalent of ->key() in the programmatic path. Keyed items
        // keep their identity as a list grows/reorders, instead of falling back
        // to positional ids that shift following siblings.
        $value = str_replace('native:key=', 'native-key=', $value);

        // Expand @navigate directives into :_navigate dynamic attribute
        // Short style:  @navigate.fade='/route'  or  @navigate='/route'
        // Paren style:  @navigate.fade('/route', ['data' => 'val'])
        // Quote style:  @navigate.fade="'/route', ['data' => 'val']"
        // Boolean style: @navigate.back
        $value = preg_replace_callback(
            '/@navigate\b(?:\.([\w.]+))?(?:=\'([^\']*)\'|="([^"]*)"|(\((?:[^()]*|\([^()]*\))*\)))?/',
            fn ($m) => $this->compileNavigateDirective(
                $m[1] ?? '',
                ! empty($m[4]) ? substr($m[4], 1, -1) : (($m[2] ?? '') !== '' ? "'{$m[2]}'" : ($m[3] ?? '')),
            ),
            $value
        );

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
        $value = preg_replace('/(?<=\s)@([a-zA-Z][a-zA-Z0-9_-]*)=/', '_event-$1=', $value);

        // The attribute-region pattern below uses possessive quantifiers
        // (`*+`) to keep PCRE from catastrophically backtracking when a
        // long template has many tags and quoted attribute values. The
        // earlier non-possessive form hit PHP's pcre.backtrack_limit on
        // templates above ~9KB, returning NULL silently — caller saw
        // "No root element was built" because tags weren't transformed.
        //
        // The character class also excludes `/` so the trailing `/>`
        // terminator of a self-closing tag stays visible to the closing
        // pattern. Without that exclusion the possessive `*+` would
        // swallow the `/` and the regex would fail to match (where the
        // non-possessive form previously backtracked to release it).
        $quoted = '(?:"'.self::IN_DOUBLE_QUOTES.'"|\''.self::IN_SINGLE_QUOTES.'\')';
        $attrs = '((?:[^>"\'\/]*+'.$quoted.'[^>"\'\/]*+)*+|[^>"\'\/]*+)';

        $this->reportUnreadableTags($value, $attrs);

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

        // Slots first: the calls they add go around directives that
        // compileBlocks() then brackets in turn.
        return $this->compileBlocks($this->compileComponentSlots($value));
    }

    /**
     * Bracket Blade components and their slots with collector calls, so
     * native elements written inside `<x-card>…</x-card>` end up where the
     * card's view echoes `{{ $slot }}` and not ahead of the card itself.
     * NativeElementCollector::beginComponent() explains the runtime half.
     *
     * Blade compiles component tags before any precompiler runs, so what
     * arrives here is its intermediate form, the same on Laravel 10 to 13:
     *
     *     <x-card>         ##BEGIN-COMPONENT-CLASS##@component(…)
     *                      <?php … $component->withAttributes([…]); ?>
     *     </x-card>         @endComponentClass##END-COMPONENT-CLASS##
     *     <x-slot:name>     @slot('name', null, […])
     *     </x-slot>         @endslot
     *
     * Only template text is touched, never the inside of a PHP block, so
     * the same words in a native tag's attribute are left alone.
     */
    private function compileComponentSlots(string $value): string
    {
        // Most native views use no components or includes at all.
        if (! preg_match(self::SLOT_DIRECTIVES, $value)) {
            return $value;
        }

        $tokens = token_get_all($value);
        $result = '';

        // A component's capture begins after its withAttributes() block,
        // the last piece of opening code Blade emits for the tag.
        $awaitingAttributes = false;
        $inAttributes = false;

        foreach ($tokens as $index => $token) {
            if (! is_array($token)) {
                $result .= $token;

                continue;
            }

            [$id, $text] = $token;

            if ($id === T_INLINE_HTML) {
                $result .= $this->compileSlotDirectives($text);

                $begin = strrpos($text, self::COMPONENT_BEGIN);
                $end = strrpos($text, self::COMPONENT_END);

                if ($begin !== false && ($end === false || $end < $begin)) {
                    $awaitingAttributes = true;
                } elseif ($end !== false) {
                    $awaitingAttributes = false;
                }

                continue;
            }

            if ($id === T_OPEN_TAG && $awaitingAttributes && $this->opensWithAttributes($tokens, $index)) {
                $inAttributes = true;
            }

            $result .= $text;

            if ($id === T_CLOSE_TAG && $inAttributes) {
                $result .= '<?php '.self::C.'::beginComponent(); ?>';
                $awaitingAttributes = $inAttributes = false;
            }
        }

        return $result;
    }

    /** Whether the PHP block opening at $index is `$component->withAttributes(…)`. */
    private function opensWithAttributes(array $tokens, int $index): bool
    {
        $code = '';

        for ($i = $index + 1; $i < count($tokens) && strlen($code) < 30; $i++) {
            $token = $tokens[$i];

            if (is_array($token) && $token[0] === T_WHITESPACE) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return str_starts_with($code, '$component->withAttributes(');
    }

    /** Add the collector calls around the slot directives in a stretch of template text. */
    private function compileSlotDirectives(string $html): string
    {
        $C = self::C;

        // Anything that opens a new output buffer: place the slots echoed
        // so far first, because their markers cannot be seen from inside it.
        $html = preg_replace(
            '/(?:'.self::COMPONENT_BEGIN.')?(?<![\w@])@(?:component(?:First)?|include\w*|each)[ \t]*\(/i',
            "<?php {$C}::flushSlots(); ?>\$0",
            $html
        );

        // Component close: hand the default slot's marker to Blade just
        // before it renders the component, and tidy up once it has.
        $html = str_replace(
            '@endComponentClass'.self::COMPONENT_END,
            "<?php echo {$C}::endSlot(); ?>@endComponentClass".self::COMPONENT_END."<?php {$C}::endComponent(); ?>",
            $html
        );

        // Named slot open. Only the buffered form a slot tag compiles to
        // (content null, then attributes); `@slot('title', 'Text')` has no
        // @endslot and must not start a capture.
        $html = preg_replace(
            '/(?<![\w@])@slot[ \t]*\((?:(?!@slot\b)[^\n])*?, null, \[/i',
            "<?php {$C}::beginSlot(); ?>\$0",
            $html
        );

        // Named slot close.
        return preg_replace(
            '/(?<![\w@])@endslot\b/i',
            "<?php echo {$C}::endSlot(); ?>\$0",
            $html
        );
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
    private function reportUnreadableTags(string $value, string $attrs): void
    {
        $name = 'native\s*:\s*[a-zA-Z0-9\-_]+';

        if ($this->shortFormAlt !== null) {
            $name .= '|(?:'.$this->shortFormAlt.')(?=[\s\/>])';
        }

        // A tag that can be read is stepped over whole, with what is in its
        // attributes.
        $unreadable = "/<\s*(?:{$name})\s*{$attrs}\s*\/?>(*SKIP)(*FAIL)|<\s*(?:{$name})/s";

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
     * Expand a `native:model` directive into the equivalent attribute triplet.
     *
     *   $prop       — the property name (as written in the Blade attribute)
     *   $modifiers  — the leading-dot chain (e.g. ".live", ".debounce.300ms"),
     *                 or empty string when no modifier was supplied
     *
     * Output format is a Blade attribute string (no surrounding whitespace).
     */
    private function compileNativeModel(string $prop, string $modifiers): string
    {
        $syncMode = 'live';
        $debounceMs = 0;

        if ($modifiers !== '') {
            $parts = explode('.', trim($modifiers, '.'));
            $head = $parts[0] ?? '';

            if ($head === 'blur' || $head === 'lazy') {
                $syncMode = 'blur';
            } elseif ($head === 'debounce') {
                $syncMode = 'debounce';
                // Accept `.debounce.300ms` — if the ms segment is missing or
                // malformed, fall back to a sensible 300ms default so typos
                // don't silently flip modes.
                if (isset($parts[1]) && preg_match('/^(\d+)ms$/', $parts[1], $m)) {
                    $debounceMs = (int) $m[1];
                } else {
                    $debounceMs = 300;
                }
            }
            // `.live` or anything unknown falls through to syncMode=live.
        }

        $out = ':value="'.$this->compileModelRead($prop).'" _change="__syncProperty(\''.$prop.'\')" sync-mode="'.$syncMode.'"';
        if ($debounceMs > 0) {
            $out .= ' debounce-ms="'.$debounceMs.'"';
        }

        return $out;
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

        return $rest === null ? '$'.$root : 'data_get($'.$root.', '.var_export($rest, true).')';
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

            $code = '<?php $__nativeSlot = preg_replace(\'/\s+/\', \' \', trim(html_entity_decode(strip_tags('.self::C.'::takeText()), ENT_QUOTES, \'UTF-8\')));';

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
            $code = '<?php $__nativeSlot = trim('.self::C.'::takeText());';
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

    private function compileNavigateDirective(string $modifiers, string $args): string
    {
        $parts = $modifiers !== '' ? explode('.', $modifiers) : [];

        $type = 'navigate';
        $transition = 'null';

        foreach ($parts as $part) {
            if (isset(self::NAVIGATE_TRANSITIONS[$part])) {
                $transition = "'".self::NAVIGATE_TRANSITIONS[$part]."'";
            } elseif (in_array($part, ['replace', 'exitToWeb', 'back'], true)) {
                $type = $part;
            }
        }

        $args = trim($args);
        $nav = '\\'.self::class.'::nav';

        if ($args === '') {
            return ":_navigate=\"{$nav}('{$type}', {$transition})\"";
        }

        return ":_navigate=\"{$nav}('{$type}', {$transition}, {$args})\"";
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
     */
    private static function pollMsFromSpec(string $spec): int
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
        $changes = [];
        $remaining = $rawAttrs;

        while (($remaining = ltrim($remaining)) !== '') {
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
            // modifier, rewritten in __invoke()).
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

        // `native:model` (and legacy `@model`) expand to
        // `_change="__syncProperty('prop')"`, so an authored `@change` on
        // the same element is a second `_change` key and the later one
        // would silently win. Fold the pair into one callback instead —
        // sync the property, then call the handler with the same value
        // (see NativeComponent::__syncPropertyThen) — so the element still
        // carries a single change callback id. The handler is quoted at
        // runtime, after any `{{ }}` inside it has been interpolated.
        if (count($changes) === 2) {
            $syncs = preg_grep("/^__syncProperty\\('[^']+'\\)$/", $changes);

            if (count($syncs) === 1) {
                $syncAt = array_key_first($syncs);
                $handlerAt = array_key_first(array_diff_key($changes, $syncs));
                $property = substr($syncs[$syncAt], strlen("__syncProperty('"), -2);

                $parts[$syncAt] = "'_change' => '__syncPropertyThen(\\'".addslashes($property)."\\', '"
                    .'.var_export((string) '.$this->compileAttributeValue($changes[$handlerAt]).", true).')'";
                unset($parts[$handlerAt]);
            }
        }

        return '['.implode(', ', $parts).']';
    }
}
