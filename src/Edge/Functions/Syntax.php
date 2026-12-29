<?php

namespace Native\Mobile\Edge\Functions;

/**
 * A piece of PHP as `FunctionParser` read it.
 *
 * @internal
 */
final class Syntax
{
    /** @param array<array-key, mixed> $parts what the kind of piece is made of, see where the parser makes it */
    public function __construct(
        public readonly string $kind,
        public readonly int $line,
        public readonly array $parts = [],
    ) {}
}
