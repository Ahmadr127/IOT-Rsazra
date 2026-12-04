<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Manajemen Perangkat IoT') }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net"><link href="https://fonts.bunny.net/css?family=ibm-plex-sans:400,500,600|ibm-plex-mono:400,500,600&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="font-sans antialiased">
    <main class="flex min-h-screen items-center justify-center bg-zinc-900 px-4 py-10">
        <div class="w-full max-w-sm">
            <div class="mb-5 flex items-center gap-2">
                <span class="flex h-7 w-7 items-center justify-center rounded-sm bg-teal-600 font-mono text-xs font-semibold text-white">AZ</span>
                <span class="text-sm font-semibold tracking-wide text-white">RS Azra <span class="font-normal text-zinc-400">IoT</span></span>
            </div>
            <div class="rounded-md border border-zinc-200 bg-white p-6">{{ $slot }}</div>
            <p class="mt-4 font-mono text-[10px] uppercase tracking-wider text-zinc-500">Sistem internal · pemantauan perangkat</p>
        </div>
    </main>
</body>
</html>
