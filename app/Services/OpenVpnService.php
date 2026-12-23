<?php

namespace App\Services;

use App\Models\{OpenVpnInstance, OpenVpnNode, OpenVpnProfile, VpnOperation};
use Illuminate\Support\{Collection, Str};
use Illuminate\Support\Facades\{Cache, DB};
use RuntimeException;
use Throwable;

final class OpenVpnService
{
    public function __construct(private readonly OpenVpnCertificates $certificates, private readonly OpenVpnRemote $remote)
    {
    }

    public function createAuthority(string $owner): array
    {
        return $this->certificates->issue('SpeedBox '.$owner, 'authority') + [
            'tls_key' => "-----BEGIN OpenVPN Static key V1-----\n".chunk_split(bin2hex(random_bytes(256)), 32, "\n")."-----END OpenVPN Static key V1-----\n",
        ];
    }

    public function nodeMaterial(OpenVpnInstance $pool, bool $tunneled): array
    {
        $material = $this->certificates->issue($pool->owner_id, 'server', $pool->pki) + ['token' => bin2hex(random_bytes(32))];
        if ($tunneled) {
            [$a,$b] = WireGuardService::keyPair();
            [$c,$d] = WireGuardService::keyPair();
            $material['link'] = ['entry' => ['key'=>$a,'public'=>$b], 'exit' => ['key'=>$c,'public'=>$d]];
        }
        return $material;
    }

    public static function activeAccount(object $user): bool
    {
        return !$user->banned && SubscriptionValidity::unexpired($user->expired_at) &&
            (int)$user->u + (int)$user->d < (int)$user->transfer_enable;
    }

    public static function deviceLimit(object $user): int
    {
        return max(1, min(16, (int) $user->device_limit));
    }

    public function profiles(object $user, bool $provision = true): Collection
    {
        if (!self::activeAccount($user)) return collect();
        $pool = OpenVpnInstance::find($user->openvpn_instance_id ?? null);
        if (!$pool || !$this->serving($pool)) return collect();
        $profiles = OpenVpnProfile::where('user_id', $user->id)->where('instance_id', $user->openvpn_instance_id)
            ->where('device', '<=', self::deviceLimit($user))->orderBy('device')->get();
        if ($provision && $profiles->count() < self::deviceLimit($user) && $pool->isReady()) {
            return $this->provision($user);
        }
        return $profiles;
    }

    private function serving(OpenVpnInstance $pool): bool
    {
        return $pool->enabled && !in_array($pool->status, ['deleting', 'stopped'], true)
            && $pool->nodes()->where('desired', true)->exists();
    }

    public function provision(object $user): Collection
    {
        return DB::transaction(function () use ($user) {
            $account = DB::table('v2_user')->where('id', $user->id)->lockForUpdate()->first();
            abort_unless($account && SubscriptionServiceType::of($account) === 'openvpn', 404);
            $account = VpnCountries::choose($account,(int)$user->openvpn_instance_id);
            $pool = OpenVpnInstance::findOrFail($account->openvpn_instance_id);
            $limit = self::deviceLimit($account);
            $profiles = OpenVpnProfile::where('user_id', $account->id)->where('instance_id', $pool->id)
                ->where('device', '<=', $limit)->orderBy('device')->get()->keyBy('device');
            for ($device = 1; $device <= $limit; $device++) {
                if (!$profiles->has($device)) {
                    $identity = (string) Str::uuid();
                    $profiles[$device] = OpenVpnProfile::create([
                        'user_id' => $account->id, 'instance_id' => $pool->id, 'device' => $device,
                        'identity' => $identity, 'material' => $this->certificates->issue($identity, 'client', $pool->pki),
                    ]);
                }
            }
            return $profiles->sortKeys()->values();
        }, 3);
    }

    public function rotate(object $user, int $id): void
    {
        DB::transaction(function () use ($user, $id) {
            $account = DB::table('v2_user')->where('id', $user->id)->lockForUpdate()->first();
            abort_unless($account && SubscriptionServiceType::of($account) === 'openvpn', 404);
            $profile = OpenVpnProfile::where('user_id', $account->id)->whereIn('instance_id', VpnCountries::ids($account))->findOrFail($id);
            abort_if($profile->device > self::deviceLimit($account), 422, 'ظرفیت این دستگاه در طرح فعلی وجود ندارد.');
            $identity = (string) Str::uuid();
            $pool = OpenVpnInstance::findOrFail($profile->instance_id);
            $profile->update(['identity' => $identity, 'material' => $this->certificates->issue($identity, 'client', $pool->pki)]);
        }, 3);
    }

    public function profileFile(object $user, OpenVpnProfile $profile)
    {
        return response($this->configuration($user, $profile), 200, [
            'Content-Type' => 'application/x-openvpn-profile',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($user, $profile).'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function filename(object $user, OpenVpnProfile $profile): string
    {
        return VpnCountries::filename($user, (int)$profile->instance_id, (int)$profile->device, 'ovpn');
    }

    public function configuration(object $user, OpenVpnProfile $profile): string
    {
        abort_unless((int) $profile->user_id === (int) $user->id && in_array((int)$profile->instance_id,VpnCountries::ids($user),true), 404);
        abort_unless(self::activeAccount($user) && $profile->device <= self::deviceLimit($user), 403, 'این پروفایل اتصال فعال نیست.');
        $pool = OpenVpnInstance::findOrFail($profile->instance_id);
        abort_unless($this->serving($pool), 403);
        $proto = $pool->protocol === 'tcp' ? 'tcp-client' : 'udp';
        $hosts = array_filter([$pool->endpoint_host, $pool->backup_host]);
        $remote = implode("\n", array_map(fn ($host) => "remote $host {$pool->port} $proto", $hosts));
        return "client\ndev tun\n$remote\nnobind\npersist-key\npersist-tun\nremote-cert-tls server\n"
            ."verify-x509-name {$pool->owner_id} name\nconnect-retry-max 3\nverb 3\n"
            ."<ca>\n".$pool->pki['cert']."</ca>\n<cert>\n".$profile->material['cert']."</cert>\n"
            ."<key>\n".$profile->material['key']."</key>\n<tls-crypt>\n".$pool->pki['tls_key']."</tls-crypt>\n";
    }

    public function synchronize(int $id): void
    {
        $lock = Cache::lock('openvpn:sync:'.$id, 1100);
        if (!$lock->get()) throw new RuntimeException('عملیات OpenVPN دیگری در حال اجراست.');
        $pool = null;
        $operation = null;
        try {
            $pool = OpenVpnInstance::with('nodes.server', 'nodes.ingress')->findOrFail($id);
            if (VpnOperation::transferPending('openvpn', $id)) return;
            $operation = VpnOperation::start('openvpn', $id);
            if (!$operation) return;
            $deleting = $operation->action === 'delete';
            if ($deleting) $this->assertUnused($pool->id);
            $operation->recordProgress(15, 'بررسی مقصدها و آماده‌سازی سرویس.');
            $nodes = $pool->nodes->sortByDesc('desired')->values();
            if ($deleting) {
                $cleanup = new VpnCleanup('openvpn', $id);
                $this->remote->withinBudget(700, function () use ($pool, $operation, $nodes, $cleanup) {
                    foreach ($nodes as $n => $node) {
                        $operation->recordProgress(20 + (int)(70 * $n / max(1, $nodes->count())), 'پاک‌سازی مقصد '.($n + 1));
                        $cleanup->node($pool, $node);
                    }
                });
                DB::transaction(function () use ($pool, $cleanup, $operation) {
                    $current = OpenVpnInstance::whereKey($pool->id)->lockForUpdate()->firstOrFail();
                    $this->assertUnused($current->id);
                    app(VpnServiceRetirement::class)->retire('openvpn', (int) $current->id);
                    $current->nodes()->delete();
                    $current->delete();
                    $operation->recordProgress(100, 'OpenVPN از پنل حذف شد.'.$cleanup->save(), 'succeeded');
                });
                return;
            } else {
                $this->remote->withinBudget(970, function () use ($pool,$operation,$nodes) {
                    foreach ($nodes as $n => $node) {
                        $action = !$node->desired ? 'remove' : ($pool->enabled ? 'install' : 'stop');
                        $operation->recordProgress(20 + (int) (70 * $n / max(1, $nodes->count())), "اعمال عملیات روی مقصد ".($n + 1).".");
                        $this->configureNode($pool, $node, $action);
                        if ($action === 'remove') $node->delete();
                    }
                });
                $pool->update(['status' => $pool->enabled ? 'ready' : 'stopped', 'last_synced_at' => now(), 'last_error' => null]);
            }
            $operation->recordProgress(100, 'عملیات OpenVPN با موفقیت تکمیل شد.', 'succeeded');
        } catch (Throwable $e) {
            $operation?->fail($e->getMessage());
            $pool?->update(['status' => 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 900)]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    public function transferDestinations(int $id): void
    {
        $lock = Cache::lock('openvpn:sync:'.$id, 1100);
        if (!$lock->get()) throw new RuntimeException('عملیات OpenVPN دیگری در حال اجراست.');
        try {
            $operation = $this->destinationTransfer($id);
            if (!$operation) return;
            $pool = OpenVpnInstance::with('nodes.server', 'nodes.ingress')->findOrFail($id);
            $context = $operation->transfer_context;
            $source = $pool->nodes->whereIn('id', $context['source']);
            $target = $pool->nodes->whereIn('id', $context['target']);
            $added = $target->whereNotIn('id', $context['source']);
            $retired = $source->whereNotIn('id', $context['target']);
            $started = $operation->status === 'running';
            try {
                if ($started) throw new RuntimeException('انتقال در اجرای قبلی قطع شد.');
                $operation->recordProgress(15, 'آماده‌سازی مقصدهای جدید OpenVPN.');
                $this->remote->withinBudget(690, function () use ($operation, $pool, &$context, $added, $retired, $target) {
                    $oldHosts = $retired->flatMap(fn ($node) => [$node->managed_server_id, $node->ingress_server_id])->filter()->all();
                    $blocked = $added->filter(fn ($node) => array_intersect($oldHosts, array_filter([$node->managed_server_id, $node->ingress_server_id])));
                    $cleanup = new VpnCleanup('openvpn', $pool->id);
                    if ($pool->enabled) {
                        foreach ($added->diff($blocked) as $node) $this->configureNode($pool, $node, 'install');
                    }
                    $operation->recordProgress(50, 'توقف مقصدهای قبلی و ثبت نشست‌ها.');
                    foreach ($retired as $node) {
                        $offline = $this->stopRetiringNode($pool, $node);
                        if (!$offline) continue;
                        $context['offline_parts'][$node->id] = $offline;
                        if (isset($offline['exit'])) $context['unreachable_nodes'][] = $node->id;
                        $operation->update(['transfer_context' => $context]);
                        $operation->recordProgress(50, 'بخشی از مسیر قبلی قطع است. انتقال با اطلاعات پنل ادامه دارد.');
                    }
                    if ($pool->enabled) {
                        foreach ($blocked as $node) $this->configureNode($pool, $node, 'install');
                    }
                    foreach ($retired as $node) {
                        $cleanup->node($pool, $node, $context['offline_parts'][$node->id] ?? []);
                    }
                    DB::transaction(function () use ($pool, $operation, $retired, $context, $target, $cleanup) {
                        // Only the nodes being detached lose authority. Fence runtime callbacks
                        // under the same row locks used by OpenVpnRuntimeController.
                        OpenVpnNode::whereIn('id', $retired->modelKeys())->lockForUpdate()->get();
                        $sessions = DB::table('speedbox_openvpn_sessions')->whereIn('node_id', $retired->modelKeys())
                            ->whereNull('closed_at');
                        if ((clone $sessions)->whereNotIn('node_id', $context['unreachable_nodes'] ?? [])
                            ->where('durable', true)->lockForUpdate()->first()) {
                            throw new RuntimeException('تسویه و توقف نشست‌های مقصد قبلی OpenVPN هنوز تأیید نشده است.');
                        }
                        $sessions->update(['closed_at' => time(), 'expires_at' => time()]);
                        $warning = $cleanup->save();
                        $pool->nodes()->whereIn('id', $retired->modelKeys())->delete();
                        $pool->nodes()->whereIn('id', $context['target'])->update(['desired' => true, 'last_seen_at' => $pool->enabled ? now() : null]);
                        $pool->update(['status' => $pool->enabled ? 'ready' : 'stopped', 'last_error' => null, 'last_synced_at' => now()]);
                        $edges = $target->map(fn ($node) => ($node->ingress ?: $node->server)->host)->implode('، ');
                        $operation->recordProgress(100, 'مقصدها آماده‌اند. بررسی کنید دامنه و پورت اتصال به مقصدهای جدید می‌رسند: '.$edges.$warning, 'succeeded');
                        $operation->update(['transfer_context' => ['dns' => [
                            'domains' => array_values(array_filter([$pool->endpoint_host, $pool->backup_host])),
                            'hosts' => $target->map(fn ($node) => ($node->ingress ?: $node->server)->host)->values()->all(),
                        ]]]);
                    });
                });
            } catch (Throwable $error) {
                if ($operation->refresh()->status === 'succeeded') return;
                $this->remote->withinBudget(275, function () use ($pool, $operation, $added, $retired, $error, $context) {
                    $operation->recordProgress(85, 'بازگرداندن مقصدهای قبلی OpenVPN.');
                    foreach ($added as $node) $this->configureNode($pool, $node, 'remove');
                    if ($pool->enabled) {
                        $unavailable = array_merge($context['unreachable_nodes'] ?? [], array_keys($context['offline_parts'] ?? []));
                        foreach ($retired->whereNotIn('id', $unavailable) as $node) {
                            $this->configureNode($pool, $node, 'install');
                        }
                    }
                    DB::transaction(function () use ($pool, $operation, $added, $error) {
                        $pool->nodes()->whereIn('id', $added->modelKeys())->delete();
                        $operation->fail('انتقال مقصدها کامل نشد. '.$error->getMessage());
                        $operation->update(['transfer_context' => null]);
                    });
                });
            }
        } finally {
            $lock->release();
        }
    }

    private function destinationTransfer(int $id): ?VpnOperation
    {
        return VpnOperation::where('service_type', 'openvpn')->where('instance_id', $id)
            ->where('action', 'transfer')->whereIn('status', ['queued', 'running'])->latest('id')->first();
    }

    public function markTransferInterrupted(int $id): void
    {
        $operation = $this->destinationTransfer($id);
        $operation?->recordProgress($operation->progress, 'بازیابی خودکار تکمیل نشد. وضعیت مقصدها باید بررسی شود.', 'running');
    }

    public function assertUnused(int $id): void
    {
        app(VpnServiceRetirement::class)->assertDeletable('openvpn', $id);
    }

    private function stopRetiringNode(OpenVpnInstance $pool, OpenVpnNode $node): array
    {
        $policy = ['owner' => $pool->owner_id, 'id' => $node->id, 'port' => $pool->port,
            'protocol' => $pool->protocol, 'network' => $node->network, 'dns' => $pool->dns];
        $offline = [];
        foreach (array_filter(['exit' => $node->server, 'entry' => $node->ingress]) as $side => $server) {
            try {
                if ($side === 'exit') $this->remote->request($server, 'stop', $policy);
                if ($node->ingress_server_id) $this->remote->request($server, 'stop_link', $policy + ['side' => $side]);
            } catch (RuntimeException $error) {
                if (!VpnTransferService::sourceConnectionUnavailable($error)) throw $error;
                $offline[$side] = true;
            }
        }
        return $offline;
    }

    private function configureNode(OpenVpnInstance $pool, OpenVpnNode $node, string $action): void
    {
        $server = $node->server;
        if (!$server || ($node->ingress_server_id && !$node->ingress)) throw new RuntimeException('سرور مدیریت‌شدهٔ OpenVPN در دسترس نیست.');
        $policy = ['owner' => $pool->owner_id, 'id' => $node->id, 'port' => $pool->port,
            'protocol' => $pool->protocol, 'network' => $node->network, 'dns' => $pool->dns];
        $link = $node->material['link'] ?? null;
        $servers = ['exit' => $server, 'entry' => $node->ingress];
        $applyLink = function (string $operation) use ($servers, $policy, $node, $server, $link): void {
            foreach ($servers as $side => $host) {
                if (!$link || !$host || ($operation === 'check' && $side !== 'entry')) continue;
                $this->remote->request($host, $operation.'_link', $policy + [
                    'side' => $side, 'link_network' => $node->link_network, 'link_port' => $node->link_port,
                    'foreign_host' => $server->host, 'key' => $link[$side]['key'],
                    'peer' => $link[$side === 'entry' ? 'exit' : 'entry']['public'],
                ]);
            }
        };
        if ($action === 'install') $applyLink('install');
        $callback = rtrim((string) config('app.url'), '/').'/api/openvpn/runtime/'.$node->id;
        if ($action === 'install' && !str_starts_with($callback, 'https://')) throw new RuntimeException('APP_URL پنل برای OpenVPN باید HTTPS باشد.');
        $this->remote->request($server, $action, $policy + ($action === 'install' ? [
            'cert' => $node->material['cert'], 'key' => $node->material['key'], 'token' => $node->material['token'],
            'ca' => $pool->pki['cert'], 'tls_key' => $pool->pki['tls_key'], 'callback' => $callback,
            // Same secret on this pool's exits, independent of the client-visible tls-crypt key.
            'session_key' => "-----BEGIN OpenVPN auth-token server key-----\n"
                .chunk_split(base64_encode(hash_hkdf('sha256', $pool->pki['key'], 128,
                    'SpeedBox/OpenVPN/session/v1/'.$pool->owner_id)), 64, "\n")
                ."-----END OpenVPN auth-token server key-----\n",
            'link_network' => $node->link_network,
        ] : []));
        if ($action === 'install') {
            $applyLink('check');
        } else {
            $applyLink($action);
            $node->update(['last_seen_at' => null]);
        }
    }
}
