{{-- Manual send to SIMS: one button per slot of today. $device = one device, or null for all devices. $from = settings|dashboard|null: where SimsController sends the user back (null = device page). --}}
@php $simsSource = $device ? $device->name : 'semua perangkat yang tersambung'; @endphp
<form method="POST" action="{{ $device ? route('devices.sims.test', $device) : route('settings.sims.test-all') }}" class="inline-flex items-center gap-2">
    @csrf
    @if ($from)<input type="hidden" name="from" value="{{ $from }}">@endif
    @foreach (\App\Services\SimsIntegration::SLOTS as $slot)
        <button type="submit" name="waktu" value="{{ $slot }}" class="btn-secondary" data-confirm="Kirim dari {{ $simsSource }} ke slot {{ $slot }} hari ini di SIMS? Nilai sensor sekarang menimpa isi slot {{ $slot }} jika sudah ada. Jadwal otomatis tetap berjalan dan dapat menimpanya lagi." onclick="return confirm(this.dataset.confirm);">{{ $device ? 'Kirim' : 'Semua' }} {{ $slot }}</button>
    @endforeach
</form>
