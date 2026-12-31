<?php

/**
 * SwiftUI ignores a hidden nav bar on a level pushed while the search field of
 * the level below is active. That only shows on a device, so this reads the
 * Swift source.
 */
it('hides the nav bar on the navigation controller too', function () {
    $source = file_get_contents(dirname(__DIR__, 3).'/resources/xcode/NativePHP/NativeRender/NativeRootTabsRenderer.swift');

    preg_match('/struct HideNavBarModifier: ViewModifier \{(.*?)\n\}/s', $source, $modifier);

    expect($modifier[1] ?? null)
        ->toContain('.toolbar(.hidden, for: .navigationBar)')
        ->toContain('.background(NavBarHider()')
        ->and($source)->toContain('navigation.setNavigationBarHidden(true, animated: false)');
});
