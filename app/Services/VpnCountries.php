<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;


/** Snapshot entitlement separately from the country currently displayed. */
final class VpnCountries
{
    public static function columns(string $alias = ''): array
    {
        return [$alias.'vpn_countries'];
    }

    public static function kind(string $type): ?string
    {
        return match ($type) {
            'wireguard','openvpn','outline','anyconnect' => $type,
            'ikev2','l2tp' => 'ipsec',
            default => null
        };
    }

    public static function ids(object $row): array
    {
        $kind = self::kind($row->service_type ?? '');
        if (!$kind) return [];
        $json = $row->vpn_countries ?? null;
        if ($json) return is_array($json) ? $json : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $id = (int) ($row->{$kind.'_instance_id'} ?? 0);
        return $id ? [$id] : [];
    }

    public static function scope($query, string $column, int|string $id): void
    {
        $prefix = str_contains($column,'.') ? explode('.',$column)[0].'.' : '';
        $query->where(function ($q) use ($column,$id,$prefix) {
            if (is_int($id)) $q->where($column,$id);
            else $q->whereColumn($column,$id);
            if (is_int($id)) $q->orWhereJsonContains($prefix.'vpn_countries',$id);
            elseif (DB::getDriverName() === 'sqlite') {
                $q->orWhereRaw("exists (select 1 from json_each({$prefix}vpn_countries) where value = $id)");
            } else {
                $q->orWhereRaw("JSON_CONTAINS({$prefix}vpn_countries, CAST($id AS CHAR))");
            }
        });
    }

    public static function names(object $account): array
    {
        $ids = self::ids($account);
        if (count($ids) < 2) return [];
        $kind = self::kind($account->service_type);
        $names = DB::table("speedbox_{$kind}_instances")->whereIn('id',$ids)->pluck('name','id');
        $result = [];
        foreach ($ids as $id) if ($names->has($id)) $result[$id] = $names[$id];
        return $result;
    }

    public static function choose(object $account, int $id): object
    {
        abort_unless(in_array($id, self::ids($account), true), 404);
        $selected = clone $account;
        $selected->{self::kind($account->service_type).'_instance_id'} = $id;
        return $selected;
    }

    public static function connections(object $user, object $service): array
    {
        $entries = [];
        foreach (self::names($user) as $id => $name) {
            $row = $service->credentials(self::choose($user,$id),false);
            if ($row) $entries[] = ['name'=>$name] + $row;
        }
        return $entries;
    }

    public static function validate(string $type, array $raw): array
    {
        $kind = self::kind($type);
        $ids = array_map('intval', array_values($raw));
        abort_unless($kind && $ids && min($ids) > 0 && count(array_unique($ids)) === count($ids), 422, 'سرویس‌های انتخاب‌شده معتبر نیستند.');
        sort($ids, SORT_NUMERIC);
        $rows = DB::table("speedbox_{$kind}_instances")->whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
        abort_unless($rows->count() === count($ids),422,'سرویس انتخاب‌شده وجود ندارد.');
        foreach ($rows as $row) {
            abort_if(in_array($row->status,['deleting','delete_failed'],true),422,'سرویس در حال حذف است.');
            if ($kind === 'ipsec') {
                $protocols = json_decode($row->protocols,true);
                abort_if(array_diff(['ikev2','l2tp'], $protocols ?: []),422,'هر سرویس باید از L2TP و IKEv2 پشتیبانی کند.');
            }
        }
        return $ids;
    }

    public static function apply(object $plan, array $ids, bool $refreshLimits = false): void
    {
        $kind = self::kind($plan->service_type);
        $column = $kind.'_instance_id';
        $update = [$column => $ids[0], 'vpn_countries' => count($ids)>1 ? json_encode($ids) : null];
        $sync = [];
        DB::table('v2_user')->where('plan_id',$plan->id)->where('service_type',$plan->service_type)
            ->lockForUpdate()->chunkById(100, function ($users) use ($ids,$kind,$update,$refreshLimits,&$sync) {
                $changed = [];
                $allocate = [];
                foreach ($users as $user) {
                    $old = self::ids($user);
                    if ($old === $ids && !$refreshLimits) continue;
                    foreach (array_merge($old,$ids) as $id) $sync[$id] = true;
                    $changed[] = $user->id;
                    if ($kind === 'wireguard') $allocate[] = (object)array_replace((array)$user,$update);
                }
                if (!$changed) return;
                DB::table('v2_user')->whereIn('id',$changed)->update($update);
                if ($kind === 'wireguard') WireGuardCapacity::allocateBatch($allocate);
                if ($kind === 'openvpn') {
                    DB::table('speedbox_openvpn_profiles')->whereIn('user_id',$changed)->whereNotIn('instance_id',$ids)->delete();
                }
                if (in_array($kind,['anyconnect','ipsec'],true)) {
                    $table = "speedbox_{$kind}_accounts";
                    $fields = ['user_id','password'];
                    if ($kind === 'anyconnect') $fields[] = 'password_hash';
                    $rows = DB::table($table)->whereIn('user_id',$changed)->get($fields)->unique('user_id');
                    foreach ($ids as $id) {
                        if ($rows->isNotEmpty()) DB::table($table)->insertOrIgnore(
                            $rows->map(fn ($r)=>(array)$r + ['instance_id'=>$id])->values()->all()
                        );
                    }
                }
            });
        self::sync($kind,array_keys($sync));
    }

    public static function reconcile(object $before, object $after): void
    {
        $kind = self::kind($after->service_type);
        if (!$kind) return;
        $ids = self::ids($after);
        $old = self::ids($before);
        $removed = array_diff($old,$ids);
        if ($kind === 'wireguard') {
            WireGuardCapacity::allocateCountries($after);
        }
        if (in_array($kind,['anyconnect','ipsec'],true)) {
            $table = "speedbox_{$kind}_accounts";
            $source = DB::table($table)->where('user_id',$after->id)->first();
            if ($source) {
                foreach (array_diff($ids,$old) as $id) {
                    $copy = ['user_id'=>$after->id,'instance_id'=>$id,'password'=>$source->password];
                    if ($kind === 'anyconnect') $copy['password_hash']=$source->password_hash;
                    DB::table($table)->insertOrIgnore($copy);
                }
            }
        }
        if ($kind === 'openvpn') {
            DB::table('speedbox_openvpn_profiles')->where('user_id',$after->id)->whereIn('instance_id',$removed)->delete();
        }
        // Leave historical counters on the old host until the final report arrives.
        self::sync($kind, array_unique(array_merge($old,$ids)));
    }

    public static function sync(string $kind, array $ids): void
    {
        $job = match ($kind) {
            'wireguard' => \App\Jobs\SyncWireGuard::class,
            'anyconnect' => \App\Jobs\SyncAnyConnect::class,
            'outline' => \App\Jobs\SyncOutline::class,
            'ipsec' => \App\Jobs\SyncIpsec::class,
            default => null,
        };
        if ($job) foreach ($ids as $id) $job::dispatch((int)$id)->afterCommit();
    }

    public static function filename(object $account, int $instance, int $device, string $ext): string
    {
        static $nameCache;
        $nameCache ??= new \WeakMap();
        $stem = trim(preg_replace('/[^a-z0-9_-]+/i','-',AnyConnectService::displayUsername($account->email)),'-') ?: 'user';
        $tail = '-'.$device;
        if (count(self::ids($account)) > 1) {
            $used = [];
            foreach (($nameCache[$account] ??= self::names($account)) as $id => $name) {
                $tag = '';
                if (preg_match('/([\x{1F1E6}-\x{1F1FF}])([\x{1F1E6}-\x{1F1FF}])/u',$name,$m)) {
                    foreach ([$m[1],$m[2]] as $letter) $tag .= chr(65 + mb_ord($letter) - 0x1F1E6);
                } else {
                    $tag = ['آلمان'=>'DE','ترکیه'=>'TR','آمریکا'=>'US','هلند'=>'NL','انگلستان'=>'GB','فرانسه'=>'FR','ایران'=>'IR','کانادا'=>'CA','فنلاند'=>'FI'][trim($name)] ?? '';
                }
                if (!$tag || isset($used[$tag])) $tag = 'X'.strtoupper(base_convert((string)$id,10,36));
                $used[$tag] = true;
                if ($id === $instance) { $tail = '-'.$tag.$tail; break; }
            }
        }
        $room = ($ext === 'conf' ? 15 : 64) - strlen($tail);
        if (strlen($stem)>$room) {
            $pos = strrpos($stem,'-');
            $panel = $pos !== false ? substr($stem,$pos) : '';
            if (strlen($panel)>$room-2) $panel = '';
            $stem = substr($stem,0,$room-strlen($panel)).$panel;
        }
        return $stem.$tail.'.'.$ext;
    }
}
