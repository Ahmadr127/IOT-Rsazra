<?php

namespace App\Support;

use App\Models\DeviceChannel;
use App\Models\SensorType;

// The sensors a board found by itself, from its lobby hello or /info
// (hardware column), and the sensor rows the device form starts with.
//   One-Wire: every DS18B20 on the bus ("probes": [{rom, t}]).
//   DHT:      AM2301/DHT21/DHT22 on GPIO25/26/27 ("dht": [{pin, model, t, h}],
//             firmware 2.4.0; older firmware sends no "dht" at all).
// A detected DS18B20 becomes "Suhu N"; a DHT becomes "Suhu N" and
// "Kelembapan N". Analog and digital sensors cannot be detected, so they are
// never added here. A configured sensor the board no longer reports is
// dropped from the form (and listed, so the admin sees why).
final class SensorDetection
{
    /**
     * @param  list<array{rom: string, t: ?float}>  $oneWire
     * @param  list<array{pin: int, model: string, t: ?float, h: ?float}>  $dht
     * @param  list<int>  $dhtScan  pins the board searched for a DHT
     */
    private function __construct(
        public readonly bool $reported,
        public readonly bool $dhtSupported,
        public readonly array $oneWire,
        public readonly array $dht,
        public readonly array $dhtScan,
    ) {}

    /** @param  array<string, mixed>|null  $hardware  devices.hardware / pending_devices.hardware */
    public static function fromHardware(?array $hardware): self
    {
        $hardware ??= [];

        return new self(
            array_key_exists('probes', $hardware),
            array_key_exists('dht', $hardware),
            array_values($hardware['probes'] ?? []),
            array_values($hardware['dht'] ?? []),
            array_values($hardware['dht_scan'] ?? DeviceChannel::DHT_PROBE_PINS),
        );
    }

    /** Sensor model from the family code of a One-Wire ROM. */
    public static function oneWireModel(string $rom): string
    {
        return match (strtoupper(substr($rom, 0, 2))) {
            '28' => 'DS18B20',
            '10' => 'DS18S20',
            '22' => 'DS1822',
            '3B' => 'MAX31850',
            default => 'One-Wire',
        };
    }

    public function isEmpty(): bool
    {
        return $this->oneWire === [] && $this->dht === [];
    }

    /** "2× DS18B20, 1× AM2301/DHT22", or '' when nothing was found. */
    public function summary(): string
    {
        $counts = [];
        foreach ($this->oneWire as $p) {
            $model = self::oneWireModel($p['rom']);
            $counts[$model] = ($counts[$model] ?? 0) + 1;
        }
        foreach ($this->dht as $d) {
            $model = $d['model'] ?? 'DHT';
            $counts[$model] = ($counts[$model] ?? 0) + 1;
        }

        return collect($counts)->map(fn (int $n, string $model) => "{$n}× {$model}")->join(', ');
    }

    /** Identity of what was found, to tell whether a newer report differs. */
    public function signature(): string
    {
        $roms = array_column($this->oneWire, 'rom');
        $pins = array_map('intval', array_column($this->dht, 'pin'));
        sort($roms);
        sort($pins);

        return implode(',', $roms).'|'.implode(',', $pins);
    }

    /**
     * Rows for a new device: everything that was found.
     *
     * @return array{channels: list<array<string, mixed>>, notes: list<string>}
     */
    public function newDeviceRows(): array
    {
        return $this->rows(array_column($this->oneWire, 'rom'), array_map('intval', array_column($this->dht, 'pin')), [], DeviceSetup::MAX_CHANNELS);
    }

    /**
     * Rows for an existing device: its sensors that are still found (or that
     * cannot be detected: analog, digital, a probe not chosen yet), plus
     * sensors found that it does not have yet.
     *
     * @param  list<array<string, mixed>>  $rows  DeviceSetup::formValues()['channels']
     * @return array{channels: list<array<string, mixed>>, dropped: list<string>, added: list<string>, notes: list<string>}
     */
    public function prefill(array $rows): array
    {
        if (! $this->reported) {
            return ['channels' => $rows, 'dropped' => [], 'added' => [], 'notes' => []];
        }
        $roms = array_flip(array_column($this->oneWire, 'rom'));
        $pins = array_flip(array_map('intval', array_column($this->dht, 'pin')));

        $kept = [];
        $dropped = [];
        $usedRoms = [];
        $usedPins = [];
        foreach ($rows as $row) {
            $driver = $row['driver'] ?? null;
            $rom = is_string($row['rom'] ?? null) ? strtoupper($row['rom']) : '';
            $pin = (int) ($row['pin'] ?? 0);
            if ($driver === 'ds18b20' && $rom !== '' && ! isset($roms[$rom])) {
                $dropped[] = "{$row['label']} (One-Wire {$rom})";
            } elseif ($driver === 'dht' && $this->dhtSupported && ! isset($pins[$pin])) {
                $dropped[] = "{$row['label']} (DHT GPIO{$pin})";
            } else {
                if ($driver === 'ds18b20' && $rom !== '') {
                    $usedRoms[$rom] = true;
                }
                if ($driver === 'dht') {
                    $usedPins[$pin] = true;
                }
                $kept[] = $row + ['reading' => $this->readingFor($row)];
            }
        }

        $newRoms = array_values(array_filter(array_column($this->oneWire, 'rom'), fn ($rom) => ! isset($usedRoms[$rom])));
        $newPins = array_values(array_filter(array_map('intval', array_column($this->dht, 'pin')), fn ($pin) => ! isset($usedPins[$pin])));
        // A new sensor never takes the name of one that was just dropped, so the notes stay clear.
        $more = $this->rows($newRoms, $newPins, array_column($rows, 'label'), DeviceSetup::MAX_CHANNELS - count($kept));

        return [
            'channels' => array_merge($kept, $more['channels']),
            'dropped' => $dropped,
            'added' => array_column($more['channels'], 'label'),
            'notes' => $more['notes'],
        ];
    }

    /**
     * @param  list<string>  $roms
     * @param  list<int>  $pins
     * @param  list<string>  $labels  names already used ("Suhu 1" ...)
     * @return array{channels: list<array<string, mixed>>, notes: list<string>}
     */
    private function rows(array $roms, array $pins, array $labels, int $room): array
    {
        $temperature = SensorType::defaultTemperature();
        $humidity = SensorType::defaultHumidity();
        $notes = [];
        $rows = [];
        $name = function (string $base) use (&$labels): string {
            for ($n = 1; in_array("{$base} {$n}", $labels, true); $n++);
            $labels[] = "{$base} {$n}";

            return "{$base} {$n}";
        };

        if (($roms !== [] || $pins !== []) && ! $temperature) {
            $notes[] = 'Tidak ada jenis sensor suhu One-Wire di "Jenis sensor"; suhu yang terdeteksi tidak ditambahkan.';
        }
        if ($pins !== [] && ! $humidity) {
            $notes[] = 'Tidak ada jenis sensor kelembapan (driver DHT) di "Jenis sensor"; kelembapan yang terdeteksi tidak ditambahkan.';
        }
        foreach ($roms as $rom) {
            if ($temperature) {
                $rows[] = array_merge($temperature->channelDefaults(), ['key' => null, 'label' => $name($temperature->name), 'driver' => 'ds18b20', 'rom' => $rom]);
            }
        }
        foreach ($pins as $pin) {
            if ($temperature) {
                $rows[] = array_merge($temperature->channelDefaults(), ['key' => null, 'label' => $name($temperature->name), 'driver' => 'dht', 'pin' => $pin, 'measure' => 'temperature']);
            }
            if ($humidity) {
                $rows[] = array_merge($humidity->channelDefaults(), ['key' => null, 'label' => $name($humidity->name), 'driver' => 'dht', 'pin' => $pin, 'measure' => 'humidity']);
            }
        }

        if (count($rows) > max($room, 0)) {
            $notes[] = 'Sensor terdeteksi lebih banyak dari batas '.DeviceSetup::MAX_CHANNELS.' sensor per perangkat; sisanya tidak ditambahkan.';
            $rows = array_slice($rows, 0, max($room, 0));
        }

        return [
            'channels' => array_map(fn (array $row) => $row + ['reading' => $this->readingFor($row)], $rows),
            'notes' => $notes,
        ];
    }

    /** Value the board reported for this row just now, as text ("24.50 °C"), or null. */
    private function readingFor(array $row): ?string
    {
        $driver = $row['driver'] ?? null;
        if ($driver === 'ds18b20' && is_string($row['rom'] ?? null)) {
            foreach ($this->oneWire as $p) {
                if ($p['rom'] === strtoupper($row['rom'])) {
                    return $p['t'] === null ? 'tidak terbaca' : number_format((float) $p['t'], 2).' °C';
                }
            }
        }
        if ($driver === 'dht') {
            foreach ($this->dht as $d) {
                if ((int) $d['pin'] === (int) ($row['pin'] ?? 0)) {
                    $humidity = ($row['measure'] ?? '') === 'humidity';
                    $value = $humidity ? ($d['h'] ?? null) : ($d['t'] ?? null);

                    return $value === null ? 'tidak terbaca' : number_format((float) $value, 1).($humidity ? ' %RH' : ' °C');
                }
            }
        }

        return null;
    }
}
