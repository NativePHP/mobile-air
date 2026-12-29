<native:column>
    <x-field native:model="name" @change="changed" ref="name" />
    <x-field native:model.blur="{{ 'address' }}.city" ref="city" />
    <native:text>{{ $name }} from {{ $address['city'] }}</native:text>
</native:column>
