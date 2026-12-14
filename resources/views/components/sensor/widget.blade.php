{{-- One sensor drawn by its type's "Tampilan" (gauge | number | lamp | chart),
     coloured by the sensor's own status. Live readings update it in the
     browser (resources/js/sensor-widgets.js); a status or online change
     re-renders it from the server. $history is SensorWidget::history() of
     the device: min / avg / max, lamp timeline and chart points (24 hours).
     size="wall" is the Dashboard's monitoring wall: big numbers readable from
     a distance, with the device name and the last update time on the card.
     Admins (charts.manage) get a gear button on gauge and chart cards:
     "Atur tampilan kartu" (partials/sensor-card-settings-modal) sets that
     card's own scale and ALARM lines, see Device::cardSettings(). --}}
@props(['device', 'channel', 'online', 'history' => [], 'size' => 'normal'])
@php
    use App\Support\SensorWidget;
    $wall = $size === 'wall';
    $display = $channel->display();
    $status = $channel->status($online);
    $color = SensorWidget::COLORS[$status];
    $value = $channel->live_value;
    $stats = $history['stats'][$channel->key] ?? null;
    $unit = $channel->displayUnit();
    $liveValue = '<span data-live="'.e($device->identifier).'" data-field="ch_'.e($channel->key).'" '.$channel->liveFormatAttributes().'>'.e($channel->formatValue($value)).'</span>';
    $trim = fn (float $v) => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    $unitClass = $wall ? 'metric-unit text-2xl' : 'metric-unit';
    $card = $device->cardSettings($channel->key);
    $cardFixed = $card['y_mode'] === 'fixed';
    $canTune = in_array($display, ['gauge', 'chart'], true) && (auth()->user()?->hasPermission('charts.manage') ?? false);
@endphp
<div {{ $attributes->class(['sensor-widget', 'sensor-wall p-5' => $wall, 'p-3' => ! $wall]) }}
     data-widget="{{ $display }}" data-device="{{ $device->identifier }}" data-key="{{ $channel->key }}"
     data-status="{{ $status }}"
     data-online="{{ $online ? 1 : 0 }}" data-digital="{{ $channel->isDigital() ? 1 : 0 }}"
     data-rule-min="{{ $channel->alarmLimits()[0] }}" data-rule-max="{{ $channel->alarmLimits()[1] }}"
     data-alarm-when="{{ $channel->settings['alarm_when'] ?? '' }}">
    @if ($wall)
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <a href="{{ route('devices.show', $device) }}" class="block truncate text-sm font-semibold text-zinc-600 hover:text-azra-500" title="{{ $device->name }}">{{ $device->name }}@if ($device->location)<span class="font-normal text-zinc-400"> · {{ $device->location }}</span>@endif</a>
                <p class="truncate text-xl font-semibold text-zinc-900" title="{{ $channel->label }}">{{ $channel->label }}</p>
            </div>
            <div class="flex shrink-0 items-center gap-2">
            @if ($canTune)
                <button type="button" class="card-gear -my-0.5 inline-flex h-7 w-7 shrink-0 items-center justify-center rounded border border-zinc-200 bg-white text-zinc-500 hover:border-azra-500 hover:text-azra-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-azra-500"
                        title="Atur tampilan kartu" aria-label="Atur tampilan kartu {{ $channel->label }}"
                        data-card-settings="{{ json_encode([
                            'device' => $device->identifier,
                            'name' => $device->name,
                            'key' => $channel->key,
                            'label' => $channel->label,
                            'display' => $display,
                            'unit' => $unit,
                            'auto' => $channel->gaugeRange(),
                            'url' => route('devices.card-settings.update', [$device, $channel->key]),
                            'settings' => $card,
                        ]) }}"
                        onclick="window.dispatchEvent(new CustomEvent('open-card-settings', { detail: this }))">
                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.84 1.804A1 1 0 0 1 8.82 1h2.36a1 1 0 0 1 .98.804l.331 1.652a6.993 6.993 0 0 1 1.929 1.115l1.598-.54a1 1 0 0 1 1.186.447l1.18 2.044a1 1 0 0 1-.205 1.251l-1.267 1.113a7.047 7.047 0 0 1 0 2.228l1.267 1.113a1 1 0 0 1 .206 1.25l-1.18 2.045a1 1 0 0 1-1.187.447l-1.598-.54a6.993 6.993 0 0 1-1.929 1.115l-.33 1.652a1 1 0 0 1-.98.804H8.82a1 1 0 0 1-.98-.804l-.331-1.652a6.993 6.993 0 0 1-1.929-1.115l-1.598.54a1 1 0 0 1-1.186-.447l-1.18-2.044a1 1 0 0 1 .205-1.251l1.267-1.114a7.05 7.05 0 0 1 0-2.227L1.821 7.773a1 1 0 0 1-.206-1.25l1.18-2.045a1 1 0 0 1 1.187-.447l1.598.54A6.992 6.992 0 0 1 7.51 3.456l.33-1.652ZM10 13a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" clip-rule="evenodd"/></svg>
                </button>
            @endif
            <span class="status status-{{ strtolower($status) }}" data-widget-status>{{ $status }}</span>
            </div>
        </div>
    @else
        <div class="flex items-start justify-between gap-2">
            <p class="metric-label truncate" title="{{ $channel->label }}">{{ $channel->label }}</p>
            <div class="flex shrink-0 items-center gap-1.5">
            @if ($canTune)
                <button type="button" class="card-gear -my-0.5 inline-flex h-7 w-7 shrink-0 items-center justify-center rounded border border-zinc-200 bg-white text-zinc-500 hover:border-azra-500 hover:text-azra-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-azra-500"
                        title="Atur tampilan kartu" aria-label="Atur tampilan kartu {{ $channel->label }}"
                        data-card-settings="{{ json_encode([
                            'device' => $device->identifier,
                            'name' => $device->name,
                            'key' => $channel->key,
                            'label' => $channel->label,
                            'display' => $display,
                            'unit' => $unit,
                            'auto' => $channel->gaugeRange(),
                            'url' => route('devices.card-settings.update', [$device, $channel->key]),
                            'settings' => $card,
                        ]) }}"
                        onclick="window.dispatchEvent(new CustomEvent('open-card-settings', { detail: this }))">
                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.84 1.804A1 1 0 0 1 8.82 1h2.36a1 1 0 0 1 .98.804l.331 1.652a6.993 6.993 0 0 1 1.929 1.115l1.598-.54a1 1 0 0 1 1.186.447l1.18 2.044a1 1 0 0 1-.205 1.251l-1.267 1.113a7.047 7.047 0 0 1 0 2.228l1.267 1.113a1 1 0 0 1 .206 1.25l-1.18 2.045a1 1 0 0 1-1.187.447l-1.598-.54a6.993 6.993 0 0 1-1.929 1.115l-.33 1.652a1 1 0 0 1-.98.804H8.82a1 1 0 0 1-.98-.804l-.331-1.652a6.993 6.993 0 0 1-1.929-1.115l-1.598.54a1 1 0 0 1-1.186-.447l-1.18-2.044a1 1 0 0 1 .205-1.251l1.267-1.114a7.05 7.05 0 0 1 0-2.227L1.821 7.773a1 1 0 0 1-.206-1.25l1.18-2.045a1 1 0 0 1 1.187-.447l1.598.54A6.992 6.992 0 0 1 7.51 3.456l.33-1.652ZM10 13a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" clip-rule="evenodd"/></svg>
                </button>
            @endif
            <span class="status status-{{ strtolower($status) }}" data-widget-status>{{ $status }}</span>
            </div>
        </div>
    @endif

    @switch ($display)
        @case ('gauge')
            @php
                // A fixed card scale replaces the one from the ALARM limits;
                // the coloured zones still follow the limits.
                $range = $cardFixed ? [$card['y_min'], $card['y_max']] : $channel->gaugeRange();
                $f = SensorWidget::fraction($value, $range);
            @endphp
            <svg viewBox="0 0 200 116" class="mx-auto mt-2 w-full {{ $wall ? 'max-w-[20rem]' : 'max-w-[13rem]' }}" role="img" aria-label="Gauge {{ $channel->label }}"
                 data-range-min="{{ $range[0] }}" data-range-max="{{ $range[1] }}">
                <path d="{{ SensorWidget::arc(0, 1) }}" fill="none" stroke="#e4e4e7" stroke-width="14" />
                @foreach (SensorWidget::zones($channel, $range) as $zone)
                    <path d="{{ SensorWidget::arc(SensorWidget::fraction($zone['from'], $range), SensorWidget::fraction($zone['to'], $range)) }}" fill="none" stroke="{{ $zone['color'] }}" stroke-width="14" opacity="0.8" />
                @endforeach
                <g data-needle transform="rotate({{ round($f * 180, 2) }} 100 100)" @if ($value === null) style="display:none" @endif>
                    <line x1="100" y1="100" x2="32" y2="100" stroke="#27272a" stroke-width="3" stroke-linecap="round" />
                </g>
                <circle cx="100" cy="100" r="6" fill="#27272a" />
                <text x="20" y="114" text-anchor="middle" font-size="10" fill="#71717a" font-family="IBM Plex Mono, monospace">{{ $trim($range[0]) }}</text>
                <text x="180" y="114" text-anchor="middle" font-size="10" fill="#71717a" font-family="IBM Plex Mono, monospace">{{ $trim($range[1]) }}</text>
            </svg>
            <p class="text-center font-mono {{ $wall ? 'text-6xl leading-tight' : 'text-2xl' }} font-semibold tabular-nums" style="color: {{ $color }}" data-widget-value>{!! $liveValue !!}<span class="{{ $unitClass }}">{{ $unit }}</span></p>
            @break

        @case ('lamp')
            @php
                $on = $value !== null && $value >= 0.5;
                $timeline = $history['timeline'][$channel->key] ?? null;
                $onLabel = $channel->settings['on_label'] ?? 'Aktif';
                $offLabel = $channel->settings['off_label'] ?? 'Normal';
            @endphp
            <div class="{{ $wall ? 'mt-5 gap-5' : 'mt-3 gap-3' }} flex items-center">
                <span data-lamp class="{{ $wall ? 'h-16 w-16' : 'h-9 w-9' }} shrink-0 rounded-full border-2"
                      style="background-color: {{ $on ? $color : '#f4f4f5' }}; border-color: {{ $on ? $color : '#d4d4d8' }}; box-shadow: {{ $on ? '0 0 0 4px '.$color.'33' : 'none' }}"></span>
                <p class="font-mono {{ $wall ? 'text-5xl' : 'text-2xl' }} font-semibold" style="color: {{ $color }}" data-widget-value>{!! $liveValue !!}</p>
            </div>
            @if ($timeline)
                <div class="mt-3">
                    <div class="relative h-2.5 overflow-hidden rounded bg-zinc-100" title="Nyala ({{ $onLabel }}) / mati ({{ $offLabel }}), 24 jam terakhir">
                        @foreach ($timeline['segments'] as $s)
                            <span class="absolute inset-y-0" style="left: {{ round($s['left'], 3) }}%; width: {{ round($s['width'], 3) }}%; background-color: {{ $s['on'] ? '#007774' : '#d4d4d8' }}"></span>
                        @endforeach
                    </div>
                    <div class="mt-0.5 flex justify-between font-mono text-[0.625rem] text-zinc-400"><span>24 jam lalu</span><span>sekarang</span></div>
                    @if ($timeline['count'] === 0)
                        <p class="mt-1 text-[0.6875rem] text-zinc-500">Tidak ada perubahan dalam 24 jam.</p>
                    @else
                        <ul class="mt-1 space-y-0.5 text-[0.6875rem] text-zinc-600">
                            @foreach ($timeline['changes'] as $change)
                                @php $at = $change['at']->inDisplayTz(); @endphp
                                <li class="flex justify-between gap-2"><span class="font-mono tabular-nums text-zinc-500">{{ $at->format('H:i') }}@unless ($at->isToday()) <span class="text-zinc-400">{{ $at->format('d/m') }}</span>@endunless</span><span>{{ $change['on'] ? $onLabel : $offLabel }}</span></li>
                            @endforeach
                        </ul>
                        <p class="mt-1 text-[0.625rem] text-zinc-400">{{ $timeline['count'] }} perubahan dalam 24 jam</p>
                    @endif
                </div>
            @endif
            @break

        @case ('chart')
            {{-- Same look for every sensor of a type: the line takes the status
                 colour (like the number) and the Y axis starts from the gauge
                 range of the ALARM limits, widening only for readings beyond
                 it. "Atur grafik" colours are for the device's Riwayat only.
                 A card with a fixed scale ("Atur tampilan kartu") keeps exactly
                 its own min/max, apart from the shared scale of its type. --}}
            @php
                [$limLo, $limHi] = $channel->alarmLimits();
                [$yMin, $yMax] = $limLo === null && $limHi === null ? [null, null] : $channel->gaugeRange();
                $scaleGroup = $channel->sensor_type_id.'|'.$yMin.'|'.$yMax.'|'.$unit;
                if ($cardFixed) {
                    [$yMin, $yMax] = [$card['y_min'], $card['y_max']];
                    $scaleGroup = 'card|'.$device->identifier.'|'.$channel->key;
                }
                if (! $card['show_limits']) {
                    [$limLo, $limHi] = [null, null];
                }
            @endphp
            <p class="mt-1 font-mono {{ $wall ? 'text-6xl leading-tight' : 'text-2xl' }} font-semibold tabular-nums" style="color: {{ $color }}" data-widget-value>{!! $liveValue !!}<span class="{{ $unitClass }}">{{ $unit }}</span></p>
            @php $spark = $history['spark'][$channel->key] ?? []; @endphp
            {{-- The canvas is always there, so the first live reading of a new
                 board starts the line; the note hides once there is a point. --}}
            <div class="relative mt-2 {{ $wall ? 'h-32' : 'h-24' }}">
                <canvas data-spark="{{ json_encode($spark) }}" data-now="{{ now()->getTimestampMs() }}" data-color="{{ $color }}" data-scale="{{ $scaleGroup }}" @if ($cardFixed) data-fixed="1" @endif data-y-min="{{ $yMin }}" data-y-max="{{ $yMax }}" data-limit-lo="{{ $limLo }}" data-limit-hi="{{ $limHi }}" role="img" aria-label="Grafik 24 jam {{ $channel->label }}"></canvas>
                <p data-spark-empty class="absolute inset-0 flex items-center justify-center rounded bg-zinc-50 text-xs text-zinc-400" @if ($spark !== []) style="display:none" @endif>Belum ada data 24 jam</p>
            </div>
            @break

        @default
            <p class="{{ $wall ? 'my-4 text-7xl' : 'mt-3 text-4xl' }} font-mono font-semibold tabular-nums" style="color: {{ $color }}" data-widget-value>{!! $liveValue !!}<span class="{{ $wall ? 'metric-unit text-2xl' : 'metric-unit text-sm' }}">{{ $unit }}</span></p>
    @endswitch
    {{-- Shown only while OFFLINE (CSS on data-status): the value above is the last one received. --}}
    <p class="stale-note mt-1 text-center font-mono text-[0.625rem] uppercase tracking-wide text-zinc-400">Nilai terakhir · perangkat offline</p>

    @unless ($channel->isDigital())
        <dl class="mt-auto grid grid-cols-3 gap-1 border-t border-zinc-200/70 pt-2 text-center font-mono {{ $wall ? 'text-sm' : 'text-[0.6875rem]' }} tabular-nums" title="24 jam terakhir">
            @foreach (['min' => 'Min', 'avg' => 'Rata-rata', 'max' => 'Maks'] as $k => $label)
                <div><dt class="text-[0.625rem] text-zinc-400">{{ $label }}</dt><dd class="text-zinc-700">{{ $stats ? $channel->formatValue($stats[$k]) : '—' }}</dd></div>
            @endforeach
        </dl>
        <p class="mt-0.5 text-center text-[0.625rem] text-zinc-400">24 jam terakhir</p>
    @endunless

    @if ($wall)
        <p class="{{ $channel->isDigital() ? 'mt-auto' : 'mt-2' }} border-t border-zinc-200/70 pt-2 text-xs text-zinc-500">Diperbarui <span class="font-mono tabular-nums text-zinc-700" data-live="{{ $device->identifier }}" data-field="at" data-format="datetime">{{ $device->last_seen_at?->inDisplayTz()->format('d/m/Y H:i:s') ?? '—' }}</span></p>
    @endif
</div>
