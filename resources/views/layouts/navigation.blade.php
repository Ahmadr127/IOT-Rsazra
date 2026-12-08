@php
    $links = [
        ['route' => 'dashboard', 'match' => 'dashboard', 'label' => 'Dashboard', 'show' => true,
            'icon' => 'M3 13h4v8H3zM10 9h4v12h-4zM17 4h4v17h-4z'],
        ['route' => 'devices.index', 'match' => 'devices.*', 'label' => 'Perangkat', 'show' => Auth::user()->hasPermission('devices.view'),
            'icon' => 'M4 5h16v10H4zM8 19h8M12 15v4'],
        ['route' => 'usb.index', 'match' => 'usb.*', 'label' => 'Pasang via USB', 'show' => Auth::user()->hasPermission('devices.manage'),
            'icon' => 'M12 2v12M8 6l4-4 4 4M7 14h10v3a5 5 0 01-10 0v-3zM12 22v-2'],
        ['route' => 'sensor-types.index', 'match' => 'sensor-types.*', 'label' => 'Jenis sensor', 'show' => Auth::user()->hasPermission('devices.manage'),
            'icon' => 'M9 3v2M15 3v2M9 19v2M15 19v2M3 9h2M3 15h2M19 9h2M19 15h2M7 5h10a2 2 0 012 2v10a2 2 0 01-2 2H7a2 2 0 01-2-2V7a2 2 0 012-2zM9 9h6v6H9z'],
        ['route' => 'settings.edit', 'match' => 'settings.*', 'label' => 'Pengaturan sistem', 'show' => Route::has('settings.edit') && Auth::user()->hasPermission('devices.manage'),
            'icon' => 'M12 15a3 3 0 100-6 3 3 0 000 6zM19.4 15a1.7 1.7 0 00.3 1.8l.1.1a2 2 0 11-2.8 2.8l-.1-.1a1.7 1.7 0 00-1.8-.3 1.7 1.7 0 00-1 1.5V21a2 2 0 11-4 0v-.1a1.7 1.7 0 00-1.1-1.5 1.7 1.7 0 00-1.8.3l-.1.1a2 2 0 11-2.8-2.8l.1-.1a1.7 1.7 0 00.3-1.8 1.7 1.7 0 00-1.5-1H3a2 2 0 110-4h.1a1.7 1.7 0 001.5-1.1 1.7 1.7 0 00-.3-1.8l-.1-.1a2 2 0 112.8-2.8l.1.1a1.7 1.7 0 001.8.3H9a1.7 1.7 0 001-1.5V3a2 2 0 114 0v.1a1.7 1.7 0 001 1.5 1.7 1.7 0 001.8-.3l.1-.1a2 2 0 112.8 2.8l-.1.1a1.7 1.7 0 00-.3 1.8V9a1.7 1.7 0 001.5 1H21a2 2 0 110 4h-.1a1.7 1.7 0 00-1.5 1z'],
        ['route' => 'admin.users.index', 'match' => 'admin.users.*', 'label' => 'Pengguna', 'show' => Auth::user()->hasPermission('users.manage'),
            'icon' => 'M16 21v-2a4 4 0 00-4-4H6a4 4 0 00-4 4v2M9 11a4 4 0 100-8 4 4 0 000 8zM22 21v-2a4 4 0 00-3-3.9M16 3.1a4 4 0 010 7.8'],
    ];
@endphp

{{-- Mobile backdrop --}}
<div x-show="open" x-cloak @click="open = false" class="fixed inset-0 z-30 bg-black/40 lg:hidden"></div>

<aside :class="open ? 'translate-x-0' : '-translate-x-full'" class="fixed inset-y-0 left-0 z-40 flex w-56 -translate-x-full flex-col border-r border-zinc-200 bg-white transition-transform lg:static lg:translate-x-0">
    <a href="{{ route('dashboard') }}" class="flex h-20 flex-col justify-center border-b border-zinc-200 px-4">
        <img src="{{ asset('images/logo-azra.png') }}" alt="RS Azra" class="h-12 w-fit">
        <span class="mt-1 block font-mono text-[0.625rem] font-semibold uppercase tracking-[.16em] text-azra-500">Manajemen IoT</span>
    </a>
    <nav class="flex-1 space-y-0.5 p-2">
        @foreach ($links as $link)
            @continue(! $link['show'])
            <a href="{{ route($link['route']) }}" class="side-link {{ request()->routeIs($link['match']) ? 'side-link-active' : '' }}">
                <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="{{ $link['icon'] }}"/></svg>
                {{ $link['label'] }}
            </a>
        @endforeach
    </nav>
    <div class="border-t border-zinc-200 px-4 py-3 font-mono text-[0.625rem] uppercase tracking-wider text-zinc-500">Ruang server · Sistem internal</div>
</aside>
