<?php

// No PHP test can run an Activity, so this guards the Kotlin source itself.
it('sets up edge-to-edge without the window APIs Android 15 deprecates', function () {
    $source = file_get_contents(dirname(__DIR__, 2).'/resources/androidstudio/app/src/main/java/com/nativephp/mobile/ui/MainActivity.kt');

    expect($source)
        ->toContain('enableEdgeToEdge(statusBarStyle = barStyle, navigationBarStyle = barStyle)')
        ->not->toContain('window.statusBarColor')
        ->not->toContain('window.navigationBarColor')
        ->not->toContain('setDecorFitsSystemWindows');
});
