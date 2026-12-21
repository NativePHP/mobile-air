<?php

namespace Tests\Fixtures\Edge;

use Native\Mobile\Edge\Element;

/** Stands in for a plugin's webview, and for its elements that HTML has a tag of too. */
class SlotElement extends Element
{
    protected string $type = 'webview';

    public static function make(): static
    {
        return new static;
    }

    public function applyAttributes(array $attrs): void
    {
        foreach (['html', 'src', 'title'] as $name) {
            if (isset($attrs[$name])) {
                $this->setProp($name, $attrs[$name]);
            }
        }
    }
}
