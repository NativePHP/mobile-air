<?php

use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\Elements\BottomNavItem;
use Native\Mobile\Edge\Layouts\Builders\Tab;

function androidNativeRenderSource(string $file): string
{
    return file_get_contents(dirname(__DIR__, 3).'/resources/androidstudio/app/src/main/java/com/nativephp/mobile/ui/nativerender/'.$file);
}

it('sends a builder badge color on the tab item', function () {
    $props = Tab::link('Home', '/')->badge('3', '#4F46E5')->toElement()->toArray(new CallbackRegistry)['props'];

    expect($props)->toMatchArray(['badge' => '3', 'badge_color' => '#4F46E5']);
});

it('sends an inline badge-color on the tab item', function () {
    $item = BottomNavItem::make();
    $item->applyAttributes(['id' => 'home', 'label' => 'Home', 'badge' => '3', 'badge-color' => 'lime']);

    expect($item->toArray(new CallbackRegistry)['props'])->toMatchArray(['badge' => '3', 'badge_color' => 'lime']);
});

it('tints the Android bottom nav badge with badge_color', function () {
    expect(androidNativeRenderSource('NativeRootTabsRenderer.kt'))
        ->toContain('val badgeColor = parseBadgeColor(tab.props.getString("badge_color", ""))')
        ->toContain('containerColor = badgeColor ?: BadgeDefaults.containerColor,');
});

it('reads hex and CSS badge colors on Android after the named ones', function () {
    expect(androidNativeRenderSource('NativeNavRenderers.kt'))
        ->toContain('internal fun parseBadgeColor(colorString: String): androidx.compose.ui.graphics.Color?')
        ->toContain('"lime" -> androidx.compose.ui.graphics.Color(0xFF84CC16)')
        ->toContain('else -> ColorParser.parse(colorString, 0).takeIf { it != 0 }?.let(::argbToComposeColor)');
});
