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

// Device form: "Lokasi" is required (Pendaftaran and Ubah), and the One-Wire
// data pin is only asked when a sensor is read over One-Wire.
class RequiredLocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BrokerAccounts::class, new class extends BrokerAccounts
        {
            public function __construct() {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function syncDevice(Device $device, string $token): void {}

            public function deleteDevice(Device $device): void {}

            public function setEnabled(Device $device): void {}

            public function publish(string $topic, string $payload, bool $retain = false): void {}
        });
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function hello(): PendingDevice
    {
        return app(DeviceAdoption::class)->recordHello(str_repeat('cd', 16), json_encode([
            'mac' => 'AA:BB:CC:DD:EE:09', 'fw' => '2.4.1', 'code' => 'CDCD', 'cfg' => 0, 'probes' => [],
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

    private function digitalRow(SensorType $type, string $pin = '27'): array
    {
        return ['sensor_type_id' => (string) $type->id, 'label' => 'Pintu', 'pin' => $pin, 'pull' => 'up',
            'active_low' => '0', 'on_label' => 'Terbuka', 'off_label' => 'Tertutup', 'alarm_when' => 'on'];
    }

    private function oneWireRow(): array
    {
        return ['sensor_type_id' => (string) SensorType::defaultTemperature()->id, 'label' => 'Suhu', 'unit' => '°C', 'rom' => ''];
    }

    /** The form without the One-Wire pin; $overrides may add it or drop the location. */
    private function form(array $channels, array $overrides = []): array
    {
        return array_merge([
            'target' => 'new', 'name' => 'Ruang obat', 'location' => 'Gedung B Lt 1', 'is_enabled' => '1',
            'interval_seconds' => '2', 'confirm_seconds' => '2', 'clear_seconds' => '2', 'online_timeout_seconds' => '120',
            'channels' => $channels,
        ], $overrides);
    }

    private function oldDevice(array $attributes = []): Device
    {
        return Device::query()->create($attributes + [
            'identifier' => 'dev-0ld1', 'name' => 'Lama', 'location' => null, 'device_type' => 'sensors', 'is_enabled' => true,
            'api_token_hash' => hash('sha256', 'x'),
        ]);
    }

    public function test_registration_needs_a_location(): void
    {
        $door = $this->doorType();
        $pending = $this->hello();

        $this->actingAs($this->admin())->post(route('devices.register.store', $pending), $this->form([$this->digitalRow($door)], ['location' => '']))
            ->assertSessionHasErrors(['location' => 'lokasi wajib diisi.']);
        $this->actingAs($this->admin())->post(route('devices.register.store', $pending), $this->form([$this->digitalRow($door)], ['location' => '   ']))
            ->assertSessionHasErrors('location');
        $this->assertSame(0, Device::query()->count());

        $this->actingAs($this->admin())->post(route('devices.register.store', $pending), $this->form([$this->digitalRow($door)]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Gedung B Lt 1', Device::query()->sole()->location);
    }

    public function test_form_shows_location_next_to_the_name_as_required(): void
    {
        $html = $this->actingAs($this->admin())->get(route('devices.register.create', $this->hello()))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*id="location"[^>]*required/s', $html);
        // Outside "Pengaturan tambahan", which starts at its <details>.
        $this->assertLessThan(strpos($html, 'Pengaturan tambahan (opsional)'), strpos($html, 'id="location"'));
    }

    public function test_old_device_without_location_must_get_one_when_edited(): void
    {
        $door = $this->doorType();
        $device = $this->oldDevice();
        // Pages with an empty location still work.
        $this->actingAs($this->admin())->get(route('devices.show', $device))->assertOk();
        $this->actingAs($this->admin())->get(route('devices.index'))->assertOk();
        $this->actingAs($this->admin())->get(route('dashboard'))->assertOk();
        $this->actingAs($this->admin())->get(route('devices.edit', $device))->assertOk();

        $form = $this->form([$this->digitalRow($door)], ['name' => 'Lama', 'location' => '']);
        unset($form['target']);
        $this->actingAs($this->admin())->put(route('devices.update', $device), $form)->assertSessionHasErrors('location');
        $this->assertNull($device->fresh()->location);

        $this->actingAs($this->admin())->put(route('devices.update', $device), ['location' => 'Ruang server'] + $form)
            ->assertSessionHasNoErrors()->assertRedirect(route('devices.show', $device));
        $this->assertSame('Ruang server', $device->fresh()->location);
    }

    public function test_digital_only_sensors_need_no_one_wire_pin(): void
    {
        $door = $this->doorType();

        $this->actingAs($this->admin())->post(route('devices.register.store', $this->hello()), $this->form([$this->digitalRow($door)]))
            ->assertSessionHasNoErrors();
        $device = Device::query()->sole();
        // Still reserved on the board: GPIO4 for a new device.
        $this->assertSame(4, $device->onewire_pin);

        // An edited device keeps its own pin; a bad value for the hidden field is ignored.
        $device->forceFill(['onewire_pin' => 13])->save();
        $form = $this->form([$this->digitalRow($door)], ['name' => 'Ruang obat']);
        unset($form['target']);
        $this->actingAs($this->admin())->put(route('devices.update', $device), $form)->assertSessionHasNoErrors();
        $this->assertSame(13, $device->fresh()->onewire_pin);
        $this->actingAs($this->admin())->put(route('devices.update', $device), ['onewire_pin' => '99'] + $form)->assertSessionHasNoErrors();
        $this->assertSame(13, $device->fresh()->onewire_pin);

        // The reserved pin still cannot be given to a digital sensor.
        $this->actingAs($this->admin())->put(route('devices.update', $device), ['channels' => [$this->digitalRow($door, '13')]] + $form)
            ->assertSessionHasErrors(['channels.0.pin' => 'GPIO13 dicadangkan papan untuk sensor One-Wire. Pilih pin lain.']);
    }

    public function test_one_wire_sensor_still_needs_the_pin(): void
    {
        $pending = $this->hello();

        $this->actingAs($this->admin())->post(route('devices.register.store', $pending), $this->form([$this->oneWireRow()]))
            ->assertSessionHasErrors('onewire_pin');
        $this->actingAs($this->admin())->post(route('devices.register.store', $pending), $this->form([$this->oneWireRow()], ['onewire_pin' => '99']))
            ->assertSessionHasErrors('onewire_pin');
        $this->actingAs($this->admin())->post(route('devices.register.store', $pending), $this->form([$this->oneWireRow()], ['onewire_pin' => '13']))
            ->assertSessionHasNoErrors();
        $this->assertSame(13, Device::query()->sole()->onewire_pin);
    }
}
