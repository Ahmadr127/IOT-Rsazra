<!DOCTYPE html>
<html lang="id" data-tz="{{ config('app.display_timezone') }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Manajemen Perangkat IoT') }}</title>
    <link rel="icon" type="image/png" href="{{ asset('images/favicon-64.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">
    <link rel="preconnect" href="https://fonts.bunny.net"><link href="https://fonts.bunny.net/css?family=ibm-plex-sans:400,500,600|ibm-plex-mono:400,500,600&display=swap" rel="stylesheet" />
    @include('layouts.partials.viewer-timezone')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="font-sans antialiased">
    <main class="flex min-h-screen items-center justify-center bg-azra-50 px-4 py-10">
        <div class="w-full max-w-sm">
            <div class="mb-6 flex flex-col items-center gap-2">
                <img src="{{ asset('images/logo-azra.png') }}" alt="RS Azra" class="h-20 w-auto">
                <span class="font-mono text-[0.625rem] font-semibold uppercase tracking-[.16em] text-azra-700">Manajemen IoT</span>
            </div>
            <div class="rounded-md border border-zinc-200 border-t-azra-green bg-white p-6 [border-top-width:3px]">{{ $slot }}</div>
            <p class="mt-4 text-center font-mono text-[0.625rem] uppercase tracking-wider text-zinc-500">Sistem internal · pemantauan perangkat</p>
        </div>
    </main>
</body>
</html>
