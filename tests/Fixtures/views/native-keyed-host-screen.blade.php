<native:column>
    @foreach ($names as $n)
        <native:user-card-child :name="$n" native:key="card-{{ $n }}" />
    @endforeach
</native:column>
