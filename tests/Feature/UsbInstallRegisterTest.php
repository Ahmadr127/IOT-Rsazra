<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\UsbAgent;
use App\Models\UsbInstallIntent;
use App\Models\User;
use App\Services\DeviceAdoption;
use App\Services\Mqtt\BrokerAccounts;
use App\Services\Settings;
use App\Services\Usb\FirmwareStore;
use App\Services\Usb\UsbAgents;
use App\Services\Usb\UsbInstalls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

// "Pasang & daftarkan": one click flashes a board and registers exactly that
// board once it appears in the lobby. The broker is a recorder and storage a
// temp folder: tests never touch Mosquitto or the real firmware file.
class UsbInstallRegisterTest extends TestCase
{
    use RefreshDatabase;

    private const MAC = 'AA:BB:CC:DD:EE:42';

    private const CLAIM = '0123456789abcdef0123456789ab7c2d';

    private const ROM_A = '28B641DC0000009C';

    private const ROM_B = '282980D8000000E8';

    private \ArrayObject $calls;

    private string $storage;

    private UsbAgent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/usb-install-test-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->storage.'/app/private', 0755, true);
        $this->app->useStoragePath($this->storage);
        config(['mqtt.lobby_password' => 'lobby-secret-123', 'mqtt.password' => 'admin-secret-789']);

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

            public function deleteDevice(Device $device): void {}

            public function publish(string $topic, string $payload, bool $retain = false): void
            {
                $this->calls[] = ['publish', $topic, $payload, $retain];
            }
        });

        app(Settings::class)->save([
            'broker_host' => 'server-iot.local',
            'broker_port' => 1883,
            'new_device_wifi_ssid' => 'RS-AZRA',
            'new_device_wifi_password' => Settings::encryptWifiPassword('wifi-secret-456'),
        ]);
        $bytes = str_repeat("\xFF", 0x10000 + 4096);
        $bytes[0x1000] = "\xE9";
        $bytes[0x10000] = "\xE9";
        file_put_contents($this->storage.'/fw.bin', $bytes);
        app(FirmwareStore::class)->publish($this->storage.'/fw.bin', '2.4.1');

        $this->agent = UsbAgent::query()->create([
            'identifier' => 'agent-local', 'name' => 'Server ini', 'token_hash' => hash('sha256', 'tok'),
        ]);
        $this->ports(['state' => 'unknown', 'hello' => null, 'job' => null]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** The agent reports COM7. */
    private function ports(array $port): void
    {
        app(UsbAgents::class)->recordPorts($this->agent->identifier, json_encode(['ports' => [$port + ['port' => 'COM7', 'chip' => 'CP210x']]]));
        $this->agent->refresh();
    }

    /** The agent finished the install: the board restarted and answered over USB. */
    private function flashDone(string $mac = self::MAC, string $code = '7c2d'): void
    {
        $this->ports(['state' => 'working', 'hello' => null, 'job' => ['kind' => 'install', 'step' => 'queued', 'progress' => 0, 'message' => 'Perintah diterima...', 'ok' => null, 'at' => time()]]);
        $this->ports(['state' => 'azra',
            'hello' => ['mac' => $mac, 'fw' => '2.4.1', 'adopted' => false, 'configured' => true, 'device_id' => '', 'code' => $code, 'wifi_ssid' => 'RS-AZRA'],
            'job' => ['kind' => 'install', 'step' => 'done', 'progress' => 100, 'message' => 'Selesai. Kode adopsi '.$code, 'ok' => true, 'at' => time()]]);
    }

    private function hello(string $claim = self::CLAIM, string $mac = self::MAC, array $probes = [['rom' => self::ROM_A, 't' => 24.5], ['rom' => self::ROM_B, 't' => 18.25]], array $dht = []): void
    {
        app(DeviceAdoption::class)->recordHello($claim, json_encode([
            'mac' => $mac, 'fw' => '2.4.1', 'code' => substr($claim, -4), 'cfg' => 0,
            'probes' => $probes, 'dht' => $dht, 'dht_scan' => [25, 26, 27],
        ]));
    }

    private function click(string $name = 'Ruang Server Lt 2', string $location = 'Gedung A Lt 2'): void
    {
        $this->actingAs($this->admin())->post(route('usb.install-register', $this->agent), ['port' => 'COM7', 'name' => $name, 'location' => $location])
            ->assertSessionHas('status');
    }

    private function intent(): UsbInstallIntent
    {
        return UsbInstallIntent::query()->sole();
    }

    public function test_click_sends_the_install_and_remembers_the_name(): void
    {
        $this->click();

        $command = collect($this->calls)->first(fn ($c) => $c[0] === 'publish' && str_ends_with($c[1], '/cmd'));
        $this->assertSame('install', json_decode($command[2], true)['cmd']);
        $this->assertSame(['flashing', 'Ruang Server Lt 2', 'COM7'], [$this->intent()->status, $this->intent()->name, $this->intent()->port]);
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('Pasang &amp; daftarkan: <span class="text-zinc-900">Ruang Server Lt 2</span>', false)
            ->assertSee('Menulis firmware')->assertSee('Tersambung Wi-Fi')->assertSee('Mendeteksi sensor');
    }

    public function test_name_is_required_like_the_pendaftaran_form(): void
    {
        $this->actingAs($this->admin())->post(route('usb.install-register', $this->agent), ['port' => 'COM7', 'name' => ''])
            ->assertSessionHas('error');
        $this->actingAs($this->admin())->post(route('usb.install-register', $this->agent), ['port' => 'COM7', 'name' => str_repeat('x', 151)])
            ->assertSessionHas('error');

        $this->assertSame(0, UsbInstallIntent::query()->count());
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => str_ends_with($c[1] ?? '', '/cmd')));
    }

    public function test_location_is_required_and_kept_on_the_click(): void
    {
        $this->actingAs($this->admin())->post(route('usb.install-register', $this->agent), ['port' => 'COM7', 'name' => 'Gudang', 'location' => ''])
            ->assertSessionHas('error', 'lokasi wajib diisi.');
        $this->actingAs($this->admin())->post(route('usb.install-register', $this->agent), ['port' => 'COM7', 'name' => 'Gudang', 'location' => str_repeat('x', 151)])
            ->assertSessionHas('error');
        $this->assertSame(0, UsbInstallIntent::query()->count());
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => str_ends_with($c[1] ?? '', '/cmd')));

        $this->click('Gudang obat', 'Gedung C Lt 3');
        $this->assertSame('Gedung C Lt 3', $this->intent()->location);
        $this->flashDone();
        $this->hello();
        app(UsbInstalls::class)->advance();

        $device = Device::query()->sole();
        $this->assertSame(['Gudang obat', 'Gedung C Lt 3'], [$device->name, $device->location]);
    }

    public function test_usb_page_asks_name_and_location_in_a_panel(): void
    {
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('data-install-toggle=', false)
            ->assertSee('name="location"', false)
            ->assertSee('Mulai pasang')->assertSee('Batal');
    }

    public function test_click_from_before_location_was_asked_is_not_registered_without_one(): void
    {
        $this->click();
        $this->intent()->forceFill(['location' => null])->save();
        $this->flashDone();
        $this->hello();
        app(UsbInstalls::class)->advance();

        $intent = $this->intent();
        $this->assertSame(['failed', 'register'], [$intent->status, $intent->failed_step]);
        $this->assertStringContainsString('lokasi wajib diisi', $intent->message);
        $this->assertSame(0, Device::query()->count());
        // The board waits in the lobby for Daftarkan by hand.
        $this->assertSame(1, PendingDevice::query()->count());
    }

    public function test_matching_board_is_registered_with_its_detected_sensors_and_name(): void
    {
        $this->click();
        $this->flashDone();
        $installs = app(UsbInstalls::class);
        $installs->advance();
        $this->assertSame(['waiting', self::MAC, '7C2D'], [$this->intent()->status, $this->intent()->mac_address, $this->intent()->code]);

        $this->hello();
        $installs->advance();

        $intent = $this->intent();
        // Registered, then on probation until a sensor sends a valid value.
        $this->assertSame('checking', $intent->status);
        $device = Device::query()->with('channels')->sole();
        $this->assertTrue($device->onProbation());
        $this->assertSame($device->id, $intent->device_id);
        $this->assertSame('Ruang Server Lt 2', $device->name);
        $this->assertMatchesRegularExpression('/\Adev-[0-9a-f]{4,}\z/', $device->identifier);
        $this->assertSame(self::MAC, $device->mac_address);
        $this->assertSame(['Suhu 1', 'Suhu 2'], $device->channels->pluck('label')->all());
        $this->assertSame([self::ROM_A, self::ROM_B], $device->channels->map(fn ($c) => $c->settings['rom'])->all());
        // Alarm limits come from the sensor type, as on the form.
        $type = \App\Models\SensorType::defaultTemperature();
        $this->assertEquals($type->rule_max, $device->channels->first()->rule_max);
        $this->assertContains(['syncDevice', $device->identifier], $this->calls->getArrayCopy());
        $this->assertTrue(collect($this->calls)->contains(fn ($c) => $c[0] === 'publish' && $c[1] === config('mqtt.lobby_prefix').'/reply/'.self::CLAIM && $c[3] === true));
        $this->assertSame(0, PendingDevice::query()->count());

        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('Lihat perangkat')->assertSee(route('devices.edit', $device))->assertSee('2× DS18B20');
    }

    public function test_running_click_hides_daftarkan_and_brings_it_back_when_it_fails(): void
    {
        $this->click();
        $this->flashDone();
        $installs = app(UsbInstalls::class);
        $installs->advance();
        // The board is in the lobby, no sensor report yet: the website will register it by itself.
        $this->hello(probes: []);
        $installs->advance();
        $this->assertSame('detecting', $this->intent()->status);
        $pending = PendingDevice::query()->sole();
        $form = route('devices.register.create', $pending);

        foreach (['usb.index', 'devices.index'] as $page) {
            $this->actingAs($this->admin())->get(route($page))->assertOk()
                ->assertSee('Sedang didaftarkan otomatis')->assertDontSee($form);
        }
        $this->actingAs($this->admin())->get(route('usb.index'), ['X-Live-Refresh' => '1'])->assertDontSee('Kirim setting saja')
            ->assertDontSee('>Pasang</button>', false);

        // No sensor within the wait: the click fails and manual registration is offered again.
        $this->travel(UsbInstalls::SETTLE_SECONDS + 1)->seconds();
        $this->hello(probes: []);
        $installs->advance();
        $this->assertSame('failed', $this->intent()->status);
        foreach (['usb.index', 'devices.index'] as $page) {
            $this->actingAs($this->admin())->get(route($page))->assertOk()
                ->assertDontSee('Sedang didaftarkan otomatis')->assertSee($form);
        }
    }

    public function test_dht_board_gets_temperature_and_humidity_rows(): void
    {
        $this->click('Gudang obat');
        $this->flashDone();
        $this->hello(probes: [], dht: [['pin' => 25, 'model' => 'AM2301/DHT22', 't' => 26.1, 'h' => 61.4]]);
        app(UsbInstalls::class)->advance();

        $device = Device::query()->with('channels')->sole();
        $this->assertSame(['Suhu 1', 'Kelembapan 1'], $device->channels->pluck('label')->all());
        $this->assertSame(['dht', 'dht'], $device->channels->pluck('type')->all());
    }

    public function test_lobby_entry_that_does_not_match_is_never_registered(): void
    {
        $this->click();
        $this->flashDone();
        // Another board, and an older life of this one (first seen before the click).
        PendingDevice::query()->create([
            'claim' => str_repeat('c', 28).'7c2d', 'mac_address' => self::MAC, 'code' => '7C2D', 'hardware' => ['probes' => []],
            'first_seen_at' => now()->subMinutes(5), 'last_seen_at' => now(),
        ]);
        $this->hello(claim: str_repeat('d', 32), mac: 'AA:BB:CC:DD:EE:99');
        // Same MAC but another lobby code than the board told the agent.
        $this->hello(claim: str_repeat('e', 28).'1111', mac: 'AA:BB:CC:DD:EE:98');
        app(UsbInstalls::class)->advance();

        $this->assertSame('waiting', $this->intent()->status);
        $this->assertSame(0, Device::query()->count());
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => $c[0] === 'syncDevice'));
    }

    public function test_same_mac_with_another_code_is_not_registered(): void
    {
        $this->click();
        $this->flashDone(code: '7c2d');
        $this->hello(claim: str_repeat('f', 28).'9999');
        app(UsbInstalls::class)->advance();

        $this->assertSame('waiting', $this->intent()->status);
        $this->assertSame(0, Device::query()->count());
    }

    public function test_board_without_sensors_is_not_registered_and_the_register_step_turns_red(): void
    {
        $this->click();
        $this->flashDone();
        $this->hello(probes: []);
        $installs = app(UsbInstalls::class);
        $installs->advance();
        $this->assertSame('detecting', $this->intent()->status);
        $this->assertSame(0, Device::query()->count());

        $this->travel(UsbInstalls::SETTLE_SECONDS + 1)->seconds();
        $this->hello(probes: []);
        $installs->advance();

        $intent = $this->intent();
        $this->assertSame(['failed', 'register'], [$intent->status, $intent->failed_step]);
        $this->assertStringContainsString(\App\Support\DeviceSetup::NO_SENSOR_MESSAGE, $intent->message);
        $this->assertSame(0, Device::query()->count());
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => $c[0] === 'syncDevice'));
        // The board stays in the lobby for a manual Daftarkan with analog/digital sensors.
        $this->assertSame(1, PendingDevice::query()->count());
        $steps = collect($installs->steps($intent))->keyBy('key');
        $this->assertSame('failed', $steps['register']['state']);
        $this->assertSame('done', $steps['detect']['state']);
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('Tidak ada sensor. Tambahkan minimal satu sensor atau cek kabel/pin.');
    }

    public function test_probation_ends_the_click_registered_or_cancelled(): void
    {
        $this->click();
        $this->flashDone();
        $this->hello();
        $installs = app(UsbInstalls::class);
        $installs->advance();
        $device = Device::query()->with('channels')->sole();
        $steps = collect($installs->steps($this->intent()))->keyBy('key');
        $this->assertSame('active', $steps['register']['state']);
        $this->assertStringContainsString('menunggu sensor terbaca stabil', $steps['register']['note']);

        // Online, but no sensor gives a value for the whole window: cancelled.
        $ingest = app(\App\Services\DeviceIngest::class);
        $read = fn (?float $v) => $ingest->recordReading($device->fresh('channels'), ['r' => $device->channels->map(fn ($c) => ['k' => $c->key, 'v' => $v])->all()]);
        $ingest->recordConnection($device->fresh('channels'), true);
        $read(null);
        app(\App\Services\RegistrationProbation::class)->check();
        $this->travel(\App\Services\RegistrationProbation::seconds())->seconds();
        $read(null);
        app(\App\Services\RegistrationProbation::class)->check();
        $installs->advance();

        $intent = $this->intent();
        $this->assertSame(['failed', 'register'], [$intent->status, $intent->failed_step]);
        $this->assertStringContainsString('Pendaftaran dibatalkan: Tidak ada sensor terbaca, cek kabel/pin', $intent->message);
        $this->assertSame(0, Device::query()->count());
        $this->assertSame('failed', collect($installs->steps($intent))->keyBy('key')['register']['state']);
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('Pendaftaran dibatalkan: Tidak ada sensor terbaca, cek kabel/pin');
    }

    public function test_a_steady_sensor_finishes_the_click(): void
    {
        $this->click();
        $this->flashDone();
        $this->hello();
        $installs = app(UsbInstalls::class);
        $installs->advance();
        $device = Device::query()->with('channels')->sole();

        $read = fn () => app(\App\Services\DeviceIngest::class)->recordReading($device->fresh('channels'), ['r' => [['k' => $device->channels->first()->key, 'v' => 24.5]]]);
        $read();
        $installs->advance();
        $this->assertSame('checking', $this->intent()->status);  // one value is not steady yet

        $this->travel(\App\Services\RegistrationProbation::STEADY_SECONDS)->seconds();
        $read();
        $installs->advance();

        $this->assertSame('registered', $this->intent()->status);
        $this->assertSame('done', collect($installs->steps($this->intent()))->keyBy('key')['register']['state']);
    }

    public function test_intent_expires_and_a_later_matching_board_is_not_registered(): void
    {
        $this->click();
        $this->flashDone();
        $installs = app(UsbInstalls::class);
        $installs->advance();

        $this->travel(UsbInstalls::EXPIRE_MINUTES + 1)->minutes();
        $installs->advance();
        $this->assertContains($this->intent()->status, ['failed', 'expired']);

        $this->hello();
        $installs->advance();
        $this->assertSame(0, Device::query()->count());
        $this->assertSame(1, PendingDevice::query()->count());
    }

    public function test_board_that_never_shows_up_fails_on_wifi_with_the_ssid(): void
    {
        $this->click();
        $this->flashDone();
        $installs = app(UsbInstalls::class);
        $installs->advance();
        $this->travel(UsbInstalls::LOBBY_SECONDS + 1)->seconds();
        $installs->advance();

        $intent = $this->intent();
        $this->assertSame(['failed', 'wifi'], [$intent->status, $intent->failed_step]);
        $this->assertStringContainsString('"RS-AZRA"', $intent->message);
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('papan tidak bisa masuk Wi-Fi')->assertSee('jaringan yang sama');
    }

    public function test_flash_error_from_the_agent_is_shown_on_the_first_step(): void
    {
        $this->click();
        $this->ports(['state' => 'probing', 'hello' => null,
            'job' => ['kind' => 'install', 'step' => 'error', 'progress' => 0, 'message' => 'Failed to connect to ESP32: No serial data received.', 'ok' => false, 'at' => time()]]);
        app(UsbInstalls::class)->advance();

        $intent = $this->intent();
        $this->assertSame(['failed', 'flash'], [$intent->status, $intent->failed_step]);
        $this->assertStringContainsString('No serial data received', $intent->message);
        $steps = app(UsbInstalls::class)->steps($intent);
        $this->assertSame('failed', $steps[0]['state']);
    }

    public function test_agent_that_never_answers_fails_the_click(): void
    {
        $this->click();
        $this->travel(UsbAgents::ACK_SECONDS + 1)->seconds();
        app(UsbInstalls::class)->advance();

        $this->assertSame(['failed', 'flash'], [$this->intent()->status, $this->intent()->failed_step]);
    }

    public function test_plain_pasang_on_the_same_port_cancels_the_click(): void
    {
        $this->click();
        $this->actingAs($this->admin())->post(route('usb.install', $this->agent), ['port' => 'COM7', 'kind' => 'install'])->assertSessionHas('status');

        $this->assertSame(0, UsbInstallIntent::query()->count());
    }

    public function test_ignored_lobby_entry_is_not_registered(): void
    {
        $this->click();
        $this->flashDone();
        $this->hello(probes: []);
        $installs = app(UsbInstalls::class);
        $installs->advance();
        PendingDevice::query()->update(['ignored' => true]);
        $this->travel(UsbInstalls::SETTLE_SECONDS + 1)->seconds();
        $installs->advance();

        $this->assertSame('failed', $this->intent()->status);
        $this->assertSame(0, Device::query()->count());
    }

    // Live test 2026-12-10: mqtt:listen had been running since before the
    // feature, so the click never moved; Ryan registered the board by hand.
    public function test_old_listener_process_is_named_instead_of_waiting_forever(): void
    {
        \Illuminate\Support\Facades\Cache::forever('mqtt-listener.alive-at', now()->getTimestamp());   // beats, but reports no code version
        $this->click();
        $this->flashDone();

        $this->assertTrue(\App\Services\ListenerHealth::isOutdated());
        $steps = app(UsbInstalls::class)->steps($this->intent());
        $this->assertSame('failed', $steps[0]['state']);
        $this->assertStringContainsString('kode lama', $steps[0]['note']);
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('Server penerima data perlu di-restart');
    }

    public function test_current_listener_is_not_reported_as_old(): void
    {
        \App\Services\ListenerHealth::beat();

        $this->assertFalse(\App\Services\ListenerHealth::isOutdated());
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()->assertDontSee('perlu di-restart');
    }

    public function test_board_registered_by_hand_before_the_listener_caught_up_finishes_the_click(): void
    {
        $this->click();
        $this->flashDone();
        $this->hello();
        // "Daftarkan" by hand, while the click was still waiting.
        app(DeviceAdoption::class)->adoptNew(PendingDevice::query()->sole(), [
            'name' => 'Manual', 'location' => 'Ruang uji', 'interval_seconds' => 2, 'confirm_seconds' => 5, 'clear_seconds' => 5, 'online_timeout_seconds' => 120,
            'onewire_pin' => 4, 'channels' => [],
        ]);

        app(UsbInstalls::class)->advance();

        $intent = $this->intent();
        // On probation like any new registration.
        $this->assertSame(['checking', 'Sudah didaftarkan manual.'], [$intent->status, $intent->message]);
        $this->assertSame(1, Device::query()->count());
    }

    public function test_two_ports_install_and_register_at_the_same_time_each_board_under_its_own_name(): void
    {
        $board = fn (string $port, ?array $hello, ?array $job, string $state) => ['port' => $port, 'chip' => 'CP210x', 'state' => $state, 'hello' => $hello, 'job' => $job];
        $both = fn (array $a, array $b) => app(UsbAgents::class)->recordPorts($this->agent->identifier, json_encode(['ports' => [$a, $b]]));
        $both($board('COM7', null, null, 'unknown'), $board('COM8', null, null, 'unknown'));
        $this->agent->refresh();

        $admin = $this->admin();
        $this->actingAs($admin)->post(route('usb.install-register', $this->agent), ['port' => 'COM7', 'name' => 'AC Lantai 1', 'location' => 'Gedung A Lt 1'])->assertSessionHas('status');
        $this->actingAs($admin)->post(route('usb.install-register', $this->agent), ['port' => 'COM8', 'name' => 'AC Lantai 2', 'location' => 'Gedung A Lt 2'])->assertSessionHas('status');
        // The second click does not replace the first: one open click per port.
        $this->assertSame(['COM7', 'COM8'], UsbInstallIntent::query()->open()->orderBy('port')->pluck('port')->all());
        $this->assertSame(2, collect($this->calls)->filter(fn ($c) => $c[0] === 'publish' && str_ends_with($c[1], '/cmd'))->count());

        // Both flashes finish; each board answers on its own port.
        $done = fn (string $mac, string $code) => ['mac' => $mac, 'fw' => '2.4.1', 'adopted' => false, 'configured' => true, 'device_id' => '', 'code' => $code, 'wifi_ssid' => 'RS-AZRA'];
        $job = ['kind' => 'install', 'step' => 'done', 'progress' => 100, 'message' => 'Selesai', 'ok' => true, 'at' => time()];
        $both($board('COM7', null, ['step' => 'queued', 'ok' => null] + $job, 'working'), $board('COM8', null, ['step' => 'queued', 'ok' => null] + $job, 'working'));
        $both($board('COM7', $done('AA:BB:CC:00:00:07', '0007'), $job, 'azra'), $board('COM8', $done('AA:BB:CC:00:00:08', '0008'), $job, 'azra'));
        $installs = app(UsbInstalls::class);
        $installs->advance();

        // Lobby hellos arrive in the other order; each still goes to its own click by MAC + code.
        $this->hello('0123456789abcdef0123456789ab0008', 'AA:BB:CC:00:00:08', [['rom' => self::ROM_B, 't' => 18.25]]);
        $this->hello('0123456789abcdef0123456789ab0007', 'AA:BB:CC:00:00:07', [['rom' => self::ROM_A, 't' => 24.5]]);
        $installs->advance();

        $devices = Device::query()->with('channels')->orderBy('name')->get();
        $this->assertSame(['AC Lantai 1', 'AC Lantai 2'], $devices->pluck('name')->all());
        $this->assertSame(['Gedung A Lt 1', 'Gedung A Lt 2'], $devices->pluck('location')->all());
        $this->assertSame(['AA:BB:CC:00:00:07', 'AA:BB:CC:00:00:08'], $devices->pluck('mac_address')->all());
        $this->assertSame([self::ROM_A, self::ROM_B], $devices->map(fn ($d) => $d->channels->sole()->settings['rom'])->all());
        $this->assertSame(['checking', 'checking'], UsbInstallIntent::query()->orderBy('port')->pluck('status')->all());
        $this->assertSame($devices->pluck('id')->all(), UsbInstallIntent::query()->orderBy('port')->pluck('device_id')->all());
    }

    public function test_usb_page_gives_each_port_its_own_panel(): void
    {
        app(UsbAgents::class)->recordPorts($this->agent->identifier, json_encode(['ports' => [
            ['port' => 'COM7', 'chip' => 'CP210x', 'state' => 'unknown', 'hello' => null, 'job' => null],
            ['port' => 'COM8', 'chip' => 'CP210x', 'state' => 'unknown', 'hello' => null, 'job' => null],
        ]]));

        $html = $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()->getContent();
        foreach (['com7', 'com8'] as $slug) {
            $panel = 'install-panel-'.$this->agent->id.'-'.$slug;
            $this->assertStringContainsString('data-port-row="'.$panel.'"', $html);
            $this->assertStringContainsString('id="'.$panel.'"', $html);
            $this->assertStringContainsString('data-install-toggle="'.$panel.'"', $html);
            $this->assertStringContainsString('id="install-name-'.$this->agent->id.'-'.$slug.'"', $html);
        }
    }

    public function test_name_used_by_a_device_or_another_running_click_is_refused(): void
    {
        Device::query()->create([
            'identifier' => 'dev-aaaa', 'name' => 'esp1', 'location' => 'Ruang server', 'device_type' => 'sensors',
            'is_enabled' => true, 'api_token_hash' => hash('sha256', 'x'),
        ]);
        $this->actingAs($this->admin())->post(route('usb.install-register', $this->agent), ['port' => 'COM7', 'name' => '  ESP1 ', 'location' => 'Gedung A'])
            ->assertSessionHas('error', 'Nama perangkat "ESP1" sudah dipakai perangkat lain. Pakai nama lain.');
        $this->assertSame(0, UsbInstallIntent::query()->count());

        // Another port is already installing "AC Lantai 1".
        $board = fn (string $port) => ['port' => $port, 'chip' => 'CP210x', 'state' => 'unknown', 'hello' => null, 'job' => null];
        app(UsbAgents::class)->recordPorts($this->agent->identifier, json_encode(['ports' => [$board('COM7'), $board('COM8')]]));
        $this->agent->refresh();
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('usb.install-register', $this->agent), ['port' => 'COM7', 'name' => 'AC Lantai 1', 'location' => 'Gedung A'])
            ->assertSessionHas('status');
        $this->actingAs($admin)->post(route('usb.install-register', $this->agent), ['port' => 'COM8', 'name' => 'ac lantai 1', 'location' => 'Gedung A'])
            ->assertSessionHas('error', 'Nama perangkat "ac lantai 1" sudah dipakai perangkat lain. Pakai nama lain. (sedang dipasang di COM7)');
        // Clicking the same port again with the same name just replaces that click.
        $this->actingAs($admin)->post(route('usb.install-register', $this->agent), ['port' => 'COM7', 'name' => 'AC Lantai 1', 'location' => 'Gedung B'])
            ->assertSessionHas('status');
        $this->assertSame(['COM7'], UsbInstallIntent::query()->open()->pluck('port')->all());
        $this->assertSame('Gedung B', UsbInstallIntent::query()->open()->sole()->location);
    }

    public function test_name_taken_while_the_board_was_installing_fails_the_register_step(): void
    {
        $this->click('Ruang Server Lt 2');
        // Meanwhile someone registers another device under the same name by hand.
        Device::query()->create([
            'identifier' => 'dev-bbbb', 'name' => 'RUANG SERVER LT 2', 'location' => 'x', 'device_type' => 'sensors',
            'is_enabled' => true, 'api_token_hash' => hash('sha256', 'x'),
        ]);
        $this->flashDone();
        $this->hello();
        $this->travel(40)->seconds();
        app(UsbInstalls::class)->advance();

        $intent = $this->intent();
        $this->assertSame('register', $intent->failed_step);
        $this->assertStringContainsString('sudah dipakai perangkat lain', (string) $intent->message);
        $this->assertSame(1, Device::query()->count());
    }

    public function test_reinstall_through_the_agent_keeps_the_entry(): void
    {
        $this->click();
        $this->flashDone();
        $this->hello();
        app(UsbInstalls::class)->advance();
        $device = Device::query()->sole();
        app(DeviceAdoption::class)->confirmOnline($device);
        $device->forceFill(['probation_started_at' => null])->save();

        $this->travel(1)->minutes();
        $this->ports(['state' => 'azra', 'job' => null, 'hello' => ['mac' => self::MAC, 'fw' => '2.4.1', 'adopted' => true, 'configured' => true, 'device_id' => $device->identifier, 'code' => '7c2d']]);
        $this->actingAs($this->admin())->post(route('usb.install', $this->agent), ['port' => 'COM7', 'kind' => 'install', 'force' => '1'])->assertSessionHas('status');
        $this->travel(5)->seconds();
        $this->flashDone(code: 'aaaa');
        $this->hello(claim: str_repeat('a', 32), probes: []);
        app(UsbInstalls::class)->advance();
        $this->travel(UsbInstalls::SETTLE_SECONDS + 1)->seconds();
        app(UsbInstalls::class)->advance();

        // No sensor report in time is no reason to refuse: they are set up already.
        $this->assertSame('registered', $this->intent()->status);
        $this->assertSame([$device->id, 'Ruang Server Lt 2', str_repeat('a', 32)], [Device::query()->sole()->id, $device->fresh()->name, $device->fresh()->adoption_claim]);
    }
}
