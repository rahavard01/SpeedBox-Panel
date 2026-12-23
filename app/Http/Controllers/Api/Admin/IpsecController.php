<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\ManagedVpnTransfer;
use App\Models\{IpsecInstance, ManagedServer, VpnOperation};
use App\Services\{IpsecService, ManagedVpnOnline, WireGuardNetworks, ManagedServiceCertificate, VpnServiceRetirement};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Validation\Rule;

final class IpsecController extends Controller
{
    public function index()
    {
        $instances = IpsecInstance::with('server:id,name')->withCount('accounts')->orderBy('name')->get();
        VpnOperation::attachLatest('ipsec', $instances);
        foreach ($instances as $row) {
            $moving = $row->operation?->action === 'transfer' && in_array($row->operation->status, ['queued', 'running'], true);
            $counts = $row->enabled && !$moving
                ? Cache::get(ManagedVpnOnline::ipsecKey($row->id, $row->managed_server_id).':counts') : null;
            $capacity = $connections = [];
            foreach (['ikev2'=>'ike_network', 'l2tp'=>'l2tp_network'] as $protocol => $key) {
                if (!$row->supports($protocol) || !$row->$key) continue;
                $capacity[$protocol] = str_ends_with($row->$key, '/20') ? 4000 : ($protocol === 'ikev2' ? 254 : 253);
                $connections[$protocol] = $counts[$protocol] ?? null;
            }
            $row->capacity = $capacity;
            $row->connections = $connections;
        }
        return response()->json(['data' => $instances])->header('Cache-Control', 'no-store');
    }

    public function operations(Request $request, int $instance)
    {
        return response()->json(['data' => VpnOperation::history('ipsec', $instance, IpsecInstance::find($instance), $request->boolean('latest'))])
            ->header('Cache-Control', 'no-store');
    }

    public function save(Request $request, IpsecService $service, ?int $instance = null)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'managed_server_id' => 'required|integer|exists:speedbox_managed_servers,id',
            'offline_recovery' => 'sometimes|boolean',
            'endpoint_host' => ['required', 'string', 'max:253', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD'],
            'protocols' => 'required|array|min:1|max:2',
            'protocols.*' => ['required', 'distinct', Rule::in(IpsecInstance::PROTOCOLS)],
            'dns' => 'nullable|array|min:1|max:2',
            'dns.*' => 'required|ipv4|distinct',
            'ike_network' => 'nullable|string|max:18',
            'l2tp_network' => 'nullable|string|max:18',
        ]);
        $data['dns'] ??= ['1.1.1.1', '8.8.8.8'];
        unset($data['offline_recovery']);
        $data['endpoint_host'] = strtolower($data['endpoint_host']);
        $data['protocols'] = array_values(array_intersect(IpsecInstance::PROTOCOLS, $data['protocols']));
        $saved = $this->locked($instance, function () use ($instance, $data, $service, $request) {
            $entry = $instance ? IpsecInstance::whereKey($instance)->lockForUpdate()->firstOrFail() : new IpsecInstance();
            $host = ManagedServer::whereKey($data['managed_server_id'])->lockForUpdate()->firstOrFail();
            abort_if($host->status === 'removing', 422, 'سرور در حال حذف است.');
            if ($instance) {
                $this->assertIdle($entry);

                foreach (array_diff($entry->protocols, $data['protocols']) as $protocol) {
                    abort_if(DB::table('v2_plan')->where('ipsec_instance_id', $entry->id)->where('service_type', $protocol)->exists(), 422,
                        'ابتدا پلن‌های وابسته به این پروتکل را بردارید.');
                }
            } else {
                abort_if(IpsecInstance::where('managed_server_id', $host->id)->exists(), 422, 'یک سرویس IPsec برای این سرور قبلاً ثبت شده است.');
                $entry->owner_id = bin2hex(random_bytes(16));
                $entry->radius_secret = bin2hex(random_bytes(32));
                $entry->enabled = true;
            }
            $source = clone $entry;
            $moving = $instance && (int) $source->managed_server_id !== $host->id;
            if (!$instance || $moving) {
                $pending = VpnOperation::where('service_type', 'ipsec')->where('action', 'transfer')
                    ->whereIn('status', ['queued', 'running'])->get();
                foreach ($pending as $move) {
                    abort_if((int)($move->transfer_context['settings']['managed_server_id'] ?? 0) === (int)$host->id,
                        422, 'سرور مقصد برای انتقال IPsec رزرو شده است.');
                }
            }
            $data = $this->networks($entry, $data);
            $entry->fill($data);
            if ($entry->supports('l2tp') && !preg_match('/^[0-9]{6}$/D', (string) $entry->psk)) $entry->psk = (string) random_int(100000, 999999);
            if ($entry->supports('ikev2') && $request->has('certificate')) {
                $entry->certificate_config = ManagedServiceCertificate::settings($request, $entry->endpoint_host, $entry->certificate_config);
            }
            if ($moving) {
                $settings = array_intersect_key($entry->getAttributes(), $data);
                $settings['dns'] = $entry->dns;
                $settings['protocols'] = $entry->protocols;
                $settings['psk'] = $entry->psk;
                $settings['certificate_config'] = $entry->certificate_config;
                app(ManagedVpnTransfer::class)->enqueue('ipsec', $source, $settings, $request->boolean('offline_recovery'));
                return $source;
            }
            $entry->save();
            if ($entry->enabled) $service->queue($entry, $instance ? 'sync' : 'install');
            return $entry;
        });
        return response()->json(['data' => $saved], VpnOperation::transferPending('ipsec', $saved->id) ? 202 : ($instance ? 200 : 201));
    }

    public function action(Request $request, int $instance, IpsecService $service)
    {
        $action = $request->validate(['action' => 'required|in:enable,disable,sync'])['action'];
        $this->locked($instance, function () use ($action, $instance, $service) {
            $entry = IpsecInstance::whereKey($instance)->lockForUpdate()->firstOrFail();
            $this->assertIdle($entry);
            if ($action !== 'sync') $entry->update(['enabled' => $action === 'enable']);
            $service->queue($entry, $action);
        });
        return response()->json(['message' => 'عملیات در صف قرار گرفت.'], 202);
    }

    public function destroy(int $instance, IpsecService $service, VpnServiceRetirement $retirement)
    {
        $this->locked($instance, function () use ($instance, $service, $retirement) {
            $entry = IpsecInstance::whereKey($instance)->lockForUpdate()->firstOrFail();
            $this->assertIdle($entry);
            $retirement->assertDeletable('ipsec', $entry->id);
            $entry->update(['enabled' => false]);
            $service->queue($entry, 'delete');
        });
        return response()->json(['message' => 'حذف IPsec در صف قرار گرفت.'], 202);
    }

    // Reserve manual and existing ranges first, under the destination server lock.
    private function networks(IpsecInstance $entry, array $data): array
    {
        $used = WireGuardNetworks::used([(int)$data['managed_server_id']], exceptIpsec: $entry->id);
        $auto = [];
        foreach (['ikev2'=>'ike_network', 'l2tp'=>'l2tp_network'] as $protocol => $key) {
            if (!in_array($protocol, $data['protocols'], true)) {
                $data[$key] = null;
                continue;
            }
            $value = $data[$key] ?? $entry->$key;
            if (!$value) {
                $auto[] = $key;
                continue;
            }
            [$ip, $prefix] = array_pad(explode('/', $value, 2), 2, null);
            abort_unless(in_array($prefix, ['20', '24'], true) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                && (ip2long($ip) & ((1 << (32 - (int)$prefix)) - 1)) === 0
                && preg_match('/^(?:10\.|172\.(?:1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $ip), 422,
                'بازهٔ سرویس باید یک شبکهٔ خصوصی IPv4 با پیشوند /20 یا /24 باشد.');
            abort_unless(WireGuardNetworks::available($value, $used), 422, 'بازهٔ IP با شبکهٔ دیگری روی این سرور تداخل دارد.');
            $used[] = $data[$key] = $value;
        }
        foreach ($auto as $key) {
            for ($block = 0; $block < 256; $block++) {
                $candidate = sprintf('10.%d.%d.0/20', 96 + intdiv($block, 16), 16 * ($block % 16));
                if (WireGuardNetworks::available($candidate, $used)) {
                    $used[] = $data[$key] = $candidate;
                    continue 2;
                }
            }
            abort(422, 'بازهٔ آزاد برای تخصیص خودکار پیدا نشد. بازهٔ IP را دستی وارد کنید.');
        }
        return $data;
    }

    private function assertIdle(IpsecInstance $instance): void
    {
        abort_if(VpnOperation::pending('ipsec', $instance->id), 409, 'عملیات قبلی IPsec در حال اجراست.');
    }

    private function locked(?int $id, callable $callback): mixed
    {
        if (!$id) return DB::transaction($callback, 3);
        $lock = Cache::lock('ipsec:sync:'.$id, 30);
        abort_unless($lock->get(), 409, 'همگام‌سازی سرویس IPsec در حال اجراست.');
        try {
            return DB::transaction($callback, 3);
        } finally {
            $lock->release();
        }
    }
}
