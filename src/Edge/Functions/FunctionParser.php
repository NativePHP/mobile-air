<?php

namespace Native\Mobile\Edge\Functions;

use InvalidArgumentException;
use PhpToken;

/**
 * Reads one function: the part of PHP that can run on the UI thread, and no
 * more. A parser for all of PHP is nearly a hundred classes, which takes a
 * phone a third of a second to load; this is one.
 *
 * @internal
 */
final class FunctionParser
{
    /** The operators between two things, from the loosest to the tightest. */
    private const LEVELS = [
        'or' => 1, 'xor' => 2, 'and' => 3,
        // 4 is an assignment, which sees to itself, and 5 is `? :`.
        '??' => 6, '||' => 7, '&&' => 8,
        '==' => 12, '!=' => 12, '<>' => 12, '===' => 12, '!==' => 12, '<=>' => 12,
        '<' => 13, '<=' => 13, '>' => 13, '>=' => 13,
        '+' => 16, '-' => 16, '*' => 17, '/' => 17, '%' => 17,
        '**' => 21,
    ];

    private const TERNARY = 5;

    /** How tight `!`, and a sign or a cast, hold what comes after them. */
    private const NOT = 18;

    private const SIGN = 20;

    /** Operators of PHP that aren't sums. Without them the end of an expression would go unnoticed. */
    private const OTHERS = ['.', '&', '|', '^', '<<', '>>', '|>', 'instanceof', '++', '--'];

    private const LOOPS = ['for', 'foreach', 'while', 'do'];

    public readonly ?string $name;

    public readonly bool $isArrow;

    /** @var list<array{string, Syntax|null, string|null}> The parameters, with their defaults and types. */
    public array $parameters = [];

    /** The type it returns. */
    public ?string $returns = null;

    /** @var list<string> What a closure takes along with `use`. */
    public array $uses = [];

    /** @var array<string, true> Every variable in it. */
    public array $variables = [];

    /** @var array<string, true> Those it sets itself. */
    public array $assigned = [];

    /** Why it can't be read, once that has turned out. */
    public ?InvalidArgumentException $error = null;

    /** An expression for an arrow function, otherwise a list of statements. */
    public Syntax $body;

    /**
     * @param  list<PhpToken>  $tokens  without spaces and comments
     * @param  int  $at  where `fn` or `function` is
     */
    public function __construct(
        private readonly array $tokens,
        private int $at,
        private readonly string $file,
    ) {
        $this->isArrow = $this->take()->id === T_FN;
        $this->accept('&');
        $this->name = $this->is('(') ? null : $this->take()->text;

        try {
            $this->signature();
            $this->body = $this->isArrow ? $this->expression() : $this->block();
        } catch (InvalidArgumentException $error) {
            $this->error = $error;
        }
    }

    private function signature(): void
    {
        $this->expect('(');

        while (! $this->accept(')')) {
            $type = '';

            while (! $this->peek()->is(T_VARIABLE)) {
                if ($this->is('&') || $this->is('...') || $this->is('#[')) {
                    $this->refuse('this parameter');
                }

                $type .= $this->take()->text;
            }

            $this->parameters[] = [substr($this->take()->text, 1), $this->accept('=') ? $this->expression() : null, self::number($type)];
            $this->accept(',');
        }

        if ($this->accept('use')) {
            $this->expect('(');

            while (! $this->accept(')')) {
                if (! $this->peek()->is(T_VARIABLE)) {
                    $this->refuse('taking a variable along by reference');
                }

                $this->uses[] = substr($this->take()->text, 1);
                $this->accept(',');
            }
        }

        $type = '';

        while (! $this->is($this->isArrow ? '=>' : '{')) {
            if ($this->is(';')) {
                $this->refuse('a function without a body');
            }

            $type .= $this->take()->text;
        }

        $this->returns = self::number(ltrim($type, ':'));

        if ($this->isArrow) {
            $this->take();
        }
    }

    /** The type as a cast, for one that makes a number another. */
    private static function number(string $type): ?string
    {
        $type = strtolower(ltrim($type, '?'));

        return in_array($type, ['int', 'bool', 'float'], true) ? $type : null;
    }

    /** `block`: statements. */
    private function block(): Syntax
    {
        $line = $this->peek()->line;
        $this->expect('{');
        $statements = [];

        while (! $this->accept('}')) {
            $statements[] = $this->statement();
        }

        return new Syntax('block', $line, $statements);
    }

    /** `return`: an expression. `if`: a condition and two statements. */
    private function statement(): Syntax
    {
        $token = $this->peek();

        if ($this->is('{')) {
            return $this->block();
        }

        if ($this->accept(';')) {
            return new Syntax('block', $token->line);
        }

        if ($this->accept('if')) {
            return $this->if($token->line);
        }

        if ($this->accept('return')) {
            if ($this->is(';')) {
                $this->refuse('returning nothing');
            }

            $statement = new Syntax('return', $token->line, [$this->expression()]);
        } else {
            if (in_array(strtolower($token->text), self::LOOPS, true)) {
                $this->refuse('a loop');
            }

            $statement = $this->expression();
        }

        $this->expect(';');

        return $statement;
    }

    private function if(int $line): Syntax
    {
        $this->expect('(');
        $condition = $this->expression();
        $this->expect(')');

        if ($this->is(':')) {
            $this->refuse('an if with a colon');
        }

        $then = $this->statement();
        $next = $this->peek()->line;

        return new Syntax('if', $line, [$condition, $then, match (true) {
            $this->accept('elseif') => $this->if($next),
            $this->accept('else') => $this->statement(),
            default => new Syntax('block', $line),
        }]);
    }

    /**
     * An expression of operators that hold at least as tight as `$level`.
     *
     * `operator`: its name, and both sides. `ternary`: a condition, what it
     * gives when true (null for the condition itself), and when false.
     */
    private function expression(int $level = 0): Syntax
    {
        $left = $this->operand();

        while (true) {
            $token = $this->peek();
            $operator = strtolower($token->text);

            if ($operator === '?' && $level <= self::TERNARY) {
                $this->take();
                $then = $this->is(':') ? null : $this->expression();
                $this->expect(':');
                $left = new Syntax('ternary', $token->line, [$left, $then, $this->expression(self::TERNARY + 1)]);

                continue;
            }

            if (in_array($operator, self::OTHERS, true)) {
                $this->refuse("`{$operator}`");
            }

            $own = self::LEVELS[$operator] ?? null;

            if ($own === null || $own < $level) {
                return $left;
            }

            $this->take();
            // These two start with what is on their right.
            $right = $this->expression($operator === '**' || $operator === '??' ? $own : $own + 1);
            $left = new Syntax('operator', $token->line, [$operator, $left, $right]);
        }
    }

    /**
     * What an operator works on, with the signs before it.
     *
     * `not`, `minus`, `plus`: an expression. `cast`: `int`, `float` or
     * `bool`, and an expression.
     */
    private function operand(): Syntax
    {
        $token = $this->peek();
        $cast = match ($token->id) {
            T_INT_CAST => 'int',
            T_DOUBLE_CAST => 'float',
            T_BOOL_CAST => 'bool',
            default => null,
        };

        if ($cast !== null) {
            $this->take();

            return new Syntax('cast', $token->line, [$cast, $this->expression(self::SIGN)]);
        }

        return match (true) {
            $this->accept('!') => new Syntax('not', $token->line, [$this->expression(self::NOT)]),
            $this->accept('-') => new Syntax('minus', $token->line, [$this->expression(self::SIGN)]),
            $this->accept('+') => new Syntax('plus', $token->line, [$this->expression(self::SIGN)]),
            default => $this->reach($this->atom()),
        };
    }

    /**
     * `literal`: a value. `list`: pairs of a key, or null, and an expression.
     * `variable`: its name. `name`: a class, function or constant.
     */
    private function atom(): Syntax
    {
        $token = $this->peek();
        $line = $token->line;

        if ($this->accept('(')) {
            $inside = $this->expression();
            $this->expect(')');

            return $inside;
        }

        if ($this->accept('[')) {
            return new Syntax('list', $line, $this->list());
        }

        if ($this->accept('match')) {
            return $this->match($line);
        }

        $syntax = match ($token->id) {
            T_LNUMBER => new Syntax('literal', $line, [self::integer($token->text)]),
            T_DNUMBER => new Syntax('literal', $line, [self::float($token->text)]),
            T_CONSTANT_ENCAPSED_STRING => new Syntax('literal', $line, [$this->string($token->text)]),
            T_VARIABLE => new Syntax('variable', $line, [substr($token->text, 1)]),
            T_STRING, T_STATIC, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE => new Syntax('name', $line, [$token->text]),
            T_NEW => $this->refuse('making an object'),
            T_FN, T_FUNCTION => $this->refuse('a function written inside another'),
            default => $this->refuse("`{$token->text}`"),
        };

        if ($syntax->kind === 'variable') {
            $this->variables[$syntax->parts[0]] = true;
        }

        $this->take();

        return $syntax;
    }

    /**
     * What follows on something: a property, an item, a call.
     *
     * `property`: an object, its name, and whether that can be null. `item`:
     * a list and a key. `call`: what is called, and the arguments. `method`:
     * an object, its name and the arguments. `static-method`, `static` and
     * `constant` the same for a class. `assign`: to what, the operator or
     * null, and an expression.
     */
    private function reach(Syntax $so): Syntax
    {
        while (true) {
            $token = $this->peek();
            $line = $token->line;

            if ($this->accept('[')) {
                $key = $this->is(']') ? $this->refuse('adding to a list') : $this->expression();
                $this->expect(']');
                $so = new Syntax('item', $line, [$so, $key]);
            } elseif ($this->accept('(')) {
                $so = new Syntax('call', $line, [$so, $this->arguments()]);
            } elseif ($token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                $this->take();
                $name = $this->identifier();
                $so = $this->accept('(')
                    ? new Syntax('method', $line, [$so, $name, $this->arguments()])
                    : new Syntax('property', $line, [$so, $name, $token->id === T_NULLSAFE_OBJECT_OPERATOR]);
            } elseif ($this->accept('::')) {
                if ($this->peek()->is(T_VARIABLE)) {
                    $so = new Syntax('static', $line, [$so, substr($this->take()->text, 1)]);
                } else {
                    $name = $this->identifier();
                    $so = $this->accept('(')
                        ? new Syntax('static-method', $line, [$so, $name, $this->arguments()])
                        : new Syntax('constant', $line, [$so, $name]);
                }
            } elseif ($token->text === '=' || in_array($token->id, [T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_MOD_EQUAL, T_POW_EQUAL], true)) {
                $this->take();

                if ($so->kind === 'variable') {
                    $this->assigned[$so->parts[0]] = true;
                }

                // Holds whatever comes after it, wherever it stands.
                return new Syntax('assign', $line, [$so, rtrim($token->text, '=') ?: null, $this->expression(self::LEVELS['and'] + 1)]);
            } else {
                return $so;
            }
        }
    }

    private function identifier(): string
    {
        if (preg_match('/^[a-z_]\w*$/i', $this->peek()->text) !== 1) {
            $this->refuse('a name that is worked out');
        }

        return $this->take()->text;
    }

    /** @return array<int|string, Syntax> */
    private function arguments(): array
    {
        $arguments = [];

        while (! $this->accept(')')) {
            if ($this->is('...')) {
                $this->refuse('this argument');
            }

            $name = $this->tokens[$this->at + 1]->text === ':' && $this->peek()->is(T_STRING) ? $this->take()->text : null;

            if ($name !== null) {
                $this->take();
                $arguments[$name] = $this->expression();
            } else {
                $arguments[] = $this->expression();
            }

            if (! $this->is(')')) {
                $this->expect(',');
            }
        }

        return $arguments;
    }

    /** @return list<array{Syntax|null, Syntax}> */
    private function list(): array
    {
        $items = [];

        while (! $this->accept(']')) {
            if ($this->is('...') || $this->is('&')) {
                $this->refuse('this in a list');
            }

            $value = $this->expression();
            $items[] = $this->accept('=>') ? [$value, $this->expression()] : [null, $value];

            if (! $this->is(']')) {
                $this->expect(',');
            }
        }

        return $items;
    }

    /** `match`: an expression, and pairs of what it can be (null for the default) and an expression. */
    private function match(int $line): Syntax
    {
        $this->expect('(');
        $subject = $this->expression();
        $this->expect(')');
        $this->expect('{');
        $arms = [];

        while (! $this->accept('}')) {
            $options = [];

            if ($this->accept('default')) {
                $options = null;
                $this->accept(',');
                $this->expect('=>');
            } else {
                while (! $this->accept('=>')) {
                    $options[] = $this->expression();

                    if (! $this->is('=>')) {
                        $this->expect(',');
                    }
                }
            }

            $arms[] = [$options, $this->expression()];

            if (! $this->is('}')) {
                $this->expect(',');
            }
        }

        return new Syntax('match', $line, [$subject, $arms]);
    }

    private static function integer(string $text): int
    {
        $text = strtolower(str_replace('_', '', $text));

        return (int) match (true) {
            str_starts_with($text, '0x') => hexdec($text),
            str_starts_with($text, '0b') => bindec($text),
            str_starts_with($text, '0') => octdec(ltrim($text, '0o')),
            default => $text,
        };
    }

    /** A whole number too big for an integer is one of these too. */
    private static function float(string $text): float
    {
        $text = strtolower(str_replace('_', '', $text));

        return (float) match (true) {
            str_starts_with($text, '0x') => hexdec($text),
            str_starts_with($text, '0b') => bindec($text),
            default => $text,
        };
    }

    private function string(string $text): string
    {
        $inside = substr($text, 1, -1);

        if (! str_contains($inside, '\\')) {
            return $inside;
        }

        return $text[0] === "'"
            ? strtr($inside, ['\\\\' => '\\', "\\'" => "'"])
            : $this->refuse('a string with a backslash in it');
    }

    private function peek(): PhpToken
    {
        return $this->tokens[$this->at] ?? $this->refuse('a function without an end');
    }

    private function take(): PhpToken
    {
        $token = $this->peek();
        $this->at++;

        return $token;
    }

    private function is(string $text): bool
    {
        $token = $this->peek();

        // Not a string or a variable that happens to read the same.
        return strcasecmp($token->text, $text) === 0;
    }

    private function accept(string $text): bool
    {
        if (! $this->is($text)) {
            return false;
        }

        $this->at++;

        return true;
    }

    private function expect(string $text): void
    {
        if (! $this->accept($text)) {
            $this->refuse("`{$this->peek()->text}`");
        }
    }

    private function refuse(string $what): never
    {
        throw self::refusal($what, $this->tokens[min($this->at, count($this->tokens) - 1)]->line, $this->file);
    }

    public static function refusal(string $what, ?int $line, string $file): InvalidArgumentException
    {
        return new InvalidArgumentException("This function can't run on the UI thread, which only does sums: it can't do {$what}"
            .($line !== null && $file !== '' ? " (line {$line} of {$file})" : '')
            .'. Work it out before, and use the result in the function.');
    }
}
