<?php

namespace Tests\Feature;

use App\Models\{ManagedServer, OutlineInstance, OutlineProfile};
use App\Services\{OutlineService, RuntimeSetting, SubscriptionServiceType};
use Illuminate\Support\Facades\{DB, Queue};
use Illuminate\Support\Str;

final class OutlineSubscriptionsTest extends ReservationTestCase
{
    private function gateway(): array
    {
        (require database_path('migrations/2026_12_15_000002_defer_vpn_cleanup.php'))->up();
        foreach ([
            '2026_10_08_000001_create_speedbox_infrastructure_tables',
            '2026_10_10_000003_create_connection_admission_leases',
            '2026_11_26_000002_create_speedbox_outline',
            '2026_12_16_000004_outline_final_usage',
            '2026_11_24_000003_create_speedbox_vpn_operations',
            '2026_11_25_000002_add_vpn_transfer_context',
            '2026_12_03_000001_add_wireguard_peer_activity',
        ] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
        Queue::fake();
        $host = ManagedServer::create(['name' => 'Outline exit', 'host' => 'outline.example.test',
            'ssh_port' => 22, 'ssh_user' => 'root', 'auth_type' => 'password']);
        $instance = OutlineInstance::create(['owner_id' => str_repeat('a', 32), 'name' => 'Fixture Outline',
            'managed_server_id' => $host->id, 'endpoint_host' => 'vpn.example.test', 'port' => 8388, 'enabled' => true,
            'status' => 'ready', 'last_synced_at' => now()]);
        DB::table('v2_user')->insert(['id' => 123, 'email' => 'outline@rep.com', 'password' => 'fixture',
            'uuid' => (string) Str::uuid(), 'token' => str_repeat('b', 32), 'plan_id' => 10,
            'group_id' => 0, 'service_type' => 'outline', 'outline_instance_id' => $instance->id, 'device_limit' => 2,
            'u' => 0, 'd' => 0, 'transfer_enable' => 100000, 'expired_at' => time() + 3600, 'account_group_type' => 'time',
            'created_at' => time(), 'updated_at' => time()]);
        $user = DB::table('v2_user')->find(123);
        $service = app(OutlineService::class);
        $service->provision($user);
        $service->provision($user);
        return [$instance, $user, $service];
    }

    public function test_country_reduced_to_one_unopened_outline_destination(): void
    {
        [$first,$user,$service]=$this->gateway();
        (require database_path('migrations/2026_12_19_000002_vpn_countries.php'))->up();
        $second = $first->replicate();
        $second->fill(['name'=>'🇫🇷 فرانسه','managed_server_id'=>2,'owner_id'=>str_repeat('b',32),'endpoint_host'=>'fr.example.test'])->save();
        DB::table('v2_user')->where('id',$user->id)->update(['vpn_countries'=>json_encode([$first->id,$second->id])]);
        DB::table('v2_plan')->where('id',$user->plan_id)->update(['service_type'=>'outline','outline_instance_id'=>$second->id]);
        $plan = DB::table('v2_plan')->find($user->plan_id);
        DB::transaction(fn()=>\App\Services\VpnCountries::apply($plan,[$second->id]));
        $user = DB::table('v2_user')->find($user->id);
        $this->assertNull($user->vpn_countries);
        $this->assertSame(0,OutlineProfile::where('instance_id',$second->id)->count());
        $this->assertCount(2,$service->credentials($user));
        $this->assertSame('fr.example.test',$service->key($user,1)['server']);
        $this->get('/s/'.$user->token.'/outline/1?country='.$first->id)->assertNotFound();
    }

    public function test_country_specific_outline_keys_are_lazy_and_not_interchangeable(): void
    {
        [$first,$user,$service]=$this->gateway();
        (require database_path('migrations/2026_12_19_000002_vpn_countries.php'))->up();
        $second = $first->replicate();
        $second->fill(['name'=>'🇫🇷 فرانسه','managed_server_id'=>2,'owner_id'=>str_repeat('b',32),'endpoint_host'=>'fr.example.test'])->save();
        $user->vpn_countries = json_encode([$first->id,$second->id]);
        DB::table('v2_user')->where('id',$user->id)->update(['vpn_countries'=>$user->vpn_countries]);
        $this->get('/s/'.$user->token)->assertOk()->assertSee('فرانسه');
        $this->assertSame(2,OutlineProfile::count());
        $target = \App\Services\VpnCountries::choose($user,$second->id);
        $keys = $service->credentials($target);
        $this->assertSame(4,OutlineProfile::count());
        $this->assertStringContainsString('country='.$second->id,$keys[0]['url']);
        $this->assertNotSame($service->key($user,1)['password'],$service->key($target,1)['password']);
        $this->get('/s/'.$user->token.'/outline/1?country='.$second->id)->assertOk()->assertJsonPath('server','fr.example.test');
        OutlineProfile::where('user_id',$user->id)->update(['last_seen_at'=>time()]);
        $policies = new \ReflectionMethod($service,'policies');
        $this->assertCount(2,$policies->invoke($service,$first)['keys']);
        $this->sustainedOverlap('outline', $user, $first->id, $second->id);
        $this->assertCount(0,$policies->invoke($service,$second)['keys']);
        OutlineProfile::where('instance_id',$first->id)->update(['last_seen_at'=>0]);
        $this->assertCount(2,$policies->invoke($service,$second)['keys']);
        $this->assertSame(4,OutlineProfile::count());
    }

    public function test_dynamic_keys_have_distinct_device_credentials_and_keep_their_links(): void
    {
        [$instance, $user, $service] = $this->gateway();
        $this->assertSame(2, OutlineProfile::count());
        $key = "/s/$user->token/outline/";
        $first = $this->getJson($key.'1')->assertOk()->assertJsonPath('server_port', 8388)->json();
        $second = $this->getJson($key.'2')->assertOk()->json();
        $this->assertNotSame($first['password'], $second['password']);
        $this->assertNotSame($first['password'], OutlineProfile::first()->getRawOriginal('secret'));
        $this->getJson($key.'3')->assertForbidden();
        config(['app.url' => 'https://panel.example.test:8444']);
        $this->assertSame('ssconf://panel.example.test'.$key.'1', $service->credentials($user)->first()['url']);
        RuntimeSetting::set('subscribe_url', 'https://subscriptions.example.test');
        $links = $service->credentials($user)->all();
        $this->assertSame('ssconf://subscriptions.example.test'.$key.'1', $links[0]['url']);
        $this->assertSame('ssconf://subscriptions.example.test'.$key.'2', $links[1]['url']);
        $instance->update(['endpoint_host' => 'next.example.test']);
        $this->assertSame($links, $service->credentials($user)->all());
        $this->getJson($key.'1')->assertOk()->assertJsonPath('server', 'next.example.test')->assertJsonPath('password', $first['password']);
        $this->assertTrue(SubscriptionServiceType::available($user));
        OutlineProfile::where('user_id', $user->id)->where('device', 1)->update(['last_seen_at' => time()]);
        OutlineProfile::where('user_id', $user->id)->where('device', 2)->update(['last_seen_at' => time() - 181]);
        $presence = app(\App\Services\AccountOnlineStatus::class);
        $this->assertSame([123 => 1], $presence->counts([123]));
        $this->assertSame(['users' => 1, 'ips' => 1], $presence->summary());
        $this->assertSame(['users' => 1, 'ips' => 1], $presence->summary('rep'));
        $this->assertSame(['users' => 0, 'ips' => 0], $presence->summary('other'));
        $this->get('https://panel.example.test:8444/s/'.$user->token)->assertOk()->assertSee('دستگاه‌های آنلاین')->assertSee('۱ / ۲')
            ->assertSeeInOrder(['class="link-box"><code dir="ltr">'.$links[0]['url'], 'data-copy-success="کلید کپی شد"'], false)
            ->assertDontSee('ssconf://panel.example.test:8444');
        OutlineProfile::where('user_id', $user->id)->where('device', 2)->update(['last_seen_at' => time()]);
        $this->assertSame([123 => 2], $presence->counts([123]));
        $this->assertSame(['users' => 1, 'ips' => 2], $presence->summary('rep'));
        DB::table('v2_user')->where('id', $user->id)->update(['banned' => 1]);
        $this->assertSame([], $presence->counts([123]));
        $this->assertSame(['users' => 0, 'ips' => 0], $presence->summary());
        $this->getJson($key.'1')->assertForbidden();
    }

    public function test_stale_sync_still_serves_existing_keys_but_never_banned_or_disabled_users(): void
    {
        [$instance, $user, $service] = $this->gateway();
        $url = "/s/$user->token/outline/1";
        $links = $service->credentials($user)->all();
        foreach (['ready','queued','failed'] as $state) {
            $instance->update(['status'=>$state,'last_synced_at'=>now()->subDays(2)]);
            $this->assertFalse($instance->isReady());
            $this->assertSame($links, $service->credentials($user)->all());
            $this->getJson($url)->assertOk();
        }
        foreach (['banned'=>1,'expired_at'=>time()-1,'u'=>100000] as $field=>$value) {
            DB::table('v2_user')->where('id',123)->update([$field=>$value]);
            $this->getJson($url)->assertForbidden();
            DB::table('v2_user')->where('id',123)->update([$field=>$user->$field]);
        }
        $instance->update(['last_synced_at'=>null]);
        $this->getJson($url)->assertForbidden();
        $instance->update(['enabled'=>false,'last_synced_at'=>now()]);
        $this->getJson($url)->assertForbidden();
    }

    public function test_outline_installs_only_the_native_engine_and_reuses_a_verified_copy(): void
    {
        [$instance] = $this->gateway();
        $host = ManagedServer::findOrFail($instance->managed_server_id);
        $hash = hash('sha256', gzdecode(file_get_contents(base_path('scripts/outline/engine-linux-arm64.gz'))));
        foreach ([false, true] as $installed) {
            $uploads = [];
            $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
            $ssh->shouldReceive('upload')->andReturnUsing(function ($server, $local) use (&$uploads) {
                $uploads[] = basename($local);
            });
            $ssh->shouldReceive('run')->andReturnUsing(function ($server, $cmd, $timeout, $input = null) use ($hash, $installed) {
                if (str_starts_with($cmd, 'mktemp')) return '/tmp/speedbox-vpnhost.test';
                if (str_starts_with($cmd, 'uname -m;')) return "aarch64\n".($installed ? $hash.'  engine' : '');
                if (str_starts_with($cmd, 'sh -ec')) {
                    $this->assertSame(!$installed, str_contains($cmd, 'gzip -dc'));
                    if (!$installed) $this->assertStringContainsString($hash, $cmd);
                }
                return $input === null ? '' : '{"ok":true}';
            });
            (new \App\Services\ManagedVpnHost($ssh))->request('outline', $host, 'report', []);
            $this->assertSame($installed ? ['host.py'] : ['host.py','engine-linux-arm64.gz'], $uploads);
            $host->updated_at = now()->addDay();
        }
    }

    private function ssh(callable $respond): void
    {
        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('upload')->zeroOrMoreTimes();
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($seconds, $callback) => $callback());
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input = null) use ($respond) {
            if (str_starts_with($command, 'uname -m;')) return 'x86_64';
            if (str_starts_with($command,'mktemp')) return '/tmp/speedbox-vpnhost.fixture';
            if ($input === null) return '';
            return json_encode(['ok'=>true] + $respond($server, json_decode($input,true,flags:JSON_THROW_ON_ERROR)));
        });
        $this->app->instance(\App\Services\SshExecutor::class, $ssh);
    }

    public function test_usage_preview_is_scoped_and_never_charged_twice(): void
    {
        [$instance, $user] = $this->gateway();
        [$a,$b] = OutlineProfile::orderBy('device')->pluck('identity')->all();
        $report = ['online'=>[$a=>time()+300], 'usage'=>[$a=>90,$b=>60], 'sampled_at'=>time()+300];
        $this->ssh(function ($server,$request) use (&$report,$a,$b) {
            if ($request['action'] === 'report_online') return $report;
            if ($request['action'] === 'report') return ['metrics'=>[$a=>['up'=>20,'down'=>70],$b=>['up'=>30,'down'=>30]]];
            $policy = $request['policy'];
            $this->assertSame(2,$policy['policy_version']);
            $this->assertArrayNotHasKey('valid_until',$policy);
            $this->assertSame([100000,100000],array_column($policy['keys'],'budget'));
            return [];
        });
        $instance->update(['last_synced_at'=>now()->subDays(2),'status'=>'queued']);
        $online = app(\App\Services\ManagedVpnOnline::class);
        $read = fn () => app(\App\Services\AccountOnlineStatus::class)->onlineRows(collect([$user]))[0];
        $online->refresh('outline',$instance->id);
        $this->assertSame(1,$read()['online_count']);
        $this->assertSame(150,$read()['usage_bytes']);
        $this->assertDatabaseHas('v2_user',['id'=>123,'u'=>0,'d'=>0]);
        $this->assertDatabaseCount('v2_stat_user', 0);
        $service = app(OutlineService::class);
        foreach ([1,2] as $pass) {
            $this->assertTrue($service->synchronize($instance->id));
            $this->assertSame('ready',$instance->fresh()->status);
            $this->assertDatabaseHas('v2_user',['id'=>123,'u'=>50,'d'=>100]);
            $this->assertDatabaseCount('v2_stat_user', 1);
            $this->assertDatabaseHas('v2_stat_user', ['user_id'=>123, 'record_type'=>'d', 'server_rate'=>1, 'u'=>50, 'd'=>100]);
            $this->assertSame(150,$read()['usage_bytes']);
        }
        $report['usage'][$a] = -1;
        $report['online'] = [];
        try {
            $online->refresh('outline',$instance->id);
            $this->fail('Invalid snapshot accepted.');
        } catch (\RuntimeException $error) {
            $this->assertSame(1,$read()['online_count']);
        }
        $report['usage'] = [];
        $online->refresh('outline',$instance->id);
        $this->assertSame(0,$read()['online_count']);
        $this->assertSame(150,$read()['usage_bytes']);
    }

    public function test_active_outline_survives_a_busy_minute_and_sync_uses_real_activity(): void
    {
        [$instance, $user] = $this->gateway();
        [$a, $b] = OutlineProfile::orderBy('device')->pluck('identity')->all();
        $presence = app(\App\Services\AccountOnlineStatus::class);
        $read = fn () => $presence->onlineRows(collect([$user]))[0];
        $age = fn ($key, $seconds) => OutlineProfile::where('identity', $key)->update(['last_seen_at'=>time() - $seconds]);
        $age($a, 25); // Five missed polls while the worker is busy.
        $age($b, 70);
        $this->assertSame(1, $read()['online_count']);
        $this->assertSame(['users'=>1, 'ips'=>1], $presence->summary('rep'));
        $age($a, 50);
        $this->assertSame(0, $read()['online_count']);

        $clock = time() + 300;
        $sequence = 10;
        $poll = [];
        $actions = [];
        $this->ssh(function ($server, $request) use (&$actions, &$sequence, &$poll, $clock, $read, $a, $b) {
            $action = $request['action'];
            $actions[] = $action;
            if ($action === 'report_online') return $poll;
            $sample = ['sampled_at'=>$clock, 'sampled_ns'=>$clock * 1000000000 + $sequence++,
                'online'=>[$a=>$clock - 2]];
            if ($action === 'report') return $sample + ['metrics'=>[
                $a=>['up'=>20,'down'=>70,'seen'=>$clock - 2],
                $b=>['up'=>30,'down'=>30,'seen'=>$clock - 80],
            ]];
            $this->assertSame(1, $read()['online_count'], 'Presence must be updated before policy publication.');
            $this->assertSame(150, $read()['usage_bytes']);
            return $sample;
        });
        $service = app(OutlineService::class);
        $service->synchronize($instance->id);
        $this->assertSame(['report','apply'], $actions);
        $this->assertSame('ready', $instance->fresh()->status);
        $this->assertSame(1, $read()['online_count']);
        $this->assertEqualsWithDelta(time() - 2, OutlineProfile::where('identity', $a)->value('last_seen_at'), 1);
        $this->assertSame(150, $read()['usage_bytes']);
        $online = app(\App\Services\ManagedVpnOnline::class);
        $poll = ['online'=>[], 'usage'=>[], 'sampled_at'=>$clock, 'sampled_ns'=>$clock * 1000000000 + 9];
        $online->refresh('outline', $instance->id);
        $this->assertSame(1, $read()['online_count'], 'A late empty snapshot must not erase a newer observation.');
        $poll['sampled_ns'] = $clock * 1000000000 + 12;
        $online->refresh('outline', $instance->id);
        $this->assertSame(0, $read()['online_count'], 'A fresh empty snapshot must clear immediately.');
        $poll['sampled_ns']--;
        $poll['online'] = [$a=>$clock];
        $online->refresh('outline', $instance->id);
        $this->assertSame(0, $read()['online_count']);
        unset($poll['sampled_ns']);
        $online->refresh('outline', $instance->id);
        $this->assertSame(0, $read()['online_count'], 'A legacy response cannot replace a newer snapshot.');
        $this->assertSame(150, $read()['usage_bytes']);
    }

    public function test_outline_sync_never_replays_stale_activity_or_reopens_a_disabled_instance(): void
    {
        [$instance] = $this->gateway();
        $a = OutlineProfile::first()->identity;
        $online = app(\App\Services\ManagedVpnOnline::class);
        $seen = fn () => (int) OutlineProfile::where('identity', $a)->value('last_seen_at');
        $now = time();
        $snapshot = ['sampled_at'=>$now, 'sampled_ns'=>$now * 1000000000, 'online'=>[$a=>$now]];
        $online->observeOutlineSync($instance, $snapshot, $now - 30);
        $this->assertSame(0, $seen());
        $idle = $snapshot;
        $idle['online'][$a] -= 20;
        $online->observeOutlineSync($instance, $idle, $now);
        $this->assertSame(0, $seen());
        $snapshot['sampled_ns']++;
        OutlineInstance::whereKey($instance->id)->update(['enabled'=>false]);
        $online->observeOutlineSync($instance, $snapshot, $now);
        $this->assertSame(0, $seen());
        OutlineInstance::whereKey($instance->id)->update(['enabled'=>true, 'port'=>8389]);
        $online->observeOutlineSync($instance, $snapshot, $now);
        $this->assertSame(0, $seen());
    }

    public function test_idle_cost_and_shared_budget_are_independent_of_device_count(): void
    {
        [$instance, $user, $service] = $this->gateway();
        for ($i=0; $i<40; $i++) $service->provision($user);
        Queue::assertPushed(\App\Jobs\SyncOutline::class, 1);
        [$a,$b] = OutlineProfile::orderBy('device')->pluck('identity')->all();
        $metrics = [$a=>['up'=>11,'down'=>5], $b=>['up'=>20,'down'=>8]];
        $ingest = new \ReflectionMethod($service,'ingest');
        $ingest->invoke($service,$instance,$metrics);
        DB::table('v2_user')->where('id',123)->update(['device_limit'=>1,'u'=>0,'d'=>0]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $ingest->invoke($service,$instance,$metrics);
            $policy = (new \ReflectionMethod($service,'policies'))->invoke($service,$instance);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(3,$queries);
        foreach ($queries as $query) $this->assertStringStartsWith('select',$query['query']);
        $this->assertCount(1,$policy['keys']);
        $this->assertSame(100044,$policy['keys'][0]['budget']);
        $this->assertCount(2,(array) $policy['accounts']);
        $this->assertSame($metrics,(array) $policy['baseline']);
        $metrics[$a]['up'] = 999;
        $metrics[$b]['down'] = 7;
        try {
            $ingest->invoke($service,$instance,$metrics);
            $this->fail('Decreasing counter accepted.');
        } catch (\RuntimeException $error) {
            $this->assertDatabaseHas('v2_user',['id'=>123,'u'=>0,'d'=>0]);
        }
    }

    public function test_batched_usage_is_exact_across_user_and_key_boundaries(): void
    {
        [$instance, $user, $service] = $this->gateway();
        $profiles = [];
        $events = [];
        for ($id = 124; $id <= 328; $id++) {
            $account = ['id'=>$id, 'device_limit'=>3, 'email'=>"u$id@example.test",
                'uuid'=>(string)Str::uuid(), 'token'=>bin2hex(random_bytes(16))] + (array)$user;
            DB::table('v2_user')->insert($account);
            for ($device = 1; $device <= 3; $device++) {
                $identity = md5("$id/$device");
                $profiles[] = ['instance_id'=>$instance->id, 'user_id'=>$id, 'device'=>$device,
                    'identity'=>$identity, 'secret'=>'unused'];
                $events[$identity] = ['up'=>$device, 'down'=>$id];
            }
        }
        foreach (array_chunk($profiles, 100) as $rows) DB::table('speedbox_outline_profiles')->insert($rows);
        $ingest = new \ReflectionMethod($service, 'ingest');
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $ingest->invoke($service, $instance, $events);
            $this->assertLessThanOrEqual(15, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
        }
        $ingest->invoke($service, $instance, $events);
        $this->assertSame(205*6, (int)DB::table('v2_user')->sum('u'));
        $this->assertSame(3*array_sum(range(124,328)), (int)DB::table('v2_stat_user')->sum('d'));
        foreach ([124,257,323,324,328] as $id) {
            $this->assertDatabaseHas('v2_user', ['id'=>$id, 'u'=>6, 'd'=>3*$id]);
            $this->assertDatabaseHas('speedbox_outline_profiles', ['identity'=>md5("$id/2"), 'uploaded'=>2,'downloaded'=>$id]);
        }
        $events[md5('124/1')]['up'] = 100;
        $events[md5('328/3')]['down'] = 0;
        try {
            $ingest->invoke($service, $instance, $events);
            $this->fail('A partial report must not commit earlier batches.');
        } catch (\RuntimeException $error) {
            $this->assertDatabaseHas('v2_user', ['id'=>124,'u'=>6]);
        }
    }

    public function test_late_counters_after_deletion_are_settled_once_per_key_without_credentials(): void
    {
        [$instance, $user, $service] = $this->gateway();
        (require database_path('migrations/2026_06_06_000001_create_user_bot_tables.php'))->up();
        [$a,$b] = OutlineProfile::orderBy('device')->pluck('identity')->all();
        $ingest = new \ReflectionMethod($service, 'ingest');
        $metrics = [$a=>['up'=>10,'down'=>20], $b=>['up'=>30,'down'=>40]];
        $ingest->invoke($service, $instance, $metrics);
        $request = \Illuminate\Http\Request::create('/', 'DELETE', ['confirmed'=>true]);
        $request->setUserResolver(fn () => new \Illuminate\Auth\GenericUser(['id'=>1, 'email'=>'admin@example.test']));
        app(\App\Http\Controllers\Api\Admin\AccountOperationsController::class)->destroy($request, $user->id);
        $table = 'speedbox_outline_final_usage';
        $this->assertDatabaseCount($table, 2);
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn($table, 'secret'));
        $this->assertDatabaseCount('speedbox_outline_profiles', 0);
        $this->assertSame([], (new \ReflectionMethod($service, 'policies'))->invoke($service, $instance)['keys']);
        $metrics[$a]['up'] += 321;
        $metrics[$b]['down'] += 23;
        $ingest->invoke($service, $instance, $metrics);
        $this->assertDatabaseHas($table, ['identity'=>$a, 'confirmed_at'=>0]);
        foreach ([$a,$b] as $identity) $metrics[$identity]['detached'] = true;
        $ingest->invoke($service, $instance, $metrics);
        $ingest->invoke($service, $instance, $metrics);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>123, 'u'=>361,'d'=>83]);
        DB::table($table)->update(['confirmed_at'=>time()-86401]);
        $metrics[$a]['down'] += 7;
        $ingest->invoke($service, $instance, $metrics);
        $this->assertDatabaseCount($table, 1);
        $this->assertDatabaseHas($table, ['identity'=>$a,'downloaded'=>27]);
        DB::table($table)->update(['confirmed_at'=>time()-86401]);
        $ingest->invoke($service, $instance, $metrics);
        $ingest->invoke($service, $instance, $metrics);
        $this->assertDatabaseCount($table, 0);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>123,'u'=>361,'d'=>90]);
        $this->assertDatabaseMissing('v2_user', ['id'=>123]);
    }

    public function test_undeployed_keys_are_retired_only_after_explicit_confirmation(): void
    {
        [$instance, $user] = $this->gateway();
        $keys = OutlineProfile::pluck('identity')->all();
        DB::transaction(function () use ($user) {
            OutlineService::retireAccount($user->id);
            DB::table('v2_user')->where('id', $user->id)->delete();
        });
        $absent = [];
        $this->ssh(function ($server, $request) use (&$absent, $keys) {
            if ($request['action'] === 'report') {
                $this->assertEqualsCanonicalizing($keys, $request['policy']['retired']);
                return ['metrics'=>[], 'absent'=>$absent];
            }
            $this->assertSame([], $request['policy']['keys']);
            return [];
        });
        $service = app(OutlineService::class);
        $table = 'speedbox_outline_final_usage';
        $service->synchronize($instance->id);
        $this->assertSame(2, DB::table($table)->whereNull('confirmed_at')->count());
        $absent = $keys;
        $service->synchronize($instance->id);
        $this->assertSame(2, DB::table($table)->where('confirmed_at','>',0)->count());
        DB::table($table)->update(['confirmed_at'=>time()-86401]);
        $service->synchronize($instance->id);
        $this->assertDatabaseCount($table, 0);
        $this->assertDatabaseCount('v2_stat_user', 0);
    }

    public function test_admin_key_counts_use_fresh_ordered_samples_without_rewriting_idle_rows(): void
    {
        [$instance] = $this->gateway();
        $a = OutlineProfile::first()->identity;
        $online = app(\App\Services\ManagedVpnOnline::class);
        $read = fn () => app(\App\Http\Controllers\Api\Admin\OutlineController::class)->index()->getData(true)['data'][0];
        $this->assertNull($read()['active_keys']);
        $now = time();
        $sample = ['sampled_at'=>$now, 'sampled_ns'=>100, 'online'=>[$a=>$now], 'active_keys'=>2];
        $online->observeOutlineSync($instance, $sample, $now);
        $this->assertSame(1, $read()['accounts_count']);
        $this->assertSame(2, $read()['active_keys']);
        $this->assertSame(1, $read()['online_keys']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $online->observeOutlineSync($instance, ['sampled_ns'=>101] + $sample, $now);
            foreach (DB::getQueryLog() as $query) $this->assertStringStartsWith('select', $query['query']);
        } finally {
            DB::disableQueryLog();
        }
        $online->observeOutlineSync($instance, ['sampled_ns'=>90, 'online'=>[], 'active_keys'=>0] + $sample, $now);
        $this->assertSame(1, $read()['online_keys']);
        $online->observeOutlineSync($instance, ['sampled_ns'=>102, 'online'=>[], 'active_keys'=>0] + $sample, $now);
        $this->assertSame(0, $read()['active_keys']);
        $this->assertSame(0, $read()['online_keys']);
        $this->travel(46)->seconds();
        $this->assertNull($read()['online_keys']);
        $this->assertNull($read()['active_keys']);
    }

    public function test_transfer_settles_before_cutover_and_preserves_links(): void
    {
        [$instance, $user, $service] = $this->gateway();
        $links = $service->credentials($user)->all();
        $target = ManagedServer::create(['name'=>'Transfer destination','host'=>'target.example.test']);
        $identity = OutlineProfile::first()->identity;
        OutlineProfile::where('identity',$identity)->update(['last_seen_at'=>time()]);
        $calls = [];
        $this->ssh(function ($server,$request) use (&$calls,$identity) {
            $calls[] = [$server->host, $request['action']];
            if ($request['action'] === 'stop') return ['stopped'=>true,'metrics'=>[$identity=>['up'=>15,'down'=>30]]];
            $this->assertSame(['up'=>15,'down'=>30], $request['policy']['baseline'][$identity]);
            return [];
        });
        $transfer = app(\App\Services\ManagedVpnTransfer::class);
        $transfer->enqueue('outline',$instance,['managed_server_id'=>$target->id],false);
        $op = \App\Models\VpnOperation::where('action','transfer')->firstOrFail();
        $this->assertTrue($transfer->execute($op));
        $this->assertSame('succeeded',$op->fresh()->status);
        $this->assertTrue($transfer->execute($op));
        $this->assertSame([['outline.example.test','stop'],[$target->host,'apply']],$calls);
        $this->assertSame($links,$service->credentials($user)->all());
        $this->assertDatabaseHas('v2_user',['id'=>123,'u'=>15,'d'=>30]);
        $this->assertDatabaseHas('speedbox_outline_profiles',['identity'=>$identity,'last_seen_at'=>0]);
    }

    public function test_disable_requires_confirmation_and_retries_without_reapplying(): void
    {
        [$instance] = $this->gateway();
        $instance->update(['enabled'=>false,'status'=>'stopping']);
        $confirmed = false;
        $this->ssh(function ($server,$request) use (&$confirmed) {
            $this->assertSame('stop',$request['action']);
            return ['stopped'=>$confirmed,'metrics'=>[]];
        });
        $service = app(OutlineService::class);
        $service->synchronize($instance->id);
        $this->assertSame('stop_failed',$instance->fresh()->status);
        $confirmed = true;
        $service->synchronize($instance->id);
        $this->assertSame('disabled',$instance->fresh()->status);
    }

    public function test_failed_destination_never_schedules_removal_of_the_unreachable_source(): void
    {
        [$source] = $this->gateway();
        $target = ManagedServer::create(['name' => 'New host', 'host' => 'new.example.test']);
        $this->ssh(function ($server, $request) use ($source) {
            if ($server->id === $source->managed_server_id) throw new \RuntimeException('No route to host', 1001);
            if ($request['action'] === 'apply') throw new \RuntimeException('Port unavailable');
            return [];
        });
        $transfer = app(\App\Services\ManagedVpnTransfer::class);
        $transfer->enqueue('outline', $source, ['managed_server_id' => $target->id], false);
        $op = \App\Models\VpnOperation::where('action','transfer')->firstOrFail();
        $this->assertTrue($transfer->execute($op));
        $this->assertSame('failed', $op->fresh()->status);
        $this->assertEquals($source->managed_server_id, $source->fresh()->managed_server_id);
        $this->assertSame(0, DB::table('speedbox_vpn_cleanup')->count());
    }

    public function test_delete_checks_active_accounts_before_attempting_remote_removal(): void
    {
        [$instance, , $service] = $this->gateway();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->expectExceptionMessage('اکانت فعال');
        app(\App\Http\Controllers\Api\Admin\OutlineController::class)->destroy(
            $instance->id, $service, app(\App\Services\VpnServiceRetirement::class)
        );
    }

    public function test_outline_deletion_defers_unreachable_hosts(): void
    {
        [$i,$user]=$this->gateway();
        DB::table('v2_user')->where('id',$user->id)->update(['expired_at'=>time()-1]);
        \App\Models\VpnOperation::where('service_type','outline')->update(['status'=>'succeeded']);

        $ssh = \Mockery::mock(\App\Services\SshExecutor::class);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($seconds, $callback) => $callback());
        $ssh->shouldReceive('run')->atLeast()->once()->andThrow(new \RuntimeException('No route to host',1001));
        $this->app->instance(\App\Services\SshExecutor::class,$ssh);

        $service=app(OutlineService::class);
        app(\App\Http\Controllers\Api\Admin\OutlineController::class)->destroy($i->id,$service,app(\App\Services\VpnServiceRetirement::class));
        $service->synchronize($i->id);
        $this->assertNull($i->fresh());
        $this->assertSame(1, DB::table('speedbox_vpn_cleanup')->count());
    }

}
