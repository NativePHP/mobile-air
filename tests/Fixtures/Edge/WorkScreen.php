<?php

namespace Tests\Fixtures\Edge;

use AllowDynamicProperties;
use Closure;
use Illuminate\Validation\ValidationException;
use Native\Mobile\AsyncTask;
use Native\Mobile\Attributes\Computed;
use Native\Mobile\Edge\Concerns\ValidatesInput;
use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\Elements\Column;
use Native\Mobile\Edge\Elements\Pressable;
use Native\Mobile\Edge\Elements\Text;
use Native\Mobile\PendingAsyncTask;

/**
 * A screen that gives out the closures that a handler of it would dispatch, so
 * a test can run them elsewhere. Its thirty rows each have a button to tap.
 */
#[AllowDynamicProperties]
class WorkScreen extends WorkBaseScreen
{
    use KeepsFilter, ValidatesInput;

    public string $title = 'Sales';

    public string $email = '';

    public string $unset;

    public mixed $held = null;

    public ?Closure $typed = null;

    private int $rate = 4;

    protected array $handlers = [];

    public static function label(): string
    {
        return 'work';
    }

    #[Computed]
    public function shout(): string
    {
        return strtoupper($this->title);
    }

    public function hasAValue(string $property): bool
    {
        return (new \ReflectionProperty($this, $property))->isInitialized($this);
    }

    public function usesNothing(): Closure
    {
        return fn () => 'ran';
    }

    public function readsAProperty(): Closure
    {
        return fn () => $this->title;
    }

    public function usesThisInsideOnly(): Closure
    {
        return function () {
            return array_map(function (int $amount) {
                return $this->priced($amount);
            }, [1, 2]);
        };
    }

    public function assigns(): Closure
    {
        return fn () => $this->title = 'assigned in the work';
    }

    public function publicMethod(): string
    {
        return $this->title.' '.static::label().' '.self::label().' '.parent::label();
    }

    protected function protectedMethod(): string
    {
        return $this->title.' '.static::label();
    }

    private function privateMethod(): string
    {
        return $this->title.' '.$this->priced(1);
    }

    private function methodWithoutThis(): string
    {
        return 'ran';
    }

    /** The closure of one of the methods above, as `$this->method(...)` makes it. */
    public function callable(string $method): Closure
    {
        return match ($method) {
            'public' => $this->publicMethod(...),
            'protected' => $this->protectedMethod(...),
            'private' => $this->privateMethod(...),
            'without $this' => $this->methodWithoutThis(...),
        };
    }

    /** Work that uses no $this, and calls a closure that does. */
    public function callsACapturedClosure(): Closure
    {
        $format = fn (string $name) => $name.' of '.$this->title;

        return static fn () => $format('Report');
    }

    /** The same, with the closure in an array. */
    public function callsAClosureInAnArray(): Closure
    {
        $formats = ['long' => ['name' => fn (string $name) => $name.' of '.$this->title]];

        return static fn () => $formats['long']['name']('Report');
    }

    /** Work that shares its $this with a closure and a screen it captured, which change it. */
    public function sharesThisWithWhatItCaptured(): Closure
    {
        $screen = $this;
        $add = function () {
            $this->title .= '!';
        };

        return function () use ($add, $screen) {
            $add();
            $screen->title .= '?';

            return $this->title;
        };
    }

    /** Work that calls itself, by the reference it captured to itself. */
    public function callsItself(): Closure
    {
        $count = function (int $left = 3) use (&$count) {
            return $left === 0 ? $this->title : $count($left - 1);
        };

        return $count;
    }

    /** Work of a screen that has a closure using the same screen among its own properties. */
    public function callsWhatItHolds(): Closure
    {
        $this->held = fn () => strtolower($this->title);
        $this->handlers = ['price' => fn (int $amount) => $this->priced($amount)];

        return fn () => ($this->held)().' '.($this->handlers['price'])(2);
    }

    /** Listen with a closure, as a fluent ->on() does. */
    public function listens(): static
    {
        $this->registerNativeEventListener('thing', fn () => $this->title = 'heard');
        $this->registerCleanup(fn () => $this->title = 'cleaned');

        return $this;
    }

    /** Catch what validate() throws here, so the error screen has none of it. */
    public function catchesAFailedValidation(): static
    {
        try {
            $this->validate(['email' => 'required']);
        } catch (ValidationException) {
        }

        return $this;
    }

    /** The task, dispatched with the sugar on the component. */
    public function dispatchAsync(Closure $work): PendingAsyncTask
    {
        return $this->async($work);
    }

    /** A handler that falls for the trap of assigning in the work. */
    public function assignInTheWork(): void
    {
        AsyncTask::dispatch(fn () => $this->title = 'assigned in the work');
    }

    public function render(): Element
    {
        return Column::make(
            Text::make($this->title),
            ...array_map(fn (int $row) => Pressable::make(Text::make("row {$row}"))->onPress('assignInTheWork'), range(1, 30)),
        );
    }

    private function priced(int $amount): int
    {
        return $amount * $this->rate;
    }
}
