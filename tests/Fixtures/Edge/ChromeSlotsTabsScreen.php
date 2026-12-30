<?php

namespace Tests\Fixtures\Edge;

/** ChromeSlotsScreen under an inline bottom nav, so it renders through NativeRootTabs. */
class ChromeSlotsTabsScreen extends ChromeSlotsScreen
{
    public bool $tabs = true;
}
