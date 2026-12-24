<?php

namespace Native\Mobile\Edge;

use InvalidArgumentException;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\Elements\Path;
use Native\Mobile\Edge\Elements\Refreshable;
use Native\Mobile\Edge\Elements\Row;
use Native\Mobile\Edge\Elements\ScrollView;
use Native\Mobile\Edge\Elements\Stack;
use Native\Mobile\Edge\Enums\AlignItems;
use Native\Mobile\Edge\Enums\AlignSelf;
use Native\Mobile\Edge\Enums\JustifyContent;
use Native\Mobile\Edge\Exceptions\ComponentSlotNotSupportedException;
use Native\Mobile\Edge\Exceptions\UnknownElementException;

class NativeElementCollector
{
    protected static array $stack = [];

    protected static array $roots = [];

    protected static bool $streaming = false;

    protected static ?CallbackRegistry $callbacks = null;

    /**
     * The component whose render is currently emitting into the collector —
     * the screen at the top level, or a child component while its scope is
     * open. Child-component tags mount through it (it owns the instance
     * map), which is how nesting recurses.
     */
    protected static ?NativeComponent $owner = null;

    /**
     * Depth of open child-component render scopes. 0 = the screen's own
     * render. While > 0, view()/partial() must not hard-reset the collector
     * (the parent's tree is live in $stack/$roots) — see the guards in
     * NativeComponent::view() and NativeElementCollector::capture().
     */
    protected static int $componentDepth = 0;

    /** Recursion guard — a component that mounts itself would loop forever. */
    protected const MAX_COMPONENT_DEPTH = 32;

    /**
     * Sentinel Element returned by view()/fromView() during a child render:
     * the child's elements were already emitted in place, so there is
     * nothing for the caller to attach. Compared by identity.
     */
    protected static ?Element $scopeMarker = null;

    /**
     * Tag names the collector handles itself (createElement's match arms +
     * the precompiler's special slots). These are never child components,
     * whatever the ComponentRegistry says.
     */
    protected const COLLECTOR_BUILTIN_TYPES = [
        'column', 'row', 'stack', 'scroll_view', 'pressable', 'canvas',
        'spacer', 'divider', 'bottom_bar', 'virtual_list',
        'text', 'button', 'webview',
    ];

    /**
     * Attributes read under their camelCase name that may also be written
     * in kebab-case: `fill-width` for `fillWidth`, `align-items` for
     * `alignItems`. The precompiler keeps attribute names as written, so
     * without this the kebab spellings were silently ignored.
     *
     * The layout and style keys are what TailwindParser emits and the
     * shared appliers read; the text keys let an explicit `font-size="30"`
     * beat a `text-lg` class (Text reads the camel key first, and class
     * keys are camel). `tintColor` is Image's.
     */
    protected const KEBAB_ALIASED_ATTRIBUTES = [
        // Layout
        'fillWidth', 'fillHeight', 'minWidth', 'maxWidth', 'minHeight', 'maxHeight',
        'aspectRatio', 'flexGrow', 'flexShrink', 'flexBasis', 'flexWrap', 'flexDirection',
        'alignItems', 'alignSelf', 'justifyContent',
        'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft',
        'marginTop', 'marginRight', 'marginBottom', 'marginLeft',
        'safeArea', 'safeAreaTop', 'safeAreaBottom',
        'positionType', 'positionTop', 'positionRight', 'positionBottom', 'positionLeft',
        // Style
        'borderRadius', 'borderWidth', 'borderColor', 'borderStyle',
        'borderRadiusTopLeft', 'borderRadiusTopRight', 'borderRadiusBottomRight', 'borderRadiusBottomLeft',
        'gradientFrom', 'gradientVia', 'gradientTo',
        'glowColor', 'glowRadius', 'glowOpacity', 'glassOpacity',
        // Text
        'fontSize', 'fontWeight', 'fontStyle', 'fontFamily', 'lineThrough', 'textTransform',
        'letterSpacing', 'maxLines', 'textAlign', 'lineHeight', 'lineHeightPx', 'minScale',
        'contentTransition', 'textOutline',
        // Image
        'tintColor',
    ];

    /**
     * Attributes that take a `SharedValue` or a `SharedColor` in place of a
     * number or a colour, with their name on the wire. The transforms and
     * opacity aren't here: buildAnimationProps() reads those itself.
     */
    protected const BOUND_ATTRIBUTES = [
        'width' => ['width', SharedValue::class],
        'height' => ['height', SharedValue::class],
        'borderRadius' => ['border-radius', SharedValue::class],
        'borderRadiusTopLeft' => ['radius_tl', SharedValue::class],
        'borderRadiusTopRight' => ['radius_tr', SharedValue::class],
        'borderRadiusBottomRight' => ['radius_br', SharedValue::class],
        'borderRadiusBottomLeft' => ['radius_bl', SharedValue::class],
        'borderWidth' => ['border-width', SharedValue::class],
        'elevation' => ['elevation', SharedValue::class],
        'blur' => ['blur', SharedValue::class],
        'glowRadius' => ['glow_radius', SharedValue::class],
        'glowOpacity' => ['glow_opacity', SharedValue::class],
        'glowColor' => ['glow_color', SharedColor::class],
        'padding' => ['padding', SharedValue::class],
        'paddingTop' => ['padding-top', SharedValue::class],
        'paddingRight' => ['padding-right', SharedValue::class],
        'paddingBottom' => ['padding-bottom', SharedValue::class],
        'paddingLeft' => ['padding-left', SharedValue::class],
        'margin' => ['margin', SharedValue::class],
        'marginTop' => ['margin-top', SharedValue::class],
        'marginRight' => ['margin-right', SharedValue::class],
        'marginBottom' => ['margin-bottom', SharedValue::class],
        'marginLeft' => ['margin-left', SharedValue::class],
        'gap' => ['gap', SharedValue::class],
        'fontSize' => ['font_size', SharedValue::class],
        'letterSpacing' => ['letter_spacing', SharedValue::class],
        'gradientFrom' => ['gradient_from', SharedColor::class],
        'gradientVia' => ['gradient_via', SharedColor::class],
        'gradientTo' => ['gradient_to', SharedColor::class],
        'bg' => ['bg', SharedColor::class],
        'color' => ['color', SharedColor::class],
        'borderColor' => ['border-color', SharedColor::class],
    ];

    /** One attribute for several, each of which can be given on its own too. */
    protected const BOUND_SIDES = [
        'padding' => ['paddingTop' => 'padding-top', 'paddingRight' => 'padding-right', 'paddingBottom' => 'padding-bottom', 'paddingLeft' => 'padding-left'],
        'margin' => ['marginTop' => 'margin-top', 'marginRight' => 'margin-right', 'marginBottom' => 'margin-bottom', 'marginLeft' => 'margin-left'],
        'border-radius' => ['borderRadiusTopLeft' => 'radius_tl', 'borderRadiusTopRight' => 'radius_tr', 'borderRadiusBottomRight' => 'radius_br', 'borderRadiusBottomLeft' => 'radius_bl'],
    ];

    /**
     * Wire prop for each side's border width, keyed to the TailwindParser
     * attribute that sets it. Clockwise from the top, as the renderers walk them.
     */
    protected const BORDER_SIDES = [
        'border_t' => 'borderTopWidth',
        'border_r' => 'borderRightWidth',
        'border_b' => 'borderBottomWidth',
        'border_l' => 'borderLeftWidth',
    ];

    /**
     * Phase 1 — Blade-side key-path stack for the streaming render path.
     *
     * `<native:row native:key="row-{{ $i }}">` works the same way
     * `Element::row(...)->key('row-$i')` does in the programmatic path:
     * an explicit `native:key` attr derives a stable node id via
     * FNV-1a hash of `(parent_path . '/' . key)`, so the native diff
     * sees the same id for the same logical row across renders even
     * when siblings reorder/insert.
     *
     * The stack holds one entry per currently-open container; the top
     * is the parent path used when hashing the next opened/leaf node.
     * `openStreaming` pushes, `closeStreaming` pops, `leafStreaming`
     * computes-but-doesn't-push. A node without `native:key` uses its
     * position (see $positions) as its path step, so every streamed node
     * gets an id derived from its path.
     */
    protected static array $keyPathStack = [];

    /** Ids handed out this streaming frame, for collision checks. */
    protected static array $streamedIds = [];

    /**
     * Where the next element goes, one cursor per open container with the
     * root's at index 0. A cursor is a stack of levels, each
     * `[prefix, next, block, segments]`: the base level numbers the
     * container's children 0, 1, 2…; openBlock() takes the next number for
     * a whole Blade `@if`, `@foreach`, `@switch` or child component and
     * pushes a level that numbers what the block emits as
     * `<block>:<segment>.<n>`.
     *
     * So an element's position, and its id, only depend on what comes
     * before it in its own block, not on how many elements an earlier
     * `@if` or loop emitted this frame. Without this, removing one
     * conditional element gave every later sibling the previous sibling's
     * id, and the renderers reused that sibling's state for it.
     *
     * @var list<list<array{0: string, 1: int, 2: string, 3: int}>>
     */
    protected static array $positions = [];

    /**
     * Frame-level re-render intervals (ms) collected from `native:poll`
     * attributes during the current render. Drained by the component via
     * takePollIntervals() before the tree is collected/published.
     */
    protected static array $pollIntervals = [];

    /**
     * Stack of in-progress `<text>` frames used to capture inline runs.
     *
     * A `<text>` with nested `<text>` children must emit ordered inline runs
     * (raw text + child runs, in document order) rather than a flattened
     * string, so the renderer composes them into ONE wrapping AttributedString/
     * AnnotatedString. Because raw text is echoed (buffered) while child runs
     * are collector calls, we buffer per-`<text>` and record each segment as an
     * ordered descriptor here; the outermost close emits the whole tree through
     * open()/leaf()/close() (which already dispatch streaming vs Element-tree).
     *
     * Each frame: ['attrs' => array, 'children' => list<descriptor>].
     * Descriptor: ['attrs' => array, 'children' => list<descriptor>|null]
     * (children === null means a leaf run).
     */
    protected static array $textFrames = [];

    /**
     * Open slot captures, innermost last — see beginComponent().
     *
     * Each frame: ['level' => int, 'state' => [stack, roots, textFrames, positions]].
     * `level` is the output-buffer depth its endSlot() runs at, which is
     * how a compiled endSlot() tells its own capture from someone else's.
     */
    protected static array $slotFrames = [];

    /**
     * Blade components between their opening tag and the end of their
     * render, innermost last.
     *
     * Each entry: ['level' => int, 'slots' => list<int>, 'rendering' => bool].
     * `level` is the buffer depth of the component's default slot, `slots`
     * the ids it captured, and `rendering` flips once its own view starts.
     */
    protected static array $slotComponents = [];

    /**
     * Captured slot elements by marker id, waiting to be placed where the
     * component echoes the slot. An entry empties once placed and goes
     * away when its component finishes.
     *
     * @var array<int, list<Element>>
     */
    protected static array $slots = [];

    /**
     * Ids of unplaced slots whose component view is rendering, so their
     * marker may be sitting in an output buffer. Buffers are only scanned
     * while this is non-empty, so a render without slots pays nothing.
     *
     * @var array<int, true>
     */
    protected static array $echoableSlots = [];

    /** Last marker id handed out in this render. */
    protected static int $slotSequence = 0;

    /**
     * A slot marker is these two control bytes around an id. Nobody types
     * them, and they survive trim() and e(), so Blade's own slot plumbing
     * carries the marker to wherever the component echoes the slot.
     */
    protected const SLOT_MARKER_OPEN = "\x02nphp-slot:";

    protected const SLOT_MARKER_CLOSE = "\x03";

    protected const SLOT_MARKER_PATTERN = '/\x02nphp-slot:(\d+)\x03/';

    /**
     * Plugin-registered attribute capture.
     *
     * Lets a package ship a custom Blade attribute that works on ANY
     * element — e.g. an analytics plugin capturing `track="signup-cta"`
     * into a prop its device SDK reads — without every Element subclass
     * having to know about it. Registered attributes are lifted into
     * props in createElement() and stripped before native attribute
     * handling, so they never leak onto the wire as junk.
     *
     * The reserved name 'class' captures the author's RAW class string
     * as written (Tailwind parsing still runs and is unaffected) — for
     * tooling that wants the classes themselves rather than the parsed
     * layout they produce.
     *
     * @var array<string, string> attribute name => prop name
     */
    protected static array $capturedAttributes = [];

    public static function captureAttribute(string $attribute, string $prop): void
    {
        static::$capturedAttributes[$attribute] = $prop;
    }

    /** @return array<string, string> */
    public static function capturedAttributes(): array
    {
        return static::$capturedAttributes;
    }

    public static function stopCapturingAttributes(): void
    {
        static::$capturedAttributes = [];
    }

    // ── Streaming control ────────────────────────────

    public static function setStreaming(bool $enabled): void
    {
        static::$streaming = $enabled;

        // Each streaming frame numbers its tree from the root again.
        static::$keyPathStack = [];
        static::$positions = [];
        static::$streamedIds = [];
    }

    public static function isStreaming(): bool
    {
        return static::$streaming;
    }

    /**
     * Bind the registry callbacks register into. Nullable so a caller that
     * swaps it for the length of a subtree (a package rendering part of a
     * view against its own registry) can put back exactly what it found,
     * including "nothing bound yet".
     */
    public static function setCallbacks(?CallbackRegistry $callbacks): void
    {
        static::$callbacks = $callbacks;
    }

    /** The registry currently bound, so a caller can save and restore it. */
    public static function callbacks(): ?CallbackRegistry
    {
        return static::$callbacks;
    }

    /**
     * The container element the last open() pushed, so a caller can keep
     * working on the node it just emitted. Null while streaming (nodes go
     * straight to C, there is no Element) and null between elements.
     */
    public static function openElement(): ?Element
    {
        $top = end(static::$stack);

        return $top instanceof Element ? $top : null;
    }

    // ── Child-component scopes ───────────────────────

    /**
     * Bind the component whose render is emitting into the collector.
     * The screen's view()/partial() paths set themselves here; child
     * scopes swap it via beginComponentScope().
     */
    public static function setOwner(?NativeComponent $owner): void
    {
        static::$owner = $owner;
    }

    /** The component whose render is emitting, if any. */
    public static function owner(): ?NativeComponent
    {
        return static::$owner;
    }

    public static function inComponentScope(): bool
    {
        return static::$componentDepth > 0;
    }

    /**
     * Enter a child component's render scope: callbacks registered while it
     * is open land in the CHILD's registry (so dispatch resolves them to the
     * child), and any `<native:*>` component tag it contains mounts through
     * the child. Elements still emit into the parent's tree at the current
     * position — the scope swaps ownership, not the collection target.
     *
     * Returns the saved state to hand back to endComponentScope(). Always
     * pair the two in try/finally — an unbalanced scope poisons every
     * later render in the process.
     */
    public static function beginComponentScope(CallbackRegistry $callbacks, NativeComponent $owner): array
    {
        if (static::$componentDepth >= static::MAX_COMPONENT_DEPTH) {
            throw new \RuntimeException(
                'Child component nesting exceeded '.static::MAX_COMPONENT_DEPTH
                .' levels — is a component mounting itself (directly or via a cycle)?'
            );
        }

        $saved = ['callbacks' => static::$callbacks, 'owner' => static::$owner];

        static::$componentDepth++;
        static::$callbacks = $callbacks;
        static::$owner = $owner;

        return $saved;
    }

    public static function endComponentScope(array $saved): void
    {
        static::$componentDepth--;
        static::$callbacks = $saved['callbacks'];
        static::$owner = $saved['owner'];
    }

    /** The identity-compared "already emitted in place" sentinel. */
    public static function scopeMarker(): Element
    {
        return static::$scopeMarker ??= Column::make();
    }

    /**
     * Attach a programmatically-built Element at the current tree position —
     * used when a child component's render() returns an Element instead of
     * a Blade view.
     */
    public static function attachElement(Element $element): void
    {
        if (static::$streaming) {
            throw new \RuntimeException(
                'A child component returned an Element from render() during a streaming render — '
                .'child components must render Blade views under streaming.'
            );
        }

        static::flushSlots();
        $element->placeAt(static::nextPosition());

        if (empty(static::$stack)) {
            static::$roots[] = $element;
        } else {
            static::$stack[count(static::$stack) - 1]->addChild($element);
        }
    }

    /**
     * Collect a detached subtree while a component scope is open, WITHOUT
     * resetting the live parent tree: swaps the working state out, runs the
     * render closure, and restores it. This is what keeps partial() safe to
     * call from inside a child component.
     */
    public static function capture(\Closure $render): Element
    {
        // Detached: wherever the caller puts it decides its position.
        return static::wrapRoots(static::captureRoots($render))->placeAt(null);
    }

    /**
     * capture(), handing back the top-level elements the closure built as
     * they are, rather than wrapped in one root. Attaching them in order
     * (attachElement()) puts the same tree in place as rendering there
     * would: how a #[Memo] child keeps what it built to reuse next frame.
     *
     * @return list<Element>
     */
    public static function captureRoots(\Closure $render): array
    {
        $saved = [static::$stack, static::$roots, static::$textFrames, static::$keyPathStack, static::$positions];
        static::$stack = [];
        static::$roots = [];
        static::$textFrames = [];
        static::$keyPathStack = [];
        static::$positions = [];

        // Slot captures belong to the tree they were opened in. The
        // detached render gets a clean set, and a render that throws
        // half way through a slot leaves nothing behind in the parent's.
        $savedSlots = [static::$slotFrames, static::$slotComponents, static::$slots, static::$echoableSlots];
        static::$slotFrames = [];
        static::$slotComponents = [];
        static::$slots = [];
        static::$echoableSlots = [];

        try {
            $render();

            return array_values(static::$roots);
        } finally {
            [static::$stack, static::$roots, static::$textFrames, static::$keyPathStack, static::$positions] = $saved;
            [static::$slotFrames, static::$slotComponents, static::$slots, static::$echoableSlots] = $savedSlots;
        }
    }

    /**
     * True when an emitted tag should mount a registered child component:
     * never for collector builtins or registered element types (elements
     * always win), and only while a component render context is bound.
     */
    protected static function isComponentTag(string $type): bool
    {
        return static::$owner !== null
            && ! in_array($type, static::COLLECTOR_BUILTIN_TYPES, true)
            && ! ElementRegistry::has($type)
            && ComponentRegistry::has($type);
    }

    /** Mount a child component at the current tree position. */
    protected static function mountComponent(string $type, array $attrs): void
    {
        $tag = str_replace('_', '-', $type);

        if (static::$owner === null) {
            throw new \RuntimeException(
                "Component tag <native:{$tag}> can only render inside a NativeComponent render."
            );
        }

        // One position for the whole child, so a child that renders more or
        // fewer elements this frame doesn't move its parent's later children.
        static::openBlock();

        try {
            static::$owner->mountChildComponent($tag, $attrs);
        } finally {
            static::closeBlock();
        }
    }

    /**
     * Reject slot content: the top of the stack being a ComponentTagFrame
     * means we are between a component tag's open and close.
     */
    protected static function guardAgainstComponentSlot(string $type): void
    {
        $top = end(static::$stack);

        if ($top instanceof ComponentTagFrame) {
            throw new ComponentSlotNotSupportedException($top->tag, $type);
        }
    }

    /**
     * Phase 1 — pull the `native:key` attribute off an attrs array and
     * derive the {nodeId, myKeyPath} pair to publish.
     *
     * Returns [id, myKeyPath]:
     *   - id = u32 hash of myKeyPath, which the caller passes as the
     *          `$id` argument to nphp_node_open/_leaf. The same tree gives
     *          the same ids as the Element-tree path (Element::toArray()).
     *   - myKeyPath = see Element::childKeyPath(). Containers push it as
     *                 the parent path of their children.
     *
     * Mutates `$attrs` to strip the `native:key` entry so it doesn't
     * leak into props/layout/style downstream.
     */
    protected static function resolveStreamingKey(array &$attrs): array
    {
        $parentPath = empty(static::$keyPathStack)
            ? ''
            : end(static::$keyPathStack);

        // `native-key` is the precompiled form of `native:key` (the attr parser
        // rejects ':' in names, so NativeTagPrecompiler renames it). Accept the
        // raw colon form too for the programmatic/streaming paths.
        $key = $attrs['native-key'] ?? $attrs['native:key'] ?? null;
        unset($attrs['native-key'], $attrs['native:key']);

        // Take the position even for a keyed node, as the Element-tree path
        // does, so a key doesn't renumber the siblings after it.
        $position = static::nextPosition();
        $myKeyPath = Element::childKeyPath($parentPath, $key !== null ? (string) $key : null, $position);

        return [Element::deriveNodeIdFromKeyPath($myKeyPath, static::$streamedIds), $myKeyPath];
    }

    // ── Positions ─────────────────────────────────────

    /** The next position in the innermost open container or block. */
    protected static function nextPosition(): string
    {
        if (static::$positions === []) {
            static::$positions = [[['', 0, '', 0]]];
        }

        $cursor = count(static::$positions) - 1;
        $level = count(static::$positions[$cursor]) - 1;

        return static::$positions[$cursor][$level][0].(static::$positions[$cursor][$level][1]++);
    }

    /** Number the children of a container that just opened from 0. */
    protected static function enterContainer(): void
    {
        static::$positions[] = [['', 0, '', 0]];
    }

    protected static function exitContainer(): void
    {
        array_pop(static::$positions);
    }

    /**
     * Start a block that takes one position whatever it emits: a Blade
     * `@if`, `@unless`, `@foreach`, `@forelse`, `@for`, `@while` or
     * `@switch` (the precompiler emits these calls around them), or a
     * child component.
     *
     * Blocks inside a `<text>` are left out: its runs are emitted when the
     * outermost text closes, after the block has already ended.
     */
    public static function openBlock(): void
    {
        if (static::$textFrames !== []) {
            return;
        }

        // A slot echoed just before the block is placed, and numbered, first.
        static::flushSlots();

        $block = static::nextPosition();
        static::$positions[count(static::$positions) - 1][] = [$block.':0.', 0, $block, 0];
    }

    /**
     * Number what follows in the current block as a new segment: a branch
     * of an `@if` or `@switch` (a fixed number, so each branch keeps its own
     * ids) or the next loop iteration (null counts them).
     */
    public static function blockSegment(int|string|null $segment = null): void
    {
        $cursor = count(static::$positions) - 1;
        $level = $cursor < 0 ? 0 : count(static::$positions[$cursor]) - 1;

        if (static::$textFrames !== [] || $level === 0) {
            return;
        }

        // A slot echoed at the end of the last loop iteration belongs to it.
        static::flushSlots();

        $current = &static::$positions[$cursor][$level];
        $segment ??= $current[3]++;
        $current[0] = $current[2].':'.$segment.'.';
        $current[1] = 0;
    }

    public static function closeBlock(): void
    {
        $cursor = count(static::$positions) - 1;

        if (static::$textFrames !== [] || $cursor < 0 || count(static::$positions[$cursor]) < 2) {
            return;
        }

        // A slot echoed as the last thing in the block belongs to it.
        static::flushSlots();

        array_pop(static::$positions[$cursor]);
    }

    // ── Streaming methods (write directly to C) ──────

    /**
     * Give every kebab-case spelling in KEBAB_ALIASED_ATTRIBUTES its camelCase
     * key, unless the camelCase key was written too. The kebab key stays, so
     * an element that reads it directly still sees it.
     */
    public static function normalizeAttributeNames(array $attrs): array
    {
        foreach (self::KEBAB_ALIASED_ATTRIBUTES as $camel) {
            $kebab = strtolower(preg_replace('/[A-Z]/', '-$0', $camel));

            if (array_key_exists($kebab, $attrs) && ! array_key_exists($camel, $attrs)) {
                $attrs[$camel] = $attrs[$kebab];
            }
        }

        return $attrs;
    }

    /**
     * Normalize attribute names, then fold `class` in under them: what the
     * classes set is the base, and an attribute written on the tag wins.
     */
    public static function resolveAttributes(array $attrs): array
    {
        $attrs = static::bindValues(static::normalizeAttributeNames($attrs));

        if (! isset($attrs['class'])) {
            return static::settleBindings($attrs);
        }

        $classAttrs = TailwindParser::parse($attrs['class']);
        unset($attrs['class']);

        if ($attrs === []) {
            return $classAttrs;
        }

        // A `:dark` array merges per key onto the class's dark companions
        // (e.g. `dark.bg` from `bg-theme-*`): its own keys win, the rest
        // survive instead of being replaced wholesale.
        if (is_array($classAttrs['dark'] ?? null) && is_array($attrs['dark'] ?? null)) {
            $attrs['dark'] = array_merge($classAttrs['dark'], $attrs['dark']);
        }

        return static::settleBindings(array_merge($classAttrs, $attrs));
    }

    /**
     * What a binding means along with the classes: `:padding` is for the
     * sides that have none of their own, and `:gradient-from` for the start
     * of the gradient the classes describe.
     */
    protected static function settleBindings(array $attrs): array
    {
        foreach (self::BOUND_SIDES as $wire => $sides) {
            $binding = $attrs['_bound'][$wire.'_sv'] ?? null;
            // One radius for all four corners has a shape of its own.
            if ($binding === null || ($wire === 'border-radius' && array_intersect_key($attrs, $sides) === [])) {
                continue;
            }

            unset($attrs['_bound'][$wire.'_sv']);
            foreach ($sides as $side => $prop) {
                if (! isset($attrs[$side])) {
                    $attrs['_bound'][$prop.'_sv'] = $binding;
                }
            }
        }

        foreach (['gradientFrom' => 'from', 'gradientVia' => 'via', 'gradientTo' => 'to'] as $attribute => $stop) {
            if (isset($attrs[$attribute])) {
                $attrs['gradient'] = (array) ($attrs['gradient'] ?? []);
                // The colour a binding is at is written the way native reads it already.
                $attrs['gradient'][$stop] = isset($attrs['_bound']["gradient_{$stop}_sv"])
                    ? $attrs[$attribute]
                    : sprintf('#%08X', SharedColor::parse($attrs[$attribute]));
                unset($attrs['gradient']['dark'.ucfirst($stop)]);
            }
        }

        return $attrs;
    }

    /**
     * Put the current number or colour in the place of each bound attribute,
     * so everything that reads it carries on as if it was written out, and
     * keep the binding itself for buildAnimationProps().
     */
    protected static function bindValues(array $attrs): array
    {
        $text = $attrs['text'] ?? null;
        if ($text instanceof SharedValue) {
            $text = $text->text();
        }
        if ($text instanceof SharedText) {
            $attrs['text'] = $text->value();
            $attrs['_bound'] = $text->props();
        }

        foreach (self::BOUND_ATTRIBUTES as $attribute => [$wire, $class]) {
            $value = $attrs[$attribute] ?? null;

            if (! $value instanceof SharedValue && ! $value instanceof SharedColor) {
                continue;
            }

            if (! $value instanceof $class) {
                throw new InvalidArgumentException($class === SharedColor::class
                    ? "`{$wire}` takes a colour. Make one from the value with interpolateColors()."
                    : "`{$wire}` takes a number, not a colour.");
            }

            // A size of 0 means no size was set to both renderers, which
            // would lay the element out at its content's size.
            $attrs[$attribute] = in_array($attribute, ['width', 'height'], true)
                ? max(0.01, $value->value())
                : $value->value();
            $attrs['_bound'][$wire.'_sv'] = (string) $value;
        }

        return $attrs;
    }

    public static function openStreaming(string $type, array $attrs): void
    {
        $attrs = static::resolveAttributes($attrs);

        [$nodeId, $myKeyPath] = static::resolveStreamingKey($attrs);
        static::$keyPathStack[] = $myKeyPath;
        static::enterContainer();

        $builtinTypes = ['column', 'row', 'stack', 'scroll_view', 'pressable', 'canvas'];

        if (in_array($type, $builtinTypes, true)) {
            $layout = static::buildLayoutArray($attrs);
            $style = static::buildStyleArray($attrs);
            $props = (isset($attrs['dark']) ? static::buildDarkProps($attrs) : [])
                + (isset($attrs['gradient']) ? static::buildGradientProps($attrs) : [])
                + static::buildCornerRadiusProps($attrs)
                + static::buildBorderProps($attrs)
                + static::buildAnimationProps($attrs)
                + static::buildHeroProps($attrs)
                + static::buildLayoutAnimationProps($attrs)
                + (isset($attrs['variants']) ? static::buildVariantProps($attrs, fn () => static::makeElement($type)) : []);
            $props += static::streamingBuiltinProps($type, $attrs);
            $onPress = static::resolveOnPress($attrs);
            $onLongPress = static::resolveOnLongPress($attrs);

            // Double-tap rides the props dict (not a dedicated node field).
            if (($doubleTap = static::resolveOnDoubleTap($attrs)) !== 0) {
                $props['on_double_tap'] = $doubleTap;
            }

            // Press-down/up ride the props dict too (see resolveOnPressDown).
            if (($pressDown = static::resolveOnPressDown($attrs)) !== 0) {
                $props['on_press_down'] = $pressDown;
            }
            if (($pressUp = static::resolveOnPressUp($attrs)) !== 0) {
                $props['on_press_up'] = $pressUp;
            }

            // ScrollView needs overflow: scroll so the flex layout doesn't constrain children
            if ($type === 'scroll_view') {
                $layout['overflow'] = 2;
            }
            // A horizontal scroll view lays its children out in a row, as
            // ScrollView::horizontal() does on the default path.
            if ($type === 'scroll_view' && ($props['axis'] ?? null) === 'horizontal' && ! isset($layout['flex_direction'])) {
                $layout['flex_direction'] = 1;
            }

            nphp_node_open(
                $type,
                ! empty($layout) ? $layout : null,
                ! empty($style) ? $style : null,
                ! empty($props) ? $props : null,
                $onPress,
                $onLongPress,
                $nodeId,
            );
        } else {
            // Plugin element — instantiate for resolveProps/applyAttributes
            $element = ElementRegistry::resolve($type);
            if (! $element) {
                throw UnknownElementException::forType($type);
            }

            $element->applyAttributes($attrs);
            static::applyLayout($element, $attrs);
            static::applyStyle($element, $attrs);
            static::applyCallbacks($element, $attrs);
            static::applyElementProps($element, $attrs);
            static::applySharedProps($element, $attrs);

            $layout = $element->getLayout();
            $style = $element->getStyle();
            $props = $element->getResolvedProps(static::$callbacks);
            $darkProps = (isset($attrs['dark']) ? static::buildDarkProps($attrs) : [])
                + (isset($attrs['variants']) ? static::buildVariantProps($attrs, fn () => static::makeElement($type)) : []);
            if (! empty($darkProps)) {
                $props = array_merge($props ?? [], $darkProps);
            }
            $onPress = $element->getPressCallbackId(static::$callbacks);
            $onLongPress = $element->getLongPressCallbackId(static::$callbacks);

            nphp_node_open(
                $element->wireType(),
                ! empty($layout) ? $layout : null,
                ! empty($style) ? $style : null,
                ! empty($props) ? $props : null,
                $onPress,
                $onLongPress,
                $nodeId,
            );
        }
    }

    /**
     * Props the streaming builtin path has to add itself, because it never
     * builds an Element: accessibility on every type, and on a scroll view
     * the axis, indicator, auto-scroll and anchor props the default path
     * gets from applyElementProps() / applyStyle().
     */
    protected static function streamingBuiltinProps(string $type, array $attrs): array
    {
        $props = [];

        if (isset($attrs['a11y-label']) || isset($attrs['a11yLabel'])) {
            $props['a11y_label'] = (string) ($attrs['a11y-label'] ?? $attrs['a11yLabel']);
        }
        if (isset($attrs['a11y-hint']) || isset($attrs['a11yHint'])) {
            $props['a11y_hint'] = (string) ($attrs['a11y-hint'] ?? $attrs['a11yHint']);
        }

        if ($type === 'scroll_view') {
            $scrollView = ScrollView::make();
            static::applyElementProps($scrollView, $attrs);
            if (isset($attrs['scroll-anchor'])) {
                $scrollView->setProp('scroll_anchor', (string) $attrs['scroll-anchor']);
            }
            $props += $scrollView->getResolvedProps(static::$callbacks ?? new CallbackRegistry);
        }

        return $props;
    }

    public static function closeStreaming(): void
    {
        nphp_node_close();
        // Phase 1 — pop the matching key-path entry pushed by openStreaming.
        array_pop(static::$keyPathStack);
        static::exitContainer();
    }

    public static function leafStreaming(string $type, array $attrs): void
    {
        $attrs = static::resolveAttributes($attrs);

        // Phase 1 — leaves derive an id from `native:key` but don't
        // push onto the path stack (no children to inherit it).
        [$nodeId/* $myKeyPath unused for leaves */] = static::resolveStreamingKey($attrs);

        $builtinTypes = ['column', 'row', 'stack', 'scroll_view', 'pressable', 'canvas'];

        if (in_array($type, $builtinTypes, true)) {
            $layout = static::buildLayoutArray($attrs);
            $style = static::buildStyleArray($attrs);
            $props = (isset($attrs['dark']) ? static::buildDarkProps($attrs) : [])
                + (isset($attrs['gradient']) ? static::buildGradientProps($attrs) : [])
                + static::buildCornerRadiusProps($attrs)
                + static::buildBorderProps($attrs)
                + static::buildAnimationProps($attrs)
                + static::buildHeroProps($attrs)
                + static::buildLayoutAnimationProps($attrs)
                + (isset($attrs['variants']) ? static::buildVariantProps($attrs, fn () => static::makeElement($type)) : []);
            $props += static::streamingBuiltinProps($type, $attrs);
            $onPress = static::resolveOnPress($attrs);
            $onLongPress = static::resolveOnLongPress($attrs);

            // Double-tap rides the props dict (not a dedicated node field).
            if (($doubleTap = static::resolveOnDoubleTap($attrs)) !== 0) {
                $props['on_double_tap'] = $doubleTap;
            }

            // Press-down/up ride the props dict too (see resolveOnPressDown).
            if (($pressDown = static::resolveOnPressDown($attrs)) !== 0) {
                $props['on_press_down'] = $pressDown;
            }
            if (($pressUp = static::resolveOnPressUp($attrs)) !== 0) {
                $props['on_press_up'] = $pressUp;
            }

            nphp_node_leaf(
                $type,
                ! empty($layout) ? $layout : null,
                ! empty($style) ? $style : null,
                ! empty($props) ? $props : null,
                $onPress,
                $onLongPress,
                $nodeId,
            );
        } else {
            // Plugin element — instantiate for resolveProps/applyAttributes
            $element = ElementRegistry::resolve($type);
            if (! $element) {
                throw UnknownElementException::forType($type);
            }

            $element->applyAttributes($attrs);
            static::applyLayout($element, $attrs);
            static::applyStyle($element, $attrs);
            static::applyCallbacks($element, $attrs);
            static::applyElementProps($element, $attrs);
            static::applySharedProps($element, $attrs);

            $layout = $element->getLayout();
            $style = $element->getStyle();
            $props = $element->getResolvedProps(static::$callbacks);
            $darkProps = (isset($attrs['dark']) ? static::buildDarkProps($attrs) : [])
                + (isset($attrs['variants']) ? static::buildVariantProps($attrs, fn () => static::makeElement($type)) : []);
            if (! empty($darkProps)) {
                $props = array_merge($props ?? [], $darkProps);
            }
            $onPress = $element->getPressCallbackId(static::$callbacks);
            $onLongPress = $element->getLongPressCallbackId(static::$callbacks);

            nphp_node_leaf(
                $element->wireType(),
                ! empty($layout) ? $layout : null,
                ! empty($style) ? $style : null,
                ! empty($props) ? $props : null,
                $onPress,
                $onLongPress,
                $nodeId,
            );
        }
    }

    // ── Layout/style array builders ──────────────────

    public static function buildLayoutArray(array $attrs): array
    {
        $layout = [];

        if (! empty($attrs['fill'])) {
            $layout['width'] = 'fill';
            $layout['height'] = 'fill';
        }
        if (! empty($attrs['fillWidth'])) {
            $layout['width'] = 'fill';
        }
        if (! empty($attrs['fillHeight'])) {
            $layout['height'] = 'fill';
        }
        if (isset($attrs['width'])) {
            $layout['width'] = $attrs['width'];
        }
        if (isset($attrs['height'])) {
            $layout['height'] = $attrs['height'];
        }
        if (isset($attrs['minWidth'])) {
            $layout['min_width'] = (float) $attrs['minWidth'];
        }
        if (isset($attrs['maxWidth'])) {
            $layout['max_width'] = (float) $attrs['maxWidth'];
        }
        if (isset($attrs['minHeight'])) {
            $layout['min_height'] = (float) $attrs['minHeight'];
        }
        if (isset($attrs['maxHeight'])) {
            $layout['max_height'] = (float) $attrs['maxHeight'];
        }

        // Padding
        $uniformPadding = isset($attrs['padding']) && ! is_array($attrs['padding']) ? (float) $attrs['padding'] : null;
        $pt = $attrs['paddingTop'] ?? null;
        $pr = $attrs['paddingRight'] ?? null;
        $pb = $attrs['paddingBottom'] ?? null;
        $pl = $attrs['paddingLeft'] ?? null;

        if ($pt !== null || $pr !== null || $pb !== null || $pl !== null) {
            $base = $uniformPadding ?? 0;
            $layout['padding'] = [
                (float) ($pt ?? $base),
                (float) ($pr ?? $base),
                (float) ($pb ?? $base),
                (float) ($pl ?? $base),
            ];
        } elseif (isset($attrs['padding'])) {
            $layout['padding'] = is_array($attrs['padding'])
                ? array_map('floatval', $attrs['padding'])
                : (float) $attrs['padding'];
        }

        // Margin
        $uniformMargin = isset($attrs['margin']) && ! is_array($attrs['margin']) ? (float) $attrs['margin'] : null;
        $mt = $attrs['marginTop'] ?? null;
        $mr = $attrs['marginRight'] ?? null;
        $mb = $attrs['marginBottom'] ?? null;
        $ml = $attrs['marginLeft'] ?? null;

        if ($mt !== null || $mr !== null || $mb !== null || $ml !== null) {
            $base = $uniformMargin ?? 0;
            $layout['margin'] = [
                (float) ($mt ?? $base),
                (float) ($mr ?? $base),
                (float) ($mb ?? $base),
                (float) ($ml ?? $base),
            ];
        } elseif (isset($attrs['margin'])) {
            $layout['margin'] = is_array($attrs['margin'])
                ? array_map('floatval', $attrs['margin'])
                : (float) $attrs['margin'];
        }

        if (isset($attrs['gap'])) {
            $layout['gap'] = (float) $attrs['gap'];
        }
        if (! empty($attrs['center'])) {
            $layout['align_items'] = 1;
            $layout['justify_content'] = 1;
        }
        if (! empty($attrs['safeArea'])) {
            $layout['safe_area'] = 1;            // both edges
        }
        if (! empty($attrs['safeAreaTop'])) {
            $layout['safe_area'] = 2;            // top only
        }
        if (! empty($attrs['safeAreaBottom'])) {
            $layout['safe_area'] = 3;            // bottom only
        }
        if (isset($attrs['flexGrow'])) {
            $layout['flex_grow'] = (float) $attrs['flexGrow'];
        }
        if (isset($attrs['flexShrink'])) {
            $layout['flex_shrink'] = (float) $attrs['flexShrink'];
        }
        if (isset($attrs['flexBasis'])) {
            $layout['flex_basis'] = (float) $attrs['flexBasis'];
        }
        if (isset($attrs['flexWrap'])) {
            $layout['flex_wrap'] = (int) $attrs['flexWrap'];
        }
        if (isset($attrs['flexDirection'])) {
            $layout['flex_direction'] = (int) $attrs['flexDirection'];
        }
        if (isset($attrs['aspectRatio'])) {
            $layout['aspect_ratio'] = (float) $attrs['aspectRatio'];
        }
        if (isset($attrs['display'])) {
            $layout['display'] = (int) $attrs['display'];
        }
        // The `hidden` attribute (`<native:column hidden>`, `:hidden="$x"`)
        // wins over any display class, like the HTML attribute it mirrors.
        if (! empty($attrs['hidden'])) {
            $layout['display'] = 1;
        }
        if (isset($attrs['alignSelf']) && ($alignSelf = AlignSelf::parse($attrs['alignSelf'])) !== null) {
            $layout['align_self'] = $alignSelf;
        }
        if (isset($attrs['alignItems']) && ($alignItems = AlignItems::parse($attrs['alignItems'])) !== null) {
            $layout['align_items'] = $alignItems;
        }
        if (isset($attrs['justifyContent']) && ($justifyContent = JustifyContent::parse($attrs['justifyContent'])) !== null) {
            $layout['justify_content'] = $justifyContent;
        }
        if (isset($attrs['positionType'])) {
            $layout['position_type'] = (int) $attrs['positionType'];
        }
        if (is_int($attrs['overflow'] ?? null)) {
            $layout['overflow'] = $attrs['overflow'];
        }
        if (isset($attrs['positionTop']) || isset($attrs['positionRight'])
            || isset($attrs['positionBottom']) || isset($attrs['positionLeft'])) {
            // [top, right, bottom, left] — same order as Element::insets()
            $layout['position'] = [
                (float) ($attrs['positionTop'] ?? 0),
                (float) ($attrs['positionRight'] ?? 0),
                (float) ($attrs['positionBottom'] ?? 0),
                (float) ($attrs['positionLeft'] ?? 0),
            ];
        }

        return $layout;
    }

    public static function buildStyleArray(array $attrs): array
    {
        $style = [];

        if (isset($attrs['bg'])) {
            $style['bg_color'] = $attrs['bg'];
        }
        if (isset($attrs['borderRadius'])) {
            $style['border_radius'] = (float) $attrs['borderRadius'];
        }
        // The colour travels without a width: nothing strokes a border until
        // border_width is above 0, but a divider or line takes it as its own
        // colour. A width without a colour still sends nothing.
        if (isset($attrs['borderColor'])) {
            if (($borderWidth = static::borderWidth($attrs)) !== null) {
                $style['border_width'] = $borderWidth;
            }
            $style['border_color'] = $attrs['borderColor'];
        }
        if (isset($attrs['opacity'])) {
            // SharedValue opacity is handled by `buildAnimationProps`
            // — leave style.opacity at 1.0 here so the prop-bag
            // binding wins on the native side.
            if (! ($attrs['opacity'] instanceof SharedValue)) {
                $style['opacity'] = (float) $attrs['opacity'];
            }
        }
        if (isset($attrs['elevation'])) {
            $style['elevation'] = (float) $attrs['elevation'];
        }

        return static::withDefaultBorderColor($style);
    }

    /**
     * A style block with no border gets a transparent `border_color`.
     *
     * The packer fills a missing colour with opaque black, and dividers and
     * lines treat any colour other than 0 as one that was set, so `bg-*`,
     * `opacity-*` or `rounded` alone turned a divider's rule black. A block
     * with a width but no colour is left as it was.
     */
    public static function withDefaultBorderColor(array $style): array
    {
        if ($style !== [] && ! isset($style['border_color']) && ! isset($style['border_width'])) {
            $style['border_color'] = '#00000000';
        }

        return $style;
    }

    /**
     * Extract animation + transform props from attrs so they ride
     * through to the renderer for builtin elements like
     * `<native:column>`. Without this they'd be silently dropped — the
     * builtin paths only forward layout/style/dark/callbacks.
     *
     * Plugin elements pick these up via their own `applyAttributes` and
     * don't need this helper.
     *
     * Supported props:
     *   - `animate-duration` (ms float, > 0 enables animation)
     *   - `animate-delay`    (ms float, start offset; loop mode staggers the cycle)
     *   - `animate-easing`   (string: linear / ease-in / ease-out / ease-in-out)
     *   - `translate-x` / `translate-y` (points, offset from layout position)
     *   - `scale`            (uniform scale factor, 1.0 = identity)
     *   - `scale-x` / `scale-y` (on one axis, on top of `scale`)
     *   - `rotate`           (degrees)
     *   - `rotate-x` / `rotate-y` (degrees around that axis, with depth: at a
     *     positive angle the top, or the right side, turns away)
     *   - `skew-x` / `skew-y` (degrees it leans over: along the x axis, or
     *     the y axis)
     *   - `perspective`      (how far away the eye is, in points, for
     *     `rotate-x` and `rotate-y`: closer is deeper)
     *   - `transform-origin` (what it scales and turns around: `top-left`,
     *     `bottom` and so on, or `[x, y]` from 0 to 1; by default its centre)
     *   - `scroll-x` / `scroll-y` (a `SharedValue` that follows the scroll
     *     position of a scroll view, list or grid, and scrolls it when PHP
     *     moves the value)
     *   - `measure-width` / `measure-height` / `measure-x` / `measure-y` (a
     *     `SharedValue` that follows the element's own size, without its
     *     transforms, or its place on the screen)
     */
    public static function buildAnimationProps(array $attrs, ?Element $element = null): array
    {
        $props = ($attrs['_bound'] ?? []) + static::buildPresenceProps($attrs, $element);

        if (isset($attrs['animate-duration'])) {
            $props['animate-duration'] = (float) $attrs['animate-duration'];
        }
        if (isset($attrs['animate-delay'])) {
            $props['animate-delay'] = (float) $attrs['animate-delay'];
        }
        if (isset($attrs['animate-easing'])) {
            $props['animate-easing'] = (string) $attrs['animate-easing'];
        }
        if (isset($attrs['animate-loop'])) {
            $val = $attrs['animate-loop'];
            $props['animate-loop'] = is_string($val)
                ? in_array(strtolower($val), ['true', '1', 'yes'], true)
                : (bool) $val;
        }

        // Transform props — each may be a literal number or a
        // `SharedValue` instance bound to a gesture. When it's a
        // SharedValue, write both the initial value (for static
        // fallback) AND a companion `{key}_sv` string that the native
        // renderer parses to subscribe to live updates.
        // What a scrolling element writes its position to.
        foreach (['scroll-x' => 'scroll_x', 'scroll-y' => 'scroll_y'] as $key => $prop) {
            if (($attrs[$key] ?? null) instanceof SharedValue) {
                $props[$prop] = $attrs[$key]->drivenId($key);
            }
        }
        // What the element's own size and place are written to.
        foreach (['measure-width', 'measure-height', 'measure-x', 'measure-y'] as $key) {
            if (($attrs[$key] ?? null) instanceof SharedValue) {
                $props[str_replace('-', '_', $key)] = $attrs[$key]->drivenId($key);
            }
        }
        foreach (['translate-x', 'translate-y', 'scale', 'scale-x', 'scale-y', 'rotate', 'rotate-x', 'rotate-y', 'skew-x', 'skew-y'] as $key) {
            if (! isset($attrs[$key])) {
                continue;
            }
            $value = $attrs[$key];
            if ($value instanceof SharedColor) {
                throw new InvalidArgumentException("`{$key}` takes a number, not a colour.");
            }
            if ($value instanceof SharedValue) {
                $props[$key] = $value->value();         // initial / current snapshot
                $props[$key.'_sv'] = (string) $value;   // wire-encoded binding
            } else {
                $props[$key] = (float) $value;
            }
        }

        if (isset($attrs['perspective'])) {
            $props['perspective'] = max(1.0, (float) $attrs['perspective']);
        }

        if (isset($attrs['transform-origin'])) {
            [$props['origin-x'], $props['origin-y']] = self::transformOrigin($attrs['transform-origin']);
        }

        // Opacity is normally a Style prop, but when it's bound to a
        // SharedValue we route the binding through the prop bag here
        // (and `buildStyleArray` zeroes out style.opacity so it's a
        // no-op there). `NodeAnimationModifier` checks `opacity_sv`
        // and reads it from the store. The snapshot goes along as for the
        // transforms, so a value that starts at 0 isn't drawn at full
        // opacity until something moves it.
        if (isset($attrs['opacity']) && $attrs['opacity'] instanceof SharedValue) {
            $props['opacity'] = $attrs['opacity']->value();
            $props['opacity_sv'] = (string) $attrs['opacity'];
        }

        // Press feedback — native-thread tap response (no PHP roundtrip).
        // Identity values (1.0 scale, 1.0 opacity, 0 translate) mean
        // "not configured"; the renderer treats any non-default as opt-in.
        if (isset($attrs['press-scale'])) {
            $props['press-scale'] = (float) $attrs['press-scale'];
        }
        if (isset($attrs['press-opacity'])) {
            $props['press-opacity'] = (float) $attrs['press-opacity'];
        }
        if (isset($attrs['press-translate-y'])) {
            $props['press-translate-y'] = (float) $attrs['press-translate-y'];
        }

        return $props;
    }

    /** @return array{float, float} as parts of the width and the height, from the top left */
    private static function transformOrigin(mixed $origin): array
    {
        if (is_array($origin) && count($origin) === 2 && count(array_filter($origin, is_numeric(...))) === 2) {
            return array_map(floatval(...), array_values($origin));
        }

        $sides = is_string($origin) ? preg_split('/[\s-]+/', strtolower(trim($origin))) : [''];

        if (array_diff($sides, ['top', 'bottom', 'left', 'right', 'center']) !== []) {
            throw new InvalidArgumentException('`transform-origin` takes a side or a corner, such as `top-left`, or `[x, y]` from 0 to 1.');
        }

        $along = fn (string $start, string $end): float => match (true) {
            in_array($start, $sides, true) => 0.0,
            in_array($end, $sides, true) => 1.0,
            default => 0.5,
        };

        return [$along('left', 'right'), $along('top', 'bottom')];
    }

    /**
     * `enter` and `exit`: how an element comes in when it is added, on a new
     * screen too, and goes out when it is removed from its container.
     *
     *     <native:column enter="fade-up" exit="slide-left" :native:key="$id">
     *
     * `fade-*` moves a little while it fades, `slide-*` moves by the
     * element's own size; both name the way it moves. An array says how it
     * looks before it comes in, or once it has gone:
     *
     *     :enter="['opacity' => 0, 'translate-y' => '50%', 'rotate' => -8]"
     *
     * or how it looks along the way, by the percentage of the time:
     *
     *     :enter="[0 => ['scale' => 0], 60 => ['scale' => 1.15]]"
     *
     * `enter-duration`, `enter-delay` and `exit-duration` are in
     * milliseconds, `enter-easing` and `exit-easing` take what
     * `Motion::timing()` does, and `stagger` on the container is how much
     * later each of its children comes in than the one before. With
     * `skip-enter` on a container, what is in it from the start is just
     * there. Other elements jump to their new places unless the container has
     * `animate-layout`.
     */
    public static function buildPresenceProps(array $attrs, ?Element $element = null): array
    {
        $props = [];

        foreach (['enter', 'exit'] as $key) {
            $effect = $attrs[$key] ?? null;

            if ($effect === null || $effect === '' || $effect === false || $effect === 'none' || $effect === []) {
                continue;
            }

            if (! Presence::knows($effect)) {
                // An element of a plugin or the app may have an `enter` of its own.
                if ($element !== null && ! str_starts_with($element::class, 'Native\\Mobile\\Edge\\Elements\\')) {
                    continue;
                }

                throw new InvalidArgumentException("Unknown {$key} effect [".(is_string($effect) ? $effect : get_debug_type($effect)).']. Use one of: '.implode(', ', Presence::effects()).', or an array of what it looks like.');
            }

            $props += Presence::props($key, $effect, $attrs["{$key}-duration"] ?? null, $attrs["{$key}-easing"] ?? null);
        }

        foreach (['enter-delay', 'stagger'] as $key) {
            if (isset($attrs[$key])) {
                $props[str_replace('-', '_', $key)] = max(0.0, (float) $attrs[$key]);
            }
        }

        if (isset($attrs['skip-enter']) && static::truthy($attrs['skip-enter'])) {
            $props['skip_enter'] = true;
        }

        // The place this is built for every element, so the callback of
        // `@entered` goes along with what it waits for.
        if (isset($attrs['_entered'], $props['enter']) && static::$callbacks) {
            $props['on_entered'] = static::$callbacks->register($attrs['_entered']);
        }

        return $props;
    }

    /**
     * `animate-layout`: animate a container's children between frames (keyed
     * children slide to their new place, new ones fade in, removed ones fade
     * out). Bare `animate-layout` is true; `false` / `"false"` / `"0"` leave
     * the prop off, so the wire is unchanged unless a container opts in.
     *
     * They slide with a spring, or with `layout-duration` (300 ms by default)
     * and `layout-easing`, which takes what `Motion::timing()` does.
     * `layout-delay` waits first. All in milliseconds.
     */
    public static function buildLayoutAnimationProps(array $attrs): array
    {
        $value = $attrs['animate-layout'] ?? $attrs['animateLayout'] ?? null;

        if ($value === null || ! static::truthy($value)) {
            return [];
        }

        $duration = $attrs['layout-duration'] ?? null;

        return static::layoutAnimation(
            $duration === null ? null : (int) $duration,
            $attrs['layout-easing'] ?? null,
            (int) ($attrs['layout-delay'] ?? 0),
        );
    }

    /**
     * @internal
     *
     * @param  string|array<array-key, mixed>|\Closure|null  $easing
     * @return array{animate_layout: true, layout_duration?: float, layout_easing?: string, layout_delay?: float}
     */
    public static function layoutAnimation(?int $ms, string|array|\Closure|null $easing, int $delay): array
    {
        $props = ['animate_layout' => true];

        if ($ms !== null || $easing !== null) {
            $props['layout_duration'] = max(0.0, (float) ($ms ?? 300));
            $props['layout_easing'] = json_encode(Easing::resolve($easing ?? 'ease-in-out'), JSON_THROW_ON_ERROR);
        }

        if ($delay > 0) {
            $props['layout_delay'] = (float) $delay;
        }

        return $props;
    }

    /**
     * A boolean attribute's value. A bare attribute compiles to `true`; the
     * strings "false", "0", "no" and "off" are false.
     */
    protected static function truthy(mixed $value): bool
    {
        if (is_string($value)) {
            return $value === '' || filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) $value;
    }

    /**
     * Shared-element identity + motion props for the builtin streaming path.
     *
     * `ref` is the public identity (test handle AND morph id). Morph shape/timing
     * ride alongside it. The Element-tree path already applies these via
     * applyCallbacks/applyStyle; streaming builtins used to drop them.
     */
    public static function buildHeroProps(array $attrs): array
    {
        $props = [];

        if (isset($attrs['ref']) && $attrs['ref'] !== '') {
            $props['ref'] = (string) $attrs['ref'];
        }
        if (isset($attrs['morph'])) {
            $props['morph'] = (string) $attrs['morph'];
        }
        if (isset($attrs['morph-duration'])) {
            $props['morph_duration'] = (float) $attrs['morph-duration'];
        }
        if (isset($attrs['morph-easing'])) {
            $props['morph_easing'] = (string) $attrs['morph-easing'];
        }

        return $props;
    }

    /**
     * Build linear-gradient props from the `gradient` attribute key
     * (`bg-gradient-to-* from-* via-* to-*`).
     *
     * These ride the props bag rather than NodeStyle because the style block
     * is a fixed-layout region of the packed binary node — there is no room
     * for a variable-length stop list without changing the wire format on
     * both decoders. `dark_bg_color` takes the same route for the same reason.
     *
     * Emitted only when there is an axis AND at least two stops, so a partial
     * declaration (a stray `from-black` with no direction) stays inert instead
     * of painting something the author never asked for. When present, the
     * native style modifiers draw this INSTEAD of `bg_color`.
     *
     * `dark_gradient_stops` is added when a theme stop has a dark hex; stops
     * without one repeat their light colour, so both lists line up.
     *
     * @return array{gradient_dx?: float, gradient_dy?: float, gradient_stops?: string, dark_gradient_stops?: string}
     */
    public static function buildGradientProps(array $attrs): array
    {
        if (! isset($attrs['gradient']) || ! is_array($attrs['gradient'])) {
            return [];
        }

        $gradient = $attrs['gradient'];
        $direction = $gradient['direction'] ?? null;

        $stops = array_values(array_filter([
            $gradient['from'] ?? null,
            $gradient['via'] ?? null,
            $gradient['to'] ?? null,
        ]));

        if (! is_array($direction) || count($stops) < 2) {
            return [];
        }

        $darkStops = array_values(array_filter([
            $gradient['darkFrom'] ?? $gradient['from'] ?? null,
            $gradient['darkVia'] ?? $gradient['via'] ?? null,
            $gradient['darkTo'] ?? $gradient['to'] ?? null,
        ]));

        $props = [
            'gradient_dx' => (float) $direction[0],
            'gradient_dy' => (float) $direction[1],
            // Comma-joined so the stop list stays a single string prop; the
            // native side splits it. Two or three `#AARRGGBB` entries.
            'gradient_stops' => implode(',', $stops),
        ];

        if ($darkStops !== $stops) {
            $props['dark_gradient_stops'] = implode(',', $darkStops);
        }

        return $props;
    }

    /**
     * Per-corner border radius (`rounded-br-none`, `rounded-t-2xl`, …).
     *
     * The packed node carries a single `border_radius` float at offset 134
     * with no room for four, so the corners ride the generic prop bag
     * instead — no wire format bump, and old renderers simply ignore props
     * they don't know.
     *
     * All four corners are emitted whenever ANY is authored, each resolving
     * to the per-corner value if given and the uniform `rounded-*` otherwise.
     * That means the native side needs no per-corner presence checks — the
     * existence of `radius_tl` alone says "use the corner props" — and it is
     * what makes `rounded-2xl rounded-br-none` square off exactly one corner
     * while the other three keep 16.
     *
     * Returns [] when no per-corner class was used, leaving the plain
     * `border_radius` style field to do its job unchanged.
     */
    public static function buildCornerRadiusProps(array $attrs): array
    {
        if (! isset($attrs['borderRadiusTopLeft'])
            && ! isset($attrs['borderRadiusTopRight'])
            && ! isset($attrs['borderRadiusBottomRight'])
            && ! isset($attrs['borderRadiusBottomLeft'])) {
            return [];
        }

        $uniform = isset($attrs['borderRadius']) ? (float) $attrs['borderRadius'] : 0.0;

        return [
            'radius_tl' => isset($attrs['borderRadiusTopLeft']) ? (float) $attrs['borderRadiusTopLeft'] : $uniform,
            'radius_tr' => isset($attrs['borderRadiusTopRight']) ? (float) $attrs['borderRadiusTopRight'] : $uniform,
            'radius_br' => isset($attrs['borderRadiusBottomRight']) ? (float) $attrs['borderRadiusBottomRight'] : $uniform,
            'radius_bl' => isset($attrs['borderRadiusBottomLeft']) ? (float) $attrs['borderRadiusBottomLeft'] : $uniform,
        ];
    }

    /**
     * Border style and per-side border widths (`border-dashed`, `border-l`,
     * `border-y-2`, …), on the prop bag beside the corner radii: the packed
     * node carries one `border_width` float and no style.
     *
     * `border_style` is 0 solid, 1 dashed, 2 dotted, and is emitted whenever
     * one was authored, solid included, so `md:border-solid` can undo a
     * dashed base. The sides follow buildCornerRadiusProps: all four
     * whenever ANY is authored, each resolved against the uniform `border-*`
     * width (0 when there is none), so `border-l` alone is a left border
     * and `border border-l-0` is a box missing its left side.
     *
     * @return array{border_style?: int, border_t?: float, border_r?: float, border_b?: float, border_l?: float}
     */
    public static function buildBorderProps(array $attrs): array
    {
        $props = [];

        if (isset($attrs['borderStyle'])) {
            $props['border_style'] = (int) $attrs['borderStyle'];
        }

        if (! TailwindParser::hasSideBorderWidth($attrs)) {
            return $props;
        }

        $uniform = isset($attrs['borderWidth']) ? (float) $attrs['borderWidth'] : 0.0;

        foreach (self::BORDER_SIDES as $prop => $attr) {
            $props[$prop] = isset($attrs[$attr]) ? (float) $attrs[$attr] : $uniform;
        }

        return $props;
    }

    /**
     * The `border_width` the style block carries: the uniform width, or the
     * widest side when sides were authored. Renderers that read the sides
     * from buildBorderProps only use it to tell that there is a border;
     * older ones draw a full border of that width. Null when no width was
     * authored, which leaves the node without a border.
     */
    protected static function borderWidth(array $attrs): ?float
    {
        $widths = [];

        foreach (self::BORDER_SIDES as $attr) {
            if (isset($attrs[$attr])) {
                $widths[] = (float) $attrs[$attr];
            } elseif (isset($attrs['borderWidth'])) {
                $widths[] = (float) $attrs['borderWidth'];
            }
        }

        return $widths === [] ? null : max($widths);
    }

    /**
     * Responsive variants — the `md:` / `lg:` class buckets — as ONE
     * `_variants` prop: a JSON list of `{min, layout?, style?, props?}`
     * entries sorted by min-width. The native NodeView folds them over the
     * base node cumulatively (base → sm → md → …) at decode time and picks
     * the widest entry whose min fits the live window width.
     *
     * Each entry is the difference between two complete builds of the node:
     * everything up to the previous breakpoint, and that plus this
     * breakpoint's classes. Building a breakpoint's classes on their own
     * gets composite values wrong, because the builders read sibling keys
     * the breakpoint doesn't carry — `p-4 md:px-8` would ship
     * `[0, 32, 0, 32]` and lose the vertical padding, `rounded-xl
     * md:rounded-t-3xl` would square the bottom corners, and `md:border-2`
     * would vanish for want of a colour. Building through a real element
     * also means a prefixed class reaches the wire exactly as the
     * unprefixed class does, element props included (Text tracking, Image
     * fit, LazyGrid columns).
     *
     * @param  \Closure(): ?Element  $make  a fresh element of the node's type
     */
    public static function buildVariantProps(array $attrs, \Closure $make): array
    {
        if (empty($attrs['variants']) || ! is_array($attrs['variants'])) {
            return [];
        }

        $breakpoints = [];
        foreach ($attrs['variants'] as $name => $inner) {
            $min = TailwindParser::breakpointMinWidth((string) $name);
            if ($min !== null && is_array($inner)) {
                $breakpoints[] = [$min, $inner];
            }
        }
        usort($breakpoints, fn (array $a, array $b) => $a[0] <=> $b[0]);

        $cumulative = $attrs;
        unset($cumulative['variants']);
        $previous = static::variantSnapshot($make, $cumulative);
        if ($previous === null) {
            return [];
        }

        $entries = [];
        foreach ($breakpoints as [$min, $inner]) {
            $cumulative = TailwindParser::mergeAttributes($cumulative, $inner);
            $current = static::variantSnapshot($make, $cumulative);

            $entry = ['min' => $min];
            foreach (['layout', 'style', 'props'] as $part) {
                $changed = array_filter(
                    $current[$part],
                    fn (mixed $value, string $key): bool => ! array_key_exists($key, $previous[$part])
                        || $previous[$part][$key] !== $value,
                    ARRAY_FILTER_USE_BOTH,
                );
                if ($changed !== []) {
                    $entry[$part] = $changed;
                }
            }
            if (count($entry) > 1) {
                $entries[] = $entry;
            }

            $previous = $current;
        }

        return $entries === [] ? [] : ['_variants' => json_encode($entries)];
    }

    /**
     * The layout / style / props a node of `$make`'s type serializes to
     * for `$attrs` — the same appliers the element path runs, on a
     * throwaway element with a throwaway callback registry, so nothing
     * leaks into the screen's callback ids.
     *
     * @return array{layout: array, style: array, props: array}|null
     */
    protected static function variantSnapshot(\Closure $make, array $attrs): ?array
    {
        $element = $make();
        if (! $element instanceof Element) {
            return null;
        }

        $element->applyAttributes($attrs);
        static::applyLayout($element, $attrs);
        static::applyStyle($element, $attrs);
        static::applyElementProps($element, $attrs);
        $element->mergeDarkProps(static::buildDarkProps($attrs));
        foreach (static::buildGradientProps($attrs) + static::buildCornerRadiusProps($attrs) + static::buildBorderProps($attrs) as $key => $value) {
            $element->setProp($key, $value);
        }

        $node = $element->toArray(new CallbackRegistry);

        return [
            'layout' => $node['layout'] ?? [],
            'style' => $node['style'] ?? [],
            'props' => $node['props'] ?? [],
        ];
    }

    /**
     * Build dark mode override props from the 'dark' attribute key.
     * Maps TailwindParser output keys to prop names prefixed with 'dark_'.
     */
    public static function buildDarkProps(array $attrs): array
    {
        if (! isset($attrs['dark']) || ! is_array($attrs['dark'])) {
            return [];
        }

        $dark = $attrs['dark'];
        $props = [];

        // Style overrides
        if (isset($dark['bg'])) {
            $props['dark_bg_color'] = $dark['bg'];
        }
        if (isset($dark['borderColor'])) {
            $props['dark_border_color'] = $dark['borderColor'];
        }
        if (isset($dark['opacity'])) {
            $props['dark_opacity'] = (float) $dark['opacity'];
        }

        // Text/color overrides
        if (isset($dark['color'])) {
            $props['dark_color'] = $dark['color'];
        }
        if (isset($dark['fontSize'])) {
            $props['dark_font_size'] = (int) $dark['fontSize'];
        }

        return $props;
    }

    protected static function resolveOnPress(array $attrs): int
    {
        if (isset($attrs['_navigate']) && static::$callbacks) {
            $navKey = static::$callbacks->registerNavigation($attrs['_navigate']);

            return static::$callbacks->register("__navigate('{$navKey}')");
        }

        if (isset($attrs['_press']) && static::$callbacks) {
            return static::$callbacks->register($attrs['_press']);
        }

        return 0;
    }

    protected static function resolveOnLongPress(array $attrs): int
    {
        if (isset($attrs['_longPress']) && static::$callbacks) {
            return static::$callbacks->register($attrs['_longPress']);
        }

        return 0;
    }

    /**
     * Double-tap callback id. Unlike press/long-press (dedicated binary node
     * fields), this travels in the props dict as `on_double_tap` — the same
     * channel as `on_change` / `on_swipe_delete` — so it needs no change to
     * the `nphp_node_*` signatures or the binary wire format. Returns 0 when
     * no `@doubleTap` handler is set.
     */
    protected static function resolveOnDoubleTap(array $attrs): int
    {
        if (isset($attrs['_doubleTap']) && static::$callbacks) {
            return static::$callbacks->register($attrs['_doubleTap']);
        }

        return 0;
    }

    /**
     * Press-down / press-up callback ids. Like double-tap these travel in
     * the props dict (`on_press_down` / `on_press_up`) and reuse the PRESS
     * wire event — the callback id alone routes to the handler — so no
     * `nphp_node_*` signature or binary wire-format change. Returns 0 when
     * the corresponding `@tapDown` / `@tapUp` attr is not set.
     */
    protected static function resolveOnPressDown(array $attrs): int
    {
        if (isset($attrs['_pressDown']) && static::$callbacks) {
            return static::$callbacks->register($attrs['_pressDown']);
        }

        return 0;
    }

    protected static function resolveOnPressUp(array $attrs): int
    {
        if (isset($attrs['_pressUp']) && static::$callbacks) {
            return static::$callbacks->register($attrs['_pressUp']);
        }

        return 0;
    }

    // ── Public methods (delegates to streaming or legacy) ───

    public static function open(string $type, array $attrs): void
    {
        static::flushSlots();
        $attrs = static::extractPoll($attrs);

        // A registered child-component tag: push a marker frame; the
        // matching close() mounts the child (and anything collected in
        // between is rejected slot content). Resolved at runtime so
        // compiled views survive registry changes.
        if (static::isComponentTag($type)) {
            static::$stack[] = new ComponentTagFrame(str_replace('_', '-', $type), $attrs);

            return;
        }

        static::guardAgainstComponentSlot($type);
        $attrs = static::stripEventBindings($attrs);

        if (static::$streaming) {
            static::openStreaming($type, $attrs);

            return;
        }

        $element = static::createElement($type, $attrs);
        $element->placeAt(static::nextPosition());
        static::$stack[] = $element;
        static::enterContainer();
    }

    /**
     * Drop compiled `@event=` bindings (`_event-*` attrs) from a PLAIN
     * element's attrs — they only mean something on a child-component tag,
     * and components are resolved at runtime so the compiler can't tell
     * the two apart. Leaving them in would leak junk props to the wire.
     */
    protected static function stripEventBindings(array $attrs): array
    {
        foreach ($attrs as $key => $value) {
            if (str_starts_with($key, '_event-')) {
                unset($attrs[$key]);
            }
        }

        return $attrs;
    }

    /**
     * Pull a compiled `native-poll="<ms>"` attribute off the bag and
     * register it as a frame-level re-render interval. Returns the attrs
     * with the entry stripped so it never leaks into props/layout.
     */
    protected static function extractPoll(array $attrs): array
    {
        if (array_key_exists('native-poll', $attrs)) {
            $ms = (int) $attrs['native-poll'];
            unset($attrs['native-poll']);

            if ($ms > 0) {
                static::$pollIntervals[] = $ms;
            }
        }

        return $attrs;
    }

    /** Read and clear the poll intervals registered during this render. */
    public static function takePollIntervals(): array
    {
        $intervals = array_values(array_unique(static::$pollIntervals));
        static::$pollIntervals = [];

        return $intervals;
    }

    public static function close(): void
    {
        static::flushSlots();

        // The matching open() pushed a component frame — mount the child
        // here, at the position the tag occupies in the parent's tree.
        if (end(static::$stack) instanceof ComponentTagFrame) {
            $frame = array_pop(static::$stack);
            static::mountComponent(str_replace('-', '_', $frame->tag), $frame->attrs);

            return;
        }

        if (static::$streaming) {
            static::closeStreaming();

            return;
        }

        $element = array_pop(static::$stack);
        static::exitContainer();

        if (empty(static::$stack)) {
            static::$roots[] = $element;
        } else {
            static::$stack[count(static::$stack) - 1]->addChild($element);
        }
    }

    public static function leaf(string $type, array $attrs): void
    {
        static::flushSlots();
        $attrs = static::extractPoll($attrs);

        // Self-closing child-component tag — mount immediately in place.
        if (static::isComponentTag($type)) {
            static::mountComponent($type, $attrs);

            return;
        }

        static::guardAgainstComponentSlot($type);
        $attrs = static::stripEventBindings($attrs);

        if (static::$streaming) {
            static::leafStreaming($type, $attrs);

            return;
        }

        $element = static::createElement($type, $attrs);
        $element->placeAt(static::nextPosition());

        if (empty(static::$stack)) {
            static::$roots[] = $element;
        } else {
            static::$stack[count(static::$stack) - 1]->addChild($element);
        }
    }

    // ── Inline text runs (<text> with nested <text>) ─────

    /**
     * Default whitespace mode for text when no whitespace-* class is
     * present. Both sources collapse like the browser does at paint
     * time, so slot and attribute text can never disagree; adding
     * whitespace-pre-wrap or pre-line opts any element back out.
     */
    protected const DEFAULT_WHITESPACE = 'normal';

    /**
     * Begin capturing a `<text>` element's slot as ordered inline runs.
     * Flushes the parent `<text>`'s pending raw text as a run first (so a
     * nested run lands in document order), then buffers this element's content.
     */
    public static function textOpen(array $attrs): void
    {
        static::flushSlots();

        $inherited = null;

        if (! empty(static::$textFrames)) {
            static::captureRawRunIntoTopFrame();

            // Resolve the parent's mode as this frame opens, so a nested
            // run inherits the closest classed ancestor, mirroring
            // how the CSS white-space property cascades down.
            $inherited = end(static::$textFrames)['whitespace'];
        }

        static::$textFrames[] = [
            'attrs' => $attrs,
            'children' => [],
            'whitespace' => static::whitespaceMode($attrs) ?? $inherited,
        ];
        ob_start();
    }

    /**
     * Finish a `<text>` element. If it accumulated child runs it emits as a
     * container of ordered run-nodes (own text empty); otherwise it stays a
     * leaf with today's trimmed-string behavior. Nested elements become a run
     * of their parent; the outermost one emits the whole tree via open()/leaf()/
     * close() so streaming and the Element-tree path both work unchanged.
     */
    public static function textClose(): void
    {
        $buffer = static::takeText();
        $frame = array_pop(static::$textFrames);
        $isNested = ! empty(static::$textFrames);
        $mode = $frame['whitespace'];

        if (! empty($frame['children'])) {
            // Container: its own trailing buffer is a run; own text stays empty.
            $tail = static::normalizeRunText($buffer, $mode);
            if ($tail !== '') {
                $frame['children'][] = ['attrs' => ['text' => $tail], 'children' => null];
            }
            $descriptor = [
                'attrs' => static::applyAttributeWhitespace($frame['attrs'], $mode),
                'children' => $frame['children'],
            ];
        } elseif ($isNested) {
            // Childless nested <text>: a RUN, normalized without trimming so
            // meaningful edge spaces survive, under the inherited mode. Its
            // attribute text gets the run-shaped transform for the same
            // reason: the browser trims at block boundaries only, so a
            // separator run like `:text="' / '"` keeps its spacing.
            $attrs = static::applyRunAttributeWhitespace($frame['attrs'], $mode);
            $text = static::normalizeRunText($buffer, $mode);
            if ($text !== '') {
                $attrs['text'] = $text;
            }
            $descriptor = ['attrs' => $attrs, 'children' => null];
        } else {
            // Top-level leaf: merge slot and attribute text through the
            // shared whitespace policy (per-source defaults intact).
            $descriptor = ['attrs' => static::mergeSlotText($frame['attrs'], $buffer, $mode), 'children' => null];
        }

        if ($isNested) {
            // Nested: this <text> is a run of its parent. Resume the parent's
            // buffer for whatever raw text follows this child.
            $top = count(static::$textFrames) - 1;
            static::$textFrames[$top]['children'][] = $descriptor;
            ob_start();
        } else {
            static::emitTextDescriptor($descriptor);
        }
    }

    /**
     * A self-closing `<text />` is a paired tag with an empty slot, so it
     * runs the exact open/close cycle the paired form does. That makes
     * a nested one a RUN of its parent in document order, where it
     * used to escape the frame as a misplaced sibling.
     */
    public static function textLeaf(array $attrs): void
    {
        if (empty(static::$textFrames)) {
            static::leaf('text', static::applyAttributeWhitespace($attrs, static::whitespaceMode($attrs)));

            return;
        }

        static::textOpen($attrs);
        static::textClose();
    }

    /**
     * Merge a captured slot into a text element's attrs under the shared
     * whitespace policy, applying the default when no class is present.
     * Only textClose calls this, with the mode its frame resolved at
     * open time, so every authoring form funnels through one merge.
     */
    protected static function mergeSlotText(array $attrs, string $rawSlot, ?string $mode): array
    {
        $attrs = static::applyAttributeWhitespace($attrs, $mode);

        $text = static::normalizeLeafText($rawSlot, $mode);
        if ($text !== '') {
            $attrs['text'] = $text;
        }

        return $attrs;
    }

    /**
     * Resolve the whitespace-* utility governing an element's text from
     * its raw class attribute, or null when the class carries none.
     * TailwindParser caches per class string, so this is cheap.
     */
    protected static function whitespaceMode(array $attrs): ?string
    {
        if (! is_string($class = $attrs['class'] ?? null) || ! str_contains($class, 'whitespace-')) {
            return null;
        }

        return TailwindParser::parse($class)['whitespace'] ?? null;
    }

    /**
     * Apply the whitespace policy to attribute-sourced text. With no
     * class present the attribute default collapses like the slot
     * does, so both sources of text behave identically.
     */
    protected static function applyAttributeWhitespace(array $attrs, ?string $mode): array
    {
        if (isset($attrs['text']) && is_string($attrs['text'])) {
            $attrs['text'] = static::applyWhitespace($attrs['text'], $mode);
        }

        return $attrs;
    }

    /**
     * Run-shaped counterpart for attribute text on nested runs: collapse
     * without trimming so explicit edge spaces survive, and never drop
     * the string, since `:text` content is intentional rather than
     * template formatting like raw inter-tag whitespace is.
     */
    protected static function applyRunAttributeWhitespace(array $attrs, ?string $mode): array
    {
        if (isset($attrs['text']) && is_string($attrs['text'])) {
            $attrs['text'] = static::applyRunWhitespace($attrs['text'], $mode);
        }

        return $attrs;
    }

    /**
     * Run-shaped whitespace transform: collapse without trimming, so a
     * run keeps whatever edge spacing its author gave it. The browser
     * behaves the same way, trimming at block boundaries only.
     */
    protected static function applyRunWhitespace(string $text, ?string $mode): string
    {
        return match ($mode ?? static::DEFAULT_WHITESPACE) {
            'pre-wrap' => $text,
            'pre-line' => static::collapsePreLine($text),
            default => (! str_contains($text, '  ') && strpbrk($text, "\r\n\t\f\v") === false)
                ? $text
                : preg_replace('/\s+/', ' ', $text),
        };
    }

    /**
     * The pre-line collapse: newline runs become one newline first, then
     * the remaining horizontal runs collapse to single spaces. The two
     * passes only make sense together and in this order.
     */
    protected static function collapsePreLine(string $text): string
    {
        return preg_replace('/[^\S\n]+/', ' ', preg_replace('/[^\S\n]*\n[^\S\n]*/', "\n", $text));
    }

    /**
     * Leaf-shaped whitespace transform: 'normal' trims and collapses every
     * whitespace run, 'pre-line' keeps newlines while collapsing the
     * horizontal runs around them and trimming, 'pre-wrap' touches nothing.
     */
    protected static function applyWhitespace(string $text, ?string $mode): string
    {
        $resolvedMode = $mode ?? static::DEFAULT_WHITESPACE;

        if ($resolvedMode === 'pre-wrap') {
            return $text;
        }

        if ($resolvedMode === 'pre-line') {
            return trim(static::collapsePreLine($text));
        }

        $trimmed = trim($text);

        return (! str_contains($trimmed, '  ') && strpbrk($trimmed, "\r\n\t\f\v") === false)
            ? $trimmed
            : preg_replace('/\s+/', ' ', $trimmed);
    }

    /** Flush the currently-buffered raw text as a run of the top frame. */
    protected static function captureRawRunIntoTopFrame(): void
    {
        $top = count(static::$textFrames) - 1;
        $text = static::normalizeRunText(static::takeText(), static::$textFrames[$top]['whitespace']);
        if ($text !== '') {
            static::$textFrames[$top]['children'][] = ['attrs' => ['text' => $text], 'children' => null];
        }
    }

    /**
     * Whitespace policy for a raw run. The default (and 'normal') drops
     * pure-whitespace segments (inter-tag newlines/indentation are
     * formatting, not content) and collapses internal whitespace runs to a
     * single space while PRESERVING meaningful leading/trailing spaces (a
     * run may be `" / "`, or prose like `"Use "` before an inline chip).
     * 'pre-line' keeps newlines and never trims, so run boundaries
     * still carry their spacing; 'pre-wrap' keeps the run verbatim.
     */
    protected static function normalizeRunText(string $raw, ?string $mode = null): string
    {
        if ($raw === '') {
            return '';
        }

        $text = str_contains($raw, '<') ? strip_tags($raw) : $raw;
        if (str_contains($text, '&')) {
            $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        }

        // Under the default collapse a purely-whitespace raw segment is
        // template formatting rather than content, so it drops before
        // the shared run transform handles everything that remains.
        if (($mode ?? static::DEFAULT_WHITESPACE) === 'normal' && trim($text) === '') {
            return '';
        }

        return static::applyRunWhitespace($text, $mode);
    }

    /**
     * Leaf `<text>` slot text. A formatting-only slot counts as "no slot"
     * in every mode, so a paired tag written with pretty indentation can
     * never clobber `:text`; anything else goes through the policy,
     * which defaults to today's exact trim-and-collapse shape.
     */
    protected static function normalizeLeafText(string $raw, ?string $mode = null): string
    {
        if ($raw === '') {
            return '';
        }

        $text = str_contains($raw, '<') ? strip_tags($raw) : $raw;
        if (str_contains($text, '&')) {
            $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        }

        if (trim($text) === '') {
            return '';
        }

        return static::applyWhitespace($text, $mode);
    }

    /**
     * Emit a text descriptor tree via the mode-agnostic open()/leaf()/close(),
     * so it becomes an Element subtree (non-streaming) or streams (streaming)
     * exactly like any other node.
     */
    protected static function emitTextDescriptor(array $descriptor): void
    {
        if ($descriptor['children'] === null) {
            static::leaf('text', $descriptor['attrs']);

            return;
        }

        static::open('text', $descriptor['attrs']);
        foreach ($descriptor['children'] as $child) {
            static::emitTextDescriptor($child);
        }
        static::close();
    }

    // ── Blade component slots ────────────────────────

    /**
     * Blade renders a component's slot content first and the component's
     * own view second, so elements written inside `<x-card>…</x-card>`
     * are collected before the card's wrapper exists. To put them where
     * the card echoes `{{ $slot }}`, the precompiler brackets every Blade
     * component and slot with the calls below:
     *
     *   - the slot content is collected into a frame of its own rather
     *     than into the live tree;
     *   - endSlot() parks those elements under an id and echoes a marker,
     *     which becomes the ComponentSlot's content and travels through
     *     Blade like any other slot text;
     *   - when the component's view echoes the slot, the marker lands in
     *     an output buffer. The next collector call finds it there and
     *     attaches the parked elements at the current tree position.
     *
     * Slot text with no elements in it is left alone and stays text.
     *
     * Streaming writes nodes straight to the C buffer and cannot move
     * them afterwards, so none of this runs there: no frames are pushed
     * and every call below falls through.
     *
     * Runs after a component tag's opening code, once Blade has started
     * buffering its default slot. A legacy `<x-native-*>` component has
     * already opened its element in withAttributes() by then, so that
     * element stays on the live stack and takes the slot back as children.
     */
    public static function beginComponent(): void
    {
        if (static::$streaming) {
            return;
        }

        $level = ob_get_level();

        static::$slotComponents[] = ['level' => $level, 'slots' => [], 'rendering' => false];
        static::pushSlotFrame($level);
    }

    /**
     * Start capturing a named slot. Runs just before Blade's `@slot`
     * opens the slot's buffer, hence the level one deeper than here.
     */
    public static function beginSlot(): void
    {
        $component = end(static::$slotComponents);

        // Only a slot written directly in the body of a component this
        // collector is tracking has somewhere to be placed later. Anything
        // else (streaming, a hand-written @component) collects in place.
        if ($component === false || $component['rendering'] || $component['level'] !== ob_get_level()) {
            return;
        }

        static::pushSlotFrame(ob_get_level() + 1);
    }

    /**
     * Finish the innermost slot capture and return its marker for the
     * compiled view to echo into the slot's buffer. Returns '' when the
     * slot held no elements, which leaves a text-only slot untouched.
     */
    public static function endSlot(): string
    {
        $frame = end(static::$slotFrames);

        // No capture is open at this buffer depth: streaming, a component
        // that chose not to render, or a hand-written @endslot.
        if ($frame === false || $frame['level'] !== ob_get_level()) {
            return '';
        }

        // A slot handed on into this one (`<x-card>{{ $slot }}</x-card>`)
        // left its marker in this buffer. Its elements join this capture.
        static::flushSlots();

        array_pop(static::$slotFrames);
        $captured = static::$roots;
        [static::$stack, static::$roots, static::$textFrames, static::$positions] = $frame['state'];

        $component = array_key_last(static::$slotComponents);
        $marker = '';

        if ($captured !== []) {
            $id = ++static::$slotSequence;
            static::$slots[$id] = $captured;
            static::$slotComponents[$component]['slots'][] = $id;
            $marker = static::SLOT_MARKER_OPEN.$id.static::SLOT_MARKER_CLOSE;
        }

        // The default slot closes last, right before the component's own
        // view renders. From here on its slots can be echoed.
        if ($frame['level'] === static::$slotComponents[$component]['level']) {
            static::$slotComponents[$component]['rendering'] = true;

            foreach (static::$slotComponents[$component]['slots'] as $id) {
                static::$echoableSlots[$id] = true;
            }
        }

        return $marker;
    }

    /**
     * Runs after a Blade component has rendered. Its output was just
     * echoed into the current buffer, so a slot echoed as the last thing
     * in its view is placed here. Slots it never echoed are dropped.
     */
    public static function endComponent(): void
    {
        $component = end(static::$slotComponents);

        // Not ours to finish: the tag never began (streaming, or the
        // component's shouldRender() said no).
        if ($component === false || $component['level'] !== ob_get_level() + 1) {
            return;
        }

        static::flushSlots();
        array_pop(static::$slotComponents);

        foreach ($component['slots'] as $id) {
            unset(static::$slots[$id], static::$echoableSlots[$id]);
        }
    }

    /**
     * Place every slot whose marker has been echoed into the current
     * output buffer, in order, at the current tree position, and take the
     * markers back out of the buffer. Every collector entry point calls
     * this first so slot elements land ahead of whatever comes next. The
     * precompiler also calls it before anything that opens a new buffer
     * (a nested component, an @include), where a marker left behind in
     * this one could no longer be seen.
     */
    public static function flushSlots(): void
    {
        if (static::$echoableSlots === [] || ob_get_level() === 0) {
            return;
        }

        $buffer = (string) ob_get_contents();

        if (! str_contains($buffer, static::SLOT_MARKER_OPEN)) {
            return;
        }

        $rest = static::placeSlotMarkers($buffer);

        ob_clean();
        echo $rest;
    }

    /**
     * Close the current text capture buffer and return its text. A slot
     * echoed inside a `<text>` or `<button>` cannot become part of the
     * string, so its elements are placed at the current tree position
     * (ahead of the text element) and its marker never reaches the text.
     */
    public static function takeText(): string
    {
        $text = (string) ob_get_clean();

        if (static::$slotSequence === 0 || ! str_contains($text, static::SLOT_MARKER_OPEN)) {
            return $text;
        }

        return static::placeSlotMarkers($text);
    }

    protected static function pushSlotFrame(int $level): void
    {
        static::$slotFrames[] = [
            'level' => $level,
            'state' => [static::$stack, static::$roots, static::$textFrames, static::$positions],
        ];

        static::$stack = [];
        static::$roots = [];
        static::$textFrames = [];
        static::$positions = [];
    }

    /** Place the slot behind each marker in $content and strip the markers. */
    protected static function placeSlotMarkers(string $content): string
    {
        return preg_replace_callback(static::SLOT_MARKER_PATTERN, function (array $match) {
            static::placeSlot((int) $match[1]);

            return '';
        }, $content);
    }

    protected static function placeSlot(int $id): void
    {
        $elements = static::$slots[$id] ?? [];

        // Echoed a second time (or not a slot of this render): the
        // elements already have their place, so only the marker goes.
        if ($elements === []) {
            return;
        }

        static::$slots[$id] = [];
        unset(static::$echoableSlots[$id]);

        // One position for the whole slot, like a block, so a slot with more
        // or fewer elements this frame doesn't move what follows it.
        $block = static::nextPosition();

        foreach ($elements as $element) {
            static::guardAgainstComponentSlot($element->getType());
            $element->placeWithin($block);

            if (empty(static::$stack)) {
                static::$roots[] = $element;
            } else {
                static::$stack[count(static::$stack) - 1]->addChild($element);
            }
        }
    }

    public static function collect(): Element
    {
        $roots = static::$roots;
        static::reset();

        return static::wrapRoots($roots);
    }

    /** Shared root normalization for collect() and capture(). */
    protected static function wrapRoots(array $roots): Element
    {
        if (empty($roots)) {
            throw new \RuntimeException('No root element was built by the Blade template.');
        }

        // Single root — return directly
        if (count($roots) === 1) {
            return $roots[0];
        }

        // Multiple top-level elements — wrap in an implicit column
        $wrapper = Column::make();
        $wrapper->fill();
        foreach ($roots as $root) {
            $wrapper->addChild($root);
        }

        return $wrapper;
    }

    public static function reset(): void
    {
        static::$stack = [];
        static::$roots = [];
        static::$streaming = false;
        static::$pollIntervals = [];
        static::$textFrames = [];
        // Slot captures left open by a render that threw part way through.
        static::$slotFrames = [];
        static::$slotComponents = [];
        static::$slots = [];
        static::$echoableSlots = [];
        static::$slotSequence = 0;
        // Phase 1 — clear any leftover key-path entries between frames
        // (e.g. an error thrown mid-render that skipped the matching
        // closeStreaming pops).
        static::$keyPathStack = [];
        static::$positions = [];
        static::$streamedIds = [];
        // Reset is only reachable at screen level (child scopes route
        // through capture()), so the render-context bookkeeping can be
        // cleared too — the screen's view()/partial() rebinds it right
        // after. Guards against a scope leaked by an aborted frame.
        static::$owner = null;
        static::$componentDepth = 0;
    }

    /**
     * A fresh, unconfigured element for a node type — the builtins plus
     * anything registered with ElementRegistry — or null when the type is
     * unknown.
     */
    protected static function makeElement(string $type): ?Element
    {
        return match ($type) {
            'column' => Column::make(),
            'row' => Row::make(),
            'stack' => Stack::make(),
            'scroll_view' => ScrollView::make(),
            'spacer' => Elements\Spacer::make(),
            'divider' => Elements\Divider::make(),
            'pressable' => Elements\Pressable::make(),
            'canvas' => Elements\Canvas::make(),
            // Inline `<native:bottom-bar>` — bottom-pinned content (chat input,
            // search bar, …). Hoisted out of the screen tree to the
            // native-chrome root in NativeComponent::wrapWithNativeChrome and
            // pinned via `.safeAreaInset(.bottom)` (iOS) / `Scaffold(bottomBar=)`
            // (Android), which keeps it above the software keyboard natively.
            'bottom_bar' => Elements\BottomBar::make(),
            default => ElementRegistry::resolve($type),
        };
    }

    protected static function createElement(string $type, array $attrs): Element
    {
        // Raw-class capture happens BEFORE parsing consumes the attribute.
        $rawClass = isset(static::$capturedAttributes['class']) ? ($attrs['class'] ?? null) : null;

        // Parse Tailwind classes into attribute array, and accept kebab-case
        // spellings of the camelCase attributes.
        $attrs = static::resolveAttributes($attrs);

        // Phase 1 — pull the key off here so applyAttributes downstream doesn't
        // see it and route it as a prop. `native-key` is the precompiled form of
        // `native:key` (the attr parser rejects ':'); accept the colon form too.
        // Element's toArray() turns the key into a stable hashed nodeId via the
        // same FNV-1a path the streaming collector uses.
        $key = $attrs['native-key'] ?? $attrs['native:key'] ?? null;
        if ($key !== null) {
            unset($attrs['native-key'], $attrs['native:key']);
        }

        $element = static::makeElement($type)
            ?? throw UnknownElementException::forType($type);

        if ($rawClass !== null) {
            $element->setProp(static::$capturedAttributes['class'], $rawClass);
        }

        // Registered capture attributes: lift into props, strip from the
        // attrs the native pipeline sees. Empty strings are stripped but
        // not captured — an attribute left blank means "not set".
        foreach (static::$capturedAttributes as $attribute => $prop) {
            if ($attribute === 'class' || ! isset($attrs[$attribute])) {
                continue;
            }

            if (! is_string($attrs[$attribute]) || $attrs[$attribute] !== '') {
                $element->setProp($prop, $attrs[$attribute]);
            }

            unset($attrs[$attribute]);
        }

        // Let plugin elements apply their own attributes
        $element->applyAttributes($attrs);

        // Inside a child component's render scope, callbacks belong to the
        // CHILD's registry — pin it on the element so toArray() registers
        // @tap / native:model handlers there, and dispatch resolves them
        // back to the child instance. At screen level (depth 0) the passed
        // registry already is the screen's, so nothing needs pinning.
        if (static::$componentDepth > 0 && static::$callbacks !== null) {
            $element->ownCallbacks(static::$callbacks);
        }

        // Phase 1 — apply `native:key` after attrs so an Element subclass
        // can't accidentally swallow it. Toggles the Element's id
        // derivation in toArray() to hash(parentKeyPath/'/'/$key).
        if ($key !== null) {
            $element->key((string) $key);
        }

        static::applyLayout($element, $attrs);
        static::applyStyle($element, $attrs);
        static::applyCallbacks($element, $attrs);
        static::applyElementProps($element, $attrs);

        // Dark mode overrides — merge into element's extra props
        if (isset($attrs['dark'])) {
            $darkProps = static::buildDarkProps($attrs);
            if (! empty($darkProps)) {
                $element->mergeDarkProps($darkProps);
            }
        }

        static::applySharedProps($element, $attrs);

        // Responsive variants (`md:` / `lg:` classes) ride the prop bag as
        // one JSON string the native NodeView resolves against the live
        // window width — the packed node has no room for alternatives.
        if (isset($attrs['variants'])) {
            foreach (static::buildVariantProps($attrs, fn () => static::makeElement($type)) as $key => $value) {
                $element->setProp($key, $value);
            }
        }

        return $element;
    }

    /**
     * The props every element takes through the generic prop bag, whatever
     * its type: gradients, transform/press animation, per-corner radius,
     * per-side borders and accessibility. One place, so the Blade path,
     * `Element::class()` and the streaming path can't drift apart.
     */
    public static function applySharedProps(Element $element, array $attrs): void
    {
        // Gradient props — same central `setProp` path as animation below, so
        // `bg-gradient-to-*` works on every element type without per-element
        // wiring.
        if (isset($attrs['gradient'])) {
            foreach (static::buildGradientProps($attrs) as $key => $value) {
                $element->setProp($key, $value);
            }
        }

        // Animation props — push through `setProp` so builtin elements
        // (column/row/stack/etc.) pick up `animate-duration`,
        // `animate-easing`, etc. without needing per-element wiring.
        foreach (static::buildAnimationProps($attrs, $element) as $key => $value) {
            $element->setProp($key, $value);
        }

        // Per-corner radius rides the prop bag for the same reason — the
        // packed node has only one `border_radius` float. Per-side border
        // widths and the border style likewise.
        foreach (static::buildCornerRadiusProps($attrs) as $key => $value) {
            $element->setProp($key, $value);
        }
        foreach (static::buildBorderProps($attrs) as $key => $value) {
            $element->setProp($key, $value);
        }
        // Accessibility props — same central path, so every element honors
        // `a11y-label` / `a11y-hint` even without per-element wiring (the
        // HasA11y trait covers the fluent API; setProp is idempotent when
        // an element already parsed these in applyAttributes).
        if (isset($attrs['a11y-label']) || isset($attrs['a11yLabel'])) {
            $element->setProp('a11y_label', (string) ($attrs['a11y-label'] ?? $attrs['a11yLabel']));
        }
        if (isset($attrs['a11y-hint']) || isset($attrs['a11yHint'])) {
            $element->setProp('a11y_hint', (string) ($attrs['a11y-hint'] ?? $attrs['a11yHint']));
        }
    }

    public static function applyLayout(Element $element, array $attrs): void
    {
        if (! empty($attrs['fill']) && ! ($element instanceof Path && $attrs['fill'] !== true)) {
            $element->fill();
        }
        if (! empty($attrs['fillWidth'])) {
            $element->fillWidth();
        }
        if (! empty($attrs['fillHeight'])) {
            $element->fillHeight();
        }
        if (isset($attrs['width'])) {
            $element->width($attrs['width']);
        }
        if (isset($attrs['height'])) {
            $element->height($attrs['height']);
        }
        if (isset($attrs['minWidth'])) {
            $element->minWidth((float) $attrs['minWidth']);
        }
        if (isset($attrs['maxWidth'])) {
            $element->maxWidth((float) $attrs['maxWidth']);
        }
        if (isset($attrs['minHeight'])) {
            $element->minHeight((float) $attrs['minHeight']);
        }
        if (isset($attrs['maxHeight'])) {
            $element->maxHeight((float) $attrs['maxHeight']);
        }
        if (isset($attrs['flexDirection'])) {
            $element->flexDirection((int) $attrs['flexDirection']);
        }
        if (isset($attrs['display'])) {
            $element->display((int) $attrs['display']);
        }
        if (! empty($attrs['hidden'])) {
            $element->hidden();
        }
        // Padding (uniform + directional from Tailwind classes)
        $uniformPadding = isset($attrs['padding']) && ! is_array($attrs['padding']) ? (float) $attrs['padding'] : null;
        $pt = $attrs['paddingTop'] ?? null;
        $pr = $attrs['paddingRight'] ?? null;
        $pb = $attrs['paddingBottom'] ?? null;
        $pl = $attrs['paddingLeft'] ?? null;

        if ($pt !== null || $pr !== null || $pb !== null || $pl !== null) {
            $base = $uniformPadding ?? 0;
            $element->padding(
                (float) ($pt ?? $base),
                (float) ($pr ?? $base),
                (float) ($pb ?? $base),
                (float) ($pl ?? $base),
            );
        } elseif (isset($attrs['padding'])) {
            if (is_array($attrs['padding'])) {
                $element->padding(...array_map('floatval', $attrs['padding']));
            } else {
                $element->padding((float) $attrs['padding']);
            }
        }

        // Margin (uniform + directional from Tailwind classes)
        $uniformMargin = isset($attrs['margin']) && ! is_array($attrs['margin']) ? (float) $attrs['margin'] : null;
        $mt = $attrs['marginTop'] ?? null;
        $mr = $attrs['marginRight'] ?? null;
        $mb = $attrs['marginBottom'] ?? null;
        $ml = $attrs['marginLeft'] ?? null;

        if ($mt !== null || $mr !== null || $mb !== null || $ml !== null) {
            $base = $uniformMargin ?? 0;
            $element->margin(
                (float) ($mt ?? $base),
                (float) ($mr ?? $base),
                (float) ($mb ?? $base),
                (float) ($ml ?? $base),
            );
        } elseif (isset($attrs['margin'])) {
            if (is_array($attrs['margin'])) {
                $element->margin(...array_map('floatval', $attrs['margin']));
            } else {
                $element->margin((float) $attrs['margin']);
            }
        }
        if (isset($attrs['gap'])) {
            $element->gap((float) $attrs['gap']);
        }
        if (! empty($attrs['center'])) {
            $element->center();
        }
        if (! empty($attrs['safeArea'])) {
            $element->safeArea();
        }
        if (! empty($attrs['safeAreaTop'])) {
            $element->safeAreaTop();
        }
        if (! empty($attrs['safeAreaBottom'])) {
            $element->safeAreaBottom();
        }
        if (isset($attrs['flexGrow'])) {
            $element->flexGrow((float) $attrs['flexGrow']);
        }
        if (isset($attrs['flexShrink'])) {
            $element->flexShrink((float) $attrs['flexShrink']);
        }
        // Was only read on the streaming path, so `flex-basis` and the basis
        // half of `flex-1` never reached the default one.
        if (isset($attrs['flexBasis']) && is_numeric($attrs['flexBasis'])) {
            $element->flexBasis((float) $attrs['flexBasis']);
        }
        if (isset($attrs['flexWrap'])) {
            $element->flexWrap((int) $attrs['flexWrap']);
        }
        if (isset($attrs['aspectRatio'])) {
            $element->aspectRatio((float) $attrs['aspectRatio']);
        }
        if (isset($attrs['alignSelf'])) {
            $element->alignSelf($attrs['alignSelf']);
        }
        if (isset($attrs['alignItems'])) {
            $element->alignItems($attrs['alignItems']);
        }
        if (isset($attrs['justifyContent'])) {
            $element->justifyContent($attrs['justifyContent']);
        }
        if (isset($attrs['positionType'])) {
            $element->positionType((int) $attrs['positionType']);
        }
        // A scroll view scrolls what hangs over, whatever `overflow-*` says.
        if (is_int($attrs['overflow'] ?? null) && ! $element instanceof ScrollView) {
            $element->overflow($attrs['overflow']);
        }
        if (isset($attrs['positionTop']) || isset($attrs['positionRight'])
            || isset($attrs['positionBottom']) || isset($attrs['positionLeft'])) {
            $element->insets(
                (float) ($attrs['positionTop'] ?? 0),
                (float) ($attrs['positionRight'] ?? 0),
                (float) ($attrs['positionBottom'] ?? 0),
                (float) ($attrs['positionLeft'] ?? 0),
            );
        }
    }

    public static function applyStyle(Element $element, array $attrs): void
    {
        if (isset($attrs['bg'])) {
            $element->bg($attrs['bg']);
        }
        if (isset($attrs['borderRadius'])) {
            $element->borderRadius((float) $attrs['borderRadius']);
        }
        // As in buildStyleArray: the colour goes with or without a width.
        if (isset($attrs['borderColor'])) {
            if (($borderWidth = static::borderWidth($attrs)) !== null) {
                $element->border($borderWidth, $attrs['borderColor']);
            } else {
                $element->borderColor($attrs['borderColor']);
            }
        }
        if (isset($attrs['opacity']) && ! ($attrs['opacity'] instanceof SharedValue)) {
            // SharedValue-bound opacity is routed through the prop bag
            // (`opacity_sv`) by `buildAnimationProps` — skip the style
            // setter here so the binding wins on the native side.
            $element->opacity((float) $attrs['opacity']);
        }
        if (isset($attrs['elevation'])) {
            $element->elevation((float) $attrs['elevation']);
        }
        // Colored glow halo (`glow-emerald` etc.). Props bag — same path
        // as glass / dark_bg_color; no NodeStyle binary-layout change.
        // Defaults match TailwindParser Slice 1 (radius 16, opacity 0.55)
        // so an EDGE `glowColor` attr alone still produces a visible halo.
        if (isset($attrs['glowColor'])) {
            $element->setProp('glow_color', (string) $attrs['glowColor']);
            $element->setProp(
                'glow_radius',
                isset($attrs['glowRadius']) ? (float) $attrs['glowRadius'] : 16.0
            );
            $element->setProp(
                'glow_opacity',
                isset($attrs['glowOpacity']) ? (float) $attrs['glowOpacity'] : 0.55
            );
        } else {
            if (isset($attrs['glowRadius'])) {
                $element->setProp('glow_radius', (float) $attrs['glowRadius']);
            }
            if (isset($attrs['glowOpacity'])) {
                $element->setProp('glow_opacity', (float) $attrs['glowOpacity']);
            }
        }
        // Gaussian blur filter (`blur-*` / `blur-[Npx]`). Props bag — same
        // path as glow; no NodeStyle binary-layout change. Radius in points.
        if (isset($attrs['blur'])) {
            $element->setProp('blur', (float) $attrs['blur']);
        }
        // Liquid Glass material (1 = regular, 2 = thick). Stored as a
        // generic prop so the renderer can read it via `props.getInt`
        // — no NodeStyle binary-layout change needed.
        if (isset($attrs['glass'])) {
            $element->setProp('glass', (int) $attrs['glass']);
        }
        // `glass/80`: how opaque the glass itself is drawn (0..1), apart
        // from the element's content. Only sent when the class had one.
        if (isset($attrs['glassOpacity'])) {
            $element->setProp('glass_opacity', (float) $attrs['glassOpacity']);
        }
        // Text selection opt-in (`select-text` / `select-none`). Generic across
        // element types — set on any node to make its subtree selectable (or
        // exempt one inside a selectable ancestor). Renderers read it via
        // `props.getInt('selectable')`: 1 = enable, 0 = disable.
        if (isset($attrs['selectable'])) {
            $element->setProp('selectable', (int) $attrs['selectable']);
        }
        // Scroll anchoring. `scroll-anchor="bottom"` makes a scroll_view / list
        // stick to the bottom (chat behavior): opens at the latest item and
        // auto-scrolls on new content when the user is already near the bottom.
        if (isset($attrs['scroll-anchor'])) {
            $element->setProp('scroll_anchor', (string) $attrs['scroll-anchor']);
        }
        // Layout animation between frames. Generic, so it works on column,
        // row, stack, scroll-view and plugin containers such as list alike.
        foreach (static::buildLayoutAnimationProps($attrs) as $key => $value) {
            $element->setProp($key, $value);
        }
        // Shared-element motion controls. The element's IDENTITY is its
        // `ref` (applied generically in applyCallbacks → Element::ref), so
        // these only shape HOW a matched pair travels.
        //
        // Here rather than in `buildAnimationProps()` because that helper only
        // runs on the builtin path, which would leave plugin elements
        // (`<image>`, `<text>`) unable to be tuned.
        //
        //   morph          — frame (default: travel + resize) | position
        //                    (travel, keep own size) | size (resize in place)
        //                    | none (opt out; keeps `ref` as a plain handle)
        //   morph-duration — ms; overrides the shared 350ms morph pace
        //   morph-easing   — linear | ease-in | ease-out | ease-in-out | spring
        //
        // Deliberately distinct from `animate-duration` / `animate-easing`,
        // which drive state-change transforms: an element may want a 200ms
        // press response and a 600ms morph.
        if (isset($attrs['morph'])) {
            $element->setProp('morph', (string) $attrs['morph']);
        }
        if (isset($attrs['morph-duration'])) {
            $element->setProp('morph_duration', (float) $attrs['morph-duration']);
        }
        if (isset($attrs['morph-easing'])) {
            $element->setProp('morph_easing', (string) $attrs['morph-easing']);
        }
    }

    protected static function applyCallbacks(Element $element, array $attrs): void
    {
        // Test-targeting handle (`ref="save-btn"`) — generic across all
        // element types, like the callback attrs below.
        if (isset($attrs['ref'])) {
            $element->ref((string) $attrs['ref']);
        }

        if (isset($attrs['_press'])) {
            $element->onPress($attrs['_press']);
        }
        if (isset($attrs['_longPress'])) {
            $element->onLongPress($attrs['_longPress']);
        }
        if (isset($attrs['_doubleTap'])) {
            $element->onDoubleTap($attrs['_doubleTap']);
        }
        if (isset($attrs['_pressDown'])) {
            $element->onPressDown($attrs['_pressDown']);
        }
        if (isset($attrs['_pressUp'])) {
            $element->onPressUp($attrs['_pressUp']);
        }
        if (isset($attrs['_change']) && method_exists($element, 'onChange')) {
            $element->onChange($attrs['_change']);
        }
        if (isset($attrs['_selectionChange']) && method_exists($element, 'onSelectionChange')) {
            $element->onSelectionChange($attrs['_selectionChange']);
        }
        if (isset($attrs['_submit']) && method_exists($element, 'onSubmit')) {
            $element->onSubmit($attrs['_submit']);
        }
        if (isset($attrs['_dismiss']) && method_exists($element, 'onDismiss')) {
            $element->onDismiss($attrs['_dismiss']);
        }
        if (isset($attrs['_refresh']) && method_exists($element, 'onRefresh')) {
            $element->onRefresh($attrs['_refresh']);
        }
        if (isset($attrs['_endReached']) && method_exists($element, 'onEndReached')) {
            $element->onEndReached($attrs['_endReached']);
        }
        if (isset($attrs['_swipeDelete']) && method_exists($element, 'onSwipeDelete')) {
            $element->onSwipeDelete($attrs['_swipeDelete']);
        }
        if (isset($attrs['_swipe']) && method_exists($element, 'onSwipe')) {
            $element->onSwipe($attrs['_swipe']);
        }
        if (isset($attrs['_pinchEnd']) && method_exists($element, 'onPinchEnd')) {
            $element->onPinchEnd($attrs['_pinchEnd']);
        }
        if (isset($attrs['_dragEnd']) && method_exists($element, 'onDragEnd')) {
            $element->onDragEnd($attrs['_dragEnd']);
        }
        if (isset($attrs['_trigger']) && method_exists($element, 'onTrigger')) {
            $element->onTrigger($attrs['_trigger']);
        }
        if (isset($attrs['_navigated']) && method_exists($element, 'onNavigated')) {
            $element->onNavigated($attrs['_navigated']);
        }
        if (isset($attrs['_navigate'])) {
            $element->setNavigateConfig($attrs['_navigate']);
        }

        static::applyCustomElementEvents($element, $attrs);
    }

    protected static function applyCustomElementEvents(Element $element, array $attrs): void
    {
        $events = NativeTagPrecompiler::customElementEvents();
        if ($events === []) {
            return;
        }

        foreach ($events as $event) {
            $attr = '_'.$event;

            if (! isset($attrs[$attr])) {
                continue;
            }

            $method = 'on'.str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $event)));

            if (method_exists($element, $method)) {
                $element->{$method}($attrs[$attr]);
            }
        }
    }

    public static function applyElementProps(Element $element, array $attrs): void
    {
        if ($element instanceof ScrollView) {
            // `axis="both"` enables 2D scrolling. Falls back to the legacy
            // `horizontal` boolean when axis isn't set.
            $axis = $attrs['axis'] ?? null;
            if ($axis === 'both') {
                $element->both();
            } elseif ($axis === 'horizontal' || ! empty($attrs['horizontal'])) {
                $element->horizontal();
            }
            // 'vertical' (or unset) is the default — no method call needed.

            // Accept both kebab (`shows-indicators`) and camel
            // (`showsIndicators`) — the precompiler keeps attribute names
            // verbatim, and the rest of the API takes either form.
            if (isset($attrs['showsIndicators']) || isset($attrs['shows-indicators'])) {
                $element->showsIndicators((bool) ($attrs['showsIndicators'] ?? $attrs['shows-indicators']));
            }

            // Bring a child index into view: `:auto-scroll-to="$unreadIndex"`.
            // Indexes the scroll-view's OWN children, so content wrapped in a
            // <column> addresses the column, not the rows inside it. Takes
            // precedence over `scroll-anchor="bottom"` when both are set — the
            // author named a specific child. Mirrors the fluent
            // ScrollView::autoScrollTo() so both authoring styles behave alike.
            if (isset($attrs['autoScrollTo']) || isset($attrs['auto-scroll-to'])) {
                $element->autoScrollTo((int) ($attrs['autoScrollTo'] ?? $attrs['auto-scroll-to']));
            }

            // `auto-scroll-animated`: animate every move, the first included
            // (a request the scroll view opens with still jumps).
            $animated = $attrs['auto-scroll-animated'] ?? $attrs['autoScrollAnimated'] ?? null;
            if ($animated !== null) {
                $element->autoScrollAnimated(static::truthy($animated));
            }

            // `:auto-scroll-token="$n"`: a new token re-requests the same
            // child, which repeating `auto-scroll-to` alone can't do.
            $token = $attrs['auto-scroll-token'] ?? $attrs['autoScrollToken'] ?? null;
            if (is_string($token) || is_int($token)) {
                $element->autoScrollToken($token);
            }
        }

        if ($element instanceof Refreshable) {
            // Refreshable IS the scrolling container, so it honours the same
            // indicator prop as scroll-view (iOS-only in effect — Compose's
            // LazyColumn draws no indicators to begin with).
            if (isset($attrs['showsIndicators']) || isset($attrs['shows-indicators'])) {
                $element->showsIndicators((bool) ($attrs['showsIndicators'] ?? $attrs['shows-indicators']));
            }
        }
    }
}
