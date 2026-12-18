<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\RegistrationCancellation;
use App\Models\SensorType;
use App\Models\User;
use App\Services\DeviceAdoption;
use App\Services\DeviceIngest;
use App\Services\ListenerHealth;
use App\Services\Mqtt\BrokerAccounts;
use App\Services\RegistrationProbation;
use App\Support\DeviceSetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// A device is never registered without a sensor, and a new registration
// whose sensors send no valid value soon after the board is online is
// cancelled: the board returns to "Perangkat baru menunggu" with the reason.
// The broker is a recorder: tests never touch Mosquitto.
class RegistrationProbationTest extends TestCase
{
    use RefreshDatabase;

    private const CLAIM = '0123456789abcdef0123456789abcdef';

    private const MAC = 'AA:BB:CC:DD:EE:01';

    private \ArrayObject $calls;

    protected function setUp(): void
    {
        parent::setUp();
        config(['devices.registration_probation_seconds' => 60]);
        $this->calls = new \ArrayObject;
        $this->app->instance(BrokerAccounts::class, new class($this->calls) extends BrokerAccounts
        {
            public function __construct(private \ArrayObject $calls) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function syncDevice(Device $device, string $token): void
            {
                $this->calls[] = ['syncDevice', $device->identifier];
            }

            public function deleteDevice(Device $device): void
            {
                $this->calls[] = ['deleteDevice', $device->identifier];
            }

            public function setEnabled(Device $device): void {}

            public function publish(string $topic, string $payload, bool $retain = false): void
            {
                $this->calls[] = ['publish', $topic, $payload, $retain];
            }
        });
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function hello(string $claim = self::CLAIM, array $probes = [['rom' => '28B641DC0000009C', 't' => 24.5]], string $mac = self::MAC): PendingDevice
    {
        return app(DeviceAdoption::class)->recordHello($claim, json_encode([
            'mac' => $mac, 'fw' => '2.4.1', 'code' => strtoupper(substr($claim, -4)), 'cfg' => 0, 'probes' => $probes,
        ]));
    }

    private function form(array $overrides = []): array
    {
        return array_merge([
            'target' => 'new', 'name' => 'Ruang obat', 'is_enabled' => '1', 'onewire_pin' => '4', 'location' => 'Ruang uji', 'interval_seconds' => '2',
            'confirm_seconds' => '5', 'clear_seconds' => '5', 'online_timeout_seconds' => '120',
            'channels' => [
                ['sensor_type_id' => (string) SensorType::defaultTemperature()->id, 'label' => 'Suhu 1', 'unit' => '°C', 'rom' => '28B641DC0000009C', 'rule_min' => '', 'rule_max' => ''],
            ],
        ], $overrides);
    }

    private function register(array $overrides = []): Device
    {
        $this->actingAs($this->admin())->post(route('devices.register.store', $this->hello()), $this->form($overrides))
            ->assertSessionHasNoErrors();

        return Device::query()->with('channels')->sole();
    }

    /** The board logs in and sends one reading; null = sensor unreadable. */
    private function online(Device $device): void
    {
        app(DeviceIngest::class)->recordConnection($device->fresh('channels'), true);
    }

    private function reading(Device $device, ?float $value): void
    {
        $device = $device->fresh('channels');
        app(DeviceIngest::class)->recordReading($device, ['r' => $device->channels->map(fn ($c) => ['k' => $c->key, 'v' => $value])->all()]);
    }

    private function check(): void
    {
        app(RegistrationProbation::class)->check();
    }

    /** @return list<array> */
    private function published(string $topic): array
    {
        return array_values(array_filter($this->calls->getArrayCopy(), fn ($c) => $c[0] === 'publish' && $c[1] === $topic));
    }

    public function test_form_without_any_sensor_is_refused(): void
    {
        $pending = $this->hello(probes: []);

        $this->actingAs($this->admin())->from(route('devices.register.create', $pending))
            ->post(route('devices.register.store', $pending), $this->form(['channels' => []]))
            ->assertSessionHasErrors(['channels' => DeviceSetup::NO_SENSOR_MESSAGE]);

        $this->assertSame(0, Device::query()->count());
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => $c[0] === 'syncDevice'));
        $this->assertSame(1, PendingDevice::query()->count());
    }

    public function test_new_registration_starts_on_probation_and_the_clock_waits_for_the_board(): void
    {
        $device = $this->register();
        $this->assertTrue($device->onProbation());
        $this->assertNull($device->probation_until);

        // Not logged in yet: no clock, nothing cancelled however long it takes.
        $this->travel(10)->minutes();
        $this->check();
        $this->assertNull($device->fresh()->probation_until);

        $this->online($device);
        $this->reading($device, null);
        $this->check();
        $this->assertEqualsWithDelta(now()->addSeconds(60)->getTimestamp(), $device->fresh()->probation_until->getTimestamp(), 1);
    }

    public function test_a_steady_sensor_ends_probation_for_good(): void
    {
        $device = $this->register();
        $this->online($device);
        $this->reading($device, null);
        $this->check();

        // One value is not enough: it must keep reading for STEADY_SECONDS.
        $this->travel(20)->seconds();
        $this->reading($device, 24.5);
        $this->assertTrue($device->fresh()->onProbation());
        $this->travel(RegistrationProbation::STEADY_SECONDS)->seconds();
        $this->reading($device, 24.5);
        $this->assertFalse($device->fresh()->onProbation());

        // Sensor fails later: just SENSOR_FAULT, the device stays.
        for ($i = 0; $i < 5; $i++) {
            $this->travel(20)->seconds();
            $this->reading($device, null);
            $this->check();
        }
        $this->assertNotNull(Device::query()->find($device->id));
    }

    public function test_no_valid_value_cancels_the_registration_and_the_board_returns_to_the_lobby(): void
    {
        $device = $this->register();
        $id = $device->identifier;
        $this->online($device);
        $this->reading($device, null);
        $this->check();

        // Readings keep coming, all unreadable.
        for ($i = 0; $i < 5; $i++) {
            $this->travel(10)->seconds();
            $this->reading($device, null);
            $this->check();
        }
        $this->assertNotNull(Device::query()->find($device->id));
        $this->travel(10)->seconds();
        $this->reading($device, null);
        $this->check();

        // Removed exactly like "Hapus": reset to the online board, login gone, retained cleared.
        $this->assertNull(Device::query()->find($device->id));
        $this->assertSame(['cmd' => 'reset'], json_decode($this->published("rsazra/devices/{$id}/cmd")[1][2], true));
        $this->assertContains(['deleteDevice', $id], $this->calls->getArrayCopy());
        foreach (DeviceAdoption::RETAINED_TOPICS as $topic) {
            $last = collect($this->published("rsazra/devices/{$id}/{$topic}"))->last();
            $this->assertSame(['', true], [$last[2], $last[3]], $topic);
        }
        $cancel = RegistrationCancellation::query()->sole();
        $this->assertSame([self::MAC, 'Ruang obat', RegistrationProbation::REASON], [$cancel->mac_address, $cancel->device_name, $cancel->reason]);

        // The board forgot its login (reset) and announces itself with a new claim.
        $back = $this->hello(str_repeat('b', 28).'4a1f');
        $this->assertFalse($back->fresh()->ignored);
        $this->actingAs($this->admin())->get(route('devices.index'))->assertOk()
            ->assertSee('Pendaftaran dibatalkan: Tidak ada sensor terbaca, cek kabel/pin')
            ->assertSee('sebelumnya Ruang obat')
            ->assertSee(route('devices.register.create', $back));

        // Fixed and registered again: the old reason goes.
        $this->actingAs($this->admin())->post(route('devices.register.store', $back), $this->form())->assertSessionHasNoErrors();
        $this->assertSame(0, RegistrationCancellation::query()->count());
    }

    public function test_offline_during_probation_stops_the_clock_and_never_cancels(): void
    {
        $device = $this->register();
        $this->online($device);
        $this->reading($device, null);
        $this->check();

        $this->travel(40)->seconds();
        app(DeviceIngest::class)->recordConnection($device->fresh('channels'), false);
        $this->check();
        $this->assertNull($device->fresh()->probation_until);

        // Off for a long time: not a board without sensors.
        $this->travel(30)->minutes();
        $this->check();
        $this->assertNotNull(Device::query()->find($device->id));

        // Back: a fresh full window.
        $this->online($device);
        $this->reading($device, null);
        $this->check();
        $this->travel(50)->seconds();
        $this->reading($device, null);
        $this->check();
        $this->assertNotNull(Device::query()->find($device->id));

        $this->travel(11)->seconds();
        $this->reading($device, null);
        $this->check();
        $this->assertNull(Device::query()->find($device->id));
    }

    public function test_a_board_that_goes_silent_without_saying_offline_is_not_cancelled(): void
    {
        $device = $this->register();
        $this->online($device);
        $this->reading($device, null);
        $this->check();

        // Power lost: no readings, the broker has not published the Last Will yet.
        $this->travel(61)->seconds();
        $this->check();

        $this->assertNotNull(Device::query()->find($device->id));
        $this->assertNull($device->fresh()->probation_until);
    }

    public function test_broker_failure_keeps_the_device_and_retries_later(): void
    {
        $device = $this->register();
        $this->online($device);
        $this->reading($device, null);
        $this->check();
        $this->travel(61)->seconds();
        $this->reading($device, null);

        $this->app->instance(BrokerAccounts::class, new class extends BrokerAccounts
        {
            public function __construct() {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function publish(string $topic, string $payload, bool $retain = false): void
            {
                throw new \RuntimeException('broker down');
            }
        });
        $this->app->forgetInstance(DeviceAdoption::class);
        $this->app->forgetInstance(RegistrationProbation::class);
        $this->check();

        $this->assertNotNull($kept = Device::query()->find($device->id));
        $this->assertTrue($kept->probation_until->isFuture());
        $this->assertSame(0, RegistrationCancellation::query()->count());
    }

    public function test_disabled_registration_and_replaced_board_have_no_probation(): void
    {
        $disabled = $this->register(['is_enabled' => '0']);
        $this->assertFalse($disabled->onProbation());

        // "Gantikan papan": an existing record with history is never cancelled.
        $other = $this->hello(str_repeat('c', 32), mac: 'AA:BB:CC:DD:EE:99');
        $this->actingAs($this->admin())->post(route('devices.register.store', $other), ['target' => (string) $disabled->id]);
        $this->assertFalse($disabled->fresh()->onProbation());
    }

    public function test_release_ends_probation(): void
    {
        $device = $this->register();
        app(DeviceAdoption::class)->release($device);

        $this->assertFalse($device->fresh()->onProbation());
    }

    public function test_listener_code_version_was_bumped(): void
    {
        $this->assertGreaterThanOrEqual(7, ListenerHealth::CODE_VERSION);
    }

    private function registerAnalog(): Device
    {
        return $this->register(['channels' => [[
            'sensor_type_id' => (string) SensorType::query()->where('driver', 'analog')->value('id'),
            'label' => 'Tekanan', 'pin' => '34', 'unit' => 'bar', 'min' => '0', 'max' => '10',
            'v_min' => '0.5', 'v_max' => '4.5', 'divider' => '1.5', 'rule_min' => '', 'rule_max' => '',
        ]]]);
    }

    // Nothing wired to an analog pin: the ADC floats and the board sends a
    // plausible value now and then, null in between (the 0.08 bar on an
    // unwired board). That is SENSOR_FAULT "tidak stabil", never a value,
    // and it does not pass the probation.
    public function test_a_floating_analog_input_is_unstable_and_cancels_the_registration(): void
    {
        $device = $this->registerAnalog();
        $this->online($device);
        $pattern = [0.08, null, 2.08, 0.0, null, 0.5];
        for ($i = 0; $i < 7; $i++) {
            $this->reading($device, $pattern[$i % count($pattern)]);
            $this->check();
            $this->travel(2)->seconds();
        }
        $channel = $device->fresh('channels')->channels->first();
        $this->assertNull($channel->live_value);                     // last raw was 0.08: not trusted
        $this->assertSame('SENSOR_FAULT', $channel->status(true));
        $this->assertSame('SENSOR_FAULT', $device->fresh()->live_state);

        for ($i = 0; $i < 40 && Device::query()->find($device->id); $i++) {
            $this->reading($device, $pattern[$i % count($pattern)]);
            $this->check();
            $this->travel(2)->seconds();
        }
        $this->assertNull(Device::query()->find($device->id));
        $this->assertSame(RegistrationProbation::REASON, RegistrationCancellation::query()->sole()->reason);
    }

    public function test_an_analog_sensor_that_dropped_out_counts_again_after_reading_without_a_gap(): void
    {
        $device = $this->registerAnalog();
        $this->online($device);
        $this->reading($device, null);
        $this->check();

        for ($t = 2; $t <= 28; $t += 2) {
            $this->travel(2)->seconds();
            $this->reading($device, 1.5);
            $this->check();
        }
        $this->assertNull($device->fresh('channels')->channels->first()->live_value);
        $this->assertTrue($device->fresh()->onProbation());
        $this->assertStringContainsString('Sensor Tekanan tidak stabil', $device->events()->latest('id')->value('details'));

        for ($t = 30; $t <= 34; $t += 2) {
            $this->travel(2)->seconds();
            $this->reading($device, 1.5);
            $this->check();
        }
        $this->assertSame(1.5, $device->fresh('channels')->channels->first()->live_value);
        $this->assertFalse($device->fresh()->onProbation());
    }

    public function test_one_dropout_of_a_temperature_sensor_is_not_held_as_unstable(): void
    {
        $device = $this->register();
        $this->online($device);
        $this->reading($device, 24.5);
        $this->travel(2)->seconds();
        $this->reading($device, null);
        $this->travel(2)->seconds();
        $this->reading($device, 24.6);
        $this->assertSame(24.6, $device->fresh('channels')->channels->first()->live_value);
    }
}
