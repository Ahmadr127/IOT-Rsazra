<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Manajemen Perangkat IoT') }}</title>
    <link rel="icon" type="image/png" href="{{ asset('images/favicon-64.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="font-sans antialiased text-slate-800">
    <div class="bg-azra-700 text-white">
        <div class="mx-auto flex max-w-7xl items-center justify-between px-5 py-2 text-xs sm:px-8">
            <span>RS AZRA · SISTEM INTERNAL</span>
            <span class="hidden sm:inline">Infrastruktur digital dan pemantauan perangkat</span>
        </div>
    </div>
    <header class="sticky top-0 z-20 border-b border-slate-100 bg-white/95 backdrop-blur">
        <div class="mx-auto flex max-w-7xl items-center justify-between px-5 py-4 sm:px-8">
            <a href="{{ url('/') }}" class="flex items-center gap-3">
                <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-azra-500 text-lg font-bold text-white shadow-sm">A</span>
                <span><span class="block text-base font-bold tracking-wide text-azra-800">AZRA</span><span class="block text-[10px] font-semibold uppercase tracking-[.18em] text-slate-500">Manajemen IoT</span></span>
            </a>
            <nav class="flex items-center gap-2 text-sm font-semibold sm:gap-5">
                <a href="#tentang" class="hidden text-slate-600 transition hover:text-azra-700 sm:block">Tentang</a>
                <a href="#modul" class="hidden text-slate-600 transition hover:text-azra-700 sm:block">Modul</a>
                @auth
                    <a href="{{ route('dashboard') }}" class="rounded-full bg-azra-500 px-4 py-2.5 text-white shadow-sm transition hover:bg-azra-700">Buka dashboard</a>
                @else
                    <a href="{{ route('login') }}" class="rounded-full px-3 py-2.5 text-azra-700 transition hover:bg-azra-50">Masuk</a>
                    <a href="{{ route('register') }}" class="rounded-full bg-azra-500 px-4 py-2.5 text-white shadow-sm transition hover:bg-azra-700">Daftar</a>
                @endauth
            </nav>
        </div>
    </header>

    <main>
        <section id="tentang" class="bg-gradient-to-br from-azra-50 via-white to-azra-50">
            <div class="mx-auto grid min-h-[570px] max-w-7xl items-center gap-12 px-5 py-16 sm:px-8 lg:grid-cols-[1.08fr_.92fr] lg:py-20">
                <div class="max-w-2xl">
                    <span class="inline-flex items-center gap-2 rounded-full border border-azra-100 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-wide text-azra-700 shadow-sm"><span class="h-2 w-2 rounded-full bg-emerald-500"></span>Platform pemantauan IoT</span>
                    <h1 class="mt-6 text-4xl font-bold leading-tight tracking-tight text-slate-900 sm:text-5xl lg:text-[3.5rem]">Pantau perangkat, jaga lingkungan tetap terkendali.</h1>
                    <p class="mt-5 max-w-xl text-base leading-7 text-slate-600 sm:text-lg">Satu ruang kerja untuk mengelola perangkat IoT, memantau telemetri, dan menyiapkan sistem perintah yang dapat digunakan lintas jenis perangkat.</p>
                    <p class="mt-3 text-sm text-slate-500">Aplikasi terpisah untuk kebutuhan infrastruktur RS AZRA.</p>
                    <div class="mt-8 flex flex-wrap gap-3">
                        @auth
                            <a href="{{ route('dashboard') }}" class="rounded-full bg-azra-500 px-6 py-3 text-sm font-semibold text-white shadow-md shadow-azra-800/10 transition hover:bg-azra-700">Buka dashboard</a>
                        @else
                            <a href="{{ route('register') }}" class="rounded-full bg-azra-500 px-6 py-3 text-sm font-semibold text-white shadow-md shadow-azra-800/10 transition hover:bg-azra-700">Mulai sekarang</a>
                            <a href="{{ route('login') }}" class="rounded-full border border-azra-200 bg-white px-6 py-3 text-sm font-semibold text-azra-700 transition hover:bg-azra-50">Masuk ke akun</a>
                        @endauth
                    </div>
                </div>

                <div class="relative mx-auto w-full max-w-lg">
                    <div class="absolute -right-5 -top-6 h-32 w-32 rounded-full bg-azra-100/60 blur-2xl"></div>
                    <div class="absolute -bottom-5 -left-5 h-36 w-36 rounded-full bg-azra-200/70 blur-2xl"></div>
                    <div class="relative rounded-[2rem] bg-gradient-to-br from-azra-700 via-azra-500 to-azra-400 p-5 shadow-2xl shadow-azra-800/20 sm:p-7">
                        <div class="flex items-center justify-between border-b border-white/15 pb-5 text-white">
                            <div><p class="text-xs font-medium text-azra-100">CONTOH PERANGKAT</p><h2 class="mt-1 text-lg font-semibold">Pemantau ruang server</h2></div>
                            <span class="rounded-full bg-white/15 px-3 py-1 text-xs font-medium text-white">ESP32</span>
                        </div>
                        <div class="mt-5 rounded-2xl bg-white p-5 shadow-lg">
                            <div class="flex items-start justify-between gap-3">
                                <div><p class="text-xs font-medium uppercase tracking-wide text-slate-500">Perangkat pertama</p><h3 class="mt-1 text-xl font-bold text-slate-900">AC-SERVER-01</h3></div>
                                <span class="rounded-full bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800">Belum didaftarkan</span>
                            </div>
                            <div class="mt-5 grid grid-cols-2 gap-3">
                                <div class="rounded-xl bg-azra-50 p-4"><span class="text-xs font-medium text-azra-700">Sensor 01</span><p class="mt-1 font-semibold text-slate-800">DS18B20</p></div>
                                <div class="rounded-xl bg-azra-50 p-4"><span class="text-xs font-medium text-azra-700">Sensor 02</span><p class="mt-1 font-semibold text-slate-800">DS18B20</p></div>
                            </div>
                            <div class="mt-4 flex items-center gap-3 rounded-xl border border-slate-100 p-4">
                                <span class="flex h-10 w-10 items-center justify-center rounded-full bg-azra-100 text-azra-700"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="h-5 w-5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v18m0-18a4 4 0 0 0-4 4v8a4 4 0 1 0 8 0V7a4 4 0 0 0-4-4Zm0 12v4"/></svg></span>
                                <div><p class="text-sm font-semibold text-slate-800">Pemantauan suhu</p><p class="mt-0.5 text-xs text-slate-500">Tampilan data akan tersedia setelah integrasi</p></div>
                            </div>
                        </div>
                        <p class="mt-4 text-center text-xs text-azra-50">Pratinjau konsep · belum terhubung ke perangkat</p>
                    </div>
                </div>
            </div>
        </section>

        <section id="modul" class="mx-auto max-w-7xl px-5 py-16 sm:px-8 lg:py-20">
            <div class="mx-auto max-w-2xl text-center">
                <p class="text-xs font-bold uppercase tracking-[.2em] text-azra-500">Ruang kerja terpadu</p>
                <h2 class="mt-3 text-3xl font-bold tracking-tight text-slate-900">Dirancang untuk kebutuhan perangkat IoT</h2>
                <p class="mt-3 text-sm leading-6 text-slate-600">Fondasi aplikasi disiapkan untuk dikembangkan bertahap sesuai kebutuhan.</p>
            </div>
            <div class="mt-10 grid gap-5 md:grid-cols-3">
                @foreach ([['01', 'Manajemen perangkat', 'Pendaftaran dan pengelolaan perangkat dari berbagai proyek IoT.'], ['02', 'Telemetri dan status', 'Riwayat data dan informasi konektivitas perangkat.'], ['03', 'Sistem perintah', 'Alur perintah generik dengan hasil yang dapat ditelusuri.']] as [$number, $title, $description])
                    <article class="group rounded-2xl border border-slate-100 bg-white p-6 shadow-[0_8px_30px_rgba(0,119,116,.06)] transition hover:-translate-y-1 hover:shadow-lg">
                        <span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-azra-50 text-sm font-bold text-azra-700 transition group-hover:bg-azra-500 group-hover:text-white">{{ $number }}</span>
                        <h3 class="mt-5 text-lg font-semibold text-slate-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-slate-600">{{ $description }}</p>
                    </article>
                @endforeach
            </div>
            <p class="mt-6 text-center text-xs text-slate-500">Modul di atas merupakan rencana pengembangan; fungsinya belum aktif pada tahap ini.</p>
        </section>
    </main>

    <footer class="bg-azra-900 text-azra-50">
        <div class="mx-auto flex max-w-7xl flex-col gap-2 px-5 py-7 text-xs sm:flex-row sm:items-center sm:justify-between sm:px-8">
            <span class="font-semibold tracking-wide">AZRA · MANAJEMEN PERANGKAT IoT</span>
            <span>Aplikasi internal · Laravel 12 · PostgreSQL</span>
        </div>
    </footer>
</body>
</html>
