<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\SensorType;
use App\Models\User;
use App\Services\Mqtt\BrokerAccounts;
use App\Services\Settings;
use App\Services\SimsIntegration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

// "Integrasi SIMS": settings, the per-device SIMS account, the setup sent to
// the board and what the board reports back. The broker is a recorder.
class SimsIntegrationTest extends TestCase
{
    use RefreshDatabase;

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

            public function publish(string $topic, string $payload, bool $retain = false): void
            {
                $this->calls[] = [$topic, $payload, $retain];
            }
        });
    }

    /** @return list<array{0: string, 1: string, 2: bool}> */
    private function published(string $topic): array
    {
        return array_values(array_filter($this->calls->getArrayCopy(), fn ($c) => $c[0] === $topic));
    }

    private function enableGlobally(): void
    {
        app(Settings::class)->save(['sims_enabled' => true, 'sims_base_url' => 'http://sims.test:8000', 'sims_time_pagi' => '09:00', 'sims_time_sore' => '15:00']);
    }

    private function makeDevice(string $fw = '2.5.0', string $identifier = 'dev-5135', string $name = 'Server IT'): Device
    {
        $device = Device::query()->create([
            'identifier' => $identifier,
            'name' => $name,
            'device_type' => 'sensors',
            'is_enabled' => true,
            'api_token_hash' => hash('sha256', 'x'.$identifier),
        ]);
        $device->forceFill(['adopted_at' => now(), 'firmware_version' => $fw, 'connection_status' => 'online', 'last_seen_at' => now()])->save();
        $suhu = SensorType::query()->where('name', 'Suhu')->firstOrFail();
        $rh = SensorType::query()->where('name', 'Kelembapan')->firstOrFail();
        $device->channels()->create(['sensor_type_id' => $suhu->id, 'key' => 's1', 'label' => 'Suhu 1', 'type' => 'dht', 'unit' => '°C', 'settings' => ['pin' => 25, 'measure' => 'temperature'], 'position' => 0]);
        $device->channels()->create(['sensor_type_id' => $rh->id, 'key' => 's2', 'label' => 'Kelembapan 1', 'type' => 'dht', 'unit' => '%RH', 'settings' => ['pin' => 25, 'measure' => 'humidity'], 'position' => 1]);

        return $device->load('channels');
    }

    private function saveAccount(Device $device, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        [$s1, $s2] = $device->channels->pluck('id')->all();

        return $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))->put(route('devices.sims.update', $device), $overrides + [
            'sims_enabled' => '1',
            'sims_username' => 'esp-server-it',
            'sims_password' => 'rahasia-123',
            'sims_titik_pantau_id' => 1,
            'sims_lokasi_id' => 48,
            'parameters' => [$s1 => 1, $s2 => 2],
        ]);
    }

    public function test_settings_save_sims_values_and_send_them_to_boards(): void
    {
        $device = $this->makeDevice();
        $device->forceFill(['sims_username' => 'u', 'sims_password' => Crypt::encryptString('p')])->save();
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($operator)->get(route('settings.edit'))->assertOk()->assertSee('Integrasi SIMS');
        $this->actingAs($operator)->put(route('settings.update'), [
            'broker_port' => 1883,
            'sims_enabled' => '1',
            'sims_base_url' => 'http://192.168.1.10:8000/',
            'sims_time_pagi' => '09:00',
            'sims_time_sore' => '15:00',
        ])->assertRedirect(route('settings.edit'))->assertSessionHasNoErrors();

        $settings = app(Settings::class);
        $this->assertTrue($settings->get('sims_enabled'));
        $this->assertSame('http://192.168.1.10:8000', $settings->get('sims_base_url'));
        $this->assertCount(1, $this->published('rsazra/devices/dev-5135/sims'));
    }

    public function test_settings_reject_bad_sims_values(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($operator)->put(route('settings.update'), [
            'broker_port' => 1883,
            'sims_enabled' => '1',
            'sims_base_url' => '',
            'sims_time_pagi' => '15:00',
            'sims_time_sore' => '09:00',
        ])->assertSessionHasErrors(['sims_base_url', 'sims_time_sore']);
    }

    public function test_account_is_stored_encrypted_and_sent_to_the_board_not_retained(): void
    {
        $this->enableGlobally();
        $device = $this->makeDevice();

        $this->saveAccount($device)->assertRedirect(route('devices.show', $device))->assertSessionHasNoErrors();

        $device->refresh()->load('channels');
        $this->assertNotSame('rahasia-123', $device->sims_password);
        $this->assertSame('rahasia-123', SimsIntegration::password($device));

        $sent = $this->published('rsazra/devices/dev-5135/sims');
        $this->assertCount(1, $sent);
        $this->assertFalse($sent[0][2], 'the SIMS setup must not be retained');
        $message = json_decode($sent[0][1], true);
        $this->assertSame([
            'on' => true, 'url' => 'http://sims.test:8000', 'user' => 'esp-server-it', 'pass' => 'rahasia-123',
            'titik' => 1, 'lokasi' => 48, 'pagi' => '09:00', 'sore' => '15:00',
            'map' => [['k' => 's1', 'p' => 1], ['k' => 's2', 'p' => 2]],
        ], array_diff_key($message, ['v' => true]));
        $this->assertSame(app(SimsIntegration::class)->expectedVersion($device), $message['v']);

        // The password never comes back to a page.
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('devices.sims.edit', $device))->assertOk()->assertDontSee('rahasia-123');
        $this->actingAs($admin)->get(route('devices.show', $device))->assertOk()->assertDontSee('rahasia-123')->assertSee('esp-server-it', false);
    }

    public function test_blank_password_keeps_the_stored_one(): void
    {
        $this->enableGlobally();
        $device = $this->makeDevice();
        $this->saveAccount($device);

        $this->saveAccount($device, ['sims_password' => '', 'sims_lokasi_id' => 49])->assertSessionHasNoErrors();

        $device->refresh();
        $this->assertSame('rahasia-123', SimsIntegration::password($device));
        $this->assertSame(49, $device->sims_lokasi_id);
    }

    public function test_first_setup_needs_a_password_and_a_mapped_sensor(): void
    {
        $device = $this->makeDevice();

        $this->saveAccount($device, ['sims_password' => '', 'parameters' => []])
            ->assertSessionHasErrors(['sims_password']);
        $this->saveAccount($device, ['parameters' => []])->assertSessionHasErrors(['parameters']);
        [$s1, $s2] = $device->channels->pluck('id')->all();
        $this->saveAccount($device, ['parameters' => [$s1 => 1, $s2 => 1]])->assertSessionHasErrors();
    }

    public function test_temperature_sensor_cannot_be_sent_as_humidity(): void
    {
        $device = $this->makeDevice();
        [$s1, $s2] = $device->channels->pluck('id')->all();

        $this->saveAccount($device, ['parameters' => [$s1 => 2, $s2 => 1]])
            ->assertSessionHasErrors(["parameters.{$s1}", "parameters.{$s2}"]);
    }

    public function test_loopback_sims_address_is_refused(): void
    {
        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        foreach (['http://127.0.0.1:8000', 'http://localhost:8000'] as $url) {
            $this->actingAs($operator)->put(route('settings.update'), [
                'broker_port' => 1883, 'sims_enabled' => '1', 'sims_base_url' => $url,
                'sims_time_pagi' => '09:00', 'sims_time_sore' => '15:00',
            ])->assertSessionHasErrors('sims_base_url');
        }
    }

    public function test_version_fits_a_signed_32_bit_int(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $v = SimsIntegration::version(['on' => true, 'user' => "u{$i}", 'pass' => "p{$i}"]);
            $this->assertGreaterThan(0, $v);
            $this->assertLessThanOrEqual(0x7FFFFFFF, $v);
        }
    }

    public function test_board_is_switched_off_when_integration_is_off(): void
    {
        $device = $this->makeDevice();
        $this->saveAccount($device);

        $message = json_decode($this->published('rsazra/devices/dev-5135/sims')[0][1], true);
        $this->assertFalse($message['on']);
        $this->assertArrayNotHasKey('pass', $message);
    }

    public function test_info_with_another_version_sends_the_setup_again_and_stores_the_report(): void
    {
        $this->enableGlobally();
        $device = $this->makeDevice();
        $this->saveAccount($device);
        $device->refresh()->load('channels');
        $sims = app(SimsIntegration::class);
        $this->calls->exchangeArray([]);

        $at = now()->subMinutes(5)->getTimestamp();
        $sims->recordInfo($device, json_encode(['mac' => 'AA:BB:CC:DD:EE:01', 'sims' => [
            'v' => 0, 'on' => false, 'clock' => true,
            'last' => ['at' => $at, 'slot' => 'pagi', 'date' => '2026-12-15', 'ok' => true, 'code' => 200, 'msg' => '', 'test' => false, 'try' => 1],
        ]]));
        $this->assertCount(1, $this->published('rsazra/devices/dev-5135/sims'));
        $this->assertSame($at, $device->refresh()->sims_last_success_at->getTimestamp());

        // Same version: nothing is sent.
        $this->calls->exchangeArray([]);
        $sims->recordInfo($device->load('channels'), json_encode(['sims' => ['v' => $sims->expectedVersion($device), 'on' => true, 'clock' => true,
            'last' => ['at' => $at + 60, 'slot' => 'pagi', 'date' => '2026-12-15', 'ok' => false, 'code' => 422, 'msg' => 'Lokasi tidak terdaftar pada titik pantau ini.', 'test' => true, 'try' => 1]]]));
        $this->assertSame([], $this->published('rsazra/devices/dev-5135/sims'));
        $device->refresh();
        $this->assertSame($at, $device->sims_last_success_at->getTimestamp(), 'a failure does not move the last success');
        $this->assertSame('active', $sims->state($device->load('channels'))['state']);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('devices.show', $device))->assertOk()
            ->assertSee('Terakhir kirim ke SIMS')->assertSee('Gagal')->assertSee('Lokasi tidak terdaftar pada titik pantau ini.');
    }

    public function test_old_firmware_is_named_on_the_device_page(): void
    {
        $this->enableGlobally();
        $device = $this->makeDevice('2.4.1');
        $this->saveAccount($device);

        $this->assertSame('firmware', app(SimsIntegration::class)->state($device->refresh()->load('channels'))['state']);
    }

    public function test_test_button_sends_a_command_only_to_an_online_board(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 11:32', 'Asia/Jakarta'));
        $this->enableGlobally();
        $device = $this->makeDevice();
        $this->saveAccount($device);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        // No slot (page opened before the choice existed): the slot of this hour.
        $this->actingAs($admin)->post(route('devices.sims.test', $device))->assertSessionHas('status', 'sims-test-sent');
        $cmd = $this->published('rsazra/devices/dev-5135/cmd');
        $this->assertSame(['cmd' => 'sims_test', 'slot' => 'pagi'], json_decode($cmd[0][1], true));
        $this->assertFalse($cmd[0][2]);

        $device->forceFill(['connection_status' => 'offline'])->save();
        $this->actingAs($admin)->post(route('devices.sims.test', $device))->assertSessionHas('mqttWarning');
        $this->assertCount(1, $this->published('rsazra/devices/dev-5135/cmd'));
    }

    public function test_admin_chooses_the_slot_of_a_manual_send(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 11:32', 'Asia/Jakarta'));
        $this->enableGlobally();
        $device = $this->makeDevice('2.5.2');
        $this->saveAccount($device);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        foreach (['sore', 'pagi'] as $i => $slot) {
            $this->actingAs($admin)->post(route('devices.sims.test', $device), ['waktu' => $slot])
                ->assertSessionHas('status', 'sims-test-sent')->assertSessionHas('simsSlot', $slot);
            $this->assertSame(['cmd' => 'sims_test', 'slot' => $slot], json_decode($this->published('rsazra/devices/dev-5135/cmd')[$i][1], true));
        }

        $this->actingAs($admin)->post(route('devices.sims.test', $device), ['waktu' => 'malam'])->assertSessionHasErrors('waktu');
        $this->assertCount(2, $this->published('rsazra/devices/dev-5135/cmd'));
    }

    public function test_old_firmware_is_only_asked_for_the_slot_it_would_pick(): void
    {
        $this->travelTo(Carbon::parse('2026-12-23 14:59', 'Asia/Jakarta'));
        $this->enableGlobally();
        $old = $this->makeDevice('2.5.1');
        $this->saveAccount($old);
        $new = $this->makeDevice('2.5.2', 'dev-0000', 'Gudang');
        $this->saveAccount($new);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        // 2.5.1 ignores the slot: "sore" before 15:00 would overwrite pagi.
        $this->actingAs($admin)->post(route('settings.sims.test-all'), ['waktu' => 'sore'])
            ->assertSessionHas('simsTested', ['Gudang'])
            ->assertSessionHas('simsWarning', fn ($w) => str_contains($w, 'Server IT') && str_contains($w, '2.5.2'));
        $this->assertCount(0, $this->published('rsazra/devices/dev-5135/cmd'));

        $this->travelTo(Carbon::parse('2026-12-23 15:00', 'Asia/Jakarta'));
        $old->forceFill(['last_seen_at' => now()])->save();
        $this->actingAs($admin)->post(route('devices.sims.test', $old), ['waktu' => 'sore'])->assertSessionHas('status', 'sims-test-sent');
        $this->actingAs($admin)->post(route('devices.sims.test', $old), ['waktu' => 'pagi'])->assertSessionHas('mqttWarning');
        $this->assertCount(1, $this->published('rsazra/devices/dev-5135/cmd'));
    }

    public function test_removing_the_account_switches_the_board_off(): void
    {
        $this->enableGlobally();
        $device = $this->makeDevice();
        $this->saveAccount($device);
        $this->calls->exchangeArray([]);

        $this->saveAccount($device, ['remove' => '1'])->assertSessionHas('status', 'sims-removed');

        $device->refresh()->load('channels');
        $this->assertNull($device->sims_username);
        $this->assertNull($device->sims_password);
        $this->assertTrue($device->channels->every(fn ($c) => $c->sims_parameter_id === null));
        $this->assertFalse(json_decode($this->published('rsazra/devices/dev-5135/sims')[0][1], true)['on']);
    }

    public function test_viewer_cannot_change_the_sims_account(): void
    {
        $device = $this->makeDevice();
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($viewer)->get(route('devices.sims.edit', $device))->assertForbidden();
        $this->actingAs($viewer)->post(route('devices.sims.test', $device))->assertForbidden();
        $this->actingAs($viewer)->get(route('devices.show', $device))->assertOk()->assertDontSee('Atur akun SIMS');
    }

    public function test_sims_panel_is_above_the_sensors_on_the_device_page(): void
    {
        $this->enableGlobally();
        $device = $this->makeDevice();
        $this->saveAccount($device);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('devices.show', $device))->assertOk()
            ->assertSeeInOrder(['id="device-sims"', 'Kirim pagi', 'Kirim sore', 'id="device-sensors"'], false);
    }

    public function test_settings_list_every_device_with_a_test_button(): void
    {
        $this->enableGlobally();
        $device = $this->makeDevice();
        $this->saveAccount($device);
        Device::query()->create(['identifier' => 'dev-0000', 'name' => 'Gudang', 'device_type' => 'sensors', 'is_enabled' => true, 'api_token_hash' => hash('sha256', 'y')]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $page = $this->actingAs($admin)->get(route('settings.edit'))->assertOk()
            ->assertSee('Perangkat di SIMS')->assertSee('Semua pagi')->assertSee('Semua sore')
            ->assertSee('Server IT')->assertSee('Gudang')->assertSee('Belum diatur.');
        $this->assertStringContainsString(route('devices.sims.test', $device), $page->getContent());

        $this->actingAs($admin)->from(route('settings.edit'))->post(route('devices.sims.test', $device), ['from' => 'settings'])
            ->assertRedirect(route('settings.edit').'#sims-devices')
            ->assertSessionHas('status', 'sims-test-sent');
        $this->assertCount(1, $this->published('rsazra/devices/dev-5135/cmd'));
    }

    public function test_test_all_sends_to_online_boards_and_names_the_skipped_ones(): void
    {
        $this->enableGlobally();
        $online = $this->makeDevice();
        $this->saveAccount($online);
        $offline = $this->makeDevice('2.5.1', 'dev-0000', 'Gudang');
        $this->saveAccount($offline);
        $offline->forceFill(['connection_status' => 'offline'])->save();
        $this->calls->exchangeArray([]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->post(route('settings.sims.test-all'))
            ->assertRedirect(route('settings.edit').'#sims-devices')
            ->assertSessionHas('simsTested', ['Server IT'])
            ->assertSessionHas('simsWarning', fn ($w) => str_contains($w, 'Gudang (papan sedang tidak tersambung)'));
        $this->assertCount(1, $this->published('rsazra/devices/dev-5135/cmd'));
        $this->assertCount(0, $this->published('rsazra/devices/dev-0000/cmd'));
    }

    public function test_viewer_cannot_test_all(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);
        $this->actingAs($viewer)->post(route('settings.sims.test-all'))->assertForbidden();
    }

    public function test_dashboard_shows_sims_devices_with_test_buttons(): void
    {
        $this->enableGlobally();
        $device = $this->makeDevice();
        $this->saveAccount($device);
        $this->makeDevice('2.5.1', 'dev-0000', 'Gudang');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $page = $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertSee('id="ops-sims"', false)->assertSee('Semua pagi')->assertSee('Semua sore')
            ->assertSee('data-testid="ops-sims-row-dev-5135"', false)
            ->assertDontSee('data-testid="ops-sims-row-dev-0000"', false);
        $this->assertStringContainsString(route('devices.sims.test', $device), $page->getContent());

        $this->actingAs($admin)->post(route('devices.sims.test', $device), ['from' => 'dashboard'])
            ->assertRedirect(route('dashboard').'#ops-sims')
            ->assertSessionHas('status', 'sims-test-sent');
        $this->assertCount(1, $this->published('rsazra/devices/dev-5135/cmd'));

        $this->actingAs($admin)->post(route('settings.sims.test-all'), ['from' => 'dashboard'])
            ->assertRedirect(route('dashboard').'#ops-sims')
            ->assertSessionHas('simsTested', ['Server IT']);
    }

    public function test_dashboard_sims_panel_is_read_only_for_viewers(): void
    {
        $this->enableGlobally();
        $device = $this->makeDevice();
        $this->saveAccount($device);
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $page = $this->actingAs($viewer)->get(route('dashboard'))->assertOk()
            ->assertSee('id="ops-sims"', false)->assertDontSee('Semua pagi');
        $this->assertStringNotContainsString(route('devices.sims.test', $device), $page->getContent());
    }

    public function test_dashboard_hides_sims_panel_when_integration_is_off(): void
    {
        $device = $this->makeDevice();
        $this->saveAccount($device);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertDontSee('id="ops-sims"', false);

        $this->enableGlobally();
        $device->refresh()->forceFill(['sims_enabled' => false])->save();
        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertDontSee('id="ops-sims"', false);
    }
}
