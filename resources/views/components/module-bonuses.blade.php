@props(['item'])

@if ($bonuses = $item->bonuses())
    <div {{ $attributes->class('text-sm text-gray-500') }}>
        @foreach ($bonuses as $stat => $bonus)
            {{ $stat }}: {{ $bonus > 0 ? '+' : '' }}{{ $bonus }}{{ $loop->last ? '' : ' · ' }}
        @endforeach
    </div>
@endif
