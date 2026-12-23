<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Admin\{AnyConnectController, WireGuardController};
use App\Models\{AnyConnectAccount, AnyConnectInstance, ManagedServer, VpnOperation, WireGuardInstance};
use App\Services\{AnyConnectCertificate, AnyConnectNetwork, AnyConnectService, BotAccountMessages, PanelAccountActionService, SubscriptionReservationService, SubscriptionServiceType, VpnServiceRetirement};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Queue};
use Illuminate\Support\Str;

final class AnyConnectSubscriptionsTest extends ReservationTestCase
{
    private function setupAccount(): object
    {
        Queue::fake();
        (require database_path('migrations/2026_10_08_000001_create_speedbox_infrastructure_tables.php'))->up();
        (require database_path('migrations/2026_11_24_000001_add_anyconnect_service.php'))->up();
        (require database_path('migrations/2026_11_24_000002_add_anyconnect_certificate_settings.php'))->up();

        $instance = AnyConnectInstance::create([
            'name' => 'Fixture AnyConnect', 'owner_id' => (string) Str::uuid(), 'managed_server_id' => 1,
            'endpoint_host' => 'vpn.example.test', 'endpoint_port' => 443, 'listen_port' => 443,
            'network' => '10.90.1.0/24', 'mtu' => 1300, 'dns' => ['1.1.1.1'], 'radius_secret' => str_repeat('a', 64),
            'status' => 'ready', 'enabled' => 1, 'last_synced_at' => now(),
        ]);
        DB::table('v2_plan')->whereIn('id', [10, 20])->update([
            'service_type' => 'anyconnect', 'anyconnect_instance_id' => $instance->id,
        ]);
        DB::table('panel_tariff_groups')->where('id', 1)->update(['service_type' => 'anyconnect']);
        DB::table('v2_user')->insert([
            'id' => 100, 'email' => 'alice@rep.com', 'password' => 'unused',
            'uuid' => (string) Str::uuid(), 'token' => str_repeat('a', 32), 'group_id' => 0,
            'plan_id' => 10, 'service_type' => 'anyconnect', 'anyconnect_instance_id' => $instance->id,
            'transfer_enable' => 250 * 1073741824, 'u' => 0, 'd' => 0,
            'expired_at' => time() + 86400, 'account_group_type' => 'time', 'account_tariff_group_id' => 1,
            'account_plan_key' => '1m', 'created_at' => time(), 'updated_at' => time(),
        ]);
        $account = DB::table('v2_user')->find(100);
        app(AnyConnectService::class)->provision($account);
        return $account;
    }

    public function test_vpn_management_lists_include_the_latest_operation_for_each_service(): void
    {
        (require database_path('migrations/2026_10_08_000001_create_speedbox_infrastructure_tables.php'))->up();
        (require database_path('migrations/2026_11_24_000003_create_speedbox_vpn_operations.php'))->up();

        $server = ManagedServer::create(['name' => 'Fixture server', 'host' => 'vpn.example.test']);
        $account = $this->setupAccount();
        $anyConnectId = (int) $account->anyconnect_instance_id;
        $wireGuard = WireGuardInstance::create([
            'name' => 'Fixture WireGuard', 'managed_server_id' => $server->id,
            'interface' => 'sbw123456789', 'network' => '10.91.1.0/24',
            'mode' => 'direct', 'endpoint_host' => $server->host,
            'endpoint_port' => 51820, 'listen_port' => 51820, 'dns' => ['1.1.1.1'],
        ]);

        $anyConnectController = app(AnyConnectController::class);
        $wireGuardController = app(WireGuardController::class);
        $this->assertNull($anyConnectController->index()->getData(true)['data'][0]['operation']);
        $this->assertNull($wireGuardController->index()->getData(true)['data'][0]['operation']);

        VpnOperation::record('anyconnect', $anyConnectId, 'install');
        VpnOperation::start('anyconnect', $anyConnectId)->recordProgress(100, 'Installed', 'succeeded');
        VpnOperation::record('anyconnect', $anyConnectId, 'sync');
        VpnOperation::record('wireguard', $wireGuard->id, 'install');
        VpnOperation::start('wireguard', $wireGuard->id)->recordProgress(35, 'Installing');

        $anyConnect = $anyConnectController->index()->getData(true)['data'][0];
        $wireGuard = $wireGuardController->index()->getData(true)['data'][0];
        $this->assertSame('sync', $anyConnect['operation']['action']);
        $this->assertSame('queued', $anyConnect['operation']['status']);
        $this->assertSame('install', $wireGuard['operation']['action']);
        $this->assertSame('running', $wireGuard['operation']['status']);
        $this->assertSame(35, $wireGuard['operation']['progress']);
        $this->assertNotEmpty($anyConnect['operation']['updated_at']);
        $this->assertNotEmpty($wireGuard['operation']['updated_at']);
    }

    public function test_certificate_secret_is_encrypted_and_absent_from_the_api(): void
    {
        $user = $this->setupAccount();
        $instance = AnyConnectInstance::findOrFail($user->anyconnect_instance_id);
        $this->assertSame('existing', $instance->certificate['mode']);
        $input = Request::create('/', 'POST', ['certificate' => [
            'mode' => 'dns', 'dns_provider' => 'cloudflare',
            'dns_env' => ['CLOUDFLARE_DNS_API_TOKEN' => 'fixture-certificate-secret'],
        ]]);
        $config = AnyConnectCertificate::settings($input, $instance->endpoint_host);
        $instance->update(['certificate_config' => $config]);
        $fresh = $instance->refresh();
        $this->assertSame($config, $fresh->certificate_config);
        $this->assertStringNotContainsString('fixture-certificate-secret', $fresh->getRawOriginal('certificate_config'));
        $this->assertStringNotContainsString('fixture-certificate-secret', $fresh->toJson());
        $this->assertArrayNotHasKey('certificate_config', $fresh->toArray());
        $this->assertSame(['CLOUDFLARE_DNS_API_TOKEN'], $fresh->certificate['saved_dns_fields']);
    }

    public function test_tunnel_allocates_network_and_port_using_both_managed_servers(): void
    {
        $this->setupAccount();
        $allocator = app(AnyConnectNetwork::class);
        $settings = [
            'managed_server_id' => 1, 'ingress_server_id' => 2, 'listen_port' => 9443, 'endpoint_port' => 8443,
        ];
        $first = $allocator->allocate($settings);
        $this->assertSame('10.90.16.0/20', $first['network']);
        $this->assertSame('10.251.1.0/30', $first['link_network']);
        $this->assertSame(51821, $first['link_port']);
        AnyConnectInstance::create($first + [
            'name' => 'Tunnel Fixture', 'owner_id' => (string) Str::uuid(), 'endpoint_host' => 'tunnel.example.test',
            'dns' => ['1.1.1.1'], 'mtu' => 1300, 'radius_secret' => str_repeat('b', 64),
        ]);
        $second = $allocator->allocate(array_replace($settings, ['listen_port' => 9444, 'endpoint_port' => 8444]));
        $this->assertSame('10.90.32.0/20', $second['network']);
        $this->assertSame('10.251.1.4/30', $second['link_network']);
        $this->assertSame(51822, $second['link_port']);
    }

    public function test_http_certificate_defaults_to_port_80_and_preserves_custom_port(): void
    {
        $request = Request::create('/', 'POST', ['certificate' => ['mode' => 'http']]);
        $this->assertSame(80, AnyConnectCertificate::settings($request, 'vpn.example.test')['http_port']);
        $this->assertSame(8080, AnyConnectCertificate::settings(
            $request, 'vpn.example.test', ['mode' => 'http', 'http_port' => 8080]
        )['http_port']);
        $request = Request::create('/', 'POST', ['certificate' => ['mode' => 'http', 'http_port' => 8443]]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        AnyConnectCertificate::settings($request, 'vpn.example.test', endpointPort: 8443);
    }

    public function test_delivery_uses_the_encrypted_connection_password_and_the_existing_message_layout(): void
    {
        $user = $this->setupAccount();
        $credentials = app(AnyConnectService::class)->credentials($user);
        $this->assertSame(4, strlen($credentials['password']));
        $this->assertNotSame($credentials['password'], DB::table('speedbox_anyconnect_accounts')->value('password'));
        $this->assertTrue(password_verify($credentials['password'], AnyConnectAccount::findOrFail(100)->password_hash));
        $text = BotAccountMessages::created($user, 'https://panel.example.test/subscribe/fixture');
        $this->assertStringStartsWith('✅ اکانت شما با موفقیت ساخته شد', $text);
        $this->assertStringContainsString('<code>alice-rep</code>', $text);
        $this->assertStringContainsString('<code>vpn.example.test</code>', $text);
        $this->assertStringContainsString('🛡 سرویس: <b>AnyConnect</b>', $text);
    }

    public function test_two_countries_share_password_and_account_usage(): void
    {
        $user = $this->setupAccount();
        (require database_path('migrations/2026_12_19_000002_vpn_countries.php'))->up();
        $first = AnyConnectInstance::findOrFail($user->anyconnect_instance_id);
        $second = $first->replicate();
        $second->fill(['owner_id'=>(string)Str::uuid(),'managed_server_id'=>2,'endpoint_host'=>'two.example.test'])->save();
        DB::transaction(fn()=>\App\Services\VpnCountries::apply(DB::table('v2_plan')->find(10),[$first->id,$second->id]));
        $user = DB::table('v2_user')->find(100);
        $service = app(AnyConnectService::class);
        $service->rotate($user,'rotate42');
        $info = $service->credentials($user);
        $this->assertSame(['rotate42','rotate42'],array_column($info['countries'],'password'));
        $message = BotAccountMessages::created($user, 'https://panel.example.test/s/demo');
        [$summary, $credentials, $link] = explode(BotAccountMessages::DIVIDER, $message);
        $this->assertSame(1, substr_count($summary, 'نام کاربری'));
        $this->assertSame(1, substr_count($credentials, 'نام کاربری'));
        $this->assertStringContainsString('رمز عبور', $credentials);
        $this->assertStringContainsString('لینک اطلاعات اشتراک', $link);
        foreach ([$first,$second] as $host) {
            $report = [100=>['uploaded'=>40,'downloaded'=>80,'online'=>1]];
            $service->ingest($host,$report);
            $service->ingest($host,$report);
        }
        $this->assertDatabaseHas('v2_user',['id'=>100,'u'=>80,'d'=>160]);
        DB::table('v2_user')->where('id',100)->update(['device_limit'=>2,'speed_limit'=>17,'transfer_enable'=>1001]);
        $rows = [$service->accountPolicies($first->id)[0],$service->accountPolicies($second->id)[0]];
        $this->assertSame([1,1],array_column($rows,'connections'));
        $this->assertSame([17,17],array_column($rows,'speed'));
        $this->assertSame([8500,8500],array_column($rows,'speed_kbps'));
        $this->assertSame(761,array_sum(array_column($rows,'quota')) - 2*240);
        DB::table('v2_user')->where('id',100)->update(['device_limit'=>1]);
        $this->sustainedOverlap('anyconnect', $user, $first->id, $second->id);
        $this->assertTrue($service->accountPolicies($second->id)[0]['banned']);
    }

    public function test_repeated_accounting_is_idempotent_and_reserved_renewal_keeps_credentials(): void
    {
        $user = $this->setupAccount();
        $service = app(AnyConnectService::class);
        $password = $service->credentials($user)['password'];
        $instance = AnyConnectInstance::findOrFail($user->anyconnect_instance_id);
        $report = [100 => ['uploaded' => 400, 'downloaded' => 800, 'online' => 2]];
        $service->ingest($instance, $report);
        $service->ingest($instance, $report);
        $this->assertDatabaseHas('v2_user', ['id' => 100, 'u' => 400, 'd' => 800]);
        $this->assertDatabaseHas('speedbox_anyconnect_accounts', ['user_id' => 100, 'online' => 2]);

        $result = app(PanelAccountActionService::class)->renewAccountForPanelUser(
            DB::table('panel_users')->find(1), $user->email, '3m', 1,
        );
        $this->assertTrue($result['reserved'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
        DB::table('v2_user')->where('id', 100)->update(['expired_at' => time() - 1]);
        $this->assertTrue(app(SubscriptionReservationService::class)->activateIfDue(100));
        $fresh = DB::table('v2_user')->find(100);
        $this->assertSame($password, $service->credentials($fresh)['password']);
        $service->ingest($instance, $report);
        $this->assertDatabaseHas('v2_user', ['id' => 100, 'u' => 0, 'd' => 0, 'plan_id' => 20]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>100, 'u'=>400, 'd'=>800]);
    }

    public function test_unchanged_usage_needs_one_read_but_time_based_reservations_still_activate(): void
    {
        $user = $this->setupAccount();
        $service = app(AnyConnectService::class);
        $instance = AnyConnectInstance::findOrFail($user->anyconnect_instance_id);
        $report = [100 => ['uploaded' => 100, 'downloaded' => 70, 'online' => 1]];
        $service->ingest($instance, $report);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $service->ingest($instance, $report);
            $this->assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
        $result = app(PanelAccountActionService::class)->renewAccountForPanelUser(
            DB::table('panel_users')->find(1), $user->email, '3m', 1,
        );
        $this->assertTrue($result['reserved']);
        DB::table('v2_user')->where('id', 100)->update(['expired_at' => time() - 1]);
        $service->ingest($instance, $report);
        $this->assertDatabaseHas('v2_user', ['id' => 100, 'u' => 0, 'd' => 0, 'plan_id' => 20]);
    }

    public function test_online_only_changes_never_rebill_usage_and_lower_counters_are_rejected(): void
    {
        $user = $this->setupAccount();
        $service = app(AnyConnectService::class);
        $instance = AnyConnectInstance::findOrFail($user->anyconnect_instance_id);
        $usage = ['uploaded' => 55, 'downloaded' => 90];
        foreach ([2, 1, 0, 1] as $count) {
            $service->ingest($instance, [100 => $usage + ['online' => $count]]);
            $this->assertDatabaseHas('speedbox_anyconnect_accounts', ['user_id' => 100, 'online' => $count]);
        }
        $this->assertDatabaseHas('v2_user', ['id' => 100, 'u' => 55, 'd' => 90]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>100, 'u'=>55, 'd'=>90]);
        $this->expectException(\RuntimeException::class);
        $service->ingest($instance, [100 => ['uploaded' => 54, 'downloaded' => 90, 'online' => 1]]);
    }

    public function test_no_expiry_and_no_speed_limit_survive_policy_sync(): void
    {
        $user = $this->setupAccount();
        DB::table('v2_user')->where('id', 100)->update(['expired_at' => 0, 'device_limit' => 2, 'speed_limit' => 0]);
        $policy = app(AnyConnectService::class)->accountPolicies($user->anyconnect_instance_id)[0];
        $this->assertNull($policy['expires']);
        $this->assertSame(2, $policy['connections']);
        $this->assertSame(0, $policy['speed']);
    }

    public function test_retirement_keeps_ended_account_and_allows_rebinding(): void
    {
        $account = $this->setupAccount();
        $instanceId = (int) $account->anyconnect_instance_id;
        $retirement = app(VpnServiceRetirement::class);

        try {
            $retirement->assertDeletable('anyconnect', $instanceId);
            $this->fail('An active account must block service retirement.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }

        DB::table('v2_user')->where('id', 100)->update(['expired_at' => time() - 1]);
        DB::transaction(fn () => $retirement->retire('anyconnect', $instanceId));

        $detached = DB::table('v2_user')->find(100);
        $this->assertNotNull($detached);
        $this->assertNull($detached->anyconnect_instance_id);
        $this->assertDatabaseMissing('speedbox_anyconnect_accounts', ['instance_id' => $instanceId]);
        $this->assertDatabaseHas('speedbox_account_operations', [
            'user_id' => 100, 'action' => 'vpn_service_retired',
        ]);
        $this->assertSame(0, (int) DB::table('panel_plan')->where('v2_plan_id', 20)->max('enable'));

        $replacement = AnyConnectInstance::create([
            'name' => 'Replacement AnyConnect', 'owner_id' => (string) Str::uuid(), 'managed_server_id' => 2,
            'endpoint_host' => 'new-vpn.example.test', 'endpoint_port' => 443, 'listen_port' => 443,
            'network' => '10.90.2.0/24', 'mtu' => 1300, 'dns' => ['1.1.1.1'], 'radius_secret' => str_repeat('b', 64),
            'status' => 'ready', 'enabled' => 1, 'last_synced_at' => now(),
        ]);
        DB::table('v2_plan')->where('id', 20)->update(['anyconnect_instance_id' => $replacement->id]);
        DB::table('panel_plan')->where('v2_plan_id', 20)->update(['enable' => 1]);

        SubscriptionServiceType::same($detached, 20);
        $snapshot = app(SubscriptionReservationService::class)->snapshot(
            DB::table('panel_users')->find(1), 1, '1m'
        );
        $this->assertSame($replacement->id, (int) $snapshot['update']['anyconnect_instance_id']);
    }

    public function test_retired_account_is_revoked_and_only_new_bytes_are_recorded_after_deletion(): void
    {
        $user = $this->setupAccount();
        (require database_path('migrations/2026_12_16_000002_anyconnect_final_usage.php'))->up();
        (require database_path('migrations/2026_10_10_000003_create_connection_admission_leases.php'))->up();
        (require database_path('migrations/2026_06_06_000001_create_user_bot_tables.php'))->up();
        $service = app(AnyConnectService::class);
        $instance = AnyConnectInstance::findOrFail($user->anyconnect_instance_id);
        $service->ingest($instance, [100=>['uploaded'=>50,'downloaded'=>40,'online'=>1]]);
        // Complete the fake provisioning job before expecting another unique dispatch.
        app(\Illuminate\Bus\UniqueLock::class)->release(new \App\Jobs\SyncAnyConnect($instance->id));
        Queue::fake();
        $request = Request::create('/','DELETE',['confirmed'=>true]);
        $request->setUserResolver(fn()=>new \Illuminate\Auth\GenericUser(['id'=>1,'email'=>'admin@example.test']));
        app(\App\Http\Controllers\Api\Admin\AccountOperationsController::class)->destroy($request,100);
        Queue::assertPushed(\App\Jobs\SyncAnyConnect::class);
        $this->assertDatabaseCount('speedbox_anyconnect_accounts', 0);
        $this->assertSame([], $service->accountPolicies($instance->id));
        $this->assertSame([100], $service->reportPolicy($instance)['retired_ids']);
        $service->ingest($instance, [100=>['uploaded'=>60,'downloaded'=>43,'online'=>1]]);
        $this->assertNull(DB::table('speedbox_anyconnect_final_usage')->value('confirmed_at'));
        $final = [100=>['uploaded'=>66,'downloaded'=>61,'online'=>0,'detached'=>true]];
        $service->ingest($instance, $final);
        $service->ingest($instance, $final);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>100,'u'=>66,'d'=>61]);
        DB::table('speedbox_anyconnect_final_usage')->update(['confirmed_at'=>time()-86401]);
        $service->ingest($instance, $final);
        $this->assertDatabaseCount('speedbox_anyconnect_final_usage',0);
        $this->assertDatabaseCount('v2_user', 0);
    }

    public function test_migration_preserves_expired_accounts_and_only_moves_orphan_counters(): void
    {
        $this->setupAccount();
        DB::table('v2_user')->where('id',100)->update(['expired_at'=>time()-5]);
        $row = (array)DB::table('speedbox_anyconnect_accounts')->first();
        DB::table('speedbox_anyconnect_accounts')->insert(array_replace($row,['user_id'=>101,'uploaded'=>17]));
        $migration = require database_path('migrations/2026_12_16_000002_anyconnect_final_usage.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseCount('speedbox_anyconnect_accounts',1);
        $this->assertDatabaseHas('speedbox_anyconnect_accounts', ['user_id'=>100]);
        $this->assertDatabaseHas('speedbox_anyconnect_final_usage',['user_id'=>101,'uploaded'=>17]);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('speedbox_anyconnect_final_usage','password'));
    }

    public function test_capacity_is_distinct_from_users_and_unknown_when_stale(): void
    {
        $user = $this->setupAccount();
        (require database_path('migrations/2026_11_24_000003_create_speedbox_vpn_operations.php'))->up();
        $instance = AnyConnectInstance::findOrFail($user->anyconnect_instance_id);
        AnyConnectAccount::whereKey(100)->update(['online'=>2]);
        $read = fn () => app(AnyConnectController::class)->index()->getData(true)['data'][0];
        $row = $read();
        $this->assertEquals(240,$row['capacity']);
        $this->assertEquals(2,$row['connections']);
        $this->assertEquals(1,$row['users_online']);
        $instance->update(['network'=>'10.90.0.0/20','last_synced_at'=>now()->subMinute()]);
        $row = $read();
        $this->assertEquals(4000,$row['capacity']);
        $this->assertNull($row['connections']);
    }

    public function test_nested_wireguard_network_is_skipped_and_manual_overlap_rejected(): void
    {
        $this->setupAccount();
        WireGuardInstance::create([
            'name'=>'WireGuard', 'managed_server_id'=>1, 'interface'=>'sbw123456789', 'network'=>'10.90.21.0/24',
            'mode'=>'direct', 'endpoint_host'=>'wire.example.test', 'endpoint_port'=>51820, 'listen_port'=>51820,
            'dns'=>['1.1.1.1'], 'mtu'=>1300,
        ]);
        $allocator = app(AnyConnectNetwork::class);
        $settings = ['managed_server_id'=>1,'endpoint_port'=>444,'listen_port'=>444];
        $this->assertSame('10.90.32.0/20',$allocator->allocate($settings)['network']);
        $this->assertSame('10.90.33.0/24',$allocator->allocate($settings+['network'=>'10.90.33.0/24'])['network']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $allocator->allocate($settings+['network'=>'10.90.16.0/20']);
    }

    public function test_four_thousand_samples_are_batched_replay_safe_and_validated_before_writes(): void
    {
        $account = $this->setupAccount();
        $instance = AnyConnectInstance::findOrFail($account->anyconnect_instance_id);
        $service = app(AnyConnectService::class);
        $base = (array)DB::table('speedbox_anyconnect_accounts')->first();
        foreach (array_chunk(range(101,4099),10) as $ids) {
            $users = $accounts = [];
            foreach ($ids as $id) {
                $users[] = array_replace((array)$account,['id'=>$id,'email'=>"load$id@rep.com",
                    'uuid'=>(string)Str::uuid(),'token'=>bin2hex(random_bytes(16))]);
                $accounts[] = array_replace($base, ['user_id'=>$id]);
            }
            DB::table('v2_user')->insert($users);
            DB::table('speedbox_anyconnect_accounts')->insert($accounts);
        }
        $report = array_fill(100,4000,['uploaded'=>31,'downloaded'=>23,'online'=>1]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $service->ingest($instance, $report);
            $this->assertLessThan(250,count(DB::getQueryLog()));
            DB::flushQueryLog();
            $service->ingest($instance, $report);
            $this->assertCount(1,DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertEquals(4000,DB::table('speedbox_anyconnect_accounts')->sum('online'));
        $this->assertEquals(124000,DB::table('v2_user')->sum('u'));
        $this->assertEquals(92000,DB::table('v2_stat_user')->sum('d'));
        $report[100]['uploaded'] = 150;
        $report[4099]['downloaded'] = 20;
        try {
            $service->ingest($instance, $report);
            $this->fail('Decreasing counter accepted');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('کاهش', $error->getMessage());
        }
        $this->assertEquals(124000,DB::table('v2_user')->sum('u'));
    }
}
