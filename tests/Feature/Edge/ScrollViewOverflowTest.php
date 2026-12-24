<?php

use Native\Mobile\Edge\Elements\ScrollView;
use Native\Mobile\Edge\NativeElementCollector;

it('keeps scrolling, whatever overflow it is given', function () {
    $scroll = ScrollView::make();
    $before = $scroll->getLayout()['overflow'] ?? null;
    NativeElementCollector::applySharedProps($scroll, ['overflow' => 1]);

    expect($before)->toBe(2)->and($scroll->getLayout()['overflow'])->toBe(2);
});
