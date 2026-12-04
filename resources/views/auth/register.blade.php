<x-guest-layout>
    <div class="mb-6"><p class="text-xs font-semibold uppercase tracking-[.18em] text-teal-700">Penyiapan awal</p><h2 class="mt-2 text-2xl font-bold tracking-tight text-slate-900">Buat akun Admin</h2><p class="mt-2 text-sm text-slate-500">Akun pertama menjadi Admin dan digunakan untuk mengelola pengguna.</p></div>
    <form method="POST" action="{{ route('register') }}">
        @csrf

        <div>
            <x-input-label for="username" :value="__('Username')" />
            <x-text-input id="username" class="block mt-1 w-full" type="text" name="username" :value="old('username')" required autocomplete="username" />
            <x-input-error :messages="$errors->get('username')" class="mt-2" />
            <p class="mt-1 text-xs text-slate-500">Gunakan huruf kecil, angka, garis bawah, atau tanda hubung.</p>
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />

            <x-text-input id="password" class="block mt-1 w-full"
                            type="password"
                            name="password"
                            required autofocus autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <x-primary-button class="ms-4">
                Daftarkan Admin
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
