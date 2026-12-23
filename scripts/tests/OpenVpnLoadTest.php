<?php

use App\Http\Controllers\Api\OpenVpnRuntimeController;
use App\Models\OpenVpnNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

// Isolated runtime admission, including DB transactions, without network or TLS.
final class OpenVpnLoadTest extends Tests\TestCase
{
    public static function modes(): iterable
    {
        yield 'independent' => [false];
        if (class_exists(\App\Services\VpnCountries::class)) yield 'shared' => [true];
    }

    #[DataProvider('modes')]
    public function test_admission_load(bool $shared): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::statement("CREATE TABLE v2_user (id INTEGER PRIMARY KEY, service_type TEXT DEFAULT 'openvpn', openvpn_instance_id INTEGER, vpn_countries TEXT, device_limit INTEGER DEFAULT 2, speed_limit INTEGER DEFAULT 20, u INTEGER DEFAULT 12, d INTEGER DEFAULT 40, transfer_enable INTEGER DEFAULT 60000000000, expired_at INTEGER DEFAULT 2147483647, banned INTEGER DEFAULT 0, subscription_generation INTEGER DEFAULT 0, reset_count INTEGER DEFAULT 0)");
        DB::statement("CREATE TABLE speedbox_openvpn_instances (id INTEGER PRIMARY KEY, enabled INTEGER DEFAULT 1, status TEXT DEFAULT 'ready')");
        DB::statement("CREATE TABLE speedbox_openvpn_nodes (id INTEGER PRIMARY KEY,instance_id INTEGER,desired INTEGER DEFAULT 1)");
        DB::statement("CREATE TABLE speedbox_openvpn_profiles (identity TEXT PRIMARY KEY,user_id INTEGER,instance_id INTEGER,device INTEGER)");
        DB::statement("CREATE TABLE speedbox_openvpn_sessions (id TEXT PRIMARY KEY, node_id INTEGER, user_id INTEGER, identity TEXT, device INTEGER, uploaded INTEGER, downloaded INTEGER, generation INTEGER, durable INTEGER, ceiling INTEGER, serial INTEGER, expires_at INTEGER, closed_at INTEGER)");
        DB::statement("CREATE INDEX by_owner ON speedbox_openvpn_sessions(user_id)");
        $hosts = range(1,5);
        $batches = [];
        foreach ($hosts as $i) {
            DB::table('speedbox_openvpn_instances')->insert(['id'=>$i]);
            DB::table('speedbox_openvpn_nodes')->insert(['id'=>$i,'instance_id'=>$i]);
            $node = (new OpenVpnNode)->forceFill(['id'=>$i,'instance_id'=>$i]);
            $events = [];
            for ($j=1;$j<=500;$j++) {
                $id = ($i-1)*500+$j;
                $uid = $shared ? $j : $id;
                if (!$shared || $i===1) {
                    DB::table('v2_user')->insert(['id'=>$uid,'openvpn_instance_id'=>$shared?1:$i,
                        'vpn_countries'=>$shared?json_encode($hosts):null]);
                }
                $offset = ($i+$j)%5;
                if ($offset>=2) continue;
                $identity = hash('sha256',(string)$id);
                DB::table('speedbox_openvpn_profiles')->insert(['identity'=>$identity,'user_id'=>$uid,'instance_id'=>$i,'device'=>$offset+1]);
                $events[] = ['kind'=>'connect','serial'=>1,'session'=>(string)Str::uuid(),'identity'=>$identity,'up'=>0,'down'=>0];
            }
            foreach (array_chunk($events,50) as $batch) $batches[] = [$node,$batch];
        }
        $controller = app(OpenVpnRuntimeController::class);
        $method = new ReflectionMethod($controller,'batch');
        $rounds = (int)(getenv('BENCH_ROUNDS') ?: 20);
        $times = $memory = [];
        for ($i=-2;$i<$rounds;$i++) {
            DB::table('speedbox_openvpn_sessions')->delete();
            if ($i===-1) DB::enableQueryLog();
            gc_collect_cycles();
            memory_reset_peak_usage();
            $base = memory_get_usage();
            $start = hrtime(true);
            $accepted = 0;
            foreach ($batches as [$node,$events]) {
                $answers = DB::transaction(fn()=>$method->invoke($controller,$node,$events),3);
                $accepted += array_sum(array_column($answers,'allowed'));
            }
            if ($i>=0) {
                $times[] = (hrtime(true)-$start)/1e6;
                $memory[] = memory_get_peak_usage()-$base;
            }
            if ($i===-1) {
                $sql = count(DB::getQueryLog());
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $this->assertSame(1000,$accepted);
            $this->assertSame(1000,DB::table('speedbox_openvpn_sessions')->count());
        }
        sort($times);
        fprintf(STDERR,"\nRAW OpenVPN %s %s\nOpenVPN %s 1000 events n=%d median=%.2f p95=%.2f ms peak=%.2f MiB SQL=%d\n",
            $shared?'shared':'independent',json_encode($times),$shared?'shared':'independent',$rounds,
            ($times[intdiv($rounds,2)]+$times[($rounds-1)>>1])/2,$times[(int)ceil(.95*$rounds)-1],max($memory)/1048576,$sql);
    }
}
