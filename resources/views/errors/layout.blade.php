@php
    // Error pages must render even when the database or session is broken:
    // no queries, no @vite, no CDN. Every helper that could fail is guarded.
    $loggedIn = false;
    try {
        $loggedIn = auth()->check();
    } catch (\Throwable $e) {
        $loggedIn = false;
    }

    $homeUrl = '/';
    $homeLabel = 'Ke halaman login';
    $loginUrl = '/login';
    try {
        $homeUrl = url('/');
        if (\Illuminate\Support\Facades\Route::has('login')) {
            $loginUrl = route('login');
        }
        if ($loggedIn && \Illuminate\Support\Facades\Route::has('dashboard')) {
            $homeUrl = route('dashboard');
            $homeLabel = 'Kembali ke Dashboard';
        } elseif (\Illuminate\Support\Facades\Route::has('login')) {
            $homeUrl = $loginUrl;
        }
    } catch (\Throwable $e) {
        // keep the plain fallbacks
    }

    $logoUrl = null;
    try {
        if (is_file(public_path('images/logo-azra.png'))) {
            $logoUrl = asset('images/logo-azra.png');
        }
    } catch (\Throwable $e) {
        $logoUrl = null;
    }

    $faviconUrl = null;
    try {
        $faviconUrl = asset('images/favicon-64.png');
    } catch (\Throwable $e) {
        $faviconUrl = null;
    }
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('code') · @yield('title') · RS Azra</title>
    @if ($faviconUrl)
        <link rel="icon" type="image/png" href="{{ $faviconUrl }}">
    @endif
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2.5rem 1rem;
            background: #ffffff;
            color: #27272a;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .card { width: 100%; max-width: 28rem; text-align: center; }
        .logo { display: block; height: 4.5rem; width: auto; margin: 0 auto 2rem; }
        .logo-text { margin: 0 0 2rem; font-size: 1.5rem; font-weight: 700; color: #007774; letter-spacing: .02em; }
        .code {
            margin: 0;
            font-size: 5.5rem;
            line-height: 1;
            font-weight: 800;
            color: #007774;
            letter-spacing: -.02em;
            font-variant-numeric: tabular-nums;
        }
        .bar { width: 3rem; height: 4px; margin: 1.25rem auto; border-radius: 2px; background: #82be42; }
        h1 { margin: 0 0 .5rem; font-size: 1.35rem; font-weight: 600; color: #18181b; }
        p.message { margin: 0 0 1.75rem; font-size: .975rem; line-height: 1.55; color: #52525b; }
        .actions { display: flex; flex-wrap: wrap; gap: .75rem; justify-content: center; }
        .btn {
            display: inline-block;
            padding: .65rem 1.25rem;
            border-radius: .375rem;
            border: 1px solid #007774;
            font-size: .925rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            font-family: inherit;
            transition: background-color .15s, color .15s, border-color .15s;
        }
        .btn-primary { background: #007774; color: #ffffff; }
        .btn-primary:hover, .btn-primary:focus-visible { background: #005654; border-color: #005654; }
        .btn-secondary { background: #ffffff; color: #007774; }
        .btn-secondary:hover, .btn-secondary:focus-visible { background: #f0f9f8; color: #005654; border-color: #005654; }
        .btn:focus-visible { outline: 2px solid #82be42; outline-offset: 2px; }
        .foot { margin-top: 2.5rem; font-size: .75rem; color: #a1a1aa; letter-spacing: .04em; }
    </style>
</head>
<body>
    <main class="card">
        @if ($logoUrl)
            <img class="logo" src="{{ $logoUrl }}" alt="RS Azra">
        @else
            <p class="logo-text">RS Azra</p>
        @endif

        <p class="code">@yield('code')</p>
        <div class="bar" aria-hidden="true"></div>
        <h1>@yield('title')</h1>
        <p class="message">@yield('message')</p>

        <div class="actions">
            @hasSection('reload')
                {{-- 419: reload the page the form came from (a fresh GET gets a new token); re-posting would fail again. --}}
                <a class="btn btn-primary" href="{{ $homeUrl }}" onclick="if (document.referrer) { window.location.href = document.referrer; return false; }">Muat ulang</a>
                <a class="btn btn-secondary" href="{{ $loginUrl }}">Login</a>
            @else
                <a class="btn btn-primary" href="{{ $homeUrl }}">{{ $homeLabel }}</a>
            @endif
        </div>

        <p class="foot">Manajemen IoT · RS Azra</p>
    </main>
</body>
</html>
