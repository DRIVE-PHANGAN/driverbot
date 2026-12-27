<dl class="detail-specs {{ $specGridClass ?? '' }}">
    @foreach(['brand', 'model', 'year', 'engine_cc', 'color', 'seats', 'transmission', 'abs'] as $spec)
        @if($vehicle[$spec] !== null)
            <div><dt>{{ $t($spec) }}</dt><dd>{{ $spec === 'abs' ? $t($vehicle[$spec] ? 'yes' : 'no') : ($spec === 'transmission' ? $t($vehicle[$spec]) : $vehicle[$spec]) }}{{ $spec === 'engine_cc' ? ' cc' : '' }}</dd></div>
        @endif
    @endforeach
</dl>
