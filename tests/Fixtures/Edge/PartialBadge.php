<?php

namespace Tests\Fixtures\Edge;

use Illuminate\View\Component;

/** A Blade component with a class, whose view calls the native component. */
class PartialBadge extends Component
{
    public string $color = 'red';

    public function render(): string
    {
        return '<native:text>{{ $color }} {{ $this->who() }}</native:text>';
    }
}
