<?php

namespace Native\Mobile\Edge\Components\Native;

class Path extends NativeBladeComponent
{
    protected bool $isSelfClosing = true;

    protected function elementType(): string
    {
        return 'path';
    }
}
