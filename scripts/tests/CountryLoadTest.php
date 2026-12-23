<?php

use App\Services\VpnCountryActivity;
use Illuminate\Support\Facades\{DB, Crypt};
use PHPUnit\Framework\Attributes\DataProvider;

// Standalone, synthetic policy generation only. No remote connections or live data.
// php vendor/bin/phpunit scripts/tests/CountryLoadTest.php
final class CountryLoadTest extends Tests\TestCase
{
    public static function cases(): iterable
    {
        foreach (['WireGuard','AnyConnect','Outline','Ipsec'] as $name) {
            yield "$name independent" => [$name, false];
            if (class_exists(VpnCountryActivity::class)) yield "$name shared" => [$name, true];
        }
    }

    #[DataProvider('cases')]
    public function test_policy_load(string $name, bool $shared): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        if (config('cache.default') === 'database') {
            DB::statement('CREATE TABLE cache (key TEXT PRIMARY KEY, value TEXT, expiration INTEGER)');
        }
        $kind = strtolower($name);
        $size = (int)(getenv('BENCH_SIZE') ?: 500);
        $rounds = (int)(getenv('BENCH_ROUNDS') ?: 20);
        $hosts = range(1, 5);
        $excess = $shared && (bool)getenv('BENCH_EXCESS');
        [$suffix, $method, $field] = match ($name) {
            'WireGuard' => ['peers','policy','peers'],
            'Ipsec' => ['accounts','policy','accounts'],
            'AnyConnect' => ['accounts','accountPolicies',null],
            'Outline' => ['profiles','policies','keys'],
        };
        $table = "speedbox_{$kind}_$suffix";
        DB::statement("CREATE TABLE v2_user (id INTEGER PRIMARY KEY, service_type TEXT, email TEXT, {$kind}_instance_id INTEGER, vpn_countries TEXT, device_limit INTEGER DEFAULT 2, speed_limit INTEGER DEFAULT 20, u INTEGER DEFAULT 12, d INTEGER DEFAULT 40, transfer_enable INTEGER DEFAULT 60000000000, expired_at INTEGER DEFAULT 2147483647, banned INTEGER DEFAULT 0)");
        DB::statement("CREATE TABLE $table (id INTEGER PRIMARY KEY, instance_id INTEGER, user_id INTEGER, device INTEGER DEFAULT 1, enabled INTEGER DEFAULT 1, public_key TEXT, preshared_key TEXT, address TEXT, rx_total INTEGER DEFAULT 0, tx_total INTEGER DEFAULT 0, retired_keys TEXT, password TEXT, password_hash TEXT, identity TEXT, secret TEXT, uploaded INTEGER DEFAULT 0, downloaded INTEGER DEFAULT 0, online INTEGER, last_activity_at INTEGER, last_seen_at INTEGER)");
        DB::statement("CREATE INDEX by_user ON $table(user_id,instance_id)");
        DB::statement("CREATE INDEX by_host ON $table(instance_id,user_id)");
        $service = app("App\\Services\\{$name}Service");
        $policy = new ReflectionMethod($service, $method);
        $model = "App\\Models\\{$name}Instance";
        $secret = Crypt::encryptString(str_repeat('a', 32));
        $at = time();
        $inputs = $active = [];
        foreach ($hosts as $host) {
            $inputs[] = $field ? (new $model)->forceFill(['id'=>$host,'enabled'=>true,'protocols'=>['ikev2','l2tp']]) : $host;
            $users = $rows = [];
            $active[$host] = [];
            for ($j=1; $j<=$size; $j++) {
                $id = ($host-1)*$size+$j;
                $uid = $shared ? $j : $id;
                if (!$shared || $host===1) {
                    $users[] = ['id'=>$uid,'email'=>"u$uid@example.test",'service_type'=>$kind==='ipsec'?'ikev2':$kind,
                        $kind.'_instance_id'=>$shared?1:$host,'vpn_countries'=>$shared?json_encode($hosts):null];
                }
                // Rotate two active destinations, or three to exercise the limit.
                $live = ($host+$j)%5 < ($excess ? 3 : 2);
                $key = base64_encode(hash('sha256', (string)$id, true));
                $seen = $live ? $at : 0;
                if ($live) {
                    if (in_array($kind,['wireguard','outline'])) $active[$host][$key] = $at;
                    else $active[$host][$uid] = 1;
                }
                $rows[] = ['id'=>$id,'instance_id'=>$host,'user_id'=>$uid,'identity'=>$key,'public_key'=>$key,
                    'preshared_key'=>$secret,'secret'=>$secret,'address'=>long2ip(167772160+$id),'password'=>$secret,
                    'password_hash'=>'fixture','online'=>(int)$live,'last_activity_at'=>$seen,'last_seen_at'=>$seen];
            }
            foreach (array_chunk($users, 50) as $chunk) DB::table('v2_user')->insert($chunk);
            foreach (array_chunk($rows, 50) as $chunk) DB::table($table)->insert($chunk);
        }
        $run = function () use ($service,$inputs,$policy,$field,$excess) {
            $count = 0;
            foreach ($inputs as $host) {
                $data = $policy->invoke($service,$host);
                $items = $field ? $data[$field] : $data;
                $count += count($items);
                if ($excess && $field !== 'keys') {
                    $count -= $field === 'peers' ? count($items)-array_sum(array_column($items,'enabled'))
                        : array_sum(array_column($items,'banned'));
                }
                unset($items);
                unset($data);
            }
            return $count;
        };
        $expected = ($excess ? 4 : 5)*$size;
        $run();
        $sample = function (int $time) use ($kind,$active,$shared) {
            if (method_exists(VpnCountryActivity::class,'observe')) {
                foreach ($active as $host=>$values) VpnCountryActivity::observe($kind,$host,$values,$time);
            }
        };
        $sample($at-20);
        DB::enableQueryLog();
        $sample($at);
        $cacheSql = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame($expected, $run());
        $sql = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();
        $times = $observe = $memory = [];
        for ($j=0; $j<$rounds; $j++) {
            gc_collect_cycles();
            $start = hrtime(true);
            $sample(time());
            $observe[] = (hrtime(true)-$start)/1e6;
            memory_reset_peak_usage();
            $rss = memory_get_usage();
            $start = hrtime(true);
            $count = $run();
            $times[] = (hrtime(true)-$start)/1e6;
            $memory[] = memory_get_peak_usage()-$rss;
            $this->assertSame($expected, $count);
        }
        if (getenv('BENCH_RAW')) fprintf(STDERR, "\nRAW %s %s %s\n",$name,$shared?'shared':'independent',json_encode($times));
        sort($times);
        sort($observe);
        $mid = intdiv($rounds,2);
        fprintf(STDERR, "\n%s %s %d rows n=%d median=%.2f p95=%.2f ms peak=%.2f MiB SQL=%d observe=%.3f ms observeSQL=%d\n",
            $name,$excess?'excess':($shared?'shared':'independent'),$size*5,$rounds,($times[$mid]+$times[($rounds-1)>>1])/2,
            $times[(int)ceil(.95*$rounds)-1],max($memory)/1048576,$sql,$observe[$mid],$cacheSql);
    }
}
