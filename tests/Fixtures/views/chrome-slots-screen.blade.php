@if($tabs)
    <native:bottom-nav>
        <native:bottom-nav-item id="log" label="Log" url="/" icon="list" active />
        <native:bottom-nav-item id="map" label="Map" url="/map" icon="map" />
    </native:bottom-nav>
@endif
<native:top-bar title="Log">
    <native:top-bar-action id="select" icon="check" label="Select" />
    @unless($selecting)
        <native:top-bar-action id="filter" icon="filter" label="Filter" />
        <native:top-bar-action id="sort" icon="sort" label="Sort" />
        <native:top-bar-action id="share" icon="share" label="Share" />
    @endunless
</native:top-bar>
<native:column>
    <native:text>Log body</native:text>
</native:column>
@if($composing)
    <native:bottom-bar>
        <native:row>
            <native:text>Composer</native:text>
        </native:row>
    </native:bottom-bar>
@endif
