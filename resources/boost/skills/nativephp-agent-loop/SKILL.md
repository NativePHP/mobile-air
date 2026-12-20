---
name: nativephp-agent-loop
description: "Autonomous build-verify loop for NativePHP Mobile. Activate when the user asks you to build, run, launch, verify, screenshot, or iterate on a NativePHP mobile app on a simulator or emulator — and drive the loop yourself instead of telling the user to run commands. Uses the headless --json artisan commands (native:run, native:status, native:screenshot, native:tail, native:open-url, native:devices) to build, launch, observe and re-verify."
---

# NativePHP Mobile — Agent Build/Verify Loop

Drive the device cycle yourself: edit code → build → launch on a simulator/emulator → look at the
screen → fix → re-verify. Everything here uses the headless `--json` command surface in core.

## When this applies

Activate when the user asks you to **build, run, verify, or iterate** on the app (not merely to write code)
and the target is a **simulator/emulator with a debug build**. Otherwise follow the "Building and running" section
of the `nativephp-mobile` skill.

**Always ask the user first** before: physical devices, release/bundle builds, re-running `native:install` in an
existing app, uninstalling apps, or `simctl shutdown`/`erase`.

## Starting from zero (no app yet)

```bash
laravel new <dir> --using=nativephp/mobile-starter --no-node
cd <dir>
# Check NATIVEPHP_APP_ID in .env, and add NATIVEPHP_DEEPLINK_SCHEME=<scheme> so native:open-url can drive navigation.
```

The starter runs `native:install` itself (its post-create script). In a new app that hasn't been installed, set
`NATIVEPHP_APP_ID` first, then run `php artisan native:install both --no-interaction`: without an app id a
non-interactive install makes up a random one.

Then the first `native:run <os> <udid> --build=debug --no-tty --json` is the baseline build.

## Preconditions & claiming a device

1. `php artisan native:devices --json` — list simulators/emulators. Prefer one that is already `booted`.
2. Record your target so every later command is unambiguous (and other agents don't collide):
   write `nativephp/agent-device.json` = `{"platform":"ios","udid":"<UDID>"}`. `native:status`, `native:tail`,
   `native:screenshot` and `native:open-url` resolve it (or take `--device=<udid>`); `native:run` reads it only with
   `--json`, and otherwise takes the device as its second argument (`native:run ios <udid>`). A claim for the other
   platform is ignored.
3. If nothing is booted: iOS `xcrun simctl boot <udid>` (pick the newest iPhone). Android:
   `emulator -list-avds`, then start one in the background with `emulator -avd <name>` and wait for
   `adb wait-for-device`. (`native:emulator` asks which AVD interactively, so it can't be driven headless.)
   Re-run `native:devices` afterwards.
   Without `--device` or a claim file, iOS commands use `nativephp/ios-last-device-id` if that device is booted (or
   a connected phone), else the only booted simulator; Android uses the only connected device. Several candidates fail with `ambiguous_device`, none with
   `no_device`.
4. For `native:open-url`, set `NATIVEPHP_DEEPLINK_SCHEME=<scheme>` in `.env` (a rebuild bakes it in).

## The loop

```
edit code
└─ php artisan native:run <ios|android> <udid> --build=debug --no-tty --json   (allow 10 min for first build)
   ├─ ok:false, stage:validate        → fix what .error / .hint name (missing_app_id, …); rerun
   ├─ ok:false, stage:devices         → no_device / ambiguous_device: pick from .candidates, claim it; rerun
   ├─ ok:false, stage:build|install|launch → read .logTail (or native:tail); fix; rebuild
   ├─ ok:false, stage:verify          → app_not_running: built but died on boot.
   │                                     laravel.log is usually EMPTY here (Laravel never got up).
   │                                     native:tail <os> --fatals --json; fix; rebuild
   │                                     (app_not_installed: the install didn't land; rebuild)
   └─ ok:true
      └─ php artisan native:screenshot <os> --json → Read the PNG → judge against the goal
         └─ exercise: php artisan native:open-url "<scheme>://<route>" <os> --json → screenshot each screen
            └─ all screens verified, nothing in the log → done. Report with the screenshot paths.
```

`native:run --json` emits one JSON object on the last stdout line. On success:
`{"ok":true,"platform":...,"device":...,"appId":...,"buildType":"debug","pid":...,"buildLog":...,"durationMs":...}`.
On failure it carries `stage` (`validate|devices|build|install|launch|verify`) and `error`, often a `hint` and
`detail`, and for build/install a `logTail`. `error` is sometimes a code (`missing_app_id`, `no_device`,
`ambiguous_device` with `candidates`, `app_not_running`, `app_not_installed`) and sometimes a sentence, so read
`hint` and `detail` too. Exit code is 0 only when `ok:true`. `--json` refuses `--watch` (`watch_not_supported`).
`--fresh` reruns every build step. `--start-url=/path` opens the app on that route, but it does so by writing
`NATIVEPHP_START_URL` into `.env`, so every later build starts there too; remove it when you're done.

### "Did it boot?" — the definition

Treat the app as booted-OK when: `native:run --json` returned `ok:true` **and** `native:status <os> --json`
shows `running:true` a few seconds later (it also reports `installed`, `pid` and a `logs` map of build, Laravel and
fatals log paths) **and** the screenshot is not the red "Something went wrong"
error screen.

## Reading exceptions

Exceptions that reach Laravel go through its normal reporting, so `laravel.log` on the device is the
first stop:

```bash
php artisan native:tail <os> --lines=100 --json    # the app's laravel.log, off the device
```

That covers anything thrown while the app is running — including native (EDGE) screens, which report
through Laravel like the rest of the app.

**It does not cover boot fatals.** An app that dies before Laravel is up writes nothing to `laravel.log`.
The runtime records those on the device instead, along with true PHP fatals and uncaught throwables:

```bash
php artisan native:tail <os> --fatals --json       # {"ok":true,"path":...,"events":[{"kind":"boot_fatal","exception":{...}}]}
```

For `boot_fatal` and `exception` events, `exception.app_frame` is the first line in the app's own code, usually the
one to fix (null when every frame is in vendor). A `fatal` event carries only `file` and `line`.
An empty `events` list means nothing has crashed. Do not read a clean `laravel.log` as evidence the app
booted: when `native:run --json` returns `ok:false, stage:verify`, check `--fatals` and the screenshot.

Anything richer (timelines, component state, screen trees, interactive inspection) comes from a devtools
package rather than core; follow that package's own skill if the project has one.

## Exercising the app

- `php artisan native:open-url /settings <os> --json` navigates; a bare path uses `NATIVEPHP_DEEPLINK_SCHEME`, and a
  full `<scheme>://<route>` URL works too. iOS simulators show a one-time "Open in <App>?" confirmation for custom
  schemes.
- `native:screenshot` writes `nativephp/screenshots/<platform>-<timestamp>.png` unless you pass `--out`; read the
  path from the JSON's `path`.
- Raw `adb` (`input tap/text/keyevent`, `uiautomator dump`) for Android.
- `xcrun simctl` for iOS simulator lifecycle.

Screenshot after every interaction and judge against the goal.

## Hygiene

- Never use `--watch` for discrete build-loop iterations (it blocks).
- Never edit generated files under `nativephp/ios` or `nativephp/android`.
- One rebuild at a time per app repo; don't run two agents against the same repo.
- Remove any throwaway/debug code you added before reporting done.
- Never `simctl shutdown`/`erase` a simulator unless the user asked — other agents may share it.
