<?php

namespace Native\Mobile\Attributes;

use Attribute;

/**
 * Keeps a property that a trait of the framework declares
 * on a component out of what serialize() writes of it.
 *
 * @internal
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class StaysBehind {}
