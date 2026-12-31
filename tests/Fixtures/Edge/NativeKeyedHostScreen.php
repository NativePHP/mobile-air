<?php

namespace Tests\Fixtures\Edge;

use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

/** Screen fixture whose children are keyed with `native:key`, as elements are. */
class NativeKeyedHostScreen extends NativeComponent
{
    /** @var list<string> */
    public array $names = ['a', 'b'];

    public function render(): View
    {
        return view('native-keyed-host-screen');
    }
}
