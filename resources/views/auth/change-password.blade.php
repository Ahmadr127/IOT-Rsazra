<x-guest-layout>
    <h1 class="text-base font-semibold text-zinc-900">Ganti kata sandi</h1>
    <p class="mt-1 text-xs text-zinc-500">Admin telah mengatur ulang kata sandi akun <b>{{ Auth::user()->display_name }}</b>. Buat kata sandi baru sebelum melanjutkan.</p>

    <form method="POST" action="{{ route('password.change.update') }}" class="mt-5 space-y-4">
        @csrf
        @method('PUT')

        <div>
            <x-input-label for="current_password" value="Kata sandi sementara" />
            <x-text-input id="current_password" class="mt-1" type="password" name="current_password" required autofocus autocomplete="current-password" />
            <x-input-error :messages="$errors->get('current_password')" class="mt-1" />
        </div>

        <div>
            <x-input-label for="password" value="Kata sandi baru" />
            <x-text-input id="password" class="mt-1" type="password" name="password" required minlength="8" autocomplete="new-password" />
            <p class="mt-1 text-xs text-zinc-500">Minimal 8 karakter.</p>
            <x-input-error :messages="$errors->get('password')" class="mt-1" />
        </div>

        <div>
            <x-input-label for="password_confirmation" value="Ulangi kata sandi baru" />
            <x-text-input id="password_confirmation" class="mt-1" type="password" name="password_confirmation" required minlength="8" autocomplete="new-password" />
        </div>

        <div class="flex items-center justify-end pt-1">
            <x-primary-button>Simpan kata sandi</x-primary-button>
        </div>
    </form>

    <form method="POST" action="{{ route('logout') }}" class="mt-4">
        @csrf
        <button type="submit" class="text-xs text-zinc-500 hover:underline">Keluar</button>
    </form>
</x-guest-layout>
