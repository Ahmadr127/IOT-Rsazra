<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\SensorType;
use App\Models\User;
use App\Services\DeviceAdoption;
use App\Services\Mqtt\BrokerAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Sensors filled in from what the board found (firmware 2.4.0: DS18B20 on
// the One-Wire bus, AM2301/DHT22 on GPIO25-27). The broker is a recorder.
class SensorDetectionTest extends TestCase
{
    use RefreshDatabase;

    private const CLAIM = 'fedcba9876543210fedcba9876543210';

    private const ROM_A = '28B641DC0000009C';

    private const ROM_B = '282980D8000000E8';

    private \ArrayObject $calls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calls = new \ArrayObject;
        $this->app->instance(BrokerAccounts::class, new class($this->calls) extends BrokerAccounts
        {
            public function __construct(private \ArrayObject $calls) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function syncDevice(Device $device, string $token): void {}

            public function deleteDevice(Device $device): void {}

            public function setEnabled(Device $device): void {}

            public function publish(string $topic, string $payload, bool $retain = false): void
            {
                $this->calls[] = [$topic, $payload];
            }
        });
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function hello(array $extra = [], string $fw = '2.4.0'): PendingDevice
    {
        return app(DeviceAdoption::class)->recordHello(self::CLAIM, json_encode($extra + [
            'mac' => 'AA:BB:CC:DD:EE:05', 'fw' => $fw, 'code' => '3210', 'cfg' => 0,
            'probes' => [['rom' => self::ROM_A, 't' => 24.5], ['rom' => self::ROM_B, 't' => 18.25]],
            'dht' => [['pin' => 25, 'model' => 'AM2301/DHT22', 't' => 26.1, 'h' => 61.4]],
            'dht_scan' => [25, 26, 27],
        ]));
    }

    /** The form as the browser would send it, from the page's starting rows. */
    private function formData(array $rows, array $overrides = []): array
    {
        $channels = array_map(fn (array $r) => array_filter([
            'key' => $r['key'] ?? null, 'sensor_type_id' => (string) $r['sensor_type_id'], 'driver' => $r['driver'] ?? null,
            'label' => $r['label'], 'unit' => $r['unit'] ?? null, 'rom' => $r['rom'] ?? null, 'pin' => isset($r['pin']) ? (string) $r['pin'] : null,
            'measure' => $r['measure'] ?? null,
            'min' => $r['min'] ?? null, 'max' => $r['max'] ?? null, 'v_min' => $r['v_min'] ?? null, 'v_max' => $r['v_max'] ?? null, 'divider' => $r['divider'] ?? null,
            'rule_min' => isset($r['rule_min']) ? (string) $r['rule_min'] : '', 'rule_max' => isset($r['rule_max']) ? (string) $r['rule_max'] : '',
        ], fn ($v) => $v !== null), $rows);

        return array_merge([
            'target' => 'new', 'name' => 'Ruang server', 'is_enabled' => '1', 'onewire_pin' => '4', 'interval_seconds' => '2',
            'confirm_seconds' => '5', 'clear_seconds' => '5', 'online_timeout_seconds' => '120', 'channels' => $channels,
        ], $overrides);
    }

    public function test_kelembapan_type_is_seeded_for_dht_humidity(): void
    {
        $type = SensorType::defaultHumidity();
        $this->assertSame('Kelembapan', $type->name);
        $this->assertSame('dht', $type->driver);
        $this->assertSame('%RH', $type->unit);
        $this->assertSame(70.0, $type->rule_max);
        $this->assertSame('gauge', $type->display);
        $this->assertSame([0.0, 100.0], [$type->range_min, $type->range_max]);
        $this->assertSame('DHT (suhu+kelembapan)', SensorType::DRIVERS['dht']);
    }

    public function test_detected_ds18b20_and_dht_fill_in_the_registration_form(): void
    {
        $pending = $this->hello();
        $this->assertSame([['pin' => 25, 'model' => 'AM2301/DHT22', 't' => 26.1, 'h' => 61.4]], $pending->hardware['dht']);

        $response = $this->actingAs($this->admin())->get(route('devices.adopt.create', $pending))->assertOk()
            ->assertSee('Ditemukan:')->assertSee('2× DS18B20, 1× AM2301/DHT22')
            ->assertSee('Pengaturan tambahan (opsional)')->assertSee('Deteksi ulang')
            // The old manual check against the serial monitor is gone.
            ->assertDontSee('serial monitor');

        $rows = $response->viewData('form')['channels'];
        $suhu = SensorType::defaultTemperature()->id;
        $kelembapan = SensorType::defaultHumidity()->id;
        $this->assertSame(['Suhu 1', 'Suhu 2', 'Suhu 3', 'Kelembapan 1'], array_column($rows, 'label'));
        $this->assertSame([$suhu, $suhu, $suhu, $kelembapan], array_column($rows, 'sensor_type_id'));
        $this->assertSame(['ds18b20', 'ds18b20', 'dht', 'dht'], array_column($rows, 'driver'));
        $this->assertSame(self::ROM_A, $rows[0]['rom']);
        $this->assertSame([25, 'temperature'], [$rows[2]['pin'], $rows[2]['measure']]);
        $this->assertSame([25, 'humidity'], [$rows[3]['pin'], $rows[3]['measure']]);
        $this->assertSame(70.0, $rows[3]['rule_max']);   // default ALARM of the type
        $this->assertSame('61.4 %RH', $rows[3]['reading']);

        // Name -> Daftarkan: the prefilled form is all it takes.
        $this->actingAs($this->admin())->post(route('devices.adopt.store', $pending), $this->formData($rows))->assertRedirect();
        $device = Device::query()->where('name', 'Ruang server')->sole();
        $this->assertSame(['s1', 's2', 's3', 's4'], $device->channels->pluck('key')->all());
        $this->assertSame(['ds18b20', 'ds18b20', 'dht', 'dht'], $device->channels->pluck('type')->all());
        $this->assertSame('%RH', $device->channels[3]->unit);

        $config = json_decode(collect($this->calls)->firstWhere(0, "rsazra/devices/{$device->identifier}/config")[1], true);
        $this->assertSame(['key' => 's3', 'type' => 'dht', 'pin' => 25, 'measure' => 'temperature'], $config['channels'][2]);
        $this->assertSame(['key' => 's4', 'type' => 'dht', 'pin' => 25, 'measure' => 'humidity'], $config['channels'][3]);
    }

    public function test_nothing_detected_adds_no_rows_and_says_so(): void
    {
        // Analog and digital sensors cannot be detected: they are never pre-added.
        $pending = $this->hello(['probes' => [], 'dht' => []]);

        $response = $this->actingAs($this->admin())->get(route('devices.adopt.create', $pending))->assertOk()
            ->assertSee('Tidak ada sensor terdeteksi')->assertSee('tambahkan manual di Pengaturan tambahan');
        $this->assertSame([], $response->viewData('form')['channels']);

        $this->actingAs($this->admin())->post(route('devices.adopt.store', $pending), $this->formData([]))
            ->assertSessionHasErrors('channels');
        $this->assertSame(0, Device::query()->count());
    }

    public function test_old_firmware_gets_ds18b20_only_and_a_hint_to_update(): void
    {
        $pending = $this->hello(['dht' => null], '2.3.2');
        $this->assertArrayNotHasKey('dht', $pending->hardware);

        $response = $this->actingAs($this->admin())->get(route('devices.adopt.create', $pending))->assertOk()
            ->assertSee('belum mencari sensor AM2301/DHT22');
        $this->assertSame(['Suhu 1', 'Suhu 2'], array_column($response->viewData('form')['channels'], 'label'));
    }

    public function test_a_bad_dht_entry_is_skipped_without_losing_the_report(): void
    {
        $pending = $this->hello(['dht' => [['pin' => 2, 't' => 20], ['pin' => 26, 'h' => 250], ['pin' => 27, 'model' => 'AM2301/DHT22', 't' => null, 'h' => null]]]);

        $this->assertCount(2, $pending->hardware['probes']);
        $this->assertSame([27], array_column($pending->hardware['dht'], 'pin'));
    }

    public function test_sensors_no_longer_detected_are_dropped_from_the_edit_form(): void
    {
        $device = Device::query()->create(['identifier' => 'dev-0001', 'name' => 'Server', 'device_type' => 'sensors', 'is_enabled' => true]);
        $suhu = SensorType::defaultTemperature()->id;
        $device->channels()->create(['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'sensor_type_id' => $suhu, 'settings' => ['rom' => self::ROM_A], 'position' => 0]);
        $device->channels()->create(['key' => 's2', 'label' => 'Suhu 2', 'type' => 'ds18b20', 'unit' => '°C', 'sensor_type_id' => $suhu, 'settings' => ['rom' => self::ROM_B], 'position' => 1]);
        $device->channels()->create(['key' => 's3', 'label' => 'Suhu 3', 'type' => 'dht', 'unit' => '°C', 'sensor_type_id' => $suhu, 'settings' => ['pin' => 25, 'measure' => 'temperature'], 'position' => 2]);
        $device->channels()->create(['key' => 's4', 'label' => 'Tekanan', 'type' => 'analog', 'unit' => 'bar', 'sensor_type_id' => SensorType::query()->where('driver', 'analog')->value('id'),
            'settings' => ['pin' => 34, 'min' => 0, 'max' => 10, 'v_min' => 0.5, 'v_max' => 4.5, 'divider' => 1.5], 'position' => 3]);
        // The board now reports only probe A, no DHT, and a new DHT on GPIO26.
        $device->forceFill(['adopted_at' => now(), 'hardware' => ['probes' => [['rom' => self::ROM_A, 't' => 22.0]], 'dht' => [['pin' => 26, 'model' => 'AM2301/DHT22', 't' => 23.0, 'h' => 50.0]], 'dht_scan' => [25, 26, 27]], 'hardware_at' => now()])->save();

        $response = $this->actingAs($this->admin())->get(route('devices.edit', $device))->assertOk()
            ->assertSee('Tidak terdeteksi lagi oleh papan')->assertSee('Suhu 2 (One-Wire '.self::ROM_B.')')->assertSee('Suhu 3 (DHT GPIO25)')
            ->assertSee('Sensor baru terdeteksi dan ditambahkan');
        $form = $response->viewData('form');
        // Analog cannot be detected, so it stays; the new DHT gets names no sensor had.
        $this->assertSame(['Suhu 1', 'Tekanan', 'Suhu 4', 'Kelembapan 1'], array_column($form['channels'], 'label'));
        $this->assertSame(['s1', 's4', null, null], array_column($form['channels'], 'key'));

        $this->actingAs($this->admin())->put(route('devices.update', $device), $this->formData($form['channels'], ['name' => 'Server']))->assertRedirect();
        $this->assertSame(['s1', 's4', 's5', 's6'], $device->fresh()->channels->pluck('key')->all());
    }

    public function test_a_board_with_old_firmware_keeps_its_dht_sensors(): void
    {
        $device = Device::query()->create(['identifier' => 'dev-0002', 'name' => 'Server', 'device_type' => 'sensors', 'is_enabled' => true]);
        $device->channels()->create(['key' => 's1', 'label' => 'Kelembapan 1', 'type' => 'dht', 'unit' => '%RH', 'sensor_type_id' => SensorType::defaultHumidity()->id, 'settings' => ['pin' => 25, 'measure' => 'humidity']]);
        $device->forceFill(['hardware' => ['probes' => []], 'hardware_at' => now()])->save();  // no "dht": cannot tell

        $form = $this->actingAs($this->admin())->get(route('devices.edit', $device))->assertOk()->viewData('form');
        $this->assertSame(['Kelembapan 1'], array_column($form['channels'], 'label'));
        $this->assertSame([], $form['dropped']);
    }

    public function test_dht_rows_cannot_share_a_value_or_a_pin_with_other_sensors(): void
    {
        $pending = $this->hello();
        $hum = SensorType::defaultHumidity()->id;
        $digital = SensorType::query()->create(['name' => 'Pintu', 'driver' => 'digital', 'decimals' => 0,
            'settings' => ['pull' => 'up', 'active_low' => false, 'on_label' => 'Terbuka', 'off_label' => 'Tertutup', 'alarm_when' => 'on']]);
        $row = ['sensor_type_id' => $hum, 'driver' => 'dht', 'label' => 'K', 'unit' => '%RH', 'pin' => 25, 'measure' => 'humidity'];

        $this->actingAs($this->admin())->post(route('devices.adopt.store', $pending), $this->formData([
            $row, $row,
            array_merge($row, ['pin' => 4]),
        ]))->assertSessionHasErrors(['channels.1.pin', 'channels.2.pin']);

        $data = $this->formData([array_merge($row, ['pin' => 26])]);
        $data['channels'][] = ['sensor_type_id' => (string) $digital->id, 'label' => 'Pintu', 'pin' => '26', 'pull' => 'up', 'active_low' => '0', 'on_label' => 'Terbuka', 'off_label' => 'Tertutup'];
        $this->actingAs($this->admin())->post(route('devices.adopt.store', $pending), $data)->assertSessionHasErrors('channels.1.pin');

        // A board on old firmware cannot read DHT sensors.
        $old = $this->hello(['dht' => null], '2.3.2');
        $this->actingAs($this->admin())->post(route('devices.adopt.store', $old), $this->formData([$row]))->assertSessionHasErrors('channels.0.sensor_type_id');
        $this->assertSame(0, Device::query()->count());
    }

    public function test_detection_endpoint_reports_the_latest_board_report(): void
    {
        $pending = $this->hello();

        $this->actingAs($this->admin())->getJson(route('devices.pending.detection', $pending))->assertOk()
            ->assertJson(['summary' => '2× DS18B20, 1× AM2301/DHT22', 'signature' => self::ROM_B.','.self::ROM_A.'|25', 'active' => true]);

        $pending->delete();
        $this->actingAs($this->admin())->getJson(route('devices.pending.detection', $pending))->assertNotFound();
    }

    public function test_replacing_a_board_with_other_sensors_goes_to_the_edit_page(): void
    {
        $device = Device::query()->create(['identifier' => 'dev-0003', 'name' => 'Server', 'device_type' => 'sensors', 'is_enabled' => true]);
        $device->channels()->create(['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'unit' => '°C', 'sensor_type_id' => SensorType::defaultTemperature()->id, 'settings' => ['rom' => '28AAAAAAAAAAAA01']]);
        $device->forceFill(['adopted_at' => now()])->save();
        $pending = $this->hello();

        $this->actingAs($this->admin())->post(route('devices.adopt.store', $pending), ['target' => (string) $device->id])
            ->assertRedirect(route('devices.edit', $device))->assertSessionHas('status', 'device-adopted-needs-setup');
    }
}
