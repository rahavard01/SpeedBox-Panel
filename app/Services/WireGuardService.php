<?php
namespace App\Services;
use App\Models\{WireGuardInstance,WireGuardPeer,ManagedServer,VpnOperation};
use Illuminate\Support\Facades\{DB,Cache};
final class WireGuardService {
    public static function keyPair(): array {
        $private=random_bytes(32); $private[0]=chr(ord($private[0])&248); $private[31]=chr((ord($private[31])&127)|64);
        return [base64_encode($private),base64_encode(sodium_crypto_scalarmult_base($private))];
    }
    public function provision(object $user, int $reserved = 0): WireGuardPeer {
        $destination = (int)$user->wireguard_instance_id;
        return DB::transaction(function() use($user, $reserved, $destination) {
            // Renewals lock the account first; use the same lock order everywhere.
            $user=DB::table('v2_user')->where('id',$user->id)->lockForUpdate()->first();
            abort_unless($user && SubscriptionServiceType::of($user)==='wireguard',404);
            $user=VpnCountries::choose($user,$destination);
            $i=WireGuardInstance::whereKey($user->wireguard_instance_id)->lockForUpdate()->firstOrFail();
            $rows=WireGuardPeer::where('user_id',$user->id)->where('instance_id',$i->id)->orderBy('id')->lockForUpdate()->get();
            $limit=min(16,max(1,$reserved,(int)$user->device_limit));
            if ($rows->count() < $limit) {
                $created = $this->allocate($i, $user, $rows->count(), $limit - $rows->count());
                $rows = $rows->concat($created);
                \App\Jobs\SyncWireGuard::dispatch((int)$i->id)->afterCommit();
            }
            return $rows->first();
        },3);
    }
    public function profiles(object $user, bool $provision = true): \Illuminate\Support\Collection {
        if (SubscriptionServiceType::of($user) !== 'wireguard' || !$user->wireguard_instance_id
            || $user->banned || !SubscriptionValidity::unexpired($user->expired_at)
            || (int) $user->u + (int) $user->d >= (int) $user->transfer_enable) return collect();
        $limit = max(1, min(16, (int) ($user->device_limit ?? 1)));
        $slots = fn () => WireGuardPeer::where('user_id', $user->id)
            ->where('instance_id', $user->wireguard_instance_id)->orderBy('id')->limit($limit)->get();
        $peers = $slots();
        // Only repair missing legacy slots. Never change an existing slot on read.
        if ($provision && $peers->count() < $limit) {
            $this->provision($user);
            $peers = $slots();
        }
        return $peers->filter(fn (WireGuardPeer $peer) => $peer->enabled)->values();
    }
    public function profileNumber(WireGuardPeer $peer): int {
        return WireGuardPeer::where('user_id',$peer->user_id)->where('instance_id',$peer->instance_id)->where('id','<=',$peer->id)->count();
    }
    public function filename(object $user,WireGuardPeer $peer): string {
        if (!empty($user->vpn_countries)) return VpnCountries::filename($user,(int)$peer->instance_id,$this->profileNumber($peer),'conf');
        $name=str_replace(['@','.com'],['-',''],(string)$user->email);
        $name=trim(preg_replace('/[^A-Za-z0-9_=+.-]/','-',$name),'.-');
        // Keep the tunnel name compatible with clients using a 15-character interface name.
        return substr($name!==''?$name:'user',0,12).'-'.$this->profileNumber($peer).'.conf';
    }
    public function newPeer(WireGuardInstance $i,object $user,string $name): WireGuardPeer {
        // Caller locks the instance, serializing address allocation and account peer caps.
        abort_if(in_array($i->status,['deleting','delete_failed'],true),422,'این سرویس در حال حذف است.');
        $count=WireGuardPeer::where('user_id',$user->id)->where('instance_id',$i->id)->lockForUpdate()->count();
        abort_if($count >= max(1,min(16,(int)$user->device_limit)),422,'ظرفیت پروفایل‌های این حساب تکمیل است.');
        return $this->allocate($i, $user, $count, 1, $name)[0];
    }

    private function allocate(WireGuardInstance $i, object $user, int $start, int $needed, ?string $name = null): array
    {
        abort_if(in_array($i->status,['deleting','delete_failed'],true),422,'این سرویس در حال حذف است.');
        $limit = WireGuardCapacity::limit($i->network);
        WireGuardCapacity::materialize((int)$user->id,(int)$i->id,$needed);
        abort_unless(WireGuardCapacity::check($i, $needed),422,
            'ظرفیت '.\App\Support\JalaliDateFormatter::persianDigits((string)$limit).' پروفایل این سرویس تکمیل است.');
        [$ip,$prefix] = explode('/', $i->network);
        $base = ip2long($ip);
        $last = $base + (1 << (32 - (int)$prefix)) - 2;
        // Ascending allocation is cheap. Scan once for gaps only after wrap
        // or when a previously recycled range is occupied.
        $query = WireGuardPeer::where('instance_id',$i->id)->lockForUpdate();
        $tail = (clone $query)->orderByDesc('id')->value('address');
        $first = $tail ? ip2long($tail) + 1 : $base + 2;
        $addresses = [];
        if ($first >= $base + 2 && $first + $needed - 1 <= $last) {
            for ($j = 0; $j < $needed; $j++) $addresses[] = long2ip($first + $j);
        }
        if (!$addresses || (clone $query)->whereIn('address',$addresses)->first(['id'])) {
            $used = array_fill_keys($query->pluck('address')->all(), true);
            $addresses = [];
            for ($n=$base+2; $n <= $last && count($addresses)<$needed; $n++) {
                if (!isset($used[long2ip($n)])) $addresses[] = long2ip($n);
            }
        }
        abort_unless(count($addresses)===$needed,422,'ظرفیت آدرس‌های سرور WireGuard تکمیل است.');
        $created = [];
        foreach ($addresses as $j => $address) {
            [$private,$public]=self::keyPair();
            $created[] = WireGuardPeer::create(['instance_id'=>$i->id,'user_id'=>$user->id,
                'name'=>$name ?? 'دستگاه '.($start+$j+1),'address'=>$address,'private_key'=>$private,
                'public_key'=>$public,'preshared_key'=>base64_encode(random_bytes(32))]);
        }
        return $created;
    }

    public function clientCandidates():array {
        $result = [];
        foreach (['10.87','10.88','10.89','172.29','172.30','10.91','10.92','10.93'] as $prefix) {
            for ($n=0; $n<256; $n+=16) $result[]="$prefix.$n.0/20";
        }
        return $result;
    }
    public function linkCandidates():array {
        $result=[];foreach(['10.250','172.28','192.168'] as $prefix)for($n=0;$n<32;$n++)$result[]=$prefix.'.'.($prefix==='192.168'?250:($n+1)).'.'.($prefix==='192.168'?$n*4:0).'/30';return $result;
    }
    public function freeNetwork(int $server):string {
        $used=WireGuardNetworks::used([$server]);
        foreach($this->clientCandidates() as $candidate)if(WireGuardNetworks::available($candidate,$used))return $candidate;
        throw new \DomainException('شبکه داخلی آزاد یافت نشد.');
    }
    public function freeLinkNetwork(array $servers, array $exclude = []):string {
        $used=[...WireGuardNetworks::used($servers), ...$exclude];
        foreach($this->linkCandidates() as $candidate)if(WireGuardNetworks::available($candidate,$used))return $candidate;
        throw new \DomainException('شبکه ارتباطی آزاد یافت نشد.');
    }
    public function freeLinkPort(array $servers,array $excluded=[]):int {
        $rows=WireGuardInstance::where(fn($q)=>$q->whereIn('managed_server_id',$servers)->orWhereIn('ingress_server_id',$servers))->get();
        foreach($rows as $row)$excluded=array_merge($excluded,[(int)$row->listen_port,(int)$row->endpoint_port,(int)$row->tunnel_port]);
        for($port=51821;$port<52000;$port++)if(!in_array($port,array_map('intval',$excluded),true))return $port;
        throw new \DomainException('پورت ارتباطی آزاد یافت نشد.');
    }
    public function reservedPorts(int $server,?int $except=null):array {
        $ports=[];
        foreach(WireGuardInstance::where(fn($q)=>$q->where('managed_server_id',$server)->orWhere('ingress_server_id',$server))->when($except,fn($q)=>$q->where('id','!=',$except))->get() as $row){
            if((int)$row->managed_server_id===$server){$ports[]=(int)$row->listen_port;if($row->mode==='tunnel')$ports[]=(int)$row->tunnel_port;}
            if($row->mode==='tunnel' && (int)$row->ingress_server_id===$server){$ports[]=(int)$row->endpoint_port;$ports[]=(int)$row->tunnel_port;}
        }
        return $ports;
    }
    public function assertUnused(WireGuardInstance $i):void {
        abort_if(WireGuardCapacity::hasHolds((int)$i->id),422,'این سرویس سفارش در انتظار پرداخت یا تأیید دارد.');
        app(VpnServiceRetirement::class)->assertDeletable('wireguard', (int) $i->id);
    }
    public function remove(int $id):void {
        $lock=Cache::lock('wireguard:instance:'.$id,1290);if(!$lock->get())return;
        try{
            $i=WireGuardInstance::find($id);if(!$i || $i->status!=='deleting')return;
            $operation = VpnOperation::start('wireguard', $id);
            $this->assertUnused($i);
            $operation?->recordProgress(25, 'حذف تنظیمات اختصاصی از سرورها.');
            $cleanup = new VpnCleanup('wireguard', $id);
            $cleanup->path($i);
            DB::transaction(function() use ($i, $cleanup, $operation) {
                $current=WireGuardInstance::whereKey($i->id)->lockForUpdate()->firstOrFail();
                $this->assertUnused($current);
                app(VpnServiceRetirement::class)->retire('wireguard', (int) $current->id);
                $current->delete();
                $warning = $cleanup->save();
                $operation?->recordProgress(100, 'سرویس از پنل حذف شد.'.$warning, 'succeeded');
            });
        }catch(\Throwable $e){if (isset($operation)) $operation->fail($e->getMessage());WireGuardInstance::whereKey($id)->update(['status'=>'delete_failed','last_error'=>mb_substr($e->getMessage(),0,1000)]);throw $e;}
        finally{$lock->release();}
    }
    public function validateTunnel(array $data):void {
        if(($data['mode']??'direct')!=='tunnel')return;
        $iran=ManagedServer::find($data['ingress_server_id']??0);
        if(!$iran || (int)$iran->id===(int)$data['managed_server_id'])throw new \DomainException('سرور ورودی ایران و خروجی باید متفاوت باشند.');
        if(empty($data['link_network'])||empty($data['tunnel_port']))throw new \DomainException('تنظیمات مسیر اختصاصی WireGuard کامل نیست.');
        if((int)$data['mtu']>1300)throw new \DomainException('MTU مسیر تونلی حداکثر ۱۳۰۰ باشد.');
        if(filter_var($data['endpoint_host']??'',FILTER_VALIDATE_IP,FILTER_FLAG_IPV6))throw new \DomainException('ورودی مسیر تونلی باید IPv4 یا دامنه با رکورد IPv4 باشد.');
    }
    public function sitePolicy(WireGuardInstance $i,string $side):array {
        $keys=$i->site_keys;$local=$keys[$side];$peer=$keys[$side==='iran'?'foreign':'iran'];
        return ['owner_id'=>$i->owner_id,'interface'=>'sbe'.substr($i->interface,3),'side'=>$side,'network'=>$i->link_network,
            'private_key'=>$local['private'],'public_key'=>$local['public'],'peer_key'=>$peer['public'],'preshared_key'=>$keys['psk'],
            'port'=>(int)$i->tunnel_port,'client_port'=>(int)$i->endpoint_port,'target_port'=>(int)$i->listen_port,'foreign_host'=>$i->server->host];
    }
    public function preparePath(WireGuardInstance $i, ?WireGuardRemote $remote = null):void {
        if(!$i->site_keys){
            [$a,$b]=self::keyPair();[$c,$d]=self::keyPair();
            $i->update(['site_keys'=>['iran'=>['private'=>$a,'public'=>$b],'foreign'=>['private'=>$c,'public'=>$d],'psk'=>base64_encode(random_bytes(32))]]);
        }
        $remote ??= app(WireGuardRemote::class);
        if(!$i->public_key && $i->auto_link_network){
            $candidates=array_values(array_unique([$i->link_network,...$this->linkCandidates()]));
            foreach(['foreign','iran'] as $side){$available=$remote->site($i,$side,'preflight',$this->sitePolicy($i,$side),$candidates);$candidates=array_values(array_intersect($candidates,$available['networks']));}
            DB::transaction(function()use($i,$candidates){
                ManagedServer::whereIn('id',[$i->managed_server_id,$i->ingress_server_id])->orderBy('id')->lockForUpdate()->get();
                $used=[...WireGuardNetworks::used([$i->managed_server_id,$i->ingress_server_id], $i->id), $i->network];
                foreach($candidates as $candidate)if(WireGuardNetworks::available($candidate,$used)){$i->update(['link_network'=>$candidate]);return;}
                throw new \DomainException('شبکه خصوصی آزاد بین دو سرور یافت نشد.');
            });
        }
        $healthy = true;
        foreach (['foreign', 'iran'] as $side) {
            $status = $remote->site($i, $side, 'apply', $this->sitePolicy($i,$side));
            $healthy = $healthy && ($status['healthy'] ?? false);
        }
        if (!$healthy) $remote->site($i,'iran','probe',$this->sitePolicy($i,'iran'));
    }
    public function stopPath(WireGuardInstance $i, ?WireGuardRemote $remote = null):void {
        if(!$i->site_keys)return;
        $remote ??= app(WireGuardRemote::class);
        $errors=[];foreach(['iran','foreign'] as $side)try{$remote->site($i,$side,'disable',$this->sitePolicy($i,$side));}catch(\Throwable $e){$errors[]=$e->getMessage();}
        if($errors)throw new \RuntimeException(implode(' / ',$errors));
    }
    public function removePath(WireGuardInstance $instance, WireGuardRemote $remote): void
    {
        if (!$instance->site_keys) return;
        foreach (['iran', 'foreign'] as $side) {
            $remote->site($instance, $side, 'remove', $this->sitePolicy($instance, $side));
        }
    }

    private function prepareNetwork(WireGuardInstance $i):void {
        if($i->public_key || !$i->auto_network)return;
        $candidates=array_values(array_unique([$i->network,...$this->clientCandidates()]));
        $report=app(WireGuardRemote::class)->call($i,'preflight',$this->policy($i),$candidates);
        DB::transaction(function()use($i,$report){
            ManagedServer::whereKey($i->managed_server_id)->lockForUpdate()->firstOrFail();
            $used=[...WireGuardNetworks::used([$i->managed_server_id], $i->id), $i->link_network];
            foreach($report['networks'] as $candidate)if(WireGuardNetworks::available($candidate,$used)){$i->update(['network'=>$candidate]);return;}
            throw new \DomainException('شبکه داخلی آزاد روی سرور خروجی یافت نشد.');
        });
    }
    private function header(WireGuardInstance $i): array
    {
        return ['owner_id'=>$i->owner_id,'interface'=>$i->interface,'network'=>$i->network,
            'listen_port'=>(int)$i->listen_port,'mtu'=>(int)$i->mtu,'enabled'=>$i->enabled];
    }

    public function policy(WireGuardInstance $i, ?array &$release = null): array {
        $accounts=[]; $peers=[]; $retired=[];
        if ($release !== null) $release = [];
        $groups = WireGuardPeer::where('instance_id',$i->id)->orderBy('id')
            ->get(['id','user_id','public_key','preshared_key','address','rx_total','tx_total','enabled','retired_keys'])
            ->groupBy('user_id');
        $users = DB::table('v2_user')->whereIn('id',$groups->keys())->get([
            'id','service_type','wireguard_instance_id',...VpnCountries::columns(),'transfer_enable','u','d','banned','expired_at','speed_limit','device_limit',
        ])->keyBy('id');
        $activity = new VpnCountryActivity('wireguard',(int)$i->id);
        foreach($groups as $uid=>$rows) {
            $u=$users->get($uid); $remaining=$u?max(0,(int)$u->transfer_enable-(int)$u->u-(int)$u->d):0;
            $valid=$u && SubscriptionServiceType::of($u)==='wireguard' && in_array((int)$i->id,VpnCountries::ids($u),true);
            $shared = $valid ? $activity->forAccount($u) : null;
            $remaining = $shared['bytes'] ?? $remaining;
            $accounts[(string)$uid]=['enabled'=>$valid && !$u->banned,'expires_at'=>(int)($u->expired_at??0),
                'ceiling'=>(int)$rows->sum(fn($p)=>(int)$p->rx_total+(int)$p->tx_total)+$remaining,
                ...VpnCountryActivity::speedFields($u, $shared, 'speed_mbps')];
            // Older daemons only understand whole Mbps until the operator upgrades.
            if (isset($accounts[$uid]['speed_kbps'])) {
                $accounts[$uid]['speed_mbps'] = intdiv($accounts[$uid]['speed_kbps'] + 999, 1000);
            }
            $cap=max(1,min(16,(int)($u->device_limit??1))); $ordinal=0;
            foreach($rows as $p) { foreach($p->retired_keys??[] as $key) $retired[$key]=(int)$uid; }
            foreach($rows as $p) {
                ++$ordinal;
                if ($release !== null && (!$valid || $ordinal > $cap)) {
                    $release[$p->id] = [$uid, $p->public_key, $ordinal, $p->retired_keys ?? []];
                }
                $peers[]=['user_id'=>(int)$uid,'public_key'=>$p->public_key,'preshared_key'=>$p->preshared_key,
                    'address'=>$p->address,'enabled'=>$valid && $ordinal<=$cap && $p->enabled && !isset($shared['blocked'][$p->id])];
            }
        }
        $activity->finish();
        if ($release) {
            $future = DB::table('speedbox_subscription_reservations')
                ->whereIn('reserved_user_id',array_unique(array_column($release,0)))
                ->pluck('snapshot','reserved_user_id')->map(fn ($json) =>
                    (int)(json_decode($json,true,512,JSON_THROW_ON_ERROR)['update']['device_limit'] ?? 0));
            foreach ($release as $id => [$uid,,$position]) {
                if ($future->get($uid,0) >= $position) unset($release[$id]);
            }
        }
        return $this->header($i) + ['issued_at'=>time(),'accounts'=>$accounts,'peers'=>$peers,'retired'=>$retired];
    }
    public function sync(int $id,bool $install=false): void {
        $lock=Cache::lock('wireguard:instance:'.$id,1290);
        if(!$lock->get()) return;
        try {
            $i=WireGuardInstance::find($id);
            if(!$i || VpnOperation::transferPending('wireguard', $id) || in_array($i->status,['deleting','delete_failed'],true))return;
            $operation = VpnOperation::start('wireguard', $id);
            $install = $install || $operation?->action === 'install';
            $operation?->recordProgress(15, 'آماده‌سازی شبکه و مسیر اتصال.');
            if($i->mode==='tunnel' && !$i->enabled && !$i->public_key){$this->stopPath($i);$i->update(['status'=>'disabled','last_error'=>null,'last_synced_at'=>now()]);$operation?->recordProgress(100, 'سرویس غیرفعال شد.', 'succeeded');return;}
            $pathError = null;
            if ($i->enabled) {
                $this->prepareNetwork($i);
                if ($i->mode === 'tunnel') {
                    $this->validateTunnel($i->getAttributes());
                    try {
                        $this->preparePath($i);
                    } catch (\RuntimeException $error) {
                        if ($install || !$i->public_key) throw $error;
                        // A failed ingress check must not delay bans or accounting on a reachable exit.
                        $pathError = $error;
                    }
                }
            }
            // Read durable native totals, charge only their delta, then grant the
            // remaining balance anchored at those exact totals. Retry is idempotent.
            $operation?->recordProgress(35, $install ? 'نصب WireGuard روی سرور خروجی.' : 'دریافت وضعیت WireGuard از سرور خروجی.');
            $report=app(WireGuardRemote::class)->call($i,$install?'install':'status',$install ? $this->policy($i) : $this->header($i), backupIdentity: !$i->recovery_key);
            if ($i->public_key && !hash_equals($i->public_key, (string) ($report['public_key'] ?? ''))) {
                throw new \RuntimeException('کلید سرور با پروفایل‌های وایرگارد همخوانی ندارد.');
            }
            $this->ingest($i,$report);
            $i->refresh();
            $operation?->recordProgress(65, 'اعمال تنظیمات سرویس و همگام‌سازی پروفایل‌ها.');
            $release = [];
            $policy = $this->policy($i, $release);
            $verify = [];
            foreach ($release as [, $public, , $retired]) {
                $verify[] = $public;
                foreach ($retired as $key) $verify[] = $key;
            }
            $applied = app(WireGuardRemote::class)->call($i,'sync',$policy,
                upgrade: $operation?->action === 'sync', verify: $verify, fingerprint: $report['fingerprint'] ?? null);
            if ($release) {
                if (($applied['revoked'] ?? false) !== true || !hash_equals($report['public_key'], $applied['public_key'] ?? '')) {
                    throw new \RuntimeException('لغو دسترسی پروفایل‌های قبلی تأیید نشد.');
                }
                $this->ingest($i,$applied);
                $this->releaseConfirmed($i,$release);
            }
            if ($pathError) throw $pathError;
            $warning = !empty($applied['shaping_error'])
                ? 'اعمال محدودیت سرعت ناموفق بود. دسترسی پروفایل‌های دارای محدودیت تا رفع خطا متوقف است.' : null;
            if (!$warning && !empty($applied['rate_upgrade_required'])) {
                $warning = 'برای اعمال دقیق سهم سرعت کشورها، یک بار از مدیریت WireGuard همگام‌سازی را اجرا کنید.';
            }
            $operation?->recordProgress(90, 'ثبت وضعیت نهایی سرویس.');
            if($i->mode==='tunnel'&&!$i->enabled)$this->stopPath($i);
            if (!empty($report['recovery_key'])) $i->recovery_key = $report['recovery_key'];
            $i->update(['public_key'=>$report['public_key'],'status'=>$i->enabled?'ready':'disabled','last_error'=>$warning,'last_synced_at'=>now()]);
            if ($warning) $operation?->fail($warning);
            else $operation?->recordProgress(100, 'عملیات با موفقیت تکمیل شد.', 'succeeded');
        } catch(\Throwable $e) {
            if (isset($i, $operation) && $i->enabled && $i->public_key && VpnTransferService::sourceStateMissing($e)) {
                try {
                    app(VpnTransferService::class)->queueMissingSourceRecovery($operation, $i);
                    return;
                } catch (\Throwable $recoveryError) {
                    $e = $recoveryError;
                }
            }
            if (isset($operation)) $operation->fail($e->getMessage());
            if(isset($i) && !$i->public_key){
                try{$stopped=clone $i;$stopped->enabled=false;app(WireGuardRemote::class)->call($stopped,'sync',$this->policy($stopped));}catch(\Throwable $ignored){}
                if($i->mode==='tunnel'&&$i->site_keys)try{$this->stopPath($i);}catch(\Throwable $ignored){}
            }
            $changes=['status'=>'failed','last_error'=>mb_substr($e->getMessage(),0,1000)];
            if(isset($i)&&!$i->public_key)$changes['enabled']=false;
            WireGuardInstance::whereKey($id)->update($changes);
            throw $e;
        } finally { $lock->release(); }
    }
    // The host has applied the disabled slots and verified kernel absence.
    // Re-check every mutable condition after the remote round trip.
    private function releaseConfirmed(WireGuardInstance $i, array $release): void
    {
        DB::transaction(function () use ($i,$release) {
            $ids = array_unique(array_column($release,0));
            $users = DB::table('v2_user')->whereIn('id',$ids)->orderBy('id')->lockForUpdate()
                ->get(['id','service_type','wireguard_instance_id',...VpnCountries::columns(),'device_limit'])->keyBy('id');
            $pending = DB::table('speedbox_subscription_reservations')->whereIn('reserved_user_id',$ids)
                ->lockForUpdate()->pluck('snapshot','reserved_user_id');
            WireGuardInstance::whereKey($i->id)->lockForUpdate()->firstOrFail();
            $rows = WireGuardPeer::where('instance_id',$i->id)->whereIn('id',array_keys($release))
                ->orderByDesc('id')->lockForUpdate()->get();
            $delete = [];
            foreach ($rows as $p) {
                [$uid,$key,$position,$retired] = $release[$p->id];
                if ($p->user_id != $uid || $p->public_key !== $key || ($p->retired_keys ?? []) !== $retired) continue;
                $user = $users->get($uid);
                if ($user && SubscriptionServiceType::of($user)==='wireguard' && in_array((int)$i->id,VpnCountries::ids($user),true)) {
                    $future = $pending->has($uid) ? json_decode($pending[$uid],true,512,JSON_THROW_ON_ERROR) : [];
                    if ($position <= max(1,(int)$user->device_limit,(int)($future['update']['device_limit'] ?? 0))) continue;
                }
                $delete[] = $p->id;
            }
            foreach (array_chunk($delete,500) as $chunk) WireGuardPeer::whereIn('id',$chunk)->delete();
            if ($delete) DB::afterCommit(fn () => Cache::forget(ManagedVpnOnline::usageKey($i->id, $i->managed_server_id)));
        },3);
    }

    // Update existing rows only. Avoid upsert: user rows have required
    // fields and other unique keys. Keep each statement small and bind row IDs.
    private function writeTotals(string $table, array $rows): void
    {
        $user = $table === 'v2_user';
        $time = time();
        foreach (array_chunk($rows,100,true) as $part) {
            $values = [];
            foreach ($user ? ['u','d'] : ['rx_total','tx_total'] as $index => $column) {
                $case = 'CASE id';
                foreach ($part as $id => $pair) $case .= ' WHEN '.(int)$id.' THEN '.(int)$pair[$index];
                $values[$column] = DB::raw($case.' ELSE '.$column.' END');
            }
            if ($user) $values['t'] = $time;
            $values['updated_at'] = $user ? $time : now();
            DB::table($table)->whereIn('id',array_keys($part))->update($values);
        }
    }

    public function ingest(WireGuardInstance $i,array $report): void {
        if (!is_array($report['peers'] ?? null)) throw new \RuntimeException('گزارش مصرف وایرگارد ناقص است.');
        // Per-instance sync/transfer lock serializes reports. Keep the account
        // lock ahead of peer writes, including when a reservation changes slots.
        DB::transaction(function () use ($i, $report) {
            $groups = WireGuardPeer::where('instance_id', $i->id)->orderBy('user_id')
                ->get(['id','user_id','public_key','retired_keys','rx_total','tx_total'])->groupBy('user_id');
            $reservations = DB::table('speedbox_subscription_reservations')->whereIn('reserved_user_id', $groups->keys())
                ->get(['id','reserved_user_id','trigger_on_quota'])->keyBy('reserved_user_id');
            $changes = [];
            foreach ($groups as $uid => $rows) {
                foreach ($rows as $peer) {
                    $rx = $tx = 0;
                    foreach (array_unique([$peer->public_key, ...($peer->retired_keys ?? [])]) as $key) {
                        if (!array_key_exists($key, $report['peers'])) continue;
                        $part = $report['peers'][$key];
                        if (!is_int($part['rx'] ?? null) || !is_int($part['tx'] ?? null) || min($part['rx'], $part['tx']) < 0) {
                            throw new \RuntimeException('شمارنده مصرف وایرگارد معتبر نیست.');
                        }
                        $rx += $part['rx'];
                        $tx += $part['tx'];
                    }
                    if ($rx < $peer->rx_total || $tx < $peer->tx_total) {
                        throw new \RuntimeException('شمارنده مصرف کاهش یافته؛ همگام‌سازی متوقف شد.');
                    }
                    if ($rx != $peer->rx_total || $tx != $peer->tx_total) $changes[$uid][] = [$peer, $rx, $tx];
                }
            }
            $ids = array_unique([...array_keys($changes), ...$reservations->keys()->all()]);
            if (!$ids) return;
            $users = DB::table('v2_user')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()
                ->get($reservations->isEmpty() ? ['id','u','d'] : ['*'])->keyBy('id');
            $subscriptions = app(SubscriptionReservationService::class);
            $daily = new DailyUserTraffic();
            $userWrites = $peerWrites = [];
            foreach ($ids as $uid) {
                $user = $users->get($uid);
                foreach ($changes[$uid] ?? [] as [$peer, $rx, $tx]) {
                    if ($user) {
                        $up = $rx - $peer->rx_total;
                        $down = $tx - $peer->tx_total;
                        $user->u += $up;
                        $user->d += $down;
                    }
                    $daily->add((int)$uid, $rx - $peer->rx_total, $tx - $peer->tx_total);
                    $peerWrites[$peer->id] = [$rx,$tx];
                }
                if (!$user) continue;
                if (isset($changes[$uid])) {
                    $userWrites[$uid] = [$user->u,$user->d];
                }
            }
            $this->writeTotals('v2_user',$userWrites);
            $this->writeTotals('speedbox_wireguard_peers',$peerWrites);
            foreach ($reservations as $uid => $reservation) {
                $user = $users->get($uid);
                if (!$user) continue;
                if ($reservation && !$user->banned && $subscriptions->ended($user, null, (bool) $reservation->trigger_on_quota)) {
                    try {
                        $subscriptions->activateIfDue((int) $uid);
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                        // At capacity the nested transaction rolls back only the
                        // activation. Keep its paid reservation and all usage intact.
                        if ($error->getStatusCode() !== 422) throw $error;
                        DB::table('speedbox_subscription_reservations')->where('id',$reservation->id)
                            ->where('reserved_user_id',$uid)->update(['last_error'=>mb_substr($error->getMessage(),0,1000)]);
                    }
                }
            }
            $daily->flush();
        }, 3);
    }
    public function config(object $user,WireGuardPeer $peer): string {
        if((int)$peer->user_id!==(int)$user->id || !in_array((int)$peer->instance_id,VpnCountries::ids($user),true) || SubscriptionServiceType::of($user)!=='wireguard') abort(404);
        $user = VpnCountries::choose($user,(int)$peer->instance_id);
        abort_if($this->profileNumber($peer)>max(1,min(16,(int)($user->device_limit?:1))),422,'پروفایل خارج از ظرفیت فعلی حساب است.');
        abort_if($user->banned || !SubscriptionValidity::unexpired($user->expired_at) || (int)$user->u+(int)$user->d >= (int)$user->transfer_enable,403,'حساب فعال نیست.');
        $i=WireGuardInstance::findOrFail($peer->instance_id);
        abort_unless($i->enabled && $i->public_key && $peer->enabled,422,'پروفایل فعال نیست.');
        $host=str_contains($i->endpoint_host,':')?'['.$i->endpoint_host.']':$i->endpoint_host;
        return "[Interface]\nPrivateKey = {$peer->private_key}\nAddress = {$peer->address}/32\nDNS = ".implode(', ',$i->dns)."\nMTU = {$i->mtu}\n\n[Peer]\nPublicKey = {$i->public_key}\nPresharedKey = {$peer->preshared_key}\nAllowedIPs = 0.0.0.0/0, ::/0\nEndpoint = {$host}:{$i->endpoint_port}\nPersistentKeepalive = 25\n";
    }
    public function tick(): void {
        WireGuardInstance::where('status','deleting')->get(['id'])->each(fn($i)=>\App\Jobs\DeleteWireGuard::dispatch((int)$i->id));
        WireGuardInstance::whereNotIn('status',['deleting','delete_failed'])->where(fn($q)=>$q->whereIn('status',['queued','sync_queued'])->orWhere(fn($active)=>$active->whereNotNull('public_key')->where('enabled',true)))->get(['id','public_key'])->each(fn($i)=>\App\Jobs\SyncWireGuard::dispatch((int)$i->id,!$i->public_key));
    }
}
