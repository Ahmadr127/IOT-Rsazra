{{-- Nonaktifkan / Aktifkan for one account. $link: small text link (users list) instead of a button. --}}
@php
    $disableConfirm = "Nonaktifkan akun \"{$user->display_name}\" (@{$user->username})?\n\n"
        ."Pengguna ini tidak bisa masuk lagi dan sesi login yang sedang berjalan langsung diakhiri. Akun bisa diaktifkan kembali kapan saja.";
@endphp
<form method="POST" action="{{ route('admin.users.status.update', $user) }}" class="m-0 inline-flex"
      @if ($user->isActive()) onsubmit="return confirm(@js($disableConfirm));" @endif>
    @csrf
    @method('PATCH')
    <input type="hidden" name="active" value="{{ $user->isActive() ? 0 : 1 }}">
    @if ($link ?? false)
        <button type="submit" class="m-0 border-0 bg-transparent p-0 text-xs leading-5 {{ $user->isActive() ? 'text-red-600' : 'text-azra-500' }} hover:underline">{{ $user->isActive() ? 'Nonaktifkan' : 'Aktifkan' }}</button>
    @else
        <button type="submit" class="{{ $user->isActive() ? 'btn-danger' : 'btn-primary' }}">{{ $user->isActive() ? 'Nonaktifkan akun' : 'Aktifkan akun' }}</button>
    @endif
</form>
