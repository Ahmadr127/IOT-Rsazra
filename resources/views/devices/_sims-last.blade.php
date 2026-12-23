{{-- Last SIMS send the board reported (/info "sims".last). Used on the device page and Pengaturan sistem. --}}
@php $simsLast = $device->sims_board['last'] ?? null; @endphp
@if ($simsLast)
    <span class="font-semibold {{ $simsLast['ok'] ? 'text-emerald-700' : 'text-red-600' }}">{{ $simsLast['ok'] ? 'Berhasil' : 'Gagal' }}@if ($simsLast['code']) ({{ $simsLast['code'] }})@endif</span>@if ($simsLast['test']) <span class="tag">manual</span>@endif
    <span class="block font-mono text-[0.6875rem] tabular-nums text-zinc-500">{{ $simsLast['at'] ? \Illuminate\Support\Carbon::createFromTimestamp($simsLast['at'])->inDisplayTz()->format('d/m H:i') : (($device->sims_board['clock'] ?? false) ? 'tanpa jam' : 'jam papan belum tersinkron') }}@if ($simsLast['slot']) · slot {{ $simsLast['slot'] }}{{ $simsLast['date'] ? ' '.\Illuminate\Support\Carbon::parse($simsLast['date'])->format('d/m') : '' }}@endif @if ($simsLast['try'] > 1)· percobaan {{ $simsLast['try'] }}@endif</span>
    @if (! $simsLast['ok'] && $simsLast['msg'] !== '')<span class="block text-[0.6875rem] text-red-600">{{ $simsLast['msg'] }}</span>@endif
@else — @endif
