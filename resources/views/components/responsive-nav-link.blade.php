@props(['active'])

@php
$classes = ($active ?? false)
            ? 'block w-full border-l-4 border-azra-500 bg-azra-50 py-2 pe-4 ps-3 text-start text-base font-semibold text-azra-700 focus:outline-none transition duration-150 ease-in-out'
            : 'block w-full border-l-4 border-transparent py-2 pe-4 ps-3 text-start text-base font-medium text-slate-600 hover:border-azra-200 hover:bg-azra-50 hover:text-azra-700 focus:outline-none transition duration-150 ease-in-out';
@endphp

<a {{ $attributes->merge(['class' => $classes]) }}>
    {{ $slot }}
</a>
