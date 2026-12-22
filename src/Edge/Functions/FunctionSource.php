<?php

namespace Native\Mobile\Edge\Functions;

use InvalidArgumentException;
use PhpToken;
use ReflectionFunctionAbstract;

/**
 * Finds the source of a function that is already running.
 *
 * PHP only knows the line a closure starts on, so more than one can turn up
 * for closures on the same line.
 *
 * @internal
 */
final class FunctionSource
{
    /** @var array<string, self> By file. */
    private static array $files = [];

    /** @var list<PhpToken> Without spaces and comments. */
    private array $tokens;

    /** @var array<int, list<int>> Where the functions are, by line. */
    private array $functions = [];

    /** @var array<int, list<FunctionParser>> Those that were asked for, by line. */
    private array $parsed = [];

    private string $namespace = '';

    /** @var array<string, array<string, string>> What `use` brings in, as short name => full name, for classes, functions and constants. */
    private array $imports = ['class' => [], 'function' => [], 'const' => []];

    private function __construct(private readonly string $file, private readonly int $changed)
    {
        $this->tokens = array_values(array_filter(
            PhpToken::tokenize((string) file_get_contents($file)),
            fn (PhpToken $token) => ! $token->isIgnorable(),
        ));

        $inside = 0;

        foreach ($this->tokens as $i => $token) {
            if ($token->text === '{' || $token->text === '}') {
                $inside += $token->text === '{' ? 1 : -1;
            } elseif (($token->id === T_CLASS && ($this->tokens[$i - 1]->id ?? null) !== T_DOUBLE_COLON) || $token->id === T_TRAIT || $token->id === T_ENUM) {
                // A `use` from here on is a trait, or belongs to a closure.
                $inside += 1000;
            } elseif ($token->id === T_NAMESPACE) {
                $this->namespace = $this->tokens[$i + 1]->is([T_STRING, T_NAME_QUALIFIED]) ? $this->tokens[$i + 1]->text : '';
            } elseif ($token->id === T_USE && $inside < 1000 && ($this->tokens[$i - 1]->text ?? '') !== ')') {
                $this->import($i + 1);
            } elseif ($token->id === T_FN || $token->id === T_FUNCTION) {
                $this->functions[$token->line][] = $i;
            }
        }
    }

    /** @return array{self, list<FunctionParser>} */
    public static function find(ReflectionFunctionAbstract $function): array
    {
        $file = $function->getFileName();

        if ($file === false || ! is_file($file)) {
            throw new InvalidArgumentException("The source of {$function->getName()}() can't be read, so it can't run on the UI thread.");
        }

        clearstatcache(true, $file);
        $changed = (int) filemtime($file);

        if ((self::$files[$file] ?? null)?->changed !== $changed) {
            self::$files[$file] = new self($file, $changed);
        }

        $source = self::$files[$file];
        // Reflection says it's a closure for `$this->curve(...)` too.
        $name = str_contains($function->getName(), '{closure') ? null : $function->getShortName();
        $found = array_values(array_filter($source->on((int) $function->getStartLine()), fn (FunctionParser $parsed) => $parsed->name === $name));

        if ($found === []) {
            throw new InvalidArgumentException("The source of the function on line {$function->getStartLine()} of {$file} can't be found, so it can't run on the UI thread.");
        }

        if (count($found) > 1) {
            $found = array_values(array_filter($found, fn (FunctionParser $parsed) => self::looksLike($parsed, $function))) ?: $found;
        }

        return [$source, $found];
    }

    /** @return list<FunctionParser> */
    private function on(int $line): array
    {
        return $this->parsed[$line] ??= array_map(
            fn (int $at) => new FunctionParser($this->tokens, $at, $this->file),
            $this->functions[$line] ?? [],
        );
    }

    /** The names of the parameters, and of what it takes along. */
    private static function looksLike(FunctionParser $parsed, ReflectionFunctionAbstract $function): bool
    {
        $parameters = array_column($parsed->parameters, 0);

        if ($parameters !== array_map(fn ($parameter) => $parameter->getName(), $function->getParameters())) {
            return false;
        }

        if ($parsed->isArrow && $parsed->error !== null) {
            return true;
        }

        $taken = array_keys($function->getClosureUsedVariables());

        if (! $parsed->isArrow) {
            return array_diff($taken, $parsed->uses) === [] && array_diff($parsed->uses, $taken) === [];
        }

        // An arrow function takes along what it uses, if there is one. What
        // it sets itself may or may not be there.
        $variables = array_keys($parsed->variables);
        $others = array_diff($variables, array_keys($parsed->assigned), $parameters, ['this']);

        return array_diff($taken, $variables) === [] && array_diff($others, $taken) === [];
    }

    /** `use A\B;`, `use A\B as C, D;`, `use function A\{b, c as d};` */
    private function import(int $at): void
    {
        $kind = match ($this->tokens[$at]->id) {
            T_FUNCTION => 'function',
            T_CONST => 'const',
            default => 'class',
        };
        $at += $kind === 'class' ? 0 : 1;
        $group = '';
        $name = '';
        $as = null;

        for (; isset($this->tokens[$at]); $at++) {
            $token = $this->tokens[$at];

            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $name = $token->text;
            } elseif ($token->id === T_AS) {
                $as = $this->tokens[++$at]->text;
            } elseif ($token->text === '{') {
                $group = $name.'\\';
                $name = '';
            } elseif (in_array($token->text, [',', ';', '}'], true)) {
                if ($name !== '') {
                    $full = ltrim($group.$name, '\\');
                    $short = $as ?? substr((string) strrchr('\\'.$full, '\\'), 1);
                    $this->imports[$kind][$kind === 'const' ? $short : strtolower($short)] = $full;
                }

                $name = '';
                $as = null;

                if ($token->text === ';') {
                    return;
                }
            }
        }
    }

    public function className(string $name): string
    {
        [$first, $rest] = explode('\\', $name, 2) + [1 => null];

        if ($name[0] === '\\') {
            return substr($name, 1);
        }

        if (strcasecmp($first, 'namespace') === 0) {
            return $this->namespaced((string) $rest);
        }

        $imported = $this->imports['class'][strtolower($first)] ?? null;

        return $imported === null ? $this->namespaced($name) : $imported.($rest === null ? '' : '\\'.$rest);
    }

    /** The names a function or constant can have, in the order PHP tries them. */
    public function names(string $name, string $kind): array
    {
        if (str_contains($name, '\\')) {
            return [$this->className($name)];
        }

        $imported = $this->imports[$kind][$kind === 'const' ? $name : strtolower($name)] ?? null;

        return $imported === null ? [$this->namespaced($name), $name] : [$imported];
    }

    private function namespaced(string $name): string
    {
        return $this->namespace === '' ? $name : $this->namespace.'\\'.$name;
    }
}
