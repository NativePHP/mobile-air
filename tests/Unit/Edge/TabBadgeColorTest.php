<?php

function androidNativeRenderSource(string $file): string
{
    return file_get_contents(dirname(__DIR__, 3).'/resources/androidstudio/app/src/main/java/com/nativephp/mobile/ui/nativerender/'.$file);
}

it('reads hex and CSS badge colors on Android after the named ones', function () {
    expect(androidNativeRenderSource('NativeNavRenderers.kt'))
        ->toContain('internal fun parseBadgeColor(colorString: String): androidx.compose.ui.graphics.Color?')
        ->toContain('"lime" -> androidx.compose.ui.graphics.Color(0xFF84CC16)')
        ->toContain('else -> ColorParser.parse(colorString, 0).takeIf { it != 0 }?.let(::argbToComposeColor)');
});
