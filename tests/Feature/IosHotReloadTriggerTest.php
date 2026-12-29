<?php

use Native\Mobile\Concerns\WatchesIos;

/**
 * The iOS app's hot reload server only reloads on an explicit command, so dev
 * tools probing its port (SimDeck looking for DevTools targets, port scanners)
 * can't reboot the app. What `native:watch` sends has to match
 * `HotReloadServer.reloadCommand` in HotReloadServer.swift.
 */
function iosReloadWatcher(int $port, ?int $appPort = null, ?string $iproxyLog = null, float $timeout = 5): object
{
    return new class($port, $appPort, $iproxyLog, $timeout)
    {
        use WatchesIos;

        /** @var list<string> */
        public array $lines = [];

        public function __construct(private int $hotReloadPort, ?int $appPort, ?string $iproxyLog, float $timeout)
        {
            $this->iosAppPort = $appPort;
            $this->iproxyLogFile = $iproxyLog;
            $this->iosReloadTimeout = $timeout;
        }

        public function reload(): bool
        {
            return $this->triggerIosReload();
        }

        public function iproxy(string $iproxyPath, string $target, array $ports, string $logFile): string
        {
            return $this->iproxyCommand($iproxyPath, $target, $ports, $logFile);
        }

        public function appPort(string $appId): int
        {
            return $this->iosAppHotReloadPort($appId);
        }

        public function line(string $string): void
        {
            $this->lines[] = $string;
        }

        protected function iosHotReloadPort(): int
        {
            return $this->hotReloadPort;
        }
    };
}

/**
 * Something on a free port that takes connections, notes the request and hangs
 * up, after sending $answer if there is one. It runs in a process of its own
 * because the watcher waits for the answer.
 *
 * With $iproxyLog it plays iproxy failing to reach the port on the device,
 * which logs an error before it hangs up.
 */
function fakeIosApp(?string $answer = null, ?string $iproxyLog = null): object
{
    $script = <<<'PHP'
        [, $answer, $log] = $argv;
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";

        while ($connection = stream_socket_accept($server, 30)) {
            if ($log !== '') {
                file_put_contents($log, "Error connecting to device: Connection refused\n", FILE_APPEND);
            } else {
                echo base64_encode(fread($connection, 512)), "\n";
                fwrite($connection, $answer);
            }

            fclose($connection);
        }
        PHP;

    return new class([PHP_BINARY, '-r', $script, '--', (string) $answer, (string) $iproxyLog])
    {
        public int $port;

        /** @var resource */
        private $process;

        /** @var array<int, resource> */
        private array $pipes = [];

        public function __construct(array $command)
        {
            $this->process = proc_open($command, [1 => ['pipe', 'w']], $this->pipes);
            $this->port = (int) fgets($this->pipes[1]);
        }

        public function __destruct()
        {
            proc_terminate($this->process);
        }

        /** The requests received so far. */
        public function requests(): array
        {
            stream_set_blocking($this->pipes[1], false);

            return array_map(base64_decode(...), array_filter(explode("\n", stream_get_contents($this->pipes[1]))));
        }
    };
}

/**
 * A real listener on a free port. Never 9999: a simulator app on this machine
 * may be holding it, and the trigger would reload that app.
 *
 * @return array{0: resource, 1: int}
 */
function hotReloadListener(): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

    expect($server)->not->toBeFalse($errstr);

    $address = stream_socket_get_name($server, false);

    return [$server, (int) substr($address, strrpos($address, ':') + 1)];
}

beforeEach(function () {
    config(['nativephp.app_id' => 'com.example.app']);

    $this->iproxyLog = tempnam(sys_get_temp_dir(), 'iproxy-log-');
});

afterEach(fn () => @unlink($this->iproxyLog));

it('sends the reload command and names the app it is for', function () {
    $app = fakeIosApp("nativephp:app com.example.app\n");
    $watcher = iosReloadWatcher($app->port);

    expect($watcher->reload())->toBeTrue();
    expect($watcher->lines)->toBe([]);

    // The command has to stay alone on the first line: apps built before the
    // app ID was added compare that line and skip the rest.
    expect($app->requests())->toBe(["nativephp:hot-reload\ncom.example.app\n"]);
});

it('agrees with the Swift server on the command, the answer and the app port', function () {
    $swift = file_get_contents(__DIR__.'/../../resources/xcode/NativePHP/HotReloadServer.swift');

    expect($swift)
        ->toContain('static let reloadCommand = "nativephp:hot-reload"')
        ->toContain('static let answerPrefix = "nativephp:app "');

    // HotReloadServerTests.swift checks the same IDs against ownPort(for:).
    expect(iosReloadWatcher(1)->appPort('com.example.app'))->toBe(28075);
    expect(iosReloadWatcher(1)->appPort('com.example.other'))->toBe(27538);
});

it('forwards the port of the app and the shared one to a physical device over USB or Wi-Fi', function () {
    // Without -n, iproxy only finds USB devices and a phone on Wi-Fi silently
    // misses every reload.
    $command = iosReloadWatcher(9999)->iproxy('/opt/homebrew/bin/iproxy', '00008140-00092D393431801C', [51233 => 28075, 51234 => 9999], '/tmp/iproxy.log');

    expect($command)->toBe("/opt/homebrew/bin/iproxy -l -n -u '00008140-00092D393431801C' 51233:28075 51234:9999 > /tmp/iproxy.log 2>&1 & echo \$!");
});

it('reports a failed reload when nothing is listening', function () {
    [$server, $port] = hotReloadListener();
    fclose($server);

    $watcher = iosReloadWatcher($port);

    expect($watcher->reload())->toBeFalse();
    expect($watcher->lines)->toHaveCount(1);
    expect($watcher->lines[0])->toContain('reload failed')->toContain("port {$port}");
});

it('says nothing about a simulator app that is too old to answer', function () {
    $app = fakeIosApp();
    $watcher = iosReloadWatcher($app->port);

    expect($watcher->reload())->toBeTrue();
    expect($watcher->lines)->toBe([]);
    expect($app->requests())->toHaveCount(1);
});

it('uses the port of the app on a device and leaves the shared one alone', function () {
    $app = fakeIosApp("nativephp:app com.example.app\n");
    $other = fakeIosApp("nativephp:app com.example.other\n");
    $watcher = iosReloadWatcher($other->port, $app->port, $this->iproxyLog);

    expect($watcher->reload())->toBeTrue();
    expect($watcher->lines)->toBe([]);
    expect($app->requests())->toHaveCount(1);
    expect($other->requests())->toBe([]);
});

it('reaches an older app through the shared port', function () {
    $nothing = fakeIosApp(iproxyLog: $this->iproxyLog);
    $app = fakeIosApp();
    $watcher = iosReloadWatcher($app->port, $nothing->port, $this->iproxyLog);

    expect($watcher->reload())->toBeTrue();
    expect($watcher->reload())->toBeTrue();
    expect($app->requests())->toHaveCount(2);

    // Said once, not on every save.
    expect($watcher->lines)->toHaveCount(1);
    expect($watcher->lines[0])->toContain("can't confirm reloads")->toContain('native:install ios');
});

// iOS accepts connections for a suspended app, which is what an open socket
// that nobody reads from looks like from here.
it('says so when the app is suspended in the background', function () {
    [$suspended, $port] = hotReloadListener();
    $shared = fakeIosApp();
    $watcher = iosReloadWatcher($shared->port, $port, $this->iproxyLog, timeout: 0.2);

    expect($watcher->reload())->toBeFalse();
    expect($watcher->lines[0])->toContain('not reloaded yet');
    expect($watcher->lines[1])->toContain('com.example.app is not answering')->toContain('background');

    // The app has the request and acts on it once it is opened. Asking on the
    // shared port as well could reload somebody else's app.
    expect($shared->requests())->toBe([]);

    fclose($suspended);
});

it('says so when another app in the background holds the shared port', function () {
    [$suspended, $port] = hotReloadListener();
    $nothing = fakeIosApp(iproxyLog: $this->iproxyLog);
    $watcher = iosReloadWatcher($port, $nothing->port, $this->iproxyLog, timeout: 0.2);

    expect($watcher->reload())->toBeFalse();
    expect($watcher->reload())->toBeFalse();

    // The state shows on every save, the explanation once.
    expect($watcher->lines)->toHaveCount(3);
    expect($watcher->lines[0])->toContain('a background app has the hot reload port');
    expect($watcher->lines[1])->toContain('close the other NativePHP apps')->toContain('native:install ios');
    expect($watcher->lines[2])->toBe($watcher->lines[0]);

    fclose($suspended);
});

it('names the app that got the reload instead of the watched one', function () {
    $nothing = fakeIosApp(iproxyLog: $this->iproxyLog);
    $other = fakeIosApp("nativephp:app com.example.other\n");
    $watcher = iosReloadWatcher($other->port, $nothing->port, $this->iproxyLog);

    expect($watcher->reload())->toBeFalse();
    expect($watcher->lines[0])->toContain('com.example.other answered instead');
    expect($watcher->lines[1])->toContain('Open com.example.app');
});

it('asks again on the shared port when the app hangs up without answering', function () {
    $silent = fakeIosApp();
    $app = fakeIosApp("nativephp:app com.example.app\n");
    $watcher = iosReloadWatcher($app->port, $silent->port, $this->iproxyLog);

    expect($watcher->reload())->toBeTrue();
    expect($watcher->lines)->toBe([]);
    expect($app->requests())->toHaveCount(1);
});

it('says so when the app is not open on the device', function () {
    $nothing = fakeIosApp(iproxyLog: $this->iproxyLog);
    $watcher = iosReloadWatcher($nothing->port, $nothing->port, $this->iproxyLog);

    expect($watcher->reload())->toBeFalse();
    expect($watcher->lines[0])->toContain('the app is not open');
});

it('does not take a missing device for an older app', function () {
    // iproxy hangs up without logging an error when it can't find the device.
    $iproxy = fakeIosApp();
    $watcher = iosReloadWatcher($iproxy->port, $iproxy->port, $this->iproxyLog);

    expect($watcher->reload())->toBeFalse();
    expect($watcher->lines[1])->toContain('check the device is still connected');
});
