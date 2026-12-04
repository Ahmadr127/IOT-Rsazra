@props(['active'])

@php
$classes = ($active ?? false)
            ? 'inline-flex h-full items-center border-b-2 border-teal-700 px-1 pt-1 text-sm font-semibold leading-5 text-teal-800 focus:outline-none transition duration-150 ease-in-out'
            : 'inline-flex h-full items-center border-b-2 border-transparent px-1 pt-1 text-sm font-medium leading-5 text-slate-500 hover:border-teal-200 hover:text-teal-800 focus:outline-none transition duration-150 ease-in-out';
@endphp

<a {{ $attributes->merge(['class' => $classes]) }}>
    {{ $slot }}
</a>
