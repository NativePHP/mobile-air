<?php

namespace Native\Mobile\Support;

use Closure;
use InvalidArgumentException;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Native;
use Laravel\SerializableClosure\Support\ReflectionClosure;
use Native\Mobile\AsyncTask;
use Native\Mobile\Attributes\StaysBehind;
use Native\Mobile\Edge\NativeComponent;
use PhpToken;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use ReflectionReference;
use SplObjectStorage;
use Throwable;

/**
 * The `$this` that the work of an async task takes along. A screen goes as
 * a copy that leaves behind what the framework keeps on it, such as its
 * router and its own listeners. Any other object goes just as it is.
 *
 * One instance serves one serialize(), so all the closures
 * in the work that use one screen share one copy of it.
 *
 * @internal
 */
final class ThisCopy
{
    /** Of what NativeComponent declares, only this goes along: what the screen was opened with. */
    private const OPENED_WITH = ['nativeParams', 'nativeNavigationData', 'nativeQuery'];

    /** Whether work is being serialized, as a component gives its state only then. */
    public static bool $serializing = false;

    /** @var array<class-string, array<array-key, bool>> what goes along of a screen, looked up once for each class */
    private static array $goes = [];

    /** The hook of Laravel for captured variables, which sends a model as its identifier. */
    private readonly ?Closure $hook;

    /** @var SplObjectStorage<object, object> each screen and each closure, with what goes along in its place */
    private readonly SplObjectStorage $copies;

    /** @var SplObjectStorage<Closure, object|null> each closure, with the `$this` that it takes along */
    private readonly SplObjectStorage $bound;

    /** @var array<int, object> every copy, and every other object that goes along as a `$this` */
    private array $taken = [];

    public function __construct()
    {
        // Laravel sets its hook in a provider that it loads only when it
        // is needed. Loaded halfway through, that provider would take
        // the place of our hook, so here it is loaded before that.
        app()->loadDeferredProvider('queue');

        $this->hook = Native::$transformUseVariables;
        $this->copies = new SplObjectStorage;
        $this->bound = new SplObjectStorage;
    }

    /**
     * Serialize a work envelope, with a copy in place of each screen it takes
     * with it. Work that may not leave this PHP is refused, with a message
     * that starts with $refused, for the caller knows whose work it is.
     *
     * @throws InvalidArgumentException
     */
    public function serialize(array $work, string $refused = ''): string
    {
        $before = self::$serializing;
        self::$serializing = true;

        try {
            if (isset($work['closure'])) {
                $work['closure'] = new SerializableClosure($this->closure(AsyncTaskRunner::closure($work)));
            }

            $refusal = AsyncTaskCaptures::refusal($work, $this);

            if ($refusal === null) {
                return $this->written($work);
            }
        } catch (Throwable $e) {
            $refusal = rtrim($e->getMessage(), '.').'. What the work takes along must survive serialize(). Pass it plain values, and load the rest inside the work.';
        } finally {
            self::$serializing = $before;
        }

        throw new InvalidArgumentException($refused.$refusal, 0, $e ?? null);
    }

    /**
     * A closure that can be serialized, and that gives this one where it comes
     * out, bound to the copy of its `$this`. This is for code that puts the
     * closure of a developer inside a closure of its own to dispatch it.
     *
     * Under the fake it gives the closure as it was written, bound
     * to the copy that would arrive, and startFaked() says why.
     *
     * @return Closure(): Closure
     *
     * @throws InvalidArgumentException
     */
    public static function sendable(Closure $work, string $refused = ''): Closure
    {
        $copies = new self;
        $serialized = $copies->serialize(['kind' => 'closure', 'closure' => new SerializableClosure($work)], $refused);

        if (! AsyncTask::isFaked()) {
            return static fn () => AsyncTaskRunner::closure(unserialize($serialized));
        }

        if ($copies->takenBy($work) !== null) {
            $arrived = AsyncTaskRunner::closure(unserialize($serialized));
            $work = $work->bindTo((new ReflectionFunction($arrived))->getClosureThis());
        }

        return static fn () => $work;
    }

    /**
     * What goes along of a screen, under the keys of an array cast: what the
     * app declares on it, and what it was opened with. What the framework
     * declares is left out, and gets its default once it is read back.
     *
     * What arrives is marked as detached, for it has no router,
     * parent or frame, so each method that needs one throws.
     *
     * @return array<array-key, mixed>
     */
    public static function state(NativeComponent $screen): array
    {
        $goes = static fn (int|string $key) => self::$goes[$screen::class][$key] ??= self::goes(self::property($screen, $key));

        return ["\0".NativeComponent::class."\0nativeDetached" => true] + array_filter((array) $screen, $goes, ARRAY_FILTER_USE_KEY);
    }

    /**
     * What a closure takes along, by name, as serialize() writes it: its
     * `$this`, where its code uses one, then every captured variable.
     *
     * @return array<string, mixed>
     */
    public function takenAlong(Closure $closure): array
    {
        $captured = $this->captured((new ReflectionFunction($closure))->getClosureUsedVariables());
        $bound = $this->takenBy($closure);

        if ($bound === null) {
            return $captured;
        }

        $this->taken[spl_object_id($bound)] = $bound;

        return ['this' => $bound] + $captured;
    }

    /**
     * The envelope as serialize() writes it, once the walk has met all it takes
     * along. Its closure goes inside one that captured all of that, and that
     * gives the closure, bound to its own `$this`, in the PHP it reaches.
     *
     * Laravel's serializer sends a captured object in full. It fails on a
     * `$this` with a readonly property of a parent class, and it never
     * ends on one that holds a closure which uses the same `$this`.
     */
    private function written(array $work): string
    {
        if ($this->taken === []) {
            return serialize($work);
        }

        if (isset($work['closure'])) {
            $closure = AsyncTaskRunner::closure($work);

            // They are in an object, as the hook of Laravel sends a model
            // as its identifier, and captured() would send the copy of
            // each screen that an object of the app holds as it is.
            $taken = (object) ['this' => $this->takenBy($closure), 'all' => $this->taken];

            $work['closure'] = new SerializableClosure(static fn () => $closure->bindTo($taken->this));
            $work['wrapped'] = true;
        }

        SerializableClosure::transformUseVariablesUsing($this->captured(...));

        try {
            return serialize($work);
        } finally {
            SerializableClosure::transformUseVariablesUsing($this->hook);
        }
    }

    /**
     * What a closure has captured, the way serialize() writes it: past
     * Laravel's hook, with a copy for each screen, and each closure
     * bound to the copy of the screen it uses, also in an array.
     */
    private function captured(array $variables): array
    {
        return array_map($this->withCopies(...), $this->hook === null ? $variables : ($this->hook)($variables));
    }

    private function withCopies(mixed $value): mixed
    {
        if ($value instanceof Closure) {
            return $this->closure($value);
        }

        if ($value instanceof NativeComponent) {
            return $this->of($value);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                // A write by reference would reach the array of the
                // app, and an array can only hold itself by one.
                if ((is_array($item) || is_object($item)) && ReflectionReference::fromArrayElement($value, $key) === null) {
                    $value[$key] = $this->withCopies($item);
                }
            }
        }

        return $value;
    }

    /** The closure, bound to the copy of the screen that it uses, if it uses one. */
    private function closure(Closure $closure): Closure
    {
        if (! isset($this->copies[$closure])) {
            $bound = $this->takenBy($closure);
            $copy = $bound instanceof NativeComponent ? $this->of($bound) : $bound;
            $goes = $copy === $bound ? $closure : $closure->bindTo($copy);

            $this->copies[$closure] = $this->copies[$goes] = $goes;
            $this->bound[$goes] = $copy;
        }

        return $this->copies[$closure];
    }

    /**
     * The copy of a screen, made without its constructor. The serializer of
     * Laravel looks through an object before serialize() asks it for its
     * state, so that which stays behind should not be on it any more.
     */
    private function of(NativeComponent $screen): NativeComponent
    {
        if (! isset($this->copies[$screen])) {
            $copy = (new ReflectionClass($screen))->newInstanceWithoutConstructor();

            $this->copies[$screen] = $copy;
            $this->taken[spl_object_id($copy)] = $copy;

            foreach (self::state($screen) as $key => $value) {
                $property = self::property($screen, $key);
                $value = $this->withCopies($value);

                // The cast read it past any get hook, so it is written past any set hook.
                PHP_VERSION_ID >= 80400 ? $property->setRawValue($copy, $value) : $property->setValue($copy, $value);
            }
        }

        return $this->copies[$screen];
    }

    /**
     * The `$this` that a closure takes along, or null if it needs none. A use in
     * a nested function counts, which Laravel skips, and so does a `static::`
     * that a subclass inherited, as it is the object that tells its class.
     */
    private function takenBy(Closure $closure): ?object
    {
        if (! isset($this->bound[$closure])) {
            $code = new ReflectionClosure($closure);
            $bound = $code->getClosureThis();
            $text = '';

            foreach ($bound === null ? [] : PhpToken::tokenize('<?php '.$code->getCode()) as $token) {
                $text .= $token->isIgnorable() || $token->is(T_CONSTANT_ENCAPSED_STRING) ? ' ' : $token->text;
            }

            $inherited = $code->getClosureScopeClass()?->name === get_debug_type($bound) ? '' : '|\b(static|self|parent)\s*::|\b(new|instanceof)\s+(static|self|parent)\b';

            $this->bound[$closure] = preg_match("/\\\$this\\b{$inherited}/i", $text) === 1 ? $bound : null;
        }

        return $this->bound[$closure];
    }

    /** Whether a property of a screen goes along: the app declares it, or it says what the screen was opened with. */
    private static function goes(ReflectionProperty $property): bool
    {
        return is_a(NativeComponent::class, $property->class, true)
            ? in_array($property->name, self::OPENED_WITH, true)
            : $property->getAttributes(StaysBehind::class) === [];
    }

    /** The property behind a key of an array cast, which has the class of a private one in it. */
    private static function property(object $object, int|string $key): ReflectionProperty
    {
        preg_match('/^(?:\0(.+)\0)?(.*)$/s', (string) $key, $part);

        $property = new ReflectionProperty(in_array($part[1], ['', '*'], true) ? $object : $part[1], $part[2]);

        // Only the class that declares a readonly property may write it.
        return $property->isDefault() ? new ReflectionProperty($property->class, $property->name) : $property;
    }
}
