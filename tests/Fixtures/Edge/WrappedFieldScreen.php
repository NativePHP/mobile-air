<?php

namespace Tests\Fixtures\Edge;

use Illuminate\View\View;
use Native\Mobile\Edge\Element;
use Native\Mobile\Edge\NativeComponent;

/** Its fields are Blade components, which hand their attributes to a native tag. */
class WrappedFieldScreen extends NativeComponent
{
    public string $name = 'Ada';

    /** @var array<string, string> */
    public array $address = ['city' => 'Arnhem'];

    /** @var list<string> */
    public array $heard = [];

    public function changed(string $name): void
    {
        $this->heard[] = "changed {$name}, with {$this->name} on the screen";
    }

    public function render(): Element|View
    {
        return view('wrapped-field-screen');
    }
}
