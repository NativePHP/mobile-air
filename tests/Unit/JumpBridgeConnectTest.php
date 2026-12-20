<?php

use Native\Mobile\JumpBridge;

/**
 * The Jump polyfill answers nativephp_call() in every process on the dev
 * machine, so what it does when no Jump server is running is on the path of
 * every artisan command. On Windows a closed local port takes seconds to
 * refuse a connection.
 */
beforeEach(function () {
    putenv('JUMP_BRIDGE_PORT');

    // A port nothing listens on: bind one, note it, let it go.
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $this->port = (int) explode(':', stream_socket_get_name($server, false))[1];
    fclose($server);
});

afterEach(function () {
    putenv('JUMP_BRIDGE_PORT');
});

function jumpCallCode(JumpBridge $bridge): ?string
{
    return json_decode($bridge->call('Device.GetInfo'), true)['code'] ?? null;
}

/** Whether a server on $port has a connection waiting to be accepted. */
function wasDialled(int $port, JumpBridge $bridge): bool
{
    $server = stream_socket_server("tcp://127.0.0.1:{$port}");
    $bridge->setTimeout(1);
    $bridge->call('Device.GetInfo');
    $client = @stream_socket_accept($server, 0.2);
    fclose($server);

    return is_resource($client);
}

it('gives up quickly outside Jump', function () {
    $bridge = new JumpBridge('127.0.0.1', $this->port);

    $started = microtime(true);

    expect(jumpCallCode($bridge))->toBe('NO_DEVICE')
        ->and(microtime(true) - $started)->toBeLessThan(1.0);
});

it('does not dial again outside Jump once the server was not there', function () {
    $bridge = new JumpBridge('127.0.0.1', $this->port);
    $bridge->call('Device.GetInfo');

    expect(wasDialled($this->port, $bridge))->toBeFalse();
});

it('still reaches a server somebody runs on the default port themselves', function () {
    expect(wasDialled($this->port, new JumpBridge('127.0.0.1', $this->port)))->toBeTrue();
});

it('keeps trying under Jump, where the server may still be starting', function () {
    putenv("JUMP_BRIDGE_PORT={$this->port}");

    $bridge = new JumpBridge('127.0.0.1', $this->port);
    $bridge->call('Device.GetInfo');

    expect(wasDialled($this->port, $bridge))->toBeTrue();
});
