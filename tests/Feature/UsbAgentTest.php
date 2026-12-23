<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\PendingDevice;
use App\Models\UsbAgent;
use App\Models\User;
use App\Services\Mqtt\BrokerAccounts;
use App\Services\Settings;
use App\Services\Usb\FirmwareStore;
use App\Services\Usb\LocalAgent;
use App\Services\Usb\UsbAgents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

// "Pasang via USB": agents, their port reports, and the install commands.
// The broker is replaced by a recorder and storage by a temp folder: tests
// never touch Mosquitto or the real firmware file.
class UsbAgentTest extends TestCase
{
    use RefreshDatabase;

    private const LOBBY = 'lobby-secret-123';

    private const WIFI = 'wifi-secret-456';

    private \ArrayObject $calls;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/usb-agent-test-'.bin2hex(random_bytes(4));
        File::makeDirectory($this->storage.'/app/private', 0755, true);
        $this->app->useStoragePath($this->storage);
        config(['mqtt.lobby_password' => self::LOBBY, 'mqtt.password' => 'admin-secret-789']);

        $this->calls = new \ArrayObject;
        $this->app->instance(BrokerAccounts::class, new class($this->calls) extends BrokerAccounts
        {
            public function __construct(private \ArrayObject $calls) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function ensureBackendRole(): void
            {
                $this->calls[] = ['ensureBackendRole'];
            }

            public function syncAgent(UsbAgent $agent, string $token): void
            {
                $this->calls[] = ['syncAgent', $agent->identifier, $token];
            }

            public function deleteAgent(UsbAgent $agent): void
            {
                $this->calls[] = ['deleteAgent', $agent->identifier];
            }

            public function publish(string $topic, string $payload, bool $retain = false): void
            {
                $this->calls[] = ['publish', $topic, $payload, $retain];
            }
        });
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

    private function configureSettings(): void
    {
        app(Settings::class)->save([
            'broker_host' => 'server-iot.local',
            'broker_port' => 1883,
            'new_device_wifi_ssid' => 'RS-AZRA',
            'new_device_wifi_password' => Settings::encryptWifiPassword(self::WIFI),
        ]);
    }

    private function fakeImage(string $extra = ''): string
    {
        $bytes = str_repeat("\xFF", 0x10000 + 4096);
        $bytes[0x1000] = "\xE9";
        $bytes[0x10000] = "\xE9";
        $path = $this->storage.'/fw.bin';
        file_put_contents($path, $bytes.$extra);

        return $path;
    }

    private function agentWithPorts(array $ports): UsbAgent
    {
        $agent = UsbAgent::query()->create([
            'identifier' => 'agent-test01', 'name' => 'PC server', 'token_hash' => hash('sha256', 'tok'),
        ]);
        app(UsbAgents::class)->recordPorts($agent->identifier, json_encode(['ports' => $ports, 'agent' => ['version' => '1.0.0', 'host' => 'LAPTOP']]));

        return $agent->fresh();
    }

    /** @return list<array> commands sent to the agent */
    private function commands(): array
    {
        return array_values(array_map(
            fn ($c) => json_decode($c[2], true) + ['_retain' => $c[3]],
            array_filter($this->calls->getArrayCopy(), fn ($c) => $c[0] === 'publish' && str_ends_with($c[1], '/cmd')),
        ));
    }

    public function test_admin_creates_agent_and_gets_config_with_token_once(): void
    {
        $response = $this->actingAs($this->admin())->post(route('usb.agents.store'), ['name' => 'PC ruang server']);

        $agent = UsbAgent::query()->sole();
        $this->assertSame(['ensureBackendRole'], $this->calls[0]);
        [$method, $identifier, $token] = $this->calls[1];
        $this->assertSame(['syncAgent', $agent->identifier], [$method, $identifier]);
        $this->assertTrue($agent->tokenMatches($token));
        $response->assertOk()->assertSee($token)->assertSee($agent->identifier)
            // Distinctive name: the agent takes it from Downloads by itself.
            ->assertSee('azra-usb-agent-pc-ruang-server.json')
            ->assertSee('tidak perlu dipindahkan');
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()->assertDontSee($token);
    }

    public function test_config_file_name_falls_back_to_identifier(): void
    {
        $agent = UsbAgent::query()->create(['name' => '!!!', 'identifier' => 'agent-abc123', 'token_hash' => str_repeat('0', 64)]);

        $this->assertSame('azra-usb-agent-agent-abc123.json', app(UsbAgents::class)->configFileName($agent));
    }

    public function test_remote_agent_config_uses_the_server_address_from_settings(): void
    {
        config(['mqtt.host' => '127.0.0.1', 'mqtt.port' => 1883, 'mqtt.public_host' => 'public.local']);
        $usb = app(UsbAgents::class);
        $agent = UsbAgent::query()->create(['name' => 'Laptop', 'identifier' => 'agent-abc123', 'token_hash' => str_repeat('0', 64)]);

        // Pengaturan sistem wins, even though the website talks to 127.0.0.1.
        app(Settings::class)->save(['broker_host' => '192.168.0.233', 'broker_port' => 1884]);
        $config = $usb->configFile($agent, 'tok', 'http://192.168.0.233:8099/');
        $this->assertSame('192.168.0.233', $config['broker_host']);
        $this->assertSame(1884, $config['broker_port']);
        $this->assertSame('http://192.168.0.233:8099', $config['website_url']);

        // Empty setting: MQTT_PUBLIC_HOST.
        app(Settings::class)->save(['broker_host' => '', 'broker_port' => 1883]);
        $this->assertSame('public.local', $usb->configFile($agent, 'tok', 'http://x')['broker_host']);

        // Both empty: the website's own broker address.
        config(['mqtt.public_host' => '']);
        $this->assertSame('127.0.0.1', $usb->configFile($agent, 'tok', 'http://x')['broker_host']);

        // The built-in local agent always uses the local broker.
        app(Settings::class)->save(['broker_host' => '192.168.0.233']);
        config(['mqtt.host' => 'localhost']);
        $this->assertSame('127.0.0.1', $usb->localConfigFile($agent, 'tok')['broker_host']);
    }

    public function test_ports_report_is_shown_and_lobby_board_links_to_adoption(): void
    {
        $agent = $this->agentWithPorts([
            ['port' => 'COM7', 'chip' => 'CP210x', 'state' => 'unknown', 'hello' => null, 'job' => null],
            ['port' => 'COM9', 'chip' => 'CH340', 'state' => 'azra', 'job' => null,
                'hello' => ['mac' => 'aa:bb:cc:dd:ee:01', 'fw' => '2.2.0', 'adopted' => false, 'configured' => true, 'device_id' => '', 'code' => 'ab12']],
        ]);
        $pending = PendingDevice::query()->create([
            'claim' => str_repeat('a', 28).'ab12', 'mac_address' => 'AA:BB:CC:DD:EE:01', 'code' => 'AB12',
            'hardware' => [], 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);

        $this->assertTrue($agent->online);
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('COM7')->assertSee('Kosong / firmware lain')
            ->assertSee('Menunggu pendaftaran')->assertSee('AB12')
            ->assertSee(route('devices.register.create', $pending));
    }

    public function test_installed_board_that_never_reaches_the_server_says_why(): void
    {
        $this->configureSettings();
        $hello = ['mac' => 'aa:bb:cc:dd:ee:01', 'fw' => '2.3.0', 'adopted' => false, 'configured' => true, 'device_id' => '', 'code' => '7cdb', 'wifi_ssid' => 'Ryann'];
        $this->agentWithPorts([['port' => 'COM12', 'chip' => 'CH340', 'state' => 'azra', 'hello' => $hello,
            'job' => ['kind' => 'install', 'step' => 'done', 'progress' => 100, 'message' => 'Selesai', 'ok' => true, 'at' => now()->subMinutes(5)->timestamp]]]);
        // An old lobby entry of the same board does not count as "on the server".
        $old = PendingDevice::query()->create([
            'claim' => str_repeat('b', 28).'0000', 'mac_address' => 'AA:BB:CC:DD:EE:01', 'code' => '0000',
            'hardware' => [], 'first_seen_at' => now()->subDay(), 'last_seen_at' => now()->subDay(),
        ]);

        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('papan tidak bisa menjangkau server')->assertSee('Ryann')->assertSee('server-iot.local')
            ->assertDontSee(route('devices.register.create', $old));
    }

    public function test_install_sends_firmware_and_settings_to_the_agent_not_retained(): void
    {
        $this->configureSettings();
        $meta = app(FirmwareStore::class)->publish($this->fakeImage(), '2.2.0');
        $agent = $this->agentWithPorts([['port' => 'COM7', 'state' => 'unknown']]);

        $this->actingAs($this->admin())->post(route('usb.install', $agent), ['port' => 'COM7', 'kind' => 'install', 'erase' => '1'])
            ->assertSessionHas('status');

        [$command] = $this->commands();
        $this->assertSame('install', $command['cmd']);
        $this->assertSame('COM7', $command['port']);
        $this->assertTrue($command['erase']);
        $this->assertFalse($command['force']);
        $this->assertFalse($command['_retain']);
        $this->assertSame($meta['sha256'], $command['firmware']['sha256']);
        $this->assertSame([
            'wifi_ssid' => 'RS-AZRA', 'wifi_pass' => self::WIFI, 'mqtt_host' => 'server-iot.local', 'mqtt_port' => 1883, 'lobby_pass' => self::LOBBY,
        ], $command['settings']);
    }

    public function test_install_refused_without_wifi_settings_or_when_agent_offline(): void
    {
        app(FirmwareStore::class)->publish($this->fakeImage(), '2.2.0');
        $agent = $this->agentWithPorts([['port' => 'COM7', 'state' => 'unknown']]);
        $this->actingAs($this->admin())->post(route('usb.install', $agent), ['port' => 'COM7', 'kind' => 'install'])
            ->assertSessionHas('error');

        $this->configureSettings();
        app(UsbAgents::class)->recordStatus($agent->identifier, 'offline');
        $this->assertSame([], $agent->fresh()->portList());
        $this->actingAs($this->admin())->post(route('usb.install', $agent), ['port' => 'COM7', 'kind' => 'install'])
            ->assertSessionHas('error');
        $this->assertSame([], $this->commands());
    }

    public function test_install_all_only_touches_boards_without_azra_firmware(): void
    {
        $this->configureSettings();
        app(FirmwareStore::class)->publish($this->fakeImage(), '2.2.0');
        $agent = $this->agentWithPorts([
            ['port' => 'COM3', 'state' => 'unknown'],
            ['port' => 'COM4', 'state' => 'unknown'],
            ['port' => 'COM5', 'state' => 'azra', 'hello' => ['mac' => 'AA:BB:CC:DD:EE:05', 'adopted' => true, 'configured' => true, 'device_id' => 'dev-1']],
            ['port' => 'COM6', 'state' => 'busy'],
        ]);

        $this->actingAs($this->admin())->post(route('usb.install-all', $agent))->assertSessionHas('status');

        $this->assertSame(['COM3', 'COM4'], array_column($this->commands(), 'port'));
    }

    public function test_adopted_board_page_asks_for_confirmation_and_sends_force(): void
    {
        $this->configureSettings();
        app(FirmwareStore::class)->publish($this->fakeImage(), '2.2.0');
        Device::query()->create(['identifier' => 'dev-1', 'name' => 'Pemantau Ruang Server', 'device_type' => 'x', 'is_enabled' => true]);
        $agent = $this->agentWithPorts([
            ['port' => 'COM5', 'state' => 'azra', 'hello' => ['mac' => 'AA:BB:CC:DD:EE:05', 'fw' => '2.2.0', 'adopted' => true, 'configured' => true, 'device_id' => 'dev-1', 'code' => 'cd34']],
        ]);

        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            // Registered: out of the port table, listed under the hidden summary with Pasang ulang.
            ->assertSee('1 papan terdaftar disembunyikan')->assertDontSee('Sudah terdaftar')
            ->assertSee('Pemantau Ruang Server')->assertSee('tersambung lagi ke perangkat yang sama')->assertSee('>Pasang ulang</button>', false)
            ->assertSee('name="force" value="1"', false);

        $this->actingAs($this->admin())->post(route('usb.install', $agent), ['port' => 'COM5', 'kind' => 'install', 'force' => '1']);
        $this->assertTrue($this->commands()[0]['force']);
    }

    public function test_provision_sends_settings_without_firmware(): void
    {
        $this->configureSettings();
        $agent = $this->agentWithPorts([['port' => 'COM5', 'state' => 'azra', 'hello' => ['mac' => 'AA:BB:CC:DD:EE:05', 'configured' => false]]]);

        $this->actingAs($this->admin())->post(route('usb.install', $agent), ['port' => 'COM5', 'kind' => 'provision']);

        [$command] = $this->commands();
        $this->assertSame('provision', $command['cmd']);
        $this->assertArrayNotHasKey('firmware', $command);
        $this->assertSame(self::WIFI, $command['settings']['wifi_pass']);
    }

    public function test_firmware_download_needs_the_agent_token(): void
    {
        $meta = app(FirmwareStore::class)->publish($this->fakeImage(), '2.2.0');
        $agent = $this->agentWithPorts([]);

        $this->get(route('agent-api.firmware'))->assertUnauthorized();
        $this->get(route('agent-api.firmware'), ['X-Agent-Id' => $agent->identifier, 'Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $response = $this->get(route('agent-api.firmware'), ['X-Agent-Id' => $agent->identifier, 'Authorization' => 'Bearer tok']);
        $response->assertOk()->assertHeader('X-Firmware-Sha256', $meta['sha256']);
    }

    public function test_firmware_with_a_secret_inside_is_refused(): void
    {
        $this->configureSettings();
        $store = app(FirmwareStore::class);

        foreach ([self::LOBBY, self::WIFI] as $secret) {
            try {
                $store->publish($this->fakeImage($secret), '2.2.0');
                $this->fail('A firmware file with a password inside was accepted.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Refused', $e->getMessage());
            }
        }
        $this->assertNull($store->current());
    }

    public function test_password_inside_a_longer_text_is_not_a_leak(): void
    {
        // Every firmware has "0123456789abcdef"; a Wi-Fi password "12345678" is part of it.
        $this->assertFalse(FirmwareStore::containsAsString("x0123456789abcdef\0", '12345678'));
        $this->assertTrue(FirmwareStore::containsAsString("\0abc\0".'12345678'."\0", '12345678'));
        $this->assertTrue(FirmwareStore::containsAsString('0123456789'."\0".'12345678', '12345678'));
    }

    public function test_unanswered_install_shows_an_error_instead_of_waiting_forever(): void
    {
        $this->configureSettings();
        app(FirmwareStore::class)->publish($this->fakeImage(), '2.3.0');
        $agent = $this->agentWithPorts([['port' => 'COM7', 'state' => 'unknown']]);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('usb.install', $agent), ['port' => 'COM7', 'kind' => 'install']);
        $this->actingAs($admin)->get(route('usb.index'))->assertOk()
            ->assertSee('Menunggu agent menerima perintah')
            ->assertDontSee('>Pasang</button>', false);

        $this->travel(UsbAgents::ACK_SECONDS + 1)->seconds();
        $this->actingAs($admin)->get(route('usb.index'))->assertOk()
            ->assertSee('Agent tidak menanggapi perintah pasang')
            // The admin may try again.
            ->assertSee('>Pasang</button>', false);
    }

    public function test_agent_report_of_the_job_clears_the_waiting_note(): void
    {
        $this->configureSettings();
        app(FirmwareStore::class)->publish($this->fakeImage(), '2.3.0');
        $agent = $this->agentWithPorts([['port' => 'COM7', 'state' => 'unknown']]);
        $this->actingAs($this->admin())->post(route('usb.install', $agent), ['port' => 'COM7', 'kind' => 'install']);

        app(UsbAgents::class)->recordPorts($agent->identifier, json_encode(['ports' => [[
            'port' => 'COM7', 'state' => 'working',
            'job' => ['kind' => 'install', 'step' => 'flash', 'progress' => 12.5, 'message' => 'Menulis firmware...', 'ok' => null, 'at' => 1],
        ]]]));

        $this->travel(UsbAgents::ACK_SECONDS + 1)->seconds();
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('Sedang dipasang')->assertSee('13%')
            ->assertDontSee('Menunggu agent menerima')->assertDontSee('tidak menanggapi')->assertDontSee('Macet');
    }

    public function test_job_without_news_is_shown_as_stuck_and_can_be_retried(): void
    {
        $this->configureSettings();
        app(FirmwareStore::class)->publish($this->fakeImage(), '2.3.0');
        $job = ['kind' => 'install', 'step' => 'download', 'progress' => 0, 'message' => 'Mengunduh firmware 2.3.0...', 'ok' => null, 'at' => 1];
        $agent = $this->agentWithPorts([['port' => 'COM7', 'state' => 'working', 'job' => $job]]);

        // The same report again (agent reconnected) is no news.
        $this->travel(UsbAgents::STALL_SECONDS - 10)->seconds();
        app(UsbAgents::class)->recordPorts($agent->identifier, json_encode(['ports' => [['port' => 'COM7', 'state' => 'working', 'job' => $job]]]));
        $this->actingAs($this->admin())->get(route('usb.index'))->assertDontSee('Macet');

        $this->travel(11)->seconds();
        // Only the agents' list, as the page refreshes it: the browser panel above it has its own "Pasang ulang".
        $this->actingAs($this->admin())->get(route('usb.index'), ['X-Live-Refresh' => '1'])->assertOk()
            ->assertSee('Macet')->assertSee('Mengunduh firmware 2.3.0')
            ->assertSee('klik Pasang lagi')->assertDontSee('Pasang ulang');

        // A finished job is never stuck.
        app(UsbAgents::class)->recordPorts($agent->identifier, json_encode(['ports' => [['port' => 'COM7', 'state' => 'unknown', 'job' => ['ok' => false, 'message' => 'Flash gagal'] + $job]]]));
        $this->travel(UsbAgents::STALL_SECONDS + 1)->seconds();
        $this->actingAs($this->admin())->get(route('usb.index'))->assertSee('Flash gagal')->assertDontSee('Macet');
    }

    public function test_board_of_a_deleted_device_says_so(): void
    {
        $this->configureSettings();
        app(FirmwareStore::class)->publish($this->fakeImage(), '2.3.0');
        $this->agentWithPorts([
            ['port' => 'COM5', 'state' => 'azra', 'hello' => ['mac' => 'AA:BB:CC:DD:EE:05', 'fw' => '2.2.0', 'adopted' => true, 'configured' => true, 'device_id' => 'AC-SERVER-01']],
        ]);

        $this->actingAs($this->admin())->get(route('usb.index'), ['X-Live-Refresh' => '1'])->assertOk()
            // Treated as a brand-new board: plain "Pasang", no trace of the old login.
            ->assertSee('Papan baru · belum terdaftar')->assertSee('>Pasang</button>', false)
            ->assertDontSee('Pasang ulang')->assertDontSee('login lama')->assertDontSee('AC-SERVER-01')
            // Not registered: no "already registered" label and no warning dialog.
            ->assertDontSee('Sudah terdaftar')->assertDontSee('MENGHAPUS ID')
            ->assertSee('name="force" value="1"', false);

        $info = app(UsbAgents::class)->describe(['port' => 'COM5', 'state' => 'azra', 'hello' => ['adopted' => true, 'device_id' => 'AC-SERVER-01']]);
        $this->assertSame('orphaned', $info['kind']);
        $this->assertFalse($info['needs_confirm']);
        $this->assertTrue($info['force']);
    }

    public function test_reinstalling_the_board_of_a_deleted_device_needs_no_confirmation(): void
    {
        $this->configureSettings();
        app(FirmwareStore::class)->publish($this->fakeImage(), '2.4.1');
        $agent = $this->agentWithPorts([
            ['port' => 'COM5', 'state' => 'azra', 'hello' => ['mac' => 'AA:BB:CC:DD:EE:05', 'fw' => '2.4.0', 'adopted' => true, 'configured' => true, 'device_id' => 'dev-b4e5']],
        ]);

        $this->actingAs($this->admin())->post(route('usb.install', $agent), ['port' => 'COM5', 'kind' => 'install', 'force' => '1']);

        $this->assertTrue($this->commands()[0]['force']);
    }

    public function test_bad_port_reports_are_ignored(): void
    {
        $agent = $this->agentWithPorts([['port' => 'COM7', 'state' => 'unknown']]);
        app(UsbAgents::class)->recordPorts($agent->identifier, json_encode(['ports' => [['port' => 'COM8', 'state' => 'hacked']]]));
        app(UsbAgents::class)->recordPorts('agent-unknown', json_encode(['ports' => []]));

        $this->assertSame(['COM7'], array_column($agent->fresh()->portList(), 'port'));
    }

    public function test_wifi_password_is_stored_encrypted_and_blank_keeps_it(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->put(route('settings.update'), [
            'broker_host' => 'server-iot.local', 'broker_port' => 1883,
            'new_device_wifi_ssid' => 'RS-AZRA', 'new_device_wifi_password' => self::WIFI,
        ])->assertSessionHas('status', 'settings-saved');

        $settings = app(Settings::class);
        $this->assertNotSame(self::WIFI, $settings->get('new_device_wifi_password'));
        $this->assertSame(self::WIFI, $settings->newDeviceWifiPassword());

        $this->actingAs($admin)->put(route('settings.update'), [
            'broker_host' => 'server-iot.local', 'broker_port' => 1883, 'new_device_wifi_ssid' => 'RS-AZRA', 'new_device_wifi_password' => '',
        ]);
        $this->assertSame(self::WIFI, app(Settings::class)->newDeviceWifiPassword());
        $this->actingAs($admin)->get(route('settings.edit'))->assertDontSee(self::WIFI);
    }

    public function test_local_agent_is_created_once_and_gets_a_new_token_on_every_start(): void
    {
        config(['mqtt.host' => 'localhost', 'mqtt.port' => 1883, 'usb_agent.website_url' => 'http://127.0.0.1:8000/']);
        $usb = app(UsbAgents::class);

        [$first, $token1] = $usb->ensureLocal();
        [$second, $token2] = $usb->ensureLocal();

        $this->assertSame(1, UsbAgent::query()->count());
        $this->assertTrue($second->is($first));
        $this->assertTrue($second->isLocal());
        $this->assertSame(UsbAgent::LOCAL_NAME, $second->fresh()->name);
        $this->assertNotSame($token1, $token2);
        $this->assertTrue($second->fresh()->tokenMatches($token2));
        $this->assertContains(['syncAgent', UsbAgent::LOCAL_IDENTIFIER, $token2], $this->calls->getArrayCopy());
        $this->assertContains(['ensureBackendRole'], $this->calls->getArrayCopy());

        $config = $usb->localConfigFile($second, $token2);
        $this->assertSame('127.0.0.1', $config['broker_host']);
        $this->assertSame('http://127.0.0.1:8000', $config['website_url']);
        $this->assertSame(UsbAgent::LOCAL_IDENTIFIER, $config['agent_id']);
    }

    public function test_local_agent_config_is_written_to_private_storage_and_removed(): void
    {
        $local = app(LocalAgent::class);
        $path = $local->writeConfig(['agent_id' => 'agent-local', 'token' => 'secret-token']);

        $this->assertStringStartsWith(storage_path('app/private'), $path);
        $this->assertSame('secret-token', json_decode(file_get_contents($path), true)['token']);
        $local->forgetConfig();
        $this->assertFileDoesNotExist($path);
    }

    public function test_local_agent_runs_the_python_script_in_local_mode(): void
    {
        $dir = $this->storage.'/usb-agent';
        File::makeDirectory($dir.'/.venv/Scripts', 0755, true);
        File::put($dir.'/azra_agent.py', '');
        File::put($dir.'/.venv/Scripts/python.exe', '');
        config(['usb_agent.dir' => $dir, 'usb_agent.command' => '']);

        $line = app(LocalAgent::class)->process('C:\cfg dir\local.json', 4242)->getCommandLine();

        $this->assertStringContainsString('python.exe', $line);
        $this->assertStringContainsString('azra_agent.py', $line);
        $this->assertStringContainsString('--local', $line);
        $this->assertStringContainsString('local.json', $line);
        $this->assertStringContainsString('4242', $line);
    }

    public function test_local_agent_command_can_be_set_in_env(): void
    {
        config(['usb_agent.command' => 'C:\agent\azra-usb-agent.exe']);

        $line = app(LocalAgent::class)->process('C:\cfg\local.json', 1)->getCommandLine();

        $this->assertStringStartsWith('C:\agent\azra-usb-agent.exe --local --config', $line);
    }

    public function test_page_shows_this_pc_without_creating_an_agent(): void
    {
        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee(UsbAgent::LOCAL_NAME)->assertSee('php artisan usb:watch')
            ->assertSee('Agent di PC lain');

        [$agent] = app(UsbAgents::class)->ensureLocal();
        app(UsbAgents::class)->recordPorts($agent->identifier, json_encode([
            'ports' => [['port' => 'COM5', 'chip' => 'CP210x', 'state' => 'unknown']], 'agent' => ['version' => '1.3.0'],
        ]));

        $this->actingAs($this->admin())->get(route('usb.index'))->assertOk()
            ->assertSee('COM5')->assertSee('Kosong / firmware lain')
            ->assertDontSee('Ganti token');
    }

    public function test_local_agent_cannot_be_deleted_or_get_a_downloadable_token(): void
    {
        [$agent] = app(UsbAgents::class)->ensureLocal();
        $this->calls->exchangeArray([]);

        $this->actingAs($this->admin())->delete(route('usb.agents.destroy', $agent))->assertSessionHas('error');
        $this->actingAs($this->admin())->post(route('usb.agents.token', $agent))->assertSessionHas('error');

        $this->assertTrue(UsbAgent::query()->whereKey($agent->id)->exists());
        $this->assertSame([], $this->calls->getArrayCopy());
    }
}
