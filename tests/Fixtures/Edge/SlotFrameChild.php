<?php

namespace Tests\Fixtures\Edge;

use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

/**
 * Child fixture whose view echoes its slot between two texts, so the
 * nested-components tests can check where a component tag's slot
 * content lands: inside the child's tree, not in front of it.
 */
class SlotFrameChild extends NativeComponent
{
    public function render(): View
    {
        return view('slot-frame-child');
    }
}
