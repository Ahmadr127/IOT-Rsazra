{{-- One agent and the boards plugged into its PC. --}}
@php
    $ports = $agent->portList();
    $blank = collect($ports)->where('state', 'unknown')->count();
    $canSend = $agent->online && ! $settingsError;
    // "Pasang & daftarkan" clicks per port (open, or finished within the hour).
    $intents = $installs->forAgent($agent);
    // What each port is, worked out once for the table and the hidden list.
    $rows = collect($ports)->map(function ($port) use ($usb, $agent, $intents) {
        $info = $usb->describe($port, $agent);
        $hello = $port['hello'] ?? null;
        $intent = $intents[$port['port']] ?? null;
        // The agent's USB snapshot is from right after flashing and still says
        // "waiting"; a board just registered by Pasang & daftarkan is registered.
        if (in_array($intent?->status, ['registered', 'checking'], true) && $intent->device && $hello
            && strcasecmp($hello['mac'] ?? '', (string) $intent->mac_address) === 0) {
            $info = array_merge($info, ['kind' => 'adopted', 'device' => $intent->device, 'pending' => null, 'needs_confirm' => true, 'force' => true]);
        }

        return ['port' => $port, 'info' => $info, 'intent' => $intent];
    });
    // A registered board leaves the table while it stays plugged in, unless a
    // Pasang ulang on it is under way or went wrong: that the admin must see.
    [$registered, $visible] = $rows->partition(fn ($row) => $row['info']['kind'] === 'adopted'
        && $row['port']['state'] !== 'working' && ! $row['info']['command'] && ! $row['info']['stalled']
        && (($row['port']['job']['ok'] ?? null) !== false));
@endphp
<section class="panel overflow-hidden">
    <div class="panel-head flex flex-wrap items-center gap-3">
        <h2 class="panel-title">{{ $agent->name }}</h2>
        @if ($agent->online)
            <span class="rounded bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">ONLINE</span>
        @else
            <span class="rounded bg-zinc-100 px-2 py-0.5 text-xs font-medium text-zinc-600">OFFLINE</span>
        @endif
        <span class="font-mono text-xs text-zinc-500">{{ $agent->identifier }}{{ $agent->host ? ' · '.$agent->host : '' }}{{ $agent->agent_version ? ' · v'.$agent->agent_version : '' }}</span>
        <div class="ml-auto flex items-center gap-2">
            @if ($blank > 0 && $canSend && $firmware)
                <form method="POST" action="{{ route('usb.install-all', $agent) }}" onsubmit="return confirm('Pasang firmware ke {{ $blank }} papan kosong di {{ $agent->name }}?')">
                    @csrf<input type="hidden" name="erase" value="0">
                    <button type="submit" class="btn-primary">Pasang semua ({{ $blank }})</button>
                </form>
            @endif
            @unless ($agent->isLocal())
                <form method="POST" action="{{ route('usb.agents.token', $agent) }}" onsubmit="return confirm('Ganti token? agent.json lama berhenti bekerja.')">
                    @csrf<button type="submit" class="text-xs text-zinc-500 hover:text-zinc-900">Ganti token</button>
                </form>
                <form method="POST" action="{{ route('usb.agents.destroy', $agent) }}" onsubmit="return confirm('Hapus agent {{ $agent->name }}?')">
                    @csrf @method('DELETE')<button type="submit" class="text-xs text-red-600 hover:text-red-800">Hapus</button>
                </form>
            @endunless
        </div>
    </div>

    @if (! $agent->online)
        <p class="panel-body text-sm text-zinc-500">
            Agent belum tersambung{{ $agent->last_seen_at ? ' sejak '.$agent->last_seen_at->inDisplayTz()->format('d/m H:i') : '' }}.
            @if ($agent->isLocal())
                @include('usb._local_hint')
            @else
            Klik dua kali <code class="font-mono">azra-usb-agent.exe</code> di PC itu (sekali, setujui izin administrator; agent memasang dirinya sendiri); file agent yang diunduh di PC itu diambil otomatis dari folder Downloads.
            @endif
        </p>
    @elseif (empty($ports))
        <p class="panel-body text-sm text-zinc-500">Belum ada ESP yang dicolok. (Hanya chip USB ESP: CP210x, CH340/CH9102, FTDI, USB bawaan ESP.)</p>
    @else
        @if ($visible->isNotEmpty())
        <div class="overflow-x-auto">
            <table class="table-ops">
                <thead><tr><th>Port</th><th>Papan</th><th>Status</th><th class="col-actions">Aksi</th></tr></thead>
                <tbody>
                    @foreach ($visible as $row)
                        @php
                            ['port' => $port, 'info' => $info, 'intent' => $intent] = $row;
                            $hello = $port['hello'] ?? null;
                            $job = $port['job'] ?? null;
                            // The board already has an entry: installing puts it back there.
                            $known = $installs->knownDevice($hello);
                            $portSlug = $agent->id.'-'.\Illuminate\Support\Str::slug($port['port']);
                            $fieldId = 'install-name-'.$portSlug;
                            $locationId = 'install-location-'.$portSlug;
                            $panelId = 'install-panel-'.$portSlug;
                            $oneClick = $canSend && $info['can_install'] && $firmware && ! $intent?->isOpen() && $info['kind'] !== 'adopted' && ! $known;
                            // Pasang & daftarkan running: the website registers this board itself.
                            $auto = $installs->isAutoRegistering($intent);
                        @endphp
                        <tr data-port-row="{{ $panelId }}">
                            <td class="whitespace-nowrap font-mono text-sm font-semibold">{{ $port['port'] }}<span class="block text-[0.625rem] font-normal text-zinc-500">{{ $port['chip'] ?? '' }}</span></td>
                            <td class="font-mono text-xs text-zinc-600">
                                @if ($hello)
                                    MAC {{ $hello['mac'] ?? '—' }} · fw {{ $hello['fw'] ?? '—' }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="text-sm">
                                @switch($info['kind'])
                                    @case('probing') <span class="text-zinc-500">Memeriksa...</span> @break
                                    @case('busy') <span class="text-amber-700">Port sedang dipakai program lain (Serial Monitor/PuTTY?)</span> @break
                                    @case('unknown') <span class="text-zinc-700">Kosong / firmware lain</span> @break
                                    @case('working') <span class="{{ $info['stalled'] ? 'text-red-700' : 'text-azra-700' }}">Sedang dipasang...</span> @break
                                    @case('unconfigured') <span class="text-amber-700">Firmware Azra, belum ada Wi-Fi/server</span> @break
                                    @case('lobby')
                                        <span class="text-azra-700">Menunggu pendaftaran · kode <b class="font-mono">{{ $hello['code'] ?? '' }}</b></span>
                                        @if (! $info['pending'] || ! $info['pending']->isActive())
                                            @php
                                                // Give a fresh install a minute to boot and join Wi-Fi before warning.
                                                $since = $job['at'] ?? $port['checked_at'] ?? null;
                                                $late = $since === null || now()->timestamp - (int) $since >= 60;
                                                $ssid = $hello['wifi_ssid'] ?? '';
                                            @endphp
                                            @if ($intent)
                                                {{-- The Pasang & daftarkan steps below say where it stands. --}}
                                            @elseif ($late)
                                                <span class="block text-xs text-amber-700">
                                                    Belum muncul di server: papan tidak bisa menjangkau server.
                                                    Pastikan Wi-Fi <b>{{ $ssid !== '' ? $ssid : '(kosong)' }}</b> menyala dan server
                                                    <span class="font-mono">{{ app(\App\Services\Settings::class)->get('broker_host') }}</span> tersambung ke jaringan yang sama,
                                                    atau ubah Wi-Fi papan baru di Pengaturan lalu klik <b>Kirim setting saja</b>.
                                                </span>
                                            @else
                                                <span class="block text-xs text-zinc-500">Belum muncul di server{{ $ssid !== '' ? ' (Wi-Fi '.$ssid.')' : '' }}...</span>
                                            @endif
                                        @endif
                                        @break
                                    @case('adopted')
                                        <span class="text-zinc-700">Sudah terdaftar:
                                            <a href="{{ route('devices.show', $info['device']) }}" class="text-azra-500 hover:underline">{{ $info['device']->name }}</a>
                                        </span>
                                        @break
                                    @case('orphaned')
                                        {{-- Login of a device deleted on the website: Pasang wipes it, so this is just a new board. --}}
                                        <span class="text-zinc-700">Papan baru · belum terdaftar</span>
                                        <span class="block text-xs text-zinc-500">Klik Pasang agar papan muncul di "Perangkat baru menunggu".</span>
                                        @break
                                @endswitch
                                @if ($known && $info['kind'] !== 'adopted')
                                    <span class="block text-xs text-zinc-500">Papan ini sudah punya perangkat: <a href="{{ route('devices.show', $known) }}" class="text-azra-500 hover:underline">{{ $known->name }}</a></span>
                                @endif
                                @if ($info['command'])
                                    @if ($info['command']['late'])
                                        <div class="mt-1 text-xs text-red-700">
                                            Agent tidak menanggapi perintah {{ $info['command']['kind'] === 'install' ? 'pasang' : 'kirim setting' }} ({{ $info['command']['age'] }} detik).
                                            Pastikan agent berjalan dan versinya terbaru, lalu klik lagi.
                                        </div>
                                    @else
                                        <div class="mt-1 text-xs text-zinc-600">Menunggu agent menerima perintah... ({{ $info['command']['age'] }} detik)</div>
                                    @endif
                                @endif
                                @if ($job && $info['stalled'])
                                    <div class="mt-1 text-xs text-red-700">
                                        Macet: tidak ada kabar dari agent sejak {{ \Illuminate\Support\Carbon::createFromTimestamp($job['seen_at'])->inDisplayTz()->format('H:i:s') }}
                                        ({{ $job['message'] ?? '' }}). Jangan cabut papan bila sedang menulis firmware; tunggu sebentar, lalu klik {{ ($info['kind'] ?? '') === 'adopted' ? 'Pasang ulang' : 'Pasang' }} lagi.
                                    </div>
                                @elseif ($job)
                                    @php $failed = ($job['ok'] ?? null) === false; $done = ($job['ok'] ?? null) === true; @endphp
                                    <div class="mt-1 text-xs {{ $failed ? 'text-red-700' : ($done ? 'text-emerald-700' : 'text-zinc-600') }}">
                                        {{ $job['message'] ?? '' }}
                                        @if (! $failed && ! $done && ($job['step'] ?? '') === 'flash')
                                            <span class="font-mono">{{ number_format((float) ($job['progress'] ?? 0), 0) }}%</span>
                                            <span class="mt-1 block h-1.5 w-48 overflow-hidden rounded bg-zinc-200"><span class="block h-full bg-azra-500" style="width: {{ (float) ($job['progress'] ?? 0) }}%"></span></span>
                                        @endif
                                    </div>
                                @endif
                                @if ($intent)
                                    @include('usb._install_steps', ['intent' => $intent, 'steps' => $installs->steps($intent, $port)])
                                @endif
                            </td>
                            <td class="col-actions">
                                {{-- One row: buttons and text links share a centre line, like the Perangkat Aksi column. --}}
                                <div class="inline-flex items-center justify-end gap-3 text-xs leading-5">
                                    @if ($oneClick)
                                        {{-- Opens the name + location panel under this row; nothing is flashed until "Mulai pasang". --}}
                                        <button type="button" class="btn-primary whitespace-nowrap" data-install-toggle="{{ $panelId }}" aria-controls="{{ $panelId }}">Pasang &amp; daftarkan</button>
                                    @endif
                                    @if ($auto)
                                        {{-- Daftarkan would race the automatic registration; Pasang / Kirim setting would cancel it.
                                             They come back if the click fails or expires. --}}
                                        <span class="whitespace-nowrap text-azra-700" data-auto-registering>Sedang didaftarkan otomatis…</span>
                                    @endif
                                    @if ($info['pending']?->isActive() && ! $auto)
                                        <a href="{{ route('devices.register.create', $info['pending']) }}" class="btn-primary">Daftarkan</a>
                                    @endif
                                    @if ($canSend && $info['can_install'] && $firmware && ! $auto)
                                        {{-- "Pasang ulang" only for a board that is really registered; anything else is a fresh install. --}}
                                        <form method="POST" action="{{ route('usb.install', $agent) }}" class="m-0 inline-flex"
                                              @if ($info['needs_confirm'] || $known) onsubmit="return confirm('{{ $installs->reinstallQuestion($hello) }}')" @endif>
                                            @csrf
                                            <input type="hidden" name="port" value="{{ $port['port'] }}">
                                            <input type="hidden" name="kind" value="install">
                                            <input type="hidden" name="erase" value="0">
                                            <input type="hidden" name="force" value="{{ $info['force'] ? 1 : 0 }}">
                                            <button type="submit" class="{{ ! $oneClick && in_array($info['kind'], ['unknown', 'orphaned'], true) ? 'btn-primary' : 'btn-secondary' }}">{{ $info['kind'] === 'adopted' || $known ? 'Pasang ulang' : 'Pasang' }}</button>
                                        </form>
                                    @endif
                                    @if ($canSend && $port['state'] === 'azra' && ! $auto)
                                        <form method="POST" action="{{ route('usb.install', $agent) }}" class="m-0 inline-flex">
                                            @csrf
                                            <input type="hidden" name="port" value="{{ $port['port'] }}">
                                            <input type="hidden" name="kind" value="provision">
                                            <button type="submit" class="m-0 border-0 bg-transparent p-0 text-xs leading-5 text-zinc-600 hover:text-zinc-900" title="Kirim Wi-Fi, alamat server dan kata sandi lobby saja, tanpa flash">Kirim setting saja</button>
                                        </form>
                                    @endif
                                    @if ($agent->online && in_array($port['state'], ['unknown', 'busy'], true))
                                        <form method="POST" action="{{ route('usb.probe', $agent) }}" class="m-0 inline-flex">
                                            @csrf<input type="hidden" name="port" value="{{ $port['port'] }}">
                                            <button type="submit" class="m-0 border-0 bg-transparent p-0 text-xs leading-5 text-zinc-500 hover:text-zinc-900">Periksa lagi</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @if ($oneClick)
                            {{-- "Pasang & daftarkan": flash, then register under this name and location when the board shows up.
                                 Not offered for a registered board: Pasang ulang first (it asks), then register.
                                 Each port's open state and typed values are its own and survive the 2 s refresh
                                 and page reloads (see usb/index), so several ports can be filled at once. --}}
                            <tr id="{{ $panelId }}" class="bg-azra-50/60" data-install-panel @if (old('port') !== $port['port']) hidden @endif>
                                <td colspan="4" class="!py-3">
                                    <form method="POST" action="{{ route('usb.install-register', $agent) }}" class="flex flex-wrap items-end gap-3">
                                        @csrf
                                        <input type="hidden" name="port" value="{{ $port['port'] }}">
                                        <input type="hidden" name="erase" value="0">
                                        <p class="w-full text-xs text-zinc-600">Pasang &amp; daftarkan papan di <b class="font-mono">{{ $port['port'] }}</b>: isi nama dan lokasi, lalu klik <b>Mulai pasang</b>. <span class="whitespace-nowrap"><x-required /> wajib diisi</span></p>
                                        <label for="{{ $fieldId }}" class="min-w-[12rem] flex-1 text-xs text-zinc-600">Nama perangkat <x-required />
                                            <input id="{{ $fieldId }}" name="name" type="text" data-keep maxlength="150" required
                                                   value="{{ old('port') === $port['port'] ? old('name') : '' }}"
                                                   class="field mt-1 py-1 text-sm" placeholder="AC Ruang Server Lt. 2">
                                        </label>
                                        <label for="{{ $locationId }}" class="min-w-[12rem] flex-1 text-xs text-zinc-600">Lokasi <x-required />
                                            <input id="{{ $locationId }}" name="location" type="text" data-keep maxlength="150" required
                                                   value="{{ old('port') === $port['port'] ? old('location') : '' }}"
                                                   class="field mt-1 py-1 text-sm" placeholder="Ruang server Lt. 2">
                                        </label>
                                        <p class="w-full text-xs text-zinc-600">Sensor <x-required />: pasang minimal satu sensor ke papan sebelum mulai. Sensor dikenali otomatis; bila tidak ada sensor terbaca, pendaftaran dibatalkan.</p>
                                        <div class="flex items-center gap-2">
                                            <button type="submit" class="btn-primary whitespace-nowrap">Mulai pasang</button>
                                            <button type="button" class="btn-secondary" data-install-cancel="{{ $panelId }}">Batal</button>
                                        </div>
                                    </form>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
        @if ($registered->isNotEmpty())
            {{-- Registered boards still plugged in: out of the way, but Pasang ulang stays possible. --}}
            {{-- id + data-keep-open: the 2 s refresh keeps it open or closed as the user left it. --}}
            <details id="hidden-boards-{{ $agent->id }}" data-keep-open class="panel-body text-xs text-zinc-500">
                <summary class="cursor-pointer hover:text-zinc-900">{{ $registered->count() }} papan terdaftar disembunyikan</summary>
                <ul class="mt-2 space-y-2">
                    @foreach ($registered as $row)
                        @php ['port' => $port, 'info' => $info, 'intent' => $intent] = $row; @endphp
                        <li>
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="font-mono font-semibold text-zinc-700">{{ $port['port'] }}</span>
                                <a href="{{ route('devices.show', $info['device']) }}" class="text-azra-500 hover:underline">{{ $info['device']->name }}</a>
                                @if ($canSend && $info['can_install'] && $firmware)
                                    <form method="POST" action="{{ route('usb.install', $agent) }}" class="m-0 inline-flex"
                                          onsubmit="return confirm('{{ $installs->reinstallQuestion($port['hello'] ?? null) }}')">
                                        @csrf
                                        <input type="hidden" name="port" value="{{ $port['port'] }}">
                                        <input type="hidden" name="kind" value="install">
                                        <input type="hidden" name="erase" value="0">
                                        <input type="hidden" name="force" value="1">
                                        <button type="submit" class="btn-secondary">Pasang ulang</button>
                                    </form>
                                @endif
                            </div>
                            @if ($intent)
                                @include('usb._install_steps', ['intent' => $intent, 'steps' => $installs->steps($intent, $port)])
                            @endif
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    @endif
</section>
