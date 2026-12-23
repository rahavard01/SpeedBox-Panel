<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\WireGuardAccountController;
use App\Jobs\SyncWireGuard;
use App\Models\{ManagedServer, VpnOperation, WireGuardInstance, WireGuardPeer};
use App\Services\{SshExecutor, WireGuardService};
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Queue};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class WireGuardRuntimeTest extends ReservationTestCase
{
    private WireGuardInstance $instance;
    private WireGuardService $service;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_15_000002_defer_vpn_cleanup.php'))->up();
        Queue::fake();
        (require database_path('migrations/2026_10_08_000001_create_speedbox_infrastructure_tables.php'))->up();
        (require database_path('migrations/2026_11_24_000003_create_speedbox_vpn_operations.php'))->up();
        (require database_path('migrations/2026_12_03_000001_add_wireguard_peer_activity.php'))->up();
        $server = ManagedServer::create(['name'=>'Exit', 'host'=>'vpn.example.test']);
        $this->service = app(WireGuardService::class);
        $this->instance = WireGuardInstance::create([
            'name'=>'Fixture', 'managed_server_id'=>$server->id, 'interface'=>'sbw1',
            'network'=>'10.87.1.0/24', 'listen_port'=>51820, 'mode'=>'direct', 'endpoint_host'=>$server->host,
            'endpoint_port'=>51820, 'dns'=>['1.1.1.1'], 'mtu'=>1380, 'enabled'=>true,
            'public_key'=>base64_encode(random_bytes(32)), 'status'=>'ready', 'last_synced_at'=>now(),
        ]);
        DB::table('v2_plan')->whereIn('id',[10,20])->update([
            'service_type'=>'wireguard', 'wireguard_instance_id'=>$this->instance->id,
        ]);
    }

    private function addUser(int $id, int $limit=1): WireGuardPeer
    {
        DB::table('v2_user')->insert([
            'id'=>$id, 'email'=>"user$id@rep.com", 'password'=>'unused', 'uuid'=>(string) Str::uuid(),
            'token'=>bin2hex(random_bytes(16)), 'group_id'=>0, 'plan_id'=>10, 'service_type'=>'wireguard',
            'wireguard_instance_id'=>$this->instance->id, 'transfer_enable'=>10000, 'u'=>0, 'd'=>0,
            'device_limit'=>$limit, 'speed_limit'=>0, 'expired_at'=>0, 'created_at'=>time(), 'updated_at'=>time(),
        ]);
        return $this->service->provision(DB::table('v2_user')->find($id));
    }

    private function completePriorSync(): void
    {
        // A fake queue does not run the worker that normally releases this unique lock.
        (new \Illuminate\Bus\UniqueLock(app(\Illuminate\Contracts\Cache\Repository::class)))
            ->release(new SyncWireGuard($this->instance->id));
        Queue::fake();
    }

    public function test_country_batches_reserve_five_hosts_without_materializing_idle_profiles(): void
    {
        $this->instance->update(['network'=>'10.87.0.0/20']);
        $ids = [$this->instance->id];
        foreach (range(2,5) as $n) {
            $host = $this->instance->replicate();
            $host->fill(['name'=>'Zone '.$n,'owner_id'=>(string)Str::uuid(),'interface'=>'sbw'.$n,
                'network'=>'10.'.(86+$n).'.0.0/20','listen_port'=>51819+$n,'endpoint_host'=>"zone$n.example.test",
                'endpoint_port'=>51819+$n])->save();
            $ids[] = $host->id;
        }
        $rows = [];
        foreach (range(1,250) as $n) {
            $rows[] = ['id'=>1000+$n,'email'=>"batch$n@rep.com",'password'=>'unused','uuid'=>(string)Str::uuid(),
                'token'=>bin2hex(random_bytes(16)), 'group_id'=>0,'plan_id'=>10, 'service_type'=>'wireguard',
                'wireguard_instance_id'=>$ids[0], 'transfer_enable'=>100000, 'u'=>45, 'd'=>55, 'device_limit'=>2,
                'speed_limit'=>0, 'expired_at'=>0, 'created_at'=>time(), 'updated_at'=>time()];
        }
        foreach (array_chunk($rows,50) as $chunk) DB::table('v2_user')->insert($chunk);
        $plan = DB::table('v2_plan')->find(10);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $t = hrtime(true);
        DB::transaction(fn()=>\App\Services\VpnCountries::apply($plan,$ids));
        $elapsed = (hrtime(true)-$t)/1e6;
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        if (getenv('SPEEDBOX_TEST_STATS')) fwrite(STDERR,"250 accounts, 5 countries: $queries SQL, $elapsed ms\n");
        $this->assertLessThan(250,$queries);
        Queue::assertPushed(SyncWireGuard::class,5);
        $this->assertSame(0,WireGuardPeer::count());
        $this->assertSame(2500,(int) DB::table('speedbox_wg_country_slots')->sum('slots'));
        $this->assertSame(25000,(int) DB::table('v2_user')->where('plan_id',10)->sum(DB::raw('u+d')));
        $user = DB::table('v2_user')->find(1001);
        $this->service->profiles(\App\Services\VpnCountries::choose($user,$ids[3]));
        $this->assertSame(2,WireGuardPeer::count());
        $this->assertSame(2498,(int) DB::table('speedbox_wg_country_slots')->sum('slots'));
    }

    public function test_country_plan_edits_preserve_accounts_unless_applied_and_reject_stale_edits(): void
    {
        $first = $this->instance;
        $second = $first->replicate();
        $second->fill(['name'=>'🇹🇷 ترکیه','owner_id'=>(string)Str::uuid(),'interface'=>'sbw2','network'=>'10.88.1.0/24','listen_port'=>51821,
            'endpoint_host'=>'tr.example.test','endpoint_port'=>51821])->save();
        $ids = [$first->id,$second->id];
        $this->addUser(509);
        $controller = app(\App\Http\Controllers\Api\Admin\InfrastructureController::class);
        $save = function (array $original, array $selection, bool $force) use ($controller) {
            $request = Request::create('/plans/10','PUT',[
                'service_type'=>'wireguard', 'name'=>'Test', 'transfer_enable'=>60, 'device_limit'=>1,
                'wireguard_instance_id'=>$selection[0], 'country_ids'=>$selection,
                'original_country_ids'=>$original, 'force_update'=>$force,
            ]);
            return $controller->savePlan($request,10);
        };
        $save([$first->id],$ids,false);
        $this->assertSame($ids,\App\Services\VpnCountries::ids(DB::table('v2_plan')->find(10)));
        $this->assertSame([$first->id],\App\Services\VpnCountries::ids(DB::table('v2_user')->find(509)));
        $save($ids,[$second->id],true);
        $this->assertSame([$second->id],\App\Services\VpnCountries::ids(DB::table('v2_user')->find(509)));
        $this->assertSame(1,\App\Services\WireGuardCapacity::reserved(509,$second->id));
        try {
            $save($ids,[$first->id],true);
            $this->fail('A stale editor must not overwrite the new selection');
        } catch (HttpException $e) {
            $this->assertSame(409,$e->getStatusCode());
        }
    }

    public function test_country_capacity_is_held_before_lazy_keys_and_usage_survives_removal(): void
    {
        $first = $this->instance;
        $second = $first->replicate();
        $second->fill(['name'=>'🇹🇷 ترکیه','owner_id'=>(string)Str::uuid(),'interface'=>'sbw2','network'=>'10.88.1.0/24','listen_port'=>51821,
            'endpoint_host'=>'tr.example.test','endpoint_port'=>51821])->save();
        $ids = [$first->id,$second->id];
        DB::table('v2_plan')->where('id',10)->update(['vpn_countries'=>json_encode($ids),'device_limit'=>2]);
        $result = app(\App\Services\V2UserCreator::class)->createUsers('admin',10,1,'1m');
        $this->assertSame([],$result['errors']);
        $user = DB::table('v2_user')->find($result['created'][0]['id']);
        $this->assertSame(0,WireGuardPeer::count());
        $this->assertEquals(4,DB::table('speedbox_wg_country_slots')->sum('slots'));
        $tr = \App\Services\VpnCountries::choose($user,$second->id);
        $peers = $this->service->profiles($tr);
        $this->assertCount(2,$peers);
        $this->assertEquals(2,DB::table('speedbox_wg_country_slots')->sum('slots'));
        $this->assertSame($peers[0]->id,$this->service->profiles($tr)[0]->id);
        $this->assertStringContainsString('tr.example.test',$this->service->config($user,$peers[0]));
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_.+-]{1,15}\.conf$/',$this->service->filename($tr,$peers[0]));
        $de = $this->service->profiles($user);
        $this->assertTrue($this->service->policy($second)['peers'][0]['enabled']);
        $this->assertSame(0,DB::table('speedbox_wg_country_slots')->count());
        WireGuardPeer::where('user_id',$user->id)->update(['last_activity_at'=>time()]);
        DB::table('v2_user')->where('id',$user->id)->update(['speed_limit'=>1]);
        foreach ([$first, $second] as $server) {
            $this->assertSame(500, $this->service->policy($server)['accounts'][$user->id]['speed_kbps']);
        }
        $this->sustainedOverlap('wireguard', $user, $first->id, $second->id);
        $this->assertSame([false,false],array_column($this->service->policy($second)['peers'],'enabled'));
        WireGuardPeer::where('instance_id',$first->id)->update(['last_activity_at'=>0]);
        $this->assertSame([true,true],array_column($this->service->policy($second)['peers'],'enabled'));
        $this->assertSame(4,WireGuardPeer::count());
        foreach ([[$first,$de],[$second,$peers]] as [$server,$profiles]) {
            $report = ['peers'=>[$profiles[0]->public_key=>['rx'=>100,'tx'=>50]]];
            $this->service->ingest($server,$report);
            $this->service->ingest($server,$report);
        }
        DB::transaction(fn()=>\App\Services\VpnCountries::apply(DB::table('v2_plan')->find(10),[$second->id]));
        $remaining = DB::table('v2_user')->find($user->id);
        $this->assertEquals(300,$remaining->u+$remaining->d);
        $this->assertFalse($this->service->policy($first)['peers'][0]['enabled']);
        $this->assertSame($peers[0]->id,$this->service->profiles($remaining)[0]->id);
    }

    public function test_full_idle_instance_uses_bounded_queries_and_no_updates(): void
    {
        for ($n=1; $n<=250; $n++) {
            $p=$this->addUser($n);
            $report['peers'][$p->public_key]=['rx'=>100, 'tx'=>50];
        }
        $this->service->ingest($this->instance,$report);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->service->policy($this->instance);
        $this->service->ingest($this->instance,$report);
        $policy=$this->service->policy($this->instance);
        $queries=DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(6, count($queries));
        foreach ($queries as $query) $this->assertStringStartsWith('select ',strtolower($query['query']));
        $this->assertEquals(25000,DB::table('v2_user')->sum('u'));
        $this->assertEquals(12500,DB::table('v2_user')->sum('d'));
        $this->assertDatabaseCount('v2_stat_user', 250);
        $this->assertEquals(25000, DB::table('v2_stat_user')->sum('u'));
        $this->assertEquals(12500, DB::table('v2_stat_user')->sum('d'));
        $this->assertSame(10000,$policy['accounts'][250]['ceiling']);
        $this->assertSame(0,$policy['accounts'][250]['expires_at']);
        $this->assertSame(0,$policy['accounts'][250]['speed_mbps']);
    }

    public function test_manual_disable_survives_views_provision_downgrade_and_upgrade(): void
    {
        $peer=$this->addUser(1,2);
        $user=DB::table('v2_user')->find(1);
        $slots=$this->service->profiles($user);
        $second=$this->service->config($user,$slots[1]);
        $request=Request::create('/','PATCH',['enabled'=>false]);
        $request->setUserResolver(fn()=>new GenericUser(['id'=>2,'role'=>1]));
        app(WireGuardAccountController::class)->update($request,1,$peer->id);
        $this->completePriorSync();
        $this->assertEquals([$slots[1]->id],$this->service->profiles($user)->pluck('id')->all());
        $this->assertEquals([$slots[1]->id],$this->service->profiles($user,false)->pluck('id')->all());
        foreach ([1,2] as $limit) {
            DB::table('v2_user')->where('id',1)->update(['device_limit'=>$limit]);
            $user=DB::table('v2_user')->find(1);
            $this->service->provision($user);
            $peers=$this->service->policy($this->instance)['peers'];
            $this->assertSame([false,$limit===2],array_column($peers,'enabled'));
            $this->assertCount($limit-1,$this->service->profiles($user));
        }
        Queue::assertNothingPushed();
        $this->instance->update(['status'=>'failed','last_synced_at'=>now()->subDay()]);
        $this->assertSame($second,$this->service->config($user,$slots[1]));
        $this->assertFalse($peer->fresh()->enabled);
        $this->expectException(HttpException::class);
        $this->service->config($user,$peer->fresh());
    }

    private function reserve(): void
    {
        DB::table('speedbox_subscription_reservations')->insert([
            'user_id'=>1,'reserved_user_id'=>1,'transaction_id'=>55,'panel_user_id'=>1,
            'plan_id'=>20,'tariff_group_id'=>1,'state'=>'reserved','trigger_on_quota'=>true,
            'snapshot'=>json_encode(['title'=>'Fixture','duration_days'=>30,'update'=>[
                'device_limit'=>2,'account_reset_traffic_method'=>2,'transfer_enable'=>20000,'plan_id'=>20,
            ]]),
        ]);
    }

    public function test_reservation_provisions_second_slot_before_page_view_and_replay_is_free(): void
    {
        $peer=$this->addUser(1);
        $this->reserve();
        $this->completePriorSync();
        $report=['peers'=>[$peer->public_key=>['rx'=>9950,'tx'=>50]]];
        $this->service->ingest($this->instance,$report);
        $this->service->ingest($this->instance,$report);
        $user=DB::table('v2_user')->find(1);
        $this->assertSame(2,$user->device_limit);
        $this->assertSame(0,$user->u+$user->d);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>1, 'u'=>9950, 'd'=>50]);
        $policy=$this->service->policy($this->instance);
        $this->assertSame(30000,$policy['accounts'][1]['ceiling']);
        $this->assertCount(2,$policy['peers']);
        $this->assertSame($peer->public_key,$policy['peers'][0]['public_key']);
        $this->assertDatabaseCount('v2_traffic_reset_logs',1);
        Queue::assertPushed(SyncWireGuard::class);
    }

    public function test_full_instance_retains_paid_reservation_and_accounts_for_other_users(): void
    {
        $first=$this->addUser(1);
        $other=$this->addUser(2);
        for ($n=3; $n<=250; $n++) $this->addUser($n);
        $this->reserve();
        $this->service->ingest($this->instance,['peers'=>[
            $first->public_key=>['rx'=>10000,'tx'=>0],
            $other->public_key=>['rx'=>20,'tx'=>10],
        ]]);
        $this->assertDatabaseHas('speedbox_subscription_reservations',['state'=>'reserved','reserved_user_id'=>1]);
        $this->assertNotEmpty(DB::table('speedbox_subscription_reservations')->value('last_error'));
        $this->assertDatabaseHas('v2_user',['id'=>1,'u'=>10000,'device_limit'=>1]);
        $this->assertDatabaseHas('v2_user',['id'=>2,'u'=>20,'d'=>10]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>1, 'u'=>10000, 'd'=>0]);
        $this->assertDatabaseHas('v2_stat_user', ['user_id'=>2, 'u'=>20, 'd'=>10]);
        $this->assertDatabaseCount('speedbox_wireguard_peers',250);
    }

    public function test_expired_reservation_activates_even_when_no_counter_changed(): void
    {
        $this->addUser(1);
        $this->reserve();
        DB::table('v2_user')->where('id',1)->update(['expired_at'=>time()-5]);
        $this->service->ingest($this->instance,['peers'=>[]]);
        $this->assertDatabaseHas('speedbox_subscription_reservations',['state'=>'activated']);
        $this->assertDatabaseCount('speedbox_wireguard_peers',2);
    }

    public function test_missing_nonzero_counter_rejects_whole_report(): void
    {
        $a=$this->addUser(1);
        $b=$this->addUser(2);
        $this->service->ingest($this->instance,['peers'=>[$a->public_key=>['rx'=>10,'tx'=>2]]]);
        try {
            $this->service->ingest($this->instance,['peers'=>[$b->public_key=>['rx'=>20,'tx'=>2]]]);
            $this->fail('Unacknowledged counter loss');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('شمارنده',$error->getMessage());
        }
        $this->assertSame(0,$b->fresh()->rx_total);
        $this->assertSame(10,$a->fresh()->rx_total);
    }

    public function test_sync_upgrades_legacy_daemon_only_on_request_and_surfaces_rate_error(): void
    {
        $peer=$this->addUser(1);
        $requests=[];
        $ssh=\Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('upload')->once();
        $ssh->shouldReceive('run')->andReturnUsing(function ($server,$command,$timeout,$input=null) use (&$requests,$peer) {
            if (str_starts_with($command,'mktemp')) return '/tmp/speedbox-wg.TEST0123';
            if (!$input) return '';
            $request=json_decode($input,true,flags:JSON_THROW_ON_ERROR);
            $requests[]=$request;
            return json_encode(['ok'=>true,'data'=>[
                'public_key'=>$this->instance->public_key,'running'=>true,
                'peers'=>[$peer->public_key=>['rx'=>11,'tx'=>9]],
                'shaping_error'=>!empty($request['upgrade']),
            ]]);
        });
        $this->app->instance(SshExecutor::class,$ssh);
        VpnOperation::record('wireguard',$this->instance->id,'sync');
        $this->service->sync($this->instance->id);
        $this->assertSame('failed',VpnOperation::first()->status);
        $this->assertStringContainsString('سرعت',$this->instance->fresh()->last_error);
        $this->service->sync($this->instance->id);
        $this->assertSame(['status','sync','status','sync'],array_column($requests,'action'));
        $this->assertTrue($requests[1]['upgrade']);
        $this->assertArrayNotHasKey('upgrade',$requests[3]);
        $this->assertNull($this->instance->fresh()->last_error);
        $this->assertDatabaseHas('v2_user',['id'=>1,'u'=>11,'d'=>9]);
    }

    private function deleteWithError(string $message, int $code): void
    {
        $this->instance->update(['status'=>'deleting','enabled'=>false]);
        VpnOperation::record('wireguard',$this->instance->id,'delete');
        $ssh=\Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('run')->andThrow(new \RuntimeException($message,$code));
        $this->app->instance(SshExecutor::class,$ssh);
        $this->service->remove($this->instance->id);
    }

    public function test_failed_remote_cleanup_is_retryable(): void
    {
        try {
            $this->deleteWithError('unowned instance',1002);
            $this->fail('Ownership failure was hidden');
        } catch (\RuntimeException $e) {
            $this->assertSame('unowned instance',$e->getMessage());
        }
        $this->assertSame('delete_failed',$this->instance->fresh()->status);
        $this->assertSame('failed',VpnOperation::first()->status);
    }

    public function test_offline_retirement_leaves_a_cleanup_warning(): void
    {
        $this->deleteWithError('No route to host',1001);
        $this->assertNull($this->instance->fresh());
        $this->assertSame('succeeded',VpnOperation::first()->status);
        $this->assertSame(1, DB::table('speedbox_vpn_cleanup')->count());
        $this->assertStringContainsString('تأیید نشد',VpnOperation::first()->log);
    }

    private function presenceResponse(callable $response): void
    {
        $ssh = \Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('withinBudget')->andReturnUsing(fn ($seconds, $callback) => $callback());
        $ssh->shouldReceive('upload')->zeroOrMoreTimes();
        $ssh->shouldReceive('run')->andReturnUsing(function ($server, $command, $timeout, $input=null) use ($response) {
            if (str_starts_with($command, 'mktemp')) return '/tmp/speedbox-wg.TEST1234';
            if (!$input) return '';
            $request = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('report_online', $request['action']);
            $this->assertTrue($request['policy']['include_usage']);
            return json_encode(['ok'=>true, 'data'=>$response()]);
        });
        $this->app->instance(SshExecutor::class, $ssh);
    }

    private function visibleRows(?string $code = null): array
    {
        $request = Request::create('/', 'POST', ['ids'=>[1]]);
        if ($code === null) {
            $result = app(\App\Http\Controllers\Api\Admin\AccountOperationsController::class)->online($request);
        } else {
            $request->setUserResolver(fn () => new GenericUser(['role'=>2, 'code'=>$code]));
            $result = app(\App\Http\Controllers\Api\PartnerAccountReadController::class)
                ->online($request, app(\App\Services\AccountOnlineStatus::class));
        }
        return $result->getData(true)['data'][0];
    }

    public function test_live_preview_is_scoped_and_never_charges_a_delta_twice(): void
    {
        $first = $this->addUser(1, 2);
        $second = WireGuardPeer::where('user_id',1)->orderByDesc('id')->first();
        $old = base64_encode(random_bytes(32));
        $first->update(['retired_keys'=>[$old]]);
        $report = ['peers'=>[$old=>['rx'=>7,'tx'=>3], $first->public_key=>['rx'=>30,'tx'=>60],
            $second->public_key=>['rx'=>50,'tx'=>10]]];
        $this->presenceResponse(fn () => ['sampled_at'=>5000,'online'=>[$first->public_key=>4950, $second->public_key=>5000],
            'usage'=>[1=>160, 2=>999]]);
        $online = app(\App\Services\ManagedVpnOnline::class);
        $lock = \Illuminate\Support\Facades\Cache::lock('wireguard:instance:'.$this->instance->id, 60);
        $this->assertTrue($lock->get());
        try {
            $online->refresh('wireguard', $this->instance->id);
        } finally { $lock->release(); }
        $row = $this->visibleRows();
        $this->assertSame(2,$row['online_count']);
        $this->assertSame(160,$row['usage_bytes']);
        $this->assertSame($row,$this->visibleRows('rep'));
        $this->assertEquals(0,DB::table('v2_user')->value('u'));
        $this->assertEquals(0,DB::table('v2_user')->value('d'));
        foreach ([1,2] as $attempt) {
            $this->service->ingest($this->instance,$report);
            $this->assertSame(160,$this->visibleRows()['usage_bytes']);
        }
        DB::table('v2_user')->update(['u'=>0,'d'=>0,'reset_count'=>1]);
        $this->assertSame(0,$this->visibleRows()['usage_bytes']);
        $this->assertSame(1,$this->visibleRows()['usage_reset']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->visibleRows('another');
    }

    public function test_only_recent_evidence_survives_temporary_sync_failures(): void
    {
        $peer = $this->addUser(1);
        $peer->forceFill(['last_activity_at'=>time()-50])->save();
        foreach (['ready','sync_queued','failed'] as $state) {
            $this->instance->update(['status'=>$state,'last_synced_at'=>now()->subMinutes(5)]);
            $this->assertSame(1,$this->visibleRows()['online_count']);
        }
        $peer->forceFill(['last_activity_at'=>time()-60])->save();
        $this->assertSame(0,$this->visibleRows()['online_count']);
        $peer->forceFill(['last_activity_at'=>time(),'enabled'=>false])->save();
        $this->assertSame(0,$this->visibleRows()['online_count']);
        $peer->update(['enabled'=>true]);
        DB::table('v2_user')->update(['banned'=>1]);
        $this->assertSame(0,$this->visibleRows()['online_count']);
        DB::table('v2_user')->update(['banned'=>0,'u'=>10000]);
        $this->assertSame(0,$this->visibleRows()['online_count']);
        DB::table('v2_user')->update(['u'=>0,'expired_at'=>time()-1]);
        $this->assertSame(0,$this->visibleRows()['online_count']);
    }

    public function test_late_presence_after_disable_is_discarded(): void
    {
        $peer = $this->addUser(1);
        $this->presenceResponse(function () use ($peer) {
            $this->instance->update(['enabled'=>false]);
            return ['online'=>[$peer->public_key=>time()], 'usage'=>[1=>42]];
        });
        app(\App\Services\ManagedVpnOnline::class)->refresh('wireguard',$this->instance->id);
        $this->assertEquals(0,$peer->fresh()->last_activity_at);
        $this->instance->update(['enabled'=>true]);
        $this->assertSame(0,$this->visibleRows()['usage_bytes']);
    }

    public function test_visible_usage_does_not_query_per_peer(): void
    {
        $totals=[];
        for ($i=1;$i<=250;$i++) {
            $peer=$this->addUser($i);
            $totals[$i]=$i;
        }
        DB::table('speedbox_wireguard_peers')->update(['last_activity_at'=>time()]);
        \Illuminate\Support\Facades\Cache::put(\App\Services\ManagedVpnOnline::usageKey(
            $this->instance->id, $this->instance->managed_server_id),$totals,20);
        $service=app(\App\Services\AccountOnlineStatus::class);
        foreach ([1,25,250] as $limit) {
            $rows=DB::table('v2_user')->orderBy('id')->limit($limit)->get(['id','service_type','device_limit']);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $out=$service->onlineRows($rows);
            $queries=DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertCount(2,$queries);
            foreach ($queries as $query) $this->assertStringStartsWith('select ',strtolower($query['query']));
            $this->assertCount($limit,$out);
            $this->assertSame($limit,array_sum(array_column($out,'online_count')));
            $this->assertSame((int) ($limit*($limit+1)/2),array_sum(array_column($out,'usage_bytes')));
        }
    }

    public function test_stale_preview_and_failed_transport_leave_billing_and_recent_presence_intact(): void
    {
        $peer=$this->addUser(1);
        $this->service->ingest($this->instance,['peers'=>[$peer->public_key=>['rx'=>100,'tx'=>50]]]);
        $attempt=0;
        $this->presenceResponse(function () use ($peer,&$attempt) {
            return match (++$attempt) {
                1 => ['sampled_at'=>2000,'online'=>[$peer->public_key=>2000],'usage'=>[1=>140]],
                2 => throw new \RuntimeException('simulated outage'),
                3 => ['online'=>[$peer->public_key=>time()],'usage'=>[1=>205]],
                4 => ['online'=>[]],
            };
        });
        $poll=app(\App\Services\ManagedVpnOnline::class);
        $poll->refresh('wireguard',$this->instance->id);
        $this->assertSame(150,$this->visibleRows()['usage_bytes']);
        try {
            $poll->refresh('wireguard',$this->instance->id);
            $this->fail('Missing transport error');
        } catch (\RuntimeException $error) {
            $this->assertSame('simulated outage',$error->getMessage());
        }
        $this->assertSame(1,$this->visibleRows()['online_count']);
        $poll->refresh('wireguard',$this->instance->id);
        $this->assertSame(205,$this->visibleRows()['usage_bytes']);
        $poll->refresh('wireguard',$this->instance->id);
        $this->assertSame(0,$this->visibleRows()['online_count']);
        $this->assertSame(150,$this->visibleRows()['usage_bytes']);
        $this->assertSame(150,(int) DB::table('v2_user')->sum(DB::raw('u+d')));
    }

    public function test_wireguard_deletion_defers_unreachable_host_key_scan(): void
    {
        $this->deleteWithError('خواندن کلید میزبان SSH ناموفق بود.',1001);
        $this->assertNull($this->instance->fresh());
        $this->assertSame(1, DB::table('speedbox_vpn_cleanup')->count());
    }

    public function test_credentials_are_not_treated_as_an_outage(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Permission denied');
        $this->deleteWithError('Permission denied', 1001);
    }

    public function test_wide_pool_uses_real_allocator_and_bounded_accounting_at_scale(): void
    {
        $this->instance->update(['network'=>'10.87.0.0/20']);
        $report = ['peers'=>[]];
        $end = 0;
        foreach ([250,1000,2000,4000] as $size) {
            while ($end < $size) {
                $p = $this->addUser(++$end);
                $report['peers'][$p->public_key] = ['rx'=>100,'tx'=>50];
            }
            $this->assertSame($size, $this->instance->peers()->distinct()->count('address'));
            $this->assertCount($size,$this->service->policy($this->instance)['peers']);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->service->ingest($this->instance,$report);
        $this->assertLessThan(150, count(DB::getQueryLog()));
        DB::disableQueryLog();
        DB::flushQueryLog();
        $this->service->ingest($this->instance,$report);
        $this->assertEquals(400000,DB::table('v2_user')->sum('u'));
        $this->assertEquals(200000,DB::table('v2_stat_user')->sum('d'));
        $this->assertSame('10.87.15.161', $p->address);
        $this->assertStringContainsString('Address = 10.87.15.161/32',$this->service->config(DB::table('v2_user')->find(4000),$p));
        $this->expectException(HttpException::class);
        $this->addUser(4001);
    }

    public function test_new_tunnel_avoids_overlapping_legacy_and_link_networks(): void
    {
        $entry=ManagedServer::create(['name'=>'Ingress','host'=>'edge.example.test']);
        $controller=app(\App\Http\Controllers\Api\Admin\WireGuardController::class);
        $input=['name'=>'Wide','managed_server_id'=>$this->instance->managed_server_id,
            'ingress_server_id'=>$entry->id,'mode'=>'tunnel','mtu'=>1280,'dns'=>['1.1.1.1'],
            'endpoint_port'=>51900,'listen_port'=>51901];
        $controller->save(Request::create('/','POST',$input));
        $wide=WireGuardInstance::where('name','Wide')->firstOrFail();
        $this->assertSame('10.87.16.0/20',$wide->network);
        $this->assertStringEndsWith('/30',$wide->link_network);
        $this->assertSame([250,4000],array_column($controller->index()->getData(true)['data'],'capacity'));
        $this->assertFalse(\App\Services\WireGuardNetworks::available('10.87.16.0/20',['10.87.30.12/30']));
        $this->expectException(HttpException::class);
        $controller->save(Request::create('/','POST',array_replace($input,[
            'network'=>'10.87.24.0/24','endpoint_port'=>52000,'listen_port'=>52001])));
    }

    private function botTables(): void
    {
        \Illuminate\Support\Facades\Schema::table('panel_users', fn ($t) => $t->boolean('partner_code_locked')->default(false));
        foreach (['2026_06_06_000001_create_user_bot_tables','2026_12_16_000001_wireguard_order_capacity'] as $name) {
            (require database_path("migrations/$name.php"))->up();
        }
        DB::table('user_bot_settings')->insert(['id'=>1,'owner_type'=>'partner','owner_id'=>1]);
    }

    public function test_order_holds_last_slots_and_releases_on_expiry_or_rejection(): void
    {
        $this->botTables();
        for ($n=1; $n<=124; $n++) $this->addUser($n,2);
        DB::table('panel_plan')->update(['device_limit'=>2]);
        $order = ['order_type'=>'buy_account','setting_id'=>1,'plan_key'=>'1_3m','status'=>'card_waiting_payment'];
        $held=\App\Models\UserBotOrder::create($order);
        $this->assertSame(2,$held->wg_hold_slots);
        try {
            \App\Models\UserBotOrder::create($order);
            $this->fail('overbooked');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('ظرفیت',$e->getMessage());
        }
        $panel=app(\App\Services\PanelAccountActionService::class);
        $owner=DB::table('panel_users')->find(1);
        $denied=$panel->createAccountForPanelUser($owner,'3m',1,1);
        $this->assertFalse($denied['ok']);
        $this->assertSame('10000',DB::table('panel_users')->find(1)->credit);
        $this->assertDatabaseCount('panel_transactions',0);
        $this->travel(31)->minutes();
        $this->instance->update(['last_synced_at'=>now()]);
        $next=\App\Models\UserBotOrder::create($order);
        $this->assertEquals(2,\App\Services\WireGuardCapacity::totals()[$this->instance->id]);
        $next->update(['status'=>'rejected']);
        $this->assertSame([],\App\Services\WireGuardCapacity::totals());
        $paid=\App\Models\UserBotOrder::create($order);
        $paid->update(['status'=>'pending']);
        $this->travel(40)->minutes();
        $this->instance->update(['last_synced_at'=>now()]);
        $this->assertEquals(2,\App\Services\WireGuardCapacity::totals()[$this->instance->id]);
        $out=$panel->createAccountForPanelUser($owner,'3m',1,1,botOrderId:$paid->id);
        $this->assertTrue($out['ok'],json_encode($out));
        $this->assertDatabaseCount('speedbox_wireguard_peers',250);
        $this->assertSame([],\App\Services\WireGuardCapacity::totals());
    }

    private function remoteReports(callable $handler): void
    {
        $ssh=\Mockery::mock(SshExecutor::class);
        $ssh->shouldReceive('upload')->zeroOrMoreTimes();
        $ssh->shouldReceive('run')->andReturnUsing(function ($server,$command,$timeout,$input=null) use ($handler) {
            if (str_starts_with($command,'mktemp')) return '/tmp/speedbox-wg.TEST0123';
            if (!$input) return '';
            return json_encode(['ok'=>true,'data'=>['public_key'=>$this->instance->public_key,'running'=>true]
                + $handler(json_decode($input,true,flags:JSON_THROW_ON_ERROR))]);
        });
        $this->app->instance(SshExecutor::class,$ssh);
    }

    public function test_reclamation_waits_for_confirmation_and_accounts_for_last_bytes(): void
    {
        $this->botTables();
        (require database_path('migrations/2026_10_10_000003_create_connection_admission_leases.php'))->up();
        $deleted=$this->addUser(1,2);
        $kept=$this->addUser(2,2);
        $expired=$this->addUser(3,2);
        $this->addUser(4,2);
        DB::table('v2_user')->where('id',2)->update(['device_limit'=>1]);
        DB::table('v2_user')->where('id',3)->update(['expired_at'=>time()-1]);
        DB::table('v2_user')->where('id',4)->update(['banned'=>1,'u'=>10000]);
        $this->completePriorSync();
        $r=Request::create('/','DELETE',['confirmed'=>true]);
        $r->setUserResolver(fn()=>new GenericUser(['id'=>1,'email'=>'admin@example.test']));
        app(\App\Http\Controllers\Api\Admin\AccountOperationsController::class)->destroy($r,1);
        Queue::assertPushed(SyncWireGuard::class);
        $ack = false;
        $this->remoteReports(function ($req) use (&$ack,$deleted) {
            $sync=$req['action']==='sync';
            if ($sync) $this->assertCount(3,$req['verify_absent']);
            else $this->assertArrayNotHasKey('peers',$req['policy']);
            return ['revoked'=>$ack,'peers'=>[$deleted->public_key=>['rx'=>$sync?20:10,'tx'=>0]]];
        });
        try {
            $this->service->sync($this->instance->id);
            $this->fail('missing acknowledgment accepted');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('تأیید',$error->getMessage());
        }
        $this->assertDatabaseCount('speedbox_wireguard_peers',8);
        $ack=true;
        $this->service->sync($this->instance->id);
        $this->assertDatabaseCount('speedbox_wireguard_peers',5);
        $this->assertTrue($kept->fresh()->enabled);
        $this->assertSame($expired->public_key,$expired->fresh()->public_key);
        $this->assertDatabaseHas('v2_stat_user',['user_id'=>1,'u'=>20]);
    }

    public function test_reserved_slots_survive_sync_then_activate_without_new_keys(): void
    {
        $p=$this->addUser(1);
        DB::table('v2_user')->where('id',1)->update(['account_group_type'=>'time','account_tariff_group_id'=>1,'account_plan_key'=>'1m','expired_at'=>time()+86400]);
        DB::table('panel_plan')->update(['device_limit'=>2]);
        $panel=app(\App\Services\PanelAccountActionService::class);
        $out=$panel->renewAccountForPanelUser(DB::table('panel_users')->find(1),'user1@rep.com','3m',1);
        $this->assertTrue($out['ok'] && $out['reserved'],json_encode($out));
        $keys=$this->instance->peers()->orderBy('id')->pluck('public_key')->all();
        $this->assertCount(2,$keys);
        $this->assertSame([true,false],array_column($this->service->policy($this->instance)['peers'],'enabled'));
        $this->remoteReports(fn($request)=>['revoked'=>true,'peers'=>[]]);
        $this->service->sync($this->instance->id);
        $this->assertDatabaseCount('speedbox_wireguard_peers',2);
        $this->service->ingest($this->instance,['peers'=>[$p->public_key=>['rx'=>10000,'tx'=>0]]]);
        $this->assertSame([true,true],array_column($this->service->policy($this->instance)['peers'],'enabled'));
        $this->assertSame($keys,$this->instance->peers()->orderBy('id')->pluck('public_key')->all());
    }

    public function test_full_legacy_pool_renews_existing_slots_and_rolls_back_an_upgrade(): void
    {
        for ($n=1; $n<=125; $n++) $this->addUser($n,2);
        DB::table('v2_user')->update(['account_group_type'=>'time','account_tariff_group_id'=>1,
            'account_plan_key'=>'1m','expired_at'=>time()+3600]);
        $keys = $this->instance->peers()->pluck('public_key')->all();
        $panel = app(\App\Services\PanelAccountActionService::class);
        $owner = DB::table('panel_users')->find(1);
        DB::table('panel_plan')->update(['device_limit'=>2]);
        $paid = $panel->renewAccountForPanelUser($owner,'user1@rep.com','3m',1);
        $this->assertTrue($paid['ok'] && $paid['reserved']);
        $balance = DB::table('panel_users')->find(1)->credit;
        DB::table('panel_plan')->update(['device_limit'=>3]);
        $failed = $panel->renewAccountForPanelUser($owner,'user2@rep.com','3m',1);
        $this->assertFalse($failed['ok']);
        $this->assertSame($balance,DB::table('panel_users')->find(1)->credit);
        $this->assertDatabaseCount('speedbox_subscription_reservations',1);
        $this->assertSame($keys,$this->instance->peers()->pluck('public_key')->all());
    }

    public function test_traffic_purchase_at_capacity_preserves_keys_and_credit_across_reports(): void
    {
        DB::table('v2_plan')->update(['reset_traffic_method'=>1]);
        $p=$this->addUser(1,2);
        for ($n=2; $n<=125; $n++) $this->addUser($n,2);
        DB::table('v2_user')->where('id',1)->update(['account_group_type'=>'time','account_tariff_group_id'=>1,
            'account_plan_key'=>'1m','expired_at'=>time()+3600,'account_reset_traffic_method'=>1]);
        DB::table('panel_plan')->insert(['tariff_group_id'=>1,'v2_plan_id'=>20,'plan_key'=>'gig','enable'=>1,'default_price'=>'100']);
        $this->completePriorSync();
        $result=app(\App\Services\PanelAccountActionService::class)->topupTrafficForPanelUser(
            DB::table('panel_users')->find(1),'user1@rep.com',1,1);
        $this->assertTrue($result['ok'],json_encode($result));
        Queue::assertPushed(SyncWireGuard::class);
        $report=['peers'=>[$p->public_key=>['rx'=>100,'tx'=>200]]];
        $this->service->ingest($this->instance,$report);
        $this->service->ingest($this->instance,$report);
        $this->assertSame(200-1073741824,DB::table('v2_user')->find(1)->d);
        $this->assertSame(1073741824+10000,$this->service->policy($this->instance)['accounts'][1]['ceiling']);
        $this->assertSame($p->public_key,$p->fresh()->public_key);
    }

    public function test_unchanged_policy_sends_only_identity_and_fingerprint(): void
    {
        $this->addUser(1,2);
        $policy = $this->service->policy($this->instance);
        unset($policy['issued_at']);
        $fingerprint=hash('sha256',json_encode($policy,JSON_UNESCAPED_SLASHES));
        $requests=[];
        $this->remoteReports(function ($req) use ($fingerprint,&$requests) {
            $requests[]=$req;
            return ['fingerprint'=>$fingerprint,'peers'=>[]];
        });
        $this->service->sync($this->instance->id);
        $this->assertSame($fingerprint,$requests[1]['reuse']);
        $this->assertArrayNotHasKey('peers',$requests[1]['policy']);
        DB::table('v2_user')->where('id',1)->update(['banned'=>1]);
        $this->service->sync($this->instance->id);
        $this->assertArrayNotHasKey('reuse',$requests[3]);
        $this->assertFalse($requests[3]['policy']['accounts'][1]['enabled']);
    }
}
