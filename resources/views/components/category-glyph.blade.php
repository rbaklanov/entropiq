@props(['icon' => null])

@php
    $path = \App\Support\CategoryIcons::path($icon);
@endphp

@if($path)
    <svg {{ $attributes->merge(['class' => 'h-5 w-5']) }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="{{ $path }}" />
    </svg>
@else
    <span {{ $attributes->merge(['class' => 'leading-none grayscale']) }} aria-hidden="true">{{ $icon ?? '•' }}</span>
@endif
