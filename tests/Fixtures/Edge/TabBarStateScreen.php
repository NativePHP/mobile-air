<?php

namespace Tests\Fixtures\Edge;

use Native\Mobile\Edge\Layouts\Builders\TabBarOptions;

/**
 * A screen that restyles the layout's tab bar imperatively with
 * `$this->setTabBar([...])`. Its tabBarOptions() sets the same colour, so
 * the tests can show the imperative state wins.
 */
class TabBarStateScreen extends ChromeScreen
{
    public function tabBarOptions(): ?TabBarOptions
    {
        return TabBarOptions::make()->activeColor('#111111');
    }

    public function restyle(): void
    {
        $this->setTabBar([
            'activeColor' => '#FF0000',
            'textColor' => '#00FF00',
            'labelVisibility' => 'unlabeled',
            'dark' => true,
            'highlight' => 'detail',
        ]);
    }

    public function hideBar(): void
    {
        $this->setTabBar(['hidden' => true]);
    }
}
