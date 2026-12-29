<?php

namespace Native\Mobile\Edge\Functions;

use Closure;
use InvalidArgumentException;
use Native\Mobile\Edge\SharedValue;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use Throwable;
use TypeError;

/**
 * Translates a PHP function to an `Expression`, for `SharedValue::map()` and
 * `SharedValue::derive()`.
 *
 * It goes through the source as PHP would. What doesn't depend on a shared
 * value is worked out on the way, with PHP's own rules, so only the rest is
 * left for native. That has no way to jump, so both sides of an `if` are
 * worked out and the condition picks one. None of it does anything but sums.
 *
 * In here, anything that isn't an `Expression` is a value of PHP's.
 *
 * @internal
 */
final class FunctionCompiler
{
    /** How deep functions can call each other. */
    private const DEEPEST = 32;

    /** How many statements one function can go through. */
    private const LONGEST = 5000;

    /** PHP functions of one number that are a step of the same name. */
    private const STEPS = ['abs', 'sqrt', 'exp', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'floor', 'ceil'];

    /** The other PHP functions it knows, and how many arguments each takes. */
    private const FUNCTIONS = [
        'min' => [1, PHP_INT_MAX], 'max' => [1, PHP_INT_MAX], 'round' => [1, 2], 'log' => [1, 2], 'log10' => [1, 1],
        'pow' => [2, 2], 'fmod' => [2, 2], 'intdiv' => [2, 2], 'fdiv' => [2, 2], 'atan2' => [2, 2], 'hypot' => [2, 2],
        'deg2rad' => [1, 1], 'rad2deg' => [1, 1], 'pi' => [0, 0], 'count' => [1, 1], 'floatval' => [1, 1],
        'intval' => [1, 1], 'boolval' => [1, 1],
    ];

    /** What a SharedValue can be asked for in a function, besides its value. */
    private const FORMULAS = ['interpolate', 'clamp', 'multiply', 'add', 'subtract', 'divide', 'min', 'max', 'map'];

    /** @var array<string, mixed> The variables, as far as the function has come. */
    private array $variables = [];

    /** How many statements it has gone through. An `if` with a `return` in it goes through all after it twice. */
    private int $statements = 0;

    /** @param class-string|null $called what `static` stands for in it */
    private function __construct(
        private readonly ReflectionFunctionAbstract $function,
        private readonly ?FunctionSource $source,
        private readonly ?object $this_,
        private readonly ?string $called,
        private readonly int $depth,
    ) {}

    /**
     * @param  list<SharedValue>  $values  what the function is called with
     */
    public static function compile(Closure $function, array $values = []): Expression
    {
        $reflection = new ReflectionFunction($function);
        $result = self::call($reflection, array_map(fn (SharedValue $value) => $value->expression(), $values), $function, $values);

        return Expression::step('finite', (new self($reflection, null, null, null, 0))->result($result));
    }

    /** What the whole function gives, where a number that isn't finite is 0. */
    private function result(mixed $value, ?Syntax $at = null): Expression
    {
        return $this->number(is_float($value) && ! is_finite($value) ? 0.0 : $value, $at);
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     * @param  Closure|null  $running  the function itself, to try out when more than one is written on its line
     * @param  list<SharedValue>  $values  what to call that with
     */
    private static function call(ReflectionFunctionAbstract $function, array $arguments, ?Closure $running = null, array $values = [], ?object $this_ = null, ?string $called = null, int $depth = 0): mixed
    {
        if ($depth > self::DEEPEST) {
            throw new InvalidArgumentException("{$function->getName()}() calls itself, which can't run on the UI thread.");
        }

        if ($function->isInternal()) {
            return (new self($function, null, null, null, $depth))->builtin($function->getName(), $arguments, null);
        }

        $this_ ??= $function->getClosureThis();
        $called = $this_ === null ? $called ?? self::calledClass($function) : $this_::class;
        [$source, $written] = FunctionSource::find($function);

        if (count($written) === 1) {
            return (new self($function, $source, $this_, $called, $depth))->run($written[0], $arguments);
        }

        return self::pick($function, $source, $written, $arguments, $running, $values, $this_, $called, $depth);
    }

    /** @return class-string|null null as well where PHP can't tell yet, which has `static` refused */
    private static function calledClass(ReflectionFunctionAbstract $function): ?string
    {
        return method_exists($function, 'getClosureCalledClass') ? $function->getClosureCalledClass()?->getName() : null;
    }

    /**
     * The one of several functions on a line that does what the running one
     * does. Two that do the same for every number tried are only told apart
     * when it matters, and then not at all: guessing would be worse.
     *
     * @param  list<FunctionParser>  $written
     */
    private static function pick(ReflectionFunctionAbstract $function, FunctionSource $source, array $written, array $arguments, ?Closure $running, array $values, ?object $this_, ?string $called, int $depth): mixed
    {
        $results = [];
        $unclear = null;

        foreach ($written as $parsed) {
            try {
                $compiler = new self($function, $source, $this_, $called, $depth);
                $result = $compiler->run($parsed, $arguments);
                $result = $running === null ? $compiler->number($result, $parsed->body) : $compiler->result($result, $parsed->body);
                $results[$result->key()] = $result;
            } catch (InvalidArgumentException $exception) {
                $unclear ??= $exception;
            }
        }

        if ($running !== null && $unclear === null && count($results) > 1) {
            $results = self::agreeing($running, $results, $values);
        }

        if (count($results) === 1 && $unclear === null) {
            return reset($results);
        }

        if ($results === [] && $unclear !== null) {
            throw $unclear;
        }

        throw new InvalidArgumentException("There is more than one function on line {$function->getStartLine()} of {$function->getFileName()}. Put each on a line of its own."
            .($unclear === null ? '' : " One of them can't run there: {$unclear->getMessage()}"), previous: $unclear);
    }

    /**
     * @param  array<string, Expression>  $results
     * @param  list<SharedValue>  $values
     * @return array<string, Expression>
     */
    private static function agreeing(Closure $running, array $results, array $values): array
    {
        $programs = array_map(fn (Expression $result) => new Program(Expression::step('finite', $result)), $results);
        $sources = [];

        foreach ($programs as $program) {
            foreach ($program->values() as $value) {
                $sources[$value->id] = $value;
            }
        }

        foreach ([0.0, 0.37, -0.61, 1.0, -1.0, 7.3, -11.9, 53.0, -71.7, 128.4, -240.2, 391.6, -777.7, 1234.5, -5678.9] as $at) {
            try {
                [$real, $outcomes] = SharedValue::probe(
                    array_values($sources),
                    $at,
                    fn () => $running(...array_map(fn (SharedValue $value) => $value->value(), $values)),
                    $programs,
                );
            } catch (Throwable) {
                continue;
            }

            foreach ($outcomes as $key => $outcome) {
                if (abs($outcome - (float) $real) > 1e-6 * max(1, abs($outcome))) {
                    unset($results[$key], $programs[$key]);
                }
            }
        }

        return $results;
    }

    /** @param array<int|string, mixed> $arguments */
    private function run(FunctionParser $parsed, array $arguments): mixed
    {
        if ($parsed->error !== null) {
            throw $parsed->error;
        }

        foreach ($parsed->parameters as $i => [$name, $default, $type]) {
            $this->variables[$name] = $this->typed($type, match (true) {
                array_key_exists($name, $arguments) => $arguments[$name],
                array_key_exists($i, $arguments) => $arguments[$i],
                $default !== null => $this->evaluate($default),
                default => $this->refuse($parsed->body, "the parameter \${$name}, which nothing is passed for"),
            });
        }

        $this->variables += $this->function->getClosureUsedVariables();

        if ($parsed->isArrow) {
            return $this->typed($parsed->returns, $this->evaluate($parsed->body));
        }

        [$returned, $result] = $this->execute([$parsed->body]);

        if (! $returned) {
            $this->refuse($parsed->body, 'a function that can end without returning a number');
        }

        return $this->typed($parsed->returns, $result);
    }

    /** PHP makes a number what the type of a parameter or function says. */
    private function typed(?string $type, mixed $value): mixed
    {
        return $type !== null && self::isNumber($value) ? $this->cast($type, $value) : $value;
    }

    /**
     * Run statements up to the first `return`.
     *
     * @param  list<Syntax>  $statements
     * @return array{bool, mixed} whether it returned, and what
     */
    private function execute(array $statements): array
    {
        while ($statements !== []) {
            $statement = array_shift($statements);

            if (++$this->statements > self::LONGEST) {
                $this->refuse($statement, 'this many `if`s with a `return` in them');
            }

            if ($statement->kind === 'block') {
                array_unshift($statements, ...$statement->parts);
            } elseif ($statement->kind === 'return') {
                return [true, $this->evaluate($statement->parts[0])];
            } elseif ($statement->kind === 'if') {
                $outcome = $this->branch($statement, $statements);

                if ($outcome !== null) {
                    return $outcome;
                }
            } else {
                $this->evaluate($statement);
            }
        }

        return [false, null];
    }

    /**
     * An `if`. Null when what comes after it is still to be run.
     *
     * @param  list<Syntax>  $rest  what comes after it
     * @return array{bool, mixed}|null
     */
    private function branch(Syntax $if, array $rest): ?array
    {
        [$condition, $then, $else] = $if->parts;
        $condition = $this->read($condition);

        if (! $condition instanceof Expression) {
            return $this->execute([$condition ? $then : $else, ...$rest]);
        }

        // Without a `return` in it, both sides go on together, each variable
        // with the value it has on the side that is picked.
        if (! self::returns($then) && ! self::returns($else)) {
            $before = $this->variables;
            $this->execute([$then]);
            $after = $this->variables;
            $this->variables = $before;
            $this->execute([$else]);
            $this->variables = $this->merge($condition, $after, $this->variables, $if);

            return null;
        }

        $before = $this->variables;
        [$thenReturned, $first] = $this->execute([$then, ...$rest]);
        $this->variables = $before;
        [$elseReturned, $second] = $this->execute([$else, ...$rest]);

        if (! $thenReturned || ! $elseReturned) {
            $this->refuse($if, 'a function that can end without returning a number');
        }

        return [true, $this->choose($condition, $first, $second, $if)];
    }

    private static function returns(Syntax $statement): bool
    {
        return match ($statement->kind) {
            'return' => true,
            'if' => self::returns($statement->parts[1]) || self::returns($statement->parts[2]),
            'block' => array_filter($statement->parts, self::returns(...)) !== [],
            default => false,
        };
    }

    /**
     * One that only one side sets is gone, so using it says so. So is one
     * that isn't a number and differs.
     */
    private function merge(Expression $condition, array $then, array $else, Syntax $at): array
    {
        $merged = [];

        foreach (array_intersect_key($then, $else) as $name => $value) {
            $other = $else[$name];

            if ($value === $other) {
                $merged[$name] = $value;
            } elseif (self::isNumber($value) && self::isNumber($other)) {
                $merged[$name] = $this->choose($condition, $value, $other, $at);
            }
        }

        return $merged;
    }

    private function choose(Expression $condition, mixed $then, mixed $else, Syntax $at): Expression
    {
        $then = $this->number($then, $at);
        $else = $this->number($else, $at);

        if ($condition->op === 'number') {
            return $condition->data != 0 ? $then : $else;
        }

        return $then->key() === $else->key() ? $then : Expression::step('if', $condition, $then, $else);
    }

    /** Where a SharedValue itself would be a mistake that PHP lets pass. */
    private function read(Syntax $syntax): mixed
    {
        $value = $this->evaluate($syntax);

        return $value instanceof SharedValue ? $this->number($value, $syntax) : $value;
    }

    private function evaluate(Syntax $syntax): mixed
    {
        $parts = $syntax->parts;

        return match ($syntax->kind) {
            'literal' => $parts[0],
            'list' => $this->list($syntax),
            'variable' => $this->variable($syntax),
            'name' => $this->named($syntax),
            'assign' => $this->assign($syntax),
            'operator' => $this->operator($syntax),
            'not' => $this->not($this->read($parts[0])),
            'minus' => $this->operate('*', $this->read($parts[0]), -1, $syntax),
            'plus' => $this->read($parts[0]),
            'cast' => $this->cast($parts[0], $this->read($parts[1])),
            'ternary' => $this->ternary($syntax),
            'match' => $this->arms($syntax, $this->evaluate($parts[0]), $parts[1]),
            'item' => $this->item($syntax),
            'property' => $this->property($syntax),
            'static' => $this->staticProperty($syntax),
            'constant' => $this->constant($syntax),
            'call' => $this->functionCall($syntax),
            'method' => $this->methodCall($syntax),
            'static-method' => $this->staticCall($syntax),
            default => $this->refuse($syntax, $syntax->kind),
        };
    }

    private function variable(Syntax $syntax): mixed
    {
        [$name] = $syntax->parts;

        if ($name === 'this') {
            return $this->this_ ?? $this->refuse($syntax, '$this');
        }

        return array_key_exists($name, $this->variables)
            ? $this->variables[$name]
            : $this->refuse($syntax, "\${$name}, which isn't set on every way here,");
    }

    /** A constant. */
    private function named(Syntax $syntax): mixed
    {
        foreach ($this->source->names($syntax->parts[0], 'const') as $name) {
            if (defined($name)) {
                return constant($name);
            }
        }

        $this->refuse($syntax, $syntax->parts[0]);
    }

    private function assign(Syntax $syntax): mixed
    {
        [$to, $operator, $value] = $syntax->parts;

        if ($to->kind !== 'variable' || $to->parts[0] === 'this') {
            $this->refuse($syntax, 'changing anything but a variable of its own');
        }

        $value = $operator === null
            ? $this->evaluate($value)
            : $this->operate($operator, $this->evaluate($to), $this->evaluate($value), $syntax);

        return $this->variables[$to->parts[0]] = $value;
    }

    private function operator(Syntax $syntax): mixed
    {
        [$operator, $left, $right] = $syntax->parts;

        // PHP doesn't look at the right side once the left one settles it.
        if ($operator === '??') {
            return $this->evaluate($left) ?? $this->evaluate($right);
        }

        $and = in_array($operator, ['&&', 'and'], true);

        if (! $and && ! in_array($operator, ['||', 'or'], true)) {
            return $this->operate($operator, $this->evaluate($left), $this->evaluate($right), $syntax);
        }

        $left = $this->read($left);

        if (! $left instanceof Expression) {
            return (bool) $left === $and ? $this->operate($operator, $left, $this->read($right), $syntax) : ! $and;
        }

        // What the right side does to a variable only counts when PHP would
        // have come to it.
        $before = $this->variables;
        $right = $this->read($right);
        $this->variables = $and
            ? $this->merge($left, $this->variables, $before, $syntax)
            : $this->merge($left, $before, $this->variables, $syntax);

        return $this->operate($operator, $left, $right, $syntax);
    }

    private function operate(string $operator, mixed $a, mixed $b, Syntax $at): mixed
    {
        if (! $a instanceof Expression && ! $b instanceof Expression) {
            return $this->constantly($operator, $a, $b, $at);
        }

        if (in_array($operator, ['&&', 'and', '||', 'or', 'xor'], true)) {
            $a = $a instanceof Expression ? $a : (bool) $a;
            $b = $b instanceof Expression ? $b : (bool) $b;
        }

        $a = $this->number($a, $at);
        $b = $this->number($b, $at);

        return match ($operator) {
            '+' => Expression::step('add', $a, $b),
            '-' => Expression::step('sub', $a, $b),
            '*' => Expression::step('mul', $a, $b),
            '/' => Expression::step('div', $a, $b),
            '%' => Expression::step('mod', $this->whole($a), $this->whole($b)),
            '**' => Expression::step('pow', $a, $b),
            '<' => Expression::step('lt', $a, $b),
            '<=' => Expression::step('lte', $a, $b),
            '>' => Expression::step('gt', $a, $b),
            '>=' => Expression::step('gte', $a, $b),
            // There are only floats, so `=== 0` means what `== 0` does.
            '==', '===' => Expression::step('eq', $a, $b),
            '!=', '<>', '!==' => Expression::step('ne', $a, $b),
            '<=>' => Expression::step('sub', Expression::step('gt', $a, $b), Expression::step('lt', $a, $b)),
            '&&', 'and' => Expression::step('and', $a, $b),
            '||', 'or' => Expression::step('or', $a, $b),
            'xor' => Expression::step('ne', $this->not($this->not($a)), $this->not($this->not($b))),
            default => $this->refuse($at, "`{$operator}`"),
        };
    }

    /** Between two values of PHP's. */
    private function constantly(string $operator, mixed $a, mixed $b, Syntax $at): mixed
    {
        // Only whether there is one can be asked of a SharedValue itself.
        if (($a instanceof SharedValue && $b !== null) || ($b instanceof SharedValue && $a !== null)) {
            $this->number($a instanceof SharedValue ? $a : $b, $at);
        }

        if (($operator === '/' && $b == 0) || ($operator === '%' && (int) $b === 0)) {
            return 0;
        }

        try {
            return match ($operator) {
                '+' => $a + $b,
                '-' => $a - $b,
                '*' => $a * $b,
                '/' => $a / $b,
                '%' => (int) $a % (int) $b,
                '**' => $a ** $b,
                '<' => $a < $b,
                '<=' => $a <= $b,
                '>' => $a > $b,
                '>=' => $a >= $b,
                '==' => $a == $b,
                '===' => $a === $b,
                '!=', '<>' => $a != $b,
                '!==' => $a !== $b,
                '<=>' => $a <=> $b,
                '&&', 'and' => $a && $b,
                '||', 'or' => $a || $b,
                'xor' => $a xor $b,
                default => $this->refuse($at, "`{$operator}`"),
            };
        } catch (TypeError $error) {
            $this->refuse($at, lcfirst($error->getMessage()));
        }
    }

    private function not(mixed $value): mixed
    {
        return $value instanceof Expression ? Expression::step('not', $value) : ! $value;
    }

    private function whole(Expression $value): Expression
    {
        return $value->op === 'number' ? Expression::number((float) (int) $value->data) : Expression::step('trunc', $value);
    }

    private function ternary(Syntax $syntax): mixed
    {
        [$condition, $then, $else] = $syntax->parts;
        $condition = $this->read($condition);

        if (! $condition instanceof Expression) {
            return $condition
                ? ($then === null ? $condition : $this->evaluate($then))
                : $this->evaluate($else);
        }

        return $this->either(
            $condition,
            fn () => $then === null ? $condition : $this->evaluate($then),
            fn () => $this->evaluate($else),
            $syntax,
        );
    }

    /** Work out both sides, neither seeing what the other did to a variable. */
    private function either(Expression $condition, Closure $then, Closure $else, Syntax $at): Expression
    {
        $before = $this->variables;
        $first = $then();
        $afterThen = $this->variables;
        $this->variables = $before;
        $second = $else();
        $this->variables = $this->merge($condition, $afterThen, $this->variables, $at);

        return $this->choose($condition, $first, $second, $at);
    }

    /**
     * What a `match` gives, from the arms that are left.
     *
     * @param  list<array{list<Syntax>|null, Syntax}>  $arms
     */
    private function arms(Syntax $match, mixed $subject, array $arms): mixed
    {
        // The default goes last, wherever it's written.
        usort($arms, fn (array $a, array $b) => ($a[0] === null) <=> ($b[0] === null));

        if ($arms === []) {
            $this->refuse($match, 'a match without a default');
        }

        [$options, $body] = array_shift($arms);

        if ($options === null) {
            return $this->evaluate($body);
        }

        $condition = false;

        foreach ($options as $option) {
            $value = $this->evaluate($option);
            // A comparison is 1 or 0 on the UI thread, where `match (true)`
            // wants true. A number is neither true nor false to it.
            $matches = is_bool($subject) && $value instanceof Expression
                ? (self::isTruth($value) ? ($subject ? $value : $this->not($value)) : false)
                : $this->operate('===', $subject, $value, $option);
            $condition = $condition === false ? $matches : $this->operate('||', $condition, $matches, $option);
        }

        if (! $condition instanceof Expression) {
            return $condition ? $this->evaluate($body) : $this->arms($match, $subject, $arms);
        }

        return $this->either($condition, fn () => $this->evaluate($body), fn () => $this->arms($match, $subject, $arms), $match);
    }

    /** Whether PHP has true or false for it, rather than a number. */
    private static function isTruth(Expression $value): bool
    {
        return match ($value->op) {
            'number' => $value->data === 0.0 || $value->data === 1.0,
            'if' => self::isTruth($value->args[1]) && self::isTruth($value->args[2]),
            default => in_array($value->op, ['not', 'lt', 'lte', 'gt', 'gte', 'eq', 'ne', 'and', 'or'], true),
        };
    }

    private function cast(string $type, mixed $value): mixed
    {
        return match ($type) {
            'int' => $value instanceof Expression ? $this->whole($value) : (int) $value,
            'bool' => $value instanceof Expression ? $this->not($this->not($value)) : (bool) $value,
            default => $value instanceof Expression ? $value : (float) $value,
        };
    }

    /** @return array<array-key, mixed> */
    private function list(Syntax $syntax): array
    {
        $list = [];

        foreach ($syntax->parts as [$key, $value]) {
            $key = $key === null ? null : $this->evaluate($key);

            if ($key instanceof Expression) {
                $this->refuse($syntax, 'a key that moves');
            }

            $key === null ? $list[] = $this->evaluate($value) : $list[$key] = $this->evaluate($value);
        }

        return $list;
    }

    private function item(Syntax $syntax): mixed
    {
        [$list, $key] = array_map($this->evaluate(...), $syntax->parts);

        if ($key instanceof Expression) {
            $this->refuse($syntax, 'a key that moves');
        }

        return $list[$key] ?? $this->refuse($syntax, "the item [{$key}], which isn't there,");
    }

    private function property(Syntax $syntax): mixed
    {
        [$object, $name, $nullsafe] = $syntax->parts;
        $object = $this->evaluate($object);

        if ($object === null && $nullsafe) {
            return null;
        }

        if (! is_object($object) || $object instanceof Expression) {
            $this->refuse($syntax, "->{$name} of something that isn't an object");
        }

        return $this->fromInside(fn () => $object->{$name}, $object);
    }

    /** Read what the function itself could, private or not. */
    private function fromInside(Closure $read, ?object $object = null): mixed
    {
        $scope = $this->scope();

        return $scope === null ? $read() : Closure::bind($read, $object, $scope)();
    }

    private function scope(): ?string
    {
        return $this->function instanceof ReflectionMethod
            ? $this->function->getDeclaringClass()->getName()
            : $this->function->getClosureScopeClass()?->getName();
    }

    private function className(Syntax $class): string
    {
        if ($class->kind !== 'name') {
            $value = $this->evaluate($class);

            return is_object($value) && ! $value instanceof Expression ? $value::class : $this->refuse($class, 'this class');
        }

        $scope = $this->scope();

        return match (strtolower($class->parts[0])) {
            'self' => $scope ?? $this->refuse($class, 'self'),
            'static' => $this->called ?? $this->refuse($class, 'static'),
            'parent' => ($scope === null ? false : get_parent_class($scope)) ?: $this->refuse($class, 'parent'),
            default => $this->source->className($class->parts[0]),
        };
    }

    private function constant(Syntax $syntax): mixed
    {
        [$class, $name] = $syntax->parts;
        $class = $this->className($class);

        return strtolower($name) === 'class' ? $class : $this->fromInside(fn () => constant("{$class}::{$name}"));
    }

    private function staticProperty(Syntax $syntax): mixed
    {
        [$class, $name] = $syntax->parts;
        $class = $this->className($class);

        return $this->fromInside(fn () => $class::${$name});
    }

    private function functionCall(Syntax $syntax): mixed
    {
        [$called, $arguments] = $syntax->parts;
        $arguments = array_map($this->evaluate(...), $arguments);

        if ($called->kind !== 'name') {
            $function = $this->evaluate($called);

            return $function instanceof Closure
                ? $this->inline(new ReflectionFunction($function), $arguments, null, $syntax)
                : $this->refuse($syntax, 'calling this');
        }

        foreach ($this->source->names($called->parts[0], 'function') as $name) {
            if (function_exists($name)) {
                return $this->inline(new ReflectionFunction($name), $arguments, null, $syntax);
            }
        }

        $this->refuse($syntax, "{$called->parts[0]}()");
    }

    private function methodCall(Syntax $syntax): mixed
    {
        [$object, $name, $arguments] = $syntax->parts;
        $object = $this->evaluate($object);

        if ($object instanceof SharedValue) {
            return $this->ask($object, $name, $syntax);
        }

        if (! is_object($object) || $object instanceof Expression || ! method_exists($object, $name)) {
            $this->refuse($syntax, "{$name}()");
        }

        // A private method of the class it's written in comes before one of
        // the same name in a class that extends it.
        $scope = $this->scope();
        $own = $scope !== null && $object instanceof $scope && method_exists($scope, $name) ? new ReflectionMethod($scope, $name) : null;

        return $this->inline($own?->isPrivate() ? $own : new ReflectionMethod($object, $name), array_map($this->evaluate(...), $arguments), $object, $syntax);
    }

    private function staticCall(Syntax $syntax): mixed
    {
        [$written, $name, $arguments] = $syntax->parts;
        $class = $this->className($written);
        // These three keep to the class that was called.
        $forwards = $written->kind === 'name' && in_array(strtolower($written->parts[0]), ['self', 'static', 'parent'], true);

        if (is_a($class, SharedValue::class, true) && in_array($name, ['keyboard', 'tiltX', 'tiltY'], true)) {
            return SharedValue::{$name}();
        }

        if (! method_exists($class, $name)) {
            $this->refuse($syntax, "{$name}()");
        }

        return $this->inline(
            new ReflectionMethod($class, $name),
            array_map($this->evaluate(...), $arguments),
            $this->this_ instanceof $class ? $this->this_ : null,
            $syntax,
            $forwards ? $this->called : $class,
        );
    }

    private function ask(SharedValue $value, string $name, Syntax $syntax): mixed
    {
        if ($name === 'value') {
            return $value->expression();
        }

        if (! in_array($name, self::FORMULAS, true)) {
            $this->refuse($syntax, "{$name}() of a SharedValue");
        }

        $arguments = array_map($this->evaluate(...), $syntax->parts[2]);

        array_walk_recursive($arguments, fn (mixed $argument) => $argument instanceof Expression
            ? $this->refuse($syntax, "a number that moves in {$name}() (give it the SharedValue)")
            : null);

        return $value->{$name}(...$arguments);
    }

    /** Another function of the app's, translated in place. */
    private function inline(ReflectionFunctionAbstract $function, array $arguments, ?object $this_, Syntax $at, ?string $called = null): mixed
    {
        if ($function->isInternal()) {
            return $function instanceof ReflectionMethod
                ? $this->refuse($at, "{$function->getName()}()")
                : $this->builtin($function->getName(), $arguments, $at);
        }

        return self::call($function, $arguments, this_: $this_, called: $called, depth: $this->depth + 1);
    }

    /** @param array<int|string, mixed> $arguments */
    private function builtin(string $name, array $arguments, ?Syntax $at): mixed
    {
        $known = in_array($name, self::STEPS, true) ? [1, 1] : self::FUNCTIONS[$name] ?? null;

        if ($known === null || ! array_is_list($arguments) || count($arguments) < $known[0] || count($arguments) > $known[1]) {
            $this->refuse($at, $known === null ? "{$name}()" : "{$name}() with these arguments");
        }

        if (in_array($name, ['min', 'max'], true) && count($arguments) === 1 && is_array($arguments[0]) && $arguments[0] !== []) {
            $arguments = array_values($arguments[0]);
        }

        foreach ($arguments as $argument) {
            if ($argument instanceof SharedValue) {
                $this->number($argument, $at);
            }
        }

        $moves = array_filter($arguments, fn (mixed $argument) => $argument instanceof Expression) !== [];

        if (! $moves) {
            return $name === 'intdiv' && $arguments[1] == 0 ? 0 : $name(...$arguments);
        }

        if ($name === 'count') {
            $this->refuse($at, 'count() of a number');
        }

        $numbers = array_map(fn (mixed $argument) => $this->number($argument, $at), $arguments);
        [$a, $b] = [$numbers[0], $numbers[1] ?? null];

        return match ($name) {
            'min', 'max' => array_reduce(array_slice($numbers, 1), fn (Expression $so, Expression $next) => Expression::step($name, $so, $next), $a),
            'round' => $this->round($a, $b, $at),
            'log' => $b === null ? Expression::step('log', $a) : Expression::step('div', Expression::step('log', $a), Expression::step('log', $b)),
            'log10' => Expression::step('div', Expression::step('log', $a), M_LN10),
            'pow' => Expression::step('pow', $a, $b),
            'fmod' => Expression::step('mod', $a, $b),
            'fdiv' => Expression::step('div', $a, $b),
            'intdiv' => Expression::step('trunc', Expression::step('div', $this->whole($a), $this->whole($b))),
            'atan2' => Expression::step('atan2', $a, $b),
            'hypot' => Expression::step('sqrt', Expression::step('add', Expression::step('mul', $a, $a), Expression::step('mul', $b, $b))),
            'deg2rad' => Expression::step('mul', $a, M_PI / 180),
            'rad2deg' => Expression::step('mul', $a, 180 / M_PI),
            'floatval' => $a,
            'intval' => $this->whole($a),
            'boolval' => $this->not($this->not($a)),
            default => Expression::step($name, $a),
        };
    }

    private function round(Expression $a, ?Expression $digits, ?Syntax $at): Expression
    {
        if ($digits === null) {
            return Expression::step('round', $a);
        }

        if ($digits->op !== 'number') {
            $this->refuse($at, 'rounding to a number of digits that moves');
        }

        $by = 10.0 ** $digits->data;

        return Expression::step('div', Expression::step('round', Expression::step('mul', $a, $by)), $by);
    }

    private function number(mixed $value, ?Syntax $at): Expression
    {
        if ($value instanceof Expression) {
            return $value;
        }

        if (self::isNumber($value)) {
            return Expression::number((float) $value);
        }

        $this->refuse($at, match (true) {
            $value instanceof SharedValue => 'a SharedValue itself (read it with `->value()`)',
            is_float($value) => 'a number that isn\'t finite',
            default => 'a value of type '.get_debug_type($value).' where a number has to be',
        });
    }

    private static function isNumber(mixed $value): bool
    {
        return $value instanceof Expression || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value));
    }

    private function refuse(?Syntax $at, string $what): never
    {
        throw FunctionParser::refusal($what, $at?->line, (string) $this->function->getFileName());
    }
}
