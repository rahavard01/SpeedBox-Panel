<?php
namespace App\Jobs;

use App\Models\{ManagedServer, ServerTunnel, TunnelConnectionTest, TunnelOperation};
use App\Services\{BackpackRemote, TunnelManager};
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\{ShouldBeEncrypted, ShouldQueue};
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class RunTunnelOperation implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    public int $tries = 1;
    public int $timeout = 600;
    public function __construct(public readonly int $operationId) { $this->onQueue('deployments'); }

    public function handle(BackpackRemote $remote, TunnelManager $manager): void
    {
        $lock = Cache::lock('speedbox-tunnel-operation-'.$this->operationId, 630);
        if (!$lock->get()) return;
        try {
            $op = DB::transaction(function () {
                $op = TunnelOperation::lockForUpdate()->findOrFail($this->operationId);
                if (!in_array($op->status, ['queued','running'])) return null;
                $started = microtime(true);
                $op->update(['status'=>'running', 'payload'=>[...($op->payload ?? []), '_execution_started'=>$op->payload['_execution_started'] ?? $started, '_queue_ms'=>$op->payload['_queue_ms'] ?? max(0, (int)round(($started-(float)$op->created_at->format('U.u'))*1000))]]);
                return $op;
            });
            if (!$op) return;
            if ($op->action==='delete') { app(\App\Services\TunnelRemoval::class)->run($op,$remote,$manager);return; }
            if ($op->test_id) $this->test($op,$remote,$manager);
            else $this->tunnel($op,$remote,$manager);
        } catch (Throwable $e) {
            if (isset($op)) {
                $message = 'عملیات کامل نشد؛ اتصال SSH، آزاد بودن پورت‌ها و گزارش دو سمت را بررسی کنید.';
                if ($op->test_id) {
                    if(!$this->cleanupTest($op,$remote,$manager))return;
                    TunnelConnectionTest::whereKey($op->test_id)->update(['status'=>'failed','message'=>$message]);
                }
                if ($op->tunnel_id) ServerTunnel::whereKey($op->tunnel_id)->update(['status'=>'needs_review','message'=>$message]);
                $manager->finish($op,'failed',$message);
            }
        } finally { $lock->release(); }
    }

    private function test(TunnelOperation $op, BackpackRemote $remote, TunnelManager $manager): void
    {
        $test = TunnelConnectionTest::findOrFail($op->test_id);
        $iran = ManagedServer::findOrFail($test->iran_server_id); $foreign = ManagedServer::findOrFail($test->foreign_server_id);
        if ($op->cancel_requested || $op->deadline->isPast()) {
            if(!$this->cleanupTest($op,$remote,$manager))return;
            $test->update(['status'=>'cancelled','message'=>'بررسی اتصال متوقف شد.']);
            $manager->finish($op,'cancelled','بررسی اتصال متوقف شد.'); return;
        }
        $payload = $op->payload ?? [];
        $orientation = $payload['orientation'] ?? 'normal';
        $host = $orientation === 'normal' ? $iran : $foreign;
        $peer = $orientation === 'normal' ? $foreign : $iran;
        if (!isset($payload['test_id']) && !empty($payload['prepare_https'])) {
            // One bounded preparation per continuation; active tunnels keep running.
            $steps=[[$iran,'naive','server'],[$iran,'naive','client'],[$iran,'xhttp','server'],
                [$foreign,'naive','server'],[$foreign,'naive','client'],[$foreign,'xhttp','client']];
            $index=(int)($payload['helper_prepare_index']??0);
            if(isset($steps[$index])) {
                $remote->prepareManaged(...$steps[$index]);
                $payload['helper_prepare_index']=$index+1;
                $message='در حال آماده‌سازی روش‌های HTTPS روی دو سرور…';
                $op->update(['payload'=>$payload,'progress'=>max((int)$op->progress,(int)(5*($index+1)/count($steps))),'message'=>$message]);
                $test->update(['status'=>'running','message'=>$message]);
                self::dispatch($op->id)->delay(now()->addSeconds(1));return;
            }
        }
        if (!isset($payload['test_id'])) {
            $prepareStarted=microtime(true);
            $op->update(['progress'=>max((int)$op->progress,$orientation==='normal'?5:50),'message'=>'در حال آماده‌سازی BackPack روی دو سرور…']);
            // Artifact transfer is preparation, not part of the handshake budget.
            $remote->call($iran,['action'=>'test-ready']);$remote->call($foreign,['action'=>'test-ready']);
            $id = bin2hex(random_bytes(16));
            // Persist the id before starting either side, so cancellation can always clean up.
            $payload = [...$payload,'test_id'=>$id,'orientation'=>$orientation,'peer_started'=>false,'phase_started_at'=>now()->timestamp];
            $payload['timings'][]=['orientation'=>$orientation,'phase'=>'prepare','seconds'=>round(microtime(true)-$prepareStarted,3)];
            $op->update(['payload'=>$payload]);
            $remote->call($host,['action'=>'spawn-host','id'=>$id,'host'=>$host->host]);
            $test->update(['status'=>'running','message'=>'در حال برقراری ارتباط اولیهٔ تست…']);
        }
        $answer = $remote->call($host,['action'=>'test-state','id'=>$payload['test_id']]);
        if (!empty($answer['link']) && !$payload['peer_started']) {
            $remote->call($peer,['action'=>'spawn-peer','id'=>$payload['test_id'],'link'=>$answer['link']]);
            $payload['peer_started']=true; $payload['peer_requested_at']=now()->timestamp; $op->update(['payload'=>$payload]);
        }
        if (!in_array($answer['state'] ?? '', ['completed','failed'], true)) {
            if (!empty($payload['peer_started'])) {
                $peerState=$remote->call($peer,['action'=>'test-state','id'=>$payload['test_id'],'side'=>'peer']);
                if (($peerState['state']??'')==='failed') {
                    $answer['state']='failed';$answer['error']=$peerState['error']??'test peer stopped';
                }
            }
            if (in_array($answer['state']??'',['starting','waiting'],true)
                && now()->timestamp-($payload['peer_requested_at']??$payload['phase_started_at']??$op->created_at->timestamp)>=30) {
                $answer['state']='failed';$answer['error']='initial test handshake timed out';
            }
        }
        if(($answer['state']??'')==='running'&&!isset($payload['measurement_started_at'])){
            $payload['measurement_started_at']=now()->timestamp;
            $payload['timings'][]=['orientation'=>$orientation,'phase'=>'handshake','seconds'=>max(0,now()->timestamp-($payload['peer_requested_at']??$payload['phase_started_at']??now()->timestamp))];
            $op->update(['payload'=>$payload]);
        }
        $existing = array_values(array_filter($test->results ?? [],fn($r)=>$r['orientation']!==$orientation));
        $rows = [...$existing,...$manager->rows($answer['rows'] ?? [],$orientation,$answer['measurement'] ?? 'round_trip_1mib')];
        $test->update(['results'=>$rows]);
        $rawRows=$answer['rows']??[];
        $directional=($answer['measurement']??'')==='sustained_directional';
        $done=array_sum(array_map(fn($row)=>($row['phase']??'')==='speed-queued'?.8:
            (($row['phase']??'')==='speed'?.9:
                (in_array($row['s']??'',['ok','unstable','down','skipped'],true)?1:
                    ($directional?.8:.99)*min(1,max(0,(int)($row['n']??0))/max(1,(int)($row['z']??60))))),$rawRows));
        $total=max(count($rawRows),(int)($answer['total']??19),1);
        $base=$orientation==='normal'?10:55;
        $speedPhase=collect($rawRows)->contains(fn($row)=>in_array($row['phase']??'',['speed','speed-queued'],true));
        $message=$speedPhase?'در حال اندازه‌گیری جداگانهٔ سرعت دریافت و ارسال…':(($answer['state']??'')==='running'?'در حال بررسی روش‌های اتصال…':'در حال برقراری ارتباط اولیهٔ تست…');
        $progress=max((int)$op->progress,$base+(int)(40*$done/$total));
        $test->update(['message'=>$message]);
        $op->update(['progress'=>min(95,$progress),'message'=>$message]);
        if (in_array($answer['state'] ?? '',['completed','failed'])) {
            if(empty($payload['phase_timing_recorded'])){
                $payload['timings'][]=['orientation'=>$orientation,'phase'=>isset($payload['measurement_started_at'])?'measure':'handshake','seconds'=>max(0,now()->timestamp-($payload['measurement_started_at']??$payload['peer_requested_at']??$payload['phase_started_at']??now()->timestamp))];
                $payload['phase_timing_recorded']=true;$op->update(['payload'=>$payload]);
            }
            if(!$this->cleanupTest($op,$remote,$manager))return;
            $payload=$op->payload??$payload;
            $usable = collect($rows)->contains(fn($r)=>$r['selectable'] && $r['status']==='ok');
            if ($orientation==='normal' && ($test->compare_both || !$usable)) {
                $payload['orientation']='swapped'; unset($payload['test_id'],$payload['peer_requested_at'],$payload['phase_started_at'],$payload['measurement_started_at'],$payload['phase_timing_recorded']); $payload['peer_started']=false;
                $op->update(['payload'=>$payload]);
            } else {
                $test->update(['status'=>'completed','results'=>$manager->recommend($rows),
                    'message'=>count($rows) ? 'بررسی تمام شد؛ روش موردنظر را انتخاب کنید.' : 'هماهنگی تست بین دو سرور برقرار نشد؛ روش‌های تونل اندازه‌گیری نشدند.']);
                if(!count($rows))$test->update(['status'=>'failed']);
                $manager->finish($op,count($rows)?'succeeded':'failed',$test->message,['timings'=>$payload['timings']??[]]); return;
            }
        }
        // A durable continuation leaves the queue worker free while engines test.
        self::dispatch($op->id)->delay(now()->addSeconds(2));
    }

    private function cleanupTest(TunnelOperation $op, BackpackRemote $remote, TunnelManager $manager): bool
    {
        $payload=$op->payload??[];$id=$payload['test_id']??null;if(!$id)return true;
        $test=TunnelConnectionTest::find($op->test_id);if(!$test)return true;
        $failed=[];
        foreach(['iran'=>$test->iran_server_id,'foreign'=>$test->foreign_server_id] as $side=>$serverId) {
            try {
                $answer=$remote->call(ManagedServer::findOrFail($serverId),['action'=>'test-stop','id'=>$id]);
                if(empty($answer['stopped']))$failed[]=$side;
            } catch(Throwable) {$failed[]=$side;}
        }
        if(!$failed) {
            unset($payload['cleanup_attempts']);$op->update(['payload'=>$payload]);return true;
        }
        $payload['cleanup_attempts']=($payload['cleanup_attempts']??0)+1;
        $message='توقف تست موقت روی یکی از سرورها تأیید نشد؛ در حال تلاش دوباره…';
        $op->update(['payload'=>$payload,'message'=>$message,'result'=>['cleanup_pending'=>$failed]]);
        if($payload['cleanup_attempts']<3)self::dispatch($op->id)->delay(now()->addSeconds(5));
        else {
            $message='پاک‌سازی تست موقت تأیید نشد؛ اتصال سرورها را بررسی کنید و تست را دوباره اجرا کنید.';
            $test->update(['status'=>'failed','message'=>$message]);
            $manager->finish($op,'failed',$message,['cleanup_pending'=>$failed]);
        }
        return false;
    }

    private function tunnel(TunnelOperation $op, BackpackRemote $remote, TunnelManager $manager, bool $allowProxy = true): void
    {
        $t = ServerTunnel::with(['iran','foreign'])->findOrFail($op->tunnel_id);
        $settings = $op->payload['settings'] ?? $t->settings;
        $servers = ['iran'=>$t->iran,'foreign'=>$t->foreign]; $result=[];
        if ($op->deadline->isPast()) throw new \RuntimeException('deadline');
        if ($op->action === 'apply') {
            $beforeSettings=$t->settings;
            $settings=\App\Services\TrustedTunnelOrigin::upgrade($t,$settings);
            if (!$allowProxy) $settings['source_identity_mode'] = 'origin';
            $revision = $allowProxy ? str_pad(dechex($op->id),32,'0',STR_PAD_LEFT)
                : substr(hash('sha256', 'origin-fallback:'.$op->id), 0, 32);
            $op->update(['payload'=>[...($op->payload??[]),'settings'=>$settings,'origin_before_settings'=>$beforeSettings,'origin_snapshot_sides'=>[],'origin_revision'=>$revision,'phase'=>'apply-origin']]);
            $snapshots=[];$policyChanged=false;$wasCdn=($t->settings['connection_mode']??'direct')==='cdn';
            $step='prepare';
            try {
                foreach ($servers as $side=>$server) {
                    $step='prepare_'.$side;
                    $this->timed($op, 'prepare_'.$side, fn() => $remote->ensure($server));
                    if(\App\Services\BackpackManaged::supported($t->transport))$remote->prepareManaged($server,$t->transport,$side==='iran'?'server':'client');
                    app(\App\Services\TunnelCdnRemote::class)->revision($t,$settings,$side,'snapshot',$revision);
                    $remote->call($server,['action'=>'snapshot','name'=>$t->remote_name,'revision'=>$revision]);
                    $snapshots[$side]=$server;
                    $op->update(['payload'=>[...$op->payload,'origin_snapshot_sides'=>array_keys($snapshots)]]);
                }
                // The swapped carrier listens abroad, but its data listener is
                // in Iran. Keep that listener stable before replacing the dialer.
                $order=self::applyOrder($t);
                foreach ($order as $side) {
                    $step='apply_'.$side;
                    $op->update(['progress'=>$side===$order[0]?35:70,'message'=>'در حال اعمال تنظیمات سمت '.($side==='iran'?'ایران':'خارج').'…']);
                    $this->refreshReservations($servers[$side],$remote,$manager,$settings);
                    app(\App\Services\TunnelCdnRemote::class)->prepare($t,$settings,$side);
                    $result[$side]=$this->timed($op, 'apply_'.$side, fn() => $remote->call($servers[$side],$this->applyRequest($t,$settings,$side)));
                    if ((bool)($result[$side]['active']??false)!==(bool)($settings['enabled']??true)) throw new \RuntimeException('service_state_mismatch');
                }
                if(($settings['enabled']??true)&&($settings['connection_mode']??'direct')==='cdn'){
                    $dialer=\App\Services\TunnelCdnRemote::listenerIran($t,$settings)?'foreign':'iran';
                    for($attempt=0;$attempt<15;$attempt++){
                        $route=app(\App\Services\TunnelCdnRemote::class)->status($t,$settings,$dialer);
                        if(!empty($route['cdn_verified']))break;
                        usleep(1000000);
                    }
                    if(empty($route['cdn_verified']))throw new \RuntimeException('CDN route not verified');
                    $result[$dialer]['cdn']=$route;
                }
                if(($settings['connection_mode']??'direct')==='cdn'||($t->settings['connection_mode']??'direct')==='cdn')app(\App\Services\TunnelCdnRemote::class)->commit($t,$settings);
                $t->update(['settings'=>$settings,'name'=>$op->payload['name'] ?? $t->name,'status'=>($settings['enabled']??true)?'checking':'stopped','remote_status'=>$result,'message'=>'تنظیمات دو سمت اعمال شد؛ وضعیت اتصال را بررسی کنید.']);
                $policyChanged=true;
                $op->update(['payload'=>[...$op->payload,'phase'=>'activate-origin']]);
                $step='node_policy';
                $this->timed($op, 'node_policy', fn() => app(\App\Services\TunnelOriginRemote::class)->refreshNodePolicy($t,$beforeSettings,$settings));
                $step='activate';
                $this->timed($op, 'activate', fn() => app(\App\Services\TunnelOriginRemote::class)->activate($t,$settings));
                $op->update(['payload'=>[...$op->payload,'phase'=>'origin-committed']]);
                foreach ($servers as $side=>$server) { $this->refreshReservations($server,$remote,$manager);try {app(\App\Services\TunnelCdnRemote::class)->revision($t,$settings,$side,'commit',$revision,$wasCdn);$remote->call($server,['action'=>'commit','name'=>$t->remote_name,'revision'=>$revision]);} catch(Throwable) {} }
            } catch (Throwable $e) {
                $restored=[];
                foreach ($snapshots as $side=>$server) { try { app(\App\Services\TunnelCdnRemote::class)->revision($t,$settings,$side,'rollback',$revision); $remote->call($server,['action'=>'rollback','name'=>$t->remote_name,'revision'=>$revision]);$restored[$side]=true; } catch(Throwable) {$restored[$side]=false;} }
                $message = in_array(false,$restored,true) ? 'اعمال تنظیمات کامل نشد؛ بازگردانی یکی از دو سمت نیازمند بررسی است.' : 'اعمال تنظیمات کامل نشد؛ تنظیمات قبلی دو سمت بازگردانده شد.';
                $t->update(['settings'=>$beforeSettings,'status'=>'needs_review','message'=>$message]);
                if($policyChanged)try {app(\App\Services\TunnelOriginRemote::class)->refreshNodePolicy($t,$settings,$beforeSettings,true);}catch(Throwable){
                    $restored['node_policy']=false;$message='تنظیمات تونل بازگردانده شد؛ بازیابی سیاست هویت نود نیازمند بررسی است.';$t->update(['message'=>$message]);
                }
                if (($settings['source_identity_mode'] ?? '') === 'proxy-v2'
                    && !in_array(false, $restored, true) && $op->deadline->gt(now()->addSeconds(90))) {
                    $reason=$t->secret ? str_replace($t->secret,'[secret]',$e->getMessage()) : $e->getMessage();
                    $reason=preg_replace('~backpack://[^\s]+|[a-f0-9]{64}~i','[redacted]',$reason);
                    preg_match('/\A.{0,400}/us',$reason,$excerpt);
                    $op->update(['message'=>'مسیر خصوصی تأیید نشد؛ در حال اعمال مسیر Origin برای این تونل…',
                        'payload'=>[...($op->payload??[]),'proxy_fallback'=>[
                            'stage'=>$step,'reason'=>$excerpt[0]??get_class($e),
                            'timings_ms'=>$op->payload['_phase_ms']??[],
                        ]]]);
                    $this->tunnel($op, $remote, $manager, false);
                    return;
                }
                foreach($servers as $server)$this->refreshReservations($server,$remote,$manager);$manager->finish($op,'failed',$message,['rollback'=>$restored,'error'=>str_replace($t->secret,'[secret]',$e->getMessage())]);return;
            }
        } else {
            $batch = null;
            if ($op->action === 'status') {
                $requests = [];
                foreach ($servers as $side => $server) {
                    $requests[$side] = ['action'=>'status', 'name'=>$t->remote_name,
                        'enabled'=>$settings['enabled'] ?? true,
                        'target_ports'=>$side==='foreign'?array_column($settings['mappings'],'target_port'):[],
                        'udp'=>\App\Services\TrustedTunnelOrigin::udpOnlyBackpack($t)||(bool)($settings['accept_udp']??false)];
                }
                $batch = $remote->statuses($servers, $requests);
            }
            foreach ($servers as $side=>$server) {
                try {
                    $result[$side]=$batch !== null ? $batch[$side] : $remote->call($server,['action'=>$op->action,'name'=>$t->remote_name,
                        'enabled'=>$op->action==='start'?true:($op->action==='stop'?false:($settings['enabled']??true)),
                        ...($op->action==='start'?['origin_plan'=>($plan=\App\Services\TrustedTunnelOrigin::plan($t,[...$settings,'enabled'=>true],$side))?[...$plan,'staged'=>true]:null]:[]),
                        'target_ports'=>$side==='foreign'?array_column($settings['mappings'],'target_port'):[], 'udp'=>\App\Services\TrustedTunnelOrigin::udpOnlyBackpack($t)||(bool)($settings['accept_udp']??false)]);
                    if($op->action==='status'&&($settings['connection_mode']??'direct')==='cdn')$result[$side]['cdn']=app(\App\Services\TunnelCdnRemote::class)->status($t,$settings,$side);
                    if ($op->action === 'logs' && isset($result[$side]['text'])) {
                        $result[$side]['text'] = preg_replace('~backpack://[^\s]+~', '[setup-link]', str_replace($t->secret, '[secret]', $result[$side]['text']));
                    }
                } catch (Throwable) { $result[$side]=['error'=>'ارتباط با این سمت کامل نشد.']; }
            }
            $failed = isset($result['iran']['error']) || isset($result['foreign']['error']);
            if ($op->action === 'status') {
                $result['_checked_at']=now()->timestamp;
                $t->update(['remote_status'=>$result,'status'=>$failed?'needs_review':$this->connectionState($result,$t),
                    'message'=>$failed?'دریافت وضعیت یکی از دو سرور کامل نشد.':$this->connectionMessage($result,$t)]);
            } elseif ($op->action !== 'logs') {
                $t->update(['status'=>$failed?'needs_review':match($op->action){'delete'=>'deleted','stop'=>'stopped',default=>'checking'},
                    'message'=>$failed?'عملیات فقط روی یکی از دو سمت انجام شد؛ پس از رفع اتصال دوباره اجرا کنید.':'عملیات روی هر دو سرور انجام شد.']);
            }
            if (!$failed && in_array($op->action,['start','stop'],true)) {
                $next=[...$settings,'enabled'=>$op->action==='start'];$t->update(['settings'=>$next]);
                app(\App\Services\TunnelOriginRemote::class)->refreshNodePolicy($t,$settings,$next,$op->action==='start');
                app(\App\Services\TunnelOriginRemote::class)->activate($t,$next);
            }
            if ($failed) { $manager->finish($op,'failed',$t->message ?? 'دریافت گزارش کامل نشد.',$result);return; }
        }
        if($op->action==='delete')foreach($servers as $server)$this->refreshReservations($server,$remote,$manager);
        if ($op->action==='apply' && isset($op->payload['proxy_fallback'])) {
            $result['proxy_fallback']=$op->payload['proxy_fallback'];
        }
        $manager->finish($op,'succeeded',$op->action==='logs'?'گزارش دو سمت دریافت شد.':$t->message,$result);
    }

    private function timed(TunnelOperation $op, string $phase, callable $callback): mixed
    {
        $start = microtime(true);
        try { return $callback(); }
        finally {
            // Diagnostics must not turn a successful remote operation into a failure.
            try {
                $payload = $op->payload ?? [];
                $payload['_phase_ms'][$phase] = (int)round((microtime(true)-$start)*1000);
                $op->update(['payload'=>$payload]);
            } catch (Throwable) {}
        }
    }

    private function refreshReservations(ManagedServer $server,BackpackRemote $remote,TunnelManager $manager,array $extra=[]): void
    {
        try {
            $ports=$manager->reservedPorts($server);
            if($extra) {
                if(!empty($extra['source_identity_port']))$ports[]=(int)$extra['source_identity_port'];
                if (!empty($extra['tunnel_port'])) $ports[]=(int)$extra['tunnel_port'];
                foreach($extra['mappings'] as $mapping){$ports[]=(int)$mapping['public_port'];$ports[]=(int)$mapping['target_port'];}
            }
            $answer=$remote->maintenance($server,'reserve',$ports);
            if(isset($answer['status']))$manager->saveHostStatus($server->id,$answer['status']);
        } catch(Throwable) {
            // Tunnel changes stay usable; do not leave a stale green host badge.
            try{$manager->saveHostStatus($server->id,['checked_at'=>now()->timestamp,'error'=>'رزرو پورت‌ها بررسی نشد؛ وضعیت بهینه‌سازی را دوباره بررسی کنید.']);}catch(Throwable){}
        }
    }

    public static function applyOrder(ServerTunnel $t): array
    {
        return $t->kind==='reverse'||$t->orientation==='swapped'?['iran','foreign']:['foreign','iran'];
    }

    public function applyRequest(ServerTunnel $t, array $settings, string $side): array
    {
        $normal = $t->orientation === 'normal';
        $listeningIran = $t->kind === 'reverse' ? $normal : !$normal;
        $peerHost = ($settings['peer_host']??'') ?: ($listeningIran ? $t->iran->host : $t->foreign->host);
        $n = (int)$t->subnet * 4; $a='10.203.'.intdiv($n,256).'.'.($n%256+1); $b='10.203.'.intdiv($n,256).'.'.($n%256+2);
        // /30 allocation is confined to 10.203/16, bounded by the allocator.
        $maps=implode(',',array_map(fn($m)=>$m['public_port'].'='.$m['target_port'],$settings['mappings']));
        $request=['action'=>'apply','name'=>$t->remote_name,'kind'=>$t->kind,'transport'=>$t->transport,'token'=>$t->secret,
            'enabled'=>(bool)($settings['enabled']??true),'origin_plan'=>\App\Services\TrustedTunnelOrigin::plan($t,$settings,$side),
            'bridge_port'=>40000+(int)$t->subnet,
            'role'=>$t->kind==='reverse'?($side==='iran'?'server':'client'):($side==='iran'?'iran':'kharej'),
            'swapped'=>!$normal,'host'=>$peerHost,'port'=>$settings['tunnel_port'],'ports'=>$maps,'udp'=>(bool)($settings['accept_udp']??false),
            'local_ip'=>($side==='iran'?$a:$b).'/30','peer_ip'=>$side==='iran'?$b:$a];
        if (in_array($t->transport, TunnelManager::KERNEL_GRE, true)) {
            $iran = $settings['gre_local_host'];
            $foreign = $settings['peer_host'];
            $request['kernel_gre'] = [
                'local' => $side === 'iran' ? $iran : $foreign,
                'remote' => $side === 'iran' ? $foreign : $iran,
                'key' => (int) $t->subnet,
            ];
        }
        if(\App\Services\BackpackManaged::supported($t->transport))$request['managed']=\App\Services\BackpackManaged::request($settings,$side);
        if (!empty($settings['port_protocol'])) $request['port_protocol'] = $settings['port_protocol'];
        if (!empty($settings['encryption'])) $request['encryption'] = $settings['encryption'];
        if(($settings['connection_mode']??'direct')==='cdn')$request['cdn']=['domain'=>$settings['cdn']['domain'],'port'=>(int)$settings['cdn']['port'],'edge_ip'=>$settings['cdn']['edge_ip']??'','cert_file'=>'/etc/speedbox-tunnel-cdn/'.$t->remote_name.'/fullchain.pem','key_file'=>'/etc/speedbox-tunnel-cdn/'.$t->remote_name.'/privkey.pem'];
        return $request;
    }

    private function connectionState(array $r,?ServerTunnel $t=null): string
    {
        $probe=$t?clone $t:new ServerTunnel;
        $probe->forceFill(['engine'=>'backpack','settings'=>$t?->settings??[],'remote_status'=>$r]);
        return match(\App\Services\TunnelHealth::reason($probe)){null=>'connected','stopped'=>'stopped','access','cdn'=>'needs_review','unknown','quota'=>'checking','target'=>'degraded',default=>'offline'};
    }
    private function connectionMessage(array $r,?ServerTunnel $t=null): string
    {
        if($this->connectionState($r,$t)==='degraded')return 'مسیر تونل بررسی شد؛ سرویس نود مقصد پاسخ نمی‌دهد.';
        if ($this->connectionState($r,$t)!=='connected') return 'ارتباط دو سمت هنوز تأیید نشده است.';
        $targets=$r['foreign']['targets']??[];
        return in_array(false,$targets,true)?'تونل متصل است؛ سرویس مقصد هنوز پاسخ نمی‌دهد.':'ارتباط تونل برقرار است؛ اتصال نود را از کلاینت هم بررسی کنید.';
    }
    public function failed(?Throwable $e): void
    {
        $op=TunnelOperation::find($this->operationId);if(!$op||!in_array($op->status,['queued','running']))return;
        if($op->test_id) {
            $op->update(['cancel_requested'=>true,'message'=>'اجرای تست قطع شد؛ در حال جمع‌آوری منابع موقت…']);
            self::dispatch($op->id)->delay(now()->addSeconds(5));return;
        }
        if($op->action==='apply' && array_key_exists('origin_before_settings',$op->payload??[])) {
            if(($op->payload['phase']??'')==='origin-committed') {
                app(TunnelManager::class)->finish($op,'succeeded','تنظیمات دو سمت و هویت نود آماده شد؛ پاک‌سازی نسخهٔ بازگشت کامل تأیید نشد.');return;
            }
            $t=ServerTunnel::with(['iran','foreign'])->find($op->tunnel_id);$restored=[];
            if($t) {
                $after=$t->settings;$before=$op->payload['origin_before_settings'];$revision=$op->payload['origin_revision']??str_pad(dechex($op->id),32,'0',STR_PAD_LEFT);
                foreach($op->payload['origin_snapshot_sides']??[] as $side)try {
                    app(BackpackRemote::class)->call($t->$side,['action'=>'rollback','name'=>$t->remote_name,'revision'=>$revision]);$restored[$side]=true;
                }catch(Throwable){$restored[$side]=false;}
                $t->update(['settings'=>$before,'status'=>'needs_review']);
                try {app(\App\Services\TunnelOriginRemote::class)->refreshNodePolicy($t,$after,$before,true);}catch(Throwable){$restored['node_policy']=false;}
            }
            app(TunnelManager::class)->finish($op,'failed','اجرای عملیات قطع شد؛ بازگردانی دو سمت انجام شد و گزارش نیازمند بررسی است.',['rollback'=>$restored]);return;
        }
        app(TunnelManager::class)->finish($op,'failed','اجرای عملیات قطع شد؛ وضعیت دو سرور را بررسی کنید.');
        if($op->tunnel_id)ServerTunnel::whereKey($op->tunnel_id)->update(['status'=>'needs_review']);
    }
}

