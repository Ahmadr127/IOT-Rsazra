<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-2 text-sm"><a href="{{ route('admin.users.index') }}" class="text-zinc-500 hover:text-zinc-900">Pengguna</a><span class="text-zinc-300">/</span><h1 class="font-semibold text-zinc-900">{{ $user->display_name }}</h1></div>
    </x-slot>

    @php($isSelf = Auth::user()->is($user))

    <div class="space-y-4">
        @if (session('status') === 'user-updated')
            <div class="notice-ok">Nama lengkap berhasil disimpan.</div>
        @endif
        @if (session('status') === 'password-reset')
            <div class="notice-ok">
                Kata sandi sementara disimpan dan sesi login lain akun ini diakhiri.
                @if ($user->must_change_password) Pengguna wajib menggantinya saat login berikutnya. @endif
            </div>
        @endif
        @if (session('status') === 'user-disabled')
            <div class="notice-ok">Akun dinonaktifkan. Pengguna tersebut tidak bisa masuk lagi dan sesi login-nya diakhiri.</div>
        @endif
        @if (session('status') === 'user-enabled')
            <div class="notice-ok">Akun diaktifkan kembali.</div>
        @endif
        @error('status')
            <div class="notice-err">{{ $message }}</div>
        @enderror

        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Akun</h2><span class="font-mono text-[0.6875rem] text-zinc-500">{{ '@'.$user->username }} · {{ $user->role }}</span></div>
            <form method="POST" action="{{ route('admin.users.update', $user) }}">
                @csrf
                @method('PATCH')
                <div class="panel-body grid gap-4 md:grid-cols-2">
                    <div>
                        <x-input-label for="full_name" value="Nama lengkap" />
                        <x-text-input id="full_name" name="full_name" type="text" class="mt-1" :value="old('full_name', $user->full_name)" maxlength="255" autocomplete="off" placeholder="mis. Budi Santoso" />
                        <p class="mt-1 text-xs text-zinc-500">Ditampilkan di website, mis. "Ditangani {{ $user->display_name }}". Kosongkan untuk memakai nama pengguna.</p>
                        <x-input-error :messages="$errors->get('full_name')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="username" value="Nama pengguna (untuk login)" />
                        <x-text-input id="username" type="text" class="mt-1" :value="$user->username" disabled />
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t border-zinc-200 px-4 py-3">
                    <a href="{{ route('admin.users.index') }}" class="btn-secondary">Kembali</a>
                    <button type="submit" class="btn-primary">Simpan</button>
                </div>
            </form>
        </section>

        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Atur ulang kata sandi</h2></div>
            <form method="POST" action="{{ route('admin.users.password.reset', $user) }}">
                @csrf
                @method('PUT')
                <div class="panel-body grid gap-4 md:grid-cols-2">
                    <div>
                        <x-input-label for="reset-password" value="Kata sandi sementara" />
                        <x-text-input id="reset-password" name="password" type="password" class="mt-1" required minlength="8" autocomplete="new-password" />
                        <p class="mt-1 text-xs text-zinc-500">Minimal 8 karakter. Berikan kepada pengguna secara langsung.</p>
                        <x-input-error :messages="$errors->resetPassword->get('password')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="reset-password-confirmation" value="Ulangi kata sandi sementara" />
                        <x-text-input id="reset-password-confirmation" name="password_confirmation" type="password" class="mt-1" required minlength="8" autocomplete="new-password" />
                    </div>
                </div>
                <div class="px-4 py-3">
                        <input type="hidden" name="must_change_password" value="0">
                        <label for="must-change-password" class="inline-flex items-center gap-2 text-sm text-zinc-700">
                            <input id="must-change-password" type="checkbox" name="must_change_password" value="1" class="rounded-sm border-zinc-300 text-azra-500 focus:ring-azra-500" @checked(old('must_change_password', '1') === '1')>
                            Wajib ganti kata sandi saat login berikutnya
                        </label>
                        <p class="mt-1 text-xs text-zinc-500">Sesi login lain akun ini langsung diakhiri.</p>
                </div>
                <div class="flex justify-end border-t border-zinc-200 px-4 py-3">
                    <button type="submit" class="btn-primary">Atur ulang kata sandi</button>
                </div>
            </form>
        </section>

        <section class="panel">
            <div class="panel-head"><h2 class="panel-title">Status akun</h2>
                @if ($user->isActive())
                    <span class="status status-online">AKTIF</span>
                @else
                    <span class="status status-disabled">NONAKTIF</span>
                @endif
            </div>
            <div class="panel-body flex flex-wrap items-center justify-between gap-3">
                @if ($isSelf)
                    <p class="text-sm text-zinc-600">Anda tidak dapat menonaktifkan akun Anda sendiri.</p>
                @elseif ($user->isActive())
                    <p class="text-sm text-zinc-600">Akun nonaktif tidak bisa masuk, dan sesi login yang sedang berjalan langsung diakhiri. Riwayat (mis. ALARM yang ditangani) tetap tersimpan.</p>
                    @include('admin.users._status-form', ['user' => $user])
                @else
                    <p class="text-sm text-zinc-600">Dinonaktifkan sejak {{ $user->disabled_at->inDisplayTz()->format('d/m/Y H:i') }}. Akun ini tidak bisa masuk.</p>
                    @include('admin.users._status-form', ['user' => $user])
                @endif
            </div>
        </section>
    </div>
</x-app-layout>
