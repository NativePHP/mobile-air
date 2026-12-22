---
name: nativephp-v3-to-v4-upgrade
description: "Upgrades a NativePHP Mobile v3 app to v4, and v4 apps across minor versions: PHP 8.3+, removing the mobile-device/dialog/file/system plugins, the nativephp/native-ui → nativephp/mobile-ui rename, opt-in Vite, APP_ENV=production releases (4.5), supported_locales (4.6), then converting Livewire web-view screens to native SuperNative screens. Activate when composer.json requires nativephp/mobile ^3 or nativephp/native-ui, when composer refuses to resolve nativephp/mobile v4, or when the user asks to upgrade or migrate to v4."
---

# Upgrading NativePHP Mobile to v4

Two separate jobs, in this order:

1. **Upgrade the dependencies** (below). v4 runs existing v3 web-view apps unchanged once Composer resolves, so do
   this first and get a working build.
2. **Convert screens to native UI**, one at a time. The `nativephp-webview-to-native` skill maps Livewire and Inertia
   idioms to their native equivalents; this skill adds the project-level plan.

Source of truth: `https://nativephp.com/docs/mobile/4/getting-started/upgrade-guide.md` (or `get_page` with
`mobile/4/getting-started/upgrade-guide`). Read it for the current version's notes.

## 1. Dependencies

1. **PHP 8.3+** on the machine running Composer and artisan (4.0–4.4 required 8.4; 4.5 restored 8.3).
2. **Remove the four plugins that are now core.** `nativephp/mobile` v4 conflicts with `nativephp/mobile-device`,
   `-dialog`, `-file` and `-system`, so Composer refuses to resolve while any is installed:

   ```bash
   php artisan native:plugin:uninstall --core-v4          # unregisters and removes whichever are installed
   ```

   No code changes: the `Native\Mobile\Facades\{Device, Dialog, File, System}` facades and their events are the same.
3. **The UI library was renamed.** If `composer.json` requires `nativephp/native-ui`, replace it with
   `nativephp/mobile-ui`, and change the namespace `Nativephp\NativeUi\` to `Native\Mobile\UI\` everywhere, including
   `plugins()` in `app/Providers/NativeServiceProvider.php`.
4. **Require v4 and reinstall the native projects:**

   ```bash
   composer require nativephp/mobile:^4.10 nativephp/mobile-ui -W   # -W lets Composer move other packages too
   php artisan native:plugin:register nativephp/mobile-ui
   php artisan native:plugin:list                 # mobile-ui must show as registered
   php artisan native:install both                # rewrites nativephp/ios and nativephp/android for v4
   ```

   A third-party plugin that still requires `nativephp/mobile ^3` blocks the resolve: update it to a v4 release or
   remove it first.

   `nativephp/mobile-ui` needs a recent core (it requires `^4.9` today), so don't pin `~4.0.0`.
5. **Vite is opt-in.** `native:run` and `native:watch` no longer start it. Add `--vite` where the app needs HMR, and
   drop `--no-vite` from scripts.
6. **Later minor versions**:
   - 4.5: only builds packaged with `APP_ENV=production` can go to the public stores; anything else is a testing build.
   - 4.6: translated iOS permission strings ship only for locales in the `supported_locales` config key (plus
     `app.locale`). Add the key to a `config/nativephp.php` published before 4.6.
7. **Plugin authors** widen their constraint to `"nativephp/mobile": "^3.0|^4.0"` and drop any dependency on the four
   core plugins.

Then build once (`php artisan native:run <ios|android> <device> --no-tty -n`) and check the existing app still runs
before converting anything.

## 2. Converting a Livewire app to native screens

### Plan before writing screens

- **Inventory** every routed screen: what state it loads (requests, caches, DTOs), every action, event and navigation,
  the Livewire mechanics it uses, and the tests that cover it. Note embedded components (modals, permission prompts)
  under the screens that will absorb them.
- **Design**: move the real palette and type out of the Tailwind CSS into `config/native-ui.php`
  (`php artisan vendor:publish --tag=native-ui-config`): a `theme` with `light` and `dark` values for every role,
  `fonts` aliases, and `php artisan native-ui:generate-icons` for the `App\Icons` enums.
- **Scaffold** shared chrome (`NativeLayout` classes for tabs and stacks, colours from `theme()`), then move routes into
  `routes/mobile.php` as `Route::native()` / `Route::nativeGroup()`, keeping every URI and route name, and remove them
  from `routes/web.php`. Static segments go before `{param}` siblings (`/cars/create` before `/cars/{id}`).
- Convert shared partials (cards, rows, sheets) first, as child components or `resources/views/native/partials/`
  includes, so screen conversions reuse them.

### While converting

- Keep the data layer (models, requests, services, caches) untouched; only the screen layer changes.
- Port each screen's tests to `Native::test()` / `Native::visit()` as you go. Add `ref` attributes to the elements
  tests target.
- Expect silent failures: an unsupported Tailwind class, an unknown attribute or an unsized node is dropped without an
  error. When something looks wrong, check the element's docs page and whether the class is supported
  (`Native\Mobile\Edge\TailwindParser::parse('the-class')` in `php artisan tinker` returning `[]` means it isn't, unless
  it is a platform variant for the other OS) before assuming a styling mistake.
- A native capability the web view had (HEIC conversion, a JS SDK) becomes a plugin decision, never a web-view
  fallback.
- Livewire packages: remove `VoltServiceProvider` and other Livewire providers from `bootstrap/providers.php` before
  `composer remove livewire/...`; `composer remove` runs `package:discover`, which boots the app and fails on the
  missing classes.

### Traps that still render wrong without an error

- An empty `<native:column>` has no size of its own, so with no `w-*`/`h-*` (or a parent that stretches it) it
  collapses and its background never shows. Size it, or use `<native:rect />` for a solid fill or scrim.
- Inside `<native:stack>`, absolute children keep their own size: `absolute inset-0` does not stretch them. Use
  `absolute top-0 left-0 w-full h-full`. (In a column or row, opposing insets do stretch.)
- Aspect ratio belongs on the container: give the stack `aspect-[3/4]` and the image `w-full h-full`, or a remote
  image's small natural size collapses the stack.
- `leading-*` is spacing between lines: no effect on single-line text, and iOS can't tighten below the font's natural
  line height.
- Fonts: the web view loaded them from a CDN; a native app bundles them. `php artisan native:font Inter` downloads a
  Google Font into `resources/fonts/` (pick styles interactively; non-interactive runs fetch Regular), and fonts appear
  only after a rebuild. A `font-*` weight class changes the weight of a Regular or family font; an alias that names a
  specific face (`Inter-Bold`) draws that face as-is.
- `scale-*` classes aren't supported.

### Cutover

1. Run the whole native test suite and the untouched data-layer suites; grep native views for hex colours,
   `wire:` / `flux:` syntax and classes the parser drops.
2. Only when green, delete `app/Livewire`, `resources/views/livewire`, Flux views and the old Livewire tests, and
   rewrite smoke tests (`assertSeeLivewire` → `Native::visit('/')->assertScreen(Home::class)`).
3. `composer dump-autoload`, the full suite, `php artisan native:validate`.
4. Rebuild on a simulator or emulator. Plugin registration, plugin native code and bundled fonts only take effect in
   a build.
