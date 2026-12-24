<?php

// GetStaticMethodID only finds companion methods marked @JvmStatic, and a miss is just a logcat line.
it('marks every NativeElementBridge method JNI looks up statically as @JvmStatic', function (string $method) {
    $kotlin = file_get_contents(dirname(__DIR__, 3).'/resources/androidstudio/app/src/main/java/com/nativephp/mobile/ui/nativerender/NativeElementBridge.kt');

    expect(preg_match("/\\bfun\\s+{$method}\\s*\\(/", $kotlin))
        ->toBe(1, "fun {$method}() not found in NativeElementBridge.kt")
        ->and(preg_match("/@JvmStatic\\s+(?:@\\w+\\s+)*fun\\s+{$method}\\s*\\(/", $kotlin))
        ->toBe(1, "{$method}() needs @JvmStatic: bridge_jni.cpp looks it up with GetStaticMethodID");
})->with(function () {
    $cpp = file_get_contents(dirname(__DIR__, 3).'/resources/androidstudio/app/src/main/cpp/bridge_jni.cpp');

    preg_match_all('/GetStaticMethodID\(\s*g_elementBridgeClass\s*,\s*"(\w+)"/', $cpp, $matches);

    foreach (array_unique($matches[1]) as $method) {
        yield $method => [$method];
    }
});
