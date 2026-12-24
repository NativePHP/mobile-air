## NativePHP Mobile

- NativePHP Mobile builds **fully native** iOS and Android apps with Laravel. Screens render as SwiftUI and Jetpack
  Compose, driven by PHP running on the device with SQLite. There is no web server.
- IMPORTANT: activate the `nativephp-mobile` skill whenever you work on a NativePHP app, and the `nativephp-mobile-ui`
  skill whenever you write or change a screen's Blade view.
- Docs: if the `nativephp-docs` MCP tools are available, use them (`get_edge_component`, `search_docs`, `get_page`).
  Otherwise fetch the page as markdown by adding `.md` to its URL:
  `https://nativephp.com/docs/mobile/4/edge-components/list.md`. Read an element's page before using a prop you
  haven't seen work: unknown attributes are dropped without an error.

### Native UI first

- A screen is a `NativeComponent` class in `app/NativeComponents`, a Blade view in `resources/views/native/` and a
  `Route::native()` line in `routes/mobile.php`. `php artisan native:make Name` creates the class and the view.
- Build every screen from EDGE elements (`<native:column>`, `<native:text>`, `<native:button>`, …). Never build new
  screens as web views, Livewire or Inertia pages. If the user asks for one, build it natively and explain why; only
  use `<native:webview>` if they insist. Suggest converting existing web-view screens (`nativephp-webview-to-native`
  skill).
- Every element is drawn by the `nativephp/mobile-ui` plugin, even `column` and `text`. It must be registered (see
  plugins below): otherwise its elements (`button`, `list-item`, the inputs) throw "Unknown native element type", and
  `column`, `row` and `text` silently draw plain or blank.
- Text fields are `outlined-text-input`, `filled-text-input` and `bare-text-input`. There is no `text-input`.
- Style with Tailwind classes in `class` / `:class` only. There is no `style` attribute.
- Use theme tokens (`bg-theme-surface`, `text-theme-on-surface`, `bg-theme-primary/15`) from `config/native-ui.php`,
  not hex colours, and font aliases from its `fonts` block (`font="headline"`), not font file names.
- Use the chrome elements for bars (`<native:top-bar>`, `<native:bottom-nav>`, `<native:fab>`,
  `<native:bottom-bar>`). Never draw a top bar or tab bar out of rows. Screens with a top bar or tab bar
  get safe areas handled; other screens use `safe-area` classes.
- Use `<native:icon>` for icons, never emoji in UI text unless the user asks for emoji.
- One screen per route; move between them with `$this->navigate()` / `$this->back()`. Extract repeated rows and cards
  into child components (any `NativeComponent` mounts as `<native:kebab-name>`), key them with a stable id, and mark
  list rows `#[Memo]`. Use `<native:list>` for long lists and `$this->async()` for slow work.

### Check your work

- Test screens with Pest and `Native\Mobile\Testing\Native::test()`. It needs no device and runs in seconds.
- When a change needs a device, build it yourself against a booted simulator or running emulator:
  `php artisan native:run ios <UDID> --no-tty -n` (or `android <SERIAL>`). It returns once the app is launched.
  `xcrun simctl list devices booted` and `adb devices` list them. If none is running, say so and give the command.
- Leave `--watch`, `native:watch` (they never exit), release builds, signing, `native:package` and store uploads to
  the user unless they ask.

### Plugins

- Native features beyond Device, Dialog, File and System (camera, biometrics, push, …) are plugins. Check the
  marketplace (`https://nativephp.com/plugins`, or the `search_plugins` MCP tool) before building one with
  `php artisan native:plugin:create`. A missing native feature is never a reason to fall back to a web view.
- Installing a plugin takes four steps, then a rebuild:
  1. `composer require vendor/plugin-name`
  2. `php artisan vendor:publish --tag=nativephp-plugins-provider` (once per app)
  3. `php artisan native:plugin:register vendor/plugin-name`
  4. `php artisan native:plugin:list` to check it shows as registered

### Data

- SQLite is the only database. Migrations run on every app start, and there is no `db:seed` on device: seed from a
  migration's `up()` (call a Seeder class from there if it helps). Seed migrations must be safe on fresh installs and
  on upgrades of existing user data.

### Security

- Web-view script can reach PHP, so treat anything a web view can reach as untrusted input.
- Never `unserialize()` bytes the app didn't create and authenticate. Sign or encrypt serialized values with the app
  key (`app('encrypter')->getKey()`) when you write them, verify or decrypt before you unserialize, and drop anything
  that doesn't match. Prefer `json_encode` / `json_decode` when you don't need PHP objects.
