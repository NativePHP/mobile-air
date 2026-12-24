---
name: nativephp-mobile
description: "Builds fully native iOS and Android apps with PHP and Laravel (NativePHP Mobile v4). Activate when working on NativeComponent screens, Route::native routing and navigation, nested child components, native:model binding, #[Computed]/#[Poll]/#[On]/#[Memo]/#[Lazy]/#[Locked] attributes, ValidatesInput validation, chrome and NativeLayout, SharedValue animations and gestures, Native::test() tests, device APIs and plugins, deep links, migrations and seeding, async work, or building and running with native:run."
---

# NativePHP Mobile v4

NativePHP Mobile builds **fully native** apps: SwiftUI on iOS, Jetpack Compose on Android, driven by PHP running on
the device. Each screen is a `NativeComponent` class (think Livewire, for native views) that renders EDGE Blade
elements. There is no web server, and native screens use no web view.

Element props and events live in the `nativephp-mobile-ui` skill. Activate it when you write a view.

## Reading the docs

Fetch the page before you use a feature you haven't seen work in this app:

- With the `nativephp-docs` MCP tools: `search_docs`, `get_page` (`mobile/4/the-basics/routing`),
  `get_edge_component` (`list-item`), `search_plugins`.
- Without them: add `.md` to the page URL for markdown, e.g. `https://nativephp.com/docs/mobile/4/the-basics/routing.md`.
  [references/available-docs.md](references/available-docs.md) lists every page.

## Getting started

New app:

```bash
laravel new my-app --using=nativephp/mobile-starter --no-node
```

The starter has `nativephp/mobile-ui` registered, a `routes/mobile.php`, an example `app/NativeComponents/Home.php`
with a Pest test, and the native projects installed. If you replace the Home screen, update or delete its test.

Existing Laravel app:

```bash
composer require nativephp/mobile nativephp/mobile-ui
php artisan vendor:publish --tag=nativephp-plugins-provider   # creates app/Providers/NativeServiceProvider.php
php artisan native:plugin:register nativephp/mobile-ui
php artisan native:plugin:list                                # must show mobile-ui as registered
php artisan native:install both                               # after the .env keys below are set
```

Then create `routes/mobile.php`; it is loaded automatically. Set these before `native:install`:

```dotenv
APP_NAME="My App"                     # display name on both platforms
NATIVEPHP_APP_ID=com.yourcompany.yourapp
NATIVEPHP_APP_VERSION="DEBUG"         # version number, e.g. 1.2.0; keep DEBUG while developing
NATIVEPHP_APP_VERSION_CODE="1"        # build number
NATIVEPHP_DEVELOPMENT_TEAM=XXXXXXXXXX # optional, iOS signing
```

The name, ID and version are applied on every build, so they can change later. macOS builds iOS and Android;
Windows and Linux build Android only; WSL is not supported.

## Screens and routing

`php artisan native:make Notes` writes `app/NativeComponents/Notes.php` and `resources/views/native/notes.blade.php`
(`native:rm` removes them). Register screens in `routes/mobile.php`:

```php
use App\NativeComponents\{Home, ItemDetail};

Route::native('/', Home::class);
Route::native('/item/{id}', ItemDetail::class)->middleware('auth');
```

The file is loaded only in native contexts (on device, under Jump, in `native:*` commands and in tests), so a web
deploy of the same app never exposes these routes. `Route::native()` returns a real route: middleware, names and
route-model binding work, and middleware runs on every navigation, not only at launch. See the middleware docs for
what the synthesized request carries.

Inside a component:

- `$this->param('id')` reads a route parameter, `$this->query('tab')` the query string (dot notation works; treat it
  as user input), `$this->data('key', $default)` the data passed to `navigate()`.
- `$this->navigate('/item/42', ['from' => 'list'])`, `$this->back()`, `$this->replace('/login')` (no back entry),
  `$this->exitToWeb('/dashboard')` (leaves native UI for a web route). `navigate()` and `replace()` also take a
  named-route URL from `$this->route('item.show', 42)`.
- Transitions: pass one as the third argument or chain it, `->transition(Transition::SlideFromBottom)`.
  `Transition::Morph` moves elements that share a `ref` between the two screens.
- In Blade, `@navigate` works on any element. A plain route takes single quotes, `@navigate='/settings'`; double
  quotes hold a PHP expression, `@navigate="'/item/' . $item->id"`. Modifiers: `@navigate.back`,
  `@navigate.replace.fade`, `@navigate.slideFromBottom`, `@navigate.morph`.

Lifecycle: `mount()` (first push; takes route-bound models and container dependencies), `onResume()` (a pop reveals
the screen again), `onBackPressed()` (Android back; the default goes back, so an override that doesn't call
`$this->back()` swallows it), `unmount()` (call `parent::unmount()` in an override: it unmounts children and runs
cleanup), and `updated{Property}()` when a bound property changes. `#[Lazy]` on the class shows `placeholder()` at once while a slow `mount()` runs.

## A complete screen

Public properties are view variables and `native:model` targets. `render()` runs again after every handler.

```php
namespace App\NativeComponents;

use App\Models\Note;
use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

class Notes extends NativeComponent
{
    public string $title = '';

    // @submit passes the field's text as the last argument, so a stale bound value can't lose input.
    public function save(?string $submitted = null): void
    {
        $title = trim($submitted ?? $this->title);
        if ($title === '') {
            return;
        }
        Note::create(['title' => $title]);
        $this->title = '';   // clears the bound field on the next render
    }

    public function pin(int $id, bool $checked): void { Note::whereKey($id)->update(['pinned' => $checked]); }

    public function remove(int $id): void { Note::whereKey($id)->delete(); }

    public function render(): View
    {
        return view('native.notes', ['notes' => Note::orderBy('id')->get()]);
    }
}
```

```blade
<native:top-bar title="Notes" />

<native:column class="w-full h-full bg-theme-background">
    <native:row class="w-full items-center gap-2 px-4 py-2">
        <native:outlined-text-input class="flex-1" placeholder="New note" ref="title-input"
            native:model.debounce.300ms="title" @submit="save" />
        <native:button @press="save">Add</native:button>
    </native:row>

    <native:list class="w-full flex-1" separator>
        @foreach ($notes as $note)
            <native:list-item native:key="note-{{ $note->id }}"
                :headline="$note->title"
                :leadingCheckbox="$note->pinned" on-leading-change="pin({{ $note->id }})"
                :trailing-actions="[['method' => 'remove('.$note->id.')', 'label' => 'Delete', 'icon' => 'trash', 'role' => 'destructive']]" />
        @endforeach
    </native:list>
</native:column>
```

Handlers are a method name or `method(arg, ...)`. Arguments are parsed as JSON, so quote strings: `select('abc')`,
`remove({{ $id }})`. The element's own value is appended after your arguments: the text for `@submit` / `@change` on
text inputs, a bool for checkboxes and toggles. Any element takes `@press` (`@tap` is the same event). A misspelled
event attribute (`@presss`) is dropped without an error.

## State and events

- `native:model="property"` two-way binds an input to a public property. It is live by default; use
  `native:model.debounce.300ms` on text inputs (live sync can drop characters under fast typing) or `.blur`. Also take
  the text from `@submit`, as `save()` does above, because a button tapped inside the debounce window reads a stale
  property.
- `#[Locked]` on a public property makes binding throw instead of writing it. Use it for ids and owner keys.
- `#[Computed]` methods read as properties (`$this->total`), memoized per frame; `#[Computed(persist: true)]` keeps
  the value until a bound property syncs or you `unset($this->name)`; assigning a property in a method doesn't clear
  it.
- `#[Poll(5000)]` on a method runs it on an interval and re-renders; on the class it only re-renders. In Blade,
  `native:poll="5s"` on an element.
- `#[On(PhotoTaken::class)]` (`Native\Mobile\Attributes\On`) handles a native event. Parameters bind by name to the
  event's properties. `when:` filters by payload: `#[On(ButtonPressed::class, when: ['id' => 'delete-confirm'])]`.
  Device events reach the screen and every nested child component; an event fired with `event()` (one that
  `BroadcastsGlobally`) reaches the screen only. `registerNativeEventListener(Event::class,
  $closure)` adds a listener at runtime. `#[OnNative]` is for legacy Livewire components only.
- Slow work goes off the render path: `$this->async(static fn () => Report::build())->finished(fn ($r) => $this->report = $r)`.
  The work closure must be `static` (it runs in another PHP interpreter and can't capture `$this`); change state in
  `finished()` / `failed()`.

### Validation

```php
use Native\Mobile\Edge\Concerns\ValidatesInput;

class Signup extends NativeComponent
{
    use ValidatesInput;

    public string $email = '';

    protected function rules(): array { return ['email' => 'required|email']; }

    public function updatedEmail(): void { $this->validateOnly('email'); }

    public function save(): void
    {
        $data = $this->validate();   // throws and re-renders with errors when a rule fails
        // ...
    }
}
```

Inputs, checkboxes, radio groups, selects and date pickers bound with `native:model` show their own error. Use
`error-for="field"` for a control bound another way. Elsewhere in the view, `$errors` and Blade's error directive
work as in a Laravel request. `addError()` and `resetValidation()` manage the bag by hand.

## Nested components

Any `NativeComponent` under `app/NativeComponents` mounts as a tag by kebab name (`UserCard` → `<native:user-card>`).
Register classes elsewhere with `ComponentRegistry::components(['user-card' => UserCard::class])`.

```blade
@foreach ($users as $u)
    <native:user-card :user="$u" level="admin" key="user-{{ $u->id }}" @saved="onSaved" />
@endforeach
```

- **Props down**: attributes set the child's public properties (kebab → camelCase; `:prop` for PHP values) and are
  re-applied on every parent render.
- **Own state**: the child's other public properties persist. Key list children by a stable domain id, never the loop
  index, so state follows identity through reorders.
- **Events up**: `$this->emit('saved', ...$args)` in the child calls `@saved="onSaved"` on the tag (bound args first)
  and string `#[On('saved')]` methods on every ancestor. `$this->dispatch('saved', id: 1)` runs after the action and
  also reaches the component itself; `->self()` keeps it there, `->to(Counter::class)` targets a class.
- Handlers, `native:model` and `updated{Property}()` in a child's view run on that child. Its `navigate()` / `back()`
  act on the screen.
- `mount()` runs when the child's key first appears and `unmount()` when it goes. `#[Poll]` does nothing on a child
  (class or method); put `native:poll` in the child's Blade instead.
- Slot content between component tags throws; pass data as props.
- `#[Memo]` on a row, card or chip component re-renders it only when its props, state or bindings change. Use it on
  list rows whose `render()` reads only their own properties, never on one that reads the clock, session or database.

## Chrome and layouts

Put chrome in the screen's Blade. These elements become the real navigation bar and tab bar (NavigationStack/TabView,
Scaffold/NavigationBar), so back gestures, large titles and Liquid Glass / Material You come with them:

```blade
<native:top-bar title="Inbox" subtitle="{{ $unread }} unread" display-mode="large">
    <native:top-bar-action id="compose" label="Compose" icon="edit" @press="compose" />
</native:top-bar>

<native:bottom-nav>
    <native:bottom-nav-item id="home" label="Home" url="/" icon="home" badge="{{ $unread ?: '' }}" />
    <native:bottom-nav-item id="settings" label="Settings" url="/settings" icon="settings" />
</native:bottom-nav>

<native:fab icon="add" @press="create" />
```

- Chrome attributes are Blade expressions, so badges, titles and icons update with state.
- `<native:bottom-bar>` pins content (a composer, a search field) above the keyboard. `<native:fab>` floats above the
  content (`@press` or `url`; `label` makes it extended).
- `custom` on `<native:top-bar>` or `<native:bottom-nav>` draws it in the content tree instead, for designs the
  system bars can't express.
- A screen can also set chrome from PHP: `navTitle()`, `navigationOptions(): ?NavBarOptions`,
  `tabBarOptions(): ?TabBarOptions`, `protected bool $hidesTabBar = true`.
- Search: a nav bar field (`<native:top-bar search-placeholder="Search" search-on-query="filter">`) sends its text to
  a screen method and shows no results of its own. A search tab (`<native:bottom-nav-item search>`, `Tab::search()`)
  shows results from the screen's `searchItems()` (static) or `onSearchQuery()` (dynamic).
- A `NativeLayout` (`Route::native(...)->layout(TabsLayout::class)` or `Route::nativeGroup(TabsLayout::class, fn () => ...)`)
  is for chrome many screens share; build it with the `NavBar`, `NavAction`, `TabBar` and `Tab` builders. An inline
  chrome element on a screen replaces the layout's bar for that slot. Builder colours take `theme('primary')`, not hex.
- Screens with a top bar or tab bar (inline or from a layout) get safe areas handled. Other screens, including ones
  with only a `fab` or `bottom-bar`, use `safe-area` classes.

## Animations and gestures

A `SharedValue` (`Native\Mobile\Edge\SharedValue`) is a number that lives on the native side and moves on the UI
thread. Bind it to a gesture, to props, or both; no frame waits for PHP. Make it in `mount()` and keep it on the
component. One made in `render()` starts over on every render.

```php
public SharedValue $x;
public SharedValue $y;

public function mount(): void
{
    $this->x = SharedValue::make();
    $this->y = SharedValue::make();
}

public function released(float $x, float $y): void
{
    $this->x->spring(to: 0);
    $this->y->spring(to: 0);
}

public function render(): View
{
    return view('native.card', [
        // Follows the finger, but gives way less and less past 100.
        'pull' => $this->x->map(fn (float $x) => $x < 100 ? $x : 100 + sqrt($x - 100) * 4),
        // Fades with the distance from the start, whichever way it goes.
        'fade' => SharedValue::derive(fn () => max(0.3, 1 - hypot($this->x->value(), $this->y->value()) / 400)),
    ]);
}
```

```blade
<native:gesture-area :pan-x="$x" :pan-y="$y" @dragEnd="released">
    <native:column class="p-6 bg-theme-surface" :translate-x="$pull" :translate-y="$y" :opacity="$fade">
        <native:text>Drag me</native:text>
    </native:column>
</native:gesture-area>
```

- **Props that follow one**: `translate-x/y`, `scale`, `scale-x/y`, `rotate`, `rotate-x/y`, `skew-x/y`, `opacity`,
  `blur`, `elevation`, `glow-radius`, `glow-opacity`, `width`, `height`, `padding` and `margin` (each side too), `gap`,
  `border-width`, `border-radius` (each corner too: `border-radius-top-left`), `font-size`, `letter-spacing` (in em).
  `bg`, `color`, `border-color`, `glow-color` and `gradient-from/via/to` take a colour from `interpolateColors()`.
  `transform-origin="top-left"` says what an element scales and turns around, `perspective="400"` how deep `rotate-x/y`
  look. Prefer transforms and opacity: the ones that change a size lay out the screen again on every frame.
- **Live numbers**: `:text="$total->text(decimals: 2, prefix: '$', separator: ',')"`, or `$elapsed->time()` for `4:05`.
- **Lines and shapes**: `<native:path d="M4 12l5 5L20 6" view-box="0 0 24 24" stroke="emerald-500" />`. `:trim-end="$x"`
  draws it, `:dash-offset` marches its dashes, `:d="$x->interpolatePaths([0, 1], [$menu, $cross])"` morphs it, and
  `$x->along($d)` gives an `x`, `y` and `angle` to move something along it (in the units of the path).
- **Sizes PHP can't know**: `:measure-height="$tall"` (or `-width`, `-x`, `-y`) writes an element's size to a value. An
  accordion is `:height="$open->multiply($tall)" class="overflow-hidden"` around it.
- **Device values**: `SharedValue::keyboard()`, `tiltX()`, `tiltY()`, `clock()` (seconds, for endless movement) and
  `sensor('gravity', 'x')` (also `accelerometer`, `gyroscope`, `magnetic-field`, `rotation`). PHP can't set them.
- **Scrolling**: `:scroll-y="$y"` follows a scroll view or list, and `$y->spring(to: 0)` scrolls it.
- **Coming and going**: `enter="fade-up"` and `exit="zoom"` on an element, with `enter-duration`, `enter-delay` and
  `enter-easing`; `stagger="60"` or `skip-enter` on its container; `@entered="method"`. Your own look is an array:
  `:enter="['opacity' => 0, 'rotate' => -8]"`. `animate-layout` on a container moves its children to new places, with
  `layout-duration` and `layout-easing`. Children in a loop need a `native:key`.
- **Ready-made formulas**: `interpolate([0, 200], [1, 0])`, `interpolateColors([0, 200], ['transparent', 'slate-900'])`
  (a third argument of `'oklab'` or `'hsv'` keeps the colours in between bright),
  `clamp()`, `add()`, `subtract()`, `multiply()`, `divide()`, `min()`, `max()`. They chain, and the last six also take
  another `SharedValue`. `interpolate()` stops at its first and last output, unless you pass `extend: true`.
- **Your own function**: `$x->map(fn (float $x) => ...)` for one value, `SharedValue::derive(fn () => ...)` for several,
  read with `->value()`. For a colour, use `$x->map(...)->interpolateColors(...)`.
- **Motions from PHP**: `timing(to: 200, ms: 300)`, `spring(to: 0)`, `decay()`, `sequence()`, or `animate()` with a
  `Motion` for delays and repeats. The call returns at once; `finished: fn () => ...` runs when the motion reaches its
  end, not when something cuts it short. Move the value itself, never a formula made from it. One that repeats forever
  stops when the screen that started it closes.
- **How a motion feels**: `spring(to: 0, ms: 400, bounce: 0.3)` in place of stiffness and damping, `overshoot: false`
  to stop dead at the target, `decay(min: 0, max: 300, rubberBand: true)` to spring back from the ends.
  `Motion::...->essential()` also plays when the user has asked for less motion; use it only if the movement itself
  tells them something.
- **PHP when a value changes**: `$x->map(fn (float $x) => $x > 120)->onChange(fn (bool $armed) => $this->armed = $armed)`
  in `mount()`. Watch something that changes seldom, like this, not the position itself: each change runs a handler
  and renders the screen. It ends with the screen, or with `onChange(null)` on the same formula.
- `->value()` in a handler is what PHP last set or animated to, not where a finger has moved it. Take the released
  position from the arguments of `@dragEnd`.

The function you give `map()` or `derive()` never runs as PHP while a frame is drawn. It is translated once, from its
source, so it can only do sums:

- It can hold arithmetic, comparisons, `&&` `||` `!`, `?:`, `??`, `match` with a `default`, `if` / `return`, local
  variables, PHP's common maths functions (`abs`, `min`, `max`, `round`, `sqrt`, `pow`, `sin`, `atan2`, ...), and your
  own functions and methods made of the same.
- Loops, strings, collections, models, facades and changes to state throw an `InvalidArgumentException` that names the
  line. Work those out first and use the result: `$width` or `$this->width` is read once, when `map()` is called, while a
  `SharedValue` read with `->value()` keeps moving.
- It must return a number on every path. Numbers are floats, and dividing by 0 gives 0 instead of throwing. Whole
  numbers and floats count as the same type, so `1.0 === 1` is true.
- Write one function per line. Two on the same line can throw because they can't be told apart.

## Performance

Every event re-renders the screen's tree in PHP and sends it to the device, so cost grows with the tree.

- One screen per route. Holding several "screens" as state in one component re-renders all of them on every event and
  loses native transitions and swipe-back.
- Extract repeated rows into `#[Memo]` child components.
- Use `<native:list>` (lazy on both platforms) for long or paged content; `on-end-reached` loads the next page.
- Keep the first frame fast: `#[Lazy]` or a loading state, then `$this->async()`.
- Keep public state small: ids and the fields the view needs, not whole API responses.
- Request remote images near their displayed size when the host supports it.
- Measure on a release build (`native:run ios --build=release`) on a device. Debug builds say little about real speed.

## Device APIs and plugins

Built into core (`Native\Mobile\Facades`):

- `Device`: `vibrate()`, `getInfo()` (JSON; decode it), `getId()`, `getBatteryInfo()`, `thermalState()`,
  `getTimezone()` (the phone's IANA zone; Laravel's `app.timezone` is not the phone's).
- `Dialog`: `alert($title, $message, ['Cancel', 'Delete'])` (answer arrives as `ButtonPressed`), `toast('Saved')`.
- `File` and `System`: `System::isIos()`, `isAndroid()`, `platform()`, `appearance()`, `isDarkMode()`, `orientation()`.
  Blade has `@ios` / `@android` blocks.
- `AppBackgrounded` and `AppForegrounded($secondsAway)` fire when the app leaves and returns (not on cold launch);
  `onResume()` doesn't.
- `NotificationTapped($action, $id, $data, $text)` (`BroadcastsGlobally`) fires when the user opens a push or local
  notification. A cold launch waits until the first screen is live. `$action` is `default` for a tap or the iOS
  action identifier, `$data` is the custom payload, and `$text` is the iOS text-input reply, if any.

Everything else is a plugin. The official ones are camera, microphone, browser, network, share, media-player, vibe
(websockets), biometrics, geolocation, scanner, secure-storage and firebase (push). Biometrics, geolocation, scanner,
secure-storage and firebase are premium and need the private Composer repository first:

```bash
composer config repositories.nativephp-plugins composer https://plugins.nativephp.com
composer config http-basic.plugins.nativephp.com <email> <license-key>   # the user's credentials; ask them
```

Then every plugin takes the same four steps and a rebuild:

```bash
composer require vendor/plugin-name
php artisan vendor:publish --tag=nativephp-plugins-provider   # once per app
php artisan native:plugin:register vendor/plugin-name
php artisan native:plugin:list                                # check it is registered
```

Async calls answer with events (`Camera::getPhoto()` → `#[On(PhotoTaken::class)]`); sync calls return directly
(`SecureStorage::get()`). If nothing on the marketplace fits, build a plugin (`nativephp-plugin-development` skill).
Never fill a native gap with a web view.

## Deep links

`NATIVEPHP_DEEPLINK_SCHEME=myapp` makes `myapp://item/42` open the app on the `/item/{id}` route.
`NATIVEPHP_DEEPLINK_HOST=example.net` makes `https://example.net/...` links open the app (Universal Links / App
Links); the site must serve `.well-known/apple-app-site-association` and `.well-known/assetlinks.json`. Rebuild after
changing either.

## Database and seeding

SQLite is the only driver (use an API to sync with a server). Migrations run on every app start. There is no
`db:seed` on device, so seed from a migration:

```php
public function up(): void
{
    (new \Database\Seeders\CategorySeeder)->run();
}
```

A migration that breaks on an existing install can destroy user data: test fresh installs and upgrades.

## Testing

Component tests run in-process with no device. `php artisan native:make-test Notes` scaffolds one.

```php
use App\Models\Note;
use App\NativeComponents\Notes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Native\Mobile\Testing\Native;   // not Native\Mobile\Facades\Native

uses(RefreshDatabase::class);

it('adds, pins and removes notes', function () {
    $screen = Native::test(Notes::class)
        ->input('title', 'Ada')          // target: bound property, method, expression or ref
        ->tap('Add')                     // by ref or visible text
        ->assertSet('title', '')
        ->assertSee('Ada');              // list-item headlines and swipe labels count as visible text

    $id = Note::first()->id;

    $screen->check("pin({$id})")         // fires the callback registered for that expression
        ->assertElement('list_item', fn (array $node) => $node['props']['leading_checked'] === true)
        ->press("remove({$id})")         // swipe action, row press, trailing button...
        ->assertDontSee('Ada');
});
```

- Mount: `Native::test(Class::class, $params)`, `Native::visit('/item/5')`, `Native::visit('/', platform: 'android')`.
- Act: `input()`, `submit()`, `tap()`, `press()`, `longPress()`, `check()`, `toggle()`, `select()`, `swipe()`,
  `pressBack()`, `firePolls()`, `followNavigation()`, `emitNative(Event::class, [...])`.
- Assert: `assertSet()`, `assertSee()`, `assertDontSee()`, `assertElement()` / `assertMissingElement()` (node types
  are snake_case: `list_item`), `assertNavigatedTo()`, `assertReplacedWith()`, `assertWentBack()`,
  `assertTransition()`, `assertExitedToWeb()`, `assertNavTitle()`, `assertNavAction()` / `assertMissingNavAction()`
  (menu items nested in a `<native:top-bar-action>` count; a button's `:menu` items don't), `assertDispatched()`, `assertNativeCalled()`, `assertRenderCount()`,
  `assertAccessible()`, `assertMatchesSnapshot()`.
- Inspect: `get('prop')`, `tree()`, `dumpTree()`. Script bridge answers with `Native::fakeBridge()`.

Check behaviour with tests rather than by building and tapping on a device. Run them with `php artisan test`.

## Building and running

Run builds from the Laravel root against a booted simulator or running emulator. Use the platform the user named,
otherwise whichever device is running:

```bash
php artisan native:run ios <SIMULATOR_UDID> --no-tty -n    # xcrun simctl list devices booted
php artisan native:run android <SERIAL> --no-tty -n        # adb devices
```

It returns once the app is installed and launched. For machine-readable output (`--json`, `native:devices`,
`native:status`, `native:screenshot`, `native:tail`, `native:open-url`), follow the `nativephp-agent-loop` skill.

- Ask first: `--watch` and `native:watch` never exit (start one in the background only when the user wants hot
  reload); release builds, signing, `native:package` and store uploads are the user's call.
- Vite is opt-in: add `--vite` only for apps with web-view assets. Native screens hot-reload without it.
- `native:open` opens Xcode or Android Studio; `native:install --force` re-downloads the PHP binaries; `./native`
  is a shortcut for the `native:` commands.

| Output | Path |
|---|---|
| Build logs | `nativephp/ios-build.log`, `nativephp/android-build.log` |
| iOS simulator app | `nativephp/ios/build/Build/Products/Debug-iphonesimulator/NativePHP-simulator.app` |
| Android debug APK | `nativephp/android/app/build/outputs/apk/debug/app-debug.apk` |

To install by hand: `xcrun simctl install <UDID> <path>.app && xcrun simctl launch <UDID> <APP_ID>`, or
`adb -s <SERIAL> install -r -d app-debug.apk && adb -s <SERIAL> shell am start -n <APP_ID>/com.nativephp.mobile.ui.MainActivity`.

Traps:

- The app re-extracts its bundled Laravel only when `NATIVEPHP_APP_VERSION` or `NATIVEPHP_APP_VERSION_CODE` changes.
  `DEBUG` re-extracts on every launch. With a fixed version, a rebuild installed over the old one keeps showing the
  old screens: keep `DEBUG` while developing, or bump the build number (`native:run` never bumps it;
  `native:package` does).
- Gradle has no time limit unless `NATIVEPHP_GRADLE_TIMEOUT` is set. If a build stops at that limit, finish with
  `cd nativephp/android && ./gradlew assembleDebug`.
- The first Android launch shows "Loading..." while it unpacks. It isn't hung.

## Legacy web-view apps

Some apps still render in the web view with Livewire or Inertia. When maintaining them: the `#nativephp` JS import
exposes device APIs (remove listeners with `Off()`), `#[OnNative]` handles events in Livewire, the `nativephpMobile()`
Vite plugin belongs in `vite.config.js`, and `npm run build -- --mode=ios|android` builds the assets. Don't add new
web-view screens; build them natively and suggest converting the rest (`nativephp-webview-to-native` skill).

## Pitfalls

- `nativephp/mobile-ui` not registered: its elements throw "Unknown native element type", and `column` / `row` /
  `text` silently draw plain or blank
- `Native\Mobile\Facades\Native` in tests instead of `Native\Mobile\Testing\Native`
- Livewire idioms in a NativeComponent: `wire:model`, Livewire's `#[On]`, `#[OnNative]`
- A non-static closure passed to `$this->async()`
- `db:seed` or `DatabaseSeeder` for data the device needs
- `NATIVEPHP_APP_ID` missing before `native:install`
- iOS commands on Windows or Linux
- Several screens held as state in one component
- `SharedValue::make()` in `render()`, or PHP that isn't sums inside `map()` / `derive()`
- The loop index as a child component `key`
- A plugin installed with Composer but never registered
- The old `mobile-device` / `-dialog` / `-file` / `-system` plugins left installed after upgrading to v4 (remove them
  with `php artisan native:plugin:uninstall --core-v4`; the `nativephp-v3-to-v4-upgrade` skill covers the rest)
