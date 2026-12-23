<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SyncOpenVpn;
use App\Models\{ManagedServer, OpenVpnInstance, OpenVpnNode, VpnOperation};
use App\Services\{AccountOnlineStatus, OpenVpnService, WireGuardNetworks};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Support\Str;

final class OpenVpnController extends Controller
{
    public function index(AccountOnlineStatus $presence)
    {
        $instances = OpenVpnInstance::with(['nodes.server:id,name', 'nodes.ingress:id,name'])
            ->withCount('accounts')->orderBy('name')->get();
        $online = $presence->openVpnInstanceUserCounts($instances->modelKeys());
        $connections = $presence->openVpnNodeCounts($instances->modelKeys());
        $cutoff = now()->subSeconds(20);
        foreach ($instances as $instance) {
            foreach ($instance->nodes as $node) {
                $node->capacity = str_ends_with($node->network, '/20') ? 4000 : 252;
                $node->connections = $node->desired && $instance->enabled && $node->last_seen_at?->gt($cutoff)
                    ? ($connections[$node->id] ?? 0) : null;
            }
            $instance->setAttribute('users_online', $online[$instance->id] ?? 0);
        }

        return response()->json(['data'=>VpnOperation::attachLatest('openvpn', $instances)])
            ->header('Cache-Control','no-store');
    }

    public function operations(Request $request, int $instance)
    {
        return response()->json(['data'=>VpnOperation::history('openvpn', $instance, OpenVpnInstance::find($instance), $request->boolean('latest'))])
            ->header('Cache-Control','no-store');
    }

    public function save(Request $request, OpenVpnService $service, ?int $instance = null)
    {
        $hostname = 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD';
        $data = $request->validate([
            'name'=>'required|string|max:100', 'endpoint_host'=>['required','string','max:253',$hostname],
            'backup_host'=>['nullable','string','max:253','different:endpoint_host',$hostname],
            'port'=>'required|integer|between:1,65535', 'protocol'=>'required|in:udp,tcp',
            'dns'=>'required|array|min:1|max:3', 'dns.*'=>'ipv4', 'nodes'=>'required|array|min:1|max:4',
            'nodes.*.managed_server_id'=>'required|integer|distinct|exists:speedbox_managed_servers,id',
            'nodes.*.ingress_server_id'=>'nullable|integer|exists:speedbox_managed_servers,id',
            'offline_recovery' => 'sometimes|boolean',
        ]);
        $data['endpoint_host'] = strtolower($data['endpoint_host']);
        $data['backup_host'] = isset($data['backup_host']) ? strtolower($data['backup_host']) : null;
        abort_if($data['endpoint_host'] === $data['backup_host'],422,'دامنهٔ پشتیبان باید متفاوت باشد.');
        $nodes = $data['nodes'];
        $offline = (bool) ($data['offline_recovery'] ?? false);
        unset($data['nodes'], $data['offline_recovery']);
        $lock = Cache::lock('openvpn:allocation', 120);
        abort_unless($lock->get(), 409, 'تخصیص مسیر دیگری در جریان است.');
        try {
            $pool = DB::transaction(function () use ($data,$nodes,$instance,$service,$offline) {
                $pool = $instance ? OpenVpnInstance::whereKey($instance)->lockForUpdate()->firstOrFail() : new OpenVpnInstance();
                if ($instance) {
                    $this->assertIdle($pool);
                    foreach (['endpoint_host','backup_host','port','protocol'] as $field) {
                        abort_if((string)$pool->$field !== (string)($data[$field] ?? null),422,'نشانی و پروتکل پروفایل ثابت‌اند. مقصدها را ویرایش کنید.');
                    }
                } else {
                    $owner = (string) Str::uuid();
                    abort_if(OpenVpnInstance::whereIn('endpoint_host',array_filter([$data['endpoint_host'],$data['backup_host']]))
                        ->orWhereIn('backup_host',array_filter([$data['endpoint_host'],$data['backup_host']]))->exists(),422,'این دامنه برای سرویس دیگری رزرو شده است.');
                    $pool->fill(['owner_id'=>$owner,'pki'=>$service->createAuthority($owner),'enabled'=>true]);
                }
                $pool->fill($data)->save();
                $target = $this->saveNodes($pool, $nodes, $service, (bool) $instance);
                $active = $pool->nodes()->where('desired', true)->pluck('id')->all();
                if ($instance && (array_diff($target, $active) || array_diff($active, $target))) {
                    VpnOperation::create([
                        'service_type' => 'openvpn', 'instance_id' => $pool->id, 'action' => 'transfer',
                        'status' => 'queued', 'progress' => 0, 'log' => 'انتقال مقصدهای OpenVPN در صف قرار گرفت.',
                        'transfer_context' => ['source' => $active, 'target' => $target, 'offline' => $offline],
                    ]);
                    SyncOpenVpn::dispatch($pool->id, true)->afterCommit();
                    return $pool;
                }
                if ($pool->enabled || $pool->nodes()->where('desired',false)->exists()) {
                    $this->queue($pool,$instance ? 'sync' : 'install');
                }
                return $pool;
            });
        } finally { $lock->release(); }
        return response()->json(['data'=>$pool],$instance ? 200 : 201);
    }

    private function saveNodes(OpenVpnInstance $pool, array $desired, OpenVpnService $service, bool $editing): array
    {
        $known = $pool->nodes()->get()->keyBy(fn ($node) => $node->managed_server_id.':'.(int)$node->ingress_server_id);
        $hosts = [];
        foreach ($desired as $row) {
            $exit = (int) $row['managed_server_id'];
            $entry = (int) ($row['ingress_server_id'] ?? 0);
            abort_if(isset($hosts[$exit]) || ($entry && ($entry === $exit || isset($hosts[$entry]))),422,'هر سرور فقط یک نقش در این مجموعه دارد.');
            $hosts[$exit] = true;
            if ($entry) $hosts[$entry] = true;
        }
        ManagedServer::whereIn('id',array_keys($hosts))->orderBy('id')->lockForUpdate()->get()->each(fn ($host) =>
            abort_if($host->status === 'removing',422,'سرور در حال حذف است.'));
        $target = [];
        foreach ($desired as $row) {
            $exit = (int)$row['managed_server_id'];
            $entry = (int)($row['ingress_server_id'] ?? 0);
            $key = "$exit:$entry";
            if ($node = $known->pull($key)) {
                $target[] = $node->id;
                continue;
            }
            $usedHosts = array_filter([$exit,$entry]);
            abort_if(OpenVpnNode::where(fn ($q)=>$q->whereIn('managed_server_id',$usedHosts)->orWhereIn('ingress_server_id',$usedHosts))
                ->where('instance_id', '!=', $pool->id)
                ->whereIn('instance_id',OpenVpnInstance::where('port',$pool->port)->select('id'))->exists(),422,'پورت در مقصد انتخاب‌شده رزرو است.');
            foreach ([\App\Models\WireGuardInstance::class, \App\Models\AnyConnectInstance::class] as $model) {
                abort_if($model::where(fn($q) => $q->whereIn('managed_server_id',$usedHosts)->where('listen_port',$pool->port))
                    ->orWhere(fn($q) => $q->whereIn('ingress_server_id',$usedHosts)->where('endpoint_port',$pool->port))->exists(),
                    422,'پورت با سرویس VPN دیگری مشترک است.');
            }
            // Retiring nodes keep their addresses until transfer cleanup completes.
            $reserved = OpenVpnNode::get(['network','link_network','link_port']);
            $used = [...WireGuardNetworks::used(array_values($usedHosts)),
                ...$reserved->pluck('network'), ...$reserved->pluck('link_network')->filter()];
            $network = $this->allocateNetwork($used);
            $linkNetwork = $linkPort = null;
            if ($entry) {
                $ports = $reserved->pluck('link_port')->filter()->flip();
                for ($i = 1; $i < 1000; $i++) {
                    $candidate = '10.252.'.($i % 256).'.'.(intdiv($i, 256) * 4).'/30';
                    $port = 52000 + $i;
                    if (!$ports->has($port) && (int)$pool->port !== $port && WireGuardNetworks::available($candidate, $used)) {
                        $linkNetwork = $candidate;
                        $linkPort = $port;
                        break;
                    }
                }
                abort_unless($linkNetwork,422,'شبکهٔ آزاد تونل OpenVPN پیدا نشد.');
            }
            $target[] = $pool->nodes()->create(['managed_server_id'=>$exit,'ingress_server_id'=>$entry ?: null, 'desired' => !$editing,
                'network'=>$network,'link_network'=>$linkNetwork,'link_port'=>$linkPort,
                'material'=>$service->nodeMaterial($pool,(bool)$entry)])->id;
        }
        return $target;
    }

    private function allocateNetwork(array $used): string
    {
        // 512 aligned pools, including the legacy 10.94 range only where it is wholly free.
        for ($octet = 94; $octet < 126; $octet++) {
            for ($block = 0; $block < 256; $block += 16) {
                $candidate = "10.$octet.$block.0/20";
                if (WireGuardNetworks::available($candidate, $used)) return $candidate;
            }
        }
        abort(422, 'شبکهٔ آزاد OpenVPN پیدا نشد.');
    }

    private function assertIdle(OpenVpnInstance $pool): void
    {
        abort_if(VpnOperation::pending('openvpn',$pool->id),409,'عملیات قبلی OpenVPN در حال اجراست.');
    }

    private function queue(OpenVpnInstance $pool, string $action): void
    {
        $pool->update(['status'=>$action === 'delete' ? 'deleting' : 'queued','last_error'=>null]);
        VpnOperation::record('openvpn',$pool->id,$action);
        SyncOpenVpn::dispatch($pool->id)->afterCommit();
    }

    public function action(Request $request, int $instance)
    {
        $action = $request->validate(['action'=>'required|in:enable,disable,sync'])['action'];
        DB::transaction(function () use ($action,$instance) {
            $pool = OpenVpnInstance::whereKey($instance)->lockForUpdate()->firstOrFail();
            $this->assertIdle($pool);
            if ($action !== 'sync') $pool->update(['enabled'=>$action === 'enable']);
            $this->queue($pool,$action);
        });
        return response()->json(['message'=>'عملیات در صف قرار گرفت.'],202);
    }

    public function destroy(int $instance, OpenVpnService $service)
    {
        DB::transaction(function () use ($instance,$service) {
            $pool = OpenVpnInstance::whereKey($instance)->lockForUpdate()->firstOrFail();
            $this->assertIdle($pool);
            $service->assertUnused($pool->id);
            $pool->update(['enabled'=>false]);
            $this->queue($pool,'delete');
        });
        return response()->json(['message'=>'حذف OpenVPN در صف قرار گرفت.'],202);
    }
}
