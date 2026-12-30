<?php

namespace Tests\Fixtures\Edge;

use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

/** Child component with the same partial in its view as PartialsScreen has. */
class PartialCardChild extends NativeComponent
{
    public int $taps = 0;

    public function add(): void
    {
        $this->taps++;
    }

    private function who(): string
    {
        return 'card '.$this->taps;
    }

    public function render(): View
    {
        return view('partial-card-child');
    }
}
