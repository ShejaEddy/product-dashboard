@props([
    'status',
])

@if ($status)
    <div {{ $attributes->merge(['class' => 'banner success']) }}>
        {{ $status }}
    </div>
@endif
