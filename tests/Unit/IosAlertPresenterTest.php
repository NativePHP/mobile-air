<?php

/**
 * UIKit drops an alert presented from a controller that already presents a
 * modal or a sheet. That only shows on a device, so this reads the Swift
 * source.
 */
it('presents an alert from the topmost controller', function () {
    $source = file_get_contents(dirname(__DIR__, 2).'/resources/xcode/NativePHP/Bridge/Functions/DialogFunctions.swift');

    expect($source)
        ->toContain('while let presented = presenter.presentedViewController, !presented.isBeingDismissed {')
        ->toContain('presenter.present(alert, animated: true)')
        ->not->toContain('root.present(alert');
});
