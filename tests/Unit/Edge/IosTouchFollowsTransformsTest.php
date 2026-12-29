<?php

/**
 * SwiftUI moves what an `.offset`, `.scaleEffect` or rotation draws, not where
 * it was laid out. A tap area attached outside them is left behind when the
 * node moves, so these read the Swift source and fail when touch and transforms
 * trade places.
 */
function iosRendererSource(string $file): string
{
    return file_get_contents(dirname(__DIR__, 3)."/resources/xcode/NativePHP/NativeRender/{$file}");
}

it('puts taps inside the transforms and outside the opacity', function () {
    $source = iosRendererSource('NodeAnimationModifier.swift');

    $touch = strpos($source, '.modifier(touch)');

    expect($touch)->not->toBeFalse()
        ->and(strpos($source, '.opacity(applyOpacity'))->toBeLessThan($touch);

    foreach (['.modifier(NodeTurnEffect(', '.offset('] as $transform) {
        expect(strpos($source, $transform, $touch))->not->toBeFalse("{$transform} has to come after the taps")
            ->and(strpos($source, $transform))->toBeGreaterThan($touch);
    }
});

it('has no conditional layers in what a moving node rebuilds every frame', function () {
    // SwiftUI rebuilds its list of views for one each time, which halved the
    // frame rate of a screen with 300 moving nodes.
    expect(iosRendererSource('NodeAnimationModifier.swift'))->not->toContain('.nodeModifier(if:');
});

it('gives every node its taps once', function () {
    $source = iosRendererSource('SwiftUINodeRenderer.swift');

    // With transforms the animation modifier attaches them, otherwise the node does.
    expect($source)
        ->toContain('touch: NodeTouchModifier(node: node, decorations: decorations)')
        ->toContain('!decorations.contains(.animation) && !decorations.isDisjoint(with: .touch)');

    foreach (['NodeGestureModifier(', 'NodePressFeedbackModifier(', 'NodeAccessibilityModifier('] as $modifier) {
        expect(substr_count($source, '$0.modifier('.$modifier))->toBe(1);
    }
});
