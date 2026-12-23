<?php

namespace App\Services;

use App\Jobs\SyncSmartDns;
use App\Models\{ManagedServer, SmartDnsInstance};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

final class SmartDnsProxyPilot
{
    public const TABLE = 'speedbox_smart_dns_proxy_pilots';
    private const LEASE = 150;

    public function __construct(private readonly ManagedVpnHost $remote, private readonly SmartDnsLab $lab, private readonly SmartDnsService $dns)
    {
    }

    public function state(): array
    {
        $enabled = $this->enabled();
        return ['available' => $enabled, 'pilots' => $enabled ? DB::table(self::TABLE)->orderByDesc('expires_at')->limit(30)->get()->map(function ($row) {
            $plan = $this->plan($row);
            return ['service_id' => (int) $row->service_id, 'server_id' => (int) $row->proxy_server_id,
                'state' => $row->expires_at <= time() && $row->enabled ? 'expired' : $row->state,
                'expires_at' => (int) $row->expires_at, 'last_checked_at' => $row->last_applied_at,
                'domain' => $plan['domain'], 'asn' => $plan['asn'], 'mode' => $plan['mode'], 'enabled' => (bool) $row->enabled,
                'reason' => $plan['stop_reason'] ?? null, 'placement' => $plan['placement'] ?? 'standalone'];
        })->all() : []];
    }

    public function arm(array $data, bool $singleComparison = false): array
    {
        abort_unless($this->enabled(), 404);
        $sample = $this->lab->pilotSample($data['session'], $data['sample']);
        $service = SmartDnsInstance::with('ingress')->findOrFail($sample['service_id']);
        if (!empty($data['comparison'])) {
            $old = DB::table(self::TABLE)->where('service_id', $service->id)->where('enabled', true)->where('expires_at', '>', time())->first();
            if ($old && ($this->plan($old)['comparison'] ?? null) === $data['comparison']) return ['state' => $old->state, 'revision' => $old->revision];
        }
        $gamingReview = SmartDnsGaming::selected($service->id);
        if ((!empty($sample['qa_session']) && $gamingReview) || !empty(SmartDnsGaming::qaScope($service->id)['participants'])) {
            $this->reject('نشست QA از مسیر عملیاتی و پایلوت تک‌اشتراک جداست.');
        }
        if ((!$gamingReview && !SmartDnsGaming::qaOnly($service->id)) || ($gamingReview && ($data['mode'] !== 'reviewed' || empty($sample['network_scope'])
            || !app(SmartDnsGaming::class)->reviewable($sample['name'], $sample)))) {
            $this->reject('این سرویس فقط آزمون بررسی‌شدهٔ یک مقصد اختصاصی Gaming را می‌پذیرد.');
        }
        $placement = $this->placement($service);
        $entry = $placement['entry'] ?? null;
        $grant = $entry ? $this->dns->proxyGrant($entry, $sample['subject']) : null;
        if (!$entry || !$grant || !$entry->isReady() || $sample['host_id'] !== (int) $entry->id) {
            $this->reject('ورودی Smart DNS خودکار، IPv4 ثبت‌شده و مسیر معتبر همین سرویس برای پایلوت لازم است.');
        }
        if (!$this->entryPort($entry)) $this->reject('پورت TCP/443 ورودی برای سرویس یا تونل دیگری رزرو شده است.');
        if (in_array($sample['name'], [$entry->doh_host, $service->doh_host], true)) {
            $this->reject('نام دقیق پایلوت با دامنهٔ DoH و ثبت IP این سرویس مشترک است. برای آزمون نام دیگری انتخاب کنید.');
        }
        $targets = $this->destinations($sample['destinations'], $grant['ip']);
        if (!$gamingReview) {
            $qa = SmartDnsGaming::qaScope($service->id);
            if (!$qa || $qa['domain'] !== $sample['name'] || array_diff($targets, $qa['targets'])) $this->reject('مقصد خارج از محدودهٔ تأییدشدهٔ QA است.');
        }
        if (!$targets || $entry->dns_primary === $grant['ip']) $this->reject('پرسش انتخاب‌شده مقصد عمومی مناسب برای پایلوت ندارد.');
        if ($data['mode'] === 'reviewed' && !$singleComparison && !$this->hasRepeatedDeviceFailure($sample)) {
            $this->reject('برای پایلوت عملی یک دامنه، دست‌کم دو تنظیم متفاوت DNS با شکست تکرارشونده روی دستگاه و همان ASN ثبت کنید.');
        }
        $configuration = ['managed' => true, 'comparison' => $data['comparison'] ?? null, 'subject' => $sample['subject'], 'owner' => $service->owner_id,
            'generation' => $grant['generation'], 'capture_binding' => $sample['capture_binding'] ?? null, 'source_hash' => hash('sha256', inet_pton($grant['ip'])), 'domain' => $sample['name'], 'asn' => $sample['asn'],
            'targets' => $targets, 'mode' => $data['mode'], 'placement' => $placement['route'] ? 'tunnel' : 'local',
            'hosts' => $this->hosts($placement), 'phase' => $sample['phase'], 'scenario' => $sample['scenario'], 'started_at' => time(),
            'network_scope' => $sample['network_scope'] ?? null, 'gaming_review' => $gamingReview, 'single_comparison' => $singleComparison,
            'gaming_identity' => $sample['gaming_identity'] ?? null];
        $revision = bin2hex(random_bytes(16));
        $expires = min($grant['expires'], time() + (int) $data['minutes'] * 60);
        if ($id = $configuration['comparison'] ?? null) {
            $deadline = DB::table(SmartDnsComparison::TABLE)->where('id', $id)->where('service_id', $service->id)->value('expires_at');
            if (!$deadline || $deadline <= time()) $this->reject('مهلت مقایسه پایان یافته است.');
            $expires = min($expires, $deadline);
        }
        DB::transaction(function () use ($service, $configuration, $revision, $expires) {
            SmartDnsInstance::whereKey($service->id)->lockForUpdate()->firstOrFail();
            $previous = DB::table(self::TABLE)->where('service_id', $service->id)->first();
            if ($previous && $previous->state !== 'stopped') $this->reject('ابتدا پایلوت قبلی را متوقف کنید.');
            $this->releaseStoppedHost((int) $service->managed_server_id, (int) $service->id);
            DB::table(self::TABLE)->updateOrInsert(['service_id' => $service->id], ['proxy_server_id' => $service->managed_server_id,
                'configuration' => json_encode($configuration, JSON_THROW_ON_ERROR), 'revision' => $revision,
                'expires_at' => $expires, 'enabled' => true, 'state' => 'queued', 'last_applied_at' => null]);
            SyncSmartDns::dispatch($service->id)->afterCommit();
        }, 3);
        return ['state' => 'queued', 'expires_at' => $expires, 'revision' => $revision];
    }

    public function stop(int $service): array
    {
        abort_unless($this->enabled(), 404);
        $row = DB::table(self::TABLE)->where('service_id', $service)->first();
        abort_if(!$row, 404);
        return $this->revoke($row, $this->plan($row), 'operator');
    }

    public function stopRevision(int $service, string $revision): void
    {
        $row = DB::table(self::TABLE)->where('service_id', $service)->where('revision', $revision)->where('enabled', true)->first();
        if ($row) $this->revoke($row, $this->plan($row), 'comparison_finished');
    }

    public function status(int $service): array
    {
        abort_unless($this->enabled(), 404);
        $row = DB::table(self::TABLE)->where('service_id', $service)->first();
        abort_if(!$row, 404);
        $plan = $this->plan($row);
        if (!$row->enabled || empty($plan['managed'])) return ['proxy' => ['state' => $row->state]];
        $instance = SmartDnsInstance::with('ingress')->find($service);
        $placement = $instance ? $this->placement($instance) : null;
        if (!$placement) return ['proxy' => ['state' => 'proxy_service_topology_unavailable']];
        $result = [];
        foreach ($this->hosts($placement) as $role => $host) {
            try {
                $result[$role] = $this->request($host, 'proxy_status', $row->revision)['proxy'];
            } catch (\RuntimeException | \JsonException $error) {
                $result[$role] = ['state' => $this->error($error)];
            }
        }
        return ['proxy' => $result['entry'] + ['exit' => $result['exit'] ?? null]];
    }

    public static function pendingSync(): \Illuminate\Database\Query\Builder
    {
        // Retiring pilots still need remote cleanup.
        return DB::table(self::TABLE)->where('state', '!=', 'stopped');
    }

    public function synchronize(): array
    {
        if (!Schema::hasTable(self::TABLE)) return ['processed' => 0];
        $processed = 0;
        foreach (self::pendingSync()->orderBy('last_applied_at')->orderBy('service_id')->limit(8)->get() as $row) {
            $processed++;
            $plan = $this->plan($row);
            if ($id = $plan['comparison'] ?? null) {
                $comparison = DB::table(SmartDnsComparison::TABLE)->where('id', $id)->where('service_id', $row->service_id)->first();
                if (!$comparison || $comparison->expires_at <= time() || $comparison->step >= (!empty($plan['single_comparison']) ? 2 : 4)) {
                    $this->revoke($row, $plan, 'comparison_finished');
                    continue;
                }
            }
            if (empty($plan['managed'])) {
                $this->revoke($row, $plan, 'standalone_retired');
                continue;
            }
            if (!$this->enabled() || !$row->enabled || $row->expires_at <= time()) {
                $this->revoke($row, $plan, $plan['stop_reason'] ?? 'expired');
                continue;
            }
            $service = SmartDnsInstance::with('ingress')->find($row->service_id);
            $placement = $service ? $this->placement($service) : null;
            // A transient mapping repair leaves the stored pilot in place. Both live leases fail closed.
            if ($service?->enabled && !$placement && !empty($service->configuration['managed_tunnel'])) {
                $this->update($row, ['state' => 'waiting_for_mapping', 'last_applied_at' => time()]);
                continue;
            }
            $grant = $placement ? $this->dns->proxyGrant($placement['entry'], $plan['subject']) : null;
            if (!$this->sameGrant($plan, $grant)) {
                $this->revoke($row, $plan, 'grant_or_service_changed');
                continue;
            }
            if ($plan['mode'] === 'reviewed' && empty($plan['single_comparison']) && $this->directRecovered($row, $plan)) {
                $this->revoke($row, $plan, 'direct_recovered');
                continue;
            }
            $live = $this->hosts($placement);
            $last = $plan['hosts'];
            if ($live !== $last) {
                foreach (array_diff_key($this->hostKeys($last), $this->hostKeys($live)) as $host) {
                    try {
                        $this->request($host, 'proxy_revoke', $row->revision);
                    } catch (\RuntimeException | \JsonException) {
                        // The old placement loses its short lease even if SSH is unavailable.
                    }
                }
                $plan['hosts'] = $live;
                $plan['placement'] = $placement['route'] ? 'tunnel' : 'local';
            }
            DB::table(self::TABLE)->where('revision', $row->revision)->where('enabled', true)
                ->update(['state' => 'scheduled', 'last_applied_at' => time(),
                    'configuration' => json_encode($plan, JSON_THROW_ON_ERROR)]);
        }
        return compact('processed');
    }

    public function runtime(SmartDnsInstance $service, SmartDnsInstance $instance): ?array
    {
        if (!$this->enabled() || !$service->enabled) return null;
        $row = DB::table(self::TABLE)->where('service_id', $service->id)->where('enabled', true)
            ->where('expires_at', '>', time())->first();
        if (!$row) return null;
        $plan = $this->plan($row);
        if (empty($plan['managed'])) return null;
        $gamingTrial = null;
        $selected = SmartDnsGaming::selected($service->id);
        if ((!$selected && !SmartDnsGaming::qaOnly($service->id)) || (!empty($plan['gaming_review']) && !$selected)) return null;
        if ($selected) {
            $gaming = app(SmartDnsGaming::class);
            if ($plan['mode'] !== 'reviewed' || empty($plan['network_scope']) || $gaming->paused($service->id)
                || !($gamingTrial = $gaming->reviewable($plan['domain'], $plan))) return null;
        }
        $placement = $this->placement($service);
        if (!$placement) return null;
        $entry = $placement['entry'];
        if (!$this->entryPort($entry)) return null;
        if ((int) $instance->id === (int) $entry->id && (int) $instance->managed_server_id === (int) $entry->managed_server_id) {
            $role = $placement['route'] ? 'ingress' : 'local';
        } elseif ($placement['route'] && (int) $instance->id === (int) $service->id
                && (int) $instance->managed_server_id === (int) $service->managed_server_id) {
            $role = 'egress';
        } else {
            return null;
        }
        if (in_array($plan['domain'], [$entry->doh_host, $service->doh_host], true)) return null;
        $grant = $this->dns->proxyGrant($entry, $plan['subject']);
        if (!$this->sameGrant($plan, $grant)) return null;
        if ($gamingTrial && $plan['network_scope'] !== SmartDnsGaming::network($service->id, $grant['ip'])) return null;
        $targets = $this->destinations($plan['targets'], $grant['ip']);
        if (!$targets) return null;
        $qa = $selected ? null : SmartDnsGaming::qaScope($service->id);
        if (!$selected && (!$qa || !empty($qa['participants']) || $qa['domain'] !== $plan['domain'] || array_diff($targets, $qa['targets']))) return null;
        $scope = json_encode([$row->revision, $this->hosts($placement), $placement['route'], $entry->dns_primary,
            $service->dns_primary, $service->doh_host, $service->doh_port, $gamingTrial], JSON_THROW_ON_ERROR);
        $policy = ['pilot' => $row->revision, 'revision' => substr(hash('sha256', $scope), 0, 32), 'role' => $role,
            'domain' => $plan['domain'], 'generation' => $grant['generation'], 'key' => hash_hmac('sha256', 'smartdns-proxy-relay-v2:'.$scope, (string) config('app.key')),
            'until' => min((int) $row->expires_at, $grant['verified_until'], $qa['until'] ?? PHP_INT_MAX,
                $gamingTrial ? app(SmartDnsKnowledge::class)->reviewUntil($plan['domain']) : PHP_INT_MAX, time() + self::LEASE)];
        if ($role !== 'egress') $policy += ['listen' => $entry->dns_primary, 'source' => $grant['ip'], 'asn' => $plan['asn'], 'subject' => $plan['subject']];
        $policy['targets'] = $targets;
        if ($gamingTrial) $policy['gaming_trial'] = $gamingTrial;
        return $policy;
    }

    public function destinations(array $values, ?string $source, ?array $infrastructure = null): array
    {
        $targets = array_unique(array_filter(array_map(self::publicV4(...), $values)));
        $infrastructure = $infrastructure ?? $this->infrastructure();
        if ($source) $infrastructure[] = $source;
        return array_slice(array_values(array_diff($targets, $infrastructure)), 0, 3);
    }

    public function infrastructure(): array
    {
        return ManagedServer::pluck('host')->merge(SmartDnsInstance::pluck('dns_primary'))
            ->merge(SmartDnsInstance::pluck('dns_secondary'))->filter()->all();
    }

    private function enabled(): bool
    {
        return (bool) config('smartdns.allow_proxy_pilot') && Schema::hasTable(self::TABLE);
    }

    public function placement(SmartDnsInstance $service): ?array
    {
        $entry = $service->ingress ?? $service;
        $configuration = $entry->configuration ?? [];
        if (!$service->enabled || !self::publicV4($entry->dns_primary) || !array_key_exists('upstream', $configuration) || $configuration['upstream'] !== null
                || !array_key_exists('upstream', $service->configuration ?? []) || $service->configuration['upstream'] !== null) return null;
        $route = null;
        if ($service->ingress_instance_id) {
            if ((int) $entry->id === (int) $service->id || !($entry->configuration['managed_ingress'] ?? false)) return null;
            $route = app(SmartDnsTunnel::class)->proxyMapping($service, $entry);
            if (!$route) return null;
        } elseif (!empty($service->configuration['managed_ingress'])) {
            return null;
        }
        return ['entry' => $entry, 'exit' => $route ? $service : null, 'route' => $route];
    }

    private function hosts(array $placement): array
    {
        $hosts = [];
        foreach (['entry', 'exit'] as $role) {
            if ($node = $placement[$role]) $hosts[$role] = ['server' => (int) $node->managed_server_id, 'owner' => $node->owner_id];
        }
        return $hosts;
    }

    private function hostKeys(array $hosts): array
    {
        $result = [];
        foreach ($hosts as $host) $result[$host['server'].'|'.$host['owner']] = $host;
        return $result;
    }

    private function sameGrant(array $plan, ?array $grant): bool
    {
        return $grant && ($plan['generation'] ?? null) === $grant['generation'] && hash('sha256', inet_pton($grant['ip'])) === $plan['source_hash'];
    }

    public function entryPort(SmartDnsInstance $entry): bool
    {
        $server = $entry->server;
        if (!$server || in_array(443, app(TunnelManager::class)->reservedPorts($server, includeForwardTargets: false), true)) return false;
        // These TCP services may be stopped temporarily while their panel reservation survives.
        if (Schema::hasTable('speedbox_anyconnect_instances') && DB::table('speedbox_anyconnect_instances')
            ->where(fn ($q) => $q->where('managed_server_id', $server->id)->where('listen_port', 443))
            ->orWhere(fn ($q) => $q->where('ingress_server_id', $server->id)->where('endpoint_port', 443))->exists()) return false;
        if (Schema::hasTable('speedbox_outline_instances') && DB::table('speedbox_outline_instances')
            ->where('managed_server_id', $server->id)->where('port', 443)->exists()) return false;
        return !Schema::hasTable('speedbox_openvpn_nodes') || !\App\Models\OpenVpnNode::where(
            fn ($q) => $q->where('managed_server_id', $server->id)->orWhere('ingress_server_id', $server->id))
            ->whereHas('instance', fn ($q) => $q->where('protocol', 'tcp')->where('port', 443))->exists();
    }

    private function request(array $host, string $action, string $pilot): array
    {
        $server = ManagedServer::find($host['server']);
        if (!$server) throw new \RuntimeException('proxy_managed_server_missing');
        $payload = ['owner' => $host['owner'], $action === 'proxy_retire_standalone' ? 'revision' : 'pilot' => $pilot];
        return $this->remote->withinBudget(12, fn () => $this->remote->request('smartdns', $server, $action, $payload));
    }

    private function revoke(object $row, array $plan, string $reason): array
    {
        $managed = !empty($plan['managed']);
        $first = !isset($plan['stopping_at']);
        $plan += ['stop_reason' => $reason, 'stopping_at' => time()];
        $this->update($row, ['enabled' => false, 'state' => 'stopping', 'last_applied_at' => time(),
            'configuration' => json_encode($plan, JSON_THROW_ON_ERROR)]);
        $hosts = $plan['hosts'] ?? [['server' => (int) $row->proxy_server_id, 'owner' => $plan['owner']]];
        if ($managed && ($service = SmartDnsInstance::with('ingress')->find($row->service_id)) && ($placement = $this->placement($service))) {
            $hosts = array_merge($this->hostKeys($hosts), $this->hostKeys($this->hosts($placement)));
        }
        $pending = false;
        foreach ($hosts as $host) {
            try {
                $this->request($host, $managed ? 'proxy_revoke' : 'proxy_retire_standalone', $row->revision);
            } catch (\RuntimeException | \JsonException) {
                $pending = true;
            }
        }
        if ($first && $managed && SmartDnsInstance::whereKey($row->service_id)->exists()) SyncSmartDns::dispatch((int) $row->service_id);
        $state = $pending && $plan['stopping_at'] + self::LEASE + 10 > time() ? 'stopping' : 'stopped';
        $this->update($row, compact('state'));
        return compact('state');
    }

    private function releaseStoppedHost(int $server, int $service): void
    {
        $uses = DB::table(self::TABLE)->where('proxy_server_id', $server)->where('service_id', '!=', $service);
        if ((clone $uses)->where('state', '!=', 'stopped')->exists()) $this->reject('درگاه قبلی روی همین میزبان هنوز در حال جمع‌آوری است.');
        $uses->where('state', 'stopped')->delete();
    }

    private function directRecovered(object $row, array $plan): bool
    {
        $sessions = [];
        $trials = DB::table(SmartDnsRuleBank::TRIALS.' as trials')->join(SmartDnsLab::SESSIONS.' as lab', 'trials.session_id', '=', 'lab.id')
            ->where('trials.service_id', $row->service_id)->where('lab.subject', $plan['subject'])
            ->where('trials.observation->name', $plan['domain'])->where('trials.observation->phase', $plan['phase'])
            ->where('trials.recorded_at', '>=', $plan['started_at'])->orderByDesc('trials.id')->limit(60)
            ->get(['trials.session_id', 'trials.observation', 'trials.recorded_at']);
        foreach ($trials as $trial) {
            $sample = json_decode($trial->observation, true, flags: JSON_THROW_ON_ERROR);
            if ($sample['name'] === $plan['domain'] && $sample['type'] === 'A' && $sample['asn'] === $plan['asn']
                && $sample['scenario'] === $plan['scenario'] && $sample['phase'] === $plan['phase'] && $sample['method'] === 'device'
                && empty($sample['proxy']) && !empty($sample['forced_direct']) && $sample['same_network'] && $sample['attempts'] >= 3
                && (empty($plan['gaming_review']) || (($sample['capture_binding'] ?? null) === $plan['capture_binding']
                    && ($sample['network_scope'] ?? null) === $plan['network_scope']))
                && $sample['attempts'] === $sample['successes']) $sessions[$trial->session_id] = (int) $trial->recorded_at;
        }
        return count($sessions) >= 2 && (empty($plan['gaming_review']) || max($sessions) - min($sessions) >= 30);
    }

    private function hasRepeatedDeviceFailure(array $sample): bool
    {
        $variants = [];
        $sessions = [];
        $rows = DB::table(SmartDnsRuleBank::TRIALS)->where('service_id', $sample['service_id'])
            ->where('observation->name', $sample['name'])->where('observation->phase', $sample['phase'])
            ->where('recorded_at', '>', time() - SmartDnsGamingEvidence::PAIR_SECONDS)->orderByDesc('id')->limit(160)->get();
        foreach ($rows as $row) {
            $trial = json_decode($row->observation, true, flags: JSON_THROW_ON_ERROR);
            if ($trial['name'] !== $sample['name'] || $trial['asn'] !== $sample['asn'] || $trial['type'] !== 'A'
                || $trial['scenario'] !== $sample['scenario'] || $trial['phase'] !== $sample['phase'] || $trial['method'] !== 'device'
                || ($trial['gaming_identity'] ?? null) !== ($sample['gaming_identity'] ?? null)
                || empty($trial['same_network']) || empty($trial['forced_direct']) || !empty($trial['proxy']) || $trial['attempts'] < 2) continue;
            if (!empty($sample['network_scope']) && (($trial['network_scope'] ?? null) !== $sample['network_scope']
                || empty($sample['capture_binding']) || $sample['capture_binding'] !== ($trial['capture_binding'] ?? null)
                || empty($trial['isolated']) || !empty($trial['shared']) || !empty($trial['aliased']) || $trial['attempts'] < 3)) continue;
            if ($trial['successes'] * 10 >= $trial['attempts'] * 9) return false;
            if ($trial['successes'] * 2 > $trial['attempts'] || !in_array($trial['failure'], ['transport', 'service'], true)) continue;
            $sessions[$row->session_id] = true;
            $variants[implode('|', [$trial['resolver'], $trial['route'], (int) $trial['ecs']])] = true;
        }
        return count($variants) >= 2 && count($sessions) >= 2;
    }

    private function update(object $row, array $fields): void
    {
        DB::table(self::TABLE)->where('revision', $row->revision)->update($fields);
    }

    private function plan(object $row): array
    {
        return json_decode($row->configuration, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function publicV4(?string $address): ?string
    {
        return $address && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) ? $address : null;
    }

    private function error(\Throwable $error): string
    {
        return preg_match('/^proxy_[a-z_]+$/D', $error->getMessage()) ? $error->getMessage() : 'proxy_management_failed';
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['proxy' => $message]);
    }
}
