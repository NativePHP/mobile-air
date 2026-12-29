---
name: nativephp-plugin-development
description: "Builds NativePHP Mobile plugins: native features in Swift and Kotlin behind PHP facades (bridge functions), events dispatched from native code, nativephp.json manifests (permissions, dependencies, secrets, hooks, assets), custom EDGE elements with SwiftUI and Compose renderers, and publishing to the plugin marketplace. Activate when creating or changing a plugin, or when an app needs a native capability no existing plugin provides."
---

# NativePHP plugin development

A plugin is a Composer package (`"type": "nativephp-plugin"`) with PHP code, Swift and Kotlin code, and a
`nativephp.json` manifest. Check the marketplace (`https://nativephp.com/plugins`, or the `search_plugins` MCP tool)
before building one.

Docs: `plugins/creating-plugins`, `plugins/bridge-functions`, `plugins/events`, `plugins/ui-components`,
`plugins/lifecycle-hooks`, `plugins/permissions-dependencies`, `plugins/advanced-configuration`,
`plugins/validation-testing`, `plugins/best-practices` (append `.md` to `https://nativephp.com/docs/mobile/4/<path>`,
or use `get_page` with `mobile/4/<path>`).

## Commands

- `php artisan native:plugin:create` scaffolds a plugin. Pick "UI Component plugin" for a new element type.
  `--with-boost` also writes Boost guidelines.
- `php artisan native:plugin:register vendor/name` adds it to the app's `NativeServiceProvider`;
  `native:plugin:list` shows what is registered.
- `php artisan native:plugin:validate` checks the manifest, bridge classes, hooks and assets. Run it before a build.
- `php artisan native:plugin:make-hook` creates a lifecycle hook command.
- `php artisan native:plugin:boost` writes `resources/boost/guidelines/core.blade.php` for the plugin's users.

During development, add the plugin to the app as a Composer path repository. PHP changes apply at once; native code
needs `php artisan native:run`.

## Bridge functions (PHP → native)

Declare each function in `nativephp.json`:

```json
{
    "bridge_functions": [
        {
            "name": "MyPlugin.DoSomething",
            "ios": "MyPluginFunctions.DoSomething",
            "android": "com.myvendor.plugins.myplugin.MyPluginFunctions.DoSomething",
            "description": "Does something useful"
        }
    ]
}
```

Swift, in `resources/ios/Sources/`:

```swift
enum MyPluginFunctions {
    class DoSomething: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let option = parameters["option"] as? String ?? ""
            return BridgeResponse.success(data: ["result": option])
            // on failure: BridgeResponse.error(code: "MY_ERROR", message: "…")
        }
    }
}
```

Kotlin, in `resources/android/src/`. The `package` line is required: the build places the file by it, and a
vendor-namespaced package keeps plugins apart. The generated registry constructs each class with the activity, so the
constructor must take it (set `"android_params": ["context"]` on the manifest entry to receive a `Context` instead).

```kotlin
package com.myvendor.plugins.myplugin

import androidx.fragment.app.FragmentActivity
import com.nativephp.mobile.bridge.BridgeFunction
import com.nativephp.mobile.bridge.BridgeResponse

object MyPluginFunctions {
    class DoSomething(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            val option = parameters["option"] as? String ?: ""
            return BridgeResponse.success(mapOf("result" to option))
            // on failure: BridgeResponse.error("MY_ERROR", "…")
        }
    }
}
```

PHP facade method. `nativephp_call()` returns the JSON of the map native code returned (success data is not wrapped
in a `data` key); an error carries `status: "error"`, `code` and `message`:

```php
public function doSomething(array $options = []): ?array
{
    $result = nativephp_call('MyPlugin.DoSomething', json_encode($options));
    $decoded = $result ? json_decode($result, true) : null;

    if (! is_array($decoded) || ($decoded['status'] ?? null) === 'error') {
        return null;
    }

    return $decoded;
}
```

Off device, core defines `nativephp_call()` too, so tests go through `Native::test()` with `FakeBridge`.

## Events (native → PHP)

List event classes in the manifest's `events` array. They are plain classes with public constructor properties;
no broadcasting setup is needed.

- Swift: `LaravelBridge.shared.send?("Vendor\\MyPlugin\\Events\\Done", payload)` on the main thread.
- Kotlin: `NativeActionCoordinator.dispatchEvent(activity, "Vendor\\MyPlugin\\Events\\Done", payload.toString())`
  posted to the main looper; it must run on the main thread.

Apps handle them in a screen with `#[On(Done::class)]` (`Native\Mobile\Attributes\On`); parameters bind by name to the
event's properties. `#[OnNative]` is only for legacy Livewire screens. Test your plugin from a `NativeComponent`
first: that is how v4 apps use it.

## Manifest

| Field | Purpose |
|---|---|
| `namespace` | Plugin identifier for code generation |
| `bridge_functions` | PHP-callable native functions (above) |
| `events` | Event classes native code dispatches |
| `components` | New EDGE element types (below) |
| `assets` | Files copied into the native projects |
| `hooks` | `pre_compile`, `post_compile`, `copy_assets`, `post_build` → artisan command names |
| `secrets` | Required env vars, each with a `description` |
| `android.permissions`, `android.dependencies`, `android.repositories` | Manifest permissions, Gradle dependencies and repositories |
| `android.activities`, `services`, `receivers`, `providers`, `features`, `meta_data` | AndroidManifest entries |
| `android.init_function`, `android.min_version` | Native code run at app start; minimum SDK |
| `ios.info_plist`, `ios.entitlements`, `ios.capabilities`, `ios.background_modes` | Info.plist usage strings and capabilities |
| `ios.dependencies` | Swift packages or CocoaPods |
| `ios.init_function`, `ios.min_version` | Native code run at app start; minimum iOS |

Package name and description come from `composer.json`; don't repeat them in the manifest. Every `info_plist` usage
string must say why the app needs the permission. The docs list each field's exact shape.

## A new EDGE element (UI component plugin)

Reach for a nested component first if existing elements can build the thing. A UI plugin is for something EDGE can't
draw (a map, a signature pad, a vendor SDK view). Declare it in `components`:

```json
{
    "type": "my_widget",
    "element": "MyVendor\\MyWidget\\Elements\\MyWidget",
    "blade": "MyVendor\\MyWidget\\Components\\MyWidget",
    "android_renderer": "com.myvendor.plugins.mywidget.ui.MyWidgetRenderer",
    "ios_renderer": "MyWidgetRenderer",
    "self_closing": true,
    "element_events": ["scan"]
}
```

- `type` is the snake_case form of the tag apps write (`my_widget` → `<native:my-widget>`). Core types always win, so
  vendor-prefix the name.
- The Element extends `Native\Mobile\Edge\Element` and sets `protected string $type = 'my_widget'`. By convention it
  keeps its props in its own `protected array $componentProps = []`, reads Blade attributes in `applyAttributes(array $attrs)` (an attribute it
  doesn't read is dropped), and returns props from `resolveProps(CallbackRegistry $registry)`, passing every handler
  method name through `$registry->register()`.
- `element_events` (or a static `elementEvents()`) declares extra `@name` handlers such as `@scan`, with a matching
  `onScan(string $method)` setter. Names are global, so they shadow a child component's `emit()` of the same name.
- Tailwind classes on the tag are parsed for you; the renderer applies the modifier it is given.
- An element shown over the whole window while `visible` is true (a sheet, a modal) should return `true` from
  `public static function closesOnNavigation(): bool` (4.8+), so navigating away closes it.
- The Blade component class's `protected bool $isSelfClosing` must match the manifest's `self_closing`: a container
  marked self-closing swallows its children, and a leaf that isn't waits for a closing tag that never comes.

## Compatibility

- A plugin of bridge functions only can require `"nativephp/mobile": "^3.0|^4.0"`. A UI component plugin needs
  `^4.0` (`^4.6` for `element_events`, `^4.8` for `closesOnNavigation()`), and so does guidance that uses `#[On]`.
- Never depend on `nativephp/mobile-device`, `-dialog`, `-file` or `-system`. They are core in v4 and conflict with it;
  use `Native\Mobile\Facades\{Device, Dialog, File, System}`.
- Legacy web-view apps call bridge functions from JavaScript through `POST /_native/api/call` with
  `{"method": "MyPlugin.DoSomething", "params": {...}}`. Ship a small JS wrapper if you support them.

## Security

- Any registered bridge function can be called from web-view JavaScript through `/_native/api/call`. Treat its
  parameters as untrusted input: validate them, and never pass them to a shell, file path or SQL unchecked.
- Never `unserialize()` data that crossed a boundary a web view can reach (a bridge payload, cache entry, temp file
  or event payload) until the plugin has proven it wrote it. Sign (HMAC) or encrypt it with the app key
  (`app('encrypter')->getKey()`) on write, bind a purpose string and any id into the signature, verify with
  `hash_equals` or decrypt before unserializing, and drop anything that doesn't match. Prefer JSON.
- Test that a tampered or forged value is dropped without being unserialized.

## Before publishing

- README: installation (including `native:plugin:register`), PHP usage from a `NativeComponent`, every method, event,
  permission and env var.
- `native:plugin:validate` passes with no errors.
- Marketplace approval also needs a LICENSE file, at least one GitHub release or tag, a support email or URL,
  `ios.min_version` and `android.min_version` in the manifest, and a JS library in `resources/js/` with a function for
  every bridge function. See `plugins/best-practices` for the full list.
- Tested on physical iOS and Android devices (simulators lack cameras, biometrics and sensors).
- Boost guidelines included (`native:plugin:boost`).
