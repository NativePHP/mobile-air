<?php

namespace Tests\Fixtures\Edge;

use Closure;
use Native\Mobile\Edge\NativeComponent;

/**
 * What an app would share between its screens: a class that has private
 * parts of its own, and closures that the screens under it dispatch.
 */
abstract class WorkBaseScreen extends NativeComponent
{
    protected readonly string $tenant;

    private string $secret = 'set by the class';

    public function open(string $tenant, string $secret): static
    {
        $this->tenant = $tenant;
        $this->secret = $secret;

        return $this;
    }

    public static function label(): string
    {
        return 'base';
    }

    private static function hidden(): string
    {
        return 'hidden';
    }

    public function callsStaticInside(): Closure
    {
        return function () {
            return array_map(function () {
                return static::label();
            }, [1]);
        };
    }

    public function privateWithoutThis(): Closure
    {
        return $this->labelled(...);
    }

    private function labelled(): string
    {
        return static::label().' '.self::hidden();
    }
}
