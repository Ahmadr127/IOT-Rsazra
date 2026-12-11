<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\SensorType;
use App\Models\User;
use App\Services\DeviceAdoption;
use App\Services\DeviceIngest;
use App\Services\Mqtt\BrokerAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// "Jenis sensor": managing sensor types and using them in the device form.
class SensorTypeTest extends TestCase
{
    use RefreshDatabase;

    private \ArrayObject $published;

    protected function setUp(): void
    {
        parent::setUp();
        $this->published = new \ArrayObject;
        $this->app->instance(BrokerAccounts::class, new class($this->published) extends BrokerAccounts
        {
            public function __construct(private \ArrayObject $published) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function syncDevice(Device $device, string $token): void {}

            public function deleteDevice(Device $device): void {}

            public function setEnabled(Device $device): void {}

            public function publish(string $topic, string $payload, bool $retain = false): void
            {
                $this->published[] = [$topic, $payload];
            }
        });
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function hello(string $fw = '2.1.0'): PendingDevice
    {
        $claim = str_repeat('ab', 16);

        return app(DeviceAdoption::class)->recordHello($claim, json_encode([
            'mac' => 'AA:BB:CC:DD:EE:05', 'fw' => $fw, 'code' => 'ABAB', 'cfg' => 0, 'probes' => [['rom' => '28B641DC0000009C', 't' => 22.0]],
        ]));
    }

    private function doorType(): SensorType
    {
        $this->actingAs($this->admin())->post(route('sensor-types.store'), [
            'name' => 'Saklar pintu', 'driver' => 'digital', 'pull' => 'up', 'active_low' => '0',
            'on_label' => 'Terbuka', 'off_label' => 'Tertutup', 'alarm_when' => 'on',
        ])->assertRedirect(route('sensor-types.index'));

        return SensorType::query()->where('name', 'Saklar pintu')->sole();
    }

    private function sensorsForm(array $channels, array $overrides = []): array
    {
        return array_merge([
            'target' => 'new', 'name' => 'Ruang server', 'onewire_pin' => '4',
            'location' => 'Ruang uji', 'interval_seconds' => '2', 'confirm_seconds' => '2', 'clear_seconds' => '2', 'online_timeout_seconds' => '120',
            'channels' => $channels,
        ], $overrides);
    }

    public function test_existing_types_are_seeded_and_the_page_lists_them(): void
    {
        $this->assertEqualsCanonicalizing(['ds18b20', 'analog', 'dht'], SensorType::query()->pluck('driver')->all());

        $this->actingAs($this->admin())->get(route('sensor-types.index'))
            ->assertOk()->assertSee('Suhu')->assertDontSee('Suhu DS18B20')->assertSee('Tekanan analog (0.5–4.5 V)');
        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))->get(route('sensor-types.index'))->assertForbidden();
    }

    public function test_admin_adds_an_analog_type_and_validation_catches_bad_ranges(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('sensor-types.create'))->assertOk();

        $this->actingAs($admin)->post(route('sensor-types.store'), [
            'name' => 'Kelembapan analog', 'driver' => 'analog', 'unit' => '%RH', 'decimals' => '1',
            'v_min' => '1', 'v_max' => '0.5', 'divider' => '1', 'min' => '0', 'max' => '100', 'rule_min' => '60', 'rule_max' => '40',
        ])->assertSessionHasErrors('v_max');

        $this->actingAs($admin)->post(route('sensor-types.store'), [
            'name' => 'Kelembapan analog', 'driver' => 'analog', 'unit' => '%RH', 'decimals' => '1',
            'v_min' => '0', 'v_max' => '3', 'divider' => '1', 'min' => '0', 'max' => '100', 'rule_min' => '60', 'rule_max' => '40',
        ])->assertSessionHasErrors('rule_max');

        $this->actingAs($admin)->post(route('sensor-types.store'), [
            'name' => 'Kelembapan analog', 'driver' => 'analog', 'unit' => '%RH', 'decimals' => '1',
            'v_min' => '0', 'v_max' => '3', 'divider' => '1', 'min' => '0', 'max' => '100', 'rule_min' => '20', 'rule_max' => '70',
        ])->assertRedirect(route('sensor-types.index'));

        $type = SensorType::query()->where('name', 'Kelembapan analog')->sole();
        $this->assertEquals(['min' => 0.0, 'max' => 100.0, 'v_min' => 0.0, 'v_max' => 3.0, 'divider' => 1.0], $type->settings);
        $this->assertSame(70.0, $type->rule_max);
    }

    public function test_a_used_type_cannot_be_deleted_or_change_driver(): void
    {
        $door = $this->doorType();
        $this->actingAs($this->admin())->post(route('devices.register.store', $this->hello()), $this->sensorsForm([
            ['sensor_type_id' => (string) $door->id, 'label' => 'Pintu', 'pin' => '27', 'pull' => 'up', 'active_low' => '0',
                'on_label' => 'Terbuka', 'off_label' => 'Tertutup', 'alarm_when' => 'on'],
        ]))->assertRedirect();

        $admin = $this->admin();
        $this->actingAs($admin)->from(route('sensor-types.index'))->delete(route('sensor-types.destroy', $door))
            ->assertRedirect(route('sensor-types.index'))
            ->assertSessionHas('error', fn (string $e) => str_contains($e, 'masih dipakai oleh 1 sensor di 1 perangkat'));
        $this->assertModelExists($door);

        // The list says why the type cannot go, instead of hiding the button.
        $this->actingAs($admin)->get(route('sensor-types.index'))->assertOk()
            ->assertSee('di 1 perangkat')
            ->assertSee('Tidak bisa dihapus: masih dipakai oleh 1 sensor di 1 perangkat', false)
            ->assertSee('Belum dipakai');
        $this->actingAs($admin)->followingRedirects()->from(route('sensor-types.index'))
            ->delete(route('sensor-types.destroy', $door))
            ->assertSee('tidak dapat dihapus: masih dipakai oleh 1 sensor di 1 perangkat', false);

        $this->actingAs($admin)->put(route('sensor-types.update', $door), [
            'name' => 'Saklar pintu', 'driver' => 'analog', 'unit' => 'x', 'decimals' => '0',
            'v_min' => '0', 'v_max' => '3', 'divider' => '1', 'min' => '0', 'max' => '1',
        ])->assertSessionHasErrors('driver');

        $unused = SensorType::query()->where('driver', 'analog')->sole();
        $this->actingAs($admin)->delete(route('sensor-types.destroy', $unused))->assertRedirect(route('sensor-types.index'));
        $this->assertModelMissing($unused);
    }

    public function test_device_with_mixed_types_gets_its_config_and_a_digital_alarm(): void
    {
        $door = $this->doorType();
        $temp = SensorType::query()->where('driver', 'ds18b20')->sole();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('devices.register.create', $this->hello()))->assertOk()->assertSee('Saklar pintu');

        $this->actingAs($admin)->post(route('devices.register.store', PendingDevice::query()->sole()), $this->sensorsForm([
            ['sensor_type_id' => (string) $temp->id, 'label' => 'Suhu rak', 'rom' => '28b641dc0000009c', 'unit' => '°C', 'rule_max' => '30'],
            ['sensor_type_id' => (string) $door->id, 'label' => 'Pintu', 'pin' => '27', 'pull' => 'up', 'active_low' => '1',
                'on_label' => 'Terbuka', 'off_label' => 'Tertutup', 'alarm_when' => 'on'],
        ]))->assertRedirect();

        $device = Device::query()->where('name', 'Ruang server')->sole()->load('channels');
        $this->assertSame('Suhu, Saklar pintu', $device->sensorSummary());
        [, $payload] = collect($this->published)->first(fn ($p) => $p[0] === "rsazra/devices/{$device->identifier}/config");
        $config = json_decode($payload, true);
        $this->assertSame(['key' => 's1', 'type' => 'ds18b20', 'rom' => '28B641DC0000009C'], $config['channels'][0]);
        $this->assertSame(['key' => 's2', 'type' => 'digital', 'pin' => 27, 'pull' => 'up', 'active_low' => true], $config['channels'][1]);

        $ingest = app(DeviceIngest::class);
        $this->travelTo(now()->startOfMinute());
        $ingest->recordReading($device, ['r' => [['k' => 's1', 'v' => 24.0], ['k' => 's2', 'v' => 0]]]);
        $this->assertSame('NORMAL', $device->live_state);
        $this->travel(1)->seconds();
        $ingest->recordReading($device, ['r' => [['k' => 's1', 'v' => 24.0], ['k' => 's2', 'v' => 1]]]);
        $this->travel(2)->seconds();
        $ingest->recordReading($device, ['r' => [['k' => 's1', 'v' => 24.0], ['k' => 's2', 'v' => 1]]]);
        $this->assertSame('ALARM', $device->live_state);
        $this->assertSame('Pintu: Terbuka', $device->events()->sole()->details);

        $this->actingAs($admin)->get(route('devices.show', $device))->assertOk()
            ->assertSee('Terbuka')->assertSee('data-on="Terbuka"', false)->assertSee('ALARM saat Terbuka');
        $this->actingAs($admin)->get(route('devices.edit', $device))->assertOk()->assertSee('Saklar pintu');
        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee('Terbuka');
    }

    public function test_sensor_form_checks_pins_and_firmware(): void
    {
        $door = $this->doorType();
        $temp = SensorType::query()->where('driver', 'ds18b20')->sole();
        $digital = fn (string $pin, string $pull = 'up') => ['sensor_type_id' => (string) $door->id, 'label' => 'D', 'pin' => $pin, 'pull' => $pull,
            'active_low' => '0', 'on_label' => 'A', 'off_label' => 'B', 'alarm_when' => ''];

        $this->actingAs($this->admin())->post(route('devices.register.store', $this->hello()), $this->sensorsForm([
            ['sensor_type_id' => (string) $temp->id, 'label' => 'T', 'rom' => '', 'unit' => '°C'],
            $digital('4'),            // the DS18B20 data pin
            $digital('34'),           // no internal pull-up
            $digital('34', 'none'),   // same pin twice
        ]))->assertSessionHasErrors(['channels.1.pin', 'channels.2.pull', 'channels.3.pin']);

        // Firmware 2.0.0 has no digital driver.
        PendingDevice::query()->delete();
        $this->actingAs($this->admin())->post(route('devices.register.store', $this->hello('2.0.0')), $this->sensorsForm([$digital('27')]))
            ->assertSessionHasErrors('channels.0.sensor_type_id');
        $this->assertSame(0, Device::query()->count());
    }
}
