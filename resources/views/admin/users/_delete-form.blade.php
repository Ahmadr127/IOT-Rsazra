{{-- Hapus pengguna. $link: small text link (users list) instead of a button. --}}
@php($deleteConfirm = "Hapus pengguna {$user->username}? Tindakan ini tidak bisa dibatalkan.\n\nPengguna ini langsung keluar dari semua sesi login. Riwayat ALARM yang pernah ditanganinya tetap tersimpan.")
<form method="POST" action="{{ route('admin.users.destroy', $user) }}" class="m-0 inline-flex" onsubmit="return confirm(@js($deleteConfirm));">
    @csrf
    @method('DELETE')
    @if ($link ?? false)
        <button type="submit" class="m-0 border-0 bg-transparent p-0 text-xs leading-5 text-red-600 hover:underline">Hapus</button>
    @else
        <button type="submit" class="btn-danger">Hapus pengguna</button>
    @endif
</form>
