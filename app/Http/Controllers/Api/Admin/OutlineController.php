<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\{ManagedVpnOnline, ManagedVpnTransfer};
use App\Models\{ManagedServer, OutlineInstance, VpnOperation};
use App\Services\{OutlineService, VpnServiceRetirement};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB};

final class OutlineController extends Controller
{
    public function index()
    {
        $instances = OutlineInstance::with('server:id,name')->withCount('accounts')->orderBy('name')->get();
        VpnOperation::attachLatest('outline', $instances);
        $samples = $instances->isEmpty() ? [] : Cache::many($instances->map(fn ($row) => ManagedVpnOnline::outlineCountsKey($row))->all());
        foreach ($instances as $row) {
            $moving = $row->operation?->action === 'transfer' && in_array($row->operation->status, ['queued','running'], true);
            $sample = $row->servesExisting() && !$moving ? ($samples[ManagedVpnOnline::outlineCountsKey($row)] ?? null) : null;
            $row->online_keys = $sample['online'] ?? null;
            $row->active_keys = $sample['active'] ?? null;
        }
        return response()->json(['data' => $instances])->header('Cache-Control', 'no-store');
    }

    public function operations(Request $request, int $instance)
    {
        return response()->json(['data' => VpnOperation::history('outline', $instance, OutlineInstance::find($instance), $request->boolean('latest'))])
            ->header('Cache-Control', 'no-store');
    }

    public function save(Request $request, OutlineService $service, ?int $instance = null)
    {
        $domain = 'regex:/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD';
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'managed_server_id' => 'required|integer|exists:speedbox_managed_servers,id',
            'offline_recovery' => 'sometimes|boolean',
            'endpoint_host' => ['required', 'string', 'max:253', $domain],
            'port' => 'required|integer|between:1,65535',
        ]);
        unset($data['offline_recovery']);
        $data['endpoint_host'] = strtolower($data['endpoint_host']);
        $data['port'] = (int) $data['port'];
        $saved = $this->locked($instance, function () use ($instance, $data, $service) {
            $entry = $instance ? OutlineInstance::whereKey($instance)->lockForUpdate()->firstOrFail() : new OutlineInstance();
            $host = ManagedServer::whereKey($data['managed_server_id'])->lockForUpdate()->firstOrFail();
            abort_if($host->status === 'removing', 422, 'سرور در حال حذف است.');
            if ($instance) {
                $this->assertIdle($entry);
                if ((int) $entry->managed_server_id !== $host->id) {
                    app(ManagedVpnTransfer::class)->enqueue('outline', $entry, $data, false);
                    return $entry;
                }
                abort_if((int) $entry->port !== $data['port'], 422, 'برای تغییر پورت، مقصد دیگری انتخاب کنید.');
            } else {
                abort_if(OutlineInstance::where('managed_server_id', $host->id)->where('port', $data['port'])->exists(), 422, 'پورت قبلاً رزرو شده است.');
                $entry->owner_id = bin2hex(random_bytes(16));
                $entry->enabled = true;
            }
            $entry->fill($data)->save();
            if ($entry->enabled) $service->queue($entry, $instance ? 'sync' : 'install');
            return $entry;
        });
        return response()->json(['data' => $saved], VpnOperation::transferPending('outline', $saved->id) ? 202 : ($instance ? 200 : 201));
    }

    public function action(Request $request, int $instance, OutlineService $service)
    {
        $action = $request->validate(['action' => 'required|in:enable,disable,sync'])['action'];
        $this->locked($instance, function () use ($action, $instance, $service) {
            $entry = OutlineInstance::whereKey($instance)->lockForUpdate()->firstOrFail();
            $this->assertIdle($entry);
            if ($action !== 'sync') $entry->update(['enabled' => $action === 'enable']);
            $service->queue($entry, $action);
        });
        return response()->json(['message' => 'عملیات در صف قرار گرفت.'], 202);
    }

    public function destroy(int $instance, OutlineService $service, VpnServiceRetirement $retirement)
    {
        $this->locked($instance, function () use ($instance, $service, $retirement) {
            $entry = OutlineInstance::whereKey($instance)->lockForUpdate()->firstOrFail();
            $this->assertIdle($entry);
            $retirement->assertDeletable('outline', $entry->id);
            $entry->update(['enabled' => false]);
            $service->queue($entry, 'delete');
        });
        return response()->json(['message' => 'حذف Outline در صف قرار گرفت.'], 202);
    }

    private function locked(?int $id, callable $callback): mixed
    {
        if (!$id) return DB::transaction($callback, 3);
        $lock = Cache::lock('outline:sync:'.$id, 30);
        abort_unless($lock->get(), 409, 'همگام‌سازی Outline در حال اجراست.');
        try {
            return DB::transaction($callback, 3);
        } finally {
            $lock->release();
        }
    }

    private function assertIdle(OutlineInstance $instance): void
    {
        abort_if(VpnOperation::pending('outline', $instance->id), 409, 'عملیات قبلی Outline در حال اجراست.');
    }

}
