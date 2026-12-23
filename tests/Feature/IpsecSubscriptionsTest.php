<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Admin\{InfrastructureController, IpsecController};
use App\Jobs\SyncIpsec;
use App\Models\{IpsecAccount, IpsecInstance, ManagedServer, OutlineInstance, ServerTunnel, VpnOperation};
use App\Services\{AccountOnlineStatus, BotAccountMessages, IpsecService, ManagedVpnHost, ManagedVpnOnline, SshExecutor, SubscriptionServiceType, V2UserCreator, WireGuardRemote};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Queue};

final class IpsecSubscriptionsTest extends ReservationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_15_000002_defer_vpn_cleanup.php'))->up();
        foreach ([
            '2026_10_08_000001_create_speedbox_infrastructure_tables',
            '2026_10_10_000003_create_connection_admission_leases',
            '2026_10_18_000002_create_speedbox_tunnels',
            '2026_10_20_000001_add_network_tunnel_engines',
            '2026_11_24_000003_create_speedbox_vpn_operations',
            '2026_12_03_000001_add_wireguard_peer_activity',
            '2026_11_27_000001_create_speedbox_ipsec',
            '2026_12_16_000003_ipsec_final_usage',
            '2026_11_26_000001_create_speedbox_smart_dns',
            '2026_12_04_000001_add_smart_dns_ingress',
            '2026_11_27_000002_add_managed_service_setup_settings',
        ] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
        Queue::fake();
    }

    private function gateway(): IpsecInstance
    {
        $host = ManagedServer::create(['name' => 'IPsec exit', 'host' => '198.51.100.12']);
        $response = app(IpsecController::class)->save(Request::create('/', 'POST', [
            'name' => 'IPsec', 'managed_server_id' => $host->id, 'endpoint_host' => 'ipsec.example.test',
            'listen_ip' => '198.51.100.12', 'protocols' => ['ikev2', 'l2tp'], 'dns' => ['1.1.1.1'],
        ]), app(IpsecService::class));
        $data = $response->getData(true)['data'];
        $this->assertArrayNotHasKey('psk', $data);
        $this->assertArrayNotHasKey('radius_secret', $data);
        $gateway = IpsecInstance::findOrFail($data['id']);
        $gateway->update(['status' => 'ready', 'last_synced_at' => now()]);

        return $gateway;
    }

    public function test_unreachable_source_allows_cutover_for_both_autonomous_gateways(): void
    {
        (require database_path('migrations/2026_11_26_000002_create_speedbox_outline.php'))->up();
        (require database_path('migrations/2026_11_25_000002_add_vpn_transfer_context.php'))->up();
        $source = ManagedServer::create(['name' => 'Offline source', 'host' => '198.51.100.12']);
        $target = ManagedServer::create(['name' => 'Destination', 'host' => '198.51.100.13']);
        $ssh = new class extends SshExecutor {
            public array $requests = [];

            public function __construct() {}

            public function upload(ManagedServer $server, string $localPath, string $remotePath, int $timeout = 180): void {}

            public function run(ManagedServer $server, string $command, int $timeout = 120, ?string $input = null, ?callable $onOutput = null): string
            {
                if (str_starts_with($command, 'uname -m;')) return 'x86_64';
                if (str_starts_with($command, 'mktemp')) return '/tmp/speedbox-vpnhost.transfer';
                if ($input === null) return '';
                $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
                $this->requests[] = [$server->host, $request['action']];
                if ($server->host === '198.51.100.12') throw new \RuntimeException('Unavailable source', 1001);
                return '{"ok":true}';
            }
        };
        $this->app->instance(SshExecutor::class, $ssh);

        $ipsec = app(IpsecController::class);
        $l2tpSettings = [
            'name' => 'L2TP transfer', 'managed_server_id' => $source->id, 'endpoint_host' => 'l2tp.example.test',
            'protocols' => ['l2tp'], 'dns' => ['1.1.1.1'],
        ];
        $l2tp = IpsecInstance::findOrFail($ipsec->save(Request::create('/', 'POST', $l2tpSettings),
            app(IpsecService::class))->getData(true)['data']['id']);
        VpnOperation::where('service_type', 'ipsec')->where('instance_id', $l2tp->id)->update(['status' => 'succeeded']);
        $l2tp->update(['status' => 'ready']);
        $psk = $l2tp->psk;
        $ipsec->save(Request::create('/', 'PUT', array_replace($l2tpSettings, ['managed_server_id' => $target->id])),
            app(IpsecService::class), $l2tp->id);

        $this->assertContains($l2tp->l2tp_network, \App\Services\WireGuardNetworks::used([$target->id]));
        $outline = OutlineInstance::create([
            'owner_id' => str_repeat('a', 32), 'name' => 'Outline transfer', 'managed_server_id' => $source->id,
            'endpoint_host' => 'outline.example.test', 'port' => 8388, 'enabled' => true, 'status' => 'ready',
        ]);
        app(\App\Http\Controllers\Api\Admin\OutlineController::class)->save(Request::create('/', 'PUT', [
            'name' => $outline->name, 'managed_server_id' => $target->id, 'endpoint_host' => $outline->endpoint_host,
            'port' => $outline->port,
        ]), app(\App\Services\OutlineService::class), $outline->id);

        foreach (['ipsec' => $l2tp, 'outline' => $outline] as $type => $instance) {
            $operation = VpnOperation::where('service_type', $type)->where('action', 'transfer')->latest('id')->firstOrFail();
            $this->assertFalse($operation->transfer_context['offline']);
            $this->assertTrue(app(\App\Services\ManagedVpnTransfer::class)->execute($operation));
            $this->assertSame('succeeded', $operation->fresh()->status, $operation->fresh()->log);
            $this->assertSame($target->id, (int) $instance->fresh()->managed_server_id);
        }
        $this->assertSame(2, DB::table('speedbox_vpn_cleanup')->count());
        $this->assertSame($psk, $l2tp->fresh()->psk);
        $this->assertSame($outline->owner_id, $outline->fresh()->owner_id);
        $this->assertSame([
            [$source->host, 'stop'], [$target->host, 'apply'],
            [$source->host, 'stop'], [$target->host, 'apply'],
        ], $ssh->requests);
    }

    public function test_transfer_settles_final_counters_before_enabling_destination(): void
    {
        (require database_path('migrations/2026_11_25_000002_add_vpn_transfer_context.php'))->up();
        $gateway = $this->gateway();
        $target = ManagedServer::create(['name' => 'Destination', 'host' => '198.51.100.13']);
        VpnOperation::where('service_type', 'ipsec')->update(['status' => 'succeeded']);
        DB::table('v2_plan')->where('id', 20)->update(['service_type'=>'l2tp', 'ipsec_instance_id'=>$gateway->id]);
        $id = app(V2UserCreator::class)->createUsers('admin', 20, 1, '1m')['created'][0]['id'];
        $requests = [];
        $ssh = \Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('upload')->zeroOrMoreTimes();
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input = null) use ($id, &$requests) {
            if (str_starts_with($command, 'mktemp')) return '/tmp/speedbox-vpnhost.fixture';
            if ($input === null) return '';
            $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $requests[] = [$server->host, $request['action']];
            if ($request['action'] === 'stop') {
                return json_encode(['ok'=>true, 'stopped'=>true, 'accounts'=>[$id=>['up'=>55,'down'=>78,'online'=>0]]]);
            }
            $account = $request['policy']['accounts'][0];
            $this->assertSame([55, 78], [$account['up'], $account['down']]);
            return '{"ok":true}';
        });
        $this->app->instance(SshExecutor::class, $ssh);
        $transfer = app(\App\Services\ManagedVpnTransfer::class);
        $transfer->enqueue('ipsec', $gateway, ['managed_server_id'=>$target->id], false);
        $operation = VpnOperation::where('action','transfer')->firstOrFail();
        $this->assertTrue($transfer->execute($operation));
        $this->assertSame('succeeded', $operation->fresh()->status);
        $this->assertTrue($transfer->execute($operation));
        $this->assertSame([['198.51.100.12','stop'], [$target->host,'apply']], $requests);
        $this->assertDatabaseHas('v2_user', ['id'=>$id, 'u'=>55, 'd'=>78]);
        $this->assertSame($target->id, $gateway->fresh()->managed_server_id);
    }

    public function test_disabled_gateway_retries_unconfirmed_stop_without_applying_policy(): void
    {
        $gateway = $this->gateway();
        VpnOperation::where('service_type', 'ipsec')->update(['status'=>'succeeded']);
        $gateway->update(['enabled'=>false, 'status'=>'stop_failed']);
        $ssh = \Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('upload')->zeroOrMoreTimes();
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input = null) {
            if (str_starts_with($command, 'mktemp')) return '/tmp/speedbox-vpnhost.fixture';
            if ($input === null) return '';
            $this->assertSame('stop', json_decode($input, true)['action']);
            return '{"ok":true,"stopped":true,"accounts":{}}';
        });
        $service = new IpsecService(new ManagedVpnHost($ssh));
        $this->assertTrue($service->synchronize($gateway->id));
        $this->assertSame('stopped', $gateway->fresh()->status);
    }

    public function test_idle_accounts_share_one_queued_sync_and_two_read_queries(): void
    {
        $gateway = $this->gateway();
        DB::table('v2_plan')->where('id', 20)->update(['service_type'=>'l2tp', 'ipsec_instance_id'=>$gateway->id]);
        $service = app(IpsecService::class);
        $items = [];
        for ($i = 0; $i < 250; $i++) {
            $id = DB::table('v2_user')->insertGetId([
                'email'=>"u$i@example.test", 'password'=>'unused', 'group_id'=>0, 'uuid'=>(string) \Illuminate\Support\Str::uuid(),
                'token'=>bin2hex(random_bytes(16)), 'plan_id'=>20, 'ipsec_instance_id'=>$gateway->id, 'service_type'=>'l2tp',
                'u'=>0, 'd'=>0, 'transfer_enable'=>100000, 'expired_at'=>0, 'device_limit'=>1, 'created_at'=>time(), 'updated_at'=>time(),
            ]);
            $items[$id] = ['up'=>0, 'down'=>0, 'online'=>0];
            $service->provision(DB::table('v2_user')->find($id));
        }
        Queue::assertPushed(SyncIpsec::class, 1);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            (new \ReflectionMethod($service,'ingest'))->invoke($service, $gateway, $items);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(2, $queries);
        foreach ($queries as $query) $this->assertStringStartsWith('select', $query['query']);
        foreach ($items as $uid => $_) $items[$uid] = ['up'=>10, 'down'=>20, 'online'=>1];
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            (new \ReflectionMethod($service,'ingest'))->invoke($service, $gateway, $items);
            $this->assertLessThanOrEqual(14, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
        }
        $this->assertSame(2500, (int)DB::table('v2_user')->sum('u'));
        $this->assertSame(5000, (int)DB::table('v2_stat_user')->sum('d'));
        $gateway->update(['last_synced_at'=>now()->subDays(2)]);
        $this->assertTrue($service->credentials(DB::table('v2_user')->find($id))['active']);
    }

    public function test_manual_ranges_override_auto_and_existing_networks_survive_edit(): void
    {
        $controller = app(IpsecController::class);
        $service = app(IpsecService::class);
        $server = ManagedServer::create(['name'=>'Private', 'host'=>'198.51.100.14']);
        $input = ['name'=>'Legacy', 'managed_server_id'=>$server->id, 'protocols'=>['l2tp','ikev2'],
            'endpoint_host'=>'old.example.test', 'l2tp_network'=>'10.96.2.0/24'];
        $data = $controller->save(Request::create('/', 'POST', $input), $service)->getData(true)['data'];
        $this->assertSame('10.96.16.0/20', $data['ike_network']);
        VpnOperation::where('service_type', 'ipsec')->update(['status'=>'succeeded']);
        unset($input['l2tp_network']);
        $edited = $controller->save(Request::create('/', 'PUT', $input), $service, $data['id'])->getData(true)['data'];
        $this->assertSame('10.96.2.0/24', $edited['l2tp_network']);
        $row = $controller->index()->getData(true)['data'][0];
        $this->assertSame(['ikev2'=>4000, 'l2tp'=>253], $row['capacity']);
        $this->assertSame(['ikev2'=>null, 'l2tp'=>null], $row['connections']);
        VpnOperation::where('service_type', 'ipsec')->update(['status'=>'succeeded']);
        foreach (['10.96.0.0/20','10.96.1.0/20','8.8.0.0/20'] as $invalid) {
            try {
                $controller->save(Request::create('/', 'PUT', $input + ['ike_network'=>$invalid]), $service, $data['id']);
                $this->fail('Invalid network was accepted');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                $this->assertSame(422, $error->getStatusCode());
            }
        }
    }

    public function test_deleted_credentials_are_removed_but_late_stop_is_charged_once(): void
    {
        (require database_path('migrations/2026_06_06_000001_create_user_bot_tables.php'))->up();
        $gateway = $this->gateway();
        DB::table('v2_plan')->where('id', 20)->update(['service_type'=>'l2tp', 'ipsec_instance_id'=>$gateway->id]);
        $id = (int)app(V2UserCreator::class)->createUsers('admin', 20, 1, '1m')['created'][0]['id'];
        $service = app(IpsecService::class);
        $ingest = new \ReflectionMethod($service, 'ingest');
        $ingest->invoke($service, $gateway, [$id=>['up'=>15,'down'=>25,'online'=>1]]);
        $request = Request::create('/', 'DELETE', ['confirmed'=>true]);
        $request->setUserResolver(fn () => new \Illuminate\Auth\GenericUser(['id'=>1,'email'=>'admin@example.test']));
        app(\App\Http\Controllers\Api\Admin\AccountOperationsController::class)->destroy($request, $id);
        $this->assertDatabaseMissing('speedbox_ipsec_accounts', ['user_id'=>$id]);
        $this->assertDatabaseMissing('v2_user', ['id'=>$id]);
        $final = [$id=>['up'=>38,'down'=>52,'online'=>0,'detached'=>true]];
        $ingest->invoke($service, $gateway, $final);
        $ingest->invoke($service, $gateway, $final);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>$id,'u'=>38,'d'=>52]);
        $this->assertDatabaseHas('speedbox_ipsec_final_usage', ['user_id'=>$id,'uploaded'=>38,'downloaded'=>52]);
        DB::table('speedbox_ipsec_final_usage')->update(['confirmed_at'=>time()-86401]);
        $ingest->invoke($service, $gateway, $final);
        $this->assertDatabaseCount('speedbox_ipsec_final_usage', 0);
        $this->assertSame(38, (int)DB::table('v2_stat_user')->where('user_id',$id)->sum('u'));
    }

    public function test_multiple_gateways_share_credentials_but_have_different_addresses(): void
    {
        $gateway = $this->gateway();
        (require database_path('migrations/2026_12_19_000002_vpn_countries.php'))->up();
        $second = $gateway->replicate();
        $second->fill(['owner_id'=>(string)\Illuminate\Support\Str::uuid(),'managed_server_id'=>2,'endpoint_host'=>'two.example.test'])->save();
        DB::table('v2_plan')->where('id',10)->update(['service_type'=>'ikev2','ipsec_instance_id'=>$gateway->id,
            'vpn_countries'=>json_encode([$gateway->id,$second->id])]);
        $created = app(V2UserCreator::class)->createUsers('admin',10,1,'1m');
        $user = DB::table('v2_user')->find($created['created'][0]['id']);
        $service = app(IpsecService::class);
        $service->rotate($user,'4321');
        $info = $service->credentials($user);
        $this->assertSame(['4321','4321'],array_column($info['countries'],'password'));
        $message = BotAccountMessages::created($user, 'https://panel.example.test/s/demo');
        [$summary, $credentials, $link] = explode(BotAccountMessages::DIVIDER, $message);
        $this->assertSame(1, substr_count($summary, 'نام کاربری'));
        $this->assertSame(1, substr_count($credentials, 'نام کاربری'));
        $this->assertStringContainsString('رمز عبور', $credentials);
        $this->assertStringContainsString('لینک اطلاعات اشتراک', $link);
        $this->assertSame($gateway->psk, $info['shared_psk']);
        $this->assertSame(1, substr_count($credentials, 'Secret (L2TP)'));
        $this->assertStringContainsString($gateway->psk, $credentials);
        $this->assertSame([$gateway->endpoint_host,'two.example.test'],array_column($info['countries'],'address'));
        DB::table('v2_user')->where('id',$user->id)->update(['device_limit'=>2,'speed_limit'=>15]);
        DB::table('speedbox_ipsec_accounts')->where('user_id',$user->id)->update(['online'=>1]);
        $policy = new \ReflectionMethod($service,'policy');
        $one = $policy->invoke($service,$gateway)['accounts'][0];
        $two = $policy->invoke($service,$second)['accounts'][0];
        $this->assertSame(2,$one['limit']+$two['limit']);
        $this->assertSame(15000,$one['speed_kbps']+$two['speed_kbps']);
        $this->assertSame($user->transfer_enable,$one['quota']+$two['quota']);
        DB::table('v2_user')->where('id',$user->id)->update(['device_limit'=>1]);
        $this->assertFalse($policy->invoke($service,$second)['accounts'][0]['banned']);
        $this->sustainedOverlap('ipsec',$user,$gateway->id,$second->id);
        $this->assertTrue($policy->invoke($service,$second)['accounts'][0]['banned']);
        $this->assertFalse($policy->invoke($service,$gateway)['accounts'][0]['banned']);

        $second->update(['psk' => $gateway->psk === '123456' ? '654321' : '123456']);
        $this->assertNull($service->credentials($user)['shared_psk']);
        $message = BotAccountMessages::created($user, 'https://panel.example.test/s/demo');
        $this->assertSame(2, substr_count($message, 'Secret (L2TP)'));
        $this->assertStringContainsString($gateway->psk, $message);
        $this->assertStringContainsString($second->psk, $message);
    }

    public function test_both_protocols_provision_private_credentials_and_use_the_portal(): void
    {
        $gateway = $this->gateway();
        $service = app(IpsecService::class);
        foreach (['ikev2' => 10, 'l2tp' => 20] as $protocol => $plan) {
            DB::table('v2_plan')->where('id', $plan)->update(['service_type' => $protocol, 'ipsec_instance_id' => $gateway->id]);
            $result = app(V2UserCreator::class)->createUsers('admin', $plan, 1, '1m');
            $this->assertSame([], $result['errors']);
            $user = DB::table('v2_user')->find($result['created'][0]['id']);
            $connection = $service->credentials($user);
            $this->assertTrue($connection['active']);
            $this->assertSame($protocol, $connection['type']);
            $this->assertSame($gateway->endpoint_host, $connection['remote_id']);
            $this->assertSame($gateway->psk, $connection['psk']);
            $this->assertMatchesRegularExpression('/^[0-9]{6}$/D', $connection['psk']);
            $this->assertSame(['ikev2', 'l2tp'], $connection['protocols']);
            $this->assertSame(\App\Services\AnyConnectService::displayUsername($user->email), $connection['username']);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{4}$/D', $connection['password']);
            $this->assertNotSame($connection['password'], IpsecAccount::findOrFail($user->id)->getRawOriginal('password'));
            $this->get('/s/'.$user->token)->assertOk()->assertSee($connection['address'])->assertSee($connection['username'])
                ->assertSeeInOrder(['در تنظیمات VPN دستگاه', 'آدرس سرور', 'Remote ID (IKEv2)', 'Secret (L2TP)'])
                ->assertDontSee('تنظیم اتصال در ویندوز');
            $this->assertStringContainsString(SubscriptionServiceType::label($protocol), BotAccountMessages::created($user, 'https://example.test'));
            $this->assertStringContainsString($connection['password'], BotAccountMessages::created($user, 'https://example.test'));
            $this->assertStringContainsString('Remote ID (IKEv2)', BotAccountMessages::created($user, 'https://example.test'));
            $service->provision($user);
            $this->assertSame($connection['password'], $service->credentials($user)['password']);
            $request = Request::create('/', 'POST', ['password' => 't3St']);
            $request->setUserResolver(fn () => DB::table('panel_users')->find(2));
            $response = app(\App\Http\Controllers\Api\IpsecAccountController::class)->rotate($request, $user->id, $service);
            $this->assertSame('t3St', $response->getData(true)['data']['password']);
            $this->assertSame('t3St', $service->credentials($user)['password']);
        }
        $this->assertSame(2, IpsecAccount::count());
        Queue::assertPushed(SyncIpsec::class);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['l2tp'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['ikev2'])]
    public function test_sync_counts_each_traffic_report_once_and_publishes_the_remaining_quota(string $protocol): void
    {
        $gateway = $this->gateway();
        DB::table('v2_plan')->where('id', 20)->update(['service_type' => $protocol, 'ipsec_instance_id' => $gateway->id]);
        $result = app(V2UserCreator::class)->createUsers('admin', 20, 1, '1m');
        $user = DB::table('v2_user')->find($result['created'][0]['id']);
        $ssh = \Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('upload')->times(5);
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input = null) use ($user) {
            if (str_starts_with($command, 'mktemp')) return '/tmp/speedbox-vpnhost.fixture';
            if ($input === null) return '';
            $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            if ($request['action'] === 'report') {
                return json_encode(['ok' => true, 'accounts' => [$user->id => ['up' => 50, 'down' => 20, 'online' => 1]]]);
            }
            $this->assertSame(2, $request['policy']['policy_version']);
            $this->assertArrayNotHasKey('valid_until', $request['policy']);
            $policy = $request['policy']['accounts'][0];
            $this->assertSame(['ikev2', 'l2tp'], $policy['protocols']);
            $this->assertSame(\App\Services\AnyConnectService::displayUsername($user->email), $policy['username']);
            $this->assertSame(50, $policy['up']);
            $this->assertSame(20, $policy['down']);
            $this->assertSame((int) $user->transfer_enable - 70, $policy['quota']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $policy['hash']);
            return '{"ok":true}';
        });
        $service = new IpsecService(new ManagedVpnHost($ssh));
        $this->assertTrue($service->synchronize($gateway->id));
        $this->assertTrue($service->synchronize($gateway->id));
        $this->assertDatabaseHas('v2_user', ['id' => $user->id, 'u' => 50, 'd' => 20]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>$user->id, 'u'=>50, 'd'=>20]);
        $this->assertDatabaseHas('speedbox_ipsec_accounts', ['user_id' => $user->id, 'online' => 0, 'uploaded'=>50, 'downloaded'=>20]);
        $this->assertDatabaseHas('speedbox_ipsec_instances', ['id' => $gateway->id, 'status' => 'ready']);
    }

    public function test_lightweight_presence_updates_and_clears_the_shared_count_without_charging_traffic(): void
    {
        $gateway = $this->gateway();
        DB::table('v2_plan')->where('id', 20)->update(['service_type' => 'l2tp', 'ipsec_instance_id' => $gateway->id]);
        $result = app(V2UserCreator::class)->createUsers('admin', 20, 1, '1m');
        $id = (int) $result['created'][0]['id'];
        // An unexpired lease can survive a move from V2Ray to IPsec.
        DB::table('speedbox_connection_leases')->insert([
            'user_id' => $id, 'node_id' => 1, 'source_ip' => '192.0.2.1',
            'lease_id' => str_repeat('a', 32), 'expires_at' => time() + 60,
        ]);
        $status = app(AccountOnlineStatus::class);
        $this->assertSame(['users' => 0, 'ips' => 0], $status->summary());
        $report = [$id => 2];
        $ssh = \Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('upload')->times(5);
        $ssh->shouldReceive('withinBudget')->with(18, \Mockery::type('callable'))
            ->andReturnUsing(static fn ($seconds, $callback) => $callback());
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input = null) use ($gateway, &$report) {
            if (str_starts_with($command, 'mktemp')) return '/tmp/speedbox-vpnhost.fixture';
            if ($input === null) return '';
            $this->assertSame(['action' => 'report_online', 'policy' => ['owner' => $gateway->owner_id]],
                json_decode($input, true, flags: JSON_THROW_ON_ERROR));
            $counts = $report ? ['l2tp'=>1, 'ikev2'=>1] : ['l2tp'=>0, 'ikev2'=>0];
            return json_encode(['ok' => true, 'online' => $report, 'protocol_counts'=>$counts, 'usage' => [array_key_first($report) ?: 1 => 125]], JSON_THROW_ON_ERROR);
        });

        $presence = new ManagedVpnOnline(new ManagedVpnHost($ssh), new WireGuardRemote($ssh));
        $presence->refresh('ipsec', $gateway->id);
        $this->assertDatabaseHas('speedbox_ipsec_accounts', ['user_id' => $id, 'online' => 2, 'uploaded' => 0, 'downloaded' => 0]);
        $this->assertSame([$id => 2], $status->counts([$id]));
        $entry = app(IpsecController::class)->index()->getData(true)['data'][0];
        $this->assertSame(['ikev2'=>4000, 'l2tp'=>4000], $entry['capacity']);
        $this->assertSame(['ikev2'=>1, 'l2tp'=>1], $entry['connections']);
        $accounts = DB::table('v2_user')->where('id', $id)->get();
        $row = $status->onlineRows($accounts)[0];
        $this->assertSame(125, $row['usage_bytes']);
        $this->assertSame(2, $row['online_count']);
        $gateway->update(['status'=>'failed', 'last_synced_at'=>now()->subHour()]);
        $this->assertSame(2, $status->onlineRows($accounts)[0]['online_count']);
        $this->assertTrue(app(IpsecService::class)->credentials($accounts->first())['active']);
        $this->assertFalse($gateway->isReady('l2tp'));
        $gateway->update(['status'=>'ready']);
        $this->assertSame(0, (int) DB::table('v2_user')->where('id',$id)->value('u'));
        $this->assertSame(['users' => 1, 'ips' => 2], $status->summary());
        $report = [$id => 'invalid'];
        try {
            $presence->refresh('ipsec', $gateway->id);
            $this->fail('Invalid snapshot must not clear current presence.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Invalid VPN presence entry.', $error->getMessage());
        }
        $this->assertDatabaseHas('speedbox_ipsec_accounts', ['user_id' => $id, 'online' => 2]);
        $report = [];
        $presence->refresh('ipsec', $gateway->id);
        $this->assertDatabaseHas('speedbox_ipsec_accounts', ['user_id' => $id, 'online' => 0, 'uploaded' => 0, 'downloaded' => 0]);
        $this->assertSame([], $status->counts([$id]));
        $this->assertSame(['users' => 0, 'ips' => 0], $status->summary());
        $this->assertTrue($gateway->fresh()->last_synced_at->equalTo($gateway->last_synced_at));
    }

    public function test_setup_ignores_legacy_routing_fields_and_keeps_certificate_credentials_private(): void
    {
        $exit = ManagedServer::create(['name' => 'Exit', 'host' => '198.51.100.12']);
        $entry = ManagedServer::create(['name' => 'Ingress', 'host' => '203.0.113.14']);
        $tunnel = ServerTunnel::create([
            'name' => 'Test relay', 'remote_name' => 'sb-test-relay', 'foreign_server_id' => $exit->id,
            'iran_server_id' => $entry->id, 'engine' => 'backpack', 'kind' => 'reverse', 'transport' => 'wss',
            'orientation' => 'normal', 'subnet' => 12, 'secret' => 'test-secret', 'status' => 'connected',
            'settings' => [
                'public_host' => 'ipsec.example.test', 'accept_udp' => true, 'preserve_client_ip' => false,
                'mappings' => [['public_port' => 500, 'target_port' => 500], ['public_port' => 4500, 'target_port' => 4500]],
            ],
        ]);
        $response = app(IpsecController::class)->save(Request::create('/', 'POST', [
            'name' => 'Automatic setup', 'managed_server_id' => $exit->id,
            'route_mode' => 'tunnel', 'tunnel_id' => $tunnel->id, 'listen_ip' => '127.0.0.1',
            'endpoint_host' => 'unrelated.example.test', 'protocols' => ['ikev2', 'l2tp'],
            'certificate' => ['mode' => 'dns', 'dns_provider' => 'cloudflare', 'dns_env' => ['CLOUDFLARE_DNS_API_TOKEN' => 'test-panel-secret']],
        ]), app(IpsecService::class));
        $data = $response->getData(true)['data'];
        $this->assertSame('unrelated.example.test', $data['endpoint_host']);
        foreach (['route_mode', 'tunnel_id', 'listen_ip'] as $field) {
            $this->assertArrayNotHasKey($field, $data);
        }
        $this->assertSame(['1.1.1.1', '8.8.8.8'], $data['dns']);
        $this->assertSame('10.96.0.0/20', $data['ike_network']);
        $this->assertSame('10.96.16.0/20', $data['l2tp_network']);
        $this->assertSame('dns', $data['certificate']['mode']);
        $this->assertStringNotContainsString('test-panel-secret', $response->getContent());
        $instance = IpsecInstance::findOrFail($data['id']);
        $this->assertNull($instance->tunnel_id);
        $this->assertStringNotContainsString('test-panel-secret', $instance->getRawOriginal('certificate_config'));
    }

    public function test_sync_applies_both_protocols_with_no_tunnel_or_dns_dependency(): void
    {
        $instance = $this->gateway();
        $entry = ManagedServer::create(['name' => 'Ingress', 'host' => '203.0.113.14']);
        $tunnel = ServerTunnel::create([
            'name' => 'New UDP relay', 'remote_name' => 'sb-new-ipsec-relay', 'foreign_server_id' => $instance->managed_server_id,
            'iran_server_id' => $entry->id, 'engine' => 'backpack', 'kind' => 'reverse', 'transport' => 'wss',
            'orientation' => 'normal', 'subnet' => 12, 'secret' => 'test-secret', 'status' => 'connected',
            'settings' => [
                'public_host' => 'another-ingress.example.test', 'accept_udp' => true, 'preserve_client_ip' => false,
                'mappings' => [['public_port' => 500, 'target_port' => 500], ['public_port' => 4500, 'target_port' => 4500]],
            ],
        ]);
        $instance->update(['route_mode' => 'tunnel', 'tunnel_id' => $tunnel->id, 'listen_ip' => '127.0.0.1']);
        $ssh = \Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('upload')->times(5);
        $attempts = 0;
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input = null) use (&$attempts) {
            if (str_starts_with($command, 'mktemp')) return '/tmp/speedbox-vpnhost.fixture';
            if ($input === null) return '';
            $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            if ($request['action'] === 'report') return '{"ok":true,"accounts":{}}';
            $this->assertSame('apply', $request['action']);
            foreach (['ikev2', 'l2tp'] as $protocol) {
                $this->assertArrayNotHasKey('path', $request['policy'][$protocol]);
                $this->assertArrayNotHasKey('listen', $request['policy'][$protocol]);
            }
            return ++$attempts === 1 ? '{"ok":false}' : '{"ok":true}';
        });
        $service = new IpsecService(new ManagedVpnHost($ssh));
        $this->assertTrue($service->synchronize($instance->id));
        $this->assertDatabaseHas('speedbox_ipsec_instances', ['id' => $instance->id, 'tunnel_id' => $tunnel->id, 'status' => 'failed']);
        $this->assertTrue($service->synchronize($instance->id));
        $this->assertDatabaseHas('speedbox_ipsec_instances', ['id' => $instance->id, 'tunnel_id' => $tunnel->id, 'status' => 'ready']);
    }

    public function test_service_deletion_stops_the_gateway_before_removing_accounting(): void
    {
        $gateway = $this->gateway();
        VpnOperation::where('service_type', 'ipsec')->update(['status'=>'succeeded']);
        $requests = [];
        $ssh = \Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('upload')->zeroOrMoreTimes();
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input = null) use (&$requests) {
            if (str_starts_with($command, 'mktemp')) return '/tmp/speedbox-vpnhost.fixture';
            if ($input === null) return '';
            $requests[] = json_decode($input, true, flags: JSON_THROW_ON_ERROR)['action'];
            return '{"ok":true,"stopped":true,"accounts":{}}';
        });
        $this->app->instance(SshExecutor::class, $ssh);
        $service = app(IpsecService::class);
        app(IpsecController::class)->destroy($gateway->id, $service, app(\App\Services\VpnServiceRetirement::class));
        $service->synchronize($gateway->id);
        $this->assertSame(['stop','remove'], $requests);
        $this->assertNull($gateway->fresh());
    }

    public function test_ipsec_deletion_defers_unreachable_hosts(): void
    {
        $i=$this->gateway();
        VpnOperation::where('service_type','ipsec')->update(['status'=>'succeeded']);

        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($seconds, $callback) => $callback());
        $ssh->shouldReceive('run')->atLeast()->once()->andThrow(new \RuntimeException('No route to host',1001));
        $this->app->instance(\App\Services\SshExecutor::class,$ssh);

        $service=app(IpsecService::class);
        app(IpsecController::class)->destroy($i->id,$service,app(\App\Services\VpnServiceRetirement::class));
        $service->synchronize($i->id);
        $this->assertNull($i->fresh());
        $this->assertSame(1, DB::table('speedbox_vpn_cleanup')->count());
    }

}
