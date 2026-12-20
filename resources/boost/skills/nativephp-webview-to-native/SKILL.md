---
name: nativephp-webview-to-native
description: "Converts legacy NativePHP web-view screens (Livewire, Inertia, Blade-over-WebView) into fully native SuperNative screens (NativeComponent + EDGE elements). Activate when a NativePHP app contains web routes, Livewire components, or Inertia pages rendering in the web view, when the user asks to migrate/modernize/go native, or when NATIVEPHP_START_URL points at a web route."
---

# Convert Web-View Screens to Native UI

NativePHP Mobile v4 renders fully native UI (SwiftUI/Compose) from PHP. Web-view screens are legacy. This skill
converts them — incrementally, one screen at a time — into `NativeComponent` classes rendering EDGE elements.

Always activate the `nativephp-mobile` and `nativephp-mobile-ui` skills alongside this one, and read the v4 docs
before converting each screen, especially `the-basics/routing`, `the-basics/layouts`, `digging-deeper/data-binding`
and the page for every EDGE element you use (`get_page` / `get_edge_component` with the docs MCP tools, or add `.md`
to `https://nativephp.com/docs/mobile/4/<path>`).

## Strategy: Incremental, Screen by Screen

The web view remains available during migration, so you never need a big-bang rewrite:

1. **Inventory** every screen: web routes (`routes/web.php`), Livewire components (`app/Livewire/`), Inertia
   pages (`resources/js/Pages/`). Note which use device APIs, forms, lists, and navigation chrome.
2. **Order the work**: start with simple, high-traffic screens (lists, detail views, settings); leave complex
   web-dependent screens (rich text editors, embedded maps/charts) for last.
3. **Convert one screen**, register it with `Route::native()`, test it, then move to the next. Native screens
   can jump to remaining web screens with `$this->exitToWeb('/legacy-route')`, and web screens can link into
   native routes — the two stacks coexist.
4. **Finish**: when all screens are native, remove `NATIVEPHP_START_URL` web entries, unused Livewire/Inertia
   scaffolding, the `nativephp-safe-area` body class, and drop `--vite` from dev workflows if no JS remains.

## Per-Screen Recipe

1. Scaffold: `php artisan native:make ScreenName` → `app/NativeComponents/ScreenName.php`.
2. Move state: public properties transfer as-is from the Livewire component (or from Inertia page props into
   properties loaded in `mount()`).
3. Register the route in `routes/mobile.php`: `Route::native('/items/{id}', ItemDetail::class)`. The package
   loads that file automatically, only in native contexts, and it wins over a route with the same URI in
   `routes/web.php`. Read params with `$this->param('id')`.
4. Convert the template using the mapping tables below. Style with Tailwind utility classes via `class="..."`
   only — never inline `style="..."`.
5. Convert chrome: nav bars, tab bars, and fabs become the composable chrome elements (`<native:top-bar>`,
   `<native:bottom-nav>`, `<native:fab>`) in the screen's Blade — they hoist onto real native chrome. When many
   screens share identical chrome, lift it into a `NativeLayout` attached via `->layout(...)` or
   `Route::nativeGroup(...)` instead (inline elements override the layout per screen). Do not add `safe-area`
   classes to screens that have chrome.
6. Replace JS device calls (`#nativephp` imports) with PHP facades + `#[On]` event listeners.
7. Write a test: `php artisan native:make-test ScreenName`, assert with `Native::test()` / `Native::visit()`.
8. Once the tests pass, build and launch it yourself as the final check:
   `php artisan native:run <ios|android> <device> --no-tty -n` on a booted simulator or running emulator. If
   none is available, give the user the command.

## Livewire → SuperNative Mapping

| Livewire | SuperNative |
|---|---|
| `class Foo extends Component` | `class Foo extends NativeComponent` |
| `Route::get()` + view / `Route::livewire()` | `Route::native('/path', Foo::class)` |
| `wire:model` (deferred) | `native:model.blur`; plain `native:model` is live, syncing every change |
| `wire:model.live` / `.blur` / `.debounce.300ms` | `native:model` / `.blur` / `.debounce.300ms` |
| `wire:click="save"` | `@press="save"` (`@tap` is the same event) |
| `wire:submit` | `@submit` on the input / `@press` on the button |
| `$this->validate()`, `@error` | `use ValidatesInput` (`Native\Mobile\Edge\Concerns`): same `rules()`, `validate()`, `validateOnly()`; bound inputs show their own error |
| `#[Url] public $tab` / `request()->query()` | `$this->query('tab')` |
| `#[Locked]` (Livewire) | `#[Locked]` (`Native\Mobile\Attributes\Locked`) |
| `wire:loading` | A `$loading` property set around the work, `loading` on the button, or `$this->async()` + a placeholder |
| `wire:init` | `#[Lazy]` + `placeholder()`, or `$this->async()` from `mount()` |
| `$this->dispatch('saved')` to a parent | `$this->emit('saved')` in a child component (or `dispatch()`, which also reaches the component itself) |
| `WithFileUploads` | The camera plugin (`Camera::getPhoto()`, `Camera::pickImages()`) and `#[On(...)]` for the result |
| Session flash messages | `Dialog::toast('Saved')` |
| `wire:poll.5s` | `#[Poll(5000)]` on a method, or `native:poll="5s"` |
| `#[Computed]` (Livewire) | `#[Computed]` (`Native\Mobile\Attributes\Computed`) |
| `#[On]` (Livewire) / `#[OnNative]` | `#[On(Event::class)]` (`Native\Mobile\Attributes\On`). `#[OnNative]` extends Livewire's attribute, so replace it before removing Livewire |
| `mount()`, `updatedFoo()` | Same names — plus `onResume()`, `onBackPressed()`, `unmount()` |
| `redirect()` / `<a href>` / `wire:navigate` | `$this->navigate()`, `$this->replace()`, `$this->back()`, or `@navigate` |
| `@if` / `@foreach` / Blade logic | Unchanged — it's still Blade |
| Alpine.js state/toggles | Component properties + `@tap`, or `SharedValue` for gesture-driven UI |

## Inertia (Vue / React) → SuperNative

| Inertia | SuperNative |
|---|---|
| `Inertia::render('Items/Show', ['item' => $item])` in a controller | A `NativeComponent` whose `mount()` (or `render()`) loads `$item` into a public property |
| Page props | Public properties; anything derived goes in `#[Computed]` methods |
| `useForm()` / `form.post()` | Public properties bound with `native:model.blur`, a handler method, `ValidatesInput` for errors |
| `router.visit()` / `<Link>` | `$this->navigate()` / `@navigate` |
| `router.reload()`, polling | `#[Poll]` or `native:poll`; pull-to-refresh with `<native:list on-refresh>` |
| Component state (`ref`, `useState`) | Public properties changed by handlers |
| Shared layout component | Chrome elements in the screen, or a `NativeLayout` |
| Vue/React components reused across pages | Nested `NativeComponent` children |
| Axios calls from the page | PHP in the handler (`Http::get()` inside `$this->async()` for slow calls) |

## HTML → EDGE Mapping

| Web | EDGE |
|---|---|
| `<div>` (vertical flow) | `<native:column>` |
| `<div class="flex">` (horizontal) | `<native:row>` |
| Positioned/overlapping layers | `<native:stack>` or `class="absolute top-[N] left-[N]"` |
| `<p>` / `<span>` / headings | `<native:text>` (nest for inline styled runs) |
| `<img>` | `<native:image src alt>` |
| `<button>` / `<a>` styled as button | `<native:button label @press>` (theme-styled) or `<native:pressable>` (full control) |
| `<input type="text">` | `<native:outlined-text-input>` / `<native:filled-text-input>` / `<native:bare-text-input>` |
| `<input type="checkbox">` | `<native:checkbox>` or `<native:toggle>` |
| `<select>` | `<native:select :options>` |
| `<input type="range">` | `<native:slider>` |
| `<ul>` of rows / tables | `<native:list>` + `<native:list-item>` (swipe actions, pull-to-refresh built in) |
| Card grids | `<native:lazy-grid :columns>` |
| Long scrollable page | `<native:scroll-view>` wrapping one column |
| Modal / dialog markup | `<native:modal>` / `<native:bottom-sheet>` (or `Dialog::alert()` for confirmations) |
| `<hr>` | `<native:divider />` |
| Emoji used as icons, icon fonts, inline SVGs | `<native:icon>` — prefer typed enums: `:ios="Ios::Gearshape" :android="Android::Settings"` (via `@use('App\Icons\Ios')` etc., generated by `native-ui:generate-icons`); never emoji |
| Web fonts (`@font-face`, Google Fonts `<link>`) | Font files in `resources/fonts/` + `font="Inter-Bold"` attribute (download with `php artisan native:font Inter`); app-wide default via the fonts `default` alias in `config/native-ui.php` |
| Nav bar / tab bar / fab markup | `<native:top-bar>` / `<native:bottom-nav>` / `<native:fab>` chrome elements in the screen (or `NavBar` / `TabBar` builders in a shared `NativeLayout`) |
| Drawer markup | `Drawer` builder in a `NativeLayout` (`HasLayoutDrawer`) |
| Repeated card/row partials | A nested child component: `<native:user-card :user="$u" key="user-{{ $u->id }}" @saved="onSaved" />` — live props, own state, `emit()` events |
| Loading spinners | `<native:activity-indicator>`, or `loading` prop on buttons, or `#[Lazy]` on the component |
| Missing native capability (map, editor, SDK) | An existing marketplace plugin, or a custom plugin (`native:plugin:create`) — plugins can ship native EDGE components; `<native:webview>` only as the very last resort, and treat anything it loads as untrusted code |

## JavaScript Device Calls → PHP

```javascript
// Before (web view)
import { camera, on, Events } from '#nativephp';
await camera.getPhoto();
on(Events.Camera.PhotoTaken, handler);
```

```php
// After (NativeComponent)
use Native\Mobile\Attributes\On;
use Native\Mobile\Events\Camera\PhotoTaken;
use Native\Mobile\Facades\Camera;

Camera::getPhoto();

#[On(PhotoTaken::class)]
public function handlePhoto(string $path): void { /* ... */ }
```

The `Camera` facade and its events ship with core, but the native side comes from the camera plugin: install and
register it first. `Camera::pickImages()` results arrive as `Native\Mobile\Events\Gallery\MediaSelected`, not
`PhotoTaken`. Listeners are removed on unmount, so there's no `Off()` bookkeeping.

## Pitfalls

- Only the supported Tailwind subset applies (see the `edge-components/layout` doc) — don't carry over arbitrary
  CSS-dependent classes; verify each class or use `prefix-[value]` arbitrary values in dp.
- Raw HTML tags render nothing natively — every element must be an EDGE component.
- `justify-between/around/evenly` need a bounded height/width on the container.
- Key dynamic lists with `:native:key="$item->id"` so inserts don't re-render every row.
- Buttons/toggles/checkboxes are theme-colored by design — for custom-styled tap targets use
  `<native:pressable>`.
- Keyboard handling: pin composers/inputs in a `<native:bottom-bar>`; never add manual keyboard padding.
- Don't convert URLs to web links — native navigation is a stack (`@navigate`, `$this->navigate()`), and
  `exitToWeb()` is the only bridge back to remaining web screens.
- When a screen depends on a native capability that doesn't exist yet (a map SDK, a rich editor, hardware
  access), check the plugin marketplace (`https://nativephp.com/plugins`) for an existing plugin, and if none
  exists recommend building a custom plugin (`php artisan native:plugin:create`) — don't leave the screen in
  the web view because of one missing capability.
- A plugin does nothing until it is registered (`php artisan native:plugin:register vendor/plugin-name`) and the app
  is rebuilt.
