<?php

namespace Tests\Feature;

use App\Services\VpnCountryActivity;
use Illuminate\Support\Facades\{Cache, DB};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class VpnCountryActivityTest extends TestCase
{
    public static function protocols(): iterable
    {
        foreach (['wireguard','outline','ikev2','l2tp','anyconnect'] as $protocol) {
            yield $protocol => [$protocol];
        }
    }

    #[DataProvider('protocols')]
    public function test_observed_order_switches_and_repeated_policy_updates(string $protocol): void
    {
        $kind = in_array($protocol,['ikev2','l2tp']) ? 'ipsec' : $protocol;
        [$suffix,$field,$key] = match ($kind) {
            'wireguard' => ['peers','last_activity_at','public_key'],
            'outline' => ['profiles','last_seen_at','identity'],
            default => ['accounts','online','user_id'],
        };
        $profiles = $field !== 'online';
        $table = "speedbox_{$kind}_$suffix";
        DB::statement('CREATE TABLE v2_user (id integer primary key, vpn_countries text)');
        DB::table('v2_user')->insert(['id'=>9,'vpn_countries'=>'[1,2,3]']);
        DB::statement("CREATE TABLE $table (id integer primary key,user_id integer,instance_id integer,enabled integer default 1,$field integer default 0".($profiles?", $key text":'').")");
        $user = (object)['id'=>9,'service_type'=>$protocol,'device_limit'=>2,'transfer_enable'=>60000,
            'u'=>240,'d'=>130,'speed_limit'=>17,'vpn_countries'=>'[1,2,3]'];
        foreach ([1,2,3] as $i) {
            DB::table($table)->insert(['user_id'=>9,'instance_id'=>$i,'id'=>$i]+($profiles?[$key=>"key$i"]:[]));
        }
        $policy = function () use ($kind,$user,$profiles) {
            $blocked = [];
            foreach ([1,2,3] as $i) {
                $activity = new VpnCountryActivity($kind,$i);
                $row = $activity->forAccount($user);
                $activity->finish();
                if ($profiles ? isset($row['blocked'][$i]) : !empty($row['full'])) $blocked[] = $i;
            }
            return $blocked;
        };
        $now = time();
        $publish = function (array $online, int $at, array $idle = []) use ($profiles,$field,$table,$kind) {
            $this->travelTo(now()->setTimestamp($at));
            foreach ([1,2,3] as $i) {
                $value = in_array($i,$online) ? ($profiles ? ($idle[$i] ?? $at) : 1) : 0;
                DB::table($table)->where('id',$i)->update([$field=>$value]);
                VpnCountryActivity::observe($kind,$i,$value ? [($profiles?"key$i":9)=>$value] : [],$at);
            }
        };
        // A 1 Mbps plan stays metered even when more than one country is active.
        $user->speed_limit = 1;
        $user->device_limit = 3;
        $policy();
        $rates = function () use ($kind, $user) {
            $out = [];
            foreach ([1,2,3] as $id) {
                $activity = new VpnCountryActivity($kind, $id);
                $row = VpnCountryActivity::speedFields($user, $activity->forAccount($user));
                $this->assertSame(1, $row['speed']);
                $out[] = $row['speed_kbps'];
            }
            return $out;
        };
        $publish([1,2,3], $now-15);
        $this->assertSame([334,333,333], $rates());
        $publish([1,3], $now-10);
        $this->assertSame([500,1000,500], $rates());
        $publish([3], $now-5);
        $this->assertSame([1000,1000,1000], $rates());
        $user->speed_limit = 0;
        $this->assertSame(['speed'=>0], VpnCountryActivity::speedFields($user, null));
        $user->speed_limit = 17;
        $user->device_limit = 2;
        foreach ([[1,2,3],[1,3,2],[2,1,3],[2,3,1],[3,1,2],[3,2,1]] as [$a,$b,$c]) {
            Cache::store('array')->flush();
            $publish([], $now-30);
            $this->assertSame([], $policy());
            $publish([$a],$now-25);
            $publish([$a,$b],$now-20);
            $publish([$a,$b,$c],$now-15);
            $publish([$a,$b,$c],$now-1);
            $this->assertSame([], $policy(), 'No action at 14 seconds');
            $publish([$a,$b,$c],$now);
            $this->assertSame([$c], $policy(), 'Newest observed slot loses at 15 seconds');
            for ($j=1;$j<=3;$j++) {
                $publish([$a,$b],$now+$j*5);
                $this->assertSame([$c],$policy(), 'No alternating re-admission');
            }
            $publish([$b],$now+20);
            $this->assertSame([], $policy(), 'A slot was released');
            $now += 60;
        }
        Cache::store('array')->flush();
        $now = time();
        $user->device_limit = 1;
        $policy();
        $publish([3],$now-25);
        $publish([3,1],$now-20);
        $this->assertSame([], $policy());
        if ($profiles) {
            $publish([3,1],$now,[3=>$now-21]);
            $this->assertSame([], $policy(), 'Old traffic does not prove overlap');
        }
        $publish([1],$now);
        $this->assertSame([], $policy(), 'Country switch without continued overlap');
        $publish([1,2],$now+5);
        $publish([1,2],$now+20);
        $this->assertSame([2],$policy());
        $this->travelTo(now()->addSeconds(31));
        $this->assertSame([], $policy(), 'Telemetry timeout releases only cross-country restrictions');
        $publish([],$now+60);
        $publish([1,2],$now+61);
        $publish([1,2],$now+76);
        $this->assertSame([2], $policy(), 'Tied observations use stable instance order');
        if (!$profiles) {
            // Two sessions on the earlier gateway, but the second one arrived
            // after another gateway filled the last free slot.
            $user->device_limit = 2;
            $publish([], $now+80);
            $publish([3], $now+85);
            $publish([3,1], $now+90);
            DB::table($table)->where('id',3)->update(['online'=>2]);
            foreach ([$now+95, $now+110] as $at) {
                $this->travelTo(now()->setTimestamp($at));
                VpnCountryActivity::observe($kind,1,[9=>1],$at);
                VpnCountryActivity::observe($kind,3,[9=>2],$at);
            }
            $local = (new VpnCountryActivity($kind,3))->forAccount($user);
            $other = (new VpnCountryActivity($kind,1))->forAccount($user);
            $this->assertFalse($local['full'] || $other['full']);
            $this->assertSame([1,1],[$local['connections'],$other['connections']]);
            $this->assertSame(59630,$local['bytes']+$other['bytes']);
            $this->assertSame(17000,$local['speed_kbps']+$other['speed_kbps']);
        }
        $this->travelBack();
        $user->vpn_countries = null;
        $this->assertNull((new VpnCountryActivity($kind,1))->forAccount($user));
    }
}
