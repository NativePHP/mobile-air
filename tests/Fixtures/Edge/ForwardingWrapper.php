<?php

namespace Tests\Fixtures\Edge;

use Illuminate\Support\Facades\Blade;
use Illuminate\View\Component;

/** `<x-wrapper>`, a Blade component with the view that a test gives it. */
class ForwardingWrapper extends Component
{
    private static string $view = '';

    public static function views(string $blade): void
    {
        self::$view = $blade;
        Blade::component(self::class, 'wrapper');
    }

    public function render(): string
    {
        return self::$view;
    }
}
