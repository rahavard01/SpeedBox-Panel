<?php

namespace Tests\Feature;

use App\Jobs\PollManagedVpnOnline;
use App\Models\ServerTunnel;
use App\Services\{ManagedVpnOnline, SmartDnsProxyPilot, TunnelOutageMonitor};
use App\Services\TelegramBroadcast\BroadcastQueue;
use Illuminate\Console\Scheduling\{Event, Schedule};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Bus, DB, Schema};
use Tests\TestCase;

final class SchedulerEfficiencyTest extends TestCase
{
    private function event(string $command): Event
    {
        return collect(app(Schedule::class)->events())->firstOrFail(
            fn (Event $event) => str_ends_with((string) $event->command, $command)
        );
    }

    public function test_broadcast_rechecks_due_work_and_preserves_pruning_and_retry(): void
    {
        $worker = $this->event('telegram:broadcast-work');
        $this->assertSame(10, $worker->repeatSeconds);
        $this->assertTrue($worker->filtersPass(app())); // missing table must not block launch
        Schema::create(BroadcastQueue::CAMPAIGNS, function (Blueprint $t) {
            $t->integer('available_at');
            $t->integer('lease_until');
            $t->integer('finished_at')->nullable();
        });
        $campaigns = DB::table(BroadcastQueue::CAMPAIGNS);
        $this->assertFalse($worker->filtersPass(app()));
        $this->assertTrue($this->event('telegram:broadcast-work --prune')->filtersPass(app()));
        $campaigns->insert(['available_at' => time() + 300, 'lease_until' => 0]);
        $this->assertFalse($worker->filtersPass(app()));
        $campaigns->update(['available_at' => time(), 'lease_until' => time() + 90]);
        $this->assertFalse($worker->filtersPass(app()));
        $campaigns->update(['lease_until' => time()]);
        $this->assertTrue($worker->filtersPass(app()));
        $campaigns->update(['finished_at' => time()]);
        $this->assertFalse($worker->filtersPass(app()));
    }

    public function test_idle_dns_keeps_heartbeat_catalog_and_retiring_pilots(): void
    {
        Schema::create('speedbox_smart_dns_instances', function (Blueprint $t) {
            $t->boolean('enabled');
            $t->string('status');
            $t->timestamp('last_synced_at')->nullable();
        });
        Schema::create(SmartDnsProxyPilot::TABLE, fn (Blueprint $t) => $t->string('state'));
        $asn = $this->event('smartdns:sync-asn');
        $proxy = $this->event('smartdns:sync-proxy');
        $this->assertFalse($asn->filtersPass(app()));
        $this->assertFalse($proxy->filtersPass(app()));
        $this->assertTrue($this->event('smartdns:refresh-ingress-access')->filtersPass(app()));
        $this->assertTrue($this->event('smartdns:refresh-knowledge')->filtersPass(app()));
        DB::table('speedbox_smart_dns_instances')->insert(['enabled' => true, 'status' => 'ready', 'last_synced_at' => now()]);
        DB::table(SmartDnsProxyPilot::TABLE)->insert(['state' => 'stopping']);
        $this->assertTrue($asn->filtersPass(app()));
        $this->assertTrue($proxy->filtersPass(app()));
        DB::table(SmartDnsProxyPilot::TABLE)->update(['state' => 'stopped']);
        $this->assertFalse($proxy->filtersPass(app()));
    }

    private function instances(string $kind): void
    {
        Schema::create('speedbox_'.$kind.'_instances', function (Blueprint $t) {
            $t->id();
            $t->boolean('enabled')->default(true);
            $t->string('status')->default('ready');
            $t->timestamp('last_synced_at')->nullable();
            $t->string('public_key')->nullable();
        });
    }

    public function test_poll_pages_are_independent_and_keep_service_specific_filters(): void
    {
        Bus::fake();
        foreach (['ipsec', 'wireguard', 'outline'] as $kind) $this->instances($kind);
        $online = app(ManagedVpnOnline::class);
        DB::enableQueryLog();
        $online->dispatch();
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
        Bus::assertNothingDispatched();
        DB::table('speedbox_ipsec_instances')->insert(['id' => 8, 'status' => 'failed', 'last_synced_at' => now()]);
        DB::table('speedbox_outline_instances')->insert(['id' => 8, 'status' => 'ready']);
        $wg = DB::table('speedbox_wireguard_instances');
        foreach (array_chunk(range(1, 1002), 100) as $ids) {
            $wg->insert(array_map(fn ($id) => ['id' => $id, 'status' => 'sync_queued', 'public_key' => 'key'.$id], $ids));
        }
        $wg->where('id', 3)->update(['enabled' => false]);
        $online->dispatch();
        $jobs = Bus::dispatched(PollManagedVpnOnline::class)->map(fn ($job) => $job->uniqueId());
        $this->assertCount(1002, $jobs);
        $this->assertCount(1002, $jobs->unique());
        $this->assertTrue($jobs->contains('ipsec:8'));
        $this->assertTrue($jobs->contains('wireguard:1002'));
        $this->assertFalse($jobs->contains('wireguard:3'));
        $this->assertFalse($jobs->contains('outline:8'));
    }

    public function test_partial_schema_still_dispatches_available_services(): void
    {
        Bus::fake();
        $this->instances('outline');
        DB::table('speedbox_outline_instances')->insert(['id' => 17, 'last_synced_at' => now()]);
        app(ManagedVpnOnline::class)->dispatch();
        Bus::assertDispatchedTimes(PollManagedVpnOnline::class, 1);
        Bus::assertDispatched(PollManagedVpnOnline::class, fn ($job) => $job->uniqueId() === 'outline:17');
    }

    public function test_quiet_checks_see_shared_host_activity_without_caching_state(): void
    {
        foreach (['tunnels', 'tunnel_tests'] as $table) {
            Schema::create('speedbox_'.$table, function (Blueprint $t) {
                $t->id();
                $t->integer('iran_server_id');
                $t->integer('foreign_server_id');
                $t->timestamps();
            });
        }
        Schema::create('speedbox_tunnel_leases', function (Blueprint $t) {
            $t->integer('operation_id');
            $t->integer('managed_server_id');
        });
        Schema::create('speedbox_deployments', function (Blueprint $t) {
            $t->integer('managed_server_id');
            $t->string('status');
        });
        Schema::create('speedbox_tunnel_operations', function (Blueprint $t) {
            $t->id();
            $t->integer('tunnel_id');
            $t->string('action');
            $t->timestamps();
        });
        $this->freezeTime();
        $tunnel = ServerTunnel::create(['iran_server_id' => 10, 'foreign_server_id' => 13]);
        $other = ServerTunnel::create(['iran_server_id' => 11, 'foreign_server_id' => 13]);
        $monitor = app(TunnelOutageMonitor::class);
        $this->assertFalse($monitor->quiet($tunnel));
        $ops = DB::table('speedbox_tunnel_operations');
        $ops->insert(['tunnel_id' => $other->id, 'action' => 'apply', 'updated_at' => now()->subSeconds(119)]);
        $this->assertTrue($monitor->quiet($tunnel));
        $ops->update(['updated_at' => now()->subSeconds(120)]);
        $this->assertFalse($monitor->quiet($tunnel));
        $ops->update(['action' => 'status', 'updated_at' => now()]);
        $this->assertFalse($monitor->quiet($tunnel));
    }
}
