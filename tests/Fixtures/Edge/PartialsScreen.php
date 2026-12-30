<?php

namespace Tests\Fixtures\Edge;

use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

/**
 * Fixture for `$this` in partials: it shows the view it's given. The
 * partials call who(), which is private, so each text tells which
 * component `$this` was there: this screen or the child in it.
 */
class PartialsScreen extends NativeComponent
{
    public string $view = '';

    public int $taps = 0;

    public function add(): void
    {
        $this->taps++;
    }

    private function who(): string
    {
        return 'screen '.$this->taps;
    }

    public function render(): View
    {
        return view($this->view);
    }
}
