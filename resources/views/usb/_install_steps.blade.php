{{-- "Pasang & daftarkan" progress for one port: five steps, live via the page's 2 s refresh. --}}
<div class="mt-2 rounded border border-zinc-200 bg-zinc-50 px-3 py-2" data-install-intent="{{ $intent->id }}" data-install-status="{{ $intent->status }}">
    <p class="text-xs font-medium text-zinc-700">Pasang &amp; daftarkan: <span class="text-zinc-900">{{ $intent->name }}</span></p>
    <ol class="mt-1 space-y-0.5 text-xs">
        @foreach ($steps as $step)
            <li class="flex items-start gap-1.5" data-step="{{ $step['key'] }}" data-state="{{ $step['state'] }}">
                @switch($step['state'])
                    @case('done') <span class="w-4 shrink-0 text-center font-bold text-emerald-700" aria-hidden="true">✓</span> @break
                    @case('failed') <span class="w-4 shrink-0 text-center font-bold text-red-700" aria-hidden="true">✕</span> @break
                    @case('active') <span class="w-4 shrink-0 text-center text-azra-600 motion-safe:animate-pulse" aria-hidden="true">●</span> @break
                    @default <span class="w-4 shrink-0 text-center text-zinc-400" aria-hidden="true">○</span>
                @endswitch
                <span>
                    <span class="{{ ['done' => 'text-zinc-800', 'failed' => 'font-medium text-red-700', 'active' => 'font-medium text-azra-700'][$step['state']] ?? 'text-zinc-400' }}">{{ $step['label'] }}{{ $step['key'] === 'register' && $step['state'] === 'done' ? ' ✓' : '' }}</span>
                    <span class="sr-only">({{ ['done' => 'selesai', 'failed' => 'gagal', 'active' => 'berjalan', 'pending' => 'belum'][$step['state']] }})</span>
                    @if ($step['note'])
                        <span class="block {{ $step['state'] === 'failed' ? 'text-red-700' : 'text-zinc-500' }}">{{ $step['note'] }}</span>
                    @endif
                </span>
            </li>
        @endforeach
    </ol>
    @if (in_array($intent->status, ['registered', 'checking'], true) && $intent->device)
        <p class="mt-1.5 flex gap-3 text-xs">
            <a href="{{ route('devices.show', $intent->device) }}" class="font-medium text-azra-500 hover:underline">Lihat perangkat</a>
            <a href="{{ route('devices.edit', $intent->device) }}" class="font-medium text-azra-500 hover:underline">Ubah</a>
        </p>
    @endif
</div>
