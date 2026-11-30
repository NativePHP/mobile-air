<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\ElementRegistry;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\Elements\Divider;
use Native\Mobile\Edge\Elements\LazyGrid;
use Native\Mobile\Edge\Elements\Text;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\NativeTagPrecompiler;
use Tests\Fixtures\Edge\CustomEventElement;

/**
 * Collector machinery tests — element types used here are the ones core
 * registers itself (column, row, text, image, spacer, divider, ...).
 * Behavior of plugin-owned element types (button, toggle, checkbox, …)
 * is tested in the nativephp/native-ui repo, next to the elements.
 */
beforeEach(function () {
    NativeElementCollector::reset();
});

afterEach(function () {
    NativeElementCollector::reset();
    NativeTagPrecompiler::resetElementEvents();
});

it('builds a single leaf element', function () {
    NativeElementCollector::leaf('spacer', []);

    $element = NativeElementCollector::collect();
    $tree = $element->toArray(new CallbackRegistry);

    // Every node carries an id and content hash (subtree-memo wire format).
    expect($tree['type'])->toBe('spacer');
    expect($tree['id'])->toBeInt();
    expect($tree)->toHaveKey('_hash');
    expect($tree)->not->toHaveKey('children');
});

it('builds a single container with no children', function () {
    NativeElementCollector::open('column', []);
    NativeElementCollector::close();

    $element = NativeElementCollector::collect();
    $tree = $element->toArray(new CallbackRegistry);

    expect($tree['type'])->toBe('column');
    expect($tree['id'])->toBeInt();
    expect($tree)->not->toHaveKey('children');
});

it('builds a container with leaf children', function () {
    NativeElementCollector::open('column', ['fill' => true]);
    NativeElementCollector::leaf('text', ['text' => 'Hello', 'fontSize' => 20]);
    NativeElementCollector::leaf('spacer', []);
    NativeElementCollector::leaf('divider', []);
    NativeElementCollector::close();

    $element = NativeElementCollector::collect();
    $tree = $element->toArray(new CallbackRegistry);

    expect($tree['type'])->toBe('column');
    expect($tree['layout'])->toBe(['width' => 'fill', 'height' => 'fill']);
    expect($tree['children'])->toHaveCount(3);
    expect($tree['children'][0]['type'])->toBe('text');
    expect($tree['children'][0]['props']['text'])->toBe('Hello');
    expect($tree['children'][0]['props']['font_size'])->toBe(20.0);
    expect($tree['children'][1]['type'])->toBe('spacer');
    expect($tree['children'][2]['type'])->toBe('divider');
});

it('builds nested containers with node-level callbacks', function () {
    NativeElementCollector::open('column', ['fill' => true, 'center' => true]);
    NativeElementCollector::open('row', ['gap' => '16']);
    NativeElementCollector::leaf('text', ['text' => 'A', '_press' => 'handleA']);
    NativeElementCollector::leaf('text', ['text' => 'B', '_press' => 'handleB']);
    NativeElementCollector::close(); // close row
    NativeElementCollector::close(); // close column

    $registry = new CallbackRegistry;
    $element = NativeElementCollector::collect();
    $tree = $element->toArray($registry);

    expect($tree['type'])->toBe('column');
    expect($tree['layout']['align_items'])->toBe(1);
    expect($tree['layout']['justify_content'])->toBe(1);
    expect($tree['children'])->toHaveCount(1);

    $row = $tree['children'][0];
    expect($row['type'])->toBe('row');
    expect($row['layout']['gap'])->toBe(16.0);
    expect($row['children'])->toHaveCount(2);

    expect($row['children'][0]['props']['text'])->toBe('A');
    expect($row['children'][0]['on_press'])->toBeInt();
    expect($row['children'][1]['props']['text'])->toBe('B');
    expect($row['children'][1]['on_press'])->toBeInt();

    // Callbacks should resolve
    expect($registry->resolve($row['children'][0]['on_press']))->toBe(['method' => 'handleA', 'args' => []]);
    expect($registry->resolve($row['children'][1]['on_press']))->toBe(['method' => 'handleB', 'args' => []]);
});

it('applies layout attributes correctly', function () {
    NativeElementCollector::leaf('column', [
        'fillWidth' => true,
        'padding' => '16',
        'margin' => '8',
        'gap' => '12',
        'safeArea' => true,
        'alignItems' => '1',
        'justifyContent' => '2',
    ]);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['layout'])->toBe([
        'width' => 'fill',
        'padding' => 16.0,
        'margin' => 8.0,
        'gap' => 12.0,
        'safe_area' => 1,
        'align_items' => 1,
        'justify_content' => 2,
    ]);
});

it('applies style attributes correctly', function () {
    NativeElementCollector::leaf('column', [
        'bg' => '#FF0000',
        'borderRadius' => '12',
        'borderWidth' => '2',
        'borderColor' => '#000000',
        'opacity' => '0.8',
        'elevation' => '4',
    ]);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['style'])->toBe([
        'bg_color' => '#FF0000',
        'border_radius' => 12.0,
        'border_width' => 2.0,
        'border_color' => '#000000',
        'opacity' => 0.8,
        'elevation' => 4.0,
    ]);
});

// Column goes through buildStyleArray, divider through applyStyle.

it('sends a border colour without a width', function (string $type) {
    NativeElementCollector::leaf($type, ['class' => 'border-[#FF0000]']);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    // Nothing strokes a border without a width, but a divider takes the
    // colour for its rule.
    expect($tree['style'])->toBe(['border_color' => '#FF0000']);
})->with(['column', 'divider']);

it('sends a border width and colour together', function (string $type) {
    NativeElementCollector::leaf($type, ['class' => 'border-2 border-[#FF0000]']);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['style'])->toBe(['border_width' => 2.0, 'border_color' => '#FF0000']);
})->with(['column', 'divider']);

it('still sends nothing for a border width without a colour', function (string $type) {
    NativeElementCollector::leaf($type, ['class' => 'border-2']);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree)->not->toHaveKey('style');
})->with(['column', 'divider']);

it('sends a dark border colour as a prop, as before', function (string $type) {
    NativeElementCollector::leaf($type, ['class' => 'dark:border-[#00FF00]']);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['props'])->toMatchArray(['dark_border_color' => '#00FF00'])
        ->and($tree)->not->toHaveKey('style');
})->with(['column', 'divider']);

it('sends dark:hidden as a dark display prop', function () {
    NativeElementCollector::leaf('column', ['class' => 'dark:hidden']);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['props']['dark_display'])->toBe(1)
        ->and($tree['layout'] ?? [])->not->toHaveKey('display');
});

it('sends a dark display beside the layout display', function () {
    NativeElementCollector::leaf('column', ['class' => 'hidden dark:flex']);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['layout']['display'])->toBe(1)
        ->and($tree['props']['dark_display'])->toBe(0);
});

it('sends no dark display without a dark: display class', function () {
    NativeElementCollector::leaf('column', ['class' => 'hidden dark:bg-[#000000]']);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['layout']['display'])->toBe(1)
        ->and($tree['props'])->toHaveKey('dark_bg_color')
        ->not->toHaveKey('dark_display');
});

it('sends a dark display from programmatic class()', function () {
    $tree = Column::make()->class('hidden dark:flex')->toArray(new CallbackRegistry);

    expect($tree['layout']['display'])->toBe(1)
        ->and($tree['props']['dark_display'])->toBe(0);
});

it('keeps the hidden attribute over a dark display', function (string $type) {
    NativeElementCollector::leaf($type, ['hidden' => true, 'class' => 'dark:flex dark:bg-[#000000]']);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['layout']['display'])->toBe(1)
        ->and($tree['props'])->toHaveKey('dark_bg_color')
        ->not->toHaveKey('dark_display');
})->with(['column', 'divider']);

it('keeps hidden() over a dark display from programmatic class()', function () {
    $tree = Column::make()->class('dark:flex')->hidden()->toArray(new CallbackRegistry);

    expect($tree['layout']['display'])->toBe(1)
        ->and($tree['props'] ?? [])->not->toHaveKey('dark_display');
});

it('sends a border colour without a width from programmatic class()', function () {
    $tree = Divider::make()->class('border-[#FF0000]')->toArray(new CallbackRegistry);

    expect($tree['style'])->toBe(['border_color' => '#FF0000']);
});

// The packer fills a missing border_color with opaque black, which a
// divider then draws as its rule.

it('sends a transparent border colour with a style that has no border', function (string $type, string $class, array $style) {
    NativeElementCollector::leaf($type, ['class' => $class]);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['style'])->toBe($style + ['border_color' => '#00000000']);
})->with(['column', 'divider'])->with([
    'bg' => ['bg-[#FF0000]', ['bg_color' => '#FF0000']],
    'opacity' => ['opacity-50', ['opacity' => 0.5]],
    'rounded' => ['rounded', ['border_radius' => 4.0]],
]);

it('sends a transparent border colour from the streaming style builder', function () {
    expect(NativeElementCollector::buildStyleArray(['bg' => '#FF0000']))
        ->toBe(['bg_color' => '#FF0000', 'border_color' => '#00000000'])
        ->and(NativeElementCollector::buildStyleArray([]))->toBe([]);
});

it('leaves a border width without a colour to the packer default', function () {
    $element = new class extends Element
    {
        protected string $type = 'divider';

        public function __construct()
        {
            $this->style['border_width'] = 2.0;
        }
    };

    expect($element->getStyle())->toBe(['border_width' => 2.0]);
});

it('applies text-specific props', function () {
    NativeElementCollector::leaf('text', [
        'text' => 'Hello World',
        'fontSize' => '24',
        'fontWeight' => '7',
        'color' => '#1a1a2e',
        'textAlign' => '1',
        'maxLines' => '2',
    ]);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['type'])->toBe('text');
    expect($tree['props']['text'])->toBe('Hello World');
    expect($tree['props']['font_size'])->toBe(24.0);
    expect($tree['props']['font_weight'])->toBe(7);
    expect($tree['props']['color'])->toBe('#1a1a2e');
    expect($tree['props']['text_align'])->toBe(1);
    expect($tree['props']['max_lines'])->toBe(2);
});

it('applies image props', function () {
    NativeElementCollector::leaf('image', [
        'src' => 'https://example.com/img.png',
        'fit' => '2',
        'tintColor' => '#FF0000',
    ]);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['type'])->toBe('image');
    expect($tree['props']['src'])->toBe('https://example.com/img.png');
    expect($tree['props']['fit'])->toBe(2);
    expect($tree['props']['tint_color'])->toBe('#FF0000');
});

it('applies scroll view props', function () {
    NativeElementCollector::open('scroll_view', [
        'horizontal' => true,
        'showsIndicators' => false,
    ]);
    NativeElementCollector::leaf('text', ['text' => 'Scrollable']);
    NativeElementCollector::close();

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['type'])->toBe('scroll_view');
    expect($tree['props']['horizontal'])->toBeTrue();
    expect($tree['props']['shows_indicators'])->toBeFalse();
    expect($tree['children'])->toHaveCount(1);
});

it('applies scroll view auto scroll target from kebab and camel attributes', function (string $attribute) {
    NativeElementCollector::open('scroll_view', [$attribute => 7]);
    NativeElementCollector::leaf('text', ['text' => 'Newest']);
    NativeElementCollector::close();

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['props']['auto_scroll_to'])->toBe(7);
})->with(['auto-scroll-to', 'autoScrollTo']);

it('leaves auto_scroll_to unset when the attribute is absent', function () {
    NativeElementCollector::open('scroll_view', []);
    NativeElementCollector::leaf('text', ['text' => 'Static']);
    NativeElementCollector::close();

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['props'] ?? [])->not->toHaveKey('auto_scroll_to');
});

it('applies lazy grid scroll-indicator props', function () {
    // The lazy_grid type is registered by the mobile-ui plugin's manifest,
    // but the element class is core-owned — swap it in so this stays
    // testable without the plugin.
    ElementRegistry::swap('lazy_grid', LazyGrid::class);

    NativeElementCollector::open('lazy_grid', [
        'columns' => 3,
        'shows-indicators' => true,
    ]);
    NativeElementCollector::leaf('text', ['text' => 'Cell']);
    NativeElementCollector::close();

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['type'])->toBe('lazy_grid');
    expect($tree['props']['columns'])->toBe(3);
    expect($tree['props']['shows_indicators'])->toBeTrue();
});

it('applies refreshable scroll-indicator props', function () {
    NativeElementCollector::open('refreshable', [
        'shows-indicators' => false,
    ]);
    NativeElementCollector::leaf('text', ['text' => 'Scrollable']);
    NativeElementCollector::close();

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['type'])->toBe('refreshable');
    expect($tree['props']['shows_indicators'])->toBeFalse();
    expect($tree['children'])->toHaveCount(1);
});

it('applies node-level onPress and onLongPress', function () {
    NativeElementCollector::open('column', [
        '_press' => 'tapColumn',
        '_longPress' => 'longPressColumn',
    ]);
    NativeElementCollector::close();

    $registry = new CallbackRegistry;
    $tree = NativeElementCollector::collect()->toArray($registry);

    expect($tree['on_press'])->toBeInt();
    expect($tree['on_long_press'])->toBeInt();
    expect($registry->resolve($tree['on_press']))->toBe(['method' => 'tapColumn', 'args' => []]);
    expect($registry->resolve($tree['on_long_press']))->toBe(['method' => 'longPressColumn', 'args' => []]);
});

it('throws when collecting without any elements', function () {
    NativeElementCollector::collect();
})->throws(RuntimeException::class, 'No root element was built');

it('throws on unknown element type', function () {
    NativeElementCollector::leaf('unknown_widget', []);
})->throws(RuntimeException::class, 'Unknown native element type: unknown_widget');

it('resets state between collections', function () {
    NativeElementCollector::leaf('spacer', []);
    NativeElementCollector::collect();

    NativeElementCollector::leaf('divider', []);
    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree['type'])->toBe('divider');
});

// ── Programmatic Element::class() parity ────────────

it('applies dark companion props from programmatic class()', function () {
    // The collector splits the parser's `dark` sub-array into `dark_*`
    // props for blade elements; Element::class() must do the same so
    // PHP-built trees (Element-returning render()) keep dark styling.
    $el = Column::make()
        ->class('bg-[#FFFFFF] dark:bg-[#050714]');
    $el->addChild(Text::make('hi')
        ->class('text-[#272D48] dark:text-[#FFFFFF]'));

    $tree = $el->toArray(new CallbackRegistry);

    expect($tree['style']['bg_color'] ?? $tree['props']['bg_color'] ?? null)->not->toBeNull();
    expect($tree['props']['dark_bg_color'])->toBe('#050714');
    expect($tree['children'][0]['props']['dark_color'])->toBe('#FFFFFF');
});

it('wires glow-* utilities into props without touching elevation', function () {
    $el = Column::make()->class('glow-emerald shadow-md');

    $tree = $el->toArray(new CallbackRegistry);

    expect($tree['props']['glow_color'])->toBe('#10B981');
    expect($tree['props']['glow_radius'])->toBe(16.0);
    expect($tree['props']['glow_opacity'])->toBe(0.55);
    expect($tree['style']['elevation'])->toBe(6.0);
});

it('wires EDGE glowColor attrs into the props bag with defaults', function () {
    $el = Column::make();
    NativeElementCollector::applyStyle($el, ['glowColor' => '#6366F1']);

    $tree = $el->toArray(new CallbackRegistry);

    expect($tree['props']['glow_color'])->toBe('#6366F1');
    expect($tree['props']['glow_radius'])->toBe(16.0);
    expect($tree['props']['glow_opacity'])->toBe(0.55);
});

it('wires blur-* utilities into the props bag without touching elevation', function () {
    $el = Column::make()->class('blur-3xl shadow-md');

    $tree = $el->toArray(new CallbackRegistry);

    expect($tree['props']['blur'])->toBe(64.0);
    expect($tree['style']['elevation'])->toBe(6.0);
});

it('wires EDGE blur attr and Element::blur into the props bag', function () {
    $el = Column::make();
    NativeElementCollector::applyStyle($el, ['blur' => 100.0]);

    $tree = $el->toArray(new CallbackRegistry);
    expect($tree['props']['blur'])->toBe(100.0);

    $el2 = Column::make()->blur(48.0);
    $tree2 = $el2->toArray(new CallbackRegistry);
    expect($tree2['props']['blur'])->toBe(48.0);
});

// ── Callback attribute wiring ────────────

it('wires _navigated to onNavigated when the element supports it', function () {
    $element = new class extends Element
    {
        public ?string $navigatedMethod = null;

        public function getType(): string
        {
            return 'webview';
        }

        public function onNavigated(string $method): static
        {
            $this->navigatedMethod = $method;

            return $this;
        }
    };

    $apply = new ReflectionMethod(NativeElementCollector::class, 'applyCallbacks');
    $apply->invoke(null, $element, ['_navigated' => 'urlChanged']);

    expect($element->navigatedMethod)->toBe('urlChanged');
});

it('ignores _navigated on elements without an onNavigated method', function () {
    $element = new class extends Element
    {
        protected string $type = 'column';
    };

    $apply = new ReflectionMethod(NativeElementCollector::class, 'applyCallbacks');
    $apply->invoke(null, $element, ['_navigated' => 'urlChanged']);

    expect($element->toArray(new CallbackRegistry))->not->toHaveKey('on_navigated');
});

it('wires _selectionChange to onSelectionChange when the element supports it', function () {
    $element = new class extends Element
    {
        public ?string $selectionMethod = null;

        public function getType(): string
        {
            return 'text_input';
        }

        public function onSelectionChange(string $method): static
        {
            $this->selectionMethod = $method;

            return $this;
        }
    };

    $apply = new ReflectionMethod(NativeElementCollector::class, 'applyCallbacks');
    $apply->invoke(null, $element, ['_selectionChange' => 'caretMoved']);

    expect($element->selectionMethod)->toBe('caretMoved');
});

it('ignores _selectionChange on elements without an onSelectionChange method', function () {
    $element = new class extends Element
    {
        protected string $type = 'column';
    };

    $apply = new ReflectionMethod(NativeElementCollector::class, 'applyCallbacks');
    $apply->invoke(null, $element, ['_selectionChange' => 'caretMoved']);

    expect($element->toArray(new CallbackRegistry))->not->toHaveKey('on_selection_change');
});

it('wires registered custom events to onLink and onScan', function () {
    NativeTagPrecompiler::registerElementEvents(['link', 'scan']);

    $element = new CustomEventElement;
    $apply = new ReflectionMethod(NativeElementCollector::class, 'applyCallbacks');
    $apply->invoke(null, $element, ['_link' => 'open', '_scan' => 'onScan']);

    expect($element->linkMethod)->toBe('open')
        ->and($element->scanMethod)->toBe('onScan');

    $props = $element->toArray(new CallbackRegistry)['props'];

    expect($props)->toHaveKey('on_link')
        ->and($props)->toHaveKey('on_scan');
});

it('does not wire class-declared events that were never registered globally', function () {
    NativeTagPrecompiler::resetElementEvents();

    $element = new CustomEventElement;
    $apply = new ReflectionMethod(NativeElementCollector::class, 'applyCallbacks');
    $apply->invoke(null, $element, ['_link' => 'open']);

    expect($element->linkMethod)->toBeNull();
});

it('ignores a custom event attr when the element has no matching onX method', function () {
    NativeTagPrecompiler::registerElementEvents(['link']);

    $element = new class extends Element
    {
        protected string $type = 'column';
    };

    $apply = new ReflectionMethod(NativeElementCollector::class, 'applyCallbacks');
    $apply->invoke(null, $element, ['_link' => 'open']);

    expect($element->toArray(new CallbackRegistry)['props'] ?? [])->not->toHaveKey('on_link');
});

it('strips compiled _event- bindings from plain elements', function () {
    NativeElementCollector::leaf('spacer', ['_event-link' => 'open']);

    $tree = NativeElementCollector::collect()->toArray(new CallbackRegistry);

    expect($tree)->not->toHaveKey('_event-link');
    $props = $tree['props'] ?? [];
    expect($props)->not->toHaveKey('_event-link');
});

it('registers Element::elementEvents names with the precompiler', function () {
    NativeTagPrecompiler::resetElementEvents();
    ElementRegistry::swap('custom_widget', CustomEventElement::class);

    expect(NativeTagPrecompiler::customElementEvents())->toContain('link')
        ->and(NativeTagPrecompiler::customElementEvents())->toContain('scan');
});

it('wires a hyphenated custom event to a studly onX method', function () {
    NativeTagPrecompiler::registerElementEvents(['link-tapped']);

    $element = new class extends Element
    {
        protected string $type = 'custom_widget';

        public ?string $tappedMethod = null;

        public function onLinkTapped(string $method): static
        {
            $this->tappedMethod = $method;

            return $this;
        }
    };

    $apply = new ReflectionMethod(NativeElementCollector::class, 'applyCallbacks');
    $apply->invoke(null, $element, ['_link-tapped' => 'open']);

    expect($element->tappedMethod)->toBe('open');
});

it('matches reference FNV-1a 32-bit vectors in Element::fnv1a32', function () {
    $reference = static function (string $s): int {
        $hash = 0x811C9DC5;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $hash ^= ord($s[$i]);
            $hash = ($hash * 0x01000193) & 0xFFFFFFFF;
        }

        return $hash === 0 ? 1 : $hash;
    };

    foreach (['', 'a', 'foobar', 'root/list/row-42/title', "a\x00b\xff", 'नमस्ते'] as $input) {
        expect(Element::fnv1a32($input))->toBe($reference($input));
    }

    // Standard FNV-1a 32-bit test vectors
    expect(Element::fnv1a32(''))->toBe(0x811C9DC5)
        ->and(Element::fnv1a32('foobar'))->toBe(0xBF9CF968);
});

it('keeps whitespace, entity, and tag normalization identical across textLeaf and textOpen paths', function () {
    ElementRegistry::swap('text', Text::class);

    NativeElementCollector::reset();
    NativeElementCollector::textLeaf(['class' => 'text-base', 'text' => "  hello\f\vworld   again\t\n"]);
    $leafTree = NativeElementCollector::collect()->toArray(new CallbackRegistry);
    expect($leafTree['props']['text'])->toBe('hello world again');

    NativeElementCollector::reset();
    NativeElementCollector::textOpen(['class' => 'text-base']);
    echo '  <b>bold</b> &amp; &#60;tag&#62;  ';
    NativeElementCollector::textClose();
    $slotTree = NativeElementCollector::collect()->toArray(new CallbackRegistry);
    expect($slotTree['props']['text'])->toBe('bold & <tag>');

    NativeElementCollector::reset();
    NativeElementCollector::textOpen(['class' => 'text-base']);
    echo 'Prefix ';
    NativeElementCollector::textLeaf(['class' => 'font-bold', 'text' => ' middle ']);
    echo ' suffix';
    NativeElementCollector::textClose();
    $nestedTree = NativeElementCollector::collect()->toArray(new CallbackRegistry);
    expect(array_map(fn (array $c) => $c['props']['text'], $nestedTree['children']))
        ->toBe(['Prefix ', ' middle ', ' suffix']);
});

it('keeps camelCase precedence over kebab-case in Text::applyAttributes', function () {
    $text = Text::make();
    $text->applyAttributes([
        'font-size' => 12,
        'fontSize' => 20,
        'max-lines' => 3,
        'letter-spacing' => 1.5,
    ]);

    $props = $text->toArray(new CallbackRegistry)['props'];

    expect($props['font_size'])->toBe(20.0)
        ->and($props['max_lines'])->toBe(3)
        ->and($props['letter_spacing'])->toBe(1.5);
});
