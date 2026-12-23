<?php

namespace Tests\Feature;

use App\Models\ProxyServer;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SpeedboxInfrastructureTest extends TestCase
{
    private ServerMachine $machine;
    private ProxyServer $node;
    private string $uuid;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32)), 'app.url' => 'https://panel.test']);
        Schema::create('panel_users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('email'); $t->string('password'); $t->integer('role'); $t->boolean('banned')->default(false); $t->timestamps(); });
        (require database_path('migrations/2025_01_01_000000_create_speedbox_core_tables.php'))->up();
        (require database_path('migrations/2026_12_19_000002_vpn_countries.php'))->up();
        (require database_path('migrations/2026_10_08_000001_create_speedbox_infrastructure_tables.php'))->up();
        (require database_path('migrations/2026_10_10_000003_create_connection_admission_leases.php'))->up();
        (require database_path('migrations/2026_10_18_000001_add_node_warp_egress.php'))->up();
        Schema::create('panel_tariff_groups', fn (Blueprint $t) => $t->id());
        Schema::table('v2_user', fn (Blueprint $t) => $t->unsignedBigInteger('last_reset_at')->nullable());
        (require database_path('migrations/2026_10_29_000001_create_subscription_reservations.php'))->up();
        (require database_path('migrations/2026_11_16_000001_add_independent_wireguard.php'))->up();
        (require database_path('migrations/2026_12_03_000001_add_wireguard_peer_activity.php'))->up();
        (require database_path('migrations/2026_12_14_000001_add_v2ray_accounting_markers.php'))->up();
        $this->machine = ServerMachine::create(['name' => 'Test server', 'token' => str_repeat('t', 48), 'is_active' => true]);
        $group = ServerGroup::create(['name' => 'Test group']);
        $this->node = ProxyServer::create([
            'name' => '🇩🇪 Test', 'type' => 'vless', 'kernel' => 'xray', 'machine_id' => $this->machine->id,
            'host' => 'vpn.test', 'port' => '443', 'server_port' => 443, 'rate' => 2,
            'group_ids' => [$group->id], 'route_ids' => [], 'show' => true, 'enabled' => true,
            'protocol_settings' => ['tls' => 0, 'network' => 'tcp', 'flow' => '', 'network_settings' => []],
        ]);
        $this->uuid = '12345678-1234-1234-1234-123456789012';
        DB::table('v2_user')->insert(['email' => 'test@example.test', 'password' => 'test', 'uuid' => $this->uuid,
            'token' => str_repeat('u', 32), 'group_id' => $group->id, 'transfer_enable' => 1000000,
            'expired_at' => time() + 3600, 'created_at' => time(), 'updated_at' => time()]);
    }

    public function test_overview_counts_each_independent_service_once(): void
    {
        Schema::create('speedbox_tunnels', function (Blueprint $t) {
            $t->id();
            $t->string('status');
        });
        foreach (['anyconnect', 'openvpn', 'ipsec', 'outline', 'smart_dns'] as $type) {
            $table = "speedbox_{$type}_instances";
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->boolean('enabled');
                $t->string('status');
            });
            DB::table($table)->insert([
                ['enabled' => true, 'status' => 'ready'],
                ['enabled' => true, 'status' => 'queued'],
                ['enabled' => false, 'status' => 'ready'],
            ]);
        }
        DB::table('speedbox_wireguard_instances')->insert([
            'owner_id' => 'demo', 'name' => 'demo', 'managed_server_id' => 1, 'interface' => 'wg0',
            'network' => '10.1.0.0/24', 'listen_port' => 51820, 'mode' => 'direct', 'endpoint_host' => 'demo.test',
            'endpoint_port' => 51820, 'dns' => '[]', 'enabled' => true, 'status' => 'ready',
        ]);
        DB::table('v2_user')->update(['service_type' => 'smartdns', 'transfer_enable' => 0]);
        $controller = app(\App\Http\Controllers\Api\Admin\InfrastructureController::class);
        $result = $controller->overview(\Illuminate\Http\Request::create('/'))->getData(true)['data'];
        $this->assertSame(16, $result['services']);
        $this->assertSame(6, $result['active_services']);
        $this->assertSame(1, $result['active_users']);
        $this->assertSame(1, $result['nodes']);
    }

    public function test_traffic_ranking_combines_daily_usage_and_keeps_the_service_type(): void
    {
        $id = DB::table('v2_user')->value('id');
        DB::table('v2_user')->update(['service_type' => 'wireguard']);
        $dns = DB::table('v2_user')->insertGetId(['email' => 'dns@example.test', 'password' => 'test',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => str_repeat('d', 32),
            'service_type' => 'smartdns', 'created_at' => time(), 'updated_at' => time()]);
        $today = now()->startOfDay()->timestamp;
        foreach ([[$id, 0, 1, 30], [$id, 0, 2, 70], [$id, 1, 1, 50], [$dns, 0, 1, 9999]] as [$user, $days, $rate, $bytes]) {
            DB::table('v2_stat_user')->insert(['user_id' => $user, 'record_at' => $today - 86400 * $days,
                'server_rate' => $rate, 'record_type' => 'd', 'u' => 10, 'd' => $bytes - 10,
                'created_at' => time(), 'updated_at' => time()]);
        }
        $controller = app(\App\Http\Controllers\Api\Admin\InfrastructureDashboardController::class);
        $rank = fn ($type) => $controller->trafficRank(\Illuminate\Http\Request::create('/', 'GET',
            ['range' => 'today', 'type' => $type]))->getData(true)['data'];
        $this->assertSame([], $rank('node'));
        $users = $rank('user');
        $this->assertCount(1, $users);
        $this->assertSame('wireguard', $users[0]['service_type']);
        $this->assertSame(100, $users[0]['value']);
        $this->assertSame(50, $users[0]['previousValue']);
        $this->assertSame(100, $users[0]['change']);
        $this->assertSame(20, $users[0]['upload']);
    }

    private function auth(): array
    {
        return ['machine_id' => $this->machine->id, 'token' => $this->machine->token, 'node_id' => $this->node->id];
    }

    public function test_machine_discovers_kernel_and_authentication_is_enforced(): void
    {
        $this->postJson('/api/v2/server/machine/nodes', $this->auth())->assertOk()->assertJsonPath('nodes.0.kernel', 'xray');
        $this->postJson('/api/v2/server/machine/nodes', [...$this->auth(), 'token' => 'bad'])->assertUnauthorized();
        $other = ServerMachine::create(['name' => 'Other', 'token' => 'other', 'is_active' => true]);
        $this->getJson('/api/v2/server/config?'.http_build_query(['machine_id' => $other->id, 'token' => 'other', 'node_id' => $this->node->id]))->assertNotFound();
    }

    public function test_active_users_config_etag_and_traffic_accounting(): void
    {
        $query = http_build_query($this->auth());
        $config = $this->getJson('/api/v2/server/config?'.$query)->assertOk()->assertJsonPath('protocol', 'vless');
        $this->withHeader('If-None-Match', $config->headers->get('ETag'))->getJson('/api/v2/server/config?'.$query)->assertStatus(304);
        $this->flushHeaders();
        $this->getJson('/api/v2/server/user?'.$query)->assertOk()->assertJsonPath('users.0.uuid', $this->uuid);
        $this->postJson('/api/v2/server/report', [...$this->auth(), 'traffic' => ['1' => [100, 200]]])->assertOk();
        $this->assertDatabaseHas('v2_user', ['id' => 1, 'u' => 200, 'd' => 400]);
        $this->assertDatabaseHas('v2_server', ['id' => $this->node->id, 'u' => 100, 'd' => 200]);
        DB::table('v2_user')->where('id', 1)->update(['banned' => 1]);
        $this->getJson('/api/v2/server/user?'.$query)->assertOk()->assertExactJson(['users' => []]);
    }

    public function test_only_committed_usage_is_acknowledged_and_replay_is_safe(): void
    {
        $this->postJson('/api/v2/server/handshake', $this->auth())->assertOk()->assertJsonPath('traffic_receipt', 1);
        $id = bin2hex(random_bytes(16));
        $row = ['id' => $id, 'user_id' => 1, 'generation' => 0, 'captured_at' => time(), 'u' => 5, 'd' => 10];
        $this->postJson('/api/v2/server/report', $this->auth() + ['traffic_v2' => [$row, ['id' => 'invalid']]])->assertStatus(422);
        $this->assertDatabaseCount('speedbox_traffic_batches', 0);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/v2/server/report', $this->auth() + ['traffic_v2' => [$row]])
                ->assertOk()->assertJsonPath('data', true)->assertJsonPath('traffic_receipt', hash('sha256', $id));
        }
        $this->assertDatabaseHas('v2_user', ['id' => 1, 'u' => 10, 'd' => 20]);
        $this->assertDatabaseHas('v2_server', ['id' => $this->node->id, 'u' => 5, 'd' => 10]);
    }

    public function test_batched_reports_keep_user_periods_rates_and_historical_totals_separate(): void
    {
        $service = app(\App\Services\NodeControlService::class);
        $this->node->rate_time_enable = true;
        $this->node->rate_time_ranges = [['start' => '08:00', 'end' => '09:00', 'rate' => 0.5]];
        $early = strtotime('yesterday 08:15');
        $late = strtotime('yesterday 12:00');
        $reset = $late - 60;
        $fixture = (array) DB::table('v2_user')->find(1);
        $rows = $users = [];
        for ($id = 1; $id <= 205; $id++) {
            if ($id > 1) {
                $users[] = ['id' => $id, 'email' => "$id@example.test", 'uuid' => (string) \Illuminate\Support\Str::uuid(),
                    'token' => bin2hex(random_bytes(16)), 'subscription_generation' => $id % 2] + $fixture;
            }
            $rows[] = ['id' => str_repeat('e', 32), 'user_id' => $id, 'generation' => $id === 1 ? 0 : $id % 2,
                'captured_at' => $early, 'u' => 2 * $id, 'd' => 4];
        }
        foreach (array_chunk($users, 20) as $chunk) DB::table('v2_user')->insert($chunk);
        DB::table('v2_user')->where('id', 1)->update(['subscription_generation' => 1, 'last_reset_at' => $reset,
            'v2ray_reset_generation' => 1, 'v2ray_legacy_generation' => 1]);
        DB::table('v2_user')->where('id', 205)->update(['t' => $late + 1]);
        $rows[] = ['id' => str_repeat('f', 32), 'user_id' => 1, 'generation' => 0, 'captured_at' => $late,
            'u' => 17, 'd' => 13, 'samples' => [[$reset, 10, 8], [$late, 7, 5]]];
        $rows[] = $rows[100];
        DB::enableQueryLog();
        DB::flushQueryLog();
        $service->report($this->node, ['traffic_v2' => $rows]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThan(30, count($queries));
        $service->report($this->node, ['traffic_v2' => $rows]);
        $this->assertDatabaseHas('v2_user', ['id' => 1, 'u' => 14, 'd' => 10, 't' => $late]);
        $this->assertDatabaseHas('v2_user', ['id' => 101, 'u' => 101, 'd' => 2, 't' => $early]);
        $this->assertDatabaseHas('v2_user', ['id' => 205, 'u' => 205, 'd' => 2, 't' => $late + 1]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => 1, 'server_rate' => 0.5, 'u' => 1, 'd' => 2]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => 1, 'server_rate' => 2, 'u' => 34, 'd' => 26]);
        $this->assertDatabaseHas('v2_server', ['id' => $this->node->id, 'u' => 205 * 206 + 17, 'd' => 833]);
        $service->report($this->node, ['traffic_v2' => [
            ['id' => str_repeat('c', 32), 'captured_at' => $early, 'u' => 10] + $rows[100],
            ['id' => str_repeat('c', 32), 'captured_at' => $early, 'u' => 20] + $rows[204],
        ]]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => 101, 'server_rate' => 0.5, 'u' => 106, 'd' => 4]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => 205, 'server_rate' => 0.5, 'u' => 215, 'd' => 4]);
        // Legacy reports can affect only the permitted generations. Daily stats
        // still include late traffic, even when the corresponding quota is closed.
        $this->node->rate_time_enable = false;
        $service->report($this->node, ['traffic' => [1 => [3, 1], 2 => [4, 1], 3 => [5, 1]]]);
        $this->assertDatabaseHas('v2_user', ['id' => 1, 'u' => 20]);
        $this->assertDatabaseHas('v2_user', ['id' => 2, 'u' => 10]);
        $this->assertDatabaseHas('v2_user', ['id' => 3, 'u' => 3]);
    }

    public function test_failed_stat_write_rolls_back_receipt_and_quota_before_retry(): void
    {
        $service = app(\App\Services\NodeControlService::class);
        $payload = ['traffic_v2' => [['id' => str_repeat('b', 32), 'user_id' => 1,
            'generation' => 0, 'captured_at' => time(), 'u' => 4, 'd' => 7]]];
        Schema::rename('v2_stat_user', 'unavailable_stats');
        try {
            $service->report($this->node, $payload);
            $this->fail('Missing stats table must prevent acknowledgment.');
        } catch (\Illuminate\Database\QueryException $error) {
            $this->assertStringContainsString('v2_stat_user', $error->getMessage());
        } finally {
            Schema::rename('unavailable_stats', 'v2_stat_user');
        }
        $this->assertDatabaseCount('speedbox_traffic_batches', 0);
        $this->assertDatabaseHas('v2_user', ['id' => 1, 'u' => 0, 'd' => 0]);
        $service->report($this->node, $payload);
        $service->report($this->node, $payload);
        $this->assertDatabaseCount('speedbox_traffic_batches', 1);
        $this->assertDatabaseHas('v2_user', ['id' => 1, 'u' => 8, 'd' => 14]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id' => 1, 'u' => 8, 'd' => 14]);
    }

    public function test_subscription_preserves_original_smart_json_and_general_formats(): void
    {
        $url = '/s/'.str_repeat('u', 32);
        $general = $this->get($url.'?raw=1')->assertOk();
        $this->assertStringContainsString('vless://'.$this->uuid.'@vpn.test:443', $general->getContent());
        $smart = $this->withHeader('User-Agent', 'Streisand-Smart')->get($url)->assertOk();
        $json = json_decode($smart->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($json);
        $this->assertStringContainsString('SMART SERVER ALL', $smart->getContent());
    }

    public function test_admin_server_credentials_are_encrypted_and_install_is_queued(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $admin = new \App\Models\User();
        $admin->forceFill(['name' => 'Admin', 'email' => 'admin@test.test', 'password' => 'password', 'role' => 1, 'banned' => false])->save();
        $token = $admin->createToken('test', ['*'], now()->addHour())->plainTextToken;
        $response = $this->withToken($token)->postJson('/api/admin/infrastructure/servers', ['name' => 'New server', 'host' => '203.0.113.10', 'ssh_port' => 22, 'ssh_user' => 'root', 'auth_type' => 'password', 'password' => 'private-secret']);
        $response->assertCreated()->assertJsonMissing(['password' => 'private-secret']);
        $stored = DB::table('speedbox_managed_servers')->value('password');
        $this->assertNotSame('private-secret', $stored);
        $this->assertSame('private-secret', \App\Models\ManagedServer::first()->password);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\DeployManagedServer::class);
        $this->withToken($token)->postJson('/api/admin/infrastructure/plans', ['name' => 'Basic', 'group_id' => 1, 'transfer_enable' => 100, 'speed_limit' => 0, 'device_limit' => 2])->assertOk();
        $this->assertDatabaseHas('v2_plan', ['name' => 'Basic', 'device_limit' => 2]);
        $this->withToken($token)->postJson('/api/admin/infrastructure/keys/reality')->assertOk()->assertJsonStructure(['data' => ['private_key', 'public_key', 'short_id']]);
        $admin->forceFill(['role' => 2])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/admin/infrastructure/servers')->assertForbidden();
    }

    public function test_browser_receives_subscriber_portal_and_custom_path_works(): void
    {
        $this->withHeaders(['Accept' => 'text/html', 'Sec-Fetch-Dest' => 'document'])->get('/s/'.str_repeat('u', 32))->assertOk()->assertSee('test-example.test');
        $this->flushHeaders();
        \App\Services\RuntimeSetting::set('subscribe_path', 'custom');
        $this->get('/custom/'.str_repeat('u', 32).'?raw=1')->assertOk()->assertSee('vless://', false);
    }

    public function test_migration_preserves_existing_subscription_configuration(): void
    {
        DB::table('v2_settings')->where('name', 'subscribe_url')->update(['value' => 'https://existing.test']);
        (require database_path('migrations/2026_10_08_000001_create_speedbox_infrastructure_tables.php'))->up();
        $this->assertDatabaseHas('v2_settings', ['name' => 'subscribe_url', 'value' => 'https://existing.test']);
    }
}

