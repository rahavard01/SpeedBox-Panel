<?php

namespace Tests\Feature;

use App\Models\{ManagedServer, OpenVpnInstance, OpenVpnProfile};
use App\Services\{AccountOnlineStatus, BotAccountMessages, OpenVpnService, SubscriptionServiceType, TransactionServiceSnapshot};
use Illuminate\Support\Facades\{DB, Http, Queue};
use Illuminate\Support\Str;

final class OpenVpnSubscriptionsTest extends ReservationTestCase
{
    private OpenVpnInstance $pool;
    private object $account;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_15_000002_defer_vpn_cleanup.php'))->up();
        (require database_path('migrations/2026_10_08_000001_create_speedbox_infrastructure_tables.php'))->up();
        foreach (['000001_add_anyconnect_service','000002_add_anyconnect_certificate_settings','000003_create_speedbox_vpn_operations'] as $migration) {
            (require database_path("migrations/2026_11_24_{$migration}.php"))->up();
        }
        (require database_path('migrations/2026_11_25_000001_create_openvpn_service.php'))->up();
        (require database_path('migrations/2026_10_10_000003_create_connection_admission_leases.php'))->up();
        (require database_path('migrations/2026_11_25_000002_add_vpn_transfer_context.php'))->up();
        (require database_path('migrations/2026_12_03_000001_add_wireguard_peer_activity.php'))->up();
        (require database_path('migrations/2026_12_13_000001_openvpn_local_sessions.php'))->up();
        (require database_path('migrations/2026_12_19_000002_vpn_countries.php'))->up();
        Queue::fake();
        $manager = app(\App\Http\Controllers\Api\Admin\OpenVpnController::class);
        $service = app(OpenVpnService::class);
        $hosts = collect(['First','Second','Ingress'])->map(fn($name) => ManagedServer::create([
            'name'=>$name,'host'=>strtolower($name).'.example.test','ssh_port'=>22,'ssh_user'=>'root','auth_type'=>'password',
        ]));
        $this->pool = OpenVpnInstance::findOrFail($manager->save(\Illuminate\Http\Request::create('/','POST',[
            'name'=>'Fixture OpenVPN','endpoint_host'=>'vpn.example.test','backup_host'=>'reserve.example.test',
            'port'=>1194,'protocol'=>'udp','dns'=>['1.1.1.1'],'nodes'=>[
                ['managed_server_id'=>$hosts[0]->id],
                ['managed_server_id'=>$hosts[1]->id,'ingress_server_id'=>$hosts[2]->id],
            ],
        ]),$service)->getData(true)['data']['id']);
        $this->pool->update(['status'=>'ready']);
        $this->pool->nodes()->update(['last_seen_at'=>now()]);
        DB::table('v2_plan')->whereIn('id',[10,20])->update(['service_type'=>'openvpn','openvpn_instance_id'=>$this->pool->id]);
        DB::table('panel_tariff_groups')->where('id',1)->update(['service_type'=>'openvpn']);
        DB::table('v2_user')->insert([
            'id'=>100,'email'=>'alice@rep.com','password'=>'fixture','uuid'=>(string)Str::uuid(),'token'=>str_repeat('a',32),
            'plan_id'=>10,'group_id'=>0,'service_type'=>'openvpn','openvpn_instance_id'=>$this->pool->id,'device_limit'=>2,
            'u'=>0,'d'=>0,'transfer_enable'=>1000,'expired_at'=>time()+3600,'account_group_type'=>'time',
            'account_tariff_group_id'=>1,'account_plan_key'=>'1m','created_at'=>time(),'updated_at'=>time(),
        ]);
        $this->account = DB::table('v2_user')->find(100);
    }

    public function test_country_bot_buttons_are_bound_to_the_chat_account_and_entitlement(): void
    {
        $second = $this->pool->replicate();
        $second->fill(['owner_id'=>(string)Str::uuid(),'name'=>'🇹🇷 ترکیه','endpoint_host'=>'tr.example.test','backup_host'=>null])->save();
        $this->pool->update(['name'=>'🇩🇪 آلمان']);
        $node = $this->pool->nodes()->orderByDesc('id')->first();
        $node->update(['instance_id'=>$second->id]);
        $first = $this->pool->nodes()->first();
        $ids = [$this->pool->id,$second->id];
        DB::table('v2_user')->where('id',100)->update(['vpn_countries'=>json_encode($ids)]);
        $user = DB::table('v2_user')->find(100);
        $http = \Illuminate\Support\Facades\Http::class;
        $http::fake(['*'=>$http::response(['ok'=>true,'result'=>['message_id'=>4]])]);
        $bot = new \App\Services\UserBot\UserBotTelegram('fixture');
        $bot->sendAccount('123',$user,'','اطلاعات',null);
        $menu = $http::recorded()->last()[0]['reply_markup']['inline_keyboard'];
        $this->assertSame('🇹🇷 ترکیه',$menu[0][1]['text']);
        $button = $menu[0][1]['callback_data'];
        $this->assertSame(0,OpenVpnProfile::count());
        $bot->countryCallback('125','125',$button,'fake',4);
        $bot->countryCallback('123','125',$button,'fake',4);
        $this->assertSame(0,OpenVpnProfile::count());
        $bot->countryCallback('123','123',$button,'good',4);
        $this->assertSame(2,OpenVpnProfile::where('instance_id',$second->id)->count());
        $documents = fn ()=>$http::recorded(fn ($request)=>str_ends_with($request->url(),'/sendDocument'))->count();
        $this->assertSame(2,$documents());
        DB::table('v2_user')->where('id',100)->update(['vpn_countries'=>null]);
        $bot->countryCallback('123','123',$button,'expired',4);
        $this->assertSame(2,$documents());
    }

    public function test_country_selection_is_lazy_isolated_and_repeatable(): void
    {
        $second = $this->pool->replicate();
        $second->fill(['owner_id'=>(string)Str::uuid(),'name'=>'🇹🇷 ترکیه','endpoint_host'=>'tr.example.test','backup_host'=>null])->save();
        $this->pool->update(['name'=>'🇩🇪 آلمان']);
        $node = $this->pool->nodes()->orderByDesc('id')->first();
        $node->update(['instance_id'=>$second->id]);
        $first = $this->pool->nodes()->first();
        $ids = [$this->pool->id,$second->id];
        DB::table('v2_user')->where('id',100)->update(['vpn_countries'=>json_encode($ids)]);
        $user = DB::table('v2_user')->find(100);
        $url = '/s/'.$user->token;
        $this->get($url)->assertOk()->assertSee('ترکیه');
        $this->assertSame(0,OpenVpnProfile::count());
        $this->get($url.'?country=99999')->assertNotFound();
        $this->get($url.'?country='.$second->id)->assertOk();
        $keys = OpenVpnProfile::orderBy('id')->pluck('identity')->all();
        $this->assertCount(2,$keys);
        $this->get($url.'?country='.$second->id)->assertOk();
        $this->assertSame($keys,OpenVpnProfile::orderBy('id')->pluck('identity')->all());
        $service = app(OpenVpnService::class);
        $de = $service->profiles($user);
        $tr = $service->profiles(\App\Services\VpnCountries::choose($user,$second->id));
        $this->assertSame(4,OpenVpnProfile::count());
        $this->assertSame('alice-rep-TR-1.ovpn',$service->filename($user,$tr[0]));
        $this->assertStringContainsString('tr.example.test',$service->configuration($user,$tr[0]));
        $send = fn($host,$data) => $this->postJson('/api/openvpn/runtime/'.$host->id,['events'=>[$data]],
            ['Authorization'=>'Bearer '.$host->material['token']])->assertOk()->json('data.'.$data['session']);
        $connect = fn($p) => ['kind'=>'connect','session'=>(string)Str::uuid(),'identity'=>$p->identity,'up'=>0,'down'=>0];
        $a = $connect($de[0]);
        $b = $connect($tr[0]);
        $this->assertTrue($send($first,$a)['allowed']);
        $this->assertTrue($send($node,$b)['allowed']);
        $third = $connect($tr[1]);
        $this->assertSame(['allowed'=>false,'reason'=>'duplicate'],$send($node,$third));
        $this->assertSame([100=>2],app(AccountOnlineStatus::class)->counts([100]));
        foreach ([[$first,$a],[$node,$b]] as [$host,$event]) {
            $sample = array_replace($event,['kind'=>'usage','up'=>10,'down'=>12]);
            $send($host,$sample);
            $send($host,$sample);
        }
        $this->assertEquals(24,DB::table('v2_user')->find(100)->d);
        $send($node,array_replace($b,['kind'=>'close','up'=>10,'down'=>12]));
        $this->assertTrue($send($node,$third)['allowed']);
        $plan = DB::table('v2_plan')->find(10);
        DB::transaction(fn()=>\App\Services\VpnCountries::apply($plan,[$second->id]));
        $this->assertFalse($send($first,array_replace($a,['kind'=>'usage','up'=>17,'down'=>12]))['allowed']);
        $this->assertEquals(27,DB::table('v2_user')->find(100)->u);
        $this->assertSame($keys,OpenVpnProfile::orderBy('id')->pluck('identity')->all());
    }

    public function test_single_slot_switch_waits_for_close_and_charges_late_bytes_once(): void
    {
        $second = $this->pool->replicate();
        $second->fill(['owner_id'=>(string)Str::uuid(),'name'=>'TR','endpoint_host'=>'tr.example.test','backup_host'=>null])->save();
        $node = $this->pool->nodes()->orderByDesc('id')->first();
        $node->update(['instance_id'=>$second->id]);
        $first = $this->pool->nodes()->first();
        DB::table('v2_user')->where('id',100)->update(['device_limit'=>1,
            'vpn_countries'=>json_encode([$this->pool->id,$second->id])]);
        $user = DB::table('v2_user')->find(100);
        $service = app(OpenVpnService::class);
        $connect = fn($p) => ['kind'=>'connect','session'=>(string)Str::uuid(),'identity'=>$p->identity,'up'=>0,'down'=>0,'serial'=>1];
        $a = $connect($service->profiles($user)[0]);
        $b = $connect($service->profiles(\App\Services\VpnCountries::choose($user,$second->id))[0]);
        $send = fn($host,$data) => $this->postJson('/api/openvpn/runtime/'.$host->id,['events'=>[$data]],
            ['Authorization'=>'Bearer '.$host->material['token']])->assertOk()->json('data.'.$data['session']);
        $this->assertTrue($send($first,$a)['allowed']);
        $this->assertSame('duplicate',$send($node,$b)['reason']);
        $this->assertSame(1,DB::table('speedbox_openvpn_sessions')->whereNull('closed_at')->count());
        $close = array_replace($a,['kind'=>'close','up'=>123,'down'=>456,'serial'=>2]);
        $send($first,$close);
        $this->assertTrue($send($node,$b)['allowed']);
        $send($first,$close);
        $this->assertSame(1,DB::table('speedbox_openvpn_sessions')->whereNull('closed_at')->count());
        $this->assertDatabaseHas('v2_user',['id'=>100,'u'=>$user->u+123,'d'=>$user->d+456]);
    }

    public function test_profiles_use_stable_domains_and_independent_certificates(): void
    {
        $service = app(OpenVpnService::class);
        [$a,$b] = $service->profiles($this->account)->all();
        [$first,$second] = [$service->configuration($this->account,$a),$service->configuration($this->account,$b)];
        $this->assertStringContainsString("remote vpn.example.test 1194 udp\nremote reserve.example.test 1194 udp",$first);
        $this->assertStringNotContainsString('auth-user-pass',$first);
        $this->assertNotSame($a->material['key'],$b->material['key']);
        $this->assertSame(1,openssl_x509_verify($a->material['cert'],$this->pool->pki['cert']));
        $this->assertStringNotContainsString('BEGIN PRIVATE KEY',$a->getRawOriginal('material'));
        $this->pool->nodes()->whereNotNull('ingress_server_id')->update(['desired'=>false]);
        $this->assertSame($first,$service->configuration($this->account,$a));
        $service->rotate($this->account,$a->id);
        $this->assertNotSame($first,$service->configuration($this->account,$a->fresh()));
        $this->assertSame($second,$service->configuration($this->account,$b->fresh()));
        $this->assertTrue(SubscriptionServiceType::available($this->account));
        $this->assertFalse(SubscriptionServiceType::sameServer($this->account,(object)['service_type'=>'openvpn','openvpn_instance_id'=>999]));
        $this->assertStringContainsString('<b>OpenVPN</b>',BotAccountMessages::created($this->account,'https://example.test/sub'));
        $entry = (object)['meta'=>'{"service_type":"openvpn","account_count":2}'];
        app(TransactionServiceSnapshot::class)->attach([$entry]);
        $this->assertSame('openvpn',$entry->service_type);
        $this->assertSame(2,$entry->account_count);
    }

    public function test_openvpn_session_key_is_shared_only_by_the_pools_exits(): void
    {
        $ssh = $this->transferSsh();
        config(['app.url' => 'https://panel.example.test']);
        $service = app(OpenVpnService::class);
        $profile = $service->profiles($this->account)->first();
        $file = $service->configuration($this->account, $profile);
        $service->synchronize($this->pool->id);
        $keys = [];
        foreach ($ssh->requests as $request) {
            $policy = $request['policy'];
            if ($request['action'] !== 'install') {
                $this->assertArrayNotHasKey('session_key', $policy);
                continue;
            }
            $this->assertNotSame($policy['key'], $this->pool->pki['key']);
            $keys[] = $policy['session_key'];
        }
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
        $lines = explode("\n", trim($keys[0]));
        $this->assertSame('-----BEGIN OpenVPN auth-token server key-----', array_shift($lines));
        $this->assertSame('-----END OpenVPN auth-token server key-----', array_pop($lines));
        $this->assertSame(128, strlen(base64_decode(implode('', $lines), true)));
        $this->assertStringNotContainsString($lines[0], $file);
        $this->assertSame($file, $service->configuration($this->account, $profile));
    }

    public function test_runtime_reserves_device_across_hosts_and_accounts_for_each_sample_once(): void
    {
        [$a] = app(OpenVpnService::class)->profiles($this->account)->all();
        [$first,$second] = $this->pool->nodes()->get()->all();
        $event = ['kind'=>'connect','session'=>(string)Str::uuid(),'identity'=>$a->identity,'up'=>0,'down'=>0];
        $send = fn($host,$data) => $this->postJson('/api/openvpn/runtime/'.$host->id,['events'=>[$data]],
            ['Authorization'=>'Bearer '.$host->material['token']])->assertOk()->json('data.'.$data['session']);
        $this->postJson('/api/openvpn/runtime/'.$first->id,['events'=>[$event]])->assertForbidden();
        $this->assertTrue($send($first,$event)['allowed']);
        $copy = array_replace($event,['session'=>(string)Str::uuid()]);
        $this->assertFalse($send($second,$copy)['allowed']);
        $sample = array_replace($event,['kind'=>'usage','up'=>20,'down'=>50]);
        $this->assertTrue($send($first,$sample)['allowed']);
        $this->assertTrue($send($first,$sample)['allowed']);
        $this->assertEquals(20,DB::table('v2_user')->where('id',100)->value('u'));
        $this->assertEquals(50,DB::table('v2_user')->where('id',100)->value('d'));
        $this->assertSame([100=>1],app(AccountOnlineStatus::class)->counts([100]));
        $send($first,array_replace($sample,['kind'=>'close']));
        $this->assertTrue($send($second,$copy)['allowed']);
        app(OpenVpnService::class)->rotate($this->account,$a->id);
        $this->assertFalse($send($second,array_replace($copy,['kind'=>'usage','down'=>10]))['allowed']);
        $this->assertEquals(60,DB::table('v2_user')->where('id',100)->value('d'));
        $this->assertSame([],app(AccountOnlineStatus::class)->counts([100]));
    }

    public function test_openvpn_can_switch_an_existing_exit_from_direct_to_tunnel(): void
    {
        $ssh = $this->transferSsh();
        $manager = app(\App\Http\Controllers\Api\Admin\OpenVpnController::class);
        $service = app(OpenVpnService::class);
        $old = $this->pool->nodes()->whereNull('ingress_server_id')->firstOrFail();
        $profile = $service->profiles($this->account)->first();
        $configuration = $service->configuration($this->account, $profile);
        $this->finishSetupOperation();
        $ingress = ManagedServer::create([
            'name' => 'New entry', 'host' => 'new-entry.example.test', 'ssh_port' => 22, 'ssh_user' => 'root', 'auth_type' => 'password',
        ]);
        $manager->save(\Illuminate\Http\Request::create('/', 'PUT', [
            'name' => $this->pool->name, 'endpoint_host' => $this->pool->endpoint_host, 'backup_host' => $this->pool->backup_host,
            'port' => 1194, 'protocol' => 'udp', 'dns' => ['1.1.1.1'],
            'nodes' => [['managed_server_id' => $old->managed_server_id, 'ingress_server_id' => $ingress->id]],
        ]), $service, $this->pool->id);
        $this->assertTrue($old->fresh()->desired);
        $this->assertCount(1, $this->pool->nodes()->where('desired', false)->get());
        config(['app.url' => 'https://panel.example.test']);
        $service->transferDestinations($this->pool->id);
        $this->assertSame('succeeded', \App\Models\VpnOperation::latest('id')->first()->status);
        $this->assertEquals($ingress->id, $this->pool->nodes()->sole()->ingress_server_id);
        $this->assertSame($configuration, $service->configuration($this->account, $profile));
        $actions = array_column($ssh->requests, 'action');
        $this->assertLessThan(array_search('install', $actions, true), array_search('stop', $actions, true));
    }

    public function test_management_counts_online_accounts_once_and_drops_closed_devices_immediately(): void
    {
        $controller = app(\App\Http\Controllers\Api\Admin\OpenVpnController::class);
        $presence = app(AccountOnlineStatus::class);
        $counts = fn () => $controller->index($presence)->getData(true)['data'][0];
        $this->assertSame(1, $counts()['accounts_count']);
        $this->assertSame(0, $counts()['users_online']);

        $profiles = app(OpenVpnService::class)->profiles($this->account)->values();
        $nodes = $this->pool->nodes()->orderBy('id')->get();
        $events = $profiles->map(fn ($profile) => [
            'kind' => 'connect', 'session' => (string) Str::uuid(),
            'identity' => $profile->identity, 'up' => 0, 'down' => 0,
        ]);
        $send = function (int $index, array $new) use ($nodes, $events) {
            $node = $nodes[$index];
            $event = array_replace($events[$index], $new);
            return $this->postJson('/api/openvpn/runtime/'.$node->id, ['events' => [$event]],
                ['Authorization' => 'Bearer '.$node->material['token']])->assertOk()->json('data.'.$event['session']);
        };

        $this->assertTrue($send(0, [])['allowed']);
        $this->assertTrue($send(1, [])['allowed']);
        $this->assertSame(1, $counts()['users_online']);
        $this->assertSame([100 => 2], $presence->counts([100]));
        $this->assertSame(['users' => 1, 'ips' => 2], $presence->summary('rep'));
        $this->assertSame(['users' => 0, 'ips' => 0], $presence->summary('other'));

        $this->assertFalse($send(0, ['kind' => 'close', 'up' => 16])['allowed']);
        $this->assertSame(1, $counts()['users_online']);
        $this->assertSame([100 => 1], $presence->counts([100]));
        $this->assertSame(['users' => 1, 'ips' => 1], $presence->summary());
        $this->assertFalse($send(1, ['kind' => 'close'])['allowed']);
        $this->assertSame(0, $counts()['users_online']);
        $this->assertSame([], $presence->counts([100]));
        $this->assertFalse($send(0, ['kind' => 'usage', 'up' => 16])['allowed']);
        $this->assertEquals(16, DB::table('v2_user')->where('id', 100)->value('u'));
        $this->assertSame(0, $counts()['users_online']);
    }

    public function test_wireguard_move_keeps_the_existing_identity_and_rolls_back_a_failed_activation(): void
    {
        $ssh = $this->transferSsh();
        $ssh->failTargetActivation = true;
        [$old, $new] = ManagedServer::limit(2)->get()->all();
        $instance = \App\Models\WireGuardInstance::create([
            'name' => 'WG fixture', 'managed_server_id' => $old->id, 'mode' => 'direct', 'network' => '10.100.2.0/24',
            'endpoint_host' => 'wire.example.test', 'endpoint_port' => 51820, 'listen_port' => 51820,
            'interface' => 'sbw10000000001', 'public_key' => $ssh->public, 'dns' => ['1.1.1.1'], 'mtu' => 1300,
            'enabled' => true, 'status' => 'ready',
        ]);
        $controller = app(\App\Http\Controllers\Api\Admin\WireGuardController::class);
        $request = \Illuminate\Http\Request::create('/', 'PUT', [
            'name' => $instance->name, 'managed_server_id' => $new->id, 'mode' => 'direct', 'network' => $instance->network,
            'endpoint_host' => $instance->endpoint_host, 'endpoint_port' => 51820, 'listen_port' => 51820, 'mtu' => 1300, 'dns' => ['1.1.1.1'],
        ]);
        $controller->save($request, $instance->id);
        $operation = \App\Models\VpnOperation::latest('id')->first();
        $this->assertSame('transfer', $operation->action);
        $this->assertEquals($old->id, $instance->fresh()->managed_server_id);
        $service = app(\App\Services\VpnTransferService::class);
        $this->assertTrue($service->execute($operation->id));
        $this->assertSame('failed', $operation->fresh()->status);
        $this->assertEquals($old->id, $instance->fresh()->managed_server_id);

        $ssh->failTargetActivation = false;
        $controller->save($request, $instance->id);
        $operation = \App\Models\VpnOperation::latest('id')->first();
        $this->assertTrue($service->execute($operation->id));
        $this->assertSame('succeeded', $operation->fresh()->status);
        $instance->refresh();
        $this->assertEquals($new->id, $instance->managed_server_id);
        $this->assertSame('wire.example.test', $instance->endpoint_host);
        $this->assertSame($ssh->public, $instance->public_key);
        $this->assertSame(['dns' => ['domains' => ['wire.example.test'], 'hosts' => [$new->host]]], $operation->fresh()->transfer_context);
        $this->assertNotEmpty(array_filter($ssh->requests, fn ($request) => ($request['transfer']['private'] ?? null) === $ssh->private));
    }

    public function test_wireguard_automatically_recovers_the_backed_up_identity_when_the_origin_is_unreachable(): void
    {
        \Illuminate\Support\Facades\Schema::table('speedbox_wireguard_instances', fn ($table) => $table->text('recovery_key')->nullable());
        $ssh = $this->transferSsh();
        [$old, $new] = ManagedServer::orderBy('id')->limit(2)->get()->all();
        $ssh->unreachableHost = $old->host;
        $instance = \App\Models\WireGuardInstance::create([
            'name' => 'WG recovery fixture', 'managed_server_id' => $old->id, 'mode' => 'direct', 'network' => '10.100.2.0/24',
            'endpoint_host' => 'wire.example.test', 'endpoint_port' => 51820, 'listen_port' => 51820,
            'interface' => 'sbw10000000002', 'public_key' => $ssh->public,
            'dns' => ['1.1.1.1'], 'mtu' => 1300, 'enabled' => true, 'status' => 'failed',
        ]);
        $instance->recovery_key = $ssh->private;
        $instance->save();
        app(\App\Http\Controllers\Api\Admin\WireGuardController::class)->save(\Illuminate\Http\Request::create('/', 'PUT', [
            'name' => $instance->name, 'managed_server_id' => $new->id, 'mode' => 'direct', 'network' => $instance->network,
            'endpoint_host' => $instance->endpoint_host, 'endpoint_port' => 51820, 'listen_port' => 51820,
            'mtu' => 1300, 'dns' => ['1.1.1.1'],
        ]), $instance->id);

        $this->assertTrue(hash_equals($ssh->private, (string) $instance->fresh()->recovery_key));
        $operation = \App\Models\VpnOperation::latest('id')->first();
        $this->assertTrue(app(\App\Services\VpnTransferService::class)->execute($operation->id));
        $this->assertSame('succeeded', $operation->fresh()->status);
        $this->assertSame(['status'], collect($ssh->requests)->where('server', $old->host)->pluck('action')->all());
        $this->assertSame($new->id, $instance->fresh()->managed_server_id);
        $this->assertSame($ssh->public, $instance->fresh()->public_key);
        $this->assertSame($ssh->private, collect($ssh->requests)->firstWhere('action', 'move_prepare')['transfer']['private']);
        $this->assertArrayNotHasKey('recovery_key', $instance->fresh()->toArray());
        $pending = DB::table('speedbox_vpn_cleanup')->sole();
        $instance->refresh()->update(['managed_server_id' => $old->id]);
        $ssh->unreachableHost = null;
        \App\Services\VpnCleanup::retry($pending->id);
        $this->assertSame(0, DB::table('speedbox_vpn_cleanup')->count());
        $this->assertSame(['status'], collect($ssh->requests)->where('server', $old->host)->pluck('action')->all());
    }

    public function test_anyconnect_edit_reuses_the_existing_certificate_on_the_new_host(): void
    {
        $ssh = $this->transferSsh();
        [$old, $new] = ManagedServer::limit(2)->get()->all();
        $instance = \App\Models\AnyConnectInstance::create([
            'name' => 'AC fixture', 'owner_id' => (string) Str::uuid(), 'radius_secret' => str_repeat('c', 64),
            'managed_server_id' => $old->id, 'network' => '10.101.2.0/24', 'endpoint_host' => 'ac.example.test',
            'endpoint_port' => 443, 'listen_port' => 443, 'dns' => ['1.1.1.1'], 'mtu' => 1300,
            'enabled' => true, 'status' => 'ready', 'last_synced_at' => now(),
        ]);
        $controller = app(\App\Http\Controllers\Api\Admin\AnyConnectController::class);
        $controller->update(\Illuminate\Http\Request::create('/', 'PUT', [
            'name' => $instance->name, 'managed_server_id' => $new->id, 'ingress_server_id' => null,
            'dns' => ['1.1.1.1'], 'mtu' => 1300,
        ]), $instance);
        $operation = \App\Models\VpnOperation::latest('id')->first();
        $this->assertTrue(app(\App\Services\VpnTransferService::class)->execute($operation->id));
        $this->assertSame('succeeded', $operation->fresh()->status);
        $this->assertEquals($new->id, $instance->fresh()->managed_server_id);
        $this->assertSame('ac.example.test', $instance->fresh()->endpoint_host);
        $certificate = collect($ssh->requests)->firstWhere('action', 'prepare_certificate');
        $this->assertSame('fixture certificate', $certificate['policy']['certificate']['cert_content']);
        $this->assertSame('fixture key', $certificate['policy']['certificate']['key_content']);
    }

    public function test_openvpn_automatically_transfers_away_from_an_unreachable_host(): void
    {
        $ssh = $this->transferSsh();
        $this->finishSetupOperation();
        config(['app.url' => 'https://panel.example.test']);
        $old = $this->pool->nodes()->whereNull('ingress_server_id')->firstOrFail();
        $reserve = $this->pool->nodes()->whereNotNull('ingress_server_id')->firstOrFail();
        $ssh->unreachableHost = $old->server->host;
        $new = ManagedServer::create([
            'name' => 'New exit', 'host' => 'new-exit.example.test', 'ssh_port' => 22,
            'ssh_user' => 'root', 'auth_type' => 'password',
        ]);
        $service = app(OpenVpnService::class);
        $profile = $service->profiles($this->account)->first();
        $configuration = $service->configuration($this->account, $profile);
        app(\App\Http\Controllers\Api\Admin\OpenVpnController::class)->save(
            \Illuminate\Http\Request::create('/', 'PUT', [
                'name' => $this->pool->name, 'endpoint_host' => $this->pool->endpoint_host,
                'backup_host' => $this->pool->backup_host, 'port' => 1194, 'protocol' => 'udp',
                'dns' => ['1.1.1.1'], 'nodes' => [
                    ['managed_server_id' => $new->id],
                    ['managed_server_id' => $reserve->managed_server_id, 'ingress_server_id' => $reserve->ingress_server_id],
                ],
            ]), $service, $this->pool->id,
        );
        $service->transferDestinations($this->pool->id);
        $this->assertSame('succeeded', \App\Models\VpnOperation::latest('id')->first()->status);
        $this->assertFalse($this->pool->nodes()->whereKey($old->id)->exists());
        $this->assertTrue($this->pool->nodes()->where('managed_server_id', $new->id)->where('desired', true)->exists());
        $this->assertSame($configuration, $service->configuration($this->account, $profile));
        $this->assertSame(['stop'], collect($ssh->requests)->where('server', $ssh->unreachableHost)->pluck('action')->all());
        $ssh->unreachableHost = null;
        $pending = DB::table('speedbox_vpn_cleanup')->sole();
        \App\Services\VpnCleanup::retry($pending->id);
        $request = collect($ssh->requests)->last();
        $this->assertSame('remove', $request['action']);
        $this->assertSame($old->id, $request['policy']['id']);
        $this->assertTrue($request['policy']['detached']);
        $this->assertSame(0, DB::table('speedbox_vpn_cleanup')->count());
    }

    public function test_anyconnect_automatically_uses_its_saved_certificate_when_the_origin_is_unreachable(): void
    {
        \Illuminate\Support\Facades\Schema::table('speedbox_anyconnect_instances', fn ($table) =>
            $table->text('recovery_certificate')->nullable());
        $ssh = $this->transferSsh();
        [$old, $new] = ManagedServer::orderBy('id')->limit(2)->get()->all();
        $ssh->unreachableHost = $old->host;
        $instance = \App\Models\AnyConnectInstance::create([
            'name' => 'AC recovery fixture', 'owner_id' => (string) Str::uuid(), 'radius_secret' => str_repeat('c', 64),
            'managed_server_id' => $old->id, 'network' => '10.101.2.0/24', 'endpoint_host' => 'ac.example.test',
            'endpoint_port' => 443, 'listen_port' => 443, 'dns' => ['1.1.1.1'], 'mtu' => 1300,
            'enabled' => true, 'status' => 'ready', 'last_synced_at' => now(),
        ]);
        // This fixture adds the recovery column after other tests may have cached
        // the model's mass-assignable schema. Persist the encrypted backup explicitly.
        $instance->recovery_certificate = [
            'domain' => 'ac.example.test',
            'cert_content' => $this->pool->pki['cert'],
            'key_content' => $this->pool->pki['key'],
        ];
        $instance->save();
        $this->assertSame($this->pool->pki['cert'], $instance->fresh()->recovery_certificate['cert_content']);
        app(\App\Http\Controllers\Api\Admin\AnyConnectController::class)->update(
            \Illuminate\Http\Request::create('/', 'PUT', [
                'name' => $instance->name, 'managed_server_id' => $new->id, 'ingress_server_id' => null,
                'dns' => ['1.1.1.1'], 'mtu' => 1300,
            ]), $instance,
        );
        $operation = \App\Models\VpnOperation::latest('id')->first();
        $this->assertTrue(app(\App\Services\VpnTransferService::class)->execute($operation->id));
        $this->assertSame('succeeded', $operation->fresh()->status);
        $this->assertEquals($new->id, $instance->fresh()->managed_server_id);
        $this->assertSame(['report'], collect($ssh->requests)->where('server', $old->host)->pluck('action')->all());
        $certificate = collect($ssh->requests)->firstWhere('action', 'prepare_certificate');
        $this->assertSame($this->pool->pki['cert'], $certificate['policy']['certificate']['cert_content']);
    }

    public function test_anyconnect_changes_only_an_unreachable_ingress_without_retiring_the_live_exit(): void
    {
        $ssh = $this->transferSsh();
        [$exit, $old, $new] = ManagedServer::orderBy('id')->get()->all();
        $ssh->unreachableHost = $old->host;
        $key = ['public' => base64_encode(random_bytes(32)), 'private' => base64_encode(random_bytes(32))];
        $instance = \App\Models\AnyConnectInstance::create([
            'name' => 'AC tunnel', 'owner_id' => (string) Str::uuid(), 'radius_secret' => str_repeat('c', 64),
            'managed_server_id' => $exit->id, 'ingress_server_id' => $old->id,
            'network' => '10.101.2.0/24', 'endpoint_host' => 'ac.example.test',
            'link_keys' => ['iran' => $key, 'foreign' => $key], 'link_network' => '10.253.2.0/30', 'link_port' => 53001,
            'endpoint_port' => 443, 'listen_port' => 443, 'dns' => ['1.1.1.1'], 'mtu' => 1300,
            'enabled' => true, 'status' => 'ready', 'last_synced_at' => now(),
        ]);
        $transfer = app(\App\Services\VpnTransferService::class);
        $transfer->enqueue('anyconnect', $instance, ['managed_server_id' => $exit->id, 'ingress_server_id' => $new->id]);
        $op = \App\Models\VpnOperation::latest('id')->first();
        $this->assertTrue($transfer->execute($op->id));
        $this->assertSame('succeeded', $op->fresh()->status, $op->fresh()->log);
        $this->assertSame($new->id, $instance->fresh()->ingress_server_id);
        $task = DB::table('speedbox_vpn_cleanup')->sole();
        $ssh->unreachableHost = null;
        $old->update(['host' => 'replacement.example.test']);
        $before = count($ssh->requests);
        \App\Services\VpnCleanup::retry($task->id);
        $this->assertCount($before, $ssh->requests);
        $old->update(['host' => 'second.example.test']);
        \App\Services\VpnCleanup::retry($task->id);
        $this->assertSame(0, DB::table('speedbox_vpn_cleanup')->count());
        $request = collect($ssh->requests)->last();
        $this->assertSame('remove_link', $request['action']);
        $this->assertSame($old->host, $request['server']);
    }

    public function test_openvpn_keeps_the_exit_and_only_retries_the_retired_entry(): void
    {
        $ssh = $this->transferSsh();
        $this->finishSetupOperation();
        config(['app.url' => 'https://panel.example.test']);
        $old = $this->pool->nodes()->whereNotNull('ingress_server_id')->firstOrFail();
        $ssh->unreachableHost = $old->ingress->host;
        $service = app(OpenVpnService::class);
        app(\App\Http\Controllers\Api\Admin\OpenVpnController::class)->save(
            \Illuminate\Http\Request::create('/', 'PUT', [
                'name' => $this->pool->name, 'endpoint_host' => $this->pool->endpoint_host,
                'backup_host' => $this->pool->backup_host, 'port' => 1194, 'protocol' => 'udp',
                'dns' => ['1.1.1.1'], 'nodes' => [['managed_server_id' => $old->managed_server_id]],
            ]), $service, $this->pool->id,
        );
        $service->transferDestinations($this->pool->id);
        $this->assertSame('succeeded', \App\Models\VpnOperation::latest('id')->first()->status);
        $this->assertSame($old->managed_server_id, $this->pool->nodes()->sole()->managed_server_id);
        $task = DB::table('speedbox_vpn_cleanup')->sole();
        $ssh->unreachableHost = null;
        \App\Services\VpnCleanup::retry($task->id);
        $request = collect($ssh->requests)->last();
        $this->assertSame('remove_link', $request['action']);
        $this->assertSame($old->ingress->host, $request['server']);
        $this->assertSame(0, DB::table('speedbox_vpn_cleanup')->count());
    }

    private function finishSetupOperation(): void
    {
        \App\Models\VpnOperation::where('service_type', 'openvpn')->update(['status' => 'succeeded']);
    }

    private function transferSsh(): \App\Services\SshExecutor
    {
        $ssh = new class extends \App\Services\SshExecutor {
            public array $requests = [];
            public string $public;
            public string $private;
            public bool $failTargetActivation = false;
            public ?string $unreachableHost = null;

            public function __construct()
            {
                [$this->private, $this->public] = \App\Services\WireGuardService::keyPair();
            }

            public function upload(ManagedServer $server, string $localPath, string $remotePath, int $timeout = 180): void {}

            public function run(ManagedServer $server, string $command, int $timeout = 120, ?string $input = null, ?callable $onOutput = null): string
            {
                if (str_starts_with($command, 'mktemp')) {
                    return preg_replace('/X+$/', 'TEST0123', substr($command, strlen('mktemp -d ')));
                }
                if (!$input) return '';
                $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
                $this->requests[] = $request + ['server' => $server->host];
                if ($server->host === $this->unreachableHost) {
                    throw new \RuntimeException('Simulated unavailable origin', 1001);
                }
                if ($this->failTargetActivation && $request['action'] === 'sync' && $server->host === 'second.example.test') {
                    throw new \RuntimeException('Simulated destination activation failure');
                }
                $data = match ($request['action']) {
                    'move_certificate' => ['cert_content' => 'fixture certificate', 'key_content' => 'fixture key'],
                    'preflight' => ['networks' => [$request['policy']['network']]],
                    default => ['public_key' => $this->public, 'private' => $this->private, 'peers' => [], 'running' => true, 'accounts' => []],
                };
                return json_encode(['ok' => true, 'data' => $data], JSON_THROW_ON_ERROR);
            }
        };
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
        return $ssh;
    }

    public function test_purchase_delivery_uses_one_document_per_device_without_qr(): void
    {
        app(OpenVpnService::class)->provision($this->account);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*'=>Http::response(['ok'=>true,'result'=>['message_id'=>123]])]);
        (new \App\Services\UserBot\UserBotTelegram('fixture'))->sendPurchasedAccount(123,$this->account,'https://example.test/sub',
            BotAccountMessages::created($this->account,'https://example.test/sub'),null);
        $uris = Http::recorded()->map(fn ($row)=>basename($row[0]->url()))->all();
        $this->assertSame(['sendMessage','sendDocument','sendDocument'],$uris);
    }

    private function postRuntime($node, array $events): array
    {
        return $this->postJson('/api/openvpn/runtime/'.$node->id, ['events'=>$events],
            ['Authorization'=>'Bearer '.$node->material['token']])->assertOk()->json('data');
    }

    private function runtimeEvent($profile, int $serial = 1): array
    {
        return ['session'=>(string) Str::uuid(), 'identity'=>$profile->identity, 'kind'=>'connect',
            'serial'=>$serial, 'up'=>0, 'down'=>0];
    }

    private function sendRuntime($node, array $event, array $changes = []): array
    {
        return $this->postRuntime($node, [array_replace($event, $changes)])[$event['session']];
    }

    public function test_offline_grants_outlive_presence_and_do_not_overbook_traffic(): void
    {
        [$one, $two] = $this->pool->nodes()->get()->all();
        [$a, $b] = app(OpenVpnService::class)->profiles($this->account)->all();
        DB::table('v2_user')->where('id', 100)->update(['speed_limit'=>12]);
        $first = $this->runtimeEvent($a);
        $second = $this->runtimeEvent($b);
        $reply = $this->sendRuntime($one, $first);
        $this->assertSame(12000, $reply['speed_kbps']);
        $this->assertSame(500, $reply['ceiling']);
        DB::table('speedbox_openvpn_sessions')->update(['expires_at'=>time()-86400]);
        $this->assertSame([], app(AccountOnlineStatus::class)->counts([100]));
        $this->assertSame('duplicate', $this->sendRuntime($two, $this->runtimeEvent($a))['reason']);
        $this->assertSame('upgrading', $this->sendRuntime($two, array_diff_key($second,['serial'=>1]))['reason']);
        $reply = $this->sendRuntime($two, $second);
        $this->assertSame(500, $reply['ceiling']);
        $this->assertSame(6000, $reply['speed_kbps']);
        $sample = ['kind'=>'usage','serial'=>2,'generation'=>0,'up'=>120,'ceiling'=>500];
        $reply = $this->sendRuntime($one, $first, $sample);
        $this->assertTrue($reply['allowed']);
        $this->assertSame(6000, $reply['speed_kbps']);
        $this->assertSame(500, $reply['ceiling']);
        $this->assertTrue($this->sendRuntime($one, $first, $sample)['retry']);
        $this->assertTrue($this->sendRuntime($one, $first, ['serial'=>3]+$sample)['allowed']);
        $this->assertEquals(120, DB::table('v2_user')->find(100)->u);
        $this->assertFalse($this->sendRuntime($two, $second, ['kind'=>'close','serial'=>2])['allowed']);
        $reply = $this->sendRuntime($one, $first, ['serial'=>4]+$sample);
        $this->assertSame(12000, $reply['speed_kbps']);
        $this->assertGreaterThan(500, $reply['ceiling']);
    }

    public function test_rotation_waits_for_confirmed_closure_and_preserves_other_profile(): void
    {
        $service = app(OpenVpnService::class);
        [$one, $two] = $this->pool->nodes()->get()->all();
        [$a, $b] = $service->profiles($this->account)->all();
        $old = $this->runtimeEvent($a);
        $this->assertTrue($this->sendRuntime($one, $old)['allowed']);
        $service->rotate($this->account, $a->id);
        $new = $this->runtimeEvent($a->fresh());
        $this->assertSame('rotated', $this->sendRuntime($one, $old, ['kind'=>'usage','serial'=>2])['reason']);
        $this->assertSame('duplicate', $this->sendRuntime($two, $new)['reason']);
        $this->assertTrue($this->sendRuntime($two, $this->runtimeEvent($b))['allowed']);
        $this->assertSame('closed', $this->sendRuntime($one, $old, ['kind'=>'close','serial'=>3,'up'=>10])['reason']);
        $this->assertTrue($this->sendRuntime($two, $new)['allowed']);
        $this->assertEquals(10, DB::table('v2_user')->find(100)->u);
        $this->assertSame('closed', $this->sendRuntime($one, $old, ['kind'=>'usage','serial'=>4,'up'=>100])['reason']);
        $this->assertEquals(10, DB::table('v2_user')->find(100)->u);
    }

    public function test_reservation_rollover_ignores_late_previous_generation_traffic(): void
    {
        [$a,$b] = app(OpenVpnService::class)->profiles($this->account)->all();
        [$one,$two] = $this->pool->nodes()->get()->all();
        $service = app(\App\Services\SubscriptionReservationService::class);
        $owner = DB::table('panel_users')->find(2);
        $next = $service->snapshot($owner, 1, '3m');
        $next['update']['device_limit'] = 2;
        $this->assertTrue($service->purchase($this->account, $owner, $next, 876)['reserved']);
        $first = $this->runtimeEvent($a);
        $second = $this->runtimeEvent($b);
        $this->assertTrue($this->sendRuntime($one, $first)['allowed']);
        $this->assertTrue($this->sendRuntime($two, $second)['allowed']);
        $this->sendRuntime($two, $second, ['kind'=>'usage','serial'=>2,'up'=>500,'generation'=>0]);
        $reply = $this->sendRuntime($one, $first, ['kind'=>'usage','serial'=>2,'up'=>500,'generation'=>0]);
        $this->assertTrue($reply['allowed']);
        $this->assertGreaterThan(0, $reply['generation']);
        $this->assertEquals(20, DB::table('v2_user')->find(100)->plan_id);
        $late = ['kind'=>'close','serial'=>3,'up'=>620,'generation'=>0];
        $this->assertFalse($this->sendRuntime($two, $second, $late)['allowed']);
        $this->assertFalse($this->sendRuntime($two, $second, $late)['allowed']);
        $this->assertEquals(0, DB::table('v2_user')->find(100)->u);
        $this->sendRuntime($one, $first, ['kind'=>'usage','serial'=>3,'up'=>520,'generation'=>$reply['generation']]);
        $this->assertEquals(20, DB::table('v2_user')->find(100)->u);
        // Both initial reports, the old session's late 120, and the new cycle's 20.
        $this->assertEquals(1140, DB::table('v2_stat_user')->where('user_id', 100)->sum('u'));
    }

    public function test_duplicate_close_and_out_of_order_admission_cannot_resurrect_a_session(): void
    {
        $one = $this->pool->nodes()->first();
        $profile = app(OpenVpnService::class)->profiles($this->account)->first();
        $event = $this->runtimeEvent($profile);
        $this->assertFalse($this->sendRuntime($one, $event, ['serial'=>2,'kind'=>'close'])['allowed']);
        $this->assertSame('closed', $this->sendRuntime($one, $event)['reason']);
        $this->assertTrue($this->sendRuntime($one, $this->runtimeEvent($profile))['allowed']);
    }

    public function test_idle_grant_can_resume_or_release_without_inflating_online_counts(): void
    {
        $one = $this->pool->nodes()->first();
        $event = $this->runtimeEvent(app(OpenVpnService::class)->profiles($this->account)->first());
        $this->assertTrue($this->sendRuntime($one, $event)['allowed']);
        $this->assertTrue($this->sendRuntime($one, $event, ['kind'=>'idle','serial'=>2])['release']);
        $this->assertSame([], app(AccountOnlineStatus::class)->counts([100]));
        $this->assertTrue($this->sendRuntime($one, $event, ['kind'=>'usage','serial'=>3])['allowed']);
        DB::table('v2_user')->where('id', 100)->update(['banned'=>1]);
        $this->assertSame('banned', $this->sendRuntime($one, $event, ['kind'=>'usage','serial'=>4])['reason']);
    }

    public function test_stale_heartbeat_serves_existing_files_but_does_not_open_sales(): void
    {
        $service = app(OpenVpnService::class);
        $rows = $service->profiles($this->account);
        $url = '/s/'.$this->account->token;
        $this->pool->nodes()->update(['last_seen_at'=>now()->subHours(2)]);
        $this->assertFalse(SubscriptionServiceType::available($this->account));
        $this->assertSame($rows->pluck('id')->all(), $service->profiles($this->account, false)->pluck('id')->all());
        $this->get($url)->assertOk()->assertSee('openvpn_profile='.$rows->first()->id);
        $this->get($url.'?download=1&openvpn_profile='.$rows->first()->id)->assertOk();
        $this->pool->update(['enabled'=>false]);
        $this->assertEmpty($service->profiles($this->account, false));
        $this->get($url.'?download=1&openvpn_profile='.$rows->first()->id)->assertForbidden();
    }

    public function test_manual_reset_at_generation_zero_rebases_the_next_sample(): void
    {
        $one = $this->pool->nodes()->first();
        $event = $this->runtimeEvent(app(OpenVpnService::class)->profiles($this->account)->first());
        $old = $this->sendRuntime($one, $event);
        DB::table('v2_user')->where('id', 100)->update(['reset_count'=>1,'u'=>0,'d'=>0]);
        $new = $this->sendRuntime($one, $event, ['kind'=>'usage','serial'=>2,'up'=>55,'generation'=>$old['generation']]);
        $this->assertNotSame($old['generation'], $new['generation']);
        $this->assertEquals(0, DB::table('v2_user')->find(100)->u);
        $this->sendRuntime($one, $event, ['kind'=>'usage','serial'=>3,'up'=>61,'generation'=>$new['generation']]);
        $this->assertEquals(6, DB::table('v2_user')->find(100)->u);
    }

    public function test_migration_backfills_live_legacy_session_and_refuses_unsafe_rollback(): void
    {
        $migration = require database_path('migrations/2026_12_13_000001_openvpn_local_sessions.php');
        $migration->down();
        $one = $this->pool->nodes()->first();
        $profile = app(OpenVpnService::class)->profiles($this->account)->first();
        $event = $this->runtimeEvent($profile);
        DB::table('speedbox_openvpn_sessions')->insert(['id'=>$event['session'],'identity'=>$profile->identity,
            'user_id'=>100,'node_id'=>$one->id,'expires_at'=>time()+60]);
        $migration->up();
        $migration->up();
        $row = DB::table('speedbox_openvpn_sessions')->first();
        $this->assertEquals(1, $row->device);
        $this->assertSame(0, (int)$row->generation);
        $this->assertTrue($this->sendRuntime($one, $event, ['kind'=>'usage','up'=>20])['allowed']);
        $this->assertEquals(20, DB::table('v2_user')->find(100)->u);
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_unreachable_owner_with_an_offline_grant_is_detached_only_on_commit(): void
    {
        $ssh = $this->transferSsh();
        $this->finishSetupOperation();
        config(['app.url' => 'https://panel.example.test']);
        $old = $this->pool->nodes()->whereNull('ingress_server_id')->firstOrFail();
        $reserve = $this->pool->nodes()->whereNotNull('ingress_server_id')->firstOrFail();
        $ssh->unreachableHost = $old->server->host;
        $new = ManagedServer::create([
            'name' => 'New exit', 'host' => 'new-exit.example.test', 'ssh_port' => 22,
            'ssh_user' => 'root', 'auth_type' => 'password',
        ]);
        $service = app(OpenVpnService::class);
        $profile = $service->profiles($this->account)->first();
        $this->assertTrue($this->sendRuntime($old, $this->runtimeEvent($profile))['allowed']);
        DB::table('speedbox_openvpn_sessions')->update(['expires_at'=>time()-2000]);
        app(\App\Http\Controllers\Api\Admin\OpenVpnController::class)->save(
            \Illuminate\Http\Request::create('/', 'PUT', [
                'name' => $this->pool->name, 'endpoint_host' => $this->pool->endpoint_host,
                'backup_host' => $this->pool->backup_host, 'port' => 1194, 'protocol' => 'udp',
                'dns' => ['1.1.1.1'], 'nodes' => [
                    ['managed_server_id' => $new->id],
                    ['managed_server_id' => $reserve->managed_server_id, 'ingress_server_id' => $reserve->ingress_server_id],
                ],
            ]), $service, $this->pool->id,
        );
        $service->transferDestinations($this->pool->id);
        $this->assertSame('succeeded', \App\Models\VpnOperation::latest('id')->first()->status);
        $this->assertFalse($this->pool->nodes()->whereKey($old->id)->exists());
        $this->assertTrue($this->pool->nodes()->where('managed_server_id', $new->id)->exists());
        $this->assertNotNull(DB::table('speedbox_openvpn_sessions')->where('node_id', $old->id)->value('closed_at'));
        $this->assertSame(1, DB::table('speedbox_vpn_cleanup')->count());
        $this->assertTrue($this->sendRuntime($reserve, $this->runtimeEvent($profile))['allowed']);
    }

    public function test_openvpn_deletion_defers_unreachable_hosts(): void
    {
        $this->finishSetupOperation();
        DB::table('v2_user')->where('id',100)->update(['expired_at'=>time()-1]);

        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($seconds, $callback) => $callback());
        $ssh->shouldReceive('run')->atLeast()->once()->andThrow(new \RuntimeException('No route to host',1001));
        $this->app->instance(\App\Services\SshExecutor::class,$ssh);

        config(['app.url'=>'https://panel.example.test']);
        $service=app(OpenVpnService::class);
        app(\App\Http\Controllers\Api\Admin\OpenVpnController::class)->destroy($this->pool->id,$service);
        $service->synchronize($this->pool->id);
        $this->assertNull($this->pool->fresh());
        $this->assertSame(4, DB::table('speedbox_vpn_cleanup')->count());
        $this->assertSame('succeeded',\App\Models\VpnOperation::latest('id')->first()->status);
        $this->assertNull(DB::table('v2_user')->where('id',100)->value('openvpn_instance_id'));
    }
    public function test_anyconnect_deletion_defers_unreachable_hosts(): void
    {
        $i = \App\Models\AnyConnectInstance::create([
            'name'=>'AC','owner_id'=>(string) Str::uuid(),'radius_secret'=>str_repeat('c',64),
            'managed_server_id'=>ManagedServer::first()->id,'network'=>'10.101.2.0/24','endpoint_host'=>'ac.example.test',
            'endpoint_port'=>443,'listen_port'=>443,'dns'=>['1.1.1.1'],'mtu'=>1300,
            'enabled'=>true,'status'=>'ready','last_synced_at'=>now(),
        ]);

        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($seconds, $callback) => $callback());
        $ssh->shouldReceive('run')->atLeast()->once()->andThrow(new \RuntimeException('No route to host',1001));
        $this->app->instance(\App\Services\SshExecutor::class,$ssh);

        $service=app(\App\Services\AnyConnectService::class);
        app(\App\Http\Controllers\Api\Admin\AnyConnectController::class)->destroy($i,$service);
        $service->sync($i->id);
        $this->assertNull($i->fresh());
        $this->assertSame(1, DB::table('speedbox_vpn_cleanup')->count());
        $this->assertSame('succeeded',\App\Models\VpnOperation::latest('id')->first()->status);
    }


    public function test_capacity_respects_old_networks_and_does_not_count_stale_nodes_as_empty(): void
    {
        $nodes = $this->pool->nodes()->orderBy('id')->get();
        $this->assertSame(['10.94.0.0/20','10.94.16.0/20'], $nodes->pluck('network')->all());
        $this->assertStringEndsWith('/30', $nodes[1]->link_network);
        $nodes[0]->update(['network'=>'10.94.1.0/24','last_seen_at'=>now()->subMinute()]);
        $controller = app(\App\Http\Controllers\Api\Admin\OpenVpnController::class);
        $list = collect($controller->index(app(AccountOnlineStatus::class))->getData(true)['data'][0]['nodes'])->keyBy('id');
        $this->assertSame(252, $list[$nodes[0]->id]['capacity']);
        $this->assertNull($list[$nodes[0]->id]['connections']);
        $this->assertSame(4000, $list[$nodes[1]->id]['capacity']);
        $this->assertSame(0, $list[$nodes[1]->id]['connections']);
        $next = ManagedServer::create(['name'=>'New','host'=>'new.example.test','ssh_port'=>22,'ssh_user'=>'root','auth_type'=>'password']);
        \App\Models\WireGuardInstance::create([
            'name'=>'Overlap','interface'=>'sbwgtest','managed_server_id'=>$next->id,'mode'=>'direct','network'=>'10.94.39.0/24',
            'endpoint_host'=>'wg.example.test','listen_port'=>51900,'endpoint_port'=>51900,
            'dns'=>['1.1.1.1'],'mtu'=>1380,'owner_id'=>(string) Str::uuid(),
        ]);
        $created = $controller->save(\Illuminate\Http\Request::create('/','POST',[
            'name'=>'New pool','endpoint_host'=>'new-vpn.example.test','port'=>1194,'protocol'=>'tcp',
            'dns'=>['1.1.1.1'],'nodes'=>[['managed_server_id'=>$next->id]],
        ]), app(OpenVpnService::class))->getData(true)['data'];
        $this->assertSame('10.94.48.0/20', OpenVpnInstance::findOrFail($created['id'])->nodes()->sole()->network);
    }

    public function test_deleted_credentials_reject_access_but_settle_the_last_counter_once(): void
    {
        (require database_path('migrations/2026_06_06_000001_create_user_bot_tables.php'))->up();
        $profiles = app(OpenVpnService::class)->provision($this->account);
        $this->assertCount(2, $profiles);
        [$node, $foreign] = $this->pool->nodes()->get()->all();
        $event = $this->runtimeEvent($profiles->first());
        $this->assertTrue($this->sendRuntime($node, $event)['allowed']);
        $this->sendRuntime($node, $event, ['kind'=>'usage','up'=>10,'serial'=>2]);
        $request = \Illuminate\Http\Request::create('/','DELETE',['confirmed'=>true]);
        $request->setUserResolver(fn()=>new \Illuminate\Auth\GenericUser(['id'=>1,'email'=>'admin@example.test']));
        app(\App\Http\Controllers\Api\Admin\AccountOperationsController::class)->destroy($request,100);
        $this->assertDatabaseCount('speedbox_openvpn_profiles', 0);
        $this->assertFalse($this->sendRuntime($node, $this->runtimeEvent($profiles->last()))['allowed']);
        $this->assertFalse($this->sendRuntime($foreign, $event, ['kind'=>'close','up'=>200,'serial'=>5])['allowed']);
        $this->assertFalse($this->sendRuntime($node, $event, ['kind'=>'usage','up'=>14,'serial'=>3])['allowed']);
        $close = ['kind'=>'close','serial'=>4,'up'=>21,'down'=>7];
        $this->sendRuntime($node, $event, $close);
        $this->sendRuntime($node, $event, $close);
        $this->assertEquals(21, DB::table('v2_stat_user')->sum('u'));
        $this->assertEquals(7, DB::table('v2_stat_user')->sum('d'));
        $this->assertNotNull(DB::table('speedbox_openvpn_sessions')->value('closed_at'));
    }

    public function test_runtime_validates_whole_envelope_before_committing_the_first_batch(): void
    {
        $node = $this->pool->nodes()->first();
        $event = $this->runtimeEvent(app(OpenVpnService::class)->profiles($this->account)->first());
        $valid = [$event];
        for ($i = 1; $i < 50; $i++) $valid[] = array_replace($event, ['session'=>(string)Str::uuid()]);
        foreach ([['up'=>-1],['down'=>4000000000000000001],['serial'=>0],['generation'=>false],
            ['identity'=>[]],['kind'=>'invalid'],['session'=>$event['session']]] as $bad) {
            $last = array_replace($event, ['session'=>(string)Str::uuid()], $bad);
            $this->postJson('/api/openvpn/runtime/'.$node->id, ['events'=>[...$valid,$last]],
                ['Authorization'=>'Bearer '.$node->material['token']])->assertStatus(422);
        }
        $this->assertDatabaseCount('speedbox_openvpn_sessions', 0);
    }

    public function test_four_thousand_distinct_sessions_have_bounded_writes_and_idempotent_retries(): void
    {
        $node = $this->pool->nodes()->first();
        $events = $profiles = $users = [];
        for ($i = 1; $i <= 4000; $i++) {
            $identity = (string)Str::uuid();
            $users[] = array_replace((array)$this->account, ['id'=>100+$i,'email'=>"load$i@rep.com",
                'uuid'=>(string)Str::uuid(),'token'=>bin2hex(random_bytes(16)),'device_limit'=>1]);
            $profiles[] = ['user_id'=>100+$i,'instance_id'=>$this->pool->id,'identity'=>$identity,'device'=>1,'material'=>'fixture'];
            $events[] = $this->runtimeEvent((object)['identity'=>$identity]);
        }
        foreach (array_chunk($users, 10) as $rows) DB::table('v2_user')->insert($rows);
        foreach (array_chunk($profiles, 100) as $rows) DB::table('speedbox_openvpn_profiles')->insert($rows);
        foreach (array_chunk($events, 300) as $batch) {
            $answers = $this->postRuntime($node, $batch);
            $this->assertSame(count($batch), count(array_filter($answers, fn ($r) => $r['allowed'])));
        }
        $this->assertDatabaseCount('speedbox_openvpn_sessions', 4000);
        $usage = array_map(fn ($e) => array_replace($e, ['kind'=>'usage','serial'=>2,'up'=>10,'down'=>20]), $events);
        foreach (array_chunk($usage, 300) as $batch) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->postRuntime($node, $batch);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();
            DB::flushQueryLog();
            $this->assertLessThan(75, $queries);
        }
        $this->postRuntime($node, array_slice($usage, 0, 300));
        $this->assertEquals(40000, DB::table('v2_user')->sum('u'));
        $this->assertEquals(80000, DB::table('v2_stat_user')->sum('d'));
        $this->assertEquals(4000, app(AccountOnlineStatus::class)->openVpnNodeCounts([$this->pool->id])[$node->id]);
    }
}
