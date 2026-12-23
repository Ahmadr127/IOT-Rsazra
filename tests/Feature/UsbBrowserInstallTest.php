<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\SensorType;
use App\Models\UsbAgent;
use App\Models\UsbInstallIntent;
use App\Models\User;
use App\Services\DeviceAdoption;
use App\Services\Mqtt\BrokerAccounts;
use App\Services\Mqtt\LobbyLogin;
use App\Services\Settings;
use App\Services\Usb\FirmwareStore;
use App\Services\Usb\UsbInstalls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// "Pasang via USB" from the admin's own browser (Web Serial): the page flashes
// the board, the server hands out what it needs and registers the board. These
// tests play the page. No broker, and storage is a temp folder.
class UsbBrowserInstallTest extends TestCase
{
    use RefreshDatabase;

    private const MAC = '70:4B:CA:17:BD:34';

    private const CLAIM = '0123456789abcdef0123456789ab7c2d';

    private string $storage;

    private string $firmware;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/usb-browser-test-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->storage.'/app/private', 0755, true);
        $this->app->useStoragePath($this->storage);
        config(['mqtt.lobby_password' => 'lobby-secret-123', 'mqtt.password' => 'admin-secret-789']);
        $this->app->instance(BrokerAccounts::class, new class extends BrokerAccounts
        {
            public function __construct() {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function syncDevice(Device $device, string $token): void {}

            public function deleteDevice(Device $device): void {}

            public function publish(string $topic, string $payload, bool $retain = false): void {}
        });

        app(Settings::class)->save([
            'broker_host' => '192.168.0.233',
            'broker_port' => 1883,
            'new_device_wifi_ssid' => 'RS-AZRA',
            'new_device_wifi_password' => Settings::encryptWifiPassword('wifi-secret-456'),
        ]);
        $this->firmware = str_repeat("\xFF", 0x10000 + 4096);
        $this->firmware[0x1000] = "\xE9";
        $this->firmware[0x10000] = "\xE9";
        file_put_contents($this->storage.'/fw.bin', $this->firmware);
        app(FirmwareStore::class)->publish($this->storage.'/fw.bin', '2.5.1');

        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /** What a board answers to "AZRA?". */
    private function board(array $changes = []): array
    {
        return $changes + [
            'mac' => self::MAC, 'fw' => '2.5.1', 'configured' => true, 'adopted' => false,
            'device_id' => '', 'code' => '7c2d', 'wifi_ssid' => 'RS-AZRA',
        ];
    }

    private function identify(?array $hello, array $more = []): TestResponse
    {
        return $this->postJson(route('usb.browser.identify'), ['hello' => $hello] + $more);
    }

    private function click(string $name = 'AC Ruang Server', ?array $hello = null, string $location = 'Lantai 2'): TestResponse
    {
        return $this->postJson(route('usb.browser.start'), ['mode' => 'register', 'name' => $name, 'location' => $location, 'hello' => $hello]);
    }

    /** The board reaches the broker and reports two temperature sensors. */
    private function lobby(string $mac = self::MAC, string $claim = self::CLAIM): void
    {
        app(DeviceAdoption::class)->recordHello($claim, json_encode([
            'mac' => $mac, 'fw' => '2.5.1', 'code' => substr($claim, -4), 'cfg' => 0,
            'probes' => [['rom' => '28B641DC0000009C', 't' => 24.5], ['rom' => '282980D8000000E8', 't' => 18.25]],
        ]));
    }

    private function device(string $name = 'AC Lama', array $more = []): Device
    {
        $device = Device::query()->create(['identifier' => 'dev-71e2', 'name' => $name, 'device_type' => 'sensors', 'is_enabled' => true]);
        $device->forceFill($more + ['mac_address' => self::MAC, 'adopted_at' => now()->subDay()])->save();

        return $device;
    }

    private function intent(): UsbInstallIntent
    {
        return UsbInstallIntent::query()->sole();
    }

    public function test_only_admins_flash_from_the_browser(): void
    {
        $this->get(route('usb.index'))->assertOk()
            ->assertSee('id="usb-browser"', false)->assertSee('Hubungkan ESP')
            ->assertDontSee('wifi-secret-456')->assertDontSee('lobby-secret-123');

        // An operator may use the page, but not receive the passwords.
        $this->click();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR]));
        $this->get(route('usb.index'))->assertOk()
            ->assertDontSee('id="usb-browser"', false)->assertSee('hanya untuk admin');
        $this->identify(null)->assertForbidden();
        $this->click()->assertForbidden();
        $this->getJson(route('usb.browser.firmware'))->assertForbidden();
        $this->getJson(route('usb.browser.show', $this->intent()))->assertForbidden();
        $this->postJson(route('usb.browser.flashed', $this->intent()), ['mac' => self::MAC])->assertForbidden();
        $this->postJson(route('usb.browser.failed', $this->intent()), ['message' => 'x'])->assertForbidden();
        $this->assertSame('flashing', $this->intent()->status);
    }

    public function test_page_receives_firmware_and_settings_that_no_cache_may_keep(): void
    {
        $start = $this->postJson(route('usb.browser.start'), ['mode' => 'install'])->assertOk()
            ->assertExactJson([
                'install' => null,
                'settings' => ['wifi_ssid' => 'RS-AZRA', 'wifi_pass' => 'wifi-secret-456', 'mqtt_host' => '192.168.0.233', 'mqtt_port' => 1883, 'lobby_pass' => 'lobby-secret-123'],
                'firmware' => ['version' => '2.5.1', 'sha256' => hash('sha256', $this->firmware), 'size' => strlen($this->firmware)],
            ]);
        $this->assertStringContainsString('no-store', $start->headers->get('Cache-Control'));

        $file = $this->get(route('usb.browser.firmware'))->assertOk();
        $this->assertSame($this->firmware, $file->streamedContent() ?: file_get_contents($file->baseResponse->getFile()->getPathname()));
        // Without registering, nothing is remembered.
        $this->assertSame(0, UsbInstallIntent::query()->count());
    }

    public function test_missing_settings_or_firmware_are_named(): void
    {
        File::deleteDirectory($this->storage.'/app/private/firmware');
        $this->postJson(route('usb.browser.start'), ['mode' => 'install'])->assertStatus(422)
            ->assertJsonPath('message', 'Belum ada firmware di server. Jalankan php artisan firmware:publish.');
        $this->getJson(route('usb.browser.firmware'))->assertNotFound();
        // Sending settings only needs no firmware.
        $this->postJson(route('usb.browser.start'), ['mode' => 'provision', 'hello' => $this->board()])->assertOk()->assertJsonPath('firmware', null);

        app(Settings::class)->save(['new_device_wifi_ssid' => '']);
        $this->postJson(route('usb.browser.start'), ['mode' => 'provision', 'hello' => $this->board()])->assertStatus(422)
            ->assertJsonPath('message', 'Isi dulu Wi-Fi untuk perangkat baru di Pengaturan sistem.');
    }

    public function test_flashed_board_is_registered_under_its_name(): void
    {
        $install = $this->click()->assertOk()->json('install');
        $this->assertSame(['flashing', 'AC Ruang Server', 'Lantai 2'], [$this->intent()->status, $this->intent()->name, $this->intent()->location]);

        // mqtt:listen runs meanwhile, and leaves the page the time to write.
        app(UsbInstalls::class)->advance();
        $this->assertSame('flashing', $this->intent()->status);

        $this->postJson($install['flashed'], ['mac' => strtolower(self::MAC), 'hello' => $this->board()])->assertOk()
            ->assertJsonPath('status', 'waiting')->assertJsonPath('open', true);
        $this->assertSame([self::MAC, '7C2D'], [$this->intent()->mac_address, $this->intent()->code]);
        $this->assertStringContainsString('RS-AZRA', $this->getJson($install['show'])->assertOk()->json('html'));

        // Another board in the lobby is left alone; this one is registered with its sensors.
        $this->lobby('AA:BB:CC:DD:EE:01', str_repeat('ab', 16));
        app(UsbInstalls::class)->advance();
        $this->assertSame(0, Device::query()->count());
        $this->lobby();
        app(UsbInstalls::class)->advance();

        $device = Device::query()->with('channels')->sole();
        $this->assertSame(['AC Ruang Server', 'Lantai 2', self::MAC], [$device->name, $device->location, $device->mac_address]);
        $this->assertCount(2, $device->channels);
        $this->assertSame(['AA:BB:CC:DD:EE:01'], PendingDevice::query()->pluck('mac_address')->all());
        $html = $this->getJson($install['show'])->assertOk()->assertJsonPath('status', 'checking')->assertJsonPath('open', true)->json('html');
        $this->assertStringContainsString(route('devices.show', $device), $html);
    }

    public function test_failure_on_the_page_frees_the_name(): void
    {
        $install = $this->click()->json('install');
        $this->postJson($install['failed'], ['message' => 'Kabel USB terlepas <b>.'])->assertOk()
            ->assertJsonPath('status', 'failed')->assertJsonPath('open', false);
        $this->assertSame(['failed', 'flash', 'Kabel USB terlepas <b>.'], [$this->intent()->status, $this->intent()->failed_step, $this->intent()->message]);
        $this->assertStringContainsString('Kabel USB terlepas &lt;b&gt;.', $this->getJson($install['show'])->json('html'));

        // Too late to be flashed after all.
        $this->postJson($install['flashed'], ['mac' => self::MAC])->assertOk()->assertJsonPath('status', 'failed');

        $again = $this->click()->assertOk()->json('install');
        $this->postJson($again['flashed'], ['mac' => self::MAC, 'hello' => $this->board()])->assertJsonPath('status', 'waiting');
        // Once the board is written, the page has no say in it any more.
        $this->postJson($again['failed'], ['message' => 'Halaman ditutup'])->assertOk()->assertJsonPath('status', 'waiting');
    }

    public function test_page_that_never_reports_back_times_out(): void
    {
        $install = $this->click()->json('install');
        $this->travel(UsbInstalls::FLASH_SECONDS + 1)->seconds();
        app(UsbInstalls::class)->advance();

        $this->getJson($install['show'])->assertOk()->assertJsonPath('status', 'failed');
        $this->assertStringContainsString('Browser tidak memberi kabar', $this->intent()->message);
    }

    public function test_name_must_be_given_and_free(): void
    {
        $this->click('')->assertStatus(422)->assertJsonValidationErrors(['name' => 'nama perangkat wajib diisi.']);
        $this->click(location: '')->assertStatus(422)->assertJsonValidationErrors(['location' => 'lokasi wajib diisi.']);
        $this->device('AC Lama', ['mac_address' => null]);
        $this->click(' ac lama ')->assertStatus(422)->assertJsonPath('message', 'Nama perangkat "ac lama" sudah dipakai perangkat lain. Pakai nama lain.');
        $this->assertSame(0, UsbInstallIntent::query()->count());

        // Closed halfway and tried again by the same admin: the new click counts.
        $this->click()->assertOk();
        $this->click()->assertOk();
        $this->assertSame(1, UsbInstallIntent::query()->count());
        // Somebody else has to pick another name meanwhile.
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->click()->assertStatus(422)
            ->assertJsonPath('message', 'Nama perangkat "AC Ruang Server" sudah dipakai perangkat lain. Pakai nama lain. (sedang dipasang dari browser)');
    }

    /** The board was flashed, and the page read `problem` in its log. */
    private function diagnose(array $install, string $problem, array $more = []): TestResponse
    {
        return $this->postJson(route('usb.browser.diagnosis'), ['install' => $install['id'], 'problem' => $problem] + $more);
    }

    private function step(array $install): array
    {
        $steps = collect(app(UsbInstalls::class)->steps(UsbInstallIntent::query()->findOrFail($install['id'])))->keyBy('key');

        return [$steps['wifi']['state'], $steps['server']['state'], $steps['wifi']['note'] ?? $steps['server']['note']];
    }

    public function test_failure_names_what_the_board_said_in_its_log(): void
    {
        $cases = [
            ['wifi', ['reason' => 'NO_SSID_AVAILABLE'], 'wifi', 'tidak menemukan Wi-Fi "RS-AZRA"'],
            ['wifi', ['reason' => 'DISCONNECTED'], 'wifi', 'kemungkinan kata sandinya salah'],
            ['joined', [], 'server', 'tidak bisa menjangkau server 192.168.0.233:1883'],
            ['server', ['server' => '10.0.0.9:1883'], 'server', 'tidak bisa menjangkau server 10.0.0.9:1883'],
            ['login', [], 'server', 'server menolak login papan'],
            ['online', [], 'server', 'mqtt:listen'],
        ];
        foreach ($cases as $i => [$problem, $more, $step, $text]) {
            $install = $this->click("Papan {$i}")->json('install');
            $this->postJson($install['flashed'], ['mac' => self::MAC, 'hello' => $this->board()]);
            $this->diagnose($install, $problem, $more)->assertOk();
            [$wifi, $server] = $this->step($install);
            $this->assertSame($step === 'wifi' ? ['active', 'pending'] : ['done', 'active'], [$wifi, $server], $problem);

            $this->travel(UsbInstalls::LOBBY_SECONDS + 1)->seconds();
            app(UsbInstalls::class)->advance();
            [$wifi, $server, $note] = $this->step($install);
            $this->assertSame($step === 'wifi' ? ['failed', 'pending'] : ['done', 'failed'], [$wifi, $server], $problem);
            $this->assertStringContainsString($text, $note);
        }
    }

    public function test_without_a_log_the_failure_stays_open_about_the_cause(): void
    {
        $install = $this->click()->json('install');
        $this->postJson($install['flashed'], ['mac' => self::MAC, 'hello' => $this->board()]);
        $this->travel(UsbInstalls::LOBBY_SECONDS + 1)->seconds();
        app(UsbInstalls::class)->advance();
        $this->assertSame('wifi', $this->intent()->failed_step);
        $this->assertStringContainsString('atau tidak menjangkau server', $this->intent()->message);
    }

    public function test_board_that_gets_there_after_all_is_registered(): void
    {
        $install = $this->click()->json('install');
        $this->postJson($install['flashed'], ['mac' => self::MAC, 'hello' => $this->board()]);
        $this->diagnose($install, 'login')->assertOk();
        $this->lobby();
        app(UsbInstalls::class)->advance();
        $this->assertSame('AC Ruang Server', Device::query()->sole()->name);
    }

    public function test_diagnosis_without_an_install_is_only_answered(): void
    {
        $this->postJson(route('usb.browser.diagnosis'), ['problem' => 'wifi', 'reason' => 'NO_SSID_AVAILABLE', 'ssid' => 'Wifi lama'])->assertOk()
            ->assertJsonPath('message', fn (string $text) => str_contains($text, '"Wifi lama"'));
        $this->postJson(route('usb.browser.diagnosis'), ['problem' => 'lainnya'])->assertStatus(422);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_OPERATOR]));
        $this->postJson(route('usb.browser.diagnosis'), ['problem' => 'wifi'])->assertForbidden();
    }

    public function test_refused_lobby_login_is_repaired_before_and_after_flashing(): void
    {
        $lobby = new class extends LobbyLogin
        {
            public int $checks = 0;

            public function __construct() {}

            public function ensure(): string
            {
                $this->checks++;

                return self::REPAIRED;
            }
        };
        $this->app->instance(LobbyLogin::class, $lobby);
        $install = $this->click()->assertOk()->json('install');
        $this->assertSame(1, $lobby->checks);
        $this->diagnose($install, 'server');
        $this->assertSame(1, $lobby->checks);
        $this->diagnose($install, 'login')->assertJsonPath('message', fn (string $text) => str_contains($text, 'sudah diperbaiki otomatis'));
        $this->assertSame(2, $lobby->checks);
    }

    public function test_two_boards_are_installed_at_the_same_time(): void
    {
        $one = $this->click('Papan satu')->json('install');
        $two = $this->click('Papan dua')->json('install');
        $this->postJson($one['flashed'], ['mac' => self::MAC, 'hello' => $this->board()]);
        $this->postJson($two['flashed'], ['mac' => 'AA:BB:CC:DD:EE:02', 'hello' => $this->board(['mac' => 'AA:BB:CC:DD:EE:02', 'code' => 'cdcd'])]);
        $this->lobby('AA:BB:CC:DD:EE:02', str_repeat('cd', 16));
        $this->lobby();
        app(UsbInstalls::class)->advance();

        $this->assertSame([self::MAC => 'Papan satu', 'AA:BB:CC:DD:EE:02' => 'Papan dua'],
            Device::query()->orderBy('id')->pluck('name', 'mac_address')->all());
    }

    public function test_board_flashed_again_replaces_its_older_click(): void
    {
        $first = $this->click('Nama lama')->json('install');
        $this->postJson($first['flashed'], ['mac' => self::MAC, 'hello' => $this->board()]);
        // The board did not answer over USB this time, so only its chip tells it is the same one.
        $second = $this->click('Nama baru')->json('install');
        $this->postJson($second['flashed'], ['mac' => self::MAC, 'hello' => $this->board(['code' => 'aaaa'])])->assertJsonPath('status', 'waiting');

        $this->assertSame('Nama baru', $this->intent()->name);
        $this->getJson($first['show'])->assertNotFound();
    }

    public function test_registered_board_is_only_overwritten_when_confirmed(): void
    {
        $device = $this->device();
        $hello = $this->board(['adopted' => true, 'device_id' => 'dev-71e2']);
        $this->identify($hello)->assertOk()->assertJsonPath('kind', 'adopted')
            ->assertJsonPath('device', ['name' => 'AC Lama', 'url' => route('devices.show', $device)]);

        $this->click('Nama baru', $hello)->assertStatus(422);
        $this->postJson(route('usb.browser.start'), ['mode' => 'install', 'hello' => $hello])->assertStatus(422)
            ->assertJsonPath('message', 'Papan ini sudah terdaftar sebagai AC Lama. Pakai Pasang ulang bila memang ingin menggantinya.');
        $this->postJson(route('usb.browser.start'), ['mode' => 'install', 'force' => true, 'hello' => $hello])->assertOk();
        // New Wi-Fi settings keep its login, so they need no question.
        $this->postJson(route('usb.browser.start'), ['mode' => 'provision', 'hello' => $hello])->assertOk();

        // It does not answer over USB: the MAC in its chip still gives it away.
        $this->identify(null, ['mac' => strtolower(self::MAC)])->assertOk()->assertJsonPath('kind', 'adopted')->assertJsonPath('device.name', 'AC Lama');
        $this->identify(null, ['mac' => 'AA:BB:CC:DD:EE:01'])->assertOk()->assertJsonPath('kind', 'unknown');
    }

    /** The device that has the board, with a sensor, a limit and SIMS set up. */
    private function deviceWithHistory(array $more = []): Device
    {
        $device = $this->device('AC Lama', $more + ['location' => 'Lantai 2', 'sims_enabled' => true, 'sims_username' => 'esp1', 'api_token_hash' => 'old']);
        $device->channels()->create(['key' => 's1', 'label' => 'Suhu 1', 'type' => 'ds18b20', 'sensor_type_id' => SensorType::defaultTemperature()->id,
            'unit' => '°C', 'position' => 0, 'rule_max' => 26, 'settings' => ['rom' => '28B641DC0000009C', 'decimals' => 1]]);
        $device->events()->create(['event_type' => 'ALARM', 'state' => 'ALARM', 'received_at' => now()->subHour()]);

        return $device;
    }

    private function assertBackOnItsEntry(Device $device): void
    {
        $this->assertSame([$device->id], Device::query()->pluck('id')->all());
        $fresh = $device->fresh('channels');
        $this->assertSame(['dev-71e2', 'AC Lama', 'Lantai 2', self::MAC, self::CLAIM], [$fresh->identifier, $fresh->name, $fresh->location, $fresh->mac_address, $fresh->adoption_claim]);
        $this->assertNotSame('old', $fresh->api_token_hash);
        $this->assertSame([true, 'esp1'], [$fresh->sims_enabled, $fresh->sims_username]);
        $this->assertEquals([26.0], $fresh->channels->pluck('rule_max')->all());
        $this->assertSame(1, $fresh->events()->count());
        $this->assertSame(0, PendingDevice::query()->count());
    }

    public function test_reinstalling_a_registered_board_puts_it_back_on_its_own_entry(): void
    {
        $device = $this->deviceWithHistory();
        $hello = $this->board(['adopted' => true, 'device_id' => 'dev-71e2']);
        $this->identify($hello)->assertJsonPath('kind', 'adopted')->assertJsonPath('known', true);

        $install = $this->postJson(route('usb.browser.start'), ['mode' => 'reinstall', 'force' => true, 'hello' => $hello])->assertOk()->json('install');
        $this->postJson($install['flashed'], ['mac' => self::MAC, 'hello' => $this->board()])->assertJsonPath('status', 'waiting');
        $this->lobby();
        app(UsbInstalls::class)->advance();

        $this->assertBackOnItsEntry($device);
        $this->assertSame('registered', $this->intent()->status);
        $this->assertStringContainsString('disambungkan kembali ke "AC Lama"', $this->intent()->message);
        // The board reports a second probe the entry does not have.
        $this->assertStringContainsString('Sensor di papan berbeda', $this->intent()->message);
    }

    public function test_silent_board_is_reinstalled_by_the_mac_in_its_chip(): void
    {
        $device = $this->deviceWithHistory();
        $start = fn (array $data) => $this->postJson(route('usb.browser.start'), ['mode' => 'reinstall', 'force' => true] + $data);
        $start(['mac' => 'AA:BB:CC:DD:EE:01'])->assertStatus(422);
        $start([])->assertStatus(422);
        $install = $start(['mac' => strtolower(self::MAC)])->assertOk()->json('install');
        $this->postJson($install['flashed'], ['mac' => self::MAC, 'hello' => $this->board()]);
        $this->lobby();
        app(UsbInstalls::class)->advance();
        $this->assertBackOnItsEntry($device);
    }

    public function test_board_with_a_wiped_login_does_not_get_a_second_entry_under_another_name(): void
    {
        $device = $this->deviceWithHistory();
        // Flashed before without registering: it answers as a new board, but its MAC is known.
        $this->identify($this->board())->assertJsonPath('kind', 'lobby')->assertJsonPath('known', true)->assertJsonPath('device.name', 'AC Lama');
        // Clicked while the board did not answer, so its MAC only shows once it was flashed.
        $install = $this->click('AC Baru')->assertOk()->json('install');
        $this->postJson($install['flashed'], ['mac' => self::MAC, 'hello' => $this->board()]);
        $this->lobby();
        app(UsbInstalls::class)->advance();

        $this->assertBackOnItsEntry($device);
        $this->assertStringContainsString('Nama "AC Baru" tidak dipakai', $this->intent()->message);
    }

    public function test_reinstalled_board_that_never_logged_in_gets_its_login_without_waiting(): void
    {
        $device = $this->deviceWithHistory(['adoption_claim' => str_repeat('e', 32)]);
        $install = $this->postJson(route('usb.browser.start'), ['mode' => 'reinstall', 'force' => true, 'hello' => $this->board()])->assertOk()->json('install');
        $this->postJson($install['flashed'], ['mac' => self::MAC, 'hello' => $this->board()]);
        $this->lobby(); // answered with a fresh login at once, not listed
        $this->assertBackOnItsEntry($device);
        app(UsbInstalls::class)->advance();
        $this->assertSame('waiting', $this->intent()->status);

        $this->travel(5)->seconds();
        $device->fresh()->forceFill(['connection_status' => 'online', 'last_seen_at' => now()])->save();
        app(UsbInstalls::class)->advance();
        $this->assertSame('registered', $this->intent()->status);
    }

    public function test_replaced_board_does_not_take_the_entry_from_the_board_that_has_it_now(): void
    {
        $device = $this->deviceWithHistory(['mac_address' => 'AA:BB:CC:DD:EE:77']);
        $hello = $this->board(['adopted' => true, 'device_id' => 'dev-71e2']);
        $this->identify($hello)->assertJsonPath('kind', 'adopted')->assertJsonPath('known', false);
        $this->postJson(route('usb.browser.start'), ['mode' => 'reinstall', 'force' => true, 'hello' => $hello])->assertStatus(422);
        $this->assertSame('AA:BB:CC:DD:EE:77', $device->fresh()->mac_address);
    }

    public function test_page_is_told_what_the_board_is(): void
    {
        $this->identify(null)->assertOk()->assertExactJson(['kind' => 'unknown', 'device' => null, 'known' => false, 'register_url' => null, 'install' => null]);
        $this->identify($this->board(['configured' => false, 'wifi_ssid' => '']))->assertJsonPath('kind', 'unconfigured');
        $this->identify($this->board(['adopted' => true, 'device_id' => 'dev-gone']))->assertJsonPath('kind', 'orphaned');
        $this->identify($this->board(['mac' => '<script>']))->assertStatus(422);

        // In the lobby: once the server hears of it, it can be registered by hand.
        $this->identify($this->board())->assertJsonPath('kind', 'lobby')->assertJsonPath('register_url', null);
        $this->lobby();
        $this->identify($this->board())->assertJsonPath('register_url', route('devices.register.create', PendingDevice::query()->sole()));

        // Registered in another tab since the page read it, 5 minutes ago.
        PendingDevice::query()->delete();
        $this->device('Baru didaftarkan', ['adopted_at' => now()->subMinute()]);
        $this->identify($this->board(), ['hello_age' => 300])->assertJsonPath('kind', 'adopted')->assertJsonPath('device.name', 'Baru didaftarkan');
        // Read after that: the board was reset and really waits in the lobby.
        $this->identify($this->board(), ['hello_age' => 5])->assertJsonPath('kind', 'lobby');
    }

    public function test_reloaded_page_picks_up_the_running_install(): void
    {
        $install = $this->click()->json('install');
        $this->identify($this->board())->assertJsonPath('install', null); // still being written elsewhere
        $this->postJson($install['flashed'], ['mac' => self::MAC, 'hello' => $this->board()]);

        // No "Daftarkan" while the server is about to do that itself.
        $this->lobby();
        $this->identify($this->board())->assertJsonPath('install', $install)->assertJsonPath('register_url', null);
    }

    public function test_stand_in_for_browsers_is_no_agent_anyone_can_use(): void
    {
        $this->click();
        $browser = UsbAgent::browser();
        $this->assertSame(1, UsbAgent::query()->count());

        $this->get(route('usb.index'))->assertOk()->assertDontSee('agent-browser');
        $this->delete(url("/usb/agents/{$browser->id}"))->assertNotFound();
        $this->post(url("/usb/agents/{$browser->id}/token"))->assertNotFound();
        $this->assertSame(1, UsbAgent::query()->count());

        // A click made through an agent is not the page's to report on.
        $agent = UsbAgent::query()->create(['identifier' => 'agent-test01', 'name' => 'PC', 'token_hash' => hash('sha256', 't')]);
        $this->intent()->forceFill(['usb_agent_id' => $agent->id])->save();
        $this->postJson(route('usb.browser.flashed', $this->intent()), ['mac' => self::MAC])->assertNotFound();
    }
}
