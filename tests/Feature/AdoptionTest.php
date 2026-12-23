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

// Adoption of new boards from the lobby, sensor setup, and
// release. The broker is replaced by a recorder: tests never touch Mosquitto.
class AdoptionTest extends TestCase
{
    use RefreshDatabase;

    private const CLAIM = '0123456789abcdef0123456789abcdef';

    /** Broker calls, in order: [method, ...arguments]. */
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

            public function syncDevice(Device $device, string $token): void
            {
                $this->calls[] = ['syncDevice', $device->identifier, $token];
            }

            public function deleteDevice(Device $device): void
            {
                $this->calls[] = ['deleteDevice', $device->identifier];
            }

            public function setEnabled(Device $device): void {}

            public function reconnectLobby(): void
            {
                $this->calls[] = ['reconnectLobby'];
            }

            public function publish(string $topic, string $payload, bool $retain = false): void
            {
                $this->calls[] = ['publish', $topic, $payload, $retain];
            }
        });
    }

    private function hello(string $claim = self::CLAIM, string $mac = 'AA:BB:CC:DD:EE:01', array $probes = []): ?PendingDevice
    {
        return app(DeviceAdoption::class)->recordHello($claim, json_encode([
            'mac' => $mac, 'fw' => '2.0.0', 'code' => strtoupper(substr($claim, -4)), 'cfg' => 0, 'probes' => $probes,
        ]));
    }

    /** @return list<array> publishes to a topic */
    private function published(string $topic): array
    {
        return array_values(array_filter($this->calls->getArrayCopy(), fn ($c) => $c[0] === 'publish' && $c[1] === $topic));
    }

    private function analogType(): int
    {
        return SensorType::query()->where('driver', 'analog')->value('id');
    }

    /** Two ordinary temperature sensors, the way an AC is watched. */
    private function acForm(array $overrides = []): array
    {
        $suhu = (string) SensorType::defaultTemperature()->id;

        return array_merge([
            'target' => 'new', 'name' => 'AC ruang server 2', 'location' => 'Lantai 2',
            'is_enabled' => '1', 'onewire_pin' => '4', 'location' => 'Ruang uji', 'interval_seconds' => '2',
            'confirm_seconds' => '5', 'clear_seconds' => '5', 'online_timeout_seconds' => '120',
            'channels' => [
                ['sensor_type_id' => $suhu, 'label' => 'INLET', 'unit' => '°C', 'rom' => '28B641DC0000009C', 'rule_min' => '', 'rule_max' => '30'],
                ['sensor_type_id' => $suhu, 'label' => 'OUTLET', 'unit' => '°C', 'rom' => '282980D8000000E8', 'rule_min' => '', 'rule_max' => ''],
            ],
        ], $overrides);
    }

    public function test_hello_lists_the_board_and_bad_messages_are_ignored(): void
    {
        $this->hello(probes: [['rom' => '28b641dc0000009c', 't' => 24.5]]);
        $this->hello();  // repeated hello updates, does not duplicate

        $pending = PendingDevice::query()->sole();
        $this->assertSame('AA:BB:CC:DD:EE:01', $pending->mac_address);
        $this->assertSame('CDEF', $pending->code);

        $this->assertNull(app(DeviceAdoption::class)->recordHello('not-a-claim', '{"mac":"AA:BB:CC:DD:EE:02"}'));
        $this->assertNull(app(DeviceAdoption::class)->recordHello(str_repeat('a', 32), '{"mac":"nope"}'));
        $this->assertSame(1, PendingDevice::query()->count());

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('devices.index'))
            ->assertOk()->assertSee('Perangkat baru menunggu')->assertSee('AA:BB:CC:DD:EE:01')->assertDontSee(self::CLAIM);
    }

    public function test_admin_adopts_a_board_with_two_temperature_sensors(): void
    {
        $pending = $this->hello(probes: [['rom' => '28B641DC0000009C', 't' => 24.5], ['rom' => '282980D8000000E8', 't' => 18.0]]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('devices.register.create', $pending))->assertOk()
            // The sensors the board found are filled in by themselves (see SensorDetectionTest).
            ->assertSee('Ditemukan:')->assertSee('2× DS18B20')
            ->assertDontSee('Mode AC')->assertDontSee('name="profile"', false);

        $response = $this->actingAs($admin)->post(route('devices.register.store', $pending), $this->acForm());

        // The server makes the technical ID; the admin only typed the name.
        $device = Device::query()->where('name', 'AC ruang server 2')->firstOrFail();
        $id = $device->identifier;
        $this->assertMatchesRegularExpression('/\Adev-[0-9a-f]{4}\z/', $id);
        $response->assertRedirect(route('devices.show', $device));
        $this->assertSame('AA:BB:CC:DD:EE:01', $device->mac_address);
        $this->assertTrue($device->isAdopted());
        $this->assertSame(1, $device->config_version);
        $this->assertSame(['s1', 's2'], $device->channels->pluck('key')->all());

        // The broker login matches the stored hash and goes to this board's reply topic only.
        [, , $token] = collect($this->calls)->firstWhere(0, 'syncDevice');
        $this->assertSame(hash('sha256', $token), $device->api_token_hash);
        $reply = $this->published('rsazra/lobby/reply/'.self::CLAIM);
        $this->assertSame(['id' => $id, 'token' => $token], json_decode($reply[0][2], true));
        $this->assertTrue($reply[0][3]);

        $config = json_decode($this->published("rsazra/devices/{$id}/config")[0][2], true);
        $this->assertSame(1, $config['v']);
        $this->assertSame(['key' => 's1', 'type' => 'ds18b20', 'rom' => '28B641DC0000009C'], $config['channels'][0]);

        // The board logs in as itself: the retained login is removed and the lobby entry goes.
        $this->assertSame(0, PendingDevice::query()->count());
        app(DeviceAdoption::class)->confirmOnline($device);
        $this->assertSame('', $this->published('rsazra/lobby/reply/'.self::CLAIM)[1][2]);
        $this->assertNull($device->fresh()->adoption_claim);
    }

    public function test_registration_url_says_register_and_the_old_adopt_url_still_works(): void
    {
        $pending = $this->hello();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->assertStringEndsWith("/devices/pending/{$pending->getRouteKey()}/register", route('devices.register.create', $pending));

        // A tab opened before the rename: GET goes to the new page, POST keeps its method and form.
        $this->actingAs($admin)->get("/devices/pending/{$pending->getRouteKey()}/adopt")
            ->assertStatus(307)->assertRedirect(route('devices.register.create', $pending));
        $this->actingAs($admin)->post("/devices/pending/{$pending->getRouteKey()}/adopt", $this->acForm())
            ->assertStatus(307)->assertRedirect(route('devices.register.store', $pending));
    }

    public function test_a_board_that_went_quiet_cannot_be_registered(): void
    {
        // Yesterday's lobby entry: the board was installed again since (new code) or is off.
        $pending = $this->hello();
        $pending->forceFill(['last_seen_at' => now()->subHours(18)])->save();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('devices.index'))->assertOk()
            ->assertSee('tidak aktif')->assertDontSee(route('devices.register.create', $pending));
        $this->actingAs($admin)->get(route('devices.register.create', $pending))
            ->assertRedirect(route('devices.index'))->assertSessionHas('mqttWarning');
        $this->actingAs($admin)->post(route('devices.register.store', $pending), $this->acForm())
            ->assertRedirect(route('devices.index'))->assertSessionHas('mqttWarning');

        $this->assertSame(0, Device::query()->count());
        $this->assertSame([], $this->calls->getArrayCopy());

        // It says hello again: it can be registered.
        $this->hello();
        $this->actingAs($admin)->get(route('devices.register.create', $pending))->assertOk();
    }

    public function test_ignore_hides_a_waiting_board_and_shows_it_again(): void
    {
        $pending = $this->hello();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->from(route('devices.index'))
            ->patch(route('devices.pending.ignore', $pending), ['ignored' => '1'])
            ->assertRedirect(route('devices.index'));
        $this->assertTrue($pending->fresh()->ignored);
        // A second click (double submit) changes nothing and is no error.
        $this->actingAs($admin)->from(route('devices.index'))
            ->patch(route('devices.pending.ignore', $pending), ['ignored' => '1'])
            ->assertRedirect(route('devices.index'));
        $this->assertTrue($pending->fresh()->ignored);

        $this->actingAs($admin)->from(route('devices.index'))
            ->patch(route('devices.pending.ignore', $pending), ['ignored' => '0']);
        $this->assertFalse($pending->fresh()->ignored);
        $this->assertSame([], $this->calls->getArrayCopy());
    }

    public function test_a_board_that_left_the_lobby_gives_a_message_instead_of_a_404(): void
    {
        // The page was opened while the board waited; it was registered,
        // re-announced with a new claim or pruned before the click.
        $pending = $this->hello();
        $pending->delete();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->patch(route('devices.pending.ignore', $pending), ['ignored' => '1'])
            ->assertRedirect(route('devices.index'))->assertSessionHas('status', 'pending-gone');
        $this->actingAs($admin)->get(route('devices.register.create', $pending))
            ->assertRedirect(route('devices.index'))->assertSessionHas('status', 'pending-gone');
        $this->actingAs($admin)->post(route('devices.register.store', $pending), $this->acForm())
            ->assertRedirect(route('devices.index'))->assertSessionHas('status', 'pending-gone');

        $this->actingAs($admin)->get(route('devices.index'))->assertOk()
            ->assertSee('Perangkat sudah tidak ada di daftar menunggu.');
        $this->assertSame(0, Device::query()->count());
        $this->assertSame([], $this->calls->getArrayCopy());
    }

    public function test_edit_page_says_when_a_registered_board_has_not_logged_in_yet(): void
    {
        $pending = $this->hello(probes: [['rom' => '28B641DC0000009C', 't' => 24.5]]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->post(route('devices.register.store', $pending), $this->acForm());
        $device = Device::query()->sole();

        $this->actingAs($admin)->get(route('devices.edit', $device))->assertOk()
            ->assertSee('papan belum tersambung sejak didaftarkan')->assertDontSee('sensor dilaporkan papan');

        app(DeviceAdoption::class)->confirmOnline($device);
        $this->actingAs($admin)->get(route('devices.edit', $device))->assertOk()
            ->assertSee('sensor dilaporkan papan')->assertDontSee('papan belum tersambung');
    }

    /** Registers the default board and returns its device. */
    private function registerBoard(): Device
    {
        $pending = $this->hello(probes: [['rom' => '28B641DC0000009C', 't' => 24.5]]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->post(route('devices.register.store', $pending), $this->acForm());
        $this->calls->exchangeArray([]);

        return Device::query()->sole();
    }

    public function test_a_registered_board_still_in_the_lobby_is_not_listed_again_and_gets_its_login_again(): void
    {
        $device = $this->registerBoard();

        // Right after registering, the board may still announce itself once.
        $this->assertNull($this->hello(probes: [['rom' => '28B641DC0000009C', 't' => 24.5]]));
        $this->assertSame(0, PendingDevice::query()->count());
        $this->assertSame([], $this->calls->getArrayCopy());

        // Still there later: it never got the login (its subscription was
        // refused). New token, reply sent again, lobby boards reconnect.
        $this->travel(30)->seconds();
        $this->assertNull($this->hello(probes: [['rom' => '28B641DC0000009C', 't' => 24.5]]));
        $this->assertSame(0, PendingDevice::query()->count());
        [, , $token] = collect($this->calls)->firstWhere(0, 'syncDevice');
        $this->assertSame(hash('sha256', $token), $device->fresh()->api_token_hash);
        $reply = $this->published('rsazra/lobby/reply/'.self::CLAIM);
        $this->assertSame(['id' => $device->identifier, 'token' => $token], json_decode($reply[0][2], true));
        $this->assertTrue($reply[0][3]);
        $this->assertNotNull(collect($this->calls)->firstWhere(0, 'reconnectLobby'));

        // Not again within a minute.
        $this->calls->exchangeArray([]);
        $this->travel(30)->seconds();
        $this->hello(probes: [['rom' => '28B641DC0000009C', 't' => 24.5]]);
        $this->assertSame([], $this->calls->getArrayCopy());
    }

    public function test_a_registered_board_that_came_back_with_a_new_claim_gets_the_login_on_it(): void
    {
        $device = $this->registerBoard();
        $newClaim = 'fedcba9876543210fedcba9876543210';

        // Reinstalled over USB before it read its login: same MAC, new claim.
        $this->travel(30)->seconds();
        $this->assertNull($this->hello($newClaim, probes: [['rom' => '28B641DC0000009C', 't' => 24.5]]));
        $this->assertSame(0, PendingDevice::query()->count());

        $device->refresh();
        $this->assertSame($newClaim, $device->adoption_claim);
        $this->assertSame('', $this->published('rsazra/lobby/reply/'.self::CLAIM)[0][2]);
        $reply = json_decode($this->published("rsazra/lobby/reply/{$newClaim}")[0][2], true);
        $this->assertSame($device->identifier, $reply['id']);
        $this->assertSame(hash('sha256', $reply['token']), $device->api_token_hash);
        $this->assertNull(collect($this->calls)->firstWhere(0, 'reconnectLobby'));

        // Once it logs in, a later board with this MAC is a new board again.
        app(DeviceAdoption::class)->confirmOnline($device);
        $this->assertNotNull($this->hello('11112222333344445555666677778888'));
    }

    public function test_name_is_required_and_a_typed_identifier_is_ignored(): void
    {
        $pending = $this->hello();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->post(route('devices.register.store', $pending), $this->acForm(['name' => '']))
            ->assertSessionHasErrors('name');
        $this->assertCount(0, $this->calls);

        Device::query()->create(['identifier' => 'AC-SERVER-01', 'name' => 'x', 'device_type' => 'x', 'is_enabled' => true]);
        $this->actingAs($admin)->post(route('devices.register.store', $pending), $this->acForm(['identifier' => 'AC-SERVER-01', 'name' => 'AC Ruang Server Lt. 2 / "B"']))
            ->assertRedirect();
        $device = Device::query()->where('name', 'AC Ruang Server Lt. 2 / "B"')->sole();
        $this->assertStringStartsWith('dev-', $device->identifier);
        $this->assertSame('x', Device::query()->where('identifier', 'AC-SERVER-01')->value('name'));
    }

    public function test_generated_identifiers_are_unique_and_mqtt_safe(): void
    {
        $ids = collect(range(1, 50))->map(function () {
            $id = Device::newIdentifier();
            Device::query()->create(['identifier' => $id, 'name' => $id, 'device_type' => 'x', 'is_enabled' => true]);

            return $id;
        });
        $this->assertSame(50, $ids->unique()->count());
        $ids->each(fn ($id) => $this->assertMatchesRegularExpression('/\Adev-[0-9a-f]{4,}\z/', $id));
    }

    public function test_name_is_shown_and_can_be_changed_later(): void
    {
        $device = Device::query()->create(['identifier' => 'AC-SERVER-01', 'name' => 'Pemantau Suhu Ruang Server', 'device_type' => 'x', 'is_enabled' => true]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('devices.index'))->assertOk()->assertSee('Pemantau Suhu Ruang Server')->assertSee('AC-SERVER-01');
        $this->actingAs($admin)->get(route('devices.show', $device))->assertOk()->assertSee('<h1 class="font-semibold text-zinc-900">Pemantau Suhu Ruang Server</h1>', false);
    }

    public function test_board_can_replace_the_board_of_an_existing_device_and_keep_its_history(): void
    {
        $device = Device::query()->create(['identifier' => 'AC-SERVER-01', 'name' => 'AC', 'device_type' => 'x', 'is_enabled' => true]);
        $device->forceFill(['adopted_at' => now()])->save();
        $device->events()->create(['event_type' => 'ALARM', 'state' => 'ALARM', 'received_at' => now()]);
        $pending = $this->hello();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->post(route('devices.register.store', $pending), ['target' => (string) $device->id])
            ->assertRedirect();

        $device->refresh();
        $this->assertSame('AA:BB:CC:DD:EE:01', $device->mac_address);
        $this->assertSame(1, $device->events()->count());
        $this->assertCount(1, $this->published('rsazra/lobby/reply/'.self::CLAIM));
    }

    public function test_known_board_registered_by_hand_goes_back_to_its_entry_unless_asked_otherwise(): void
    {
        $device = Device::query()->create(['identifier' => 'dev-1', 'name' => 'esp am2301', 'device_type' => 'x', 'is_enabled' => true]);
        $device->forceFill(['adopted_at' => now()->subDay(), 'mac_address' => 'AA:BB:CC:DD:EE:01'])->save();
        $pending = $this->hello();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));

        $this->get(route('devices.index'))->assertSee('Sambungkan kembali');
        $this->get(route('devices.register.create', $pending))->assertOk()
            ->assertSee('Sambungkan kembali ke esp am2301')->assertSee('Daftarkan sebagai perangkat baru')
            ->assertSee("target: '{$device->id}'", false);

        $this->post(route('devices.register.store', $pending), [])->assertRedirect();
        $this->assertSame([$device->id, self::CLAIM], [Device::query()->sole()->id, $device->fresh()->adoption_claim]);
    }

    public function test_deleting_an_old_entry_leaves_the_same_board_online_under_its_new_one(): void
    {
        $old = Device::query()->create(['identifier' => 'dev-old', 'name' => 'esp am2301', 'device_type' => 'x', 'is_enabled' => true]);
        $old->forceFill(['adopted_at' => now()->subDay(), 'connection_status' => 'offline'])->save();
        $live = Device::query()->create(['identifier' => 'dev-live', 'name' => 'esp am2301j', 'device_type' => 'x', 'is_enabled' => true]);
        $live->forceFill(['adopted_at' => now(), 'mac_address' => 'AA:BB:CC:DD:EE:01', 'connection_status' => 'online'])->save();
        $live->events()->create(['event_type' => 'ALARM', 'state' => 'ALARM', 'received_at' => now()]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))->delete(route('devices.destroy', $old))->assertRedirect();

        $this->assertSame(['dev-live'], Device::query()->pluck('identifier')->all());
        $this->assertSame(['online', 'AA:BB:CC:DD:EE:01', 1], [$live->fresh()->connection_status, $live->fresh()->mac_address, $live->events()->count()]);
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => str_contains(json_encode($c), 'dev-live')));
    }

    public function test_pressure_device_is_judged_by_its_channel_limits(): void
    {
        $pending = $this->hello();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->post(route('devices.register.store', $pending), [
                'target' => 'new', 'name' => 'Jalur oksigen', 'onewire_pin' => '4',
                'location' => 'Ruang uji', 'interval_seconds' => '2', 'confirm_seconds' => '3', 'clear_seconds' => '3', 'online_timeout_seconds' => '120',
                'channels' => [['sensor_type_id' => (string) $this->analogType(), 'label' => 'O2 utama', 'pin' => '34', 'unit' => 'bar', 'min' => '0', 'max' => '10',
                    'v_min' => '0.5', 'v_max' => '4.5', 'divider' => '1.5', 'rule_min' => '3', 'rule_max' => '6']],
            ])->assertRedirect();

        $device = Device::query()->where('name', 'Jalur oksigen')->firstOrFail()->load('channels');
        $config = json_decode($this->published("rsazra/devices/{$device->identifier}/config")[0][2], true);
        $this->assertEquals(['key' => 's1', 'type' => 'analog', 'pin' => 34, 'divider' => 1.5, 'v_min' => 0.5, 'v_max' => 4.5, 'min' => 0, 'max' => 10], $config['channels'][0]);

        $ingest = app(DeviceIngest::class);
        $read = function (?float $v) use ($ingest, $device) {
            $ingest->recordReading($device, ['r' => [['k' => 's1', 'v' => $v]]]);

            return $device->live_state;
        };
        $this->travelTo(now()->startOfMinute());
        $this->assertSame('NORMAL', $read(4.2));
        $this->assertSame(4.2, $device->channels->first()->fresh()->live_value);
        $this->travel(2)->seconds();
        $read(2.5);                                  // below 3 bar: abnormal starts
        $this->travel(3)->seconds();
        $this->assertSame('ALARM', $read(2.5));      // held 3 s
        $this->assertStringContainsString('O2 utama 2.50 bar di bawah minimum 3.00 bar', $device->events()->sole()->details);
        $this->assertSame(['s1' => 2.5], $device->events()->sole()->values);

        $this->travel(2)->seconds();
        $read(null);
        $this->travel(4)->seconds();
        $this->assertSame('SENSOR_FAULT', $read(null));

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->get(route('devices.show', $device))->assertOk()->assertSee('O2 utama')->assertSee('Riwayat pembacaan');
    }

    public function test_pressure_form_rejects_shared_pins_and_bad_ranges(): void
    {
        $pending = $this->hello();
        $channel = ['sensor_type_id' => (string) $this->analogType(), 'label' => 'A', 'pin' => '34', 'unit' => 'bar', 'min' => '0', 'max' => '10', 'v_min' => '0.5', 'v_max' => '4.5', 'divider' => '1.5'];

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->post(route('devices.register.store', $pending), [
                'target' => 'new', 'name' => 'P', 'onewire_pin' => '4', 'location' => 'Ruang uji', 'interval_seconds' => '2',
                'confirm_seconds' => '3', 'clear_seconds' => '3', 'online_timeout_seconds' => '120',
                'channels' => [$channel, $channel + [], array_merge($channel, ['pin' => '25', 'v_max' => '0.2'])],
            ])
            ->assertSessionHasErrors(['channels.1.pin', 'channels.2.pin', 'channels.2.v_max']);
        $this->assertSame(0, Device::query()->count());
    }

    public function test_info_with_an_old_config_version_resends_the_setup(): void
    {
        $device = Device::query()->create(['identifier' => 'AC-SERVER-01', 'name' => 'AC', 'device_type' => 'x', 'is_enabled' => true]);
        $device->forceFill(['adopted_at' => now()])->save();
        $device->forceFill(['config_version' => 3])->save();

        app(DeviceAdoption::class)->recordInfo($device, json_encode(['mac' => 'AA:BB:CC:DD:EE:09', 'fw' => '2.0.0', 'cfg' => 0, 'probes' => []]));
        $this->assertCount(1, $this->published('rsazra/devices/AC-SERVER-01/config'));
        $this->assertSame('AA:BB:CC:DD:EE:09', $device->fresh()->mac_address);

        app(DeviceAdoption::class)->recordInfo($device->fresh(), json_encode(['mac' => 'AA:BB:CC:DD:EE:09', 'cfg' => 3]));
        $this->assertCount(1, $this->published('rsazra/devices/AC-SERVER-01/config'));
    }

    public function test_release_sends_a_retained_reset_and_finishes_when_the_board_is_back_in_the_lobby(): void
    {
        $device = Device::query()->create(['identifier' => 'AC-SERVER-01', 'name' => 'AC', 'device_type' => 'x', 'is_enabled' => true]);
        $device->forceFill(['adopted_at' => now()])->save();
        $device->forceFill(['mac_address' => 'AA:BB:CC:DD:EE:01'])->save();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->post(route('devices.release', $device))->assertRedirect(route('devices.show', $device));

        $device->refresh();
        $this->assertFalse($device->isAdopted());
        $this->assertTrue($device->release_pending);
        $reset = $this->published('rsazra/devices/AC-SERVER-01/cmd');
        $this->assertSame(['cmd' => 'reset'], json_decode($reset[0][2], true));
        $this->assertTrue($reset[0][3]);

        $this->hello();  // the board forgot its login and is back
        $this->assertFalse($device->fresh()->release_pending);
        $this->assertContains(['deleteDevice', 'AC-SERVER-01'], $this->calls);
        $this->assertSame('', $this->published('rsazra/devices/AC-SERVER-01/cmd')[1][2]);
        $this->assertSame('AC-SERVER-01', PendingDevice::query()->sole()->previousDevice()->identifier);
    }

    public function test_delete_removes_the_device_its_history_and_its_broker_login(): void
    {
        $device = Device::query()->create(['identifier' => 'AC-SERVER-01', 'name' => 'AC', 'device_type' => 'x', 'is_enabled' => true]);
        $device->forceFill(['adopted_at' => now()])->save();
        $device->events()->create(['event_type' => 'ALARM', 'state' => 'ALARM', 'received_at' => now()]);
        $device->readings()->create(['recorded_at' => now(), 'values' => ['in' => 22.5]]);
        $other = Device::query()->create(['identifier' => 'dev-0002', 'name' => 'Lain', 'device_type' => 'x', 'is_enabled' => true]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get(route('devices.index'))->assertSee('Hapus')->assertSee('ikut terhapus permanen');

        $this->delete(route('devices.destroy', $device))->assertRedirect(route('devices.index'));

        $this->assertModelMissing($device);
        $this->assertModelExists($other);
        $this->assertSame(0, \DB::table('device_events')->where('device_id', $device->id)->count());
        $this->assertSame(0, \DB::table('device_readings')->where('device_id', $device->id)->count());
        $this->assertContains(['deleteDevice', 'AC-SERVER-01'], $this->calls);
        $cmd = $this->published('rsazra/devices/AC-SERVER-01/cmd');
        $this->assertSame(['cmd' => 'reset'], json_decode($cmd[0][2], true));
        $this->assertFalse($cmd[0][3]);  // not retained: the login is gone anyway
        foreach (['cmd', 'config', 'status', 'info'] as $topic) {
            $this->assertContains(['publish', "rsazra/devices/AC-SERVER-01/{$topic}", '', true], $this->calls);
        }
    }

    public function test_delete_leaves_nothing_that_would_keep_the_board_registered(): void
    {
        $device = Device::query()->create(['identifier' => 'dev-b4e5', 'name' => 'esp pake sensor ds18b20', 'device_type' => 'x', 'is_enabled' => true]);
        $device->forceFill(['adopted_at' => now(), 'mac_address' => 'AA:BB:CC:DD:EE:01', 'adoption_claim' => self::CLAIM, 'connection_status' => 'online'])->save();
        // A stale lobby entry of the same board, and an unrelated waiting board.
        $this->hello('ffffffffffffffffffffffffffffffff', 'AA:BB:CC:DD:EE:01');
        $this->hello('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 'AA:BB:CC:DD:EE:02');
        $this->calls->exchangeArray([]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->delete(route('devices.destroy', $device))->assertRedirect(route('devices.index'));

        $this->assertModelMissing($device);
        $this->assertSame(['AA:BB:CC:DD:EE:02'], PendingDevice::query()->pluck('mac_address')->all());

        $calls = $this->calls->getArrayCopy();
        // The reset reaches the board before its login is deleted ...
        $reset = array_search(['publish', 'rsazra/devices/dev-b4e5/cmd', json_encode(['cmd' => 'reset']), false], $calls, true);
        $deleted = array_search(['deleteDevice', 'dev-b4e5'], $calls, true);
        $this->assertIsInt($reset);
        $this->assertIsInt($deleted);
        $this->assertLessThan($deleted, $reset);
        // ... and every retained message is cleared after it, so an
        // "offline" Last Will sent while being kicked is gone too.
        foreach (DeviceAdoption::RETAINED_TOPICS as $topic) {
            $cleared = array_search(['publish', "rsazra/devices/dev-b4e5/{$topic}", '', true], $calls, true);
            $this->assertIsInt($cleared, $topic);
            $this->assertGreaterThan($deleted, $cleared);
        }
        $this->assertContains(['publish', 'rsazra/lobby/reply/'.self::CLAIM, '', true], $calls);
    }

    public function test_delete_changes_nothing_when_the_broker_fails(): void
    {
        $device = Device::query()->create(['identifier' => 'dev-b4e5', 'name' => 'esp', 'device_type' => 'x', 'is_enabled' => true]);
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

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->delete(route('devices.destroy', $device))->assertSessionHas('mqttWarning');

        $this->assertModelExists($device);
    }

    private function loginCheck(string $deviceId, string $mac = 'AA:BB:CC:DD:EE:01'): ?PendingDevice
    {
        return app(DeviceAdoption::class)->recordHello(self::CLAIM, json_encode([
            'mac' => $mac, 'fw' => '2.4.1', 'code' => 'CDEF', 'device_id' => $deviceId,
        ]));
    }

    public function test_board_of_a_deleted_device_is_told_to_forget_its_login(): void
    {
        $this->assertNull($this->loginCheck('dev-b4e5'));

        $reply = $this->published('rsazra/lobby/reply/'.self::CLAIM);
        $this->assertCount(1, $reply);
        $this->assertSame(['forget' => 'dev-b4e5'], json_decode($reply[0][2], true));
        $this->assertFalse($reply[0][3]);  // not retained
        // It is not listed as a new board until it comes back with a new claim.
        $this->assertSame(0, PendingDevice::query()->count());
    }

    public function test_board_whose_device_moved_to_another_board_is_told_to_forget_its_login(): void
    {
        $device = Device::query()->create(['identifier' => 'dev-1111', 'name' => 'Ruang server', 'device_type' => 'x', 'is_enabled' => true]);
        $device->forceFill(['adopted_at' => now(), 'mac_address' => 'AA:BB:CC:DD:EE:09'])->save();

        $this->loginCheck('dev-1111', 'aa:bb:cc:dd:ee:01');

        $this->assertSame(['forget' => 'dev-1111'], json_decode($this->published('rsazra/lobby/reply/'.self::CLAIM)[0][2], true));
    }

    public function test_registered_board_that_never_logged_in_forgets_the_refused_login_and_gets_a_new_one(): void
    {
        $device = Device::query()->create(['identifier' => 'dev-71b9', 'name' => 'esp1', 'device_type' => 'x', 'is_enabled' => true]);
        $device->forceFill([
            'adopted_at' => now()->subMinutes(10), 'mac_address' => 'AA:BB:CC:DD:EE:01', 'adoption_claim' => self::CLAIM,
        ])->save();

        $this->loginCheck('dev-71b9', 'aa:bb:cc:dd:ee:01');

        $reply = $this->published('rsazra/lobby/reply/'.self::CLAIM);
        $this->assertSame(['forget' => 'dev-71b9'], json_decode($reply[0][2], true));
        $this->assertFalse($reply[0][3]);

        // Back in the lobby with a new claim: same MAC, so it gets a fresh login.
        $newClaim = str_repeat('b', 32);
        $this->assertNull(app(DeviceAdoption::class)->recordHello($newClaim, json_encode([
            'mac' => 'AA:BB:CC:DD:EE:01', 'fw' => '2.5.1', 'code' => 'BBBB',
        ])));
        $login = json_decode($this->published("rsazra/lobby/reply/{$newClaim}")[0][2], true);
        $this->assertSame('dev-71b9', $login['id']);
        $this->assertSame(hash('sha256', $login['token']), $device->fresh()->api_token_hash);
        $this->assertSame($newClaim, $device->fresh()->adoption_claim);
        $this->assertSame(0, PendingDevice::query()->count());
    }

    public function test_board_of_an_existing_or_disabled_device_keeps_its_login(): void
    {
        $device = Device::query()->create(['identifier' => 'dev-1111', 'name' => 'Ruang server', 'device_type' => 'x', 'is_enabled' => false]);
        $device->forceFill(['adopted_at' => now(), 'mac_address' => 'AA:BB:CC:DD:EE:01'])->save();
        $unknownMac = Device::query()->create(['identifier' => 'dev-2222', 'name' => 'Lama', 'device_type' => 'x', 'is_enabled' => true]);

        $this->loginCheck('dev-1111', 'aa:bb:cc:dd:ee:01');
        $this->loginCheck('dev-2222');

        $this->assertSame([], $this->published('rsazra/lobby/reply/'.self::CLAIM));
        $this->assertSame(0, PendingDevice::query()->count());
        $this->assertModelExists($device);
        $this->assertModelExists($unknownMac);
    }

    public function test_viewer_cannot_delete_a_device(): void
    {
        $device = Device::query()->create(['identifier' => 'AC-SERVER-01', 'name' => 'AC', 'device_type' => 'x', 'is_enabled' => true]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->delete(route('devices.destroy', $device))->assertForbidden();
        $this->assertModelExists($device);
    }

    public function test_reading_in_firmware_2_format_is_accepted_for_older_in_out_sensors(): void
    {
        $device = Device::query()->create(['identifier' => 'AC-SERVER-01', 'name' => 'AC', 'device_type' => 'x', 'is_enabled' => true]);
        $device->channels()->create(['key' => 'in', 'label' => 'INLET', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => null]]);
        $device->channels()->create(['key' => 'out', 'label' => 'OUTLET', 'type' => 'ds18b20', 'unit' => '°C', 'settings' => ['rom' => null], 'position' => 1]);
        $device->load('channels');

        app(DeviceIngest::class)->recordReading($device, ['r' => [['k' => 'in', 'v' => 24.5], ['k' => 'out', 'v' => 18.25], ['k' => 'x', 'v' => 1]]]);

        $device->refresh();
        $this->assertEquals(24.5, $device->channels()->where('key', 'in')->value('live_value'));
        $this->assertSame(['in' => 24.5, 'out' => 18.25], $device->readings()->sole()->values);
        $this->assertIsString(DeviceIngest::parse($device, ['r' => [['k' => 'in', 'v' => 'hot']]]));
    }
}
