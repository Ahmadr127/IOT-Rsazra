<x-guest-layout>
    <h1 class="text-base font-semibold text-zinc-900">Masuk</h1>
    <p class="mt-1 text-xs text-zinc-500">Gunakan akun yang dibuat oleh Admin.</p>

    <x-auth-session-status class="mt-4" :status="session('status')" />

    @if (session('status') === 'registration-closed')
        <div class="notice-warn mt-4">Pendaftaran umum ditutup. Minta Admin membuatkan akun untuk Anda.</div>
    @endif

    <form method="POST" action="{{ route('login') }}" class="mt-5 space-y-4">
        @csrf

        <div>
            <x-input-label for="username" :value="__('Username')" />
            <x-text-input id="username" class="mt-1" type="text" name="username" :value="old('username')" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('username')" class="mt-1" />
        </div>

        <div>
            <x-input-label for="password" :value="__('Password')" />
            <x-text-input id="password" class="mt-1" type="password" name="password" required autocomplete="current-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-1" />
        </div>

        <label for="remember_me" class="inline-flex items-center gap-2 text-sm text-zinc-600">
            <input id="remember_me" type="checkbox" class="rounded-sm border-zinc-300 text-azra-500 focus:ring-azra-500" name="remember">
            {{ __('Remember me') }}
        </label>

        <div class="flex items-center justify-between gap-3 pt-1">
            @if (! \App\Models\User::query()->exists())
                <a class="text-sm text-azra-500 hover:underline" href="{{ route('register') }}">Daftarkan Admin pertama</a>
            @else
                <span></span>
            @endif
            <x-primary-button>{{ __('Log in') }}</x-primary-button>
        </div>
    </form>

    <p class="mt-4 text-xs text-zinc-500">Lupa kata sandi? Hubungi Admin.</p>
</x-guest-layout>
