<?php
namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\{ManagedServer, ProxyServer, ServerTunnel, TunnelConnectionTest, TunnelOperation};
use App\Services\TunnelManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TunnelController extends Controller
{
    public function index()
    {
        $tunnels = ServerTunnel::with(['iran:id,name,host,machine_id','foreign:id,name,host,machine_id'])->latest()->get();
        foreach ($tunnels as $t) {
            \App\Services\TunnelHealth::display($t);
            $blockingIds=DB::table('speedbox_tunnel_leases')->whereIn('managed_server_id',[$t->iran_server_id,$t->foreign_server_id])->pluck('operation_id');
            $blocking=TunnelOperation::whereIn('id',$blockingIds)->whereIn('status',['queued','running'])->latest()->first();
            // Progress belongs to this tunnel; a shared host lease is a separate constraint.
            $t->operation = $t->operations()->whereIn('status',['queued','running'])->whereNotIn('action',TunnelManager::READ_ONLY)->latest()->first()
                ?? $t->operations()->whereIn('status',['queued','running'])->latest()->first()
                ?? $t->operations()->latest()->first();
            $t->blocking_operation = $blocking && (int)$blocking->tunnel_id !== (int)$t->id
                ? ['id'=>$blocking->id,'status'=>$blocking->status,'message'=>'عملیات دیگری روی سرور مشترک در حال اجراست.'] : null;
            $ports = [];
            foreach ($t->settings['mappings'] as $mapping) $ports = [...$ports,...range((int)$mapping['target_port'],(int)($mapping['target_end'] ?? $mapping['target_port']))];
            $t->nodes = ProxyServer::where('machine_id', $t->foreign?->machine_id)->whereIn('server_port', $ports)->get(['id','name','host','port','server_port','machine_id']);
        }
        return response()->json(['data' => $tunnels, 'tests' => TunnelConnectionTest::whereDoesntHave('operations',fn($q)=>$q->where('action','cdn-test'))->latest()->limit(10)->get()->map(fn($test)=>$test->operations()->where('action','network-test')->exists()?app(\App\Services\NetworkTunnelTest::class)->publicTest($test):[...$test->toArray(),'engine'=>'backpack']),
            'alerting' => app(\App\Services\TunnelAlertSettings::class)->capability(),
            'host_status' => DB::table('speedbox_tunnel_host_status')->get()->mapWithKeys(fn($row)=>[$row->managed_server_id=>json_decode($row->snapshot,true)])->all(),
            'servers' => ManagedServer::where('status', '!=', 'removing')->get(['id','name','host','machine_id'])]);
    }

    public function test(Request $request, TunnelManager $manager)
    {
        $data = $request->validate([
            'iran_server_id' => ['required','integer','different:foreign_server_id','exists:speedbox_managed_servers,id'],
            'foreign_server_id' => ['required','integer','exists:speedbox_managed_servers,id'], 'compare_both' => 'sometimes|boolean', 'prepare_https'=>'sometimes|boolean',
        ], [], ['iran_server_id' => 'سرور ایران', 'foreign_server_id' => 'سرور خارج']);
        [$test,$op] = DB::transaction(function () use ($data,$manager) {
            $this->lockServers($data['iran_server_id'], $data['foreign_server_id']);
            $prepare=(bool)($data['prepare_https']??false);unset($data['prepare_https']);
            $test = TunnelConnectionTest::create($data);
            return [$test, $manager->queue('test', null, $test,['prepare_https'=>$prepare])];
        });
        return response()->json(['message' => 'بررسی روش‌های اتصال در صف قرار گرفت.', 'data' => $test, 'operation' => $op], 202);
    }

    public function testShow(TunnelConnectionTest $tunnelTest)
    {
        return response()->json(['data' => $tunnelTest, 'operation' => $tunnelTest->operations()->latest()->first()]);
    }

    public function testHistory(ServerTunnel $tunnel)
    {
        abort_unless($tunnel->engine==='backpack',422,'این مسیر فقط برای بک‌پک است.');
        abort_if($tunnel->status==='deleted',422,'این تونل حذف شده است.');
        return response()->json(['data'=>TunnelConnectionTest::whereDoesntHave('operations',fn($q)=>$q->whereIn('action',['network-test','cdn-test']))->where('iran_server_id',$tunnel->iran_server_id)
            ->where('foreign_server_id',$tunnel->foreign_server_id)->where('status','completed')
            ->where('updated_at','>',now()->subHours(24))->orderByDesc('id')->limit(20)->get()]);
    }

    public function store(Request $request, TunnelManager $manager)
    {
        $request->validate(['creation_mode'=>['sometimes',Rule::in(['tested','manual'])]]);
        if ($request->input('creation_mode') === 'manual') {
            $manual=$request->validate([
                'test_id'=>'prohibited','result_id'=>'prohibited',
                'iran_server_id'=>'required|integer|different:foreign_server_id|exists:speedbox_managed_servers,id',
                'foreign_server_id'=>'required|integer|exists:speedbox_managed_servers,id',
                'kind'=>['required',Rule::in(['reverse','direct'])],
                'transport'=>['required',Rule::in(array_unique([...TunnelManager::REVERSE,...TunnelManager::DIRECT]))],
                'orientation'=>['required',Rule::in(['normal','swapped'])],
            ]);
            $supported=$manual['kind']==='reverse'?TunnelManager::REVERSE:TunnelManager::DIRECT;
            abort_unless(in_array($manual['transport'],$supported,true),422,'این روش برای نوع تونل انتخاب‌شده پشتیبانی نمی‌شود.');
            $row=$manual;
            $iranId=(int)$manual['iran_server_id'];$foreignId=(int)$manual['foreign_server_id'];
        } else {
            $selection = $request->validate(['test_id' => 'required|integer|exists:speedbox_tunnel_tests,id', 'result_id' => 'required|string|max:100', 'accept_unstable' => 'sometimes|boolean']);
            $test = TunnelConnectionTest::findOrFail($selection['test_id']);
            abort_if($test->operations()->whereIn('action',['network-test','cdn-test'])->exists(),422,'نتیجهٔ GOST یا GRE برای ساخت BackPack قابل استفاده نیست.');
            abort_unless($test->status === 'completed' && $test->updated_at->greaterThan(now()->subHours(24)), 422, 'ابتدا بررسی اتصال را کامل کنید؛ نتیجه باید مربوط به ۲۴ ساعت اخیر باشد.');
            $row = collect($test->results)->firstWhere('id', $selection['result_id']);
            abort_unless($row && (($row['selectable']??false)||$request->input('connection_mode')==='cdn'&&\App\Services\TunnelCdn::supported('backpack',$row['kind'],$row['transport'])), 422, 'یک روش قابل استفاده از نتیجهٔ تست انتخاب کنید.');
            abort_if($request->input('connection_mode')!=='cdn' && $row['status'] === 'unstable' && !$request->boolean('accept_unstable'), 422, 'این روش ناپایدار بود؛ انتخاب آن را تأیید کنید.');
            $iranId=(int)$test->iran_server_id;$foreignId=(int)$test->foreign_server_id;
        }
        $settings = $this->settings($request, $row['kind'], $row['transport'],null,$row['orientation']);
        if (in_array($row['transport'], TunnelManager::KERNEL_GRE, true)) {
            $row['transport'] = $this->kernelGreEndpoints($settings, $iranId, $foreignId);
        }
        \App\Services\TunnelCdn::assertReceipt($settings,['engine'=>'backpack','kind'=>$row['kind'],'transport'=>$row['transport'],'orientation'=>$row['orientation']],$iranId,$foreignId);
        [$tunnel,$op] = DB::transaction(function () use ($request,$iranId,$foreignId,$row,$settings,$manager) {
            $this->lockServers($iranId, $foreignId);
            $this->portsAvailable($iranId, $settings);
            $blocked=[...$manager->reservedPorts(ManagedServer::findOrFail($iranId)),...$manager->reservedPorts(ManagedServer::findOrFail($foreignId)),(int)$settings['tunnel_port'],...array_map('intval',array_column($settings['mappings'],'public_port')),...array_map('intval',array_column($settings['mappings'],'target_port'))];
            for($i=0;$i<200;$i++) {
                $subnet=random_int(1024,16000);
                if(!ServerTunnel::where('subnet',$subnet)->exists()&&!in_array(40000+$subnet,$blocked,true))break;
            }
            abort_if($i===200,409,'پورت داخلی آزاد برای این تونل پیدا نشد؛ دوباره تلاش کنید.');
            $tunnel = ServerTunnel::create(['name' => $request->input('name'), 'remote_name' => 'sb-'.bin2hex(random_bytes(16)),
                'iran_server_id' => $iranId, 'foreign_server_id' => $foreignId,
                'kind' => $row['kind'], 'transport' => $row['transport'], 'orientation' => $row['orientation'],
                'settings' => $settings, 'secret' => bin2hex(random_bytes(32)), 'subnet' => $subnet]);
            return [$tunnel,$manager->queue('apply',$tunnel,null)];
        });
        return response()->json(['message' => 'ساخت تونل در صف قرار گرفت.', 'data' => $tunnel, 'operation' => $op], 202);
    }

    public function update(Request $request, ServerTunnel $tunnel, TunnelManager $manager)
    {
        abort_unless($tunnel->engine==='backpack',422,'برای این اتصال از مسیر ابزار خودش استفاده کنید.');
        abort_if($tunnel->status === 'deleted', 422, 'این تونل حذف شده است.');
        $request->validate(['test_id'=>'sometimes|required|integer|exists:speedbox_tunnel_tests,id','result_id'=>'required_with:test_id|string|max:100','accept_unstable'=>'sometimes|boolean',
            'kind'=>'prohibited','transport'=>'prohibited','orientation'=>'prohibited']);
        abort_if($request->has('result_id') && !$request->has('test_id'),422,'نتیجهٔ تست را همراه شناسهٔ بررسی اتصال انتخاب کنید.');
        $op = DB::transaction(function () use ($tunnel,$request,$manager) {
            $this->lockServers($tunnel->iran_server_id, $tunnel->foreign_server_id);
            $tunnel=ServerTunnel::whereKey($tunnel->id)->lockForUpdate()->firstOrFail();
            abort_if($tunnel->status==='deleted',422,'این تونل حذف شده است.');
            $method=['kind'=>$tunnel->kind,'transport'=>$tunnel->transport,'orientation'=>$tunnel->orientation];
            if($request->has('test_id')) {
                $test=TunnelConnectionTest::findOrFail($request->integer('test_id'));
                abort_if($test->operations()->whereIn('action',['network-test','cdn-test'])->exists(),422,'این نتیجه مربوط به BackPack نیست.');
                abort_unless($test->iran_server_id===$tunnel->iran_server_id && $test->foreign_server_id===$tunnel->foreign_server_id,422,'نتیجهٔ تست باید متعلق به همین سرور ایران و خارج باشد.');
                abort_unless($test->status==='completed' && $test->updated_at->greaterThan(now()->subHours(24)),422,'نتیجهٔ تکمیل‌شدهٔ ۲۴ ساعت اخیر را انتخاب کنید یا دوباره تست بگیرید.');
                $row=collect($test->results??[])->firstWhere('id',$request->input('result_id'));
                abort_unless($row && (($row['selectable']??false)&&in_array($row['status']??'',['ok','unstable'],true)||$request->input('connection_mode')==='cdn'&&\App\Services\TunnelCdn::supported('backpack',$row['kind'],$row['transport'])),422,'یک روش قابل استفاده از نتیجهٔ تست انتخاب کنید.');
                abort_if($request->input('connection_mode')!=='cdn' && $row['status']==='unstable' && !$request->boolean('accept_unstable'),422,'انتخاب روش ناپایدار را تأیید کنید.');
                $supported=($row['kind']??'')==='reverse'?TunnelManager::REVERSE:(($row['kind']??'')==='direct'?TunnelManager::DIRECT:[]);
                abort_unless(in_array($row['transport']??'',$supported,true) && in_array($row['orientation']??'',['normal','swapped'],true),422,'این روش برای ورود کاربران از ایران قابل استفاده نیست.');
                $method=['kind'=>$row['kind'],'transport'=>$row['transport'],'orientation'=>$row['orientation']];
            }
            $settings=$this->settings($request,$method['kind'],$method['transport'],$tunnel,$method['orientation']);
            if (in_array($method['transport'], TunnelManager::KERNEL_GRE, true)) {
                $method['transport'] = $this->kernelGreEndpoints($settings, (int) $tunnel->iran_server_id, (int) $tunnel->foreign_server_id);
            }
            \App\Services\TunnelCdn::assertReceipt($settings,['engine'=>'backpack',...$method],$tunnel->iran_server_id,$tunnel->foreign_server_id,$tunnel);
            $this->portsAvailable($tunnel->iran_server_id, $settings, $tunnel->id);
            $changed=$method!==['kind'=>$tunnel->kind,'transport'=>$tunnel->transport,'orientation'=>$tunnel->orientation];
            $oldProtocol = $tunnel->settings['port_protocol'] ?? (!empty($tunnel->settings['accept_udp']) ? 'both' : 'tcp');
            $newProtocol = $settings['port_protocol'] ?? ($settings['accept_udp'] ? 'both' : 'tcp');
            $changed = $changed || ($settings['encryption'] ?? '') !== ($tunnel->settings['encryption'] ?? '')
                || ($newProtocol === 'udp') !== ($oldProtocol === 'udp');
            return $manager->queue($changed?'reconfigure':'apply',$tunnel,null,['settings'=>$settings,'name'=>$request->input('name'),'method'=>$method]);
        });
        return response()->json(['message' => 'ویرایش تونل در صف قرار گرفت.', 'data' => $op], 202);
    }

    public function action(Request $request, ServerTunnel $tunnel, TunnelManager $manager)
    {
        abort_unless($tunnel->engine==='backpack',422,'برای این اتصال از مسیر ابزار خودش استفاده کنید.');
        $data = $request->validate(['action' => ['required',Rule::in(['start','stop','restart','status','logs','delete','maintenance-status','optimize','engine-update'])]]);
        abort_if($tunnel->status === 'deleted', 422, 'این تونل حذف شده است.');
        if (in_array($data['action'],['delete','engine-update'],true)) $request->validate(['confirm' => 'accepted']);
        $payload=[];
        if($data['action']==='engine-update') {
            $expected=$request->validate(['server_ids'=>'required|array|min:2','server_ids.*'=>'required|integer|distinct']);
            $ids=array_map('intval',$expected['server_ids']);sort($ids);
            abort_unless($manager->maintenanceScope($tunnel)['server_ids']===$ids,409,'سرورهای وابسته تغییر کرده‌اند؛ وضعیت را دوباره بررسی کنید.');
            $payload['confirmed_server_ids']=$ids;
        }
        if($data['action']==='optimize') {
            $selection=$request->validate(['sides'=>'required|array|min:1|max:2','sides.*'=>['required',Rule::in(['iran','foreign'])]]);
            $payload['selected_ids']=array_values(array_unique(array_map(fn($side)=>(int)($side==='iran'?$tunnel->iran_server_id:$tunnel->foreign_server_id),$selection['sides'])));
        }
        $op = $manager->queue($data['action'],$tunnel,null,$payload);
        return response()->json(['message' => 'عملیات تونل در صف قرار گرفت.', 'data' => $op], 202);
    }

    public function operation(TunnelOperation $tunnelOperation) { return response()->json(['data' => $tunnelOperation]); }

    public function cancel(TunnelOperation $tunnelOperation)
    {
        abort_unless($tunnelOperation->test_id && in_array($tunnelOperation->status,['queued','running']), 422, 'این عملیات قابل توقف نیست.');
        $tunnelOperation->update(['cancel_requested' => true, 'message' => 'در حال توقف تست و جمع‌آوری فایل‌های موقت…']);
        return response()->json(['message' => 'درخواست توقف ثبت شد.']);
    }

    public function settings(Request $request, string $kind, string $transport, ?ServerTunnel $existing=null,string $orientation='normal'): array
    {
        $kernelGre = $kind === 'direct' && in_array($transport, TunnelManager::KERNEL_GRE, true);
        $data = $request->validate(['name' => 'required|string|max:100', 'public_host' => ['required','string','max:253',function ($a,$v,$fail) {
            if (!filter_var($v,FILTER_VALIDATE_IP) && !filter_var($v,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)) $fail('IP یا دامنهٔ معتبر وارد کنید؛ بدون http و شماره پورت.');
        }], 'tunnel_port' => $kernelGre ? 'nullable|integer|between:0,65535' : 'required|integer|between:1,65535', 'accept_udp' => 'required|boolean',
            'gre_local_host' => $kernelGre ? 'nullable|ip' : 'prohibited',
            'preserve_client_ip' => 'sometimes|boolean',
            'port_protocol' => ['nullable', Rule::in(['tcp', 'udp', 'both'])],
            'encryption' => ['nullable', Rule::in(TunnelManager::encryptionModes($kind,$transport))],
            'mappings' => 'required|array|min:1|max:20', 'mappings.*.public_port' => 'required|integer|between:1,65535|distinct',
            'mappings.*.target_port' => 'required|integer|between:1,65535',
            'peer_host' => ['nullable','string','max:253',function ($a,$v,$fail) { if ($v && !filter_var($v,FILTER_VALIDATE_IP) && !filter_var($v,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)) $fail('آدرس ارتباط دو سرور معتبر نیست.'); }],
        ], [], ['name'=>'نام تونل','public_host'=>'آدرس اتصال کاربران','tunnel_port'=>'پورت ارتباط بین دو سرور','mappings'=>'پورت‌ها']);
        if ($kernelGre) {
            abort_if($orientation !== 'normal', 422, 'لینک GRE جهت اتصال جابه‌جا ندارد.');
            $data['tunnel_port'] = 0;
        } else {
            abort_if(in_array((int)$data['tunnel_port'], array_map('intval',array_column($data['mappings'],'public_port')),true), 422, 'پورت ارتباط بین دو سرور باید با پورت کاربران متفاوت باشد.');
        }
        abort_if($transport === 'paqet' && $orientation === 'swapped', 422, 'PCK جدید در جهت معمول قابل استفاده است؛ برای جهت برعکس از PCK قدیمی استفاده کنید.');
        $sameMethod = $existing && $existing->kind === $kind && $existing->transport === $transport
            && $existing->orientation === $orientation;
        $protocol = $data['port_protocol'] ?? null;
        if (!$request->has('port_protocol') && $sameMethod
            && (bool)$data['accept_udp'] === (bool)($existing->settings['accept_udp'] ?? false)) {
            $protocol = $existing->settings['port_protocol'] ?? null;
        }
        if ($protocol !== null) {
            abort_if($kind !== 'reverse' || $orientation !== 'normal' ||
                \App\Services\BackpackManaged::supported($transport) || $transport === 'udp',
                422,'انتخاب پروتکل پورت برای این روش قابل استفاده نیست.');
            $data['port_protocol'] = $protocol;
            $data['accept_udp'] = $protocol !== 'tcp';
        } else {
            unset($data['port_protocol']);
        }
        if (empty($data['encryption'])) {
            if (!$request->has('encryption') && $existing?->kind === $kind && $existing?->transport === $transport && !empty($existing->settings['encryption'])) {
                $data['encryption'] = $existing->settings['encryption'];
            } else {
                unset($data['encryption']);
            }
        }
        // Reverse UDP is datagram-only in the pinned engine; do not sell it as a TCP tunnel.
        abort_if($kind === 'reverse' && $transport === 'udp' && $orientation==='normal' && !$data['accept_udp'], 422, 'این روش فقط UDP را منتقل می‌کند؛ برای نود TCP روش دیگری انتخاب کنید.');
        if($existing&&$kind==='reverse'&&($orientation==='swapped'||\App\Services\BackpackManaged::supported($transport))) {
            $ports=[(int)$data['tunnel_port'],...array_map('intval',array_column($data['mappings'],'public_port')),...array_map('intval',array_column($data['mappings'],'target_port'))];
            abort_if(in_array(40000+(int)$existing->subnet,$ports,true),422,'یکی از پورت‌ها با پورت داخلی این تونل تداخل دارد؛ پورت دیگری انتخاب کنید.');
        }
        $data['telegram_alerts']=app(\App\Services\TunnelAlertSettings::class)->resolve($request,$existing);
        $data['enabled']=$existing?(bool)($existing->settings['enabled']??true):true;
        $data['preserve_client_ip']=(bool)($data['preserve_client_ip']??$existing?->settings['preserve_client_ip']??true);
        unset($data['name']); $data['peer_host'] = $data['peer_host'] ?? '';
        $data=[...$data,...\App\Services\TunnelCdn::normalize($request,'backpack',$kind,$transport,$existing),...\App\Services\BackpackManaged::normalize($request,$kind,$transport,$orientation,$existing)];
        return $data;
    }

    private function kernelGreEndpoints(array &$settings, int $iranId, int $foreignId): string
    {
        $iran = $settings['gre_local_host'] ?? '';
        $foreign = $settings['peer_host'] ?? '';
        abort_if(($iran === '') !== ($foreign === ''), 422, 'آدرس‌های سفارشی GRE را برای هر دو سرور وارد کنید.');
        if ($iran === '') {
            $iran = ManagedServer::findOrFail($iranId)->host;
            $foreign = ManagedServer::findOrFail($foreignId)->host;
        }
        $iran = filter_var($iran, FILTER_VALIDATE_IP);
        $foreign = filter_var($foreign, FILTER_VALIDATE_IP);
        abort_unless($iran && $foreign, 422, 'برای GRE آی‌پی معتبرِ دو سر لینک را وارد کنید.');
        $v6 = str_contains($iran, ':');
        abort_if($v6 !== str_contains($foreign, ':') || inet_pton($iran) === inet_pton($foreign),
            422, 'دو آدرس متفاوت از یک خانواده (IPv4 یا IPv6) برای GRE لازم است.');
        $settings['gre_local_host'] = $iran;
        $settings['peer_host'] = $foreign;
        return $v6 ? 'ip6gre' : 'gre';
    }

    private function lockServers(int $iran, int $foreign): void
    {
        ManagedServer::whereIn('id', [$iran, $foreign])->orderBy('id')->lockForUpdate()->get();
    }

    private function portsAvailable(int $iranId, array $settings, ?int $except = null): void
    {
        $ports = array_map('intval',array_column($settings['mappings'],'public_port'));
        foreach (ServerTunnel::where(fn($q)=>$q->where('iran_server_id',$iranId)->orWhere('foreign_server_id',$iranId))->where('status','!=','deleted')->when($except,fn($q)=>$q->whereKeyNot($except))->lockForUpdate()->get() as $other) {
            $occupied=[];if($other->engine==='wattunnel')$occupied[]=(int)$other->subnet;if($other->engine==='wattunnel' && \App\Services\WatTunnelPorts::listener($other->settings)===$iranId && $other->transport!=='icmp')$occupied[]=(int)$other->settings['tunnel_port'];if((int)$other->iran_server_id===$iranId)foreach($other->settings['mappings'] as $m)$occupied=[...$occupied,...range((int)$m['public_port'],(int)($m['public_end']??$m['public_port']))];
            if($other->engine==='gost'&&$other->transport==='grpc'&&(int)$other->foreign_server_id===$iranId)$occupied[]=(int)$other->settings['tunnel_port'];
            abort_if(array_intersect($ports,$occupied), 422, 'یکی از پورت‌های ورودی در تونل دیگری روی این سرور استفاده می‌شود.');
        }
    }
}
