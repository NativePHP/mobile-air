<?php

namespace Native\Mobile\Edge;

/**
 * A place that moves along a line. Made by `SharedValue::along()`.
 */
final class PathFollower
{
    /** @internal */
    public function __construct(
        public readonly SharedValue $x,
        public readonly SharedValue $y,
        /** Which way the line goes there: 0 to the right, 90 down. */
        public readonly SharedValue $angle,
    ) {}
}
