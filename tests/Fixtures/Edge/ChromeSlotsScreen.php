<?php

namespace Tests\Fixtures\Edge;

use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

/** Screen whose inline chrome changes between renders: actions, bottom bar. */
class ChromeSlotsScreen extends NativeComponent
{
    public bool $tabs = false;

    public bool $selecting = false;

    public bool $composing = false;

    public function render(): View
    {
        return view('chrome-slots-screen');
    }
}
