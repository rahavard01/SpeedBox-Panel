<?php

namespace App\Http\Controllers\Api\Node;

use App\Http\Controllers\Controller;
use App\Models\ProxyServer;
use App\Services\NodeControlService;
use App\Services\RuntimeSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NodeController extends Controller
{
    public function __construct(private readonly NodeControlService $nodes)
    {
    }

    public function handshake(Request $request): JsonResponse
    {
        $websocket = ['enabled' => false];
        if ((bool) RuntimeSetting::get('server_ws_enable', false)) {
            $url = trim((string) RuntimeSetting::get('server_ws_url', ''));
            if ($url !== '') {
                $websocket = ['enabled' => true, 'ws_url' => rtrim($url, '/')];
            }
        }

        return response()->json([
            'websocket' => $websocket,
            'traffic_receipt' => 1,
            'continuity_version' => 1, // compatibility with the previous bounded agent
            'offline_policy_version' => 1,
            'connection_limits' => ['enabled' => true, 'renew_batch' => [
                'version' => 1, 'max_items' => (bool) RuntimeSetting::get('connection_lease_batch_enable', true) ? 64 : 0,
            ]],
            'settings' => [
                'push_interval' => (int) RuntimeSetting::get('server_push_interval', 30),
                'pull_interval' => (int) RuntimeSetting::get('server_pull_interval', 60),
            ],
        ]);
    }

    public function config(Request $request): JsonResponse
    {
        /** @var ProxyServer|null $node */
        $node = $request->attributes->get('speedbox_node');
        abort_if(!$node, 422, 'node_id is required.');
        abort_if($node->warp_enabled && !in_array('warp-egress-v1', array_map('trim', explode(',', $request->header('X-Speedbox-Capabilities', ''))), true), 426, 'This node requires an agent supporting WARP egress.');
        $payload = $this->nodes->configFor($node);
        return $this->etag($request, $payload, "node-config-{$node->id}");
    }

    public function users(Request $request): JsonResponse
    {
        /** @var ProxyServer|null $node */
        $node = $request->attributes->get('speedbox_node');
        abort_if(!$node, 422, 'node_id is required.');
        \Illuminate\Support\Facades\Cache::put('speedbox:node:'.$node->id.':capabilities',
            array_map('trim', explode(',', $request->header('X-Speedbox-Capabilities', ''))), 600);
        $payload = ['users' => $this->nodes->usersFor($node)->values()];
        return $this->etag($request, $payload, "node-users-{$node->id}");
    }

    public function report(Request $request): JsonResponse
    {
        /** @var ProxyServer|null $node */
        $node = $request->attributes->get('speedbox_node');
        abort_if(!$node, 422, 'node_id is required.');
        $request->validate(['traffic_v2' => ['sometimes', 'nullable', 'array', 'max:50000']]);
        $rows = $request->input('traffic_v2') ?? [];
        $digest = hash_init('sha256');
        // Avoid building a wildcard rule set for every field of a large replay.
        $uint = static fn ($v) => (is_int($v) || is_string($v))
            && filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) !== false;
        foreach ($rows as $row) {
            abort_unless(is_array($row) && is_string($row['id'] ?? null)
                && preg_match('/^[a-f0-9]{32}$/D', $row['id']) && $uint($row['user_id'] ?? null)
                && $row['user_id'] > 0 && $uint($row['generation'] ?? null)
                && $uint($row['u'] ?? null) && $uint($row['d'] ?? null), 422, 'Invalid traffic row');
            if (isset($row['captured_at'])) {
                abort_unless($uint($row['captured_at']) && $row['captured_at'] > 0, 422, 'Invalid traffic timestamp');
            }
            if (isset($row['samples'])) {
                $at = $row['captured_at'] ?? 0;
                $samples = $row['samples'];
                abort_unless($at && is_array($samples) && count($samples) <= 60, 422, 'Invalid traffic samples');
                $u = $d = 0;
                foreach ($samples as $sample) {
                    abort_unless(is_array($sample) && array_is_list($sample) && count($sample) === 3
                        && $uint($sample[0]) && $uint($sample[1]) && $uint($sample[2])
                        && $sample[0] <= $at && intdiv((int) $sample[0], 60) === intdiv((int) $at, 60),
                        422, 'Invalid traffic sample');
                    $u += $sample[1];
                    $d += $sample[2];
                }
                abort_unless($u === (int) $row['u'] && $d === (int) $row['d'], 422, 'Sample total mismatch');
            }
            hash_update($digest, $row['id']);
        }
        $this->nodes->report($node, $request->only(['traffic', 'traffic_v2', 'alive', 'online', 'status', 'metrics']));
        // Only acknowledge after the accounting transaction commits.
        return response()->json(['data' => true] + ($rows ? ['traffic_receipt' => hash_final($digest)] : []));
    }

    public function connectionLease(Request $request, \App\Services\ConnectionAdmission $admission): JsonResponse
    {
        $node = $request->attributes->get('speedbox_node');
        abort_if(!$node, 422, 'node_id is required.');
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
            'source_ip' => ['required', 'ip'],
            'lease_id' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]+$/'],
            'operation' => ['required', 'in:acquire,renew,release'],
        ]);
        return response()->json($admission->handle($node, $data));
    }

    public function renewConnectionLeases(Request $request, \App\Services\ConnectionAdmission $admission): JsonResponse
    {
        $node = $request->attributes->get('speedbox_node');
        abort_if(!$node, 422, 'node_id is required.');
        abort_unless((bool) RuntimeSetting::get('connection_lease_batch_enable', true), 404);
        $data = $request->validate([
            'continuity' => ['sometimes', 'boolean'],
            'resume' => ['sometimes', 'boolean'],
            'leases' => ['required', 'array', 'min:1', 'max:64'],
            'leases.*' => ['required', 'array:user_id,source_ip,lease_id'],
            'leases.*.user_id' => ['required', 'integer', 'min:1'],
            'leases.*.source_ip' => ['required', 'ip'],
            'leases.*.lease_id' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]+$/D'],
        ]);
        $leases = $data['leases'];
        abort_unless(array_is_list($leases), 422, 'leases must be a list.');
        // Validate every identity before any write. Each item still takes the
        // existing account lock in its own transaction on the authenticated node.
        $seen = [];
        foreach ($leases as $lease) {
            $ip = inet_ntop(inet_pton($lease['source_ip']));
            if (str_starts_with($ip, '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $ip = substr($ip, 7);
            $key = (int) $lease['user_id'].'/'.$ip;
            abort_if(isset($seen[$key]), 422, 'Duplicate renewal identity.');
            $seen[$key] = true;
        }
        $results = [];
        foreach ($leases as $lease) {
            // Offline sessions can outlive the old lease. Re-admit under the
            // same account lock and device policy as an ordinary connection.
            $grant = $admission->handle($node, $lease + [
                'operation' => ($data['resume'] ?? false) ? 'acquire' : 'renew',
                'continuity' => (bool) ($data['continuity'] ?? false),
            ]);
            $results[] = [
                'user_id' => (int) $lease['user_id'], 'source_ip' => $lease['source_ip'], 'lease_id' => $lease['lease_id'],
                'allowed' => (bool) $grant['allowed'], 'ttl' => (int) ($grant['ttl'] ?? 0),
            ] + array_intersect_key($grant, ['continuity' => true, 'revoked' => true]);
        }
        return response()->json(['results' => $results]);
    }

    private function etag(Request $request, array $payload, string $prefix): JsonResponse
    {
        $etag = '"'.hash('sha256', $prefix.':'.json_encode($payload)).'"';
        if ($request->header('If-None-Match') === $etag) {
            return response()->json(null, 304)->header('ETag', $etag);
        }
        return response()->json($payload)->header('ETag', $etag);
    }
}

