<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\SensorType;
use App\Models\User;
use App\Services\DeviceAdoption;
use App\Services\Mqtt\BrokerAccounts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// "Nama perangkat" is unique on Pendaftaran and Ubah: compared trimmed and
// case-insensitive, the edited device itself excluded. The DB has a unique
// index on lower(btrim(name)) as a backstop.
class UniqueDeviceNameTest extends TestCase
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

    private function device(string $identifier, string $name): Device
    {
        return Device::query()->create([
            'identifier' => $identifier, 'name' => $name, 'location' => 'Ruang server', 'device_type' => 'sensors',
            'is_enabled' => true, 'api_token_hash' => hash('sha256', $identifier),
        ]);
    }

    private function form(string $name): array
    {
        return [
            'target' => 'new', 'name' => $name, 'location' => 'Gedung B Lt 1', 'is_enabled' => '1', 'onewire_pin' => '4',
            'interval_seconds' => '2', 'confirm_seconds' => '2', 'clear_seconds' => '2', 'online_timeout_seconds' => '120',
            'channels' => [['sensor_type_id' => (string) SensorType::defaultTemperature()->id, 'label' => 'Suhu', 'unit' => '°C', 'rom' => '']],
        ];
    }

    public function test_registration_refuses_a_name_already_used(): void
    {
        $this->device('dev-aaaa', 'esp1');
        $pending = $this->hello();

        foreach (['esp1', 'ESP1', '  Esp1  '] as $name) {
            $this->actingAs($this->admin())->post(route('devices.register.store', $pending), $this->form($name))
                ->assertSessionHasErrors(['name' => 'Nama perangkat "'.trim($name).'" sudah dipakai perangkat lain. Pakai nama lain.']);
        }
        $this->assertSame(1, Device::query()->count());

        $this->actingAs($this->admin())->post(route('devices.register.store', $pending), $this->form('  esp2 '))
            ->assertSessionHasNoErrors();
        $this->assertSame(['esp1', 'esp2'], Device::query()->orderBy('name')->pluck('name')->all());
    }

    public function test_edit_keeps_its_own_name_but_cannot_take_another_devices(): void
    {
        $this->device('dev-aaaa', 'esp1');
        $mine = $this->device('dev-bbbb', 'esp2');
        $form = $this->form('esp2');
        unset($form['target']);

        // Saving without renaming, or only changing case, is fine.
        $this->actingAs($this->admin())->put(route('devices.update', $mine), $form)->assertSessionHasNoErrors();
        $this->actingAs($this->admin())->put(route('devices.update', $mine), ['name' => 'ESP2'] + $form)->assertSessionHasNoErrors();
        $this->assertSame('ESP2', $mine->fresh()->name);

        $this->actingAs($this->admin())->put(route('devices.update', $mine), ['name' => 'Esp1 '] + $form)
            ->assertSessionHasErrors(['name' => 'Nama perangkat "Esp1" sudah dipakai perangkat lain. Pakai nama lain.']);
        $this->assertSame('ESP2', $mine->fresh()->name);
    }

    public function test_database_refuses_duplicate_names(): void
    {
        $this->device('dev-aaaa', 'esp1');

        try {
            $this->device('dev-bbbb', ' ESP1');
            $this->fail('Duplicate name was stored.');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertStringContainsString('devices_name_lower_unique', $e->getMessage());
        }
    }
}
