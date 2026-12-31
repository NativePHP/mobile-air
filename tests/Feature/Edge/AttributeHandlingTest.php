<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\NativeElementCollector;
use Native\Mobile\Edge\NativeTagPrecompiler;

/**
 * How Blade attributes reach the wire: kebab-case spellings of the shared
 * camelCase attributes, flex-basis, the generic props `Element::class()`
 * applies, and what the opt-in streaming path sends.
 */
beforeEach(function () {
    NativeElementCollector::reset();
    NativeTagPrecompiler::setActive(true);

    $this->viewPath = __DIR__.'/views';
    if (! is_dir($this->viewPath)) {
        mkdir($this->viewPath, 0755, true);
    }
    app('view')->addLocation($this->viewPath);

    $this->render = function (string $blade): array {
        $name = 'attr-handling-'.md5($blade);
        file_put_contents($this->viewPath."/{$name}.blade.php", $blade);

        NativeElementCollector::reset();
        view($name)->render();

        return NativeElementCollector::collect()->toArray(new CallbackRegistry);
    };
});

afterEach(function () {
    NativeTagPrecompiler::setActive(false);
    foreach (glob($this->viewPath.'/attr-handling-*.blade.php') as $file) {
        unlink($file);
    }
});

it('accepts kebab-case spellings of the shared layout attributes', function () {
    $tree = ($this->render)(
        '<native:column fill-width min-height="40" :flex-grow="1" :flex-shrink="0" align-items="center" justify-content="space-between" safe-area>'
        .'<native:spacer /></native:column>'
    );

    expect($tree['layout'])
        ->toMatchArray([
            'width' => 'fill',
            'min_height' => 40.0,
            'flex_grow' => 1.0,
            'flex_shrink' => 0.0,
            'align_items' => 1,
            'safe_area' => 1,
        ])
        ->toHaveKey('justify_content');
});

it('accepts kebab-case spellings of the shared style attributes', function () {
    $tree = ($this->render)(
        '<native:column :border-radius="12" :border-width="2" border-color="#FF0000"><native:spacer /></native:column>'
    );

    expect($tree['style'])->toMatchArray([
        'border_radius' => 12.0,
        'border_width' => 2.0,
        'border_color' => '#FF0000',
    ]);
});

it('lets the camelCase spelling win when both are written', function () {
    $tree = ($this->render)('<native:column min-width="10" minWidth="20"><native:spacer /></native:column>');

    expect($tree['layout']['min_width'])->toBe(20.0);
});

it('lets an explicit kebab attribute beat a class', function () {
    $tree = ($this->render)('<native:column class="items-start" align-items="center"><native:spacer /></native:column>');

    expect($tree['layout']['align_items'])->toBe(1);
});

it('reads tint-color on an image', function () {
    $tree = ($this->render)('<native:column><native:image src="https://example.com/a.png" tint-color="#7C3AED" /></native:column>');

    expect($tree['children'][0]['props']['tint_color'])->toBe('#7C3AED');
});

it('lets an explicit font-size beat a text class', function () {
    $tree = ($this->render)('<native:column><native:text class="text-lg" font-size="30">Hi</native:text></native:column>');

    expect((float) $tree['children'][0]['props']['font_size'])->toBe(30.0);
});

it('sends flex-basis on the default render path', function () {
    $tree = ($this->render)(
        '<native:row><native:column class="flex-1"><native:spacer /></native:column>'
        .'<native:column :flex-basis="120"><native:spacer /></native:column></native:row>'
    );

    expect($tree['children'][0]['layout']['flex_basis'])->toBe(0.0)
        ->and($tree['children'][1]['layout']['flex_basis'])->toBe(120.0);
});

it('applies prop-bag classes through Element::class()', function () {
    $props = Column::make()
        ->class('rounded-t-xl border-dashed border-2 border-red-500 bg-gradient-to-b from-red-500 to-blue-500')
        ->toArray(new CallbackRegistry)['props'];

    expect($props)
        ->toHaveKey('radius_tl')
        ->toHaveKey('border_style')
        ->toHaveKey('gradient_stops');
});

describe('streaming path', function () {
    beforeEach(function () {
        require_once __DIR__.'/../../Support/streaming-writer.php';
        $GLOBALS['nphp_stream'] = [];
        NativeElementCollector::setCallbacks(new CallbackRegistry);
    });

    it('streams the same haptic name for a pressable', function () {
        NativeElementCollector::openStreaming('pressable', ['haptic' => 'press']);
        NativeElementCollector::closeStreaming();

        expect($GLOBALS['nphp_stream'][0][4]['haptic'])->toBe('press');
    });

    it('sends scroll view props and accessibility on builtins', function () {
        NativeElementCollector::openStreaming('scroll_view', [
            'axis' => 'horizontal',
            'shows-indicators' => false,
            'auto-scroll-to' => 3,
            'scroll-anchor' => 'bottom',
            'a11y-label' => 'Photos',
        ]);
        NativeElementCollector::closeStreaming();

        [, $type, $layout, , $props] = $GLOBALS['nphp_stream'][0];

        expect($type)->toBe('scroll_view')
            ->and($layout['flex_direction'])->toBe(1)
            ->and($props)->toMatchArray([
                'axis' => 'horizontal',
                'shows_indicators' => false,
                'auto_scroll_to' => 3,
                'scroll_anchor' => 'bottom',
                'a11y_label' => 'Photos',
            ]);
    });

    it('sends animation props on registered elements', function () {
        NativeElementCollector::leafStreaming('rect', ['rotate' => 45, 'a11y-label' => 'Marker']);

        $props = $GLOBALS['nphp_stream'][0][4];

        expect($props)->toHaveKey('rotate')
            ->and($props['a11y_label'])->toBe('Marker');
    });

    it('accepts kebab-case attributes', function () {
        NativeElementCollector::leafStreaming('column', ['fill-width' => true, 'align-items' => 'center']);

        $layout = $GLOBALS['nphp_stream'][0][2];

        expect($layout)->toMatchArray(['width' => 'fill', 'align_items' => 1]);
    });
});
