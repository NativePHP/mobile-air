<native:column>
    <native:text>{{ view('partial-who', ['__livewire' => new stdClass])->render() }}</native:text>
    @include('partial-who')
</native:column>
