<x-app-layout>
    <x-slot name="header">
        <h1 class="page-title">Pengguna</h1>
    </x-slot>

    <div class="space-y-4">
        @if (session('status') === 'role-updated')
            <div class="notice-ok">Peran pengguna berhasil diperbarui.</div>
        @endif
        @if (session('status') === 'user-created')
            <div class="notice-ok">Akun pengguna berhasil dibuat.</div>
        @endif
        @if (session('status') === 'user-deleted')
            <div class="notice-ok">Pengguna {{ session('deletedUsername') }} berhasil dihapus.</div>
        @endif
        @error('role')
            <div class="notice-err">{{ $message }}</div>
        @enderror
        @error('delete')
            <div class="notice-err">{{ $message }}</div>
        @enderror

        <section class="panel overflow-hidden">
            <div class="panel-head"><h2 class="panel-title">Akun</h2></div>
            <div class="overflow-x-auto">
                <table class="table-ops">
                    <thead><tr><th>Nama pengguna</th><th>Peran</th><th>Ubah peran</th><th class="col-actions">Aksi</th></tr></thead>
                    <tbody>
                        @forelse ($users as $user)
                            @php($isSelf = Auth::user()->is($user))
                            <tr>
                                <td class="whitespace-nowrap">
                                    <span class="font-mono text-sm font-medium text-zinc-900">{{ $user->username }}</span>@if ($isSelf) <span class="text-xs font-normal text-zinc-500">(Anda)</span>@endif
                                    @if ($user->must_change_password)
                                        <span class="tag" title="Harus mengganti kata sandi saat login berikutnya">ganti sandi</span>
                                    @endif
                                </td>
                                <td><span class="tag">{{ $user->role }}</span></td>
                                <td>
                                    <form method="POST" action="{{ route('admin.users.role.update', $user) }}" class="inline-flex items-center gap-2">
                                        @csrf
                                        @method('PATCH')
                                        <label for="role-{{ $user->id }}" class="sr-only">Peran untuk {{ $user->username }}</label>
                                        <select id="role-{{ $user->id }}" name="role" class="field w-auto py-1">
                                            @foreach (['admin' => 'Admin', 'operator' => 'Operator', 'viewer' => 'Viewer'] as $value => $label)
                                                <option value="{{ $value }}" @selected($user->role === $value)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="btn-secondary py-1">Simpan</button>
                                    </form>
                                </td>
                                <td class="col-actions">
                                    <div class="inline-flex items-center justify-end gap-2 text-xs leading-5">
                                        <a href="{{ route('admin.users.edit', $user) }}" class="leading-5 text-azra-500 hover:underline">Ubah</a>
                                        @unless ($isSelf)
                                            <span class="leading-5 text-zinc-300" aria-hidden="true">·</span>
                                            @include('admin.users._delete-form', ['user' => $user, 'link' => true])
                                        @endunless
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-10 text-center text-sm text-zinc-500">Belum ada akun.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($users->hasPages())<div class="border-t border-zinc-200 px-4 py-2">{{ $users->links() }}</div>@endif
        </section>

        <div class="grid gap-4 lg:grid-cols-3">
            <section class="panel lg:col-span-2">
                <div class="panel-head"><h2 class="panel-title">Buat akun</h2></div>
                <form method="POST" action="{{ route('admin.users.store') }}" class="panel-body grid gap-4 md:grid-cols-4">
                    @csrf
                    <div>
                        <x-input-label for="new-username" value="Nama pengguna" />
                        <x-text-input id="new-username" name="username" type="text" class="mt-1" required autocomplete="off" />
                        <x-input-error :messages="$errors->get('username')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="new-password" value="Kata sandi" />
                        <x-text-input id="new-password" name="password" type="password" class="mt-1" required autocomplete="new-password" />
                        <x-input-error :messages="$errors->get('password')" class="mt-1" />
                    </div>
                    <div>
                        <x-input-label for="new-role" value="Peran" />
                        <select id="new-role" name="role" class="field mt-1" required>
                            <option value="viewer">Viewer</option>
                            <option value="operator">Operator</option>
                            <option value="admin">Admin</option>
                        </select>
                        <x-input-error :messages="$errors->get('role')" class="mt-1" />
                    </div>
                    <div class="flex items-end"><button type="submit" class="btn-primary w-full">Buat akun</button></div>
                </form>
            </section>

            <section class="panel">
                <div class="panel-head"><h2 class="panel-title">Peran</h2></div>
                <dl class="divide-y divide-zinc-100 text-sm">
                    <div class="px-4 py-2"><dt class="font-medium text-zinc-900">Admin</dt><dd class="text-xs text-zinc-500">Semua akses, termasuk akun dan pengaturan.</dd></div>
                    <div class="px-4 py-2"><dt class="font-medium text-zinc-900">Operator</dt><dd class="text-xs text-zinc-500">Mendaftarkan dan mengelola perangkat, mengubah pengaturan.</dd></div>
                    <div class="px-4 py-2"><dt class="font-medium text-zinc-900">Viewer</dt><dd class="text-xs text-zinc-500">Hanya melihat monitoring dan perangkat.</dd></div>
                </dl>
            </section>
        </div>
    </div>
</x-app-layout>
