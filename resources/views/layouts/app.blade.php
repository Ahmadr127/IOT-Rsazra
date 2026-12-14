<!DOCTYPE html>
<html lang="id" data-tz="{{ config('app.display_timezone') }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Manajemen Perangkat IoT') }}</title>
        <link rel="icon" type="image/png" href="{{ asset('images/favicon-64.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">

        @include('layouts.partials.viewer-timezone')
        <script>
            // One WebSocket (Reverb) per page, shared by the live page updates
            // (partials/live-refresh) and the ALARM banner (partials/alarm-alert).
            // Called from module scripts, which run after the bundle sets window.Pusher.
            window.azraPusher = () => {
                if (!window.Pusher) return null;
                window.__azraPusher ??= new window.Pusher(@json(config('broadcasting.connections.reverb.key')), {
                    cluster: 'mt1',
                    wsHost: window.location.hostname,
                    wsPort: {{ (int) config('broadcasting.connections.reverb.options.port', 8080) }},
                    forceTLS: false,
                    enabledTransports: ['ws'],
                    channelAuthorization: {
                        endpoint: '/broadcasting/auth',
                        transport: 'ajax',
                        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                    },
                });
                return window.__azraPusher;
            };
        </script>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans antialiased">
        <div x-data="{ open: false }" class="flex min-h-screen">
            @include('layouts.navigation')

            <div class="flex min-w-0 flex-1 flex-col">
                <header class="flex h-20 shrink-0 items-center justify-between gap-3 border-b border-zinc-200 bg-white px-4">
                    <div class="flex min-w-0 items-center gap-3">
                        <button type="button" @click="open = true" class="text-zinc-500 hover:text-zinc-900 lg:hidden" aria-label="Buka menu">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" d="M4 6h16M4 12h16M4 18h16"/></svg>
                        </button>
                        <div class="min-w-0 truncate">{{ $header ?? '' }}</div>
                    </div>
                    <div class="flex items-center gap-4">
                        <span class="hidden font-mono text-xs tabular-nums text-zinc-500 sm:inline" data-clock title="Waktu lokal">{{ now()->inDisplayTz()->format('d/m/Y H:i:s T') }}</span>
                        <x-dropdown align="right" width="48">
                            <x-slot name="trigger">
                                <button class="inline-flex items-center gap-2 text-sm text-zinc-700 hover:text-zinc-900">
                                    <span class="flex h-6 w-6 items-center justify-center rounded bg-zinc-200 text-[0.6875rem] font-semibold text-zinc-700">{{ mb_strtoupper(mb_substr(Auth::user()->username, 0, 1)) }}</span>
                                    <span class="hidden sm:inline">{{ Auth::user()->username }}</span>
                                    <span class="tag hidden sm:inline-flex">{{ Auth::user()->role }}</span>
                                </button>
                            </x-slot>
                            <x-slot name="content">
                                <x-dropdown-link :href="route('profile.edit')">Profil saya</x-dropdown-link>
                                <form method="POST" action="{{ route('logout') }}">@csrf<x-dropdown-link :href="route('logout')" onclick="event.preventDefault(); this.closest('form').submit();">Keluar</x-dropdown-link></form>
                            </x-slot>
                        </x-dropdown>
                    </div>
                </header>

                @include('partials.alarm-banner')

                <main class="flex-1 p-4 lg:p-5">
                    @php($isAdmin = Auth::user()->hasRole(\App\Models\User::ROLE_ADMIN))
                    @if (\App\Services\ListenerHealth::isOutdated())
                        @if ($isAdmin)
                            <div class="notice-warn mb-4"><b>Server penerima data perlu di-restart.</b> <code class="font-mono">php artisan mqtt:listen</code> masih menjalankan kode lama dari sebelum website diperbarui, jadi fitur baru (mis. pendaftaran otomatis dari Pasang &amp; daftarkan) belum berjalan. Hentikan dengan Ctrl+C di terminalnya, lalu jalankan lagi.</div>
                        @else
                            <div class="notice-warn mb-4"><b>Server data perlu diperbarui, hubungi IT.</b></div>
                        @endif
                    @endif
                    @if (\App\Services\ListenerHealth::isDown())
                        @if ($isAdmin)
                            <div class="notice-warn mb-4"><b>Server penerima data mati</b> sejak {{ \App\Services\ListenerHealth::aliveAt()->inDisplayTz()->format('d/m/Y H:i') }}. Website tidak menerima data dari perangkat, jadi status perangkat belum bisa diketahui (bukan berarti perangkatnya mati). Cek terminal <code class="font-mono">php artisan mqtt:listen</code> dan broker Mosquitto.</div>
                        @else
                            <div class="notice-warn mb-4"><b>Server data mati, hubungi IT.</b></div>
                        @endif
                    @endif
                    {{ $slot }}
                </main>
            </div>
        </div>
        @include('partials.alarm-alert')
        {{-- Gear button on sensor cards (Dashboard, device page). --}}
        @if (Auth::user()->hasPermission('charts.manage'))
            @include('partials.sensor-card-settings-modal')
        @endif
        <script>
            // Header clock in the viewer's timezone.
            (() => {
                const el = document.querySelector('[data-clock]');
                if (!el) return;
                const fmt = new Intl.DateTimeFormat('id-ID', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false, timeZoneName: 'short' });
                const tick = () => { el.textContent = fmt.format(new Date()).replace(/\./g, ':').replace(',', ''); };
                tick();
                setInterval(tick, 1000);
            })();
        </script>
    </body>
</html>
