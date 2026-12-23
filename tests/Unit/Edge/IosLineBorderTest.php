<?php

/**
 * `border-*` on a `<native:line>` is its stroke, which the line's renderer
 * draws. The border every other node gets put a box around the line as well.
 */
it('leaves the border of an iOS line to its renderer', function () {
    $source = fn (string $file): string => file_get_contents(
        dirname(__DIR__, 3)."/resources/xcode/NativePHP/NativeRender/{$file}"
    );

    expect($source('NodeStyleModifier.swift'))
        ->toContain('static let borderHandledByRenderer: Set<String> = ["line"]');

    expect($source('SwiftUINodeRenderer.swift'))
        ->toMatch('/!NodeStyleModifier\.borderHandledByRenderer\.contains\(node\.type\) \{\s*insert\(\.border\)/')
        ->and(substr_count($source('SwiftUINodeRenderer.swift'), 'insert(.border)'))->toBe(1);
});
